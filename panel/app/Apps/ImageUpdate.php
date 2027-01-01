<?php

namespace App\Apps;

use App\Models\DockerApp;
use App\Models\ServerTask;
use App\Models\User;
use App\Servers\ScriptCall;
use App\Support\Audit;

/**
 * Updates the images of an app (E-237, E-255): a backup first, as its own
 * task, then app-update, which goes back to the previous images when a
 * container does not come up again. A failed backup skips the update.
 * Without a backup target the update runs alone. By hand, or at night by
 * itself, as the update mode of the app allows.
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
        // By hand all images, by itself only those it may (E-275).
        $services = $automatic ? $app->automaticUpdates() : [];
        Audit::record($automatic ? 'app.auto_update' : 'app.update', $app, [
            'name' => $app->name,
            'services' => $automatic ? $services : $app->imageUpdates(),
            'change' => $app->updateChange($automatic ? $services : null),
            'backup' => $backup !== null,
        ], $user);
        ServerTask::start($app->server, ScriptCall::appUpdate($app->name, $services), $user, after: $backup, app: $app);

        return $backup !== null;
    }

    /**
     * The automatic updates of one application server, right after the
     * scheduled check found newer images (E-275): idle apps with images they
     * may install by themselves and did not try before. Images that failed
     * once wait for a newer one or for an update by hand.
     *
     * @return int how many updates started
     */
    public static function runDue(string $serverId): int
    {
        $started = 0;
        DockerApp::with('server')->where('server_id', $serverId)
            ->where('update_mode', DockerApp::UPDATE_SAFE)
            ->whereIn('status', [DockerApp::STATUS_RUNNING, DockerApp::STATUS_STOPPED])
            ->get()
            ->each(function (DockerApp $app) use (&$started): void {
                if ($app->automaticUpdates() === [] || $app->automaticTried() || $app->busy()) {
                    return;
                }
                $app->forceFill(['auto_update_tried' => $app->updateSignature()])->save();
                self::start($app, null, automatic: true);
                $started++;
            });

        return $started;
    }
}
