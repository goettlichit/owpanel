<?php

namespace App\Http\Controllers;

use App\Enums\ServerScript;
use App\Jobs\SendMailcowAnswer;
use App\Models\Server;
use App\Models\ServerTask;
use App\Servers\ScriptCall;
use App\Support\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Lang;

/**
 * The Mailcow update from the panel (E-216): starts update.sh on an
 * observed server as a task whose output the task page follows, and sends
 * answers to its questions.
 */
class ServerMailcowController extends Controller
{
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

        $task = ServerTask::start($server, ScriptCall::mailcowUpdate(), $request->user());
        Audit::record('server.mailcow_update', $server, ['from' => $server->app_updates['tag'] ?? $server->app_updates['commit'] ?? null], $request->user());

        return redirect()->route('tasks.show', $task);
    }

    public function answer(Request $request, ServerTask $task): RedirectResponse
    {
        $server = $task->server;
        Gate::authorize('upgrade', $server);
        abort_unless($task->script === ServerScript::MailcowUpdate && $server->observed(), 404);
        if ($task->isFinished()) {
            return back()->with('error', __('servers.updates.mailcow.answer_finished'));
        }

        $answer = $request->validate([
            'answer' => ['nullable', 'string', 'max:200', 'regex:'.ScriptCall::MAILCOW_ANSWER],
        ])['answer'] ?? '';

        $result = SendMailcowAnswer::await($server->getKey(), (string) $answer);
        if (isset($result['error'])) {
            $error = Lang::has('tasks.errors.'.$result['error']) ? __('tasks.errors.'.$result['error']) : $result['error'];

            return back()->with('error', __('servers.updates.mailcow.answer_failed', ['error' => $error]));
        }
        // What was typed is in the output of the task; the audit only says that.
        Audit::record('server.mailcow_answer', $server, ['task' => $task->getKey()], $request->user());

        return back()->with('status', __('servers.updates.mailcow.answer_sent'));
    }
}
