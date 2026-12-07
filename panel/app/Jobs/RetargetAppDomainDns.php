<?php

namespace App\Jobs;

use App\Apps\AppDomains;
use App\Hetzner\HetznerCloud;
use App\Models\AppDomain;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Moves the AAAA record of an app domain that points exactly to the
 * previous address, after the own IPv6 per domain changed (E-206, E-227).
 */
class RetargetAppDomainDns implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public function __construct(
        public readonly string $domainId,
        public readonly string $from,
    ) {}

    public function handle(AppDomains $domains): void
    {
        $domain = AppDomain::with('app.server')->find($this->domainId);
        if ($domain === null || ! HetznerCloud::dnsConfigured()) {
            return;
        }
        $domains->retargetDns($domain, $this->from);
    }
}
