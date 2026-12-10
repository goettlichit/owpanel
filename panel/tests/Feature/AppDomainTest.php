<?php

namespace Tests\Feature;

use App\Apps\AppDomains;
use App\Enums\ServerScript;
use App\Enums\TaskStatus;
use App\Gateway\SiteAddresses;
use App\Jobs\WaitForAppDomainCertificate;
use App\Livewire\AppDomainList;
use App\Models\AppDomain;
use App\Models\AppDomainDnsRecord;
use App\Models\DockerApp;
use App\Models\Server;
use App\Models\ServerTask;
use App\Models\Setting;
use App\Models\Site;
use App\Models\User;
use App\Servers\ScriptCall;
use App\Servers\ScriptRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\Fakes\ScriptedRunner;
use Tests\TestCase;

/**
 * Domains of Docker apps (E-227): ports on 127.0.0.1, backend on the
 * application server, gateway with certificate on the panel server.
 */
class AppDomainTest extends TestCase
{
    use RefreshDatabase;

    private const CERT = "-----BEGIN CERTIFICATE-----\nMIIBpTCCAUugAwIBAgIUeas92\n-----END CERTIFICATE-----\n";

    private Server $panel;

    private Server $server;

    private DockerApp $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->panel = Server::factory()->panel()->create(['name' => 'gw01', 'private_ipv4' => '10.0.0.2', 'checked_at' => now(), 'last_seen_at' => now()]);
        $this->server = Server::factory()->application()->create(['name' => 'app1', 'host' => '10.0.0.6', 'private_ipv4' => '10.0.0.6', 'backend_cert' => self::CERT, 'checked_at' => now(), 'last_seen_at' => now()]);
        $this->project = DockerApp::factory()->create(['server_id' => $this->server->id, 'name' => 'pocket-id', 'services' => [
            ['service' => 'pocket-id', 'state' => 'running', 'health' => 'healthy', 'image' => 'ghcr.io/pocket-id/pocket-id:v1', 'exit_code' => 0, 'started_at' => null],
        ]]);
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

    /**
     * @return array<string, array<string, mixed>>
     */
    private function answers(): array
    {
        return [
            'app-deploy' => ['name' => 'pocket-id', 'services' => []],
            'app-backend' => ['key' => 'owa20000', 'domain' => 'id.example.de', 'port' => 20000],
            // Without --tls the gateway answers without a certificate.
            'gateway-site' => ['domain' => 'id.example.de', 'user' => 'owa20000', 'tls' => false, 'www' => false, 'www_tls' => false, 'certificate_expires' => null, 'suspended' => false],
        ];
    }

    private function certificateIssued(ScriptedRunner $runner): void
    {
        $runner->answers['gateway-site'] = ['tls' => true, 'certificate_expires' => 1798761600] + $runner->answers['gateway-site'];
    }

    private function add(User $admin, array $data = []): TestResponse
    {
        return $this->actingAs($admin)->post("/apps/{$this->project->id}/domains", $data + [
            'domain' => 'id.example.de', 'service' => 'pocket-id', 'port' => 1411, 'body' => 100, 'timeout' => 300, 'tls' => '1',
        ]);
    }

    public function test_a_domain_publishes_the_port_then_backend_then_gateway_and_waits_for_dns(): void
    {
        Queue::fake([WaitForAppDomainCertificate::class]);
        $runner = $this->runner($this->answers());
        $admin = $this->admin();

        $this->actingAs($admin)->get("/apps/{$this->project->id}/domains")->assertOk()->assertSee(__('apps.domains.add'));
        $this->add($admin)->assertRedirect(route('apps.domains', $this->project))->assertSessionHasNoErrors();

        $domain = AppDomain::sole();
        $this->assertSame('owa20000', $domain->key());
        $this->assertSame(['app-deploy', 'app-backend', 'gateway-site'], $runner->scripts());
        $this->assertSame([['service' => 'pocket-id', 'port' => 1411, 'host_port' => 20000]], json_decode((string) $runner->calls[0]->stdin, true)['ports']);
        $this->assertSame(['--key', 'owa20000', '--domain', 'id.example.de', '--port', '20000', '--listen', '10.0.0.6', '--gateway', '10.0.0.2', '--body', '100', '--timeout', '300'], $runner->calls[1]->arguments);
        // Over HTTP first; the certificate waits for DNS.
        $this->assertNotContains('--tls', $runner->calls[2]->arguments);
        $this->assertSame(['--user', 'owa20000'], array_slice($runner->calls[2]->arguments, 2, 2));
        $this->assertSame(self::CERT, $runner->calls[2]->stdin);

        // Backend on the application server, gateway on the panel server.
        $servers = ServerTask::orderBy('created_at')->orderBy('id')->get()->mapWithKeys(fn (ServerTask $task) => [$task->script->value => $task->server_id]);
        $this->assertSame($this->server->id, $servers['app-backend']);
        $this->assertSame($this->panel->id, $servers['gateway-site']);

        $domain->refresh();
        $this->assertSame(AppDomain::STATUS_WAITING_DNS, $domain->status);
        $this->assertNotNull($domain->dns_wait_since);
        Queue::assertPushed(WaitForAppDomainCertificate::class, fn ($job) => $job->domainId === $domain->id);
        $this->assertDatabaseHas('audit_logs', ['action' => 'app.domain_added']);

        // The list follows the progress and reads again while it waits.
        Livewire::actingAs($admin)->test(AppDomainList::class, ['app' => $this->project])
            ->assertSee(__('apps.domains.steps.dns'))->assertSee('127.0.0.1:20000')->assertSeeHtml('wire:poll.3s');
    }

    public function test_the_certificate_follows_once_dns_points_to_the_gateway(): void
    {
        Queue::fake([WaitForAppDomainCertificate::class]);
        $runner = $this->runner($this->answers());
        $this->add($this->admin());
        $domain = AppDomain::sole();
        $runner->calls = [];
        $this->certificateIssued($runner);

        $this->partialMock(AppDomains::class, fn ($mock) => $mock->shouldReceive('recordDns')->andReturn(true));
        (new WaitForAppDomainCertificate($domain->id))->handle(app(AppDomains::class));

        $this->assertSame(['gateway-site'], $runner->scripts());
        $this->assertContains('--tls', $runner->calls[0]->arguments);
        $domain->refresh();
        $this->assertSame(AppDomain::STATUS_ACTIVE, $domain->status);
        $this->assertTrue($domain->tls);
        $this->assertNull($domain->error);
        $this->assertSame(1798761600, $domain->certificate_expires_at?->getTimestamp());
    }

    public function test_waiting_for_dns_gives_up_after_a_while(): void
    {
        Queue::fake([WaitForAppDomainCertificate::class]);
        $this->runner($this->answers());
        $this->add($this->admin());
        $domain = AppDomain::sole();

        // Still within the time: looks again later.
        (new WaitForAppDomainCertificate($domain->id))->handle(app(AppDomains::class));
        Queue::assertPushed(WaitForAppDomainCertificate::class, 2);
        $this->assertSame(AppDomain::STATUS_WAITING_DNS, $domain->fresh()->status);

        $domain->forceFill(['dns_wait_since' => now()->subMinutes(AppDomains::DNS_WAIT_MINUTES + 1)])->save();
        (new WaitForAppDomainCertificate($domain->id))->handle(app(AppDomains::class));
        $domain->refresh();
        $this->assertSame(AppDomain::STATUS_ACTIVE, $domain->status);
        $this->assertSame('dns_timeout', $domain->error);
        $this->assertFalse($domain->tls);
    }

    public function test_an_app_domain_gets_its_own_ipv6_like_websites(): void
    {
        $this->assertSame('2001:db8:1:2::a2:1', SiteAddresses::appAddressIn('2001:db8:1:2', 20001));
        $this->assertSame('2001:db8:1:2::a2:9999', SiteAddresses::appAddressIn('2001:db8:1:2', 29999));
        // Apart from websites (ow20001 is ::2:1).
        $this->assertNotSame(SiteAddresses::addressIn('2001:db8:1:2', 'ow20001'), SiteAddresses::appAddressIn('2001:db8:1:2', 20001));
        $this->assertTrue(SiteAddresses::validAddress(SiteAddresses::appAddressIn('2001:db8:1:2', 20001)));
    }

    public function test_the_running_containers_are_coloured(): void
    {
        $this->assertSame('text-success', DockerApp::runningClass(4, 4));
        $this->assertSame('text-warning', DockerApp::runningClass(2, 4));
        $this->assertSame('text-danger', DockerApp::runningClass(0, 4));
        $this->assertSame('text-secondary', DockerApp::runningClass(0, 0));
        $this->assertSame('<span class="text-warning">2</span> von <span class="text-warning">4</span>', (string) DockerApp::runningText(2, 4));
    }

    public function test_domains_are_unique_over_websites_and_apps(): void
    {
        Queue::fake([WaitForAppDomainCertificate::class]);
        $this->runner($this->answers());
        Site::factory()->create(['server_id' => $this->panel->id, 'domain' => 'shop.example.de', 'system_user' => 'ow38217']);
        $admin = $this->admin();

        $this->add($admin, ['domain' => 'shop.example.de'])->assertSessionHasErrors('domain');
        $this->add($admin, ['domain' => 'not a domain'])->assertSessionHasErrors('domain');
        $this->add($admin, ['service' => 'bad service'])->assertSessionHasErrors('service');
        $this->add($admin, ['port' => 70000])->assertSessionHasErrors('port');
        $this->assertSame(0, AppDomain::count());

        $this->add($admin)->assertSessionHasNoErrors();
        $this->add($admin)->assertSessionHasErrors('domain');
        // A website cannot take the domain of an app.
        $this->assertTrue(Site::nameTaken('id.example.de'));
    }

    public function test_a_failed_backend_leaves_the_domain_failed_and_skips_the_gateway(): void
    {
        Queue::fake([WaitForAppDomainCertificate::class]);
        $answers = $this->answers();
        unset($answers['app-backend']);
        $runner = $this->runner($answers);

        $this->add($this->admin());

        $this->assertSame(['app-deploy', 'app-backend'], $runner->scripts());
        $domain = AppDomain::sole();
        $this->assertSame(AppDomain::STATUS_FAILED, $domain->status);
        $this->assertSame('test_failed', $domain->error);
        $gateway = ServerTask::where('script', ServerScript::GatewaySite->value)->sole();
        $this->assertSame(TaskStatus::Failed, $gateway->status);
        $this->assertSame(ServerTask::SKIPPED, $gateway->error);
    }

    public function test_removing_a_domain_goes_gateway_backend_then_port(): void
    {
        Queue::fake([WaitForAppDomainCertificate::class]);
        $runner = $this->runner($this->answers() + []);
        $admin = $this->admin();
        $this->add($admin);
        $domain = AppDomain::sole();
        $runner->calls = [];
        $this->certificateIssued($runner);

        $this->actingAs($admin)->delete("/apps/{$this->project->id}/domains/{$domain->id}")->assertSessionHas('status');

        $this->assertSame(['gateway-site', 'app-backend', 'app-deploy'], $runner->scripts());
        $this->assertSame(['--user', 'owa20000', '--remove'], $runner->calls[0]->arguments);
        $this->assertSame(['--key', 'owa20000', '--remove'], $runner->calls[1]->arguments);
        $this->assertSame([], json_decode((string) $runner->calls[2]->stdin, true)['ports']);
        $this->assertSame(0, AppDomain::count());
    }

    public function test_removing_an_app_removes_the_dns_records_the_panel_set(): void
    {
        Queue::fake([WaitForAppDomainCertificate::class]);
        $this->runner($this->answers() + ['app-control' => ['name' => 'pocket-id', 'removed' => true, 'kept_data' => false]]);
        $admin = $this->admin();
        $this->add($admin);
        $domain = AppDomain::sole();
        $domain->dnsRecords()->create(['zone_id' => '42', 'zone_name' => 'example.de', 'name' => 'id', 'type' => 'A', 'value' => '203.0.113.10', 'ttl' => 3600]);
        $domain->dnsRecords()->create(['zone_id' => '42', 'zone_name' => 'example.de', 'name' => 'id', 'type' => 'AAAA', 'value' => '2001:db8::a2:0', 'ttl' => 3600]);

        // The overview shows one DNS state over the domains.
        $this->actingAs($admin)->get('/apps')->assertOk()
            ->assertSee(__('dns.states.'.app(AppDomains::class)->dnsSummary($this->project->fresh())));

        // A still holds the panel's value, AAAA was changed by someone.
        Setting::put(Setting::HETZNER_DNS_TOKEN, Crypt::encryptString(str_repeat('d', 64)));
        Http::fake(function (Request $request) {
            $url = urldecode($request->url());
            if (str_contains($url, '/actions/')) {
                return Http::response(['action' => ['id' => 7, 'status' => 'success']]);
            }
            if ($request->method() === 'DELETE') {
                return Http::response(['action' => ['id' => 7, 'status' => 'running']], 201);
            }
            if (str_ends_with($url, '/zones/42/rrsets/id/A')) {
                return Http::response(['rrset' => ['ttl' => 3600, 'records' => [['value' => '203.0.113.10']]]]);
            }
            if (str_ends_with($url, '/zones/42/rrsets/id/AAAA')) {
                return Http::response(['rrset' => ['ttl' => 3600, 'records' => [['value' => '2001:db8::99']]]]);
            }

            return Http::response(['error' => ['code' => 'not_found']], 404);
        });

        $this->actingAs($admin)->delete("/apps/{$this->project->id}", ['confirm' => 'pocket-id'])->assertRedirect(route('apps.index'));

        $this->assertNull(DockerApp::find($this->project->id));
        Http::assertSent(fn (Request $request) => $request->method() === 'DELETE' && str_ends_with(urldecode($request->url()), '/zones/42/rrsets/id/A'));
        Http::assertNotSent(fn (Request $request) => $request->method() === 'DELETE' && str_ends_with(urldecode($request->url()), '/AAAA'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'app.dns_record_deleted']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'app.dns_record_kept']);
        $this->assertSame(0, AppDomainDnsRecord::count());
    }

    public function test_removing_an_app_removes_its_domains_first(): void
    {
        Queue::fake([WaitForAppDomainCertificate::class]);
        $runner = $this->runner($this->answers() + ['app-control' => ['name' => 'pocket-id', 'removed' => true, 'kept_data' => false]]);
        $admin = $this->admin();
        $this->add($admin);
        $runner->calls = [];

        $this->actingAs($admin)->delete("/apps/{$this->project->id}", ['confirm' => 'pocket-id'])->assertRedirect(route('apps.index'));

        $this->assertSame(['gateway-site', 'app-backend', 'app-control'], $runner->scripts());
        $this->assertNull(DockerApp::find($this->project->id));
        $this->assertSame(0, AppDomain::count());
    }

    public function test_customers_reach_no_domains(): void
    {
        Queue::fake([WaitForAppDomainCertificate::class]);
        $this->runner($this->answers());
        $this->add($this->admin());
        $domain = AppDomain::sole();
        $customer = User::factory()->create();

        $this->actingAs($customer)->get("/apps/{$this->project->id}/domains")->assertForbidden();
        $this->add($customer)->assertForbidden();
        $this->actingAs($customer)->delete("/apps/{$this->project->id}/domains/{$domain->id}")->assertForbidden();
        $this->actingAs($customer)->post("/apps/{$this->project->id}/domains/{$domain->id}/connect")->assertForbidden();
        $this->actingAs($customer)->post("/apps/{$this->project->id}/domains/{$domain->id}/dns")->assertForbidden();
    }

    public function test_a_domain_of_another_app_is_not_found(): void
    {
        Queue::fake([WaitForAppDomainCertificate::class]);
        $this->runner($this->answers());
        $admin = $this->admin();
        $this->add($admin);
        $other = DockerApp::factory()->create(['server_id' => $this->server->id, 'name' => 'other']);

        $this->actingAs($admin)->delete("/apps/{$other->id}/domains/".AppDomain::sole()->id)->assertNotFound();
    }

    public function test_script_calls_for_domains_check_their_arguments(): void
    {
        $this->assertSame(['--key', 'owa20001', '--remove'], ScriptCall::appBackendRemove('owa20001')->arguments);
        $this->assertSame(['--user', 'owa20001', '--remove'], ScriptCall::gatewayRemove('owa20001')->arguments);
        foreach ([
            fn () => ScriptCall::appBackend('owa20001', 'id.example.de', 20002, '10.0.0.6', '10.0.0.2', 100, 300),
            fn () => ScriptCall::appBackend('owa19999', 'id.example.de', 19999, '10.0.0.6', '10.0.0.2', 100, 300),
            fn () => ScriptCall::appBackend('owa20001', 'x', 20001, '10.0.0.6', '10.0.0.2', 100, 300),
            fn () => ScriptCall::gatewayRemove('owa30000'),
        ] as $call) {
            try {
                $call();
                $this->fail('accepted');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_the_installer_writes_the_backends_of_active_app_domains_again(): void
    {
        // A new release may change their template, e.g. the page while the
        // app does not run (E-249); the gateway stays as it is.
        $runner = $this->runner();
        $active = new AppDomain;
        $active->forceFill(['app_id' => $this->project->id, 'domain' => 'id.example.de', 'service' => 'pocket-id', 'port' => 1411,
            'host_port' => 20001, 'body' => 100, 'timeout' => 300, 'status' => AppDomain::STATUS_ACTIVE])->save();
        $pending = new AppDomain;
        $pending->forceFill(['app_id' => $this->project->id, 'domain' => 'other.example.de', 'service' => 'pocket-id', 'port' => 1411,
            'host_port' => 20002, 'body' => 100, 'timeout' => 300, 'status' => AppDomain::STATUS_PENDING])->save();

        $this->artisan('owpanel:refresh-sites')->expectsOutput('1 app domains queued')->assertSuccessful();

        $this->assertSame(['app-backend'], $runner->scripts());
        $this->assertContains('id.example.de', $runner->calls[0]->arguments);
    }
}
