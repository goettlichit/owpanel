<?php

namespace Tests\Feature;

use App\Hetzner\HetznerCloud;
use App\Models\AuditLog;
use App\Models\Blocklist;
use App\Models\Server;
use App\Models\ServerTask;
use App\Models\Setting;
use App\Models\Site;
use App\Models\User;
use App\Servers\ScriptRunner;
use App\Servers\ServerRemoval;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\Fakes\ScriptedRunner;
use Tests\TestCase;

/**
 * "Remove server" (E-213).
 */
class ServerRemovalTest extends TestCase
{
    use RefreshDatabase;

    private Server $panel;

    private Server $web;

    protected function setUp(): void
    {
        parent::setUp();
        $this->panel = Server::factory()->panel()->create(['name' => 'gw01']);
        $this->web = Server::factory()->create([
            'name' => 'web1', 'checked_at' => now(), 'last_seen_at' => now(),
            'backup_box_id' => 7, 'backup_box_name' => 'backup', 'backup_host' => 'u123456.your-storagebox.de', 'backup_path' => 'owpanel',
            'backup_subaccount_id' => 3, 'backup_account' => 'u123456-sub3', 'backup_ready' => true,
        ]);
    }

    private function admin(): User
    {
        return User::factory()->admin()->withTwoFactor()->create();
    }

    private function runner(array $answers = ['server-detach' => ['backups_removed' => 4], 'gateway-site' => ['backend' => 'x', 'removed' => true]]): ScriptedRunner
    {
        $runner = new ScriptedRunner($answers);
        $this->app->instance(ScriptRunner::class, $runner);

        return $runner;
    }

    /**
     * @return \ArrayObject<int, string>
     */
    private function hetzner(int $status = 201): \ArrayObject
    {
        Setting::put(Setting::HETZNER_TOKEN, Crypt::encryptString(str_repeat('t', 64)));
        HetznerCloud::$pollMicroseconds = 0;
        $log = new \ArrayObject;
        Http::fake(function (Request $request) use ($log, $status) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            $log[] = $request->method().' '.$path;
            if (preg_match('#^/v1/storage_boxes/actions/\d+$#', $path)) {
                return Http::response(['action' => ['status' => 'success']]);
            }

            return $status === 201 ? Http::response(['action' => ['id' => 400, 'status' => 'running']], 201) : Http::response(['error' => ['code' => 'server_error']], $status);
        });

        return $log;
    }

    public function test_a_server_without_websites_leaves_with_its_backups(): void
    {
        $runner = $this->runner();
        $api = $this->hetzner();
        $list = $this->web->blocklists()->forceCreate(['url' => 'https://lists.example.net/all.txt', 'interval_hours' => 6]);
        DB::table('blocklist_contents')->insert(['blocklist_id' => $list->id, 'entries' => '']);
        $id = $this->web->id;
        $backend = $this->web->backendId();

        $this->actingAs($this->admin())->get("/servers/{$id}")->assertOk()->assertSee(__('servers.remove.title'))->assertSee('u123456-sub3');
        // The tasks run at once here, so the server is gone and the list follows.
        $this->post("/servers/{$id}/remove", ['confirm' => 'web1', 'backups' => '1'])->assertRedirect('/servers');

        $this->assertSame(['server-detach', 'gateway-site'], $runner->scripts());
        $this->assertSame(['--backups'], $runner->calls[0]->arguments);
        $this->assertSame(['--backend-id', $backend, '--remove-backend'], $runner->calls[1]->arguments);
        $this->assertNull(Server::find($id));
        $this->assertSame(0, ServerTask::where('server_id', $id)->count());
        $this->assertSame(0, Blocklist::where('server_id', $id)->count());
        $this->assertSame(0, DB::table('blocklist_contents')->count());
        $this->assertContains('DELETE /v1/storage_boxes/7/subaccounts/3', $api->getArrayCopy());
        $this->assertTrue(AuditLog::where('action', 'server.removed')->exists());
        // The gateway step on the panel server stays in its history.
        $this->assertSame(1, ServerTask::where('server_id', $this->panel->id)->count());
    }

    public function test_without_the_tick_backups_and_subaccount_stay(): void
    {
        $runner = $this->runner();
        $api = $this->hetzner();

        $this->actingAs($this->admin())->post("/servers/{$this->web->id}/remove", ['confirm' => 'web1']);

        $this->assertSame([], $runner->calls[0]->arguments);
        $this->assertNull(Server::find($this->web->id));
        $this->assertSame([], $api->getArrayCopy());
    }

    public function test_a_failed_step_keeps_the_server_with_the_reason(): void
    {
        $this->runner(['gateway-site' => ['removed' => true]]);

        $this->actingAs($this->admin())->post("/servers/{$this->web->id}/remove", ['confirm' => 'web1']);

        $web = $this->web->fresh();
        $this->assertSame(ServerRemoval::FAILED, $web->removal_state);
        $this->assertSame('test_failed', $web->removal_error);
        $this->get("/servers/{$web->id}")->assertSee(__('servers.remove.failed'))->assertSee('test_failed');

        // A failing Storage Box keeps the server, too, after three tries.
        Sleep::fake();
        $this->runner();
        $api = $this->hetzner(500);
        $this->post("/servers/{$web->id}/remove", ['confirm' => 'web1', 'backups' => '1']);
        $this->assertSame('subaccount_failed: api_error', $web->fresh()->removal_error);
        $this->assertCount(ServerRemoval::SUBACCOUNT_TRIES, array_filter($api->getArrayCopy(), fn ($call) => str_starts_with($call, 'DELETE')));
        Sleep::assertSleptTimes(ServerRemoval::SUBACCOUNT_TRIES - 1);
        $this->get("/servers/{$web->id}")->assertSee(__('servers.remove.subaccount_retry'))->assertSee(__('servers.remove.detached'));
    }

    public function test_a_storage_box_that_answers_late_is_tried_again(): void
    {
        Sleep::fake();
        $runner = $this->runner();
        Setting::put(Setting::HETZNER_TOKEN, Crypt::encryptString(str_repeat('t', 64)));
        HetznerCloud::$pollMicroseconds = 0;
        $deletes = 0;
        Http::fake(function (Request $request) use (&$deletes) {
            if ($request->method() !== 'DELETE') {
                return Http::response(['action' => ['status' => 'success']]);
            }
            $deletes++;

            return $deletes === 1
                ? Http::response(['error' => ['code' => 'service_unavailable', 'message' => 'service did not respond in time']], 503)
                : Http::response(['action' => ['id' => 400, 'status' => 'running']], 201);
        });

        $this->actingAs($this->admin())->post("/servers/{$this->web->id}/remove", ['confirm' => 'web1', 'backups' => '1'])->assertRedirect('/servers');

        $this->assertSame(2, $deletes);
        $this->assertNull(Server::find($this->web->id));
        $this->assertSame(['server-detach', 'gateway-site'], $runner->scripts());
    }

    public function test_a_server_already_detached_is_not_asked_again(): void
    {
        Sleep::fake();
        $runner = $this->runner();
        Setting::put(Setting::HETZNER_TOKEN, Crypt::encryptString(str_repeat('t', 64)));
        HetznerCloud::$pollMicroseconds = 0;
        $answers = 503;
        $api = new \ArrayObject;
        Http::fake(function (Request $request) use (&$answers, $api) {
            $api[] = $request->method().' '.parse_url($request->url(), PHP_URL_PATH);
            if ($request->method() !== 'DELETE') {
                return Http::response(['action' => ['status' => 'success']]);
            }

            return $answers === 503
                ? Http::response(['error' => ['code' => 'service_unavailable', 'message' => 'service did not respond in time']], 503)
                : Http::response(['action' => ['id' => 400, 'status' => 'running']], 201);
        });
        $this->actingAs($this->admin())->post("/servers/{$this->web->id}/remove", ['confirm' => 'web1', 'backups' => '1']);
        $this->assertSame('subaccount_failed: service did not respond in time', $this->web->fresh()->removal_error);

        // Detached, so the panel can no longer log in.
        $this->web->forceFill(['last_seen_at' => now()->subHour()])->save();
        $runner->calls = [];
        $answers = 201;
        $this->get("/servers/{$this->web->id}")->assertDontSee(__('servers.remove.offline'));
        $this->post("/servers/{$this->web->id}/remove", ['confirm' => 'web1', 'backups' => '1'])->assertRedirect('/servers');

        $this->assertSame(['gateway-site'], $runner->scripts());
        $this->assertContains('DELETE /v1/storage_boxes/7/subaccounts/3', $api->getArrayCopy());
        $this->assertNull(Server::find($this->web->id));
    }

    public function test_an_unreachable_server_leaves_only_when_confirmed_and_without_detach(): void
    {
        $runner = $this->runner();
        $this->web->forceFill(['last_seen_at' => now()->subHour()])->save();
        $this->actingAs($this->admin());

        $this->post("/servers/{$this->web->id}/remove", ['confirm' => 'web1'])->assertSessionHasErrors('offline');
        $this->assertNotNull(Server::find($this->web->id));

        $this->post("/servers/{$this->web->id}/remove", ['confirm' => 'web1', 'offline' => '1']);
        $this->assertSame(['gateway-site'], $runner->scripts());
        $this->assertNull(Server::find($this->web->id));
    }

    public function test_removal_is_refused_while_something_is_on_the_server(): void
    {
        $runner = $this->runner();
        $admin = $this->admin();

        $this->actingAs($admin)->post("/servers/{$this->web->id}/remove", ['confirm' => 'web2'])->assertSessionHasErrors('confirm');

        $site = Site::factory()->create(['server_id' => $this->web->id]);
        $this->post("/servers/{$this->web->id}/remove", ['confirm' => 'web1'])->assertSessionHas('error', __('servers.remove.refused.sites'));
        $this->get("/servers/{$this->web->id}")->assertSee(__('servers.remove.refused.sites'))->assertDontSee('<button type="submit" class="btn btn-danger">', false);
        $site->delete();

        $this->post("/servers/{$this->panel->id}/remove", ['confirm' => 'gw01'])->assertNotFound();
        $this->actingAs(User::factory()->create())->post("/servers/{$this->web->id}/remove", ['confirm' => 'web1'])->assertForbidden();

        $this->assertSame([], $runner->calls);
        $this->assertNotNull(Server::find($this->web->id));
    }
}
