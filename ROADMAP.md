# Roadmap

This is what the REST API does not do yet, roughly in the order users are likely to ask for it. Each item records why it matters and the direction we expect to take. Nothing here is a commitment to a release date; open an issue or pull request to discuss or claim an item.

## Contents

* [Most requested](#most-requested)
* [Expected soon after](#expected-soon-after)
* [Smaller irritations](#smaller-irritations)
* [Plugin integration](#plugin-integration)
* [Done](#done)

## Most requested

### 1. A native gRPC endpoint

**Today:** the API follows Google's API Improvement Proposals in the gRPC HTTP/JSON transcoding style, and `/v1/restapi.proto` describes every resource with `google.api.http` bindings. The API itself speaks only HTTP/JSON, so `grpcurl` or a generated gRPC client cannot call it directly. A gateway such as Envoy (`grpc_json_transcoder`) or grpc-gateway has to sit in front of it.

**Direction:** ship and test a working Envoy configuration in `contrib/`, and state plainly in the documentation that the proto is for gateways and code generation. A native gRPC server would need a long-running process outside PHP-FPM, so it is a later step if users ask for it.

### 2. Push notifications: webhooks or event streams

**Today:** clients learn about changes by polling, for example `GET /v1/devices?filter=status = 1`. `ETag` and `If-None-Match` make polling cheap, but "tell me when a device goes down" is the first thing a monitoring integration wants.

**Direction:** webhook subscriptions (`/v1/subscriptions`), signed with HMAC and delivered from the poller with retries, for device status changes, threshold breaches (thold) and operation completion. A `text/event-stream` watch endpoint may follow.

### 3. Changes to more of Cacti

**Today:** devices, sites, trees, tree items, graphs and API keys can be changed (see [Making changes](README.md#making-changes)).

**Direction, in order:**
* adding and removing graph templates and data queries on a device;
* data sources;
* device templates;
* aggregate graphs;
* users and user groups;
* for plugins: threshold create and acknowledge (thold) and maintenance windows (maint). These depend on [plugin writes](#plugin-integration).

### 4. Batch calls

**Today:** onboarding 500 devices takes 500 `POST` requests, each charged against the rate limit, with no all-or-nothing option.

**Direction:** `:batchGet`, `:batchCreate`, `:batchUpdate` and `:batchDelete` ([AIP-231](https://google.aip.dev/231) to [AIP-235](https://google.aip.dev/235)) on the writable collections. Large batches run as long-running operations, and one rate-limit charge is scaled by the batch size.

### 5. Graph data for many graphs at once

**Today:** `/graphs/{id}:export` returns one graph per request.

**Direction:**
* a batch export, for example the latest value of a list of graphs in one call;
* an optional Prometheus `/metrics` endpoint for the most recent poller values, protected by an API key.

## Expected soon after

| # | Gap | Direction |
|---|---|---|
| 6 | Related objects cannot be returned with the main one: a device with its graphs and site name takes several calls. | An `expand` parameter for selected parents and children, bounded by the page size and the rate-limit cost. |
| 7 | No official client libraries. OpenAPI 3.1 and the proto allow generated clients, but no generator has been tested. | A small Python client, tested generators for Go and TypeScript, and a Postman or Bruno collection in `contrib/`. |
| 8 | API keys are the only way to sign in: no OAuth2/OIDC sign-in, and no dedicated service accounts (keys created from the CLI still belong to a user). | Service-account users, then OAuth2 client credentials for single-sign-on environments. |
| 9 | The audit trail of changes is only in `cacti.log` (`RESTAPI event=write ...`). | A read-only `/v1/auditEvents` collection, or publishing changes through the audit plugin when it is installed. |
| 10 | Only `:reindex` and `:poll` run as long-running operations. | Bulk graph creation, re-applying device templates and batch calls. |
| 11 | Changes have not been tested on installations with remote data collectors. They go through Cacti's own save functions, which handle remote poller sync, but this is not yet proven. | An integration test with a main and a remote poller. |
| 12 | No written promise about versioning or deprecation. | A short policy: what `v1` guarantees, how members are deprecated (`x-deprecated`, a `Deprecation` header), and how long `v1` lives after a `v2`. |

## Smaller irritations

* Columns named `name` are published as `displayName`, because [AIP-122](https://google.aip.dev/122) reserves `name` for the resource name. This is correct, but surprises people. Document it more visibly in the Column Reference.
* The secret-name filter can reject legitimate columns such as `token_count` or `*_username`. Give it an explicit, reviewed allowlist.
* The README is a reference, not a walkthrough. Add a ten-minute quick start: create a key, list devices, filter, page, render a graph, make a change safely.

## Plugin integration

Publishing **read-only** plugin data is easy. It needs one hook and a description of the data, usually 30 to 80 lines of PHP (see [docs/PLUGIN_DEVELOPERS.md](docs/PLUGIN_DEVELOPERS.md) and [examples/restapiexample](examples/restapiexample/setup.php)). restapi supplies:
* the URLs;
* permissions;
* filtering, sorting and paging;
* the OpenAPI document, proto and column reference;
* rate limits and secret scrubbing.

Twenty-seven plugins need nothing at all because restapi ships their definitions. Plugin authors will still run into the following:

1. **Plugins cannot publish writes or custom methods.** A plugin cannot offer "acknowledge threshold" or "create maintenance window". This is the largest gap. **Direction:** contract version 2 of the plugin descriptor lets a resource declare `create`, `update`, `delete` and custom methods backed by handler functions, through the same pipeline as core writes. Plugins then get these for free:
   * etag guards, retry keys and long-running operations;
   * logging, and the REST API Edit permission;
   * OpenAPI and proto documentation.
2. **Re-approval after upgrades.** A plugin upgrade that changes a resource's SQL, permissions or types hides it until an administrator approves it again. This is deliberate, but it produces "my endpoint vanished" reports. **Direction:** list resources awaiting re-approval on the Status card and in the Cacti log, and tell administrators what changed.
3. **SQL restrictions:**
   * no subqueries, `UNION` or comma joins;
   * tables must be recorded by `api_plugin_db_table_create()`, so plugins that create tables with raw SQL fail validation;
   * only an allowlist of core tables can be joined.

   Handler resources are the escape hatch, but the handler then has to get permissions right itself. **Direction:** let an administrator approve unregistered tables explicitly, and widen the core table allowlist where the data is not sensitive.
4. **Naming surprises:** snake_case becomes lowerCamelCase, `name` becomes `displayName`, and the secret filter can reject legitimate fields. **Direction:** print the published names in `--validate` output.
5. **Testing needs a full Cacti install.** **Direction:** a stand-alone validator (`php cli/restapi.php --validate-file=<descriptor.php>`) that plugin CI can run without a database.

## Done

Items move here, with the release that delivered them, when they ship.

* 1.3.0: create, update and delete for devices, sites, trees, tree items, graphs and API keys; long-running operations, retry keys and update guards; downloadable keys.
