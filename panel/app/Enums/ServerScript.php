<?php

namespace App\Enums;

/**
 * The allowlist of server scripts (E-051, docs/SICHERHEIT.md "Rechte auf den
 * Servern"). The panel runs nothing else on a server. The cases match the
 * sudo rules in server/templates/sudoers/owpanel-agent; a test compares both.
 */
enum ServerScript: string
{
    case DbCreate = 'db-create';
    case DbDelete = 'db-delete';
    case DbExport = 'db-export';
    case DbImport = 'db-import';
    case DbQuery = 'db-query';
    case FirewallConfirm = 'firewall-confirm';
    case FirewallRules = 'firewall-rules';
    case GatewayIpv6 = 'gateway-ipv6';
    case GatewaySite = 'gateway-site';
    case PanelTest = 'panel-test';
    case PanelUpdate = 'panel-update';
    case ServerScriptsUpdate = 'server-scripts-update';
    case ServerLogs = 'server-logs';
    case ServerProvision = 'server-provision';
    case ServerReboot = 'server-reboot';
    case ServerStatus = 'server-status';
    case ServerTimezone = 'server-timezone';
    case ServerUpdates = 'server-updates';
    case ServerUpgrade = 'server-upgrade';
    case ServerSsh = 'server-ssh';
    case SiteCertificates = 'site-certificates';
    case SiteCreate = 'site-create';
    case SiteCron = 'site-cron';
    case SiteDelete = 'site-delete';
    case SiteInventory = 'site-inventory';
    case SiteLogs = 'site-logs';
    case SiteNginx = 'site-nginx';
    case SiteSftp = 'site-sftp';
    case SiteStats = 'site-stats';
    case SiteSuspend = 'site-suspend';
    case SiteUnsuspend = 'site-unsuspend';
    case SiteUsage = 'site-usage';
    case SiteQuota = 'site-quota';
    case BackupSetup = 'backup-setup';
    case BackupCopy = 'backup-copy';
    case SiteBackup = 'site-backup';
    case SiteBackups = 'site-backups';
    case SiteBackupFiles = 'site-backup-files';
    case SiteRestore = 'site-restore';
    case PanelBackup = 'panel-backup';
    case PanelBackups = 'panel-backups';
    case PanelBackupFiles = 'panel-backup-files';
    case ServerFail2ban = 'server-fail2ban';
    case ServerBlocklist = 'server-blocklist';
    case ServerDetach = 'server-detach';
    case ServerInventory = 'server-inventory';
    case MailcowUpdateCheck = 'mailcow-update-check';
    case MailcowUpdate = 'mailcow-update';
    case MailcowBackup = 'mailcow-backup';
    case MailcowBackups = 'mailcow-backups';
    case MailcowRestore = 'mailcow-restore';
    case AppDeploy = 'app-deploy';
    case AppControl = 'app-control';
    case AppStatus = 'app-status';
    case AppLogs = 'app-logs';
    case AppRead = 'app-read';
    case AppStats = 'app-stats';
    case AppBackend = 'app-backend';
    case AppBackup = 'app-backup';
    case AppBackups = 'app-backups';
    case AppRestore = 'app-restore';
    case AppBackupDelete = 'app-backup-delete';
    case AppRecover = 'app-recover';
    case AppImages = 'app-images';
    case AppUpdate = 'app-update';
    case AppNetworks = 'app-networks';

    public const DIRECTORY = '/opt/owpanel/bin';

    public function path(): string
    {
        return self::DIRECTORY.'/'.$this->value;
    }

    /**
     * Whether the script may run while the server scripts differ from the
     * panel's version (E-167): updating, reading, backups, updates of the
     * system, restarts and confirming the firewall. Everything else waits
     * until the panel has brought the scripts up to date.
     */
    public function runsWhenOutdated(): bool
    {
        return in_array($this, [
            self::ServerScriptsUpdate, self::PanelUpdate, self::PanelTest,
            self::ServerStatus, self::ServerUpdates, self::ServerLogs, self::SiteLogs,
            self::ServerUpgrade, self::ServerReboot, self::FirewallConfirm,
            self::SiteBackup, self::SiteBackups, self::SiteBackupFiles,
            self::PanelBackup, self::PanelBackups, self::PanelBackupFiles,
            self::MailcowUpdateCheck, self::MailcowBackup, self::MailcowBackups,
            self::AppStatus, self::AppLogs, self::AppRead, self::AppStats, self::AppBackup, self::AppBackups,
        ], true);
    }

    /**
     * Whether the script may run on a server the panel only watches
     * (E-215, E-216): reading state, updates and logs, installing updates,
     * restarting, the host firewall with fail2ban and blocklists, the SSH
     * settings, updating the scripts, the test, taking the server out of
     * OWPanel, the backup target and the Mailcow check, update, backup and
     * restore (E-218). The same list as OWP_OBSERVED_SCRIPTS
     * in server/lib/common.sh, which refuses all others on the server; a
     * test compares both.
     */
    public function runsWhenObserved(): bool
    {
        return in_array($this, [
            self::ServerStatus, self::ServerUpdates, self::ServerUpgrade, self::ServerReboot, self::ServerLogs,
            self::ServerProvision, self::FirewallRules, self::FirewallConfirm, self::ServerFail2ban, self::ServerBlocklist, self::ServerSsh,
            self::ServerScriptsUpdate, self::ServerDetach, self::PanelTest, self::BackupSetup,
            self::MailcowUpdateCheck, self::MailcowUpdate, self::MailcowBackup, self::MailcowBackups, self::MailcowRestore,
        ], true);
    }

    /**
     * Whether the script may run on an application server (E-219): like a
     * website server for state, updates, logs, time zone, firewall, SSH,
     * the backup target and leaving OWPanel, nothing for websites,
     * databases, the panel or Mailcow. The same list as
     * OWP_APPLICATION_SCRIPTS in server/lib/common.sh, which refuses all
     * others on the server; a test compares both.
     */
    public function runsOnApplication(): bool
    {
        return in_array($this, [
            self::ServerStatus, self::ServerUpdates, self::ServerUpgrade, self::ServerReboot, self::ServerLogs, self::ServerTimezone,
            self::ServerProvision, self::FirewallRules, self::FirewallConfirm, self::ServerFail2ban, self::ServerBlocklist, self::ServerSsh,
            self::ServerScriptsUpdate, self::ServerDetach, self::PanelTest, self::BackupSetup,
            self::AppDeploy, self::AppControl, self::AppStatus, self::AppLogs, self::AppRead, self::AppBackend, self::AppStats,
            self::AppBackup, self::AppBackups, self::AppRestore, self::AppBackupDelete, self::AppRecover,
            self::AppImages, self::AppUpdate, self::AppNetworks,
        ], true);
    }

    /**
     * Whether the script belongs to Docker apps, which run on application
     * servers only (E-219).
     */
    public function forApps(): bool
    {
        return in_array($this, [
            self::AppDeploy, self::AppControl, self::AppStatus, self::AppLogs, self::AppRead, self::AppBackend, self::AppStats,
            self::AppBackup, self::AppBackups, self::AppRestore, self::AppBackupDelete, self::AppRecover,
            self::AppImages, self::AppUpdate, self::AppNetworks,
        ], true);
    }

    /**
     * Seconds a run may take before the panel gives up. Must stay below the
     * queue's retry_after (config/queue.php).
     */
    public function timeout(): int
    {
        return match ($this) {
            // Installs all packages on a fresh server.
            self::ServerProvision => 3600,
            // Let's Encrypt may take a while.
            self::SiteCreate, self::SiteDelete, self::GatewaySite => 600,
            self::FirewallConfirm, self::FirewallRules, self::ServerFail2ban, self::ServerBlocklist, self::PanelTest, self::ServerTimezone, self::SiteCron, self::SiteNginx, self::SiteSftp => 120,
            self::DbCreate, self::DbDelete => 180,
            // Runs while the user waits; the script stops itself after 35 s.
            self::DbQuery => 40,
            // Large databases take a while; both stream their data.
            self::DbExport, self::DbImport => 1800,
            // Runs every minute and measures CPU for one second.
            self::ServerStatus, self::SiteLogs, self::ServerLogs => 20,
            // Reads up to 14 days of access logs (E-148).
            self::SiteStats => 120,
            self::SiteSuspend, self::SiteUnsuspend => 120,
            // One route and a systemd unit on the panel server (E-206).
            self::GatewayIpv6 => 60,
            // Deleting all backups of a server prunes its repository (E-213).
            self::ServerDetach => 1800,
            // du over all websites on a server without quotas (E-126).
            self::SiteUsage => 600,
            // Counts files and the rows of every table of a website (5.1b).
            self::SiteInventory => 600,
            self::SiteQuota => 30,
            // Read only; apt may need a moment to simulate the upgrade.
            self::ServerUpdates, self::SiteCertificates, self::ServerInventory => 120,
            // Asks GitHub once with a timeout of 30 seconds (E-215).
            self::MailcowUpdateCheck => 60,
            // update.sh pulls all images; it keeps running in tmux on the
            // server if it takes longer (E-216).
            self::MailcowUpdate => 3600,
            // backup_and_restore.sh packs all mail, restic sends it (E-218).
            self::MailcowBackup, self::MailcowRestore => 3600,
            self::MailcowBackups => 120,
            // Pulls the images of an app (E-222); stopping waits 30 s per container.
            self::AppDeploy => 1800,
            self::AppControl => 600,
            self::AppBackend => 180,
            self::AppStatus, self::AppLogs, self::AppRead, self::AppNetworks => 30,
            self::AppStats => 45,
            // Stops the app, sends its directory with restic, starts it (E-233).
            self::AppBackup, self::AppRestore, self::AppBackupDelete, self::AppRecover => 3600,
            self::AppBackups => 120,
            // One HEAD request per image, up to 20 s each (E-237).
            self::AppImages => 300,
            // Pulls all images, recreates the running services (E-237).
            self::AppUpdate => 1800,
            // Returns at once, the reboot follows 15 seconds later.
            self::ServerReboot, self::ServerSsh => 60,
            // apt-get dist-upgrade, plus up to 10 minutes waiting for the apt lock (E-154).
            self::ServerUpgrade => 2400,
            // Installs a key and may create the repository (E-096).
            self::BackupSetup => 300,
            // Dumps and uploads a whole website; below the job timeout.
            // Copying all backups of a website between repositories (E-202)
            // moves the same data at most.
            self::SiteBackup, self::BackupCopy => 3600,
            // Read only, through the query worker.
            self::SiteBackups, self::SiteBackupFiles, self::PanelBackups, self::PanelBackupFiles => 40,
            // Dumps the panel database and uploads it (E-099).
            self::PanelBackup => 3600,
            // A safety backup first, then the restore (E-098).
            self::SiteRestore => 3600,
            // Downloads and checks a release, then starts the installer in
            // the background and returns (E-185).
            self::PanelUpdate => 900,
            // Receives a release archive over SSH and installs its scripts
            // (E-167).
            self::ServerScriptsUpdate => 900,
        };
    }

    /**
     * Runs in a terminal of its own on the server and asks questions
     * (E-216, E-218, E-276).
     */
    public function hasTerminal(): bool
    {
        return in_array($this, [self::MailcowUpdate, self::MailcowRestore], true);
    }
}
