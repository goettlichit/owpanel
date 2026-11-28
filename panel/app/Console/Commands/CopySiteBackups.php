<?php

namespace App\Console\Commands;

use App\Backups\BackupCopy;
use App\Models\Server;
use App\Models\Site;
use App\Support\Audit;
use Illuminate\Console\Command;

/**
 * Copies all backups of a website to the repository of another server
 * (E-202). Part of moving a website (milestone 5.1); on its own for testing
 * and for keeping the backups of a website on a second server.
 *
 *   php artisan owpanel:copy-site-backups shop.example.de web02
 */
class CopySiteBackups extends Command
{
    protected $signature = 'owpanel:copy-site-backups
        {site : Domain or system user of the website}
        {server : Name of the target server}';

    protected $description = 'Copy the backups of a website to another server';

    public function handle(): int
    {
        $site = Site::where('domain', $this->argument('site'))->orWhere('system_user', $this->argument('site'))->first();
        $target = Server::where('name', $this->argument('server'))->first();
        if ($site === null || $target === null) {
            $this->error('Unknown website or server.');

            return self::FAILURE;
        }
        if ($site->server === null || ! BackupCopy::possible($site->server, $target)) {
            $this->error('Both servers need a connected backup and must differ; the Hetzner API token must be set.');

            return self::FAILURE;
        }

        $task = BackupCopy::start($site, $target, null);
        Audit::record('site.backups_copied', $site, ['from' => $site->server->name, 'to' => $target->name], null);
        $this->info("Started task {$task->getKey()} on the panel server. Its log is under Servers → Tasks.");

        return self::SUCCESS;
    }
}
