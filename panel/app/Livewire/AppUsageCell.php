<?php

namespace App\Livewire;

use App\Apps\AppUsage;
use App\Models\DockerApp;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * CPU and memory of a project (E-231), in the list of apps and on the
 * project's page; with $detailed also per container. Reads again every
 * few seconds while it is visible.
 */
class AppUsageCell extends Component
{
    #[Locked]
    public string $appId;

    #[Locked]
    public bool $detailed = false;

    public function mount(DockerApp $app, bool $detailed = false): void
    {
        $this->appId = $app->getKey();
        $this->detailed = $detailed;
    }

    public function render(): View
    {
        $app = DockerApp::with('server')->findOrFail($this->appId);

        // Checked on every update, not only when the page is first shown.
        Gate::authorize('view', $app);

        if ($app->server !== null) {
            AppUsage::refresh($app->server);
        }

        return view('livewire.app-usage-cell', [
            'usage' => AppUsage::forApp($app),
            'detailed' => $this->detailed,
        ]);
    }
}
