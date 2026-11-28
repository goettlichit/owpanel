<?php

namespace App\Servers;

use App\Models\Customer;
use App\Models\Server;
use App\Models\ServerMetric;
use App\Models\Site;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Where a new website goes (E-161, E-201): the panel suggests the server
 * with the most reserve, the administrator decides. The reserve is the
 * smallest free share of disk (now), memory and CPU (both on average over
 * the kept metrics), so the bottleneck counts. A server that is offline
 * cannot be chosen.
 */
final class Placement
{
    /**
     * @param  Collection<int, Server>  $servers
     * @return Collection<string, array{server: Server, offline: bool, disk: ?int, memory: ?int, cpu: ?int, reserve: ?int, free_bytes: ?int}>
     */
    public static function options(Collection $servers): Collection
    {
        $ids = $servers->modelKeys();
        $averages = ServerMetric::whereIn('server_id', $ids)
            ->where('recorded_at', '>=', now()->subDays(ServerMetric::KEEP_DAYS))
            ->groupBy('server_id')
            ->select('server_id', DB::raw('AVG(cpu_percent) AS cpu'), DB::raw('AVG(memory_used * 1.0 / NULLIF(memory_total, 0)) AS memory'), DB::raw('MAX(recorded_at) AS latest'))
            ->get()->keyBy('server_id');

        return $servers->mapWithKeys(function (Server $server) use ($averages) {
            $average = $averages->get($server->getKey());
            $latest = $average === null ? null : ServerMetric::where('server_id', $server->getKey())
                ->where('recorded_at', $average->latest)->first(['disk_total', 'disk_used']);

            $disk = $latest !== null && $latest->disk_total > 0 ? self::percent(1 - $latest->disk_used / $latest->disk_total) : null;
            $memory = $average?->memory !== null ? self::percent(1 - (float) $average->memory) : null;
            $cpu = $average?->cpu !== null ? self::percent(1 - (float) $average->cpu / 100) : null;
            $shares = array_filter([$disk, $memory, $cpu], fn (?int $share) => $share !== null);

            return [$server->getKey() => [
                'server' => $server,
                'offline' => $server->onlineState() === 'offline',
                'disk' => $disk,
                'memory' => $memory,
                'cpu' => $cpu,
                'reserve' => $shares === [] ? null : min($shares),
                'free_bytes' => $latest !== null ? max(0, (int) $latest->disk_total - (int) $latest->disk_used) : null,
            ]];
        });
    }

    /**
     * The suggested server: the one with the most reserve among those that
     * can be chosen, else the first that can. A server with less free disk
     * than the customer may still fill is left out while another fits.
     *
     * @param  Collection<string, array{server: Server, offline: bool, reserve: ?int, free_bytes: ?int}>  $options
     */
    public static function suggested(Collection $options, ?int $neededBytes = null): ?Server
    {
        $choosable = $options->reject(fn (array $option) => $option['offline']);
        $fitting = $choosable->reject(fn (array $option) => $neededBytes !== null && $option['free_bytes'] !== null && $option['free_bytes'] < $neededBytes);
        $pool = $fitting->isNotEmpty() ? $fitting : $choosable;
        $best = $pool->filter(fn (array $option) => $option['reserve'] !== null)->sortByDesc('reserve')->first() ?? $pool->first();

        return $best['server'] ?? null;
    }

    /**
     * How much the customer may still fill by the package (E-126): its
     * storage limit less what its websites take now. Null without a limit.
     */
    public static function neededBytes(Customer $customer): ?int
    {
        $limit = $customer->package?->storage_mb;
        if ($limit === null) {
            return null;
        }
        $used = (int) Site::where('customer_id', $customer->getKey())->sum(DB::raw('COALESCE(usage_files_bytes, 0) + COALESCE(usage_db_bytes, 0)'));

        return max(0, (int) $limit * 1024 * 1024 - $used);
    }

    private static function percent(float $share): int
    {
        return (int) round(max(0.0, min(1.0, $share)) * 100);
    }
}
