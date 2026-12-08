<?php

namespace Tests\Feature;

use App\Apps\AppUsage;
use App\Jobs\ReadAppUsage;
use App\Livewire\AppUsageCell;
use App\Models\DockerApp;
use App\Models\Server;
use App\Models\User;
use App\Servers\ScriptRunner;
use App\Support\Units;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Fakes\ScriptedRunner;
use Tests\TestCase;

/**
 * CPU and memory of the Docker apps (E-231).
 */
class AppUsageTest extends TestCase
{
    use RefreshDatabase;

    private Server $server;

    private DockerApp $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->server = Server::factory()->application()->create(['name' => 'app1', 'checked_at' => now(), 'last_seen_at' => now()]);
        $this->project = DockerApp::factory()->create(['server_id' => $this->server->id, 'name' => 'demo', 'status' => DockerApp::STATUS_RUNNING]);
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

    public function test_the_usage_is_read_in_the_query_worker_once_and_shown_per_project(): void
    {
        Queue::fake();
        $admin = $this->admin();

        // Before the first reading: a dash, and one reading on its way.
        $cell = Livewire::actingAs($admin)->test(AppUsageCell::class, ['app' => $this->project])
            ->assertSee('–')->assertSeeHtml('wire:poll.5s.visible="poll"');
        Queue::assertNothingPushed();
        $cell->call('poll')->call('poll');
        Queue::assertPushed(ReadAppUsage::class, 1);

        $runner = $this->runner(['app-stats' => ['cpus' => 2, 'memory_bytes' => 4 * 1024 ** 3, 'containers' => [
            ['app' => 'demo', 'service' => 'web', 'cpu' => 1.26, 'memory_bytes' => 13107200],
            ['app' => 'demo', 'service' => 'redis', 'cpu' => 0.2, 'memory_bytes' => 800000],
            ['app' => 'other', 'service' => 'web', 'cpu' => 90, 'memory_bytes' => 10 ** 9],
            ['app' => '../x', 'service' => 'web', 'cpu' => 1, 'memory_bytes' => 1],
        ]]]);
        (new ReadAppUsage($this->server->id))->handle($runner);
        $this->assertSame(['app-stats'], $runner->scripts());

        $usage = AppUsage::forApp($this->project);
        $this->assertEqualsWithDelta(0.73, $usage['cpu'], 0.001);
        $this->assertSame(13907200, $usage['memory_bytes']);
        $this->assertSame(['web', 'redis'], array_keys($usage['services']));

        Livewire::actingAs($admin)->test(AppUsageCell::class, ['app' => $this->project])
            ->assertSee(__('apps.usage.cpu', ['value' => Units::percent(0.73)]))
            ->assertSee(__('apps.usage.memory', ['value' => Units::bytes(13907200)]))
            ->call('poll');
        Livewire::actingAs($admin)->test(AppUsageCell::class, ['app' => $this->project, 'stacked' => true])
            ->assertSeeHtml('<div title="'.__('apps.usage.cpu_title').'">'.__('apps.usage.cpu', ['value' => Units::percent(0.73)]).'</div>');
        Livewire::actingAs($admin)->test(AppUsageCell::class, ['app' => $this->project, 'perService' => true])
            ->assertSee('web')->assertSee('redis')->assertSee(__('apps.usage.memory', ['value' => Units::bytes(800000)]));
        Livewire::actingAs($admin)->test(AppUsageCell::class, ['app' => $this->project, 'service' => 'redis'])
            ->assertSee(__('apps.usage.cpu', ['value' => Units::percent(0.1)]))->assertDontSee(Units::bytes(13107200));
        Livewire::actingAs($admin)->test(AppUsageCell::class, ['app' => $this->project, 'service' => 'gone'])->assertSee('–');
        // Fresh: no new reading.
        Queue::assertPushed(ReadAppUsage::class, 1);

        $this->actingAs($admin)->get('/apps')->assertOk()->assertSee(__('apps.fields.usage_total'))->assertSee(__('apps.fields.usage_per_service'));
        $this->actingAs($admin)->get("/apps/{$this->project->id}")->assertOk()->assertSee(__('apps.fields.usage'));
    }

    public function test_a_failed_reading_ends_the_waiting_and_keeps_nothing(): void
    {
        Queue::fake();
        $runner = $this->runner([]);
        (new ReadAppUsage($this->server->id))->handle($runner);
        $this->assertNull(AppUsage::forApp($this->project));

        AppUsage::refresh($this->server);
        Queue::assertPushed(ReadAppUsage::class, 1);
    }

    public function test_only_application_servers_are_asked(): void
    {
        $web = Server::factory()->create();
        $runner = $this->runner(['app-stats' => ['cpus' => 1, 'memory_bytes' => 1, 'containers' => []]]);
        (new ReadAppUsage($web->id))->handle($runner);
        $this->assertSame([], $runner->scripts());
    }

    public function test_a_removed_app_leaves_the_cell_empty_without_polling(): void
    {
        Queue::fake();
        $admin = $this->admin();
        $cell = Livewire::actingAs($admin)->test(AppUsageCell::class, ['app' => $this->project]);
        $this->project->delete();

        $cell->call('poll')->assertSee('–')->assertDontSeeHtml('wire:poll');
        Queue::assertNothingPushed();
    }

    public function test_customers_see_no_usage(): void
    {
        Livewire::actingAs(User::factory()->create())->test(AppUsageCell::class, ['app' => $this->project])->assertForbidden();
        Queue::fake();
        $this->actingAs($this->admin());
        $cell = Livewire::test(AppUsageCell::class, ['app' => $this->project]);
        $this->actingAs(User::factory()->create());
        $cell->call('poll')->assertForbidden();
        Queue::assertNothingPushed();
    }
}
