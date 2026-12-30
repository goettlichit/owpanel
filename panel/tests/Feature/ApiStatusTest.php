<?php

namespace Tests\Feature;

use App\Models\Alert;
use App\Models\ApiToken;
use App\Models\Server;
use App\Models\ServerMetric;
use App\Notify\NotificationEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * State of all servers through the API (E-272).
 */
class ApiStatusTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-30 12:00:00');
    }

    private function read(): TestResponse
    {
        [, $plain] = ApiToken::issue('Mac '.uniqid(), ['status:read'], [], null, null);

        return $this->withToken($plain)->getJson('/api/v1/status')->assertOk();
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function server(string $name, array $values = []): Server
    {
        $server = Server::factory()->create(['name' => $name]);
        $server->forceFill($values + [
            'hostname' => $name, 'checked_at' => now(), 'last_seen_at' => now(), 'check_error' => null, 'reboot_required' => false,
            'updates' => ['pending' => 0, 'security' => 0, 'reboot' => ['required' => false]], 'updates_checked_at' => now(),
        ])->save();
        (new ServerMetric)->forceFill([
            'server_id' => $server->id, 'recorded_at' => now(), 'cpu_percent' => 12.34, 'load1' => 0.1, 'load5' => 0.1, 'load15' => 0.1,
            'memory_total' => 1000, 'memory_used' => 250, 'swap_total' => 0, 'swap_used' => 0, 'disk_total' => 1000, 'disk_used' => 905,
            'network_rx' => 0, 'network_tx' => 0,
        ])->save();

        return $server;
    }

    public function test_only_a_token_with_the_right_sees_servers(): void
    {
        $this->getJson('/api/v1/status')->assertUnauthorized();
        $others = array_values(array_diff(ApiToken::ABILITIES, ['status:read']));
        [, $plain] = ApiToken::issue('Homepage', $others, [], null, null);
        $this->withToken($plain)->getJson('/api/v1/status')->assertForbidden()->assertJsonPath('error.code', 'missing_ability');
        $this->withToken($plain)->postJson('/api/v1/status')->assertStatus(405);
    }

    public function test_a_server_has_exactly_the_agreed_fields(): void
    {
        config(['app.url' => 'https://panel.example.net']);
        $server = $this->server('web1.example.net', ['public_ipv4' => '203.0.113.7']);
        $response = $this->read();

        $this->assertSame(['state', 'checked_at', 'panel', 'servers', 'alerts'], array_keys($response->json('data')));
        $this->assertSame(['version', 'latest_version', 'update_available', 'url'], array_keys($response->json('data.panel')));
        $response->assertJsonPath('data.state', 'ok')->assertJsonPath('data.alerts', []);
        $this->assertEquals([[
            'id' => $server->id,
            'name' => 'web1.example.net',
            'role' => 'website',
            'state' => 'online',
            'last_seen_at' => '2026-12-30T12:00:00Z',
            'booted_at' => null,
            'reboot_required' => false,
            'updates' => ['pending' => 0, 'security' => 0],
            'load' => ['cpu_percent' => 12.3, 'memory_percent' => 25, 'disk_percent' => 90.5, 'measured_at' => '2026-12-30T12:00:00Z'],
            'panel_url' => 'https://panel.example.net/servers/'.$server->id,
        ]], $response->json('data.servers'));
        $this->assertStringNotContainsString('203.0.113.7', (string) $response->getContent());
        $this->assertStringNotContainsString((string) $server->host, str_replace('web1.example.net', '', (string) $response->getContent()));
    }

    public function test_the_overall_state_follows_the_servers(): void
    {
        $this->assertSame('ok', $this->read()->json('data.state'));
        $server = $this->server('web1.example.net');
        $server->forceFill(['updates' => ['pending' => 5, 'security' => 0, 'reboot' => ['required' => false]]])->save();
        $this->assertSame('ok', $this->read()->json('data.state'));
        $server->forceFill(['updates' => ['pending' => 5, 'security' => 1, 'reboot' => ['required' => false]]])->save();
        $this->assertSame('warning', $this->read()->json('data.state'));

        // Silent for too long: offline, and its last load no longer counts.
        $server->forceFill(['last_seen_at' => now()->subMinutes(10)])->save();
        $this->read()->assertJsonPath('data.state', 'critical')->assertJsonPath('data.servers.0.state', 'offline')->assertJsonPath('data.servers.0.load', null);
    }

    public function test_alerts_are_named_by_kind_only(): void
    {
        Alert::create(['key' => 'storage_full:1', 'event' => NotificationEvent::StorageFull, 'data' => ['params' => ['customer' => 'Erika Musterfrau'], 'url' => null], 'opened_at' => now()]);
        Alert::create(['key' => 'webhook_failed', 'event' => NotificationEvent::WebhookFailed, 'data' => ['params' => []], 'opened_at' => now()->subDay(), 'resolved_at' => now()]);

        $response = $this->withHeader('Accept-Language', 'de-DE,de;q=0.9')->read()->assertJsonPath('data.state', 'warning')->assertJsonCount(1, 'data.alerts');
        $this->assertSame(['id', 'type', 'title', 'opened_at'], array_keys($response->json('data.alerts.0')));
        $response->assertJsonPath('data.alerts.0.type', 'storage_full')->assertJsonPath('data.alerts.0.title', __('notifications.events.storage_full.label', [], 'de'));
        $this->assertStringNotContainsString('Musterfrau', (string) $response->getContent());
        $this->withHeader('Accept-Language', 'en')->read()->assertJsonPath('data.alerts.0.title', __('notifications.events.storage_full.label', [], 'en'));
    }
}
