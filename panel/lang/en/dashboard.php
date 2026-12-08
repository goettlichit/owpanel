<?php

return [
    'title' => 'Overview',
    'pretitle' => 'OWPanel',

    // Left menu of the overview; monitoring and notifications follow later.
    'menu' => [
        'summary' => 'Summary',
    ],

    'welcome' => [
        'title' => 'Welcome',
        'text' => 'Hello :name. Here you see the key figures on users, websites and logins at a glance, below them whether all servers and apps run, where updates wait and which certificates expire soon. Orange marks what needs your attention.',
        'site' => 'Create website',
        'customer' => 'Create customer',
        'app' => 'New project',
    ],

    'stats' => [
        'users' => 'Users',
        'admins_hint' => '{1} including :count administrator|[0,*] including :count administrators',
        'sites' => 'Websites',
        'sites_hint' => '{1} :tls with certificate, :count database|[0,*] :tls with certificate, :count databases',
        'failed_logins' => 'Failed sign-ins (24 h)',
        'failed_logins_hint' => 'Failed sign-in attempts',
        'lockouts_hint' => '{1} :count lockout after too many attempts|[0,*] :count lockouts after too many attempts',
        'check' => 'Check',
        'two_factor' => 'Two-factor',
        'all_set' => 'All active',
        'two_factor_ok' => 'All administrators use two-factor',
        'two_factor_missing' => '{1} :count administrator without two-factor|[0,*] :count administrators without two-factor',
        'action_needed' => 'Action needed',
    ],

    'servers' => [
        'title' => 'Servers',
        'all_good' => 'All servers can be reached and are up to date, all certificates are valid.',
        'attention' => 'Some servers need attention.',
        'none' => 'No server has been added yet.',
        'certificates' => 'Certificates',
        'panel_certificate' => 'Certificate of the panel',
        'expires' => 'expires on :date',
        'expired' => 'expired on :date',
        'all' => 'All servers',
    ],

    'apps' => [
        'title' => 'Apps',
        'all' => 'All projects',
        'none' => 'No project yet.',
        'all_good' => 'All projects are fully running.',
        'attention' => '{1} One project is not fully running.|[2,*] :count projects are not fully running.',
        'updates' => '{1} New images are available for one project.|[2,*] New images are available for :count projects.',
    ],
];
