<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Package;
use App\Models\Server;
use App\Models\ServerMetric;
use App\Models\Site;
use App\Models\User;
use App\Servers\Placement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * The suggested server when creating a website (E-161, E-201).
 */
class ServerPlacementTest extends TestCase
{
    use RefreshDatabase;

    private const GIB = 1024 ** 3;

    private int $step = 0;

    private function online(string $name): Server
    {
        return Server::factory()->create(['name' => $name, 'checked_at' => now(), 'last_seen_at' => now()]);
    }

    private function metric(Server $server, float $cpu, int $memoryUsed, int $diskUsedGib, int $daysAgo = 0): void
    {
        (new ServerMetric)->forceFill([
            'server_id' => $server->id, 'recorded_at' => now()->subDays($daysAgo)->addSeconds(++$this->step),
            'cpu_percent' => $cpu, 'load1' => 0, 'load5' => 0, 'load15' => 0, 'network_rx' => 0, 'network_tx' => 0,
            'memory_used' => $memoryUsed, 'memory_total' => 100, 'swap_used' => 0, 'swap_total' => 0,
            'disk_used' => $diskUsedGib * self::GIB, 'disk_total' => 100 * self::GIB,
        ])->save();
    }

    public function test_the_reserve_is_the_smallest_free_share(): void
    {
        $server = $this->online('web01');
        // CPU 10 % and 30 % used, memory 40 % and 60 %; the disk counts now.
        $this->metric($server, 10, 40, 50, daysAgo: 2);
        $this->metric($server, 30, 60, 70);
        // Older than the kept metrics: left out.
        $this->metric($server, 100, 100, 100, daysAgo: 9);

        $option = Placement::options(Server::all())->get($server->id);
        $this->assertSame(80, $option['cpu']);
        $this->assertSame(50, $option['memory']);
        $this->assertSame(30, $option['disk']);
        $this->assertSame(30, $option['reserve']);
        $this->assertSame(30 * self::GIB, $option['free_bytes']);
        $this->assertFalse($option['offline']);
    }

    public function test_the_server_with_the_most_reserve_is_suggested_but_never_an_offline_one(): void
    {
        $busy = $this->online('web01');
        $free = $this->online('web02');
        $gone = Server::factory()->create(['name' => 'web03', 'checked_at' => now(), 'last_seen_at' => now()->subHour()]);
        $this->metric($busy, 70, 80, 60);
        $this->metric($free, 10, 30, 40);
        $this->metric($gone, 0, 0, 0);

        $options = Placement::options(Server::all());
        $this->assertTrue($options->get($gone->id)['offline']);
        $this->assertTrue(Placement::suggested($options)->is($free));

        // A customer who may still fill 70 GB: web02 has 60 GB free, web01 40 GB;
        // none fits, so the reserve decides.
        $this->assertTrue(Placement::suggested($options, 70 * self::GIB)->is($free));
        // 50 GB fit only on web02.
        $this->assertTrue(Placement::suggested($options, 50 * self::GIB)->is($free));
        // web01 calms down: CPU 77 %, memory 73 %, disk 90 % free, reserve 73.
        $this->metric($busy, 0, 0, 10);
        $this->metric($busy, 0, 0, 10);
        $options = Placement::options(Server::all());
        $this->assertSame(73, $options->get($busy->id)['reserve']);
        // Now web01 has more reserve, and 95 GB fit on neither: web01.
        $this->assertTrue(Placement::suggested($options, 95 * self::GIB)->is($busy));
        // 70 GB fit on web01 (90 free), not on web02.
        $this->assertTrue(Placement::suggested($options, 70 * self::GIB)->is($busy));
    }

    public function test_without_metrics_the_first_server_that_can_be_chosen_is_suggested(): void
    {
        Server::factory()->create(['name' => 'web01', 'checked_at' => now(), 'last_seen_at' => now()->subHour()]);
        $second = $this->online('web02');

        $options = Placement::options(Server::orderBy('name')->get());
        $this->assertNull($options->get($second->id)['reserve']);
        $this->assertTrue(Placement::suggested($options)->is($second));
    }

    public function test_the_space_a_customer_may_still_fill_follows_the_package(): void
    {
        $package = Package::factory()->create(['storage_mb' => 10 * 1024]);
        $customer = Customer::factory()->create();
        $customer->package()->associate($package)->save();
        $server = $this->online('web01');
        Site::factory()->for($customer)->for($server)->create()
            ->forceFill(['usage_files_bytes' => 3 * self::GIB, 'usage_db_bytes' => self::GIB])->save();

        $this->assertSame(6 * self::GIB, Placement::neededBytes($customer));
        $package->forceFill(['storage_mb' => null])->save();
        $this->assertNull(Placement::neededBytes($customer->fresh()));
    }

    public function test_the_form_preselects_the_suggestion_and_greys_out_offline_servers(): void
    {
        $busy = $this->online('web01');
        $free = $this->online('web02');
        $gone = Server::factory()->create(['name' => 'web03', 'checked_at' => now(), 'last_seen_at' => now()->subHour()]);
        $this->metric($busy, 70, 80, 60);
        $this->metric($free, 10, 30, 40);
        $admin = User::factory()->admin()->withTwoFactor()->create();

        $page = $this->actingAs($admin)->get('/sites/create')->assertOk();
        $html = $page->getContent();
        $this->assertMatchesRegularExpression('/<option value="'.$free->id.'"\s+selected/', $html);
        $this->assertMatchesRegularExpression('/<option value="'.$gone->id.'"\s+disabled/', $html);
        $page->assertSee(__('sites.form.server_reserve', ['reserve' => 60, 'disk' => 60, 'memory' => 70, 'cpu' => 90]));
        $page->assertSee(__('sites.form.server_suggested'));
    }

    public function test_a_website_cannot_be_created_on_an_offline_server(): void
    {
        Queue::fake();
        $this->online('web01');
        $gone = Server::factory()->create(['name' => 'web03', 'checked_at' => now(), 'last_seen_at' => now()->subHour()]);
        $admin = User::factory()->admin()->withTwoFactor()->create();

        $this->actingAs($admin)->post('/sites', ['domain' => 'shop.example.de', 'tls' => '0', 'server' => $gone->id])
            ->assertSessionHasErrors('server');
        $this->assertSame(0, Site::count());
    }
}
