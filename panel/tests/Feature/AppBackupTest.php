<?php

namespace Tests\Feature;

use App\Enums\ServerScript;
use App\Enums\TaskStatus;
use App\Livewire\AppBackupList;
use App\Livewire\OrphanAppBackups;
use App\Models\DockerApp;
use App\Models\Server;
use App\Models\ServerTask;
use App\Models\User;
use App\Notify\AlertChecker;
use App\Servers\ScriptCall;
use App\Servers\ScriptRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Fakes\ScriptedRunner;
use Tests\TestCase;

/**
 * Backups of Docker apps (E-233).
 */
class AppBackupTest extends TestCase
{
    use RefreshDatabase;

    private Server $server;

    private DockerApp $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->server = Server::factory()->application()->create([
            'name' => 'app1', 'backup_box_id' => 42, 'backup_box_name' => 'box1', 'backup_host' => 'u1.your-storagebox.de', 'backup_ready' => true,
        ]);
        $this->project = DockerApp::factory()->create(['server_id' => $this->server->id, 'name' => 'demo', 'status' => DockerApp::STATUS_RUNNING]);
    }

    private function admin(): User
    {
        return User::factory()->admin()->withTwoFactor()->create();
    }

    private function runner(array $answers = []): ScriptedRunner
    {
        $runner = new ScriptedRunner($answers);
        $this->app->instance(ScriptRunner::class, $runner);

        return $runner;
    }

    public function test_apps_are_backed_up_on_the_schedule_of_their_server(): void
    {
        $this->runner(['app-backup' => ['name' => 'demo', 'snapshot' => '1a2b3c4d', 'kind' => 'schedule', 'bytes' => 10, 'bytes_added' => 1, 'services' => []]]);
        config(['owpanel.timezone' => 'Europe/Berlin']);
        $live = DockerApp::factory()->create(['server_id' => $this->server->id, 'name' => 'live', 'status' => DockerApp::STATUS_RUNNING, 'backup_stop' => false]);
        DockerApp::factory()->create(['server_id' => $this->server->id, 'name' => 'off', 'status' => DockerApp::STATUS_RUNNING, 'backup_enabled' => false]);

        $this->travelTo(now('Europe/Berlin')->setTime(2, 31));
        $this->artisan('owpanel:backups')->assertSuccessful();
        $this->artisan('owpanel:backups')->assertSuccessful();

        $tasks = ServerTask::where('script', ServerScript::AppBackup->value)->get()->keyBy('app_id');
        $this->assertCount(2, $tasks);
        $this->assertSame(['--name', 'demo', '--keep-daily', '7', '--keep-weekly', '4', '--keep-monthly', '6'], $tasks[$this->project->id]->arguments);
        $this->assertSame(['--name', 'live', '--live', '--keep-daily', '7', '--keep-weekly', '4', '--keep-monthly', '6'], $tasks[$live->id]->arguments);
        $this->assertSame(0, ServerTask::where('script', ServerScript::SiteBackup->value)->count());

        // A failed scheduled backup names the app, and the app stays as it is.
        $tasks[$this->project->id]->forceFill(['status' => TaskStatus::Failed, 'finished_at' => now(), 'error' => 'backup_failed'])->save();
        $this->project->taskFinished($tasks[$this->project->id]->fresh());
        $this->assertSame(DockerApp::STATUS_RUNNING, $this->project->fresh()->status);
        $method = new \ReflectionMethod(AlertChecker::class, 'failedBackups');
        $this->assertSame(['demo'], $method->invoke(app(AlertChecker::class), $this->server->fresh()));
    }

    public function test_an_app_is_backed_up_by_hand_listed_and_restored(): void
    {
        $runner = $this->runner([
            'app-backup' => ['name' => 'demo', 'snapshot' => '1a2b3c4d', 'kind' => 'manual', 'bytes' => 10, 'bytes_added' => 1, 'services' => []],
            'app-backups' => ['snapshots' => [
                ['id' => '85f2cfc3', 'time' => '2026-12-08T02:30:00+01:00', 'kind' => 'schedule', 'size' => 5368709120],
                ['id' => 'a91b9397', 'time' => '2026-12-07T10:43:27+01:00', 'kind' => 'manual', 'size' => null],
            ]],
            'app-restore' => ['name' => 'demo', 'snapshot' => '85f2cfc3', 'services' => []],
        ]);
        $admin = $this->admin();

        $this->actingAs($admin)->get("/apps/{$this->project->id}/backups")->assertOk()
            ->assertSee(__('apps.backups.now'))->assertSee('data-ow-task="app-backup"', false);
        $this->actingAs($admin)->get("/apps/{$this->project->id}")->assertSee(route('apps.backups', $this->project));

        $this->actingAs($admin)->post("/apps/{$this->project->id}/backups")->assertRedirect(route('apps.backups', $this->project))
            ->assertSessionHas('status', __('apps.backups.started'));
        $this->assertSame(['--name', 'demo', '--manual'], $runner->calls[0]->arguments);
        $this->assertDatabaseHas('audit_logs', ['action' => 'app.backup']);

        Livewire::withoutLazyLoading()->actingAs($admin)->test(AppBackupList::class, ['app' => $this->project])
            ->assertSee('85f2cfc3')->assertSee('a91b9397')->assertSee(__('backups.kinds.manual'));
        $this->assertContains('app-backups', $runner->scripts());

        $this->actingAs($admin)->post("/apps/{$this->project->id}/backups/restore", ['snapshot' => '85f2cfc3'])
            ->assertSessionHas('status', __('apps.backups.restore_started'));
        $restore = ServerTask::where('script', ServerScript::AppRestore->value)->sole();
        $this->assertSame(['--name', 'demo', '--snapshot', '85f2cfc3'], $restore->arguments);
        $this->assertSame($this->project->id, $restore->app_id);
        $this->actingAs($admin)->post("/apps/{$this->project->id}/backups/restore", ['snapshot' => 'x; reboot'])->assertSessionHasErrors('snapshot');

        // Not while a task of the app runs.
        ServerTask::factory()->running()->create(['server_id' => $this->server->id, 'app_id' => $this->project->id, 'script' => ServerScript::AppControl]);
        $this->actingAs($admin)->post("/apps/{$this->project->id}/backups")->assertSessionHas('error', __('apps.busy'));
    }

    public function test_one_backup_of_an_app_is_deleted(): void
    {
        $runner = $this->runner([
            'app-backup-delete' => ['name' => 'demo', 'deleted' => 1],
            'app-backups' => ['snapshots' => [['id' => '85f2cfc3', 'time' => '2026-12-08T02:30:00+01:00', 'kind' => 'update', 'size' => 10]]],
        ]);
        $admin = $this->admin();

        Livewire::withoutLazyLoading()->actingAs($admin)->test(AppBackupList::class, ['app' => $this->project])
            ->assertSee(route('apps.backups.destroy', $this->project))->assertSee(__('backups.kinds.update'));

        $this->actingAs($admin)->delete("/apps/{$this->project->id}/backups", ['snapshot' => '85f2cfc3'])
            ->assertRedirect(route('apps.backups', $this->project))
            ->assertSessionHas('status', __('apps.backups.delete_started'));
        $task = ServerTask::where('script', ServerScript::AppBackupDelete->value)->sole();
        $this->assertSame(['--name', 'demo', '--snapshot', '85f2cfc3'], $task->arguments);
        $this->assertSame($this->project->id, $task->app_id);
        $this->assertDatabaseHas('audit_logs', ['action' => 'app.backup_deleted']);
        $this->assertNotNull($this->project->fresh());

        $this->actingAs($admin)->delete("/apps/{$this->project->id}/backups", ['snapshot' => '../x'])->assertSessionHasErrors('snapshot');
        $this->actingAs(User::factory()->create())->delete("/apps/{$this->project->id}/backups", ['snapshot' => '85f2cfc3'])->assertForbidden();
        $this->assertSame(1, ServerTask::where('script', ServerScript::AppBackupDelete->value)->count());
        $this->assertContains('app-backup-delete', $runner->scripts());
    }

    public function test_settings_and_a_server_without_backup_target(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->put("/apps/{$this->project->id}/backups/settings", ['backup_enabled' => '0', 'backup_stop' => '0'])
            ->assertSessionHas('status', __('apps.backups.saved'));
        $this->project->refresh();
        $this->assertFalse($this->project->backup_enabled);
        $this->assertFalse($this->project->backup_stop);

        $this->server->forceFill(['backup_ready' => false])->save();
        $this->actingAs($admin)->get("/apps/{$this->project->id}/backups")->assertOk()->assertSee(__('apps.backups.not_ready'))->assertDontSee(__('apps.backups.now'));
        $this->actingAs($admin)->post("/apps/{$this->project->id}/backups")->assertSessionHas('error', __('apps.backups.not_ready'));
        $this->assertSame(0, ServerTask::count());
    }

    public function test_the_server_page_lists_the_apps_and_backs_up_all(): void
    {
        $this->runner(['app-backup' => ['name' => 'demo', 'snapshot' => '1a2b3c4d', 'kind' => 'manual', 'bytes' => 10, 'bytes_added' => 1, 'services' => []]]);
        $admin = $this->admin();
        $this->actingAs($admin)->get("/servers/{$this->server->id}/backups")->assertOk()
            ->assertSee(route('apps.orphans'))->assertDontSee(__('server_backups.orphans.title'))
            ->assertSee('data-ow-task="app-backup"', false)->assertDontSee(__('server_backups.sites'));

        $this->actingAs($admin)->post("/servers/{$this->server->id}/backups/all")
            ->assertSessionHas('status', trans_choice('server_backups.backup_all.started_apps', 1, ['count' => 1]));
        $this->assertSame(['--name', 'demo', '--manual'], ServerTask::where('script', ServerScript::AppBackup->value)->sole()->arguments);
    }

    public function test_backups_without_a_project_are_listed_and_deleted(): void
    {
        $runner = $this->runner([
            'app-backups' => ['apps' => [
                ['name' => 'demo', 'count' => 3, 'latest' => '2026-12-08T02:30:00Z'],
                ['name' => 'old', 'count' => 2, 'latest' => '2026-11-30T02:30:00Z'],
            ]],
            'app-backup-delete' => ['name' => 'old', 'deleted' => 2],
        ]);
        $admin = $this->admin();
        $this->actingAs($admin)->get('/apps/backups')->assertOk()->assertSee(__('server_backups.orphans.title'));

        Livewire::withoutLazyLoading()->actingAs($admin)->test(OrphanAppBackups::class, ['server' => $this->server])
            ->assertSee('old')->assertDontSee('>demo<', false);
        $this->assertSame(['--all'], $runner->calls[0]->arguments);

        $this->actingAs($admin)->delete("/servers/{$this->server->id}/backups/apps", ['name' => 'old', 'confirm' => 'olt'])->assertSessionHasErrors('confirm');
        $this->actingAs($admin)->delete("/servers/{$this->server->id}/backups/apps", ['name' => 'demo', 'confirm' => 'demo'])
            ->assertSessionHas('error', __('server_backups.orphans.exists'));
        $this->actingAs($admin)->delete("/servers/{$this->server->id}/backups/apps", ['name' => 'old', 'confirm' => 'old'])
            ->assertSessionHas('status', __('server_backups.orphans.started', ['name' => 'old']));
        $this->assertSame(['--name', 'old'], ServerTask::where('script', ServerScript::AppBackupDelete->value)->sole()->arguments);
        $this->assertDatabaseHas('audit_logs', ['action' => 'app.backups_deleted']);

        $customer = User::factory()->create();
        $this->actingAs($customer)->delete("/servers/{$this->server->id}/backups/apps", ['name' => 'old', 'confirm' => 'old'])->assertForbidden();
        Livewire::withoutLazyLoading()->actingAs($customer)->test(OrphanAppBackups::class, ['server' => $this->server])->assertForbidden();
    }

    public function test_a_gone_app_is_brought_back_and_taken_over(): void
    {
        $runner = $this->runner([
            'app-backups' => ['apps' => [['name' => 'old', 'count' => 2, 'latest' => '2026-11-30T02:30:00Z']]],
            'app-recover' => ['name' => 'old', 'snapshot' => '1a2b3c4d', 'data_bytes' => 2048],
            'app-read' => ['name' => 'old', 'exists' => true, 'compose' => "services:\n  web:\n    image: nginx\n", 'env' => "A=b\n", 'data_bytes' => 2048, 'containers' => 0],
        ]);
        $admin = $this->admin();

        Livewire::withoutLazyLoading()->actingAs($admin)->test(OrphanAppBackups::class, ['server' => $this->server])
            ->assertSee(__('server_backups.orphans.recover'))->assertDontSee(__('server_backups.orphans.adopt'));

        $this->actingAs($admin)->post("/servers/{$this->server->id}/backups/apps/recover", ['name' => 'old'])
            ->assertSessionHas('status', __('server_backups.orphans.recover_started', ['name' => 'old']));
        $task = ServerTask::where('script', ServerScript::AppRecover->value)->sole();
        $this->assertSame(['--name', 'old'], $task->arguments);
        $this->assertSame(TaskStatus::Succeeded, $task->status);

        // Done: the directory is there, "Take over" leads into the form of
        // a new project, filled.
        $runner->answers['app-backups'] = ['apps' => [['name' => 'old', 'count' => 2, 'latest' => '2026-11-30T02:30:00Z', 'directory' => true]]];
        Livewire::withoutLazyLoading()->actingAs($admin)->test(OrphanAppBackups::class, ['server' => $this->server])
            ->assertSee(__('server_backups.orphans.adopt'))->assertSee(__('server_backups.orphans.delete'))->assertSeeHtml('action="'.route('apps.adopt').'"');
        $this->actingAs($admin)->post('/apps/adopt', ['name' => 'old', 'server' => $this->server->id])
            ->assertRedirect(route('apps.create'))->assertSessionHasInput('compose', "services:\n  web:\n    image: nginx\n");

        // Never for an app that exists.
        $this->actingAs($admin)->post("/servers/{$this->server->id}/backups/apps/recover", ['name' => 'demo'])
            ->assertSessionHas('error', __('server_backups.orphans.exists'));
        $this->assertSame(1, ServerTask::where('script', ServerScript::AppRecover->value)->count());

        $this->actingAs(User::factory()->create())->post("/servers/{$this->server->id}/backups/apps/recover", ['name' => 'old'])->assertForbidden();
    }

    public function test_backups_without_a_project_of_all_servers_at_one_place(): void
    {
        $other = Server::factory()->application()->create(['name' => 'app2']);
        $admin = $this->admin();
        $this->actingAs($admin)->get('/apps')->assertOk()->assertSee(route('apps.orphans'));
        $this->actingAs($admin)->get('/apps/backups')->assertOk()
            ->assertSee(__('server_backups.apps.title'))->assertSee(__('server_backups.orphans.title'))->assertSee('app1')->assertSee('app2')
            ->assertSee(route('apps.backups', $this->project))
            ->assertSee(__('apps.backups.setup', ['server' => $other->display_name]));
        $this->actingAs(User::factory()->create())->get('/apps/backups')->assertForbidden();
    }

    public function test_removing_an_app_can_delete_its_backups_afterwards(): void
    {
        $this->runner([
            'app-control' => ['name' => 'demo', 'removed' => true, 'kept_data' => false],
            'app-backup-delete' => ['name' => 'demo', 'deleted' => 4],
        ]);
        $admin = $this->admin();
        $this->actingAs($admin)->get("/apps/{$this->project->id}/delete")->assertSee(__('apps.remove.delete_backups'));

        $this->actingAs($admin)->delete("/apps/{$this->project->id}", ['confirm' => 'demo', 'delete_backups' => '1'])->assertRedirect(route('apps.index'));
        $remove = ServerTask::where('script', ServerScript::AppControl->value)->sole();
        $delete = ServerTask::where('script', ServerScript::AppBackupDelete->value)->sole();
        $this->assertSame(['--name', 'demo'], $delete->arguments);
        $this->assertSame($remove->id, $delete->after_task_id);
        $this->assertSame(TaskStatus::Succeeded, $delete->fresh()->status);
        $this->assertNull(DockerApp::find($this->project->id));
    }

    public function test_customers_reach_no_backups_of_apps(): void
    {
        $customer = User::factory()->create();
        $this->actingAs($customer)->get("/apps/{$this->project->id}/backups")->assertForbidden();
        $this->actingAs($customer)->post("/apps/{$this->project->id}/backups")->assertForbidden();
        $this->actingAs($customer)->post("/apps/{$this->project->id}/backups/restore", ['snapshot' => '85f2cfc3'])->assertForbidden();
        $this->actingAs($customer)->put("/apps/{$this->project->id}/backups/settings", ['backup_enabled' => '0'])->assertForbidden();
        Livewire::withoutLazyLoading()->actingAs($customer)->test(AppBackupList::class, ['app' => $this->project])->assertForbidden();
        $this->assertSame(0, ServerTask::count());
    }

    public function test_the_script_calls_check_their_arguments(): void
    {
        $this->assertSame(['--name', 'demo', '--keep-hourly', '24', '--keep-daily', '7', '--keep-weekly', '4', '--keep-monthly', '6'],
            ScriptCall::appBackup('demo', false, false, ['hourly' => 24, 'daily' => 7, 'weekly' => 4, 'monthly' => 6])->arguments);
        $this->assertSame(['--name', 'demo'], ScriptCall::appBackups('demo')->arguments);
        $this->assertTrue(ServerScript::AppBackup->runsWhenOutdated());
        $this->assertFalse(ServerScript::AppRestore->runsWhenOutdated());
        $this->assertTrue(ServerScript::AppRestore->runsOnApplication());
        $this->expectException(\InvalidArgumentException::class);
        ScriptCall::appRestore('demo', '85f2cfc3; reboot');
    }
}
