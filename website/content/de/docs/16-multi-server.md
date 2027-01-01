---
title: Mehrere Server
description: Vom zweiten Server bis zum Ausfall: einbinden, Webseiten verteilen und umziehen, eigene IPv6, Sperrlisten, ein Mailserver mit Mailcow, Wiederherstellung und Entfernen.
group: Betrieb
icon: topology-star-3
slug: multi-server
---

OWPanel wächst ohne Neuinstallation von einem Server auf mehrere. Diese Seite fasst zusammen, wie das zusammenspielt; die einzelnen Schritte stehen unter [Server](docs:servers), [DNS](docs:dns), [Sicherung](docs:backups) und [Wiederherstellung](docs:restore).

## So ist es aufgebaut

- **Der Panel-Server ist das Eingangstor (Gateway).** Alle Domains zeigen auf ihn. Er hält die Zertifikate, spricht HTTP/3 und reicht jede Anfrage über das private Netz an den Server der Webseite weiter.
- **Weitere Server sind Webseiten-Server.** Sie hängen im selben privaten Hetzner-Netz und sind von außen nur für SSH und SFTP offen. Das Panel steuert sie über die private Adresse und prüft bei jeder Verbindung ihren Host-Schlüssel und das Zertifikat ihres Backends.
- **Jede Webseite liegt auf genau einem Server**, mit ihren Datenbanken, Cronjobs und SFTP-Zugang. Kunden verbinden sich per SFTP mit dem Hostnamen dieses Servers.
- **Sicherungen** gehen auf dieselbe Storage Box, aber jeder Server hat einen eigenen Subaccount und sieht nur seine eigenen Sicherungen.

## Der Weg vom ersten zum zweiten Server

1. **Privates Netz:** Den Panel-Server in der Hetzner Cloud Console an ein privates Netz hängen. Nach der nächsten Statusprüfung zeigt **Server → (Panel-Server) → Verbindung** seine private IPv4.
2. **Server einbinden:** Einen frischen Debian-13-Server im selben Netz anlegen und unter **Server → Server hinzufügen** mit einem Einmal-Code einbinden. Er bekommt dabei auf Wunsch die Sicherung des Panel-Servers mit eigenem Subaccount.
3. **Webseiten verteilen:** Beim Anlegen einer Webseite schlägt das Panel den Server mit der meisten Reserve vor. Bestehende Webseiten ziehst du unter **Webseiten → (Webseite) → Umziehen** um. Das DNS bleibt dabei, wie es ist.

## Im Betrieb

- **Eigene IPv6 je Webseite:** Unter **System → Gateway** bekommt jede Webseite eine eigene IPv6 aus dem /64 des Panel-Servers, auch für HTTP/3. AAAA-Einträge in Hetzner-Zonen stellt das Panel selbst um, siehe [DNS](docs:dns).
- **Sperrlisten für alle:** In der Firewall des Panel-Servers gibt ein Schalter seine Sperrlisten an alle anderen Server weiter. Gepflegt werden sie nur dort; die Ausnahmen „Nie sperren“ bleiben je Server.
- **Fehler am Gateway:** Antwortet der Server einer Webseite nicht, zeigt das Gateway eine neutrale Seite „vorübergehend nicht erreichbar“. Den Grund siehst du unter **Webseiten → (Webseite) → Logs → Gateway**.
- **Benachrichtigungen:** „Server nicht erreichbar“ nennt die Zahl der betroffenen Webseiten. Fällt der Panel-Server aus, sind es alle, denn er ist ihr Gateway.
- **Reste:** Einmal am Tag gleicht das Panel jeden Server ab und meldet Verzeichnisse, Benutzer, Konfigurationen oder Datenbanken, die zu keiner Webseite gehören.

## Ein Mailserver mit Mailcow

Ein Server mit [Mailcow](https://mailcow.email) im selben privaten Netz lässt sich unter **Server → Server hinzufügen → Mailcow-Server** einbinden. Das Panel betreut ihn nur; Mailcow und Docker bleiben, wie sie sind.

- **Was eingerichtet wird:** der Zugang des Panels, die automatischen Sicherheitsupdates von Debian, fail2ban für SSH und die Firewall des Servers. Kein Webserver, kein PHP, keine Datenbank. Der Installer bricht ab, wenn er kein Mailcow findet (Vorgabe `/opt/mailcow-dockerized`, sonst fragt er nach dem Verzeichnis).
- **Was du im Panel siehst:** Zustand mit Docker bei den Diensten, Auslastung, Updates von Debian mit Neustart, Snapshots, Firewall mit fail2ban, „Nie sperren“ und Sperrlisten, SSH, DNS des Hostnamens, Aufgaben und Logs. In der Server-Liste steht er unter **Nicht von OWPanel verwaltet → Mailserver (Mailcow)**.
- **Firewall und Docker:** Die Ports, die Docker für Mailcow veröffentlicht, laufen an der Firewall vorbei und bleiben offen; die Firewall-Seite zeigt sie zur Information. Die Sperrlisten gelten auch für sie. Mail-Anmeldungen sperrt Mailcow selbst.
- **Mailcow-Updates:** Unter **Server → (Server) → Mailcow** vergleicht das Panel jede Stunde nur lesend die installierte Mailcow mit GitHub und meldet einen neueren Stand. Ein Update per SSH bemerkt es dabei von selbst; **Jetzt prüfen** vergleicht innerhalb einer Minute. **Mailcow aktualisieren** startet Mailcows `update.sh` in einem Terminal-Fenster: Klick hinein, tippe die Antwort auf seine Rückfragen und drück Enter. Das Update läuft weiter, auch wenn du die Seite schließt; Strg+C bricht es nach einem zweiten Druck ab. Lege vorher einen Snapshot an; der Knopf dafür steht daneben.
- **Sicherung:** mit Mailcows eigener Sicherung auf die Storage Box, Wiederherstellen im Panel; siehe [Backups](docs:backups#ein-mailserver-mit-mailcow).

## Ein Anwendungs-Server für Docker-Apps

Eigene Dienste wie Pocket ID laufen als Docker-Apps auf einem **Anwendungs-Server**, eingebunden unter **Server → Server hinzufügen → Anwendungs-Server** (Debian 13 auf amd64, im selben privaten Netz). Er bekommt Docker, aber keine Webseiten und Datenbanken; Besucher erreichen die Apps über das Gateway wie Webseiten. Alles Weitere steht unter [Docker-Apps](docs:apps).

## Wenn ein Server ausfällt

- **Ein Webseiten-Server ist verloren:** Neue Maschine im selben Netz aufsetzen, unter **Server → (Server) → Verbindung → Server neu einbinden** mit einem neuen Code einbinden und danach unter **Server → Backups** die Webseiten aus den Sicherungen neu aufbauen. Der Server behält Name, Webseiten und Subaccount; nur sein Host-Schlüssel ist neu.
- **Der Panel-Server ist verloren:** Das Panel wie unter [Wiederherstellung](docs:restore) beschrieben auf einem neuen Server im selben privaten Netz zurückholen. Die Webseiten der anderen Server laufen dort die ganze Zeit weiter; der Installer richtet ihr Gateway auf dem neuen Panel-Server von selbst wieder ein.
- **Beides:** Zuerst das Panel wiederherstellen, dann den verlorenen Webseiten-Server neu einbinden.

## Einen Server stilllegen

Ziehe zuerst alle Webseiten um, dann wähle unter **Server → (Server)** die Karte **Server entfernen**. Das Panel nimmt sich dabei den Zugang zum Server und auf Wunsch auch alle Sicherungen und den Subaccount. Der Server selbst läuft weiter, bis du ihn in der Hetzner Console löschst.

::: tip
Lege alle Server in derselben Netzwerkzone an und nimm sie in eine gemeinsame **Platzierungsgruppe** vom Typ „Spread“. Dann laufen sie auf verschiedenen physischen Rechnern.
:::
