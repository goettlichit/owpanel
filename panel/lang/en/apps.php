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
        'compose' => 'Compose file',
        'env' => 'Variables',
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
        'compose_hint' => 'The file as Docker Compose reads it. The panel assigns ports later through the domains, so no "ports" here. Data only as bind mounts below ./data/, e.g. "./data/app:/app/data". Put in variables with ${NAME}.',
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
        'running' => ':running of :total running',
        'no_services' => 'No containers yet.',
        'service' => 'Service',
        'since' => 'Running since',
        'image' => 'Image',
        'state_col' => 'State',
        'health' => 'Health',
        'exit_code' => 'exit code :code',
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

    'remove' => [
        'title' => 'Remove app',
        'text' => 'Stops the containers and removes them with their networks and anonymous volumes. Without the tick the directory with the data is deleted too. Images stay on the server.',
        'keep_data' => 'Keep the directory with the data on the server',
        'confirm' => 'Enter the name of the app to confirm',
        'submit' => 'Remove app',
        'mismatch' => 'The name does not match.',
    ],

    'menu' => [
        'state' => 'State',
        'logs' => 'Logs',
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
