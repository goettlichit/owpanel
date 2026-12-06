<?php

namespace App\Sites;

use App\Backups\BackupCopy;
use App\Enums\ServerScript;
use App\Enums\SiteStatus;
use App\Enums\TaskStatus;
use App\Models\Database;
use App\Models\Server;
use App\Models\ServerTask;
use App\Models\Site;
use App\Models\User;
use App\Notify\NotificationEvent;
use App\Notify\Notifier;
use App\Servers\ScriptCall;
use App\Support\Audit;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Moves a website with its backups to another server (milestone 5.1b,
 * E-203). Every step is an ordinary server task; the tasks of one phase
 * wait for each other, and the end of a phase's last task starts the next
 * phase here (taskFinished()). Tasks of a move carry the batch
 * "move:<ulid>" and change the website only through this class.
 *
 * 1. Online: back up on the source (A), copy the backups to the target (B),
 *    write the backend on B with its databases and restore the newest
 *    backup there.
 * 2. Pause: the gateway shows the page "temporarily unavailable", A rests
 *    PHP, cron and SFTP (site-suspend), a last backup takes the changes,
 *    they are copied and restored on B, then both servers count files and
 *    rows.
 * 3. Switch: the gateway points to B without the pause; cron and SFTP on B.
 * 4. Check: backups copied, files, bytes and rows equal, HTTP status not
 *    worse. Then A's backend goes with A's copies of the backups (E-204).
 *    Otherwise the old state stays stopped on A and an administrator
 *    decides: remove it or go back to A.
 *
 * A failure before the switch takes the website back to A.
 */
final class SiteMove
{
    public const BATCH_PREFIX = 'move:';

    public const PREPARING = 'preparing';

    public const PAUSED = 'paused';

    public const SWITCHING = 'switching';

    /** The old state on A is being removed. */
    public const REMOVING = 'removing';

    public const DONE = 'done';

    /** Failed before the switch; while the target is set, the way back runs. */
    public const FAILED = 'failed';

    /** On B, the old state stays stopped on A until an administrator decides. */
    public const KEPT = 'kept';

    /** From "kept" back to A. */
    public const RETURNING = 'returning';

    public const RETURNED = 'returned';

    /**
     * Why the website cannot move to $target now, as a key below
     * sites.move.refused, or null if it can.
     */
    public static function refusal(Site $site, ?Server $target): ?string
    {
        return self::siteRefusal($site) ?? self::targetRefusal($site, $target);
    }

    /**
     * Why the website itself cannot move now, whatever the target.
     */
    public static function siteRefusal(Site $site): ?string
    {
        return match (true) {
            $site->isMoving() => 'moving',
            $site->status !== SiteStatus::Active => 'not_active',
            $site->isSuspended() => 'suspended',
            $site->hasOpenTasks() => 'busy',
            $site->databases()->where('status', '!=', SiteStatus::Active->value)->exists() => 'databases',
            default => null,
        };
    }

    private static function targetRefusal(Site $site, ?Server $target): ?string
    {
        $source = $site->server;

        return match (true) {
            $target === null || $source === null || $source->is($target) => 'same_server',
            // The panel only watches it (E-215).
            $target->observed() => 'observed',
            // Only apps live there (E-219).
            $target->application() => 'application',
            Server::panelHost() === null => 'no_gateway',
            $source->onlineState() !== 'online' || $target->onlineState() !== 'online' => 'offline',
            ! BackupCopy::possible($source, $target) => 'backups',
            ! $target->hostsPanel() && blank($target->backend_cert) => 'backend_cert',
            $site->php_version !== null && $target->phpFor($site) === null => 'php',
            default => null,
        };
    }

    /**
     * Starts the move. Returns the first task.
     */
    public static function start(Site $site, Server $target, ?User $user): ServerTask
    {
        if (($reason = self::refusal($site, $target)) !== null) {
            throw new RuntimeException('The website cannot move: '.$reason);
        }

        return DB::transaction(function () use ($site, $target, $user) {
            $source = $site->server;
            $batch = self::BATCH_PREFIX.strtolower((string) Str::ulid());
            $site->forceFill([
                'move_target_id' => $target->getKey(),
                'move_source_id' => null,
                'move_state' => self::PREPARING,
                'move_batch' => $batch,
                'move_report' => [
                    'source' => $source->display_name,
                    'target' => $target->display_name,
                    'started_at' => now()->toIso8601String(),
                    'user' => $user?->getKey(),
                ],
            ])->save();

            $first = ServerTask::start($source, ScriptCall::siteBackup($site->system_user, true, $source->backupRetention()), $user, $site, batch: $batch);
            $previous = BackupCopy::start($site, $target, $user, $first, $source, $batch);
            $previous = SiteDeploy::backendOn($site, $target, $user, $previous, $batch);
            // Own nginx rules, read when the task runs (E-184).
            if (WebserverRules::any($site)) {
                $previous = ServerTask::start($target, ScriptCall::siteNginx($site->system_user, [], []), $user, $site, after: $previous, batch: $batch);
            }
            // With their stored passwords, which go on stdin (E-078).
            $site->databases()->orderBy('name')->get()->each(function (Database $database) use ($target, $site, $user, $batch, &$previous) {
                $previous = ServerTask::start($target, ScriptCall::dbCreate($database->name), $user, $site, $database, after: $previous, batch: $batch);
            });
            $previous = ServerTask::start($target, ScriptCall::siteRestore($site->system_user, ScriptCall::LATEST, 'all'), $user, $site, after: $previous, batch: $batch);
            $site->forceFill(['move_task_id' => $previous->getKey()])->save();

            Audit::record('site.move_started', $site, [
                'domain' => $site->domain,
                'from' => $source->getKey(),
                'to' => $target->getKey(),
            ], $user);

            return $first;
        });
    }

    /**
     * Removes the old state on the source after an administrator looked at
     * a move that stayed "kept".
     */
    public static function removeOld(Site $site, ?User $user): ServerTask
    {
        $source = $site->moveSource ?? throw new RuntimeException('The website has no old state.');
        if ($site->move_state !== self::KEPT || $site->hasOpenTasks()) {
            throw new RuntimeException('The old state can only be removed after a kept move.');
        }
        Audit::record('site.move_old_removed', $site, ['domain' => $site->domain, 'server' => $source->getKey()], $user);

        return self::removeSource($site, $source, $user);
    }

    /**
     * Goes back to the source after a "kept" move: the target rests, the
     * source runs again, the gateway points to it, the target's state goes.
     * Changes since the switch stay only in the backups of the target.
     */
    public static function returnToSource(Site $site, ?User $user): ServerTask
    {
        $source = $site->moveSource ?? throw new RuntimeException('The website has no old state.');
        $target = $site->server;
        if ($site->move_state !== self::KEPT || $site->hasOpenTasks()) {
            throw new RuntimeException('Going back is only possible after a kept move.');
        }

        return DB::transaction(function () use ($site, $source, $target, $user) {
            $batch = (string) $site->move_batch;
            $site->forceFill(['move_state' => self::RETURNING])->save();
            $rest = ServerTask::start($target, ScriptCall::siteSuspend($site->system_user), $user, $site, batch: $batch);
            $wake = ServerTask::start($source, ScriptCall::siteSuspend($site->system_user, false), $user, $site, after: $rest, batch: $batch);
            $gateway = SiteDeploy::gatewayTo($site, $source, false, $user, $wake, $batch);
            // The target's backups stay: only they hold the changes since
            // the switch.
            $remove = ServerTask::start($target, ScriptCall::siteDelete($site->system_user, true), $user, $site, after: $gateway, batch: $batch);
            $site->forceFill(['move_task_id' => $remove->getKey()])->save();
            Audit::record('site.move_returned', $site, ['domain' => $site->domain, 'server' => $source->getKey()], $user);

            return $rest;
        });
    }

    /**
     * Called by the queue worker for every finished task of a move, instead
     * of the usual follow-up of website and database: during a move no task
     * on the target may mark the website as failed.
     */
    public static function taskFinished(ServerTask $task): void
    {
        $site = $task->site()->first();
        if ($site === null || $site->move_batch === null || $site->move_batch !== $task->batch) {
            return;
        }

        if ($task->status !== TaskStatus::Succeeded) {
            self::stepFailed($site, $task);

            return;
        }

        // The gateway now takes the visitors to the server it names.
        if ($task->script === ServerScript::GatewaySite && ! in_array('--suspended', (array) $task->arguments, true)
            && in_array($site->move_state, [self::SWITCHING, self::RETURNING], true)) {
            self::answersFrom($site, $task);
        }

        if ($task->getKey() !== $site->move_task_id) {
            return;
        }

        match ($site->move_state) {
            self::PREPARING => self::pause($site, $task->user),
            self::PAUSED => self::switch($site, $task->user),
            self::SWITCHING => self::check($site, $task->user),
            self::REMOVING => self::finish($site, self::DONE),
            self::RETURNING => self::finish($site, self::RETURNED),
            // The way back after a failure has ended.
            self::FAILED => self::unlock($site),
            default => null,
        };
    }

    /**
     * Phase 2: pause, last changes, counting on both servers.
     */
    private static function pause(Site $site, ?User $user): void
    {
        $source = $site->server;
        $target = $site->moveTarget;
        $batch = (string) $site->move_batch;
        // Measured before the pause, through the gateway.
        self::report($site, ['http' => ['before' => self::httpStatus($site)], 'paused_at' => now()->toIso8601String()]);

        // In one transaction, so the tasks start only once the last one is
        // known as the end of the phase.
        DB::transaction(function () use ($site, $source, $target, $batch, $user) {
            $site->forceFill(['move_state' => self::PAUSED])->save();
            $previous = SiteDeploy::gatewayTo($site, $source, true, $user, null, $batch);
            $previous = ServerTask::start($source, ScriptCall::siteSuspend($site->system_user), $user, $site, after: $previous, batch: $batch);
            $previous = ServerTask::start($source, ScriptCall::siteBackup($site->system_user, true, $source->backupRetention()), $user, $site, after: $previous, batch: $batch);
            $previous = BackupCopy::start($site, $target, $user, $previous, $source, $batch);
            $previous = ServerTask::start($target, ScriptCall::siteRestore($site->system_user, ScriptCall::LATEST, 'all'), $user, $site, after: $previous, batch: $batch);
            // Counted while nothing can change, so visitors on B do not alter
            // the result after the switch.
            $previous = ServerTask::start($source, ScriptCall::siteInventory($site->system_user), $user, $site, after: $previous, batch: $batch);
            $previous = ServerTask::start($target, ScriptCall::siteInventory($site->system_user), $user, $site, after: $previous, batch: $batch);
            $site->forceFill(['move_task_id' => $previous->getKey()])->save();
        });
    }

    /**
     * Phase 3: the gateway to B, then cron jobs and SFTP there.
     */
    private static function switch(Site $site, ?User $user): void
    {
        $target = $site->moveTarget;
        $batch = (string) $site->move_batch;
        DB::transaction(function () use ($site, $target, $batch, $user) {
            $site->forceFill(['move_state' => self::SWITCHING])->save();

            $previous = SiteDeploy::gatewayTo($site, $target, false, $user, null, $batch);
            // Both read their data when they run (E-088, E-089).
            if ($site->cronJobs()->where('enabled', true)->exists()) {
                $previous = ServerTask::start($target, ScriptCall::siteCron($site->system_user, []), $user, $site, after: $previous, batch: $batch);
            }
            if ($site->sftp_enabled) {
                $previous = ServerTask::start($target, ScriptCall::siteSftp($site->system_user, false), $user, $site, after: $previous, batch: $batch);
            }
            $site->forceFill(['move_task_id' => $previous->getKey()])->save();
        });
    }

    /**
     * The steps of the phases still to come, which exist as tasks only once
     * their phase starts: shown as waiting, so the list is whole from the
     * start.
     *
     * @return list<array{script: ServerScript, server: ?Server}>
     */
    public static function plannedSteps(Site $site): array
    {
        $phase = match ($site->move_state) {
            self::PREPARING => 2,
            self::PAUSED => 3,
            self::SWITCHING => 4,
            default => null,
        };
        if ($phase === null) {
            return [];
        }
        $source = $site->moveSource ?? $site->server;
        $target = $site->moveTarget;
        $panel = Server::panelHost();
        $step = fn (ServerScript $script, ?Server $server) => ['script' => $script, 'server' => $server];

        return array_values(array_merge(
            $phase <= 2 ? [
                $step(ServerScript::GatewaySite, $panel),
                $step(ServerScript::SiteSuspend, $source),
                $step(ServerScript::SiteBackup, $source),
                $step(ServerScript::BackupCopy, $panel),
                $step(ServerScript::SiteRestore, $target),
                $step(ServerScript::SiteInventory, $source),
                $step(ServerScript::SiteInventory, $target),
            ] : [],
            $phase <= 3 ? array_filter([
                $step(ServerScript::GatewaySite, $panel),
                $site->cronJobs()->where('enabled', true)->exists() ? $step(ServerScript::SiteCron, $target) : null,
                $site->sftp_enabled ? $step(ServerScript::SiteSftp, $target) : null,
            ]) : [],
            [$step(ServerScript::SiteDelete, $source)],
        ));
    }

    /**
     * The gateway answers from the server its task named: the target after
     * the switch, the source after going back. Certificate state as the
     * gateway reports it.
     */
    private static function answersFrom(Site $site, ServerTask $gateway): void
    {
        $returning = $site->move_state === self::RETURNING;
        $server = $returning ? $site->moveSource : $site->moveTarget;
        if ($server === null || $server->is($site->server)) {
            return;
        }
        $previous = $site->server_id;
        $expires = $gateway->result['certificate_expires'] ?? null;
        $site->forceFill([
            'server_id' => $server->getKey(),
            // After the switch the source keeps the old state; going back
            // ends the move, so both stay as they are until it is unlocked.
            ...($returning ? [] : ['move_source_id' => $previous]),
            'tls' => ($gateway->result['tls'] ?? false) === true,
            'www_tls' => ($gateway->result['www_tls'] ?? false) === true,
            'certificate_expires_at' => is_int($expires) && $expires > 0 ? Carbon::createFromTimestamp($expires) : $site->certificate_expires_at,
        ])->save();
        // The databases answer where the website does from now on.
        $site->databases()->update(['server_id' => $server->getKey()]);
        $site->unsetRelation('server')->unsetRelation('moveSource')->unsetRelation('moveTarget');
        self::report($site, ['switched_at' => now()->toIso8601String()]);
        Audit::record('site.moved', $site, ['domain' => $site->domain, 'from' => $previous, 'to' => $server->getKey()], $gateway->user);
    }

    /**
     * Phase 4: compares and removes the old state, or keeps it.
     */
    private static function check(Site $site, ?User $user): void
    {
        $check = self::compare($site);
        self::report($site, ['check' => $check]);
        if (! $check['ok']) {
            $site->forceFill(['move_state' => self::KEPT])->save();
            self::notify($site, self::KEPT);

            return;
        }

        self::removeSource($site, $site->moveSource, $user);
    }

    /**
     * The result of the check, with what differs.
     *
     * @return array<string, mixed>
     */
    public static function compare(Site $site): array
    {
        $tasks = ServerTask::where('batch', $site->move_batch)->where('status', TaskStatus::Succeeded->value)
            ->orderBy('created_at')->orderBy('id')->get();
        $inventory = fn (?string $server) => $tasks->filter(fn (ServerTask $task) => $task->script === ServerScript::SiteInventory && $task->server_id === $server)
            ->last()?->result;
        $source = $inventory($site->move_source_id);
        $target = $inventory($site->server_id);
        $copy = $tasks->filter(fn (ServerTask $task) => $task->script === ServerScript::BackupCopy)->last()?->result;

        $rows = fn (?array $inventory) => collect($inventory['databases'] ?? [])
            ->flatMap(fn (array $database) => collect($database['tables'] ?? [])
                ->mapWithKeys(fn (array $table) => [((string) ($database['name'] ?? '')).'/'.((string) ($table['table'] ?? '')) => (int) ($table['rows'] ?? 0)]))
            ->all();
        $sourceRows = $rows($source);
        $targetRows = $rows($target);
        $differences = [];
        foreach (array_unique(array_merge(array_keys($sourceRows), array_keys($targetRows))) as $key) {
            if (($sourceRows[$key] ?? null) !== ($targetRows[$key] ?? null)) {
                [$database, $table] = explode('/', $key, 2) + [1 => ''];
                $differences[] = ['database' => $database, 'table' => self::tableName($table), 'source' => $sourceRows[$key] ?? null, 'target' => $targetRows[$key] ?? null];
            }
        }
        $databases = fn (?array $inventory) => collect($inventory['databases'] ?? [])->pluck('name')->sort()->values()->all();

        $before = $site->move_report['http']['before'] ?? 0;
        $after = self::httpStatus($site);
        $checks = [
            'backups' => is_array($copy) && (int) ($copy['source'] ?? -1) >= 0,
            'files' => is_array($source) && is_array($target)
                && ($source['files'] ?? null) === ($target['files'] ?? null) && ($source['bytes'] ?? null) === ($target['bytes'] ?? null),
            'databases' => is_array($source) && is_array($target) && $databases($source) === $databases($target) && $differences === [],
            'http' => self::httpRank($after) <= self::httpRank((int) $before),
        ];

        return [
            'ok' => ! in_array(false, $checks, true),
            'checks' => $checks,
            'backups' => ['source' => $copy['source'] ?? null, 'target' => $copy['target'] ?? null, 'copied' => $copy['copied'] ?? null],
            'files' => [
                'source' => ['files' => $source['files'] ?? null, 'bytes' => $source['bytes'] ?? null],
                'target' => ['files' => $target['files'] ?? null, 'bytes' => $target['bytes'] ?? null],
            ],
            'tables' => count($sourceRows),
            'differences' => array_slice($differences, 0, 50),
            'http' => ['before' => (int) $before, 'after' => $after],
        ];
    }

    /**
     * What went wrong decides the way: before the switch back to A, after
     * it the website stays on B and the old state is kept.
     */
    private static function stepFailed(Site $site, ServerTask $task): void
    {
        $back = in_array($site->move_state, [self::FAILED, self::RETURNING], true);
        self::report($site, [($back ? 'failed_back_step' : 'failed_step') => [
            'task' => $task->getKey(),
            'script' => $task->script->value,
            'server' => $task->server?->display_name,
            'error' => $task->error,
            'state' => $site->move_state,
        ]]);

        match ($site->move_state) {
            self::PREPARING => self::rollBack($site, false, $task->user),
            self::PAUSED => self::rollBack($site, true, $task->user),
            self::SWITCHING => $site->server_id === $site->move_target_id
                ? self::keep($site)
                : self::rollBack($site, true, $task->user),
            self::REMOVING => self::keep($site),
            // A step of the way back failed; the task names it.
            self::FAILED, self::RETURNING => self::unlock($site, $site->move_state === self::RETURNING),
            default => null,
        };
    }

    /**
     * Back to A before the switch: A runs again, the gateway shows it
     * without the pause, and whatever reached B goes. The backups copied to
     * B stay there.
     */
    private static function rollBack(Site $site, bool $paused, ?User $user): void
    {
        $source = $site->server;
        $target = $site->moveTarget;
        $batch = (string) $site->move_batch;
        DB::transaction(function () use ($site, $source, $target, $batch, $paused, $user) {
            $site->forceFill(['move_state' => self::FAILED])->save();

            $previous = null;
            if ($paused) {
                $previous = ServerTask::start($source, ScriptCall::siteSuspend($site->system_user, false), $user, $site, batch: $batch);
                $previous = SiteDeploy::gatewayTo($site, $source, false, $user, $previous, $batch);
            }
            // The copied backups go too; the source still has them (E-204).
            $previous = ServerTask::start($target, ScriptCall::siteDelete($site->system_user, true, true), $user, $site, after: $previous, batch: $batch);
            $site->forceFill(['move_task_id' => $previous->getKey()])->save();
        });
        self::notify($site, self::FAILED);
    }

    private static function keep(Site $site): void
    {
        $site->forceFill(['move_state' => self::KEPT])->save();
        self::notify($site, self::KEPT);
    }

    private static function removeSource(Site $site, ?Server $source, ?User $user): ServerTask
    {
        $source ??= throw new RuntimeException('The website has no old state.');

        return DB::transaction(function () use ($site, $source, $user) {
            $site->forceFill(['move_state' => self::REMOVING])->save();
            // With its backups: the target holds the checked copies (E-204).
            $task = ServerTask::start($source, ScriptCall::siteDelete($site->system_user, true, true), $user, $site, batch: (string) $site->move_batch);
            $site->forceFill(['move_task_id' => $task->getKey()])->save();

            return $task;
        });
    }

    private static function finish(Site $site, string $state): void
    {
        $site->forceFill(['move_state' => $state])->save();
        self::unlock($site);
        if ($state === self::DONE) {
            self::notify($site, self::DONE);
        }
    }

    /**
     * The move has ended: other changes are allowed again.
     */
    private static function unlock(Site $site, bool $returnFailed = false): void
    {
        if ($returnFailed) {
            $site->forceFill(['move_state' => self::FAILED])->save();
        }
        self::report($site, ['finished_at' => now()->toIso8601String()]);
        $site->forceFill(['move_target_id' => null, 'move_source_id' => null, 'move_task_id' => null])->save();
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private static function report(Site $site, array $values): void
    {
        $site->forceFill(['move_report' => array_replace_recursive((array) $site->move_report, $values)])->save();
    }

    private static function notify(Site $site, string $state): void
    {
        try {
            Notifier::notify(NotificationEvent::MoveFinished, 'move:'.$site->move_batch.':'.$state, [
                'site' => $site->domain,
                'result' => __('sites.move.result.'.$state),
                'source' => (string) ($site->move_report['source'] ?? ''),
                'target' => (string) ($site->move_report['target'] ?? ''),
            ], route('sites.move', $site));
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * The HTTP status of the website through the gateway, 0 if it does not
     * answer. Redirects are not followed.
     */
    public static function httpStatus(Site $site): int
    {
        try {
            return Http::timeout(15)->connectTimeout(5)->withoutRedirecting()
                ->withUserAgent('OWPanel move check')
                ->get(($site->tls ? 'https://' : 'http://').$site->domain.'/')->status();
        } catch (Throwable) {
            return 0;
        }
    }

    /**
     * 0 for an answer, 1 for an error of the request, 2 for a server error
     * or no answer.
     */
    private static function httpRank(int $status): int
    {
        return match (true) {
            $status >= 200 && $status < 400 => 0,
            $status >= 400 && $status < 500 => 1,
            default => 2,
        };
    }

    /**
     * Table names come in hex from site-inventory.
     */
    private static function tableName(string $hex): string
    {
        $name = preg_match('/^([0-9a-f]{2})+$/', $hex) === 1 ? hex2bin($hex) : false;

        return $name === false ? $hex : $name;
    }
}
