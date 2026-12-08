<?php

namespace Tests\Feature;

use App\Enums\ServerScript;
use App\Enums\TaskStatus;
use App\Firewall\Blocklists;
use App\Models\AuditLog;
use App\Models\Server;
use App\Models\ServerJoinToken;
use App\Models\ServerTask;
use App\Models\Site;
use App\Models\User;
use App\Servers\MaintenanceCheck;
use App\Servers\ScriptCall;
use App\Servers\ScriptRunner;
use App\Servers\StatusCheck;
use App\Sites\SiteMove;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Tests\Fakes\ScriptedRunner;
use Tests\TestCase;

/**
 * Application servers for Docker apps (E-219 to E-221): an own kind when
 * adding a server, managed like a website server but without websites.
 */
class ServerApplicationTest extends TestCase
{
    use RefreshDatabase;

    private const HOST_KEY = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIGqU+M1LdWzFc5Dk2pm3zjttZTNlymbzE7fmwbY3TCU7';

    private const CERT = "-----BEGIN CERTIFICATE-----\nMIIBpTCCAUugAwIBAgIUeas92\n-----END CERTIFICATE-----\n";

    private Server $panel;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        config(['owpanel.version' => '1.3.0']);
        $this->dir = sys_get_temp_dir().'/owpanel-application-'.bin2hex(random_bytes(4));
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

    private function application(array $attributes = []): Server
    {
        return Server::factory()->application()->create($attributes + ['name' => 'app1', 'checked_at' => now(), 'last_seen_at' => now()]);
    }

    /**
     * @return array<string, string>
     */
    private function registration(array $override = []): array
    {
        return array_merge([
            'hostname' => 'app1.example.de',
            'private_ipv4' => '10.0.0.6',
            'public_ipv4' => '203.0.113.26',
            'public_ipv6' => '2001:db8::26',
            'ssh_port' => '22',
            'host_key' => self::HOST_KEY,
            'backend_cert' => self::CERT,
        ], $override);
    }

    public function test_a_code_for_an_application_server_sets_it_up_with_a_backend(): void
    {
        Queue::fake();
        $this->panel->forceFill(['blocklists_shared' => true, 'backup_box_id' => 42, 'backup_box_name' => 'box1', 'backup_host' => 'u1.your-storagebox.de', 'backup_ready' => true])->save();
        $admin = $this->admin();

        $this->actingAs($admin)->get('/servers/join')->assertOk()
            ->assertSee(__('servers.join.modes.application'))->assertSee(__('servers.join.modes.application_hint'));
        $this->actingAs($admin)->post('/servers/join', ['name' => 'app1', 'mode' => 'application', 'backup' => '1'])->assertSessionHasNoErrors();
        $token = ServerJoinToken::sole();
        $this->assertTrue($token->application());
        $this->assertFalse($token->observed());
        $code = session('join_code');
        $this->actingAs($admin)->get('/servers/join')->assertSee(__('servers.join.application_after'));

        $info = $this->withToken($code)->get('/join/info')->assertOk();
        $this->assertStringContainsString("mode=application\n", $info->getContent());

        $this->withToken($code)->post('/join/register', $this->registration())->assertOk();
        $server = Server::where('name', 'app1')->sole();
        $this->assertTrue($server->application());
        $this->assertSame('application', $server->group());
        $this->assertSame(self::CERT, $server->backend_cert);
        $this->assertSame(42, $server->backup_box_id);
        $this->assertEqualsCanonicalizing([ServerScript::FirewallConfirm->value, ServerScript::ServerBlocklist->value, ServerScript::BackupSetup->value], ServerTask::where('server_id', $server->id)->pluck('script')->map(fn ($script) => $script instanceof ServerScript ? $script->value : $script)->all());
        $this->assertSame('application', AuditLog::where('action', 'server.joined')->sole()->context['mode'] ?? null);
    }

    public function test_an_application_server_needs_its_backend_certificate(): void
    {
        $this->runner();
        [, $code] = ServerJoinToken::issue('app1', $this->admin(), false, Server::MODE_APPLICATION);
        $registration = $this->registration();
        unset($registration['backend_cert']);
        $this->withToken($code)->post('/join/register', $registration)->assertStatus(422);
        $this->assertNull(Server::where('name', 'app1')->first());
    }

    public function test_an_application_server_keeps_its_kind(): void
    {
        $this->runner();
        $web = Server::factory()->create(['name' => 'web2', 'host' => '10.0.0.3', 'private_ipv4' => '10.0.0.3', 'host_key' => self::HOST_KEY]);
        $app = $this->application(['host' => '10.0.0.6', 'private_ipv4' => '10.0.0.6']);
        $admin = $this->admin();

        $this->actingAs($admin)->post('/servers/join', ['name' => 'web2', 'mode' => 'application'])->assertSessionHasErrors('name');
        $this->actingAs($admin)->post('/servers/join', ['name' => 'app1', 'mode' => 'managed'])->assertSessionHasErrors('name');
        $this->actingAs($admin)->post('/servers/join', ['name' => 'app1', 'mode' => 'observed'])->assertSessionHasErrors('name');
        $this->assertSame(0, ServerJoinToken::count());
        [, $code] = ServerJoinToken::issue('web2', $admin, false, Server::MODE_APPLICATION);
        $this->withToken($code)->post('/join/register', $this->registration(['private_ipv4' => '10.0.0.3']))->assertStatus(409);
        $this->assertFalse($web->fresh()->application());

        // Reconnecting keeps the kind (E-210).
        $this->actingAs($admin)->post("/servers/{$app->id}/rejoin")->assertRedirect('/servers/join');
        $this->assertTrue(ServerJoinToken::where('name', 'app1')->sole()->application());
        $this->actingAs($admin)->get('/servers/join')->assertSee(__('servers.rejoin.after_application'));
    }

    public function test_an_application_server_takes_no_websites_or_moves(): void
    {
        $server = $this->application();
        $web = Server::factory()->create(['name' => 'web2', 'checked_at' => now(), 'last_seen_at' => now()]);
        $this->panel->forceFill(['blocklists_shared' => true])->save();
        $this->assertEqualsCanonicalizing([$server->id, $web->id], Blocklists::receivers($this->panel)->modelKeys());

        $admin = $this->admin();
        $this->actingAs($admin)->get('/sites/create')->assertOk()->assertDontSee('value="'.$server->id.'"', false);
        $this->actingAs($admin)->post('/sites', ['domain' => 'shop.example.de', 'tls' => '0', 'server' => $server->id])
            ->assertSessionHasErrors('server');
        $this->assertSame(0, Site::count());

        $site = Site::factory()->create(['server_id' => $this->panel->id, 'system_user' => 'ow38217', 'domain' => 'shop.example.de']);
        $this->assertSame('application', SiteMove::refusal($site, $server));
    }

    public function test_scripts_for_websites_do_not_run_on_an_application_server(): void
    {
        $runner = $this->runner(['site-certificates' => [], 'server-reboot' => [], 'server-timezone' => []]);
        $server = $this->application();

        $task = ServerTask::start($server, ScriptCall::siteCertificates(), $this->admin());
        $this->assertSame(TaskStatus::Failed, $task->fresh()->status);
        $this->assertSame('application_server', $task->fresh()->error);
        $this->assertSame([], $runner->scripts());

        ServerTask::start($server, ScriptCall::serverReboot(), $this->admin());
        $this->assertSame(['server-reboot'], $runner->scripts());
    }

    public function test_the_list_of_scripts_matches_the_server(): void
    {
        $common = (string) file_get_contents(dirname(base_path()).'/server/lib/common.sh');
        $this->assertSame(1, preg_match('/^readonly OWP_APPLICATION_SCRIPTS=\(\n(.*?)\n\)$/ms', $common, $match));
        $server = array_values(array_diff(preg_split('/\s+/', trim($match[1])), ['install', 'setup-agent', 'firewall-rollback']));
        $panel = array_map(fn (ServerScript $script) => $script->value, array_values(array_filter(ServerScript::cases(), fn (ServerScript $script) => $script->runsOnApplication())));
        sort($server);
        sort($panel);
        $this->assertSame($server, $panel);
    }

    public function test_the_pages_of_an_application_server(): void
    {
        $server = $this->application(['docker' => ['version' => '29.1.2', 'containers' => 3, 'running' => 2]]);
        $admin = $this->admin();

        $page = $this->actingAs($admin)->get("/servers/{$server->id}")->assertOk()
            ->assertSee(__('servers.groups.application'))
            ->assertSee(__('servers.system.docker_version', ['version' => '29.1.2']))->assertSee('<span class="text-warning">2</span> von <span class="text-warning">3</span> Container', false)
            ->assertDontSee(__('servers.system.php'))
            ->assertSee(__('servers.remove.text_application'));
        $page->assertSee(route('servers.firewall', $server))->assertDontSee(route('servers.mailcow', $server));
        $this->actingAs($admin)->get("/servers/{$server->id}/firewall")->assertOk()->assertSee(__('firewall.fixed.docker_bridges'))
            ->assertSee(__('firewall.fixed.ssh_only'))->assertDontSee(__('firewall.fixed.ssh'));
        $this->actingAs($admin)->get('/servers')->assertOk()->assertSee(__('servers.groups.application'));
        $this->actingAs(User::factory()->create())->get("/servers/{$server->id}")->assertForbidden();
    }

    public function test_the_status_check_keeps_docker(): void
    {
        $this->runner(['server-status' => ['hostname' => 'app1.example.de', 'os' => 'Debian GNU/Linux 13', 'kernel' => '6.12', 'uptime' => 100, 'cpu_cores' => 2, 'cpu' => 1.5, 'load' => [0.1, 0.1, 0.1], 'memory' => ['total' => 1, 'used' => 1], 'swap' => ['total' => 0, 'used' => 0], 'disk' => ['total' => 1, 'used' => 1], 'network' => ['rx' => 1, 'tx' => 1, 'interfaces' => []], 'reboot_required' => false, 'sites' => [], 'services' => [], 'published_ports' => [], 'docker' => ['version' => '29.1.2', 'containers' => 3, 'running' => -1]]]);
        $server = $this->application();

        app(StatusCheck::class)->run($server);
        $this->assertSame(['version' => '29.1.2', 'containers' => 3, 'running' => 0], $server->fresh()->docker);

        $this->runner(['server-status' => ['hostname' => 'app1.example.de', 'os' => 'Debian GNU/Linux 13', 'kernel' => '6.12', 'uptime' => 100, 'cpu_cores' => 2, 'cpu' => 1.5, 'load' => [0.1, 0.1, 0.1], 'memory' => ['total' => 1, 'used' => 1], 'swap' => ['total' => 0, 'used' => 0], 'disk' => ['total' => 1, 'used' => 1], 'network' => ['rx' => 1, 'tx' => 1, 'interfaces' => []], 'reboot_required' => false, 'sites' => [], 'services' => [], 'docker' => ['version' => '29.1.2; rm']]]);
        app(StatusCheck::class)->run($server);
        $this->assertNull($server->fresh()->docker);
    }

    public function test_the_maintenance_check_reads_updates_only(): void
    {
        $runner = $this->runner(['server-updates' => ['pending' => 0, 'security' => 0, 'packages' => [], 'runs' => []], 'app-status' => ['apps' => [], 'foreign' => []]]);
        $server = $this->application();

        // Without apps only the daily comparison (E-237).
        app(MaintenanceCheck::class)->run($server);
        $this->assertSame(['server-updates', 'app-status'], $runner->scripts());

        $runner->calls = [];
        app(MaintenanceCheck::class)->run($server->fresh());
        $this->assertSame(['server-updates'], $runner->scripts());
    }

    public function test_an_application_server_leaves_with_the_gateway_step(): void
    {
        $runner = $this->runner(['server-detach' => ['backups_removed' => 0], 'gateway-site' => []]);
        $server = $this->application();

        $this->actingAs($this->admin())->post("/servers/{$server->id}/remove", ['confirm' => 'app1'])->assertRedirect('/servers');

        $this->assertSame(['server-detach', 'gateway-site'], $runner->scripts());
        $this->assertNull(Server::find($server->id));
    }
}
