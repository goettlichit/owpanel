<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Enums\SiteStatus;
use App\Jobs\DeliverWebhooks;
use App\Models\Alert;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\Package;
use App\Models\Server;
use App\Models\ServerTask;
use App\Models\Setting;
use App\Models\Site;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Notify\AlertChecker;
use App\Servers\ScriptCall;
use App\Servers\ScriptRunner;
use App\Support\PublicUrl;
use App\Webhooks\WebhookEvent;
use App\Webhooks\Webhooks;
use App\Webhooks\WebhookSender;
use App\Webhooks\WebhookSettings;
use App\Webhooks\WebhookStates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\Fakes\ScriptedRunner;
use Tests\TestCase;

/**
 * Webhooks to the external system (E-269).
 */
class WebhookTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://shop.example.com/hooks/owpanel.php?key=geheim';

    protected function setUp(): void
    {
        parent::setUp();
        PublicUrl::$resolver = fn (string $host) => match ($host) {
            'shop.example.com' => ['93.184.216.34'],
            'intern.example.com' => ['10.0.0.5'],
            default => [],
        };
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        PublicUrl::$resolver = null;
        parent::tearDown();
    }

    private function turnOn(): string
    {
        WebhookSettings::save(self::URL, array_column(WebhookEvent::cases(), 'value'));

        return WebhookSettings::renewSecret();
    }

    private function site(?Customer $customer = null, array $values = []): Site
    {
        return Site::factory()->create($values + ['customer_id' => ($customer ?? Customer::factory()->create())->id]);
    }

    /**
     * @return list<string>
     */
    private function types(): array
    {
        return WebhookDelivery::orderBy('created_at')->orderBy('id')->pluck('type')->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function last(): array
    {
        return json_decode(WebhookDelivery::orderByDesc('id')->firstOrFail()->payload, true);
    }

    public function test_only_administrators_reach_the_page(): void
    {
        $customer = User::factory()->create(['role' => Role::Customer, 'customer_id' => Customer::factory()->create()->id]);
        $this->turnOn();
        foreach ([['get', ''], ['put', ''], ['post', '/secret'], ['post', '/test'], ['delete', '']] as [$method, $path]) {
            $this->actingAs($customer)->{$method}('/settings/api/webhooks'.$path)->assertForbidden();
        }
        $delivery = Webhooks::store('site.created', []);
        $this->actingAs($customer)->post("/settings/api/webhooks/{$delivery->id}/resend")->assertForbidden();
        $this->assertTrue(WebhookSettings::configured());
        Http::assertNothingSent();
    }

    public function test_the_secret_is_shown_once_and_stored_encrypted(): void
    {
        $admin = User::factory()->admin()->withTwoFactor()->create();
        $this->actingAs($admin)->put('/settings/api/webhooks', ['url' => self::URL, 'events' => ['site.deleted', 'site.created']])
            ->assertRedirect('/settings/api/webhooks');

        $secret = (string) WebhookSettings::secret();
        $this->assertStringStartsWith('owh_', $secret);
        $this->assertSame(['site.created', 'site.deleted'], WebhookSettings::events());
        $this->get('/settings/api/webhooks')->assertOk()->assertSee($secret);
        $this->get('/settings/api/webhooks')->assertOk()->assertDontSee($secret);

        // Saving again keeps it, renewing replaces it.
        $this->put('/settings/api/webhooks', ['url' => self::URL, 'events' => ['site.created']])->assertSessionHas('status');
        $this->assertSame($secret, WebhookSettings::secret());
        $this->post('/settings/api/webhooks/secret');
        $this->assertNotSame($secret, WebhookSettings::secret());

        $stored = Setting::pluck('value')->implode(' ').AuditLog::all()->toJson();
        foreach ([$secret, (string) WebhookSettings::secret(), 'geheim'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $stored);
        }
    }

    public function test_unsafe_addresses_and_unknown_events_are_refused(): void
    {
        $this->actingAs(User::factory()->admin()->withTwoFactor()->create());
        foreach (['http://shop.example.com/', 'https://intern.example.com/', 'https://127.0.0.1/', 'https://[::1]/', 'https://unbekannt.example.com/', 'shop'] as $url) {
            $this->put('/settings/api/webhooks', ['url' => $url, 'events' => ['site.created']])->assertSessionHasErrors('url');
        }
        $this->put('/settings/api/webhooks', ['url' => self::URL, 'events' => ['site.unknown']])->assertSessionHasErrors('events.0');
        $this->put('/settings/api/webhooks', ['url' => self::URL])->assertSessionHasErrors('events');
        $this->assertFalse(WebhookSettings::configured());
    }

    public function test_the_signature_matches_a_fixed_example(): void
    {
        // The values of the example on owpanel.org.
        $this->assertSame(
            't=1798628400,v1='.hash_hmac('sha256', '1798628400.{"id":"01"}', 'owh_example'),
            WebhookSender::signature('owh_example', '{"id":"01"}', 1798628400),
        );
        $this->assertSame('t=1798628400,v1=e1e62efb03f30986f488a57281ddbbc021420f5c0cbd0af450f51c06cfd054ce', WebhookSender::signature('owh_example', '{"id":"01"}', 1798628400));
    }

    public function test_an_event_is_sent_signed_and_without_personal_data(): void
    {
        $this->travelTo('2026-12-30 10:00:00');
        $secret = $this->turnOn();
        Http::fake(['*' => Http::response('Antwort des Ziels', 204)]);
        $customer = Customer::factory()->create(['external_id' => 'kd1234']);
        $site = $this->site($customer, ['suspend_note' => 'Rechnung offen']);
        Webhooks::site(WebhookEvent::SiteSuspended, $site);

        $delivery = WebhookDelivery::sole();
        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) use ($secret, $delivery) {
            $this->assertSame(self::URL, $request->url());
            $this->assertSame($delivery->payload, $request->body());
            $this->assertSame(['application/json'], $request->header('Content-Type'));
            $this->assertSame([WebhookSender::signature($secret, $request->body(), now()->getTimestamp())], $request->header('OWPanel-Signature'));

            return true;
        });
        $this->assertSame([
            'id' => $delivery->id,
            'type' => 'site.suspended',
            'occurred_at' => '2026-12-30T10:00:00Z',
            'data' => ['customer_id' => $customer->id, 'external_id' => 'kd1234', 'site_id' => $site->id, 'domain' => $site->domain],
        ], json_decode($delivery->payload, true));
        $this->assertSame(['delivered', 204, null, 1], [$delivery->status, $delivery->http_status, $delivery->error, $delivery->attempts]);
        $this->assertStringNotContainsString('Antwort', $delivery->toJson());
    }

    public function test_repetitions_follow_the_schedule_with_a_new_time_and_the_same_id(): void
    {
        $this->travelTo('2026-12-30 10:00:00');
        $this->turnOn();
        Http::fake(['*' => Http::response('', 500)]);
        Webhooks::site(WebhookEvent::SiteCreated, $this->site());
        (new AlertChecker)->run();

        foreach (WebhookDelivery::RETRIES as $i => $seconds) {
            $delivery = WebhookDelivery::sole();
            $this->assertSame(['pending', $i + 1], [$delivery->status, $delivery->attempts]);
            $this->assertEquals(now()->addSeconds($seconds), $delivery->next_attempt_at);
            $this->travel($seconds - 1)->seconds();
            DeliverWebhooks::dispatch();
            Http::assertSentCount($i + 1);
            $this->travel(1)->seconds();
            DeliverWebhooks::dispatch();
            Http::assertSentCount($i + 2);
        }
        $delivery = WebhookDelivery::sole();
        $this->assertSame(['failed', 6, 500, 'status', null], [$delivery->status, $delivery->attempts, $delivery->http_status, $delivery->error, $delivery->next_attempt_at]);

        $sent = Http::recorded()->map(fn (array $pair) => $pair[0]);
        $this->assertCount(1, $sent->map->body()->unique());
        $this->assertCount(6, $sent->map(fn (Request $request) => $request->header('OWPanel-Signature')[0])->unique());

        // Reported after the last attempt, and gone once it got through.
        (new AlertChecker)->run();
        $this->assertNull(Alert::where('key', 'webhook_failed')->sole()->resolved_at);
        $this->travel(1)->minutes();
        Http::swap(new Factory);
        Http::fake(['*' => Http::response()]);
        $this->actingAs(User::factory()->admin()->withTwoFactor()->create())->post("/settings/api/webhooks/{$delivery->id}/resend")->assertSessionHas('status');
        $this->assertSame('delivered', $delivery->fresh()->status);
        (new AlertChecker)->run();
        $this->assertNotNull(Alert::where('key', 'webhook_failed')->sole()->resolved_at);
        $this->post("/settings/api/webhooks/{$delivery->id}/resend")->assertNotFound();
    }

    public function test_a_dead_target_gets_one_attempt_per_run(): void
    {
        $this->turnOn();
        Queue::fake();
        foreach (range(1, 3) as $i) {
            Webhooks::site(WebhookEvent::SiteCreated, $this->site());
        }
        Http::fake(fn () => throw new ConnectionException('cURL error 28: timed out for '.self::URL));
        (new DeliverWebhooks)->handle();
        $this->assertSame(1, WebhookDelivery::where('attempts', 1)->where('error', 'timeout')->count());
        $this->assertSame(2, WebhookDelivery::where('attempts', 0)->count());
    }

    public function test_redirects_and_internal_addresses_are_not_followed(): void
    {
        $this->turnOn();
        Http::fake(['*' => Http::response('', 302, ['Location' => 'https://127.0.0.1/'])]);
        Webhooks::site(WebhookEvent::SiteCreated, $this->site());
        Http::assertSentCount(1);
        $this->assertSame(302, WebhookDelivery::sole()->http_status);

        // The name points inside by now: checked again before each attempt.
        PublicUrl::$resolver = fn () => ['127.0.0.1'];
        $this->travel(2)->minutes();
        DeliverWebhooks::dispatch();
        Http::assertSentCount(1);
        $this->assertSame('internal', WebhookDelivery::sole()->error);
    }

    public function test_nothing_is_reported_without_customer_choice_or_commit(): void
    {
        Queue::fake();
        $site = $this->site();
        Webhooks::site(WebhookEvent::SiteCreated, $site);
        $this->turnOn();
        Webhooks::site(WebhookEvent::SiteCreated, Site::factory()->create(['customer_id' => null]));
        WebhookSettings::save(self::URL, ['site.deleted']);
        Webhooks::site(WebhookEvent::SiteCreated, $site);
        try {
            DB::transaction(function () use ($site) {
                Webhooks::site(WebhookEvent::SiteDeleted, $site);
                throw new RuntimeException('rolled back');
            });
        } catch (RuntimeException) {
        }
        $this->assertSame(0, WebhookDelivery::count());
        Queue::assertNothingPushed();
    }

    public function test_changing_the_owner_reports_both_customers(): void
    {
        $this->turnOn();
        Queue::fake();
        $this->actingAs(User::factory()->admin()->withTwoFactor()->create());
        [$a, $b] = [Customer::factory()->create(), Customer::factory()->create()];
        $site = $this->site($a);

        $this->patch("/sites/{$site->id}/customer", ['customer' => $b->id])->assertSessionHasNoErrors();
        $this->patch("/sites/{$site->id}/customer", ['customer' => $b->id])->assertSessionHasNoErrors();
        $this->assertSame(['site.unassigned', 'site.assigned'], $this->types());
        $this->assertSame([$a->id, $b->id], WebhookDelivery::orderBy('id')->get()->map(fn ($d) => json_decode($d->payload, true)['data']['customer_id'])->all());

        $this->patch("/sites/{$site->id}/customer", ['customer' => ''])->assertSessionHasNoErrors();
        $this->assertSame(['site.unassigned', 'site.assigned', 'site.unassigned'], $this->types());
    }

    public function test_the_life_of_a_website_is_reported(): void
    {
        $this->turnOn();
        Http::fake(['*' => Http::response()]);
        $server = Server::factory()->create();
        $customer = Customer::factory()->create();
        $this->actingAs(User::factory()->admin()->withTwoFactor()->create());
        $run = fn (array $answers) => $this->app->instance(ScriptRunner::class, new ScriptedRunner($answers));

        $run([]);
        $this->post('/sites', ['domain' => 'shop.example.de', 'tls' => '0', 'server' => $server->id, 'customer' => $customer->id])->assertSessionHasNoErrors();
        $this->assertSame(['site.created', 'site.failed'], $this->types());

        $site = Site::sole();
        $run(['site-create' => ['tls' => false]]);
        $this->post("/sites/{$site->id}/retry");
        $this->assertSame('site.active', $this->last()['type']);

        $run([]);
        $this->delete("/sites/{$site->id}", ['confirm_domain' => 'shop.example.de']);
        $this->assertSame(['site.failed', 'delete'], [$this->last()['type'], $this->last()['data']['operation']]);
        $run(['site-delete' => []]);
        $this->delete("/sites/{$site->id}", ['confirm_domain' => 'shop.example.de']);
        $this->assertSame(0, Site::count());
        $this->assertSame(['site.deleted', $customer->id, $site->id], [$this->last()['type'], $this->last()['data']['customer_id'], $this->last()['data']['site_id']]);
        $this->assertSame(['site.created', 'site.failed', 'site.active', 'site.failed', 'site.deleted'], $this->types());
    }

    public function test_a_new_domain_is_reported_with_the_old_one(): void
    {
        $this->turnOn();
        Queue::fake([DeliverWebhooks::class]);
        $answer = ['domain' => 'new-example.de', 'tls' => true];
        $this->app->instance(ScriptRunner::class, new ScriptedRunner(['site-create' => $answer, 'gateway-site' => $answer]));
        $site = $this->site(null, ['server_id' => Server::factory()->create()->id, 'domain' => 'old-example.de', 'status' => SiteStatus::Active, 'tls' => true]);
        $this->actingAs(User::factory()->admin()->withTwoFactor()->create())
            ->post("/sites/{$site->id}/domain", ['new_domain' => 'new-example.de'])->assertSessionHasNoErrors();
        $this->assertSame(['site.domain_changed'], $this->types());
        $this->assertSame(['new-example.de', 'old-example.de'], [$this->last()['data']['domain'], $this->last()['data']['previous_domain']]);
    }

    public function test_suspending_by_hand_is_reported(): void
    {
        $this->turnOn();
        Queue::fake();
        $this->actingAs(User::factory()->admin()->withTwoFactor()->create());
        $site = $this->site(null, ['status' => SiteStatus::Active]);
        $this->post("/sites/{$site->id}/suspension", ['note' => 'Rechnung 2026-117 offen'])->assertRedirect();
        $this->assertSame(['site.suspended'], $this->types());
        $this->assertStringNotContainsString('2026-117', WebhookDelivery::sole()->payload);
        $site->tasks()->delete();
        $this->delete("/sites/{$site->id}/suspension")->assertRedirect();
        $this->assertSame(['site.suspended', 'site.unsuspended'], $this->types());
    }

    public function test_a_test_is_sent_at_once_and_never_repeated(): void
    {
        $this->turnOn();
        $this->actingAs(User::factory()->admin()->withTwoFactor()->create());
        Http::fake(['*' => Http::sequence()->push('', 200)->push('', 404)]);
        $this->post('/settings/api/webhooks/test')->assertSessionHas('status');
        $this->post('/settings/api/webhooks/test')->assertSessionHas('error');
        $this->assertSame(['delivered', 'failed'], WebhookDelivery::orderBy('id')->pluck('status')->all());
        $this->assertSame(0, WebhookDelivery::whereNotNull('next_attempt_at')->count());
        (new AlertChecker)->run();
        $this->assertSame(0, Alert::where('key', 'webhook_failed')->count());
        $this->get('/settings/api/webhooks')->assertOk()->assertSee('HTTP 404')->assertSee('webhook.test');
    }

    public function test_turning_off_discards_what_waits_and_old_entries_are_removed(): void
    {
        $this->turnOn();
        Queue::fake();
        Webhooks::site(WebhookEvent::SiteCreated, $this->site());
        $this->actingAs(User::factory()->admin()->withTwoFactor()->create())->delete('/settings/api/webhooks')->assertSessionHas('status');
        $this->assertFalse(WebhookSettings::configured());
        $this->assertSame('cancelled', WebhookDelivery::sole()->status);
        (new DeliverWebhooks)->handle();
        Http::assertNothingSent();

        $this->travel(WebhookDelivery::KEEP_DAYS + 1)->days();
        $this->artisan('model:prune', ['--model' => [WebhookDelivery::class]]);
        $this->assertSame(0, WebhookDelivery::count());
    }

    /**
     * @return list<array{string, mixed}>
     */
    private function states(string $field): array
    {
        return WebhookDelivery::orderBy('id')->get()->map(fn (WebhookDelivery $delivery) => [$delivery->type, json_decode($delivery->payload, true)['data'][$field] ?? null])->all();
    }

    public function test_a_certificate_is_reported_once_per_state(): void
    {
        $this->travelTo('2026-12-30 10:00:00');
        $this->turnOn();
        Queue::fake();
        $site = $this->site(null, ['tls' => true, 'certificate_expires_at' => now()->addDays(60)]);
        $updated = $site->fresh()->updated_at;
        Site::factory()->create(['customer_id' => null, 'tls' => true, 'certificate_expires_at' => now()->addDays(5)]);
        WebhookStates::check();
        $this->assertSame([], $this->types());

        $this->travel(45)->days();
        WebhookStates::check();
        WebhookStates::check();
        $this->travel(20)->days();
        WebhookStates::check();
        WebhookStates::check();
        $this->assertSame([['certificate.expiring', '2027-02-28T10:00:00Z'], ['certificate.expired', '2027-02-28T10:00:00Z']], $this->states('expires_at'));
        $this->assertEquals($updated, $site->fresh()->updated_at);

        // Renewed: silent, and reported anew the next time.
        $site->fresh()->forceFill(['certificate_expires_at' => now()->addDays(90)])->save();
        WebhookStates::check();
        $this->travel(80)->days();
        WebhookStates::check();
        $this->assertSame(['certificate.expiring', 'certificate.expired', 'certificate.expiring'], $this->types());
    }

    public function test_storage_is_reported_at_80_and_100_percent_per_customer(): void
    {
        $this->turnOn();
        Queue::fake();
        $customer = Customer::factory()->create(['external_id' => 'kd1234', 'package_id' => Package::factory()->create(['storage_mb' => 100])->id]);
        [$a, $b] = [$this->site($customer), $this->site($customer)];
        $use = function (int $mb) use ($a, $b): void {
            foreach ([[$a, $mb - 10], [$b, 10]] as [$site, $size]) {
                $site->forceFill(['usage_files_bytes' => $size * 1024 * 1024, 'usage_db_bytes' => 0, 'usage_measured_at' => now()])->save();
            }
            WebhookStates::check();
        };
        WebhookStates::check();
        foreach ([79, 80, 79, 81, 100, 97, 101, 90, 100, 60, 110] as $mb) {
            $use($mb);
        }
        $this->assertSame([80, 100, 100, 100], array_column($this->states('percent'), 1));
        $this->assertSame(['customer_id' => $customer->id, 'external_id' => 'kd1234', 'percent' => 80], json_decode(WebhookDelivery::orderBy('id')->first()->payload, true)['data']);
        $this->actingAs(User::factory()->admin()->withTwoFactor()->create())->get('/settings/api/webhooks')->assertOk()->assertSee('kd1234');
    }

    public function test_what_is_so_when_turned_on_is_not_reported(): void
    {
        Queue::fake();
        $customer = Customer::factory()->create(['package_id' => Package::factory()->create(['storage_mb' => 100])->id]);
        $site = $this->site($customer, ['tls' => true, 'certificate_expires_at' => now()->addDays(3)]);
        $site->forceFill(['usage_files_bytes' => 85 * 1024 * 1024, 'usage_db_bytes' => 0, 'usage_measured_at' => now()])->save();
        $this->actingAs(User::factory()->admin()->withTwoFactor()->create())
            ->put('/settings/api/webhooks', ['url' => self::URL, 'events' => array_column(WebhookEvent::cases(), 'value')])->assertSessionHasNoErrors();
        WebhookStates::check();
        $this->assertSame([], $this->types());
        $this->travel(4)->days();
        WebhookStates::check();
        $this->assertSame(['certificate.expired'], $this->types());
    }

    public function test_a_failing_backup_is_reported_once_until_it_works_again(): void
    {
        $this->travelTo('2026-12-30 01:30:00');
        $this->turnOn();
        Queue::fake([DeliverWebhooks::class]);
        $site = $this->site(null, ['server_id' => Server::factory()->create()->id]);
        $backUp = function (bool $succeeds, bool $manual = false) use ($site): void {
            $this->app->instance(ScriptRunner::class, new ScriptedRunner($succeeds ? ['site-backup' => ['snapshot' => '85f2cfc3']] : []));
            ServerTask::start($site->server, ScriptCall::siteBackup($site->system_user, $manual, ['daily' => 7, 'weekly' => 4, 'monthly' => 6]), null, $site->fresh());
        };
        $backUp(false, true);
        $this->assertSame([], $this->types());
        $backUp(false);
        $backUp(false);
        $backUp(true);
        $backUp(false);
        $this->assertSame([['backup.failed', null], ['backup.failed', '2026-12-30T01:30:00Z']], $this->states('last_success_at'));
    }
}
