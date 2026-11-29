<?php

namespace App\Jobs;

use App\Dns\SiteDnsWriter;
use App\Hetzner\HetznerCloud;
use App\Models\Site;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Moves the AAAA records of one website in its Hetzner zone from the
 * address they pointed to, after the own IPv6 per website changed (E-206).
 * Other zones keep their records; the DNS page of the website shows the
 * difference.
 */
class RetargetSiteDns implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public function __construct(
        public readonly string $siteId,
        public readonly string $from,
        public readonly ?string $userId = null,
    ) {}

    public function handle(SiteDnsWriter $writer): void
    {
        $site = Site::find($this->siteId);
        if ($site === null || ! HetznerCloud::dnsConfigured()) {
            return;
        }
        $writer->retarget($site, $this->from, $this->userId !== null ? User::find($this->userId) : null);
    }
}
