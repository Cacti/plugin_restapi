# Changelog

## 1.3.0

* The API can now change Cacti, not only read it. The API is unreleased, so this extends 1.2.1 rather than a published version.
  * Create (`POST`), Update (`PATCH`) and Delete (AIP-133, 134, 135) for devices, sites, trees, tree items, graphs (create from a template, delete) and the caller's own API keys, through Cacti's own functions so a change has the same effects as in the UI. Children can be created under their parent (`POST /trees/3/items`, `/devices/12/graphs`).
  * Actions as custom methods: `devices/{id}:enable`, `:disable`, `:reindex`, `:poll`, `keys/{id}:revoke`, `operations/{id}:cancel`.
  * Long-running operations (AIP-151): `:reindex` and `:poll` return a `google.longrunning.Operation`; `/v1/operations` lists, gets, cancels and deletes them. Work runs in a background worker started by the request, or from the poller (`poller_bottom`); `cli/restapi.php --run-operations` runs the queue by hand.
  * Retry keys (AIP-155): `Idempotency-Key` or `requestId` makes a repeated change return the first answer (`Idempotent-Replayed: true`).
  * Update guards (AIP-154): every changeable object carries an `etag` (also the `ETag` of a Get); `If-Match` (412) or a body `etag` (409) refuse a change to an object that changed meanwhile. `updateMask` (AIP-134), output only members ignored and immutable fields refused (AIP-203).
  * Permissions: a new **REST API Edit** realm under General Administration, plus Cacti's edit realm for the object and its per-tree authorization; key scopes still apply, and a key cannot create a key with wider scopes. *Allow Changes Through the API* (Settings > REST API) switches every change off. Every change is written to the Cacti log.
  * SNMP credentials can be written but are never returned (`writeOnly` in OpenAPI, `INPUT_ONLY` in the proto).
  * `openapi.json` documents every change with request bodies, and `restapi.proto` adds Create, Update, Delete and custom rpcs with `google.api.field_behavior` and `google.longrunning.operation_info`, plus the Operations rpcs.
  * Unused methods (`PUT`, ...) still get `405` before Cacti loads; a path that does not support a method answers `405` with an `Allow` header. Cacti's CSRF check is deferred for `api.php`, whose requests carry a bearer key and no session cookie.
  * New tables `plugin_restapi_operations` and `plugin_restapi_requests`; finished operations are kept a week and retry keys a day.
* A new or renewed key can be downloaded as a `cacti-api-key-<name>.env` file (`CACTI_API_URL`, `CACTI_API_KEY`). The browser builds the file, so the key is not sent again.
* Confirmations on the API tab (Renew, Revoke, Approve) use a jQuery UI dialog instead of the browser's `confirm()`. Cancelling now re-enables the page's buttons, which Cacti's submit debounce had left disabled.
* A key scoped to `trees` can read tree items, and one scoped to `dataSources` can read data source items. These are parts of their parent, and before this change such keys got `404` for them.
* **API > Plugin Resources** lists fields under their JSON names (`batteryCharge`), as the API returns them and the Column Reference shows them.
* The new-key field no longer clips the underscores of a key in themes that fix the height of text inputs.
* README: a Features overview, a [roadmap](ROADMAP.md) of what the API does not do yet, and refreshed screenshots, including the new-key panel and the Endpoints page.

## 1.2.1

* The API now follows Google's API Improvement Proposals (AIP) in the gRPC HTTP/JSON transcoding style. The API has not been released, so the earlier conventions are replaced rather than kept alongside:
  * Errors are `google.rpc.Status` objects (AIP-193) instead of RFC 7807 problems: `{"error": {"code", "message", "status", "details"}}` with the canonical code for the HTTP status, an `ErrorInfo` detail with a stable `reason` (such as `UNKNOWN_FIELD`, `PAGE_TOKEN_MISMATCH`, `API_KEY_EXPIRED`, `RATE_LIMIT_EXCEEDED`) and string metadata, `BadRequest` field violations naming the parameter at fault, and `RetryInfo` on `429`. Write methods get `405` with `UNIMPLEMENTED`, as grpc-gateway answers.
  * Filtering uses one AIP-160 `filter` expression (`AND`, `OR`, `NOT`/`-`, parentheses, `= != < <= > >=`, `:` substring, `:*` presence, `*` wildcards; a bare word searches the searchable fields) in place of `filter[field][op]` and `search`. The expression is parsed into a tree checked against the caller's fields and turned into bound SQL; its length, restrictions and nesting are bounded.
  * Paging uses `pageSize`, an opaque `pageToken` bound to the collection, filter and order (AIP-158), and `skip` for any row range, in place of `page`/`per_page` and `offset`/`limit`. A larger `pageSize` than the maximum is reduced to it rather than refused.
  * `orderBy` (`"availability desc, description"`, AIP-132) replaces `sort`, and `readMask` (AIP-157) replaces `fields`.
  * List responses are `{"<collection>": [...], "nextPageToken", "totalSize"}` and a Get returns the resource itself, in place of `data`/`meta`/`links`. Every row carries its resource name (`"name": "devices/12"`, AIP-122) instead of `_links`; a column called `name` is published as `displayName` (AIP-148).
  * Graph images, data export and export columns are custom methods (AIP-136): `/graphs/{id}:render`, `/graphs/{id}:export`, `/graphs/{id}:listColumns` and `/graphTemplates/{id}:listColumns`.
  * `/restapi.proto` describes the collections a caller may see as a proto3 service with `google.api.http` and `google.api.resource` annotations, for gRPC gateways and generated clients.
  * Closing the gaps with somethingwithproof's `plugin_rest`, while staying read-only: page tokens are signed with HMAC-SHA256 (key derived from the pepper) and also bound to `readMask`; a not-found resource gets a `google.rpc.ResourceInfo` detail whose type matches `restapi.proto`; filters accept `field = null` and `field != null`.
  * Closing the remaining gaps with somethingwithproof's `plugin_rest`, still read-only:
    * Collection ids are lowerCamelCase as AIP-122 requires: `dataSources`, `graphTemplates`, `deviceTemplates`, `treeItems`, and so on, including the built-in plugin collections (`plugins/thold/notificationLists`). Kebab-case names in third-party plugin definitions are converted, and keys scoped to the old names keep working.
    * JSON members use lowerCamelCase JSON names, as the proto3 JSON mapping and Google's APIs do (`hostTemplateId`, `nextPageToken`, `fieldViolations`). Query parameters and the fields in `filter`, `orderBy` and `readMask` are accepted in either spelling (`page_size` or `pageSize`); sending both is `DUPLICATE_PARAMETER`.
    * A child can be read through its parent, custom methods included: `/devices/12/graphs/40`, `/devices/12/graphs/40:render`. It must belong to that parent; `restapi.proto` lists the extra `google.api.resource` patterns and `additional_bindings`.
    * New read-only collections: `/plugins` (`plugins/thold`, needs the Plugin Management permission) and `/keys`, the caller's own API keys with status, expiry and last use, never secrets.
    * Optional CORS: *Allowed Web Origins (CORS)* under Settings > REST API lists the sites whose pages may call the API; preflight `OPTIONS` is answered for them.
    * Cacti can graph its own API: the `ss_restapi_stats` script server function and `templates/cacti_graph_template_rest_api_usage.xml` (Requests, Response Time, Traffic and Keys graphs).
    * PHPStan level 9, and an integration suite that runs inside a real Cacti and database (Cacti permissions, AIP-160 SQL, paging) and makes real HTTP requests, replacing the curl smoke test in CI.
  * The OpenAPI document describes all of the above, and its responses are keyed by status code again (`200`, `400`, ...) instead of `0`, `1`, ...
* Paging and row limits:
  * Administrators set the default and maximum rows per request on **API > Limits** (*Rows per Request*), next to the rate limits. They are the existing *Default Page Size* and *Maximum Page Size* settings, still also under Settings > REST API.
  * Skip and page token offsets are bounded (1,000,000,000) so oversized values get a `400` instead of an overflowing SQL `LIMIT`.
* README: a screenshot tour of the API tab (Status, Usage, Limits, Plugin Resources, My API Keys, Column Reference), with images in `docs/images/`.

* Development: aligned with the Cacti plugin CI conventions. A single `plugin-ci-workflow.yml` replaces `ci.yml`. It runs the Cacti core PSR (php-cs-fixer), PHPStan level 9, and checks for typed signatures with PHPDoc and for SQL indentation. It also runs Pest through Cacti's shared harness with 100% patch coverage, and validates the manifest and the translation template. The plugin-local `composer.json` is gone.
* Every function, method and closure now has typed parameters, a typed return and PHPDoc.
* Database fetch errors are handled explicitly rather than cast to arrays.
* `manifest.json` and upgrade pruning of files that are no longer shipped (`composer.json`, `composer.lock`, `vendor/`, and the `tests/` tree). Pruning never runs in a Git checkout.
* Translation template `locales/po/cacti.pot`.
* Translations for all 42 Cacti locales (`locales/po/*.po`, compiled to `locales/LC_MESSAGES/*.mo`), machine translated as a starting point for review in Weblate.
* API tab presentation:
  * Usage and Status are card dashboards on Cacti's Card API: tiles, gauges, rings, bars and columns coloured by how close the readings are to the rate limits. Cards can be refreshed, maximized, removed, re-added and dragged; the layout is saved per user.
  * Their toolbar follows apcupsd's dashboards: the page's own pickers (Usage's Window) first, then Add Card, then a Refresh interval (saved per user, paused while the browser tab is hidden) and a refresh-all button whose icon spins until every card is back.
  * Numeric table headers are right aligned over their columns.
  * Help sections fold away and remember the choice in the browser, like the syslog filters.
  * Column Reference shows one object at a time from an Object dropdown. Plugin Resources gains a Plugin filter.
  * My API Keys and All Keys no longer show any part of a key; Last Used stays on one line, with the client address in its tooltip.
  * The Limits user picker searches through a callback instead of loading every user.
* The OpenAPI description lists filters as one `filter` parameter instead of one parameter per column, so the documentation's Try button sits right below the inputs.
* API > Endpoints: each request parameter's help (description, allowed values and limits) sits below its input and opens or folds with a caret next to the parameter name. Help starts folded and the choice is remembered per parameter in local storage (`restapi.help.param.<name>`), like the other API help boxes.
* Realms renamed to **REST API User** (Normal User) and **REST API Admin** (System Administration).
* The API tab resets Cacti's page timer on every load, so an auto-refresh armed by another dashboard (apcupsd, flowview) no longer reloads that dashboard while the API tab is shown.
* The API tab's JavaScript uses jQuery (`$`) for every DOM lookup, change and request, per the Cacti convention now written in `.github/instructions/javascript.instructions.md`.
* Filter changes on the API tab reload the page body through Cacti's `loadPageNoHeader()`, like core pages, instead of a full page load.
* The realms are placed in the User Permissions sections from their current ids, so a reinstall no longer leaves them under Plugin Permissions until the next login.
* Sub-tab order: administrators open on **Status**, then Usage, Limits, All Keys and Plugin Resources; every API user has **Endpoints** (renamed from API Documentation, the default for non-administrators), Graph Export, My API Keys and Column Reference.
* The Graph Export template dropdown lists only graph templates that have graphs.
* Plugin Resources is one table. A **Publisher** column tells whether the REST API itself (built-in definition) or the plugin (`restapi_resources` hook) publishes each resource, with a Publisher filter next to the Plugin filter. Built-in rows read *N/A* under Approved, since they need no approval.

## 1.2.0

* New **API** top tab. All REST API pages are sub-tabs of it: API Documentation, Column Reference, Graph Export and My API Keys for every API user, and Usage, All Keys, Limits, Plugin Resources and Status for administrators. The Utilities menu entries are gone; `docs.php`, `restapi_keys.php` and `restapi_admin.php` redirect to the matching sub-tab.
* **Built-in plugin support** for 27 Cacti plugins (alarmmanager, apcupsd, audit, backup, evidence, flowview, gexport, gpsmap, hmib, intropage, mactrack, maint, mikrotik, monitor, npc, reportit, routerconfigs, servcheck, slowlog, stream, syslog, tags, thold, topx, weathermap, webseer, wmi). Their data is served as soon as the plugin is enabled. Definitions are fitted to the installed schema on every request, keep credentials and payloads out, follow each plugin's realms and per-user rules, and use the plugin's own database connection for syslog and flowview. New setting *Built-in Plugin Support*; resources can be hidden one by one under **API > Plugin Resources**; `cli/restapi.php --validate` reports them.
* Resource definitions may set `item => false` (collection only, for tables without a single integer key) and `key` (extra stable sort columns).
* Apache and nginx short URL rules in the README and on **API > Status**, filled in for the installation.

## 1.1.0

* Graph data export matching Cacti's *Export Graph CSV* (`graph_xport.php`): `GET /graphs/{id}/data` returns the same summary (title, vertical label, start and end date, step, total, expected and missing rows, graph and host ids, Nth percentile and summation lines) and rows, as JSON or as the identical CSV with `format=csv`.
* Time selection by Cacti time span (`timespan=last_day`, `prev_week`, ... anchored at the last poller run like the graph pages, or `anchor=now`), by explicit `start`/`end` (unix, relative or ISO 8601 dates), or the user's default time span. `GET /timespans` lists them. Graph images accept the same parameters.
* Column selection with `columns=col1,col3`. `GET /graphs/{id}/columns` and `GET /graphTemplates/{id}/columns` list the export columns with legend, item type, data source, consolidation function and CDEF; the new **Graph Export** documentation page shows them per graph template.
* Short URLs: links and the OpenAPI servers entry follow the path the client called, so a web server rewrite such as `/cacti/api/v1/...` works without other changes. New **Short API Path** setting for key examples and documentation. Apache and nginx snippets in `contrib/`.

## 1.0.0

Initial release.

* Read-only REST API (`GET`, `HEAD`, `OPTIONS`) with an OpenAPI 3.1 document generated per caller.
* Core resources: devices, sites, device templates, graphs (with rendered images and data series), graph templates, data sources and their items, data templates, data source profiles, data queries, trees and tree items, data collectors and aggregate graphs.
* Column selection, filters with operators (`eq ne in like gt gte lt lte`), search, sorting, paging, ETags, related collections and hypermedia links.
* Permissions from Cacti realms, graph, device, template and tree policies, and field-level realms. Credentials are never published.
* API keys with scopes, network allowlists, lifetimes, renewal with a grace period, revocation, expiry reminders and a peppered HMAC store (`config.php` generated from `config.php.dist`).
* Profile > API Keys tab for users. Utilities > REST API for administrators: usage and rates per user, endpoint and address, all keys, per user limits and blocks, plugin resource approval, status.
* Two-level token bucket rate limiting (per user and system wide) plus a failed authentication budget per address.
* Interactive documentation with RapiDoc 15, themed from the active Cacti theme, and a Column Reference help page.
* `restapi_resources` hook so other plugins can publish validated, approved, permission-aware resources, with an example plugin and a developer guide.
* `cli/restapi.php` for keys, validation, maintenance and Markdown docs.
