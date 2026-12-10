<?php

namespace Tests\Feature;

use App\Enums\ServerScript;
use App\Enums\TaskStatus;
use App\Models\AuditLog;
use App\Models\DockerApp;
use App\Models\Server;
use App\Models\ServerTask;
use App\Models\User;
use App\Servers\MaintenanceCheck;
use App\Servers\ScriptCall;
use App\Servers\ScriptRunner;
use App\Servers\ServerRemoval;
use App\Support\Units;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\Fakes\ScriptedRunner;
use Tests\TestCase;

/**
 * Docker apps on application servers (E-222, E-223): only administrators,
 * secrets encrypted and on stdin only, the state follows the scripts.
 */
class DockerAppTest extends TestCase
{
    use RefreshDatabase;

    private const COMPOSE = "services:\n  pocket-id:\n    image: ghcr.io/pocket-id/pocket-id:v1\n    volumes:\n      - ./data:/app/data\n    environment:\n      APP_URL: \${APP_URL}\n";

    private const SERVICES = [['service' => 'pocket-id', 'container' => 'owpanel-pocket-id-pocket-id-1', 'state' => 'running', 'health' => 'healthy', 'image' => 'ghcr.io/pocket-id/pocket-id:v1', 'exit_code' => 0, 'started_at' => '2026-12-06T21:16:05Z']];

    private Server $server;

    protected function setUp(): void
    {
        parent::setUp();
        Server::factory()->panel()->create(['name' => 'gw01', 'checked_at' => now(), 'last_seen_at' => now()]);
        $this->server = Server::factory()->application()->create(['name' => 'app1', 'checked_at' => now(), 'last_seen_at' => now()]);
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

    public function test_an_administrator_adds_an_app_whose_secrets_go_on_stdin_only(): void
    {
        $runner = $this->runner(['app-deploy' => ['name' => 'pocket-id', 'services' => self::SERVICES]]);
        $admin = $this->admin();

        $this->actingAs($admin)->get('/apps')->assertOk()->assertSee(route('apps.create'));
        $this->actingAs($admin)->get('/apps/create')->assertOk()->assertSee('app1');
        $this->actingAs($admin)->post('/apps', [
            'name' => 'pocket-id',
            'server' => $this->server->id,
            'compose' => str_replace("\n", "\r\n", self::COMPOSE),
            'env' => "APP_URL=https://id.example.de\r\nENCRYPTION_KEY=very-secret\r\n",
        ])->assertSessionHasNoErrors();

        $app = DockerApp::sole();
        $this->assertSame(self::COMPOSE, $app->compose);
        $this->assertSame("APP_URL=https://id.example.de\nENCRYPTION_KEY=very-secret\n", $app->env);
        // Encrypted in the database.
        $stored = (string) DB::table('apps')->where('id', $app->id)->value('env');
        $this->assertStringNotContainsString('very-secret', $stored);
        $this->assertSame($app->env, Crypt::decryptString($stored));

        $task = ServerTask::where('app_id', $app->id)->sole();
        $this->assertSame(ServerScript::AppDeploy, $task->script);
        $this->assertSame(['--name', 'pocket-id'], $task->arguments);
        $this->assertSame(['app-deploy'], $runner->scripts());
        $this->assertSame(['compose' => self::COMPOSE, 'env' => $app->env, 'ports' => []], json_decode((string) $runner->calls[0]->stdin, true));
        $this->assertStringNotContainsString('very-secret', (string) $task->fresh()->output);
        $this->assertStringNotContainsString('very-secret', json_encode(AuditLog::all()->toArray()));

        $app->refresh();
        $this->assertSame(DockerApp::STATUS_RUNNING, $app->status);
        $this->assertSame(self::SERVICES, $app->services);
        $this->actingAs($admin)->get("/apps/{$app->id}")->assertOk()
            ->assertSee('pocket-id')->assertSee(__('apps.statuses.running'))->assertSee('healthy')
            ->assertSee(__('apps.show.since'))->assertSee('datetime="2026-12-06T21:16:05+00:00"', false)
            ->assertSee('data-ow-uptime="2026-12-06T21:16:05+00:00"', false)
            ->assertSee(trans_choice('apps.env.count', 2, ['count' => 2]))->assertDontSee('very-secret');
        $this->actingAs($admin)->get('/apps')->assertOk()->assertSeeInOrder([
            __('apps.fields.project'), __('apps.fields.status'), __('apps.fields.since'), __('apps.fields.services'),
            'pocket-id', __('apps.statuses.running'), 'datetime="2026-12-06T21:16:05+00:00"', '<span class="text-success">1</span> von <span class="text-success">1</span>',
            __('apps.fields.usage_total'), __('apps.fields.usage_per_service'), __('apps.fields.server'), 'app1',
        ], false);
    }

    public function test_customers_reach_no_apps(): void
    {
        $this->runner();
        $app = DockerApp::factory()->create(['server_id' => $this->server->id]);
        $customer = User::factory()->create();

        $this->actingAs($customer)->get('/apps')->assertForbidden();
        $this->actingAs($customer)->get('/apps/create')->assertForbidden();
        $this->actingAs($customer)->get("/apps/{$app->id}")->assertForbidden();
        $this->actingAs($customer)->get("/apps/{$app->id}/env")->assertForbidden();
        $this->actingAs($customer)->get("/apps/{$app->id}/logs")->assertForbidden();
        $this->actingAs($customer)->post("/apps/{$app->id}/action", ['action' => 'stop'])->assertForbidden();
        $this->actingAs($customer)->get("/apps/{$app->id}/delete")->assertForbidden();
        $this->actingAs($customer)->delete("/apps/{$app->id}", ['confirm' => $app->name])->assertForbidden();
        $this->actingAs($customer)->post('/apps', ['name' => 'x1', 'server' => $this->server->id, 'compose' => self::COMPOSE])->assertForbidden();
        $this->assertSame(0, ServerTask::count());
    }

    public function test_names_servers_and_variables_are_checked(): void
    {
        $this->runner();
        $web = Server::factory()->create(['name' => 'web2']);
        DockerApp::factory()->create(['server_id' => $this->server->id, 'name' => 'taken']);
        $admin = $this->admin();
        // More tries than the limit of 10 per minute allows.
        $this->withoutMiddleware(ThrottleRequests::class);

        foreach (['Pocket', 'a', '-app', 'app-', 'a--b', 'a_b', '../x', 'taken', str_repeat('a', 33)] as $name) {
            $this->actingAs($admin)->post('/apps', ['name' => $name, 'server' => $this->server->id, 'compose' => self::COMPOSE])->assertSessionHasErrors('name');
        }
        $this->actingAs($admin)->post('/apps', ['name' => 'ok1', 'server' => $web->id, 'compose' => self::COMPOSE])->assertSessionHasErrors('server');
        $this->actingAs($admin)->post('/apps', ['name' => 'ok1', 'server' => $this->server->id, 'compose' => ''])->assertSessionHasErrors('compose');
        $this->actingAs($admin)->post('/apps', ['name' => 'ok1', 'server' => $this->server->id, 'compose' => self::COMPOSE, 'env' => "GOOD=1\nnot a variable"])->assertSessionHasErrors('env');
        $this->assertSame(1, DockerApp::count());
        $this->assertSame(0, ServerTask::count());
    }

    public function test_a_failed_deploy_shows_the_error(): void
    {
        $this->runner();
        $app = DockerApp::factory()->create(['server_id' => $this->server->id, 'name' => 'broken']);

        $this->actingAs($this->admin())->put("/apps/{$app->id}/compose", ['compose' => self::COMPOSE])->assertRedirect(route('apps.show', $app));

        $app->refresh();
        $this->assertSame(DockerApp::STATUS_FAILED, $app->status);
        $this->assertSame('test_failed', $app->error);
        $this->assertDatabaseHas('audit_logs', ['action' => 'app.compose_changed']);
    }

    public function test_the_actions_run_one_at_a_time(): void
    {
        $runner = $this->runner([
            'app-control' => ['name' => 'web', 'services' => [['service' => 'web', 'state' => 'exited', 'health' => '', 'image' => 'nginx:alpine', 'exit_code' => 0]]],
            'app-status' => ['apps' => [['name' => 'web', 'installed' => true, 'services' => self::SERVICES]], 'foreign' => []],
        ]);
        $app = DockerApp::factory()->create(['server_id' => $this->server->id, 'name' => 'web']);
        $admin = $this->admin();

        $this->actingAs($admin)->post("/apps/{$app->id}/action", ['action' => 'stop'])->assertSessionHas('status', __('apps.toast.stop'));
        $this->assertSame(['--name', 'web', '--action', 'stop'], $runner->calls[0]->arguments);
        $this->assertSame(DockerApp::STATUS_STOPPED, $app->fresh()->status);

        $this->actingAs($admin)->post("/apps/{$app->id}/action", ['action' => 'refresh']);
        $this->assertSame(['--name', 'web'], $runner->calls[1]->arguments);
        $this->assertSame(DockerApp::STATUS_RUNNING, $app->fresh()->status);

        $this->actingAs($admin)->post("/apps/{$app->id}/action", ['action' => 'kill'])->assertSessionHasErrors('action');

        // While a task is open, nothing else starts.
        ServerTask::start($this->server, ScriptCall::appStatus('web'), $admin, app: $app)
            ->forceFill(['status' => TaskStatus::Running, 'started_at' => now()])->save();
        $count = ServerTask::count();
        $this->actingAs($admin)->post("/apps/{$app->id}/action", ['action' => 'restart'])->assertSessionHas('error', __('apps.busy'));
        $this->assertSame($count, ServerTask::count());
    }

    public function test_showing_the_variables_is_logged_and_changing_them_deploys(): void
    {
        $runner = $this->runner(['app-deploy' => ['name' => 'web', 'services' => self::SERVICES]]);
        $app = DockerApp::factory()->create(['server_id' => $this->server->id, 'name' => 'web', 'env' => "SECRET=one\n"]);
        $admin = $this->admin();

        $this->actingAs($admin)->get("/apps/{$app->id}")->assertOk()->assertDontSee('SECRET=one');
        $this->actingAs($admin)->get("/apps/{$app->id}/env")->assertOk()->assertSee('SECRET=one');
        $this->assertDatabaseHas('audit_logs', ['action' => 'app.env_viewed']);

        $this->actingAs($admin)->put("/apps/{$app->id}/env", ['env' => "SECRET=two\n"])->assertRedirect(route('apps.show', $app));
        $this->assertSame("SECRET=two\n", $app->fresh()->env);
        $this->assertSame(['compose' => $app->compose, 'env' => "SECRET=two\n", 'ports' => []], json_decode((string) $runner->calls[0]->stdin, true));
        $this->assertStringNotContainsString('two', json_encode(AuditLog::where('action', 'app.env_changed')->sole()->context));
    }

    public function test_removing_an_app_deletes_it_when_the_server_is_done(): void
    {
        $runner = $this->runner(['app-control' => ['name' => 'web', 'removed' => true, 'kept_data' => true]]);
        $app = DockerApp::factory()->create(['server_id' => $this->server->id, 'name' => 'web']);
        $admin = $this->admin();

        // Its own page like "Delete website", in the menu of the project.
        $this->actingAs($admin)->get("/apps/{$app->id}")->assertOk()
            ->assertSee(route('apps.delete', $app))->assertDontSee(__('apps.remove.keep_data'));
        $this->actingAs($admin)->get("/apps/{$app->id}/delete")->assertOk()
            ->assertSee(__('apps.remove.really', ['name' => 'web']))->assertSee(__('apps.remove.keep_data'))
            ->assertSee('action="'.route('apps.destroy', $app).'"', false);
        $this->actingAs($admin)->from("/apps/{$app->id}/delete")->delete("/apps/{$app->id}", ['confirm' => 'wrong'])
            ->assertRedirect("/apps/{$app->id}/delete")->assertSessionHasErrors('confirm');
        $this->assertSame([], $runner->scripts());

        // To the list: the app may be gone before the next page loads.
        $this->actingAs($admin)->delete("/apps/{$app->id}", ['confirm' => 'web', 'keep_data' => '1'])->assertRedirect(route('apps.index'));
        $this->assertSame(['--name', 'web', '--action', 'remove', '--keep-data'], $runner->calls[0]->arguments);
        $this->assertNull(DockerApp::find($app->id));
        $this->assertDatabaseHas('audit_logs', ['action' => 'app.removed']);
        $this->actingAs($admin)->get("/apps/{$app->id}")->assertNotFound();
    }

    public function test_the_delete_page_waits_for_a_running_task(): void
    {
        $this->runner();
        $app = DockerApp::factory()->create(['server_id' => $this->server->id, 'name' => 'web']);
        ServerTask::factory()->running()->create(['server_id' => $this->server->id, 'app_id' => $app->id, 'script' => ServerScript::AppControl]);

        $this->actingAs($this->admin())->get("/apps/{$app->id}/delete")
            ->assertRedirect(route('apps.show', $app))->assertSessionHas('error', __('apps.busy'));
    }

    public function test_app_scripts_run_on_application_servers_only(): void
    {
        $runner = $this->runner(['app-status' => ['apps' => [], 'foreign' => []]]);
        $web = Server::factory()->create(['name' => 'web2']);

        $task = ServerTask::start($web, ScriptCall::appStatus(), $this->admin());
        $this->assertSame(TaskStatus::Failed, $task->fresh()->status);
        $this->assertSame('not_an_application_server', $task->fresh()->error);
        $this->assertSame([], $runner->scripts());
    }

    public function test_the_maintenance_check_reads_the_state_of_the_apps(): void
    {
        $runner = $this->runner([
            'server-updates' => ['pending' => 0, 'security' => 0, 'packages' => [], 'runs' => []],
            'app-status' => ['apps' => [['name' => 'web', 'installed' => true, 'services' => [['service' => 'web', 'state' => 'exited', 'health' => '', 'image' => 'nginx:alpine', 'exit_code' => 137]]]], 'foreign' => []],
        ]);
        $app = DockerApp::factory()->create(['server_id' => $this->server->id, 'name' => 'web']);

        app(MaintenanceCheck::class)->run($this->server);

        // The images are checked at once, as never before (E-237); here the check fails.
        $this->assertSame(['server-updates', 'app-status', 'app-images'], $runner->scripts());
        $app->refresh();
        $this->assertNull($app->images);
        $this->assertSame(DockerApp::STATUS_STOPPED, $app->status);
        $this->assertSame(137, $app->services[0]['exit_code']);
    }

    public function test_the_logs_page_names_the_services(): void
    {
        $this->runner();
        $app = DockerApp::factory()->create(['server_id' => $this->server->id, 'name' => 'web', 'services' => [
            ['service' => 'web', 'state' => 'running', 'health' => '', 'image' => 'nginx:alpine', 'exit_code' => 0],
            ['service' => 'db', 'state' => 'running', 'health' => '', 'image' => 'postgres:17', 'exit_code' => 0],
        ]]);

        $this->actingAs($this->admin())->get("/apps/{$app->id}/logs?log=db&lines=500")->assertOk()
            ->assertSee(__('apps.logs.all'))->assertSee(route('apps.logs', [$app, 'log' => 'web', 'lines' => 500]));
    }

    public function test_a_server_with_apps_cannot_be_removed(): void
    {
        $this->runner();
        DockerApp::factory()->create(['server_id' => $this->server->id, 'name' => 'web']);

        $this->assertSame('apps', ServerRemoval::refusal($this->server));
        $this->actingAs($this->admin())->get("/servers/{$this->server->id}")->assertOk()->assertSee(__('servers.remove.refused.apps'));
    }

    public function test_tasks_of_an_app_lead_back_to_it(): void
    {
        $this->runner(['app-status' => ['apps' => [['name' => 'web', 'installed' => true, 'services' => []]], 'foreign' => []]]);
        $app = DockerApp::factory()->create(['server_id' => $this->server->id, 'name' => 'web']);
        $task = ServerTask::start($this->server, ScriptCall::appStatus('web'), $this->admin(), app: $app);

        $this->assertSame(route('apps.show', $app), $task->backTarget()['url']);
        $this->actingAs($this->admin())->get("/tasks/{$task->id}")->assertOk()->assertSee(__('tasks.back.to', ['name' => 'web']));

        // Once the app is gone, to the list of apps.
        $app->delete();
        $this->assertSame(route('apps.index'), $task->fresh()->backTarget()['url']);
        // Reading the whole server goes back to the server.
        $this->assertSame(route('servers.show', $this->server), ServerTask::start($this->server, ScriptCall::appStatus(), null)->backTarget()['url']);
    }

    public function test_the_app_runs_since_its_longest_running_container(): void
    {
        $app = new DockerApp;
        $app->services = [
            ['service' => 'web', 'state' => 'running', 'health' => '', 'image' => 'x', 'exit_code' => 0, 'started_at' => '2026-12-06T21:16:05Z'],
            ['service' => 'db', 'state' => 'running', 'health' => '', 'image' => 'y', 'exit_code' => 0, 'started_at' => '2026-12-06T20:00:00Z'],
            ['service' => 'old', 'state' => 'exited', 'health' => '', 'image' => 'z', 'exit_code' => 0, 'started_at' => null],
        ];
        $this->assertSame('2026-12-06T20:00:00+00:00', $app->runningSince()?->toIso8601String());

        $since = Carbon::parse('2026-12-06T20:00:00Z');
        $this->assertSame('01:02:03', DockerApp::uptime($since, Carbon::parse('2026-12-06T21:02:03Z')));
        $this->assertSame(__('apps.uptime_days', ['days' => 2, 'time' => '00:00:09']), DockerApp::uptime($since, Carbon::parse('2026-12-08T20:00:09Z')));

        $app->services = [['service' => 'web', 'state' => 'exited', 'health' => '', 'image' => 'x', 'exit_code' => 0, 'started_at' => null]];
        $this->assertNull($app->runningSince());
    }

    public function test_an_existing_directory_is_taken_over_into_the_form(): void
    {
        $runner = $this->runner(['app-read' => ['name' => 'demo', 'exists' => true, 'compose' => self::COMPOSE, 'env' => "APP_URL=https://id.example.de\n", 'data_bytes' => 3145728, 'containers' => 0]]);
        $admin = $this->admin();

        $this->actingAs($admin)->get('/apps/create')->assertOk()->assertSee(__('apps.adopt.button'))->assertSee(__('apps.all'));
        $this->actingAs($admin)->post('/apps/adopt', ['name' => 'demo', 'server' => $this->server->id])
            ->assertRedirect(route('apps.create'))->assertSessionHasNoErrors();
        $this->assertSame(['--name', 'demo'], $runner->calls[0]->arguments);
        $this->assertSame(0, ServerTask::count());
        $this->assertSame(0, DockerApp::count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'app.directory_read']);
        $this->assertStringNotContainsString('id.example.de', json_encode(AuditLog::all()->toArray()));

        // The form shows what was read; creating it then works as always.
        $this->actingAs($admin)->get('/apps/create')->assertOk()
            ->assertSee(__('apps.adopt.loaded', ['name' => 'demo', 'data' => Units::bytes(3145728)]))
            ->assertSee('APP_URL=https://id.example.de')->assertSee('ghcr.io/pocket-id/pocket-id:v1');
    }

    public function test_taking_over_needs_a_directory_and_a_free_name(): void
    {
        $this->runner(['app-read' => ['name' => 'nothing', 'exists' => false]]);
        DockerApp::factory()->create(['server_id' => $this->server->id, 'name' => 'taken']);
        $admin = $this->admin();

        $this->actingAs($admin)->from('/apps/create')->post('/apps/adopt', ['name' => 'nothing', 'server' => $this->server->id])
            ->assertRedirect('/apps/create')->assertSessionHasErrors(['name' => __('apps.adopt.missing', ['name' => 'nothing', 'server' => $this->server->display_name])]);
        $this->actingAs($admin)->post('/apps/adopt', ['name' => 'taken', 'server' => $this->server->id])->assertSessionHasErrors('name');
        $this->actingAs(User::factory()->create())->post('/apps/adopt', ['name' => 'nothing', 'server' => $this->server->id])->assertForbidden();
        $this->assertDatabaseMissing('audit_logs', ['action' => 'app.directory_read']);
    }

    public function test_a_single_container_is_started_stopped_or_restarted(): void
    {
        $runner = $this->runner([
            'app-control' => ['name' => 'web', 'service' => 'pocket-id', 'services' => self::SERVICES],
        ]);
        $app = DockerApp::factory()->create(['server_id' => $this->server->id, 'name' => 'web', 'services' => self::SERVICES, 'status' => DockerApp::STATUS_RUNNING]);
        $admin = $this->admin();

        // A button per container on the page.
        $this->actingAs($admin)->get("/apps/{$app->id}")->assertOk()
            ->assertSee(__('apps.service_title.restart', ['service' => 'pocket-id']))
            ->assertSee(__('apps.service_title.stop', ['service' => 'pocket-id']));

        $this->actingAs($admin)->post("/apps/{$app->id}/action", ['action' => 'restart', 'service' => 'pocket-id'])
            ->assertSessionHas('status', __('apps.service_toast.restart', ['service' => 'pocket-id']));
        $this->assertSame(['--name', 'web', '--action', 'restart', '--service', 'pocket-id'], $runner->calls[0]->arguments);
        $this->assertSame(DockerApp::STATUS_RUNNING, $app->fresh()->status);
        $this->assertDatabaseHas('audit_logs', ['action' => 'app.restart']);

        // Only services the app has, and not for refresh or deploy.
        $this->actingAs($admin)->post("/apps/{$app->id}/action", ['action' => 'stop', 'service' => 'other'])->assertSessionHasErrors('service');
        $this->actingAs($admin)->post("/apps/{$app->id}/action", ['action' => 'refresh', 'service' => 'pocket-id'])->assertSessionHasErrors('service');
        $this->assertCount(1, $runner->calls);

        // Customers cannot.
        $customer = User::factory()->create();
        $this->actingAs($customer)->post("/apps/{$app->id}/action", ['action' => 'stop', 'service' => 'pocket-id'])->assertForbidden();
    }

    public function test_script_calls_check_their_arguments(): void
    {
        $this->assertSame(['--name', 'pocket-id', '--service', 'db', '--lines', '200'], ScriptCall::appLogs('pocket-id', 'db', 200)->arguments);
        foreach ([fn () => ScriptCall::appDeploy('../x'), fn () => ScriptCall::appControl('web', 'kill'), fn () => ScriptCall::appControl('web', 'stop', true), fn () => ScriptCall::appLogs('web', 'a b', 10), fn () => ScriptCall::appControl('web', 'remove', service: 'db'), fn () => ScriptCall::appControl('web', 'stop', service: '../x')] as $call) {
            try {
                $call();
                $this->fail('accepted');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_own_container_names_are_shown_instead_of_the_service(): void
    {
        $this->runner();
        $app = DockerApp::factory()->create(['server_id' => $this->server->id, 'name' => 'mailarchiv', 'services' => [
            ['service' => 'postgres', 'container' => 'mailarchiv-db', 'state' => 'running', 'health' => 'healthy', 'image' => 'postgres:17', 'exit_code' => 0, 'started_at' => null],
            ['service' => 'web', 'container' => 'owpanel-mailarchiv-web-1', 'state' => 'running', 'health' => '', 'image' => 'nginx', 'exit_code' => 0, 'started_at' => null],
        ]]);

        $this->assertSame('mailarchiv-db', $app->serviceLabel($app->services[0]));
        $this->assertSame('web', $app->serviceLabel($app->services[1]));
        $this->assertSame('mailarchiv-db', $app->serviceLabelOf('postgres'));
        $this->assertSame('other', $app->serviceLabelOf('other'));
        $this->actingAs($this->admin())->get("/apps/{$app->id}")->assertOk()
            ->assertSeeInOrder(['mailarchiv-db', 'postgres'])->assertDontSee('owpanel-mailarchiv-web-1');
        $this->assertSame('', DockerApp::parseServices([['service' => 'x', 'container' => 'a b']])[0]['container']);
    }

    public function test_containers_stopped_on_purpose_leave_the_count_until_they_run(): void
    {
        $this->runner();
        $service = fn (string $name, string $state): array => ['service' => $name, 'container' => '', 'state' => $state, 'health' => '', 'image' => 'x', 'exit_code' => 0, 'started_at' => null];
        $app = DockerApp::factory()->create(['server_id' => $this->server->id, 'name' => 'tools', 'stopped_services' => ['report', 'export'],
            'services' => [$service('web', 'running'), $service('report', 'exited'), $service('export', 'running')]]);

        // report is stopped on purpose and left out; export runs although stopped once, so it counts (E-246).
        $this->assertSame([2, 2], $app->runningCount());
        $this->assertFalse($app->stoppedOnPurpose());
        $this->actingAs($this->admin())->get('/apps')->assertOk()->assertSee('text-success', false);

        $app->forceFill(['stopped_services' => ['web', 'report', 'export'], 'services' => [$service('web', 'exited'), $service('report', 'exited'), $service('export', 'exited')]])->save();
        $this->assertSame([0, 0], $app->runningCount());
        $this->assertTrue($app->stoppedOnPurpose());
        $this->actingAs($this->admin())->get('/apps')->assertOk()->assertSee(__('apps.statuses.stopped'));

        // Without the list, a stopped container still counts as missing.
        $app->forceFill(['stopped_services' => []])->save();
        $this->assertSame([0, 3], $app->runningCount());
    }

    public function test_a_project_can_be_set_up_without_starting(): void
    {
        $created = [['service' => 'pocket-id', 'container' => '', 'state' => 'created', 'health' => '', 'image' => 'x', 'exit_code' => 0, 'started_at' => null]];
        $runner = $this->runner(['app-deploy' => ['name' => 'pocket-id', 'started' => false, 'services' => $created]]);
        $admin = $this->admin();

        $this->actingAs($admin)->get('/apps/create')->assertSee(__('apps.create.no_start'));
        $this->actingAs($admin)->post('/apps', ['name' => 'pocket-id', 'server' => $this->server->id, 'compose' => self::COMPOSE, 'no_start' => '1'])
            ->assertSessionHasNoErrors()->assertSessionHas('status', __('apps.toast.created_stopped', ['name' => 'pocket-id']));

        $this->assertSame(['--name', 'pocket-id', '--no-start'], $runner->calls[0]->arguments);
        $app = DockerApp::sole();
        // Stopped on purpose (E-246): no alarm, "stopped" in the list.
        $this->assertSame(DockerApp::STATUS_STOPPED, $app->status);
        $this->assertSame(['pocket-id'], $app->stopped_services);
        $this->assertSame([], $app->servicesDown());
        $this->assertTrue($app->stoppedOnPurpose());

        // Without the tick it starts as before.
        $this->actingAs($admin)->post('/apps', ['name' => 'other', 'server' => $this->server->id, 'compose' => self::COMPOSE, 'no_start' => '0']);
        $this->assertSame(['--name', 'other'], $runner->calls[1]->arguments);
    }

    public function test_the_server_page_leaves_containers_stopped_on_purpose_out(): void
    {
        $this->runner();
        $service = fn (string $name, string $state): array => ['service' => $name, 'container' => '', 'state' => $state, 'health' => '', 'image' => 'x', 'exit_code' => 0, 'started_at' => null];
        $this->server->forceFill(['docker' => ['version' => '29.1.0', 'containers' => 5, 'running' => 2]])->save();
        DockerApp::factory()->create(['server_id' => $this->server->id, 'name' => 'mail', 'services' => [$service('app', 'running'), $service('db', 'running')]]);
        $tools = DockerApp::factory()->create(['server_id' => $this->server->id, 'name' => 'tools', 'stopped_services' => ['app', 'db', 'web'],
            'services' => [$service('app', 'created'), $service('db', 'created'), $service('web', 'created')]]);

        // Three containers of an app stopped on purpose (E-248).
        $this->assertSame([2, 2], $this->server->fresh()->dockerCount());
        $this->actingAs($this->admin())->get("/servers/{$this->server->id}")->assertOk()->assertSee('text-success', false);

        $tools->forceFill(['stopped_services' => []])->save();
        $this->assertSame([2, 5], $this->server->fresh()->dockerCount());

        $this->server->forceFill(['docker' => ['version' => '29.1.0', 'containers' => 0, 'running' => 0]])->save();
        $this->actingAs($this->admin())->get("/servers/{$this->server->id}")->assertSee(__('servers.system.docker_none'));
    }
}
