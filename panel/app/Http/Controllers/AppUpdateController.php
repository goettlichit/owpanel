<?php

namespace App\Http\Controllers;

use App\Models\DockerApp;
use App\Models\Setting;
use App\Support\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Apps → Updates (E-255): how often the images of all application servers
 * are checked, when automatic updates run, and per project whether its
 * images are updated by hand or by themselves, and how often (E-259).
 */
class AppUpdateController extends Controller
{
    public function index(): View
    {
        Gate::authorize('create', DockerApp::class);

        return view('apps.updates', [
            'apps' => DockerApp::with('server')->orderBy('name')->get(),
            'interval' => DockerApp::imageIntervalHours(),
            'hour' => DockerApp::updateHour(),
        ]);
    }

    public function settings(Request $request): RedirectResponse
    {
        Gate::authorize('create', DockerApp::class);
        $data = $request->validate([
            'interval' => ['required', 'integer', Rule::in(DockerApp::IMAGE_INTERVALS)],
            'hour' => ['required', 'integer', 'between:0,23'],
        ]);
        Setting::put(Setting::APP_IMAGE_INTERVAL, (string) $data['interval']);
        Setting::put(Setting::APP_UPDATE_HOUR, (string) $data['hour']);
        Audit::record('app.update_settings', null, ['interval' => (int) $data['interval'], 'hour' => (int) $data['hour']], $request->user());

        return redirect()->route('apps.updates')->with('status', __('apps.updates.saved'));
    }

    public function modes(Request $request): RedirectResponse
    {
        Gate::authorize('create', DockerApp::class);
        $data = $request->validate([
            'modes' => ['required', 'array'],
            'modes.*' => ['required', 'string', Rule::in(DockerApp::UPDATE_MODES)],
            'rhythms' => ['array'],
            'rhythms.*' => ['required', 'string', Rule::in(DockerApp::UPDATE_RHYTHMS)],
        ]);
        DockerApp::whereIn('id', array_keys($data['modes']))->get()->each(function (DockerApp $app) use ($data, $request): void {
            $mode = $data['modes'][$app->getKey()];
            $rhythm = $data['rhythms'][$app->getKey()] ?? $app->update_rhythm;
            if ($rhythm !== $app->update_rhythm) {
                Audit::record('app.update_rhythm', $app, ['name' => $app->name, 'from' => $app->update_rhythm, 'to' => $rhythm], $request->user());
                $app->forceFill(['update_rhythm' => $rhythm])->save();
            }
            if ($mode === $app->update_mode) {
                return;
            }
            Audit::record('app.update_mode', $app, ['name' => $app->name, 'from' => $app->update_mode, 'to' => $mode], $request->user());
            // A new mode may try images an earlier mode tried.
            $app->forceFill(['update_mode' => $mode, 'auto_update_tried' => null])->save();
        });

        return redirect()->route('apps.updates')->with('status', __('apps.updates.modes_saved'));
    }
}
