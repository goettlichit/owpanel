<?php

namespace App\Console\Commands;

use App\Enums\ServerScript;
use App\Enums\SiteStatus;
use App\Enums\TaskStatus;
use App\Models\DockerApp;
use App\Models\Server;
use App\Models\ServerTask;
use App\Models\Site;
use App\Servers\ScriptCall;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Starts the nightly backups of the websites (E-096), of the panel
 * itself (E-099), of Mailcow on a Mailcow server (E-218) and of the Docker
 * apps on an application server (E-233). Runs every minute; from each server's backup time on
 * (E-100), each active website of a connected server with backups switched
 * on, and the panel on its own server, gets one scheduled backup per slot:
 * once a day, or every 12, 6, 3 or 1 hours from that time on (E-103). The
 * tasks run one after another through the queue. A website waits while
 * another of its tasks runs and is left out while the server lacks it
 * (E-106). The tasks started for a server in one call share a batch, so
 * the message "backup finished" names exactly them; a website created
 * after the run gets its own, later batch.
 */
class RunBackups extends Command
{
    protected $signature = 'owpanel:backups';

    protected $description = 'Start the scheduled backups of the websites and the panel';

    public function handle(): int
    {
        // Each server at its own time and interval (E-100, E-103).
        Server::where('backup_ready', true)->whereNotNull('backup_box_id')->each(function (Server $server) {
            // A scheduled run counts from the start of the current slot on;
            // after the time is moved later in the day, the backup runs again.
            $startOfDay = $server->backupSlot();
            if ($startOfDay === null) {
                return;
            }
            $batch = (string) Str::ulid();
            // A Mailcow server backs up Mailcow, it has no websites (E-218).
            if ($server->observed()) {
                $this->backUpMailcow($server, $startOfDay, $batch);

                return;
            }
            // An application server backs up its apps (E-233).
            if ($server->application()) {
                $this->backUpApps($server, $startOfDay, $batch);

                return;
            }
            if ($server->hostsPanel()) {
                $this->backUpPanel($server, $startOfDay, $batch);
            }
            $server->sites()->where('status', SiteStatus::Active->value)->where('backup_enabled', true)->each(
                function (Site $site) use ($server, $startOfDay, $batch) {
                    // One scheduled backup per slot, and none while the previous
                    // one still waits or runs; arguments tell scheduled from manual.
                    $done = $site->tasks()->where('script', ServerScript::SiteBackup->value)
                        ->where(fn ($query) => $query->where('created_at', '>=', $startOfDay)
                            ->orWhereIn('status', [TaskStatus::Pending->value, TaskStatus::Running->value]))
                        ->get()
                        ->contains(fn (ServerTask $task) => ! in_array('--manual', (array) $task->arguments, true));
                    if ($done) {
                        return;
                    }
                    // Not while another task changes the website, e.g. a step
                    // of a rebuild, and not while the server lacks it (E-106).
                    if ($site->hasOpenTasks() || $site->missingOnServer()) {
                        return;
                    }
                    ServerTask::start($server, ScriptCall::siteBackup($site->system_user, false, $server->backupRetention()), null, $site, batch: $batch);
                    $this->line("{$site->domain}: backup started");
                },
            );
        });

        return self::SUCCESS;
    }

    /**
     * One scheduled Mailcow backup per slot, none while one waits or runs,
     * and none while a restore or the Mailcow update holds the server.
     */
    private function backUpMailcow(Server $server, CarbonInterface $startOfDay, string $batch): void
    {
        $tasks = $server->tasks()->whereIn('script', [ServerScript::MailcowBackup->value, ServerScript::MailcowRestore->value, ServerScript::MailcowUpdate->value])
            ->where(fn ($query) => $query->where('created_at', '>=', $startOfDay)
                ->orWhereIn('status', [TaskStatus::Pending->value, TaskStatus::Running->value]))
            ->get();
        $busy = $tasks->contains(fn (ServerTask $task) => in_array($task->status, [TaskStatus::Pending, TaskStatus::Running], true));
        $done = $tasks->contains(fn (ServerTask $task) => $task->script === ServerScript::MailcowBackup && ! in_array('--manual', (array) $task->arguments, true));
        if (! $busy && ! $done) {
            ServerTask::start($server, ScriptCall::mailcowBackup(false, $server->backupRetention()), null, batch: $batch);
            $this->line("{$server->name}: Mailcow backup started");
        }
    }

    /**
     * One scheduled backup per app and slot, for apps with backups switched
     * on that are installed, none while another task of the app waits or
     * runs; stopped for it unless the app is backed up while running.
     */
    private function backUpApps(Server $server, CarbonInterface $startOfDay, string $batch): void
    {
        DockerApp::where('server_id', $server->getKey())->where('backup_enabled', true)
            ->whereNotIn('status', [DockerApp::STATUS_DEPLOYING, DockerApp::STATUS_REMOVING])
            ->each(function (DockerApp $app) use ($server, $startOfDay, $batch) {
                $done = $app->tasks()->where('script', ServerScript::AppBackup->value)
                    ->where('created_at', '>=', $startOfDay)->get()
                    ->contains(fn (ServerTask $task) => ! in_array('--manual', (array) $task->arguments, true));
                if ($done || $app->busy()) {
                    return;
                }
                ServerTask::start($server, ScriptCall::appBackup($app->name, false, ! $app->backup_stop, $server->backupRetention()), null, batch: $batch, app: $app);
                $this->line("{$app->name}: backup started");
            });
    }

    private function backUpPanel(Server $server, CarbonInterface $startOfDay, string $batch): void
    {
        $done = $server->tasks()->where('script', ServerScript::PanelBackup->value)
            ->where(fn ($query) => $query->where('created_at', '>=', $startOfDay)
                ->orWhereIn('status', [TaskStatus::Pending->value, TaskStatus::Running->value]))
            ->get()
            ->contains(fn (ServerTask $task) => ! in_array('--manual', (array) $task->arguments, true));
        if (! $done) {
            ServerTask::start($server, ScriptCall::panelBackup(false, $server->backupRetention()), null, batch: $batch);
            $this->line('panel: backup started');
        }
    }
}
