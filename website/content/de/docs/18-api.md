---
title: API
description: Die API für die eigene Homepage: Tokens, Rechte, Kunden, Webseiten und Pakete lesen, Kunden anlegen und ändern, Zahlungshinweise setzen, „Verwalten“ mit Pocket ID, Webhooks.
group: Mehr
icon: api
slug: api
---

Über die API bindet ein anderes System das Panel an, zum Beispiel die eigene Homepage mit Kundenportal und Rechnungen. Die Homepage liest Kunden, Pakete und Webseiten und zeigt sie ihren Kunden; auf Wunsch legt sie neue Kunden selbst im Panel an. Ihre Buchhaltung setzt einen **Zahlungshinweis**, wenn eine Rechnung offen ist. Abrechnung und Kundenstammdaten führt das andere System; das Panel speichert vom Kunden nur Name, Firma, E-Mail-Adresse, Sprache und Kundennummer.

Die API legt keine Webseiten an, löscht und sperrt nichts und nennt keine Server, außer mit dem eigenen Recht „Status aller Server lesen“. Gerufen wird sie immer vom Server des anderen Systems, nie aus einem Browser.

```
Homepage (Server) ──HTTPS, Token──▶ Panel /api/v1
Panel ──HTTPS, Signatur──▶ Homepage (Webhooks)
Browser des Kunden ──„Verwalten“──▶ Panel /my/sites/… (Anmeldung mit Pocket ID)
```

## Token anlegen

1. Unter **System → API** auf **Token erstellen**.
2. Einen Namen vergeben, etwa „Homepage“, und nur die nötigen **Rechte** anhaken:
   - **Kunden lesen** (`customers:read`): Kundennummer, externe Kundennummer, Paket, Verbrauch und Zahlungshinweis, ohne Namen und E-Mail-Adressen.
   - **Webseiten lesen** (`sites:read`): Webseiten von Kunden mit Status, Zertifikat und Verbrauch.
   - **Pakete lesen** (`packages:read`): Pakete mit ihren Grenzen.
   - **Status aller Server lesen** (`status:read`): Zustand der Server und offene Warnungen für eigene Anzeigen. Nicht für die Homepage; dafür ein eigenes Token anlegen.
   - **Kunden anlegen und ändern** (`customers:write`): Kunden mit Nummer, Name, E-Mail-Adresse und Paket anlegen und ändern.
   - **Zahlungshinweise setzen** (`payment-notices:write`): einen Hinweis je Kunde setzen und entfernen.
3. **Gültig für** 3, 6 oder 12 Monate (Vorgabe) oder ohne Ablauf. 14 Tage vor dem Ablauf meldet das Panel das über die [Benachrichtigungen](docs:notifications).
4. Unter **Nur von diesen Adressen** am besten die Adresse des Servers eintragen, auf dem die Homepage läuft, eine Adresse oder ein Netz je Zeile.
5. Das Token wird **nur einmal angezeigt**. Trag es in der Konfiguration der Homepage auf deren Server ein. Das Panel speichert nur einen Prüfwert; geht das Token verloren, widerrufst du es und erstellst ein neues.

Name, Rechte und erlaubte Adressen änderst du später mit dem Stift in der Liste; das Token bleibt dabei dasselbe, und die Änderung gilt ab der nächsten Anfrage. Nur den Ablauf kannst du nicht verlängern: Dafür erstellst du ein neues Token und widerrufst das alte. Bewährt hat sich ein Token mit den drei Leserechten für die Anzeige und ein eigenes mit den Schreibrechten „Kunden anlegen und ändern“ und „Zahlungshinweise setzen“.

::: tip
Die Liste unter **System → API** zeigt je Token, wann und von welcher Adresse es zuletzt benutzt wurde. Änderungen über die API stehen im Audit-Log mit „API: Name des Tokens“.
:::

## Anfragen

- Adresse: `https://<Panel-Domain>/api/v1`, nur über HTTPS. Über `http://` antwortet `/api/` mit 403 statt umzuleiten.
- Das Token steht im Kopf `Authorization: Bearer owp_…`, nie in der Adresse; `?token=…` wird mit 400 abgelehnt.
- Antworten sind JSON. Zeitpunkte stehen als ISO 8601 in UTC, Größen in Bytes, IDs sind ULIDs.
- Listen kommen in Seiten zu 50 Einträgen, mit `?per_page=` bis 100 und `?page=`. `meta.total` nennt die Gesamtzahl, `links.next` die nächste Seite.

```bash
curl -s -H "Authorization: Bearer owp_…" https://panel.example.de/api/v1/token
```

```json
{"data": {"api_version": 1, "name": "Homepage", "abilities": ["customers:read", "sites:read", "packages:read"], "allowed_ips": ["203.0.113.10"], "expires_at": "2027-12-16T10:00:00Z"}}
```

`GET /token` braucht kein Recht und eignet sich als Verbindungstest.

## Kunden

| Anfrage | Recht |
|---|---|
| `GET /customers` mit `?external_id=` oder `?number=` | `customers:read` |
| `GET /customers/{id}` | `customers:read` |
| `GET /customers/{id}/sites` | `sites:read` |

Die Homepage findet ihren Kunden über ihre eigene Nummer, die beim Kunden im Panel als „Kundennummer der Homepage“ steht, oder über die Kundennummer des Panels (`K10001` oder `10001`). Beide Filter passen nur genau.

```bash
curl -s -H "Authorization: Bearer owp_…" "https://panel.example.de/api/v1/customers?external_id=kd1234"
```

```json
{
  "data": [{
    "id": "01jfz3k8m2q7w4x9c6v5b1n0ta",
    "number": "K10001",
    "external_id": "kd1234",
    "package": {"id": "01jfz3h0d9s8r7q6p5n4m3k2ja", "name": "Webspace S"},
    "usage": {"sites": 2, "databases": 1, "cron_jobs": 0, "storage_used_bytes": 734003200, "storage_limit_bytes": 2147483648, "measured_at": "2026-12-16T09:45:00Z"},
    "payment_notice": null,
    "created_at": "2026-11-12T08:30:00Z"
  }],
  "links": {"first": "…", "last": "…", "prev": null, "next": null},
  "meta": {"current_page": 1, "per_page": 50, "total": 1}
}
```

Ohne Paket sind `package` und `storage_limit_bytes` `null`; `storage_used_bytes` ist `null`, solange noch nichts gemessen wurde. Gemessen wird alle 15 Minuten.

### Kunden anlegen und ändern

| Anfrage | Recht |
|---|---|
| `POST /customers` | `customers:write` |
| `PATCH /customers/{id}` | `customers:write` |

```bash
curl -s -X POST -H "Authorization: Bearer owp_…" -H "Content-Type: application/json" \
  -d '{"external_id": "KD-10005", "first_name": "Erika", "last_name": "Muster", "email": "erika@example.com", "package_id": "01jfz3h0d9s8r7q6p5n4m3k2ja"}' \
  https://panel.example.de/api/v1/customers
```

| Feld | Anlegen | Inhalt |
|---|---|---|
| `external_id` | Pflicht | Deine Kundennummer: 1 bis 64 Zeichen aus Buchstaben, Ziffern und `. _ -`, am Anfang ein Buchstabe oder eine Ziffer. Eindeutig, Groß- und Kleinschreibung zählt nicht. Lässt sich über die API nicht ändern. |
| `first_name`, `last_name` | Pflicht | je bis 255 Zeichen |
| `email` | Pflicht | E-Mail-Adresse |
| `company` | optional | Firma, bis 255 Zeichen; `null` entfernt sie |
| `locale` | optional | `de` (Vorgabe) oder `en` |
| `package_id` | optional | ID aus `GET /packages`; `null` entfernt das Paket |

Die Antwort auf `POST` ist 201 mit dem Kunden wie oben. Name, Firma, E-Mail-Adresse und Sprache nimmt die API nur an; keine Antwort enthält sie. `PATCH` ändert nur die gesendeten Felder und antwortet mit 200. Ein kleineres Paket löscht nichts; ob der Kunde darüber liegt, zeigt `usage`.

**Gibt es die Nummer schon**, antwortet `POST` mit 409 und der ID des vorhandenen Kunden und ändert ihn nicht. Eine Anfrage, deren Antwort verloren ging, kannst du deshalb gefahrlos wiederholen:

```json
{"error": {"code": "conflict", "message": "The request conflicts with the current state.", "id": "01jfz3k8m2q7w4x9c6v5b1n0ta"}}
```

Weichen die gesendeten Angaben von denen im Panel ab, zeigt die Kundenliste „Daten weichen ab“, und die Kundenseite nennt die betroffenen Felder. Der Hinweis verschwindet, sobald die Homepage sie mit `PATCH` ändert oder du ihn entfernst.

Die API legt nur den Kunden an und meldet das unter **Nachrichten**. Webseite, Zugang zum Kundenbereich und Pocket ID richtest du im Panel ein. Eine neue E-Mail-Adresse ändert nur den Kunden, nicht seine Anmeldung.

::: warning
Trag vor dem ersten Einsatz bei allen vorhandenen Kunden die „Kundennummer der Homepage“ ein. Ohne sie erkennt die API einen Kunden nicht wieder und legt ihn ein zweites Mal an.
:::

## Webseiten

| Anfrage | Recht |
|---|---|
| `GET /sites`, optional `?customer=<id>` | `sites:read` |
| `GET /sites/{id}` | `sites:read` |

```json
{
  "data": {
    "id": "01jfz4a1b2c3d4e5f6g7h8j9ka",
    "customer_id": "01jfz3k8m2q7w4x9c6v5b1n0ta",
    "domain": "beispiel.de",
    "www": true,
    "type": "php",
    "php_version": "8.4",
    "status": "active",
    "suspended": false,
    "certificate": {"state": "valid", "expires_at": "2027-02-10T04:12:00Z"},
    "usage": {"files_bytes": 524288000, "databases_bytes": 209715200, "measured_at": "2026-12-16T09:45:00Z"},
    "backup": {"state": "ok", "last_success_at": "2026-12-16T01:32:10Z"},
    "databases": 1,
    "panel_url": "https://panel.example.de/my/sites/01jfz4a1b2c3d4e5f6g7h8j9ka?login=pocket-id",
    "created_at": "2026-11-12T08:31:00Z"
  }
}
```

- `type` ist `php` oder `static`; bei statischen Webseiten ist `php_version` `null`.
- `status` ist `pending` (wird eingerichtet), `active`, `failed` oder `deleting`. Eine gesperrte Webseite hat `suspended: true`; den Grund nennt die API nicht.
- `certificate.state` ist `valid`, `expiring`, `expired`, `none` oder `unknown`.
- `backup.state` ist `ok`, `failed` (die letzte geplante Sicherung ist fehlgeschlagen) oder `none` (noch nie gesichert, oder die Sicherung ist ausgeschaltet). `last_success_at` ist die letzte gelungene Sicherung, auch eine von Hand, und bleibt bei `failed` und `none` stehen; `null` heißt, dass keine bekannt ist.
- Webseiten der Administration und Webseiten ohne Kunden gibt es in der API nicht, auch nicht mit bekannter ID.

### „Verwalten“

`panel_url` führt den Kunden direkt zu seiner Webseite im Kundenbereich. Ist [Pocket ID](docs:pocket-id) eingerichtet, endet der Link auf `?login=pocket-id`: Wer noch nicht im Panel angemeldet ist, kommt sofort zu Pocket ID und danach zurück auf die Webseite. Nutzen Homepage und Panel dieselbe Pocket-ID-Instanz, ist dafür keine neue Eingabe nötig.

## Pakete

`GET /packages` und `GET /packages/{id}` mit dem Recht `packages:read` liefern `id`, `name` und unter `limits` alle Grenzen des Pakets; `null` heißt unbegrenzt.

## Status der Server

`GET /status` mit dem Recht `status:read` zeigt auf einen Blick, wie es allen Servern geht, etwa für die [Mac-App](docs:mac-app) in der Menüleiste. Der Aufruf liest nur und ändert nichts.

```json
{
  "data": {
    "state": "warning",
    "checked_at": "2026-12-30T12:00:00Z",
    "panel": {"version": "0.13.0", "latest_version": "0.13.0", "update_available": false, "url": "https://panel.example.com/dashboard"},
    "servers": [{
      "id": "01kdq8m4x2v7c9r5t1n3b6h0fz",
      "name": "web1.example.com",
      "role": "website",
      "state": "online",
      "last_seen_at": "2026-12-30T11:59:40Z",
      "booted_at": "2026-12-12T03:10:00Z",
      "reboot_required": false,
      "updates": {"pending": 4, "security": 1},
      "load": {"cpu_percent": 12.3, "memory_percent": 41.0, "disk_percent": 58.2, "measured_at": "2026-12-30T11:59:40Z"},
      "panel_url": "https://panel.example.com/servers/01kdq8m4x2v7c9r5t1n3b6h0fz"
    }],
    "alerts": [{"id": "01kdq9…", "type": "certificate_expiring", "title": "Zertifikat läuft ab", "opened_at": "2026-12-30T09:12:00Z"}]
  }
}
```

- `data.state`: `critical`, wenn ein Server nicht antwortet; `warning` bei offenen Warnungen, Sicherheitsupdates, einem nötigen Neustart oder einem noch nicht geprüften Server; sonst `ok`.
- `role`: `gateway`, `website`, `application` oder `observed`. `state` je Server: `online`, `offline` oder `unknown`.
- `load` ist die letzte Messung und `null`, wenn der Server nicht antwortet. `updates` ist `null` vor der ersten Prüfung.
- Warnungen nennen nur ihre Art, in der Sprache aus `Accept-Language` (`de` oder `en`). Worum es genau geht, steht im Panel. IP-Adressen stehen nicht in der Antwort.

Das Panel prüft die Server jede Minute; öfter abzufragen bringt nichts. Wer dieses Token hat, kennt deine Server: Bewahre es wie ein Passwort auf, und gib es keinem anderen System.

## Zahlungshinweis

| Anfrage | Recht |
|---|---|
| `PUT /customers/{id}/payment-notice` | `payment-notices:write` |
| `DELETE /customers/{id}/payment-notice` | `payment-notices:write` |

```bash
curl -s -X PUT -H "Authorization: Bearer owp_…" -H "Content-Type: application/json" \
  -d '{"since": "2026-12-01", "reference": "RE-2026-0042"}' \
  https://panel.example.de/api/v1/customers/01jfz3k8m2q7w4x9c6v5b1n0ta/payment-notice
```

- `since` (optional): seit wann die Rechnung offen ist, als `JJJJ-MM-TT`, nicht in der Zukunft.
- `reference` (optional): etwa die Rechnungsnummer, 1 bis 40 Zeichen aus Buchstaben, Ziffern und `. _ / -`.
- Die Antwort ist der Kunde mit `payment_notice`. `PUT` lässt sich wiederholen und ändert dann Datum und Referenz; `DELETE` antwortet immer mit 204.

Das Panel zeigt den Hinweis in der Kundenliste, auf der Kundenseite, in der Übersicht, in der Liste der Webseiten und als Balken auf jeder Seite einer Webseite des Kunden und meldet ihn unter **Nachrichten**, anfangs per E-Mail und ohne Push. Der Kunde sieht im Kundenbereich einen festen Text („Bitte prüfen Sie Ihre offenen Rechnungen“) mit einem Link zum Kundenportal, wenn du dessen Adresse unter **System → Einstellungen** einträgst; die Referenz sieht er nicht. Gesperrt wird nichts. Ein Administrator kann einen Hinweis auf der Kundenseite entfernen, setzen kann ihn nur die API.

## Webhooks

Mit Webhooks meldet das Panel Änderungen an Webseiten von sich aus an deine Homepage, statt dass sie ständig nachfragt.

### Einrichten

1. Unter **System → API → Webhooks einrichten** die Adresse deiner Homepage eintragen, etwa `https://www.example.com/hooks/owpanel.php`. Erlaubt sind nur HTTPS und öffentlich erreichbare Adressen.
2. Die Ereignisse auswählen und auf **Einschalten** klicken.
3. Den **Schlüssel** in der Konfiguration der Homepage eintragen. Er wird nur einmal angezeigt; geht er verloren, erzeugst du einen neuen.
4. Mit **Test senden** prüfen, ob die Nachricht ankommt.

### Nachricht

Das Panel sendet je Ereignis ein `POST` mit JSON:

```json
{
  "id": "01kdq8m4x2v7c9r5t1n3b6h0fz",
  "type": "site.domain_changed",
  "occurred_at": "2026-12-30T10:15:00Z",
  "data": {
    "customer_id": "01kdq7a1b2c3d4e5f6g7h8j9k0",
    "external_id": "kd1234",
    "site_id": "01kdq7z9y8x7w6v5t4s3r2q1p0",
    "domain": "new.example.com",
    "previous_domain": "old.example.com"
  }
}
```

Gemeldet wird nur, was einem Kunden gehört. `external_id` ist `null`, solange der Kunde keine externe Kundennummer hat. Namen, E-Mail-Adressen, Notizen zur Sperre und Server stehen nie darin. Neue Ereignisse und Felder können hinzukommen; unbekannte übergehst du.

| Ereignis | Bedeutung |
|---|---|
| `site.created` | Webseite angelegt, sie wird gerade eingerichtet |
| `site.active` | Webseite ist fertig eingerichtet |
| `site.failed` | Anlegen oder Löschen ist fehlgeschlagen; `operation` ist `create` oder `delete` |
| `site.suspended` | Ein Administrator hat die Webseite gesperrt |
| `site.unsuspended` | Ein Administrator hat die Sperre aufgehoben |
| `site.domain_changed` | Domain geändert; `previous_domain` nennt die alte |
| `site.assigned` | Webseite gehört jetzt diesem Kunden |
| `site.unassigned` | Webseite gehört diesem Kunden nicht mehr |
| `site.deleted` | Webseite gelöscht |
| `certificate.expiring` | Zertifikat läuft in weniger als 20 Tagen ab; `expires_at` nennt den Zeitpunkt |
| `certificate.expired` | Zertifikat ist abgelaufen; mit `expires_at` |
| `storage.threshold` | Alle Webseiten des Kunden belegen zusammen 80 % oder 100 % des Pakets; `percent` ist `80` oder `100`, ohne `site_id` und `domain` |
| `backup.failed` | Geplante Sicherung fehlgeschlagen; `last_success_at` nennt die letzte gelungene oder ist `null` |
| `webhook.test` | Knopf „Test senden“; `data` enthält nur `"test": true` |

Wechselt eine Webseite von einem Kunden zu einem anderen, kommen zwei Nachrichten: `site.unassigned` mit dem bisherigen und `site.assigned` mit dem neuen Kunden.

Zertifikat, Speicher und Sicherung meldet das Panel je Zustand einmal, nicht jeden Tag erneut: beim Speicher erst wieder, nachdem der Verbrauch 5 Prozentpunkte unter die Schwelle gefallen war, bei der Sicherung nach der nächsten gelungenen. Von Hand gestartete Sicherungen zählen nicht. Was beim Einschalten der Webhooks schon so ist, meldet das Panel nicht nachträglich; lies den Stand dafür einmal über die API.

### Signatur prüfen

Der Kopf `OWPanel-Signature` hat die Form `t=<Unixzeit>,v1=<Signatur>`. Die Signatur ist HMAC-SHA256 über `<t>.<Inhalt>` mit dem Schlüssel. Prüfe sie immer am unveränderten Inhalt, bevor du ihn liest, und verwirf Nachrichten, deren `t` älter als 5 Minuten ist. Die Uhr deines Servers muss dafür stimmen.

```php
<?php
// hooks/owpanel.php
$secret = getenv('OWPANEL_WEBHOOK_SECRET');
$body = file_get_contents('php://input');

// Signatur und Alter prüfen, erst danach den Inhalt lesen.
if (! is_string($secret) || $secret === ''
    || ! preg_match('/^t=(\d+),v1=([0-9a-f]{64})$/', $_SERVER['HTTP_OWPANEL_SIGNATURE'] ?? '', $m)
    || abs(time() - (int) $m[1]) > 300
    || ! hash_equals(hash_hmac('sha256', $m[1] . '.' . $body, $secret), $m[2])) {
    http_response_code(400);
    exit;
}

$event = json_decode($body, true);

// Dieselbe Nachricht kann mehrmals kommen: id ist der Primärschlüssel.
$pdo = new PDO('mysql:host=localhost;dbname=homepage', 'homepage', getenv('DB_PASSWORD'));
$new = $pdo->prepare('INSERT IGNORE INTO owpanel_events (id, type, body) VALUES (?, ?, ?)');
$new->execute([$event['id'], $event['type'], $body]);

// Verarbeiten übernimmt ein Cronjob; die Antwort geht sofort zurück.
http_response_code(204);
```

### Zustellung

- Jede Antwort mit 2xx innerhalb von 10 Sekunden gilt als zugestellt. Antworte deshalb sofort und verarbeite die Nachricht danach. Weiterleitungen folgt das Panel nicht.
- Sonst versucht es das Panel nach 1 Minute, 5 Minuten, 30 Minuten, 2 Stunden und 12 Stunden erneut. Danach bekommst du eine [Benachrichtigung](docs:notifications) und kannst die Nachricht im Protokoll **erneut senden**.
- Bei jedem Versuch sind `t` und Signatur neu; `id` und `occurred_at` bleiben. Prüfe das Alter also an `t`, und erkenne doppelte Nachrichten an der `id`.
- Die Reihenfolge ist nicht garantiert. Lies nach einer Nachricht den aktuellen Stand über die API, und gleiche ihn zusätzlich einmal am Tag ab.
- Das Protokoll zeigt die letzten 50 Zustellungen und reicht 30 Tage zurück.

## Fehler und Grenzen

Fehler haben immer dieselbe Form; `code` bleibt stabil, `message` ist englisch oder mit `Accept-Language: de` deutsch:

```json
{"error": {"code": "missing_ability", "message": "The token lacks the right for this request."}}
```

| Status | `code` | Bedeutung |
|---|---|---|
| 400 | `token_in_url` | Token in der Adresse statt im Kopf |
| 401 | `unauthenticated` | Kein, ein unbekanntes, abgelaufenes oder widerrufenes Token |
| 403 | `ip_not_allowed` | Token für diese Adresse nicht freigegeben |
| 403 | `missing_ability` | Dem Token fehlt das Recht |
| 404 | `not_found` | Unbekannte ID oder Webseite ohne Kunden |
| 409 | `conflict` | Kundennummer schon vergeben; `id` nennt den Kunden |
| 422 | `invalid` | Ungültige Angaben; `fields` nennt die Felder |
| 429 | `rate_limited` | Zu viele Anfragen; `Retry-After` nennt die Sekunden |

- Je Token sind 120 lesende und 30 ändernde Anfragen je Minute erlaubt.
- Nach 10 abgewiesenen Anfragen in einer Minute wartet die Adresse eine Minute, auch mit gültigem Token. Das steht im Audit-Log.
- Speichere Antworten auf der Homepage etwa 60 Sekunden zwischen, statt bei jedem Seitenaufruf neu zu fragen.

## Versionen

Die Version steht im Pfad (`/api/v1`). Innerhalb von v1 kommen nur Felder und Anfragen hinzu; ein Client muss unbekannte Felder übergehen. Entfernt oder geändert wird erst mit `/api/v2`.

## Beispiel in PHP

Ohne weitere Bibliotheken, für den Server der Homepage:

```php
<?php
function owpanel(string $method, string $path, ?array $body = null): ?array
{
    $ch = curl_init('https://panel.example.de/api/v1' . $path);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_HTTPHEADER => array_filter([
            'Authorization: Bearer ' . getenv('OWPANEL_TOKEN'),
            'Accept: application/json',
            $body !== null ? 'Content-Type: application/json' : null,
        ]),
        CURLOPT_POSTFIELDS => $body !== null ? json_encode($body) : null,
    ]);
    $json = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    if ($status === 204) {
        return null;
    }
    if ($json === false || $status >= 400) {
        throw new RuntimeException("OWPanel answered $status");
    }

    return json_decode($json, true);
}

$customer = owpanel('GET', '/customers?external_id=' . rawurlencode('kd1234'))['data'][0] ?? null;
if ($customer !== null) {
    foreach (owpanel('GET', '/customers/' . $customer['id'] . '/sites')['data'] as $site) {
        printf("%s: %s, <a href=\"%s\">Verwalten</a>\n", $site['domain'], $site['status'], $site['panel_url']);
    }
}
```

Das Token kommt aus einer Umgebungsvariablen oder einer Datei außerhalb des Webverzeichnisses, nie aus dem Code.
