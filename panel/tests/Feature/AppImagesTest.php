<?php

namespace Tests\Feature;

use App\Enums\ServerScript;
use App\Enums\TaskStatus;
use App\Models\DockerApp;
use App\Models\Server;
use App\Models\ServerTask;
use App\Models\User;
use App\Servers\MaintenanceCheck;
use App\Servers\ScriptRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fakes\ScriptedRunner;
use Tests\TestCase;

/**
 * New images of Docker apps, updated by hand after a backup, and the daily
 * comparison of an application server (E-237).
 */
class AppImagesTest extends TestCase
{
    use RefreshDatabase;

    private const SERVICES = [
        ['service' => 'web', 'state' => 'running', 'health' => '', 'image' => 'nginx:alpine', 'exit_code' => 0, 'started_at' => '2026-12-08T07:00:00Z'],
        ['service' => 'worker', 'state' => 'exited', 'health' => '', 'image' => 'busybox:1', 'exit_code' => 0, 'started_at' => null],
    ];

    private const IMAGES = [
        ['service' => 'web', 'image' => 'nginx:alpine', 'state' => 'update'],
        ['service' => 'worker', 'image' => 'busybox:1', 'state' => 'current'],
    ];

    private Server $server;

    private DockerApp $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->server = Server::factory()->application()->create([
            'name' => 'app1', 'checked_at' => now(), 'last_seen_at' => now(),
            'backup_box_id' => 42, 'backup_box_name' => 'box1', 'backup_host' => 'u1.your-storagebox.de', 'backup_ready' => true,
        ]);
        $this->project = DockerApp::factory()->create([
            'server_id' => $this->server->id, 'name' => 'demo', 'status' => DockerApp::STATUS_RUNNING, 'services' => self::SERVICES,
        ]);
    }

    private function admin(): User
    {
        return User::factory()->admin()->withTwoFactor()->create();
    }

    private function runner(array $answers = []): ScriptedRunner
    {
        $runner = new ScriptedRunner($answers + [
            'server-updates' => ['pending' => 0, 'security' => 0, 'packages' => [], 'runs' => []],
            'app-status' => ['apps' => [
                ['name' => 'demo', 'installed' => true, 'services' => self::SERVICES],
                ['name' => 'old', 'installed' => false, 'services' => []],
            ], 'foreign' => ['mailcow', 'Bad Name']],
            'app-images' => ['apps' => [['name' => 'demo', 'images' => self::IMAGES], ['name' => 'old', 'images' => []]]],
        ]);
        $this->app->instance(ScriptRunner::class, $runner);

        return $runner;
    }

    public function test_the_maintenance_check_looks_for_new_images_every_few_hours_and_compares_once_a_day(): void
    {
        $runner = $this->runner();

        app(MaintenanceCheck::class)->run($this->server);

        $this->assertSame(['server-updates', 'app-status', 'app-images'], $runner->scripts());
        $this->project->refresh();
        $this->assertSame(['web'], $this->project->imageUpdates());
        $this->assertSame('current', $this->project->imageState('worker'));
        $this->assertNotNull($this->project->images_checked_at);
        // A directory without a project and a Compose project of someone else.
        $this->assertSame(['apps' => ['old'], 'projects' => ['mailcow']], $this->server->fresh()->leftovers);

        // An hour later: the state only.
        $this->travel(1)->hours();
        $runner->calls = [];
        app(MaintenanceCheck::class)->run($this->server->fresh());
        $this->assertSame(['server-updates', 'app-status'], $runner->scripts());

        $this->travel(6)->hours();
        $runner->calls = [];
        app(MaintenanceCheck::class)->run($this->server->fresh());
        $this->assertSame(['server-updates', 'app-status', 'app-images'], $runner->scripts());
    }

    public function test_compare_now_runs_the_comparison_within_the_next_minute(): void
    {
        $runner = $this->runner();
        $admin = $this->admin();
        $this->server->forceFill(['leftovers' => ['apps' => ['imgtest']], 'leftovers_checked_at' => now(), 'updates_checked_at' => now()])->save();

        $this->actingAs($admin)->get("/servers/{$this->server->id}")->assertSee(route('servers.leftovers.check', $this->server));
        $this->actingAs($admin)->post("/servers/{$this->server->id}/leftovers/check")
            ->assertSessionHas('status', __('servers.leftovers.check_started'));
        $this->assertNull($this->server->fresh()->leftovers_checked_at);
        $this->assertNull($this->server->fresh()->updates_checked_at);
        $this->actingAs(User::factory()->create())->post("/servers/{$this->server->id}/leftovers/check")->assertForbidden();

        app(MaintenanceCheck::class)->run($this->server->fresh());
        $this->assertSame(['apps' => ['old'], 'projects' => ['mailcow']], $this->server->fresh()->leftovers);
        $this->assertContains('app-status', $runner->scripts());
    }

    public function test_the_state_of_the_apps_is_read_every_few_minutes_and_soon_while_starting(): void
    {
        $this->runner();
        $this->project->forceFill(['checked_at' => now()])->save();
        $this->assertFalse(MaintenanceCheck::appStatusDue($this->server));

        // Still starting: again after half a minute (E-245).
        $starting = self::SERVICES;
        $starting[0]['health'] = 'starting';
        $this->project->forceFill(['services' => $starting, 'checked_at' => now()->subSeconds(40)])->save();
        $this->assertTrue(MaintenanceCheck::appStatusDue($this->server));

        $this->project->forceFill(['services' => self::SERVICES, 'checked_at' => now()->subMinutes(2)])->save();
        $this->assertFalse(MaintenanceCheck::appStatusDue($this->server));
        $this->project->forceFill(['checked_at' => now()->subMinutes(6)])->save();
        $this->assertTrue(MaintenanceCheck::appStatusDue($this->server));

        $runner = $this->runner();
        app(MaintenanceCheck::class)->readAppStatus($this->server);
        $this->assertSame(['app-status'], $runner->scripts());
        $this->assertTrue($this->project->fresh()->checked_at->greaterThan(now()->subMinute()));
        $this->assertFalse(MaintenanceCheck::appStatusDue($this->server));
    }

    public function test_an_application_server_without_apps_is_still_compared(): void
    {
        $this->project->delete();
        $runner = $this->runner();

        app(MaintenanceCheck::class)->run($this->server);

        $this->assertSame(['server-updates', 'app-status'], $runner->scripts());
        $this->assertSame(['apps' => ['demo', 'old'], 'projects' => ['mailcow']], $this->server->fresh()->leftovers);
    }

    public function test_the_project_page_shows_new_images_and_checks_by_hand(): void
    {
        $runner = $this->runner();
        $admin = $this->admin();
        $this->project->forceFill(['images' => self::IMAGES, 'images_checked_at' => now()])->save();

        $this->actingAs($admin)->get("/apps/{$this->project->id}")->assertOk()
            ->assertSee(__('apps.show.images_updates', ['services' => 'web']))
            ->assertSee(__('apps.show.update_hint'))
            ->assertSee('data-ow-task="app-backup app-update"', false);
        $this->actingAs($admin)->get('/apps')->assertOk()->assertSee(__('apps.show.images_states.update'));

        $this->actingAs($admin)->post("/apps/{$this->project->id}/action", ['action' => 'images'])
            ->assertSessionHas('status', __('apps.toast.images'));
        $task = ServerTask::where('script', ServerScript::AppImages->value)->sole();
        $this->assertSame(['--name', 'demo'], $task->arguments);
        $this->assertSame(TaskStatus::Succeeded, $task->status);
        $this->assertSame(['web'], $this->project->fresh()->imageUpdates());
        $this->assertSame(['app-images'], $runner->scripts());
    }

    public function test_an_update_backs_up_first_and_then_pulls(): void
    {
        $runner = $this->runner([
            'app-backup' => ['name' => 'demo', 'snapshot' => '1a2b3c4d', 'kind' => 'update', 'bytes' => 10, 'bytes_added' => 1, 'services' => self::SERVICES],
            'app-update' => ['name' => 'demo', 'updated' => ['web'], 'services' => self::SERVICES],
        ]);
        $this->project->forceFill(['images' => self::IMAGES, 'images_checked_at' => now()->subHour(), 'backup_stop' => false])->save();

        $this->actingAs($this->admin())->post("/apps/{$this->project->id}/action", ['action' => 'update'])
            ->assertRedirect(route('apps.show', $this->project))
            ->assertSessionHas('status', __('apps.toast.update'));

        $this->assertSame(['app-backup', 'app-update'], $runner->scripts());
        $this->assertSame(['--name', 'demo', '--before-update', '--live'], $runner->calls[0]->arguments);
        $this->assertSame(['--name', 'demo'], $runner->calls[1]->arguments);
        $update = ServerTask::where('script', ServerScript::AppUpdate->value)->sole();
        $this->assertSame($this->project->id, $update->app_id);
        $this->assertSame([], $this->project->fresh()->imageUpdates());
        $this->assertDatabaseHas('audit_logs', ['action' => 'app.update']);
    }

    public function test_a_failed_backup_skips_the_update(): void
    {
        $runner = $this->runner(['app-update' => ['name' => 'demo', 'updated' => [], 'services' => []]]);
        $this->project->forceFill(['images' => self::IMAGES])->save();

        $this->actingAs($this->admin())->post("/apps/{$this->project->id}/action", ['action' => 'update']);

        $update = ServerTask::where('script', ServerScript::AppUpdate->value)->sole();
        $this->assertSame(TaskStatus::Failed, $update->status);
        $this->assertSame(ServerTask::SKIPPED, $update->error);
        $this->assertNotContains('app-update', $runner->scripts());
        $this->assertSame(['web'], $this->project->fresh()->imageUpdates());
    }

    public function test_without_a_backup_target_the_update_runs_alone(): void
    {
        $runner = $this->runner(['app-update' => ['name' => 'demo', 'updated' => ['web'], 'services' => self::SERVICES]]);
        $this->server->forceFill(['backup_box_id' => null, 'backup_ready' => false])->save();
        $this->project->forceFill(['images' => self::IMAGES])->save();

        $this->actingAs($this->admin())->get("/apps/{$this->project->id}")->assertSee(__('apps.show.update_hint_no_backup'));
        $this->actingAs($this->admin())->post("/apps/{$this->project->id}/action", ['action' => 'update'])
            ->assertSessionHas('status', __('apps.toast.update_without_backup'));

        $this->assertSame(['app-update'], $runner->scripts());
    }

    public function test_the_dashboard_shows_the_apps(): void
    {
        $this->runner();
        $this->project->forceFill(['images' => self::IMAGES])->save();
        $admin = $this->admin();

        $this->actingAs($admin)->get('/')->assertOk()
            ->assertSee(__('dashboard.welcome.text', ['name' => $admin->name]))
            ->assertSee(__('dashboard.apps.title'))
            ->assertSee(trans_choice('dashboard.apps.updates', 1, ['count' => 1]))
            ->assertSee(route('apps.show', $this->project))
            ->assertSee(route('apps.create'));

        // Without an application server there is no tile.
        DockerApp::query()->delete();
        $this->server->delete();
        $this->actingAs($admin)->get('/')->assertOk()->assertDontSee(__('dashboard.apps.all'))->assertDontSee(route('apps.create'));
    }

    public function test_customers_cannot_check_or_update(): void
    {
        $runner = $this->runner();
        $customer = User::factory()->create();

        $this->actingAs($customer)->post("/apps/{$this->project->id}/action", ['action' => 'update'])->assertForbidden();
        $this->actingAs($customer)->post("/apps/{$this->project->id}/action", ['action' => 'images'])->assertForbidden();
        $this->assertSame([], $runner->scripts());
    }
}
