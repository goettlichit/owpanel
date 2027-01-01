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
 * Sends one answer to the running update.sh of Mailcow (E-216). Runs in the
 * query worker and outside the task lane of the server, which the update
 * itself holds; mailcow-update --answer only types the line into its
 * terminal. The panel stores nothing but the audit entry.
 */
class SendMailcowAnswer implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 30;

    public function __construct(
        public readonly string $answerId,
        public readonly string $serverId,
        public readonly ?string $answer,
    ) {
        $this->onQueue(RunDatabaseQuery::QUEUE);
    }

    public function handle(ScriptRunner $runner): void
    {
        LiveAnswers::put($this->answerId, $this->send($runner));
    }

    /**
     * @return array{sent?: bool, error?: string}
     */
    private function send(ScriptRunner $runner): array
    {
        $server = Server::find($this->serverId);
        if ($server === null) {
            return ['error' => 'server_not_found'];
        }

        $call = $this->answer === null ? ScriptCall::mailcowInterrupt() : ScriptCall::mailcowAnswer($this->answer);
        $output = '';
        try {
            $result = $runner->run($server, $call, function (string $chunk) use (&$output): void {
                if (strlen($output) < 65536) {
                    $output .= $chunk;
                }
            });
        } catch (ServerConnectionException $e) {
            return ['error' => $e->errorCode];
        } catch (Throwable $e) {
            report($e);

            return ['error' => 'query_failed'];
        }

        $parsed = ScriptResult::fromOutput($call->script->value, $output, $result->exitCode, $result->timedOut);

        return $parsed->succeeded() ? ['sent' => true] : ['error' => $parsed->error() ?? 'invalid_result'];
    }

    /**
     * Dispatches the job and waits for its answer.
     *
     * @param  string|null  $answer  null for Ctrl+C
     * @return array{sent?: bool, error?: string}
     */
    public static function await(string $serverId, ?string $answer): array
    {
        $id = bin2hex(random_bytes(16));
        self::dispatch($id, $serverId, $answer);

        return LiveAnswers::wait($id) ?? ['error' => 'query_worker_timeout'];
    }
}
