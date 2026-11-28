<?php

namespace App\Console\Commands;

use App\Backups\BackupCopy;
use Illuminate\Console\Command;

/**
 * Deletes temporary subaccounts that a task never got to delete, e.g. after
 * a crashed worker (E-202).
 */
class CleanTemporarySubaccounts extends Command
{
    protected $signature = 'owpanel:clean-temporary-subaccounts';

    protected $description = 'Delete leftover temporary subaccounts of the Storage Boxes';

    public function handle(): int
    {
        $count = BackupCopy::cleanUp();
        if ($count > 0) {
            $this->info("Deleted {$count} temporary subaccounts.");
        }

        return self::SUCCESS;
    }
}
