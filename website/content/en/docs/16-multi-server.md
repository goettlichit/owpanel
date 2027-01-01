---
title: Several servers
description: From the second server to an outage: adding servers, placing and moving websites, own IPv6, blocklists, a mail server with Mailcow, restoring and removing.
group: Operation
icon: topology-star-3
slug: multi-server
---

OWPanel grows from one server to several without reinstalling. This page sums up how the parts fit together; the single steps are under [Servers](docs:servers), [DNS](docs:dns), [Backup](docs:backups) and [Restore](docs:restore).

## How it is built

- **The panel server is the gateway.** All domains point to it. It holds the certificates, speaks HTTP/3 and passes every request over the private network to the server of the website.
- **More servers are website servers.** They sit in the same private Hetzner network and are open from outside for SSH and SFTP only. The panel controls them through the private address and checks their host key and the certificate of their backend on every connection.
- **Each website lives on exactly one server**, with its databases, cron jobs and SFTP access. Customers connect over SFTP to the host name of that server.
- **Backups** go to the same Storage Box, but each server has its own subaccount and sees only its own backups.

## From the first to the second server

1. **Private network:** attach the panel server to a private network in the Hetzner Cloud Console. After the next status check, **Server → (panel server) → Connection** shows its private IPv4.
2. **Add a server:** create a fresh Debian 13 server in the same network and add it under **Server → Add server** with a one-time code. On request it gets the backup of the panel server with its own subaccount.
3. **Place websites:** when you create a website, the panel suggests the server with the most room. Existing websites move under **Websites → (website) → Move**. DNS stays as it is.

## In operation

- **Own IPv6 per website:** under **System → Gateway** each website gets its own IPv6 address from the /64 of the panel server, also for HTTP/3. The panel changes AAAA records in Hetzner zones itself, see [DNS](docs:dns).
- **Blocklists for all:** in the firewall of the panel server, a switch passes its blocklists on to all other servers. They are kept there only; the exceptions under "Never ban" stay per server.
- **Errors at the gateway:** if the server of a website does not answer, the gateway shows a neutral "temporarily unavailable" page. The reason is under **Websites → (website) → Logs → Gateway**.
- **Notifications:** "Server unreachable" names the number of websites affected. If the panel server fails, that is all of them, because it is their gateway.
- **Leftovers:** once a day the panel compares every server and reports directories, users, configurations or databases that belong to no website.

## A mail server with Mailcow

A server with [Mailcow](https://mailcow.email) in the same private network can be connected under **Server → Add server → Mailcow server**. The panel only looks after it; Mailcow and Docker stay as they are.

- **What gets set up:** the panel's access, Debian's automatic security updates, fail2ban for SSH and the server's firewall. No web server, no PHP, no database. The installer stops if it finds no Mailcow (default `/opt/mailcow-dockerized`, otherwise it asks for the directory).
- **What you see in the panel:** state with Docker among the services, load, Debian updates with restart, snapshots, firewall with fail2ban, "Never block" and blocklists, SSH, DNS of the host name, tasks and logs. In the server list it shows under **Not managed by OWPanel → Mail server (Mailcow)**.
- **Firewall and Docker:** the ports Docker publishes for Mailcow pass the firewall and stay open; the firewall page lists them for information. The blocklists apply to them too. Mailcow bans mail logins itself.
- **Mailcow updates:** under **Server → (server) → Mailcow** the panel compares the installed Mailcow with GitHub every hour, read only, and reports a newer state. It notices an update over SSH by itself; **Check now** compares within a minute. **Update Mailcow** runs Mailcow's `update.sh` in a terminal window: click into it, type the answer to its questions and press Enter. The update keeps running when you close the page; Ctrl+C cancels it after a second press. Take a snapshot first; the button for it is right there.
- **Backup:** with Mailcow's own backup to the Storage Box, restore in the panel; see [Backups](docs:backups#a-mail-server-with-mailcow).

## An application server for Docker apps

Your own services such as Pocket ID run as Docker apps on an **application server**, joined under **Servers → Add server → Application server** (Debian 13 on amd64, in the same private network). It gets Docker but no websites and databases; visitors reach the apps through the gateway like websites. Everything else is under [Docker apps](docs:apps).

## When a server fails

- **A website server is lost:** set up a new machine in the same network, connect it with a new code under **Server → (server) → Connection → Reconnect server**, then rebuild the websites from their backups under **Server → Backups**. The server keeps its name, websites and subaccount; only its host key is new.
- **The panel server is lost:** restore the panel as described under [Restore](docs:restore) on a new server in the same private network. The websites of the other servers keep running all the time; the installer sets up their gateway on the new panel server by itself.
- **Both:** restore the panel first, then reconnect the lost website server.

## Retiring a server

Move all websites away first, then use the card **Remove server** under **Server → (server)**. The panel gives up its access to the server and, on request, deletes all backups and the subaccount. The server itself keeps running until you delete it in the Hetzner Console.

::: tip
Create all servers in the same network zone and put them into a shared **placement group** of type "Spread". They then run on different physical hosts.
:::
