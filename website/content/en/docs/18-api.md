---
title: API
description: The API for your own homepage: tokens, rights, reading customers, websites and packages, creating and changing customers, setting payment notices, "Manage" with Pocket ID, webhooks.
group: More
icon: api
slug: api
---

Through the API another system connects to the panel, for example your own homepage with customer portal and invoices. The homepage reads customers, packages and websites and shows them to its customers; if you like, it creates new customers in the panel itself. Its accounting sets a **payment notice** when an invoice is open. Billing and customer master data are kept in the other system; the panel stores only name, company, email address, language and customer number.

The API creates no websites, deletes and suspends nothing and names no servers, except with the separate right "Read the status of all servers". It is always called from the other system's server, never from a browser.

```
Homepage (server) ──HTTPS, token──▶ Panel /api/v1
Panel ──HTTPS, signature──▶ Homepage (webhooks)
Customer's browser ──"Manage"──▶ Panel /my/sites/… (login with Pocket ID)
```

## Create a token

1. Under **System → API**, click **Create token**.
2. Give it a name such as "Homepage" and tick only the **rights** it needs:
   - **Read customers** (`customers:read`): customer number, external customer number, package, usage and payment notice, without names and e-mail addresses.
   - **Read websites** (`sites:read`): customers' websites with state, certificate and usage.
   - **Read packages** (`packages:read`): packages with their limits.
   - **Read the status of all servers** (`status:read`): state of the servers and open alerts for your own displays. Not for the homepage; create a separate token for it.
   - **Create and change customers** (`customers:write`): create and change customers with number, name, email address and package.
   - **Set payment notices** (`payment-notices:write`): set and remove one notice per customer.
3. **Valid for** 3, 6 or 12 months (default) or without expiry. 14 days before it expires, the panel says so in the [notifications](docs:notifications).
4. Under **Only from these addresses**, preferably enter the address of the server the homepage runs on, one address or network per line.
5. The token is **shown only once**. Enter it in the homepage's configuration on its server. The panel stores only a check value; if the token is lost, revoke it and create a new one.

You can change name, rights and allowed addresses later with the pencil in the list; the token stays the same and the change applies from the next request. Only the expiry cannot be extended: create a new token and revoke the old one instead. A good setup is one token with the three reading rights for display and a separate one with the writing rights "Create and change customers" and "Set payment notices".

::: tip
The list under **System → API** shows for each token when and from which address it was last used. Changes through the API appear in the audit log as "API: name of the token".
:::

## Requests

- Address: `https://<panel domain>/api/v1`, HTTPS only. Over `http://`, `/api/` answers 403 instead of redirecting.
- The token goes into the `Authorization: Bearer owp_…` header, never into the address; `?token=…` is refused with 400.
- Answers are JSON. Points in time are ISO 8601 in UTC, sizes in bytes, IDs are ULIDs.
- Lists come in pages of 50, with `?per_page=` up to 100 and `?page=`. `meta.total` gives the total, `links.next` the next page.

```bash
curl -s -H "Authorization: Bearer owp_…" https://panel.example.com/api/v1/token
```

```json
{"data": {"api_version": 1, "name": "Homepage", "abilities": ["customers:read", "sites:read", "packages:read"], "allowed_ips": ["203.0.113.10"], "expires_at": "2027-12-16T10:00:00Z"}}
```

`GET /token` needs no right and works as a connection test.

## Customers

| Request | Right |
|---|---|
| `GET /customers` with `?external_id=` or `?number=` | `customers:read` |
| `GET /customers/{id}` | `customers:read` |
| `GET /customers/{id}/sites` | `sites:read` |

The homepage finds its customer by its own number, which the panel shows at the customer as "Customer number of the homepage", or by the panel's customer number (`K10001` or `10001`). Both filters match exactly.

```bash
curl -s -H "Authorization: Bearer owp_…" "https://panel.example.com/api/v1/customers?external_id=kd1234"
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

Without a package, `package` and `storage_limit_bytes` are `null`; `storage_used_bytes` is `null` until something has been measured. Usage is measured every 15 minutes.

### Create and change customers

| Request | Right |
|---|---|
| `POST /customers` | `customers:write` |
| `PATCH /customers/{id}` | `customers:write` |

```bash
curl -s -X POST -H "Authorization: Bearer owp_…" -H "Content-Type: application/json" \
  -d '{"external_id": "KD-10005", "first_name": "Erika", "last_name": "Muster", "email": "erika@example.com", "package_id": "01jfz3h0d9s8r7q6p5n4m3k2ja"}' \
  https://panel.example.com/api/v1/customers
```

| Field | Creating | Content |
|---|---|---|
| `external_id` | required | Your customer number: 1 to 64 letters, digits and `. _ -`, starting with a letter or digit. Unique, upper and lower case do not matter. Cannot be changed through the API. |
| `first_name`, `last_name` | required | up to 255 characters each |
| `email` | required | email address |
| `company` | optional | company, up to 255 characters; `null` removes it |
| `locale` | optional | `de` (default) or `en` |
| `package_id` | optional | ID from `GET /packages`; `null` removes the package |

The answer to `POST` is 201 with the customer as above. Name, company, email address and language can only be written; no answer contains them. `PATCH` changes only the fields sent and answers 200. A smaller package deletes nothing; `usage` shows whether the customer is over it.

**If the number exists already**, `POST` answers 409 with the ID of the existing customer and does not change it. So you can safely repeat a request whose answer got lost:

```json
{"error": {"code": "conflict", "message": "The request conflicts with the current state.", "id": "01jfz3k8m2q7w4x9c6v5b1n0ta"}}
```

If the data sent differs from the panel's, the customer list shows "data differs" and the customer page names the fields. The note goes away once the homepage changes them with `PATCH` or you remove it.

The API creates only the customer and reports it under **Messages**. You set up website, access to the customer area and Pocket ID in the panel. A new email address changes only the customer, not the login.

::: warning
Before the first use, enter the "Customer number of the homepage" for all existing customers. Without it the API does not recognise a customer and creates a second one.
:::

## Websites

| Request | Right |
|---|---|
| `GET /sites`, optionally `?customer=<id>` | `sites:read` |
| `GET /sites/{id}` | `sites:read` |

```json
{
  "data": {
    "id": "01jfz4a1b2c3d4e5f6g7h8j9ka",
    "customer_id": "01jfz3k8m2q7w4x9c6v5b1n0ta",
    "domain": "example.com",
    "www": true,
    "type": "php",
    "php_version": "8.4",
    "status": "active",
    "suspended": false,
    "certificate": {"state": "valid", "expires_at": "2027-02-10T04:12:00Z"},
    "usage": {"files_bytes": 524288000, "databases_bytes": 209715200, "measured_at": "2026-12-16T09:45:00Z"},
    "backup": {"state": "ok", "last_success_at": "2026-12-16T01:32:10Z"},
    "databases": 1,
    "panel_url": "https://panel.example.com/my/sites/01jfz4a1b2c3d4e5f6g7h8j9ka?login=pocket-id",
    "created_at": "2026-11-12T08:31:00Z"
  }
}
```

- `type` is `php` or `static`; for static websites `php_version` is `null`.
- `status` is `pending` (being set up), `active`, `failed` or `deleting`. A suspended website has `suspended: true`; the API does not give the reason.
- `certificate.state` is `valid`, `expiring`, `expired`, `none` or `unknown`.
- `backup.state` is `ok`, `failed` (the last scheduled backup failed) or `none` (never backed up, or backups are switched off). `last_success_at` is the last successful backup, also one by hand, and stays with `failed` and `none`; `null` means that none is known.
- Websites of the administration and websites without a customer do not exist in the API, not even with a known ID.

### "Manage"

`panel_url` takes the customer straight to the website in the customer area. If [Pocket ID](docs:pocket-id) is set up, the link ends in `?login=pocket-id`: whoever is not yet signed in to the panel goes straight to Pocket ID and then back to the website. If homepage and panel use the same Pocket ID instance, nothing has to be entered again.

## Packages

`GET /packages` and `GET /packages/{id}` with the right `packages:read` return `id`, `name` and under `limits` every limit of the package; `null` means unlimited.

## Status of the servers

`GET /status` with the right `status:read` shows at a glance how all servers are doing, for example for the [Mac app](docs:mac-app) in the menu bar. The request only reads and changes nothing.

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
    "alerts": [{"id": "01kdq9…", "type": "certificate_expiring", "title": "Certificate expires", "opened_at": "2026-12-30T09:12:00Z"}]
  }
}
```

- `data.state`: `critical` if a server does not answer; `warning` for open alerts, security updates, a restart that is needed or a server not checked yet; otherwise `ok`.
- `role`: `gateway`, `website`, `application` or `observed`. `state` per server: `online`, `offline` or `unknown`.
- `load` is the latest measurement and `null` if the server does not answer. `updates` is `null` before the first check.
- Alerts only name their kind, in the language from `Accept-Language` (`de` or `en`). What exactly it is about is in the panel. The answer holds no IP addresses.

The panel checks the servers every minute; asking more often gains nothing. Whoever has this token knows your servers: keep it like a password, and give it to no other system.

## Payment notice

| Request | Right |
|---|---|
| `PUT /customers/{id}/payment-notice` | `payment-notices:write` |
| `DELETE /customers/{id}/payment-notice` | `payment-notices:write` |

```bash
curl -s -X PUT -H "Authorization: Bearer owp_…" -H "Content-Type: application/json" \
  -d '{"since": "2026-12-01", "reference": "RE-2026-0042"}' \
  https://panel.example.com/api/v1/customers/01jfz3k8m2q7w4x9c6v5b1n0ta/payment-notice
```

- `since` (optional): since when the invoice is open, as `YYYY-MM-DD`, not in the future.
- `reference` (optional): for example the invoice number, 1 to 40 characters of letters, digits and `. _ / -`.
- The answer is the customer with `payment_notice`. `PUT` can be repeated and then changes date and reference; `DELETE` always answers 204.

The panel shows the notice in the customer list, on the customer page, in the overview, in the list of websites and as a bar on every page of the customer's websites and reports it under **Messages**, by e-mail and without push at first. The customer sees a fixed text in the customer area ("Please check your open invoices") with a link to the customer portal if you enter its address under **System → Settings**; the reference is not shown to the customer. Nothing is suspended. An administrator can remove a notice on the customer page; only the API can set one.

## Webhooks

With webhooks the panel reports changes to websites to your homepage by itself, so the homepage does not have to keep asking.

### Setting up

1. Under **System → API → Set up webhooks** enter the address of your homepage, for example `https://www.example.com/hooks/owpanel.php`. Only HTTPS and publicly reachable addresses are allowed.
2. Choose the events and click **Turn on**.
3. Enter the **secret** in the configuration of the homepage. It is shown only once; if it gets lost, create a new one.
4. Use **Send test** to check that the message arrives.

### Message

For each event the panel sends a `POST` with JSON:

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

Only what belongs to a customer is reported. `external_id` is `null` while the customer has no external customer number. Names, email addresses, notes on a suspension and servers are never included. New events and fields may be added; skip unknown ones.

| Event | Meaning |
|---|---|
| `site.created` | Website created, it is being set up |
| `site.active` | Website is set up |
| `site.failed` | Creating or deleting failed; `operation` is `create` or `delete` |
| `site.suspended` | An administrator suspended the website |
| `site.unsuspended` | An administrator lifted the suspension |
| `site.domain_changed` | Domain changed; `previous_domain` names the old one |
| `site.assigned` | Website belongs to this customer now |
| `site.unassigned` | Website no longer belongs to this customer |
| `site.deleted` | Website deleted |
| `certificate.expiring` | Certificate expires in fewer than 20 days; `expires_at` names the time |
| `certificate.expired` | Certificate has expired; with `expires_at` |
| `storage.threshold` | All websites of the customer together use 80 % or 100 % of the package; `percent` is `80` or `100`, without `site_id` and `domain` |
| `backup.failed` | Scheduled backup failed; `last_success_at` names the last successful one or is `null` |
| `webhook.test` | Button "Send test"; `data` only holds `"test": true` |

If a website moves from one customer to another, two messages arrive: `site.unassigned` with the previous customer and `site.assigned` with the new one.

Certificate, storage and backup are reported once per state, not every day again: storage only after the usage had fallen 5 percentage points below the threshold, a backup after the next successful one. Backups started by hand do not count. What is already so when you turn webhooks on is not reported afterwards; read the present state through the API once.

### Checking the signature

The header `OWPanel-Signature` has the form `t=<Unix time>,v1=<signature>`. The signature is HMAC-SHA256 over `<t>.<body>` with the secret. Always check it on the unchanged body before you read it, and discard messages whose `t` is older than 5 minutes. The clock of your server has to be right for this.

```php
<?php
// hooks/owpanel.php
$secret = getenv('OWPANEL_WEBHOOK_SECRET');
$body = file_get_contents('php://input');

// Check signature and age first, read the body afterwards.
if (! is_string($secret) || $secret === ''
    || ! preg_match('/^t=(\d+),v1=([0-9a-f]{64})$/', $_SERVER['HTTP_OWPANEL_SIGNATURE'] ?? '', $m)
    || abs(time() - (int) $m[1]) > 300
    || ! hash_equals(hash_hmac('sha256', $m[1] . '.' . $body, $secret), $m[2])) {
    http_response_code(400);
    exit;
}

$event = json_decode($body, true);

// The same message can arrive more than once: id is the primary key.
$pdo = new PDO('mysql:host=localhost;dbname=homepage', 'homepage', getenv('DB_PASSWORD'));
$new = $pdo->prepare('INSERT IGNORE INTO owpanel_events (id, type, body) VALUES (?, ?, ?)');
$new->execute([$event['id'], $event['type'], $body]);

// A cron job does the processing; the answer goes back at once.
http_response_code(204);
```

### Delivery

- Every answer with 2xx within 10 seconds counts as delivered. So answer at once and process the message afterwards. The panel does not follow redirects.
- Otherwise the panel tries again after 1 minute, 5 minutes, 30 minutes, 2 hours and 12 hours. After that you get a [notification](docs:notifications) and can **send the message again** from the log.
- `t` and signature are new for each attempt; `id` and `occurred_at` stay. So check the age by `t` and recognise repeated messages by `id`.
- The order is not guaranteed. After a message, read the present state through the API, and compare it once a day as well.
- The log shows the latest 50 deliveries and goes back 30 days.

## Errors and limits

Errors always have the same form; `code` stays stable, `message` is English, or German with `Accept-Language: de`:

```json
{"error": {"code": "missing_ability", "message": "The token lacks the right for this request."}}
```

| Status | `code` | Meaning |
|---|---|---|
| 400 | `token_in_url` | Token in the address instead of the header |
| 401 | `unauthenticated` | No, an unknown, expired or revoked token |
| 403 | `ip_not_allowed` | Token not allowed from this address |
| 403 | `missing_ability` | The token lacks the right |
| 404 | `not_found` | Unknown ID or website without customer |
| 409 | `conflict` | Customer number already in use; `id` names the customer |
| 422 | `invalid` | Invalid data; `fields` names the fields |
| 429 | `rate_limited` | Too many requests; `Retry-After` gives the seconds |

- Per token, 120 reading and 30 changing requests per minute are allowed.
- After 10 refused requests within a minute, the address waits a minute, even with a valid token. This is noted in the audit log.
- Cache answers on the homepage for about 60 seconds instead of asking on every page view.

## Versions

The version is part of the path (`/api/v1`). Within v1 only fields and requests are added; a client must skip unknown fields. Removing or changing something comes only with `/api/v2`.

## Example in PHP

Without further libraries, for the homepage's server:

```php
<?php
function owpanel(string $method, string $path, ?array $body = null): ?array
{
    $ch = curl_init('https://panel.example.com/api/v1' . $path);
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
        printf("%s: %s, <a href=\"%s\">Manage</a>\n", $site['domain'], $site['status'], $site['panel_url']);
    }
}
```

The token comes from an environment variable or a file outside the web root, never from the code.
