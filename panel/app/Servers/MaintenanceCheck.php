<?php

namespace App\Servers;

use App\Apps\ImageUpdate;
use App\Models\AppDomain;
use App\Models\DockerApp;
use App\Models\Server;
use App\Models\Site;
use App\Notify\Events;
use App\Sites\Domain;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Runs server-updates and site-certificates on a server and stores the
 * answers (E-076). Called by owpanel:check-servers about once an hour per
 * server, or at the next minute after "Check now". Like StatusCheck this is
 * not a server task: it only reads.
 */
class MaintenanceCheck
{
    /**
     * Minutes between two checks of the same server.
     */
    public const INTERVAL_MINUTES = 60;

    /** Minutes between two readings of the apps' state (E-245). */
    public const APP_STATUS_MINUTES = 5;

    /** Apps whose containers and images are read. */
    private const APP_STATES = [DockerApp::STATUS_RUNNING, DockerApp::STATUS_STOPPED, DockerApp::STATUS_FAILED];

    private const COMMIT = '/^[0-9a-f]{12}$/';

    private const LATEST = '/^[0-9a-f]{40}$/';

    private const PACKAGE = '/^[a-z0-9][a-z0-9.+-]{0,127}$/';

    private const VERSION = '/^[A-Za-z0-9.+~:-]{0,127}$/';

    public function __construct(private readonly ScriptRunner $runner) {}

    public static function isDue(Server $server): bool
    {
        return $server->updates_checked_at === null
            || $server->updates_checked_at->lessThan(now()->subMinutes(self::INTERVAL_MINUTES));
    }

    public function run(Server $server): void
    {
        $updates = $this->call($server, ScriptCall::serverUpdates());
        $error = is_string($updates) ? $updates : null;
        $parsed = is_array($updates) ? $this->parseUpdates($updates) : null;
        if (is_array($updates) && $parsed === null) {
            $error = 'invalid_result';
        }

        // A newer entry in the update history: packages were installed since
        // the last check (E-104). Not on the first check of a server.
        $previous = $server->updates['runs'][0]['at'] ?? null;
        $newest = $parsed['runs'][0] ?? null;
        $installed = $parsed !== null && is_array($server->updates) && $newest !== null && ($newest['count'] ?? 0) > 0
            && ($previous === null || strcmp((string) $newest['at'], (string) $previous) > 0);

        // Since when updates wait (E-159): kept while some are pending, so
        // updates the night does not install lead to a message after a day.
        if ($parsed !== null) {
            $parsed['pending_since'] = $parsed['pending'] > 0
                ? (($server->updates['pending'] ?? 0) > 0 && is_string($server->updates['pending_since'] ?? null)
                    ? $server->updates['pending_since']
                    : now()->toIso8601String())
                : null;
        }

        $server->forceFill([
            'updates' => $parsed ?? $server->updates,
            'updates_checked_at' => now(),
            'updates_error' => $error,
        ])->save();

        if ($installed) {
            Events::updatesInstalled($server, $newest);
        }

        if ($error !== null) {
            Log::warning('Server update check failed.', ['server' => $server->getKey(), 'error' => $error]);
        }

        // An observed server has no websites or certificates of OWPanel and
        // gets no comparison (E-215); Mailcow is read instead, every
        // time, so an update over SSH shows within the hour (E-267).
        if ($server->observed()) {
            $this->checkMailcow($server);

            return;
        }

        // An application server has no websites or certificates (E-219);
        // the state of its apps is read instead (E-223).
        if ($server->application()) {
            $this->readApps($server);

            return;
        }

        $certificates = $this->call($server, ScriptCall::siteCertificates());
        if (is_array($certificates)) {
            $this->storeCertificates($server, $certificates);
        }

        // Once a day: what the server has that the panel does not know (E-214).
        if (Leftovers::isDue($server) && ! Leftovers::busy($server)) {
            $inventory = $this->call($server, ScriptCall::serverInventory());
            if (is_array($inventory)) {
                Leftovers::store($server, $inventory);
            }
        }
    }

    /**
     * Whether Mailcow on an observed server has an update (E-189). Without
     * Mailcow the server says not_mailcow, which is no error. A failed
     * check keeps the last good state and shows the error.
     *
     * The server compares what is installed with GitHub each time; nothing
     * stored takes part. Also called alone by owpanel:check-servers when the
     * time is empty: after "Check now" and after an update (E-267).
     */
    public function checkMailcow(Server $server): void
    {
        $before = $server->app_updates_checked_at;
        $answer = $this->call($server, ScriptCall::mailcowUpdateCheck());
        if ($answer === 'not_mailcow') {
            $server->forceFill(['app_updates' => null, 'app_updates_checked_at' => now(), 'app_updates_error' => null])->save();

            return;
        }
        $parsed = is_array($answer) ? $this->parseMailcow($answer) : null;
        // Asked again while this check ran, e.g. because an update ended:
        // the answer may be from before, so the next minute checks again.
        $again = $before !== null && Server::whereKey($server->getKey())->whereNull('app_updates_checked_at')->exists();
        $server->forceFill([
            'app_updates' => $parsed ?? $server->app_updates,
            'app_updates_checked_at' => $again ? null : now(),
            'app_updates_error' => $parsed !== null ? null : (is_string($answer) ? $answer : 'invalid_result'),
        ])->save();
    }

    /**
     * @param  array<string, mixed>  $json
     * @return array<string, mixed>|null
     */
    private function parseMailcow(array $json): ?array
    {
        $installed = is_array($json['installed'] ?? null) ? $json['installed'] : [];
        $dir = $json['dir'] ?? null;
        $branch = $json['branch'] ?? null;
        $commit = $installed['commit'] ?? null;
        $latest = $json['latest'] ?? null;
        if (! is_string($dir) || ! preg_match('#^/[A-Za-z0-9._/-]{1,200}$#', $dir) || str_contains($dir, '..')
            || ! is_string($branch) || ! preg_match('/^[A-Za-z0-9._-]{1,64}$/', $branch)
            || ! is_string($commit) || ! preg_match(self::COMMIT, $commit)
            || ! is_string($latest) || ! preg_match(self::LATEST, $latest)
            || ! is_bool($json['update'] ?? null)) {
            return null;
        }
        $date = $installed['date'] ?? null;
        $tag = $installed['tag'] ?? null;

        return [
            'app' => 'mailcow',
            'dir' => $dir,
            'branch' => $branch,
            'commit' => $commit,
            'date' => is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? $date : null,
            'tag' => is_string($tag) && preg_match('/^\d{4}-\d{2}[a-z]?$/', $tag) ? $tag : null,
            'latest' => $latest,
            'update' => $json['update'],
        ];
    }

    /**
     * @return array<string, mixed>|string The JSON answer, or an error code.
     */
    private function call(Server $server, ScriptCall $call): array|string
    {
        try {
            $result = $this->runner->run($server, $call, static function (): void {});
        } catch (ServerConnectionException $e) {
            return $e->errorCode;
        }

        if (! $result->succeeded()) {
            $error = $result->error() ?? 'invalid_result';

            return preg_match('/^[a-z0-9_]{1,50}$/', $error) ? $error : 'invalid_result';
        }

        return $result->json ?? 'invalid_result';
    }

    /**
     * Keeps only what has the expected shape; the server is not trusted.
     *
     * @param  array<string, mixed>  $json
     * @return array<string, mixed>|null
     */
    private function parseUpdates(array $json): ?array
    {
        $count = fn (mixed $value) => is_int($value) && $value >= 0 ? $value : null;
        $time = fn (mixed $value) => is_int($value) && $value > 0 ? $value : null;
        $text = fn (mixed $value, string $pattern) => is_string($value) && preg_match($pattern, $value) ? $value : null;

        $pending = $count($json['pending'] ?? null);
        $security = $count($json['security'] ?? null);
        if ($pending === null || $security === null || ! is_array($json['packages'] ?? null) || ! is_array($json['runs'] ?? null)) {
            return null;
        }

        $packages = [];
        foreach (array_slice($json['packages'], 0, 200) as $package) {
            $name = $text($package['name'] ?? null, self::PACKAGE);
            $to = $text($package['to'] ?? null, self::VERSION);
            if ($name === null || $to === null) {
                continue;
            }
            $packages[] = [
                'name' => $name,
                'from' => $text($package['from'] ?? null, self::VERSION) ?? '',
                'to' => $to,
                'security' => ($package['security'] ?? false) === true,
            ];
        }

        $runs = [];
        foreach (array_slice($json['runs'], 0, 10) as $run) {
            $at = $time($run['at'] ?? null);
            $kind = in_array($run['kind'] ?? null, ['automatic', 'manual'], true) ? $run['kind'] : null;
            if ($at === null || $kind === null) {
                continue;
            }
            $runs[] = [
                'at' => $at,
                'kind' => $kind,
                'count' => $count($run['count'] ?? null) ?? 0,
                'packages' => array_values(array_filter(
                    array_slice(is_array($run['packages'] ?? null) ? $run['packages'] : [], 0, 40),
                    fn ($name) => $text($name, self::PACKAGE) !== null,
                )),
            ];
        }

        $reboot = is_array($json['reboot'] ?? null) ? $json['reboot'] : [];

        return [
            'pending' => $pending,
            'security' => min($security, $pending),
            'packages' => $packages,
            'runs' => $runs,
            'lists_updated' => $time($json['lists_updated'] ?? null),
            'upgraded' => $time($json['upgraded'] ?? null),
            'automatic' => ($json['automatic'] ?? false) === true,
            'reboot' => [
                'required' => ($reboot['required'] ?? false) === true,
                'kernel_running' => $text($reboot['kernel_running'] ?? null, '/^[A-Za-z0-9._+-]{1,64}$/'),
                'kernel_installed' => $text($reboot['kernel_installed'] ?? null, '/^[A-Za-z0-9._+-]{1,64}$/'),
                'packages' => array_values(array_filter(
                    array_slice(is_array($reboot['packages'] ?? null) ? $reboot['packages'] : [], 0, 20),
                    fn ($name) => $text($name, self::PACKAGE) !== null,
                )),
            ],
        ];
    }

    /**
     * Expiry and details per site user; ow10000 is the panel itself.
     *
     * @param  array<string, mixed>  $json
     */
    private function storeCertificates(Server $server, array $json): void
    {
        $expiry = [];
        $details = [];
        foreach (is_array($json['certificates'] ?? null) ? $json['certificates'] : [] as $certificate) {
            $user = $certificate['user'] ?? null;
            $expires = $certificate['expires'] ?? null;
            if (is_string($user) && preg_match('/^(ow[1-5][0-9]{4}|owa2[0-9]{4})$/', $user) && is_int($expires) && $expires > 0) {
                $expiry[$user] = Carbon::createFromTimestamp($expires);
                $details[$user] = $this->certificateDetails($certificate);
            }
        }

        $next = $json['renewal_next'] ?? null;
        $server->forceFill([
            'certificate_renewal' => ($json['renewal_timer'] ?? false) === true,
            'certificate_renewal_next' => is_int($next) && $next > 0 ? Carbon::createFromTimestamp($next) : null,
            'panel_certificate_expires_at' => $expiry['ow10000'] ?? null,
        ])->save();

        // The certificates of the websites live at their gateway (E-195).
        $server->gatewaySites()?->each(function (Site $site) use ($expiry, $details) {
            $site->forceFill([
                'certificate_expires_at' => $expiry[$site->system_user] ?? null,
                'certificate' => $details[$site->system_user] ?? null,
            ])->save();
        });

        // So do those of the domains of Docker apps (E-230); certbot renews
        // them, the panel learns the new date here.
        if (Server::panelHost()?->is($server)) {
            AppDomain::where('tls', true)->where('status', AppDomain::STATUS_ACTIVE)->each(function (AppDomain $domain) use ($expiry) {
                if (isset($expiry[$domain->key()])) {
                    $domain->forceFill(['certificate_expires_at' => $expiry[$domain->key()]])->save();
                }
            });
        }
    }

    /**
     * The details of one certificate as the page shows them (E-207); what
     * does not look right is left out.
     *
     * @param  array<string, mixed>  $certificate
     * @return array{issued: ?int, issuer: ?string, key: ?string, renewal: bool, domains: list<string>}
     */
    private function certificateDetails(array $certificate): array
    {
        $issued = $certificate['issued'] ?? null;
        $text = fn (mixed $value, string $pattern) => is_string($value) && preg_match($pattern, $value) ? $value : null;
        $domains = array_slice(is_array($certificate['domains'] ?? null) ? $certificate['domains'] : [], 0, 20);

        return [
            'issued' => is_int($issued) && $issued > 0 ? $issued : null,
            'issuer' => $text($certificate['issuer'] ?? null, '/^[A-Za-z0-9 ._()-]{1,64}$/'),
            'key' => $text($certificate['key'] ?? null, '/^(ECDSA P-[0-9?]{1,3}|RSA [0-9]{3,5})$/'),
            'renewal' => ($certificate['renewal'] ?? false) === true,
            'domains' => array_values(array_filter($domains, fn ($domain) => is_string($domain) && Domain::isValid($domain))),
        ];
    }

    /**
     * Reads the state of all apps of an application server (app-status),
     * the images once after a deploy (E-275), and once a day compares the
     * directories and Compose projects with the panel (E-214).
     */
    private function readApps(Server $server): void
    {
        $hasApps = DockerApp::where('server_id', $server->getKey())->exists();
        $compare = Leftovers::isDue($server) && ! Leftovers::busy($server);
        if (! $hasApps && ! $compare) {
            return;
        }
        $answer = $this->call($server, ScriptCall::appStatus());
        if (! is_array($answer) || ! is_array($answer['apps'] ?? null)) {
            return;
        }
        if ($compare) {
            Leftovers::storeApps($server, $answer);
        }
        if (! $hasApps) {
            return;
        }
        $this->storeAppStatus($server, $answer);

        // Once after a deploy, which may have brought other images; otherwise
        // only at the set time (E-275). Needs a script of this version.
        if (! $server->scriptsOutdated()) {
            DockerApp::where('server_id', $server->getKey())->whereNull('images_checked_at')
                ->whereIn('status', self::APP_STATES)->pluck('name')
                ->each(fn (string $name) => $this->checkImages($server, $name));
        }
    }

    /**
     * Whether the scheduled look for new images is due (E-275): in the set
     * hour, in the panel's time zone, and a day, a week or 30 days after the
     * last one. Missed, for example because the server was off, it follows
     * at that hour of the next day.
     */
    public static function imagesDue(Server $server): bool
    {
        if (! self::imagesHour($server)) {
            return false;
        }
        $last = $server->images_scheduled_at?->copy()->setTimezone(self::zone());

        return ($last === null || $last->toDateString() <= now()->setTimezone(self::zone())->subDays(self::imageDays())->toDateString())
            && DockerApp::where('server_id', $server->getKey())->exists();
    }

    /**
     * Whether this is the hour of the images on a server that can take it.
     */
    private static function imagesHour(Server $server): bool
    {
        return $server->application() && ! $server->scriptsOutdated()
            && (int) now()->setTimezone(self::zone())->format('G') === DockerApp::updateHour();
    }

    /**
     * When the next scheduled look comes, for the page.
     */
    public static function nextImages(Server $server): Carbon
    {
        $now = now()->setTimezone(self::zone());
        $next = $now->copy()->setTime(DockerApp::updateHour(), 0);
        if ($server->images_scheduled_at !== null) {
            $next = $next->max($server->images_scheduled_at->copy()->setTimezone(self::zone())
                ->addDays(self::imageDays())->setTime(DockerApp::updateHour(), 0));
        }

        return $next->copy()->endOfHour()->isBefore($now) ? $next->addDay() : $next;
    }

    /**
     * Looks for new images at the set time and installs at once what the
     * projects may install by themselves (E-275). An app that is busy, with
     * its backup for example, gets its turn within the same hour.
     */
    public function scheduledImages(Server $server): void
    {
        if (self::imagesDue($server)) {
            // Failed: again tomorrow, not only after a week or a month.
            $server->forceFill(['images_scheduled_at' => $this->checkImages($server) ? now() : now()->subDays(self::imageDays() - 1)])->save();
        }
        if (self::imagesHour($server) && $server->images_scheduled_at !== null
            && $server->images_scheduled_at->greaterThan(now()->subHour())) {
            ImageUpdate::runDue($server->getKey());
        }
    }

    private static function imageDays(): int
    {
        return intdiv(DockerApp::imageIntervalHours(), 24);
    }

    private static function zone(): string
    {
        return (string) config('owpanel.timezone');
    }

    /**
     * Whether the state of the apps should be read between two maintenance
     * checks (E-245): every five minutes, and every half minute while a
     * container is still starting, so "starting" does not stay for an hour.
     */
    public static function appStatusDue(Server $server): bool
    {
        return DockerApp::where('server_id', $server->getKey())
            ->whereIn('status', [DockerApp::STATUS_RUNNING, DockerApp::STATUS_STOPPED, DockerApp::STATUS_FAILED])
            ->get(['checked_at', 'services'])
            ->contains(fn (DockerApp $app): bool => $app->checked_at === null
                || $app->checked_at->lessThan(now()->subMinutes(self::APP_STATUS_MINUTES))
                || ($app->checked_at->lessThan(now()->subSeconds(30)) && collect((array) $app->services)
                    ->contains(fn ($service) => is_array($service) && (($service['health'] ?? '') === 'starting' || ($service['state'] ?? '') === 'restarting'))));
    }

    /**
     * Reads only the state of the apps (app-status), see appStatusDue().
     */
    public function readAppStatus(Server $server): void
    {
        $answer = $this->call($server, ScriptCall::appStatus());
        if (is_array($answer) && is_array($answer['apps'] ?? null)) {
            $this->storeAppStatus($server, $answer);
        }
    }

    /**
     * @param  array<string, mixed>  $answer
     */
    private function storeAppStatus(Server $server, array $answer): void
    {
        $reported = [];
        foreach ($answer['apps'] as $entry) {
            if (is_array($entry) && is_string($entry['name'] ?? null)) {
                $reported[$entry['name']] = $entry;
            }
        }
        DockerApp::where('server_id', $server->getKey())
            ->whereIn('status', [DockerApp::STATUS_RUNNING, DockerApp::STATUS_STOPPED, DockerApp::STATUS_FAILED])
            ->get()
            ->each(function (DockerApp $app) use ($reported): void {
                $services = DockerApp::parseServices($reported[$app->name]['services'] ?? null);
                if ($services === null || ! isset($reported[$app->name])) {
                    return;
                }
                $app->forceFill([
                    'services' => $services,
                    'checked_at' => now(),
                    // A failed task keeps its message until the next action.
                    'status' => $app->status === DockerApp::STATUS_FAILED && $services === [] ? DockerApp::STATUS_FAILED : DockerApp::statusOf($services),
                ])->save();
            });
    }

    /**
     * Whether newer images wait in the registries (app-images, E-237), for
     * all apps of the server or one. An app the answer does not name keeps
     * its last state. Returns false if the check failed.
     */
    private function checkImages(Server $server, ?string $name = null): bool
    {
        $answer = $this->call($server, ScriptCall::appImages($name));
        if (! is_array($answer) || ! is_array($answer['apps'] ?? null)) {
            return false;
        }
        foreach ($answer['apps'] as $entry) {
            if (! is_array($entry) || ! is_string($entry['name'] ?? null)) {
                continue;
            }
            $images = DockerApp::parseImages($entry['images'] ?? null);
            DockerApp::where('server_id', $server->getKey())->where('name', $entry['name'])
                ->whereIn('status', self::APP_STATES)
                ->each(fn (DockerApp $app) => $app->forceFill(['images' => $images ?? $app->images, 'images_checked_at' => now()])->save());
        }

        return true;
    }
}
