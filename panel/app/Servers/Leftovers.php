<?php

namespace App\Servers;

use App\Enums\TaskStatus;
use App\Models\Database;
use App\Models\DockerApp;
use App\Models\Server;
use App\Models\ServerTask;
use App\Models\Site;

/**
 * The daily comparison of a server with the panel (E-214): website
 * directories, Linux users, backend and PHP configurations and databases
 * the panel does not know there; at the gateway also configurations of
 * unknown websites and upstreams of unknown servers. Only reported, never
 * removed by the panel.
 */
final class Leftovers
{
    public const INTERVAL_HOURS = 24;

    /**
     * Kinds in the answer of server-inventory, in the order shown; on
     * application servers app directories and foreign Compose projects
     * from app-status (E-237).
     */
    public const KINDS = ['sites', 'users', 'backends', 'pools', 'databases', 'gateways', 'upstreams', 'apps', 'projects'];

    private const APP = '/^(?!.*--)[a-z][a-z0-9-]{0,30}[a-z0-9]$/';

    private const PROJECT = '/^[a-z0-9][a-z0-9_-]{0,62}$/';

    private const SITE_USER = '/^ow[1-5][0-9]{4}$/';

    private const DATABASE = '/^ow[1-5][0-9]{4}_[a-z0-9][a-z0-9_]{0,15}$/';

    private const BACKEND = '/^[0-9a-z]{1,40}$/';

    public static function isDue(Server $server): bool
    {
        return $server->leftovers_checked_at === null
            || $server->leftovers_checked_at->lessThan(now()->subHours(self::INTERVAL_HOURS));
    }

    /**
     * A server with open tasks may be in the middle of creating or removing
     * something; it is compared at a later check.
     */
    public static function busy(Server $server): bool
    {
        return ServerTask::query()->where('server_id', $server->getKey())
            ->whereIn('status', [TaskStatus::Pending->value, TaskStatus::Running->value])->exists();
    }

    /**
     * Compares the answer of server-inventory and stores what is unknown.
     *
     * @param  array<string, mixed>  $inventory
     */
    public static function store(Server $server, array $inventory): void
    {
        $id = $server->getKey();
        // Websites at home here, also during a move to or from the server.
        $local = Site::query()->where(fn ($query) => $query->where('server_id', $id)->orWhere('move_target_id', $id)->orWhere('move_source_id', $id))
            ->pluck('system_user')->all();
        $databases = Database::query()->where('server_id', $id)->pluck('name')
            ->concat(Database::query()->whereIn('site_id', Site::query()->where('move_target_id', $id)->orWhere('move_source_id', $id)->select('id'))->pluck('name'))
            ->all();
        $known = [
            'sites' => $local, 'users' => $local, 'backends' => $local, 'pools' => $local,
            'databases' => $databases,
            // The gateway serves every website and knows every server.
            'gateways' => Site::query()->pluck('system_user')->all(),
            'upstreams' => Server::query()->get()->map(fn (Server $each) => $each->backendId())->all(),
        ];
        $patterns = [
            'sites' => self::SITE_USER, 'users' => self::SITE_USER, 'backends' => self::SITE_USER, 'pools' => self::SITE_USER,
            'databases' => self::DATABASE, 'gateways' => self::SITE_USER, 'upstreams' => self::BACKEND,
        ];

        $found = [];
        foreach (self::KINDS as $kind) {
            $names = is_array($inventory[$kind] ?? null) ? array_slice($inventory[$kind], 0, 500) : [];
            $unknown = array_values(array_unique(array_filter(
                $names,
                fn ($name) => is_string($name) && preg_match($patterns[$kind], $name) === 1 && $name !== 'ow10000' && ! in_array($name, $known[$kind], true),
            )));
            sort($unknown);
            if ($unknown !== []) {
                $found[$kind] = $unknown;
            }
        }

        $server->forceFill(['leftovers' => $found, 'leftovers_checked_at' => now()])->save();
    }

    /**
     * Compares the answer of app-status on an application server (E-237):
     * directories under /srv/owpanel/apps/ without an app of the panel on
     * this server, and Compose projects that are not apps of the panel.
     *
     * @param  array<string, mixed>  $status
     */
    public static function storeApps(Server $server, array $status): void
    {
        $known = DockerApp::where('server_id', $server->getKey())->pluck('name')->all();
        $directories = [];
        foreach (array_slice(is_array($status['apps'] ?? null) ? $status['apps'] : [], 0, 500) as $entry) {
            $name = is_array($entry) ? ($entry['name'] ?? null) : null;
            if (is_string($name) && preg_match(self::APP, $name) === 1 && ! in_array($name, $known, true)) {
                $directories[] = $name;
            }
        }
        $projects = array_filter(
            array_slice(is_array($status['foreign'] ?? null) ? $status['foreign'] : [], 0, 500),
            fn ($name) => is_string($name) && preg_match(self::PROJECT, $name) === 1,
        );
        $found = array_filter([
            'apps' => self::sorted($directories),
            'projects' => self::sorted($projects),
        ]);

        $server->forceFill(['leftovers' => $found, 'leftovers_checked_at' => now()])->save();
    }

    /**
     * @param  array<int, string>  $names
     * @return list<string>
     */
    private static function sorted(array $names): array
    {
        $names = array_values(array_unique($names));
        sort($names);

        return $names;
    }

    public static function count(Server $server): int
    {
        return array_sum(array_map('count', is_array($server->leftovers) ? $server->leftovers : []));
    }
}
