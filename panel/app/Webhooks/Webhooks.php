<?php

namespace App\Webhooks;

use App\Api\Format;
use App\Jobs\DeliverWebhooks;
use App\Models\Customer;
use App\Models\Site;
use App\Models\WebhookDelivery;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Reports events to the external system (E-269). An event is written in the
 * transaction of the change it reports and sent once that is through, so
 * nothing is reported that was rolled back. Never throws: a webhook cannot
 * break the work it reports on.
 *
 * Only websites of customers (docs/SICHERHEIT.md, "API und Webhooks",
 * rule 5), and only IDs, numbers and domain: no names, servers, notes or
 * error texts.
 */
final class Webhooks
{
    /**
     * @param  array<string, scalar|null>  $data  further values of this event
     * @param  Customer|null  $customer  if not the present one of the website
     */
    public static function site(WebhookEvent $event, Site $site, array $data = [], ?Customer $customer = null): void
    {
        self::report($event, fn () => $customer ?? ($site->customer_id === null ? null : Customer::find($site->customer_id)), [
            'site_id' => $site->id,
            'domain' => $site->domain,
        ] + $data);
    }

    /**
     * An event about all websites of a customer together.
     *
     * @param  array<string, scalar|null>  $data
     */
    public static function customer(WebhookEvent $event, Customer $customer, array $data = []): void
    {
        self::report($event, fn () => $customer, $data);
    }

    /**
     * @param  Closure(): (Customer|null)  $customer
     * @param  array<string, scalar|null>  $data
     */
    private static function report(WebhookEvent $event, Closure $customer, array $data): void
    {
        try {
            if (! WebhookSettings::configured() || ! in_array($event->value, WebhookSettings::events(), true)
                || ($owner = $customer()) === null) {
                return;
            }
            self::store($event->value, ['customer_id' => $owner->id, 'external_id' => $owner->external_id] + $data);
            DB::afterCommit(fn () => DeliverWebhooks::dispatch());
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * @param  array<string, scalar|null>  $data
     * @param  bool  $queued  false if the caller sends it itself
     */
    public static function store(string $type, array $data, bool $queued = true): WebhookDelivery
    {
        $delivery = new WebhookDelivery;
        $delivery->id = strtolower((string) Str::ulid());
        $delivery->fill([
            'type' => $type,
            'payload' => json_encode([
                'id' => $delivery->id,
                'type' => $type,
                'occurred_at' => Format::time(now()),
                'data' => $data,
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'status' => WebhookDelivery::PENDING,
            'next_attempt_at' => $queued ? now() : null,
        ])->save();

        return $delivery;
    }
}
