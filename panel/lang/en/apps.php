<?php

return [
    'title' => 'Apps',
    'pretitle' => 'Docker apps',
    'all' => 'All projects',
    'empty' => 'No project yet.',
    'empty_hint' => 'An app is a Docker Compose project on an application server.',
    'no_servers' => 'Apps need an application server. Add one under Servers → "Add server".',
    'busy' => 'A task of this app is still running. Wait until it is done.',

    'uptime_days' => ':days d :time',

    'service_toast' => [
        'start' => 'The container :service is being started.',
        'stop' => 'The container :service is being stopped.',
        'restart' => 'The container :service is being restarted.',
    ],

    'service_title' => [
        'start' => 'Start :service',
        'stop' => 'Stop :service',
        'restart' => 'Restart :service',
    ],

    'busy_text' => [
        'deploy' => 'Setting up the app …',
        'start' => 'Starting the app …',
        'stop' => 'Stopping the app …',
        'restart' => 'Restarting the app …',
        'refresh' => 'Reading the state …',
        'remove' => 'Removing the app …',
    ],

    'fields' => [
        'name' => 'Project name',
        'project' => 'Project',
        'since' => 'Running since',
        'server' => 'Application server',
        'status' => 'State',
        'services' => 'Containers',
        'usage' => 'Usage',
        'usage_per_service' => 'Usage of containers',
        'usage_total' => 'Total usage',
        'compose' => 'Compose file',
        'env' => 'Variables',
    ],

    'usage' => [
        'cpu' => 'CPU :value',
        'memory' => 'RAM :value',
        'cpu_title' => 'Share of all cores of the server, from docker stats',
        'memory_title' => ':percent of the memory of the server',
        'waiting' => 'Reading …',
    ],

    'statuses' => [
        'deploying' => 'setting up',
        'running' => 'running',
        'stopped' => 'stopped',
        'failed' => 'error',
        'removing' => 'removing',
    ],

    'create' => [
        'title' => 'New project',
        'form' => 'Project',
        'submit' => 'Create and start project',
        'name_hint' => 'Lowercase letters, digits and hyphens, 2 to 32 characters, e.g. pocket-id. It stays; directory and Compose project are named after it.',
        'compose_hint' => 'The file as Docker Compose reads it. The panel assigns ports through the domains, so no "ports" here. Data only as bind mounts below ./data/, e.g. "./data/app:/app/data". Put in variables with ${NAME}.',
        'env_hint' => 'One variable per line, NAME=value. The panel keeps them encrypted and shows them only on request.',
    ],

    'about' => [
        'title' => 'What an app may use',
        'text' => 'The application server checks every Compose file before it starts it. Not allowed are extended rights (privileged, cap_add, devices), the network or other namespaces of the server, build, named volumes, external networks, own container names, ports and bind mounts outside ./data/. If it refuses, the reason is in the log of the task.',
    ],

    'show' => [
        'state' => 'State',
        'server' => 'Server',
        'directory' => 'Directory',
        'checked' => 'Last read',
        'count' => ':running of :total',
        'no_services' => 'No containers yet.',
        'service' => 'Service',
        'since' => 'Running since',
        'image' => 'Image',
        'state_col' => 'State',
        'health' => 'Health',
        'exit_code' => 'exit code :code',
        'service_actions' => 'Actions',
        'last_task' => 'Last task',
        'error' => 'The last task failed: :error',
    ],

    'actions' => [
        'start' => 'Start',
        'stop' => 'Stop',
        'restart' => 'Restart',
        'refresh' => 'Read state',
        'deploy' => 'Set up again',
    ],

    'compose' => [
        'title' => 'Compose file',
        'submit' => 'Save and set up again',
        'hint' => 'After saving, the server reads the file again, checks it and starts the app with it. If it does not start, the previous version comes back.',
    ],

    'env' => [
        'title' => 'Variables',
        'show' => 'Show and change variables',
        'hidden' => 'The variables are stored encrypted and shown only on request. Showing them is recorded in the audit log.',
        'count' => '{0} No variables.|{1} One variable.|[2,*] :count variables.',
        'submit' => 'Save and set up again',
        'invalid' => 'Every line is NAME=value, a comment with # or empty: ":line"',
    ],

    'logs' => [
        'title' => 'Logs',
        'all' => 'All containers',
        'service' => 'Container :service',
        'empty' => 'No entries.',
        'hint' => 'The output of the containers as Docker keeps it (up to 50 MB per container).',
    ],

    'adopt' => [
        'button' => 'Take over existing',
        'hint' => 'If the server already has a directory with this name, e.g. from a removed project whose data was kept, "Take over existing" fetches its Compose file and variables from there.',
        'loaded' => 'Compose file and variables taken from /srv/owpanel/apps/:name/; the data (:data) stays there. Check the file and create the project.',
        'containers' => '{1} One container of this project is still on the server; it will be replaced.|[2,*] :count containers of this project are still on the server; they will be replaced.',
        'missing' => ':server has no directory :name with a Compose file.',
        'failed' => 'The directory could not be read: :error',
    ],

    'domains' => [
        'title' => 'Domains',
        'empty' => 'No domain yet. Without a domain the app is reachable on the server itself only.',
        'domain' => 'Domain',
        'target' => 'Target',
        'state' => 'State',
        'certificate' => 'Certificate',
        'dns' => 'DNS',
        'actions' => 'Actions',
        'until' => 'until :date',
        'no_certificate' => 'none',
        'statuses' => [
            'pending' => 'setting up',
            'waiting_dns' => 'waiting for DNS',
            'active' => 'active',
            'failed' => 'error',
            'removing' => 'removing',
        ],
        'steps' => [
            'ports' => 'Step 1 of 4: publishing the port on 127.0.0.1',
            'backend' => 'Step 2 of 4: backend on the application server',
            'gateway' => 'Step 3 of 4: gateway (HTTP)',
            'dns' => 'Step 4 of 4: waiting until DNS points to the gateway',
            'certificate' => 'Step 4 of 4: certificate from Let\'s Encrypt',
        ],
        'errors' => [
            'dns_timeout' => 'After 30 minutes DNS did not point to the gateway yet; the domain runs without a certificate. Check the records and request it again.',
            'certificate_refused' => 'Let\'s Encrypt issued no certificate; the domain runs without one. The log of the last gateway task says why.',
        ],
        'add' => 'Add domain',
        'service' => 'Container (service)',
        'port' => 'Port in the container',
        'port_hint' => 'The port the app listens on in the container, e.g. 1411 for Pocket ID. The panel publishes it on 127.0.0.1 of the server only.',
        'body' => 'Upload size (MB)',
        'timeout' => 'Timeout (seconds)',
        'tls' => 'Request a certificate from Let\'s Encrypt (HTTPS with HTTP/3)',
        'dns_create' => 'Create missing DNS records (A/AAAA to the gateway) through the Hetzner API',
        'submit' => 'Add domain',
        'busy' => 'Setting up the domain …',
        'connect' => 'Request certificate',
        'set_dns' => 'Set DNS',
        'remove' => 'Remove :domain',
        'no_port' => 'All ports from 20000 to 29999 are taken.',
        'dns_no_zone' => 'The zone of this domain cannot be reached through the Hetzner API.',
        'dns_done' => '{0} The DNS records were right already.|{1} One DNS record was set.|[2,*] :count DNS records were set.',
        'dns_failed' => 'DNS records could not be set: :error',
        'about_title' => 'How the app reaches the web',
        'about' => 'The gateway on the panel server takes the domain with certificate and HTTP/3 and passes it encrypted to the backend of the application server, which reaches the container on 127.0.0.1. WebSockets pass. The DNS records point to the gateway as for websites. The domain is reachable over HTTP first; the panel requests the certificate as soon as the name servers point to the gateway (up to 30 minutes). "Request certificate" starts that again. On removal the certificate and the DNS records the panel set go with it, as long as they still point to the gateway.',
        'toast' => [
            'adding' => 'Domain :domain is being set up.',
            'connecting' => 'Backend and gateway for :domain are being set up again.',
            'removing' => 'Domain :domain is being removed.',
        ],
    ],

    'remove' => [
        'title' => 'Remove app',
        'text' => 'Stops the containers and removes them with their networks and anonymous volumes. Without the tick the directory with the data is deleted too. Images stay on the server. The domains go with it: their certificates and the DNS records the panel set, as long as they still point to the gateway; records set or changed by someone else stay.',
        'keep_data' => 'Keep the directory with the data on the server',
        'confirm' => 'Enter the name of the app to confirm',
        'submit' => 'Remove app',
        'mismatch' => 'The name does not match.',
    ],

    'menu' => [
        'state' => 'State',
        'logs' => 'Logs',
        'domains' => 'Domains',
        'env' => 'Variables',
    ],

    'toast' => [
        'created' => 'App :name is being set up.',
        'deploying' => 'The app is being set up again.',
        'deploy' => 'The app is being set up again.',
        'start' => 'The app is starting.',
        'stop' => 'The app is stopping.',
        'restart' => 'The app is restarting.',
        'refresh' => 'The state is being read.',
        'removing' => 'The app is being removed.',
        'removed' => 'App :name has been removed.',
    ],
];
