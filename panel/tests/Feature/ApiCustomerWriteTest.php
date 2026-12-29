<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\InboxMessage;
use App\Models\Package;
use App\Models\User;
use App\Notify\Channel;
use App\Notify\NotificationEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Creating and changing customers through the API (E-266): personal data
 * goes in, but never comes out again, neither in answers nor in the audit
 * log, and logins stay untouched.
 */
class ApiCustomerWriteTest extends TestCase
{
    use RefreshDatabase;

    private const PERSONAL = ['Erika', 'Musterfrau', 'Muster GmbH', 'erika@example.org'];

    /**
     * @param  list<string>  $abilities
     */
    private function api(array $abilities = ['customers:write']): static
    {
        [, $plain] = ApiToken::issue('Homepage '.Str::random(6), $abilities, [], null, null);

        return $this->withToken($plain);
    }

    private function admin(): User
    {
        return User::factory()->admin()->withTwoFactor()->create();
    }

    /**
     * @param  array<string, mixed>  $more
     * @return array<string, mixed>
     */
    private function body(array $more = []): array
    {
        return $more + [
            'external_id' => 'KD-10005', 'first_name' => 'Erika', 'last_name' => 'Musterfrau',
            'company' => 'Muster GmbH', 'email' => 'Erika@Example.org',
        ];
    }

    private function assertNothingPersonal(string $text): void
    {
        foreach (self::PERSONAL as $value) {
            $this->assertStringNotContainsStringIgnoringCase($value, $text);
        }
    }

    public function test_the_api_creates_a_customer_and_returns_no_personal_data(): void
    {
        $package = Package::factory()->create(['name' => 'Webspace S']);
        $admin = $this->admin();

        $response = $this->api()->postJson('/api/v1/customers', $this->body(['package_id' => strtoupper($package->id)]))
            ->assertCreated()
            ->assertJsonPath('data.external_id', 'KD-10005')
            ->assertJsonPath('data.number', 'K10001')
            ->assertJsonPath('data.package.id', $package->id)
            ->assertJsonPath('data.usage.sites', 0);
        $this->assertSame(['id', 'number', 'external_id', 'package', 'usage', 'payment_notice', 'created_at'], array_keys($response->json('data')));
        $this->assertNothingPersonal($response->getContent());

        $customer = Customer::sole();
        $this->assertSame(['Erika', 'Musterfrau', 'Muster GmbH', 'erika@example.org', 'de'],
            [$customer->first_name, $customer->last_name, $customer->company, $customer->email, $customer->locale]);
        // Only the record: no login for the customer.
        $this->assertSame(0, $customer->users()->count());

        $entry = AuditLog::where('action', 'customer.created')->sole();
        $this->assertNotNull($entry->api_token_id);
        $this->assertNull($entry->user_id);
        $this->assertSame($customer->id, $entry->subject_id);
        $this->assertNothingPersonal(AuditLog::all()->toJson());

        // Administrators learn about it, without personal data.
        $message = InboxMessage::where('user_id', $admin->id)->sole();
        $this->assertSame('customer_created', $message->event);
        $this->assertNothingPersonal($message->toJson());
        $this->actingAs($admin)->get(route('messages.show', $message))->assertOk()->assertSee('Neuer Kunde K10001 über die API');
        $this->assertFalse(NotificationEvent::CustomerCreated->onByDefault(Channel::Push));
        $this->assertTrue(NotificationEvent::CustomerCreated->onByDefault(Channel::Mail));
    }

    public function test_only_the_required_fields_are_needed(): void
    {
        $this->api()->postJson('/api/v1/customers', ['external_id' => 'KD-1', 'first_name' => 'A', 'last_name' => 'B', 'email' => 'a@example.org'])
            ->assertCreated()->assertJsonPath('data.package', null);

        $response = $this->api()->postJson('/api/v1/customers', [])->assertStatus(422)->assertJsonPath('error.code', 'invalid');
        $this->assertSame(['external_id', 'first_name', 'last_name', 'email'], array_keys($response->json('error.fields')));
    }

    public function test_the_input_is_checked(): void
    {
        foreach ([
            'external_id' => ['KD 1', '-KD1', 'KD/1', 'KD<1>', 'Kündchen', str_repeat('1', 65), 10005, ['KD-1'], ''],
            'email' => ['x', ['a@example.org'], null],
            'first_name' => ['', str_repeat('a', 256)],
            'locale' => ['fr'],
            'package_id' => ['unknown', ['a'], strtolower((string) Str::ulid())],
        ] as $field => $values) {
            foreach ($values as $value) {
                $response = $this->api()->postJson('/api/v1/customers', $this->body([$field => $value]))->assertStatus(422);
                $this->assertSame([$field], array_values(array_unique(array_map(fn ($key) => explode('.', $key)[0], array_keys($response->json('error.fields'))))));
            }
        }
        $this->assertSame(0, Customer::count());
    }

    public function test_repeating_a_request_answers_409_and_changes_nothing(): void
    {
        $id = $this->api()->postJson('/api/v1/customers', $this->body())->assertCreated()->json('data.id');

        $response = $this->api()->postJson('/api/v1/customers', $this->body())
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'conflict')
            ->assertJsonPath('error.id', $id);
        $this->assertSame(['code', 'message', 'id'], array_keys($response->json('error')));

        // The same data is a harmless repetition: no note for administrators.
        $this->assertSame(1, Customer::count());
        $this->assertFalse(Customer::sole()->hasApiConflict());
        $this->assertSame(0, AuditLog::where('action', 'customer.api_conflict')->count());
    }

    public function test_other_data_for_an_existing_number_is_noted_in_the_customer_list(): void
    {
        $admin = $this->admin();
        $id = $this->api()->postJson('/api/v1/customers', $this->body())->json('data.id');
        $customer = Customer::sole();
        $this->actingAs($admin)->get(route('customers.index'))->assertDontSee('Daten weichen ab');

        $other = $this->body(['last_name' => 'Anders', 'email' => 'anders@example.org']);
        $response = $this->api()->postJson('/api/v1/customers', $other)->assertStatus(409)->assertJsonPath('error.id', $id);
        // The caller does not learn what differs.
        $this->assertSame(['code', 'message', 'id'], array_keys($response->json('error')));

        $customer->refresh();
        $this->assertSame(['Musterfrau', 'erika@example.org'], [$customer->last_name, $customer->email]);
        $this->assertSame(['last_name', 'email'], $customer->api_conflict_fields);
        $this->assertStringNotContainsStringIgnoringCase('anders', DB::table('customers')->get()->toJson().AuditLog::all()->toJson());

        $this->actingAs($admin)->get(route('customers.index'))->assertSee('Daten weichen ab');
        $this->actingAs($admin)->get(route('customers.show', $customer))->assertSee('Homepage hat andere Daten')->assertSee('Nachname, E-Mail-Adresse');

        // Sent again: noted and logged once.
        $this->api()->postJson('/api/v1/customers', $other)->assertStatus(409);
        $this->assertSame(1, AuditLog::where('action', 'customer.api_conflict')->count());

        // Writing the fields through the API settles them one by one.
        $this->api()->patchJson('/api/v1/customers/'.$id, ['last_name' => 'Anders'])->assertOk();
        $this->assertSame(['email'], $customer->fresh()->api_conflict_fields);
        $this->api()->patchJson('/api/v1/customers/'.$id, ['email' => 'anders@example.org'])->assertOk();
        $this->assertFalse($customer->fresh()->hasApiConflict());
    }

    public function test_only_an_administrator_removes_the_note(): void
    {
        $customer = Customer::factory()->create();
        $customer->setApiConflict(['email']);
        $url = route('customers.api_conflict.destroy', $customer);

        $user = User::factory()->create(['customer_id' => $customer->id, 'password_change_required' => false]);
        $this->actingAs($user)->delete($url)->assertForbidden();
        $this->assertTrue($customer->fresh()->hasApiConflict());

        $this->actingAs($this->admin())->delete($url)->assertRedirect(route('customers.show', $customer));
        $this->assertFalse($customer->fresh()->hasApiConflict());
        $this->assertSame(1, AuditLog::where('action', 'customer.api_conflict_cleared')->count());
    }

    /**
     * Another request creates the customer between the check and saving; the
     * unique index decides, and the slower one gets the 409.
     */
    public function test_two_requests_at_once_create_one_customer(): void
    {
        $this->rival(['external_id' => 'KD-10005', 'number' => 20000]);

        $this->api()->postJson('/api/v1/customers', $this->body())->assertStatus(409)
            ->assertJsonPath('error.id', Customer::sole()->id);
    }

    public function test_a_panel_number_taken_meanwhile_is_replaced_by_the_next(): void
    {
        $this->rival(['external_id' => 'KD-9', 'number' => Customer::FIRST_NUMBER]);

        $this->api()->postJson('/api/v1/customers', $this->body())->assertCreated()->assertJsonPath('data.number', 'K10002');
        $this->assertSame(2, Customer::count());
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function rival(array $values): void
    {
        $done = false;
        Customer::creating(function () use (&$done, $values) {
            if (! $done) {
                $done = true;
                DB::table('customers')->insert($values + [
                    'id' => strtolower((string) Str::ulid()), 'first_name' => 'R', 'last_name' => 'R', 'email' => 'r@example.org',
                    'locale' => 'de', 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        });
    }

    public function test_the_api_changes_only_the_fields_sent(): void
    {
        $small = Package::factory()->create(['name' => 'S']);
        $large = Package::factory()->create(['name' => 'L']);
        $customer = Customer::factory()->create(['first_name' => 'Anna', 'last_name' => 'Alt', 'external_id' => 'KD-7', 'package_id' => $small->id]);
        $url = '/api/v1/customers/'.$customer->id;

        $response = $this->api()->patchJson($url, ['last_name' => 'Musterfrau', 'company' => 'Muster GmbH'])->assertOk();
        $this->assertNothingPersonal($response->getContent());
        $customer->refresh();
        $this->assertSame(['Anna', 'Musterfrau', 'Muster GmbH', $small->id], [$customer->first_name, $customer->last_name, $customer->company, $customer->package_id]);
        $entry = AuditLog::where('action', 'customer.updated')->sole();
        $this->assertSame('last_name, company', $entry->context['fields']);
        $this->assertNotNull($entry->api_token_id);
        $this->assertNothingPersonal($entry->toJson());

        $this->api()->patchJson($url, ['package_id' => $large->id, 'company' => null])->assertOk()->assertJsonPath('data.package.name', 'L');
        $this->assertNull($customer->fresh()->company);
        $entry = AuditLog::where('action', 'customer.package_changed')->sole();
        $this->assertSame(['S', 'L'], [$entry->context['old'], $entry->context['new']]);
        $this->api()->patchJson($url, ['package_id' => null])->assertOk()->assertJsonPath('data.package', null);

        // Nothing sent or nothing new: no entry.
        $before = AuditLog::count();
        $this->api()->patchJson($url, [])->assertOk();
        $this->api()->patchJson($url, ['last_name' => 'Musterfrau'])->assertOk();
        $this->assertSame($before, AuditLog::count());

        foreach ([['external_id' => 'KD-8'], ['external_id' => null], ['first_name' => ''], ['email' => 'x'], ['locale' => null], ['package_id' => 'unknown']] as $body) {
            $this->api()->patchJson($url, $body)->assertStatus(422);
        }
        $this->assertSame('KD-7', $customer->fresh()->external_id);
        $this->api()->patchJson('/api/v1/customers/'.strtolower((string) Str::ulid()), [])->assertNotFound();
    }

    public function test_a_new_address_does_not_change_the_login(): void
    {
        $customer = Customer::factory()->create(['email' => 'alt@example.org']);
        $user = User::factory()->create(['customer_id' => $customer->id, 'email' => 'alt@example.org']);

        $this->api()->patchJson('/api/v1/customers/'.$customer->id, ['email' => 'neu@example.org'])->assertOk();

        $this->assertSame('neu@example.org', $customer->fresh()->email);
        $this->assertSame('alt@example.org', $user->fresh()->email);
    }

    public function test_writing_needs_its_own_right_and_nothing_is_deleted(): void
    {
        $customer = Customer::factory()->create();
        $url = '/api/v1/customers/'.$customer->id;
        $others = array_values(array_diff(ApiToken::ABILITIES, ['customers:write']));

        $this->api($others)->postJson('/api/v1/customers', $this->body())->assertForbidden()->assertJsonPath('error.code', 'missing_ability');
        $this->api($others)->patchJson($url, ['last_name' => 'X'])->assertForbidden();
        $this->api()->getJson($url)->assertForbidden();
        $this->api(ApiToken::ABILITIES)->deleteJson($url)->assertStatus(405);
        $this->assertSame(1, Customer::count());
    }

    public function test_the_form_uses_the_same_pattern_but_keeps_an_older_number(): void
    {
        $customer = Customer::factory()->create(['external_id' => 'alt / 7']);
        $form = ['first_name' => 'A', 'last_name' => 'B', 'email' => 'a@example.org', 'locale' => 'de'];
        $admin = $this->admin();

        $this->actingAs($admin)->put(route('customers.update', $customer), $form + ['external_id' => 'alt / 7'])->assertSessionHasNoErrors();
        $this->actingAs($admin)->put(route('customers.update', $customer), $form + ['external_id' => 'neu / 8'])->assertSessionHasErrors('external_id');
        $this->actingAs($admin)->post(route('customers.store'), $form + ['external_id' => 'KD 9'])->assertSessionHasErrors('external_id');
    }
}
