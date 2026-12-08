<?php

namespace App\Livewire;

use App\Jobs\ReadAppNetworks;
use App\Models\DockerApp;
use App\Models\Server;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Livewire\Attributes\Defer;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * The Docker networks of one application server with their subnets and the
 * running containers in them (E-239), read after the page has loaded.
 */
#[Defer]
class AppNetworks extends Component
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
        return view('livewire.backup-loading', ['text' => __('apps.networks.loading'), 'card' => true]);
    }

    /**
     * Reads the networks again.
     */
    public function reload(): void
    {
        $this->answer = null;
    }

    public function render(): View
    {
        Gate::authorize('create', DockerApp::class);
        $server = Server::findOrFail($this->serverId);

        $this->answer ??= ReadAppNetworks::await($this->serverId);

        return view('livewire.app-networks', [
            'server' => $server,
            'error' => $this->answer['error'] ?? null,
            'networks' => is_array($this->answer['networks'] ?? null) ? $this->answer['networks'] : [],
            // Links to the projects the panel knows on this server.
            'apps' => DockerApp::where('server_id', $this->serverId)->pluck('id', 'name')->all(),
        ]);
    }
}
