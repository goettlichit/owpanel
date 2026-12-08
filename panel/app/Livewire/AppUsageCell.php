<?php

namespace App\Livewire;

use App\Apps\AppUsage;
use App\Models\DockerApp;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * CPU and memory of a project (E-231): the sum, with $perService one line
 * per container, with $service only that container. Reads again every
 * few seconds while it is visible. The page itself never waits for a
 * reading: it starts with the first poll right after loading.
 */
class AppUsageCell extends Component
{
    #[Locked]
    public string $appId;

    #[Locked]
    public bool $perService = false;

    #[Locked]
    public ?string $service = null;

    /** CPU and memory one below the other (list of apps). */
    #[Locked]
    public bool $stacked = false;

    public function mount(DockerApp $app, bool $perService = false, ?string $service = null, bool $stacked = false): void
    {
        $this->appId = $app->getKey();
        $this->stacked = $stacked;
        $this->perService = $perService;
        $this->service = $service;
    }

    /**
     * Starts a new reading if the last one is old (AppUsage::refresh).
     */
    public function poll(): void
    {
        $server = $this->project()?->server;
        if ($server !== null) {
            AppUsage::refresh($server);
        }
    }

    /**
     * The app, or null once it is removed while the page is open: then the
     * cell stays empty and stops polling instead of failing.
     */
    private function project(): ?DockerApp
    {
        $app = DockerApp::with('server')->find($this->appId);

        // Checked on every update, not only when the page is first shown.
        if ($app !== null) {
            Gate::authorize('view', $app);
        }

        return $app;
    }

    public function render(): View
    {
        $app = $this->project();
        if ($app === null || $app->status === DockerApp::STATUS_REMOVING) {
            return view('livewire.app-usage-cell', ['usage' => null, 'one' => null, 'gone' => true]);
        }

        $usage = AppUsage::forApp($app);

        return view('livewire.app-usage-cell', [
            'usage' => $usage,
            'one' => $this->service !== null ? ($usage['services'][$this->service] ?? null) : null,
            'gone' => false,
        ]);
    }
}
