<?php

namespace App\Http\Controllers;

use App\Apps\AppDomains;
use App\Hetzner\HetznerCloud;
use App\Models\AppDomain;
use App\Models\DockerApp;
use App\Models\Site;
use App\Sites\Domain;
use App\Support\Audit;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * Domains of a Docker app (E-227): through the gateway with certificate and
 * HTTP/3 to one service and port of the app, DNS as for websites.
 */
class AppDomainController extends Controller
{
    public function __construct(private readonly AppDomains $domains) {}

    public function index(DockerApp $app): View
    {
        Gate::authorize('view', $app);

        // The list itself is App\Livewire\AppDomainList, which follows the progress.
        return view('apps.domains', [
            'dockerApp' => $app,
            'services' => array_column(is_array($app->services) ? $app->services : [], 'service'),
            'hetzner' => HetznerCloud::dnsConfigured(),
            'busy' => $app->busy(),
        ]);
    }

    public function store(Request $request, DockerApp $app): RedirectResponse
    {
        Gate::authorize('update', $app);
        if ($app->busy()) {
            return back()->with('error', __('apps.busy'));
        }

        $domain = null;
        $data = $request->validate([
            'domain' => ['required', 'string', 'max:253', function (string $attribute, mixed $value, Closure $fail) use (&$domain): void {
                $domain = Domain::normalize((string) $value);
                if ($domain === null) {
                    $fail(__('sites.validation.domain_invalid'));
                } elseif ($domain === self::panelDomain()) {
                    $fail(__('sites.validation.domain_panel'));
                } elseif (Site::nameTaken($domain)) {
                    $fail(__('sites.validation.domain_taken'));
                }
            }],
            'service' => ['required', 'string', 'regex:'.AppDomain::SERVICE_PATTERN],
            'port' => ['required', 'integer', 'min:1', 'max:65535'],
            'body' => ['required', 'integer', 'min:1', 'max:9999'],
            'timeout' => ['required', 'integer', 'min:1', 'max:86400'],
            'tls' => ['sometimes', 'boolean'],
            'dns' => ['sometimes', 'boolean'],
        ]);
        if (AppDomain::freePort() === null) {
            return back()->withInput()->with('error', __('apps.domains.no_port'));
        }

        $added = $this->domains->add($app, [
            'domain' => $domain,
            'service' => $data['service'],
            'port' => (int) $data['port'],
            'body' => (int) $data['body'],
            'timeout' => (int) $data['timeout'],
            'tls' => $request->boolean('tls'),
        ], $request->user());
        Audit::record('app.domain_added', $app, ['domain' => $added->domain, 'service' => $added->service, 'port' => $added->port], $request->user());

        // Missing records, pointing to the gateway (E-116); the certificate
        // waits for them (WaitForAppDomainCertificate).
        $dns = null;
        if ($request->boolean('dns') && HetznerCloud::dnsConfigured()) {
            $dns = $this->domains->setDns($added);
            Audit::record('app.dns_set', $app, ['domain' => $added->domain, 'done' => $dns['done'] ?? 0], $request->user());
        }

        return redirect()->route('apps.domains', $app)->with('status', __('apps.domains.toast.adding', ['domain' => $added->domain])
            .($dns !== null && $dns['error'] !== null ? ' '.__('apps.domains.dns_failed', ['error' => $dns['error']]) : ''));
    }

    /**
     * Backend and gateway again: requests the certificate once DNS points
     * to the gateway, or repairs a failed step.
     */
    public function connect(Request $request, DockerApp $app, AppDomain $domain): RedirectResponse
    {
        Gate::authorize('update', $app);
        abort_unless($domain->app_id === $app->getKey(), 404);
        if ($app->busy() || $domain->settling()) {
            return back()->with('error', __('apps.busy'));
        }
        // A failed step sets up backend and gateway again; otherwise only the certificate.
        if ($domain->status === AppDomain::STATUS_FAILED) {
            $domain->forceFill(['want_tls' => true])->save();
            $this->domains->connect($domain, $request->user());
        } else {
            $this->domains->requestCertificate($domain, $request->user());
        }
        Audit::record('app.domain_connected', $app, ['domain' => $domain->domain], $request->user());

        return back()->with('status', __('apps.domains.toast.connecting', ['domain' => $domain->domain]));
    }

    public function dns(Request $request, DockerApp $app, AppDomain $domain): RedirectResponse
    {
        Gate::authorize('update', $app);
        abort_unless($domain->app_id === $app->getKey(), 404);
        $result = $this->domains->setDns($domain, all: true);
        if ($result === null) {
            return back()->with('error', __('apps.domains.dns_no_zone'));
        }
        Audit::record('app.dns_set', $app, ['domain' => $domain->domain, 'done' => $result['done']], $request->user());

        return back()->with($result['error'] === null ? 'status' : 'error', $result['error'] === null
            ? __('apps.domains.dns_done', ['count' => $result['done']])
            : __('apps.domains.dns_failed', ['error' => $result['error']]));
    }

    public function destroy(Request $request, DockerApp $app, AppDomain $domain): RedirectResponse
    {
        Gate::authorize('update', $app);
        abort_unless($domain->app_id === $app->getKey(), 404);
        if ($app->busy()) {
            return back()->with('error', __('apps.busy'));
        }
        $this->domains->remove($domain, $request->user());
        Audit::record('app.domain_removed', $app, ['domain' => $domain->domain], $request->user());

        return back()->with('status', __('apps.domains.toast.removing', ['domain' => $domain->domain]));
    }

    private static function panelDomain(): ?string
    {
        $host = parse_url((string) config('app.url'), PHP_URL_HOST);

        return is_string($host) ? strtolower($host) : null;
    }
}
