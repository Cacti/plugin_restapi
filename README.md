# Cacti REST API Plugin (`restapi`)

An API for Cacti 1.2.32 and later that follows Google's [API Improvement Proposals](https://google.aip.dev/) (resource names, AIP-160 filters, page tokens, `google.rpc.Status` errors) in the gRPC HTTP/JSON transcoding style. It is described by an **OpenAPI 3.1** document and a **proto3** file, and browsable through interactive documentation that follows the active Cacti theme.

To see what it looks like, take [a tour of the API tab](#a-tour-of-the-api-tab). What is planned next is in the [roadmap](ROADMAP.md).

![The API > Usage dashboard: request rates against the limits, burst tokens, throttling and errors](docs/images/api-usage.png)

## Features

### Standards based and predictable

* Designed to Google's API Improvement Proposals: every collection is listed, read, filtered, sorted and paged the same way, so learning one teaches all of them. See [Querying](#querying).
* Self describing: an OpenAPI 3.1 document and a proto3 file, generated for the calling user, ready for client generators, Postman, gRPC gateways and AI tools.
* Interactive documentation inside Cacti (**API > Endpoints**), in your Cacti theme, with a console to try requests. See [Documentation pages](#documentation-pages).
* Clear, machine-readable errors: every error has a stable `reason`, names the field at fault and says when to retry.

### Powerful queries without custom code

* Filters such as `status = 1 AND description:core*` or `lastUpdated >= "2026-12-01"`, sorting on several fields, and free text search.
* Ask for only the fields you need (`readMask`) and page through large results with signed page tokens; `totalSize` tells you how many rows match. See [Paging and row limits](#paging-and-row-limits).
* Follow relationships: `/sites/3/devices`, `/devices/12/graphs`, `/trees/1/items`.
* Graphs as PNG or SVG, and graph data as JSON or CSV, using Cacti's own time spans. See [Graph data export](#graph-data-export).
* Conditional requests (`ETag`, `If-None-Match`) make repeated polling nearly free.

### Safe automation of changes

* Create, update and delete devices, sites, trees, tree items, graphs and API keys through Cacti's own functions, with the same effects as in the UI. Enable, disable, reindex or poll a device. See [Making changes](#making-changes).
* Update guards (`If-Match`, `etag`) stop you overwriting someone else's change.
* Retry keys (`Idempotency-Key`): repeating a request after a timeout never creates a duplicate.
* Slow work such as a reindex returns an operation you can poll or cancel; the Cacti poller finishes it.
* Nothing can be changed unless an administrator grants **REST API Edit**, on top of Cacti's own permission for the object, and one setting turns every change off.

### Secure by design

* API keys only, stored as a peppered HMAC-SHA256 hash. A key is shown once, with **Copy** and **Download**; renew it with a grace period or revoke it at once. See [API keys](#api-keys).
* A key can be limited to some resources (for example graphs only, or one plugin) and to some networks.
* Every request runs as a real Cacti user, with that user's realm, device, graph, template and tree permissions. An object the caller may not see answers `404`, so its existence is not revealed. See [Permissions](#permissions).
* Credentials such as SNMP communities and passwords are never returned, and a final scrubber removes anything that looks like a secret. See [Security model](#security-model).
* HTTPS is required by default, other web sites are refused by default ([CORS](#calling-from-web-pages-cors)), and each client address has a failed authentication budget.

### Protects your Cacti server

* Rate limits at two levels, per user and system wide, with the standard `RateLimit-*` and `Retry-After` headers. See [Rate limits](#rate-limits).
* Every request is capped at a maximum number of rows.
* Expensive calls, such as graph images and exports, cost more.

### Visibility for administrators

* Everything lives in its own **API** tab, see [The API tab](#the-api-tab):
  * a status dashboard showing whether the API is healthy;
  * who is calling, how often, how fast and with which errors, by user, endpoint and client address;
  * per user limits and blocking, and every key in one list.
* Graph the API's own traffic, response time and keys in Cacti. See [Graphing the API in Cacti](#graphing-the-api-in-cacti).
* Expiry reminders by email, and hourly housekeeping.

### Works with your plugins

* Read access to 27 Cacti plugins out of the box, including Thold, Syslog, Monitor, MacTrack, HMIB and Weathermap. It adapts to the installed version of each plugin and needs no change to the plugin. See [Built-in plugin support](#built-in-plugin-support).
* Any other plugin can publish its own data with one hook. restapi provides permissions, querying, documentation and rate limits, and an administrator approves each resource before it is served. See [Extending the API from other plugins](#extending-the-api-from-other-plugins).

### Easy to run

* No extra services: it runs inside Cacti, on its PHP and database.
* Short URLs (`/cacti/api/v1/...`), key management from the command line, a validator for plugin resources, and a health endpoint. See [Command line](#command-line).
* Translated into every language Cacti supports.

## Contents

* [Features](#features)
* [Requirements](#requirements)
* [Installation](#installation)
* [The pepper file: config.php](#the-pepper-file-configphp)
* [Web server notes](#web-server-notes)
  * [Short URLs: Apache and nginx rewrite rules](#short-urls-cactiapiv1)
* [Permissions](#permissions)
* [API keys](#api-keys)
* [Querying](#querying)
  * [Paging and row limits](#paging-and-row-limits)
  * [Graph data export](#graph-data-export)
* [Making changes](#making-changes)
* [Resources and columns](#resources-and-columns)
* [Built-in plugin support](#built-in-plugin-support)
* [Rate limits](#rate-limits)
* [Calling from web pages (CORS)](#calling-from-web-pages-cors)
* [Graphing the API in Cacti](#graphing-the-api-in-cacti)
* [The API tab](#the-api-tab)
  * [A tour of the API tab](#a-tour-of-the-api-tab)
* [Intropage integration](#intropage-integration)
* [Documentation pages](#documentation-pages)
* [Command line](#command-line)
* [Security model](#security-model)
* [Extending the API from other plugins](#extending-the-api-from-other-plugins)
* [Translations](#translations)
* [Roadmap](#roadmap)
* [Development](#development)

## Requirements

* Cacti 1.2.32 or later (the `compat` floor in `INFO`)
* PHP 8.1 or later (the test suite needs PHP 8.2 or later)
* MySQL or MariaDB with InnoDB

## Installation

1. Copy or clone the plugin to `<cacti>/plugins/restapi` (the directory must be named `restapi`).
2. Open **Console > Configuration > Plugins**, then **Install** and **Enable** *REST API*.
   Or from the shell: `php cli/plugin_manage.php --plugin=restapi --install --enable`
3. Installation creates `plugins/restapi/config.php` from `config.php.dist` with a random pepper. If the web server cannot write it, see [the next section](#the-pepper-file-configphp).
4. Grant the **REST API User** realm (under *Normal User* in the user's permissions) to every user or group that should use the API. Grant **REST API Admin** (under *System Administration*) to administrators. The admin account receives both on install.
5. Review **Console > Configuration > Settings > REST API**. HTTPS is required by default.

Upgrades: replace the plugin files and **keep `config.php`**. It is not part of the release and losing it invalidates every key. Schema changes are applied automatically when someone next opens the Console, Plugins or a REST API page. Until then keys can be used, revoked, renewed and created on the web pages, but not created through the API (`UPGRADE_PENDING`). The database user of Cacti needs the `ALTER` and `INDEX` privileges.

## The pepper file: config.php

API keys are never stored. Only an HMAC-SHA256 of each key's secret is stored, keyed with a *pepper* that lives in `plugins/restapi/config.php` rather than in the database. A database dump or backup on its own therefore cannot be used to check guessed keys.

```php
<?php
return [
	'current' => 1,
	'peppers' => [
		1 => 'base64 of 32 random bytes',
	],
];
```

* The file returns an array and prints nothing, and `.htaccess` also denies it.
* Create it by hand when the web server cannot write the plugin directory:
  ```sh
  cp config.php.dist config.php
  sed -i "s|__RESTAPI_PEPPER__|$(openssl rand -base64 32)|" config.php
  chown root:apache config.php && chmod 0640 config.php
  ```
  **API > Status** also shows ready-made content to paste.
* Back it up separately from the database. Every web server in a multi-server setup needs the same file.
* **Rotation:** add a new numbered pepper and point `current` at it. New and renewed keys use the new pepper. Existing keys keep verifying with the pepper they were created with, so do not remove an entry while keys created with it may still be in use.

Why not Cacti's `cacti_encrypt_secret()`? Keys only ever need to be *verified*, not decrypted. That helper's AES key lives in the same database as the data. It also uses a random IV, which makes stored values impossible to look up by index. A peppered HMAC avoids all three problems.

## Web server notes

* The API endpoint is `/<cacti>/plugins/restapi/api.php/v1/...` and relies on `PATH_INFO`. Without `PATH_INFO`, use `api.php?route=/v1/...`.
* **Apache with PHP-FPM** does not pass the `Authorization` header by default. Add one of:
  ```apache
  CGIPassAuth On
  # or
  SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1
  ```
* **nginx**:
  ```nginx
  location ~ ^(?<script>.+\.php)(?<pathinfo>/.*)?$ {
      fastcgi_split_path_info ^(.+\.php)(/.*)$;
      fastcgi_param PATH_INFO $fastcgi_path_info;
      fastcgi_param HTTP_AUTHORIZATION $http_authorization;
      include fastcgi_params;
      fastcgi_pass php-fpm;
  }
  location ~ ^/cacti/plugins/restapi/(config\.php|includes/|cli/|docs/|scripts/|examples/|contrib/) { deny all; }
  ```
* Behind a TLS-terminating proxy, enable `$proxy_headers` in Cacti's `include/config.php` so the *Require HTTPS* check trusts `X-Forwarded-Proto`.

### Short URLs (`/cacti/api/v1/...`)

The plugin's real path is long: `/cacti/plugins/restapi/api.php/v1/devices`. Map a short public path to it with a **web server rewrite**:

```text
https://cacti.example.com/cacti/api/v1/devices        (rewrite inside the Cacti host)
https://api.cacti.example.com/v1/devices              (dedicated host name)
```

The complete, commented files are [contrib/apache-restapi.conf](contrib/apache-restapi.conf) and [contrib/nginx-restapi.conf](contrib/nginx-restapi.conf). If Cacti is not installed at `/cacti`, change that prefix; for nginx also adjust the Cacti directory and the PHP-FPM socket.

**Apache httpd 2.4** (needs `mod_rewrite`), in the `<VirtualHost>` that serves Cacti, not in `.htaccess`:

```apache
RewriteEngine On
RewriteRule ^/cacti/api(/.*)?$ /cacti/plugins/restapi/api.php$1 [PT,L]

# PHP-FPM only: pass the Authorization header to PHP.
<Location "/cacti/plugins/restapi/api.php">
    CGIPassAuth On
</Location>
```

Dedicated host name with Apache:

```apache
<VirtualHost *:443>
    ServerName api.cacti.example.com
    DocumentRoot /var/www/html
    # SSL directives ...
    RewriteEngine On
    RewriteRule ^/(v1/.*)$ /cacti/plugins/restapi/api.php/$1 [PT,L]
    RewriteRule ^ - [F]
    <Location "/cacti/plugins/restapi/api.php">
        CGIPassAuth On
    </Location>
</VirtualHost>
```

**nginx with PHP-FPM**, in the `server {}` block that serves Cacti, before the generic `location ~ \.php$` block:

```nginx
location ~ ^/cacti/api(?<restapi_path>/.*)?$ {
    include       fastcgi_params;
    fastcgi_param SCRIPT_FILENAME    /var/www/html/cacti/plugins/restapi/api.php;
    fastcgi_param SCRIPT_NAME        /cacti/plugins/restapi/api.php;
    fastcgi_param PATH_INFO          $restapi_path;
    fastcgi_param HTTP_AUTHORIZATION $http_authorization;
    fastcgi_pass  unix:/run/php-fpm/www.sock;
}

# The long path keeps working; it needs PATH_INFO as well.
location ~ ^/cacti/plugins/restapi/api\.php(?<restapi_long>/.*)?$ {
    include       fastcgi_params;
    fastcgi_param SCRIPT_FILENAME    /var/www/html/cacti/plugins/restapi/api.php;
    fastcgi_param SCRIPT_NAME        /cacti/plugins/restapi/api.php;
    fastcgi_param PATH_INFO          $restapi_long;
    fastcgi_param HTTP_AUTHORIZATION $http_authorization;
    fastcgi_pass  unix:/run/php-fpm/www.sock;
}

location ~ ^/cacti/plugins/restapi/(config\.php|config\.php\.dist|includes/|cli/|docs/|scripts/|examples/|contrib/|tests/) {
    deny all;
}
```

Dedicated host name with nginx:

```nginx
server {
    listen 443 ssl;
    server_name api.cacti.example.com;
    # ssl_certificate ...
    location ~ ^(?<restapi_path>/v1/.*)$ {
        include       fastcgi_params;
        fastcgi_param SCRIPT_FILENAME    /var/www/html/cacti/plugins/restapi/api.php;
        fastcgi_param SCRIPT_NAME        /cacti/plugins/restapi/api.php;
        fastcgi_param PATH_INFO          $restapi_path;
        fastcgi_param HTTP_AUTHORIZATION $http_authorization;
        fastcgi_pass  unix:/run/php-fpm/www.sock;
    }
    location / { return 404; }
}
```

Check it with `curl -H "Authorization: Bearer $KEY" https://cacti.example.com/cacti/api/v1/version`.

Links in API responses (the index, the OpenAPI `servers` entry) automatically use whichever path the client called, so nothing else needs to change for the API itself. Set **Settings > REST API > Short API Path** (`/cacti/api`, or `/` for a dedicated host name) so key examples and the documentation pages show the short URL as well. Both paths keep working.

**Why a rewrite and not a symlink?** A symlink such as `<cacti>/api -> plugins/restapi` was considered and rejected:

* It lives inside Cacti's own directory, so a Cacti upgrade or package update can remove it, and it is invisible to anyone reading the web server config.
* It cannot drop the `api.php` from the URL; at best you get `/cacti/api/api.php/v1/...`.
* It publishes the whole plugin directory a second time under a new path, so every protection written for `plugins/restapi/` (the nginx `deny` list above, path based WAF rules) has to be repeated.
* It needs `FollowSymLinks`, which many hardened setups disable.

A rewrite changes nothing on disk, survives upgrades, works the same for Apache and nginx, can drop `api.php` entirely, and can put the API on its own host name (handy for separate TLS certificates, firewalling or rate limiting at a proxy).

## Permissions

The API never grants more than the Cacti UI does:

| Check | Source | Result when it fails |
|---|---|---|
| Key valid, not expired, not revoked, allowed from this address | `plugin_restapi_keys` | `401` |
| Owner enabled, not locked, not blocked, holds *REST API User* | `user_auth`, realms, Limits tab | `401` |
| Resource realm (any of the listed realms) | `user_auth_realm`, group realms | `404` (the resource is hidden) |
| Key scope covers the resource | key scopes | `404` |
| Row permissions (devices, graphs, trees, sites) | `get_policies()`, `get_policy_where()`, `get_allowed_trees()`, the user's *hide disabled* setting | the row is not returned and not counted |
| Field realm (for example device `notes` needs the Devices realm) | resource definition | `400 Unknown field` |
| Changes only: *Allow Changes Through the API* is on | Settings > REST API | `403` (`API_WRITES_DISABLED`) |
| Changes only: holds *REST API Edit* (General Administration) | realms | `403` (`API_EDIT_REALM_MISSING`) |
| Changes only: holds Cacti's edit permission for the object (Devices, Sites, Trees, Graphs) and, for trees, Cacti's per-tree authorization | realms, `cacti_authorize_resource()` | `403` (`EDIT_PERMISSION_MISSING`) |

Keys of a locked account are refused like those of a disabled one, including an account Cacti locked after failed sign-ins. Once the *Auto Unlock* time of such a lock has passed, the keys work again without a sign-in; the account itself still shows as locked until the next sign-in attempt or until an administrator unlocks it. The keys stay refused when the account's failed sign-ins do not equal the current *Lock Accounts* setting, for example because the setting was changed after the lock. Cacti does not record who set a lock, so do not rely on one to stop API access while *Auto Unlock* is on: revoke the key or disable the account.

The interactive documentation and `/v1/openapi.json` use the same checks, so each user's documentation lists only what that user can call.

## API keys

Keys look like `cacti_<8 hex prefix>_<43 character secret>` and are sent as a bearer token:

```sh
curl -H "Authorization: Bearer cacti_1a2b3c4d_..." https://cacti.example.com/cacti/plugins/restapi/api.php/v1/me
```

Under **Profile > API Keys** (or **API > My API Keys**) a user can:

* **Create** a key with a name, a lifetime (up to the configured maximum), optional **scopes** (all resources, or a subset such as `graphs,trees` or `plugin:apcupsd`; the `trees` scope also covers tree items and `dataSources` covers data source items) and an optional **network allowlist** (IP addresses or CIDR ranges, up to 1023 characters with a prefix length on every address). The key is shown **once**, with **Copy** and **Download** buttons. *Download* saves a `cacti-api-key-<name>.env` file holding `CACTI_API_URL` and `CACTI_API_KEY`. The browser builds the file, so the key is not sent to the server again. Cacti stores only a hash of the key and cannot show it again. Keep it in a password manager or a secrets store. If it is lost, renew the key.
* **Renew** a key. This issues a replacement with the same name, scopes and networks, shown once in the same way. The old key keeps working for the *Renewal Grace Period* (default 7 days) so clients can switch over, then it is revoked automatically.
* **Revoke** a key immediately. The keys created with it through the API, and those created with them, are revoked with it. Its replacement, if it was renewed, is not. When a renewed key's grace period ends, the replacement takes over the keys it created, so revoke a key, rather than renew it, to stop those too.

Renew, Revoke and other changes made from the API tab ask for confirmation in a dialog first.

Owners get an email reminder before a key expires (*Expiry Reminder*, default 14 days) if their account has an email address. Administrators can revoke any key, and can create keys from the command line (useful for service accounts).

## Querying

All paths are below `.../plugins/restapi/api.php/v1`. The API follows Google's [API Improvement Proposals](https://google.aip.dev/) (AIP) for resource-oriented APIs, in the same HTTP/JSON form a gRPC service has behind gRPC transcoding. JSON members use lowerCamelCase JSON names, as the proto3 JSON mapping and Google's own APIs do (`hostTemplateId`, `nextPageToken`); collection ids are lowerCamelCase too (`dataSources`, `graphTemplates`, [AIP-122](https://google.aip.dev/122)). As with gRPC transcoding, requests may also use the protobuf (snake_case) names: `page_size` works like `pageSize`, and `host_template_id` like `hostTemplateId` in `filter`, `orderBy` and `readMask`; sending both spellings of one parameter is refused with `DUPLICATE_PARAMETER`. A protobuf description of everything the caller may see is at `/restapi.proto`.

| Method | Path | AIP |
|---|---|---|
| List | `GET /devices`, `GET /plugins/thold/thresholds` | [AIP-132](https://google.aip.dev/132) |
| Get | `GET /devices/12` | [AIP-131](https://google.aip.dev/131) |
| Nested List | `GET /devices/12/graphs` | [AIP-132](https://google.aip.dev/132) (parent) |
| Nested Get | `GET /devices/12/graphs/40`, `GET /devices/12/graphs/40:render` | [AIP-122](https://google.aip.dev/122) (the resource through its parent) |
| Custom methods | `GET /graphs/6:render`, `GET /graphs/6:export`, `GET /graphs/6:listColumns`, `GET /graphTemplates/7:listColumns` | [AIP-136](https://google.aip.dev/136) |

List parameters:

| Parameter | Example | Meaning |
|---|---|---|
| `filter` | `filter=status = 3 AND description:core` | [AIP-160](https://google.aip.dev/160) filter expression. See below. |
| `orderBy` | `orderBy=availability desc, description` | Comma list of fields, each optionally followed by `desc`. The id is always the final tie-breaker. |
| `pageSize` | `pageSize=100` | Rows per page (default 50, maximum 500; both configurable). `0` means the default; a larger value is reduced to the maximum. |
| `pageToken` | `pageToken=eyJvIjo1MCwi...` | The `nextPageToken` of the previous response. Send the same `filter`, `orderBy` and `readMask` with it. |
| `skip` | `skip=200` | Rows to skip from the `pageToken` position (or the start) ([AIP-158](https://google.aip.dev/158)). |
| `readMask` | `readMask=id,description,status` | Fields to return ([AIP-157](https://google.aip.dev/157)); `readMask=*` returns every field you may see. `name` and `id` are always included. Get accepts `readMask` too and returns every field by default. |
| `pretty` | `pretty=1` | Indented JSON. |

**Filters** follow AIP-160:

* Comparators: `=`, `!=`, `<`, `<=`, `>`, `>=`, `:` (case-insensitive substring of a string field, or equality on other types), `field:*` (has a non-empty value), and `field = null` / `field != null` (the value is or is not missing; `"null"` in quotes is the text). `=` on a string field accepts `*` as a wildcard: `description = "core-*"`.
* Combine restrictions with `AND`, `OR`, `NOT` (or a leading `-`) and parentheses. A space between restrictions means `AND`. As in AIP-160, `OR` binds tighter than `AND`: `a = 1 OR a = 2 b = 3` is `(a = 1 OR a = 2) AND b = 3`.
* A bare word or quoted string without a field, such as `filter=core` or `filter="core router"`, matches any of the resource's searchable fields.
* Quote values that contain spaces, parentheses or colons, such as dates: `lastUpdated >= "2026-12-01T08:00:00Z"`. Booleans are `true` and `false`; dates also accept unix time.
* The comparators each field accepts are listed in the column reference. A filter may be up to 2048 characters with 50 restrictions nested 8 levels deep.

```sh
curl -G -H "Authorization: Bearer $KEY" \
  "https://cacti.example.com/cacti/plugins/restapi/api.php/v1/devices" \
  --data-urlencode 'readMask=id,description,site,location,statusText' \
  --data-urlencode 'filter=siteId = 3 AND location = "NYC*" AND (status = 1 OR status = 2)' \
  --data-urlencode 'orderBy=description'
```

A List returns the rows under the collection name (`devices`, `graphTemplates`, `thresholds`), the token of the next page and the number of matching rows. Every row carries its resource name:

```json
{
  "devices": [ { "name": "devices/12", "id": 12, "description": "core-sw1", "statusText": "up" } ],
  "nextPageToken": "",
  "totalSize": 1
}
```

A Get returns the resource itself: `{ "name": "devices/12", "id": 12, "description": "core-sw1", ... }`.

Because AIP-122 reserves `name` for the resource name, a column called `name` (site, template, tree and plugin names) is published as `displayName` ([AIP-148](https://google.aip.dev/148)).

**Errors** are a `google.rpc.Status` ([AIP-193](https://google.aip.dev/193)) with the canonical code that matches the HTTP status, and always an `ErrorInfo` detail whose `reason` is stable and meant for programs. `BadRequest` names the request field at fault, `ResourceInfo` names a resource that was not found (its `resourceType` matches the `google.api.resource` type in `/restapi.proto`, such as `restapi.cacti.net/Device`), and `RetryInfo` says when to try again after a `429`:

```json
{
  "error": {
    "code": 400,
    "message": "filter: cannot filter on \"snmp_community\"",
    "status": "INVALID_ARGUMENT",
    "details": [
      { "@type": "type.googleapis.com/google.rpc.ErrorInfo", "reason": "UNKNOWN_FIELD", "domain": "restapi.cacti.net",
        "metadata": { "field": "snmp_community", "valid_fields": "id,description,hostname,hostTemplateId,..." } },
      { "@type": "type.googleapis.com/google.rpc.BadRequest",
        "fieldViolations": [ { "field": "filter", "description": "filter: cannot filter on \"snmp_community\"", "reason": "UNKNOWN_FIELD" } ] }
    ]
  }
}
```

| HTTP | `status` | Typical `reason` |
|---|---|---|
| 400 | `INVALID_ARGUMENT` | `INVALID_FILTER`, `UNKNOWN_FIELD`, `UNSUPPORTED_OPERATOR`, `INVALID_VALUE`, `FILTER_TOO_COMPLEX`, `INVALID_ORDER_BY`, `INVALID_PAGE_SIZE`, `INVALID_PAGE_TOKEN`, `PAGE_TOKEN_MISMATCH`, `INVALID_SKIP`, `INVALID_READ_MASK`, `UNKNOWN_PARAMETER`, `DUPLICATE_PARAMETER`, `INVALID_RESOURCE_ID`, `INVALID_REQUEST_ID`, `REQUEST_ID_MISMATCH`, `INVALID_TIME`, `UNKNOWN_TIMESPAN`, `UNKNOWN_COLUMN` |
| 401 | `UNAUTHENTICATED` | `API_KEY_MISSING`, `API_KEY_INVALID`, `API_KEY_EXPIRED`, `API_KEY_REVOKED`, `API_KEY_ADDRESS_DENIED`, `ACCOUNT_DISABLED`, `ACCOUNT_BLOCKED`, `API_REALM_MISSING` |
| 403 | `PERMISSION_DENIED` | `HTTPS_REQUIRED` |
| 404 | `NOT_FOUND` | `UNKNOWN_COLLECTION`, `RESOURCE_NOT_FOUND`, `UNKNOWN_METHOD`, `UNKNOWN_PATH`, `NO_ITEM_ENDPOINT` |
| 403 | `PERMISSION_DENIED` | `API_WRITES_DISABLED`, `API_EDIT_REALM_MISSING`, `EDIT_PERMISSION_MISSING`, `SCOPE_ESCALATION` |
| 405 | `UNIMPLEMENTED` | `METHOD_NOT_ALLOWED` (the path does not support the method; the `Allow` header lists those it does) |
| 409 | `ABORTED` / `ALREADY_EXISTS` | `ETAG_MISMATCH` (body etag), `REQUEST_ID_REUSED`, `REQUEST_IN_PROGRESS`, `CONCURRENT_UPDATE` / `ALREADY_EXISTS` |
| 412 | `FAILED_PRECONDITION` | `ETAG_MISMATCH` (If-Match) |
| 429 | `RESOURCE_EXHAUSTED` | `RATE_LIMIT_EXCEEDED` (metadata `limit`: `user` or `system`), `AUTH_FAILURES_EXCEEDED` |
| 500 | `INTERNAL` | `INTERNAL_ERROR`, `QUERY_FAILED`, `RENDER_FAILED`, `EXPORT_FAILED` |
| 501 / 503 | `UNIMPLEMENTED` / `UNAVAILABLE` | `RENDERING_UNAVAILABLE` / `API_DISABLED`, `API_NOT_CONFIGURED` |

As elsewhere in the API, a resource the caller may not see answers `404`, not `403`, so its existence is not revealed.

* Every `200` carries an `ETag`. Send `If-None-Match` to get a cheap `304`.
* `HEAD` returns the headers only.

Special endpoints:

| Path | Purpose |
|---|---|
| `/` | Collections available to the caller |
| `/me` | Caller, key, scopes and rate limits |
| `/keys`, `/keys/{id}` | The caller's own API keys: prefix, status (`active`, `expiring`, `grace`, `expired`, `revoked`), expiry and last use. Never the secret. |
| `/plugins`, `/plugins/{plugin}` | Plugins known to Cacti (`plugins/thold`): status, version, author. Needs the Plugin Management permission. The collections a plugin publishes stay at `/plugins/{plugin}/{collection}`. |
| `/version` | API, plugin and Cacti versions |
| `/health` | API and database health, plus poller status for users with the Data Collectors realm |
| `/resources`, `/resources/{name}` | Machine-readable column reference |
| `/openapi.json` | OpenAPI 3.1 document for the caller |
| `/restapi.proto` | proto3 description of the same API for the caller, with `google.api.http` bindings, for gRPC gateways and generated clients |
| `/timespans` | Cacti's predefined time spans (the graph page time selector) with their current start and end |
| `/graphs/{id}:render` | Rendered graph. `format=png\|svg`, the time parameters below, `width`, `height`, `legend=false`, `rraId`. Costs 10 tokens. |
| `/graphs/{id}:export` | Graph data export, the same content as Cacti's *Export Graph CSV*. See [Graph data export](#graph-data-export). Costs 5 tokens. |
| `/graphs/{id}:listColumns` | The export columns of one graph, with legends filled in |
| `/graphTemplates/{id}:listColumns` | The export columns every graph of a template returns |

Nested collections follow the pattern `/{collection}/{id}/{child}`, for example `/devices/12/graphs`, `/sites/3/devices`, `/trees/1/items` and `/dataSources/40/items`. The parent must be visible to the caller first. An item of a nested collection can also be read through its parent, `/devices/12/graphs/40`, and custom methods work there too (`/devices/12/graphs/40:render`); it is found only when it belongs to that parent, and its `name` stays the canonical `graphs/40`.

### Paging and row limits

Every List response is capped. A request that sets no `pageSize` (or `0`) gets the **Default Page Size** (50 rows), and a larger request than the **Maximum Page Size** (500 rows) is reduced to it, as AIP-158 requires. `totalSize` is the number of rows that match, so a client can tell how many requests it needs.

Page through a result by sending each response's `nextPageToken` back as `pageToken`, with the same `filter` and `orderBy`; the last page has an empty `nextPageToken`. The token is opaque and signed with HMAC-SHA256 using a key derived from the pepper in `config.php`, so an altered or forged token fails with `INVALID_PAGE_TOKEN`. It is bound to the collection, filter, order and read mask, so replaying it against a different query fails with `PAGE_TOKEN_MISMATCH`.

To reach any row range directly, use `skip`: `skip=200&pageSize=200` returns rows 201 to 400, and `skip=150&pageSize=75` rows 151 to 225. With a `pageToken`, `skip` counts from the token's position.

```sh
curl -G -H "Authorization: Bearer $KEY" \
  "https://cacti.example.com/cacti/plugins/restapi/api.php/v1/devices" \
  --data-urlencode 'orderBy=id' --data-urlencode 'pageSize=200' --data-urlencode 'skip=200'
```

```json
{
  "devices": [ ... ],
  "nextPageToken": "eyJvIjo0MDAsImIiOiI5ZmU2MzAwN2UzZDZkM2U3In0",
  "totalSize": 1260
}
```

Rows are always ordered with the resource id as the final tie-breaker, so consecutive pages neither overlap nor skip rows unless the data changes between requests.

Administrators set both limits on **API > Limits** under **Rows per Request** (the same values as **Settings > REST API > Default Page Size** and **Maximum Page Size**). Each may be 1 to 10,000, and the default may not exceed the maximum. The OpenAPI document and the **Endpoints** page show the current values.
![API > Limits: the Rows per Request form with Default Page Size 50 and Maximum Page Size 500, and the Paging and Row Limits help](docs/images/api-limits.png)

A save that breaks these rules is refused with an error and nothing changes. A valid save applies to the next request without a restart, and is written to the Cacti log (`RESTAPI event=page_size.save ... default=50 max=500`).

### Graph data export

`GET /graphs/{id}:export` runs the same RRDtool export as Cacti's *Export Graph CSV* (`graph_xport.php`) and returns its content as JSON, or as the identical CSV with `format=csv`.

**Time range**, one of:

| Parameters | Meaning |
|---|---|
| `timespan=last_day` (or `timespan=7`) | A Cacti time span, exactly as on the graph page time selector: `last_half_hour`, `last_hour`, `last_2_hours` ... `last_2_years`, `day_shift`, `this_day`, `this_week`, `this_month`, `this_year`, `prev_day`, `prev_week`, `prev_month`, `prev_year`. `GET /timespans` lists ids, names and the current window. Like Cacti, the window ends at the last poller run; add `anchor=now` to end it now. |
| `start=...&end=...` | Unix time, relative (`-1d`, `-6h`, `-30m`, `-2w`), `now`, or an ISO 8601 date (`2026-12-01`, `2026-12-01T08:00:00Z`). `end` defaults to now. |
| neither | The user's Cacti default time span (*Graph Settings > Default Time Span*). |

**Columns:** each exported graph item (AREA, STACK and LINE items without a VDEF, in graph order) becomes a column named `col1`, `col2`, ... Ask for some of them with `columns=col1,col3`. To see which columns a graph returns, call `/graphs/{id}:listColumns`. To see which columns every graph of a **graph template** returns, call `/graphTemplates/{id}:listColumns` or open **API > Graph Export** and pick the template. Each column lists its legend (the CSV header), item type, RRD data source, consolidation function and CDEF.

```sh
curl -g -H "Authorization: Bearer $KEY" \
  "https://cacti.example.com/cacti/api/v1/graphs/6:export?timespan=last_day&columns=col1,col2"
```

```json
{
  "title": "core-sw1 - Traffic - Gi0/1",
  "verticalLabel": "bits per second",
  "startDate": "2026-12-05 22:46:00", "endDate": "2026-12-06 22:46:00",
  "start": 1796510760, "end": 1796597160, "step": 300,
  "totalRows": 289, "expectedRows": 289, "missingRows": 0,
  "graphId": 6, "hostId": 1, "timezone": "UTC",
  "timespan": { "id": 7, "slug": "last_day", "name": "Last Day", "anchor": "poller", "anchorTime": 1796597105 },
  "nthPercentile": [ { "value": "95th Percentile 1.52 M", "format": "|95:bits:0:max:2|" } ],
  "summation": [],
  "columns": [
    { "name": "col1", "legend": "Inbound", "itemType": "AREA", "stacked": false, "dataSource": "traffic_in", "consolidationFunction": "AVERAGE", "cdef": "Turn Bytes into Bits", "graphItemId": 1741 },
    { "name": "col2", "legend": "Outbound", "itemType": "LINE1", "stacked": false, "dataSource": "traffic_out", "consolidationFunction": "AVERAGE", "cdef": "Turn Bytes into Bits", "graphItemId": 1745 }
  ],
  "rows": [
    { "date": "2026-12-05 22:46:00", "timestamp": 1796510760, "col1": 1533022.5, "col2": 820114.0 }
  ]
}
```

The summary members correspond one to one to the CSV header lines (Title, Vertical Label, Start Date, End Date, Step, Total Rows, Expected Rows, Missing Rows, Graph ID, Host ID, Nth Percentile, Summation). `date` uses the CSV's `Y-m-d H:i:s` format in the server time zone (`timezone`); `timestamp` is unix time. Unknown values (`NaN` in the CSV) are `null`. Legends are trimmed of RRDtool's alignment padding.

## Making changes

Accounts that hold **REST API Edit** (under General Administration in User Management; the admin account has it after installation) can change Cacti through the API, within Cacti's own edit permission for each kind of object:

| Collection | Create (`POST`) | Update (`PATCH`) | Delete | Actions (`POST`) | Cacti permission |
|---|---|---|---|---|---|
| `devices` | yes, also `/sites/{id}/devices` | yes | yes; with graphs only with `force=true` | `:enable`, `:disable`, `:reindex`, `:poll` | Devices |
| `sites` | yes | yes | yes (its devices are left without a site) | | Sites |
| `trees` | yes | yes | yes, with its items | | Trees, and Cacti's per-tree authorization |
| `treeItems` | yes, usually as `/trees/{id}/items` | title, sorting, grouping | yes (a branch with its contents) | | Trees |
| `graphs` | yes, also `/devices/{id}/graphs` | | yes; `keepDataSources=true` keeps its data sources | | Graphs |
| `keys` | yes, for yourself, never with more scopes or networks than the calling key, nor with a later expiry; the secret is returned once | name | revokes, with the keys created with it | `:revoke` | REST API User |
| `operations` | | | yes, once done | `:cancel` | REST API User |

```sh
# Create a device; the body takes JSON or snake_case names
curl -X POST -H "Authorization: Bearer $KEY" -H 'Content-Type: application/json' \
  -H 'Idempotency-Key: 6f1c2b0e-7c55-4a3e-9d2a-1e8f0b6c9a10' \
  -d '{"description": "core-sw2", "hostname": "10.0.0.2", "hostTemplateId": 3, "snmpVersion": 2, "snmpCommunity": "s3cret"}' \
  https://cacti.example.com/cacti/plugins/restapi/api.php/v1/devices

# Change it only if nobody else changed it since it was read
curl -X PATCH -H "Authorization: Bearer $KEY" -H 'Content-Type: application/json' -H 'If-Match: "<etag>"' \
  -d '{"location": "Rack 4"}' https://cacti.example.com/cacti/plugins/restapi/api.php/v1/devices/31
```

* **Create** ([AIP-133](https://google.aip.dev/133)) returns the new object. Required fields, types and limits are in the OpenAPI document; values Cacti itself refuses come back as `INVALID_VALUE` naming the field.
* **Update** ([AIP-134](https://google.aip.dev/134)) changes the fields in the body. With `updateMask=location,notes` it changes exactly those fields, resetting a masked field that the body leaves out (or sends as `null`) to its default, as listed in the OpenAPI document. A field without a default, such as `snmpVersion` or `snmpTimeout`, is never reset to an empty value: it is refused with `INVALID_VALUE` and must be sent with a value, and a branch's `title` cannot be blanked; `updateMask=*` leaves write-only fields (SNMP credentials) alone unless the body sends them. Members that cannot be changed, such as `name`, `id` and `etag`, are ignored, so a client can send back what it read ([AIP-203](https://google.aip.dev/203)); a field fixed at creation (`treeItems` `parentId`) refuses a different value with `IMMUTABLE_FIELD`.
* **Delete** ([AIP-135](https://google.aip.dev/135)) returns `{}`.
* **Update guards** ([AIP-154](https://google.aip.dev/154)): every object that can be changed has an `etag`, also sent as the `ETag` header of a Get. Send it back as `If-Match` (a mismatch is `412 FAILED_PRECONDITION`) or as the `etag` member of the body (a mismatch is `409 ABORTED`) and the change only happens if the object is unchanged. Changes to one object are made one at a time: reading it, checking the guard and changing it happen under a write lock, so of two changes sent from the same etag only the first succeeds and the second sees what the first wrote. A change that waits more than 5 seconds for another one gets `409 CONCURRENT_UPDATE` with `Retry-After`. The lock covers changes made through the API, not edits made in the Cacti UI at the same moment.
* **Retry keys** ([AIP-155](https://google.aip.dev/155)): send `Idempotency-Key` (or `requestId=`) with any change. A retry with the same key and request returns the first answer, marked `Idempotent-Replayed: true`, instead of changing anything again; the same key with a different request, including the same body sent to another object or under another parent (`/trees/3/items` and `/trees/4/items`), is `REQUEST_ID_REUSED`. A custom method also takes `requestId` from its body; a request that sends the key in more than one place with different values is refused with `400 REQUEST_ID_MISMATCH`. A Create keeps its answer, an error included, from the moment it starts writing, so a retry never creates a second object; one that fails needs a new key to try again. Keys are kept for a day. The secret of a key created with `POST /v1/keys` is in the first answer only: a retry returns the key without its `key` member, and the secret is never stored with the retry key.
* **Long-running operations** ([AIP-151](https://google.aip.dev/151)): `:reindex` and `:poll` answer at once with an `Operation` (`operations/7`). Poll `GET /v1/operations/7` until `done` is true; it then holds the device in `response`, or an `error`. A reindex starts straight away in a background worker. A poll completes once a cycle of the device's own data collector that started after the request has polled the device: a cycle already running when the request arrived does not count, as it may have passed the device already. It fails if the device is disabled (`400 FAILED_PRECONDITION`, `DEVICE_DISABLED`) or deleted first, or if no cycle collects it within an hour. `POST /v1/operations/7:cancel` stops one; `GET /v1/operations` lists yours (administrators see all). The Cacti poller also runs anything queued, and finished operations are kept for a week.

Administrators can switch every change off under **Settings > REST API > Allow Changes Through the API**; reads keep working.

## Resources and columns

Core resources: devices, sites, device templates, graphs, graph templates, data sources, data source items, data templates, data source profiles, data queries, trees, tree items, data collectors (pollers), aggregate graphs, plugins, and the caller's own API keys.

The columns available in each view are documented in three places, all generated from the same registry the API uses:

* **[docs/RESOURCES.md](docs/RESOURCES.md)** lists every core resource and every built-in plugin resource, with each column's type, default, filter comparators, sorting, search and required realm. Regenerate it with `php plugins/restapi/cli/restapi.php --docs > plugins/restapi/docs/RESOURCES.md`.
* **API > Column Reference** shows the same reference for the signed-in user, limited to what that user may see, including plugin resources.
* **API > Graph Export** shows, for a chosen graph template, the columns every graph of that template returns from `/graphs/{id}:export`, with example requests and the available time spans.
* **`GET /v1/resources`** returns the same information as JSON for scripts; `GET /v1/graphTemplates/{id}:listColumns` does the same for graph export columns.

## Built-in plugin support

The REST API ships definitions for the data of many Cacti plugins in [includes/plugins/](includes/plugins/). When one of these plugins is installed and enabled, its data appears under `/v1/plugins/<plugin>/...`, in the OpenAPI document and in the Column Reference. The plugin itself does not need to change.

* **Follows the installed version.** Each request checks the definitions against the live schema: a resource whose tables are missing is skipped, and columns the installed plugin version does not have are left out. `php plugins/restapi/cli/restapi.php --validate` and **API > Plugin Resources** show what is served, hidden or unavailable and why.
* **Same permissions as the plugin's own pages.** Each resource requires the plugin's realm. Rows follow Cacti device or graph permissions where the data belongs to a device or graph. Weathermap honours its map permissions, ReportIt shows public reports and the caller's own, and Intropage shows global trends and the caller's own.
* **No secrets.** Credentials, SNMP and NUT secrets, login accounts, notification commands and e-mail addresses, trigger commands, raw payloads, configuration contents and anything matching the sensitive-name pattern are never published. Webseer URLs have any `user:password@` removed. Every definition passes the same validator used for third-party plugin resources.
* **Separate databases.** Syslog and Flowview can keep their tables in their own database; their resources use that plugin's own connection.
* **Administrator control.** Turn the whole feature off with **Settings > REST API > Built-in Plugin Support**, or hide single resources under **API > Plugin Resources**. If a plugin publishes the same resource itself through the `restapi_resources` hook, its own definition takes precedence once approved.

| Plugin | Resources (`/v1/plugins/<plugin>/...`) |
|---|---|
| alarmmanager | `events`, `states`, `episodes` |
| apcupsd | `ups` (device, status and the latest readings) |
| audit | `events` (metadata only) |
| backup | `backups` |
| evidence | `snmpInfo`, `entities`, `macs`, `ips`, `vendorSpecific` |
| flowview | `listeners` (with `streams`), `queries`, `schedules` |
| gexport | `exports` |
| gpsmap | `devices` (coordinates and coverage) |
| hmib | `systems` with `processes`, `storage`, `hardware`, `software`, `processors` |
| intropage | `trends` |
| mactrack | `sites`, `devices`, `macs`, `ips` |
| maint | `schedules` with `members` |
| mikrotik | `systems` with `interfaces`, `queues`, `users`, `wirelessAps`, `wirelessRegistrations`, `dhcpLeases`, `healthSensors` |
| monitor | `devices` with `notifications`, `reboots` |
| npc | `hosts` with `services`, `stateHistory` |
| reportit | `reports`, `templates` |
| routerconfigs | `devices` with `backups` (metadata only) |
| servcheck | `tests` with `results` |
| slowlog | `logs` with `queries` |
| stream | `providers`, `receivers`, `hosts`, `metrics` (latest values), `collectorEvents` |
| syslog | `messages`, `hosts`, `alertLog`, `alertRules`, `removalRules` |
| tags | `events` |
| thold | `thresholds` with `log`, `templates`, `notificationLists` |
| topx | `sources`, `rankings` |
| weathermap | `maps` |
| webseer | `urls` with `log` |
| wmi | `queries` |

Resources such as `hmib/processes` or `mikrotik/interfaces` hold several rows per device and have no Get method: list them through the parent (`/plugins/hmib/systems/12/processes`) or filter the collection (`/plugins/hmib/processes?filter=host_id=12`).

The LSF RTM plugins (analytics, cjobs, exlist, pstat, lsflog) are not included: their data lives in the RTM grid tables, which are outside standard Cacti.

## Rate limits

Every request takes tokens from two buckets in turn:

1. **Per user** (*Per User Requests per Minute*, default 600, burst 120). Administrators can override it per user, or block a user's API access, under **API > Limits**.
2. **System wide** (*System Requests per Minute*, default 6000, burst 1000), shared by all users. It protects Cacti when many clients are busy at once.

A user who exhausts their own bucket does not drain the system bucket. Graph images cost 10 tokens, graph data 5, everything else 1 (plugins may set a higher cost). Buckets are stored in the database with single atomic updates, so several web servers share them.

Separately, each client address may make *Failed Authentications per IP* bad attempts (default 20) per 5 minutes. After that it gets `429` until the budget refills.

Every response carries `RateLimit-Policy`, `RateLimit-Limit`, `RateLimit-Remaining` and `RateLimit-Reset`. A `429` adds `Retry-After` and a matching `RetryInfo` detail, and its `ErrorInfo` metadata says which level was hit (`"limit": "user"` or `"system"`).

## Calling from web pages (CORS)

Browsers only let a page on another site (a Grafana panel, an internal dashboard) read API responses when the API allows that site. List those sites under **Settings > REST API > Allowed Web Origins (CORS)**, one origin per line, such as `https://grafana.example.com`, or `*` for any site. The list is empty by default, so no other site can read responses.

For a listed origin, every response, errors included, carries `Access-Control-Allow-Origin` and exposes `ETag`, `Retry-After` and the `RateLimit-*` headers. Preflight `OPTIONS` requests are answered with `204`, allowing `GET`, `HEAD` and `OPTIONS` and the `Authorization` and `If-None-Match` request headers. Credentials (cookies) are never allowed: pages must send an API key, which makes `*` safe to offer.

## Graphing the API in Cacti

Cacti can graph its own API. `scripts/ss_restapi_stats.php` is a script server function that reports, for the last full poller interval:
* requests, errors, throttled requests and kilobytes sent, per minute;
* the average response time;
* how many keys were used;
* how many keys are valid and how many are expiring soon.

To use it:

1. Import `templates/cacti_graph_template_rest_api_usage.xml` under **Console > Import/Export > Import Templates**, or run `php cli/import_template.php --filename=plugins/restapi/templates/cacti_graph_template_rest_api_usage.xml`. It adds the *Cacti REST API - Usage* data input method and data template, and four graph templates: *Requests*, *Response Time*, *Traffic* and *Keys*.
2. Add those graph templates to the device of the Cacti server (or any device; the figures are global) and create the graphs.

Run `php plugins/restapi/scripts/ss_restapi_stats.php` to see the current values.

## The API tab

Everything lives under the **API** top tab, shown to users with the *REST API User* realm:

| Sub-tab | Who | Shows |
|---|---|---|
| **Status** | administrators | A card dashboard: configuration (pepper, HTTPS requirement, base URL), keys by status, the last hour of traffic, rate limits, plugin resources, and maintenance with a Run Now button. |
| **Usage** | administrators | For a chosen window (5 minutes to 1 week): total, average and peak requests per minute, 429s, errors, active users and live token levels. **Who Is Querying** lists each user's requests, average and peak rate against their limit, throttling, errors, latency, data sent, addresses and last seen; click a user for their keys. Also shown per endpoint and per client address, including unauthenticated traffic. |
| **Limits** | administrators | Rows per request (default and maximum page size), per user overrides of requests per minute and burst, block or unblock API access, notes. See [Paging and row limits](#paging-and-row-limits). |
| **All Keys** | administrators | Every key with owner, scopes, allowed networks, last use (time, address, path) and status. Revoke any key. |
| **Plugin Resources** | administrators | One table of every plugin resource, filtered by plugin and publisher. The Publisher column shows *API* for built-in definitions (hide or show, see what is unavailable) and *Plugin* for resources a plugin publishes through the hook (approve, hide, or see why one was rejected). |
| **Endpoints** | everyone | The caller's OpenAPI document rendered with RapiDoc (see [Documentation pages](#documentation-pages)), plus the base URL and an OpenAPI JSON download. |
| **Graph Export** | everyone | Export columns per graph template, examples and time spans. |
| **My API Keys** | everyone | Create, renew and revoke your own keys. |
| **Column Reference** | everyone | Every resource and column the caller may query. |

The tabs are listed in display order. Administrators open on **Status**; every other API user opens on **Endpoints**.

Administrators are users with the *REST API Admin* realm. The old page addresses (`docs.php`, `restapi_keys.php`, `restapi_admin.php`) redirect to the matching sub-tab.

Settings live under **Configuration > Settings > REST API**.

Usage is aggregated per minute in `plugin_restapi_usage` and kept for *Usage History (Days)*. Maintenance runs hourly from the poller. It purges old usage, ends grace periods, deletes keys that were revoked or expired more than 90 days ago, and sends expiry reminders.

### A tour of the API tab

The screenshots below use the *deepness* theme. The API tab follows whichever Cacti theme the user has selected.

**Status** is where administrators land. It shows at a glance whether the API is usable: the API is enabled, HTTPS is required, the pepper file is in place, and the base URL clients should call. It also shows how many keys are active or about to expire, the last hour of traffic, the rate limits in force, how many plugin resources are served or waiting for approval, and when maintenance last ran. Each card can be refreshed, opened in a dialog, removed or dragged to a new position, and **Add Card** brings a removed card back.

![API > Status: configuration, API keys, last hour, rate limits, plugin resources and maintenance cards](docs/images/api-status.png)

**Usage** answers "who is calling the API, and how hard?" for the chosen window. The cards compare the peak and average request rates with the system limit and show the burst tokens left. The **Throttling and Errors** card turns red when requests fail. In this example a client kept sending a bad key: every one of those requests counts as an error and appears under *(unauthenticated)*, and once the address used up its failed authentication budget the rest were throttled, so a misconfigured client is easy to spot.

![API > Usage: system summary, peak and average rate against the limit, burst tokens left, throttling and errors, and requests per minute](docs/images/api-usage.png)

Below the cards, the same window is broken down three ways. **Who Is Querying** gives each user's requests, average and peak rate against their own limit, throttled requests, errors, latency, data sent and last request. **By Endpoint** shows which resources are busiest and slowest, and **By Client Address** shows where the traffic comes from, with unauthenticated requests highlighted. Click a user for their individual keys.

![API > Usage tables: who is querying, by endpoint and by client address](docs/images/api-usage-tables.png)

**Limits** sets how many rows a request may return (see [Paging and row limits](#paging-and-row-limits)) and the per user rate limit overrides. A screenshot is in that section.

**Plugin Resources** lists every resource published for another plugin, filtered by plugin and publisher. The **Fields** column lists exactly which columns are exposed, under the names clients use. Built-in definitions (*Publisher: API*) are served as soon as their plugin is enabled and read *N/A* under *Approved*. **Hide** removes a resource from the API without disabling the plugin.

![API > Plugin Resources: built-in resources for apcupsd, audit, backup, evidence, gexport, hmib and intropage with their fields and status](docs/images/api-plugin-resources.png)

**My API Keys** is where every API user manages their own keys. A key has a name, a lifetime up to the administrator's maximum, its scopes, and optionally the networks it may be used from. Leave *All resources I can see* checked for a key that follows the user's Cacti permissions. Otherwise choose individual core objects and plugins, so that, for example, a Grafana key can read only graphs and trees. The secret is shown once, when the key is created or renewed, with **Copy** and **Download** buttons and a ready-to-run example. Renew and Revoke ask for confirmation first.

![API > My API Keys: the key list and the Create an API Key form with lifetime, scopes and allowed networks](docs/images/api-my-api-keys.png)

![A new API key, shown once, with Copy and Download buttons and a curl example](docs/images/api-new-key.png)

**Column Reference** documents one object at a time, limited to what the caller may see: its URL, related collections, default sort, scope and request cost. Each column is listed with its type, whether it is returned by default, the AIP-160 comparators it accepts, and whether it can be sorted and searched. This is the page to keep open while writing `read_mask=`, `filter=` and `order_by=` parameters.

![API > Column Reference: the Devices object with each field's type, default, filters, sort, search and description](docs/images/api-column-reference.png)

## Intropage integration

When the [Intropage](https://github.com/Cacti/plugin_intropage) plugin is installed, every card of the **Status** and **Usage** dashboards is also offered as an Intropage panel. Users add them to their dashboards from Intropage like any other panel, and Intropage panel permissions decide who may. Every panel is a per user panel that shows its card only to users holding *REST API Admin*, like the Status and Usage tabs; anyone else granted the panel sees a short notice with a grey alarm.

| Panel ids | Level | Shows |
|---|---|---|
| `restapi_status_config`, `restapi_status_keys`, `restapi_status_traffic`, `restapi_status_limits`, `restapi_status_resources`, `restapi_status_maintenance` | User | The Status cards. The Maintenance panel has no help text or Run Now button; run it from the API tab. |
| `restapi_usage_summary`, `restapi_usage_peak`, `restapi_usage_average`, `restapi_usage_tokens`, `restapi_usage_health`, `restapi_usage_trend`, `restapi_usage_users` | User | The Usage cards for all users over the last 15 minutes. |

A panel shows the card's body without its toolbar, and its alarm colour follows the card: red at or above a limit, yellow for a warning, green when fine and grey when there is nothing to judge. Panels start at the standard height and fit the rows Intropage gives them: the user's *Number of Lines* (5 by default), twice that for a double height panel and three times for triple. Status cards are at most four rows; the embedded Maintenance card leaves out its help text and Run Now button. The Usage summary tiles (two to a row) and *Users Nearest Their Limit* are cut to the panel, ending with a "+N more" link to the Usage tab; grow the panel to see more. Panels refresh every 5 minutes. Every panel is one Intropage column wide (`quarter-panel`), like Intropage's own panels. Each panel links `css/intropage.css`, which holds only the rules the panels need, each scoped to a `restapi` class, so the dashboard's own styles are left alone.

The panels are registered when the plugin is installed or upgraded, checked again after every poller run (nothing is written unless the definitions changed or a panel is missing), and withdrawn when the plugin is uninstalled. A re-registration keeps a panel an administrator disabled in Intropage disabled. A panel registered earlier as a system panel moves to per user results: each user who placed it gets a row of their own, their placements keep their position and height, the shared render is removed, and the next poller run fills the panel for each user through the REST API Admin check. Without Intropage nothing is registered and nothing changes. The panels take no request variables: the API has no site filter, so there is no `site` variable.

## Documentation pages

**API > Endpoints** renders the caller's OpenAPI document with [RapiDoc](https://github.com/rapi-doc/RapiDoc) (MIT, vendored in `assets/rapidoc`, no CDN). RapiDoc runs in a shadow DOM inside the normal Cacti page, and its colours and fonts are read from the active Cacti theme at load time. Any theme, including custom ones, is followed without per-theme configuration.

To try requests, click **Authenticate** and paste one of your keys. The page never sends the Cacti session cookie to the API, and the API ignores it anyway. The key is kept only while the page is open; it is not stored in the browser.

![API > Endpoints: List Devices with the readMask help open, showing every field it accepts](docs/images/api-endpoints.png)

Each request parameter has a caret next to its name that opens and folds its help: the description, the allowed values (for example the fields `readMask` accepts) and any limits, all shown below the input rather than beside it. Help starts folded, like the help boxes on the other API tabs, and the browser remembers per parameter name (`restapi.help.param.<name>` in local storage) which help you opened, so opening `filter` once keeps it open on every collection and on later visits.

## Command line

```text
php plugins/restapi/cli/restapi.php --create-key --user=<name|id> [--name=<label>] [--days=<n>] [--scopes=<a,b|*>] [--cidrs=<list>]
php plugins/restapi/cli/restapi.php --list-keys [--user=<name|id>]
php plugins/restapi/cli/restapi.php --revoke-key=<id> [--reason=<text>]
php plugins/restapi/cli/restapi.php --validate        # plugin resources: hook published and built-in
php plugins/restapi/cli/restapi.php --maintenance     # run the hourly housekeeping now
php plugins/restapi/cli/restapi.php --docs            # print the column reference as Markdown
php plugins/restapi/cli/restapi.php --run-operations  # run queued long-running operations now
```

## Security model

* **Changes are opt-in and permissioned.** Nobody can change anything through the API without *REST API Edit*, which only the admin account holds after installation, plus Cacti's own edit permission for the object; *Allow Changes Through the API* turns every change off at once. Changes go through Cacti's own functions (`api_device_save()`, `api_tree_item_save()`, `create_complete_graph_from_template()`, ...) so they have the same effects as in the UI, and each is written to the Cacti log (`RESTAPI event=write action=... name=... user=... key=...`).
* **Write-only secrets.** SNMP credentials can be set when creating or updating a device but are never returned.
* **No CSRF exposure.** `api.php` skips Cacti's CSRF check because it accepts a bearer key only, never a session cookie, so there is nothing for a forged cross-site request to ride on. The plugin's own pages keep the check.
* **No sessions.** API requests use a no-op session handler and never create a Cacti session or cookie. A Cacti session cookie alone is rejected, so the API cannot be driven by cross-site requests.
* **Allowlisted output.** Each resource lists its columns explicitly. Nothing is selected with `*`. Field names and SQL are checked against a sensitive-name pattern (passwords, passphrases, communities, tokens, secrets, privacy and auth protocol settings, SNMPv3 users and contexts, engine ids, database credentials, and similar). The response serializer also removes any member matching that pattern as a last line of defence.
* **Injection safe.** Clients never supply SQL fragments. Field, operator and sort names are validated against the registry, and values are bound as prepared statement parameters.
* **Hashed keys.** Keys are hashed with HMAC-SHA256 and a pepper kept outside the database, compared in constant time. Prefixes allow indexed lookups, and a hash is computed even for unknown prefixes.
* **HTTPS by default**, with `X-Frame-Options: DENY`, `X-Content-Type-Options: nosniff`, `Referrer-Policy: no-referrer` and `Cache-Control: private, no-cache` on responses.
* **Audit trail.** Every change, key creation, renewal and revocation, limit changes and approvals are written to the Cacti log with the acting user.

## Extending the API from other plugins

Any plugin can publish read-only resources by registering one hook:

```php
api_plugin_register_hook('myplugin', 'restapi_resources', 'myplugin_restapi_resources', 'setup.php');
```

The resource definition, validation rules, the permission helpers available to handler functions, and the approval workflow are documented in **[docs/PLUGIN_DEVELOPERS.md](docs/PLUGIN_DEVELOPERS.md)**. A complete working plugin is in [examples/restapiexample](examples/restapiexample).

## Translations

The interface is translated into every language Cacti supports, and follows the user's Cacti language when *Language Support* is enabled under **Configuration > Settings > General**. The catalogs live in `locales/po/<locale>.po` and are compiled to `locales/LC_MESSAGES/<locale>.mo`. They started as machine translations; corrections are welcome through Cacti's Weblate. After changing translatable strings, run `locales/build_gettext.sh` to refresh `cacti.pot`, merge it into every catalog and rebuild the `.mo` files. API responses are not translated, so clients can rely on them.

## Roadmap

[ROADMAP.md](ROADMAP.md) lists what the API does not do yet, roughly in the order users are likely to ask for it: a native gRPC endpoint, webhooks, changes to more of Cacti, batch calls, multi-graph data, and writes for plugin resources. Issues and pull requests that take an item on are welcome.

## Development

The plugin follows the Cacti plugin CI conventions (see `.github/copilot-instructions.md`). There is no plugin-local Composer project: tests run on Cacti's own vendor tree through Cacti's shared plugin test harness, from the Cacti root.

```sh
# Unit tests (Pest), with the plugin installed at <cacti>/plugins/restapi
cd <cacti> && CACTI_ROOT=$PWD "$CACTI_PEST_BIN" --configuration=plugins/restapi/phpunit.xml

# Cacti PSR, using core's configuration
php-cs-fixer fix --dry-run --diff --config=<cacti develop>/.php-cs-fixer.php --path-mode=override plugins/restapi

# PHPStan level 9
cd <cacti> && CACTI_ROOT=$PWD phpstan analyse -c plugins/restapi/tests/phpstan.neon

# Integration tests in a real Cacti and database: Cacti permissions, AIP-160 SQL, paging,
# the plugins and keys collections. Cacti 1.2 must load in the global scope, so a
# small runner loads it and then starts Pest. With RESTAPI_E2E_BASE set, real HTTP
# requests are made too, against a web server serving this Cacti.
cd <cacti> && RESTAPI_E2E_BASE=http://127.0.0.1:8080/cacti/plugins/restapi/api.php/v1 \
  php plugins/restapi/tests/bin/pest-cacti.php "$CACTI_PEST_BIN" \
  --configuration=plugins/restapi/tests/phpunit-integration.xml

# Typed signatures with PHPDoc, and multi-line SQL indentation
php tests/bin/check-signatures.php
php tests/bin/check-sql-indent.php

# Refresh the vendored RapiDoc after changing its version in package.json
pnpm install && pnpm run vendor
```

`.github/workflows/plugin-ci-workflow.yml` runs all of the above. It lints on PHP 8.1. It installs the plugin into a real Cacti 1.2.x on PHP 8.2 to 8.6, and into Cacti develop on PHP 8.3 and 8.6, and runs, against each install:

* the manifest and translation template checks;
* the unit tests, requiring 100% coverage of the lines a pull request changes;
* the integration tests: database tests, then end-to-end HTTP tests against PHP's built-in web server;
* an import of the usage graph template;
* a poller run;
* a Cacti log scan.

## License

GPL-2.0-or-later. RapiDoc is MIT licensed; see `assets/rapidoc/LICENSE.txt`.
