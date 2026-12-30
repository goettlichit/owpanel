<?php

return [
    'title' => 'API',

    'tokens' => [
        'title' => 'Tokens',
        'empty' => 'Noch keine Tokens. Mit einem Token liest etwa die eigene Homepage Kunden, Pakete und Webseiten.',
        'columns' => [
            'name' => 'Name',
            'abilities' => 'Rechte',
            'ips' => 'Erlaubte Adressen',
            'expires' => 'Läuft ab',
            'used' => 'Zuletzt benutzt',
        ],
        'ips_any' => 'alle',
        'never' => 'nie',
        'expired' => 'abgelaufen',
        'expires_soon' => 'läuft bald ab',
        'unused' => 'noch nie',
        'revoke' => 'Widerrufen',
        'revoke_named' => 'Token :name widerrufen',
        'revoked' => 'Token :name widerrufen. Anfragen damit werden ab sofort abgewiesen.',

        'actions' => 'Aktionen',
        'token' => 'Token',
        'edit' => 'Bearbeiten',
        'edit_named' => 'Token :name bearbeiten',
        'edit_title' => 'Token „:name“ bearbeiten',
        'edit_card' => 'Name, Rechte und Adressen',
        'edit_expiry_hint' => 'Der Ablauf bleibt. Für eine längere Laufzeit erstellst du ein neues Token und widerrufst dieses.',
        'edit_info_title' => 'Das Token bleibt',
        'edit_info' => 'Das andere System behält sein Token. Neue Rechte und Adressen gelten ab der nächsten Anfrage; die Änderung steht im Audit-Log.',
        'save' => 'Speichern',
        'cancel' => 'Abbrechen',
        'updated' => 'Token :name gespeichert. Die neuen Rechte und Adressen gelten ab sofort.',

        'create_title' => 'Token erstellen',
        'create' => 'Token erstellen',
        'name' => 'Name',
        'name_placeholder' => 'z. B. Homepage',
        'name_taken' => 'Es gibt schon ein Token mit diesem Namen.',
        'abilities' => 'Rechte',
        'expiry' => 'Gültig für',
        'months' => '{1} :count Monat|[2,*] :count Monate',
        'expiry_hint' => ':days Tage vor dem Ablauf meldet das Panel das über die Benachrichtigungen. Der Ablauf lässt sich später nicht ändern; Name, Rechte und Adressen schon.',
        'ips' => 'Nur von diesen Adressen',
        'ips_hint' => 'Optional, empfohlen: die Adresse des Servers, auf dem die Homepage läuft. Eine Adresse oder ein Netz je Zeile, leer erlaubt alle Adressen.',
        'ip_invalid' => '„:value“ ist keine IP-Adresse und kein Netz.',
        'ip_too_many' => 'Höchstens :max Adressen oder Netze.',

        'new_title' => 'Neues Token „:name“',
        'new_text' => 'Trag das Token in der Konfiguration des anderen Systems ein. Es gehört dort auf den Server, nie in eine Webseite im Browser.',
        'new_once' => 'Das Token wird nur jetzt angezeigt. Das Panel speichert nur einen Prüfwert; geht das Token verloren, widerrufst du es und erstellst ein neues.',
    ],

    'abilities' => [
        'customers_read' => [
            'label' => 'Kunden lesen',
            'hint' => 'Kundennummer, externe Kundennummer, Paket, Verbrauch und Zahlungshinweis, ohne Namen und E-Mail-Adressen.',
        ],
        'sites_read' => [
            'label' => 'Webseiten lesen',
            'hint' => 'Webseiten von Kunden mit Status, Zertifikat und Verbrauch, ohne Server und Pfade.',
        ],
        'packages_read' => [
            'label' => 'Pakete lesen',
            'hint' => 'Pakete mit ihren Grenzen.',
        ],
        'status_read' => [
            'label' => 'Status aller Server lesen',
            'hint' => 'Zustand, Auslastung und Updates aller Server und die offenen Warnungen, etwa für die App in der Menüleiste. Nicht für die Homepage gedacht.',
        ],
        'customers_write' => [
            'label' => 'Kunden anlegen und ändern',
            'hint' => 'Kunden mit Nummer, Name, E-Mail-Adresse und Paket anlegen und ändern. Antworten enthalten keine Namen; Zugänge ändert die API nicht.',
        ],
        'payment_notices_write' => [
            'label' => 'Zahlungshinweise setzen',
            'hint' => 'Einen Zahlungshinweis je Kunde setzen und entfernen. Er sperrt nichts.',
        ],
    ],

    'usage' => [
        'title' => 'So nutzt ein anderes System die API',
        'text' => 'Die API liest Kunden, Pakete und Webseiten, legt Kunden an, ändert sie und setzt Zahlungshinweise. Sie löscht und sperrt nichts und nennt keine Server, außer mit dem Recht „Status aller Server lesen“.',
        'base' => 'Adresse',
        'header_only' => 'Das Token steht nur im Kopf „Authorization: Bearer“, nie in der Adresse.',
        'server_side' => 'Aufrufe nur vom Server des anderen Systems über HTTPS; die API sendet keine CORS-Kopfzeilen.',
        'limits' => 'Je Token :read lesende und :write ändernde Anfragen je Minute.',
    ],

    // Overview of all requests (E-271); keys are the names of the routes.
    'endpoints' => [
        'title' => 'Alle API-Aufrufe',
        'docs' => 'Dokumentation',
        'docs_path' => '/docs/api/',
        'hint' => '{id} ist die ID des Kunden, der Webseite oder des Pakets aus der jeweiligen Liste. Beispiele mit Antworten stehen in der Dokumentation.',
        'any_token' => 'jedes Token',
        'no_token' => 'keins',
        'columns' => [
            'request' => 'Aufruf',
            'purpose' => 'Zweck',
            'ability' => 'Nötiges Recht',
            'tokens' => 'Erlaubt für',
        ],
        'list' => [
            'token' => [
                'text' => 'Zeigt Name, Rechte und Ablauf des eigenen Tokens. Gut als Verbindungstest.',
            ],
            'customers_index' => [
                'text' => 'Liste der Kunden mit Paket, Verbrauch und Zahlungshinweis.',
                'fields' => 'Filter: external_id, number. Seiten: page, per_page.',
            ],
            'customers_show' => [
                'text' => 'Ein Kunde.',
            ],
            'customers_sites' => [
                'text' => 'Webseiten eines Kunden.',
                'fields' => 'Seiten: page, per_page.',
            ],
            'sites_index' => [
                'text' => 'Alle Webseiten, die Kunden gehören.',
                'fields' => 'Filter: customer. Seiten: page, per_page.',
            ],
            'sites_show' => [
                'text' => 'Eine Webseite mit Status, Zertifikat, Verbrauch und letzter Sicherung.',
            ],
            'packages_index' => [
                'text' => 'Liste der Pakete mit ihren Grenzen.',
                'fields' => 'Seiten: page, per_page.',
            ],
            'packages_show' => [
                'text' => 'Ein Paket.',
            ],
            'status' => [
                'text' => 'Zustand aller Server mit Auslastung und Updates, dazu offene Warnungen und die Version des Panels.',
            ],
            'customers_store' => [
                'text' => 'Legt einen Kunden an. Gibt es die Nummer schon, kommt 409 mit seiner ID.',
                'fields' => 'Pflicht: external_id, first_name, last_name, email. Optional: company, locale, package_id.',
            ],
            'customers_update' => [
                'text' => 'Ändert einen Kunden, nur die gesendeten Felder.',
                'fields' => 'Felder: first_name, last_name, company, email, locale, package_id.',
            ],
            'customers_payment_notice_update' => [
                'text' => 'Setzt den Zahlungshinweis eines Kunden oder ändert ihn.',
                'fields' => 'Optional: since, reference.',
            ],
            'customers_payment_notice_destroy' => [
                'text' => 'Entfernt den Zahlungshinweis.',
            ],
        ],
    ],

    // Answers of the API (E-261). The code next to each message is stable.
    'errors' => [
        'bad_request' => 'Die Anfrage ist ungültig.',
        'token_in_url' => 'Das Token gehört in den Kopf „Authorization: Bearer“, nicht in die Adresse.',
        'unauthenticated' => 'Kein gültiges Token.',
        'forbidden' => 'Kein Zugriff.',
        'ip_not_allowed' => 'Das Token ist für diese Adresse nicht freigegeben.',
        'missing_ability' => 'Dem Token fehlt das Recht für diese Anfrage.',
        'not_found' => 'Nicht gefunden.',
        'method_not_allowed' => 'Diese Methode ist hier nicht erlaubt.',
        'conflict' => 'Die Anfrage widerspricht dem aktuellen Stand.',
        'invalid' => 'Die Angaben sind ungültig.',
        'rate_limited' => 'Zu viele Anfragen. Bitte später erneut versuchen.',
        'unavailable' => 'Das Panel ist gerade nicht erreichbar.',
        'server_error' => 'Interner Fehler.',
    ],
];
