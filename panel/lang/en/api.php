<?php

return [
    'title' => 'API',

    'tokens' => [
        'title' => 'Tokens',
        'empty' => 'No tokens yet. With a token, the own homepage for example reads customers, packages and websites.',
        'columns' => [
            'name' => 'Name',
            'abilities' => 'Rights',
            'ips' => 'Allowed addresses',
            'expires' => 'Expires',
            'used' => 'Last used',
        ],
        'ips_any' => 'all',
        'never' => 'never',
        'expired' => 'expired',
        'expires_soon' => 'expires soon',
        'unused' => 'never',
        'revoke' => 'Revoke',
        'revoke_named' => 'Revoke token :name',
        'revoked' => 'Token :name revoked. Requests with it are refused from now on.',

        'actions' => 'Actions',
        'token' => 'Token',
        'edit' => 'Edit',
        'edit_named' => 'Edit token :name',
        'edit_title' => 'Edit token ":name"',
        'edit_card' => 'Name, rights and addresses',
        'edit_expiry_hint' => 'The expiry stays. For a longer validity, create a new token and revoke this one.',
        'edit_info_title' => 'The token stays',
        'edit_info' => 'The other system keeps its token. New rights and addresses apply from the next request; the change is noted in the audit log.',
        'save' => 'Save',
        'cancel' => 'Cancel',
        'updated' => 'Token :name saved. The new rights and addresses apply right away.',

        'create_title' => 'Create token',
        'create' => 'Create token',
        'name' => 'Name',
        'name_placeholder' => 'e.g. Homepage',
        'name_taken' => 'There is already a token with this name.',
        'abilities' => 'Rights',
        'expiry' => 'Valid for',
        'months' => '{1} :count month|[2,*] :count months',
        'expiry_hint' => ':days days before it expires, the panel says so in the notifications. The expiry cannot be changed later; name, rights and addresses can.',
        'ips' => 'Only from these addresses',
        'ips_hint' => 'Optional, recommended: the address of the server the homepage runs on. One address or network per line; empty allows all addresses.',
        'ip_invalid' => '":value" is neither an IP address nor a network.',
        'ip_too_many' => 'At most :max addresses or networks.',

        'new_title' => 'New token ":name"',
        'new_text' => 'Enter the token in the configuration of the other system. It belongs on that server, never in a web page in the browser.',
        'new_once' => 'The token is shown only now. The panel stores only a check value; if the token is lost, revoke it and create a new one.',
    ],

    'abilities' => [
        'customers_read' => [
            'label' => 'Read customers',
            'hint' => 'Customer number, external customer number, package, usage and payment notice, without names and e-mail addresses.',
        ],
        'sites_read' => [
            'label' => 'Read websites',
            'hint' => 'Websites of customers with state, certificate and usage, without servers and paths.',
        ],
        'packages_read' => [
            'label' => 'Read packages',
            'hint' => 'Packages with their limits.',
        ],
        'status_read' => [
            'label' => 'Read the status of all servers',
            'hint' => 'State, load and updates of all servers and the open alerts, for example for the menu bar app. Not meant for the homepage.',
        ],
        'customers_write' => [
            'label' => 'Create and change customers',
            'hint' => 'Create and change customers with number, name, email address and package. Answers contain no names; the API does not change accesses.',
        ],
        'payment_notices_write' => [
            'label' => 'Set payment notices',
            'hint' => 'Set and remove one payment notice per customer. It suspends nothing.',
        ],
    ],

    'usage' => [
        'title' => 'How another system uses the API',
        'text' => 'The API reads customers, packages and websites, creates and changes customers and sets payment notices. It deletes and suspends nothing and names no servers, except with the right "Read the status of all servers".',
        'base' => 'Address',
        'header_only' => 'The token goes only into the "Authorization: Bearer" header, never into the address.',
        'server_side' => 'Calls only from the other system\'s server over HTTPS; the API sends no CORS headers.',
        'limits' => 'Per token :read reading and :write changing requests per minute.',
    ],

    // Overview of all requests (E-271); keys are the names of the routes.
    'endpoints' => [
        'title' => 'All API requests',
        'docs' => 'Documentation',
        'docs_path' => '/en/docs/api/',
        'hint' => '{id} is the ID of the customer, website or package from the respective list. The documentation has examples with answers.',
        'any_token' => 'any token',
        'no_token' => 'none',
        'columns' => [
            'request' => 'Request',
            'purpose' => 'Purpose',
            'ability' => 'Right needed',
            'tokens' => 'Allowed for',
        ],
        'list' => [
            'token' => [
                'text' => 'Shows name, rights and expiry of the token itself. Good as a connection test.',
            ],
            'customers_index' => [
                'text' => 'List of customers with package, usage and payment notice.',
                'fields' => 'Filters: external_id, number. Pages: page, per_page.',
            ],
            'customers_show' => [
                'text' => 'One customer.',
            ],
            'customers_sites' => [
                'text' => 'Websites of a customer.',
                'fields' => 'Pages: page, per_page.',
            ],
            'sites_index' => [
                'text' => 'All websites that belong to customers.',
                'fields' => 'Filter: customer. Pages: page, per_page.',
            ],
            'sites_show' => [
                'text' => 'One website with state, certificate, usage and last backup.',
            ],
            'packages_index' => [
                'text' => 'List of packages with their limits.',
                'fields' => 'Pages: page, per_page.',
            ],
            'packages_show' => [
                'text' => 'One package.',
            ],
            'status' => [
                'text' => 'State of all servers with load and updates, plus open alerts and the version of the panel.',
            ],
            'customers_store' => [
                'text' => 'Creates a customer. If the number exists already, the answer is 409 with its ID.',
                'fields' => 'Required: external_id, first_name, last_name, email. Optional: company, locale, package_id.',
            ],
            'customers_update' => [
                'text' => 'Changes a customer, only the fields sent.',
                'fields' => 'Fields: first_name, last_name, company, email, locale, package_id.',
            ],
            'customers_payment_notice_update' => [
                'text' => 'Sets or changes the payment notice of a customer.',
                'fields' => 'Optional: since, reference.',
            ],
            'customers_payment_notice_destroy' => [
                'text' => 'Removes the payment notice.',
            ],
        ],
    ],

    // Answers of the API (E-261). The code next to each message is stable.
    'errors' => [
        'bad_request' => 'The request is invalid.',
        'token_in_url' => 'The token belongs in the "Authorization: Bearer" header, not in the address.',
        'unauthenticated' => 'No valid token.',
        'forbidden' => 'Access denied.',
        'ip_not_allowed' => 'The token is not allowed from this address.',
        'missing_ability' => 'The token lacks the right for this request.',
        'not_found' => 'Not found.',
        'method_not_allowed' => 'This method is not allowed here.',
        'conflict' => 'The request conflicts with the current state.',
        'invalid' => 'The data is invalid.',
        'rate_limited' => 'Too many requests. Please try again later.',
        'unavailable' => 'The panel is not available right now.',
        'server_error' => 'Internal error.',
    ],
];
