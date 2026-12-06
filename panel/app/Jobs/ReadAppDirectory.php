<?php

namespace App\Jobs;

use App\Models\Server;
use App\Servers\LiveAnswers;
use App\Servers\ScriptCall;
use App\Servers\ScriptResult;
use App\Servers\ScriptRunner;
use App\Servers\ServerConnectionException;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Reads an app directory that is already on an application server
 * (app-read, E-226) in the query worker; the web request waits for the
 * answer (App\Servers\LiveAnswers). The answer holds the variables of the
 * app, so it is encrypted and never stored, not even in a task log.
 */
class ReadAppDirectory implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 45;

    private const MAX_OUTPUT_BYTES = 1024 * 1024;

    public function __construct(
        public readonly string $answerId,
        public readonly string $serverId,
        public readonly string $name,
    ) {
        $this->onQueue(RunDatabaseQuery::QUEUE);
    }

    public function handle(ScriptRunner $runner): void
    {
        LiveAnswers::put($this->answerId, $this->read($runner));
    }

    /**
     * @return array<string, mixed>
     */
    private function read(ScriptRunner $runner): array
    {
        $server = Server::find($this->serverId);
        if ($server === null) {
            return ['error' => 'server_not_found'];
        }
        $call = ScriptCall::appRead($this->name);
        if (! $server->allows($call->script)) {
            return ['error' => 'not_an_application_server'];
        }

        $output = '';
        $tooLarge = false;
        try {
            $result = $runner->run($server, $call, function (string $chunk) use (&$output, &$tooLarge): void {
                if (strlen($output) + strlen($chunk) > self::MAX_OUTPUT_BYTES) {
                    $tooLarge = true;

                    return;
                }
                $output .= $chunk;
            });
        } catch (ServerConnectionException $e) {
            return ['error' => $e->errorCode];
        } catch (Throwable $e) {
            report($e);

            return ['error' => 'query_failed'];
        }
        if ($tooLarge) {
            return ['error' => 'result_too_large'];
        }

        $parsed = ScriptResult::fromOutput($call->script->value, $output, $result->exitCode, $result->timedOut);
        if (! $parsed->succeeded()) {
            return ['error' => $parsed->error() ?? 'invalid_result'];
        }
        $json = $parsed->json ?? [];
        if (($json['exists'] ?? null) !== true) {
            return ['exists' => false];
        }
        if (! is_string($json['compose'] ?? null) || ! is_string($json['env'] ?? null)) {
            return ['error' => 'invalid_result'];
        }

        return [
            'exists' => true,
            'compose' => $json['compose'],
            'env' => $json['env'],
            'data_bytes' => is_int($json['data_bytes'] ?? null) ? $json['data_bytes'] : 0,
            'containers' => is_int($json['containers'] ?? null) ? $json['containers'] : 0,
        ];
    }

    /**
     * Dispatches the job and waits for its answer.
     *
     * @return array<string, mixed>
     */
    public static function await(Server $server, string $name): array
    {
        $id = bin2hex(random_bytes(16));
        self::dispatch($id, (string) $server->getKey(), $name);

        return LiveAnswers::wait($id) ?? ['error' => 'query_worker_timeout'];
    }
}
