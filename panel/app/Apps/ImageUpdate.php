<?php

namespace App\Apps;

use App\Models\DockerApp;
use App\Models\ServerTask;
use App\Models\User;
use App\Servers\ScriptCall;
use App\Support\Audit;
use Carbon\CarbonInterface;

/**
 * Updates the images of an app (E-237, E-255): a backup first, as its own
 * task, then app-update, which goes back to the previous images when a
 * container does not come up again. A failed backup skips the update.
 * Without a backup target the update runs alone. By hand, or at night by
 * itself, as the update mode and rhythm of the app allow (E-259).
 */
final class ImageUpdate
{
    /**
     * Starts the update; returns whether a backup comes first.
     */
    public static function start(DockerApp $app, ?User $user, bool $automatic = false): bool
    {
        $backup = null;
        if ($app->server->backupActive()) {
            $backup = ServerTask::start($app->server, ScriptCall::appBackupBeforeUpdate($app->name, ! $app->backup_stop), $user, app: $app);
        }
        Audit::record($automatic ? 'app.auto_update' : 'app.update', $app, [
            'name' => $app->name,
            'services' => $app->imageUpdates(),
            'change' => $app->updateChange(),
            'backup' => $backup !== null,
        ], $user);
        ServerTask::start($app->server, ScriptCall::appUpdate($app->name), $user, after: $backup, app: $app);
        // The rhythm of automatic updates counts from here (E-259).
        $app->forceFill(['images_updated_at' => now()])->save();

        return $backup !== null;
    }

    /**
     * The automatic updates of one application server (E-255), in the hour
     * set for them: apps whose update mode covers the waiting images, whose
     * rhythm allows an update again (E-259), that are idle and whose images were not tried before. Images that failed
     * once wait for a newer one or for an update by hand.
     *
     * @return int how many updates started
     */
    public static function runDue(string $serverId, ?CarbonInterface $now = null): int
    {
        $now = ($now ?? now())->copy()->setTimezone((string) config('owpanel.timezone'));
        if ((int) $now->format('G') !== DockerApp::updateHour()) {
            return 0;
        }
        $started = 0;
        DockerApp::with('server')->where('server_id', $serverId)
            ->where('update_mode', '!=', DockerApp::UPDATE_MANUAL)
            ->whereIn('status', [DockerApp::STATUS_RUNNING, DockerApp::STATUS_STOPPED])
            ->get()
            ->each(function (DockerApp $app) use (&$started, $now): void {
                $signature = $app->updateSignature();
                if (! $app->updatesAutomatically() || ! $app->rhythmAllows($now) || $app->auto_update_tried === $signature || $app->busy()) {
                    return;
                }
                $app->forceFill(['auto_update_tried' => $signature])->save();
                self::start($app, null, automatic: true);
                $started++;
            });

        return $started;
    }
}
