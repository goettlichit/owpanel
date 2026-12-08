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
     * With --all: the apps with backups, names checked (E-234).
     *
     * @param  array<string, mixed>  $json
     * @return array<string, mixed>
     */
    protected function answer(array $json): array
    {
        if ($this->appName !== null) {
            return parent::answer($json);
        }
        $apps = [];
        foreach (is_array($json['apps'] ?? null) ? $json['apps'] : [] as $app) {
            if (is_array($app) && is_string($app['name'] ?? null) && preg_match('/^[a-z][a-z0-9-]{0,30}[a-z0-9]$/', $app['name'])) {
                $apps[] = [
                    'name' => $app['name'],
                    'count' => is_int($app['count'] ?? null) ? $app['count'] : 0,
                    'latest' => is_string($app['latest'] ?? null) && strtotime($app['latest']) !== false ? $app['latest'] : null,
                    'directory' => ($app['directory'] ?? false) === true,
                ];
            }
        }

        return ['apps' => $apps];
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
