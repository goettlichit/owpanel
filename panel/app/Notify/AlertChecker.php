<?php

namespace App\Notify;

use App\Apps\AppDomains;
use App\Backups\StorageBoxUsage;
use App\Customers\StorageQuota;
use App\Enums\ServerScript;
use App\Enums\TaskStatus;
use App\Models\Alert;
use App\Models\ApiToken;
use App\Models\AppDomain;
use App\Models\Blocklist;
use App\Models\Customer;
use App\Models\DockerApp;
use App\Models\Server;
use App\Models\ServerSnapshot;
use App\Models\ServerTask;
use App\Models\Site;
use App\Models\WebhookDelivery;
use App\Servers\Leftovers;
use App\Support\Heartbeat;
use App\Support\PanelRelease;
use App\Support\Units;
use App\Webhooks\WebhookSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Compares the state of servers and websites with the open alerts, once a
 * minute (E-101). It reads only what the panel already knows from its
 * checks, tasks and snapshot runs; it never contacts a server itself.
 */
final class AlertChecker
{
    /** Disk usage from which an alert is sent, and below which it ends. */
    public const DISK_ALERT_PERCENT = 90;

    public const DISK_CLEAR_PERCENT = 85;

    /**
     * Updates that wait this long are reported (E-159). Unattended upgrades
     * install security updates at night; what is still there a day later
     * needs someone.
     */
    public const UPDATES_WAIT_HOURS = 24;

    /**
     * Failed fetches of a blocklist in a row before it is reported (E-170);
     * a single failure stays quiet, the last good entries still apply.
     */
    public const BLOCKLIST_FAILURES = 2;

    /** Minutes server scripts may differ before it is reported (E-187). */
    public const SCRIPTS_MINUTES = 30;

    /** Scheduled backups older than this are no longer looked at. */
    private const BACKUP_DAYS = 3;

    /** @var list<string> */
    private array $seen = [];

    public function run(): void
    {
        Server::with('latestMetric')->each(fn (Server $server) => $this->checkServer($server));
        Site::with('server')->where('tls', true)->each(fn (Site $site) => $this->checkCertificate($site));
        DockerApp::with('server')->each(fn (DockerApp $app) => $this->checkApp($app));
        AppDomain::with('app.server')->where('status', '!=', AppDomain::STATUS_REMOVING)->each(fn (AppDomain $domain) => $this->checkAppDomain($domain));
        Customer::with(['package', 'sites'])->whereHas('package', fn ($query) => $query->whereNotNull('storage_mb'))
            ->each(fn (Customer $customer) => $this->checkStorage($customer));
        Customer::whereNotNull('payment_notice_at')->each(fn (Customer $customer) => $this->checkPaymentNotice($customer));

        $this->checkPanelRelease();
        $this->checkStorageBoxes();
        $this->checkHeartbeat();
        $this->checkWebhooks();
        Blocklist::with('server')->each(fn (Blocklist $list) => $this->checkBlocklist($list));
        ApiToken::whereNotNull('expires_at')->each(fn (ApiToken $token) => $this->checkApiToken($token));

        // Servers and websites that were deleted, and states that end
        // without a message of their own (updates installed, panel
        // updated): their alerts end silently.
        Alert::whereNull('resolved_at')->whereNotIn('key', $this->seen)->update(['resolved_at' => now()]);
    }

    private function checkServer(Server $server): void
    {
        $id = $server->getKey();
        $params = ['server' => $server->name];

        $state = $server->onlineState();
        // While a restart from the panel is under way, being away is
        // expected; only after it the alert can come (E-232).
        $this->apply(
            NotificationEvent::ServerOffline, "server_offline:{$id}",
            $state === 'unknown' || ($server->restartPlanned() && $state === 'offline') ? null : $state === 'offline',
            $params + ['sites' => $this->affected($server)], route('servers.show', $server),
        );

        // State values from an offline server are old; they wait.
        $online = $state === 'online';

        // Unknown leftovers from the daily comparison (E-214).
        if ($server->leftovers_checked_at !== null) {
            $leftovers = Leftovers::count($server);
            $this->apply(NotificationEvent::ServerLeftovers, "server_leftovers:{$id}", $leftovers > 0,
                $params + ['count' => $leftovers], route('servers.show', $server));
        }
        $this->apply(
            NotificationEvent::RebootRequired, "reboot_required:{$id}",
            $online ? $server->rebootRequired() : null,
            $params, route('servers.show', $server),
        );

        $this->checkUpdates($server, $online);
        $this->checkMailcow($server);
        $this->checkPanelCertificate($server);
        $this->checkServices($server, $online);
        $this->checkScriptsVersion($server, $online);

        $metric = $server->latestMetric;
        $disk = $online && $metric !== null && $metric->disk_total > 0 ? $metric->diskPercent() : null;
        $diskKey = "disk_full:{$id}";
        $this->apply(
            NotificationEvent::DiskFull, $diskKey,
            match (true) {
                $disk === null => null,
                $disk >= self::DISK_ALERT_PERCENT => true,
                $disk < self::DISK_CLEAR_PERCENT => false,
                default => null,
            },
            $params + ['percent' => (int) round((float) $disk)], route('servers.show', $server),
        );

        $snapshot = $server->snapshots()->whereIn('status', [ServerSnapshot::DONE, ServerSnapshot::FAILED])->latest()->first();
        $this->apply(
            NotificationEvent::SnapshotFailed, "snapshot_failed:{$id}",
            $snapshot === null ? null : $snapshot->status === ServerSnapshot::FAILED,
            $params, route('servers.snapshots', $server),
        );

        $failed = $this->failedBackups($server);
        $this->apply(
            NotificationEvent::BackupFailed, "backup_failed:{$id}",
            $failed,
            $params + ['items' => implode(', ', (array) $failed)], route('servers.backups', $server),
        );
    }

    /**
     * Updates waiting for more than a day, and automatic updates that are
     * off (E-159). Installed updates have their own message, so the first
     * alert ends without one.
     */
    private function checkUpdates(Server $server, bool $online): void
    {
        $id = $server->getKey();
        $updates = $server->updates;
        if (! $online || ! is_array($updates)) {
            // Unknown: keep both as they are.
            $this->seen[] = "updates_available:{$id}";
            $this->seen[] = "auto_updates_off:{$id}";

            return;
        }

        $since = is_string($updates['pending_since'] ?? null) ? Carbon::parse($updates['pending_since']) : null;
        if (($updates['pending'] ?? 0) > 0) {
            $this->apply(
                NotificationEvent::UpdatesAvailable, "updates_available:{$id}",
                $since !== null && $since->lessThanOrEqualTo(now()->subHours(self::UPDATES_WAIT_HOURS)) ? true : null,
                [
                    'server' => $server->name,
                    'count' => (int) $updates['pending'],
                    'security' => (int) ($updates['security'] ?? 0),
                    'since' => $since?->copy()->setTimezone((string) config('owpanel.timezone'))->isoFormat('L') ?? '',
                ],
                route('servers.updates', $server),
            );
        }

        if (is_bool($updates['automatic'] ?? null)) {
            $this->apply(
                NotificationEvent::AutoUpdatesOff, "auto_updates_off:{$id}",
                ! $updates['automatic'],
                ['server' => $server->name],
                route('servers.updates', $server),
            );
        } else {
            $this->seen[] = "auto_updates_off:{$id}";
        }
    }

    /**
     * Mailcow on an observed server (E-189, E-215): once per new state on
     * GitHub, like a new panel version. Each state has its own key, so a
     * newer one notifies again and an installed one ends without a message.
     * A failed check keeps the last state, and with it the alert.
     */
    private function checkMailcow(Server $server): void
    {
        $state = $server->hasMailcow() ? $server->app_updates : null;
        if (! is_array($state) || ($state['update'] ?? false) !== true || ! is_string($state['latest'] ?? null)) {
            return;
        }
        $this->apply(
            NotificationEvent::MailcowUpdate, 'mailcow_update:'.$server->getKey().':'.substr($state['latest'], 0, 12),
            true,
            ['server' => $server->name, 'installed' => (string) ($state['tag'] ?? $state['commit'] ?? '')],
            route('servers.mailcow', $server),
        );
    }

    /**
     * Services the server reports as stopped (E-160): nginx, PHP-FPM,
     * MariaDB, fail2ban, Docker on a Mailcow server (E-218), nftables. A service that is no longer enabled
     * drops out of the list and its alert ends silently.
     */
    private function checkServices(Server $server, bool $online): void
    {
        // Right after a start, services may still be coming up (E-232): a
        // stopped one waits, a running one ends its alert.
        $starting = $server->restartPlanned() || $server->starting();
        foreach ((array) $server->services as $name => $active) {
            $this->apply(
                NotificationEvent::ServiceDown, "service_down:{$server->getKey()}:{$name}",
                $online && ! ($starting && ! $active) ? ! $active : null,
                ['server' => $server->name, 'service' => (string) $name],
                route('servers.show', $server),
            );
        }
    }

    /**
     * The certificate of the panel itself (E-159). Without it nobody
     * reaches the panel, so it warns like a website's certificate.
     */
    private function checkPanelCertificate(Server $server): void
    {
        $expires = $server->panel_certificate_expires_at;
        if ($expires === null) {
            return;
        }
        $this->apply(
            NotificationEvent::CertificateExpiring, "certificate_expiring:panel:{$server->getKey()}",
            $expires->lessThan(now()->addDays(Site::CERTIFICATE_WARNING_DAYS)),
            [
                'site' => (string) parse_url((string) config('app.url'), PHP_URL_HOST),
                'server' => $server->name,
                'date' => $expires->copy()->setTimezone((string) config('owpanel.timezone'))->isoFormat('L'),
            ],
            route('servers.show', $server),
        );
    }

    /**
     * Storage Boxes of the backups (E-160), with the thresholds of the
     * server disks. Boxes no longer in use end silently.
     */
    private function checkStorageBoxes(): void
    {
        foreach (StorageBoxUsage::all() as $id => $box) {
            $percent = StorageBoxUsage::percent($box);
            $this->apply(
                NotificationEvent::StorageBoxFull, "storage_box_full:{$id}",
                match (true) {
                    $percent >= self::DISK_ALERT_PERCENT => true,
                    $percent < self::DISK_CLEAR_PERCENT => false,
                    default => null,
                },
                ['box' => $box['name'], 'percent' => (int) round($percent)],
                route('settings.backup'),
            );
        }
    }

    /**
     * A blocklist that cannot be fetched (E-170), after a few failures in a
     * row; the all-clear follows with the next successful fetch.
     */
    private function checkBlocklist(Blocklist $list): void
    {
        $this->apply(
            NotificationEvent::BlocklistFailed, "blocklist_failed:{$list->getKey()}",
            match (true) {
                $list->failures >= self::BLOCKLIST_FAILURES => true,
                $list->failures === 0 => false,
                default => null,
            },
            [
                'server' => $list->server->name,
                'list' => $list->label(),
                'error' => $list->errorText(),
            ],
            route('servers.firewall', $list->server),
        );
    }

    /**
     * An event that did not reach the external system after all attempts
     * (E-269); gone once a later one gets through. While one is on its way
     * again, the alert stays as it is. Tests do not count.
     */
    private function checkWebhooks(): void
    {
        if (! WebhookSettings::configured()) {
            return;
        }
        $last = fn (string $status) => (string) WebhookDelivery::where('type', '!=', WebhookDelivery::TEST)
            ->where('status', $status)->max('last_attempt_at');
        $delivered = $last(WebhookDelivery::DELIVERED);
        $this->apply(
            NotificationEvent::WebhookFailed, 'webhook_failed',
            match (true) {
                $last(WebhookDelivery::FAILED) > $delivered => true,
                $last(WebhookDelivery::PENDING) > $delivered => null,
                default => false,
            },
            [], route('settings.api.webhooks'),
        );
    }

    /**
     * The heartbeat to the outside monitoring (E-160): reported once it
     * has failed for 15 minutes, so a single lost call stays quiet.
     */
    private function checkHeartbeat(): void
    {
        $state = Heartbeat::url() !== null ? Heartbeat::state() : null;
        if ($state === null) {
            return;
        }
        $since = is_string($state['failing_since'] ?? null) ? Carbon::parse($state['failing_since']) : null;
        $this->apply(
            NotificationEvent::HeartbeatFailed, 'heartbeat_failed',
            $state['ok'] ? false : ($since !== null && $since->lessThanOrEqualTo(now()->subMinutes(15)) ? true : null),
            ['error' => (string) ($state['error'] ?? '')],
            route('settings.services'),
        );
    }

    /**
     * Server scripts that differ from the panel's version for more than
     * half an hour (E-187): the panel retries the update every 15 minutes,
     * meanwhile changing tasks wait. The time it was first seen lives in
     * the cache; an offline server says nothing.
     */
    private function checkScriptsVersion(Server $server, bool $online): void
    {
        $key = "scripts_outdated:{$server->getKey()}";
        $cache = 'scripts-outdated-since:'.$server->getKey();
        if (! $server->scriptsOutdated()) {
            Cache::forget($cache);
            $this->apply(NotificationEvent::ScriptsOutdated, $key, false, [], route('servers.show', $server));

            return;
        }
        $since = Cache::get($cache);
        if (! is_int($since)) {
            $since = now()->getTimestamp();
            Cache::forever($cache, $since);
        }
        $this->apply(
            NotificationEvent::ScriptsOutdated, $key,
            $online ? $since <= now()->subMinutes(self::SCRIPTS_MINUTES)->getTimestamp() : null,
            ['server' => $server->name, 'scripts' => (string) $server->scripts_version, 'panel' => PanelRelease::installed()],
            route('servers.show', $server),
        );
    }

    /**
     * A newer release of the panel (E-159), once per version. The alert
     * ends silently once it is installed or a newer one appears.
     */
    private function checkPanelRelease(): void
    {
        if (! PanelRelease::updateAvailable()) {
            return;
        }
        $version = (string) PanelRelease::latest()['version'];
        $panel = Server::panelHost();
        $this->apply(
            NotificationEvent::PanelUpdateAvailable, 'panel_update_available:'.$version,
            true,
            ['version' => $version, 'installed' => PanelRelease::installed()],
            $panel !== null ? route('servers.updates', $panel) : route('dashboard'),
        );
    }

    /**
     * Names of the websites (and "Panel") whose latest backup failed, not
     * counting failed backups by hand; false if all latest ones succeeded,
     * null if there are none.
     *
     * @return list<string>|false|null
     */
    private function failedBackups(Server $server): array|false|null
    {
        $latest = $server->tasks()
            ->with(['site', 'app'])
            ->whereIn('script', [ServerScript::SiteBackup->value, ServerScript::PanelBackup->value, ServerScript::MailcowBackup->value, ServerScript::AppBackup->value])
            ->whereIn('status', [TaskStatus::Succeeded->value, TaskStatus::Failed->value])
            ->where('created_at', '>=', now()->subDays(self::BACKUP_DAYS))
            ->orderByDesc('created_at')
            ->get()
            // A failed backup by hand is no alarm, a successful one gives the
            // all-clear like a scheduled one.
            ->reject(fn (ServerTask $task) => $task->status === TaskStatus::Failed && in_array('--manual', (array) $task->arguments, true))
            ->unique(fn (ServerTask $task) => $task->script->value.'|'.$task->site_id.'|'.$task->app_id);

        if ($latest->isEmpty()) {
            return null;
        }

        $failed = $latest->filter(fn (ServerTask $task) => $task->status === TaskStatus::Failed)
            ->map(fn (ServerTask $task) => $task->site?->domain ?? $task->app?->name ?? ($task->script === ServerScript::MailcowBackup ? 'Mailcow' : __('notifications.panel')))
            ->sort()->values()->all();

        return $failed === [] ? false : $failed;
    }

    private function checkCertificate(Site $site): void
    {
        $state = $site->certificateState();
        $this->apply(
            NotificationEvent::CertificateExpiring, "certificate_expiring:{$site->getKey()}",
            match ($state) {
                'expiring', 'expired' => true,
                'valid' => false,
                default => null,
            },
            [
                'site' => $site->domain,
                'server' => (string) $site->server?->name,
                'date' => $site->certificate_expires_at?->copy()->setTimezone((string) config('owpanel.timezone'))->isoFormat('L') ?? '',
            ],
            route('sites.show', $site),
        );
    }

    /**
     * A token of the API expires within ApiToken::WARN_DAYS or has expired
     * (E-261). Revoking it ends the alert.
     */
    private function checkApiToken(ApiToken $token): void
    {
        $this->apply(
            NotificationEvent::ApiTokenExpiring, "api_token_expiring:{$token->getKey()}",
            $token->expiresSoon() || $token->isExpired(),
            [
                'name' => $token->name,
                'date' => $token->expires_at?->copy()->setTimezone((string) config('owpanel.timezone'))->isoFormat('L') ?? '',
            ],
            route('settings.api'),
        );
    }

    /**
     * A customer has used up the storage of his package (E-126). Before
     * the first measurement nothing is known.
     */
    /**
     * A payment notice of the external system (E-263), open while it is
     * set. Removing it or deleting the customer ends the alert quietly.
     */
    private function checkPaymentNotice(Customer $customer): void
    {
        $this->apply(
            NotificationEvent::PaymentNotice, "payment_notice:{$customer->getKey()}",
            true,
            ['customer' => $customer->display_name, 'number' => $customer->display_number],
            route('customers.show', $customer),
        );
    }

    private function checkStorage(Customer $customer): void
    {
        $used = StorageQuota::usedBytes($customer);
        $limit = (int) StorageQuota::limitBytes($customer);
        $this->apply(
            NotificationEvent::StorageFull, "storage_full:{$customer->getKey()}",
            $used === null ? null : $used >= $limit,
            ['customer' => $customer->display_name, 'used' => Units::bytes((int) $used), 'limit' => Units::bytes($limit)],
            route('customers.package.show', $customer),
        );
    }

    /**
     * @param  bool|list<string>|null  $problem  true or a non-empty list: raise; false: resolve; null: unknown, keep as is
     * @param  array<string, string|int>  $params
     */
    /**
     * What an outage takes down (E-168, E-230): the websites of the server,
     * the projects of an application server; the panel server is the
     * gateway of all websites and of the projects with a domain.
     */
    private function affected(Server $server): string
    {
        $sites = $server->hostsPanel() ? Site::count() : $server->sites()->count();
        $apps = match (true) {
            $server->hostsPanel() => DockerApp::whereHas('domains')->orderBy('name')->pluck('name')->all(),
            $server->application() => DockerApp::where('server_id', $server->getKey())->orderBy('name')->pluck('name')->all(),
            default => [],
        };
        $parts = [];
        if (! $server->application() || $sites > 0) {
            $parts[] = trans_choice('notifications.affected.sites', $sites, ['count' => $sites]);
        }
        if ($apps !== [] || $server->application()) {
            $parts[] = $apps === []
                ? __('notifications.affected.no_projects')
                : trans_choice('notifications.affected.projects', count($apps), ['names' => implode(', ', array_slice($apps, 0, 10)).(count($apps) > 10 ? ', …' : '')]);
        }

        return implode('; ', $parts);
    }

    /**
     * A project whose containers do not all run or are unhealthy (E-230).
     * Containers stopped on purpose do not count; while the server is not
     * reachable or the state is old, the server's own alert speaks.
     */
    private function checkApp(DockerApp $app): void
    {
        // Containers come up after Docker; right after a start they wait
        // like services (E-232).
        $known = $app->server?->onlineState() === 'online'
            && ! $app->server->restartPlanned() && ! $app->server->starting()
            && $app->checked_at !== null && $app->checked_at->greaterThan(now()->subMinutes(30))
            && is_array($app->services) && $app->services !== []
            && ! in_array($app->status, [DockerApp::STATUS_DEPLOYING, DockerApp::STATUS_REMOVING], true);
        $down = $app->servicesDown();
        $this->apply(
            NotificationEvent::AppDown, "app_down:{$app->getKey()}",
            $known ? $down !== [] : null,
            ['app' => $app->name, 'server' => (string) $app->server?->name, 'services' => implode(', ', $down)],
            route('apps.show', $app),
        );

        // Newer images in the registries (E-237); none to report when the
        // update mode installs them at night by itself (E-255).
        $updates = $app->imageUpdates();
        $this->apply(
            NotificationEvent::AppImageUpdate, "app_image_update:{$app->getKey()}",
            is_array($app->images) && $app->status !== DockerApp::STATUS_REMOVING ? $updates !== [] && ! ($app->updatesAutomatically() && ($app->auto_update_tried !== $app->updateSignature() || $app->busy())) : null,
            ['app' => $app->name, 'server' => (string) $app->server?->name, 'services' => implode(', ', $updates)],
            route('apps.show', $app),
        );
    }

    /**
     * Certificate and DNS of a domain of a project (E-230): the certificate
     * as for websites; DNS when the panel gave up waiting for it (E-227).
     */
    private function checkAppDomain(AppDomain $domain): void
    {
        $app = $domain->app;
        // The certificate lives at the gateway, which renews it.
        $params = ['site' => $domain->domain, 'server' => AppDomains::gatewayServer($app)->name, 'app' => $app->name];
        $url = route('apps.domains', $app);

        if ($domain->tls && $domain->certificate_expires_at !== null) {
            $this->apply(
                NotificationEvent::CertificateExpiring, "certificate_expiring:app:{$domain->getKey()}",
                $domain->certificate_expires_at->lessThan(now()->addDays(Site::CERTIFICATE_WARNING_DAYS)),
                $params + ['date' => $domain->certificate_expires_at->copy()->setTimezone((string) config('owpanel.timezone'))->isoFormat('L')],
                $url,
            );
        }

        $this->apply(
            NotificationEvent::AppDomainDns, "app_domain_dns:{$domain->getKey()}",
            match (true) {
                $domain->error === 'dns_timeout' => true,
                $domain->status === AppDomain::STATUS_ACTIVE && $domain->tls => false,
                default => null,
            },
            $params, $url,
        );
    }

    private function apply(NotificationEvent $event, string $key, bool|array|null $problem, array $params, string $url): void
    {
        $this->seen[] = $key;

        if ($problem === null) {
            return;
        }

        if ($problem === false) {
            Notifier::resolve($key);

            return;
        }

        Notifier::raise($event, $key, $params, $url);
    }
}
