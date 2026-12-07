<?php

namespace App\Apps;

use App\Jobs\ReadAppUsage;
use App\Models\DockerApp;
use App\Models\Server;
use Illuminate\Support\Facades\Cache;

/**
 * CPU and memory of the Docker apps (E-231), read with app-stats in the
 * query worker and kept for a short while per application server. Pages
 * poll it; a new reading starts only when the last one is older than a
 * few seconds and none is on its way, so several open pages cost one
 * docker stats per server.
 */
final class AppUsage
{
    /** A reading younger than this is not read again. */
    public const FRESH_SECONDS = 10;

    /** A reading older than this is not shown any more. */
    public const SHOWN_SECONDS = 120;

    /**
     * The last reading of a server, if it is recent enough.
     *
     * @return array{at: int, cpus: int, memory_bytes: int, containers: list<array{app: string, service: string, cpu: float, memory_bytes: int}>}|null
     */
    public static function of(Server $server): ?array
    {
        $reading = Cache::get(self::key($server->getKey()));

        return is_array($reading) && time() - $reading['at'] <= self::SHOWN_SECONDS ? $reading : null;
    }

    /**
     * Starts a new reading in the query worker unless a fresh one is there
     * or one is on its way.
     */
    public static function refresh(Server $server): void
    {
        $reading = Cache::get(self::key($server->getKey()));
        if (is_array($reading) && time() - $reading['at'] < self::FRESH_SECONDS) {
            return;
        }
        if (Cache::add(self::pendingKey($server->getKey()), true, 60)) {
            ReadAppUsage::dispatch((string) $server->getKey());
        }
    }

    /**
     * Stores a reading (from the job); null only ends the waiting.
     *
     * @param  array{at: int, cpus: int, memory_bytes: int, containers: list<array{app: string, service: string, cpu: float, memory_bytes: int}>}|null  $reading
     */
    public static function store(string $serverId, ?array $reading): void
    {
        if ($reading !== null) {
            Cache::put(self::key($serverId), $reading, self::SHOWN_SECONDS * 2);
        }
        Cache::forget(self::pendingKey($serverId));
    }

    /**
     * The usage of one app: CPU as share of the whole server (docker stats
     * counts per core), memory in bytes and as share of the server, and
     * the same per container; null before the first reading.
     *
     * @return array{cpu: float, memory_bytes: int, memory_percent: float, services: array<string, array{cpu: float, memory_bytes: int}>}|null
     */
    public static function forApp(DockerApp $app): ?array
    {
        $reading = $app->server === null ? null : self::of($app->server);
        if ($reading === null) {
            return null;
        }
        $cpus = max(1, $reading['cpus']);
        $services = [];
        foreach ($reading['containers'] as $container) {
            if ($container['app'] !== $app->name) {
                continue;
            }
            $before = $services[$container['service']] ?? ['cpu' => 0.0, 'memory_bytes' => 0];
            $services[$container['service']] = [
                'cpu' => $before['cpu'] + $container['cpu'] / $cpus,
                'memory_bytes' => $before['memory_bytes'] + $container['memory_bytes'],
            ];
        }
        $memory = array_sum(array_column($services, 'memory_bytes'));

        return [
            'cpu' => array_sum(array_column($services, 'cpu')),
            'memory_bytes' => $memory,
            'memory_percent' => $reading['memory_bytes'] > 0 ? $memory / $reading['memory_bytes'] * 100 : 0.0,
            'services' => $services,
        ];
    }

    private static function key(string $serverId): string
    {
        return "app-usage:{$serverId}";
    }

    private static function pendingKey(string $serverId): string
    {
        return "app-usage-pending:{$serverId}";
    }
}
