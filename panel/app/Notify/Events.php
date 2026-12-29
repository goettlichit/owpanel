<?php

namespace App\Notify;

use App\Enums\ServerScript;
use App\Enums\TaskStatus;
use App\Models\Customer;
use App\Models\Server;
use App\Models\ServerSnapshot;
use App\Models\ServerTask;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Lang;

/**
 * One-off messages about things that happened (E-104): finished backups,
 * snapshots and restores, failed tasks, restarts and installed updates.
 * Called where the panel learns about them; never throws, so a message
 * can never break the work it reports on.
 */
final class Events
{
    /** Scripts that only read; their failures show where they are used. */
    private const QUIET_SCRIPTS = [
        ServerScript::ServerStatus, ServerScript::ServerUpdates, ServerScript::ServerLogs, ServerScript::SiteLogs,
        ServerScript::DbQuery, ServerScript::PanelTest, ServerScript::SiteBackups, ServerScript::SiteBackupFiles,
        ServerScript::PanelBackups, ServerScript::PanelBackupFiles, ServerScript::AppStatus,
    ];

    public static function taskFinished(ServerTask $task): void
    {
        self::safely(function () use ($task) {
            $manual = in_array('--manual', (array) $task->arguments, true);
            // The backup before an update reports a failure like one by
            // hand: the update then does not run (E-255).
            $beforeUpdate = in_array('--before-update', (array) $task->arguments, true);
            $backup = in_array($task->script, [ServerScript::SiteBackup, ServerScript::PanelBackup, ServerScript::AppBackup], true);
            $server = $task->server;

            if ($task->status === TaskStatus::Failed) {
                // Scheduled backups have their own alert with all-clear.
                // Updates of the server scripts are retried and have their
                // own alert (E-187).
                $scriptsUpdate = $task->script === ServerScript::ServerScriptsUpdate
                    || ($task->script === ServerScript::PanelUpdate && in_array('--fetch-archive', (array) $task->arguments, true));
                if (($backup && ! $manual && ! $beforeUpdate) || $scriptsUpdate || in_array($task->script, self::QUIET_SCRIPTS, true)) {
                    return;
                }
                Notifier::notify(NotificationEvent::TaskFailed, "task:{$task->getKey()}", [
                    'server' => $server->name,
                    'task' => __('tasks.scripts.'.$task->script->value),
                    'site' => (string) ($task->site?->domain ?? ''),
                    'error' => (string) $task->errorMessage(),
                ], route('tasks.show', $task));

                return;
            }

            // The steps of a move report together when it ends (E-203).
            if ($task->status !== TaskStatus::Succeeded || $task->isMoveTask()) {
                return;
            }

            if (in_array($task->script, [ServerScript::SiteRestore, ServerScript::AppRestore], true)) {
                Notifier::notify(NotificationEvent::RestoreFinished, "restore:{$task->getKey()}", [
                    'server' => $server->name,
                    'site' => (string) ($task->site?->domain ?? $task->app?->name ?? ''),
                    'duration' => self::duration($task->started_at, $task->finished_at),
                ], route('tasks.show', $task));

                return;
            }

            // An automatic update of an app's images went through (E-255).
            if ($task->script === ServerScript::AppUpdate && $task->user_id === null && $task->app !== null) {
                Notifier::notify(NotificationEvent::AppAutoUpdated, "app_auto_updated:{$task->getKey()}", [
                    'server' => $server->name,
                    'app' => $task->app->name,
                    'services' => $task->app->fresh()?->versionSummary() ?? '',
                ], route('apps.show', $task->app));

                return;
            }

            if ($backup && $manual) {
                Notifier::notify(NotificationEvent::BackupSucceeded, "backup:{$task->getKey()}", [
                    'server' => $server->name,
                    'items' => self::backupItem($task),
                    'duration' => self::duration($task->started_at, $task->finished_at),
                ], route('tasks.show', $task));

                return;
            }

            if ($backup) {
                self::scheduledBackupsDone($task);
            }
        });
    }

    /**
     * One message when the last scheduled backup of a run has finished and
     * all of them succeeded; failures have their own alert. A run is the
     * batch of tasks RunBackups started together. A backup without batch,
     * e.g. the panel's first one when the Storage Box is connected, is a
     * run of its own.
     */
    private static function scheduledBackupsDone(ServerTask $finished): void
    {
        $server = $finished->server;
        $tasks = $finished->batch === null
            ? collect([$finished])
            : $server->tasks()->with(['site', 'app'])->where('batch', $finished->batch)->get();

        if ($tasks->contains(fn (ServerTask $task) => ! $task->isFinished())
            || $tasks->contains(fn (ServerTask $task) => $task->status !== TaskStatus::Succeeded)) {
            return;
        }

        Notifier::notify(NotificationEvent::BackupSucceeded, 'backups:'.($finished->batch ?? $finished->getKey()), [
            'server' => $server->name,
            'items' => $tasks->map(fn (ServerTask $task) => self::backupItem($task))->unique()->sort()->implode(', '),
            'duration' => self::duration($tasks->min('started_at'), $tasks->max('finished_at')),
        ], route('servers.backups', $server));
    }

    /**
     * What a backup task saved: a website, a Docker app (E-233) or the panel.
     */
    private static function backupItem(ServerTask $task): string
    {
        return $task->site?->domain ?? $task->app?->name ?? __('notifications.panel');
    }

    public static function snapshotDone(ServerSnapshot $run): void
    {
        self::safely(fn () => Notifier::notify(NotificationEvent::SnapshotSucceeded, "snapshot:{$run->getKey()}", [
            'server' => (string) $run->server?->name,
            'duration' => self::duration($run->created_at, $run->finished_at),
        ], $run->server ? route('servers.snapshots', $run->server) : null));
    }

    public static function serverRestarted(Server $server, CarbonInterface $bootedAt): void
    {
        self::safely(fn () => Notifier::notify(NotificationEvent::ServerRestarted, "restarted:{$server->getKey()}", [
            'server' => $server->name,
            'time' => $bootedAt->copy()->setTimezone((string) config('owpanel.timezone'))->isoFormat('LT'),
            'kernel' => (string) $server->kernel,
        ], route('servers.show', $server)));
    }

    /**
     * @param  array<string, mixed>  $run  newest entry of the update history
     */
    public static function updatesInstalled(Server $server, array $run): void
    {
        self::safely(function () use ($server, $run) {
            $packages = array_slice((array) ($run['packages'] ?? []), 0, 8);
            $more = (int) ($run['count'] ?? 0) - count($packages);
            Notifier::notify(NotificationEvent::UpdatesInstalled, "updates:{$server->getKey()}", [
                'server' => $server->name,
                'count' => (int) ($run['count'] ?? 0),
                'kind' => __('notifications.update_kinds.'.(($run['kind'] ?? '') === 'manual' ? 'manual' : 'automatic')),
                'packages' => implode(', ', $packages).($more > 0 ? ' …' : ''),
            ], route('servers.show', $server));
        });
    }

    /**
     * The panel was updated, or its update failed (E-185).
     */
    public static function panelUpdateFinished(bool $succeeded, string $version, string $from, ?string $error): void
    {
        self::safely(function () use ($succeeded, $version, $from, $error) {
            $panel = Server::panelHost();
            $url = $panel !== null ? route('servers.updates', $panel) : route('dashboard');
            if ($succeeded) {
                Notifier::notify(NotificationEvent::PanelUpdated, "panel_updated:{$version}", ['version' => $version, 'from' => $from], $url);

                return;
            }
            Notifier::notify(NotificationEvent::PanelUpdateFailed, "panel_update_failed:{$version}", [
                'version' => $version,
                'from' => $from,
                'error' => $error !== null && Lang::has('tasks.errors.'.$error) ? __('tasks.errors.'.$error) : (string) $error,
            ], $url);
        });
    }

    /**
     * The external system created a customer (E-266); website and access
     * follow by hand. Only numbers: the message outlives a deleted customer.
     */
    public static function customerCreatedByApi(Customer $customer): void
    {
        self::safely(fn () => Notifier::notify(NotificationEvent::CustomerCreated, "customer_created:{$customer->getKey()}", [
            'number' => $customer->display_number,
            'external' => (string) $customer->external_id,
        ], route('customers.show', $customer)));
    }

    private static function duration(mixed $from, mixed $to): string
    {
        if (! $from instanceof CarbonInterface || ! $to instanceof CarbonInterface) {
            return '–';
        }
        $seconds = max(0, (int) $from->diffInSeconds($to, true));

        return $seconds < 60
            ? __('notifications.duration.seconds', ['count' => $seconds])
            : __('notifications.duration.minutes', ['count' => (int) ceil($seconds / 60)]);
    }

    private static function safely(callable $callback): void
    {
        try {
            $callback();
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
