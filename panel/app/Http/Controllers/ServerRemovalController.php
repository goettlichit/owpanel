<?php

namespace App\Http\Controllers;

use App\Models\Server;
use App\Servers\ServerRemoval;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * "Remove server" (E-213) on the page of a website server or an observed
 * server (E-215).
 */
class ServerRemovalController extends Controller
{
    public function store(Request $request, Server $server): RedirectResponse
    {
        Gate::authorize('create', Server::class);
        Gate::authorize('view', $server);
        abort_if($server->hostsPanel(), 404);

        $refusal = ServerRemoval::refusal($server);
        if ($refusal !== null) {
            return back()->with('error', __('servers.remove.refused.'.$refusal));
        }
        if ($request->input('confirm') !== $server->name) {
            throw ValidationException::withMessages(['confirm' => __('servers.remove.confirm_wrong', ['name' => $server->name])]);
        }
        // A server that answers is always detached; the switch only counts
        // when it does not.
        // A server an earlier try detached does not answer any more; that
        // is expected, not a reason to ask (E-242).
        $offline = $server->onlineState() !== 'online';
        if ($offline && ! $request->boolean('offline') && ServerRemoval::detachedTask($server) === null) {
            throw ValidationException::withMessages(['offline' => __('servers.remove.offline_required')]);
        }

        ServerRemoval::start($server, $request->user(), $request->boolean('backups'), $offline);

        // Without a step on a server it is gone at once.
        if (! Server::whereKey($server->getKey())->exists()) {
            return redirect()->route('servers.index')->with('status', __('servers.remove.done', ['name' => $server->name]));
        }

        return redirect()->route('servers.show', $server)->with('status', __('servers.remove.started'));
    }
}
