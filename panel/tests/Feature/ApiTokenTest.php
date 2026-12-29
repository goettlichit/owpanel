<?php

namespace Tests\Feature;

use App\Api\Endpoints;
use App\Http\Middleware\AuthenticateApiToken;
use App\Models\ApiToken;
use App\Models\AuditLog;
use App\Models\User;
use App\Notify\AlertChecker;
use App\Notify\Notifier;
use App\Support\Audit;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Tokens of the panel's own API under System -> API and signing in to
 * the API with them (E-261, docs/SICHERHEIT.md "API und Webhooks").
 */
class ApiTokenTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->admin()->withTwoFactor()->create();
    }

    /**
     * @param  list<string>  $abilities
     * @param  list<string>  $ips
     * @return array{0: ApiToken, 1: string}
     */
    private function token(array $abilities = ['customers:read'], array $ips = [], ?CarbonInterface $expires = null): array
    {
        return ApiToken::issue('Homepage', $abilities, $ips, $expires ?? now()->addYear(), null);
    }

    /**
     * The overview follows the routes (E-271): each has a text in both
     * languages, and none is left over.
     */
    public function test_the_page_lists_every_request_of_the_api(): void
    {
        $routes = collect(Route::getRoutes()->getRoutes())->filter(fn ($route) => str_starts_with($route->uri(), 'api/'));
        $endpoints = Endpoints::all();
        $this->assertCount($routes->count(), $endpoints);
        foreach (['de', 'en'] as $locale) {
            $this->assertEqualsCanonicalizing($endpoints->pluck('key')->all(), array_keys(__('api.endpoints.list', [], $locale)));
        }
        $this->assertContains(['key' => 'customers_payment_notice_destroy', 'method' => 'DELETE', 'path' => '/customers/{id}/payment-notice', 'ability' => 'payment-notices:write', 'write' => true], $endpoints);
        $this->assertSame(['token', null], [$endpoints[0]['key'], $endpoints[0]['ability']]);

        ApiToken::issue('Reader', ['customers:read'], [], null, null);
        ApiToken::issue('Expired', ['customers:write'], [], now()->subDay(), null);
        $page = $this->actingAs($this->admin())->get(route('settings.api'))->assertOk();
        $endpoints->each(fn (array $endpoint) => $page->assertSee($endpoint['path'])->assertSee(__('api.endpoints.list.'.$endpoint['key'].'.text')));
        // The token itself, customers and one customer: the reader may do these.
        $this->assertSame(3, substr_count($page->getContent(), '<div>Reader</div>') - 1);
        $this->assertSame(1, substr_count($page->getContent(), '<div>Expired</div>'));
    }

    public function test_an_administrator_creates_a_token_that_is_shown_once_and_stored_as_hash(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('settings.api.tokens.store'), [
            'name' => 'Homepage',
            'abilities' => ['customers:read', 'sites:read'],
            'expiry' => '12',
            'allowed_ips' => "203.0.113.17\n2001:db8::1/64, 198.51.100.0/24",
        ])->assertRedirect(route('settings.api'))->assertSessionHas('api_token_plain');

        $plain = (string) session('api_token_plain');
        $this->assertMatchesRegularExpression('/^owp_[A-Za-z0-9]{48}$/', $plain);

        $token = ApiToken::sole();
        $this->assertSame(hash('sha256', $plain), $token->token_hash);
        $this->assertSame(substr($plain, -4), $token->hint);
        $this->assertSame(['customers:read', 'sites:read'], $token->abilities);
        $this->assertSame(['203.0.113.17', '2001:db8::/64', '198.51.100.0/24'], $token->allowed_ips);
        $this->assertTrue($token->expires_at->between(now()->addMonths(12)->subMinute(), now()->addMonths(12)->addMinute()));
        $this->assertSame($admin->id, $token->created_by);

        // The plain token is nowhere in the database, also not in the audit log.
        $this->assertDatabaseMissing('api_tokens', ['token_hash' => $plain]);
        $this->assertStringNotContainsString($plain, (string) json_encode(AuditLog::all()->toArray()));
        $this->assertDatabaseHas('audit_logs', ['action' => 'api_token.created', 'subject_id' => $token->id, 'user_id' => $admin->id]);

        // The page shows it this once …
        $page = $this->actingAs($admin)->get(route('settings.api'))->assertOk()->assertSee($plain);
        $this->assertStringContainsString('no-store', (string) $page->headers->get('Cache-Control'));
        // … and never again.
        $this->actingAs($admin)->get(route('settings.api'))->assertOk()->assertDontSee($plain)->assertSee('owp_…'.$token->hint);
    }

    public function test_the_form_is_validated(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('settings.api.tokens.store'), [
            'name' => 'Homepage', 'abilities' => [], 'expiry' => '12',
        ])->assertSessionHasErrors('abilities');
        $this->actingAs($admin)->post(route('settings.api.tokens.store'), [
            'name' => 'Homepage', 'abilities' => ['servers:write'], 'expiry' => '12',
        ])->assertSessionHasErrors('abilities.0');
        $this->actingAs($admin)->post(route('settings.api.tokens.store'), [
            'name' => 'Homepage', 'abilities' => ['sites:read'], 'expiry' => '24',
        ])->assertSessionHasErrors('expiry');
        $this->actingAs($admin)->post(route('settings.api.tokens.store'), [
            'name' => 'Homepage', 'abilities' => ['sites:read'], 'expiry' => '12', 'allowed_ips' => 'homepage.example',
        ])->assertSessionHasErrors('allowed_ips');
        $this->assertSame(0, ApiToken::count());

        $this->actingAs($admin)->post(route('settings.api.tokens.store'), [
            'name' => 'Homepage', 'abilities' => ['sites:read'], 'expiry' => 'never',
        ])->assertSessionHasNoErrors();
        $this->assertNull(ApiToken::sole()->expires_at);
        $this->assertNull(ApiToken::sole()->allowed_ips);

        $this->actingAs($admin)->post(route('settings.api.tokens.store'), [
            'name' => 'Homepage', 'abilities' => ['sites:read'], 'expiry' => '3',
        ])->assertSessionHasErrors('name');
    }

    public function test_customers_reach_neither_the_page_nor_the_actions(): void
    {
        $customer = User::factory()->create();
        [$token] = $this->token();

        $this->actingAs($customer)->get(route('settings.api'))->assertForbidden();
        $this->actingAs($customer)->post(route('settings.api.tokens.store'), [
            'name' => 'Mine', 'abilities' => ['customers:read'], 'expiry' => '12',
        ])->assertForbidden();
        $this->actingAs($customer)->delete(route('settings.api.tokens.destroy', $token))->assertForbidden();
        $this->assertSame(1, ApiToken::count());
    }

    public function test_name_rights_and_addresses_can_be_changed_without_a_new_token(): void
    {
        $admin = $this->admin();
        [$token, $plain] = $this->token(['customers:read'], ['203.0.113.17']);
        $hash = $token->token_hash;
        $expires = $token->expires_at->toIso8601String();
        Route::middleware(['api.token', 'throttle:api-read', 'api.ability:sites:read'])->get('/api/v1/test-edit', fn () => response()->json(['ok' => true]));

        $this->actingAs($admin)->get(route('settings.api.tokens.edit', $token))->assertOk()
            ->assertSee('Homepage')->assertSee('203.0.113.17')->assertDontSee($plain);
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])->withToken($plain)->getJson('/api/v1/test-edit')
            ->assertForbidden()->assertJsonPath('error.code', 'ip_not_allowed');

        $this->actingAs($admin)->put(route('settings.api.tokens.update', $token), [
            'name' => 'Homepage neu',
            'abilities' => ['customers:read', 'sites:read'],
            'allowed_ips' => "198.51.100.0/24\n203.0.113.17",
        ])->assertRedirect(route('settings.api'))->assertSessionHasNoErrors();

        $token->refresh();
        $this->assertSame('Homepage neu', $token->name);
        $this->assertSame(['customers:read', 'sites:read'], $token->abilities);
        $this->assertSame(['198.51.100.0/24', '203.0.113.17'], $token->allowed_ips);
        // The token itself and its expiry stay.
        $this->assertSame($hash, $token->token_hash);
        $this->assertSame($expires, $token->expires_at->toIso8601String());

        // The same token now has the new right and the new address.
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])->withToken($plain)->getJson('/api/v1/test-edit')->assertOk();

        $entry = AuditLog::where('action', 'api_token.updated')->sole();
        $this->assertSame($admin->id, $entry->user_id);
        $this->assertSame('Homepage', $entry->context['name_before']);
        $this->assertSame('customers:read', $entry->context['abilities_before']);
        $this->assertSame('customers:read, sites:read', $entry->context['abilities']);
        $this->assertSame('203.0.113.17', $entry->context['allowed_ips_before']);

        // Removing all addresses allows every address again; an unchanged save is not logged.
        $this->actingAs($admin)->put(route('settings.api.tokens.update', $token), [
            'name' => 'Homepage neu', 'abilities' => ['customers:read', 'sites:read'], 'allowed_ips' => '',
        ])->assertSessionHasNoErrors();
        $this->assertNull($token->fresh()->allowed_ips);
        $this->actingAs($admin)->put(route('settings.api.tokens.update', $token), [
            'name' => 'Homepage neu', 'abilities' => ['customers:read', 'sites:read'], 'allowed_ips' => '',
        ])->assertSessionHasNoErrors();
        $this->assertSame(2, AuditLog::where('action', 'api_token.updated')->count());
    }

    public function test_changing_a_token_is_validated_and_only_for_administrators(): void
    {
        $admin = $this->admin();
        [$token] = $this->token(['customers:read']);
        ApiToken::issue('Billing', ['payment-notices:write'], [], null, null);

        foreach ([
            ['name' => 'Billing', 'abilities' => ['customers:read']],
            ['name' => 'Homepage', 'abilities' => []],
            ['name' => 'Homepage', 'abilities' => ['servers:write']],
            ['name' => 'Homepage', 'abilities' => ['customers:read'], 'allowed_ips' => 'homepage.example'],
        ] as $body) {
            $this->actingAs($admin)->put(route('settings.api.tokens.update', $token), $body)->assertSessionHasErrors();
        }
        // Keeping its own name is fine.
        $this->actingAs($admin)->put(route('settings.api.tokens.update', $token), ['name' => 'Homepage', 'abilities' => ['sites:read']])
            ->assertSessionHasNoErrors();
        $this->assertSame(['sites:read'], $token->fresh()->abilities);

        $customer = User::factory()->create();
        $this->actingAs($customer)->get(route('settings.api.tokens.edit', $token))->assertForbidden();
        $this->actingAs($customer)->put(route('settings.api.tokens.update', $token), ['name' => 'Mine', 'abilities' => ['customers:read', 'sites:read', 'packages:read', 'payment-notices:write']])
            ->assertForbidden();
        $this->assertSame(['sites:read'], $token->fresh()->abilities);
    }

    public function test_revoking_removes_the_token_and_it_no_longer_works(): void
    {
        $admin = $this->admin();
        [$token, $plain] = $this->token();
        $this->withToken($plain)->getJson('/api/v1/token')->assertOk();

        $this->actingAs($admin)->delete(route('settings.api.tokens.destroy', $token))->assertRedirect(route('settings.api'));

        $this->assertSame(0, ApiToken::count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'api_token.revoked', 'subject_id' => $token->id]);
        $this->withToken($plain)->getJson('/api/v1/token')->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    }

    public function test_a_valid_token_describes_itself_without_a_session(): void
    {
        [$token, $plain] = $this->token(['customers:read', 'payment-notices:write'], ['203.0.113.0/24']);

        $response = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->withToken($plain)
            ->getJson('/api/v1/token', ['Origin' => 'https://elsewhere.example']);

        $response->assertOk()->assertExactJson(['data' => [
            'api_version' => 1,
            'name' => 'Homepage',
            'abilities' => ['customers:read', 'payment-notices:write'],
            'allowed_ips' => ['203.0.113.0/24'],
            'expires_at' => $token->expires_at->toIso8601ZuluString(),
        ]]);
        $this->assertSame([], $response->headers->getCookies());
        $this->assertFalse($response->headers->has('Access-Control-Allow-Origin'));
        // A browser's preflight gets no permission either.
        $this->call('OPTIONS', '/api/v1/token', server: ['HTTP_ORIGIN' => 'https://elsewhere.example', 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET'])
            ->assertHeaderMissing('Access-Control-Allow-Origin');

        $token->refresh();
        $this->assertNotNull($token->last_used_at);
        $this->assertSame('203.0.113.9', $token->last_used_ip);
    }

    public function test_unknown_malformed_and_expired_tokens_get_the_same_answer(): void
    {
        [, $expired] = $this->token(expires: now()->subMinute());
        [, $valid] = $this->token();

        foreach ([null, 'Bearer', 'owp_short', 'owp_'.str_repeat('a', 48), $expired, strtoupper($valid)] as $candidate) {
            $request = $candidate === null ? $this : $this->withToken($candidate);
            $request->getJson('/api/v1/token')->assertUnauthorized()
                ->assertHeader('WWW-Authenticate', 'Bearer')
                ->assertJsonPath('error.code', 'unauthenticated');
            $this->flushHeaders();
        }
    }

    public function test_a_token_in_the_address_is_rejected(): void
    {
        [, $plain] = $this->token();

        foreach (['token', 'api_token', 'access_token'] as $name) {
            $this->withToken($plain)->getJson('/api/v1/token?'.$name.'='.$plain)
                ->assertStatus(400)->assertJsonPath('error.code', 'token_in_url');
        }
    }

    public function test_the_ip_restriction_applies(): void
    {
        [, $plain] = $this->token(ips: ['203.0.113.17', '2001:db8::/64']);

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.1'])->withToken($plain)->getJson('/api/v1/token')
            ->assertForbidden()->assertJsonPath('error.code', 'ip_not_allowed');
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.17'])->withToken($plain)->getJson('/api/v1/token')->assertOk();
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8::42'])->withToken($plain)->getJson('/api/v1/token')->assertOk();
    }

    public function test_too_many_failures_lock_the_address_and_are_logged_once(): void
    {
        [, $plain] = $this->token();
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7']);

        for ($i = 0; $i < AuthenticateApiToken::FAILED_PER_MINUTE; $i++) {
            $this->withToken('owp_'.str_repeat('x', 48))->getJson('/api/v1/token')->assertUnauthorized();
        }
        // Now even a valid token from this address waits.
        $this->withToken($plain)->getJson('/api/v1/token')->assertStatus(429)
            ->assertJsonPath('error.code', 'rate_limited')->assertHeader('Retry-After');
        $this->withToken('owp_'.str_repeat('x', 48))->getJson('/api/v1/token')->assertStatus(429);

        $this->assertSame(1, AuditLog::where('action', 'api.lockout')->count());
        $entry = AuditLog::where('action', 'api.lockout')->sole();
        $this->assertSame('198.51.100.7', $entry->ip_address);
        $this->assertNull($entry->user_id);

        // Another address is not affected.
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.8'])->withToken($plain)->getJson('/api/v1/token')->assertOk();
    }

    public function test_each_token_has_its_own_request_limit(): void
    {
        [, $first] = $this->token();
        [, $second] = ApiToken::issue('Other', ['customers:read'], [], null, null);

        for ($i = 0; $i < ApiToken::READ_PER_MINUTE; $i++) {
            $this->withToken($first)->getJson('/api/v1/token')->assertOk();
        }
        $this->withToken($first)->getJson('/api/v1/token')->assertStatus(429)->assertJsonPath('error.code', 'rate_limited');
        $this->withToken($second)->getJson('/api/v1/token')->assertOk();
    }

    public function test_a_route_needs_its_right(): void
    {
        Route::middleware(['api.token', 'throttle:api-read', 'api.ability:sites:read'])->get('/api/v1/test-ability', fn () => response()->json(['ok' => true]));
        [, $without] = $this->token(['customers:read']);
        [, $with] = ApiToken::issue('Sites', ['sites:read'], [], null, null);

        $this->withToken($without)->getJson('/api/v1/test-ability')->assertForbidden()->assertJsonPath('error.code', 'missing_ability');
        $this->withToken($with)->getJson('/api/v1/test-ability')->assertOk();
    }

    public function test_errors_of_the_api_are_json_in_english_or_german(): void
    {
        $this->getJson('/api/v1/unknown')->assertNotFound()->assertJsonPath('error.code', 'not_found')
            ->assertJsonPath('error.message', 'Not found.');
        $this->get('/api/v1/unknown', ['Accept-Language' => 'de-DE,de;q=0.9'])->assertNotFound()
            ->assertJsonPath('error.message', 'Nicht gefunden.');
        // Without "Accept: application/json" too, never an HTML page.
        $this->get('/api/v1/token')->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
        $this->post('/api/v1/token')->assertStatus(405)->assertJsonPath('error.code', 'method_not_allowed');
    }

    public function test_changes_through_the_api_name_the_token_in_the_audit_log(): void
    {
        $admin = $this->admin();
        [$token] = $this->token();

        $entry = Audit::record('customer.payment_notice_set', null, ['customer' => 'x'], token: $token);

        $this->assertSame($token->id, $entry->api_token_id);
        $this->assertNull($entry->user_id);
        $this->assertSame('Homepage', $entry->context['token_name']);
        $this->actingAs($admin)->get(route('audit-log.index'))->assertOk()->assertSee('API: Homepage');

        // After revoking, the name stays readable.
        $token->delete();
        $this->actingAs($admin)->get(route('audit-log.show', $entry))->assertOk()->assertSee('API: Homepage');
    }

    public function test_the_panel_warns_before_a_token_expires(): void
    {
        [$soon] = $this->token(expires: now()->addDays(ApiToken::WARN_DAYS - 1));
        [$later] = ApiToken::issue('Later', ['customers:read'], [], now()->addDays(60), null);
        [$never] = ApiToken::issue('Never', ['customers:read'], [], null, null);

        (new AlertChecker)->run();

        $this->assertTrue(Notifier::isOpen('api_token_expiring:'.$soon->id));
        $this->assertFalse(Notifier::isOpen('api_token_expiring:'.$later->id));
        $this->assertFalse(Notifier::isOpen('api_token_expiring:'.$never->id));

        // Revoking ends the alert.
        $soon->delete();
        (new AlertChecker)->run();
        $this->assertFalse(Notifier::isOpen('api_token_expiring:'.$soon->id));
    }
}
