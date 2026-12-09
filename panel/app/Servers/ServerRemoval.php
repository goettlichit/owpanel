<?php

namespace App\Servers;

use App\Enums\ServerScript;
use App\Enums\TaskStatus;
use App\Hetzner\HetznerCloud;
use App\Hetzner\HetznerException;
use App\Models\Database;
use App\Models\DockerApp;
use App\Models\Server;
use App\Models\ServerTask;
use App\Models\Site;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * "Remove server" (E-213): takes a website server without websites out of
 * the panel. If it answers, server-detach deletes its backups on request
 * and removes the key of the panel; then the gateway forgets its backend.
 * An observed server (E-215) has no backend: only server-detach runs,
 * deleting the Mailcow backups on request (E-218), or nothing for one
 * that does not answer.
 * Last, the panel deletes the subaccount on request and the server with
 * its tasks, metrics, rules and lists. A failed step leaves the server in
 * the panel with the reason, and the removal can start again.
 */
final class ServerRemoval
{
    public const BATCH_PREFIX = 'remove:';

    public const RUNNING = 'running';

    public const FAILED = 'failed';

    /** Tries to delete the subaccount, and the seconds between them (E-242). */
    public const SUBACCOUNT_TRIES = 3;

    public const SUBACCOUNT_WAIT_SECONDS = 15;

    /**
     * Why the server cannot be removed now, as a key of
     * servers.remove.refused, or null.
     */
    public static function refusal(Server $server): ?string
    {
        return match (true) {
            $server->hostsPanel() => 'panel',
            $server->removal_state === self::RUNNING => 'running',
            Site::query()->where('server_id', $server->getKey())
                ->orWhere('move_target_id', $server->getKey())
                ->orWhere('move_source_id', $server->getKey())->exists() => 'sites',
            Database::query()->where('server_id', $server->getKey())->exists() => 'databases',
            // Docker apps go first (E-222).
            DockerApp::query()->where('server_id', $server->getKey())->exists() => 'apps',
            ServerTask::query()->where('server_id', $server->getKey())
                ->whereIn('status', [TaskStatus::Pending->value, TaskStatus::Running->value])->exists() => 'busy',
            default => null,
        };
    }

    /**
     * Starts the removal. $offline removes a server that does not answer
     * without server-detach; its backups then stay in its directory.
     */
    public static function start(Server $server, User $user, bool $backups, bool $offline): void
    {
        $batch = self::BATCH_PREFIX.$server->getKey();
        $backups = $backups && $server->backupConfigured();
        // A server an earlier try already detached no longer lets the panel
        // in; that step is done (E-242).
        $detached = self::detachedTask($server);
        $server->forceFill(['removal_state' => self::RUNNING, 'removal_backups' => $backups, 'removal_error' => null])->save();
        Audit::record('server.removal_started', $server, ['name' => $server->name, 'backups' => $backups, 'offline' => $offline, 'detached' => $detached !== null], $user);

        $detach = $detached ?? ($offline ? null : ServerTask::start($server, ScriptCall::serverDetach($backups), $user, batch: $batch));
        $panel = Server::panelHost();
        if ($server->observed()) {
            if ($detach === null) {
                self::finish($server, $user);
            }

            return;
        }
        if ($panel === null) {
            self::finish($server, $user);

            return;
        }
        ServerTask::start($panel, ScriptCall::gatewayRemoveBackend($server->backendId()), $user, after: $detach, batch: $batch);
    }

    /**
     * The step of an earlier try that already detached the server, if any.
     */
    public static function detachedTask(Server $server): ?ServerTask
    {
        if ($server->removal_state !== self::FAILED) {
            return null;
        }

        return ServerTask::where('server_id', $server->getKey())
            ->where('batch', self::BATCH_PREFIX.$server->getKey())
            ->where('script', ServerScript::ServerDetach->value)
            ->where('status', TaskStatus::Succeeded->value)
            ->latest('created_at')->first();
    }

    public static function owns(ServerTask $task): bool
    {
        return str_starts_with((string) $task->batch, self::BATCH_PREFIX);
    }

    /**
     * Follows the steps: a failed one ends the removal, the gateway step
     * finishes it.
     */
    public static function taskFinished(ServerTask $task): void
    {
        $server = Server::find(substr((string) $task->batch, strlen(self::BATCH_PREFIX)));
        if ($server === null || $server->removal_state !== self::RUNNING) {
            return;
        }
        if ($task->status !== TaskStatus::Succeeded) {
            self::fail($server, (string) ($task->error ?? 'failed'));

            return;
        }
        if ($task->script === ServerScript::GatewaySite || ($server->observed() && $task->script === ServerScript::ServerDetach)) {
            self::finish($server, $task->user);
        }
    }

    private static function finish(Server $server, ?User $user): void
    {
        if ($server->removal_backups && $server->backup_box_id !== null && $server->backup_subaccount_id !== null) {
            // The Storage Box API at times does not answer in time; a short
            // wait mostly helps (E-242).
            for ($try = 1; ; $try++) {
                try {
                    HetznerCloud::fromSettings()->deleteSubaccount((int) $server->backup_box_id, (int) $server->backup_subaccount_id);
                    break;
                } catch (Throwable $e) {
                    $passing = $e instanceof HetznerException && in_array($e->errorCode, ['api_error', 'connection_failed', 'rate_limited', 'timeout'], true);
                    if ($passing && $try < self::SUBACCOUNT_TRIES) {
                        Sleep::for(self::SUBACCOUNT_WAIT_SECONDS)->seconds();

                        continue;
                    }
                    report($e);
                    self::fail($server, 'subaccount_failed: '.$e->getMessage());

                    return;
                }
            }
        }

        Audit::record('server.removed', $server, [
            'name' => $server->name, 'hostname' => $server->hostname, 'private_ipv4' => $server->private_ipv4,
            'backups' => $server->removal_backups, 'subaccount' => $server->removal_backups ? $server->backup_account : null,
        ], $user);
        DB::transaction(function () use ($server) {
            // Through the model, so the stored contents go with the lists.
            $server->blocklists()->get()->each->delete();
            ServerTask::query()->where('server_id', $server->getKey())->delete();
            $server->delete();
        });
    }

    private static function fail(Server $server, string $error): void
    {
        $server->forceFill(['removal_state' => self::FAILED, 'removal_error' => substr($error, 0, 64)])->save();
    }
}
