<?php

namespace App\Jobs;

use App\Apps\AppUsage;
use App\Models\Server;
use App\Servers\ScriptCall;
use App\Servers\ScriptResult;
use App\Servers\ScriptRunner;
use App\Servers\ServerConnectionException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Reads CPU and memory of the apps of an application server (app-stats,
 * E-231) in the query worker and keeps the answer for the pages
 * (App\Apps\AppUsage). Not a task: it only reads and runs every few
 * seconds while a page with the values is open.
 */
class ReadAppUsage implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    private const MAX_OUTPUT_BYTES = 512 * 1024;

    public function __construct(public readonly string $serverId)
    {
        $this->onQueue(RunDatabaseQuery::QUEUE);
    }

    public function handle(ScriptRunner $runner): void
    {
        $reading = null;
        try {
            $reading = $this->read($runner);
        } finally {
            AppUsage::store($this->serverId, $reading);
        }
    }

    /**
     * @return array{at: int, cpus: int, memory_bytes: int, containers: list<array{app: string, service: string, cpu: float, memory_bytes: int}>}|null
     */
    private function read(ScriptRunner $runner): ?array
    {
        $server = Server::find($this->serverId);
        $call = ScriptCall::appStats();
        if ($server === null || ! $server->allows($call->script)) {
            return null;
        }

        $output = '';
        try {
            $result = $runner->run($server, $call, function (string $chunk) use (&$output): void {
                if (strlen($output) + strlen($chunk) <= self::MAX_OUTPUT_BYTES) {
                    $output .= $chunk;
                }
            });
        } catch (ServerConnectionException) {
            return null;
        } catch (Throwable $e) {
            report($e);

            return null;
        }

        $parsed = ScriptResult::fromOutput($call->script->value, $output, $result->exitCode, $result->timedOut);
        $json = $parsed->succeeded() ? ($parsed->json ?? []) : null;
        if (! is_array($json) || ! is_array($json['containers'] ?? null)) {
            return null;
        }

        $containers = [];
        foreach ($json['containers'] as $container) {
            if (! is_array($container) || ! is_string($container['app'] ?? null) || ! is_string($container['service'] ?? null)) {
                continue;
            }
            if (! preg_match('/^[a-z][a-z0-9-]{0,30}[a-z0-9]$/', $container['app']) || ! preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,62}$/', $container['service'])) {
                continue;
            }
            $containers[] = [
                'app' => $container['app'],
                'service' => $container['service'],
                'cpu' => is_int($container['cpu'] ?? null) || is_float($container['cpu'] ?? null) ? max(0.0, (float) $container['cpu']) : 0.0,
                'memory_bytes' => is_int($container['memory_bytes'] ?? null) ? max(0, $container['memory_bytes']) : 0,
            ];
        }

        return [
            'at' => time(),
            'cpus' => is_int($json['cpus'] ?? null) ? max(1, $json['cpus']) : 1,
            'memory_bytes' => is_int($json['memory_bytes'] ?? null) ? max(0, $json['memory_bytes']) : 0,
            'containers' => $containers,
        ];
    }
}
