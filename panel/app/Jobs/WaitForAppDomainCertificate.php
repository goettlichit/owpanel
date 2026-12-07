<?php

namespace App\Jobs;

use App\Apps\AppDomains;
use App\Models\AppDomain;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Waits until the DNS records of an app domain point to the gateway, then
 * lets the gateway ask Let's Encrypt (E-227). Looks again every
 * AppDomains::DNS_WAIT_SECONDS; gives up after AppDomains::DNS_WAIT_MINUTES,
 * the domain then stays on HTTP and "Request certificate" tries again.
 */
class WaitForAppDomainCertificate implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(
        public readonly string $domainId,
        public readonly ?string $userId = null,
    ) {}

    public function handle(AppDomains $domains): void
    {
        $domain = AppDomain::with('app.server')->find($this->domainId);
        if ($domain === null || $domain->status !== AppDomain::STATUS_WAITING_DNS || $domain->app === null) {
            return;
        }
        $user = $this->userId !== null ? User::find($this->userId) : null;

        if ($domains->recordDns($domain)) {
            $domain->forceFill(['status' => AppDomain::STATUS_PENDING, 'dns_wait_since' => null])->save();
            $domains->gateway($domain, $user, true);

            return;
        }
        if ($domain->dns_wait_since === null || $domain->dns_wait_since->lt(now()->subMinutes(AppDomains::DNS_WAIT_MINUTES))) {
            $domain->forceFill(['status' => AppDomain::STATUS_ACTIVE, 'error' => 'dns_timeout', 'dns_wait_since' => null])->save();

            return;
        }
        self::dispatch($this->domainId, $this->userId)->delay(now()->addSeconds(AppDomains::DNS_WAIT_SECONDS));
    }
}
