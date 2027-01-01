<?php

namespace App\Http\Controllers;

use App\Enums\ServerScript;
use App\Enums\TaskStatus;
use App\Jobs\SendMailcowAnswer;
use App\Models\Server;
use App\Models\ServerTask;
use App\Servers\ScriptCall;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Lang;
use Illuminate\View\View;

/**
 * Server -> Mailcow (E-217): the state of Mailcow, the update from the panel
 * (E-216), which starts update.sh as a task whose output the task page
 * follows, and the answers to its questions.
 */
class ServerMailcowController extends Controller
{
    public function show(Server $server): View
    {
        Gate::authorize('view', $server);
        abort_unless($server->observed(), 404);

        return view('servers.mailcow', ['server' => $server]);
    }

    /**
     * Compares the installed Mailcow with GitHub again within the next
     * minute (E-267); the page follows by itself.
     */
    public function check(Server $server): RedirectResponse
    {
        Gate::authorize('checkUpdates', $server);
        abort_unless($server->observed(), 404);

        Server::whereKey($server->getKey())->update(['app_updates_checked_at' => null]);

        return redirect()->route('servers.mailcow', $server);
    }

    public function update(Request $request, Server $server): RedirectResponse
    {
        Gate::authorize('upgrade', $server);
        abort_unless($server->hasMailcow(), 404);

        // One update at a time; a running one is followed.
        $running = ServerTask::where('server_id', $server->getKey())->where('script', ServerScript::MailcowUpdate)->get()
            ->first(fn (ServerTask $task) => ! $task->isFinished());
        if ($running !== null) {
            return redirect()->route('tasks.show', $running);
        }

        // Not while a Mailcow backup or restore waits or runs (E-218).
        $busy = ServerTask::where('server_id', $server->getKey())
            ->whereIn('script', [ServerScript::MailcowBackup->value, ServerScript::MailcowRestore->value])
            ->whereIn('status', [TaskStatus::Pending->value, TaskStatus::Running->value])->exists();
        if ($busy) {
            return back()->with('error', __('server_backups.mailcow.busy'));
        }

        $task = ServerTask::start($server, ScriptCall::mailcowUpdate(), $request->user());
        Audit::record('server.mailcow_update', $server, ['from' => $server->app_updates['tag'] ?? $server->app_updates['commit'] ?? null], $request->user());

        return redirect()->route('tasks.show', $task);
    }

    /**
     * New output for the terminal on the page of the task (E-276), from the
     * byte the browser has. Only that piece travels, not the whole log.
     */
    public function terminal(Request $request, ServerTask $task): JsonResponse
    {
        Gate::authorize('view', $task);
        abort_unless($task->script->hasTerminal(), 404);

        $from = $request->validate(['from' => ['required', 'integer', 'min:0']])['from'];
        $output = (string) $task->output;

        return response()->json([
            'data' => mb_scrub(substr($output, (int) $from), 'UTF-8'),
            'next' => strlen($output),
            'finished' => $task->isFinished(),
        ])->header('Cache-Control', 'no-store');
    }

    /**
     * One line, or Ctrl+C, for the terminal of the running update or restore.
     */
    public function answer(Request $request, ServerTask $task): JsonResponse
    {
        $server = $task->server;
        Gate::authorize('upgrade', $server);
        abort_unless($task->script->hasTerminal() && $server->observed(), 404);
        if ($task->isFinished()) {
            return response()->json(['message' => __('tasks.terminal.finished')], 409);
        }

        $validated = $request->validate([
            'answer' => ['nullable', 'string', 'max:200', 'regex:'.ScriptCall::MAILCOW_ANSWER],
            'interrupt' => ['boolean'],
        ]);
        $interrupt = (bool) ($validated['interrupt'] ?? false);

        $result = SendMailcowAnswer::await($server->getKey(), $interrupt ? null : (string) ($validated['answer'] ?? ''));
        if (isset($result['error'])) {
            $error = Lang::has('tasks.errors.'.$result['error']) ? __('tasks.errors.'.$result['error']) : $result['error'];

            return response()->json(['message' => __('tasks.terminal.failed', ['error' => $error])], 502);
        }
        // What was typed is in the output of the task; the audit only says that.
        Audit::record($interrupt ? 'server.mailcow_interrupt' : 'server.mailcow_answer', $server, ['task' => $task->getKey()], $request->user());

        return response()->json(['sent' => true]);
    }
}
