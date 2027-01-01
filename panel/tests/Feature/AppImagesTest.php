<?php

namespace Tests\Feature;

use App\Enums\ServerScript;
use App\Enums\TaskStatus;
use App\Models\DockerApp;
use App\Models\Server;
use App\Models\ServerTask;
use App\Models\Setting;
use App\Models\User;
use App\Servers\MaintenanceCheck;
use App\Servers\ScriptRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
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

    public function test_the_maintenance_check_looks_for_images_after_a_deploy_and_compares_once_a_day(): void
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

    public function test_the_kind_of_change_comes_from_the_version_labels(): void
    {
        $this->assertSame('rebuild', DockerApp::changeOf('2.3.1', '2.3.1'));
        $this->assertSame('patch', DockerApp::changeOf('v2.3.1', 'v2.3.2'));
        $this->assertSame('minor', DockerApp::changeOf('2.3.1', '2.4.0'));
        $this->assertSame('major', DockerApp::changeOf('2.9', '3.0'));
        $this->assertSame('patch', DockerApp::changeOf('11.4.2', '11.4.3-noble'));
        $this->assertSame('unknown', DockerApp::changeOf('', '2.0.0'));
        $this->assertSame('unknown', DockerApp::changeOf('latest', 'stable'));
        $this->assertSame('older', DockerApp::changeOf('2.4.0', '2.3.9'));

        $images = DockerApp::parseImages([
            ['service' => 'web', 'image' => 'nginx:1', 'state' => 'update', 'version' => '1.27.0', 'latest' => '1.27.1', 'digest' => 'sha256:'.str_repeat('b', 64)],
            ['service' => 'db', 'image' => 'mariadb:11', 'state' => 'current', 'version' => '11.4.2', 'latest' => 'x', 'digest' => 'sha256:'.str_repeat('c', 64)],
            ['service' => 'evil', 'image' => 'x:1', 'state' => 'update', 'version' => '<script>', 'latest' => '', 'digest' => 'nope'],
        ]);
        $this->assertSame(['1.27.0', '1.27.1', 'sha256:'.str_repeat('b', 64)], [$images[0]['version'], $images[0]['latest'], $images[0]['digest']]);
        $this->assertSame(['11.4.2', '', ''], [$images[1]['version'], $images[1]['latest'], $images[1]['digest']]);
        $this->assertSame(['', ''], [$images[2]['version'], $images[2]['digest']]);
        $this->project->forceFill(['images' => $images])->save();
        $this->assertSame('unknown', $this->project->updateChange());
        $this->assertSame('patch', $this->project->imageChange('web'));
    }

    public function test_the_updates_page_sets_the_check_the_hour_and_the_mode_of_each_project(): void
    {
        $this->runner();
        $admin = $this->admin();
        $this->project->forceFill(['images' => [
            ['service' => 'web', 'image' => 'nginx:latest', 'state' => 'update', 'version' => '1.27.0', 'latest' => '1.27.1', 'digest' => ''],
        ]])->save();

        $this->actingAs($admin)->get('/apps/updates')->assertOk()
            ->assertSee(__('apps.updates.interval_options.168'))->assertSee('value="720"', false)
            ->assertSee('1.27.0 → 1.27.1')->assertSee(__('apps.updates.changes.patch'))
            ->assertSee('name="modes['.$this->project->id.']"', false);

        $this->actingAs($admin)->put('/apps/updates/settings', ['interval' => 168, 'hour' => 3])->assertRedirect('/apps/updates');
        $this->assertSame([168, 3], [DockerApp::imageIntervalHours(), DockerApp::updateHour()]);
        $this->actingAs($admin)->put('/apps/updates/settings', ['interval' => 12, 'hour' => 24])->assertSessionHasErrors(['interval', 'hour']);
        // A shorter interval from before 0.10.12 counts as daily (E-260).
        Setting::put(Setting::APP_IMAGE_INTERVAL, '6');
        $this->assertSame(24, DockerApp::imageIntervalHours());

        $this->project->forceFill(['auto_update_tried' => 'x'])->save();
        $this->actingAs($admin)->put('/apps/updates/modes', ['modes' => [$this->project->id => 'safe']])->assertRedirect('/apps/updates');
        $this->assertSame(['safe', null], [$this->project->fresh()->update_mode, $this->project->fresh()->auto_update_tried]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'app.update_mode']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'app.update_settings']);
        // :latest with an automatic mode gets a warning.
        $this->actingAs($admin)->get('/apps/updates')->assertSee(__('apps.updates.latest_warning', ['tag' => ':latest', 'example' => ':2']));
        $this->actingAs($admin)->put('/apps/updates/modes', ['modes' => [$this->project->id => 'nightly']])->assertSessionHasErrors('modes.'.$this->project->id);
        // The former "all" is gone; without the tick the hidden field sends by hand (E-260).
        $this->actingAs($admin)->put('/apps/updates/modes', ['modes' => [$this->project->id => 'all']])->assertSessionHasErrors('modes.'.$this->project->id);
        $this->actingAs($admin)->get('/apps/updates')->assertSee('value="manual"', false)->assertSee('value="safe" checked', false);
        $this->actingAs($admin)->put('/apps/updates/modes', ['modes' => [$this->project->id => 'manual']])->assertRedirect('/apps/updates');
        $this->assertSame('manual', $this->project->fresh()->update_mode);
        $this->actingAs($admin)->put('/apps/updates/modes', ['modes' => [$this->project->id => 'safe']])->assertRedirect('/apps/updates');

        $customer = User::factory()->create();
        $this->actingAs($customer)->get('/apps/updates')->assertForbidden();
        $this->actingAs($customer)->put('/apps/updates/modes', ['modes' => [$this->project->id => 'all']])->assertForbidden();
        $this->assertSame('safe', $this->project->fresh()->update_mode);
    }

    /**
     * The command that runs every minute, at a time in the panel's time zone.
     */
    private function at(string $time): void
    {
        $this->travelTo(Carbon::parse($time, (string) config('owpanel.timezone')));
        $this->server->forceFill(['checked_at' => now(), 'last_seen_at' => now(), 'updates_checked_at' => now()])->save();
        app(MaintenanceCheck::class)->scheduledImages($this->server->fresh());
    }

    private const PATCH = ['service' => 'web', 'image' => 'nginx:1', 'state' => 'update', 'version' => '1.27.0', 'latest' => '1.27.1'];

    private const MAJOR = ['service' => 'db', 'image' => 'mariadb:lts', 'state' => 'update', 'version' => '11.4.2', 'latest' => '12.0.1'];

    private const NO_VERSION = ['service' => 'worker', 'image' => 'tool:latest', 'state' => 'update', 'version' => '', 'latest' => ''];

    /**
     * @param  list<array<string, string>>  $images
     */
    private function registry(array $images, array $more = []): ScriptedRunner
    {
        return $this->runner($more + [
            'app-images' => ['apps' => [['name' => 'demo', 'images' => $images]]],
            'app-backup' => ['name' => 'demo', 'snapshot' => '1a2b3c4d', 'kind' => 'update', 'bytes' => 10, 'bytes_added' => 1, 'services' => self::SERVICES],
            'app-update' => ['name' => 'demo', 'updated' => ['web'], 'services' => self::SERVICES],
        ]);
    }

    public function test_images_are_checked_once_at_the_set_time_and_not_with_the_hourly_maintenance(): void
    {
        $runner = $this->registry([self::MAJOR]);
        $this->project->forceFill(['images_checked_at' => now()->subDays(40)])->save();
        foreach (['2027-01-04 03:59', '2027-01-04 05:00', '2027-01-04 13:00'] as $time) {
            $this->at($time);
            app(MaintenanceCheck::class)->run($this->server->fresh());
        }
        $this->assertNotContains('app-images', $runner->scripts());

        $runner->calls = [];
        foreach (['2027-01-05 04:00', '2027-01-05 04:01', '2027-01-05 04:59', '2027-01-06 03:59', '2027-01-06 04:03'] as $time) {
            $this->at($time);
        }
        $this->assertSame(['app-images', 'app-images'], $runner->scripts());

        // Weekly, and a check by hand does not move it.
        Setting::put(Setting::APP_IMAGE_INTERVAL, '168');
        $runner->calls = [];
        $this->project->forceFill(['images_checked_at' => now()->addDays(3)])->save();
        foreach (range(7, 13) as $day) {
            $this->at(sprintf('2027-01-%02d 04:00', $day));
        }
        $this->assertCount(1, $runner->calls);
        $this->assertSame('2027-01-13', $this->server->fresh()->images_scheduled_at->toDateString());
        $this->assertSame('2027-01-20 04:00', MaintenanceCheck::nextImages($this->server->fresh())->format('Y-m-d H:i'));

        // After a deploy once, with the next maintenance.
        $runner->calls = [];
        $this->project->forceFill(['images_checked_at' => null])->save();
        app(MaintenanceCheck::class)->run($this->server->fresh());
        app(MaintenanceCheck::class)->run($this->server->fresh());
        $this->assertCount(1, array_keys($runner->scripts(), 'app-images', true));
    }

    public function test_a_failed_weekly_check_is_repeated_the_next_day(): void
    {
        Setting::put(Setting::APP_IMAGE_INTERVAL, '168');
        $this->app->instance(ScriptRunner::class, $runner = new ScriptedRunner([]));
        $this->at('2027-01-04 04:00');
        $this->at('2027-01-04 04:01');
        $this->at('2027-01-05 04:00');
        $this->assertCount(2, $runner->calls);
    }

    public function test_what_the_check_finds_is_installed_at_once_each_container_for_itself(): void
    {
        $runner = $this->registry([self::PATCH, self::MAJOR, self::NO_VERSION]);
        $this->at('2027-01-04 04:00');
        $this->assertSame(['app-images'], $runner->scripts());
        $this->assertSame('manual', $this->project->fresh()->updateReason('web'));

        $this->project->forceFill(['update_mode' => DockerApp::UPDATE_SAFE])->save();
        $runner->calls = [];
        $this->at('2027-01-05 04:00');
        $this->assertSame(['app-images', 'app-backup', 'app-update'], $runner->scripts());
        $this->assertSame(['--name', 'demo', '--service', 'web', '--service', 'worker'], $runner->calls[2]->arguments);
        $this->assertNull(ServerTask::where('script', ServerScript::AppUpdate->value)->sole()->user_id);
        $this->assertDatabaseHas('audit_logs', ['action' => 'app.auto_update']);

        // The major version still waits; the others run now.
        $project = $this->project->fresh();
        $this->assertSame(['db'], $project->imageUpdates());
        $this->assertSame(['db'], $project->waitingUpdates());
        $this->assertSame('change', $project->updateReason('db'));
        $this->assertSame('1.27.1', $project->images[0]['version']);
        $this->at('2027-01-05 04:01');
        $this->assertCount(3, $runner->calls);
        $this->actingAs($this->admin())->get('/apps/updates')->assertOk()->assertSee(__('apps.updates.reasons.change'));
        $this->actingAs($this->admin())->get("/apps/{$project->id}")->assertOk();
    }

    public function test_a_failed_automatic_update_is_tried_once_and_then_waits_for_the_hand(): void
    {
        $runner = $this->registry([self::PATCH]);
        unset($runner->answers['app-update']);
        $this->project->forceFill(['update_mode' => DockerApp::UPDATE_SAFE])->save();
        $this->at('2027-01-04 04:00');
        $this->at('2027-01-05 04:00');
        $this->assertCount(1, array_keys($runner->scripts(), 'app-update', true));
        $this->assertSame(['failed', ['web']], [$this->project->fresh()->updateReason('web'), $this->project->fresh()->waitingUpdates()]);
    }

    public function test_a_busy_project_gets_its_turn_in_the_same_hour(): void
    {
        $runner = $this->registry([self::PATCH]);
        $this->project->forceFill(['update_mode' => DockerApp::UPDATE_SAFE])->save();
        $task = ServerTask::factory()->create(['server_id' => $this->server->id, 'app_id' => $this->project->id, 'script' => ServerScript::AppBackup, 'status' => TaskStatus::Running]);
        $this->at('2027-01-04 04:00');
        $this->assertSame(['app-images'], $runner->scripts());
        $task->forceFill(['status' => TaskStatus::Succeeded])->save();
        $this->at('2027-01-04 04:10');
        $this->assertSame(['app-images', 'app-backup', 'app-update'], $runner->scripts());
    }
}
