<?php

namespace App\Livewire;

use App\Jobs\ReadAppBackups;
use App\Models\DockerApp;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Livewire\Attributes\Defer;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Backups of a Docker app (E-233), read from the Storage Box after the
 * page has loaded, each with "Restore", like those of Mailcow.
 */
#[Defer]
class AppBackupList extends Component
{
    /** Backups shown per page. */
    public const PER_PAGE = 10;

    #[Locked]
    public string $appId;

    /** Page of the list, 1 = the newest backups. */
    public int $current = 1;

    /**
     * The answer of the Storage Box, read once when the list loads.
     *
     * @var array<string, mixed>|null
     */
    #[Locked]
    public ?array $answer = null;

    public function mount(DockerApp $app): void
    {
        $this->appId = (string) $app->getKey();
    }

    public function placeholder(): View
    {
        return view('livewire.backup-loading', ['text' => __('backups.list.loading')]);
    }

    public function older(): void
    {
        $this->current++;
    }

    public function newer(): void
    {
        $this->current = max(1, $this->current - 1);
    }

    public function render(): View
    {
        $app = DockerApp::with('server')->findOrFail($this->appId);
        Gate::authorize('update', $app);

        $answer = null;
        if ($app->server?->backupActive()) {
            $this->answer ??= ReadAppBackups::awaitFor((string) $app->server_id, $app->name);
            $answer = $this->answer;
        }
        $snapshots = is_array($answer['snapshots'] ?? null) ? array_values($answer['snapshots']) : [];
        $pages = max(1, (int) ceil(count($snapshots) / self::PER_PAGE));
        $this->current = min(max(1, $this->current), $pages);

        return view('livewire.app-backup-list', [
            'dockerApp' => $app,
            'answer' => $answer,
            'page' => array_slice($snapshots, ($this->current - 1) * self::PER_PAGE, self::PER_PAGE),
            'pages' => $pages,
            'busy' => $app->busy(),
        ]);
    }
}
