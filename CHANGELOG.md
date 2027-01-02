## ChangeLog

--- 1.4 ---

* security#62: Alarm Manager events, states and episodes follow device permission like Alarm Manager's own page; its administrators see all, and an alarm without a device is listed for them only
* security#64: Revoking a key also revokes the keys created with it through the API, and the log names the key that created a key; keys created before this version have no such record, so review them under All Keys and revoke them one by one where needed; open the Console once after replacing the files so that the tables are updated, and until then keys cannot be created through the API
* security#68: A list of allowed networks that does not fit in the database is refused when a key is created. A stored entry without a valid prefix length, and the last entry of a list that was cut, match no address; the key pages mark such lists, and their keys are not renewed with a copy of the list
* issue#70: A site, tree or tree item is deleted completely or not at all, and the API answers with an error instead of success when the database refused a delete or another change; a repeat with the same retry key then runs it again
* feature#54: Read, create, update or delete several objects in one request with `:batchGet`, `:batchCreate`, `:batchUpdate` and `:batchDelete`, and export several graphs over one time range with `/graphs:batchExport` (docs/BATCHES.md)
* feature#54: The OpenAPI and proto descriptions list only the changes the calling account may make
* feature#56: Preview and synchronize inventory, scrape device metrics and read monitoring results from MCP (docs/MONITORING.md)
* issue#60: On Cacti develop, creating objects and every other POST request works again instead of being redirected, deleting a device or graph no longer fails, adding a graph, device or site to a branch twice, or giving two branches below one parent the same title, is refused as in Cacti, and HTML stored in Cacti no longer breaks a response
* issue#54: A thold threshold that was disabled by itself is no longer reported as `enabled`, and one with a baseline alert no longer as `normal`
* issue#54: `acknowledged` of a thold threshold was reversed: it is now false while an alert waits for someone to acknowledge it
* issue#54: A key is no longer created with every scope when the requested scope list is empty or cannot be read; the request is refused
* issue#54: A tree item Cacti could not save is reported as `SAVE_FAILED`, and can be retried with the same key, instead of as already existing
* issue#54: The HTTPS requirement follows Cacti's `$trusted_proxies` setting and accepts a forwarded protocol list
* issue#54: A graph created through the API is polled right away, as one created on the web pages is; until now its data sources were left out of the poller cache
* issue#54: Creating a data query graph through the API works, and an index the device does not have is refused
* issue#54: The key limit holds for keys created at the same moment, and counts a renewed key again once its replacement is revoked
* issue#54: Enabling a device that has no poller items fills its poller cache instead of failing
* issue#54: A request refused by the system wide rate limit no longer counts against the caller's own limit
* issue#54: `cli/restapi.php` refuses an option such as `--user`, `--days` or `--cidrs` given without a usable value, instead of reading it as id 1, one day or any network
* issue#54: Maximum Keys per User counts keys the same way on the web pages, for renewals and through the API, and 0 stops users from creating or renewing keys; an expired key can no longer be renewed
* issue#54: Approving a plugin resource holds for the definition shown on the page, and is logged only when it happened
* issue#54: Nothing is changed through the API on a data collector that lost its connection, where the main server would not see it, and keys are not created, renewed or revoked there from the web pages or the command line either; keys are not created while the API is off
* issue#54: Only unknown and malformed keys count as failed authentications, so a client that still uses a revoked or expired key no longer blocks other clients at its address
* issue#54: Keys expire at the right time when PHP and the database are set to different time zones
* issue#54: Reindexing a disabled device is no longer reported as failed to a user who hides disabled devices
* issue#54: Queued reindexes run in the background instead of holding up the poller
* issue#54: Creating a key on the API Keys page without choosing a resource is refused; the key was given every resource
* issue#54: A required text field, such as the name of a site, may not be blank
* issue#54: A key that was refused because of the key limit or another request can be asked for again with the same retry key
* issue#54: The Usable filter of All Keys leaves out renewed keys whose grace period ended
* issue#54: Threshold Log follows graph permission like the Thresholds collection and thold's own log
* issue#34: Deleting a device that has data sources but no graphs is refused with `DEVICE_HAS_DATA_SOURCES` unless `force=true`, instead of leaving its data sources disabled and without a device
* issue#40: On a Cacti older than 1.2.32 the plugin says which version it needs and undoes its install, instead of failing to create its tables
* issue#49: API > Plugin Resources lists resources awaiting approval even when the API looked up the approved ones earlier in the same request
* issue#58: Refuse the API keys of a locked account, including one locked by failed sign-ins, as those of a disabled account are, until the *Auto Unlock* time of a lock from failed sign-ins has passed
* issue#66: Updating a device through the API keeps its SNMP retries and SNMP options on Cacti versions that have them
* issue#66: An API key expiry reminder that could not be sent is tried again on the next maintenance run

--- 1.3.2 ---

* feature#39: The stat tiles of the Status cards (API Keys, Last Hour, Rate Limits, Plugin Resources) and of the Usage Summary panel on Intropage open the list behind their number: All Keys filtered to Active, Expiring Soon, In Grace Period or Revoked (30 Days), the Usage tab for the same window, the Limits tab's overrides or blocked users, and Plugin Resources by status; All Keys, Limits and Plugin Resources gain the matching filters, and the Plugin Resources card now counts the same rows the tab lists

--- 1.3.1 ---

* security#32: A newly added REST API Edit realm is given to Cacti's admin account only (Settings > Authentication > Admin User); upgrading to 1.3 also gave it to whichever user opened a plugin page first after the upgrade, and such a grant has to be removed by hand on User Management > Permissions
* feature#36: Share the REST API Status and Usage cards with Intropage: register them as Intropage panels (per user, checked against the REST API Admin realm), so administrators can add them to their Intropage dashboards; other users get a short notice, and panels an earlier sync registered as shared move to per-user panels keeping their dashboard placements

--- 1.3 ---

* security: Changes through the API need the new REST API Edit realm (General Administration) plus Cacti's own edit realm for the object and its per-tree authorization; key scopes still apply, a key cannot create a key with wider scopes, Allow Changes Through the API (Settings > REST API) turns every change off, and every change is written to the Cacti log with the user and key
* security: SNMP credentials can be written but are never returned (`writeOnly` in OpenAPI, `INPUT_ONLY` in the proto)
* security: Defer Cacti's CSRF check for `api.php` only, whose requests carry a bearer key and never a session cookie
* security: A key created with a retry key (`Idempotency-Key`, `requestId`) is no longer stored with its secret in `plugin_restapi_requests`; a retry returns the key without `key`
* security: A key created through the API by another key takes that key's allowed networks by default, is refused with `CIDR_ESCALATION` for networks outside them, and expires no later than that key
* security: A finished operation's `response` is its target read again with the caller's scopes, permissions and fields, so another key of the same user that may not read devices, or a user who has since lost access, no longer reads the device through `/operations`; the response is then only its type and name
* security: A retried change is replayed only while the caller can still read its object, and with only the members they may read now, so a replay no longer returns a device whose access was removed; a Create whose object the caller cannot read now is replayed with only its id and name
* issue: The `etag` of a device, site, tree or tree item also covers the settings the API can change but does not show, such as SNMP credentials and timeouts, through a digest keyed from the pepper, so a change made from a stale `etag` can no longer overwrite a change to one of them
* issue: A retried Delete through a parent (`/devices/{id}/graphs/{id}`) is replayed after the object is gone, instead of answering `404`; the parent is checked after the retry key, under the write lock
* issue: A tree can be unpublished (`enabled: false`) through the API, and an unpublished tree can still be changed, published again and deleted; the tree policies still apply
* issue: A key's Get no longer answers a conditional request with `304` while its last use changes
* issue: `restapi.proto` lists operations with its own `ListOperationsRequest` and `ListOperationsResponse`, which carry `totalSize` and the usual paging, instead of google.longrunning's, which have no `total_size`
* issue: A change made with a retry key keeps its answer once it has changed something, a server error included, so a retry of a Create whose read-back failed is replayed instead of creating the object again
* issue: The `ETag` header of a Create, Update or action is the resource's `etag`, so it can be sent back as `If-Match`
* issue: The `etag` of a key leaves out its use count, last use and last address, which every request with the key changes, so a guarded change to the calling key is no longer refused as stale
* issue: Custom methods also take `requestId` from the body, where generated clients send it (`body: "*"`), so a repeated `:reindex` or `:poll` no longer queues a second operation
* issue: A request that sends different retry keys in the `Idempotency-Key` header, the `requestId` parameter or a custom method's body is refused with `400 REQUEST_ID_MISMATCH`, instead of one key silently winning
* issue: A Create keeps its answer for retries from the moment its handler starts, so a Cacti function that writes rows and then exits or fails no longer lets a retry create a second object
* issue: An Update no longer resets a field without a declared default to `0`, `''` or `false`: `updateMask=snmpVersion,availabilityMethod` with `{}` is refused with `INVALID_VALUE` instead of turning SNMP and availability checks off, and a branch's `title` cannot be blanked
* issue: A background operations worker that died without unregistering (a fatal error or the OOM killer) no longer stops a new one from starting for up to an hour; only a registered worker that is still running counts
* issue: An action through a parent (`/sites/{id}/devices/{id}:enable`) finds a disabled device the user hides, as the canonical path does
* issue: Changing a tree's `sortType`, a branch's `sortChildrenType` or an item's `title` sorts the tree again, as Cacti's tree editor does; branches with their own order keep it
* issue: A site can be put on a tree without a title, as the field's description says
* issue: An operation cancelled while it runs or waits for the poller ends as cancelled instead of going back to the queue, and a cancel can no longer be lost to a worker putting the operation back at the same moment
* issue: `openapi.json` answers a key Create with a `KeyCreated` schema that declares the one-time `key`, and `restapi.proto` declares `key` as an `OUTPUT_ONLY` field of `Key`
* issue: The `etag` of a device leaves out what the poller rewrites every cycle (status, availability, response times, poll counts, SNMP system values, `lastUpdated`), so a Get followed by a guarded change no longer fails because a poll ran in between
* issue: Deleting a site removes it from the trees it is on and from discovery networks, and refreshes the title caches of its devices, as Cacti's Sites page does
* issue: A retry key whose request died (a fatal error, the memory limit or a Cacti function that exits) no longer answers every retry with `REQUEST_IN_PROGRESS` until the daily purge; it is released when nothing was changed, and otherwise answers retries with the error
* issue: The background operations worker is registered in Cacti's process table, and a request starts none while one is running; the running worker picks up the new operation
* issue: Put back Cacti's page timer on the API pages only when another page's timer was left in place, such as a dashboard's auto-refresh, and then as Cacti itself would arm it. The pages reset it on every load, overwriting what Cacti had set: remembered sessions, the guest user and Basic authentication, which Cacti never times out, and a user's own auto logout time, were all given the session lifetime.
* issue: Hidden built-in collections and approved plugin collections saved under kebab-case names (`plugins/thold/notification-lists`, `foo-bar`) are read under their lowerCamelCase ids, so they stay hidden or approved after the rename, and an old approval row is renamed instead of being left behind; when a row under the new id exists, that row is kept and the old one removed.
* issue: Confirmations on the API tab (Renew, Revoke, Approve) use a jQuery UI dialog instead of the browser's `confirm()`, and cancelling re-enables the page's buttons, which Cacti's submit debounce had left disabled
* issue: A key scoped to `trees` can read tree items, and one scoped to `dataSources` can read data source items; these are parts of their parent, and such keys got `404` for them
* issue: API > Plugin Resources lists fields under their JSON names (`batteryCharge`), as the API returns them and the Column Reference shows them
* issue: The new-key field no longer clips the underscores of a key in themes that fix the height of text inputs, and the Limits hints say `pageSize`
* issue: A field reset on Update (masked but left out, or sent as `null`) must pass its own checks; one without a default it can take, such as `snmpTimeout`, is refused with `INVALID_VALUE`, and `updateMask=*` no longer clears write-only SNMP credentials the body leaves out
* issue: A create is logged before the new object is read back, and a create the caller cannot read back (a site with no devices yet) succeeds with the values the caller sent instead of answering `404` without being logged
* issue: A retry key is bound to the concrete path of the change, parent ids included, so the same key and body sent under another parent (`/trees/3/items`, `/trees/4/items`) is refused with `REQUEST_ID_REUSED` instead of replaying the first parent's answer
* issue: Reading an object, checking its update guards and changing it happen under a per-object write lock (table `plugin_restapi_locks`, safe across web servers and database clusters), so two concurrent changes from the same etag can no longer both succeed; a change that waits too long gets `409 CONCURRENT_UPDATE`
* issue: `devices/{id}:poll` completes only once a cycle of the device's data collector that started after the request has polled the device (`poller.last_update`, `total_time` and `host.total_polls`); it refuses a disabled device and gives up after an hour
* issue: CI runs for pull requests stacked on a feature branch, and the end to end web server has several workers so concurrent changes are tested in parallel
* feature: Create (`POST`), Update (`PATCH`) and Delete (AIP-133, 134, 135) for devices, sites, trees, tree items, graphs (create from a template, delete) and the caller's own API keys, through Cacti's own functions so a change has the same effects as in the UI; children can be created under their parent (`POST /trees/3/items`, `/devices/12/graphs`)
* feature: Actions as custom methods: `devices/{id}:enable`, `:disable`, `:reindex`, `:poll`, `keys/{id}:revoke` and `operations/{id}:cancel`
* feature: Long-running operations (AIP-151): `:reindex` and `:poll` return a `google.longrunning.Operation`, and `/v1/operations` lists, gets, cancels and deletes them; work runs in a background worker started by the request or from the poller (`poller_bottom`), and `cli/restapi.php --run-operations` runs the queue by hand
* feature: Retry keys (AIP-155): `Idempotency-Key` or `requestId` makes a repeated change return the first answer, marked `Idempotent-Replayed: true`
* feature: Update guards (AIP-154): every changeable object carries an `etag` (also the `ETag` of a Get), and `If-Match` (412) or a body `etag` (409) refuse a change to an object that changed meanwhile; `updateMask` (AIP-134), output-only members ignored and immutable fields refused (AIP-203)
* feature: `openapi.json` documents every change with request bodies, and `restapi.proto` adds Create, Update, Delete and custom rpcs with `google.api.field_behavior` and `google.longrunning.operation_info`, plus the Operations rpcs
* feature: A path that does not support a method answers `405` with an `Allow` header; unused methods (`PUT`, ...) still get `405` before Cacti loads
* feature: New tables `plugin_restapi_operations` and `plugin_restapi_requests`; finished operations are kept a week and retry keys a day
* feature: A new or renewed key can be downloaded as `cacti-api-key-<name>.env` (`CACTI_API_URL`, `CACTI_API_KEY`), built in the browser so the key is not sent again
* feature: README Features overview, a [roadmap](ROADMAP.md) of what the API does not do yet, and refreshed screenshots including the new-key panel and the Endpoints page

--- 1.2.1 ---

* security: Page tokens are signed with HMAC-SHA256 using a key derived from the pepper and bound to the collection, filter, order and `readMask`, closing a gap with somethingwithproof's `plugin_rest`
* security: Skip and page token offsets are bounded (1,000,000,000), so oversized values get a `400` instead of an overflowing SQL `LIMIT`
* security: My API Keys and All Keys no longer show any part of a key; Last Used stays on one line, with the client address in its tooltip
* issue: The OpenAPI document keys its responses by status code again (`200`, `400`, ...) instead of `0`, `1`, ..., and lists filters as one `filter` parameter instead of one per column, so the documentation's Try button sits right below the inputs
* issue: Development aligned with the Cacti plugin CI conventions: a single `plugin-ci-workflow.yml` runs the Cacti core PSR (php-cs-fixer), PHPStan level 9, typed signature and SQL indentation checks, Pest through Cacti's shared harness with 100% patch coverage, and manifest and translation template checks; the plugin-local `composer.json` is gone
* issue: Every function, method and closure has typed parameters, a typed return and PHPDoc, and database fetch errors are handled explicitly rather than cast to arrays
* issue: An integration suite runs inside a real Cacti and database (Cacti permissions, AIP-160 SQL, paging) and makes real HTTP requests, replacing the curl smoke test in CI
* issue: The API tab resets Cacti's page timer on every load, so an auto-refresh armed by another dashboard (apcupsd, flowview) no longer reloads that dashboard while the API tab is shown
* issue: The realms are placed in the User Permissions sections from their current ids, so a reinstall no longer leaves them under Plugin Permissions until the next login
* issue: The API tab's JavaScript uses jQuery (`$`) for every DOM lookup, change and request, per the Cacti convention now written in `.github/instructions/javascript.instructions.md`, and filter changes reload the page body through Cacti's `loadPageNoHeader()` instead of a full page load
* issue: The Limits user picker searches through a callback instead of loading every user, the Graph Export template dropdown lists only graph templates that have graphs, and numeric table headers are right aligned over their columns
* issue: A chain of `NOT` or `-` in a filter counts toward the eight-level nesting bound
* issue: `field:*`, `field = null` and `field != null` treat a zero or empty date as null, as the response publishes it
* issue: Handler resources compare string fields as text, so `"01"` no longer equals `"1"`
* issue: `restapi.proto` declares the query options of `RenderGraphRequest` (`format`, `width`, `height`, `legend`) and `ExportGraphRequest` (`columns`, `format`) and their time window (`timespan`, `anchor`, `start`, `end`, `rra_id`), so generated clients can send them
* feature: The API follows Google's API Improvement Proposals (AIP) in the gRPC HTTP/JSON transcoding style; the API had not been released, so the earlier conventions are replaced rather than kept alongside
* feature: Errors are `google.rpc.Status` objects (AIP-193) instead of RFC 7807 problems, with the canonical code for the HTTP status, an `ErrorInfo` detail with a stable `reason` and string metadata, `BadRequest` field violations naming the parameter at fault, `RetryInfo` on `429`, and a `google.rpc.ResourceInfo` detail on a not-found resource whose type matches `restapi.proto`
* feature: Filtering uses one AIP-160 `filter` expression (`AND`, `OR`, `NOT`/`-`, parentheses, `= != < <= > >=`, `:` substring, `:*` presence, `= null` and `!= null`, `*` wildcards, and a bare word to search) in place of `filter[field][op]` and `search`; it is parsed into a tree checked against the caller's fields and turned into bound SQL, with its length, restrictions and nesting bounded
* feature: Paging uses `pageSize`, an opaque `pageToken` (AIP-158) and `skip`, in place of `page`/`per_page` and `offset`/`limit`; a larger `pageSize` than the maximum is reduced to it rather than refused
* feature: `orderBy` (AIP-132) replaces `sort`, and `readMask` (AIP-157) replaces `fields`
* feature: List responses are `{"<collection>": [...], "nextPageToken", "totalSize"}` and a Get returns the resource itself; every row carries its resource name (`"name": "devices/12"`, AIP-122), and a column called `name` is published as `displayName` (AIP-148)
* feature: Collection ids are lowerCamelCase (`dataSources`, `graphTemplates`, `treeItems`, `plugins/thold/notificationLists`), and JSON members use lowerCamelCase JSON names (`hostTemplateId`, `nextPageToken`); either spelling is accepted on input, sending both is `DUPLICATE_PARAMETER`, kebab-case names in plugin definitions are converted, and keys scoped to the old names keep working
* feature: Graph images, data export and export columns are custom methods (AIP-136): `/graphs/{id}:render`, `:export`, `:listColumns` and `/graphTemplates/{id}:listColumns`
* feature: A child can be read through its parent, custom methods included (`/devices/12/graphs/40`, `/devices/12/graphs/40:render`); it must belong to that parent
* feature: `/restapi.proto` describes the collections a caller may see as a proto3 service with `google.api.http` and `google.api.resource` annotations, for gRPC gateways and generated clients
* feature: New read-only collections `/plugins` (needs the Plugin Management permission) and `/keys`, the caller's own API keys with status, expiry and last use, never secrets
* feature: Optional CORS: Allowed Web Origins (CORS) under Settings > REST API lists the sites whose pages may call the API, and preflight `OPTIONS` is answered for them
* feature: Cacti can graph its own API with the `ss_restapi_stats` script server function and `templates/cacti_graph_template_rest_api_usage.xml` (Requests, Response Time, Traffic and Keys graphs)
* feature: Administrators set the default and maximum rows per request on API > Limits (Rows per Request), next to the rate limits
* feature: Usage and Status are card dashboards on Cacti's Card API, coloured by how close readings are to the rate limits; cards can be refreshed, maximized, removed, re-added and dragged, the layout is saved per user, and the toolbar follows apcupsd's dashboards with a Refresh interval saved per user and paused while the browser tab is hidden
* feature: Help sections fold away and remember the choice in the browser, and on API > Endpoints each request parameter's help sits below its input and opens or folds with a caret (`restapi.help.param.<name>` in local storage)
* feature: Column Reference shows one object at a time from an Object dropdown, and Plugin Resources is one table with Publisher (API or Plugin) and Plugin filters; built-in rows read N/A under Approved
* feature: Realms renamed to REST API User (Normal User) and REST API Admin (System Administration); administrators open on Status, then Usage, Limits, All Keys and Plugin Resources, and every API user has Endpoints (renamed from API Documentation), Graph Export, My API Keys and Column Reference
* feature: `manifest.json` and upgrade pruning of files that are no longer shipped (`composer.json`, `composer.lock`, `vendor/` and the `tests/` tree); pruning never runs in a Git checkout
* feature: Translation template `locales/po/cacti.pot` and translations for all 42 Cacti locales, machine translated as a starting point for review in Weblate
* feature: README screenshot tour of the API tab, with images in `docs/images/`

--- 1.2 ---

* feature: New API top tab with API Documentation, Column Reference, Graph Export and My API Keys for every API user, and Usage, All Keys, Limits, Plugin Resources and Status for administrators; the Utilities menu entries are gone, and `docs.php`, `restapi_keys.php` and `restapi_admin.php` redirect to the matching sub-tab
* feature: Built-in plugin support for 27 Cacti plugins (alarmmanager, apcupsd, audit, backup, evidence, flowview, gexport, gpsmap, hmib, intropage, mactrack, maint, mikrotik, monitor, npc, reportit, routerconfigs, servcheck, slowlog, stream, syslog, tags, thold, topx, weathermap, webseer, wmi), served as soon as the plugin is enabled; definitions are fitted to the installed schema on every request, keep credentials and payloads out, follow each plugin's realms and per-user rules, and use the plugin's own database connection for syslog and flowview
* feature: New Built-in Plugin Support setting; built-in resources can be hidden one by one under API > Plugin Resources, and `cli/restapi.php --validate` reports them
* feature: Resource definitions may set `item => false` (collection only, for tables without a single integer key) and `key` (extra stable sort columns)
* feature: Apache and nginx short URL rules in the README and on API > Status, filled in for the installation

--- 1.1 ---

* feature: Graph data export matching Cacti's Export Graph CSV (`graph_xport.php`): `GET /graphs/{id}/data` returns the same summary and rows, as JSON or as the identical CSV with `format=csv`
* feature: Time selection by Cacti time span (`timespan=last_day`, `prev_week`, ... anchored at the last poller run, or `anchor=now`), by explicit `start`/`end`, or the user's default time span; `GET /timespans` lists them, and graph images accept the same parameters
* feature: Column selection with `columns=col1,col3`; `GET /graphs/{id}/columns` and `GET /graphTemplates/{id}/columns` list the export columns, and the new Graph Export documentation page shows them per graph template
* feature: Short URLs: links and the OpenAPI servers entry follow the path the client called, so a rewrite such as `/cacti/api/v1/...` works; new Short API Path setting, and Apache and nginx snippets in `contrib/`

--- 1.0 ---

* security: Permissions from Cacti realms, graph, device, template and tree policies, and field-level realms; credentials are never published
* security: API keys with scopes, network allowlists, lifetimes, renewal with a grace period, revocation and a peppered HMAC store (`config.php` generated from `config.php.dist`)
* security: Two-level token bucket rate limiting (per user and system wide) plus a failed authentication budget per address
* feature: Initial release: a read-only REST API (`GET`, `HEAD`, `OPTIONS`) with an OpenAPI 3.1 document generated per caller
* feature: Core resources: devices, sites, device templates, graphs (with rendered images and data series), graph templates, data sources and their items, data templates, data source profiles, data queries, trees and tree items, data collectors and aggregate graphs
* feature: Column selection, filters with operators (`eq ne in like gt gte lt lte`), search, sorting, paging, ETags, related collections and hypermedia links
* feature: Profile > API Keys tab for users with expiry reminders, and Utilities > REST API for administrators: usage and rates per user, endpoint and address, all keys, per user limits and blocks, plugin resource approval, status
* feature: Interactive documentation with RapiDoc 15, themed from the active Cacti theme, and a Column Reference help page
* feature: `restapi_resources` hook so other plugins can publish validated, approved, permission-aware resources, with an example plugin and a developer guide
* feature: `cli/restapi.php` for keys, validation, maintenance and Markdown docs