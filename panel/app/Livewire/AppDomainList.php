<?php

namespace App\Livewire;

use App\Apps\AppDomains;
use App\Enums\ServerScript;
use App\Enums\TaskStatus;
use App\Hetzner\HetznerCloud;
use App\Models\AppDomain;
use App\Models\DockerApp;
use App\Models\ServerTask;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * The domains of a Docker app with their progress (E-227). While one is
 * being set up, waits for DNS or is removed, the list reads again every
 * three seconds: step by step up to the certificate.
 */
class AppDomainList extends Component
{
    #[Locked]
    public string $appId;

    public function mount(DockerApp $app): void
    {
        $this->appId = (string) $app->getKey();
    }

    public function render(AppDomains $domains): View
    {
        $app = DockerApp::findOrFail($this->appId);
        Gate::authorize('view', $app);
        $list = $app->domains()->get();
        $open = $app->tasks()->whereIn('status', [TaskStatus::Pending->value, TaskStatus::Running->value])
            ->orderBy('created_at')->orderBy('id')->get();
        $settling = $list->contains(fn (AppDomain $domain): bool => $domain->settling()) || $open->isNotEmpty();

        return view('livewire.app-domain-list', [
            'dockerApp' => $app,
            'domains' => $list,
            'steps' => $list->mapWithKeys(fn (AppDomain $domain) => [$domain->id => self::step($domain, $open)]),
            // While something moves, without asking the Hetzner zone every few seconds.
            'dns' => $list->mapWithKeys(fn (AppDomain $domain) => [$domain->id => $domain->status === AppDomain::STATUS_WAITING_DNS
                ? $domain->dns_state
                : $domains->dnsCheck($domain, withZone: ! $settling)]),
            'hetzner' => HetznerCloud::dnsConfigured(),
            'busy' => $open->isNotEmpty(),
            'settling' => $settling,
        ]);
    }

    /**
     * Where a domain is on its way: ports, backend, gateway, dns,
     * certificate; null when nothing happens.
     *
     * @param  Collection<int, ServerTask>  $open
     */
    private static function step(AppDomain $domain, Collection $open): ?string
    {
        if ($domain->status === AppDomain::STATUS_WAITING_DNS) {
            return 'dns';
        }
        if ($domain->status !== AppDomain::STATUS_PENDING) {
            return null;
        }
        $task = $open->first(fn (ServerTask $task): bool => in_array($domain->key(), (array) $task->arguments, true));

        return match (true) {
            $task?->script === ServerScript::AppBackend => 'backend',
            $task?->script === ServerScript::GatewaySite && in_array('--tls', (array) $task->arguments, true) => 'certificate',
            $task?->script === ServerScript::GatewaySite => 'gateway',
            default => 'ports',
        };
    }
}
