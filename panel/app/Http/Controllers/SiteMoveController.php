<?php

namespace App\Http\Controllers;

use App\Models\Server;
use App\Models\ServerTask;
use App\Models\Site;
use App\Servers\Placement;
use App\Sites\SiteMove;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Moves a website to another server and shows how far it got (E-203).
 * Administrators only; customers see nothing of it.
 */
class SiteMoveController extends Controller
{
    public function show(Site $site): View
    {
        Gate::authorize('move', $site);
        $options = Placement::options($this->targets($site));
        $needed = $site->usageBytes();

        return view('sites.move', [
            'site' => $site,
            'options' => $options,
            'needed' => $needed,
            'suggested' => Placement::suggested($options->reject(fn (array $option) => SiteMove::refusal($site, $option['server']) !== null), $needed),
            'refusals' => $options->map(fn (array $option) => SiteMove::refusal($site, $option['server'])),
            'refusal' => $options->isEmpty() ? 'no_target' : SiteMove::siteRefusal($site),
            'planned' => SiteMove::plannedSteps($site),
            'tasks' => $site->move_batch === null ? collect() : ServerTask::with('server')->where('batch', $site->move_batch)
                ->orderBy('created_at')->orderBy('id')->get(),
        ]);
    }

    public function store(Request $request, Site $site): RedirectResponse
    {
        Gate::authorize('move', $site);
        $targets = $this->targets($site);
        $validated = $request->validate([
            'server' => ['required', 'string', Rule::in($targets->modelKeys()), function (string $attribute, mixed $value, Closure $fail) use ($site, $targets) {
                $reason = SiteMove::refusal($site, $targets->find($value));
                if ($reason !== null) {
                    $fail(__('sites.move.refused.'.$reason));
                }
            }],
            'confirm' => ['accepted'],
        ]);

        SiteMove::start($site, $targets->find($validated['server']), $request->user());

        return redirect()->route('sites.move', $site)->with('success', __('sites.move.started'));
    }

    /**
     * Removes the old state after a move that kept it.
     */
    public function remove(Request $request, Site $site): RedirectResponse
    {
        Gate::authorize('move', $site);
        $request->validate(['confirm' => ['accepted']]);
        if ($site->move_state !== SiteMove::KEPT || $site->hasOpenTasks()) {
            return back()->with('error', __('sites.move.not_kept'));
        }
        SiteMove::removeOld($site, $request->user());

        return redirect()->route('sites.move', $site);
    }

    /**
     * Goes back to the old server after a move that kept the old state.
     */
    public function return(Request $request, Site $site): RedirectResponse
    {
        Gate::authorize('move', $site);
        $request->validate(['confirm' => ['accepted']]);
        if ($site->move_state !== SiteMove::KEPT || $site->hasOpenTasks()) {
            return back()->with('error', __('sites.move.not_kept'));
        }
        SiteMove::returnToSource($site, $request->user());

        return redirect()->route('sites.move', $site);
    }

    /**
     * @return Collection<int, Server>
     */
    private function targets(Site $site)
    {
        return Server::managed()->orderBy('name')->get()->reject(fn (Server $server) => $server->getKey() === $site->server_id)->values();
    }
}
