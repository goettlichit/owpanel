<?php

namespace Tests\Feature;

use App\Console\Commands\CheckServers;
use App\Enums\ServerScript;
use App\Enums\TaskStatus;
use App\Firewall\Blocklists;
use App\Livewire\MailcowBackupList;
use App\Livewire\MailcowChecked;
use App\Models\AuditLog;
use App\Models\Server;
use App\Models\ServerJoinToken;
use App\Models\ServerTask;
use App\Models\Site;
use App\Models\User;
use App\Notify\AlertChecker;
use App\Notify\Notifier;
use App\Servers\MaintenanceCheck;
use App\Servers\ScriptCall;
use App\Servers\ScriptResult;
use App\Servers\ScriptRunner;
use App\Servers\StatusCheck;
use App\Servers\TaskOutput;
use App\Sites\SiteMove;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Fakes\ScriptedRunner;
use Tests\TestCase;

/**
 * Servers the panel only watches, such as a Mailcow VM (E-189, E-215,
 * E-216).
 */
class ServerObservedTest extends TestCase
{
    use RefreshDatabase;

    private const HOST_KEY = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIGqU+M1LdWzFc5Dk2pm3zjttZTNlymbzE7fmwbY3TCU7';

    private const CERT = "-----BEGIN CERTIFICATE-----\nMIIBpTCCAUugAwIBAgIUeas92\n-----END CERTIFICATE-----\n";

    private const LATEST = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private Server $panel;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        config(['owpanel.version' => '1.3.0']);
        $this->dir = sys_get_temp_dir().'/owpanel-observed-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($this->dir);
        config(['owpanel.release_dir' => $this->dir, 'owpanel.ssh.public_key' => $this->dir.'/panel-ssh.pub']);
        File::put($this->dir.'/owpanel-1.3.0.tar.gz', 'archive');
        File::put($this->dir.'/owpanel-1.3.0.tar.gz.sig', "-----BEGIN SSH SIGNATURE-----\nabc\n-----END SSH SIGNATURE-----\n");
        File::put($this->dir.'/panel-ssh.pub', "ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOe3rYOKp4b8QsHyUJ43Ef/SCOQbiGmFG5N/eCpW0hOp owpanel\n");
        $this->panel = Server::factory()->panel()->create(['name' => 'gw01', 'private_ipv4' => '10.0.0.2', 'checked_at' => now(), 'last_seen_at' => now()]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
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

    private function observed(array $attributes = []): Server
    {
        return Server::factory()->observed()->create($attributes + ['name' => 'mail1', 'checked_at' => now(), 'last_seen_at' => now()]);
    }

    /**
     * @return array<string, string>
     */
    private function registration(array $override = []): array
    {
        return array_merge([
            'hostname' => 'mail.example.de',
            'private_ipv4' => '10.0.0.5',
            'public_ipv4' => '203.0.113.25',
            'public_ipv6' => '2001:db8::25',
            'ssh_port' => '22',
            'host_key' => self::HOST_KEY,
        ], $override);
    }

    /**
     * @return array<string, mixed>
     */
    private static function mailcow(bool $update, string $latest = self::LATEST): array
    {
        return ['dir' => '/opt/mailcow-dockerized', 'branch' => 'master', 'installed' => ['commit' => '0123456789ab', 'date' => '2026-11-04', 'tag' => '2026-11'], 'latest' => $latest, 'update' => $update];
    }

    public function test_a_code_for_an_observed_server_gets_firewall_blocklists_and_backups(): void
    {
        Queue::fake();
        // The gateway shares its blocklists and has backups: a Mailcow server takes both (E-218).
        $this->panel->forceFill(['blocklists_shared' => true, 'backup_box_id' => 42, 'backup_box_name' => 'box1', 'backup_host' => 'u1.your-storagebox.de', 'backup_ready' => true])->save();
        $admin = $this->admin();

        $this->actingAs($admin)->get('/servers/join')->assertOk()->assertSee(__('servers.join.modes.observed'));
        $this->actingAs($admin)->post('/servers/join', ['name' => 'mail1', 'mode' => 'observed', 'backup' => '1'])->assertSessionHasNoErrors();
        $token = ServerJoinToken::sole();
        $this->assertTrue($token->observed());
        $this->assertTrue($token->backup);
        $code = session('join_code');
        $this->actingAs($admin)->get('/servers/join')->assertSee(__('servers.join.observed_after'));

        $info = $this->withToken($code)->get('/join/info')->assertOk();
        $this->assertStringContainsString("mode=observed\n", $info->getContent());

        $this->withToken($code)->post('/join/register', $this->registration())->assertOk();
        $server = Server::where('name', 'mail1')->sole();
        $this->assertTrue($server->observed());
        $this->assertSame('observed', $server->group());
        $this->assertNull($server->backend_cert);
        $this->assertSame(42, $server->backup_box_id);
        $this->assertTrue($server->blocklistSource()?->is($this->panel));
        // The firewall is confirmed like on a website server, then the lists and the backup target follow.
        $this->assertEqualsCanonicalizing([ServerScript::FirewallConfirm->value, ServerScript::ServerBlocklist->value, ServerScript::BackupSetup->value], ServerTask::where('server_id', $server->id)->pluck('script')->map(fn ($script) => $script instanceof ServerScript ? $script->value : $script)->all());
        $this->assertSame('observed', AuditLog::where('action', 'server.joined')->sole()->context['mode'] ?? null);
    }

    public function test_an_observed_server_sends_no_backend_certificate(): void
    {
        $this->runner();
        [, $code] = ServerJoinToken::issue('mail1', $this->admin(), false, Server::MODE_OBSERVED);
        $this->withToken($code)->post('/join/register', $this->registration(['backend_cert' => self::CERT]))->assertStatus(422);
        $this->assertNull(Server::where('name', 'mail1')->first());
    }

    public function test_a_server_keeps_its_kind(): void
    {
        $this->runner();
        $web = Server::factory()->create(['name' => 'web2', 'host' => '10.0.0.3', 'private_ipv4' => '10.0.0.3', 'host_key' => self::HOST_KEY]);
        $admin = $this->admin();

        // Not as a new code for the name of a server of another kind …
        $this->actingAs($admin)->post('/servers/join', ['name' => 'web2', 'mode' => 'observed'])->assertSessionHasErrors('name');
        $this->actingAs($admin)->post('/servers/join', ['name' => 'web2', 'mode' => 'other'])->assertSessionHasErrors('mode');
        $this->assertSame(0, ServerJoinToken::count());
        // … nor with a code made before.
        [, $code] = ServerJoinToken::issue('web2', $admin, false, Server::MODE_OBSERVED);
        $this->withToken($code)->post('/join/register', $this->registration(['private_ipv4' => '10.0.0.3']))->assertStatus(409);
        $this->assertFalse($web->fresh()->observed());

        // The same kind joins again, e.g. after an aborted run.
        $mail = $this->observed(['host' => '10.0.0.5', 'private_ipv4' => '10.0.0.5', 'host_key' => self::HOST_KEY]);
        $this->actingAs($admin)->post('/servers/join', ['name' => 'mail1', 'mode' => 'observed'])->assertSessionHasNoErrors();
        $this->withToken(session('join_code'))->post('/join/register', $this->registration())->assertOk();
        $this->assertTrue($mail->fresh()->observed());
    }

    public function test_reconnecting_an_observed_server_keeps_its_kind(): void
    {
        $server = $this->observed();
        $this->actingAs($this->admin())->post("/servers/{$server->id}/rejoin")->assertRedirect('/servers/join');
        $token = ServerJoinToken::sole();
        $this->assertTrue($token->replace_key);
        $this->assertTrue($token->observed());
        $this->assertFalse($token->backup);
        $this->actingAs($this->admin())->get('/servers/join')->assertSee(__('servers.rejoin.after_observed'));
    }

    public function test_an_observed_server_has_firewall_ssh_dns_and_backups(): void
    {
        $server = $this->observed(['published_ports' => [['tcp', '25'], ['tcp', '443']]]);
        $admin = $this->admin();

        // Host name and reverse DNS matter for a mail server too.
        $this->assertTrue($admin->can('manageDns', $server));
        // Backups are those of Mailcow, without websites (E-218).
        $this->actingAs($admin)->get("/servers/{$server->id}/backups")->assertOk()
            ->assertSee(__('server_backups.mailcow.text'))->assertSee(__('server_backups.mailcow.not_ready'))
            ->assertDontSee(__('server_backups.sites'));
        $this->actingAs(User::factory()->create())->get("/servers/{$server->id}/backups")->assertForbidden();
        $page = $this->actingAs($admin)->get("/servers/{$server->id}")->assertOk()
            ->assertSee(__('servers.groups.observed'))->assertSee(__('servers.remove.text_observed'));
        $page->assertSee(route('servers.firewall', $server));
        $page->assertSee(route('servers.mailcow', $server));
        $page->assertSee(route('servers.backups', $server));
        $this->actingAs($admin)->get("/servers/{$server->id}/firewall")->assertOk()
            ->assertSee(__('firewall.fixed.docker_bridges'))->assertSee(__('firewall.fixed.published'))->assertSee('<code>25</code>', false);
        $this->actingAs($admin)->get("/servers/{$server->id}/updates")->assertOk();
        $this->actingAs($admin)->get("/servers/{$server->id}/snapshots")->assertOk();
        // No tab for nginx; asking for it shows the first log instead.
        $this->actingAs($admin)->get("/servers/{$server->id}/logs?log=nginx")->assertOk()
            ->assertSee('log=fail2ban', false)->assertDontSee('log=nginx&amp;', false);
        $this->actingAs($admin)->get('/servers')->assertOk()->assertSee(__('servers.groups.unmanaged'))->assertSee(__('servers.groups.observed'));
    }

    public function test_an_observed_server_takes_blocklists_but_no_websites_or_moves(): void
    {
        $server = $this->observed();
        $web = Server::factory()->create(['name' => 'web2', 'checked_at' => now(), 'last_seen_at' => now()]);
        $this->panel->forceFill(['blocklists_shared' => true])->save();

        $this->assertEqualsCanonicalizing([$server->id, $web->id], Blocklists::receivers($this->panel)->modelKeys());
        $this->assertTrue($server->blocklistSource()?->is($this->panel));

        $admin = $this->admin();
        $this->actingAs($admin)->get('/sites/create')->assertOk()->assertDontSee('value="'.$server->id.'"', false);
        $this->actingAs($admin)->post('/sites', ['domain' => 'shop.example.de', 'tls' => '0', 'server' => $server->id])
            ->assertSessionHasErrors('server');
        $this->assertSame(0, Site::count());

        $site = Site::factory()->create(['server_id' => $this->panel->id, 'system_user' => 'ow38217', 'domain' => 'shop.example.de']);
        $this->assertSame('observed', SiteMove::refusal($site, $server));
    }

    public function test_scripts_for_websites_do_not_run_on_an_observed_server(): void
    {
        $runner = $this->runner(['site-certificates' => [], 'server-reboot' => []]);
        $server = $this->observed();

        $task = ServerTask::start($server, ScriptCall::siteCertificates(), $this->admin());
        $this->assertSame(TaskStatus::Failed, $task->fresh()->status);
        $this->assertSame('observed_server', $task->fresh()->error);
        $this->assertSame([], $runner->scripts());

        ServerTask::start($server, ScriptCall::serverReboot(), $this->admin());
        $this->assertSame(['server-reboot'], $runner->scripts());
    }

    public function test_the_list_of_scripts_matches_the_server(): void
    {
        $common = (string) file_get_contents(dirname(base_path()).'/server/lib/common.sh');
        $this->assertSame(1, preg_match('/^readonly OWP_OBSERVED_SCRIPTS=\(\n(.*?)\n\)$/ms', $common, $match));
        $server = array_values(array_diff(preg_split('/\s+/', trim($match[1])), ['install', 'setup-agent', 'firewall-rollback']));
        $panel = array_map(fn (ServerScript $script) => $script->value, array_values(array_filter(ServerScript::cases(), fn (ServerScript $script) => $script->runsWhenObserved())));
        sort($server);
        sort($panel);
        $this->assertSame($server, $panel);
    }

    public function test_the_maintenance_check_reads_updates_and_mailcow_only(): void
    {
        $runner = $this->runner([
            'server-updates' => ['pending' => 0, 'security' => 0, 'packages' => [], 'runs' => []],
            'mailcow-update-check' => self::mailcow(true),
        ]);
        $server = $this->observed();

        app(MaintenanceCheck::class)->run($server);

        $this->assertSame(['server-updates', 'mailcow-update-check'], $runner->scripts());
        $server->refresh();
        $this->assertTrue($server->hasMailcow());
        $this->assertSame('2026-11', $server->app_updates['tag']);
        $this->assertSame('/opt/mailcow-dockerized', $server->app_updates['dir']);
        $this->assertTrue($server->app_updates['update']);
        $this->assertNull($server->app_updates_error);

        // Every maintenance check compares again (E-267).
        $server->forceFill(['updates_checked_at' => now()->subHours(2)])->save();
        app(MaintenanceCheck::class)->run($server);
        $this->assertSame(['server-updates', 'mailcow-update-check', 'server-updates', 'mailcow-update-check'], $runner->scripts());

        // Server -> Mailcow shows it; Server -> Updates is Debian only (E-217).
        $this->actingAs($this->admin())->get("/servers/{$server->id}/updates")->assertOk()->assertDontSee(__('servers.updates.mailcow.available'));
        $this->actingAs($this->admin())->get("/servers/{$server->id}/mailcow")->assertOk()
            ->assertSee(__('servers.updates.mailcow.available'))->assertSee('cd /opt/mailcow-dockerized &amp;&amp; ./update.sh', false);
    }

    /**
     * Updated over SSH: "Check now" compares within the minute, without a
     * Debian task, and the page follows (E-267).
     */
    public function test_check_now_compares_mailcow_again(): void
    {
        $runner = $this->runner([
            'server-status' => ['hostname' => 'mail1', 'os' => 'Debian GNU/Linux 13 (trixie)', 'kernel' => '6.12.0', 'uptime' => 86400, 'cpu_cores' => 2, 'cpu' => 5.0, 'load' => [0.1, 0.1, 0.1],
                'memory' => ['total' => 1000, 'used' => 500], 'swap' => ['total' => 0, 'used' => 0], 'disk' => ['total' => 1000, 'used' => 100],
                'network' => ['rx' => 1, 'tx' => 1], 'reboot_required' => false],
            'mailcow-update-check' => self::mailcow(false),
        ]);
        $server = $this->observed([
            'app_updates' => ['app' => 'mailcow', 'commit' => '0123456789ab'] + self::mailcow(true),
            'app_updates_checked_at' => now()->subMinutes(10), 'updates_checked_at' => now()->subMinutes(10),
        ]);
        $admin = $this->admin();

        $this->actingAs($admin)->post("/servers/{$server->id}/mailcow/check")->assertRedirect("/servers/{$server->id}/mailcow");
        $this->assertSame(0, ServerTask::count());
        $this->assertNull($server->fresh()->app_updates_checked_at);
        $page = Livewire::actingAs($admin)->test(MailcowChecked::class, ['server' => $server])->assertSee(__('servers.updates.automatic.checking'));

        $this->assertStringEndsWith(': ok', CheckServers::checkOne($server->id));
        $this->assertSame(['server-status', 'mailcow-update-check'], $runner->scripts());
        $this->assertFalse($server->fresh()->app_updates['update']);
        $this->assertNotNull($server->fresh()->app_updates_checked_at);
        $page->call('$refresh')->assertDontSee(__('servers.updates.automatic.checking'));
        $this->actingAs($admin)->get("/servers/{$server->id}/mailcow")->assertOk()
            ->assertSee(__('servers.updates.mailcow.current'))->assertSee(__('servers.updates.mailcow.latest_included'))
            ->assertDontSee(__('servers.updates.mailcow.available'));

        // Nothing to do in the next minute.
        CheckServers::checkOne($server->id);
        $this->assertSame(['server-status', 'mailcow-update-check', 'server-status'], $runner->scripts());
    }

    public function test_a_check_overtaken_by_an_update_is_repeated(): void
    {
        $server = $this->observed(['app_updates_checked_at' => now()->subHour()]);
        $runner = new class(['mailcow-update-check' => self::mailcow(true)]) extends ScriptedRunner
        {
            public function run(Server $server, ScriptCall $call, callable $onOutput): ScriptResult
            {
                Server::whereKey($server->getKey())->update(['app_updates_checked_at' => null]);

                return parent::run($server, $call, $onOutput);
            }
        };
        $this->app->instance(ScriptRunner::class, $runner);

        app(MaintenanceCheck::class)->checkMailcow($server);

        $this->assertNull($server->fresh()->app_updates_checked_at);
        $this->assertTrue($server->fresh()->app_updates['update']);
    }

    public function test_a_failed_check_does_not_show_an_old_update(): void
    {
        $server = $this->observed([
            'app_updates' => ['app' => 'mailcow', 'commit' => '0123456789ab'] + self::mailcow(true),
            'app_updates_checked_at' => now(), 'app_updates_error' => 'mailcow_unreachable',
        ]);

        $this->actingAs($this->admin())->get("/servers/{$server->id}/mailcow")->assertOk()
            ->assertSee(__('servers.updates.mailcow.unknown'))->assertDontSee(__('servers.updates.mailcow.available'));
    }

    public function test_a_failed_mailcow_check_keeps_the_last_state(): void
    {
        $this->runner(['server-updates' => ['pending' => 0, 'security' => 0, 'packages' => [], 'runs' => []]]);
        $state = ['app' => 'mailcow', 'dir' => '/opt/mailcow-dockerized', 'branch' => 'master', 'commit' => '0123456789ab', 'date' => null, 'tag' => null, 'latest' => self::LATEST, 'update' => false];
        $server = $this->observed(['app_updates' => $state]);

        app(MaintenanceCheck::class)->run($server);

        $server->refresh();
        $this->assertSame($state, $server->app_updates);
        $this->assertSame('test_failed', $server->app_updates_error);
    }

    public function test_a_new_mailcow_state_notifies_once(): void
    {
        $server = $this->observed();
        $server->forceFill(['app_updates' => ['app' => 'mailcow'] + self::mailcow(true)])->save();

        app(AlertChecker::class)->run();
        $first = 'mailcow_update:'.$server->id.':'.substr(self::LATEST, 0, 12);
        $this->assertTrue(Notifier::isOpen($first));

        // A newer state on GitHub: a new message, the old one ends.
        $newer = str_repeat('b', 40);
        $server->forceFill(['app_updates' => ['app' => 'mailcow'] + self::mailcow(true, $newer)])->save();
        app(AlertChecker::class)->run();
        $this->assertFalse(Notifier::isOpen($first));
        $this->assertTrue(Notifier::isOpen('mailcow_update:'.$server->id.':'.substr($newer, 0, 12)));

        // Updated by hand: the alert ends.
        $server->forceFill(['app_updates' => ['app' => 'mailcow'] + self::mailcow(false, $newer)])->save();
        app(AlertChecker::class)->run();
        $this->assertFalse(Notifier::isOpen('mailcow_update:'.$server->id.':'.substr($newer, 0, 12)));
    }

    public function test_an_observed_server_leaves_without_a_gateway_step(): void
    {
        $runner = $this->runner(['server-detach' => ['backups_removed' => 0]]);
        $server = $this->observed();

        $this->actingAs($this->admin())->post("/servers/{$server->id}/remove", ['confirm' => 'mail1', 'backups' => '1'])->assertRedirect('/servers');

        $this->assertSame(['server-detach'], $runner->scripts());
        $this->assertSame([], $runner->calls[0]->arguments);
        $this->assertNull(Server::find($server->id));
        $this->assertSame(0, ServerTask::where('server_id', $this->panel->id)->count());
    }

    public function test_an_observed_server_that_does_not_answer_is_removed_at_once(): void
    {
        $runner = $this->runner();
        $server = $this->observed(['last_seen_at' => now()->subHour()]);

        $this->actingAs($this->admin())->post("/servers/{$server->id}/remove", ['confirm' => 'mail1', 'offline' => '1'])
            ->assertRedirect('/servers')->assertSessionHas('status', __('servers.remove.done', ['name' => 'mail1']));

        $this->assertSame([], $runner->scripts());
        $this->assertNull(Server::find($server->id));
    }

    public function test_the_mailcow_update_runs_as_a_task_that_takes_answers(): void
    {
        Queue::fake();
        $server = $this->observed(['app_updates' => ['app' => 'mailcow', 'dir' => '/opt/mailcow-dockerized', 'branch' => 'master', 'commit' => '0123456789ab', 'date' => null, 'tag' => '2026-11', 'latest' => self::LATEST, 'update' => true]]);
        $admin = $this->admin();

        $this->actingAs($admin)->get("/servers/{$server->id}/mailcow")->assertOk()->assertSee(__('servers.updates.mailcow.run'));
        $response = $this->actingAs($admin)->post("/servers/{$server->id}/updates/mailcow");
        $task = ServerTask::where('server_id', $server->id)->sole();
        $response->assertRedirect(route('tasks.show', $task));
        $this->assertSame(ServerScript::MailcowUpdate, $task->script);
        $this->assertSame(['--run'], $task->arguments);
        // A second click follows the running update.
        $this->actingAs($admin)->post("/servers/{$server->id}/updates/mailcow")->assertRedirect(route('tasks.show', $task));
        $this->assertSame(1, ServerTask::where('server_id', $server->id)->count());

        $task->forceFill(['status' => TaskStatus::Running, 'started_at' => now()])->save();
        $this->actingAs($admin)->get("/tasks/{$task->id}")->assertOk()
            ->assertSee('data-answer-url="'.route('tasks.answer', $task).'"', false)->assertSee('order-first', false)
            // The script sends the token along; without it every answer is refused.
            ->assertSee('data-token="'.csrf_token().'"', false);
    }

    public function test_an_answer_goes_to_the_running_update(): void
    {
        $runner = $this->runner(['mailcow-update' => ['sent' => true]]);
        $server = $this->observed();
        $task = ServerTask::factory()->running()->create(['server_id' => $server->id, 'script' => ServerScript::MailcowUpdate]);
        $admin = $this->admin();

        $url = "/tasks/{$task->id}/answer";
        $this->actingAs($admin)->postJson($url, ['answer' => 'y'])->assertOk()->assertExactJson(['sent' => true]);
        $this->assertSame(['mailcow-update'], $runner->scripts());
        $this->assertSame(['--answer'], $runner->calls[0]->arguments);
        $this->assertSame("y\n", $runner->calls[0]->stdin);
        $this->assertDatabaseHas('audit_logs', ['action' => 'server.mailcow_answer']);

        // Just Enter is an answer too.
        $this->actingAs($admin)->postJson($url, ['answer' => ''])->assertOk();
        $this->assertSame("\n", $runner->calls[1]->stdin);

        // Control characters and long lines are refused; nothing goes out.
        $this->actingAs($admin)->postJson($url, ['answer' => "y\e[A"])->assertJsonValidationErrors('answer');
        $this->actingAs($admin)->postJson($url, ['answer' => str_repeat('y', 201)])->assertJsonValidationErrors('answer');
        $this->actingAs(User::factory()->create())->postJson($url, ['answer' => 'y'])->assertForbidden();
        $this->assertCount(2, $runner->calls);

        // Only to a running Mailcow update.
        $task->forceFill(['status' => TaskStatus::Succeeded])->save();
        $this->actingAs($admin)->postJson($url, ['answer' => 'y'])->assertConflict()->assertJson(['message' => __('tasks.terminal.finished')]);
        $other = ServerTask::factory()->running()->create(['server_id' => $server->id, 'script' => ServerScript::ServerUpgrade]);
        $this->actingAs($admin)->postJson("/tasks/{$other->id}/answer", ['answer' => 'y'])->assertNotFound();
        $this->assertCount(2, $runner->calls);
    }

    public function test_ctrl_c_goes_to_the_running_update(): void
    {
        $runner = $this->runner(['mailcow-update' => ['sent' => true]]);
        $task = ServerTask::factory()->running()->create(['server_id' => $this->observed()->id, 'script' => ServerScript::MailcowUpdate]);

        $this->actingAs($this->admin())->postJson("/tasks/{$task->id}/answer", ['interrupt' => true])->assertOk();
        $this->assertSame(['--interrupt'], $runner->calls[0]->arguments);
        $this->assertNull($runner->calls[0]->stdin);
        $this->assertDatabaseHas('audit_logs', ['action' => 'server.mailcow_interrupt']);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'server.mailcow_answer']);
    }

    public function test_the_terminal_fetches_only_what_is_new(): void
    {
        $server = $this->observed();
        $admin = $this->admin();
        $task = ServerTask::factory()->running()->create(['server_id' => $server->id, 'script' => ServerScript::MailcowUpdate]);
        $output = new TaskOutput($task);

        // Colours and rewritten lines stay; "ü" arrives in two pieces, and
        // the first one waits for the second.
        $output->append("\e[32mPrü\e[0m 10%\r20%\r\ngr\xC3");
        $first = $this->actingAs($admin)->getJson("/tasks/{$task->id}/terminal?from=0")->assertOk()
            ->assertJson(['data' => "\e[32mPrü\e[0m 10%\r20%\r\ngr", 'finished' => false]);
        $output->append("\xBCn? [y/N] ");
        $second = $this->getJson("/tasks/{$task->id}/terminal?from=".$first->json('next'))->assertOk()
            ->assertJson(['data' => 'ün? [y/N] ', 'finished' => false]);
        $task->forceFill(['status' => TaskStatus::Succeeded])->save();
        $this->getJson("/tasks/{$task->id}/terminal?from=".$second->json('next'))->assertOk()->assertJson(['data' => '', 'finished' => true]);

        // A finished one can only be read.
        $this->get("/tasks/{$task->id}")->assertOk()->assertSee('data-ow-terminal', false)->assertDontSee('data-answer-url', false);

        $this->getJson("/tasks/{$task->id}/terminal?from=-1")->assertJsonValidationErrors('from');
        $other = ServerTask::factory()->running()->create(['server_id' => $server->id, 'script' => ServerScript::ServerUpgrade]);
        $this->getJson("/tasks/{$other->id}/terminal?from=0")->assertNotFound();
        $this->actingAs(User::factory()->create())->getJson("/tasks/{$task->id}/terminal?from=0")->assertForbidden();
    }

    public function test_the_question_of_update_sh_shows_at_once(): void
    {
        $server = $this->observed();
        $update = ServerTask::factory()->running()->create(['server_id' => $server->id, 'script' => ServerScript::MailcowUpdate]);
        $other = ServerTask::factory()->running()->create(['server_id' => $server->id, 'script' => ServerScript::ServerUpgrade]);

        // Two pieces within half a second: the second one is the question.
        foreach ([$update, $other] as $task) {
            $output = new TaskOutput($task);
            $output->append("update.sh started\n");
            $output->append('Are you sure? [y/N] ');
        }

        $this->assertSame("update.sh started\nAre you sure? [y/N] ", $update->fresh()->output);
        $this->assertSame("update.sh started\n", $other->fresh()->output);
    }

    public function test_the_firewall_keeps_the_ports_docker_publishes(): void
    {
        $runner = $this->runner(['server-status' => ['hostname' => 'mail.example.de', 'os' => 'Debian GNU/Linux 13', 'kernel' => '6.12', 'uptime' => 100, 'cpu_cores' => 2, 'cpu' => 1.5, 'load' => [0.1, 0.1, 0.1], 'memory' => ['total' => 1, 'used' => 1], 'swap' => ['total' => 0, 'used' => 0], 'disk' => ['total' => 1, 'used' => 1], 'network' => ['rx' => 1, 'tx' => 1, 'interfaces' => []], 'reboot_required' => false, 'sites' => [], 'services' => [], 'published_ports' => [['tcp', '25'], ['udp', '8000-8001'], ['icmp', '1'], ['tcp', '25; rm']]]]);
        $server = $this->observed();

        app(StatusCheck::class)->run($server);

        $this->assertSame([['tcp', '25'], ['udp', '8000-8001']], $server->fresh()->published_ports);
    }

    public function test_the_mailcow_page_is_for_mailcow_servers_only(): void
    {
        $web = Server::factory()->create(['name' => 'web2']);
        $admin = $this->admin();

        $this->actingAs($admin)->get("/servers/{$web->id}/mailcow")->assertNotFound();
        $this->actingAs($admin)->get("/servers/{$web->id}")->assertOk()->assertDontSee(route('servers.mailcow', $web));
        $this->actingAs($admin)->get('/servers/join')->assertOk()->assertSee(__('servers.join.modes.observed'))->assertSee('Mailcow');
    }

    /**
     * A Mailcow server whose backup target is connected (E-218).
     */
    private function backedUp(array $attributes = []): Server
    {
        return $this->observed($attributes + [
            'backup_box_id' => 42, 'backup_box_name' => 'box1', 'backup_host' => 'u1.your-storagebox.de', 'backup_ready' => true,
            'app_updates' => ['app' => 'mailcow', 'dir' => '/opt/mailcow-dockerized', 'branch' => 'master', 'commit' => '0123456789ab', 'date' => null, 'tag' => '2026-11', 'latest' => self::LATEST, 'update' => true],
        ]);
    }

    public function test_mailcow_is_backed_up_by_hand_and_listed(): void
    {
        $runner = $this->runner(['mailcow-backups' => ['snapshots' => [
            ['id' => '85f2cfc3', 'time' => '2026-12-03T02:30:00+01:00', 'kind' => 'schedule', 'size' => 5368709120],
            ['id' => 'a91b9397', 'time' => '2026-12-02T10:43:27+01:00', 'kind' => 'manual', 'size' => null],
        ]]]);
        $server = $this->backedUp();
        $admin = $this->admin();

        $this->actingAs($admin)->get("/servers/{$server->id}/backups")->assertOk()
            ->assertSee('data-ow-task="mailcow-backup"', false)->assertDontSee(__('server_backups.sites'));
        $this->actingAs($admin)->get("/servers/{$server->id}/mailcow")->assertOk()->assertSee(route('servers.backups', $server));

        $this->actingAs($admin)->post("/servers/{$server->id}/backups/all")->assertRedirect(route('servers.backups', $server))
            ->assertSessionHas('status', __('server_backups.mailcow.started'));
        $task = ServerTask::where('server_id', $server->id)->sole();
        $this->assertSame(ServerScript::MailcowBackup, $task->script);
        $this->assertSame(['--manual', '--keep-daily', '7', '--keep-weekly', '4', '--keep-monthly', '6'], $task->arguments);
        $this->assertDatabaseHas('audit_logs', ['action' => 'server.mailcow_backup_started']);

        // One at a time.
        $task->forceFill(['status' => TaskStatus::Running, 'started_at' => now()])->save();
        $this->actingAs($admin)->post("/servers/{$server->id}/backups/all")->assertSessionHas('error', __('server_backups.mailcow.busy'));
        $this->assertSame(1, ServerTask::where('server_id', $server->id)->count());

        Livewire::withoutLazyLoading()->actingAs($admin)->test(MailcowBackupList::class, ['server' => $server])
            ->assertSee('85f2cfc3')->assertSee('a91b9397')->assertSee(__('backups.kinds.manual'))
            ->assertSee(route('servers.backups.mailcow.restore', [$server, '85f2cfc3']));
        $this->assertContains('mailcow-backups', $runner->scripts());
        Livewire::withoutLazyLoading()->actingAs(User::factory()->create())->test(MailcowBackupList::class, ['server' => $server])->assertForbidden();
    }

    public function test_a_mailcow_restore_runs_as_a_task_that_takes_answers(): void
    {
        Queue::fake();
        // More clicks than the rate limit of these buttons allows in a minute.
        $this->withoutMiddleware(ThrottleRequests::class);
        $server = $this->backedUp();
        $admin = $this->admin();

        // Only with the confirmation, only for Mailcow servers, only for customers' admins.
        $this->actingAs($admin)->post("/servers/{$server->id}/backups/mailcow/85f2cfc3/restore")->assertSessionHasErrors('confirm');
        $this->actingAs(User::factory()->create())->post("/servers/{$server->id}/backups/mailcow/85f2cfc3/restore", ['confirm' => '1'])->assertForbidden();
        $web = Server::factory()->create(['name' => 'web2', 'backup_box_id' => 42, 'backup_host' => 'u1.your-storagebox.de', 'backup_ready' => true]);
        $this->actingAs($admin)->post("/servers/{$web->id}/backups/mailcow/85f2cfc3/restore", ['confirm' => '1'])->assertNotFound();
        $this->assertSame(0, ServerTask::count());

        $response = $this->actingAs($admin)->post("/servers/{$server->id}/backups/mailcow/85f2cfc3/restore", ['confirm' => '1']);
        $task = ServerTask::where('server_id', $server->id)->sole();
        $response->assertRedirect(route('tasks.show', $task));
        $this->assertSame(ServerScript::MailcowRestore, $task->script);
        $this->assertSame(['--snapshot', '85f2cfc3'], $task->arguments);
        $this->assertDatabaseHas('audit_logs', ['action' => 'server.mailcow_restore_started']);

        // backup_and_restore.sh asks; its terminal is shown and its questions appear at once.
        $task->forceFill(['status' => TaskStatus::Running, 'started_at' => now()])->save();
        $this->actingAs($admin)->get("/tasks/{$task->id}")->assertOk()
            ->assertSee('data-answer-url', false)->assertSee('order-first', false);
        $output = new TaskOutput($task);
        $output->append("\e[32mFound backups\e[0m\r\n");
        $output->append('Select a restore point: ');
        $this->assertSame("\e[32mFound backups\e[0m\r\nSelect a restore point: ", $task->fresh()->output);

        // Nothing else while it runs: no second restore, no backup, no update.
        $this->actingAs($admin)->post("/servers/{$server->id}/backups/mailcow/85f2cfc3/restore", ['confirm' => '1'])->assertSessionHas('error', __('server_backups.mailcow.busy'));
        $this->actingAs($admin)->post("/servers/{$server->id}/backups/all")->assertSessionHas('error', __('server_backups.mailcow.busy'));
        $this->actingAs($admin)->post("/servers/{$server->id}/updates/mailcow")->assertSessionHas('error', __('server_backups.mailcow.busy'));
        $this->assertSame(1, ServerTask::where('server_id', $server->id)->count());

        // A failed restore is shown as such, not as a failed backup.
        $task->forceFill(['status' => TaskStatus::Failed, 'finished_at' => now()])->save();
        $this->actingAs($admin)->get("/servers/{$server->id}/backups")->assertOk()
            ->assertSee(__('backups.restore.last'))->assertDontSee(__('backups.last'));
    }

    public function test_an_answer_goes_to_the_running_restore(): void
    {
        $runner = $this->runner(['mailcow-update' => ['sent' => true]]);
        $server = $this->backedUp();
        $task = ServerTask::factory()->running()->create(['server_id' => $server->id, 'script' => ServerScript::MailcowRestore]);

        $this->actingAs($this->admin())->postJson("/tasks/{$task->id}/answer", ['answer' => '1'])->assertOk();
        $this->assertSame(['mailcow-update'], $runner->scripts());
        $this->assertSame(['--answer'], $runner->calls[0]->arguments);
        $this->assertSame("1\n", $runner->calls[0]->stdin);
    }

    public function test_mailcow_is_backed_up_on_schedule_and_failures_notify(): void
    {
        $this->runner();
        config(['owpanel.timezone' => 'Europe/Berlin']);
        $server = $this->backedUp();
        $this->observed(['name' => 'mail2']);

        $this->travelTo(now('Europe/Berlin')->setTime(2, 31));
        $this->artisan('owpanel:backups')->assertSuccessful();
        $this->artisan('owpanel:backups')->assertSuccessful();
        $tasks = ServerTask::where('script', ServerScript::MailcowBackup->value)->get();
        $this->assertCount(1, $tasks);
        $this->assertSame($server->id, $tasks->first()->server_id);
        $this->assertSame(['--keep-daily', '7', '--keep-weekly', '4', '--keep-monthly', '6'], $tasks->first()->arguments);
        $this->assertSame(0, ServerTask::where('script', ServerScript::SiteBackup->value)->count());

        // A failed scheduled backup names Mailcow.
        $tasks->first()->forceFill(['status' => TaskStatus::Failed, 'finished_at' => now()])->save();
        $method = new \ReflectionMethod(AlertChecker::class, 'failedBackups');
        $this->assertSame(['Mailcow'], $method->invoke(app(AlertChecker::class), $server->fresh()));
    }

    public function test_the_mailcow_script_calls(): void
    {
        $this->assertSame(['--keep-hourly', '24', '--keep-daily', '7', '--keep-weekly', '4', '--keep-monthly', '6'],
            ScriptCall::mailcowBackup(false, ['hourly' => 24, 'daily' => 7, 'weekly' => 4, 'monthly' => 6])->arguments);
        $this->assertSame([], ScriptCall::mailcowBackups()->arguments);
        $this->assertTrue(ServerScript::MailcowBackup->runsWhenOutdated());
        $this->assertFalse(ServerScript::MailcowRestore->runsWhenOutdated());
        $this->expectException(\InvalidArgumentException::class);
        ScriptCall::mailcowRestore('85f2cfc3; reboot');
    }
}
