<?php

namespace App\Gateway;

use App\Apps\AppDomains;
use App\Enums\ServerScript;
use App\Enums\SiteStatus;
use App\Enums\TaskStatus;
use App\Hetzner\HetznerCloud;
use App\Jobs\RetargetAppDomainDns;
use App\Jobs\RetargetSiteDns;
use App\Models\AppDomain;
use App\Models\Server;
use App\Models\ServerTask;
use App\Models\Setting;
use App\Models\Site;
use App\Models\User;
use App\Servers\ScriptCall;
use App\Sites\SiteDeploy;
use App\Support\Audit;

/**
 * An own IPv6 per website at the gateway (E-162, E-206). The gateway takes
 * every address of its /64 through one local route (gateway-ipv6); each
 * website listens at <prefix>::<first digit>:<other four digits> of its
 * Linux user, so ow38217 answers at <prefix>::3:8217. The address needs no
 * storage and stays the same when the website moves. The website servers
 * see nothing of it: visitors reach them through the gateway.
 *
 * The switch is the wanted state; SITE_IPV6_ACTIVE is the prefix the
 * gateway takes now. ensure() brings them together; only an active prefix
 * gives addresses, so no configuration names an address before the route
 * is there.
 */
final class SiteAddresses
{
    /** Minutes before a failed gateway-ipv6 for the same prefix is tried again. */
    public const RETRY_MINUTES = 15;

    /**
     * On unless switched off: a new installation has it on, one that had
     * websites before gets "0" from the migration (E-206).
     */
    public static function enabled(): bool
    {
        return Setting::get(Setting::SITE_IPV6) !== '0';
    }

    /**
     * The /64 of the panel server, the default (E-206), or null.
     */
    public static function defaultPrefix(): ?string
    {
        $address = Server::panelHost()?->public_ipv6;

        return is_string($address) ? self::prefixOf($address) : null;
    }

    /**
     * The prefix to use: the own one, otherwise the panel server's.
     */
    public static function prefix(): ?string
    {
        return Setting::get(Setting::SITE_IPV6_PREFIX) ?? self::defaultPrefix();
    }

    /**
     * The prefix the gateway should take: null when switched off.
     */
    public static function wanted(): ?string
    {
        return self::enabled() ? self::prefix() : null;
    }

    /**
     * The prefix the gateway takes now.
     */
    public static function active(): ?string
    {
        return Setting::get(Setting::SITE_IPV6_ACTIVE);
    }

    /**
     * The own address of a website, or null while there is none.
     */
    public static function address(Site $site): ?string
    {
        $active = self::active();

        return $active !== null && $active === self::wanted() ? self::addressIn($active, $site->system_user) : null;
    }

    /**
     * The own address of a domain of a Docker app (E-227), or null.
     */
    public static function appAddress(AppDomain $domain): ?string
    {
        $active = self::active();

        return $active !== null && $active === self::wanted() ? self::appAddressIn($active, $domain->host_port) : null;
    }

    /**
     * Port 20001 in 2001:db8:1:2 is 2001:db8:1:2::a2:1: "a" before the
     * first digit keeps app domains apart from websites (::3:8217).
     */
    public static function appAddressIn(string $prefix, int $port): string
    {
        $number = (string) $port;

        return (string) inet_ntop((string) inet_pton($prefix.':0:0:a'.$number[0].':'.substr($number, 1)));
    }

    /**
     * ow38217 in 2001:db8:1:2 is 2001:db8:1:2::3:8217.
     */
    public static function addressIn(string $prefix, string $user): string
    {
        $number = substr($user, 2);

        return (string) inet_ntop((string) inet_pton($prefix.':0:0:'.$number[0].':'.substr($number, 1)));
    }

    /**
     * The first 64 bits of a global address as four groups, or null.
     */
    public static function prefixOf(string $address): ?string
    {
        $packed = @inet_pton($address);
        if ($packed === false || strlen($packed) !== 16) {
            return null;
        }
        $groups = array_values((array) unpack('n4', substr($packed, 0, 8)));
        $prefix = vsprintf('%x:%x:%x:%x', $groups);

        return self::validPrefix($prefix) ? $prefix : null;
    }

    /**
     * Four groups of a global unicast address (2000::/3), lowercase.
     */
    public static function validPrefix(string $prefix): bool
    {
        return preg_match('/^[23][0-9a-f]{3}(:[0-9a-f]{1,4}){3}$/', $prefix) === 1;
    }

    /**
     * A website address as addressIn() writes it.
     */
    public static function validAddress(string $address): bool
    {
        $packed = @inet_pton($address);

        return $packed !== false && strlen($packed) === 16 && inet_ntop($packed) === $address
            && preg_match('/^[23][0-9a-f]{3}:[0-9a-f:]{2,35}$/', $address) === 1 && str_contains($address, '::');
    }

    /**
     * Brings the gateway to the wanted state: starts gateway-ipv6 for a new
     * prefix (the rest follows in finished()), or switches the addresses
     * off: gateways without them, DNS back to the shared address, then the
     * route goes. Null when nothing is to do or a run is open.
     */
    public static function ensure(?User $user = null): ?ServerTask
    {
        $wanted = self::wanted();
        $active = self::active();
        $panel = Server::panelHost();
        if ($wanted === $active || $panel === null || self::open($panel)) {
            return null;
        }

        if ($wanted !== null) {
            if (self::failedRecently($panel, $wanted)) {
                return null;
            }

            return ServerTask::start($panel, ScriptCall::gatewayIpv6($wanted), $user);
        }

        $from = fn (Site $site) => self::addressIn((string) $active, $site->system_user);
        Setting::put(Setting::SITE_IPV6_ACTIVE, null);
        Audit::record('system.site_ipv6_changed', null, ['before' => $active, 'after' => null], $user);
        self::refresh($user, $from, $active);

        return ServerTask::start($panel, ScriptCall::gatewayIpv6(null), $user);
    }

    /**
     * After gateway-ipv6: the gateway takes the prefix now, so every
     * website gets its address, and the AAAA records follow.
     */
    public static function finished(ServerTask $task): void
    {
        if ($task->status !== TaskStatus::Succeeded) {
            return;
        }
        $prefix = $task->result['prefix'] ?? null;
        if (! is_string($prefix) || ! self::validPrefix($prefix) || $prefix !== self::wanted()) {
            return;
        }
        $before = self::active();
        Setting::put(Setting::SITE_IPV6_ACTIVE, $prefix);
        Audit::record('system.site_ipv6_changed', null, ['before' => $before, 'after' => $prefix], $task->user);
        self::refresh($task->user, fn (Site $site) => $before !== null ? self::addressIn($before, $site->system_user) : Ingress::ipv6(), $before);
    }

    /**
     * Writes the gateway of every active website again and moves the AAAA
     * records that pointed to the previous address. Moving websites keep
     * their gateway: the move writes it with the address itself.
     *
     * @param  callable(Site): ?string  $from  the address the AAAA records pointed to
     * @param  string|null  $before  the prefix before, for the domains of Docker apps
     */
    private static function refresh(?User $user, callable $from, ?string $before): void
    {
        $dns = HetznerCloud::dnsConfigured();
        Site::where('status', SiteStatus::Active->value)->whereNull('move_target_id')->with('server')->orderBy('domain')
            ->each(function (Site $site) use ($user, $from, $dns) {
                SiteDeploy::gatewayOnly($site, $user);
                $old = $from($site);
                if ($dns && $old !== null) {
                    RetargetSiteDns::dispatch($site->getKey(), $old, $user?->getKey());
                }
            });
        // Domains of Docker apps the same way (E-227).
        AppDomain::where('status', AppDomain::STATUS_ACTIVE)->with('app.server')->orderBy('domain')
            ->each(function (AppDomain $domain) use ($user, $before, $dns) {
                app(AppDomains::class)->gatewayOnly($domain, $user);
                $old = $before !== null ? self::appAddressIn($before, $domain->host_port) : Ingress::ipv6();
                if ($dns && $old !== null) {
                    RetargetAppDomainDns::dispatch($domain->getKey(), $old);
                }
            });
    }

    private static function open(Server $panel): bool
    {
        return $panel->tasks()->where('script', ServerScript::GatewayIpv6->value)
            ->whereIn('status', [TaskStatus::Pending->value, TaskStatus::Running->value])->exists();
    }

    private static function failedRecently(Server $panel, string $prefix): bool
    {
        return $panel->tasks()->where('script', ServerScript::GatewayIpv6->value)
            ->where('status', TaskStatus::Failed->value)
            ->whereJsonContains('arguments', $prefix)
            ->where('created_at', '>=', now()->subMinutes(self::RETRY_MINUTES))->exists();
    }
}
