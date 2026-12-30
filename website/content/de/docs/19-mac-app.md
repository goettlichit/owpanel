---
title: Mac-App
description: Der Zustand aller Server in der Menüleiste des Mac: einrichten, Bedeutung der Symbole, Mitteilungen.
group: Mehr
icon: device-desktop
slug: mac-app
---

**OWPanel Status** ist eine kleine App für die Menüleiste des Mac. Ein Symbol zeigt, ob alle Server in Ordnung sind; ein Klick öffnet die Übersicht mit Auslastung, Updates und offenen Warnungen. Die App liest nur. Neu starten, aktualisieren und einstellen bleibt im Panel, das ein Klick auf einen Server öffnet.

## Voraussetzungen

- macOS 14 oder neuer
- ein Panel, das unter **System → API** das Recht „Status aller Server lesen“ anbietet
- zum Bauen Xcode 16 oder neuer, kostenlos aus dem App Store

## Installieren

Eine fertige App zum Herunterladen gibt es noch nicht. Du baust sie aus dem Quellcode:

```bash
git clone https://github.com/goettlichit/owpanel.git
cd owpanel/macos
xcodebuild build -project OWPanelBar.xcodeproj -scheme OWPanelBar -configuration Release -derivedDataPath build
cp -R build/Build/Products/Release/OWPanelBar.app /Applications/
open /Applications/OWPanelBar.app
```

Die App erscheint nur in der Menüleiste, nicht im Dock.

## Verbinden

1. Im Panel unter **System → API** ein eigenes Token erstellen, etwa „Mac“, nur mit dem Recht **Status aller Server lesen**. Nimm dafür nicht das Token der Homepage.
2. **Nur von diesen Adressen** leer lassen, wenn dein Anschluss keine feste Adresse hat.
3. In der App auf das Zahnrad klicken, Adresse des Panels und Token eintragen, **Verbinden**.

Das Token liegt im Schlüsselbund des Mac. Geht der Mac verloren, widerrufst du es im Panel; danach zeigt die App nichts mehr an.

## Symbole

| Symbol | Bedeutung |
|---|---|
| Haken | Alle Server antworten, keine Warnung ist offen |
| Oranges Dreieck | Offene Warnung, Sicherheitsupdates oder ein nötiger Neustart |
| Rotes Achteck | Ein Server antwortet nicht |
| Fragezeichen | Nicht verbunden, oder das Panel ist nicht erreichbar |

Die Zahl daneben nennt die offenen Warnungen. Normale Updates ohne Bezug zur Sicherheit stehen beim Server, färben das Symbol aber nicht.

## Einstellungen

- **Aktualisieren:** jede Minute, alle 5 oder alle 15 Minuten. Nach dem Aufwachen fragt die App sofort.
- **Benachrichtigen:** Mitteilung, wenn ein Server ausfällt oder wieder da ist und wenn eine neue Warnung dazukommt.
- **Bei der Anmeldung öffnen**

Schläft der Mac, meldet die App nichts. Für verlässliche Meldungen richte im Panel die [Benachrichtigungen](docs:notifications) ein.

## Wenn die App nicht verbindet

| Meldung | Ursache |
|---|---|
| Token ungültig oder abgelaufen | Im Panel ein neues Token erstellen |
| Recht fehlt | Beim Token „Status aller Server lesen“ anhaken |
| Adresse nicht freigegeben | Beim Token die erlaubten Adressen leeren oder ergänzen |
| Panel kennt den Status noch nicht | OWPanel aktualisieren |
