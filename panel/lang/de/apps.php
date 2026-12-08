<?php

return [
    'title' => 'Apps',
    'pretitle' => 'Docker-Apps',
    'all' => 'Alle Projekte',
    'empty' => 'Noch kein Projekt.',
    'empty_hint' => 'Eine App ist ein Docker-Compose-Projekt auf einem Anwendungs-Server.',
    'no_servers' => 'Für Apps braucht es einen Anwendungs-Server. Lege ihn unter Server → „Server hinzufügen“ an.',
    'busy' => 'Für diese App läuft noch eine Aufgabe. Warte, bis sie fertig ist.',

    'uptime_days' => ':days T :time',

    'service_toast' => [
        'start' => 'Der Container :service wird gestartet.',
        'stop' => 'Der Container :service wird angehalten.',
        'restart' => 'Der Container :service wird neu gestartet.',
    ],

    'service_title' => [
        'start' => ':service starten',
        'stop' => ':service anhalten',
        'restart' => ':service neu starten',
    ],

    'busy_text' => [
        'deploy' => 'App wird eingerichtet …',
        'start' => 'App startet …',
        'stop' => 'App wird angehalten …',
        'restart' => 'App startet neu …',
        'refresh' => 'Zustand wird gelesen …',
        'remove' => 'App wird entfernt …',
    ],

    'fields' => [
        'name' => 'Projektname',
        'project' => 'Projekt',
        'since' => 'Läuft seit',
        'server' => 'Anwendungs-Server',
        'status' => 'Zustand',
        'services' => 'Container',
        'usage' => 'Auslastung',
        'usage_per_service' => 'Auslastung Container',
        'usage_total' => 'Auslastung gesamt',
        'compose' => 'Compose-Datei',
        'env' => 'Variablen',
    ],

    'usage' => [
        'cpu' => 'CPU :value',
        'memory' => 'RAM :value',
        'cpu_title' => 'Anteil an allen Kernen des Servers, aus docker stats',
        'memory_title' => ':percent des Arbeitsspeichers des Servers',
        'waiting' => 'Wird gelesen …',
    ],

    'statuses' => [
        'deploying' => 'wird eingerichtet',
        'running' => 'läuft',
        'stopped' => 'angehalten',
        'failed' => 'Fehler',
        'removing' => 'wird entfernt',
    ],

    'create' => [
        'title' => 'Neues Projekt',
        'form' => 'Projekt',
        'submit' => 'Projekt anlegen und starten',
        'name_hint' => 'Kleinbuchstaben, Ziffern und Bindestriche, 2 bis 32 Zeichen, z. B. pocket-id. Er bleibt; Verzeichnis und Compose-Projekt heißen danach.',
        'compose_hint' => 'Die Datei so, wie sie Docker Compose liest. Ports vergibt das Panel über die Domains, deshalb hier keine „ports“. Daten nur als Bind-Mount unter ./data/, z. B. „./data/app:/app/data“. Variablen mit ${NAME} einsetzen.',
        'env_hint' => 'Eine Variable je Zeile, NAME=Wert. Das Panel speichert sie verschlüsselt und zeigt sie nur auf Anforderung.',
    ],

    'about' => [
        'title' => 'Was eine App darf',
        'text' => 'Der Anwendungs-Server prüft jede Compose-Datei, bevor er sie startet. Nicht erlaubt sind erweiterte Rechte (privileged, cap_add, Geräte), das Netz oder andere Namensräume des Servers, build, benannte Volumes, externe Netze, eigene Containernamen, Ports und Bind-Mounts außerhalb von ./data/. Lehnt er ab, steht der Grund im Protokoll der Aufgabe.',
    ],

    'show' => [
        'state' => 'Zustand',
        'server' => 'Server',
        'directory' => 'Verzeichnis',
        'checked' => 'Zuletzt gelesen',
        'count' => ':running von :total',
        'no_services' => 'Noch keine Container.',
        'service' => 'Dienst',
        'since' => 'Läuft seit',
        'image' => 'Image',
        'state_col' => 'Zustand',
        'health' => 'Gesundheit',
        'exit_code' => 'Exit-Code :code',
        'service_actions' => 'Aktionen',
        'last_task' => 'Letzte Aufgabe',
        'error' => 'Die letzte Aufgabe ist fehlgeschlagen: :error',
    ],

    'actions' => [
        'start' => 'Starten',
        'stop' => 'Anhalten',
        'restart' => 'Neu starten',
        'refresh' => 'Zustand lesen',
        'deploy' => 'Neu einrichten',
    ],

    'compose' => [
        'title' => 'Compose-Datei',
        'submit' => 'Speichern und neu einrichten',
        'hint' => 'Nach dem Speichern liest der Server die Datei neu, prüft sie und startet die App damit. Startet sie nicht, kommt die vorherige Fassung zurück.',
    ],

    'env' => [
        'title' => 'Variablen',
        'show' => 'Variablen anzeigen und ändern',
        'hidden' => 'Die Variablen sind verschlüsselt gespeichert und werden nur auf Anforderung gezeigt. Das Anzeigen steht im Audit-Log.',
        'count' => '{0} Keine Variablen.|{1} Eine Variable.|[2,*] :count Variablen.',
        'submit' => 'Speichern und neu einrichten',
        'invalid' => 'Jede Zeile ist NAME=Wert, ein Kommentar mit # oder leer: „:line“',
    ],

    'logs' => [
        'title' => 'Logs',
        'all' => 'Alle Container',
        'service' => 'Container :service',
        'empty' => 'Keine Einträge.',
        'hint' => 'Die Ausgabe der Container, wie Docker sie aufbewahrt (je Container bis 50 MB).',
    ],

    'adopt' => [
        'button' => 'Vorhandenes übernehmen',
        'hint' => 'Liegt auf dem Server schon ein Verzeichnis mit diesem Namen, z. B. von einem entfernten Projekt mit behaltenen Daten, holt „Vorhandenes übernehmen“ Compose-Datei und Variablen von dort.',
        'loaded' => 'Compose-Datei und Variablen aus /srv/owpanel/apps/:name/ übernommen; die Daten (:data) bleiben dort. Prüfe die Datei und lege das Projekt an.',
        'containers' => '{1} Ein Container dieses Projekts ist noch auf dem Server; er wird dabei ersetzt.|[2,*] :count Container dieses Projekts sind noch auf dem Server; sie werden dabei ersetzt.',
        'missing' => 'Auf :server gibt es kein Verzeichnis :name mit einer Compose-Datei.',
        'failed' => 'Das Verzeichnis konnte nicht gelesen werden: :error',
    ],

    'domains' => [
        'title' => 'Domains',
        'empty' => 'Noch keine Domain. Ohne Domain ist die App nur auf dem Server selbst erreichbar.',
        'domain' => 'Domain',
        'target' => 'Ziel',
        'state' => 'Zustand',
        'certificate' => 'Zertifikat',
        'dns' => 'DNS',
        'actions' => 'Aktionen',
        'until' => 'bis :date',
        'no_certificate' => 'ohne',
        'statuses' => [
            'pending' => 'wird eingerichtet',
            'waiting_dns' => 'wartet auf DNS',
            'active' => 'aktiv',
            'failed' => 'Fehler',
            'removing' => 'wird entfernt',
        ],
        'steps' => [
            'ports' => 'Schritt 1 von 4: Port auf 127.0.0.1 veröffentlichen',
            'backend' => 'Schritt 2 von 4: Backend auf dem Anwendungs-Server',
            'gateway' => 'Schritt 3 von 4: Gateway (HTTP)',
            'dns' => 'Schritt 4 von 4: wartet, bis DNS auf das Gateway zeigt',
            'certificate' => 'Schritt 4 von 4: Zertifikat von Let\'s Encrypt',
        ],
        'errors' => [
            'dns_timeout' => 'DNS zeigte nach 30 Minuten noch nicht auf das Gateway; die Domain läuft ohne Zertifikat. Prüfe die Einträge und fordere es erneut an.',
            'certificate_refused' => 'Let\'s Encrypt hat kein Zertifikat ausgestellt; die Domain läuft ohne. Das Protokoll der letzten Gateway-Aufgabe nennt den Grund.',
        ],
        'add' => 'Domain hinzufügen',
        'service' => 'Container (Dienst)',
        'port' => 'Port im Container',
        'port_hint' => 'Der Port, auf dem die App im Container lauscht, z. B. 1411 bei Pocket ID. Das Panel veröffentlicht ihn nur auf 127.0.0.1 des Servers.',
        'body' => 'Uploadgröße (MB)',
        'timeout' => 'Timeout (Sekunden)',
        'tls' => 'Zertifikat von Let\'s Encrypt anfordern (HTTPS mit HTTP/3)',
        'dns_create' => 'Fehlende DNS-Einträge (A/AAAA auf das Gateway) über die Hetzner-API anlegen',
        'submit' => 'Domain hinzufügen',
        'busy' => 'Domain wird eingerichtet …',
        'connect' => 'Zertifikat anfordern',
        'set_dns' => 'DNS setzen',
        'remove' => ':domain entfernen',
        'no_port' => 'Alle Ports von 20000 bis 29999 sind vergeben.',
        'dns_no_zone' => 'Die Zone dieser Domain ist über die Hetzner-API nicht erreichbar.',
        'dns_done' => '{0} Die DNS-Einträge waren schon richtig.|{1} Ein DNS-Eintrag wurde gesetzt.|[2,*] :count DNS-Einträge wurden gesetzt.',
        'dns_failed' => 'DNS-Einträge konnten nicht gesetzt werden: :error',
        'about_title' => 'So kommt die App ins Netz',
        'about' => 'Das Gateway auf dem Panel-Server nimmt die Domain mit Zertifikat und HTTP/3 an und gibt sie verschlüsselt an das Backend des Anwendungs-Servers weiter. Dort erreicht sie den Container über 127.0.0.1. WebSockets gehen durch. Die DNS-Einträge zeigen wie bei Webseiten auf das Gateway. Die Domain ist zuerst über HTTP erreichbar; das Zertifikat fordert das Panel an, sobald die Nameserver auf das Gateway zeigen (bis zu 30 Minuten). „Zertifikat anfordern“ startet das erneut. Beim Entfernen gehen Zertifikat und die vom Panel gesetzten DNS-Einträge mit, solange diese noch auf das Gateway zeigen.',
        'toast' => [
            'adding' => 'Die Domain :domain wird eingerichtet.',
            'connecting' => 'Backend und Gateway für :domain werden neu eingerichtet.',
            'removing' => 'Die Domain :domain wird entfernt.',
        ],
    ],

    'remove' => [
        'title' => 'App entfernen',
        'text' => 'Hält die Container an und entfernt sie mit ihren Netzen und anonymen Volumes. Ohne Häkchen wird auch das Verzeichnis mit den Daten gelöscht. Images bleiben auf dem Server. Die Domains gehen mit: ihre Zertifikate und die DNS-Einträge, die das Panel gesetzt hat, solange sie noch auf das Gateway zeigen; fremde oder geänderte Einträge bleiben.',
        'keep_data' => 'Verzeichnis mit den Daten auf dem Server behalten',
        'confirm' => 'Zur Bestätigung den Namen der App eingeben',
        'submit' => 'App entfernen',
        'mismatch' => 'Der Name stimmt nicht.',
    ],

    'menu' => [
        'state' => 'Zustand',
        'logs' => 'Logs',
        'domains' => 'Domains',
        'env' => 'Variablen',
    ],

    'toast' => [
        'created' => 'Die App :name wird eingerichtet.',
        'deploying' => 'Die App wird neu eingerichtet.',
        'deploy' => 'Die App wird neu eingerichtet.',
        'start' => 'Die App wird gestartet.',
        'stop' => 'Die App wird angehalten.',
        'restart' => 'Die App wird neu gestartet.',
        'refresh' => 'Der Zustand wird gelesen.',
        'removing' => 'Die App wird entfernt.',
        'removed' => 'Die App :name ist entfernt.',
    ],
];
