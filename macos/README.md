# OWPanel Status für den Mac

Kleine App für die Menüleiste, die den Zustand aller Server eines OWPanels zeigt (E-273). Sie liest nur `GET /api/v1/status` und ändert nichts. Anleitung für Nutzer: Seite „Mac-App“ in `website/content/*/docs/19-mac-app.md`.

## Bauen

Voraussetzungen: macOS 14, Xcode 16 oder neuer.

```sh
open OWPanelBar.xcodeproj    # dann Cmd+R
```

Oder im Terminal:

```sh
xcodebuild build -project OWPanelBar.xcodeproj -scheme OWPanelBar -configuration Release -derivedDataPath build
xcodebuild test  -project OWPanelBar.xcodeproj -scheme OWPanelBar -destination 'platform=macOS'
```

Die App liegt danach unter `build/Build/Products/Release/OWPanelBar.app`. Sie ist nur für den eigenen Mac signiert; für die Weitergabe an andere bräuchte sie ein Entwicklerzertifikat von Apple. GitHub Actions baut und testet sie bei jeder Änderung (`macos.yml`).

## Aufbau

| Datei | Inhalt |
|---|---|
| `PanelStatus.swift` | Antwort der API und was daran neu ist |
| `StatusClient.swift` | Anfrage: nur HTTPS, keine Weiterleitungen, kein Zwischenspeicher |
| `StatusStore.swift` | Einstellungen, Abfrage im Takt, Mitteilungen |
| `TokenStore.swift` | Token im Schlüsselbund |
| `StatusView.swift`, `SettingsView.swift` | Fenster unter dem Symbol und Einstellungen |
| `Localizable.xcstrings` | Texte in Deutsch und Englisch |

Die App nutzt keine fremden Pakete.
