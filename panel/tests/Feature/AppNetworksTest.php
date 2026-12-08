<?php

namespace Tests\Feature;

use App\Livewire\AppNetworks;
use App\Models\DockerApp;
use App\Models\Server;
use App\Models\User;
use App\Servers\ScriptRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Fakes\ScriptedRunner;
use Tests\TestCase;

/**
 * Apps -> Network: the Docker networks of the application servers with
 * their containers (E-239).
 */
class AppNetworksTest extends TestCase
{
    use RefreshDatabase;

    private Server $server;

    protected function setUp(): void
    {
        parent::setUp();
        $this->server = Server::factory()->application()->create(['name' => 'app1', 'checked_at' => now(), 'last_seen_at' => now()]);
    }

    private function admin(): User
    {
        return User::factory()->admin()->withTwoFactor()->create();
    }

    private function runner(array $answers): ScriptedRunner
    {
        $runner = new ScriptedRunner($answers);
        $this->app->instance(ScriptRunner::class, $runner);

        return $runner;
    }

    public function test_the_networks_of_an_application_server_are_listed_with_their_containers(): void
    {
        $runner = $this->runner(['app-networks' => ['networks' => [
            ['name' => 'owpanel-demo_default', 'driver' => 'bridge', 'scope' => 'local', 'internal' => false, 'project' => 'demo',
                'subnets' => [['subnet' => '172.18.0.0/16', 'gateway' => '172.18.0.1']],
                'containers' => [
                    ['name' => 'owpanel-demo-web-1', 'project' => 'demo', 'service' => 'web', 'ipv4' => '172.18.0.2', 'ipv6' => '', 'ports' => ['127.0.0.1:20001->80/tcp']],
                    ['name' => '<script>', 'project' => '../x', 'service' => 'db', 'ipv4' => 'not-an-ip', 'ipv6' => 'x', 'ports' => ['; reboot']],
                ]],
            ['name' => 'bridge', 'driver' => 'bridge', 'scope' => 'local', 'internal' => false, 'project' => '',
                'subnets' => [['subnet' => '172.17.0.0/16', 'gateway' => '172.17.0.1']], 'containers' => []],
            ['name' => 'host', 'driver' => 'host', 'scope' => 'local', 'internal' => false, 'project' => '', 'subnets' => [], 'containers' => []],
        ]]]);
        $app = DockerApp::factory()->create(['server_id' => $this->server->id, 'name' => 'demo']);
        $admin = $this->admin();

        $this->actingAs($admin)->get('/apps/networks')->assertOk()
            ->assertSee(__('apps.networks.title'))->assertSee('app1')
            ->assertSee(route('apps.networks'));

        Livewire::withoutLazyLoading()->actingAs($admin)->test(AppNetworks::class, ['server' => $this->server])
            ->assertSee('owpanel-demo_default')->assertSee('172.18.0.0/16')->assertSee('172.18.0.1')
            ->assertSee('172.18.0.2')->assertSee('127.0.0.1:20001-&gt;80/tcp', false)
            ->assertSee(route('apps.show', $app))->assertSee(route('apps.logs', [$app, 'log' => 'web']))
            ->assertSee('172.17.0.0/16')->assertSee(__('apps.networks.no_containers'))
            ->assertDontSee('not-an-ip')->assertDontSee('; reboot')->assertDontSee('<script>', false)
            ->assertDontSee('>host<', false);
        $this->assertSame(['app-networks'], $runner->scripts());
    }

    public function test_a_failed_read_shows_the_error(): void
    {
        $this->runner([]);

        Livewire::withoutLazyLoading()->actingAs($this->admin())->test(AppNetworks::class, ['server' => $this->server])
            ->assertSee(__('apps.networks.reload'))->assertSee(strtok(__('apps.networks.error'), ':'));
    }

    public function test_customers_see_no_networks(): void
    {
        $runner = $this->runner([]);
        $customer = User::factory()->create();

        $this->actingAs($customer)->get('/apps/networks')->assertForbidden();
        Livewire::withoutLazyLoading()->actingAs($customer)->test(AppNetworks::class, ['server' => $this->server])->assertForbidden();
        $this->assertSame([], $runner->scripts());
    }
}
