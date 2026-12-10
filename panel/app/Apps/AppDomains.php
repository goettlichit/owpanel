<?php

namespace App\Apps;

use App\Dns\SiteDns;
use App\Dns\SiteDnsWriter;
use App\Gateway\Ingress;
use App\Gateway\SiteAddresses;
use App\Hetzner\HetznerCloud;
use App\Hetzner\HetznerException;
use App\Jobs\WaitForAppDomainCertificate;
use App\Models\AppDomain;
use App\Models\DockerApp;
use App\Models\Server;
use App\Models\ServerTask;
use App\Models\User;
use App\Servers\ScriptCall;
use App\Support\Audit;

/**
 * Domains of Docker apps (E-227), as chains of tasks:
 *
 * add:    app-deploy (publishes 127.0.0.1:<host port>) → app-backend on the
 *         application server → gateway-site on the panel server over HTTP;
 *         then, if wanted, wait until DNS points to the gateway
 *         (WaitForAppDomainCertificate) → gateway-site --tls
 * remove: gateway-site --remove → app-backend --remove → app-deploy
 *         (without the port); the domain is deleted when that is done,
 *         with the DNS records the panel set for it (E-228)
 *
 * Each step runs only after the one before succeeded.
 */
class AppDomains
{
    /** How long a domain waits for its DNS records before it gives up. */
    public const DNS_WAIT_MINUTES = 30;

    /** Seconds between two looks at DNS while waiting. */
    public const DNS_WAIT_SECONDS = 15;

    public function __construct(private readonly SiteDns $dns) {}

    /**
     * @param  array{domain: string, service: string, port: int, body: int, timeout: int, tls: bool}  $data
     */
    public function add(DockerApp $app, array $data, User $user): AppDomain
    {
        $domain = new AppDomain;
        $domain->forceFill([
            'app_id' => $app->getKey(),
            'domain' => $data['domain'],
            'service' => $data['service'],
            'port' => $data['port'],
            'host_port' => AppDomain::freePort(),
            'body' => $data['body'],
            'timeout' => $data['timeout'],
            'want_tls' => $data['tls'],
            'status' => AppDomain::STATUS_PENDING,
        ])->save();

        $deploy = ServerTask::start($app->server, ScriptCall::appDeploy($app->name), $user, app: $app);
        $this->connect($domain, $user, $deploy);

        return $domain;
    }

    /**
     * Backend and gateway (over HTTP, a certificate stays), e.g. after a
     * failure; the certificate follows once DNS is there.
     */
    public function connect(AppDomain $domain, ?User $user, ?ServerTask $after = null): ServerTask
    {
        $app = $domain->app;
        $server = $app->server;
        $domain->forceFill(['status' => AppDomain::STATUS_PENDING, 'error' => null, 'dns_wait_since' => null])->save();

        $backend = $this->backend($domain, $user, $after);

        return $this->gateway($domain, $user, false, $backend);
    }

    /**
     * Only the backend on the application server again, e.g. after an update
     * of its template (E-249).
     */
    public function backend(AppDomain $domain, ?User $user, ?ServerTask $after = null): ServerTask
    {
        $app = $domain->app;
        $server = $app->server;

        return ServerTask::start($server, ScriptCall::appBackend(
            $domain->key(),
            $domain->domain,
            $domain->host_port,
            $server->backendAddress(),
            // The backend trusts the visitor's address only from the gateway (E-196).
            self::gatewayServer($app)->private_ipv4 ?? '127.0.0.1',
            $domain->body,
            $domain->timeout,
        ), $user, after: $after, app: $app);
    }

    /**
     * Only the gateway again, with or without asking for a certificate; one
     * that covers the domain stays either way.
     */
    public function gateway(AppDomain $domain, ?User $user, bool $tls, ?ServerTask $after = null): ServerTask
    {
        $app = $domain->app;
        $server = $app->server;

        return ServerTask::start(self::gatewayServer($app), ScriptCall::gatewaySite(
            $domain->domain,
            $domain->key(),
            $server->backendId(),
            $server->backendAddress(),
            (string) $server->backend_cert,
            $tls,
            body: $domain->body,
            timeout: $domain->timeout,
            // Its own address at the gateway, as websites (E-206).
            ipv6: SiteAddresses::appAddress($domain),
        ), $user, after: $after, app: $app);
    }

    /**
     * The gateway again as it is, e.g. when the own IPv6 changes.
     */
    public function gatewayOnly(AppDomain $domain, ?User $user): ServerTask
    {
        return $this->gateway($domain, $user, $domain->tls);
    }

    /**
     * Asks for the certificate as soon as DNS points to the gateway: at once
     * if it does, otherwise after waiting for it (WaitForAppDomainCertificate).
     */
    public function requestCertificate(AppDomain $domain, ?User $user): void
    {
        $domain->forceFill(['want_tls' => true, 'error' => null])->save();
        if ($this->recordDns($domain)) {
            $domain->forceFill(['status' => AppDomain::STATUS_PENDING, 'dns_wait_since' => null])->save();
            $this->gateway($domain, $user, true);

            return;
        }
        $domain->forceFill(['status' => AppDomain::STATUS_WAITING_DNS, 'dns_wait_since' => now()])->save();
        WaitForAppDomainCertificate::dispatch($domain->getKey(), $user?->getKey())->delay(now()->addSeconds(self::DNS_WAIT_SECONDS));
    }

    /**
     * Looks at DNS, keeps what it found on the domain for the page, and
     * says whether the name servers point to the gateway, which is what
     * Let's Encrypt asks (the public resolver may still lag behind).
     */
    public function recordDns(AppDomain $domain): bool
    {
        $check = $this->dnsCheck($domain, fresh: true);
        $domain->forceFill([
            'dns_state' => [
                'state' => $check['state'],
                'rows' => array_map(fn (array $row): array => ['type' => $row['type'], 'expected' => $row['expected'], 'state' => $row['state']], $check['rows']),
            ],
            'dns_checked_at' => now(),
        ])->save();

        return in_array($check['state'], ['ok', 'waiting'], true);
    }

    public function remove(AppDomain $domain, User $user): void
    {
        $app = $domain->app;
        $domain->forceFill(['status' => AppDomain::STATUS_REMOVING, 'error' => null, 'dns_wait_since' => null])->save();

        $gateway = ServerTask::start(self::gatewayServer($app), ScriptCall::gatewayRemove($domain->key()), $user, app: $app);
        $backend = ServerTask::start($app->server, ScriptCall::appBackendRemove($domain->key()), $user, after: $gateway, app: $app);
        ServerTask::start($app->server, ScriptCall::appDeploy($app->name), $user, after: $backend, app: $app);
    }

    /**
     * Removes gateway and backend of all domains of an app before the app
     * itself; returns the last task, after which the app may go.
     */
    public function removeAll(DockerApp $app, User $user): ?ServerTask
    {
        $last = null;
        foreach ($app->domains as $domain) {
            $domain->forceFill(['status' => AppDomain::STATUS_REMOVING, 'dns_wait_since' => null])->save();
            $gateway = ServerTask::start(self::gatewayServer($app), ScriptCall::gatewayRemove($domain->key()), $user, after: $last, app: $app);
            $last = ServerTask::start($app->server, ScriptCall::appBackendRemove($domain->key()), $user, after: $gateway, app: $app);
        }

        return $last;
    }

    /**
     * The A and AAAA records of the domain against the gateway's addresses,
     * AAAA to its own address once there is one, as for websites (E-116, E-206).
     *
     * @return array<string, mixed> as SiteDns::check()
     */
    public function dnsCheck(AppDomain $domain, bool $fresh = false, bool $withZone = true): array
    {
        return $this->dns->checkAddresses(Ingress::ipv4(), SiteAddresses::appAddress($domain) ?? Ingress::ipv6(), [$domain->domain], $domain->domain, $fresh, $withZone);
    }

    /**
     * Sets the records of the domain in a Hetzner DNS zone: only missing ones
     * unless $all, then also those that point elsewhere.
     *
     * @return array{done: int, error: string|null, pending: bool}|null null without a zone in the API
     */
    public function setDns(AppDomain $domain, bool $all = false): ?array
    {
        return $this->applyDns($domain, fn (array $change): bool => $all || ($change['current'] === [] && $change['ttl'] === null));
    }

    /**
     * Moves the AAAA record that points exactly to $from, e.g. after the own
     * IPv6 was switched on or off (E-206).
     *
     * @return array{done: int, error: string|null, pending: bool}|null
     */
    public function retargetDns(AppDomain $domain, string $from): ?array
    {
        return $this->applyDns($domain, fn (array $change): bool => $change['type'] === 'AAAA' && $change['current'] === [$from]);
    }

    /**
     * @param  callable(array<string, mixed>): bool  $which
     * @return array{done: int, error: string|null, pending: bool}|null
     */
    private function applyDns(AppDomain $domain, callable $which): ?array
    {
        $check = $this->dnsCheck($domain, fresh: true);
        if ($check['zone'] === null || $check['zone_error'] !== null) {
            return null;
        }
        $changes = array_values(array_filter(SiteDnsWriter::changes($check), $which));
        if ($changes === []) {
            return ['done' => 0, 'error' => null, 'pending' => false];
        }

        return SiteDnsWriter::setRecords($check, array_column($changes, 'key'), SiteDnsWriter::DEFAULT_TTL,
            function (array $change, array $zone) use ($domain): void {
                $domain->dnsRecords()->updateOrCreate(
                    ['name' => $change['name'], 'type' => $change['type']],
                    ['zone_id' => $zone['id'], 'zone_name' => $zone['name'], 'value' => $change['expected'], 'ttl' => SiteDnsWriter::DEFAULT_TTL],
                );
            });
    }

    /**
     * Removes the records the panel set for a domain that goes (E-228),
     * each only while it still holds exactly the value the panel set;
     * records changed or set by someone else stay. Errors are written to
     * the audit log and never stop the removal.
     */
    public function removeOwnedDns(AppDomain $domain, ?User $user): void
    {
        $records = $domain->dnsRecords()->get();
        if ($records->isEmpty()) {
            return;
        }
        $cloud = HetznerCloud::dnsConfigured() ? HetznerCloud::forDns() : null;
        $app = $domain->app;
        foreach ($records as $record) {
            $host = $record->name === '@' ? $record->zone_name : $record->name.'.'.$record->zone_name;
            $context = ['host' => $host, 'type' => $record->type, 'value' => $record->value];
            try {
                $current = $cloud?->rrset($record->zone_id, $record->name, $record->type)['values'] ?? null;
                if ($cloud === null || $current !== [$record->value]) {
                    Audit::record('app.dns_record_kept', $app, [...$context, 'current' => implode(', ', $current ?? [])], $user);

                    continue;
                }
                $cloud->deleteRrset($record->zone_id, $record->name, $record->type);
                Audit::record('app.dns_record_deleted', $app, $context, $user);
            } catch (HetznerException $e) {
                Audit::record('app.dns_record_kept', $app, [...$context, 'error' => $e->errorCode], $user);
            }
        }
    }

    /**
     * One DNS state over all domains of an app for the overview: the worst
     * of them (wrong, missing, unknown, waiting, ok); null without domains.
     * Uses the cached answers of the name servers and resolver.
     */
    public function dnsSummary(DockerApp $app): ?string
    {
        $states = [];
        foreach ($app->domains as $domain) {
            if ($domain->status === AppDomain::STATUS_REMOVING) {
                continue;
            }
            $states[] = $domain->status === AppDomain::STATUS_WAITING_DNS && is_array($domain->dns_state)
                ? ($domain->dns_state['state'] ?? 'unknown')
                : $this->dnsCheck($domain, withZone: false)['state'];
        }
        foreach (['wrong', 'missing', 'unknown', 'waiting', 'ok'] as $state) {
            if (in_array($state, $states, true)) {
                return $state;
            }
        }

        return null;
    }

    /**
     * The panel server, whose gateway takes all domains (E-195).
     */
    public static function gatewayServer(DockerApp $app): Server
    {
        return Server::panelHost() ?? $app->server;
    }
}
