<?php

namespace App\Jobs;

use App\Servers\ScriptCall;

/**
 * Reads the Mailcow backups of a Mailcow server (mailcow-backups, E-218) in
 * the query worker, like those of the panel. Nothing is stored.
 */
class ReadMailcowBackups extends ReadPanelBackups
{
    protected function call(): ScriptCall
    {
        return ScriptCall::mailcowBackups();
    }
}
