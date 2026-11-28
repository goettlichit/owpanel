<?php

namespace Tests\Feature;

use App\Backups\BackupCopy;
use App\Enums\ServerScript;
use App\Enums\TaskStatus;
use App\Hetzner\HetznerCloud;
use App\Models\Server;
use App\Models\ServerTask;
use App\Models\Setting;
use App\Models\Site;
use App\Models\TemporarySubaccount;
use App\Servers\ScriptCall;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Copying the backups of a website to another server through the panel
 * server with temporary subaccounts (E-202).
 */
class BackupCopyTest extends TestCase
{
    use RefreshDatabase;

    private Server $panel;

    private Server $source;

    private Server $target;

    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $connected = fn (int $sub) => [
            'backup_box_id' => 7, 'backup_box_name' => 'backup', 'backup_host' => 'u123456.your-storagebox.de', 'backup_path' => 'owpanel',
            'backup_subaccount_id' => $sub, 'backup_account' => "u123456-sub{$sub}", 'backup_ready' => true,
            'backup_repo_password' => str_repeat((string) $sub, 40),
        ];
        $this->panel = Server::factory()->panel()->create(['name' => 'gw01'] + $connected(1));
        $this->source = $this->panel;
        $this->target = Server::factory()->create(['name' => 'web01'] + $connected(2));
        $this->site = Site::factory()->for($this->source)->create(['system_user' => 'ow38217', 'domain' => 'shop.example.de']);
    }

    /**
     * @return \ArrayObject<int, array{method: string, path: string, body: array<string, mixed>}>
     */
    private function hetzner(): \ArrayObject
    {
        Setting::put(Setting::HETZNER_TOKEN, Crypt::encryptString(str_repeat('t', 64)));
        HetznerCloud::$pollMicroseconds = 0;
        $log = new \ArrayObject;
        $subs = new \ArrayObject;
        Http::fake(function (Request $request) use ($log, $subs) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            $log[] = ['method' => $request->method(), 'path' => $path, 'body' => $request->data()];
            if ($request->method() === 'POST' && $path === '/v1/storage_boxes/7/subaccounts') {
                $id = 10 + count($subs);
                $subs[$id] = ['id' => $id, 'username' => "u123456-sub{$id}", 'server' => "u123456-sub{$id}.your-storagebox.de", 'home_directory' => $request->data()['home_directory']];

                return Http::response(['subaccount' => ['id' => $id], 'action' => ['id' => 100 + $id, 'status' => 'running']], 201);
            }
            if (preg_match('#^/v1/storage_boxes/7/subaccounts/(\d+)$#', $path, $m)) {
                if ($request->method() === 'DELETE') {
                    unset($subs[(int) $m[1]]);

                    return Http::response(['action' => ['id' => 400, 'status' => 'running']], 201);
                }

                return isset($subs[(int) $m[1]]) ? Http::response(['subaccount' => $subs[(int) $m[1]]]) : Http::response(['error' => ['code' => 'not_found']], 404);
            }
            if (preg_match('#^/v1/storage_boxes/actions/\d+$#', $path)) {
                return Http::response(['action' => ['status' => 'success']]);
            }

            return Http::response(['error' => ['code' => 'not_found']], 404);
        });

        return $log;
    }

    public function test_the_copy_runs_on_the_panel_server_with_two_temporary_subaccounts(): void
    {
        $api = $this->hetzner();
        $task = BackupCopy::start($this->site, $this->target, null);
        $this->assertTrue($task->server->is($this->panel));
        $this->assertSame(ServerScript::BackupCopy, $task->script);
        $this->assertTrue($task->site->is($this->site));

        $call = $task->call();
        $created = array_values(array_filter($api->getArrayCopy(), fn ($r) => $r['method'] === 'POST' && str_ends_with($r['path'], '/subaccounts')));
        $this->assertCount(2, $created);
        // Read only on the source, both on the directories of the servers.
        $this->assertTrue($created[0]['body']['access_settings']['readonly']);
        $this->assertSame('owpanel/'.strtolower((string) $this->source->id), trim($created[0]['body']['home_directory'], '/'));
        $this->assertFalse($created[1]['body']['access_settings']['readonly']);
        $this->assertSame('owpanel/'.strtolower((string) $this->target->id), trim($created[1]['body']['home_directory'], '/'));
        $this->assertFalse($created[0]['body']['access_settings']['samba_enabled']);

        $this->assertSame(['--site', 'ow38217', '--source-host', 'u123456.your-storagebox.de', '--source-account', 'u123456-sub10',
            '--target-host', 'u123456.your-storagebox.de', '--target-account', 'u123456-sub11'], $call->arguments);
        $this->assertStringContainsString("source-repo\t".str_repeat('1', 40)."\n", (string) $call->stdin);
        $this->assertStringContainsString("target-repo\t".str_repeat('2', 40)."\n", (string) $call->stdin);
        $this->assertStringContainsString("source-password\t".$created[0]['body']['password']."\n", (string) $call->stdin);
        $this->assertStringContainsString("target-password\t".$created[1]['body']['password']."\n", (string) $call->stdin);
        // The passwords are not kept anywhere.
        $this->assertStringNotContainsString($created[0]['body']['password'], json_encode($task->fresh()->toArray()));
        $this->assertSame(2, TemporarySubaccount::whereNull('removed_at')->count());

        // Whatever the outcome, both go when the task ends.
        $task->forceFill(['status' => TaskStatus::Failed])->save();
        BackupCopy::finished($task);
        $deleted = array_filter($api->getArrayCopy(), fn ($r) => $r['method'] === 'DELETE');
        $this->assertSame(['/v1/storage_boxes/7/subaccounts/10', '/v1/storage_boxes/7/subaccounts/11'], array_values(array_column($deleted, 'path')));
        $this->assertSame(0, TemporarySubaccount::whereNull('removed_at')->count());
    }

    public function test_only_servers_with_a_connected_backup_take_part(): void
    {
        $this->hetzner();
        $this->assertTrue(BackupCopy::possible($this->source, $this->target));
        $this->assertFalse(BackupCopy::possible($this->source, $this->source));
        $this->target->forceFill(['backup_ready' => false])->save();
        $this->assertFalse(BackupCopy::possible($this->source, $this->target));

        $task = ServerTask::start($this->panel, new ScriptCall(ServerScript::BackupCopy, [
            '--site', 'ow38217', '--source-server', (string) $this->source->id, '--target-server', (string) $this->target->id,
        ]), null, site: $this->site);
        $this->expectException(\RuntimeException::class);
        $task->call();
    }

    public function test_leftovers_of_a_crashed_run_are_cleaned_up_later(): void
    {
        $api = $this->hetzner();
        $old = (new TemporarySubaccount)->forceFill(['box_id' => 7, 'subaccount_id' => 21]);
        $old->save();
        TemporarySubaccount::whereKey($old->id)->update(['created_at' => now()->subHours(3)]);
        (new TemporarySubaccount)->forceFill(['box_id' => 7, 'subaccount_id' => 22])->save();

        $this->artisan('owpanel:clean-temporary-subaccounts')->assertSuccessful();
        $deleted = array_values(array_column(array_filter($api->getArrayCopy(), fn ($r) => $r['method'] === 'DELETE'), 'path'));
        // A running copy keeps its subaccount.
        $this->assertSame(['/v1/storage_boxes/7/subaccounts/21'], $deleted);
        $this->assertNotNull($old->fresh()->removed_at);
    }

    public function test_the_command_starts_the_copy_and_records_it(): void
    {
        $this->hetzner();
        $this->artisan('owpanel:copy-site-backups', ['site' => 'shop.example.de', 'server' => 'web01'])->assertSuccessful();
        $this->assertSame(1, ServerTask::where('script', ServerScript::BackupCopy->value)->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'site.backups_copied']);

        $this->artisan('owpanel:copy-site-backups', ['site' => 'shop.example.de', 'server' => 'gw01'])->assertFailed();
        $this->artisan('owpanel:copy-site-backups', ['site' => 'nope.example.de', 'server' => 'web01'])->assertFailed();
    }
}
