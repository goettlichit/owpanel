<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\Setting;
use App\Models\Site;
use App\Models\User;
use App\Notify\AlertChecker;
use App\Notify\Channel;
use App\Notify\NotificationEvent;
use App\Notify\Notifier;
use App\Oidc\OidcSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\OidcFake;
use Tests\TestCase;

/**
 * The payment notice of a customer (E-263): set and removed by the
 * external system through the API, shown to administrators and to the
 * customer, never to another customer. Also the "Verwalten" link that
 * goes straight to Pocket ID.
 */
class PaymentNoticeTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  list<string>  $abilities
     */
    private function api(array $abilities = ['payment-notices:write']): static
    {
        [, $plain] = ApiToken::issue('Billing '.Str::random(6), $abilities, [], null, null);

        return $this->withToken($plain);
    }

    private function admin(): User
    {
        return User::factory()->admin()->withTwoFactor()->create();
    }

    private function customerUser(Customer $customer): User
    {
        return User::factory()->create(['customer_id' => $customer->id, 'password_change_required' => false]);
    }

    private function url(Customer $customer): string
    {
        return '/api/v1/customers/'.$customer->id.'/payment-notice';
    }

    public function test_the_api_sets_changes_and_removes_a_notice(): void
    {
        $customer = Customer::factory()->create();

        $this->api()->putJson($this->url($customer), ['since' => '2026-12-01', 'reference' => 'RE-2026/0042'])
            ->assertOk()
            ->assertJsonPath('data.id', $customer->id)
            ->assertJsonPath('data.payment_notice.since', '2026-12-01')
            ->assertJsonPath('data.payment_notice.reference', 'RE-2026/0042');
        $setAt = $customer->fresh()->payment_notice_at;
        $this->assertNotNull($setAt);

        $entry = AuditLog::where('action', 'customer.payment_notice_set')->sole();
        $this->assertNotNull($entry->api_token_id);
        $this->assertNull($entry->user_id);
        $this->assertSame($customer->id, $entry->subject_id);

        // Repeating changes date and reference, the first time stays.
        $this->travel(5)->minutes();
        $this->api()->putJson($this->url($customer), ['reference' => 'RE-2026/0043'])->assertOk()
            ->assertJsonPath('data.payment_notice.since', null)
            ->assertJsonPath('data.payment_notice.reference', 'RE-2026/0043');
        $this->assertTrue($customer->fresh()->payment_notice_at->equalTo($setAt));

        // An empty body is a notice without date and reference.
        $this->api()->putJson($this->url($customer), [])->assertOk()->assertJsonPath('data.payment_notice.reference', null);

        $this->api()->deleteJson($this->url($customer))->assertNoContent();
        $this->assertFalse($customer->fresh()->hasPaymentNotice());
        $this->api()->getJson('/api/v1/token')->assertOk();
        // Removing again is fine and not logged twice.
        $this->api()->deleteJson($this->url($customer))->assertNoContent();
        $this->assertSame(1, AuditLog::where('action', 'customer.payment_notice_cleared')->count());
    }

    public function test_the_input_is_checked(): void
    {
        $customer = Customer::factory()->create();

        foreach ([
            ['reference' => 'Bitte zahlen <b>sofort</b>'],
            ['reference' => str_repeat('A', 41)],
            ['reference' => 'two words'],
            ['since' => now()->addDays(2)->toDateString()],
            ['since' => '01.12.2026'],
        ] as $body) {
            $this->api()->putJson($this->url($customer), $body)->assertStatus(422)->assertJsonPath('error.code', 'invalid');
        }
        $this->assertFalse($customer->fresh()->hasPaymentNotice());

        $this->api()->putJson('/api/v1/customers/'.strtolower((string) Str::ulid()).'/payment-notice', [])->assertNotFound();
    }

    public function test_writing_and_reading_need_their_own_rights(): void
    {
        $customer = Customer::factory()->create();

        $this->api(['customers:read', 'sites:read', 'packages:read'])->putJson($this->url($customer), [])
            ->assertForbidden()->assertJsonPath('error.code', 'missing_ability');
        $this->api(['customers:read'])->deleteJson($this->url($customer))->assertForbidden();
        $this->api(['payment-notices:write'])->getJson('/api/v1/customers/'.$customer->id)->assertForbidden();
        $this->assertFalse($customer->fresh()->hasPaymentNotice());
    }

    public function test_changing_requests_have_their_own_limit(): void
    {
        $customer = Customer::factory()->create();
        $api = $this->api(['payment-notices:write', 'customers:read']);

        for ($i = 0; $i < ApiToken::WRITE_PER_MINUTE; $i++) {
            $api->putJson($this->url($customer), [])->assertOk();
        }
        $api->putJson($this->url($customer), [])->assertStatus(429)->assertJsonPath('error.code', 'rate_limited');
        // Reading is counted apart.
        $api->getJson('/api/v1/customers/'.$customer->id)->assertOk();
    }

    public function test_administrators_see_and_remove_a_notice(): void
    {
        $admin = $this->admin();
        $customer = Customer::factory()->create(['company' => 'Beispiel GmbH']);
        $other = Customer::factory()->create(['company' => 'Andere AG']);
        $customer->setPaymentNotice(now()->subDays(10), 'RE-7');

        $this->actingAs($admin)->get(route('customers.index'))->assertOk()->assertSee(__('customers.payment_notice.badge'));
        $this->actingAs($admin)->get(route('customers.show', $customer))->assertOk()
            ->assertSee(__('customers.payment_notice.title'))->assertSee('RE-7');
        $this->actingAs($admin)->get(route('customers.show', $other))->assertOk()
            ->assertDontSee(__('customers.payment_notice.clear'));
        $this->actingAs($admin)->get(route('dashboard'))->assertOk()
            ->assertSee(__('customers.payment_notice.dashboard_title').' (1)')
            ->assertSee('Beispiel GmbH')->assertDontSee('Andere AG');

        $this->actingAs($admin)->delete(route('customers.payment_notice.destroy', $customer))->assertRedirect(route('customers.show', $customer));
        $this->assertFalse($customer->fresh()->hasPaymentNotice());
        $this->assertDatabaseHas('audit_logs', ['action' => 'customer.payment_notice_cleared', 'user_id' => $admin->id, 'subject_id' => $customer->id]);

        $this->actingAs($admin)->get(route('dashboard'))->assertOk()->assertDontSee(__('customers.payment_notice.dashboard_title'));
    }

    public function test_a_customer_sees_only_his_own_notice(): void
    {
        $withNotice = Customer::factory()->create();
        $without = Customer::factory()->create();
        Site::factory()->create(['customer_id' => $withNotice->id]);
        Site::factory()->create(['customer_id' => $without->id]);
        $withNotice->setPaymentNotice(null, 'RE-9');
        Setting::put(Setting::PORTAL_URL, 'https://portal.example.org/rechnungen');

        $this->actingAs($this->customerUser($withNotice))->get(route('my.sites'))->assertOk()
            ->assertSee(__('my.payment_notice.title'))
            ->assertSee('https://portal.example.org/rechnungen')
            // The reference is for the administration, not for the page.
            ->assertDontSee('RE-9');
        $this->actingAs($this->customerUser($without))->get(route('my.sites'))->assertOk()
            ->assertDontSee(__('my.payment_notice.title'));

        // A customer cannot remove a notice, his own or another's.
        $this->actingAs($this->customerUser($withNotice))->delete(route('customers.payment_notice.destroy', $withNotice))->assertForbidden();
        $this->assertTrue($withNotice->fresh()->hasPaymentNotice());
    }

    public function test_administrators_see_the_notice_on_the_websites_of_the_customer(): void
    {
        $admin = $this->admin();
        $owing = Customer::factory()->create(['company' => 'Beispiel GmbH']);
        $other = Customer::factory()->create(['company' => 'Andere AG']);
        $owingSite = Site::factory()->create(['customer_id' => $owing->id, 'domain' => 'owing.example.de']);
        $otherSite = Site::factory()->create(['customer_id' => $other->id, 'domain' => 'other.example.de']);
        $adminSite = Site::factory()->create(['customer_id' => null, 'admin_owned' => true, 'domain' => 'admin.example.de']);
        $owing->setPaymentNotice(now()->subDays(3), 'RE-11');
        $bar = __('customers.payment_notice.site_bar', ['customer' => $owing->display_number.' · Beispiel GmbH']);

        foreach (['/sites/'.$owingSite->id, '/sites/'.$owingSite->id.'/sftp', '/sites/'.$owingSite->id.'/databases'] as $page) {
            $this->actingAs($admin)->get($page)->assertOk()->assertSee($bar)
                ->assertSee(route('customers.show', $owing))
                // The reference stays on the customer page.
                ->assertDontSee('RE-11');
        }
        foreach ([$otherSite, $adminSite] as $site) {
            $this->actingAs($admin)->get('/sites/'.$site->id)->assertOk()->assertDontSee(__('customers.payment_notice.to_customer'));
        }

        // The list of websites marks only the website of that customer.
        $list = $this->actingAs($admin)->get(route('sites.index'))->assertOk()->getContent();
        $this->assertSame(1, substr_count((string) $list, '>'.__('customers.payment_notice.badge').'<'));

        // The customer gets his own notice, never the bar for administrators.
        $this->actingAs($this->customerUser($owing))->get(route('my.sites.show', $owingSite))->assertOk()
            ->assertSee(__('my.payment_notice.title'))->assertDontSee(__('customers.payment_notice.to_customer'));
    }

    public function test_administrators_are_told_without_push_by_default(): void
    {
        $admin = $this->admin();
        $customer = Customer::factory()->create();

        $this->assertFalse($admin->wantsNotification(NotificationEvent::PaymentNotice, Channel::Push));
        $this->assertTrue($admin->wantsNotification(NotificationEvent::PaymentNotice, Channel::Mail));
        $this->assertTrue($admin->wantsNotification(NotificationEvent::ServerOffline, Channel::Push));

        $customer->setPaymentNotice(null, null);
        (new AlertChecker)->run();
        $this->assertTrue(Notifier::isOpen('payment_notice:'.$customer->id));
        $this->assertDatabaseHas('inbox_messages', ['user_id' => $admin->id, 'event' => 'payment_notice']);

        $customer->clearPaymentNotice();
        (new AlertChecker)->run();
        $this->assertFalse(Notifier::isOpen('payment_notice:'.$customer->id));
    }

    public function test_the_manage_link_goes_straight_to_pocket_id(): void
    {
        $customer = Customer::factory()->create();
        $site = Site::factory()->create(['customer_id' => $customer->id]);
        $page = route('my.sites.show', $site);

        // Without Pocket ID: the normal login, the link has no parameter.
        $this->get($page.'?login=pocket-id')->assertRedirect(route('login'));
        $this->api(['sites:read'])->getJson('/api/v1/sites/'.$site->id)->assertOk()
            ->assertJsonPath('data.panel_url', fn (string $url) => ! str_contains($url, '?'));

        OidcSettings::save(OidcFake::ISSUER, OidcFake::CLIENT_ID, OidcFake::CLIENT_SECRET, 'goettlichIT ID');
        $this->flushSession();

        $this->get($page.'?login=pocket-id')->assertRedirect(route('oidc.redirect'));
        $this->assertSame($page.'?login=pocket-id', session('url.intended'));
        // Without the parameter the login page stays the default.
        $this->get($page)->assertRedirect(route('login'));
    }
}
