<?php

namespace App\Api;

use App\Models\Site;
use App\Oidc\OidcSettings;
use Carbon\CarbonInterface;

/**
 * Shared forms of values in API answers (E-261): points in time as
 * ISO 8601 in UTC, sizes in bytes as integers.
 */
final class Format
{
    public static function time(?CarbonInterface $time): ?string
    {
        return $time?->toIso8601ZuluString();
    }

    /**
     * An absolute address in the panel, built from the configured address
     * and not from the Host header of the request.
     *
     * @param  array<string, mixed>|object  $parameters
     */
    public static function panelUrl(string $route, array|object $parameters = []): string
    {
        return rtrim((string) config('app.url'), '/').route($route, $parameters, false);
    }

    /**
     * The link behind "Verwalten" on the homepage (E-130, E-263). With
     * Pocket ID a guest goes straight to its login and back to the page.
     */
    public static function manageUrl(Site $site): string
    {
        $pocketId = once(fn () => OidcSettings::configured());

        return self::panelUrl('my.sites.show', ['site' => $site, ...($pocketId ? ['login' => 'pocket-id'] : [])]);
    }
}
