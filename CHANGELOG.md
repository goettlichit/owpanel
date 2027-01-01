# Changelog

Alle wichtigen Änderungen werden hier festgehalten. Das Format orientiert sich an [Keep a Changelog](https://keepachangelog.com/de/1.1.0/).

Hier steht nur, was sich in einer Version für die Nutzer von OWPanel tatsächlich geändert hat: Panel, Installer, Serverskripte und Anleitungen. Pläne gehören in `docs/ROADMAP.md`, Entscheidungen in `docs/ENTSCHEIDUNGEN.md`; Änderungen an der Entwicklung selbst (Workflows, Release-Ablauf, interne Doku) stehen hier nicht. Der Abschnitt einer Version ist zugleich der Text ihres GitHub-Releases, den das Panel unter „Änderungen“ verlinkt.

## [Unreleased]

## [0.16.0] - 2027-01-01

Update from 0.15.0 from within the panel. Server scripts change; the panel brings the other servers up to date by itself afterwards.

### Changed
- The Mailcow update and restore show a terminal window with colours on the page of their task, and you type the answers right into it (E-276). The separate answer field is gone. Ctrl+C cancels after a second press.

## [0.15.0] - 2027-01-01

Update from 0.14.1 from within the panel. Server scripts change; the panel brings the other servers up to date by itself afterwards.

### Changed
- Images of Docker apps are checked only at the set time, daily, weekly or monthly, and projects with automatic updates install what was found right away (E-275). Until now the check ran at no fixed time and the update waited for the night.
- Automatic updates decide per container: one that waits for you no longer holds up the others of its project. Images without a version, such as many with `:latest`, are now installed as well; new features and major versions still wait. The panel shows why an image waits and when the next check comes.
- Servers search for updates once a day at about 5:00 (time zone of the server) and install them right away (E-274). Until now Debian searched at a random time of the day and installed only the next morning. Servers already set up get this with the update of the server scripts.

## [0.14.1] - 2027-01-01

Security update. Update from 0.14.0 from within the panel. No server scripts change.

### Added
- "OWPanel Status", a small app for the menu bar of the Mac that shows the state of all servers (E-273). It is built from the source under `macos/`; the documentation has a page "Mac app".

### Security
- `spomky-labs/cbor-php` 3.4.5: a crafted passkey request could use a lot of time and memory (GHSA-g5f9-xc77-6mhq). Data was not at risk.

## [0.14.0] - 2026-12-30

Update from 0.13.0 from within the panel. No server scripts change.

### Added
- `GET /api/v1/status` shows the state, load and updates of all servers and the open alerts, for your own displays (E-272). It only reads and needs its own right, "Read the status of all servers"; existing tokens do not get it.

## [0.13.0] - 2026-12-30

Update from 0.12.1 from within the panel. No server scripts change. Webhooks stay off until you enter an address under System → API → Webhooks.

### Added
- Webhooks under System → API (E-269): the panel reports to one HTTPS address, for example your homepage, when a customer's website is created, ready, failed, suspended, unsuspended, assigned, detached, moved to another domain or deleted, when its certificate expires soon or has expired, when a scheduled backup fails, and when a customer uses 80 % or 100 % of the storage in the package. Messages are signed, contain no personal data and are repeated up to five times over about 15 hours; after that administrators get a message. The page has a test button and a log of the last 30 days from which a message can be sent again.
- System → API lists every request of the API with its purpose, the right it needs and the tokens that may use it (E-271).

### Fixed
- Tables such as the list of websites no longer show needless scrollbars and a cut off last row in Safari; the table box grows with its rows.

## [0.12.1] - 2026-12-30

Update from 0.12.0 from within the panel. No server scripts change.

### Added
- API: each website has `backup` with `state` (`ok`, `failed` or `none`) and `last_success_at` (E-270), so the homepage can show the last backup to its customers.

## [0.12.0] - 2026-12-29

Update from 0.11.2 from within the panel. No server scripts change. Before the homepage creates customers through the API, enter its customer number for all existing customers; otherwise they are created a second time.

### Added
- API: create and change customers with the new right `customers:write` (E-266): `POST /api/v1/customers` and `PATCH /api/v1/customers/{id}` with number, name, company, email address, language and package. Personal data can only be written; no answer contains it. An existing `external_id` is answered with 409 and the ID of that customer, and nothing about the customer changes. Logins, Pocket ID, deleting and suspending stay in the panel. Existing tokens do not get the new right by themselves.
- If the homepage sends other data for an existing customer number, the customer list shows "data differs" and the customer page names the fields.
- Message "Customer created through the API" for administrators (e-mail, no push by default).

### Fixed
- Mailcow servers: after an update by hand the panel kept showing "Update available" (E-267). It now compares the installed Mailcow with GitHub every hour instead of every six, and "Check now" on the Mailcow page compares within a minute and refreshes the page. The page also shows the newest state on GitHub, and a failed check no longer shows an old result.

### Changed
- The customer number of the homepage accepts only letters, digits and `. _ -`, up to 64 characters. Older numbers stay valid until they are changed.

## [0.11.2] - 2026-12-29

Update from 0.11.1 from within the panel. Security release, update soon. No server scripts change.

### Security
- Security updates of dependencies: phpseclib 3.0.60 (13 advisories, among them GHSA-h5jj-mmf9-4f37), Livewire 4.4.14 (GHSA-cj62-77f8-5j8p), egulias/email-validator 4.0.7, Fortify 1.45.0 with passkeys 0.3.1, league/commonmark 2.12.1, Carbon 3.17.0, nette/utils 4.1.7 and spomky-labs/pki-framework 1.6.5.
- The limit for failed logins counts per account. Before, spellings of an address that the database treats as the same were counted separately (GHSA-j2hx-42rj-gx4f); the limit of 20 attempts per minute and IP address applied all along.

## [0.11.1] - 2026-12-20

Update from 0.11.0 from within the panel. No server scripts change.

### Changed
- Payment notice also on the customer's websites (E-265): administrators see a bar with a link to the customer on every page of such a website and a badge in the list of websites.
- System → API: name, rights and allowed addresses of a token can be changed without a new token (E-264); the expiry stays. The audit log keeps old and new values.

## [0.11.0] - 2026-12-17

Update from 0.10.12 from within the panel. Added servers get the matching scripts from the panel by themselves within about a minute. The update rewrites the panel's NGINX configuration (see Security).

### Added
- System → API: tokens for the panel's own API (E-261) with rights, expiry and an optional IP restriction; a token is shown once and stored only as a hash. The panel warns 14 days before a token expires. `GET /api/v1/token` lets another system test its token.
- API: read customers (by external or panel number), their websites with state, certificate and usage, and packages with their limits (E-262). Only customers' websites are reachable, and answers name no servers, paths or personal data; `panel_url` links each website in the customer area.
- API: set and remove a payment notice per customer (E-263). The panel shows it in the customer list, on the customer page and in the overview, reports it under Messages (e-mail, no push by default), and shows customers a fixed notice with a link to the customer portal set under System → Settings. Administrators can remove a notice; nothing is suspended.
- "Manage" links from the API carry `?login=pocket-id` when Pocket ID is set up, so a guest goes straight to Pocket ID and back to the website (E-263).
- Documentation: page "API" on owpanel.org in German and English.
- The audit log names the API token for changes made through the API and notes addresses locked out after too many failed API requests.

### Security
- The panel answers `/api/` over plain HTTP with 403 instead of redirecting, so a client set to `http://` fails visibly.
- Security updates of dependencies: Livewire 4.4.9 (GHSA-vw9g-2c4c-g767), Symfony error-handler, http-foundation, http-kernel, mailer, mime and routing 8.2.2 and serializer 8.1.15 (advisories of 2026-12-16), Guzzle 8.8.1 (GHSA-jxpx-53gf-mvvw), Vite 8.4.4 for building the assets (GHSA-p4f5-76q4-ffq7).

## [0.10.12] - 2026-12-14

Update from 0.10.11 from within the panel. Added servers get the matching scripts from the panel by themselves within about a minute.

### Changed
- Apps → Updates: one setting “Check and update images”, daily, weekly or monthly, replaces the check interval and the rhythm; 6 and 12 hours are gone. Per project a tick for automatic rebuilds and bug fixes replaces the mode selection; “automatic: everything” becomes rebuilds and bug fixes.

## [0.10.11] - 2026-12-13

Update from 0.10.10 from within the panel. Added servers get the matching scripts from the panel by themselves within about a minute.

### Added
- Apps → Updates: a rhythm for automatic updates, daily, at most weekly or at most monthly, counted from the last update; set for all projects, and per project where it should differ.

### Changed
- The overview shows update hints first, before “Online” for servers and before the running count for apps.

### Fixed
- Saving the Compose file of an app no longer resets the owner of its data folder, so images that run as their own user keep access to their data.

## [0.10.10] - 2026-12-12

Update from 0.10.9 from within the panel. Added servers get the matching scripts from the panel by themselves within about a minute.

### Added
- Messages show “Still open” at the top: the problems without an all-clear that make the number on the app icon, with a link to their message.

## [0.10.9] - 2026-12-12

Update from 0.10.8 from within the panel. Added servers get the matching scripts from the panel by themselves within about a minute.

### Fixed
- The imprint and privacy links of owpanel.org lead to the right pages.
- The panel as a Home Screen app reacts again after coming back from the background: it re-establishes the connection and, after a longer pause or an expired session, reloads the page unless something was typed into a form. A link that hangs is followed again, and the Home Screen app gets a reload button in the header.

## [0.10.8] - 2026-12-11

Update from 0.10.7 from within the panel. Added servers get the matching scripts from the panel by themselves within about a minute.

### Added
- Apps → Updates: check the images of all application servers every 6, 12 or 24 hours (24 by default), and per project update by hand, automatically for rebuilds and bug fixes, or automatically for everything, at a set hour (4:00 by default). Each update takes a backup first and goes back to the previous images if a container does not come up. Newer images are shown as rebuild, bug fix, new features or new major version from their version label.

## [0.10.7] - 2026-12-11

Update from 0.10.6 from within the panel. Added servers get the matching scripts from the panel by themselves within about a minute.

### Added
- Static websites: choose PHP or static (files only, no PHP-FPM pool) when creating a website and switch at any time under “Website”, also in the customer area. The website menu now has “Website” (type and owner), “Domain” (domain and www) and “PHP” (only for PHP websites). PHP files on a static website are neither run nor shown.

## [0.10.6] - 2026-12-11

Update from 0.10.5 from within the panel. Added servers get the matching scripts from the panel by themselves within about a minute.

### Added
- Messages in the panel: every message by e-mail or push is kept for 90 days with its whole text; a bell in the header shows the unread ones, and a push message opens its message instead of the start page.
- Search in the audit log: a term found in the action, the details, the object ID, the IP address or the user, plus a list of actions and a day.

## [0.10.5] - 2026-12-10

Update from 0.10.4 from within the panel. Added servers get the matching scripts from the panel by themselves within about a minute.

### Changed
- Warm grays with a touch of sand instead of neutral ones, for the page, lines and muted text and for the dark mode; cards stay white and status colors keep their meaning.

### Fixed
- After a task on the panel's own server, such as adding a domain, Safari no longer shows "the server unexpectedly dropped the connection": the page reloads only once the panel answers on a fresh HTTP/3 connection.

## [0.10.4] - 2026-12-10

Update from 0.10.3 from within the panel. Added servers get the matching scripts from the panel by themselves within about a minute.

### Changed
- Security: `laravel/framework` updated to 13.46.0, `guzzlehttp/guzzle` to 8.6.5 (with `guzzlehttp/psr7` 3.6.1) and `phpseclib/phpseclib` to 3.0.59; `composer audit` reported advisories for the versions before (published 2026-11-20 to 2026-12-09).
- While a Docker app does not run, its domains show the neutral page "temporarily unavailable" with status 503 instead of the bare error of NGINX; it disappears by itself once the app answers. The update writes the backends of existing app domains again for this.
- The server page of an application server also leaves containers stopped on purpose out of "x of y containers".

### Fixed
- Expired sessions are removed once a night instead of during requests, where the cleanup could deadlock with a parallel request and end it with an error 500.

## [0.10.3] - 2026-12-10

Update from 0.10.2 from within the panel. Added servers get the matching scripts from the panel by themselves within about a minute.

### Changed
- Containers stopped in the panel on purpose leave "x of y" in the app list and on the start page while they do not run; a project stopped entirely shows "stopped" in grey.
- "New project" can only set a project up without starting it, for projects needed now and then.
- The project page shows a container's own name from `container_name`, with the service below it; without one it shows the service as before.
- The state of Docker apps is read every five minutes and every 30 seconds while a container is still starting, instead of once an hour; "starting" no longer stays after setting up an app, and "project not fully running" comes sooner.

## [0.10.2] - 2026-12-10

Update from 0.10.1 from within the panel. Added servers get the matching scripts from the panel by themselves within about a minute.

### Changed
- Docker apps may give their containers fixed names with `container_name`, as long as no other container on the server has the name.
- Guide "Docker apps": moving data with `rsync --numeric-ids` and your own SSH key (`ssh -A`), or with `tar`.

## [0.10.1] - 2026-12-09

Update from 0.10.0 from within the panel. Added servers get the matching scripts from the panel by themselves within about a minute.

### Fixed
- "Remove server" tries deleting the subaccount up to three times when the Storage Box API of Hetzner does not answer in time, shows Hetzner's message if it still fails, and a new try no longer asks an already detached server again.
- After "Remove server" the page goes to the server list once the removal is done, instead of staying on the old server page.

## [0.10.0] - 2026-12-09

Update from 0.9.1 from within the panel. Added servers get the matching scripts from the panel by themselves within about a minute. Docker apps need a new application server; the panel server and existing servers get no Docker.

### Added
- Application servers: "Add server" offers "Application server" for Docker apps (fresh Debian 13 on amd64 in the private network). Joining sets up the panel's access, security updates, firewall, fail2ban, NGINX as backend, restic and Docker from Docker's package repository with automatic updates; no PHP, MariaDB or websites.
- Docker apps under the new menu "Apps", for administrators only: a project is a pasted Compose file with variables, stored encrypted in the panel and shown only on request. The server checks every Compose file before it starts (no extended privileges, host namespaces, `build`, named volumes, external networks, Docker socket, own ports or bind mounts outside `./data/`). "Take over existing" adopts a project directory already on the server.
- Domains for apps through the gateway with certificate, HTTP/3, WebSockets, upload size and timeout. The panel publishes the port on `127.0.0.1` only, can create the DNS records through the Hetzner API and asks for the certificate once DNS points to the gateway; DNS records it set go with the domain.
- Project page with containers, images, health and CPU and memory usage, refreshing every few seconds; start, stop and restart for the whole app or single containers; logs per container; editing the Compose file and the variables, with the previous version coming back if the app does not start.
- Notifications for apps: project not fully running, DNS of an app domain missing, certificate of an app domain expires, update available for a project. "Server unreachable" names the affected websites and projects.
- Image updates: every six hours the application server asks the registries whether newer images exist, without downloading anything. "Update" takes a backup first, then pulls and recreates the containers that were running, puts the previous images back if the app does not run, and removes the old images afterwards. Updates are by hand only.
- Backups of apps: the whole project directory on the server's schedule and retention, stopped briefly (default) or while running; "Back up now", restore of `data/` with a backup of the current state first, deleting single backups. Apps → Backups lists the backups of all projects and of deleted projects; a deleted project can be brought back from its newest backup.
- Apps → Network shows the Docker networks of each application server with subnet, gateway and the running containers with their addresses and ports.
- "Delete project" with the choice to keep the data directory and the backups.
- The daily comparison also reports app directories without a project and Compose projects not from the panel.
- The start page has an "Apps" card next to the servers, and the welcome card explains the page with buttons to create a website, a customer and a project.
- Websites → Backups lists the website backups of all servers; Server → Backups keeps backup target, schedule, retention and the panel backup.
- Guide "Docker apps" on owpanel.org with Pocket ID as an example and how to move from Nginx Proxy Manager.
- "Compare now" on the card of unknown leftovers runs the daily comparison of the server within the next minute.

### Changed
- After a restart of a server, notifications about stopped services and projects wait ten minutes, and a restart from the panel does not report the server as unreachable for 15 minutes.
- The menus of websites, customers, servers and apps list first and have "create" last, below a line.
- After a task the page reloads itself again; on the panel server one poll later, so Safari over HTTP/3 survives the reload of nginx.
- The gateway passes WebSockets for all websites.

### Fixed
- A task waiting for another one no longer stays pending for good when an error interrupts the end of the task before it; such tasks are skipped after five minutes, so the installer no longer waits ten minutes for them before the restart.

### Security
- Passkey libraries updated: `spomky-labs/pki-framework` 1.6.4, `spomky-labs/cbor-php` 3.4.3, `web-auth/webauthn-lib` 5.3.18.

## [0.9.1] - 2026-12-05

Update from 0.9.0 from within the panel. Added servers get the matching scripts from the panel by themselves within about a minute. A Mailcow server added with 0.9.0 installs restic by itself when its backup is set up under Server → Backups.

### Added
- Mailcow backups: a Mailcow server backs up Mailcow with its own `backup_and_restore.sh` (everything including mailboxes) on the server's schedule or with "Back up now", and keeps the backups with restic on the Storage Box like a website server. Server → Backups lists them; "Restore" runs Mailcow's restore with live output and lets you answer its questions. "Set up backups like the panel server" when joining works for Mailcow servers too.
- While the Mailcow update or restore runs, the log stands right below the answer field and highlights the question it waits for.
- The services on the server page include Docker on a Mailcow server, with a notification when it stops.

### Changed
- The log of a running task follows its newest lines in every browser; scrolling up stops that until you scroll back to the end.
- The services on the server page keep a fixed order: nginx, MariaDB, fail2ban, Docker, nftables, then PHP-FPM by version.

### Fixed
- After "Remove server" the page goes to the server list instead of showing "403 Forbidden"; the same applies to the page of a deleted website.

## [0.9.0] - 2026-12-04

Update from 0.8.1 from within the panel. Added servers get the matching scripts from the panel by themselves within about a minute. Blocklists get an additional chain for forwarded traffic on every server the next time they are loaded; nothing changes for servers that forward nothing.

### Added
- Mailcow servers: "Add server" offers "Mailcow server" next to "Website server". Joining sets up the panel's access, the automatic security updates, fail2ban for SSH and the host firewall; Docker, Mailcow and their published ports stay untouched. The panel shows state, load, Debian updates (with install and restart), snapshots, firewall with fail2ban and blocklists, SSH, DNS of the host name, tasks and logs, and sends the usual notifications. "Reconnect server" and "Remove server" work for them too.
- Server → Mailcow: the panel checks read only every six hours whether GitHub has a newer state and notifies once per new state. "Update Mailcow" runs `update.sh` on the server, shows its output live and lets you answer its questions; the update keeps running on the server when the page or connection closes.
- The firewall page of a Docker host lists the ports Docker publishes past the firewall.

### Changed
- The update list warns when Docker packages are among the updates, because installing them restarts Docker and its containers.
- The private address of a server ignores Docker's bridge networks.
- Blocklists also apply to traffic that a server forwards, such as to Docker containers.
- Log pages of a server work without PHP on the server.

### Security
- Laravel 13.45 fixes four advisories of 2026-12-03 in the framework (mass assignment guard, temporary signed URLs, validation of empty array keys).

## [0.8.1] - 2026-12-02

Update from 0.8.0 from within the panel. Added servers get the matching scripts from the panel by themselves within about a minute.

### Added
- A daily comparison finds website directories, users, configurations and databases on a server that belong to no website in the panel, for example after an interrupted move or deletion, and reports them on the server page and as a notification.

### Changed
- The connection card of a server also shows its private IPv4 address.

## [0.8.0] - 2026-12-02

Update from 0.7.0 from within the panel. Added servers get the matching scripts from the panel by themselves within about a minute.

**Note:** if a website was moved to another server before, the update assigns its databases to that server again in the panel; until then, database actions of such a website went to its old server.

### Added
- "Remove server" on the page of a website server without websites: removes the panel's access on the server and the server from the panel, optionally with all its backups and its subaccount on the Storage Box.
- "Reconnect server" on the server page: after a total loss, a newly installed machine takes over the server with a new host key, keeping its websites and backup target; the websites are then rebuilt from their backups.

### Changed
- The notification "Server unreachable" names the number of websites affected; for the panel server, which is the gateway of all websites, all of them.

### Fixed
- After restoring the panel, the websites on other servers are set up at the new gateway right away, and the own IPv6 of the websites is set up again.
- HTTP/3 now also answers at the own IPv6 address of a website.
- After moving a website, its databases stayed assigned to the old server in the panel, so database actions went there. They now move with the website; the update corrects earlier moves.

## [0.7.0] - 2026-11-30

Update from 0.6.0 from within the panel. Added servers get the matching scripts from the panel by themselves within about a minute.

**Note:** on installations that already have websites, the own IPv6 per website stays off. Switch it on under System → Gateway; AAAA records in Hetzner zones follow by themselves, records in other zones you change by hand as the DNS page of each website shows.

### Added
- Firewall of the gateway: a switch applies its blocklists on all other servers, too, newly added ones included. The lists are kept at the gateway; each server keeps its own exceptions.
- Website → Logs has a tab "Gateway" for administrators with the error log of the website at the gateway, e.g. when the server of the website does not answer.
- Own IPv6 per website: under System → Gateway each website gets its own IPv6 from the /64 of the panel server (ow38217 answers at `<prefix>::3:8217`), the gateway takes the whole /64 with one route, and AAAA records in Hetzner zones follow by themselves. On for new installations; existing ones switch it on there.

### Changed
- The certificate page shows more: issue date, lifetime, issuer, key type, the names covered, whether certbot renews it and when certbot runs next.
- The server tile on the overview groups the servers like the server list: gateway, website servers, application servers, observed.
- On the firewall page, the most refused addresses and "Check address" are at the end of the page.

### Fixed
- The certificate page showed the renewal state of the website's own server instead of the gateway, where the certificates live.
- When a task fails because of the connection, its log now shows the reason, not just the error code.

## [0.6.0] - 2026-11-29

Update from 0.5.0 from within the panel. Added servers get the matching scripts from the panel by themselves within about a minute.

**Note:** deleting a website now also deletes its backups on the Storage Box. If you still need the data of a website, export its databases and download its files before you delete it.

### Added
- Move a website to another server: under Websites → website → Move the panel copies its backups, builds it on the new server while it stays online, pauses it briefly for the last changes and switches the gateway. DNS stays as it is. If backups, files, size, rows per table and HTTP status match, the old state is removed together with its backups on the old server; otherwise it stays stopped until you remove it or move the website back.
- With more than one server, creating a website suggests the server with the most reserve (the smallest free share of disk, memory and CPU) and greys out servers that are offline. If the customer's package allows more storage than the chosen server has free, the panel points this out.
- Add server sets up backups like the panel server's: same Storage Box, directory and schedule, with an own subaccount for the new server. A checkbox, on by default, when the panel server has backups.
- The panel backup includes the certificates of the panel and of all websites; a restore puts them back, so no new certificates are needed.

### Changed
- After a panel update, servers get the matching scripts with the next status check instead of waiting up to 15 minutes; only a failed attempt is retried at most every 15 minutes.
- Deleting a website now also deletes all its backups on the Storage Box; the confirmation page says so.
- The uptime of a server reads “Uptime 3 days” instead of a wrong German form.
- The server list is grouped: managed by OWPanel (gateway, website servers) and not managed, each group with its number of servers and how many are offline.
- Updates no longer fill the disk: the installer keeps the active and the previous release and removes older ones, and `get-owpanel` removes the folders it unpacked on earlier runs.

### Fixed
- The icon of a running task turns again.
- Backups, restores and other steps with restic try again for up to 45 seconds when the Storage Box briefly refuses new connections, e.g. right after a move copied backups.
- Errors of the web interface reach the panel log again; when a worker had created the file first, the web interface could not write to it.
- Own web server rules now also work for websites on an added server; until now that server refused them as “website not found”.

## [0.5.0] - 2026-11-28

Update from 0.4.0 from within the panel. On the update the installer rewrites the configuration of every website; each one shows short tasks.

**Note:** websites on an added server are not backed up yet. Backups for these servers come with the next version; until then keep such websites on the panel server or back them up yourself.

### Added
- Add server: under Servers → Add server the panel shows a one-time code and the command `bash get-owpanel --join <panel domain> --via <private address>`. A fresh Debian 13 server in the same private Hetzner network becomes a website server: it loads the scripts from the panel over the private network, gets NGINX, PHP and MariaDB, is reachable from the public by SSH only, and its websites run through the gateway of the panel.
- When the server of a website cannot be reached, visitors see a neutral page “temporarily unavailable” instead of an NGINX error.
- The server list shows how long each online server has been running.

### Changed
- The firewall page shows the fixed ports by role: a website server is open to the public on SSH only and takes everything else from the private network.
- The DNS pages say when a zone is not in the Hetzner project of the token.

## [0.4.0] - 2026-11-27

Update from 0.3.0 from within the panel. On the update the installer rewrites the configuration of every website; each one shows two short tasks.

### Changed
- Every website now has two parts: the gateway on the panel server takes the visitors (certificate, HTTP/3, www, suspension page, access log) and passes them over an encrypted connection to the backend on the website's server (PHP, own rules, error log). On a single server both run there; visitors notice nothing, and PHP still sees their address and HTTPS. The installer converts all websites on the update; each shows two tasks, "Create website" and "Set up website gateway".
- Suspending a website shows the suspension page at the gateway first; deleting removes the gateway with the certificate first.

### Fixed
- After an update of the panel, the configuration of every website failed with "The server scripts have another version than the panel", with one notification each, because the panel still knew the version from before the update. A task now asks the server first and, if the scripts really differ, waits up to 30 minutes for the panel to bring them up to date instead of failing at once.

## [0.3.0] - 2026-11-27

Update from 0.2.2 from within the panel. First steps towards several servers; a single server keeps working as before.

### Changed
- Tasks for different servers run at the same time: three task workers (`owpanel-queue@1` to `@3` under `owpanel-queue.target`, number set by `OWPANEL_QUEUE_WORKERS` in `.env`, up to 8). Each server still runs one task at a time; a further task for the same server waits until the first has ended. System → Services shows the number of processes.
- The server status check asks the servers side by side, so a server that does not answer no longer delays the others.
- New page System → Gateway with the "Gateway addresses" (one IPv4, one IPv6) visitors reach the websites at. Left empty, the public addresses of the panel server apply as before. The DNS check of a website, "Create DNS records at Hetzner" and the hint before creating a website use these addresses.
- Server → Updates: "Newest version" is now called "Newest stable version", since it names the newest release, also next to a test build.

## [0.2.2] - 2026-11-26

Update from 0.2.1 from within the panel.

### Fixed
- Security: Symfony components `http-foundation`, `http-kernel`, `mailer`, `routing` and `serializer` updated to 8.1.12; `composer audit` reported advisories for the versions before (published 2026-11-24/25).
- Updating the panel from within: the update counts as done only when the installer has ended, not as soon as the new version runs; then the newest release is read again, and the green message "OWPanel x.y.z is installed" comes together with the reload of the page. The message "Update panel is done" right after the start is gone, as is a hidden message for the automatic-update switch.

## [0.2.1] - 2026-11-25

First release that can be installed from within the panel (from 0.2.0).

### Fixed
- System → Statistics: the buttons for 7 days, 90 days and 14 months and the links to a website work again; they kept the current choice (30 days, all websites).
- Server → Updates no longer shows an older "newest version" than the installed one after an update: the installer asks GitHub for the newest release at the end, and a stored version older than the installed one shows as "–" with a hint to check again.

## [0.2.0] - 2026-11-25

Updates from within the panel (E-185, E-187, E-188). From this version on, the panel updates itself and the scripts of its servers from signed releases; installations of 0.1.0 move to 0.2.0 once by hand with `get-owpanel`.

### Added
- The panel keeps the scripts of its servers on its own version (E-188): after every status check a server with other scripts gets `server-scripts-update`, at most every 15 minutes, also after being offline. Until then only backups, maintenance and reading tasks start there; other tasks fail with a clear message. The archive comes from the release folder; `panel-update --fetch-archive` loads it for installations with `get-owpanel`, and the installer of a test build writes an unsigned one. New alert "Server scripts outdated" after 30 minutes, with all-clear.
- Server script `server-scripts-update` (E-187): installs the server scripts of a release that the panel sends over stdin, signature first, checked against `/etc/owpanel/release-signers` before anything is unpacked; only `server/` and `VERSION` are used, installed by the new `setup-agent --keep-key`. Never an older release. Test builds (`unsigned`) only on servers whose installer was a test build itself (`/etc/owpanel/allow-unsigned`).
- Server script `panel-update` (E-185): `panel-update --version x.y.z` downloads a tagged release of the project from GitHub, checks its checksum and its signature against `/etc/owpanel/release-signers`, and runs the installer of the new release in the background (unit `owpanel-update`), after waiting up to ten minutes for running tasks. Only newer versions are taken. `panel-update --status` reports the state of the last update.
- Update the panel from within (E-185): under **Server → Updates** the card OWPanel links to the release notes of a newer version and installs it after confirming; the page follows the update and reloads when the new version runs. Optionally the panel installs patch versions by itself at night (at 4:47, a day after the release at the earliest, postponed while tasks run). New notifications "OWPanel updated" and "OWPanel update failed".
- The documentation explains uploads from the command line: `scp`, `lftp mirror -R` and `rclone` over SFTP, and why `rsync` does not work for website users.
- Own nginx rules per website (E-184): under Website -> Web server administrators add extra response headers ("Name: value", e.g. HSTS or a Content-Security-Policy) and blocked paths (a folder ending in /, or exactly one file; answered with 404). The new script `site-nginx` checks every line against strict patterns, writes it in a fixed form, tests nginx and keeps the previous rules if nginx refuses. There is no free nginx text. A rebuild from a backup writes the rules again.

### Changed
- Server → State lists the services one below the other, with the PHP-FPM versions in a second column.
- The documentation starts with a choice between "Documentation for administrators" (`/docs/admin/`) and "Documentation for customers" (`/docs/customer/`); the sidebar shows only the pages of one of them, under a plain heading. The panel's "Documentation" link for administrators leads to `/docs/admin/` (E-183).

### Fixed
- Server → Updates: "Last update" shows "–" instead of nothing before the first update of the panel.
- Security: `web-auth/webauthn-lib` (passkeys) updated from 5.3.12 to 5.3.14; `composer audit` reported six advisories for versions below 5.3.13, among them metadata and attestation trust path checks.
- "Correct all" on the DNS page no longer ends in "504 Gateway Time-out": the panel waited up to 30 seconds per record (twice when the TTL changed) for Hetzner. A request now waits at most 40 seconds in total; changes Hetzner is still applying then count as done, and the message says to check again in a minute.

## [0.1.0] - 2026-11-23

First public release. It runs as a single server (standalone); the history before this release is not public (E-181).

### Added
- The installation guides show the SHA-256 checksum of `get-owpanel`, and a test keeps it in line with the script (E-071, E-180).
- Documentation for customers (E-178): the website documentation has the groups "For administrators" and "For customers"; seven new customer pages (getting started, website, PHP, databases, cron jobs and logs, backups, moving a website). Customers see "Help" in the panel footer, leading to these pages in their language or to an own help page set under System -> Settings.
- Documentation: websites send mail over SMTP with their own credentials; OWPanel does not relay mail and `mail()` fails (E-177).
- Compression, browser cache and session cookies (E-176): NGINX compresses text responses of the panel and all websites with gzip; websites let browsers keep CSS and JavaScript for 7 days and images, fonts, media and PDF for 30 days. PHP sessions of websites use `HttpOnly`, strict mode and `SameSite=Lax` cookies, `Secure` while a certificate covers the website; applications can still change these values.
- Faster pages (E-175): the installer writes Laravel's caches (`artisan optimize`); the firewall bans and blocklists, server and website logs and the SSH page load what they read from the server after the page has shown; the index of a blocklist stays in the file cache until the list changes; the SFTP page asks sshd at most every ten minutes.
- PHP settings per website (E-173): memory per request, largest upload, longest run time and showing errors, for administrators and the customer of the website, within the package. Packages get limits for these and the PHP processes per website (new packages: 512 MB, 128 MB, 300 s, 10 processes); a change applies at once. The values are php_admin_value and cannot be raised by `.user.ini`.
- fail2ban jail `owpanel-hidden` (E-174): NGINX writes refused requests for hidden files such as `.env` or `.git` of all websites and the panel to `/var/log/nginx/owpanel-hidden.log`; an address with 5 of them within 10 minutes is banned from the web ports for 24 hours. The firewall page names the jails.
- PHP version per website (E-172): PHP 8.5 (default) or 8.6, chosen when creating a website and switched by administrators and the customer of the website. Older versions are not offered. Further versions are installed only as final releases from sury.org; `php` stays on 8.5 for the panel and tools, cron jobs use the website's version. `server-status` reports the installed versions, shown under Server → State.
- Placeholder page for websites (E-171): while `htdocs/public` has neither `index.php` nor `index.html`, nginx shows a bilingual page with the domain for the start page instead of 403, also after the customer deleted everything. The page lives under `/var/lib/owpanel/welcome/`; an own one can be placed as `/etc/owpanel/site-welcome.html` (`@DOMAIN@` is replaced). The installer now writes the configuration of all websites again on every run except first installations and restores (`owpanel:refresh-sites`, `site-create --existing`), so new templates reach existing websites.
- Blocklists in the firewall (E-170): under Server -> Firewall up to ten HTTPS blocklists per server, each with an optional name, checked for their format when added and fetched again every hour, every 6 hours or once a day (`owpanel:blocklists`). `server-blocklist` loads them into an own table `inet owpanel_block` that only drops, after the fail2ban exceptions and the panel's addresses. A list that fails twice in a row raises the notification "Blocklist cannot be fetched" (group Security), with an all-clear on the next success. Refused addresses are counted on the server (`hits4`/`hits6`, kept across list updates, seven days without a hit and they drop out); the firewall page shows the 20 most frequent with their lists and the hits per list. The card warns when own addresses (servers, the current address, "Never ban") are on a list, and "Check address" looks up any single address.
- Signed releases (E-167): a separate GitHub Actions job without build code signs every archive with `ssh-keygen -Y sign` (secret `OWPANEL_RELEASE_SIGNING_KEY`, public key in `release-signers`). `get-owpanel` checks the signature: releases without a valid one are refused, unsigned test builds install with a warning. The installer keeps the key in `/etc/owpanel/release-signers` for later updates of the server scripts.
- Version of the server scripts (E-167): `setup-agent` writes the archive version to `/opt/owpanel/VERSION`, `server-status` reports it as `scripts_version`, and Server -> State shows it with a hint when it differs from the panel. `server-status` also reports the fingerprints of the keys in `/etc/owpanel/release-signers` as `release_keys`; Server -> State shows them with a green check when they match the `release-signers` of the panel's own release, and a red warning when not.
- Server -> SSH (E-155): shows whether administrators may log in over SSH with a password and which login accounts have a key, and turns password login off (refused while an account has no key) or on again with the new script `server-ssh`; SFTP customers keep their password. The SFTP page warns administrators when `AllowUsers`/`AllowGroups` keep `owpanel-sftp` out.
- Updates by hand (E-154): "Check now" refreshes the package lists first, "Install all" installs the listed updates with the new script `server-upgrade` (dist-upgrade, keeping changed configuration files). The update page of the panel server shows the installed and the newest published panel version, with a disabled "Update panel" button until milestone 8.
- Server -> DNS (E-153): A and AAAA of the server's host name, checked and set in a Hetzner zone like for websites, and reverse DNS (PTR) of its IPv4 and IPv6 address, shown with a check that the name points back and, for Hetzner servers, set or reset through the Hetzner Cloud API.
- One way to follow server tasks (E-152): pages stay where they are, the button that started a task shows a spinner with what is happening, and the page reloads when the task is done, with a green or red message (failed tasks link administrators to the log). No more jump to the task page; status badges only appear after a failure.
- Suspend websites (E-127, E-151): new page "Suspension" of a website with an internal note and the option to lock the customer's access. The new scripts `site-suspend` and `site-unsuspend` show a neutral page with HTTP 503 (Let's Encrypt path stays open), rest PHP-FPM and cron and lock SFTP, and bring back exactly the previous state. While suspended, customers can only look and administrators can only unsuspend, delete, back up, restore and export; pages show a banner and disabled forms. A rebuild from a backup suspends the website again.
- Test builds and website builds are kept 7 instead of 30 days; 30 days had filled the artifact storage, so new builds failed. `get-owpanel --dev` now warns when the newest build of the branch failed or is still running, instead of silently installing an older one.
- A locked customer access now shows a red message above the sign-in form instead of a hint under the address field, which looked like wrong credentials (E-151).
- The installer asks for the host name on a first installation (E-150): it shows the current name, keeps it or sets a new one in `/etc/hostname` and `/etc/hosts` with a rollback on failure, tells cloud-init to keep it, and reminds of the reverse DNS; unattended runs use `--hostname`.
- Storage per customer (E-126, E-149): the base setup turns on Linux user quotas for `/var/www` on ext4 (`/etc/fstab` checked with `findmnt --verify`, rollback on failure); the new scripts `site-usage` and `site-quota` measure files and databases every 15 minutes and give each website the hard limit "own files + free space of the customer". Customers see a bar with used and free (orange from 90 %, red from 100 %), an info box and the usage per website; when full, new databases and imports are disabled. Administrators see the bar and the usage per website under customer -> Package, the column "Used" in the website list, the usage in every website overview and the notification "Customer storage full" with an all-clear. A restore lifts the quota of its website while it runs.
- Push delivery log (E-147): under Account -> Notifications each device lists its last 20 push messages with time and the answer of the push service (accepted, rejected with code, not reached) and the failed attempts since the last accepted one; every delivery is also logged by the query worker without endpoint, keys or content
- Visitor statistics under System -> Statistics (E-148): visitors and page views per website, counted hourly on the servers from the nginx access logs by the new script `site-stats` (up to 14 days back the first time), without scripts or cookies on the websites and without storing addresses; table of all websites (today, 7 and 30 days), bar chart for 7, 30 or 90 days or 14 months and the most visited pages; kept 14 months; administrators only
- Backups in the customer area (E-145): see the backups of the own websites, back up now and restore whole or in parts, together within the daily limit of the package (`daily_self_service`, counted over all websites of the customer, administrators not counted); the page shows how many are left today. Switching the automatic backup and rebuilding stay with administrators
- Used-up package limits disable the forms in the customer area with the reason in the same card: no package, all databases or cron jobs in use, today's backups and restores used up (E-146); customers get the shortest allowed preset as suggested schedule
- Databases and cron jobs in the customer area (E-144): create and delete databases, credentials, new password, the database tool, export (with download) and import; create, change, pause and delete cron jobs. Package limits apply without a way around them for customers; a cron job beyond the limit can only be deleted. Customers see no task lists, task links or script errors
- Websites in the customer area, part 1 (E-143): under My websites each website has its own menu with an overview (domain, certificate and HTTP/3, request a certificate, www on and off), a DNS check without changes and without the Hetzner zone, SFTP and logs. No servers, Linux paths or task logs; customers see the state of their tasks without the log. The pages of the administration now also need the role administrator, `/my` the role customer (route middleware `role`)
- Package limits are enforced (E-139): websites, databases and cron jobs per customer and the shortest cron interval, worked out from any schedule, not only the presets. A website belongs to a customer, to the administration or to nobody; only websites of a customer with a package have limits. Administrators see the broken limit and may "Save anyway" (audit `package.limit_exceeded`); customers are refused, cannot create anything without a package and can only delete a cron job beyond their limit. Presets beyond the limit are marked, cron and database pages show the package, unassigned websites and customers without a package get a note
- Pocket ID for customers on the page "Access" (E-138): allow or revoke it there; with an optional Pocket ID API key under System -> External services (checked, encrypted, scopes users:read, users:write, users:login-codes) the panel finds the customer by email and links him after confirmation, or creates him in Pocket ID and links him at once, shows a login link for the passkey (72 hours) or lets Pocket ID send it, and unlinks. The user list points to the customer page for customers; when creating an access, "Also create in Pocket ID and send a login link" does all of it in one step (E-141); a Pocket ID account linked elsewhere is named in the message
- "New start password" in the card for the customer access (E-140): a random password shown once that the customer must change at his next login; the old password and an open invitation stop working, open sessions end, audit `customer.password_reset`
- Access to the customer area on the customer page (E-128): create one account per customer with an invitation link (72 hours, once, only its SHA-256 stored) or a start password shown once; send the invitation again, lock and unlock (E-127: password and Pocket ID logins refused after a correct password, open sessions ended), delete with the address as confirmation. A customer with an access cannot be deleted. Customers start in their own area "Meine Webseiten" with their websites; "Mein Konto" stays in the user menu. The customer page names why a customer cannot be deleted (websites, access or both)
- Packages under Customers -> Packages (E-125): limits for a whole customer for websites, storage (files and databases together), databases, cron jobs, the shortest cron interval and backups and restores the customer starts per day; every limit may be unlimited. A package is assigned on the customer page or when creating a customer; the customer page shows what the customer has against the limits and marks what is over, the customer list shows the package or "no package". A package in use cannot be deleted. Enforcing the limits follows with the customer area, storage with the quota
- System -> Services (E-133): state of the task worker, the query worker and the scheduler, worked out by the panel itself from a check job the scheduler puts into each queue every minute (running, working, paused, not responding), with the job in progress, waiting and failed jobs; restart of the workers (`queue:restart`), pause and resume per queue (`queue:pause`, `queue:resume`) with a notice on every page while paused. Administrators only, in the audit log
- A www address whose certificate is missing shows as "No certificate" in orange on the website page instead of "Active"
- Change the domain of a website (E-112): files, databases, SFTP, cron jobs and backups stay; with a certificate, the one for the new domain is requested first while the website keeps answering at the old domain, and if Let's Encrypt refuses, everything stays as it was. `site-create --previous-domain`
- Network traffic per network card under Server -> Load when a server has more than one, e.g. the public interface and a Hetzner private network (E-111): `server-status` reports each card with its counters and marks the one with the default route as public
- www address for websites (E-110): when creating a website or later, www.<domain> answers too and redirects permanently to the domain; with a certificate, a new one covering both names is requested at once, falling back to the domain alone if Let's Encrypt refuses www; turning it off requests a certificate for the domain alone. `site-create --www`, names are checked against all other websites and the panel
- Project website with an introduction and documentation in German and English under `website/` (E-109): static pages in the look of the panel, built with `npm run build`, all assets served locally; GitHub Actions builds it as artifact `owpanel-website`. The website lives at https://owpanel.org; the panel's footer links "OWPanel" and "Documentation" there by default
- "Back up now" at the top of Server -> Backups, only while the server is connected: all websites and, on its server, the panel; the page stays and shows each backup waiting and running until it ends. Server -> Backups shows the backup target with "How backups work" next to it, below them, across the full width, the panel backup (ID, automatic backup, kind, time with result, three per page) and then all websites alphabetically (website, automatic backup, kind of the last backup, time with result). Server -> Snapshots likewise: schedule with the rules next to it, below them runs and snapshots, five per page; "Create snapshot now" only while daily snapshots are on. Task lists update waiting and running tasks by themselves, and a running task turns its icon;
- Rebuild websites that the panel knows but a server lost, e.g. after the panel was restored on a new server (E-106): the installer asks for it after choosing the panel backup and, if updates need a restart, offers it once the rebuild has ended, showing its progress; Server -> Backups lists missing websites with "Rebuild from backups", which first puts back the server's own firewall rules and fail2ban exceptions; a single website can be rebuilt from its newest or a chosen backup. Each step (create website, databases, restore, cron jobs, SFTP, certificate) is a task of its own that waits for the one before it and is skipped if that one failed. `server-status` reports the websites present, `site-restore` accepts `--snapshot latest`
- The note under System -> Backup that the panel was restored from a backup can be hidden; the backup stays marked in the list of panel backups, and the next restore shows the note again
- More notifications (E-104): backup, snapshot and restore finished, server restarted, updates installed, and every failed task; each can be switched off per channel
- Backups more often than daily: per server every 12, 6, 3 or 1 hours from the backup time on, with hourly retention (E-103)
- The installer offers a restart at the end when updates need one, e.g. a new kernel; it waits for the panel's tasks first. Options `--reboot` and `--no-reboot` for runs without questions
- Notifications by email and push for administrators under Account -> Notifications (E-101): backup or snapshot failed, server unreachable, restart required, disk almost full, certificate expiring; once when a problem appears and once when it is resolved; choice per event and channel; quiet hours whose messages arrive together afterwards; devices with test message. The panel can be installed as a web app (manifest, service worker); Web Push is implemented in the panel itself (RFC 8291, RFC 8292) without new dependencies
- The installer lists the last ten panel backups with time and ID when restoring, the newest as default, and names the chosen one in its summary; the panel shows under System -> Backup which backup it was restored from and marks it in the list of panel backups
- Backup settings per server under Server -> Backups, like snapshots: Storage Box, directory, access from outside, time and retention, with the live state; the values set so far for all servers are taken over. System -> Backup keeps the API token, the overviews and the emergency data (E-100)
- Server -> Backups lists the websites of a server with their nightly backup and last backup; System -> Backup has a card "Backups der Server" next to the snapshot overview
- The server list shows for each server whether daily snapshots and nightly backups are on, with a link to their settings
- Backup of the panel itself: database, .env, installer settings and the worker's SSH key, nightly, right after the panel's server is connected and by hand, listed under Server -> Backups of the panel's server, where each backup shows its files (`panel-backup-files`). New scripts `panel-backup` and `panel-backups`; on a first installation the installer offers to restore the panel from that backup instead, see docs/WIEDERHERSTELLUNG.md; "Download emergency data" gives all repository passwords and subaccounts as a text file (E-099)
- Restore a website from a backup: everything, files only, databases only, or a single folder, file or database; the server backs up the current state first. Each backup has a page that shows its folders and databases. New scripts `site-backup-files` and `site-restore`; the base setup installs rsync (E-098)
- The list of backups loads after the page with a note that the server is reading from the Storage Box
- Retention (E-092): failed sign-ins in the audit log 90 days, other entries one year; "stay signed in" 30 days; journal and panel logs 14 days
- System -> Settings with links to imprint and privacy policy, shown in the footer of every page (E-091)
- Nightly restic backups of websites (files and databases) to a Hetzner Storage Box, backup by hand, list per website; new scripts `backup-setup`, `site-backup`, `site-backups` (E-096). Each server gets its own Storage Box subaccount, created through the Hetzner API; the Storage Box is chosen from the project, no password needed; subaccounts only accept logins from the Hetzner network unless allowed otherwise (E-097). Snapshot and backup settings live on their own page System → Backup, whose server list updates while servers connect
- Hetzner Cloud snapshots per server with schedule, retention and "snapshot now"; API token under System -> Settings (E-095)
- Outgoing mail over SMTP under System -> Settings with a test mail, and "Forgot password" by mail when it is set up (E-094)
- Tasks and logs of a server in the server menu, panel logs under System; the area "Tasks & logs" in the top bar is gone (E-093). Finished tasks are deleted after 90 days
- Firewall page per server (E-090): own port rules for everyone or one address or network, confirmed automatically or rolled back after 60 seconds; fail2ban exceptions with "add my address" and current bans with unban; new scripts `firewall-rules` and `server-fail2ban`
- SFTP per website (E-089): password, SSH keys or both, locked into the website directory with `internal-sftp`; new script `site-sftp`, sshd drop-in and group `owpanel-sftp` from the base setup
- Cron jobs per website (E-088): presets, edit, pause, delete; new script `site-cron` writes `/etc/cron.d/owpanel-<user>`; output in the website logs under Cron
- Area Tasks & logs (E-087): logs of the panel (web, task worker, query worker), of servers (sign-ins, fail2ban, nginx, journal; new read-only script `server-logs`) and of websites; website menu with separate Tasks and Logs
- Customers (E-084, E-085): list, create, edit, delete with first name, last name and optional company; panel customer number K10001 … next to the customer number of the homepage; assign websites to a customer on the website page or when creating it
- Logs & tasks of a website (E-086): nginx access log, error log and PHP messages with a switch at the top, plus all tasks of the website; new read-only script `site-logs`
- Database export and import as SQL file (E-082): scripts `db-export` and `db-import` as the database user, streamed by the queue worker; download for 24 hours, uploads up to 256 MB
- Database tool in the panel instead of phpMyAdmin (E-079): tables with size, table content page by page with sorting and column overview, and an SQL console; runs `db-query` as the database user over SSH from the new query worker `owpanel-query`
- User management under System → Users: list accounts, add administrators with a start password that must be changed at the first sign-in, delete accounts (E-081)
- Overview: the tile "Customers" became "Websites" with certificates and databases; "Users" links to the list
- Task pages have a blue back button at the top right to the object of the task (E-083).
- Project documentation for concept, architecture, design, security, and roadmap
- AGPL-3.0-or-later license
- Concept for customer accounts, generated Linux users, REST API, and webhooks
- HTTP/3 and QUIC concept with nftables firewall rules including UDP 443
- Server scripts for the `owpanel-agent` user, sudo rules and base services on Debian 13
- First script tests with bats
- Script `site-create` for PHP websites with a panel-assigned user (`ow10000` to `ow59999`, the number is also UID and GID), PHP-FPM pool and optional Let's Encrypt certificate
- Script `site-delete` that removes a website completely
- Debian's default PHP-FPM pool is replaced by a pool without access to websites
- GitHub Actions workflow that runs ShellCheck and the bats tests
- Acceptance test script for a disposable test VM
- Package sources for PHP 8.5 (packages.sury.org) and NGINX stable (nginx.org) with pinned signing keys
- nftables firewall with its own table, UDP 443 for HTTP/3 and automatic rollback unless confirmed within 60 seconds
- HTTP/3 over QUIC for sites with a certificate, with a fixed QUIC key, larger UDP buffers and shared security headers
- Script `server-timezone` and NTP time synchronization during provisioning
- Automatic updates with unattended-upgrades for Debian security fixes, nginx.org and sury.org
- Laravel 13 panel skeleton in `panel/` with Tabler, Tabler Icons and Inter served locally, light and dark mode, German and English, and a permanent link to the source code
- Sign-in with password and two-factor authentication (Laravel Fortify), mandatory for administrators, with recovery codes and limits for failed attempts
- Roles `admin` and `customer`, customers table, ULIDs for users and customers
- Audit log for sign-ins, failed attempts and changes to two-factor authentication and passwords
- Appearance switch (system, light, dark) stored on the account
- `php artisan owpanel:create-admin` for the first administrator
- Two-row header in the style of goettlich.it with greeting, icon buttons for language and appearance, user menu, and a side menu for the selected object
- Round "Plakette" logo and SVG favicon
- First and last name instead of a single name field
- Unified style: tinted card headers by purpose, actions in card footers, feature cards with status badge, coloured badges in the audit log
- Users can change their own first and last name
- Coloured key figures on the overview for administrators: users, customers, failed sign-ins and two-factor status
- GitHub Actions workflow for the panel with code style, tests, vulnerability audit and licence check
- Harmless server script `panel-test` with its sudo rule, to test the way from the panel to a server
- Servers and server tasks: SSH with phpseclib and a fixed Ed25519 host key, an allowlist of scripts, a queue job that runs each task exactly once, and a task view whose log follows the running script (Livewire)
- Content and header centred in the window, messages as toasts at the top centre under the header
- Sign-in pages share the panel's header with logo, language and appearance
- Footer as a band of its own with description, help links and system facts for administrators
- Installer `install` for a fresh Debian 13 server: asks for domain, time zone and the first administrator, sets up the panel as `ow10000` with HTTPS and HTTP/3, the queue worker as `owpanel-worker` and the own server as first server
- Release archive with PHP packages and built assets, built by GitHub Actions (`scripts/build-release`)
- Toasts when a server task starts and when a watched task finishes
- Public IPv4 and IPv6 of each server, filled in by the installer
- Coloured installer with numbered questions and steps, a summary before it starts, and new questions instead of an abort on invalid input
- Databases per website: create a MariaDB database with its user, show the password after confirming your own, set a new password, delete; the password reaches the server only on stdin (`db-create`, `db-delete`), and deleting a website deletes its databases (E-078)
- Uniform cards: every card has a coloured line at the top, only security relevant and irreversible actions tint the header; the welcome card spans the top of the dashboard (E-077)
- Updates and certificates: pending and recently installed updates per server, a central hint on the dashboard, the server list and the server page, a restart button (`server-reboot`), requesting a certificate for HTTP-only websites, certificate expiry and renewal state with a warning 20 days ahead (`server-updates`, `site-certificates`)
- Server state and load: full host name, online/offline state, system data, reboot hint and charts for CPU, load, memory, disk and network over 1 hour, 24 hours and 7 days, from the new read-only script `server-status` that the scheduler runs once a minute (`owpanel-scheduler.timer`)
- Websites in the panel: create a PHP website with an optional Let's Encrypt certificate and HTTP/3, retry a failed creation, and delete a website after typing its domain; both run `site-create` and `site-delete` as server tasks with status and log
- Bootstrap script `get-owpanel` that downloads a release or test build, checks its checksum and starts the installer
- `php artisan owpanel:ssh-key` creates the panel's SSH key, `php artisan owpanel:add-server` adds a server with its host key from a file

### Changed
- The repository moved to `goettlichit/owpanel` (E-179) and starts public with a fresh history and a new release key `SHA256:nyG5UqHzb6roksup2dgAXJoWO57px1eDWM2zLWh+z4E` (E-181). The installer updates the source address in an existing `.env` and writes the new key to `/etc/owpanel/release-signers`.
- The overview of a website shows only its details; "Website and domain" (domain, www address, customer) and the certificate have their own pages in the website's left menu, and "Delete website" is the last menu entry instead of a card (E-137)
- The panel no longer asks for the password a second time (E-135): settings, users, sign-in and security, linking Pocket ID, showing database and SFTP passwords, the emergency data and two-factor setup open directly; the confirmation with Pocket ID (E-121) is gone
- The German interface and the German guide say "Webseite" and "Webseiten" instead of "Website" and "Websites"; English is unchanged
- A customer has his own left menu like a website (E-136): overview with key figures and his websites, master data, package, access and delete, each on its own page
- German texts address customers formally and administrators informally (E-132): sign-in, password reset, two-factor, password confirmation, My account and the reset mail use "Sie"; administrator pages use "du"; texts for features customers will also get avoid a direct address
- Lists open their entries through the name or number, without a button with an eye (E-131): customers through the customer number, the websites of a customer through the domain, tasks through their name, audit log entries through the action. The eye stays only for "show password"
- System -> "API tokens" is now called "External services" (E-123) at `/settings/services`. The panel's own API will get System -> API in milestone 7.1
- Websites lists the websites without customer first, then, below a thicker line, the assigned ones; both alphabetically by the readable domain
- The panel's logs under System -> Logs explain that they only hold warnings and errors; what the panel did is listed under Tasks
- After "Check now" under Server -> Updates, "Last checked by the panel" reads "Checking …" instead of an empty value and reloads the page once the check is done
- Same colours everywhere (E-108): snapshot runs show their trigger as a badge (automatic blue, by hand green) and "Succeeded" instead of "Done"; System -> Backup has Hetzner API and emergency data on top, snapshots and backups of the servers below, and the line on top of each card shows its state (blue not set up, green in order, orange connecting, red failed), as do the schedule card under Server -> Snapshots and the backup target under Server -> Backups
- The scheduled website backup is called "automatic" instead of "daily", and the website's backup page, the list of its backups and System -> Backup name the interval of its server (E-103)
- The emergency data and System -> Backup say plainly that the subaccount password is not stored and must be set anew in the Hetzner Console before a restore; the steps no longer ask for "Save and connect"

- Uniform notices (E-083): feedback on actions only as toasts (at least 8 s, longer for long texts, paused on hover), page states as cards; no automatic return from task pages.

### Fixed
- Websites accepted uploads of at most 1 MB, the default of nginx; `client_max_body_size` now follows the upload setting of the website (E-173).
- PHP-FPM 8.6 did not start: the idle www pool of every version listened on the same socket. Each version now has its own (`owpanel-idle-<version>.sock`), and the pool is written before PHP-FPM starts.
- A further PHP version whose PHP-FPM does not start (seen with PHP 8.6) stopped the base setup. It now gives a warning, is switched off and is not offered; `server-status` lists only running versions (E-172).
- The base setup failed on a fresh Debian with `unexpected_error` in the quota module: `/var/www` did not exist yet, and `findmnt --target` fails for a missing path. The module now creates it first and falls back to measuring only if the file system stays unknown.
- The installer's DNS check for the panel domain asks DNS only. With the host name as panel domain, `/etc/hosts` answered 127.0.1.1 and the check failed although DNS pointed to the server.
- The message "backup finished" names only the backups started together in one run: a website created after the night's run gets its own message with its own duration, and the panel's first backup after connecting the Storage Box no longer appears twice
- After the first restart following the installation, all times stored before showed one hour too late (e.g. tasks "in the future") and the restart hint stayed up to two hours: MariaDB converted TIMESTAMP columns with the server's new time zone. The panel now uses UTC for its database session
- After restoring the panel, System -> Backup did not say which backup it came from: the settings were read from the cache in the restored database; the installer now clears it. The panel server's backups now connect again by themselves at the end of the restore instead of by "Save and connect"
- Server -> Backups: the status of the last backup sits below its time, so the table no longer runs off the card
- On a fresh server the installer failed or stood still while apt-daily and unattended-upgrades installed the first updates. A first installation, a restore included, now pauses the automatic updates, installs all pending updates itself before the base services and again at the end, has the panel check the update state anew and offers the restart; the automatic updates resume after that restart. Other scripts pause them only while they install packages; installs are tried up to three times (E-102)
- Restoring the panel in the installer failed with "unable to start the sftp session": SSH could not ask for the subaccount password inside restic. The installer now asks for it itself, hands it to SSH with sshpass, tests the login first with a clear message, and accepts the home directory from the emergency data as repository
- Moving the backup or snapshot time later on the same day now runs it again at the new time; a run counted for the whole calendar day before

- "Package lists updated" also shows a date when apt does not write update-success-stamp; the newest Release file counts as well.
- The reboot hint disappears within a minute after a restart instead of waiting for the hourly update check (E-080).
- Copy buttons also work when the panel is reached over plain HTTP (no Clipboard API outside a secure context).
- The task page shows the website label in its details (missing translation key).
