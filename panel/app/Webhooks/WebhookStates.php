<?php

namespace App\Webhooks;

use App\Api\Format;
use App\Customers\StorageQuota;
use App\Models\Customer;
use App\Models\Site;

/**
 * Certificates and storage change by time and measurement, not by an
 * action. Once a minute their state is compared with the one last known,
 * and only a new one is reported (E-269).
 */
final class WebhookStates
{
    /** Shares of the storage in the package that are reported, highest first. */
    public const THRESHOLDS = [100, 80];

    /**
     * Percentage points below a threshold before it counts as left, so
     * usage that wavers around it is not reported again and again.
     */
    public const MARGIN = 5;

    public static function check(): void
    {
        self::compare(true);
    }

    /**
     * When the webhooks are turned on: what is so already is noted, not
     * reported.
     */
    public static function remember(): void
    {
        self::compare(false);
    }

    private static function compare(bool $report): void
    {
        Site::where('tls', true)->orWhereNotNull('webhook_certificate')->lazyById()
            ->each(fn (Site $site) => self::certificate($site, $report));
        Customer::with(['package', 'sites'])
            ->where(fn ($query) => $query->whereHas('package', fn ($query) => $query->whereNotNull('storage_mb'))->orWhereNotNull('webhook_storage'))
            ->lazyById()->each(fn (Customer $customer) => self::storage($customer, $report));
    }

    private static function certificate(Site $site, bool $report): void
    {
        $state = $site->certificateState();
        // Not read yet: neither good nor bad.
        if ($state === 'unknown') {
            return;
        }
        $state = in_array($state, ['expiring', 'expired'], true) ? $state : null;
        if ($state === $site->webhook_certificate) {
            return;
        }
        // Past the model: "updated_at" is about the website itself.
        Site::whereKey($site->id)->toBase()->update(['webhook_certificate' => $state]);
        if ($report && $state !== null) {
            Webhooks::site(
                $state === 'expired' ? WebhookEvent::CertificateExpired : WebhookEvent::CertificateExpiring,
                $site, ['expires_at' => Format::time($site->certificate_expires_at)],
            );
        }
    }

    private static function storage(Customer $customer, bool $report): void
    {
        $limit = StorageQuota::limitBytes($customer);
        $used = $customer->sites->isEmpty() ? 0 : StorageQuota::usedBytes($customer);
        // Not measured yet.
        if ($limit !== null && $used === null) {
            return;
        }
        $before = $customer->webhook_storage;
        $now = $limit === null || $limit <= 0 ? null : self::threshold((int) $used / $limit * 100, $before);
        if ($now === $before) {
            return;
        }
        Customer::whereKey($customer->id)->toBase()->update(['webhook_storage' => $now]);
        // Falling from 100 to 80 is no news.
        if ($report && $now !== null && $now > (int) $before) {
            Webhooks::customer(WebhookEvent::StorageThreshold, $customer, ['percent' => $now]);
        }
    }

    private static function threshold(float $percent, ?int $before): ?int
    {
        foreach (self::THRESHOLDS as $threshold) {
            if ($percent >= $threshold - ($before !== null && $before >= $threshold ? self::MARGIN : 0)) {
                return $threshold;
            }
        }

        return null;
    }
}
