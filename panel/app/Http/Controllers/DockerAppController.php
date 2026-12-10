<?php

namespace App\Http\Controllers;

use App\Apps\AppDomains;
use App\Jobs\ReadAppDirectory;
use App\Jobs\ReadLog;
use App\Models\DockerApp;
use App\Models\Server;
use App\Models\ServerTask;
use App\Servers\ScriptCall;
use App\Support\Audit;
use App\Support\Units;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Lang;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Docker apps on application servers (E-219, E-222), for administrators:
 * paste a Compose file and its variables, start, stop, look at the state
 * and the logs, remove. What an app may use is checked by app-deploy on the
 * server (docs/SICHERHEIT.md "Docker-Apps"); its reasons stand in the log
 * of the task.
 */
class DockerAppController extends Controller
{
    private const ACTIONS = ['start', 'stop', 'restart'];

    public function index(): View
    {
        Gate::authorize('viewAny', DockerApp::class);

        $apps = DockerApp::with(['server', 'domains'])->orderBy('name')->get();
        $domains = app(AppDomains::class);

        return view('apps.index', [
            'apps' => $apps,
            'dns' => $apps->mapWithKeys(fn (DockerApp $app) => [$app->id => $domains->dnsSummary($app)]),
            'servers' => $this->servers()->count(),
        ]);
    }

    /**
     * The Docker networks of all application servers (E-239), each read
     * after the page has loaded.
     */
    public function networks(): View
    {
        Gate::authorize('create', DockerApp::class);

        return view('apps.networks', ['servers' => $this->servers()->get()]);
    }

    public function create(): View
    {
        Gate::authorize('create', DockerApp::class);

        return view('apps.create', ['servers' => $this->servers()->get()]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', DockerApp::class);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:32', 'regex:'.DockerApp::NAME_PATTERN, Rule::unique('apps', 'name')],
            'server' => ['required', 'string', Rule::exists('servers', 'id')->where('mode', Server::MODE_APPLICATION)],
            ...$this->fileRules(),
            'no_start' => ['nullable', 'boolean'],
        ]);
        $start = ! ($data['no_start'] ?? false);

        $app = new DockerApp;
        $app->forceFill([
            'name' => $data['name'],
            'server_id' => $data['server'],
            'compose' => $this->normalize($data['compose']),
            'env' => $this->normalize($data['env'] ?? ''),
            'status' => DockerApp::STATUS_DEPLOYING,
        ])->save();

        Audit::record('app.created', $app, ['name' => $app->name, 'server' => $app->server_id, 'start' => $start], $request->user());
        ServerTask::start($app->server, ScriptCall::appDeploy($app->name, $start), $request->user(), app: $app);

        return redirect()->route('apps.show', $app)->with('status', __($start ? 'apps.toast.created' : 'apps.toast.created_stopped', ['name' => $app->name]));
    }

    /**
     * Takes over a directory that is already on the server, e.g. one kept
     * when an app was removed (E-226): reads its Compose file and variables
     * and puts them into the form of a new project. Nothing starts yet; the
     * administrator checks the file and creates the project as usual.
     */
    public function adopt(Request $request): RedirectResponse
    {
        Gate::authorize('create', DockerApp::class);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:32', 'regex:'.DockerApp::NAME_PATTERN, Rule::unique('apps', 'name')],
            'server' => ['required', 'string', Rule::exists('servers', 'id')->where('mode', Server::MODE_APPLICATION)],
        ]);
        $server = Server::findOrFail($data['server']);

        $answer = ReadAppDirectory::await($server, $data['name']);
        if (isset($answer['error'])) {
            $error = (string) $answer['error'];

            return back()->withInput($request->only('name', 'server'))->withErrors(['name' => __('apps.adopt.failed', [
                'error' => Lang::has('tasks.errors.'.$error) ? __('tasks.errors.'.$error) : $error,
            ])]);
        }
        if (($answer['exists'] ?? false) !== true) {
            return back()->withInput($request->only('name', 'server'))->withErrors(['name' => __('apps.adopt.missing', [
                'name' => $data['name'], 'server' => $server->display_name,
            ])]);
        }

        // Without the values.
        Audit::record('app.directory_read', $server, ['name' => $data['name']], $request->user());

        // The session is encrypted (SESSION_ENCRYPT) and keeps the input for
        // the next page only.
        return redirect()->route('apps.create')
            ->withInput([
                'name' => $data['name'],
                'server' => $data['server'],
                'compose' => (string) $answer['compose'],
                'env' => rtrim((string) $answer['env']),
            ])
            ->with('adopted', [
                'name' => $data['name'],
                'data' => Units::bytes((int) $answer['data_bytes']),
                'containers' => (int) $answer['containers'],
            ]);
    }

    public function show(DockerApp $app): View
    {
        Gate::authorize('view', $app);

        return view('apps.show', [
            'dockerApp' => $app->load('server'),
            'busy' => $app->busy(),
            'lastTask' => $app->tasks()->latest()->first(),
        ]);
    }

    /**
     * The Compose file: saved and set up again at once.
     */
    public function update(Request $request, DockerApp $app): RedirectResponse
    {
        Gate::authorize('update', $app);
        if ($app->busy()) {
            return back()->with('error', __('apps.busy'));
        }
        $data = $request->validate(['compose' => $this->fileRules()['compose']]);

        $app->forceFill(['compose' => $this->normalize($data['compose']), 'status' => DockerApp::STATUS_DEPLOYING])->save();
        Audit::record('app.compose_changed', $app, ['name' => $app->name], $request->user());
        ServerTask::start($app->server, ScriptCall::appDeploy($app->name), $request->user(), app: $app);

        return redirect()->route('apps.show', $app)->with('status', __('apps.toast.deploying'));
    }

    /**
     * The variables, shown only here and on request (E-222).
     */
    public function env(Request $request, DockerApp $app): View
    {
        Gate::authorize('viewSecrets', $app);
        Audit::record('app.env_viewed', $app, ['name' => $app->name], $request->user());

        return view('apps.env', ['dockerApp' => $app]);
    }

    public function updateEnv(Request $request, DockerApp $app): RedirectResponse
    {
        Gate::authorize('update', $app);
        if ($app->busy()) {
            return back()->with('error', __('apps.busy'));
        }
        $data = $request->validate(['env' => $this->fileRules()['env']]);

        $app->forceFill(['env' => $this->normalize($data['env'] ?? ''), 'status' => DockerApp::STATUS_DEPLOYING])->save();
        // Without the values.
        Audit::record('app.env_changed', $app, ['name' => $app->name], $request->user());
        ServerTask::start($app->server, ScriptCall::appDeploy($app->name), $request->user(), app: $app);

        return redirect()->route('apps.show', $app)->with('status', __('apps.toast.deploying'));
    }

    /**
     * Start, stop, restart, or read the state again.
     */
    public function action(Request $request, DockerApp $app): RedirectResponse
    {
        Gate::authorize('update', $app);
        // A single service only for start, stop and restart, and only one
        // the app has (E-229).
        $names = array_column((array) $app->services, 'service');
        $data = $request->validate([
            'action' => ['required', Rule::in([...self::ACTIONS, 'refresh', 'deploy', 'images', 'update'])],
            'service' => ['nullable', 'string', Rule::in($names), Rule::prohibitedIf(! in_array($request->input('action'), self::ACTIONS, true))],
        ]);
        $action = $data['action'];
        $service = $data['service'] ?? null;
        if ($app->busy()) {
            return back()->with('error', __('apps.busy'));
        }

        if ($action === 'update') {
            return $this->updateImages($request, $app);
        }

        $call = match ($action) {
            'refresh' => ScriptCall::appStatus($app->name),
            'images' => ScriptCall::appImages($app->name),
            'deploy' => ScriptCall::appDeploy($app->name),
            default => ScriptCall::appControl($app->name, $action, service: $service),
        };
        if ($action === 'deploy') {
            $app->forceFill(['status' => DockerApp::STATUS_DEPLOYING])->save();
        }
        if (! in_array($action, ['refresh', 'images'], true)) {
            Audit::record('app.'.$action, $app, ['name' => $app->name, ...($service !== null ? ['service' => $service] : [])], $request->user());
        }
        ServerTask::start($app->server, $call, $request->user(), app: $app);

        return redirect()->route('apps.show', $app)->with('status', $service !== null
            ? __('apps.service_toast.'.$action, ['service' => $service])
            : __('apps.toast.'.$action));
    }

    /**
     * Updates the images of the app by hand (E-237): a backup first, as its
     * own task, then app-update; a failed backup skips the update. Without
     * a backup target the update runs alone.
     */
    private function updateImages(Request $request, DockerApp $app): RedirectResponse
    {
        $backup = null;
        if ($app->server->backupActive()) {
            $backup = ServerTask::start($app->server, ScriptCall::appBackupBeforeUpdate($app->name, ! $app->backup_stop), $request->user(), app: $app);
        }
        Audit::record('app.update', $app, ['name' => $app->name, 'services' => $app->imageUpdates(), 'backup' => $backup !== null], $request->user());
        ServerTask::start($app->server, ScriptCall::appUpdate($app->name), $request->user(), after: $backup, app: $app);

        return redirect()->route('apps.show', $app)->with('status', __($backup !== null ? 'apps.toast.update' : 'apps.toast.update_without_backup'));
    }

    /**
     * The page "Delete project", like "Delete website": what goes away and
     * the name to type.
     */
    public function confirmDestroy(DockerApp $app): View|RedirectResponse
    {
        Gate::authorize('delete', $app);
        if ($app->busy()) {
            return redirect()->route('apps.show', $app)->with('error', __('apps.busy'));
        }

        return view('apps.delete', ['dockerApp' => $app->load('server'), 'busy' => false]);
    }

    /**
     * Removes the app with its containers; with "keep data" its directory
     * stays on the server.
     */
    public function destroy(Request $request, DockerApp $app): RedirectResponse
    {
        Gate::authorize('delete', $app);
        $data = $request->validate([
            'confirm' => ['required', 'string', Rule::in([$app->name])],
            'keep_data' => ['nullable', 'boolean'],
            'delete_backups' => ['nullable', 'boolean'],
        ], ['confirm.in' => __('apps.remove.mismatch')]);
        if ($app->busy()) {
            return back()->with('error', __('apps.busy'));
        }

        $keep = (bool) ($data['keep_data'] ?? false);
        $deleteBackups = (bool) ($data['delete_backups'] ?? false) && $app->server->backupActive();
        $app->forceFill(['status' => DockerApp::STATUS_REMOVING])->save();
        Audit::record('app.removed', $app, ['name' => $app->name, 'kept_data' => $keep, 'deleted_backups' => $deleteBackups], $request->user());
        // Gateway and backend of its domains go first (E-227).
        $after = app(AppDomains::class)->removeAll($app, $request->user());
        $removed = ServerTask::start($app->server, ScriptCall::appControl($app->name, 'remove', $keep), $request->user(), after: $after, app: $app);
        // The backups last, and only once the app is gone (E-234); a task of
        // the server, as the app is deleted by then.
        if ($deleteBackups) {
            ServerTask::start($app->server, ScriptCall::appBackupDelete($app->name), $request->user(), after: $removed);
        }

        // The app is deleted once the server is done, perhaps before the next
        // page loads; the list waits for the task instead.
        return redirect()->route('apps.index')->with('status', __('apps.toast.removing'));
    }

    public function logs(Request $request, DockerApp $app): View
    {
        Gate::authorize('view', $app);
        $services = array_column(is_array($app->services) ? $app->services : [], 'service');
        $service = $request->query('log');
        $service = is_string($service) && in_array($service, $services, true) ? $service : ReadLog::ALL_SERVICES;
        $lines = (int) $request->query('lines', 200);

        return view('apps.logs', [
            'dockerApp' => $app,
            'services' => $services,
            'service' => $service,
            'lines' => in_array($lines, [100, 200, 500, 1000], true) ? $lines : 200,
        ]);
    }

    /**
     * The application servers (E-219).
     *
     * @return Builder<Server>
     */
    private function servers(): Builder
    {
        return Server::where('mode', Server::MODE_APPLICATION)->orderBy('name');
    }

    /**
     * @return array<string, list<mixed>>
     */
    private function fileRules(): array
    {
        return [
            'compose' => ['required', 'string', 'max:'.DockerApp::MAX_COMPOSE_BYTES, 'not_regex:/\x00/'],
            'env' => ['nullable', 'string', 'max:'.DockerApp::MAX_ENV_BYTES, function (string $attribute, mixed $value, Closure $fail): void {
                foreach (preg_split('/\R/', (string) $value) ?: [] as $line) {
                    if (! preg_match(DockerApp::ENV_LINE_PATTERN, $line)) {
                        $fail(__('apps.env.invalid', ['line' => mb_strimwidth($line, 0, 40, '…')]));

                        return;
                    }
                }
            }],
        ];
    }

    /**
     * Line ends as on Linux; text areas send CR LF.
     */
    private function normalize(string $text): string
    {
        return rtrim(str_replace(["\r\n", "\r"], "\n", $text))."\n";
    }
}
