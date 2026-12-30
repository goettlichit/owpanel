<?php

namespace App\Webhooks;

use App\Models\Setting;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Throwable;

/**
 * The one address the panel reports events to (E-269): address, secret and
 * chosen events. The secret is encrypted and not hashed, because signing
 * needs it; the address is encrypted too, it may hold a secret itself.
 */
final class WebhookSettings
{
    public const SECRET_PREFIX = 'owh_';

    public static function configured(): bool
    {
        return self::url() !== null && self::secret() !== null;
    }

    public static function url(): ?string
    {
        return self::decrypted(Setting::WEBHOOK_URL);
    }

    public static function secret(): ?string
    {
        return self::decrypted(Setting::WEBHOOK_SECRET);
    }

    /**
     * @return list<string>
     */
    public static function events(): array
    {
        $events = json_decode((string) Setting::get(Setting::WEBHOOK_EVENTS), true);

        return is_array($events) ? array_values(array_filter($events, 'is_string')) : [];
    }

    /**
     * @param  list<string>  $events
     */
    public static function save(string $url, array $events): void
    {
        Setting::put(Setting::WEBHOOK_URL, Crypt::encryptString($url));
        Setting::put(Setting::WEBHOOK_EVENTS, (string) json_encode(array_values($events)));
    }

    /**
     * A new secret, returned once in plain.
     */
    public static function renewSecret(): string
    {
        $secret = self::SECRET_PREFIX.Str::random(48);
        Setting::put(Setting::WEBHOOK_SECRET, Crypt::encryptString($secret));

        return $secret;
    }

    public static function remove(): void
    {
        foreach ([Setting::WEBHOOK_URL, Setting::WEBHOOK_SECRET, Setting::WEBHOOK_EVENTS] as $key) {
            Setting::put($key, null);
        }
    }

    private static function decrypted(string $key): ?string
    {
        $stored = Setting::get($key);
        if ($stored === null) {
            return null;
        }
        try {
            return Crypt::decryptString($stored);
        } catch (Throwable) {
            return null;
        }
    }
}
