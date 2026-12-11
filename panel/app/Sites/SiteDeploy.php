<?php

namespace App\Sites;

use App\Enums\ServerScript;
use App\Gateway\SiteAddresses;
use App\Models\Server;
use App\Models\ServerTask;
use App\Models\Site;
use App\Models\User;
use App\Servers\ScriptCall;

/**
 * The tasks that set up, change, suspend and remove a website (E-195).
 * Every website has two parts: the backend on its own server (site-create)
 * and the gateway on the panel server (gateway-site), which takes the
 * visitors. On a single server both run there, the same way.
 */
final class SiteDeploy
{
    /**
     * Backend first, then the gateway once the backend is there. Returns
     * the gateway task, which ends the chain and decides the website's state.
     *
     * @param  array{memory: int, upload: int, time: int, processes: int, errors: bool}|null  $settings
     */
    public static function configure(
        Site $site,
        ?User $user,
        bool $tls,
        ?bool $www = null,
        ?string $domain = null,
        ?string $previousDomain = null,
        bool $existingOnly = false,
        ?string $php = null,
        ?array $settings = null,
        ?ServerTask $after = null,
        ?string $batch = null,
        ?string $type = null,
    ): ServerTask {
        $domain ??= $site->domain;
        $backend = ServerTask::start(
            $site->server,
            self::backendCall($site, $domain, (bool) $site->tls, $existingOnly, $php, $settings, $previousDomain, type: $type),
            $user, $site, after: $after, batch: $batch,
        );

        return self::gateway($site, $user, $tls, $www ?? (bool) $site->www, $domain, $previousDomain, $site->suspended_at !== null, $settings, $backend, $batch);
    }

    /**
     * Suspends a website (E-127): the gateway shows the suspension page
     * first, then the server rests PHP, cron and SFTP. Unsuspending goes
     * the other way and writes the backend again, which a website suspended
     * before the gateway existed does not have yet.
     */
    public static function suspend(Site $site, ?User $user, bool $suspend = true, ?ServerTask $after = null): ServerTask
    {
        if ($suspend) {
            $gateway = self::gateway($site, $user, false, (bool) $site->www, $site->domain, null, true, null, $after, null);

            return ServerTask::start($site->server, ScriptCall::siteSuspend($site->system_user), $user, $site, after: $gateway);
        }

        $unsuspend = ServerTask::start($site->server, ScriptCall::siteSuspend($site->system_user, false), $user, $site, after: $after);
        $backend = ServerTask::start($site->server, self::backendCall($site, $site->domain, (bool) $site->tls, true, null, null), $user, $site, after: $unsuspend);

        return self::gateway($site, $user, false, (bool) $site->www, $site->domain, null, false, null, $backend, null);
    }

    /**
     * Removes a website: the gateway lets go first, then site-delete
     * removes everything on the website's server and with it the site.
     */
    public static function remove(Site $site, ?User $user): ServerTask
    {
        $gateway = ServerTask::start(self::gatewayServer($site), ScriptCall::gatewayRemove($site->system_user), $user, $site);

        // With its backups (E-204).
        return ServerTask::start($site->server, ScriptCall::siteDelete($site->system_user, backups: true), $user, $site, after: $gateway);
    }

    /**
     * Only the gateway of a website, e.g. after the installer for a
     * suspended website, whose backend rests.
     */
    public static function gatewayOnly(Site $site, ?User $user, ?string $batch = null): ServerTask
    {
        return self::gateway($site, $user, false, (bool) $site->www, $site->domain, null, $site->suspended_at !== null, null, null, $batch);
    }

    /**
     * Writes the backend again once the gateway is done, if it changed the
     * scheme, so session cookies follow HTTPS (E-176), or after a domain
     * change, so the backend lets go of the previous domain (E-112). Null
     * if nothing changed.
     */
    public static function followGateway(Site $site, ServerTask $gateway): ?ServerTask
    {
        $backend = $gateway->after;
        if ($backend === null || $backend->script !== ServerScript::SiteCreate || ! is_array($backend->arguments)) {
            return null;
        }
        $tls = ($gateway->result['tls'] ?? false) === true;
        if ($tls === in_array('--https', $backend->arguments, true) && ! in_array('--alias', $backend->arguments, true)) {
            return null;
        }

        return ServerTask::start($site->server, self::backendCall($site, $site->domain, $tls, true, null, null), null, $site);
    }

    /**
     * Whether gateway and backend of the website are on the same server,
     * as on a single server (E-195).
     */
    public static function local(Site $site, ?Server $server = null): bool
    {
        $gateway = Server::panelHost();

        return $gateway === null || $gateway->is($server ?? $site->server);
    }

    /**
     * The backend of a website on another server than its own, as a move
     * writes it (milestone 5.1b): the website's state, with the addresses
     * of that server.
     */
    public static function backendOn(Site $site, Server $server, ?User $user, ?ServerTask $after, string $batch): ServerTask
    {
        return ServerTask::start(
            $server,
            self::backendCall($site, $site->domain, (bool) $site->tls, false, $server->phpFor($site), PhpSettings::effective($site), null, $server),
            $user, $site, after: $after, batch: $batch,
        );
    }

    /**
     * Points the gateway of a website to the backend on $server, with the
     * pause page while the website moves (milestone 5.1b).
     */
    public static function gatewayTo(Site $site, Server $server, bool $paused, ?User $user, ?ServerTask $after, string $batch): ServerTask
    {
        return self::gateway($site, $user, false, (bool) $site->www, $site->domain, null, $paused, null, $after, $batch, $server);
    }

    /**
     * The server whose gateway takes the visitors: the panel server.
     */
    public static function gatewayServer(Site $site): Server
    {
        return Server::panelHost() ?? $site->server;
    }

    /**
     * @param  array{memory: int, upload: int, time: int, processes: int, errors: bool}|null  $settings
     */
    private static function backendCall(Site $site, string $domain, bool $https, bool $existingOnly, ?string $php, ?array $settings, ?string $alias = null, ?Server $server = null, ?string $type = null): ScriptCall
    {
        $server ??= $site->server;
        $local = self::local($site, $server);

        return ScriptCall::siteCreate(
            $domain,
            $site->system_user,
            $https,
            listen: $local ? '127.0.0.1' : $server->backendAddress(),
            // The backend trusts the visitor's address only from the
            // gateway: itself, or the panel server's private address (E-196).
            gateway: $local ? '127.0.0.1' : (Server::panelHost()?->private_ipv4 ?? '127.0.0.1'),
            existingOnly: $existingOnly,
            php: $php,
            settings: $settings,
            alias: $alias,
            // The type the website has, or the one it is switched to (E-254).
            type: $type ?? $site->type,
        );
    }

    /**
     * @param  array{memory: int, upload: int, time: int, processes: int, errors: bool}|null  $settings
     */
    private static function gateway(Site $site, ?User $user, bool $tls, bool $www, string $domain, ?string $previousDomain, bool $suspended, ?array $settings, ?ServerTask $after, ?string $batch, ?Server $server = null): ServerTask
    {
        $server ??= $site->server;
        $values = $settings ?? PhpSettings::effective($site);
        $local = self::local($site, $server);

        return ServerTask::start(
            self::gatewayServer($site),
            ScriptCall::gatewaySite(
                $domain,
                $site->system_user,
                $server->backendId(),
                $local ? '127.0.0.1' : $server->backendAddress(),
                // The panel server takes its own certificate.
                $local ? null : (string) $server->backend_cert,
                // Requests a certificate; one that covers the site stays anyway.
                $tls,
                $www,
                $previousDomain,
                $suspended,
                // Upload and run time of PHP plus a margin, as the backend (E-173).
                $values['upload'] + 8,
                $values['time'] + 30,
                // Its own IPv6 at the gateway, once the gateway takes it (E-206).
                SiteAddresses::address($site),
            ),
            $user, $site, after: $after, batch: $batch,
        );
    }
}
