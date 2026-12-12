<?php

namespace Tests\Feature;

use App\Jobs\DeliverNotification;
use App\Models\Customer;
use App\Models\InboxMessage;
use App\Models\PushSubscription;
use App\Models\User;
use App\Notify\NotificationEvent;
use App\Notify\Notifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\PushReceiver;
use Tests\TestCase;

/**
 * Nachrichten: messages kept to read them again, push opens them (E-253).
 */
class InboxTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->admin()->withTwoFactor()->create(['locale' => 'de']);
    }

    private function device(User $user, PushReceiver $browser): void
    {
        $endpoint = 'https://fcm.googleapis.com/fcm/send/'.$user->getKey();
        $user->pushSubscriptions()->create([
            'endpoint' => $endpoint,
            'endpoint_hash' => PushSubscription::hashEndpoint($endpoint),
            'public_key' => $browser->publicKey(),
            'auth' => $browser->authSecret(),
            'label' => 'Safari · iOS',
        ]);
    }

    public function test_every_administrator_who_wants_the_event_keeps_the_message(): void
    {
        Queue::fake();
        $admin = $this->admin();
        $silent = $this->admin();
        $silent->forceFill(['notification_prefs' => ['server_offline' => ['mail' => false, 'push' => false]]])->save();
        User::factory()->create(['customer_id' => Customer::factory()->create()->id]);

        Notifier::raise(NotificationEvent::ServerOffline, 'server_offline:1', ['server' => 'web1'], 'https://panel.example.de/servers/1');

        // Kept even without a device or a mail server.
        $this->assertSame(1, InboxMessage::count());
        $entry = InboxMessage::firstOrFail();
        $this->assertSame($admin->getKey(), $entry->user_id);
        $this->assertSame(['server' => 'web1'], $entry->params);
        $this->assertNull($entry->read_at);
    }

    public function test_push_opens_the_message_and_a_digest_the_list(): void
    {
        Http::fake(['*' => Http::response('', 201)]);
        $admin = $this->admin();
        $browser = new PushReceiver;
        $this->device($admin, $browser);

        Notifier::raise(NotificationEvent::ServerOffline, 'server_offline:1', ['server' => 'web1']);
        $entry = InboxMessage::firstOrFail();
        $message = [...Notifier::message(NotificationEvent::ServerOffline, 'raised', 'x', ['server' => 'web2'], null), 'inbox' => $entry->getKey()];
        (new DeliverNotification($admin->getKey(), 'push', [$message, $message]))->handle();

        $urls = Http::recorded()->map(fn ($pair) => json_decode($browser->decrypt($pair[0]->body()), true)['url'])->all();
        $this->assertSame([route('messages.show', $entry), route('messages.index')], $urls);
    }

    public function test_the_message_shows_its_whole_text_and_is_then_read(): void
    {
        Queue::fake();
        $admin = $this->admin();
        Notifier::raise(NotificationEvent::ServerOffline, 'server_offline:1', ['server' => 'web1'], url('/servers/1'));
        $entry = InboxMessage::firstOrFail();

        $this->actingAs($admin)->get('/')->assertSee('badge-notification', false);
        $this->actingAs($admin)->get(route('messages.index'))->assertOk()
            ->assertSee('web1')->assertSee(route('messages.show', $entry), false)->assertSee('neu');
        $this->actingAs($admin)->get(route('messages.show', $entry))->assertOk()
            ->assertSee('web1')->assertSee(url('/servers/1'), false)->assertSee('noch offen');

        $this->assertNotNull($entry->fresh()->read_at);
        $this->actingAs($admin)->get('/')->assertDontSee('badge-notification', false);
    }

    public function test_a_link_outside_the_panel_is_not_offered(): void
    {
        $admin = $this->admin();
        $entry = InboxMessage::create(['user_id' => $admin->getKey(), 'event' => 'server_offline', 'state' => 'raised',
            'key' => 'k', 'params' => ['server' => 'web1'], 'url' => 'https://evil.example.com/']);

        $this->actingAs($admin)->get(route('messages.show', $entry))->assertOk()->assertDontSee('evil.example.com');
    }

    public function test_nobody_reads_the_messages_of_someone_else(): void
    {
        $owner = $this->admin();
        $entry = InboxMessage::create(['user_id' => $owner->getKey(), 'event' => 'server_offline', 'state' => 'raised',
            'key' => 'k', 'params' => ['server' => 'secret-server'], 'url' => null]);

        $other = $this->admin();
        $this->actingAs($other)->get(route('messages.show', $entry))->assertNotFound();
        $this->actingAs($other)->get(route('messages.index'))->assertOk()->assertDontSee('secret-server');
        $this->actingAs($other)->post(route('messages.read-all'))->assertRedirect(route('messages.index'));
        $this->assertNull($entry->fresh()->read_at);

        $customer = User::factory()->create(['customer_id' => Customer::factory()->create()->id]);
        $this->actingAs($customer)->get(route('messages.index'))->assertForbidden();
        $this->actingAs($customer)->get(route('messages.show', $entry))->assertForbidden();
    }

    public function test_all_can_be_marked_read_and_old_messages_go(): void
    {
        $admin = $this->admin();
        $fresh = InboxMessage::create(['user_id' => $admin->getKey(), 'event' => 'server_offline', 'state' => 'raised', 'key' => 'a', 'params' => []]);
        $old = InboxMessage::create(['user_id' => $admin->getKey(), 'event' => 'server_offline', 'state' => 'resolved', 'key' => 'b', 'params' => []]);
        $old->forceFill(['created_at' => now()->subDays(91)])->save();

        $this->actingAs($admin)->post(route('messages.read-all'))->assertRedirect(route('messages.index'));
        $this->assertNotNull($fresh->fresh()->read_at);

        $this->artisan('model:prune', ['--model' => [InboxMessage::class]])->assertSuccessful();
        $this->assertNotNull($fresh->fresh());
        $this->assertNull($old->fresh());
    }

    public function test_the_list_shows_what_is_still_open_as_counted_on_the_app_icon(): void
    {
        Queue::fake();
        $admin = $this->admin();
        $this->actingAs($admin)->get(route('messages.index'))->assertOk()->assertSee(__('inbox.open.title', ['count' => 0]))->assertSee(__('inbox.open.none'));

        Notifier::raise(NotificationEvent::ServerOffline, 'server_offline:1', ['server' => 'web1'], url('/servers/1'));
        $entry = InboxMessage::firstOrFail();
        // Read, but still open.
        $this->actingAs($admin)->get(route('messages.show', $entry))->assertOk();
        $this->actingAs($admin)->get(route('messages.index'))->assertOk()
            ->assertSee(__('inbox.open.title', ['count' => 1]))->assertSee('web1')
            ->assertSee(route('messages.show', $entry), false)->assertSee(url('/servers/1'), false)
            ->assertDontSee('badge-notification', false);

        Notifier::resolve('server_offline:1');
        $this->actingAs($admin)->get(route('messages.index'))->assertOk()->assertSee(__('inbox.open.title', ['count' => 0]));
    }
}
