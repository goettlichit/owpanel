<?php

namespace Tests\Feature;

use App\Apps\ImageUpdate;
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

        // Every 24 hours by default (E-255).
        $this->travel(6)->hours();
        $runner->calls = [];
        app(MaintenanceCheck::class)->run($this->server->fresh());
        $this->assertSame(['server-updates', 'app-status'], $runner->scripts());
        $this->travel(18)->hours();
        $runner->calls = [];
        app(MaintenanceCheck::class)->run($this->server->fresh());
        $this->assertSame(['server-updates', 'app-status', 'app-images'], $runner->scripts());

        // Or as set under Apps → Updates, here weekly (E-260).
        Setting::put(Setting::APP_IMAGE_INTERVAL, '168');
        $this->travel(25)->hours();
        $runner->calls = [];
        app(MaintenanceCheck::class)->run($this->server->fresh());
        $this->assertSame(['server-updates', 'app-status'], $runner->scripts());
        $this->travel(144)->hours();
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

    public function test_the_kind_of_change_comes_from_the_version_labels(): void
    {
        $this->assertSame('rebuild', DockerApp::changeOf('2.3.1', '2.3.1'));
        $this->assertSame('patch', DockerApp::changeOf('v2.3.1', 'v2.3.2'));
        $this->assertSame('minor', DockerApp::changeOf('2.3.1', '2.4.0'));
        $this->assertSame('major', DockerApp::changeOf('2.9', '3.0'));
        $this->assertSame('patch', DockerApp::changeOf('11.4.2', '11.4.3-noble'));
        $this->assertSame('unknown', DockerApp::changeOf('', '2.0.0'));
        $this->assertSame('unknown', DockerApp::changeOf('latest', 'stable'));
        $this->assertSame('unknown', DockerApp::changeOf('2.4.0', '2.3.9'));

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
            ->assertSee(__('apps.updates.interval_options.168'))->assertDontSee('value="6"', false)
            ->assertSee('1.27.0 → 1.27.1')->assertSee(__('apps.updates.changes.patch'))
            ->assertSee('name="modes['.$this->project->id.']"', false);

        $this->actingAs($admin)->put('/apps/updates/settings', ['interval' => 168, 'hour' => 3, 'rhythm' => 'weekly'])->assertRedirect('/apps/updates');
        $this->assertSame([168, 3, 'weekly'], [DockerApp::imageIntervalHours(), DockerApp::updateHour(), DockerApp::defaultUpdateRhythm()]);
        $this->actingAs($admin)->put('/apps/updates/settings', ['interval' => 12, 'hour' => 24, 'rhythm' => 'hourly'])->assertSessionHasErrors(['interval', 'hour', 'rhythm']);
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

        $customer = User::factory()->create();
        $this->actingAs($customer)->get('/apps/updates')->assertForbidden();
        $this->actingAs($customer)->put('/apps/updates/modes', ['modes' => [$this->project->id => 'all']])->assertForbidden();
        $this->assertSame('safe', $this->project->fresh()->update_mode);
    }

    public function test_automatic_updates_run_in_their_hour_as_the_mode_allows_and_once_per_image(): void
    {
        $runner = $this->runner([
            'app-backup' => ['name' => 'demo', 'snapshot' => '1a2b3c4d', 'kind' => 'update', 'bytes' => 10, 'bytes_added' => 1, 'services' => self::SERVICES],
            'app-update' => ['name' => 'demo', 'updated' => ['web'], 'services' => self::SERVICES],
        ]);
        $patch = [['service' => 'web', 'image' => 'nginx:1', 'state' => 'update', 'version' => '1.27.0', 'latest' => '1.27.1', 'digest' => 'sha256:'.str_repeat('b', 64)]];
        $major = [['service' => 'web', 'image' => 'nginx:1', 'state' => 'update', 'version' => '1.27.0', 'latest' => '2.0.0', 'digest' => 'sha256:'.str_repeat('d', 64)]];
        $four = now()->setTimezone((string) config('owpanel.timezone'))->setTime(4, 10);

        // By hand: never.
        $this->project->forceFill(['images' => $patch])->save();
        $this->assertSame(0, ImageUpdate::runDue($this->server->id, $four));

        // Safe: a bug fix, only in its hour.
        $this->project->forceFill(['update_mode' => DockerApp::UPDATE_SAFE])->save();
        $this->assertSame(0, ImageUpdate::runDue($this->server->id, $four->copy()->setTime(5, 10)));
        // A new major version waits for the hand.
        $this->project->forceFill(['images' => $major])->save();
        $this->assertSame(0, ImageUpdate::runDue($this->server->id, $four));
        $this->project->forceFill(['images' => $patch])->save();
        $this->assertSame(1, ImageUpdate::runDue($this->server->id, $four));
        $this->assertSame(['app-backup', 'app-update'], $runner->scripts());
        $update = ServerTask::where('script', ServerScript::AppUpdate->value)->sole();
        $this->assertNull($update->user_id);
        $this->assertDatabaseHas('audit_logs', ['action' => 'app.auto_update']);
        $this->assertSame('1.27.1', $this->project->fresh()->images[0]['version']);

        // The same images are tried once: a failed try waits for newer ones.
        $runner->calls = [];
        $this->project->forceFill(['images' => $patch])->save();
        $this->assertSame(0, ImageUpdate::runDue($this->server->id, $four));
        $this->assertSame([], $runner->scripts());

        // All: also a new major version.
        $this->project->forceFill(['images' => $major, 'update_mode' => DockerApp::UPDATE_ALL])->save();
        $this->assertSame(1, ImageUpdate::runDue($this->server->id, $four));
    }

    public function test_the_rhythm_lets_automatic_updates_wait_a_week_or_a_month(): void
    {
        $this->runner([
            'app-backup' => ['name' => 'demo', 'snapshot' => '1a2b3c4d', 'kind' => 'update', 'bytes' => 10, 'bytes_added' => 1, 'services' => self::SERVICES],
            'app-update' => ['name' => 'demo', 'updated' => ['web'], 'services' => self::SERVICES],
        ]);
        $patch = fn (string $digest): array => [['service' => 'web', 'image' => 'nginx:1', 'state' => 'update', 'version' => '1.27.0', 'latest' => '1.27.1', 'digest' => 'sha256:'.str_repeat($digest, 64)]];
        $four = now()->setTimezone((string) config('owpanel.timezone'))->setTime(4, 10);

        $this->project->forceFill(['images' => $patch('b'), 'update_mode' => DockerApp::UPDATE_SAFE, 'update_rhythm' => DockerApp::RHYTHM_WEEKLY])->save();
        // Never updated: the first one runs.
        $this->assertSame(1, ImageUpdate::runDue($this->server->id, $four));
        $this->project->refresh()->forceFill(['images_updated_at' => $four->copy()->setTime(4, 15)])->save();

        // A new build the next day waits for the week, without a hint.
        $this->project->refresh()->forceFill(['images' => $patch('c')])->save();
        $this->assertSame(0, ImageUpdate::runDue($this->server->id, $four->copy()->addDay()));
        $this->assertSame(0, ImageUpdate::runDue($this->server->id, $four->copy()->addDays(6)));
        $this->assertSame(1, ImageUpdate::runDue($this->server->id, $four->copy()->addDays(7)));

        // Monthly: a month after the last update.
        // The update above set the time to now; start from 4:15 again.
        $this->project->refresh()->forceFill(['images' => $patch('d'), 'update_rhythm' => DockerApp::RHYTHM_MONTHLY, 'images_updated_at' => $four->copy()->setTime(4, 15)])->save();
        $this->assertSame(0, ImageUpdate::runDue($this->server->id, $four->copy()->addDays(20)));
        $this->assertSame(1, ImageUpdate::runDue($this->server->id, $four->copy()->addMonthNoOverflow()));

        // Set on the page; anything else is refused.
        $admin = $this->admin();
        $this->actingAs($admin)->get('/apps/updates')->assertOk()->assertSee('name="rhythms['.$this->project->id.']"', false);
        $this->actingAs($admin)->put('/apps/updates/modes', ['modes' => [$this->project->id => 'safe'], 'rhythms' => [$this->project->id => 'weekly']])->assertRedirect('/apps/updates');
        $this->assertSame('weekly', $this->project->fresh()->update_rhythm);
        $this->assertDatabaseHas('audit_logs', ['action' => 'app.update_rhythm']);
        // Empty takes the rhythm for all projects again.
        $this->actingAs($admin)->put('/apps/updates/modes', ['modes' => [$this->project->id => 'safe'], 'rhythms' => [$this->project->id => '']])->assertRedirect('/apps/updates');
        $this->assertNull($this->project->fresh()->update_rhythm);
        $this->assertSame('daily', $this->project->fresh()->updateRhythm());
        Setting::put(Setting::APP_UPDATE_RHYTHM, 'monthly');
        $this->assertSame('monthly', $this->project->fresh()->updateRhythm());
        $this->actingAs($admin)->put('/apps/updates/modes', ['modes' => [$this->project->id => 'safe'], 'rhythms' => [$this->project->id => 'weekly']])->assertRedirect('/apps/updates');
        $this->actingAs($admin)->put('/apps/updates/modes', ['modes' => [$this->project->id => 'safe'], 'rhythms' => [$this->project->id => 'hourly']])->assertSessionHasErrors('rhythms.'.$this->project->id);
        $customer = User::factory()->create();
        $this->actingAs($customer)->put('/apps/updates/modes', ['modes' => [$this->project->id => 'safe'], 'rhythms' => [$this->project->id => 'daily']])->assertForbidden();
        $this->assertSame('weekly', $this->project->fresh()->update_rhythm);
    }
}
