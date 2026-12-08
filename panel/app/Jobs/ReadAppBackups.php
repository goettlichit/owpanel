<?php

namespace App\Jobs;

use App\Servers\LiveAnswers;
use App\Servers\ScriptCall;

/**
 * Reads the backups of one Docker app (app-backups, E-233), or with no name
 * every app that has backups (E-234), in the query worker, like those of
 * the panel. Nothing is stored.
 */
class ReadAppBackups extends ReadPanelBackups
{
    public function __construct(string $answerId, string $serverId, public readonly ?string $appName = null)
    {
        parent::__construct($answerId, $serverId);
    }

    protected function call(): ScriptCall
    {
        return $this->appName === null ? ScriptCall::appBackupsAll() : ScriptCall::appBackups($this->appName);
    }

    /**
     * @return array<string, mixed>
     */
    public static function awaitFor(string $serverId, ?string $appName): array
    {
        $id = bin2hex(random_bytes(16));
        static::dispatch($id, $serverId, $appName);

        return LiveAnswers::wait($id) ?? ['error' => 'query_worker_timeout'];
    }
}
