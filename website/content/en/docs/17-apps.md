---
title: Docker apps
description: Your own services as Docker projects on an application server, with domains, backups, updates and network; Pocket ID as an example and moving from Nginx Proxy Manager.
group: Operation
icon: brand-docker
slug: apps
---

Besides websites, OWPanel runs your own services as Docker apps, such as Pocket ID, a wiki or a monitoring tool. An app is a Docker Compose project on a separate **application server**. Visitors reach it through the panel's gateway with a certificate and HTTP/3, just like websites. Apps are for administrators only; customers do not see them.

## How it fits together

```
Visitor ─HTTPS/HTTP3─▶ Gateway (panel server) ─TLS, private network─▶ Application server ─▶ 127.0.0.1:<port> ─▶ Container
```

- **Apps run on application servers only.** The panel server gets no Docker, not even in an installation with a single server. An application server holds no websites and no databases.
- **Each app has its own directory** `/srv/owpanel/apps/<name>/` with the Compose file, the variables and the folder `data/` for all its data. The Compose project is called `owpanel-<name>`.
- **The panel assigns the ports.** Containers publish nothing themselves; the panel gives each domain a port from 20000 to 29999, on `127.0.0.1` of the server only. From outside, the application server is reachable over SSH only.
- **Every Compose file is checked** before it starts. Not allowed are extended privileges (`privileged`, `cap_add`, devices), the network or other namespaces of the host, `build`, named volumes, external networks, the Docker socket, `ports` and bind mounts outside `./data/`. Own names with `container_name` are allowed as long as no other container on the server has the same name; simplest with the project name in front, such as `mailarchiv-db`. If the server refuses, the reason is in the log of the task.

## Joining an application server

1. Create a fresh server with **Debian 13 on amd64** in the same private Hetzner network as the panel server. arm64 is not supported for application servers, so that all apps use the same images.
2. Under **Servers → Add server**, choose **Application server** and run the command shown as root on the new server, as described under [Multiple servers](docs:multi-server).
3. Joining sets up access, security updates, the firewall, fail2ban, NGINX as backend, restic and Docker from Docker's package repository. Docker then updates itself with the automatic updates.

The server then appears in the server list under **Application servers**, and under **Apps** you can create projects on it.

::: tip
Set up a backup target for the application server too, under **Servers → (server) → Backups**. Without one there are no backups of the apps and none before an update.
:::

## Creating a project

Under **Apps → New project**:

| Field | Content |
|---|---|
| Application server | Where the project runs. |
| Project name | Lowercase letters, digits and hyphens, 2 to 32 characters, such as `pocket-id`. It stays; directory and Compose project are named after it. |
| Compose file | The file as Docker Compose reads it, but without `ports`. Data only as a bind mount under `./data/`, such as `./data:/app/data`. |
| Variables | One variable per line, `NAME=value`. They go into the Compose file with `${NAME}`. |

**Create and start project** checks the file on the server, pulls the images and starts the containers. With the tick **Only set up, do not start** it only creates the containers, for projects needed now and then. With large images this can take a few minutes; the task shows the progress.

::: info
The panel stores the variables encrypted. On the server they are a file only root can read. They are shown only on request under **Variables**, and that goes into the audit log. Put them into `environment:` with `${NAME}` rather than through `env_file`: the panel reads the Compose file as a user without rights, who cannot open other files.
:::

If the directory of a project is already on the server, for example after a manual move or after deleting with “keep data”, **Take over existing** loads the Compose file and variables into the form. The data in `data/` stays; nothing starts until **Create and start project**.

## Domains

Under **Apps → (project) → Domains**, the app gets one or more domains. For each domain you choose the **Container (service)** and the **Port in the container** the app listens on, plus upload size (default 100 MB) and timeout (default 300 seconds). WebSockets always pass through. While the app does not run, the domain shows a neutral page “temporarily unavailable”; once the app answers again, it is gone by itself.

The panel sets the domain up in four steps: publish the port on `127.0.0.1`, backend on the application server, gateway over HTTP, then the certificate. If the A and AAAA records are missing, it creates them through the Hetzner API on request, see [DNS](docs:dns). It waits up to 30 minutes until the name servers point to the gateway and only then asks Let's Encrypt for the certificate. The page shows the step and refreshes itself.

When a domain or the whole project is removed, the certificate goes with it, and so do the DNS records the panel set, as long as they still point to the gateway unchanged.

## Day to day

- **State:** The project page shows each container with image, state, health and usage. You can start, stop and restart the whole app or single containers. Containers stopped by hand do not count as a fault and count in “x of y” only while they run; if everything is stopped, it says “stopped”.
- **Overview:** **Apps → All projects** shows for each project how many containers run, the DNS state and the usage. The panel's start page has the **Apps** card for it.
- **Logs:** The output of each container under **Logs**.
- **Changing the Compose file or the variables** restarts the app with the new version. If it does not start with it, the previous one comes back.
- **Network:** **Apps → Network** shows the Docker networks of each application server with subnet and gateway, and in them the running containers with IPv4, IPv6 and ports.
- **Notifications:** “Project not fully running” when a container is down or `unhealthy`, “DNS of an app domain missing”, “Certificate expires” and “Update available for a project”, see [Notifications](docs:notifications). After a server restart, the panel waits ten minutes for all containers to come up.
- **Leftovers:** The daily comparison reports directories under `/srv/owpanel/apps/` without a project in the panel and Compose projects not from the panel.

## Image updates

Daily, weekly or monthly (adjustable under **Apps → Updates**, default daily at 4:00) the application server asks the registry whether there is a newer image for the containers. It downloads nothing. **Check now** under **State → Images** asks at once and does not move the schedule. Outside the schedule the panel only checks once after you have set up or changed a project. The panel shows a new image as **update available** at the container, in the overview and as a notification, with its kind: **rebuild** (same version, mostly security updates of the base system), **bug fix** (2.3.1 → 2.3.2), **new features** (2.3 → 2.4) or **new major version** (2 → 3). The panel reads the kind from the version in the image (`org.opencontainers.image.version`); without it the panel says **without version**. Images from private registries and images pinned to a digest (`@sha256:…`) are not checked.

Under **Apps → Updates** you tick **Automatic** for a project. It then installs right after the check what the check found: **rebuilds**, **bug fixes** and images **without version**, such as many with `:latest`. New features and major versions wait for you, as they more often need changes. Each container counts for itself: if the database waits for you, the others are updated all the same. Why an image still waits is shown at the container and under **Apps → Updates**.

An automatic update runs just like one by hand and reports with "Project updated automatically" or "Task failed". If a backup of the project is running at that time, the update follows afterwards as long as the set hour is not over. It tries the same images only once. If the server could not be reached at the set time, the panel checks the next day at the same time. For images that are rebuilt almost every day, checking weekly or monthly gives correspondingly fewer updates.

::: warning
If an image names no version, the panel cannot recognise a new major version either. With `:latest` it may then arrive by itself. Better use a tag with the major version such as `:2`.
:::

By hand, read the app's release notes first, because a new image may convert data. **Update**

1. first takes a backup of the project (kind “before update”, the last five are kept). If it fails, nothing is updated.
2. pulls all images and recreates the containers that were running. Containers stopped by hand stay stopped and take the new image at their next start.
3. checks after ten seconds that everything runs. Otherwise the previous images run again. If the new image already converted data, restore the backup “before update” under **Backups**.
4. then removes the old images from the server.

A tag like `:latest` or `:v2` therefore follows every new release. To change versions deliberately, write the exact version into the Compose file and change it on the project page in the **Compose file** card with **Save and set up again**. If the app does not start with it, the previous version comes back.

## Backups

The whole project directory with Compose file, variables and `data/` is backed up into the application server's repository on the Storage Box, with the server's schedule and retention. More under [Backups](docs:backups).

- **Settings** under **Apps → (project) → Backups:** automatic backup on or off, and whether the app is stopped briefly for it (default). Stopping briefly is the safe way for databases in containers; backing up while running only suits apps whose files are consistent at any moment.
- **Back up now** takes a backup by hand.
- **Restore** puts back `data/` only: the project is stopped, the current state backed up first (kind “before restore”), then replaced and started again. Compose file and variables stay as the panel holds them.
- **Delete** (bin) removes a single backup for good.
- **Apps → Backups** shows for each application server the backups of all projects and, under **Backups of deleted projects**, those whose project no longer exists. There, **Restore as project** brings the whole directory back from the newest backup, then **Take over** creates the project again. Set up the domains again afterwards.

## Deleting a project

**Apps → (project) → Delete project** stops the containers and removes them with their networks. To confirm, you type the project name.

- **Keep the directory with the data on the server:** without the tick, `/srv/owpanel/apps/<name>/` is deleted too.
- **Delete the backups as well:** without the tick they stay under **Apps → Backups → Backups of deleted projects**.

Images stay on the server. An application server with projects cannot be removed; delete the projects first.

## Example: Pocket ID

[Pocket ID](https://pocket-id.org) is the passkey sign-in service that OWPanel can also use for [signing in with Pocket ID](docs:pocket-id). This is how it runs as an app:

**Project name:** `pocket-id`

**Compose file:**

```yaml
services:
  pocket-id:
    image: ghcr.io/pocket-id/pocket-id:v2
    restart: unless-stopped
    environment:
      APP_URL: ${APP_URL}
      ENCRYPTION_KEY: ${ENCRYPTION_KEY}
      TRUST_PROXY: "true"
    volumes:
      - ./data:/app/data
    healthcheck:
      test: ["CMD", "/app/pocket-id", "healthcheck"]
      interval: 1m30s
      timeout: 5s
      retries: 2
      start_period: 10s
```

**Variables:**

```
APP_URL=https://id.example.com
ENCRYPTION_KEY=<64 characters from: openssl rand -hex 32>
```

1. Generate the key on any computer with `openssl rand -hex 32` and keep it safe. Without it the data of Pocket ID can no longer be read; it is in the project's backup as well, though.
2. **Create and start project.** The state then shows the container `pocket-id` as running and, after about a minute, as healthy.
3. Under **Domains**, add the domain `id.example.com` with service `pocket-id` and port `1411`, with a certificate and the missing DNS records.
4. Once the certificate is there, open `https://id.example.com/setup` and create the first administrator with a passkey.

`TRUST_PROXY` may be `true` here: Pocket ID is reachable on `127.0.0.1` of the server only, so only through the gateway, which passes on the visitor's address. `APP_URL` must be exactly the domain Pocket ID is reached at, because passkeys are bound to it.

## Moving from Nginx Proxy Manager

If a service runs with Docker behind Nginx Proxy Manager today, this is how you move it. The example is Pocket ID on an old server in `/opt/pocket-id`:

| Nginx Proxy Manager | OWPanel |
|---|---|
| Proxy host with target `pocket-id:1411` | Domain of the app with service and port |
| SSL certificate, “Force SSL”, HTTP/2 | always, plus HTTP/3 |
| “Websockets Support” | always on |
| `ports:` in the Compose file | dropped, the panel assigns the port |
| `container_name:` | stays if the name is free on the server |
| named volumes, `/opt/…` paths | bind mount under `./data/` |
| `env_file: .env` | variables in the panel, with `${NAME}` in `environment:` |
| shared network with the proxy (`external: true`) | dropped, each project has its own network |
| Redirection hosts, streams, access lists, 404 hosts | not available |

1. **Adapt the Compose file** following the table. Check whether the service writes data outside its volume; everything that has to stay must be under `./data/`.
2. **Stop it on the old server**, so the data no longer changes:
   ```bash
   cd /opt/pocket-id && docker compose down
   ```
3. **Copy the data to the application server.** The command runs on the application server and fetches the data from the old one. So that the old server lets you in without a key on either server, take your own SSH key along (`-A`):
   ```bash
   # on your computer
   ssh-add
   ssh -A root@new-server

   # on the application server
   mkdir -p /srv/owpanel/apps/pocket-id/data
   rsync -a --numeric-ids root@old-server:/opt/pocket-id/data/ /srv/owpanel/apps/pocket-id/data/
   ```
   `--numeric-ids` keeps the owners as numbers, the way the container knows them; the directory `data/` itself belongs to `root`. If the folder was a named volume, copy from `/var/lib/docker/volumes/<volume>/_data/`. If the application server cannot reach the old one, pack the data there with `tar -czf pocket-id.tar.gz -C /opt/pocket-id data`, copy the file through your computer with `scp` and unpack it as root with `tar -xzf pocket-id.tar.gz -C /srv/owpanel/apps/pocket-id`; `tar` keeps the owners as well.
4. **Create the project** under **Apps → New project** with the same project name, the adapted Compose file and the values from the old `.env`. The copied data in `data/` is kept. For Pocket ID, `ENCRYPTION_KEY` must be the old key.
5. **Add the domain** as above, with **Create missing DNS records**. If the domain still points to the old server, change A and AAAA in DNS to the panel server, or set them with **Set DNS** on the **Domains** page if the zone is at Hetzner. The certificate follows once the name servers return the new record.
6. **Check**, then delete the proxy host in Nginx Proxy Manager. Once all services have moved, Nginx Proxy Manager can go.

::: warning
With Pocket ID, passkeys belong to the domain. Keep the same domain and the same `APP_URL`, or all users have to create new passkeys.
:::
