<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\Database;
use App\Models\Package;
use App\Models\Server;
use App\Models\ServerTask;
use App\Models\Site;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Lang;
use Illuminate\View\View;

class AuditLogController extends Controller
{
    /**
     * Pages of the objects an entry can refer to, by class name.
     */
    private const SUBJECT_ROUTES = [
        'Site' => [Site::class, 'sites.show'],
        'Server' => [Server::class, 'servers.show'],
        'Customer' => [Customer::class, 'customers.show'],
        'Package' => [Package::class, 'packages.edit'],
        'Database' => [Database::class, 'databases.show'],
        'ServerTask' => [ServerTask::class, 'tasks.show'],
    ];

    /**
     * The log with a search (E-252): a text found in the action (its name
     * or its label), the details, the object ID, the IP address or the
     * user's name or e-mail, plus an action and a day to narrow it down.
     */
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', AuditLog::class);
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'action' => ['nullable', 'string', 'max:100'],
            'day' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $q = trim((string) ($filters['q'] ?? ''));
        $action = (string) ($filters['action'] ?? '');
        $day = (string) ($filters['day'] ?? '');
        $labels = $this->actionLabels();

        $query = AuditLog::with(['user', 'apiToken'])->latest('created_at')->latest('id');
        if ($q !== '') {
            $like = '%'.addcslashes($q, '\\%_').'%';
            $needle = mb_strtolower($q);
            $matching = array_keys(array_filter($labels, fn (string $label) => str_contains(mb_strtolower($label), $needle)));
            $query->where(function (Builder $where) use ($like, $q, $matching): void {
                $where->where('action', 'like', $like)
                    ->orWhere('context', 'like', $like)
                    ->orWhere('ip_address', 'like', $like)
                    ->orWhere('subject_id', $q)
                    ->orWhereHas('user', fn (Builder $user) => $user->where('first_name', 'like', $like)
                        ->orWhere('last_name', 'like', $like)->orWhere('email', 'like', $like));
                if ($matching !== []) {
                    $where->orWhereIn('action', $matching);
                }
            });
        }
        if ($action !== '') {
            $query->where('action', $action);
        }
        if ($day !== '') {
            // The day as the user sees it, in the display time zone.
            $zone = (string) config('owpanel.timezone');
            $start = CarbonImmutable::parse($day, $zone)->startOfDay()->utc();
            $query->where('created_at', '>=', $start)->where('created_at', '<', $start->addDay());
        }

        $used = AuditLog::query()->distinct()->orderBy('action')->pluck('action')->all();
        $actions = collect($used)->mapWithKeys(fn (string $key) => [$key => $labels[$key] ?? $key])->sort()->all();

        return view('audit-log.index', [
            'entries' => $query->paginate(50)->withQueryString(),
            'actions' => $actions,
            'filters' => ['q' => $q, 'action' => $action, 'day' => $day],
            'filtered' => $q !== '' || $action !== '' || $day !== '',
        ]);
    }

    /**
     * Labels of all actions in the current language, by action name.
     *
     * @return array<string, string>
     */
    private function actionLabels(): array
    {
        $labels = Lang::get('audit.actions');

        return is_array($labels) ? array_filter(Arr::dot($labels), 'is_string') : [];
    }

    /**
     * One entry with everything that was recorded: object, details,
     * address and browser.
     */
    public function show(string $entry): View
    {
        Gate::authorize('viewAny', AuditLog::class);
        $entry = AuditLog::with(['user', 'apiToken'])->findOrFail($entry);

        return view('audit-log.show', [
            'entry' => $entry,
            'subjectUrl' => $this->subjectUrl($entry),
        ]);
    }

    /**
     * Link to the object, if it still exists and the user may see it.
     */
    private function subjectUrl(AuditLog $entry): ?string
    {
        [$class, $route] = self::SUBJECT_ROUTES[$entry->subject_type] ?? [null, null];
        if ($class === null || $entry->subject_id === null) {
            return null;
        }
        $subject = $class::find($entry->subject_id);

        return $subject !== null && Gate::allows('view', $subject) ? route($route, $subject) : null;
    }
}
