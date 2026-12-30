<?php

namespace App\Http\Controllers;

use App\Jobs\DeliverWebhooks;
use App\Models\ApiToken;
use App\Models\WebhookDelivery;
use App\Support\Audit;
use App\Support\PublicUrl;
use App\Webhooks\WebhookEvent;
use App\Webhooks\Webhooks;
use App\Webhooks\WebhookSender;
use App\Webhooks\WebhookSettings;
use App\Webhooks\WebhookStates;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * System -> API -> Webhooks (E-123, E-269): the address that learns about
 * changes, its secret (shown once), the events and the log of deliveries.
 */
class WebhookController extends Controller
{
    private const LOG_ENTRIES = 50;

    public function edit(Request $request): Response
    {
        Gate::authorize('viewAny', ApiToken::class);

        // No copy of the page with a fresh secret in any cache.
        return response()->view('system.webhooks', [
            'configured' => WebhookSettings::configured(),
            'url' => WebhookSettings::url(),
            'events' => WebhookSettings::configured() ? WebhookSettings::events() : array_column(WebhookEvent::cases(), 'value'),
            'plain' => $request->session()->get('webhook_secret_plain'),
            'deliveries' => WebhookDelivery::orderByDesc('created_at')->orderByDesc('id')->limit(self::LOG_ENTRIES)->get(),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function update(Request $request): RedirectResponse
    {
        Gate::authorize('create', ApiToken::class);

        $validated = $request->validate([
            'url' => ['required', 'string', 'max:500', function (string $attribute, mixed $value, \Closure $fail) {
                $checked = PublicUrl::check((string) $value);
                if (! $checked['ok']) {
                    $fail(__('webhooks.errors.'.$checked['reason']));
                }
            }],
            'events' => ['required', 'array', 'min:1'],
            'events.*' => ['string', Rule::enum(WebhookEvent::class)],
        ], ['events.required' => __('webhooks.events_required')]);

        // In the order of the page, whatever the form sent.
        $events = array_values(array_intersect(array_column(WebhookEvent::cases(), 'value'), $validated['events']));
        $first = ! WebhookSettings::configured();
        WebhookSettings::save($validated['url'], $events);
        if ($first) {
            WebhookStates::remember();
        }
        // Only the host: the address may hold a secret.
        Audit::record($first ? 'webhook.created' : 'webhook.updated', null, [
            'host' => (string) parse_url($validated['url'], PHP_URL_HOST),
            'events' => implode(', ', $events),
        ], $request->user());

        $redirect = redirect()->route('settings.api.webhooks');

        return $first
            ? $redirect->with('webhook_secret_plain', WebhookSettings::renewSecret())
            : $redirect->with('status', __('webhooks.saved'));
    }

    /**
     * A new secret applies at once; what the receiver refuses until it has
     * the new one is sent again.
     */
    public function renewSecret(Request $request): RedirectResponse
    {
        Gate::authorize('create', ApiToken::class);
        abort_unless(WebhookSettings::configured(), 404);

        $secret = WebhookSettings::renewSecret();
        Audit::record('webhook.secret_renewed', null, [], $request->user());

        return redirect()->route('settings.api.webhooks')->with('webhook_secret_plain', $secret);
    }

    /**
     * Sends a test at once, so the page can tell how it went.
     */
    public function test(): RedirectResponse
    {
        Gate::authorize('create', ApiToken::class);
        abort_unless(WebhookSettings::configured(), 404);

        $delivery = Webhooks::store(WebhookDelivery::TEST, ['test' => true], queued: false);
        $ok = WebhookSender::attempt($delivery);

        return redirect()->route('settings.api.webhooks')->with(
            $ok ? 'status' : 'error',
            $ok ? __('webhooks.test_ok', ['status' => $delivery->http_status])
                : __('webhooks.test_failed', ['error' => __('webhooks.errors.'.$delivery->error, ['status' => (string) $delivery->http_status])]),
        );
    }

    /**
     * Sends an event that did not get through again, with all repetitions.
     * It keeps its ID, so the receiver recognises it.
     */
    public function resend(Request $request, WebhookDelivery $delivery): RedirectResponse
    {
        Gate::authorize('create', ApiToken::class);
        abort_unless(WebhookSettings::configured() && $delivery->canResend(), 404);

        $delivery->forceFill(['status' => WebhookDelivery::PENDING, 'attempts' => 0, 'next_attempt_at' => now()])->save();
        DeliverWebhooks::dispatch();

        return redirect()->route('settings.api.webhooks')->with('status', __('webhooks.resent'));
    }

    public function destroy(Request $request): RedirectResponse
    {
        Gate::authorize('create', ApiToken::class);

        WebhookSettings::remove();
        WebhookDelivery::where('status', WebhookDelivery::PENDING)
            ->update(['status' => WebhookDelivery::CANCELLED, 'next_attempt_at' => null]);
        Audit::record('webhook.removed', null, [], $request->user());

        return redirect()->route('settings.api.webhooks')->with('status', __('webhooks.removed'));
    }
}
