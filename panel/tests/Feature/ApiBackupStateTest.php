<?php

namespace Tests\Feature;

use App\Enums\ServerScript;
use App\Enums\TaskStatus;
use App\Models\ApiToken;
use App\Models\Customer;
use App\Models\Server;
use App\Models\ServerTask;
use App\Models\Site;
use App\Servers\ScriptCall;
use App\Servers\ScriptRunner;
use App\Sites\SiteMove;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Fakes\ScriptedRunner;
use Tests\TestCase;

/**
 * State of the backups of a website in the API (E-270).
 */
class ApiBackupStateTest extends TestCase
{
    use RefreshDatabase;

    private const KEEP = ['daily' => 7, 'weekly' => 4, 'monthly' => 6];

    private function site(array $server = []): Site
    {
        $server = Server::factory()->create($server + ['backup_box_id' => 7, 'backup_box_name' => 'box1', 'backup_host' => 'u1.your-storagebox.de', 'backup_ready' => true]);

        return Site::factory()->create(['server_id' => $server->id, 'customer_id' => Customer::factory()->create()->id]);
    }

    private function backUp(Site $site, bool $succeeds, bool $manual = false, ?string $batch = null): void
    {
        $this->app->instance(ScriptRunner::class, new ScriptedRunner($succeeds ? ['site-backup' => ['snapshot' => '85f2cfc3']] : []));
        ServerTask::start($site->server, ScriptCall::siteBackup($site->system_user, $manual, self::KEEP), null, $site, batch: $batch);
    }

    /**
     * @return array{state: string, last_success_at: ?string}
     */
    private function state(Site $site): array
    {
        [, $plain] = ApiToken::issue('Homepage '.Str::random(6), ['sites:read'], [], null, null);

        return $this->withToken($plain)->getJson('/api/v1/sites/'.$site->id)->assertOk()->json('data.backup');
    }

    public function test_the_state_follows_the_backups(): void
    {
        $this->travelTo('2026-12-30 01:30:00');
        $site = $this->site();
        $this->assertSame(['state' => 'none', 'last_success_at' => null], $this->state($site));

        $this->backUp($site, true);
        $first = ['state' => 'ok', 'last_success_at' => '2026-12-30T01:30:00Z'];
        $this->assertSame($first, $this->state($site));

        // By hand and failed: no alarm. Scheduled and failed: the last success stays.
        $this->travel(1)->hours();
        $this->backUp($site, false, manual: true);
        $this->assertSame($first, $this->state($site));
        $this->backUp($site, false);
        $this->assertSame(['state' => 'failed'] + $first, $this->state($site));

        // A successful one by hand ends the failure.
        $this->travel(1)->hours();
        $this->backUp($site, true, manual: true);
        $this->assertSame(['state' => 'ok', 'last_success_at' => '2026-12-30T03:30:00Z'], $this->state($site));
    }

    public function test_switched_off_backups_are_none_and_keep_the_last_success(): void
    {
        $this->travelTo('2026-12-30 01:30:00');
        $site = $this->site();
        $this->backUp($site, true);
        $off = ['state' => 'none', 'last_success_at' => '2026-12-30T01:30:00Z'];

        $site->fresh()->forceFill(['backup_enabled' => false])->save();
        $this->assertSame($off, $this->state($site));

        $site->fresh()->forceFill(['backup_enabled' => true])->save();
        $this->assertSame('ok', $this->state($site)['state']);
        $site->server->forceFill(['backup_box_id' => null])->save();
        $this->assertSame($off, $this->state($site));
    }

    public function test_the_backup_of_a_move_counts_only_when_it_succeeded(): void
    {
        $site = $this->site();
        $task = fn (TaskStatus $status) => ServerTask::factory()->create([
            'server_id' => $site->server_id, 'site_id' => $site->id, 'script' => ServerScript::SiteBackup, 'arguments' => ['--user', $site->system_user],
            'status' => $status, 'batch' => SiteMove::BATCH_PREFIX.'x', 'finished_at' => now(),
        ]);

        $site->backupFinished($task(TaskStatus::Failed));
        $this->assertSame('none', $site->fresh()->backupState());
        $site->backupFinished($task(TaskStatus::Succeeded));
        $this->assertSame('ok', $site->fresh()->backupState());
    }

    public function test_the_migration_fills_the_state_from_the_tasks(): void
    {
        $this->travelTo('2026-12-30 01:30:00');
        [$ok, $failed, $manual, $move, $never] = [$this->site(), $this->site(), $this->site(), $this->site(), $this->site()];
        $task = fn (Site $site, TaskStatus $status, int $hoursAgo, array $more = []) => ServerTask::factory()->create($more + [
            'server_id' => $site->server_id, 'site_id' => $site->id, 'script' => ServerScript::SiteBackup, 'arguments' => ['--user', $site->system_user],
            'status' => $status, 'finished_at' => now()->subHours($hoursAgo),
        ]);
        $task($ok, TaskStatus::Failed, 5);
        $task($ok, TaskStatus::Succeeded, 3);
        $task($failed, TaskStatus::Succeeded, 30);
        $task($failed, TaskStatus::Failed, 6);
        $task($manual, TaskStatus::Succeeded, 30);
        $task($manual, TaskStatus::Failed, 1, ['arguments' => ['--user', $manual->system_user, '--manual']]);
        $task($move, TaskStatus::Failed, 1, ['batch' => SiteMove::BATCH_PREFIX.'x']);

        $migration = require database_path('migrations/2026_12_30_000001_add_backup_state_to_sites.php');
        $migration->down();
        $migration->up();

        $this->assertSame(['ok', 'failed', 'ok', 'none', 'none'], array_map(fn (Site $site) => $site->fresh()->backupState(), [$ok, $failed, $manual, $move, $never]));
        $this->assertSame(now()->subHours(30)->toDateTimeString(), $failed->fresh()->backup_succeeded_at->toDateTimeString());
    }

    public function test_the_list_needs_no_query_per_website(): void
    {
        $customer = Customer::factory()->create();
        [, $plain] = ApiToken::issue('Homepage', ['sites:read'], [], null, null);
        $count = function () use ($customer, $plain): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->withToken($plain)->getJson("/api/v1/customers/{$customer->id}/sites")->assertOk();

            return count(DB::getQueryLog());
        };

        Site::factory()->create(['customer_id' => $customer->id]);
        $count();
        $one = $count();
        Site::factory()->count(4)->create(['customer_id' => $customer->id]);
        $this->assertSame($one, $count());
    }
}
