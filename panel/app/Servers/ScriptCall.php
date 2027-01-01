<?php

namespace App\Servers;

use App\Enums\ServerScript;
use App\Gateway\SiteAddresses;
use App\Models\CronJob;
use App\Models\Database;
use App\Models\DockerApp;
use App\Models\SftpKey;
use App\Models\Site;
use App\Sites\Domain;
use App\Sites\WebserverRules;
use App\Support\IpNetwork;
use InvalidArgumentException;

/**
 * One call of an approved server script with its parameters.
 *
 * Calls are built through the named constructors, which validate the input
 * for each script (docs/SICHERHEIT.md, "Eingaben"). The scripts validate it
 * once more. The command line escapes every parameter on its own; the panel
 * never passes free-form shell commands.
 */
final readonly class ScriptCall
{
    /** Snapshot name for the newest backup of a website (E-106). */
    public const LATEST = 'latest';

    /** An answer to update.sh (E-216). */
    public const MAILCOW_ANSWER = '/^[\x20-\x7E]{0,200}$/';

    /**
     * @param  list<string>  $arguments
     * @param  string|null  $stdin  Secret input such as a database password. It
     *                              goes to the script's standard input and is
     *                              never stored with the task (E-078).
     * @param  string|null  $stdinFile  File sent to standard input after $stdin,
     *                                  e.g. a dump for db-import (E-082).
     * @param  string|null  $stdoutFile  File that receives standard output, e.g.
     *                                   the dump of db-export. The log and the
     *                                   result line then come from stderr.
     */
    public function __construct(
        public ServerScript $script,
        public array $arguments = [],
        #[\SensitiveParameter] public ?string $stdin = null,
        public ?string $stdinFile = null,
        public ?string $stdoutFile = null,
    ) {
        foreach ($arguments as $argument) {
            if (! is_string($argument) || $argument === '' || strlen($argument) > 255
                || preg_match('/[\x00-\x1f\x7f]/', $argument)) {
                throw new InvalidArgumentException('Invalid script argument.');
            }
        }

        if (! array_is_list($arguments)) {
            throw new InvalidArgumentException('Script arguments must be a list.');
        }
    }

    /**
     * Harmless test script (server/bin/panel-test).
     */
    public static function panelTest(int $steps = 3, bool $fail = false): self
    {
        if ($steps < 1 || $steps > 10) {
            throw new InvalidArgumentException('Steps must be between 1 and 10.');
        }

        return new self(ServerScript::PanelTest, [
            '--steps', (string) $steps,
            ...($fail ? ['--fail'] : []),
        ]);
    }

    /**
     * Reads state and load of the server (server/bin/server-status, E-075).
     */
    public static function serverStatus(): self
    {
        return new self(ServerScript::ServerStatus, []);
    }

    /**
     * Creates a database with its user, or sets a new password
     * (server/bin/db-create, E-078). The password goes on stdin.
     */
    public static function dbCreate(string $name, #[\SensitiveParameter] ?string $password = null): self
    {
        self::assertDatabaseName($name);

        return new self(ServerScript::DbCreate, ['--name', $name], $password === null ? null : $password."\n");
    }

    /**
     * Deletes a database and its user (server/bin/db-delete, E-078).
     */
    public static function dbDelete(string $name): self
    {
        self::assertDatabaseName($name);

        return new self(ServerScript::DbDelete, ['--name', $name]);
    }

    /**
     * Dump of a database into $file, compressed (server/bin/db-export, E-082).
     */
    public static function dbExport(string $name, #[\SensitiveParameter] string $password, string $file): self
    {
        self::assertDatabaseName($name);

        return new self(ServerScript::DbExport, ['--name', $name], $password."\n", stdoutFile: $file);
    }

    /**
     * Imports the dump in $file (server/bin/db-import, E-082).
     */
    public static function dbImport(string $name, #[\SensitiveParameter] string $password, string $file, bool $gzip): self
    {
        self::assertDatabaseName($name);

        return new self(ServerScript::DbImport, $gzip ? ['--name', $name, '--gzip'] : ['--name', $name], $password."\n", stdinFile: $file);
    }

    /**
     * Runs SQL as the database user (server/bin/db-query, E-079). Password
     * and SQL go on stdin; nothing of them reaches the command line.
     */
    public static function dbQuery(string $name, #[\SensitiveParameter] string $password, #[\SensitiveParameter] string $sql, int $maxRows = 1000): self
    {
        self::assertDatabaseName($name);
        if ($maxRows < 1 || $maxRows > 1000) {
            throw new InvalidArgumentException('Rows must be between 1 and 1000.');
        }
        if (str_contains($password, "\n") || trim($sql) === '') {
            throw new InvalidArgumentException('Invalid password or empty SQL.');
        }

        return new self(ServerScript::DbQuery, ['--name', $name, '--max-rows', (string) $maxRows], $password."\n".$sql);
    }

    private static function assertDatabaseName(string $name): void
    {
        if (! Database::isValidName($name)) {
            throw new InvalidArgumentException('Invalid database name.');
        }
    }

    /**
     * State of SSH password login and the SSH keys of login accounts
     * (server/bin/server-ssh, E-155).
     */
    public static function sshStatus(): self
    {
        return new self(ServerScript::ServerSsh, ['--status']);
    }

    /**
     * Allows or forbids password login over SSH for administrators; SFTP
     * customers keep theirs (E-155).
     */
    public static function sshPasswordLogin(bool $allowed): self
    {
        return new self(ServerScript::ServerSsh, ['--password-login', $allowed ? 'on' : 'off']);
    }

    /**
     * Refreshes the package lists or installs all pending updates
     * (server/bin/server-upgrade, E-154).
     */
    /**
     * Downloads, checks and installs a release of the panel on its own
     * server (server/bin/panel-update, E-185). Returns once the installer
     * runs in the background.
     */
    public static function panelUpdate(string $version): self
    {
        return new self(ServerScript::PanelUpdate, ['--version', $version]);
    }

    /**
     * State of the last update of the panel (panel-update --status).
     */
    public static function panelUpdateStatus(): self
    {
        return new self(ServerScript::PanelUpdate, ['--status']);
    }

    /**
     * Loads the archive of the installed release next to it, for the
     * servers of the panel (panel-update --fetch-archive, E-187).
     */
    /**
     * Lets the gateway take every address of the prefix, or no longer
     * (server/bin/gateway-ipv6, E-206).
     */
    public static function gatewayIpv6(?string $prefix): self
    {
        if ($prefix !== null && ! SiteAddresses::validPrefix($prefix)) {
            throw new InvalidArgumentException('Invalid IPv6 prefix.');
        }

        return new self(ServerScript::GatewayIpv6, $prefix === null ? ['--off'] : ['--prefix', $prefix]);
    }

    /**
     * Takes a website server out of OWPanel (E-213), with --backups also
     * deleting all its backups.
     */
    public static function serverDetach(bool $backups): self
    {
        return new self(ServerScript::ServerDetach, $backups ? ['--backups'] : []);
    }

    /**
     * Removes upstream and pinned certificate of a removed server at the
     * gateway (E-213).
     */
    public static function gatewayRemoveBackend(string $backendId): self
    {
        if (preg_match('/^[0-9a-z]{1,40}$/', $backendId) !== 1) {
            throw new InvalidArgumentException('Invalid backend id.');
        }

        return new self(ServerScript::GatewaySite, ['--backend-id', $backendId, '--remove-backend']);
    }

    /**
     * What the websites left on the server, for the daily comparison
     * (E-214). Only reads.
     */
    public static function serverInventory(): self
    {
        return new self(ServerScript::ServerInventory, []);
    }

    /**
     * Whether Mailcow on an observed server has an update (E-189, E-215).
     * Only reads; the server knows its Mailcow directory itself.
     */
    public static function mailcowUpdateCheck(): self
    {
        return new self(ServerScript::MailcowUpdateCheck, []);
    }

    /**
     * Runs Mailcow's update.sh on an observed server, or follows the one
     * that is running (E-216).
     */
    public static function mailcowUpdate(): self
    {
        return new self(ServerScript::MailcowUpdate, ['--run']);
    }

    /**
     * One answer to a question of the running update.sh (E-216): at most
     * 200 printable ASCII characters, empty for Enter. It goes to standard
     * input, so nothing in it is read as an option.
     */
    public static function mailcowAnswer(string $answer): self
    {
        if (preg_match(self::MAILCOW_ANSWER, $answer) !== 1) {
            throw new InvalidArgumentException('Invalid answer.');
        }

        return new self(ServerScript::MailcowUpdate, ['--answer'], $answer."\n");
    }

    /**
     * Ctrl+C in the terminal of the running update or restore (E-276).
     */
    public static function mailcowInterrupt(): self
    {
        return new self(ServerScript::MailcowUpdate, ['--interrupt']);
    }

    /**
     * Backs up Mailcow with its own backup_and_restore.sh into the restic
     * repository of the server (server/bin/mailcow-backup, E-218).
     *
     * @param  array{hourly?: int, daily: int, weekly: int, monthly: int}  $keep
     */
    public static function mailcowBackup(bool $manual, array $keep): self
    {
        foreach ($keep as $value) {
            if ($value < 0 || $value > 999) {
                throw new InvalidArgumentException('Invalid retention.');
            }
        }
        $arguments = $manual ? ['--manual'] : [];
        if (($keep['hourly'] ?? 0) > 0) {
            array_push($arguments, '--keep-hourly', (string) $keep['hourly']);
        }
        array_push($arguments, '--keep-daily', (string) $keep['daily'], '--keep-weekly', (string) $keep['weekly'], '--keep-monthly', (string) $keep['monthly']);

        return new self(ServerScript::MailcowBackup, $arguments);
    }

    /** Lists the Mailcow backups (server/bin/mailcow-backups, E-218). */
    public static function mailcowBackups(): self
    {
        return new self(ServerScript::MailcowBackups, []);
    }

    /**
     * Brings a Mailcow backup back and runs backup_and_restore.sh restore,
     * which asks; answers go through mailcowAnswer (E-218).
     */
    public static function mailcowRestore(string $snapshot): self
    {
        self::assertSnapshot($snapshot);

        return new self(ServerScript::MailcowRestore, ['--snapshot', $snapshot]);
    }

    public static function panelArchiveFetch(): self
    {
        return new self(ServerScript::PanelUpdate, ['--fetch-archive']);
    }

    public static function serverUpgrade(bool $install): self
    {
        return new self(ServerScript::ServerUpgrade, [$install ? '--install' : '--refresh']);
    }

    /**
     * Pending and installed updates, reboot state (server/bin/server-updates, E-076).
     */
    public static function serverUpdates(): self
    {
        return new self(ServerScript::ServerUpdates, []);
    }

    /**
     * Expiry of the certificates on the server (server/bin/site-certificates, E-076).
     */
    public static function siteCertificates(): self
    {
        return new self(ServerScript::SiteCertificates, []);
    }

    /**
     * Restarts the server 15 seconds later (server/bin/server-reboot, E-076).
     */
    public static function serverReboot(): self
    {
        return new self(ServerScript::ServerReboot, []);
    }

    /**
     * Creates the backend part of a website or brings it into shape
     * (server/bin/site-create, E-195): user, files, PHP-FPM and the nginx
     * backend on $listen:8443, reached by the gateway at $gateway. $https
     * says whether visitors use HTTPS (secure session cookies, E-176).
     * $alias keeps the previous domain during a domain change (E-112).
     *
     * @param  array{memory: int, upload: int, time: int, processes: int, errors: bool}|null  $settings
     */
    public static function siteCreate(string $domain, string $user, bool $https, string $listen = '127.0.0.1', string $gateway = '127.0.0.1', bool $existingOnly = false, ?string $php = null, ?array $settings = null, ?string $alias = null, string $type = Site::TYPE_PHP): self
    {
        // PHP or files only (E-254); a static website has no PHP version.
        if (! in_array($type, Site::TYPES, true)) {
            throw new InvalidArgumentException('Invalid site type.');
        }
        if ($type === Site::TYPE_STATIC) {
            $php = null;
        }
        if (! Domain::isValid($domain) || ($alias !== null && (! Domain::isValid($alias) || $alias === $domain))) {
            throw new InvalidArgumentException('Invalid domain.');
        }
        self::assertSiteUser($user);
        self::assertIpv4($listen);
        self::assertIpv4($gateway);
        // The form only; the panel and the server check which versions are offered.
        if ($php !== null && preg_match('/^[0-9]{1,2}\.[0-9]{1,2}$/', $php) !== 1) {
            throw new InvalidArgumentException('Invalid PHP version.');
        }
        // PHP settings (E-173), as App\Sites\PhpSettings::effective() gives them.
        $settingArgs = [];
        if ($settings !== null) {
            foreach (['memory', 'upload', 'time', 'processes'] as $key) {
                if (! is_int($settings[$key] ?? null) || $settings[$key] < 1 || $settings[$key] > 99999) {
                    throw new InvalidArgumentException('Invalid PHP setting.');
                }
                $settingArgs[] = '--php-'.$key;
                $settingArgs[] = (string) $settings[$key];
            }
            $settingArgs[] = '--php-errors';
            $settingArgs[] = ($settings['errors'] ?? false) ? 'on' : 'off';
        }

        return new self(ServerScript::SiteCreate, [
            '--domain', $domain,
            '--type', $type,
            '--user', $user,
            ...($https ? ['--https'] : []),
            ...($listen !== '127.0.0.1' ? ['--listen', $listen] : []),
            ...($gateway !== '127.0.0.1' ? ['--gateway', $gateway] : []),
            // The previous domain during a domain change (E-112).
            ...($alias !== null ? ['--alias', $alias] : []),
            // Only rewrite a website that is there; a missing one is rebuilt from its backup (E-171).
            ...($existingOnly ? ['--existing'] : []),
            // Without --php the website keeps its version (E-172).
            ...($php !== null ? ['--php', $php] : []),
            // Without them the website keeps its settings (E-173).
            ...$settingArgs,
        ]);
    }

    /**
     * Writes the gateway part of a website (server/bin/gateway-site, E-195):
     * certificate, HTTP/3, www, suspension page, and the way to the backend
     * $backendId at $backendAddress, whose certificate is pinned (E-186).
     * The certificate goes on stdin; for the panel server's own backend the
     * script takes it from the server.
     */
    public static function gatewaySite(
        string $domain,
        string $user,
        string $backendId,
        string $backendAddress,
        ?string $backendCert,
        bool $tls,
        bool $www = false,
        ?string $previousDomain = null,
        bool $suspended = false,
        int $body = 72,
        int $timeout = 90,
        ?string $ipv6 = null,
    ): self {
        if ($ipv6 !== null && ! SiteAddresses::validAddress($ipv6)) {
            throw new InvalidArgumentException('Invalid website address.');
        }
        if (! Domain::isValid($domain) || ($www && ! Site::wwwPossible($domain))
            || ($previousDomain !== null && (! Domain::isValid($previousDomain) || $previousDomain === $domain))) {
            throw new InvalidArgumentException('Invalid domain.');
        }
        self::assertGatewayKey($user);
        self::assertIpv4($backendAddress);
        if (preg_match('/^[0-9a-z]{1,40}$/', $backendId) !== 1 || $body < 1 || $body > 9999 || $timeout < 1 || $timeout > 9999) {
            throw new InvalidArgumentException('Invalid gateway argument.');
        }
        if ($backendCert === null && $backendAddress !== '127.0.0.1') {
            throw new InvalidArgumentException('A backend on another server needs its certificate.');
        }

        return new self(ServerScript::GatewaySite, [
            '--domain', $domain,
            '--user', $user,
            '--backend-id', $backendId,
            '--backend', $backendAddress,
            ...($backendCert !== null ? ['--backend-cert'] : []),
            ...($tls ? ['--tls'] : []),
            // www.<domain> sends everything to the domain (E-110).
            ...($www ? ['--www'] : []),
            // The site moves from this domain to $domain (E-112).
            ...($previousDomain !== null ? ['--previous-domain', $previousDomain] : []),
            ...($suspended ? ['--suspended'] : []),
            '--body', (string) $body,
            '--timeout', (string) $timeout,
            // The website's own address at the gateway (E-206).
            ...($ipv6 !== null ? ['--ipv6', $ipv6] : []),
        ], stdin: $backendCert);
    }

    /**
     * Removes the gateway part of a website with its certificate (E-195).
     */
    public static function gatewayRemove(string $user): self
    {
        self::assertGatewayKey($user);

        return new self(ServerScript::GatewaySite, ['--user', $user, '--remove']);
    }

    /**
     * Deletes a website with all files for good (server/bin/site-delete).
     * With $backendOnly the gateway part stays, also on the panel server:
     * the old state of a website that moved (milestone 5.1b). With
     * $backups every backup of the website in this server's repository
     * goes too (E-204).
     */
    public static function siteDelete(string $user, bool $backendOnly = false, bool $backups = false): self
    {
        self::assertSiteUser($user);

        return new self(ServerScript::SiteDelete, ['--user', $user, ...($backendOnly ? ['--backend-only'] : []), ...($backups ? ['--backups'] : [])]);
    }

    /**
     * Counts files below htdocs and the rows of every table of a website,
     * to compare both servers of a move (server/bin/site-inventory).
     */
    public static function siteInventory(string $user): self
    {
        self::assertSiteUser($user);

        return new self(ServerScript::SiteInventory, ['--user', $user]);
    }

    /**
     * Writes all cron jobs of a website (server/bin/site-cron, E-088). The
     * jobs go on stdin, one per line: time fields, tab, command.
     *
     * @param  list<array{schedule: string, command: string}>  $jobs
     */
    public static function siteCron(string $user, array $jobs): self
    {
        self::assertSiteUser($user);
        $lines = '';
        foreach ($jobs as $job) {
            if (! CronJob::validSchedule($job['schedule']) || ! CronJob::validCommand($job['command'])) {
                throw new InvalidArgumentException('Invalid cron job.');
            }
            $lines .= CronJob::normalizeSchedule($job['schedule'])."\t".$job['command']."\n";
        }

        return new self(ServerScript::SiteCron, ['--user', $user], $lines);
    }

    /**
     * Writes the own nginx rules of a website (server/bin/site-nginx,
     * E-184). All rules go on stdin, one per line: "header", tab, name,
     * tab, value, or "path", tab, path. Checked here and on the server.
     *
     * @param  list<array{name: string, value: string}>  $headers
     * @param  list<string>  $paths
     */
    public static function siteNginx(string $user, array $headers, array $paths): self
    {
        self::assertSiteUser($user);
        $lines = '';
        foreach ($headers as $header) {
            if (! WebserverRules::validHeaderName($header['name']) || ! WebserverRules::validHeaderValue($header['value'])) {
                throw new InvalidArgumentException('Invalid header.');
            }
            $lines .= "header\t".$header['name']."\t".$header['value']."\n";
        }
        foreach ($paths as $path) {
            if (! WebserverRules::validPath($path)) {
                throw new InvalidArgumentException('Invalid path.');
            }
            $lines .= "path\t".$path."\n";
        }

        return new self(ServerScript::SiteNginx, ['--user', $user], $lines);
    }

    /**
     * The end of a server log (server/bin/server-logs, E-087).
     */
    public static function serverLogs(string $log, int $lines): self
    {
        if (! in_array($log, ['auth', 'fail2ban', 'nginx', 'system'], true) || $lines < 1 || $lines > 1000) {
            throw new InvalidArgumentException('Invalid log or number of lines.');
        }

        return new self(ServerScript::ServerLogs, ['--log', $log, '--lines', (string) $lines]);
    }

    /**
     * The end of a website's log (server/bin/site-logs, E-086).
     */
    public static function siteLogs(string $user, string $log, int $lines): self
    {
        self::assertSiteUser($user);
        if (! in_array($log, ['access', 'error', 'php', 'gateway', 'cron'], true) || $lines < 1 || $lines > 1000) {
            throw new InvalidArgumentException('Invalid log or number of lines.');
        }

        return new self(ServerScript::SiteLogs, ['--user', $user, '--log', $log, '--lines', (string) $lines]);
    }

    /**
     * Suspends a website or brings it back (server/bin/site-suspend and
     * site-unsuspend, E-127).
     */
    public static function siteSuspend(string $user, bool $suspend = true): self
    {
        self::assertSiteUser($user);
        if ($user === 'ow10000') {
            throw new InvalidArgumentException('The panel cannot be suspended.');
        }

        return new self($suspend ? ServerScript::SiteSuspend : ServerScript::SiteUnsuspend, ['--user', $user]);
    }

    /**
     * Storage of all websites on a server (server/bin/site-usage, E-126).
     */
    public static function siteUsage(): self
    {
        return new self(ServerScript::SiteUsage, []);
    }

    /**
     * Hard limit for the files of one website in KiB, 0 for none
     * (server/bin/site-quota, E-126).
     */
    public static function siteQuota(string $user, int $kib): self
    {
        self::assertSiteUser($user);
        if ($user === 'ow10000' || $kib < 0 || $kib > 17_179_869_184) {
            throw new InvalidArgumentException('Invalid quota.');
        }

        return new self(ServerScript::SiteQuota, ['--user', $user, '--kib', (string) $kib]);
    }

    /**
     * Visitors and page views of a website per day from its access log
     * (server/bin/site-stats, E-148): today and the days before.
     */
    public static function siteStats(string $user, int $days): self
    {
        self::assertSiteUser($user);
        if ($days < 1 || $days > 14) {
            throw new InvalidArgumentException('Invalid number of days.');
        }

        return new self(ServerScript::SiteStats, ['--user', $user, '--days', (string) $days]);
    }

    /**
     * SFTP access of a website (server/bin/site-sftp, E-089). The whole state
     * goes to the server each time: password and keys on stdin, so they
     * appear neither in the process list nor in the task.
     *
     * @param  list<string>  $keys  public keys as checked by SftpKey::parse()
     */
    public static function siteSftp(string $user, bool $enabled, #[\SensitiveParameter] ?string $password = null, array $keys = []): self
    {
        self::assertSiteUser($user);
        if (! $enabled) {
            return new self(ServerScript::SiteSftp, ['--user', $user, '--state', 'off']);
        }

        $lines = '';
        if ($password !== null) {
            if (! SftpKey::validPassword($password)) {
                throw new InvalidArgumentException('Invalid SFTP password.');
            }
            $lines .= "password\t".$password."\n";
        }
        foreach ($keys as $key) {
            if (SftpKey::parse($key) === null) {
                throw new InvalidArgumentException('Invalid SSH key.');
            }
            $lines .= "key\t".$key."\n";
        }

        return new self(ServerScript::SiteSftp, ['--user', $user, '--state', 'on'], $lines);
    }

    /**
     * The own firewall rules of a server (server/bin/firewall-rules, E-090),
     * always the whole list on stdin. Lines come from FirewallRule::lines().
     *
     * @param  list<string>  $lines
     */
    public static function firewallRules(array $lines): self
    {
        foreach ($lines as $line) {
            if (! preg_match('#^(tcp|udp)\t\d{1,5}(-\d{1,5})?\t(any|[0-9a-f:.]+/\d{1,3})$#', $line)) {
                throw new InvalidArgumentException('Invalid firewall rule.');
            }
        }

        return new self(ServerScript::FirewallRules, [], $lines === [] ? '' : implode("\n", $lines)."\n");
    }

    /**
     * Confirms a firewall change over a new SSH connection (E-044).
     */
    public static function firewallConfirm(): self
    {
        return new self(ServerScript::FirewallConfirm);
    }

    /**
     * Banned addresses and exceptions of fail2ban (E-090), read-only.
     */
    public static function fail2banStatus(): self
    {
        return new self(ServerScript::ServerFail2ban, ['--action', 'status']);
    }

    /**
     * The addresses fail2ban never bans, the whole list on stdin.
     *
     * @param  list<string>  $addresses  normalized by App\Support\IpNetwork
     */
    public static function fail2banIgnore(array $addresses): self
    {
        foreach ($addresses as $address) {
            if (IpNetwork::normalize($address) !== $address) {
                throw new InvalidArgumentException('Invalid address.');
            }
        }

        return new self(ServerScript::ServerFail2ban, ['--action', 'ignore'], $addresses === [] ? '' : implode("\n", $addresses)."\n");
    }

    /**
     * The whole set of blocklist entries and exceptions of a server (E-170),
     * networks with prefix as BlocklistParser and IpNetwork write them.
     *
     * @param  list<string>  $block
     * @param  list<string>  $allow
     */
    public static function serverBlocklist(array $block, array $allow): self
    {
        $lines = [];
        foreach (['block' => $block, 'allow' => $allow] as $kind => $networks) {
            foreach ($networks as $network) {
                if (! preg_match('#^[0-9a-f:.]{2,39}/\d{1,3}$#', $network)) {
                    throw new InvalidArgumentException('Invalid blocklist entry.');
                }
                $lines[] = $kind."\t".$network;
            }
        }

        return new self(ServerScript::ServerBlocklist, [], $lines === [] ? '' : implode("\n", $lines)."\n");
    }

    /**
     * Which addresses the blocklists dropped how often (E-170); reads only.
     */
    public static function blocklistStats(): self
    {
        return new self(ServerScript::ServerBlocklist, ['--stats']);
    }

    public static function fail2banUnban(string $address): self
    {
        if (IpNetwork::normalize($address) !== $address || str_contains($address, '/')) {
            throw new InvalidArgumentException('Invalid address.');
        }

        return new self(ServerScript::ServerFail2ban, ['--action', 'unban', '--ip', $address]);
    }

    /**
     * Connects a server to the Storage Box (server/bin/backup-setup, E-096).
     * Account password (only for the first key) and repository password go
     * through stdin.
     */
    public static function backupSetup(string $host, string $account, string $path, #[\SensitiveParameter] string $repoPassword, #[\SensitiveParameter] ?string $accountPassword = null): self
    {
        if (! preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/', $host)
            || ! preg_match('/^u[0-9]{3,10}(-sub[0-9]{1,4})?$/', $account)
            || ! preg_match('#^[A-Za-z0-9_-]+(/[A-Za-z0-9_-]+)*$#', $path)
            || ! preg_match('/^[A-Za-z0-9]{32,128}$/', $repoPassword)
            || ($accountPassword !== null && (strlen($accountPassword) > 256 || preg_match('/[\x00-\x1f\x7f]/', $accountPassword)))) {
            throw new InvalidArgumentException('Invalid backup target.');
        }
        $stdin = ($accountPassword !== null && $accountPassword !== '' ? "password\t".$accountPassword."\n" : '')."repo\t".$repoPassword."\n";

        return new self(ServerScript::BackupSetup, ['--host', $host, '--account', $account, '--path', $path], $stdin);
    }

    /**
     * Backs up one website (server/bin/site-backup, E-096).
     *
     * @param  array{hourly?: int, daily: int, weekly: int, monthly: int}  $keep
     */
    public static function siteBackup(string $user, bool $manual, array $keep): self
    {
        self::assertSiteUser($user);
        foreach ($keep as $value) {
            if ($value < 0 || $value > 999) {
                throw new InvalidArgumentException('Invalid retention.');
            }
        }
        $arguments = ['--user', $user];
        if ($manual) {
            $arguments[] = '--manual';
        }
        if (($keep['hourly'] ?? 0) > 0) {
            array_push($arguments, '--keep-hourly', (string) $keep['hourly']);
        }
        array_push($arguments, '--keep-daily', (string) max(1, $keep['daily']), '--keep-weekly', (string) $keep['weekly'], '--keep-monthly', (string) $keep['monthly']);

        return new self(ServerScript::SiteBackup, $arguments);
    }

    public static function siteBackups(string $user): self
    {
        self::assertSiteUser($user);

        return new self(ServerScript::SiteBackups, ['--user', $user]);
    }

    /**
     * Backs up the panel itself on the server it runs on
     * (server/bin/panel-backup, E-099).
     *
     * @param  array{hourly?: int, daily: int, weekly: int, monthly: int}  $keep
     */
    public static function panelBackup(bool $manual, array $keep): self
    {
        foreach ($keep as $value) {
            if ($value < 0 || $value > 999) {
                throw new InvalidArgumentException('Invalid retention.');
            }
        }

        return new self(ServerScript::PanelBackup, array_merge($manual ? ['--manual'] : [], ($keep['hourly'] ?? 0) > 0 ? ['--keep-hourly', (string) $keep['hourly']] : [], [
            '--keep-daily', (string) $keep['daily'], '--keep-weekly', (string) $keep['weekly'], '--keep-monthly', (string) $keep['monthly'],
        ]));
    }

    /**
     * Lists the backups of the panel itself (server/bin/panel-backups, E-099).
     */
    public static function panelBackups(): self
    {
        return new self(ServerScript::PanelBackups, []);
    }

    /**
     * The files of one backup of the panel itself, without their content
     * (server/bin/panel-backup-files, E-099).
     */
    public static function panelBackupFiles(string $snapshot): self
    {
        self::assertSnapshot($snapshot);

        return new self(ServerScript::PanelBackupFiles, ['--snapshot', $snapshot]);
    }

    /**
     * Entries of one directory below htdocs and the database dumps in a
     * snapshot of a website (server/bin/site-backup-files, E-098).
     */
    public static function siteBackupFiles(string $user, string $snapshot, string $path = ''): self
    {
        self::assertSiteUser($user);
        self::assertSnapshot($snapshot);
        self::assertSitePath($path);

        return new self(ServerScript::SiteBackupFiles, array_merge(['--user', $user, '--snapshot', $snapshot], $path !== '' ? ['--path', $path] : []));
    }

    /**
     * Restores a website from a snapshot after a safety backup
     * (server/bin/site-restore, E-098). Scopes: all, files, path (with a
     * path below htdocs), databases, database (with its name). The snapshot
     * "latest" is the newest scheduled or manual backup, chosen by the
     * server when the task runs (E-106).
     */
    public static function siteRestore(string $user, string $snapshot, string $scope, string $path = '', string $database = ''): self
    {
        self::assertSiteUser($user);
        if ($snapshot !== self::LATEST) {
            self::assertSnapshot($snapshot);
        }
        $arguments = ['--user', $user, '--snapshot', $snapshot, '--scope', $scope];
        match ($scope) {
            'all', 'files', 'databases' => $path === '' && $database === '' ?: throw new InvalidArgumentException('Unexpected path or database.'),
            'path' => $path !== '' && $database === '' ?: throw new InvalidArgumentException('Missing path.'),
            'database' => $path === '' && preg_match('/^'.preg_quote($user, '/').'_[a-z0-9][a-z0-9_]{0,15}$/', $database) === 1 ?: throw new InvalidArgumentException('Invalid database.'),
            default => throw new InvalidArgumentException('Invalid scope.'),
        };
        if ($scope === 'path') {
            self::assertSitePath($path);
            $arguments = [...$arguments, '--path', $path];
        }
        if ($scope === 'database') {
            $arguments = [...$arguments, '--database', $database];
        }

        return new self(ServerScript::SiteRestore, $arguments);
    }

    /**
     * A restic snapshot ID, short (8) or full (64 hex digits).
     */
    private static function assertSnapshot(string $snapshot): void
    {
        if (! preg_match('/^[0-9a-f]{8,64}$/', $snapshot)) {
            throw new InvalidArgumentException('Invalid snapshot.');
        }
    }

    /**
     * A path below htdocs as site-backup-files and site-restore take it:
     * relative, without "." or ".." parts or control characters.
     */
    public static function validSitePath(string $path): bool
    {
        if ($path === '') {
            return true;
        }
        if (strlen($path) > 1024 || str_starts_with($path, '/') || str_ends_with($path, '/') || preg_match('/[\x00-\x1f\x7f]/', $path)) {
            return false;
        }
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.' || $part === '..') {
                return false;
            }
        }

        return true;
    }

    /**
     * Installs or changes a Docker app and starts it (server/bin/app-deploy,
     * E-222). The Compose file and the variables follow on stdin when the
     * task runs (ServerTask::call), never as arguments.
     */
    public static function appDeploy(string $name, bool $start = true): self
    {
        self::assertAppName($name);

        // Only set up, without starting (E-246).
        return new self(ServerScript::AppDeploy, ['--name', $name, ...($start ? [] : ['--no-start'])]);
    }

    /**
     * Starts, stops, restarts or removes a Docker app (server/bin/app-control).
     */
    public static function appControl(string $name, string $action, bool $keepData = false, ?string $service = null): self
    {
        self::assertAppName($name);
        if (! in_array($action, ['start', 'stop', 'restart', 'remove'], true) || ($keepData && $action !== 'remove')) {
            throw new InvalidArgumentException('Invalid app action.');
        }
        // One service of the app (E-229).
        if ($service !== null && ($action === 'remove' || ! preg_match(DockerApp::SERVICE_PATTERN, $service))) {
            throw new InvalidArgumentException('Invalid service.');
        }

        return new self(ServerScript::AppControl, [
            '--name', $name, '--action', $action,
            ...($keepData ? ['--keep-data'] : []),
            ...($service !== null ? ['--service', $service] : []),
        ]);
    }

    /**
     * The state of one app or of all apps of a server (server/bin/app-status).
     */
    public static function appStatus(?string $name = null): self
    {
        if ($name !== null) {
            self::assertAppName($name);
        }

        return new self(ServerScript::AppStatus, $name === null ? [] : ['--name', $name]);
    }

    /**
     * A backup of an app (server/bin/app-backup, E-233): scheduled with the
     * retention of the server, or manual; $live keeps it running.
     *
     * @param  array{hourly: int, daily: int, weekly: int, monthly: int}|null  $retention
     */
    public static function appBackup(string $name, bool $manual, bool $live, ?array $retention = null): self
    {
        self::assertAppName($name);
        $arguments = ['--name', $name];
        if ($manual) {
            $arguments[] = '--manual';
        }
        if ($live) {
            $arguments[] = '--live';
        }
        if (! $manual && $retention !== null) {
            foreach (['hourly', 'daily', 'weekly', 'monthly'] as $key) {
                $value = $retention[$key];
                if ($value < 0 || $value > 999 || ($key === 'daily' && $value < 1)) {
                    throw new InvalidArgumentException('Invalid retention.');
                }
                if ($key !== 'hourly' || $value > 0) {
                    array_push($arguments, '--keep-'.$key, (string) $value);
                }
            }
        }

        return new self(ServerScript::AppBackup, $arguments);
    }

    /**
     * The backups of an app (server/bin/app-backups, E-233).
     */
    public static function appBackups(string $name): self
    {
        self::assertAppName($name);

        return new self(ServerScript::AppBackups, ['--name', $name]);
    }

    /**
     * Every app with backups in the repository of the server (app-backups --all, E-234).
     */
    public static function appBackupsAll(): self
    {
        return new self(ServerScript::AppBackups, ['--all']);
    }

    /**
     * Deletes all backups of an app (server/bin/app-backup-delete, E-234),
     * or only one of them (E-238).
     */
    public static function appBackupDelete(string $name, ?string $snapshot = null): self
    {
        self::assertAppName($name);
        if ($snapshot !== null && ! preg_match('/^[0-9a-f]{8,64}$/', $snapshot)) {
            throw new InvalidArgumentException('Invalid snapshot.');
        }

        return new self(ServerScript::AppBackupDelete, ['--name', $name, ...($snapshot !== null ? ['--snapshot', $snapshot] : [])]);
    }

    /**
     * Puts the whole directory of a gone app back from a backup, the newest
     * by default (server/bin/app-recover, E-235).
     */
    public static function appRecover(string $name, ?string $snapshot = null): self
    {
        self::assertAppName($name);
        if ($snapshot !== null && ! preg_match('/^[0-9a-f]{8,64}$/', $snapshot)) {
            throw new InvalidArgumentException('Invalid snapshot.');
        }

        return new self(ServerScript::AppRecover, ['--name', $name, ...($snapshot !== null ? ['--snapshot', $snapshot] : [])]);
    }

    /**
     * Puts back data/ of an app from one of its backups (server/bin/app-restore, E-233).
     */
    public static function appRestore(string $name, string $snapshot): self
    {
        self::assertAppName($name);
        if (! preg_match('/^[0-9a-f]{8,64}$/', $snapshot)) {
            throw new InvalidArgumentException('Invalid snapshot.');
        }

        return new self(ServerScript::AppRestore, ['--name', $name, '--snapshot', $snapshot]);
    }

    /**
     * The backup before an update of the images (app-backup --before-update,
     * E-237); the last five stay.
     */
    public static function appBackupBeforeUpdate(string $name, bool $live): self
    {
        self::assertAppName($name);

        return new self(ServerScript::AppBackup, ['--name', $name, '--before-update', ...($live ? ['--live'] : [])]);
    }

    /**
     * Whether newer images wait in the registries, for one app or all of
     * the server (server/bin/app-images, E-237).
     */
    public static function appImages(?string $name = null): self
    {
        if ($name !== null) {
            self::assertAppName($name);
        }

        return new self(ServerScript::AppImages, $name === null ? [] : ['--name', $name]);
    }

    /**
     * Pulls the images of an app and recreates its running services
     * (server/bin/app-update, E-237), all or only those of some services
     * (E-275).
     *
     * @param  list<string>  $services
     */
    public static function appUpdate(string $name, array $services = []): self
    {
        self::assertAppName($name);
        $arguments = ['--name', $name];
        foreach ($services as $service) {
            if (preg_match(DockerApp::SERVICE_PATTERN, $service) !== 1) {
                throw new InvalidArgumentException('Invalid service name.');
            }
            array_push($arguments, '--service', $service);
        }

        return new self(ServerScript::AppUpdate, $arguments);
    }

    /**
     * The Docker networks of an application server with their containers
     * (server/bin/app-networks, E-239).
     */
    public static function appNetworks(): self
    {
        return new self(ServerScript::AppNetworks, []);
    }

    /**
     * CPU and memory of the containers of all apps (server/bin/app-stats, E-231).
     */
    public static function appStats(): self
    {
        return new self(ServerScript::AppStats, []);
    }

    /**
     * The end of the logs of an app, of one service or all (server/bin/app-logs).
     */
    public static function appLogs(string $name, ?string $service, int $lines): self
    {
        self::assertAppName($name);
        if (($service !== null && ! preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,62}$/', $service)) || $lines < 1 || $lines > 1000) {
            throw new InvalidArgumentException('Invalid service or number of lines.');
        }

        return new self(ServerScript::AppLogs, ['--name', $name, ...($service !== null ? ['--service', $service] : []), '--lines', (string) $lines]);
    }

    /**
     * Reads an app directory that is already on the server (server/bin/app-read, E-226).
     */
    public static function appRead(string $name): self
    {
        self::assertAppName($name);

        return new self(ServerScript::AppRead, ['--name', $name]);
    }

    /**
     * The backend of an app domain on its application server
     * (server/bin/app-backend, E-227).
     */
    public static function appBackend(string $key, string $domain, int $port, string $listen, string $gateway, int $body, int $timeout): self
    {
        self::assertAppKey($key);
        self::assertIpv4($listen);
        self::assertIpv4($gateway);
        if (! Domain::isValid($domain) || $key !== 'owa'.$port || $body < 1 || $body > 9999 || $timeout < 1 || $timeout > 86400) {
            throw new InvalidArgumentException('Invalid app backend argument.');
        }

        return new self(ServerScript::AppBackend, [
            '--key', $key, '--domain', $domain, '--port', (string) $port,
            '--listen', $listen, '--gateway', $gateway, '--body', (string) $body, '--timeout', (string) $timeout,
        ]);
    }

    public static function appBackendRemove(string $key): self
    {
        self::assertAppKey($key);

        return new self(ServerScript::AppBackend, ['--key', $key, '--remove']);
    }

    /**
     * A website user, or the key of an app domain (E-227).
     */
    private static function assertGatewayKey(string $key): void
    {
        if (preg_match('/^owa2[0-9]{4}$/', $key) !== 1) {
            self::assertSiteUser($key);
        }
    }

    private static function assertAppKey(string $key): void
    {
        if (preg_match('/^owa2[0-9]{4}$/', $key) !== 1) {
            throw new InvalidArgumentException('Invalid app domain key.');
        }
    }

    private static function assertAppName(string $name): void
    {
        if (! preg_match(DockerApp::NAME_PATTERN, $name)) {
            throw new InvalidArgumentException('Invalid app name.');
        }
    }

    private static function assertSitePath(string $path): void
    {
        if (! self::validSitePath($path)) {
            throw new InvalidArgumentException('Invalid path.');
        }
    }

    /**
     * ow10001 to ow59999; ow10000 is the panel itself (E-041).
     */
    private static function assertIpv4(string $address): void
    {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            throw new InvalidArgumentException('Invalid IPv4 address.');
        }
    }

    private static function assertSiteUser(string $user): void
    {
        if (! preg_match('/^ow([1-5][0-9]{4})$/', $user, $match)
            || (int) $match[1] < Site::USER_MIN || (int) $match[1] > Site::USER_MAX) {
            throw new InvalidArgumentException('Invalid site user.');
        }
    }

    /**
     * Command that the agent runs on the server, e.g.
     * sudo -n '/opt/owpanel/bin/panel-test' '--steps' '3'
     *
     * "-n" makes sudo fail instead of waiting for a password.
     */
    public function commandLine(): string
    {
        return implode(' ', [
            'sudo', '-n',
            escapeshellarg($this->script->path()),
            ...array_map(escapeshellarg(...), $this->arguments),
        ]);
    }
}
