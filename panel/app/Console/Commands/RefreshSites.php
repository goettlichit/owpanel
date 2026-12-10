<?php

namespace App\Console\Commands;

use App\Apps\AppDomains;
use App\Enums\SiteStatus;
use App\Models\AppDomain;
use App\Models\Server;
use App\Models\Setting;
use App\Models\Site;
use App\Sites\SiteDeploy;
use Illuminate\Console\Command;

/**
 * Writes the configuration of every website again, backend and gateway
 * (E-195), so new templates of an update reach websites created before
 * (E-171), such as the placeholder page. Called by the installer on every
 * run that is not a first installation or a restore. No certificate is
 * requested; a website keeps HTTPS while its certificate covers it.
 * --existing leaves out websites whose files are missing, which are rebuilt
 * from their backup instead. Suspended websites get only their gateway;
 * websites with open tasks are left alone.
 *
 * --other-servers takes only the websites on other servers than the panel
 * server: after a restore of the panel, its gateway has none of their
 * configurations, while the websites of the panel server are rebuilt from
 * their backups (E-211). The new gateway has no route for the own IPv6
 * of the websites yet, so the prefix counts as not active; the next status
 * check sets it up again (E-206).
 */
class RefreshSites extends Command
{
    protected $signature = 'owpanel:refresh-sites {--other-servers : Only websites on other servers than the panel server}';

    protected $description = 'Write the configuration of all websites again';

    public function handle(): int
    {
        $panel = Server::panelHost();
        if ($panel === null) {
            $this->line('no panel server');

            return self::SUCCESS;
        }

        if ($this->option('other-servers')) {
            Setting::put(Setting::SITE_IPV6_ACTIVE, null);
        }

        // Every website has its gateway on the panel server (E-195), so all
        // of them are written again, not only those on this server.
        $count = 0;
        Site::query()->where('status', SiteStatus::Active->value)
            ->when($this->option('other-servers'), fn ($query) => $query->where('server_id', '!=', $panel->getKey()))
            ->with('server')->orderBy('domain')->get()
            ->reject(fn (Site $site) => $site->hasOpenTasks())
            ->each(function (Site $site) use (&$count) {
                // A suspended website keeps its resting backend; only its
                // gateway with the suspension page is written.
                $site->isSuspended()
                    ? SiteDeploy::gatewayOnly($site, null)
                    : SiteDeploy::configure($site, null, false, existingOnly: true);
                $count++;
            });
        $this->line("{$count} websites queued");

        // The backends of the app domains, with what a new release changed
        // in their template (E-249); their gateway stays as it is.
        $apps = 0;
        if (! $this->option('other-servers')) {
            AppDomain::query()->where('status', AppDomain::STATUS_ACTIVE)->with('app.server')->get()
                ->reject(fn (AppDomain $domain) => $domain->app === null || $domain->app->busy())
                ->each(function (AppDomain $domain) use (&$apps) {
                    app(AppDomains::class)->backend($domain, null);
                    $apps++;
                });
        }
        $this->line("{$apps} app domains queued");

        return self::SUCCESS;
    }
}
