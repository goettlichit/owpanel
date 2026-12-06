<?php

namespace App\Http\Controllers;

use App\Models\Server;
use App\Models\ServerJoinToken;
use App\Models\Site;
use App\Servers\ScriptsArchive;
use App\Support\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Server -> Add server (E-166, E-196): the administrator names the new
 * server, chooses whether it becomes a website server or is only watched
 * (E-215), and gets a one-time code and the command for it. The code is
 * shown once, right after it was made.
 */
class ServerJoinController extends Controller
{
    public function create(Request $request): View
    {
        Gate::authorize('create', Server::class);
        $panel = Server::panelHost();

        return view('servers.join', [
            'panel' => $panel,
            'domain' => parse_url((string) config('app.url'), PHP_URL_HOST),
            'ready' => $panel?->private_ipv4 !== null && ScriptsArchive::available(),
            'code' => $request->session()->get('join_code'),
            'name' => $request->session()->get('join_name'),
            'expires' => $request->session()->get('join_expires'),
            'rejoin' => (bool) $request->session()->get('join_rejoin'),
            'observed' => $request->session()->get('join_mode') === Server::MODE_OBSERVED,
            'application' => $request->session()->get('join_mode') === Server::MODE_APPLICATION,
        ]);
    }

    /**
     * "Reconnect server" after a total loss (E-210): a code for this server
     * that lets a newly installed machine take its place with a new host
     * key. Its websites are then rebuilt from their backups (E-106).
     */
    public function rejoin(Request $request, Server $server): RedirectResponse
    {
        Gate::authorize('create', Server::class);
        Gate::authorize('view', $server);
        abort_if($server->hostsPanel(), 404);
        // A move to or from the server would lose track of its steps.
        $moving = Site::query()->whereNotNull('move_target_id')
            ->where(fn ($query) => $query->where('move_target_id', $server->getKey())->orWhere('server_id', $server->getKey()))->exists();
        if ($moving) {
            return back()->with('error', __('servers.rejoin.moving'));
        }

        [$token, $code] = ServerJoinToken::issueReplacement($server, $request->user());
        Audit::record('server.rejoin_started', $server, ['name' => $server->name], $request->user());

        return redirect()->route('servers.join')
            ->with('join_code', $code)->with('join_name', $token->name)->with('join_expires', $token->expires_at->toIso8601String())
            ->with('join_rejoin', true)->with('join_mode', $token->mode);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', Server::class);
        $mode = $request->input('mode', Server::MODE_MANAGED);
        $validated = $request->validate([
            'mode' => ['nullable', Rule::in(Server::MODES)],
            // The name of an existing server of the same kind joins it again
            // (E-196); a server never changes its kind (E-215).
            'backup' => ['nullable', 'boolean'],
            'name' => ['required', 'string', 'max:63', 'regex:/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/',
                Rule::unique('servers', 'name')->where(fn ($query) => $query->where('hosts_panel', true)->orWhere('mode', '!=', is_string($mode) ? $mode : Server::MODE_MANAGED))],
        ], [
            'name.unique' => __('servers.join.name_taken'),
        ]);
        $mode = $validated['mode'] ?? Server::MODE_MANAGED;
        // The backup target of the panel server, if it has one (E-199);
        // a Mailcow server backs up Mailcow to it (E-218).
        $backup = $request->boolean('backup') && (bool) Server::panelHost()?->backupConfigured();
        [$token, $code] = ServerJoinToken::issue($validated['name'], $request->user(), $backup, $mode);
        Audit::record('server.join_started', null, ['name' => $token->name, 'backup' => $backup, 'mode' => $mode], $request->user());

        // Shown once; the next page load no longer has it.
        return redirect()->route('servers.join')
            ->with('join_code', $code)->with('join_name', $token->name)->with('join_expires', $token->expires_at->toIso8601String())
            ->with('join_mode', $mode);
    }
}
