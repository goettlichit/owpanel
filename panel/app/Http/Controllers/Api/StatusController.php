<?php

namespace App\Http\Controllers\Api;

use App\Api\Format;
use App\Models\Alert;
use App\Models\Server;
use App\Models\ServerMetric;
use App\Support\PanelRelease;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * GET /api/v1/status: state of all servers, open alerts and version of the
 * panel, for the operator's own displays such as the menu bar app (E-272).
 * The only request that names servers, with a right of its own; read only.
 *
 * No addresses, users or websites. Of an alert only its kind: the texts of
 * the panel hold names of customers and tokens.
 */
class StatusController extends ApiController
{
    public function __invoke(Request $request): JsonResponse
    {
        $locale = $request->getPreferredLanguage(['en', 'de']) ?? 'en';
        $servers = Server::with('latestMetric')->get()
            ->sortBy(fn (Server $server) => [
                array_search($server->group(), collect(Server::GROUPS)->flatten()->all(), true),
                $server->display_name,
            ])->values();
        $alerts = Alert::whereNull('resolved_at')->orderByDesc('opened_at')->orderByDesc('id')->get();

        return response()->json(['data' => [
            'state' => $this->state($servers, $alerts),
            'checked_at' => Format::time(now()),
            'panel' => [
                'version' => PanelRelease::installed(),
                'latest_version' => PanelRelease::latest()['version'],
                'update_available' => PanelRelease::updateAvailable(),
                'url' => Format::panelUrl('dashboard'),
            ],
            'servers' => $servers->map(fn (Server $server) => $this->server($server))->all(),
            'alerts' => $alerts->map(fn (Alert $alert) => [
                'id' => $alert->id,
                'type' => $alert->event->value,
                'title' => __('notifications.events.'.$alert->event->value.'.label', [], $locale),
                'opened_at' => Format::time($alert->opened_at),
            ])->all(),
        ]]);
    }

    /**
     * "critical": a server does not answer. "warning": an alert is open, or
     * a server needs a restart, security updates or its first check.
     *
     * @param  Collection<int, Server>  $servers
     * @param  Collection<int, Alert>  $alerts
     */
    private function state(Collection $servers, Collection $alerts): string
    {
        return match (true) {
            $servers->contains(fn (Server $server) => $server->onlineState() === 'offline') => 'critical',
            $alerts->isNotEmpty(),
            $servers->contains(fn (Server $server) => $server->onlineState() !== 'online'
                || in_array($server->updateState(), ['reboot', 'security'], true)) => 'warning',
            default => 'ok',
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function server(Server $server): array
    {
        $online = $server->onlineState() === 'online';

        return [
            'id' => $server->id,
            'name' => $server->display_name,
            'role' => $server->group(),
            'state' => $server->onlineState(),
            'last_seen_at' => Format::time($server->last_seen_at),
            'booted_at' => Format::time($server->booted_at),
            'reboot_required' => $server->rebootRequired(),
            'updates' => $server->updates === null ? null : [
                'pending' => (int) ($server->updates['pending'] ?? 0),
                'security' => (int) ($server->updates['security'] ?? 0),
            ],
            // An old measurement says nothing about a server that is gone.
            'load' => $online ? $this->load($server->latestMetric) : null,
            'panel_url' => Format::panelUrl('servers.show', $server),
        ];
    }

    /**
     * @return array<string, float|string|null>|null
     */
    private function load(?ServerMetric $metric): ?array
    {
        return $metric === null ? null : [
            'cpu_percent' => $metric->cpu_percent === null ? null : round($metric->cpu_percent, 1),
            'memory_percent' => round($metric->memoryPercent(), 1),
            'disk_percent' => round($metric->diskPercent(), 1),
            'measured_at' => Format::time($metric->recorded_at),
        ];
    }
}
