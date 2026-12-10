<?php

namespace App\Livewire;

use App\Enums\ServerScript;
use App\Enums\TaskStatus;
use App\Models\DockerApp;
use App\Models\Server;
use App\Models\ServerTask;
use App\Models\Site;
use App\Servers\ServerRemoval;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * One way to follow server tasks on every page (E-152): the page stays where
 * it is, the button that started a task shows a spinner with its text, and
 * this component asks every two seconds whether the tasks of the page are
 * done. When one is, it reloads the page, which then shows the new state,
 * with a short message for tasks the user started himself: green when done,
 * red when failed, for administrators with a link to the log.
 */
class TaskWatcher extends Component
{
    #[Locked]
    public string $type;

    #[Locked]
    public ?string $subject;

    #[Locked]
    public string $url;

    /** Name of the server of the page, for the message after its removal. */
    #[Locked]
    public ?string $serverName = null;

    /** @var list<string> Open tasks this page waits for. */
    #[Locked]
    public array $watching = [];

    /** Waited one poll after a task on the panel's own server. */
    #[Locked]
    public bool $waited = false;

    public function mount(string $type, ?string $subject = null): void
    {
        $this->type = $type;
        $this->subject = $subject;
        $this->url = request()->fullUrl();
        $this->authorizeScope();
        if ($type === 'server') {
            $this->serverName = Server::whereKey($subject)->value('name');
        }
        $this->watching = $this->open()->pluck('id')->all();
    }

    public function check(): void
    {
        // The last task of "Remove server" (E-213) or of deleting a website
        // takes the page's server or website with it: go to the list then.
        if ($this->type === 'server' && auth()->user()?->isAdmin() && ! Server::whereKey($this->subject)->exists()) {
            session()->flash('status', __('servers.remove.done', ['name' => (string) $this->serverName]));
            $this->redirectRoute('servers.index');

            return;
        }
        // Removing an app deletes it at the end (E-222).
        if ($this->type === 'app' && auth()->user()?->isAdmin() && ! DockerApp::whereKey($this->subject)->exists()) {
            $this->redirectRoute('apps.index');

            return;
        }
        if ($this->type === 'site' && auth()->check() && ! Site::whereKey($this->subject)->exists()) {
            $this->redirectRoute('sites.index');

            return;
        }
        $this->authorizeScope();
        $open = $this->open()->pluck('id')->all();
        $finished = array_values(array_diff($this->watching, $open));
        if ($finished === []) {
            $this->watching = array_values(array_unique([...$this->watching, ...$open]));

            return;
        }

        // A task on the panel's own server may have reloaded nginx just now
        // (gateway, certificates); a connection the browser still holds,
        // above all over HTTP/3, can end then. Such a reload waits for the
        // next poll, two seconds later.
        $fresh = ServerTask::whereIn('id', $finished)->where('finished_at', '>', now()->subSeconds(3))->pluck('server_id')->unique();
        if ($fresh->isNotEmpty() && Server::whereIn('id', $fresh)->get()->contains(fn (Server $server) => $server->hostsPanel()) && ! $this->waited) {
            $this->waited = true;

            return;
        }

        $user = auth()->user();
        // Kept in the session, not flashed: Livewire drops flashed values of
        // a request that does not redirect. The next page shows and removes
        // them (components/flash).
        $feedback = [];
        ServerTask::whereIn('id', $finished)->where('user_id', $user->getKey())->get()
            ->each(function (ServerTask $task) use ($user, &$feedback): void {
                $name = __('tasks.scripts.'.$task->script->value);
                if ($task->status === TaskStatus::Succeeded) {
                    // panel-update --version only starts the installer; the
                    // card of the update reports the end (E-185).
                    if ($task->script === ServerScript::PanelUpdate && in_array('--version', (array) $task->arguments, true)) {
                        return;
                    }
                    $feedback['status'] = __('tasks.feedback.done', ['task' => $name]);

                    return;
                }
                $feedback['error'] = __($user->isAdmin() ? 'tasks.feedback.failed' : 'tasks.feedback.failed_customer', ['task' => $name]);
                if (Gate::forUser($user)->allows('view', $task)) {
                    $feedback['error_link'] = route('tasks.show', $task);
                }
            });

        if ($feedback !== []) {
            session()->put('task_feedback', $feedback);
        }

        // After a task on the panel's own server the browser reloads the
        // page only once the panel answers on a fresh connection (E-250):
        // Safari shows an error page instead of opening a new connection
        // when nginx ended its HTTP/3 connection with the reload.
        $panel = Server::whereIn('id', ServerTask::whereIn('id', $finished)->pluck('server_id')->unique())
            ->get()->contains(fn (Server $server) => $server->hostsPanel());
        if ($panel) {
            $this->dispatch('ow-reload', url: $this->url);

            return;
        }

        $this->redirect($this->url);
    }

    public function render(): View
    {
        $open = $this->open()->get(['id', 'script', 'user_id']);

        return view('livewire.task-watcher', [
            'open' => $open,
            'scripts' => $open->map(fn (ServerTask $task) => $task->script->value)->unique()->values()->all(),
            'own' => $open->firstWhere('user_id', auth()->id()),
        ]);
    }

    /**
     * @return Builder<ServerTask>
     */
    private function open(): Builder
    {
        $query = ServerTask::query()->whereIn('status', [TaskStatus::Pending->value, TaskStatus::Running->value]);

        return match ($this->type) {
            'site' => $query->where('site_id', $this->subject),
            'app' => $query->where('app_id', $this->subject),
            // With the steps of its removal on the panel server (E-213), so
            // the page follows the removal to its end and then goes to the
            // list (E-243).
            'server' => $query->where(fn (Builder $scope) => $scope->where('server_id', $this->subject)
                ->orWhere('batch', ServerRemoval::BATCH_PREFIX.$this->subject)),
            default => $query->where('user_id', auth()->id()),
        };
    }

    private function authorizeScope(): void
    {
        match ($this->type) {
            'site' => Gate::authorize('view', Site::findOrFail($this->subject)),
            'server' => abort_unless(auth()->user()?->isAdmin() && Server::whereKey($this->subject)->exists(), 403),
            'app' => abort_unless(auth()->user()?->isAdmin() && DockerApp::whereKey($this->subject)->exists(), 403),
            'user' => abort_unless(auth()->check(), 403),
            default => abort(403),
        };
    }
}
