<?php

namespace Tests\Feature;

use App\Dns\SiteDns;
use App\Dns\SiteDnsWriter;
use App\Enums\ServerScript;
use App\Enums\TaskStatus;
use App\Gateway\SiteAddresses;
use App\Hetzner\HetznerCloud;
use App\Jobs\RetargetSiteDns;
use App\Models\Server;
use App\Models\ServerTask;
use App\Models\Setting;
use App\Models\Site;
use App\Models\User;
use App\Servers\ScriptCall;
use App\Support\DnsResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * An own IPv6 per website at the gateway (E-162, E-206).
 */
class SiteIpv6Test extends TestCase
{
    use RefreshDatabase;

    private Server $panel;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(DnsResolver::class, new class extends DnsResolver
        {
            public function __construct() {}

            public function addresses(string $host): array
            {
                return [];
            }

            public function nameservers(string $host): array
            {
                return [];
            }

            public function authoritative(string $host, int $type): ?array
            {
                return [];
            }
        });
        $this->panel = Server::factory()->panel()->create(['name' => 'gw01', 'public_ipv4' => '203.0.113.1', 'public_ipv6' => '2001:db8:1:2::1']);
    }

    private function admin(): User
    {
        return User::factory()->admin()->withTwoFactor()->create();
    }

    public function test_the_address_follows_from_the_linux_user(): void
    {
        $this->assertSame('2001:db8:1:2::3:8217', SiteAddresses::addressIn('2001:db8:1:2', 'ow38217'));
        $this->assertSame('2001:db8:1:2::1:42', SiteAddresses::addressIn('2001:db8:1:2', 'ow10042'));
        $this->assertSame('2001:db8:1:2::5:9999', SiteAddresses::addressIn('2001:db8:1:2', 'ow59999'));
        $this->assertSame('2001:db8:1:2', SiteAddresses::prefixOf('2001:0db8:0001:0002::1'));
        $this->assertSame('2001:db8:c17:a010', SiteAddresses::prefixOf('2001:db8:c17:a010::1'));
        $this->assertNull(SiteAddresses::prefixOf('fe80::1'));
        $this->assertNull(SiteAddresses::prefixOf('203.0.113.1'));
        $this->assertTrue(SiteAddresses::validAddress('2001:db8:1:2::3:8217'));
        $this->assertFalse(SiteAddresses::validAddress('2001:db8:1:2:0:0:3:8217'));
        $this->assertSame('2001:db8:1:2', SiteAddresses::defaultPrefix());
        // A fresh installation has it on (E-206).
        $this->assertTrue(SiteAddresses::enabled());
    }

    public function test_switching_on_takes_the_prefix_first_then_writes_every_gateway_and_moves_aaaa(): void
    {
        Queue::fake();
        Setting::put(Setting::SITE_IPV6, '0');
        Setting::put(Setting::HETZNER_DNS_TOKEN, Crypt::encryptString(str_repeat('t', 64)));
        $site = Site::factory()->for($this->panel)->create(['domain' => 'shop.example.de', 'system_user' => 'ow38217']);
        $moving = Site::factory()->for($this->panel)->create(['domain' => 'move.example.de', 'move_target_id' => $this->panel->id]);
        $admin = $this->admin();
        $this->withSession(['auth.password_confirmed_at' => time()]);

        $this->actingAs($admin)->get(route('settings.gateway'))->assertOk()
            ->assertSee(__('settings.site_ipv6.title'))->assertSee('2001:db8:1:2::3:8217')->assertSee('Leer: 2001:db8:1:2::/64 (Panel-Server)');

        $this->actingAs($admin)->put(route('settings.gateway.ipv6'), ['site_ipv6' => '1'])->assertRedirect(route('settings.gateway'));
        $task = ServerTask::where('script', ServerScript::GatewayIpv6->value)->sole();
        $this->assertSame(['--prefix', '2001:db8:1:2'], $task->arguments);
        $this->assertTrue($task->server->is($this->panel));
        // No address before the gateway takes the prefix.
        $this->assertNull(SiteAddresses::address($site));
        $this->assertSame(0, ServerTask::where('script', ServerScript::GatewaySite->value)->count());
        // A second save does not start it twice.
        $this->actingAs($admin)->put(route('settings.gateway.ipv6'), ['site_ipv6' => '1']);
        $this->assertSame(1, ServerTask::where('script', ServerScript::GatewayIpv6->value)->count());

        $task->forceFill(['status' => TaskStatus::Succeeded, 'result' => ['ok' => true, 'prefix' => '2001:db8:1:2'], 'finished_at' => now()])->save();
        SiteAddresses::finished($task->fresh());

        $this->assertSame('2001:db8:1:2', SiteAddresses::active());
        $this->assertSame('2001:db8:1:2::3:8217', SiteAddresses::address($site));
        $gateway = ServerTask::where('script', ServerScript::GatewaySite->value)->sole();
        $this->assertSame($site->id, $gateway->site_id);
        $this->assertSame(['--ipv6', '2001:db8:1:2::3:8217'], array_slice($gateway->arguments, -2));
        Queue::assertPushed(RetargetSiteDns::class, fn (RetargetSiteDns $job) => $job->siteId === $site->id && $job->from === '2001:db8:1:2::1');
        Queue::assertNotPushed(RetargetSiteDns::class, fn (RetargetSiteDns $job) => $job->siteId === $moving->id);

        // The DNS of the website now expects its own address.
        $rows = app(SiteDns::class)->check($site->fresh(), withZone: false)['rows'];
        $this->assertContains(['shop.example.de', 'AAAA', '2001:db8:1:2::3:8217'], array_map(fn ($row) => [$row['host'], $row['type'], $row['expected']], $rows));
        $this->actingAs($admin)->get(route('settings.gateway'))->assertSee(__('settings.site_ipv6.states.active'));
    }

    public function test_switching_off_writes_the_gateways_without_addresses_then_the_route_goes(): void
    {
        Queue::fake();
        Setting::put(Setting::SITE_IPV6_ACTIVE, '2001:db8:1:2');
        Setting::put(Setting::HETZNER_DNS_TOKEN, Crypt::encryptString(str_repeat('t', 64)));
        $site = Site::factory()->for($this->panel)->create(['system_user' => 'ow38217']);
        $this->assertSame('2001:db8:1:2::3:8217', SiteAddresses::address($site));
        $this->withSession(['auth.password_confirmed_at' => time()]);

        $this->actingAs($this->admin())->put(route('settings.gateway.ipv6'), ['site_ipv6' => '0'])->assertRedirect();

        $this->assertNull(SiteAddresses::active());
        $this->assertNull(SiteAddresses::address($site));
        $gateway = ServerTask::where('script', ServerScript::GatewaySite->value)->sole();
        $this->assertNotContains('--ipv6', $gateway->arguments);
        $this->assertSame(['--off'], ServerTask::where('script', ServerScript::GatewayIpv6->value)->sole()->arguments);
        Queue::assertPushed(RetargetSiteDns::class, fn (RetargetSiteDns $job) => $job->from === '2001:db8:1:2::3:8217');
    }

    public function test_an_own_prefix_is_taken_in_several_forms_and_checked(): void
    {
        Queue::fake();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $admin = $this->admin();
        foreach (['2001:db8:c17:a010', '2001:DB8:C17:A010::/64', '2001:db8:c17:a010::1'] as $input) {
            $this->actingAs($admin)->put(route('settings.gateway.ipv6'), ['site_ipv6' => '1', 'site_ipv6_prefix' => $input])->assertSessionHasNoErrors();
            $this->assertSame('2001:db8:c17:a010', Setting::get(Setting::SITE_IPV6_PREFIX));
        }
        foreach (['fe80::', '2a01:4f8', '10.0.0.0', 'x'] as $input) {
            $this->actingAs($admin)->put(route('settings.gateway.ipv6'), ['site_ipv6' => '1', 'site_ipv6_prefix' => $input])->assertSessionHasErrors('site_ipv6_prefix');
        }
        $this->assertSame(['--prefix', '2001:db8:c17:a010'], ServerTask::where('script', ServerScript::GatewayIpv6->value)->sole()->arguments);

        // Without IPv6 at the panel server and without an own prefix, it cannot go on.
        $this->panel->forceFill(['public_ipv6' => null])->save();
        $this->actingAs($admin)->put(route('settings.gateway.ipv6'), ['site_ipv6' => '1', 'site_ipv6_prefix' => ''])->assertSessionHasErrors('site_ipv6_prefix');
    }

    public function test_a_failed_run_is_not_repeated_at_once_and_shown(): void
    {
        Queue::fake();
        $task = SiteAddresses::ensure();
        $this->assertNotNull($task);
        $task->forceFill(['status' => TaskStatus::Failed, 'error' => 'ipv6_failed', 'finished_at' => now()])->save();
        $this->assertNull(SiteAddresses::ensure());
        $this->travel(16)->minutes();
        $this->assertNotNull(SiteAddresses::ensure());

        $this->withSession(['auth.password_confirmed_at' => time()]);
        ServerTask::where('status', TaskStatus::Pending->value)->delete();
        $this->actingAs($this->admin())->get(route('settings.gateway'))->assertSee(__('settings.site_ipv6.failed'));
    }

    public function test_aaaa_records_move_only_when_they_pointed_to_the_previous_address(): void
    {
        Setting::put(Setting::SITE_IPV6_ACTIVE, '2001:db8:1:2');
        Setting::put(Setting::HETZNER_DNS_TOKEN, Crypt::encryptString(str_repeat('t', 64)));
        HetznerCloud::$pollMicroseconds = 0;
        $site = Site::factory()->for($this->panel)->create(['domain' => 'example.de', 'www' => true, 'system_user' => 'ow38217']);
        Http::fake(function (Request $request) {
            $url = $request->url();

            return match (true) {
                str_contains($url, '/zones?name=example.de') => Http::response(['zones' => [['id' => 42, 'name' => 'example.de', 'mode' => 'primary']]]),
                str_contains($url, '/zones?') => Http::response(['zones' => []]),
                str_ends_with($url, '/zones/42/rrsets/@/AAAA') => Http::response(['rrset' => ['ttl' => 300, 'records' => [['value' => '2001:db8:1:2::1']]]]),
                str_ends_with($url, '/zones/42/rrsets/www/AAAA') => Http::response(['rrset' => ['ttl' => 300, 'records' => [['value' => '2001:db8:9::9']]]]),
                str_ends_with($url, '/zones/42/rrsets/@/A') => Http::response(['rrset' => ['ttl' => 300, 'records' => [['value' => '198.51.100.7']]]]),
                str_contains($url, '/zones/actions/') => Http::response(['action' => ['id' => 7, 'status' => 'success']]),
                $request->method() === 'POST' => Http::response(['action' => ['id' => 7, 'status' => 'running']], 201),
                default => Http::response(['error' => ['code' => 'not_found']], 404),
            };
        });

        (new RetargetSiteDns($site->id, '2001:db8:1:2::1'))->handle(app(SiteDnsWriter::class));

        // Only the apex AAAA pointed to the previous address; A and the
        // www record pointing elsewhere stay.
        $posts = Http::recorded(fn (Request $request) => $request->method() === 'POST');
        $this->assertNotEmpty($posts);
        foreach ($posts as [$request]) {
            $this->assertStringContainsString('/rrsets/@/AAAA/', $request->url());
        }
        $this->assertSame(['@|AAAA|2001:db8:1:2::3:8217'], $site->dnsRecords()->get()->map(fn ($record) => $record->name.'|'.$record->type.'|'.$record->value)->all());
    }

    public function test_the_call_carries_only_valid_addresses(): void
    {
        $call = ScriptCall::gatewaySite('shop.example.de', 'ow38217', 'abc', '127.0.0.1', null, false, ipv6: '2001:db8:1:2::3:8217');
        $this->assertSame(['--ipv6', '2001:db8:1:2::3:8217'], array_slice($call->arguments, -2));
        $this->assertSame(['--off'], ScriptCall::gatewayIpv6(null)->arguments);
        $this->expectException(\InvalidArgumentException::class);
        ScriptCall::gatewaySite('shop.example.de', 'ow38217', 'abc', '127.0.0.1', null, false, ipv6: '2001:db8:1:2::3:8217]:80; x');
    }

    public function test_customers_cannot_change_it(): void
    {
        $customer = User::factory()->create();
        $this->actingAs($customer)->put(route('settings.gateway.ipv6'), ['site_ipv6' => '0'])->assertForbidden();
        $this->assertTrue(SiteAddresses::enabled());
    }
}
