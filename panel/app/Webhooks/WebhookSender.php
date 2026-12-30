<?php

namespace App\Webhooks;

use App\Models\WebhookDelivery;
use App\Support\PublicUrl;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Sends one event (E-269): HTTPS to a public address only, pinned to the
 * checked IP, no redirects (docs/SICHERHEIT.md, "API und Webhooks", rules 6
 * to 8). Every answer with 2xx is a success. Of the answer only the status
 * is kept.
 */
final class WebhookSender
{
    public const SIGNATURE_HEADER = 'OWPanel-Signature';

    /** Seconds for one attempt, all addresses of the host together. */
    public const TIMEOUT = 10;

    private const CONNECT_TIMEOUT = 4;

    /**
     * Signed anew for each attempt: the receiver refuses an old time, and a
     * repetition after hours is still a fresh request.
     */
    public static function signature(string $secret, string $body, int $time): string
    {
        return 't='.$time.',v1='.hash_hmac('sha256', $time.'.'.$body, $secret);
    }

    /**
     * One attempt. A failed one is planned again, or given up after the
     * last; a test is never repeated.
     */
    public static function attempt(WebhookDelivery $delivery): bool
    {
        $started = hrtime(true);
        [$status, $error] = self::send($delivery->payload);
        $ok = $error === null;

        $attempts = $delivery->attempts + 1;
        $wait = $delivery->type === WebhookDelivery::TEST ? null : (WebhookDelivery::RETRIES[$attempts - 1] ?? null);
        $delivery->forceFill([
            'attempts' => $attempts,
            'last_attempt_at' => now(),
            'http_status' => $status,
            'error' => $error,
            'duration_ms' => (int) ((hrtime(true) - $started) / 1_000_000),
            'status' => match (true) {
                $ok => WebhookDelivery::DELIVERED,
                $wait !== null => WebhookDelivery::PENDING,
                default => WebhookDelivery::FAILED,
            },
            'next_attempt_at' => $ok || $wait === null ? null : now()->addSeconds($wait),
        ])->save();

        return $ok;
    }

    /**
     * @return array{0: int|null, 1: string|null} HTTP status and the kind of error: 'format', 'https',
     *                                            'resolve', 'internal', 'connection', 'timeout', 'tls', 'status' or 'unknown'
     */
    private static function send(string $body): array
    {
        $url = WebhookSettings::url();
        $secret = WebhookSettings::secret();
        if ($url === null || $secret === null) {
            return [null, 'unknown'];
        }
        $checked = PublicUrl::check($url);
        if (! $checked['ok']) {
            return [null, $checked['reason']];
        }

        $error = 'connection';
        $deadline = microtime(true) + self::TIMEOUT;
        // A second address only if the first cannot be reached; once
        // connected, a slow answer uses up the time.
        foreach (array_slice($checked['ips'], 0, 2) as $ip) {
            $left = $deadline - microtime(true);
            if ($left < 1) {
                break;
            }
            try {
                $response = self::post($url, $body, $secret, PublicUrl::pinned($checked, $ip), $left);

                return [$response->status(), $response->successful() ? null : 'status'];
            } catch (ConnectionException $e) {
                $error = self::connectionError($e);
            } catch (Throwable $e) {
                // Without the message: it can hold the address.
                report(new RuntimeException('Webhook could not be sent: '.$e::class));

                return [null, 'unknown'];
            }
        }

        return [null, $error];
    }

    /**
     * Only the kind of error, for the log; the message holds the address.
     */
    private static function connectionError(ConnectionException $e): string
    {
        return match (true) {
            str_contains($e->getMessage(), 'cURL error 28') => 'timeout',
            preg_match('/cURL error (35|51|58|60|77|83)\b/', $e->getMessage()) === 1 => 'tls',
            default => 'connection',
        };
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private static function post(string $url, string $body, string $secret, array $options, float $timeout): Response
    {
        return Http::timeout(max(1, (int) floor($timeout)))->connectTimeout(min(self::CONNECT_TIMEOUT, max(1, (int) floor($timeout))))
            ->withOptions($options)
            ->withUserAgent('OWPanel')
            ->withHeaders([self::SIGNATURE_HEADER => self::signature($secret, $body, now()->getTimestamp())])
            ->withBody($body, 'application/json')
            ->post($url);
    }
}
