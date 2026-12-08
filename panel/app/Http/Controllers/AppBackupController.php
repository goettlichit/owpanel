<?php

namespace App\Http\Controllers;

use App\Enums\ServerScript;
use App\Models\DockerApp;
use App\Models\ServerTask;
use App\Servers\ScriptCall;
use App\Support\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * Backups of a Docker app (E-233): the list from the Storage Box
 * (App\Livewire\AppBackupList), "Back up now", restoring data/ and the
 * settings whether the scheduled backups include the app and whether it is
 * stopped for them. Administrators only, like everything of apps.
 */
class AppBackupController extends Controller
{
    public function index(DockerApp $app): View
    {
        Gate::authorize('update', $app);
        $server = $app->server;

        return view('apps.backups', [
            'dockerApp' => $app,
            'server' => $server,
            'active' => $server->backupActive(),
            'busy' => $app->busy(),
            'last' => $app->tasks()->where('script', ServerScript::AppBackup->value)->latest('created_at')->latest('id')->first(),
        ]);
    }

    public function store(Request $request, DockerApp $app): RedirectResponse
    {
        Gate::authorize('update', $app);
        if (! $app->server->backupActive()) {
            return back()->with('error', __('apps.backups.not_ready'));
        }
        if ($app->busy()) {
            return back()->with('error', __('apps.busy'));
        }

        ServerTask::start($app->server, ScriptCall::appBackup($app->name, true, ! $app->backup_stop), $request->user(), app: $app);
        Audit::record('app.backup', $app, ['name' => $app->name, 'live' => ! $app->backup_stop], $request->user());

        return redirect()->route('apps.backups', $app)->with('status', __('apps.backups.started'));
    }

    public function restore(Request $request, DockerApp $app): RedirectResponse
    {
        Gate::authorize('update', $app);
        $snapshot = $request->validate(['snapshot' => ['required', 'string', 'regex:/^[0-9a-f]{8,64}$/']])['snapshot'];
        if (! $app->server->backupActive()) {
            return back()->with('error', __('apps.backups.not_ready'));
        }
        if ($app->busy()) {
            return back()->with('error', __('apps.busy'));
        }

        ServerTask::start($app->server, ScriptCall::appRestore($app->name, $snapshot), $request->user(), app: $app);
        Audit::record('app.restore', $app, ['name' => $app->name, 'snapshot' => $snapshot], $request->user());

        return redirect()->route('apps.backups', $app)->with('status', __('apps.backups.restore_started'));
    }

    public function settings(Request $request, DockerApp $app): RedirectResponse
    {
        Gate::authorize('update', $app);
        $data = $request->validate([
            'backup_enabled' => ['boolean'],
            'backup_stop' => ['boolean'],
        ]);
        $app->forceFill([
            'backup_enabled' => (bool) ($data['backup_enabled'] ?? false),
            'backup_stop' => (bool) ($data['backup_stop'] ?? false),
        ])->save();
        Audit::record('app.backup_settings', $app, ['enabled' => $app->backup_enabled, 'stop' => $app->backup_stop], $request->user());

        return redirect()->route('apps.backups', $app)->with('status', __('apps.backups.saved'));
    }
}
