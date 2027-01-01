---
title: Server
description: Zustand, Auslastung, Updates, Neustart, Firewall, SSH, DNS und fail2ban.
group: Betrieb
icon: server-2
slug: servers
---

## Zustand und Auslastung

Das Panel fragt jeden Server einmal pro Minute ab. Unter **Server → Zustand** siehst du Betriebssystem, Kernel, Laufzeit, die Version der Serverskripte, den Fingerabdruck des Release-Schlüssels (mit grünem Haken, wenn er zum Panel passt), Prozessor, Arbeitsspeicher und Festplatte, unter **Auslastung** den Verlauf. **Dienste** zeigt, ob nginx, MariaDB, fail2ban, Docker (auf einem Mailcow-Server), nftables und PHP-FPM laufen, soweit sie auf dem Server eingeschaltet sind; steht einer, kommt eine [Benachrichtigung](docs:notifications).

Die Serverskripte haben immer die Version des Panels. Weicht ein Server ab, etwa weil er beim Update des Panels offline war, spielt das Panel die passenden Skripte selbst ein, nach einem Update beim nächsten Statusabruf, nach einem Fehlschlag höchstens alle 15 Minuten, und prüft dabei ihre Signatur. Bis dahin laufen auf diesem Server nur Sicherungen, Wartung und lesende Aufgaben; andere Aufgaben scheitern mit einem Hinweis. Dauert es länger als eine halbe Stunde, kommt eine Benachrichtigung.

Hat der Server mehr als eine Netzwerkkarte, etwa zusätzlich ein privates Netzwerk der Hetzner Cloud, zeigt die Auslastung den Verkehr für jede Karte getrennt: „Netzwerk öffentlich“ ist die Karte mit der Standardroute ins Internet, „Netzwerk privat“ jede weitere. Einstellen musst du dafür nichts.

## Updates

Einmal am Tag, gegen 5 Uhr in der Zeitzone des Servers, sucht `unattended-upgrades` nach Updates und spielt sie gleich ein: Sicherheitsupdates und die Updates der Zwischenversionen von Debian sowie alle Updates von nginx.org und packages.sury.org (PHP). Vorab-Updates aus `trixie-updates` wartet der Server ab, bis du sie von Hand einspielst oder sie mit der nächsten Zwischenversion kommen. War der Server um diese Zeit aus, holt er das nach dem Start nach. Unter **Server → Updates** siehst du:

- ob die automatischen Updates aktiv sind und wann sie zuletzt liefen
- welche Updates noch ausstehen, Sicherheitsupdates hervorgehoben
- welche Pakete zuletzt eingespielt wurden, automatisch oder von Hand

Das Panel prüft das stündlich. **Jetzt prüfen** lädt zuerst die Paketlisten aller Quellen frisch und liest die Liste danach neu ein. Mit **Alle installieren** spielst du genau diese Liste ein (`apt-get dist-upgrade`), auch Debian-Updates, die nicht automatisch kommen. Geänderte Konfigurationsdateien bleiben dabei, wie sie sind; danach kann ein Neustart nötig sein. Einen Wechsel der Debian-Version spielt das Panel bewusst nicht ein.

Auf dem Server, auf dem das Panel läuft, zeigt die Karte **OWPanel** die installierte und die neueste veröffentlichte Version; das Panel fragt einmal am Tag bei GitHub nach. Ist eine neuere Version erschienen, führt **Änderungen** zu ihren Release-Notizen. Mit dem Haken „Änderungen gelesen“ und **Panel aktualisieren** spielst du sie ein: Der Server lädt das Release, prüft Prüfsumme und Signatur, wartet höchstens zehn Minuten auf laufende Aufgaben und startet dann den Installer. Das Panel ist dabei kurz nicht erreichbar; die Seite lädt sich neu, sobald die neue Version läuft. Daten und Einstellungen bleiben erhalten. Schlägt etwas fehl, läuft die bisherige Version weiter, und unter **Letztes Update** steht der Grund.

Mit **Fehlerbehebungen automatisch einspielen** aktualisiert sich das Panel nachts um 4:47 Uhr selbst, aber nur auf Patch-Versionen (etwa 1.2.3 auf 1.2.4) und frühestens einen Tag nach ihrem Erscheinen. Laufen gerade Aufgaben, versucht es das Panel in der nächsten Nacht wieder. Größere Versionen spielst du immer von Hand ein; eine Testversion wird nie automatisch aktualisiert. Von Hand geht es auch weiterhin auf dem Server mit `get-owpanel`.

## Neustart

Braucht ein Update einen Neustart, zeigt das Panel einen Hinweis auf der Übersicht, in der Serverliste und beim Server. Neu gestartet wird nie von selbst. Unter **Server → Updates → Server neu starten** gibst du zur Bestätigung den Servernamen ein; der Server startet 15 Sekunden später neu.

## Firewall

Die Firewall nutzt nftables. Offen sind TCP 22 (SSH), 80 und 443 sowie UDP 443 für HTTP/3. Unter **Server → Firewall** gibst du weitere Ports frei, wahlweise nur für bestimmte Adressen oder Netze, etwa `203.0.113.0/24`.

::: tip
Jede Änderung an der Firewall wird automatisch zurückgenommen, wenn das Panel den Server danach nicht mehr per SSH erreicht. So sperrst du dich nicht aus.
:::

### Sperrlisten

Unter **Server → Firewall → Sperrlisten** trägst du Adressen öffentlicher Sperrlisten ein, etwa von ipv64.net, blocklist.de, FireHOL oder Spamhaus DROP. Adressen aus diesen Listen erreichen den Server dann auf keinem Port mehr.

- Das Panel lädt die Liste sofort und prüft das Format: eine Adresse oder ein Netz am Zeilenanfang, Kommentare mit `#`, `;` oder `//`, oder JSON-Zeilen mit `cidr`. Ist es keine Sperrliste, sagt das Panel, was nicht stimmt.
- Jeder Liste kannst du einen eigenen Namen geben, etwa „Spamhaus IPv6“; ohne Namen zeigt das Panel die Adresse. Name und Aktualisierung lassen sich später in der Tabelle ändern.
- Wie oft das Panel die Liste neu holt, wählst du je Liste: jede Stunde, alle 6 Stunden oder einmal am Tag. Mit **Jetzt aktualisieren** holst du sie sofort. Ist eine Liste einmal nicht erreichbar, gilt weiter der letzte gute Stand.
- Private und reservierte Netze und sehr große Netze übernimmt das Panel nicht. Deine Adressen unter **Nie sperren** (fail2ban) und die Adressen des Panels bleiben immer erreichbar.
- Steht deine eigene Adresse in einer Liste, nimmt das Panel sie nicht an, bis du die Adresse unter **Nie sperren** einträgst.
- Höchstens 10 Listen und zusammen 250.000 Einträge je Server.
- Unter der Tabelle siehst du, welche Adressen am häufigsten abgewiesen wurden, wann zuletzt und aus welcher deiner Listen. In der Tabelle steht je Liste, wie viele Treffer sie gebracht hat. So erkennst du, welche Liste sich lohnt. Gezählt wird ab der Einrichtung; eine Adresse ohne Treffer in 7 Tagen fällt heraus, und nach einem Neustart des Servers beginnt die Zählung neu.
- Steht eine deiner eigenen Adressen auf einer Liste, warnt die Karte: die öffentlichen Adressen deiner Server, deine aktuelle Adresse und die Adressen unter **Nie sperren**. Dabei steht, ob die Adresse als Ausnahme geschützt ist. Steht eine Server-Adresse auf einer öffentlichen Liste, sperren dich vor allem andere aus.
- Unter **Adresse prüfen** gibst du eine beliebige IPv4- oder IPv6-Adresse ein und siehst, auf welchen deiner Listen sie steht, etwa wenn sich ein Kunde meldet, weil er nicht durchkommt. Die Adresse wird nicht gespeichert.
- Mit mehreren Servern: In der Firewall des Gateways gibt es den Schalter **Sperrlisten des Gateways auch auf allen anderen Servern anwenden**. Dann übernehmen alle anderen Server die Listen des Gateways zusätzlich zu ihren eigenen, auch neu eingebundene. Geändert werden diese Listen nur am Gateway; die anderen Server zeigen sie mit einem Verweis dorthin. Die Ausnahmen unter **Nie sperren** bleiben je Server. Steht deine Adresse auf einer der Listen und ist auf einem anderen Server keine Ausnahme, schaltet das Panel nicht ein und sagt dir, auf welchem Server du sie zuerst eintragen musst.

## SSH

Unter Server → **SSH** siehst du, ob sich Administratoren per SSH mit Passwort anmelden können, und für root und jedes andere Konto mit Anmeldung, ob ein SSH-Schlüssel hinterlegt ist. **Passwort-Anmeldung abschalten** lässt danach nur noch Schlüssel zu; SFTP-Kunden behalten ihr Passwort. Das Panel schaltet nur ab, wenn jedes dieser Konten einen Schlüssel hat, damit du dich nicht aussperrst. **Wieder erlauben** nimmt die Einstellung zurück.

Nutzt sshd `AllowUsers` oder `AllowGroups`, ohne die Gruppe `owpanel-sftp` zu erlauben, kommen SFTP-Kunden nicht herein. Das zeigt die Seite ebenso wie die SFTP-Seite einer Webseite.

## DNS

Unter Server → **DNS** siehst du, ob der Hostname des Servers (etwa `srv03.example.de`) per A und AAAA auf seine Adressen zeigt, wie bei der DNS-Seite einer Webseite. Liegt die Zone bei Hetzner, setzt **Einträge setzen** fehlende oder falsche Einträge.

Darunter steht der **Reverse DNS (PTR)** jeder Adresse: welcher Name zur IP gehört und ob dieser Name zurück auf die IP zeigt. Bei Hetzner-Servern trägst du den Namen direkt ein, vorbelegt mit dem Hostnamen; ein leeres Feld setzt den Eintrag auf den Standard von Hetzner zurück. Bei anderen Anbietern zeigt das Panel den Eintrag nur an. Ein passender Reverse DNS ist vor allem für den Mailversand wichtig.

## fail2ban

fail2ban sperrt Adressen, die sich wiederholt falsch per SSH anmelden: nach 5 Versuchen in 10 Minuten für eine Stunde. Außerdem sperrt es Scanner, die auf deinen Webseiten nach versteckten Dateien wie `.env` oder `.git` suchen: nach 5 solchen Abrufen in 10 Minuten für 24 Stunden, und zwar nur für die Webseiten, SSH bleibt erreichbar. Solche Dateien liefert NGINX ohnehin nie aus; die Sperre hält den Scanner nur von weiteren Versuchen ab. Unter **Server → Firewall** siehst du die gesperrten Adressen, kannst sie entsperren und eigene Adressen unter **Nie sperren** eintragen.

## Zeitzone

Die Zeitzone des Servers legt der Installer fest. Das Panel zeigt alle Zeiten in dieser Zeitzone an und gleicht die Uhrzeit per NTP ab.

## Weitere Server

Ab Version 0.5.0 bindet das Panel weitere Server als Webseiten-Server ein, ohne Neuinstallation und ohne Migration. Das Panel bleibt das Eingangstor: Alle Domains zeigen auf das Panel, es kümmert sich um Zertifikate und HTTP/3 und reicht jede Anfrage über das private Netz an den Server der Webseite weiter. Die weiteren Server sind von außen nur für SSH und SFTP erreichbar.

Einen Mailserver mit Mailcow bindest du als **Mailcow-Server** ein; das Panel betreut ihn nur und sichert Mailcow mit dessen eigenem Skript. Wie das geht, steht unter [Mehrere Server](docs:multi-server#ein-mailserver-mit-mailcow).

Hat der Panel-Server eine Sicherung, bekommt der neue Server beim Einbinden dieselbe Storage Box, dasselbe Verzeichnis und denselben Zeitplan, aber einen eigenen Subaccount: Er sieht nur seine eigenen Sicherungen. Das Häkchen dafür ist vorgegeben; ohne Sicherung am Panel-Server oder ohne Häkchen richtest du sie später unter **Server → Backups** des neuen Servers ein. Bis Version 0.5 ging das nur von Hand dort.

Voraussetzungen:

- Der Panel-Server hängt in einem privaten Netz der Hetzner Cloud (Cloud Console → Netzwerke). Nach der nächsten Statusprüfung kennt das Panel seine private Adresse.
- Der neue Server ist ein frischer Debian-13-Server im selben privaten Netz.

So geht es:

1. Unter **Server → Server hinzufügen** einen Namen eingeben, etwa `web02`, und **Code erzeugen** wählen. Das Panel zeigt den Code nur jetzt; er gilt 15 Minuten und einmal.
2. Auf dem neuen Server als root `get-owpanel` laden und die Prüfsumme wie bei der Installation vergleichen.
3. Den angezeigten Befehl ausführen, etwa `bash get-owpanel --join panel.example.de --via 10.0.0.2`, und den Code eingeben, wenn danach gefragt wird.
4. Der Installer fragt den Hostnamen, richtet den Server ein und meldet ihn beim Panel an. Das dauert einige Minuten. Danach steht der Server unter **Server**, und beim Anlegen einer Webseite lässt er sich auswählen.

Bricht der Installer mit „the panel did not confirm the firewall“ ab, hat das Panel den Server über das private Netz nicht per SSH erreicht; die Firewall wurde zurückgenommen, und du kannst es nach der Fehlersuche mit einem neuen Code noch einmal versuchen. Steht der Server schon in der Liste, gib beim neuen Code seinen Namen ein: Das Panel bindet ihn dann neu ein, aber nur, wenn sich dieselbe Maschine mit demselben Host-Schlüssel meldet.

### Server nach einem Totalverlust neu einbinden

Ist ein Webseiten-Server verloren, etwa nach einem Defekt oder einer Neuinstallation, setzt du eine neue Maschine mit Debian 13 im selben privaten Netz auf. Ihr Host-Schlüssel ist neu, deshalb nimmt der gewöhnliche Code sie nicht an.

1. Unter **Server → (der verlorene Server)** in der Karte **Verbindung** auf **Server neu einbinden** klicken. Das Panel zeigt einen Code, der nur für diesen Server gilt und seinen Host-Schlüssel ersetzen darf.
2. Auf der neuen Maschine wie oben `get-owpanel --join` aufrufen und den Code eingeben.
3. Der Server behält Namen, Webseiten, Datenbanken und seinen Subaccount auf der Storage Box; das Panel legt den Schlüssel der neuen Maschine dort wieder ab. Das Audit-Log hält alten und neuen Host-Schlüssel fest.
4. Unter **Server → Backups** stehen danach die fehlenden Webseiten. **Aus Sicherungen neu aufbauen** stellt sie aus der neuesten Sicherung wieder her, samt Firewall-Regeln und fail2ban-Ausnahmen des Servers.

Den Code gibt es nicht für den Panel-Server und nicht, solange eine Webseite auf oder von diesem Server umzieht. Nutze ihn nur auf der neuen Maschine: Die alte erreicht das Panel danach nicht mehr.

### Unbekannte Reste

Einmal am Tag gleicht das Panel jeden Server mit seinen Webseiten und Datenbanken ab. Findet es Webseiten-Verzeichnisse, Linux-Benutzer, nginx- oder PHP-Konfigurationen oder Datenbanken, die zu keiner Webseite im Panel gehören, etwa nach einem abgebrochenen Umzug oder Löschen, zeigt die Seite des Servers die Karte **Unbekannte Reste auf dem Server**, und du bekommst die Benachrichtigung „Unbekannte Reste auf einem Server“. Das Panel löscht sie nicht selbst: Prüfe sie per SSH und entferne sie von Hand; der nächste Abgleich nimmt den Hinweis zurück.

### Server entfernen

Ein Webseiten-Server ohne Webseiten und Datenbanken oder ein Mailcow-Server lässt sich unter **Server → (Server) → Server entfernen** aus dem Panel lösen. Gib zur Bestätigung den Namen des Servers ein. Das Panel entfernt dann seinen Schlüssel und seine sudo-Regeln vom Server, das Gateway vergisst ihn, und Aufgaben, Messwerte, Regeln und Sperrlisten verschwinden aus dem Panel. Danach landest du auf der Server-Liste. Der Server selbst läuft weiter, bei einem Mailcow-Server auch Mailcow.

Mit dem Häkchen **Auch alle Sicherungen löschen** löscht der Server vorher alle Sicherungen in seinem Repository, und das Panel entfernt seinen Subaccount auf der Storage Box. Ohne Häkchen bleiben beide erhalten. Ist der Server nicht erreichbar, bestätigst du das zusätzlich; dann bleiben Schlüssel und sudo-Regeln auf dem Server, und die Daten der Sicherungen bleiben im Verzeichnis auf der Storage Box.

Webseiten ziehst du vorher um oder löschst sie. Schlägt ein Schritt fehl, bleibt der Server mit dem Grund im Panel, und du kannst es noch einmal versuchen.

### Webseite auf einen anderen Server umziehen

Unter **Webseiten → Webseite → Umziehen** wählst du den neuen Server; vorgeschlagen ist der mit der meisten Reserve. Das geht nur für Administratoren, wenn beide Server online sind und beide eine verbundene Sicherung haben. Eine gesperrte Webseite zieht nicht um.

1. Das Panel sichert die Webseite, kopiert ihre Sicherungen auf den neuen Server und baut sie dort aus der neuesten Sicherung auf, mit Datenbanken und eigenen Webserver-Regeln. Die Webseite bleibt dabei erreichbar.
2. Dann zeigt sie kurz „vorübergehend nicht erreichbar“. Auf dem alten Server ruhen PHP, Cronjobs und SFTP, eine letzte Sicherung nimmt die Änderungen mit, und beide Server zählen Dateien, Größe und Zeilen je Tabelle.
3. Das Gateway zeigt auf den neuen Server, Cronjobs und SFTP laufen dort. Das DNS bleibt, wie es ist; SFTP läuft danach über den Hostnamen des neuen Servers.
4. Stimmen Sicherungen, Dateien, Größe, Zeilen und HTTP-Status, entfernt das Panel den alten Stand mit seinen Sicherungen auf dem alten Server; die geprüften Kopien liegen auf dem neuen. Sonst bleibt er gestoppt liegen, und du wählst **Alten Stand entfernen** oder **Zurück nach …**.

Geht vor dem Umschalten etwas schief, läuft die Webseite wieder auf dem alten Server. Die Seite **Umziehen** zeigt jeden Schritt mit seiner Aufgabe und das Ergebnis der Prüfung. Während des Umzugs lässt sich an der Webseite nichts ändern; der Kunde sieht davon nichts.

::: tip
Lege alle Server in derselben Netzwerkzone an (bei Hetzner etwa Nürnberg, Falkenstein und Helsinki) und nimm sie in eine gemeinsame **Platzierungsgruppe** vom Typ „Spread“. Dann laufen sie auf verschiedenen physischen Rechnern, und der Ausfall eines Rechners trifft nur einen Server. Die Gruppe kostet nichts; bestehende Server lassen sich nur ausgeschaltet aufnehmen. Hilfreich sind auch Namen nach der Aufgabe, etwa `gw01` für den Panel-Server und `web01`, `web02` für weitere Server.
:::
