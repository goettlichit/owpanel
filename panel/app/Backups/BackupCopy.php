<?php

namespace App\Backups;

use App\Enums\ServerScript;
use App\Hetzner\HetznerCloud;
use App\Hetzner\HetznerException;
use App\Models\Server;
use App\Models\ServerTask;
use App\Models\Site;
use App\Models\TemporarySubaccount;
use App\Models\User;
use App\Servers\ScriptCall;
use RuntimeException;

/**
 * Copies the backups of a website from the repository of one server to
 * that of another (E-202, milestone 5.1). The panel server does it: the
 * panel knows the repository passwords anyway (E-097), so no website server
 * ever sees the backups of another one. For the run the panel opens a
 * read-only subaccount on the source directory and one on the target
 * directory, with passwords that exist only for this call, and deletes both
 * when the task ends.
 */
final class BackupCopy
{
    /** Leftovers of a crashed run go after this many minutes. */
    public const STALE_MINUTES = 90;

    /**
     * Starts the copy on the panel server.
     */
    public static function start(Site $site, Server $target, ?User $user, ?ServerTask $after = null, ?Server $source = null, ?string $batch = null): ServerTask
    {
        $source ??= $site->server;
        $panel = Server::panelHost() ?? throw new RuntimeException('The panel server is not known.');
        if ($source === null || $source->is($target)) {
            throw new RuntimeException('Source and target must be different servers.');
        }

        return ServerTask::start($panel, new ScriptCall(ServerScript::BackupCopy, [
            '--site', $site->system_user, '--source-server', (string) $source->getKey(), '--target-server', (string) $target->getKey(),
        ]), $user, site: $site, after: $after, batch: $batch);
    }

    /**
     * Whether both servers can take part: each with a connected backup.
     */
    public static function possible(Server $source, Server $target): bool
    {
        return ! $source->is($target)
            && $source->backupConfigured() && (bool) $source->backup_ready
            && $target->backupConfigured() && (bool) $target->backup_ready
            && HetznerCloud::configured();
    }

    /**
     * The call as the task runs: opens the two subaccounts now.
     */
    public static function call(ServerTask $task, ?HetznerCloud $api = null): ScriptCall
    {
        $arguments = $task->arguments;
        $source = Server::find(self::argument($arguments, '--source-server'));
        $target = Server::find(self::argument($arguments, '--target-server'));
        $site = self::argument($arguments, '--site');
        if ($source === null || $target === null || ! preg_match('/^ow[0-9]{5}$/', $site) || ! self::possible($source, $target)) {
            throw new RuntimeException('Both servers need a connected backup.');
        }
        $api ??= HetznerCloud::fromSettings();
        // The panel server reaches the box from outside only if it needs to.
        $external = (bool) Server::panelHost()?->backup_external;
        $from = self::open($api, $task, $source, readonly: true, external: $external);
        $to = self::open($api, $task, $target, readonly: false, external: $external);

        return new ScriptCall(ServerScript::BackupCopy, [
            '--site', $site,
            '--source-host', (string) $source->backup_host, '--source-account', $from['username'],
            '--target-host', (string) $target->backup_host, '--target-account', $to['username'],
        ], 'source-repo'."\t".$source->backup_repo_password."\n"
            .'source-password'."\t".$from['password']."\n"
            .'target-repo'."\t".$target->backup_repo_password."\n"
            .'target-password'."\t".$to['password']."\n");
    }

    /**
     * Deletes the subaccounts of a task once it ended, whatever the outcome.
     */
    public static function finished(ServerTask $task, ?HetznerCloud $api = null): void
    {
        self::remove(TemporarySubaccount::where('task_id', $task->getKey())->whereNull('removed_at')->get(), $api);
    }

    /**
     * Subaccounts of runs that never ended, e.g. after a crash.
     */
    public static function cleanUp(?HetznerCloud $api = null): int
    {
        $stale = TemporarySubaccount::whereNull('removed_at')->where('created_at', '<', now()->subMinutes(self::STALE_MINUTES))->get();
        self::remove($stale, $api);

        return $stale->count();
    }

    /**
     * @param  iterable<TemporarySubaccount>  $subaccounts
     */
    private static function remove(iterable $subaccounts, ?HetznerCloud $api): void
    {
        foreach ($subaccounts as $subaccount) {
            try {
                ($api ??= HetznerCloud::fromSettings())->deleteSubaccount($subaccount->box_id, $subaccount->subaccount_id);
                $subaccount->forceFill(['removed_at' => now()])->save();
            } catch (HetznerException) {
                // Tried again by the hourly clean-up.
            }
        }
    }

    /**
     * @return array{username: string, password: string}
     */
    private static function open(HetznerCloud $api, ServerTask $task, Server $server, bool $readonly, bool $external): array
    {
        $password = HetznerCloud::storagePassword();
        $boxId = (int) $server->backup_box_id;
        $id = $api->createSubaccount($boxId, BackupTarget::homeDirectory($server), $password,
            'OWPanel temporary '.($readonly ? 'read ' : 'write ').$server->display_name,
            [HetznerCloud::LABEL => 'backup-copy', HetznerCloud::LABEL_SERVER => strtolower((string) $server->getKey())],
            $external, $readonly);
        // Recorded before anything else can fail, so it is always deleted.
        (new TemporarySubaccount)->forceFill(['task_id' => $task->getKey(), 'box_id' => $boxId, 'subaccount_id' => $id])->save();
        $sub = $api->subaccount($boxId, $id) ?? throw new HetznerException('not_found');

        return ['username' => $sub['username'], 'password' => $password];
    }

    /**
     * @param  array<int, string>  $arguments
     */
    private static function argument(array $arguments, string $name): string
    {
        $index = array_search($name, $arguments, true);

        return $index === false ? '' : (string) ($arguments[$index + 1] ?? '');
    }
}
