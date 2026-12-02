<?php

namespace Tests\Feature;

use App\Enums\ServerScript;
use App\Enums\SiteStatus;
use App\Enums\TaskStatus;
use App\Hetzner\HetznerCloud;
use App\Models\Database;
use App\Models\Server;
use App\Models\ServerTask;
use App\Models\Setting;
use App\Models\Site;
use App\Models\TemporarySubaccount;
use App\Models\User;
use App\Servers\ScriptCall;
use App\Servers\ScriptResult;
use App\Servers\ScriptRunner;
use App\Sites\SiteMove;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Moving a website with its backups to another server (milestone 5.1b,
 * E-203): pre-copy, pause, switch, check, and the ways back.
 */
class SiteMoveTest extends TestCase
{
    use RefreshDatabase;

    private Server $panel;

    private Server $target;

    private Site $site;

    private Database $database;

    /** @var list<int> HTTP status of the website, one per check */
    private array $http = [200, 200];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $connected = fn (int $sub) => [
            'backup_box_id' => 7, 'backup_box_name' => 'backup', 'backup_host' => 'u123456.your-storagebox.de', 'backup_path' => 'owpanel',
            'backup_subaccount_id' => $sub, 'backup_account' => "u123456-sub{$sub}", 'backup_ready' => true,
            'backup_repo_password' => str_repeat((string) $sub, 40),
            'checked_at' => now(), 'last_seen_at' => now(),
        ];
        $this->panel = Server::factory()->panel()->create(['name' => 'gw01', 'private_ipv4' => '10.0.0.2'] + $connected(1));
        $this->target = Server::factory()->create(['name' => 'web01', 'host' => '10.0.0.3', 'backend_cert' => "-----BEGIN CERTIFICATE-----\nweb01\n-----END CERTIFICATE-----\n"] + $connected(2));
        $this->site = Site::factory()->create(['server_id' => $this->panel->id, 'system_user' => 'ow38217', 'domain' => 'shop.example.de',
            'sftp_enabled' => true, 'sftp_password' => 'Secret-sftp-2026']);
        $this->site->cronJobs()->create(['schedule' => '*/5 * * * *', 'command' => 'php cron.php', 'enabled' => true]);
        $this->database = Database::factory()->create(['site_id' => $this->site->id, 'name' => 'ow38217_shop']);
        $this->fakeHttp();
    }

    private function admin(): User
    {
        return User::factory()->admin()->withTwoFactor()->create();
    }

    /**
     * Hetzner for the temporary subaccounts, and the website itself for
     * the HTTP check.
     */
    private function fakeHttp(): void
    {
        Setting::put(Setting::HETZNER_TOKEN, Crypt::encryptString(str_repeat('t', 64)));
        HetznerCloud::$pollMicroseconds = 0;
        $subs = new \ArrayObject;
        Http::fake(function (Request $request) use ($subs) {
            if (str_contains($request->url(), 'shop.example.de')) {
                $status = array_shift($this->http) ?? 200;

                return $status === 0 ? throw new ConnectionException('down') : Http::response('ok', $status);
            }
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            if ($request->method() === 'POST' && $path === '/v1/storage_boxes/7/subaccounts') {
                $id = 10 + count($subs);
                $subs[$id] = ['id' => $id, 'username' => "u123456-sub{$id}", 'server' => "u123456-sub{$id}.your-storagebox.de", 'home_directory' => $request->data()['home_directory']];

                return Http::response(['subaccount' => ['id' => $id], 'action' => ['id' => 100 + $id, 'status' => 'running']], 201);
            }
            if (preg_match('#^/v1/storage_boxes/7/subaccounts/(\d+)$#', $path, $m)) {
                if ($request->method() === 'DELETE') {
                    return Http::response(['action' => ['id' => 400, 'status' => 'running']], 201);
                }

                return Http::response(['subaccount' => $subs[(int) $m[1]] ?? []]);
            }

            return Http::response(['action' => ['status' => 'success']]);
        });
    }

    /**
     * Answers every script with success, the inventory with the given
     * counts per server name, and fails the n-th call of "<server> <script>".
     *
     * @param  array<string, int>  $fail  "web01 db-create" => 1
     * @param  array<string, array<string, mixed>>  $inventory  server name => result
     */
    private function runner(array $fail = [], array $inventory = []): object
    {
        $runner = new class($fail, $inventory) implements ScriptRunner
        {
            /** @var list<array{server: string, call: ScriptCall}> */
            public array $calls = [];

            /** @var array<string, int> */
            private array $seen = [];

            /**
             * @param  array<string, int>  $fail
             * @param  array<string, array<string, mixed>>  $inventory
             */
            public function __construct(private array $fail, private array $inventory) {}

            public function run(Server $server, ScriptCall $call, callable $onOutput): ScriptResult
            {
                $this->calls[] = ['server' => $server->name, 'call' => $call];
                $key = $server->name.' '.$call->script->value;
                $this->seen[$key] = ($this->seen[$key] ?? 0) + 1;
                $script = $call->script->value;
                $result = ['ok' => true, 'script' => $script];
                if (($this->fail[$key] ?? null) === $this->seen[$key]) {
                    $result = ['ok' => false, 'script' => $script, 'error' => 'test_failed'];
                } elseif ($script === 'site-inventory') {
                    $result += $this->inventory[$server->name] ?? ['user' => 'ow38217', 'files' => 3, 'bytes' => 1200,
                        'databases' => [['name' => 'ow38217_shop', 'tables' => [['table' => bin2hex('orders'), 'rows' => 5]]]]];
                } elseif ($script === 'backup-copy') {
                    $result += ['source' => 2, 'target' => 2, 'copied' => 2];
                } elseif ($script === 'gateway-site') {
                    $result += ['tls' => true, 'www_tls' => false, 'certificate_expires' => 1_900_000_000];
                }
                $line = json_encode($result)."\n";
                $onOutput($line);

                return ScriptResult::fromOutput($script, $line, $result['ok'] ? 0 : 1);
            }

            /**
             * @return list<string>
             */
            public function steps(): array
            {
                return array_map(fn (array $entry) => $entry['server'].' '.trim($entry['call']->script->value.' '.implode(' ', array_filter(
                    $entry['call']->arguments, fn (string $argument) => ! in_array($argument, ['--keep-daily', '--keep-weekly', '--keep-monthly'], true) && ! ctype_digit($argument)))), $this->calls);
            }
        };
        $this->app->instance(ScriptRunner::class, $runner);

        return $runner;
    }

    private function startMove(): TestResponse
    {
        return $this->actingAs($this->admin())->post("/sites/{$this->site->id}/move", ['server' => $this->target->id, 'confirm' => '1']);
    }

    public function test_the_website_moves_through_all_steps_and_the_old_state_goes(): void
    {
        $runner = $this->runner();
        $this->actingAs($this->admin())->get("/sites/{$this->site->id}/move")->assertOk()
            ->assertSee('Neuer Server')->assertSee('web01');

        $this->startMove()->assertRedirect("/sites/{$this->site->id}/move");

        $gatewayToTarget = 'gw01 gateway-site --domain shop.example.de --user ow38217 --backend-id '.$this->target->backendId().' --backend 10.0.0.3 --backend-cert --body --timeout';
        $this->assertSame([
            // 1. Online: backup, copy, backend on the target, restore.
            'gw01 site-backup --user ow38217 --manual',
            'gw01 backup-copy --site ow38217 --source-host u123456.your-storagebox.de --source-account u123456-sub10 --target-host u123456.your-storagebox.de --target-account u123456-sub11',
            'web01 site-create --domain shop.example.de --type php --user ow38217 --https --listen 10.0.0.3 --gateway 10.0.0.2 --php 8.5 --php-memory --php-upload --php-time --php-processes --php-errors off',
            'web01 db-create --name ow38217_shop',
            'web01 site-restore --user ow38217 --snapshot latest --scope all',
            // 2. Pause: page, rest, last changes, counting.
            'gw01 gateway-site --domain shop.example.de --user ow38217 --backend-id '.$this->panel->backendId().' --backend 127.0.0.1 --suspended --body --timeout',
            'gw01 site-suspend --user ow38217',
            'gw01 site-backup --user ow38217 --manual',
            'gw01 backup-copy --site ow38217 --source-host u123456.your-storagebox.de --source-account u123456-sub12 --target-host u123456.your-storagebox.de --target-account u123456-sub13',
            'web01 site-restore --user ow38217 --snapshot latest --scope all',
            'gw01 site-inventory --user ow38217',
            'web01 site-inventory --user ow38217',
            // 3. Switch, then cron jobs and SFTP on the target.
            $gatewayToTarget,
            'web01 site-cron --user ow38217',
            'web01 site-sftp --user ow38217 --state on',
            // 4. The old state goes; the gateway part stays on the panel server.
            'gw01 site-delete --user ow38217 --backend-only --backups',
        ], $runner->steps());

        // The gateway pins the certificate of the target, not the source.
        $switch = collect($runner->calls)->first(fn (array $entry) => $entry['call']->script === ServerScript::GatewaySite && in_array('--backend-cert', $entry['call']->arguments, true));
        $this->assertStringContainsString('web01', (string) $switch['call']->stdin);
        $this->assertSame($this->database->password."\n", collect($runner->calls)->first(fn (array $entry) => $entry['call']->script === ServerScript::DbCreate)['call']->stdin);

        $site = $this->site->fresh();
        $this->assertTrue($site->server->is($this->target));
        // The databases moved with the website.
        $this->assertSame($this->target->id, $this->database->fresh()->server_id);
        $this->assertSame(SiteMove::DONE, $site->move_state);
        $this->assertFalse($site->isMoving());
        $this->assertNull($site->move_source_id);
        $this->assertSame(SiteStatus::Active, $site->status);
        $this->assertTrue($site->move_report['check']['ok']);
        $this->assertSame(['before' => 200, 'after' => 200], $site->move_report['check']['http']);
        $this->assertSame(SiteStatus::Active, $this->database->fresh()->status);
        $this->assertSame(0, TemporarySubaccount::whereNull('removed_at')->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'site.move_started']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'site.moved']);

        $this->actingAs($this->admin())->get("/sites/{$site->id}/move")->assertOk()->assertSee('Umgezogen.')->assertSee('stimmt');
    }

    public function test_a_failure_before_the_pause_leaves_the_website_on_its_server(): void
    {
        $runner = $this->runner(['web01 db-create' => 1]);
        $this->startMove()->assertRedirect();

        $steps = $runner->steps();
        $this->assertSame('web01 db-create --name ow38217_shop', $steps[3]);
        // Only the half-built state on the target goes.
        $this->assertSame(['web01 site-delete --user ow38217 --backend-only --backups'], array_slice($steps, 4));

        $site = $this->site->fresh();
        $this->assertTrue($site->server->is($this->panel));
        $this->assertSame(SiteMove::FAILED, $site->move_state);
        $this->assertFalse($site->isMoving());
        $this->assertSame('db-create', $site->move_report['failed_step']['script']);
        // Neither the website nor its database are marked as failed.
        $this->assertSame(SiteStatus::Active, $site->status);
        $this->assertSame(SiteStatus::Active, $this->database->fresh()->status);
        $this->assertTrue(ServerTask::where('error', ServerTask::SKIPPED)->where('script', ServerScript::SiteRestore->value)->exists());
    }

    public function test_a_failure_during_the_pause_takes_the_website_back(): void
    {
        // The second restore on the target fails.
        $runner = $this->runner(['web01 site-restore' => 2]);
        $this->startMove()->assertRedirect();

        $this->assertSame([
            'gw01 site-unsuspend --user ow38217',
            'gw01 gateway-site --domain shop.example.de --user ow38217 --backend-id '.$this->panel->backendId().' --backend 127.0.0.1 --body --timeout',
            'web01 site-delete --user ow38217 --backend-only --backups',
        ], array_slice($runner->steps(), 10));

        $site = $this->site->fresh();
        $this->assertTrue($site->server->is($this->panel));
        $this->assertSame(SiteMove::FAILED, $site->move_state);
        $this->assertFalse($site->isMoving());
    }

    public function test_differences_keep_the_old_state_until_an_administrator_decides(): void
    {
        $runner = $this->runner(inventory: ['web01' => ['user' => 'ow38217', 'files' => 3, 'bytes' => 1200,
            'databases' => [['name' => 'ow38217_shop', 'tables' => [['table' => bin2hex('orders'), 'rows' => 4]]]]]]);
        $this->startMove()->assertRedirect();

        $site = $this->site->fresh();
        $this->assertSame(SiteMove::KEPT, $site->move_state);
        $this->assertTrue($site->server->is($this->target));
        $this->assertTrue($site->moveSource->is($this->panel));
        $this->assertTrue($site->isMoving());
        $this->assertFalse($site->move_report['check']['checks']['databases']);
        $this->assertSame([['database' => 'ow38217_shop', 'table' => 'orders', 'source' => 5, 'target' => 4]], $site->move_report['check']['differences']);
        $this->assertNotContains('gw01 site-delete --user ow38217 --backend-only --backups', $runner->steps());

        $admin = $this->admin();
        $this->actingAs($admin)->get("/sites/{$site->id}/move")->assertOk()
            ->assertSee('weicht ab')->assertSee('ow38217_shop.orders: 5 → 4')->assertSee('Alten Stand entfernen')->assertSee('Zurück nach gw01');

        // Nothing else may change meanwhile.
        $this->actingAs($admin)->post("/sites/{$site->id}/cron", ['schedule' => '0 * * * *', 'command' => 'php x.php'])
            ->assertSessionHas('error', __('sites.move.blocked'));

        $this->actingAs($admin)->post("/sites/{$site->id}/move/remove")->assertSessionHasErrors('confirm');
        $this->actingAs($admin)->post("/sites/{$site->id}/move/remove", ['confirm' => '1'])->assertRedirect();
        $this->assertSame('gw01 site-delete --user ow38217 --backend-only --backups', last($runner->steps()));
        $site->refresh();
        $this->assertSame(SiteMove::DONE, $site->move_state);
        $this->assertFalse($site->isMoving());
        $this->assertTrue($site->server->is($this->target));
    }

    public function test_after_a_kept_move_the_website_can_go_back(): void
    {
        $this->http = [200, 500];
        $runner = $this->runner();
        $this->startMove()->assertRedirect();
        $site = $this->site->fresh();
        $this->assertSame(SiteMove::KEPT, $site->move_state);
        $this->assertFalse($site->move_report['check']['checks']['http']);

        $count = count($runner->calls);
        $this->actingAs($this->admin())->post("/sites/{$site->id}/move/return", ['confirm' => '1'])->assertRedirect();
        $this->assertSame([
            'web01 site-suspend --user ow38217',
            'gw01 site-unsuspend --user ow38217',
            'gw01 gateway-site --domain shop.example.de --user ow38217 --backend-id '.$this->panel->backendId().' --backend 127.0.0.1 --body --timeout',
            'web01 site-delete --user ow38217 --backend-only',
        ], array_slice($runner->steps(), $count));

        $site->refresh();
        $this->assertSame(SiteMove::RETURNED, $site->move_state);
        $this->assertTrue($site->server->is($this->panel));
        $this->assertSame($this->panel->id, $this->database->fresh()->server_id);
        $this->assertFalse($site->isMoving());
    }

    public function test_only_possible_moves_start(): void
    {
        $runner = $this->runner();
        $admin = $this->admin();

        // Without a connected backup on the target.
        $this->target->forceFill(['backup_ready' => false])->save();
        $this->actingAs($admin)->post("/sites/{$this->site->id}/move", ['server' => $this->target->id, 'confirm' => '1'])->assertSessionHasErrors('server');
        $this->target->forceFill(['backup_ready' => true, 'last_seen_at' => now()->subHour()])->save();
        $this->assertSame('offline', SiteMove::refusal($this->site->fresh(), $this->target->fresh()));
        $this->target->forceFill(['last_seen_at' => now()])->save();

        // The confirmation is needed, and the own server is no target.
        $this->actingAs($admin)->post("/sites/{$this->site->id}/move", ['server' => $this->target->id])->assertSessionHasErrors('confirm');
        $this->actingAs($admin)->post("/sites/{$this->site->id}/move", ['server' => $this->panel->id, 'confirm' => '1'])->assertSessionHasErrors('server');

        $this->site->forceFill(['suspended_at' => now(), 'suspended_by' => 'admin'])->save();
        $this->assertSame('suspended', SiteMove::refusal($this->site->fresh(), $this->target));
        $this->assertSame([], $runner->calls);
    }

    public function test_customers_see_nothing_of_a_move_and_cannot_change_the_website_meanwhile(): void
    {
        $this->runner(inventory: ['web01' => ['user' => 'ow38217', 'files' => 2, 'bytes' => 1200, 'databases' => []]]);
        $customer = User::factory()->create();
        $this->site->forceFill(['customer_id' => $customer->customer_id])->save();
        $this->database->refresh();

        $this->actingAs($customer)->get("/sites/{$this->site->id}/move")->assertForbidden();
        $this->actingAs($customer)->post("/sites/{$this->site->id}/move", ['server' => $this->target->id, 'confirm' => '1'])->assertForbidden();

        $this->startMove();
        $site = $this->site->fresh();
        $this->assertSame(SiteMove::KEPT, $site->move_state);

        $this->actingAs($customer)->get("/my/sites/{$site->id}")->assertOk()->assertDontSee('Umzug');
        $this->actingAs($customer)->post("/my/sites/{$site->id}/cron", ['schedule' => '0 * * * *', 'command' => 'php x.php'])
            ->assertSessionHas('error', __('my.move_blocked'));
    }

    public function test_backend_only_deletion_and_the_inventory_call(): void
    {
        $this->assertSame(['--user', 'ow38217'], ScriptCall::siteDelete('ow38217')->arguments);
        $this->assertSame(['--user', 'ow38217', '--backend-only'], ScriptCall::siteDelete('ow38217', true)->arguments);
        $this->assertSame(['--user', 'ow38217', '--backend-only', '--backups'], ScriptCall::siteDelete('ow38217', true, true)->arguments);
        $this->assertSame(['--user', 'ow38217'], ScriptCall::siteInventory('ow38217')->arguments);
        $this->expectException(\InvalidArgumentException::class);
        ScriptCall::siteInventory('ow10000');
    }

    public function test_the_steps_of_later_phases_show_as_waiting_from_the_start(): void
    {
        Queue::fake();
        $this->runner();
        $this->startMove()->assertRedirect();
        $site = $this->site->fresh();
        $this->assertSame(SiteMove::PREPARING, $site->move_state);

        $planned = array_map(fn (array $step) => $step['server']->name.' '.$step['script']->value, SiteMove::plannedSteps($site));
        $this->assertSame([
            'gw01 gateway-site', 'gw01 site-suspend', 'gw01 site-backup', 'gw01 backup-copy', 'web01 site-restore',
            'gw01 site-inventory', 'web01 site-inventory',
            'gw01 gateway-site', 'web01 site-cron', 'web01 site-sftp',
            'gw01 site-delete',
        ], $planned);
        $this->actingAs($this->admin())->get("/sites/{$site->id}/move")->assertOk()
            ->assertSee('Inhalt der Webseite zählen')->assertSee('Vorkopie läuft');

        $site->forceFill(['move_state' => SiteMove::SWITCHING])->save();
        $this->assertSame(['gw01 site-delete'], array_map(fn (array $step) => $step['server']->name.' '.$step['script']->value, SiteMove::plannedSteps($site->fresh())));
        $site->forceFill(['move_state' => SiteMove::KEPT])->save();
        $this->assertSame([], SiteMove::plannedSteps($site->fresh()));
    }

    public function test_a_finished_task_of_an_earlier_move_changes_nothing(): void
    {
        $this->site->forceFill(['move_target_id' => $this->target->id, 'move_state' => SiteMove::PREPARING, 'move_batch' => 'move:new'])->save();
        $old = ServerTask::factory()->create(['server_id' => $this->target->id, 'site_id' => $this->site->id, 'script' => ServerScript::SiteCreate->value,
            'status' => TaskStatus::Failed->value, 'batch' => 'move:old']);
        SiteMove::taskFinished($old);
        $this->assertSame(SiteMove::PREPARING, $this->site->fresh()->move_state);
    }
}
