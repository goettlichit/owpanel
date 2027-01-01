---
title: Docker-Apps
description: Eigene Dienste als Docker-Projekte auf einem Anwendungs-Server, mit Domains, Backups, Updates und Netzwerk; Beispiel Pocket ID und Umstieg vom Nginx Proxy Manager.
group: Betrieb
icon: brand-docker
slug: apps
---

Neben Webseiten betreibt OWPanel eigene Dienste als Docker-Apps, etwa Pocket ID, einen Wiki-Dienst oder ein Monitoring. Eine App ist ein Docker-Compose-Projekt auf einem eigenen **Anwendungs-Server**. Besucher erreichen sie über das Gateway des Panels mit Zertifikat und HTTP/3, genau wie Webseiten. Apps sind nur für Administratoren da; Kunden sehen sie nicht.

## So ist es aufgebaut

```
Besucher ─HTTPS/HTTP3─▶ Gateway (Panel-Server) ─TLS, privates Netz─▶ Anwendungs-Server ─▶ 127.0.0.1:<Port> ─▶ Container
```

- **Apps laufen nur auf Anwendungs-Servern.** Der Panel-Server bekommt kein Docker, auch nicht bei einer Installation mit nur einem Server. Auf einem Anwendungs-Server liegen keine Webseiten und Datenbanken.
- **Jede App liegt in einem eigenen Verzeichnis** `/srv/owpanel/apps/<name>/` mit der Compose-Datei, den Variablen und dem Ordner `data/` für alle Daten. Das Compose-Projekt heißt `owpanel-<name>`.
- **Ports vergibt das Panel.** Container veröffentlichen nichts selbst; das Panel gibt jeder Domain einen Port aus 20000 bis 29999, nur auf `127.0.0.1` des Servers. Von außen ist der Anwendungs-Server nur per SSH erreichbar.
- **Jede Compose-Datei wird geprüft**, bevor sie startet. Nicht erlaubt sind erweiterte Rechte (`privileged`, `cap_add`, Geräte), das Netz oder andere Namensräume des Servers, `build`, benannte Volumes, externe Netze, der Docker-Socket, `ports` und Bind-Mounts außerhalb von `./data/`. Eigene Namen mit `container_name` sind erlaubt, solange kein anderer Container auf dem Server denselben Namen trägt; am einfachsten mit dem Projektnamen davor, etwa `mailarchiv-db`. Lehnt der Server ab, steht der Grund im Protokoll der Aufgabe.

## Einen Anwendungs-Server einbinden

1. Einen frischen Server mit **Debian 13 auf amd64** im selben privaten Hetzner-Netz wie der Panel-Server anlegen. arm64 wird für Anwendungs-Server nicht unterstützt, damit alle Apps dieselben Images nutzen.
2. Unter **Server → Server hinzufügen** die Art **Anwendungs-Server** wählen und den angezeigten Befehl als root auf dem neuen Server ausführen, wie unter [Mehrere Server](docs:multi-server) beschrieben.
3. Das Einbinden richtet Zugang, Sicherheitsupdates, Firewall, fail2ban, NGINX als Backend, restic und Docker aus der Paketquelle von Docker ein. Docker aktualisiert sich danach mit den automatischen Updates.

Danach steht der Server in der Server-Liste unter **Anwendungs-Server**, und unter **Apps** kannst du Projekte auf ihm anlegen.

::: tip
Lege auch für den Anwendungs-Server unter **Server → (Server) → Backups** ein Backup-Ziel an. Ohne Backup-Ziel gibt es keine Backups der Apps und auch keins vor einem Update.
:::

## Ein Projekt anlegen

Unter **Apps → Neues Projekt**:

| Feld | Inhalt |
|---|---|
| Anwendungs-Server | Wo das Projekt läuft. |
| Projektname | Kleinbuchstaben, Ziffern und Bindestriche, 2 bis 32 Zeichen, etwa `pocket-id`. Er bleibt; Verzeichnis und Compose-Projekt heißen danach. |
| Compose-Datei | Die Datei so, wie Docker Compose sie liest, aber ohne `ports`. Daten nur als Bind-Mount unter `./data/`, etwa `./data:/app/data`. |
| Variablen | Eine Variable je Zeile, `NAME=Wert`. Sie kommen mit `${NAME}` in die Compose-Datei. |

**Projekt anlegen und starten** prüft die Datei auf dem Server, lädt die Images und startet die Container. Mit dem Häkchen **Nur einrichten, nicht starten** legt es die Container nur an, für Projekte, die nur bei Bedarf laufen. Das kann bei großen Images einige Minuten dauern; der Fortschritt steht in der Aufgabe.

::: info
Die Variablen speichert das Panel verschlüsselt. Auf dem Server liegen sie als Datei, die nur root lesen kann. Angezeigt werden sie nur auf Anforderung unter **Variablen**, und das steht im Audit-Log. Nimm sie deshalb mit `${NAME}` in `environment:` auf und nicht über `env_file`: Das Panel liest die Compose-Datei mit einem Benutzer ohne Rechte, der keine anderen Dateien öffnen kann.
:::

Liegt das Verzeichnis eines Projekts schon auf dem Server, etwa nach einem Umzug von Hand oder nach dem Löschen mit „Daten behalten“, holt **Vorhandenes übernehmen** Compose-Datei und Variablen ins Formular. Die Daten in `data/` bleiben, gestartet wird erst mit **Projekt anlegen und starten**.

## Domains

Unter **Apps → (Projekt) → Domains** bekommt die App eine oder mehrere Domains. Je Domain wählst du den **Container (Dienst)** und den **Port im Container**, auf dem die App lauscht, dazu Uploadgröße (Vorgabe 100 MB) und Timeout (Vorgabe 300 Sekunden). WebSockets gehen immer durch. Läuft die App nicht, zeigt die Domain eine neutrale Seite „vorübergehend nicht erreichbar“; sobald die App wieder antwortet, ist sie von selbst weg.

Das Panel richtet die Domain in vier Schritten ein: Port auf `127.0.0.1` veröffentlichen, Backend auf dem Anwendungs-Server, Gateway über HTTP, dann das Zertifikat. Fehlen A- und AAAA-Eintrag, legt es sie auf Wunsch über die Hetzner-API an, siehe [DNS](docs:dns). Es wartet bis zu 30 Minuten, bis die Nameserver auf das Gateway zeigen, und fordert erst dann das Zertifikat bei Let's Encrypt an. Die Seite zeigt den Schritt und aktualisiert sich selbst.

Wird eine Domain oder das ganze Projekt entfernt, gehen Zertifikat und die DNS-Einträge mit, die das Panel gesetzt hat, solange sie noch unverändert auf das Gateway zeigen.

## Im Betrieb

- **Zustand:** Die Projektseite zeigt jeden Container mit Image, Zustand, Gesundheit und Auslastung. Die ganze App oder einzelne Container lassen sich starten, anhalten und neu starten. Von Hand angehaltene Container gelten nicht als Störung und zählen in „x von y“ nur mit, solange sie laufen; ist alles angehalten, steht dort „angehalten“.
- **Übersicht:** **Apps → Alle Projekte** zeigt je Projekt, wie viele Container laufen, den DNS-Zustand und die Auslastung. Die Startseite des Panels hat dafür die Kachel **Apps**.
- **Logs:** Unter **Logs** die Ausgabe jedes Containers.
- **Compose-Datei und Variablen** ändern startet die App mit der neuen Fassung neu. Startet sie damit nicht, kommt die vorherige zurück.
- **Netzwerk:** **Apps → Netzwerk** zeigt je Anwendungs-Server die Docker-Netzwerke mit Subnetz und Gateway und darin die laufenden Container mit IPv4, IPv6 und Ports.
- **Benachrichtigungen:** „Projekt läuft nicht vollständig“, wenn ein Container steht oder `unhealthy` ist, „DNS einer App-Domain fehlt“, „Zertifikat läuft ab“ und „Update für ein Projekt verfügbar“, siehe [Benachrichtigungen](docs:notifications). Nach einem Neustart des Servers wartet das Panel zehn Minuten, bis alle Container hochgefahren sind.
- **Reste:** Der tägliche Abgleich meldet Verzeichnisse unter `/srv/owpanel/apps/` ohne Projekt im Panel und Compose-Projekte, die nicht vom Panel sind.

## Updates der Images

Täglich, wöchentlich oder monatlich (einstellbar unter **Apps → Updates**, Vorgabe täglich um 4 Uhr) fragt der Anwendungs-Server die Registry, ob es für die Images der Container einen neueren Stand gibt. Er lädt dabei nichts herunter. **Jetzt prüfen** unter **Zustand → Images** fragt sofort und verschiebt den Termin nicht. Außerhalb des Termins prüft das Panel nur einmal, nachdem du ein Projekt eingerichtet oder geändert hast. Ein neues Image zeigt das Panel als **Update verfügbar** beim Container, in der Übersicht und als Benachrichtigung, dazu die Art: **Neubau** (gleiche Version, meist Sicherheitsupdates des Basis-Systems), **Fehlerbehebung** (2.3.1 → 2.3.2), **neue Funktionen** (2.3 → 2.4) oder **neue Hauptversion** (2 → 3). Die Art liest das Panel aus der Versionsangabe im Image (`org.opencontainers.image.version`); fehlt sie, steht dort **ohne Versionsangabe**. Images aus privaten Registries und Images mit festem Digest (`@sha256:…`) prüft es nicht.

Unter **Apps → Updates** setzt du je Projekt einen Haken bei **Automatisch**. Das Projekt spielt dann gleich nach der Prüfung ein, was sie gefunden hat: **Neubauten**, **Fehlerbehebungen** und Images **ohne Versionsangabe**, wie viele mit `:latest`. Neue Funktionen und Hauptversionen warten auf dich, weil sie öfter Umbauten brauchen. Jeder Container zählt für sich: Wartet die Datenbank auf dich, aktualisieren sich die anderen trotzdem. Warum ein Image noch wartet, steht beim Container und unter **Apps → Updates**.

Ein automatisches Update läuft genauso ab wie eines von Hand und meldet sich mit „Projekt automatisch aktualisiert“ oder „Aufgabe fehlgeschlagen“. Läuft zu der Zeit gerade ein Backup des Projekts, folgt das Update danach, solange die eingestellte Stunde noch nicht vorbei ist. Dieselben Images versucht es nur einmal. War der Server zur eingestellten Zeit nicht erreichbar, prüft das Panel am nächsten Tag um dieselbe Zeit. Bei Images, die fast täglich neu gebaut werden, sorgt wöchentliches oder monatliches Prüfen für entsprechend seltenere Updates.

::: warning
Nennt ein Image keine Version, erkennt das Panel auch keine neue Hauptversion. Mit `:latest` kann sie dann von selbst kommen. Nimm besser einen Tag mit Hauptversion wie `:2`.
:::

Von Hand lies vorher die Versionshinweise der App, weil ein neues Image Daten umstellen kann. **Aktualisieren**

1. legt zuerst ein Backup des Projekts an (Art „vor Update“, die letzten fünf bleiben). Scheitert es, wird nicht aktualisiert.
2. lädt alle Images und startet die Container neu, die vorher liefen. Von Hand angehaltene bleiben angehalten und nehmen das neue Image beim nächsten Start.
3. prüft nach zehn Sekunden, ob alles läuft. Sonst laufen wieder die vorherigen Images. Hat das neue Image Daten schon umgestellt, spielst du unter **Backups** das Backup „vor Update“ zurück.
4. löscht danach die alten Images vom Server.

Ein Tag wie `:latest` oder `:v2` folgt damit jeder neuen Version. Willst du Versionen bewusst wechseln, schreibe die genaue Version in die Compose-Datei und ändere sie auf der Projektseite in der Kachel **Compose-Datei** mit **Speichern und neu einrichten**. Startet die App damit nicht, kommt die vorherige Fassung zurück.

## Backups

Gesichert wird das ganze Verzeichnis des Projekts mit Compose-Datei, Variablen und `data/` in das Repository des Anwendungs-Servers auf der Storage Box, nach Zeitplan und Aufbewahrung des Servers. Mehr dazu unter [Backups](docs:backups).

- **Einstellungen** unter **Apps → (Projekt) → Backups:** automatisches Backup an oder aus und ob die App dafür kurz angehalten wird (Vorgabe). Kurz anhalten ist für Datenbanken in Containern der sichere Weg; laufend sichern geht nur für Apps, deren Dateien jederzeit in sich stimmig sind.
- **Jetzt sichern** legt ein Backup von Hand an.
- **Wiederherstellen** spielt nur `data/` zurück: Das Projekt wird angehalten, der aktuelle Stand vorher gesichert (Art „vor Wiederherstellung“), dann ersetzt und wieder gestartet. Compose-Datei und Variablen bleiben, wie das Panel sie hält.
- **Löschen** (Papierkorb) entfernt ein einzelnes Backup endgültig.
- **Apps → Backups** zeigt je Anwendungs-Server die Backups aller Projekte und unter **Backups gelöschter Projekte** die, deren Projekt es nicht mehr gibt. Dort holt **Als Projekt wiederherstellen** das ganze Verzeichnis aus dem neuesten Backup zurück, danach legt **Übernehmen** das Projekt wieder an. Die Domains richtest du danach neu ein.

## Ein Projekt löschen

**Apps → (Projekt) → Projekt löschen** hält die Container an und entfernt sie mit ihren Netzen. Zur Bestätigung gibst du den Projektnamen ein.

- **Verzeichnis mit den Daten auf dem Server behalten:** Ohne Häkchen wird auch `/srv/owpanel/apps/<name>/` gelöscht.
- **Backups ebenfalls löschen:** Ohne Häkchen bleiben sie unter **Apps → Backups → Backups gelöschter Projekte**.

Images bleiben auf dem Server. Ein Anwendungs-Server mit Projekten lässt sich nicht entfernen; lösche vorher die Projekte.

## Beispiel: Pocket ID

[Pocket ID](https://pocket-id.org) ist der Anmeldedienst mit Passkeys, den OWPanel auch für die [Anmeldung mit Pocket ID](docs:pocket-id) nutzen kann. So läuft er als App:

**Projektname:** `pocket-id`

**Compose-Datei:**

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

**Variablen:**

```
APP_URL=https://id.example.de
ENCRYPTION_KEY=<64 Zeichen aus: openssl rand -hex 32>
```

1. Den Schlüssel auf einem beliebigen Rechner mit `openssl rand -hex 32` erzeugen und gut aufheben. Ohne ihn lassen sich die Daten von Pocket ID nicht mehr lesen; er steht aber auch im Backup des Projekts.
2. **Projekt anlegen und starten.** Der Zustand zeigt danach den Container `pocket-id` als „läuft“ und nach etwa einer Minute als „gesund“.
3. Unter **Domains** die Domain `id.example.de` mit Dienst `pocket-id` und Port `1411` hinzufügen, mit Zertifikat und fehlenden DNS-Einträgen.
4. Sobald das Zertifikat da ist, `https://id.example.de/setup` öffnen und den ersten Administrator mit Passkey anlegen.

`TRUST_PROXY` darf hier `true` sein: Pocket ID ist nur über `127.0.0.1` des Servers erreichbar, also nur über das Gateway, das die Adresse der Besucher weitergibt. `APP_URL` muss genau die Domain sein, unter der Pocket ID erreichbar ist, denn Passkeys sind an sie gebunden.

## Umstieg vom Nginx Proxy Manager

Läuft ein Dienst bisher mit Docker hinter dem Nginx Proxy Manager, ziehst du ihn so um. Am Beispiel Pocket ID auf einem alten Server mit `/opt/pocket-id`:

| Nginx Proxy Manager | OWPanel |
|---|---|
| Proxy Host mit Ziel `pocket-id:1411` | Domain der App mit Dienst und Port |
| SSL-Zertifikat, „Force SSL“, HTTP/2 | immer, dazu HTTP/3 |
| „Websockets Support“ | immer an |
| `ports:` in der Compose-Datei | entfällt, das Panel vergibt den Port |
| `container_name:` | bleibt, wenn der Name auf dem Server frei ist |
| benannte Volumes, `/opt/…`-Pfade | Bind-Mount unter `./data/` |
| `env_file: .env` | Variablen im Panel, mit `${NAME}` in `environment:` |
| gemeinsames Netz mit dem Proxy (`external: true`) | entfällt, jedes Projekt hat sein eigenes Netz |
| Redirection Hosts, Streams, Access Lists, 404 Hosts | gibt es nicht |

1. **Compose-Datei anpassen** nach der Tabelle. Prüfe, ob der Dienst Daten außerhalb des Volumes schreibt; alles Bleibende muss unter `./data/` liegen.
2. **Auf dem alten Server anhalten**, damit die Daten sich nicht mehr ändern:
   ```bash
   cd /opt/pocket-id && docker compose down
   ```
3. **Daten auf den Anwendungs-Server kopieren.** Der Befehl läuft auf dem Anwendungs-Server und holt die Daten vom alten. Damit der alte Server dich hereinlässt, ohne dass ein Schlüssel auf einen der Server muss, nimmst du deinen eigenen SSH-Schlüssel mit (`-A`):
   ```bash
   # auf deinem Rechner
   ssh-add
   ssh -A root@neuer-server

   # auf dem Anwendungs-Server
   mkdir -p /srv/owpanel/apps/pocket-id/data
   rsync -a --numeric-ids root@alter-server:/opt/pocket-id/data/ /srv/owpanel/apps/pocket-id/data/
   ```
   `--numeric-ids` behält die Besitzer als Nummern, so wie der Container sie kennt; das Verzeichnis `data/` selbst gehört `root`. Lag der Ordner in einem benannten Volume, kopierst du aus `/var/lib/docker/volumes/<volume>/_data/`. Kommt der Anwendungs-Server nicht an den alten Server heran, packst du die Daten dort mit `tar -czf pocket-id.tar.gz -C /opt/pocket-id data` ein, kopierst die Datei über deinen Rechner mit `scp` und entpackst sie als root mit `tar -xzf pocket-id.tar.gz -C /srv/owpanel/apps/pocket-id`; `tar` behält die Besitzer ebenfalls.
4. **Projekt anlegen** unter **Apps → Neues Projekt** mit demselben Projektnamen, der angepassten Compose-Datei und den Werten aus der alten `.env`. Die kopierten Daten in `data/` bleiben dabei erhalten. Bei Pocket ID muss `ENCRYPTION_KEY` der alte Schlüssel sein.
5. **Domain hinzufügen** wie oben, mit **Fehlende DNS-Einträge anlegen**. Zeigt die Domain noch auf den alten Server, stelle A und AAAA im DNS auf den Panel-Server um, oder setze sie mit **DNS setzen** auf der Seite **Domains**, wenn die Zone bei Hetzner liegt. Das Zertifikat kommt, sobald die Nameserver den neuen Eintrag liefern.
6. **Prüfen**, dann den Proxy Host im Nginx Proxy Manager löschen. Sind alle Dienste umgezogen, kann der Nginx Proxy Manager weg.

::: warning
Bei Pocket ID gehören Passkeys zur Domain. Behalte deshalb dieselbe Domain und dieselbe `APP_URL`, sonst müssen sich alle Benutzer neue Passkeys anlegen.
:::
