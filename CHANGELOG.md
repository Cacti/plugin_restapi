# Changelog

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
