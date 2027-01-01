<?php

namespace App\Models;

use App\Enums\ServerScript;
use App\Enums\TaskStatus;
use App\Servers\HostKey;
use App\Servers\ScriptCall;
use App\Support\IpNetwork;
use App\Support\PanelRelease;
use Carbon\CarbonInterface;
use Database\Factories\ServerFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Lang;

/**
 * A managed server, reached over SSH as owpanel-agent (E-051).
 */
#[Fillable(['name', 'host', 'port', 'public_ipv4', 'public_ipv6', 'host_key'])]
class Server extends Model
{
    /** @use HasFactory<ServerFactory> */
    use HasFactory, HasUlids;

    /**
     * A server counts as online if it answered within this many minutes.
     */
    public const ONLINE_MINUTES = 3;

    protected $hidden = ['backup_repo_password'];

    /**
     * @return array<string, string>
     */
    /**
     * Defaults of the backup settings, as in the migration (E-100), so a
     * new server has them before it is read back.
     *
     * @var array<string, mixed>
     */
    /**
     * Groups of the server list in their order, by whether OWPanel manages
     * the server (E-200). Application servers (E-219) and observed servers
     * (E-215) have their own.
     */
    public const GROUPS = [
        'managed' => ['gateway', 'website', 'application'],
        'unmanaged' => ['observed'],
    ];

    /**
     * The panel manages the server (gateway or website server), or only
     * watches it (E-189, E-215): state, Debian updates, restart, snapshots
     * and the server scripts, nothing that sets up services on it.
     */
    public const MODE_MANAGED = 'managed';

    public const MODE_OBSERVED = 'observed';

    /**
     * An application server for Docker apps (E-219): managed like a website
     * server, with the backend NGINX, but with Docker instead of PHP and
     * MariaDB, and never with websites.
     */
    public const MODE_APPLICATION = 'application';

    /** In the order of "Add server". */
    public const MODES = [self::MODE_MANAGED, self::MODE_APPLICATION, self::MODE_OBSERVED];

    /** Hours between scheduled backups that can be chosen (E-103). */
    public const BACKUP_INTERVALS = [24, 12, 6, 3, 1];

    protected $attributes = [
        'mode' => self::MODE_MANAGED,
        'backup_path' => 'owpanel',
        'backup_external' => false,
        'backup_time' => '02:30',
        'backup_interval' => 24,
        'backup_keep_hourly' => 24,
        'backup_keep_daily' => 7,
        'backup_keep_weekly' => 4,
        'backup_keep_monthly' => 6,
    ];

    protected function casts(): array
    {
        return [
            'port' => 'integer',
            'cpu_cores' => 'integer',
            'booted_at' => 'datetime',
            'restart_planned_until' => 'datetime',
            'reboot_required' => 'boolean',
            // The panel runs on this server (M5-2, E-192); set by the installer.
            'hosts_panel' => 'boolean',
            // User quotas for /var/www (E-126); null before the first measurement.
            'quota_active' => 'boolean',
            // Website users the status check found on the server (E-106).
            'present_sites' => 'array',
            'checked_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'updates' => 'array',
            'updates_checked_at' => 'datetime',
            'certificate_renewal' => 'boolean',
            'blocklists_shared' => 'boolean',
            'leftovers' => 'array',
            'leftovers_checked_at' => 'datetime',
            // Update state of an application on an observed server (E-215).
            'app_updates' => 'array',
            'app_updates_checked_at' => 'datetime',
            'images_scheduled_at' => 'datetime',
            // Ports that Docker publishes past the firewall (E-216).
            'published_ports' => 'array',
            // Docker's version and containers (E-219).
            'docker' => 'array',
            'certificate_renewal_next' => 'datetime',
            'panel_certificate_expires_at' => 'datetime',
            'hetzner_server_id' => 'integer',
            'snapshot_enabled' => 'boolean',
            'snapshot_keep_daily' => 'integer',
            'snapshot_keep_weekly' => 'integer',
            // Repository password of the restic backups (E-096).
            'backup_repo_password' => 'encrypted',
            'backup_ready' => 'boolean',
            'backup_box_id' => 'integer',
            'services' => 'array',
            'release_keys' => 'array',
            'php_versions' => 'array',
            'backup_subaccount_id' => 'integer',
            'backup_external' => 'boolean',
            'backup_interval' => 'integer',
            'backup_keep_hourly' => 'integer',
            'backup_keep_daily' => 'integer',
            'backup_keep_weekly' => 'integer',
            'backup_keep_monthly' => 'integer',
        ];
    }

    /**
     * Host key is always stored normalized, e.g. without the comment.
     *
     * @return Attribute<string, string>
     */
    protected function hostKey(): Attribute
    {
        return Attribute::set(fn (string $value) => HostKey::normalize($value));
    }

    /**
     * "SHA256:…", the same as `ssh-keygen -lf` shows on the server.
     *
     * @return Attribute<string, never>
     */
    protected function hostKeyFingerprint(): Attribute
    {
        return Attribute::get(fn () => HostKey::fingerprint($this->host_key));
    }

    /**
     * "host" or "host:port" if the port is not 22. IPv6 addresses get brackets.
     *
     * @return Attribute<string, never>
     */
    protected function address(): Attribute
    {
        return Attribute::get(function () {
            $host = str_contains($this->host, ':') ? '['.$this->host.']' : $this->host;

            return $this->port === 22 ? $host : $host.':'.$this->port;
        });
    }

    /**
     * The group in the server list (E-200): the panel server is the gateway,
     * an observed server is observed (E-215), every other server a website
     * server for now.
     */
    public function group(): string
    {
        return match (true) {
            $this->hostsPanel() => 'gateway',
            $this->observed() => 'observed',
            $this->application() => 'application',
            default => 'website',
        };
    }

    /**
     * Whether the panel only watches this server (E-215, E-216). Such a
     * server gets the host firewall, fail2ban and blocklists, but no
     * websites, databases, backups or gateway.
     */
    public function observed(): bool
    {
        return $this->mode === self::MODE_OBSERVED;
    }

    /**
     * Whether this is an application server for Docker apps (E-219).
     */
    public function application(): bool
    {
        return $this->mode === self::MODE_APPLICATION;
    }

    /**
     * Only the servers for websites (E-215, E-219): the panel server and
     * website servers, not observed or application servers.
     *
     * @param  Builder<self>  $query
     */
    public function scopeManaged(Builder $query): void
    {
        $query->where('mode', self::MODE_MANAGED);
    }

    /**
     * Whether a script may run on this server: on an observed server only
     * those of ServerScript::runsWhenObserved (E-215), on an application
     * server only those of ServerScript::runsOnApplication (E-219).
     */
    public function allows(ServerScript $script): bool
    {
        return match (true) {
            $this->observed() => $script->runsWhenObserved(),
            $this->application() => $script->runsOnApplication(),
            default => ! $script->forApps(),
        };
    }

    /**
     * The error of a task the server's kind does not allow.
     */
    public function refusal(): string
    {
        return match (true) {
            $this->application() => 'application_server',
            $this->observed() => 'observed_server',
            default => 'not_an_application_server',
        };
    }

    /**
     * Mailcow is known on this observed server (E-189): the installer
     * found it, and mailcow-update-check has answered once.
     */
    public function hasMailcow(): bool
    {
        return $this->observed() && is_array($this->app_updates) && ($this->app_updates['app'] ?? null) === 'mailcow';
    }

    /**
     * "online", "offline" or "unknown" (E-075). Online means the last check
     * succeeded and is recent; the check runs once a minute, so three
     * minutes leave room for a slow run.
     */
    public function onlineState(): string
    {
        if ($this->checked_at === null) {
            return 'unknown';
        }

        $recent = $this->last_seen_at !== null
            && $this->last_seen_at->greaterThanOrEqualTo(now()->subMinutes(self::ONLINE_MINUTES));

        return $this->check_error === null && $recent ? 'online' : 'offline';
    }

    /**
     * Update state for the hints (E-076): "reboot" if the server must be
     * restarted, "security" or "pending" if updates wait, "current", or
     * "unknown" before the first check.
     */
    public function updateState(): string
    {
        if ($this->rebootRequired()) {
            return 'reboot';
        }

        if ($this->updates === null) {
            return 'unknown';
        }

        return match (true) {
            $this->updates['security'] > 0 => 'security',
            $this->updates['pending'] > 0 => 'pending',
            default => 'current',
        };
    }

    /**
     * Whether the server must be restarted. The minutely status check and the
     * hourly update check test the same thing; the newer one decides, so the
     * hint disappears within a minute after a restart.
     */
    public function rebootRequired(): bool
    {
        $fromStatus = (bool) $this->reboot_required;
        $fromUpdates = (bool) ($this->updates['reboot']['required'] ?? false);

        // Both from the same run, or no usable status: either one counts.
        if ($this->checked_at === null || $this->check_error !== null || $this->updates_checked_at === null
            || $this->checked_at->diffInSeconds($this->updates_checked_at, true) < 120) {
            return $fromStatus || $fromUpdates;
        }

        return $this->checked_at->greaterThan($this->updates_checked_at) ? $fromStatus : $fromUpdates;
    }

    /**
     * Whether the panel itself runs on this server (E-192). The installer
     * marks it with owpanel:add-server --panel; there is at most one.
     */
    public function hostsPanel(): bool
    {
        return (bool) $this->hosts_panel;
    }

    /**
     * Whether the server scripts differ from the panel's version (E-167).
     * Unknown (null) counts as current: older scripts and checkouts do not
     * report a version.
     */
    public function scriptsOutdated(): bool
    {
        return $this->scripts_version !== null && $this->scripts_version !== PanelRelease::installed();
    }

    /**
     * Where the gateway reaches this server's backend (E-195): itself on
     * the panel server, otherwise the address the panel connects to, which
     * is the private one in a multi-server setup (E-161).
     */
    public function backendAddress(): string
    {
        return $this->hostsPanel() ? '127.0.0.1' : (string) $this->host;
    }

    /**
     * The websites whose gateway runs on this server (E-195): all of them on
     * the panel server, none on other servers. Without a known panel server
     * each server is its own gateway.
     *
     * @return Builder<Site>|HasMany<Site, $this>|null
     */
    public function gatewaySites(): mixed
    {
        $panel = self::panelHost();

        return match (true) {
            $panel === null => $this->sites(),
            $panel->is($this) => Site::query(),
            default => null,
        };
    }

    /**
     * The name of this server's backend at the gateway: its id, lowercase.
     */
    public function backendId(): string
    {
        return strtolower((string) $this->getKey());
    }

    /**
     * The server the panel runs on, if it is in the list (E-099).
     */
    public static function panelHost(): ?self
    {
        return self::query()->where('hosts_panel', true)->orderBy('created_at')->first();
    }

    /**
     * Whether a Storage Box is chosen for this server's backups (E-100).
     */
    public function backupConfigured(): bool
    {
        return $this->backup_box_id !== null;
    }

    /**
     * Backups run: a box is chosen and the server is connected to it.
     */
    public function backupActive(): bool
    {
        return $this->backupConfigured() && (bool) $this->backup_ready;
    }

    /**
     * Retention of the scheduled backups of this server.
     *
     * @return array{hourly: int, daily: int, weekly: int, monthly: int}
     */
    /**
     * The start of the backup slot that is due now, in UTC, or null before
     * today's backup time when backups run daily (E-103). Slots repeat
     * every backup_interval hours from backup_time on, across midnight.
     */
    public function backupSlot(?CarbonInterface $now = null): ?CarbonInterface
    {
        $local = ($now ?? now())->copy()->setTimezone((string) config('owpanel.timezone'));
        $start = $local->copy()->setTimeFromTimeString((string) $this->backup_time);
        $interval = in_array((int) $this->backup_interval, self::BACKUP_INTERVALS, true) ? (int) $this->backup_interval : 24;

        if ($interval === 24) {
            return $local->lessThan($start) ? null : $start->utc();
        }
        if ($local->lessThan($start)) {
            $start->subDay();
        }
        $steps = intdiv((int) $start->diffInMinutes($local, true), $interval * 60);

        return $start->addHours($steps * $interval)->utc();
    }

    public function backupRetention(): array
    {
        return ['hourly' => $this->backup_interval < 24 ? (int) $this->backup_keep_hourly : 0, 'daily' => (int) $this->backup_keep_daily, 'weekly' => (int) $this->backup_keep_weekly, 'monthly' => (int) $this->backup_keep_monthly];
    }

    public function pendingUpdates(): int
    {
        return (int) ($this->updates['pending'] ?? 0);
    }

    public function securityUpdates(): int
    {
        return (int) ($this->updates['security'] ?? 0);
    }

    /**
     * Readable reason why the last check failed.
     */
    public function checkErrorMessage(): ?string
    {
        if ($this->check_error === null) {
            return null;
        }

        return Lang::has('tasks.errors.'.$this->check_error)
            ? __('tasks.errors.'.$this->check_error)
            : __('servers.state.error_unknown', ['code' => $this->check_error]);
    }

    /**
     * Full host name reported by the server, or the panel's name for it.
     *
     * @return Attribute<string, never>
     */
    protected function displayName(): Attribute
    {
        return Attribute::get(fn () => $this->hostname ?: $this->name);
    }

    /**
     * @return HasMany<ServerMetric, $this>
     */
    public function metrics(): HasMany
    {
        return $this->hasMany(ServerMetric::class);
    }

    /**
     * @return HasOne<ServerMetric, $this>
     */
    public function latestMetric(): HasOne
    {
        return $this->hasOne(ServerMetric::class)->latestOfMany('recorded_at');
    }

    /**
     * @return HasMany<ServerTask, $this>
     */
    public function tasks(): HasMany
    {
        return $this->hasMany(ServerTask::class);
    }

    /**
     * The result of backup-setup decides whether websites of this server
     * are backed up (E-096). The public key is shown so it can be found on
     * the Storage Box. When the panel's own server gets connected, the
     * panel backs itself up right away instead of waiting for the night
     * (E-099); this run counts as that day's scheduled one.
     */
    public function backupSetupFinished(ServerTask $task): void
    {
        $ok = $task->status === TaskStatus::Succeeded;
        $wasReady = (bool) $this->backup_ready;
        $key = $task->result['public_key'] ?? null;
        $this->forceFill([
            'backup_ready' => $ok,
            'backup_public_key' => $ok && is_string($key) && preg_match('#^ssh-ed25519 [A-Za-z0-9+/=]+$#', $key) ? $key : $this->backup_public_key,
        ])->save();

        if ($ok && ! $wasReady && $this->hostsPanel()) {
            ServerTask::start($this, ScriptCall::panelBackup(false, $this->backupRetention()), $task->user);
        }
    }

    /**
     * @return HasMany<ServerSnapshot, $this>
     */
    public function snapshots(): HasMany
    {
        return $this->hasMany(ServerSnapshot::class);
    }

    /**
     * @return HasMany<FirewallRule, $this>
     */
    public function firewallRules(): HasMany
    {
        return $this->hasMany(FirewallRule::class);
    }

    /**
     * @return HasMany<Fail2banIgnore, $this>
     */
    public function fail2banIgnores(): HasMany
    {
        return $this->hasMany(Fail2banIgnore::class);
    }

    /**
     * The whole list of own firewall rules for firewall-rules (E-090).
     */
    public function firewallCall(): ScriptCall
    {
        return ScriptCall::firewallRules(
            $this->firewallRules()->orderBy('created_at')->orderBy('id')->get()
                ->flatMap(fn (FirewallRule $rule): array => $rule->lines())->values()->all(),
        );
    }

    /**
     * The whole list of fail2ban exceptions (E-090).
     */
    public function fail2banIgnoreCall(): ScriptCall
    {
        return ScriptCall::fail2banIgnore(
            $this->fail2banIgnores()->orderBy('created_at')->orderBy('id')->pluck('address')->all(),
        );
    }

    /**
     * @return HasMany<Blocklist, $this>
     */
    public function blocklists(): HasMany
    {
        return $this->hasMany(Blocklist::class);
    }

    /**
     * The gateway whose blocklists also apply here (E-209), or null: only
     * when it shares them, and never for the gateway itself.
     */
    public function blocklistSource(): ?self
    {
        if ($this->hostsPanel()) {
            return null;
        }
        $panel = self::panelHost();

        return $panel !== null && $panel->blocklists_shared && ! $panel->is($this) ? $panel : null;
    }

    /**
     * The blocklists that apply on this server: its own, then those of the
     * gateway when it shares them (E-209).
     *
     * @return Collection<int, Blocklist>
     */
    public function effectiveBlocklists(): Collection
    {
        $own = $this->blocklists()->orderBy('created_at')->orderBy('id')->get();
        $source = $this->blocklistSource();
        if ($source === null) {
            return $own;
        }

        return $own->concat($source->blocklists()->orderBy('created_at')->orderBy('id')->get())->values();
    }

    /**
     * All blocklists of the server with their exceptions (E-170): the
     * fail2ban exceptions and the addresses of the panel server, which the
     * lists may never cut off. Includes the gateway's lists when it shares
     * them (E-209); the exceptions stay those of this server.
     */
    public function blocklistCall(): ScriptCall
    {
        $block = [];
        foreach ($this->effectiveBlocklists() as $list) {
            foreach ($list->cachedEntries() as $entry) {
                $block[$entry] = true;
            }
        }
        $block = array_slice(array_keys($block), 0, Blocklist::MAX_ENTRIES_PER_SERVER);

        $allow = $this->fail2banIgnores()->pluck('address')->all();
        $panel = self::panelHost();
        foreach ([$panel?->public_ipv4, $panel?->public_ipv6] as $address) {
            if (is_string($address) && ($normalized = IpNetwork::normalize($address)) !== null) {
                $allow[] = $normalized;
            }
        }
        $allow = array_values(array_unique(array_map(fn (string $address) => IpNetwork::withPrefix($address), $allow)));

        return ScriptCall::serverBlocklist($block, $allow);
    }

    /**
     * @return HasMany<Site, $this>
     */
    public function sites(): HasMany
    {
        return $this->hasMany(Site::class);
    }

    /**
     * PHP versions websites can use on this server (E-172). Before the
     * server has reported them, only the default, which every server has.
     *
     * @return list<string>
     */
    public function phpVersions(): array
    {
        $versions = is_array($this->php_versions) ? array_values(array_intersect(config('owpanel.php_versions'), $this->php_versions)) : [];

        return $versions !== [] ? $versions : [config('owpanel.php_default')];
    }

    /**
     * The version a new website gets on this server.
     */
    public function defaultPhpVersion(): string
    {
        $versions = $this->phpVersions();

        return in_array(config('owpanel.php_default'), $versions, true) ? config('owpanel.php_default') : $versions[0];
    }

    /**
     * The version to ask for when a website is set up here again: its own if
     * this server has it, else none, so site-create keeps or picks one.
     */
    public function phpFor(Site $site): ?string
    {
        return in_array($site->php_version, $this->phpVersions(), true) ? $site->php_version : null;
    }

    /** How long the alerts of a restart from the panel wait (E-232). */
    public const RESTART_QUIET_MINUTES = 15;

    /** How long after a start services may still be coming up (E-232). */
    public const BOOT_GRACE_MINUTES = 10;

    /**
     * A restart from the panel is under way: the server being away, its
     * services and containers starting and the restart itself are expected
     * (E-232).
     */
    public function restartPlanned(): bool
    {
        return $this->restart_planned_until !== null && $this->restart_planned_until->isFuture();
    }

    /**
     * The server started only minutes ago, from the panel or not: services
     * and containers may still be starting (E-232).
     */
    public function starting(): bool
    {
        return $this->booted_at !== null && $this->booted_at->greaterThan(now()->subMinutes(self::BOOT_GRACE_MINUTES));
    }

    /**
     * Running and counted containers on an application server: containers
     * of apps stopped on purpose leave the count while they do not run, as
     * in the app list (E-246, E-248). Null without Docker.
     *
     * @return array{0: int, 1: int}|null
     */
    public function dockerCount(): ?array
    {
        if (! is_array($this->docker)) {
            return null;
        }
        $stopped = 0;
        foreach (DockerApp::where('server_id', $this->getKey())->get(['services', 'stopped_services']) as $app) {
            $purpose = is_array($app->stopped_services) ? $app->stopped_services : [];
            foreach (is_array($app->services) ? $app->services : [] as $service) {
                if (in_array($service['service'] ?? null, $purpose, true) && ($service['state'] ?? '') !== 'running') {
                    $stopped++;
                }
            }
        }
        $running = (int) ($this->docker['running'] ?? 0);

        return [$running, max($running, (int) ($this->docker['containers'] ?? 0) - $stopped)];
    }
}
