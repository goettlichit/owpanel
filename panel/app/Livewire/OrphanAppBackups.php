<?php

namespace App\Livewire;

use App\Enums\ServerScript;
use App\Enums\TaskStatus;
use App\Jobs\ReadAppBackups;
use App\Models\DockerApp;
use App\Models\Server;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Livewire\Attributes\Defer;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Backups in the repository of an application server whose project is gone
 * (E-234), each with "Delete". Read from the Storage Box after the page has
 * loaded.
 */
#[Defer]
class OrphanAppBackups extends Component
{
    #[Locked]
    public string $serverId;

    /**
     * @var array<string, mixed>|null
     */
    #[Locked]
    public ?array $answer = null;

    public function mount(Server $server): void
    {
        $this->serverId = (string) $server->getKey();
    }

    public function placeholder(): View
    {
        return view('livewire.backup-loading', ['text' => __('backups.list.loading')]);
    }

    public function render(): View
    {
        $server = Server::findOrFail($this->serverId);
        Gate::authorize('manageBackups', $server);

        $this->answer ??= ReadAppBackups::awaitFor($this->serverId, null);
        $known = DockerApp::where('server_id', $this->serverId)->pluck('name')->all();
        $deleting = $server->tasks()->where('script', ServerScript::AppBackupDelete->value)
            ->whereIn('status', [TaskStatus::Pending->value, TaskStatus::Running->value])->get()
            ->map(fn ($task) => $task->arguments[1] ?? null)->filter()->all();
        // Names being brought back right now (E-235); whether the directory
        // is there comes from the server itself.
        $recovering = $server->tasks()->where('script', ServerScript::AppRecover->value)
            ->whereIn('status', [TaskStatus::Pending->value, TaskStatus::Running->value])->get()
            ->map(fn ($task) => $task->arguments[1] ?? null)->filter()->all();
        $apps = array_values(array_filter(
            is_array($this->answer['apps'] ?? null) ? $this->answer['apps'] : [],
            fn ($app) => is_array($app) && is_string($app['name'] ?? null) && ! in_array($app['name'], $known, true),
        ));

        return view('livewire.orphan-app-backups', [
            'server' => $server,
            'error' => $this->answer['error'] ?? null,
            'apps' => $apps,
            'deleting' => $deleting,
            'recovering' => $recovering,
        ]);
    }
}
