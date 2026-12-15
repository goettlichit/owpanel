<?php

namespace App\Api;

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
}
