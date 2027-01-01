<?php

namespace App\Models;

use App\Apps\AppDomains;
use App\Enums\ServerScript;
use App\Enums\TaskStatus;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\HtmlString;

/**
 * A Docker app (E-222), called DockerApp so it is not mistaken for the
 * application itself (App, $app): the Compose project owpanel-<name> in
 * /srv/owpanel/apps/<name>/ on one application server (E-219). Only
 * administrators see and change apps.
 *
 * @property string $id
 * @property string $server_id
 * @property string $name
 * @property string $compose
 * @property string|null $env
 * @property string $status
 * @property string|null $error
 * @property list<array{service: string, state: string, health: string, image: string, exit_code: int, started_at: string|null}>|null $services
 * @property list<string>|null $stopped_services
 * @property list<array{service: string, image: string, state: string}>|null $images
 * @property Carbon|null $images_checked_at
 */
class DockerApp extends Model
{
    use HasFactory, HasUlids;

    protected $table = 'apps';

    public const STATUS_DEPLOYING = 'deploying';

    public const STATUS_RUNNING = 'running';

    public const STATUS_STOPPED = 'stopped';

    /** A service name as app-control accepts it (E-229). */
    public const SERVICE_PATTERN = '/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,62}$/';

    public const STATUS_FAILED = 'failed';

    public const STATUS_REMOVING = 'removing';

    /** What app-images says about an image (E-237). */
    public const IMAGE_STATES = ['current', 'update', 'pinned', 'unknown'];

    /** Hours between two checks of the images, to choose from (E-237, E-255). */
    // Daily, weekly, monthly (30 days); shorter ones were dropped (E-260).
    public const IMAGE_INTERVALS = [24, 168, 720];

    public const DEFAULT_IMAGE_INTERVAL = 24;

    /** Hour of automatic updates in the panel's time zone (E-255). */
    public const DEFAULT_UPDATE_HOUR = 4;

    /** By hand; automatically new builds and fixes; automatically all (E-255). */
    public const UPDATE_MANUAL = 'manual';

    public const UPDATE_SAFE = 'safe';

    // Automatic means rebuilds and bug fixes; the rest by hand (E-260).
    public const UPDATE_MODES = [self::UPDATE_MANUAL, self::UPDATE_SAFE];

    /** What a newer image changes, from small to large (E-255). */
    public const CHANGE_REBUILD = 'rebuild';

    public const CHANGE_PATCH = 'patch';

    public const CHANGE_MINOR = 'minor';

    public const CHANGE_MAJOR = 'major';

    /** The tag points to an older version than the one that runs. */
    public const CHANGE_OLDER = 'older';

    public const CHANGE_UNKNOWN = 'unknown';

    public const CHANGES = [self::CHANGE_REBUILD, self::CHANGE_PATCH, self::CHANGE_MINOR, self::CHANGE_MAJOR, self::CHANGE_OLDER, self::CHANGE_UNKNOWN];

    /**
     * What an automatic update takes over (E-260). Images without a version,
     * mostly on tags like :latest, are included by choice (E-275).
     */
    public const AUTOMATIC_CHANGES = [self::CHANGE_REBUILD, self::CHANGE_PATCH, self::CHANGE_UNKNOWN];

    /**
     * Lowercase letters, digits and hyphens, 2 to 32 characters, as
     * owp_valid_app_name in server/lib/app.sh.
     */
    public const NAME_PATTERN = '/^(?!.*--)[a-z][a-z0-9-]{0,30}[a-z0-9]$/';

    /** The panel keeps a pasted file up to this size; the script takes 256 KiB for both. */
    public const MAX_COMPOSE_BYTES = 131072;

    public const MAX_ENV_BYTES = 65536;

    /**
     * NAME=value lines, comments and empty lines, as app-deploy checks them.
     */
    public const ENV_LINE_PATTERN = '/^([A-Za-z_][A-Za-z0-9_]{0,127}=.*|\s*#.*|\s*)$/';

    protected $hidden = ['env'];

    protected function casts(): array
    {
        return [
            // Secrets of the app (E-222), encrypted with APP_KEY.
            'env' => 'encrypted',
            'services' => 'array',
            'stopped_services' => 'array',
            'images' => 'array',
            'images_checked_at' => 'datetime',
            'update_mode' => 'string',
            'checked_at' => 'datetime',
            'backup_stop' => 'boolean',
            'backup_enabled' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Server, $this>
     */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /**
     * @return HasMany<ServerTask, $this>
     */
    public function tasks(): HasMany
    {
        return $this->hasMany(ServerTask::class, 'app_id');
    }

    /**
     * Its domains through the gateway (E-227).
     *
     * @return HasMany<AppDomain, $this>
     */
    public function domains(): HasMany
    {
        return $this->hasMany(AppDomain::class, 'app_id')->orderBy('domain');
    }

    /**
     * Whether a task of the app is still open; actions wait until it ends.
     */
    public function busy(): bool
    {
        return $this->tasks()->whereIn('status', [TaskStatus::Pending->value, TaskStatus::Running->value])->exists();
    }

    /**
     * What the server takes on stdin for app-deploy: the file and the
     * variables as they are when the task runs.
     */
    public function deployInput(): string
    {
        // The ports of its domains on 127.0.0.1 (E-227); a domain being removed no longer.
        $ports = $this->domains()->where('status', '!=', AppDomain::STATUS_REMOVING)->get()
            ->map(fn (AppDomain $domain): array => ['service' => $domain->service, 'port' => $domain->port, 'host_port' => $domain->host_port])
            ->values()->all();

        return json_encode(['compose' => $this->compose, 'env' => (string) $this->env, 'ports' => $ports], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * How many variables the app has, without showing them.
     */
    public function variableCount(): int
    {
        return count(array_filter(preg_split('/\R/', (string) $this->env) ?: [], fn (string $line): bool => preg_match('/^[A-Za-z_][A-Za-z0-9_]*=/', $line) === 1));
    }

    /**
     * Since when the app runs: the start of its longest running container,
     * null while none runs.
     */
    public function runningSince(): ?Carbon
    {
        $starts = array_filter(array_map(
            fn (array $service): ?string => $service['state'] === 'running' ? ($service['started_at'] ?? null) : null,
            is_array($this->services) ? $this->services : [],
        ));

        return $starts === [] ? null : Carbon::parse(min($starts));
    }

    /**
     * How long since $since, as hours, minutes and seconds, with days in
     * front once it is longer: "03:04:05", "2 T 03:04:05".
     */
    public static function uptime(Carbon $since, ?Carbon $now = null): string
    {
        $seconds = max(0, (int) $since->diffInSeconds($now ?? now(), true));
        $time = sprintf('%02d:%02d:%02d', intdiv($seconds % 86400, 3600), intdiv($seconds % 3600, 60), $seconds % 60);
        $days = intdiv($seconds, 86400);

        return $days > 0 ? __('apps.uptime_days', ['days' => $days, 'time' => $time]) : $time;
    }

    /**
     * The colour of "x of y" in "x of y containers running": green when all
     * run, orange when some, red when none.
     */
    public static function runningClass(int $running, int $total): string
    {
        return match (true) {
            $total === 0 => 'text-secondary',
            $running >= $total => 'text-success',
            $running > 0 => 'text-warning',
            default => 'text-danger',
        };
    }

    /**
     * "x of y" with both numbers in their colour and "of" in the normal
     * text colour (E-229).
     */
    public static function runningText(int $running, int $total): HtmlString
    {
        $class = self::runningClass($running, $total);
        $number = fn (int $value): string => '<span class="'.$class.'">'.$value.'</span>';

        $text = e(__('apps.show.count', ['running' => '@R@', 'total' => '@T@']));

        return new HtmlString(str_replace(['@R@', '@T@'], [$number($running), $number($total)], $text));
    }

    /**
     * Running containers out of all, e.g. [1, 2].
     *
     * @return array{0: int, 1: int}
     */
    public function runningCount(): array
    {
        $services = is_array($this->services) ? $this->services : [];
        // Containers stopped on purpose leave the count while they do not
        // run, such as services started only when needed (E-246).
        $stopped = is_array($this->stopped_services) ? $this->stopped_services : [];
        $counted = array_filter($services, fn (array $service): bool => $service['state'] === 'running' || ! in_array($service['service'], $stopped, true));

        return [count(array_filter($counted, fn (array $service): bool => $service['state'] === 'running')), count($counted)];
    }

    /**
     * Whether every container is stopped on purpose: the list then says
     * "stopped" instead of "0 of 0" (E-246).
     */
    public function stoppedOnPurpose(): bool
    {
        $services = is_array($this->services) ? $this->services : [];

        return $services !== [] && $this->runningCount()[1] === 0;
    }

    /**
     * Follows the outcome of its scripts.
     */
    public function taskFinished(ServerTask $task): void
    {
        $succeeded = $task->status === TaskStatus::Succeeded;
        $result = is_array($task->result) ? $task->result : [];

        if ($task->script === ServerScript::AppControl && in_array('remove', (array) $task->arguments, true)) {
            if ($succeeded) {
                foreach ($this->domains as $domain) {
                    app(AppDomains::class)->removeOwnedDns($domain, $task->user);
                }
                $this->delete();
            } else {
                $this->forceFill(['status' => self::STATUS_FAILED, 'error' => $task->error])->save();
            }

            return;
        }

        if (in_array($task->script, [ServerScript::AppBackend, ServerScript::GatewaySite], true)) {
            $this->domainTaskFinished($task, $succeeded);

            return;
        }
        if ($task->script === ServerScript::AppImages) {
            $images = $succeeded ? self::parseImages($result['apps'][0]['images'] ?? null) : null;
            if ($images !== null) {
                $this->forceFill(['images' => $images, 'images_checked_at' => now()])->save();
            }

            return;
        }
        // An update pulled every image (E-237); a failed one changed nothing
        // that stays, the previous images run again.
        if ($task->script === ServerScript::AppUpdate) {
            $services = $succeeded ? self::parseServices($result['services'] ?? null) : null;
            if ($succeeded) {
                // Only some services (E-275); others with the same image follow.
                $chosen = self::updatedServices($task);
                $this->forceFill([
                    // The newer version runs now (E-255).
                    'images' => array_map(fn (array $image): array => $image['state'] === 'update' && ($chosen === null || in_array($image['service'], $chosen, true))
                        ? [...$image, 'state' => 'current', 'version' => (string) ($image['latest'] ?? '') !== '' ? $image['latest'] : ($image['version'] ?? ''), 'latest' => '', 'digest' => '']
                        : $image, (array) $this->images),
                    'images_checked_at' => now(),
                    ...($services !== null && $services !== [] ? ['services' => $services, 'checked_at' => now(), 'status' => self::statusOf($services)] : []),
                ])->save();
            }

            return;
        }
        // Backups and restores start the app again themselves (E-233): their
        // result only brings the state of the containers; a failed backup
        // does not make the app failed, its message says so.
        if (in_array($task->script, [ServerScript::AppBackup, ServerScript::AppRestore], true)) {
            $services = self::parseServices($result['services'] ?? null);
            if ($services !== null && $services !== []) {
                $this->forceFill(['services' => $services, 'checked_at' => now(), 'status' => self::statusOf($services)])->save();
            }

            return;
        }
        if (! in_array($task->script, [ServerScript::AppDeploy, ServerScript::AppControl, ServerScript::AppStatus], true)) {
            return;
        }
        if ($task->script === ServerScript::AppDeploy) {
            // Domains wait for the ports: being removed, they go now; a
            // failed run leaves new and leaving ones failed (E-227).
            if ($succeeded) {
                // Perhaps other images now: the next check looks at once (E-237).
                $this->images_checked_at = null;
                foreach ($this->domains()->where('status', AppDomain::STATUS_REMOVING)->get() as $domain) {
                    app(AppDomains::class)->removeOwnedDns($domain, $task->user);
                    $domain->delete();
                }
            } else {
                $this->domains()->whereIn('status', [AppDomain::STATUS_PENDING, AppDomain::STATUS_REMOVING])
                    ->update(['status' => AppDomain::STATUS_FAILED, 'error' => $task->error]);
            }
        }
        if ($task->script === ServerScript::AppStatus) {
            $result = ['services' => $result['apps'][0]['services'] ?? null];
        }
        $services = self::parseServices($result['services'] ?? null);

        $this->forceFill([
            'services' => $services ?? $this->services,
            'stopped_services' => $this->stoppedAfter($task, $succeeded, $services),
            'checked_at' => $services !== null ? now() : $this->checked_at,
            'status' => match (true) {
                ! $succeeded && $task->script !== ServerScript::AppStatus => self::STATUS_FAILED,
                $services !== null => self::statusOf($services),
                default => $this->status,
            },
            'error' => $succeeded ? null : $task->error,
        ])->save();
    }

    /**
     * The services stopped on purpose after a task (E-230): stopping one
     * adds it, stopping the app adds all; starting or restarting one takes
     * it out, starting, restarting or deploying the app clears the list.
     *
     * @param  list<array{service: string}>|null  $services
     * @return list<string>
     */
    private function stoppedAfter(ServerTask $task, bool $succeeded, ?array $services): array
    {
        $stopped = is_array($this->stopped_services) ? $this->stopped_services : [];
        if (! $succeeded || ! in_array($task->script, [ServerScript::AppControl, ServerScript::AppDeploy], true)) {
            return $stopped;
        }
        // Set up without starting: all stopped on purpose (E-246).
        if ($task->script === ServerScript::AppDeploy) {
            return in_array('--no-start', (array) $task->arguments, true) ? array_column($services ?? (array) $this->services, 'service') : [];
        }
        $arguments = array_values((array) $task->arguments);
        $value = fn (string $flag): ?string => ($index = array_search($flag, $arguments, true)) === false ? null : ($arguments[$index + 1] ?? null);
        $action = $value('--action');
        $service = $value('--service');

        return match (true) {
            $service !== null && $action === 'stop' => array_values(array_unique([...$stopped, $service])),
            $service !== null => array_values(array_diff($stopped, [$service])),
            $action === 'stop' => array_column($services ?? (array) $this->services, 'service'),
            default => [],
        };
    }

    /**
     * Services that should run and do not, or are unhealthy (E-230);
     * those stopped on purpose do not count.
     *
     * @return list<string>
     */
    public function servicesDown(): array
    {
        $stopped = is_array($this->stopped_services) ? $this->stopped_services : [];
        $down = [];
        foreach (is_array($this->services) ? $this->services : [] as $service) {
            if (in_array($service['service'], $stopped, true)) {
                continue;
            }
            if ($service['state'] !== 'running' || $service['health'] === 'unhealthy') {
                $down[] = $service['service'];
            }
        }

        return $down;
    }

    /**
     * Backend and gateway of a domain (E-227): the gateway's answer says
     * whether a certificate covers it.
     */
    private function domainTaskFinished(ServerTask $task, bool $succeeded): void
    {
        $arguments = (array) $task->arguments;
        $flag = $task->script === ServerScript::GatewaySite ? '--user' : '--key';
        $index = array_search($flag, $arguments, true);
        $domain = $index !== false ? AppDomain::findByKey((string) ($arguments[$index + 1] ?? '')) : null;
        if ($domain === null || $domain->app_id !== $this->getKey()) {
            return;
        }
        $removing = in_array('--remove', $arguments, true);

        if (! $succeeded) {
            $domain->forceFill(['status' => AppDomain::STATUS_FAILED, 'error' => $task->error])->save();

            return;
        }
        if ($task->script === ServerScript::GatewaySite && ! $removing) {
            $result = is_array($task->result) ? $task->result : [];
            // A Unix time, as for websites.
            $expires = $result['certificate_expires'] ?? null;
            $tls = ($result['tls'] ?? false) === true;
            $asked = in_array('--tls', $arguments, true);
            $domain->forceFill([
                'status' => AppDomain::STATUS_ACTIVE,
                // Let's Encrypt refused although DNS pointed here.
                'error' => $asked && ! $tls ? 'certificate_refused' : null,
                'tls' => $tls,
                'certificate_expires_at' => is_int($expires) && $expires > 0 ? Carbon::createFromTimestamp($expires) : null,
            ])->save();
            // Over HTTP first; the certificate once DNS points to the gateway.
            if (! $asked && ! $tls && $domain->want_tls) {
                app(AppDomains::class)->requestCertificate($domain, $task->user);
            }
        }
    }

    /**
     * The state of the app from its services: running while one runs,
     * stopped once none does.
     *
     * @param  list<array{service: string, state: string, health: string, image: string, exit_code: int, started_at: string|null}>  $services
     */
    public static function statusOf(array $services): string
    {
        foreach ($services as $service) {
            if ($service['state'] === 'running') {
                return self::STATUS_RUNNING;
            }
        }

        return self::STATUS_STOPPED;
    }

    /**
     * The services as a script reports them, checked; null if unusable.
     *
     * @return list<array{service: string, container: string, state: string, health: string, image: string, exit_code: int, started_at: string|null}>|null
     */
    public static function parseServices(mixed $value): ?array
    {
        if (! is_array($value) || ! array_is_list($value) || count($value) > 100) {
            return null;
        }
        $services = [];
        foreach ($value as $service) {
            if (! is_array($service)) {
                return null;
            }
            $text = fn (string $key, int $max): string => is_string($service[$key] ?? null) && mb_strlen($service[$key]) <= $max && ! preg_match('/[\x00-\x1f\x7f]/', $service[$key]) ? $service[$key] : '';
            $name = $text('service', 64);
            if ($name === '') {
                return null;
            }
            $services[] = [
                'service' => $name,
                // The name of the container, own with container_name (E-245).
                'container' => preg_match(self::SERVICE_PATTERN, $text('container', 64)) ? $text('container', 64) : '',
                'state' => $text('state', 32),
                'health' => $text('health', 32),
                'image' => $text('image', 255),
                'exit_code' => is_int($service['exit_code'] ?? null) ? $service['exit_code'] : 0,
                // Since when it runs, in UTC (E-223).
                'started_at' => is_string($service['started_at'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $service['started_at']) ? $service['started_at'] : null,
            ];
        }

        return $services;
    }

    /**
     * The answer of app-images for one app (E-237), checked; null if it is
     * not one.
     *
     * @return list<array{service: string, image: string, state: string}>|null
     */
    public static function parseImages(mixed $value): ?array
    {
        if (! is_array($value) || ! array_is_list($value) || count($value) > 100) {
            return null;
        }
        $images = [];
        foreach ($value as $image) {
            if (! is_array($image) || ! is_string($image['service'] ?? null) || ! preg_match(self::SERVICE_PATTERN, $image['service'])
                || ! is_string($image['image'] ?? null) || mb_strlen($image['image']) > 255 || preg_match('/[\x00-\x1f\x7f]/', $image['image'])
                || ! in_array($image['state'] ?? null, self::IMAGE_STATES, true)) {
                return null;
            }
            // Version labels and the newer digest (E-255), if the script reports them.
            $label = fn (string $key): string => is_string($image[$key] ?? null) && preg_match('/^[A-Za-z0-9][A-Za-z0-9._+-]{0,63}$/', $image[$key]) ? $image[$key] : '';
            $images[] = [
                'service' => $image['service'],
                'image' => $image['image'],
                'state' => $image['state'],
                'version' => $label('version'),
                'latest' => $image['state'] === 'update' ? $label('latest') : '',
                'digest' => $image['state'] === 'update' && is_string($image['digest'] ?? null) && preg_match('/^sha256:[0-9a-f]{64}$/', $image['digest']) ? $image['digest'] : '',
            ];
        }

        return $images;
    }

    /**
     * What going from one version label to another changes (E-255): the
     * same version is a new build, mostly fixes of the base system; then
     * the first number that differs. Without both labels, or with labels
     * that do not read as versions, unknown.
     */
    public static function changeOf(string $version, string $latest): string
    {
        if ($version === '' || $latest === '') {
            return self::CHANGE_UNKNOWN;
        }
        if ($version === $latest) {
            return self::CHANGE_REBUILD;
        }
        $parse = fn (string $label): ?array => preg_match('/^v?(\d+)(?:\.(\d+))?(?:\.(\d+))?/i', $label, $match)
            ? [(int) $match[1], (int) ($match[2] ?? 0), (int) ($match[3] ?? 0)] : null;
        $from = $parse($version);
        $to = $parse($latest);
        if ($from === null || $to === null) {
            return self::CHANGE_UNKNOWN;
        }
        if ($to < $from) {
            return self::CHANGE_OLDER;
        }

        return match (true) {
            $to[0] !== $from[0] => self::CHANGE_MAJOR,
            $to[1] !== $from[1] => self::CHANGE_MINOR,
            default => self::CHANGE_PATCH,
        };
    }

    /**
     * The largest change among the newer images, null without one; of some
     * services or of all.
     *
     * @param  list<string>|null  $services
     */
    public function updateChange(?array $services = null): ?string
    {
        $largest = null;
        foreach (is_array($this->images) ? $this->images : [] as $image) {
            if (($image['state'] ?? '') !== 'update' || ($services !== null && ! in_array($image['service'], $services, true))) {
                continue;
            }
            $change = self::changeOf((string) ($image['version'] ?? ''), (string) ($image['latest'] ?? ''));
            if ($largest === null || array_search($change, self::CHANGES, true) > array_search($largest, self::CHANGES, true)) {
                $largest = $change;
            }
        }

        return $largest;
    }

    /**
     * The change one service's newer image brings, null without one.
     */
    public function imageChange(string $service): ?string
    {
        foreach (is_array($this->images) ? $this->images : [] as $image) {
            if ($image['service'] === $service && ($image['state'] ?? '') === 'update') {
                return self::changeOf((string) ($image['version'] ?? ''), (string) ($image['latest'] ?? ''));
            }
        }

        return null;
    }

    /**
     * The services whose newer image the project installs by itself
     * (E-255), each for itself: one that waits for the hand does not hold up
     * the others (E-275).
     *
     * @return list<string>
     */
    public function automaticUpdates(): array
    {
        return $this->update_mode === self::UPDATE_SAFE ? array_values(array_filter(
            $this->imageUpdates(),
            fn (string $service): bool => in_array($this->imageChange($service), self::AUTOMATIC_CHANGES, true),
        )) : [];
    }

    /**
     * Whether the automatic update already tried these images; it does so
     * only once (E-255).
     */
    public function automaticTried(): bool
    {
        return $this->auto_update_tried === $this->updateSignature();
    }

    /**
     * The services whose newer image waits for the administrator: not one
     * for the automatic update, or one it failed with.
     *
     * @return list<string>
     */
    public function waitingUpdates(): array
    {
        $automatic = $this->automaticUpdates();

        return $automatic !== [] && $this->automaticTried() && ! $this->busy()
            ? $this->imageUpdates()
            : array_values(array_diff($this->imageUpdates(), $automatic));
    }

    /**
     * Why a newer image is not installed yet: "manual", "change", "failed"
     * or "scheduled" (lang apps.updates.reasons).
     */
    public function updateReason(string $service): string
    {
        return match (true) {
            $this->update_mode !== self::UPDATE_SAFE => 'manual',
            ! in_array($service, $this->automaticUpdates(), true) => 'change',
            $this->automaticTried() && ! $this->busy() => 'failed',
            default => 'scheduled',
        };
    }

    /**
     * The services an app-update was for and those that got a new image with
     * them; null for an update of all.
     *
     * @return list<string>|null
     */
    private static function updatedServices(ServerTask $task): ?array
    {
        $arguments = array_values((array) $task->arguments);
        $services = [];
        foreach ($arguments as $i => $argument) {
            if ($argument === '--service' && is_string($arguments[$i + 1] ?? null)) {
                $services[] = $arguments[$i + 1];
            }
        }
        $updated = is_array($task->result) && is_array($task->result['updated'] ?? null) ? array_filter($task->result['updated'], 'is_string') : [];

        return $services === [] ? null : array_values(array_unique([...$services, ...$updated]));
    }

    /**
     * The services with their versions, e.g. "server 5.10.2, db 11.4" (E-255).
     */
    public function versionSummary(): string
    {
        return implode(', ', array_map(
            fn (array $image): string => trim($image['service'].' '.($image['version'] ?? '')),
            is_array($this->images) ? $this->images : [],
        ));
    }

    /**
     * Which newer images wait for the automatic update, as one value: it
     * tries the same images only once (E-255).
     */
    public function updateSignature(): string
    {
        $waiting = array_values(array_map(
            fn (array $image): string => $image['service'].'|'.$image['image'].'|'.($image['digest'] ?? '').'|'.($image['latest'] ?? ''),
            array_filter(is_array($this->images) ? $this->images : [], fn (array $image): bool => in_array($image['service'], $this->automaticUpdates(), true)),
        ));

        return hash('sha256', implode("\n", $waiting));
    }

    /**
     * Hours between two checks of the images (E-255), for all application
     * servers.
     */
    public static function imageIntervalHours(): int
    {
        $hours = (int) Setting::get(Setting::APP_IMAGE_INTERVAL);

        return in_array($hours, self::IMAGE_INTERVALS, true) ? $hours : self::DEFAULT_IMAGE_INTERVAL;
    }

    /**
     * Hour of automatic updates in the panel's time zone (E-255).
     */
    public static function updateHour(): int
    {
        $hour = Setting::get(Setting::APP_UPDATE_HOUR);

        return is_string($hour) && preg_match('/^\d{1,2}$/', $hour) && (int) $hour <= 23 ? (int) $hour : self::DEFAULT_UPDATE_HOUR;
    }

    /**
     * The services with a newer image in the registry (E-237).
     *
     * @return list<string>
     */
    public function imageUpdates(): array
    {
        return array_values(array_map(
            fn (array $image): string => $image['service'],
            array_filter(is_array($this->images) ? $this->images : [], fn (array $image): bool => $image['state'] === 'update'),
        ));
    }

    /**
     * The state of the image of one service, null before the first check.
     */
    public function imageState(string $service): ?string
    {
        foreach (is_array($this->images) ? $this->images : [] as $image) {
            if ($image['service'] === $service) {
                return $image['state'];
            }
        }

        return null;
    }

    /**
     * How a container is named on the page (E-245): its own name from
     * container_name, otherwise the service. The name Docker Compose gives
     * by itself (owpanel-<app>-<service>-<n>) says nothing more.
     *
     * @param  array{service: string, container?: string}  $service
     */
    public function serviceLabel(array $service): string
    {
        $container = (string) ($service['container'] ?? '');
        $generated = '/^'.preg_quote('owpanel-'.$this->name.'-'.$service['service'], '/').'-\d+$/';

        return $container === '' || preg_match($generated, $container) ? $service['service'] : $container;
    }

    /**
     * The label of a service by its name, for lists that only know the
     * service, such as the logs.
     */
    public function serviceLabelOf(string $service): string
    {
        foreach (is_array($this->services) ? $this->services : [] as $entry) {
            if (($entry['service'] ?? null) === $service) {
                return $this->serviceLabel($entry);
            }
        }

        return $service;
    }
}
