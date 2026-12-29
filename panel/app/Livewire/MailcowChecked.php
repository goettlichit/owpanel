<?php

namespace App\Livewire;

use App\Models\Server;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * "Last checked" under Server -> Mailcow, like UpdatesChecked: after "Check
 * now" and after an update the time is empty until the next minutely check
 * has compared the installed state with GitHub (E-267). Meanwhile it reads
 * "Checking …" and reloads the page once the answer is in.
 */
class MailcowChecked extends Component
{
    #[Locked]
    public string $serverId;

    /** Whether the last render was still waiting for the check. */
    public bool $waited = false;

    public function mount(Server $server): void
    {
        $this->serverId = $server->getKey();
    }

    public function render(): View
    {
        $server = Server::findOrFail($this->serverId);
        Gate::authorize('view', $server);

        $waiting = $server->app_updates_checked_at === null;
        if (! $waiting && $this->waited) {
            $this->js('window.location.reload()');
        }
        $this->waited = $waiting;

        return view('livewire.mailcow-checked', ['server' => $server, 'waiting' => $waiting]);
    }
}
