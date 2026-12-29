<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\Customer;
use App\Models\Package;
use App\Models\Site;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Reading customers, websites and packages through the API (E-261,
 * docs/SICHERHEIT.md "API und Webhooks", rules 5 and 9).
 */
class ApiReadTest extends TestCase
{
    use RefreshDatabase;

    private const ALL = ['customers:read', 'sites:read', 'packages:read'];

    /**
     * @param  list<string>  $abilities
     */
    private function api(array $abilities = self::ALL): static
    {
        [, $plain] = ApiToken::issue('Homepage '.Str::random(6), $abilities, [], null, null);

        return $this->withToken($plain);
    }

    /**
     * Customer A with package, two websites (one measured, one suspended),
     * customer B with one website, and websites of the administration and
     * without owner.
     *
     * @return array<string, mixed>
     */
    private function world(): array
    {
        $package = Package::factory()->create(['name' => 'Webspace S', 'storage_mb' => 1024, 'max_sites' => 3]);
        $a = Customer::factory()->create(['package_id' => $package->id, 'external_id' => 'kd1234', 'first_name' => 'Erika', 'last_name' => 'Musterfrau', 'email' => 'erika@example.org']);
        $b = Customer::factory()->create(['external_id' => 'kd9999']);

        $a1 = Site::factory()->create(['customer_id' => $a->id, 'domain' => 'alpha.example.de', 'www' => true]);
        $a1->forceFill(['usage_files_bytes' => 1000, 'usage_db_bytes' => 500, 'usage_measured_at' => now()->subMinutes(5), 'certificate_expires_at' => now()->addDays(60)])->save();
        $a2 = Site::factory()->create(['customer_id' => $a->id, 'domain' => 'beta.example.de', 'type' => Site::TYPE_STATIC]);
        $a2->forceFill(['suspended_at' => now(), 'suspended_by' => 'admin', 'suspend_note' => 'Secret note about payment'])->save();
        $b1 = Site::factory()->create(['customer_id' => $b->id, 'domain' => 'gamma.example.de']);
        $admin = Site::factory()->create(['customer_id' => null, 'admin_owned' => true, 'domain' => 'admin.example.de']);
        $loose = Site::factory()->create(['customer_id' => null, 'admin_owned' => false, 'domain' => 'loose.example.de']);

        return compact('package', 'a', 'b', 'a1', 'a2', 'b1', 'admin', 'loose');
    }

    public function test_a_customer_has_exactly_the_agreed_fields(): void
    {
        $w = $this->world();

        $response = $this->api()->getJson('/api/v1/customers/'.$w['a']->id)->assertOk();

        $this->assertSame(['id', 'number', 'external_id', 'package', 'usage', 'payment_notice', 'created_at'], array_keys($response->json('data')));
        $this->assertSame(['sites', 'databases', 'cron_jobs', 'storage_used_bytes', 'storage_limit_bytes', 'measured_at'], array_keys($response->json('data.usage')));
        $response->assertJsonPath('data.number', 'K'.$w['a']->number)
            ->assertJsonPath('data.external_id', 'kd1234')
            ->assertJsonPath('data.package', ['id' => $w['package']->id, 'name' => 'Webspace S'])
            ->assertJsonPath('data.usage.sites', 2)
            ->assertJsonPath('data.usage.storage_used_bytes', 1500)
            ->assertJsonPath('data.usage.storage_limit_bytes', 1024 * 1024 * 1024)
            ->assertJsonPath('data.usage.measured_at', $w['a1']->usage_measured_at->toIso8601ZuluString());

        $this->api()->getJson('/api/v1/customers/'.$w['b']->id)->assertOk()
            ->assertJsonPath('data.package', null)
            ->assertJsonPath('data.usage.storage_used_bytes', null)
            ->assertJsonPath('data.usage.storage_limit_bytes', null);
    }

    public function test_a_website_has_exactly_the_agreed_fields(): void
    {
        $w = $this->world();
        config(['app.url' => 'https://panel.example.net']);

        $response = $this->api()->getJson('/api/v1/sites/'.$w['a1']->id)->assertOk();

        $this->assertSame(['id', 'customer_id', 'domain', 'www', 'type', 'php_version', 'status', 'suspended', 'certificate', 'usage', 'backup', 'databases', 'panel_url', 'created_at'], array_keys($response->json('data')));
        $response->assertJsonPath('data.customer_id', $w['a']->id)
            ->assertJsonPath('data.domain', 'alpha.example.de')
            ->assertJsonPath('data.www', true)
            ->assertJsonPath('data.type', 'php')
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.suspended', false)
            ->assertJsonPath('data.certificate.state', 'valid')
            ->assertJsonPath('data.usage', ['files_bytes' => 1000, 'databases_bytes' => 500, 'measured_at' => $w['a1']->usage_measured_at->toIso8601ZuluString()])
            ->assertJsonPath('data.databases', 0)
            ->assertJsonPath('data.panel_url', 'https://panel.example.net/my/sites/'.$w['a1']->id);

        // The link comes from the configured address, not from the request.
        $this->api()->getJson('http://evil.example/api/v1/sites/'.$w['a1']->id)
            ->assertJsonPath('data.panel_url', 'https://panel.example.net/my/sites/'.$w['a1']->id);

        $this->api()->getJson('/api/v1/sites/'.$w['a2']->id)->assertOk()
            ->assertJsonPath('data.type', 'static')
            ->assertJsonPath('data.php_version', null)
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.suspended', true)
            ->assertJsonPath('data.usage', ['files_bytes' => null, 'databases_bytes' => null, 'measured_at' => null]);
    }

    public function test_websites_without_a_customer_are_unreachable(): void
    {
        $w = $this->world();

        $domains = collect($this->api()->getJson('/api/v1/sites')->assertOk()->json('data'))->pluck('domain')->all();
        $this->assertSame(['alpha.example.de', 'beta.example.de', 'gamma.example.de'], $domains);

        foreach (['admin', 'loose'] as $key) {
            $this->api()->getJson('/api/v1/sites/'.$w[$key]->id)->assertNotFound()->assertJsonPath('error.code', 'not_found');
        }
    }

    public function test_the_websites_of_a_customer_are_only_his(): void
    {
        $w = $this->world();

        $a = collect($this->api()->getJson('/api/v1/customers/'.$w['a']->id.'/sites')->assertOk()->json('data'))->pluck('domain')->all();
        $b = collect($this->api()->getJson('/api/v1/customers/'.$w['b']->id.'/sites')->assertOk()->json('data'))->pluck('domain')->all();
        $filtered = collect($this->api()->getJson('/api/v1/sites?customer='.$w['b']->id)->assertOk()->json('data'))->pluck('domain')->all();

        $this->assertSame(['alpha.example.de', 'beta.example.de'], $a);
        $this->assertSame(['gamma.example.de'], $b);
        $this->assertSame(['gamma.example.de'], $filtered);

        // An unknown customer is a 404, not an empty list.
        $this->api()->getJson('/api/v1/customers/'.strtolower((string) Str::ulid()).'/sites')->assertNotFound();
    }

    public function test_answers_name_no_servers_paths_or_personal_data(): void
    {
        $w = $this->world();
        $api = $this->api();

        $bodies = collect([
            '/api/v1/customers', '/api/v1/customers/'.$w['a']->id, '/api/v1/customers/'.$w['a']->id.'/sites',
            '/api/v1/sites', '/api/v1/sites/'.$w['a1']->id, '/api/v1/sites/'.$w['a2']->id, '/api/v1/packages',
        ])->map(fn (string $uri) => $api->getJson($uri)->assertOk()->getContent())->implode("\n");

        foreach ([$w['a1']->server->name, $w['a1']->server_id, $w['a1']->system_user, '/var/www', 'Secret note', 'Erika', 'Musterfrau', 'erika@example.org', 'suspended_by'] as $secret) {
            $this->assertStringNotContainsString((string) $secret, $bodies);
        }
    }

    public function test_customers_are_found_by_external_id_and_number(): void
    {
        $w = $this->world();

        $this->api()->getJson('/api/v1/customers?external_id=kd1234')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $w['a']->id);
        $this->api()->getJson('/api/v1/customers?external_id=kd12')->assertOk()->assertJsonCount(0, 'data');
        $this->api()->getJson('/api/v1/customers?number=K'.$w['b']->number)->assertOk()->assertJsonPath('data.0.id', $w['b']->id);
        $this->api()->getJson('/api/v1/customers?number='.$w['b']->number)->assertOk()->assertJsonPath('data.0.id', $w['b']->id);
        $this->api()->getJson('/api/v1/customers?number=x1')->assertStatus(422)
            ->assertJsonPath('error.code', 'invalid')->assertJsonStructure(['error' => ['fields' => ['number']]]);
        $this->api()->getJson('/api/v1/customers')->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_lists_come_in_pages(): void
    {
        Customer::factory()->count(3)->create();

        $this->api()->getJson('/api/v1/customers?per_page=2')->assertOk()
            ->assertJsonCount(2, 'data')->assertJsonPath('meta.total', 3)->assertJsonPath('meta.per_page', 2)
            ->assertJsonPath('links.next', fn ($next) => is_string($next) && str_contains($next, 'page=2'))
            ->assertJsonMissingPath('meta.links');
        $this->api()->getJson('/api/v1/customers?per_page=2&page=2')->assertOk()->assertJsonCount(1, 'data');
        $this->api()->getJson('/api/v1/customers?per_page=101')->assertStatus(422);
        $this->api()->getJson('/api/v1/customers?per_page=0')->assertStatus(422);
    }

    public function test_packages_list_their_limits(): void
    {
        $package = Package::factory()->create(['name' => 'Webspace M', 'max_databases' => null, 'php_memory_mb' => 256]);

        $response = $this->api()->getJson('/api/v1/packages/'.$package->id)->assertOk();

        $this->assertSame(['id', 'name', 'limits', 'created_at'], array_keys($response->json('data')));
        $this->assertSame([...Package::LIMITS, ...Package::PHP_LIMITS], array_keys($response->json('data.limits')));
        $response->assertJsonPath('data.limits.max_databases', null)->assertJsonPath('data.limits.php_memory_mb', 256);
    }

    public function test_every_endpoint_needs_its_right(): void
    {
        $w = $this->world();
        $endpoints = [
            'customers:read' => ['/api/v1/customers', '/api/v1/customers/'.$w['a']->id],
            'sites:read' => ['/api/v1/sites', '/api/v1/sites/'.$w['a1']->id, '/api/v1/customers/'.$w['a']->id.'/sites'],
            'packages:read' => ['/api/v1/packages', '/api/v1/packages/'.$w['package']->id],
        ];

        foreach ($endpoints as $ability => $uris) {
            $with = $this->api([$ability]);
            foreach ($uris as $uri) {
                $with->getJson($uri)->assertOk();
            }
            $without = $this->api(array_values(array_diff([...self::ALL, 'payment-notices:write'], [$ability])));
            foreach ($uris as $uri) {
                $without->getJson($uri)->assertForbidden()->assertJsonPath('error.code', 'missing_ability');
            }
        }
    }

    public function test_ids_are_ulids_and_case_does_not_matter(): void
    {
        $w = $this->world();

        $this->api()->getJson('/api/v1/sites/'.strtoupper($w['a1']->id))->assertOk();
        $this->api()->getJson('/api/v1/sites/1')->assertNotFound()->assertJsonPath('error.code', 'not_found');
        $this->api()->getJson('/api/v1/customers/'.$w['a']->number)->assertNotFound();
        $this->api()->getJson('/api/v1/sites?customer=not-a-ulid')->assertStatus(422);
    }

    public function test_reading_needs_a_token(): void
    {
        $w = $this->world();

        $this->getJson('/api/v1/customers')->assertUnauthorized();
        $this->getJson('/api/v1/sites/'.$w['a1']->id)->assertUnauthorized();
    }
}
