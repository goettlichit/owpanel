<?php

namespace App\Apps;

use App\Dns\SiteDns;
use App\Dns\SiteDnsWriter;
use App\Gateway\Ingress;
use App\Models\AppDomain;
use App\Models\DockerApp;
use App\Models\Server;
use App\Models\ServerTask;
use App\Models\User;
use App\Servers\ScriptCall;

/**
 * Domains of Docker apps (E-227), as one chain of tasks:
 *
 * add:    app-deploy (publishes 127.0.0.1:<host port>) → app-backend on the
 *         application server → gateway-site on the panel server
 *         (certificate, HTTP/3)
 * remove: gateway-site --remove → app-backend --remove → app-deploy
 *         (without the port); the domain is deleted when that is done
 *
 * Each step runs only after the one before succeeded.
 */
final class AppDomains
{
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
     * Backend and gateway again, e.g. to request a certificate once DNS
     * points to the gateway, or after a failure.
     */
    public function connect(AppDomain $domain, User $user, ?ServerTask $after = null): ServerTask
    {
        $app = $domain->app;
        $server = $app->server;
        $gateway = self::gatewayServer($app);
        $domain->forceFill(['status' => AppDomain::STATUS_PENDING, 'error' => null])->save();

        $backend = ServerTask::start($server, ScriptCall::appBackend(
            $domain->key(),
            $domain->domain,
            $domain->host_port,
            $server->backendAddress(),
            // The backend trusts the visitor's address only from the gateway (E-196).
            $gateway->private_ipv4 ?? '127.0.0.1',
            $domain->body,
            $domain->timeout,
        ), $user, after: $after, app: $app);

        return ServerTask::start($gateway, ScriptCall::gatewaySite(
            $domain->domain,
            $domain->key(),
            $server->backendId(),
            $server->backendAddress(),
            (string) $server->backend_cert,
            $domain->want_tls,
            body: $domain->body,
            timeout: $domain->timeout,
        ), $user, after: $backend, app: $app);
    }

    public function remove(AppDomain $domain, User $user): void
    {
        $app = $domain->app;
        $domain->forceFill(['status' => AppDomain::STATUS_REMOVING, 'error' => null])->save();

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
            $domain->forceFill(['status' => AppDomain::STATUS_REMOVING])->save();
            $gateway = ServerTask::start(self::gatewayServer($app), ScriptCall::gatewayRemove($domain->key()), $user, after: $last, app: $app);
            $last = ServerTask::start($app->server, ScriptCall::appBackendRemove($domain->key()), $user, after: $gateway, app: $app);
        }

        return $last;
    }

    /**
     * The A and AAAA records of the domain against the gateway's addresses,
     * as for websites (E-116).
     *
     * @return array<string, mixed> as SiteDns::check()
     */
    public function dnsCheck(string $domain, bool $fresh = false): array
    {
        return $this->dns->checkAddresses(Ingress::ipv4(), Ingress::ipv6(), [$domain], $domain, $fresh);
    }

    /**
     * Sets the records of the domain in a Hetzner DNS zone: only missing ones
     * unless $all, then also those that point elsewhere.
     *
     * @return array{done: int, error: string|null, pending: bool}|null null without a zone in the API
     */
    public function setDns(string $domain, bool $all = false): ?array
    {
        $check = $this->dnsCheck($domain, fresh: true);
        if ($check['zone'] === null || $check['zone_error'] !== null) {
            return null;
        }
        $changes = SiteDnsWriter::changes($check);
        if (! $all) {
            $changes = array_filter($changes, fn (array $change): bool => $change['current'] === [] && $change['ttl'] === null);
        }
        if ($changes === []) {
            return ['done' => 0, 'error' => null, 'pending' => false];
        }

        return SiteDnsWriter::setRecords($check, array_column($changes, 'key'), SiteDnsWriter::DEFAULT_TTL, fn () => null);
    }

    /**
     * The panel server, whose gateway takes all domains (E-195).
     */
    public static function gatewayServer(DockerApp $app): Server
    {
        return Server::panelHost() ?? $app->server;
    }
}
