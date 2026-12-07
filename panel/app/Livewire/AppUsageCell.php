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
 * few seconds while it is visible. The page itself never waits for a
 * reading: it starts with the first poll right after loading.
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

    /**
     * Starts a new reading if the last one is old (AppUsage::refresh).
     */
    public function poll(): void
    {
        $server = $this->project()->server;
        if ($server !== null) {
            AppUsage::refresh($server);
        }
    }

    private function project(): DockerApp
    {
        $app = DockerApp::with('server')->findOrFail($this->appId);

        // Checked on every update, not only when the page is first shown.
        Gate::authorize('view', $app);

        return $app;
    }

    public function render(): View
    {
        $app = $this->project();

        return view('livewire.app-usage-cell', [
            'usage' => AppUsage::forApp($app),
            'detailed' => $this->detailed,
        ]);
    }
}
