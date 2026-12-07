# GitHub Copilot Instructions

## Priority Guidelines

When generating code for this repository:

1. **Version Compatibility**: This is a Cacti plugin (`restapi`, version 1.2.x) targeting Cacti 1.2.32 and later
2. **Context Files**: Prioritize patterns and standards defined in this file and `.github/instructions/*.instructions.md`
3. **Codebase Patterns**: When context files don't provide specific guidance, scan the codebase for established patterns
4. **Architectural Consistency**: The API is **read-only**. Only `GET` (and `HEAD`/`OPTIONS`) are served; never add `POST`, `PUT`, `PATCH` or `DELETE` handlers
5. **Code Quality**: Prioritize security, maintainability, and compatibility in all generated code

## Technology Stack

### Core Technologies
- **PHP**: Minimum PHP 8.1 (CI lints 8.1 and runs the integration matrix on 8.2 through 8.6)
- **Platform**: Cacti Plugin Architecture (Cacti 1.2.32+)
- **Database**: MySQL/MariaDB with InnoDB engine, accessed only through Cacti's `db_*` functions
- **API description**: OpenAPI 3.1, generated at runtime by `includes/openapi.php`
- **Documentation UI**: RapiDoc, vendored into `assets/rapidoc/` from `package.json` with **pnpm** (never npm)

### Key Dependencies
- Cacti core framework (`api_plugin_*`, `db_*`, `get_allowed_*`, `rrdtool_function_xport()`)
- No Composer dependencies. Do **not** add a `composer.json`; tests run on Cacti's own vendor tree through the shared plugin harness

## Project Structure

```
restapi/                    # Repository root (install to plugins/restapi/ in Cacti)
├── api.php                 # API front controller (stateless; no Cacti session)
├── restapi.php             # The "API" top tab and its sub-tabs (docs, columns, export, keys, admin)
├── docs.php, restapi_keys.php, restapi_admin.php  # 301 redirect stubs to restapi.php tabs
├── cli/restapi.php         # Key management, validation and the resource catalogue (CLI only)
├── config.php.dist         # Template for the plugin's config.php (holds the key pepper)
├── manifest.json           # Tombstones / expected / whitelist for upgrade pruning
├── includes/
│   ├── acl.php             # Per-user row permissions (devices, graphs, trees, templates)
│   ├── builtin.php         # First-class support for other Cacti plugins
│   ├── plugins/*.php       # One resource definition file per supported plugin
│   ├── database.php        # Table definitions, reconciliation and db_fetch helpers
│   ├── dispatch.php        # Request handlers that terminate the request (never return)
│   ├── export.php          # graph_xport-compatible JSON export and column selection
│   ├── functions.php       # Configuration, keys, auditing and shared helpers
│   ├── manifest.php        # restapi_prune_files() for upgrades
│   ├── openapi.php         # OpenAPI 3.1 document generation
│   ├── query.php           # Filtering, sorting, field selection and paging
│   ├── ratelimit.php       # Per-user and system-wide token buckets
│   ├── registry.php        # Core resources and the plugin registration hook
│   ├── response.php        # JSON responses, errors and the sensitive-field scrubber
│   ├── router.php          # Path matching
│   └── page_*.php, ui.php  # Console page renderers
├── docs/                   # PLUGIN_DEVELOPERS.md and RESOURCES.md
├── contrib/                # Apache and nginx rewrite examples for short /api paths
├── locales/                # gettext template (po/cacti.pot) and build_gettext.sh
├── tests/                  # Pest tests, PHPStan config and CI gate scripts (pruned on upgrade)
├── setup.php               # Install/uninstall/upgrade and hook implementations
├── INFO                    # Plugin metadata (name, version, compat)
├── README.md               # Feature overview, installation and usage
└── CHANGELOG.md            # Version history
```

## Naming Conventions

### Function Names
- Plugin lifecycle functions use Cacti's required names: `plugin_restapi_install()`, `plugin_restapi_uninstall()`, `plugin_restapi_version()`, `plugin_restapi_check_config()`, `plugin_restapi_upgrade()`
- Every other function MUST be prefixed with `restapi_`, including hook callbacks (`restapi_config_settings()`, `restapi_show_tab()`, `restapi_poller_bottom()`)
- Built-in plugin definitions are named `restapi_builtin_<plugin>()` and live in `includes/plugins/<plugin>.php`

### Database Tables
All tables MUST be prefixed with `plugin_restapi_`:

```
plugin_restapi_keys
plugin_restapi_usage
plugin_restapi_buckets
plugin_restapi_user_limits
plugin_restapi_plugin_resources
```

### Classes and Variables
- Classes are prefixed `RestApi` (`RestApiError`, `RestApiContext`, `RestApiNullSession`)
- Use snake_case for variables: `$user_id`, `$per_page`, `$allowed_hosts`
- Settings and `read_config_option()` names are prefixed `restapi_`

## Code Style (Cacti PSR)

The style is Cacti core's `.php-cs-fixer.php`. CI runs it in `--dry-run` mode against the plugin, so run it locally before pushing:

```sh
php-cs-fixer fix --config=/path/to/cacti/.php-cs-fixer.php --path-mode=override --using-cache=no .
```

Key points the fixer enforces:
- Tabs for indentation; opening braces on the same line
- Single-quoted strings unless interpolation is needed
- `//` line comments rather than `#`
- Short array syntax `[]`
- Aligned `=` and `=>` in consecutive assignments and arrays
- Strict `in_array()`/comparison where the fixer can prove it

Multi-line SQL clauses are indented one tab deeper than the statement holding the query. `tests/bin/check-sql-indent.php` enforces this:

```php
$rows = db_fetch_assoc_prepared('SELECT id, description
	FROM host
	WHERE disabled = ?
	ORDER BY description',
	['']);
```

## Static Analysis and Typing

- **PHPStan level 8 must pass.** Configuration is `tests/phpstan.neon`; it scans Cacti's `include/` and `lib/` for symbols:

  ```sh
  cd /path/to/cacti && CACTI_ROOT=$PWD phpstan analyse -c plugins/restapi/tests/phpstan.neon
  ```

- **Every function, method and closure has typed parameters and a typed return value**, and every named function and method has a PHPDoc block (description, `@param` for each parameter, `@return`). `tests/bin/check-signatures.php` enforces this in CI. Use `mixed` only for values that genuinely carry any type (for example a hook argument chained through other plugins).
- Functions that always end the request return `never` and belong in `includes/dispatch.php`.
- Cacti's `db_fetch_assoc*()`/`db_fetch_row*()` return `false` on error. Wrap results with `restapi_rows()`/`restapi_row()` instead of casting with `(array)`, which turns `false` into `[false]`.
- When a Cacti core PHPDoc is wrong, prefer a narrow inline `/** @var ... */` or a single `// @phpstan-ignore <identifier>` with a comment explaining why. Never add broad baseline entries.

## File Headers

ALL PHP files MUST include the standard GPL v2 license header:

```php
<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/
```

## Security Standards

### Sensitive Data
- Resources declare an explicit `fields` allow-list. Never expose `SELECT *`.
- Credential-like columns (SNMP communities, passwords, passphrases, tokens, secrets, keys) match `RESTAPI_DENY_PATTERN` (`includes/functions.php`). Resource validation rejects them, and `includes/response.php` scrubs any that slip through. That scrubber is a last line of defence; do not add sensitive columns to a resource in the first place.
- API keys are stored only as peppered hashes. The pepper lives in the plugin's `config.php`, generated from `config.php.dist`, which is whitelisted in `manifest.json` and must never be committed or overwritten.
- Never log or echo a key, a pepper or a credential value.

### Authorization
- Every resource carries one or more `realm` files; the caller must hold one of them.
- Row-level permissions go through `includes/acl.php` (`restapi_acl_*`), which defers to Cacti's `get_allowed_*()` and graph policy functions. A new resource over devices, graphs, trees or templates MUST apply the matching ACL.

### SQL
**ALWAYS use prepared statements.** Field names, sort columns and filter operators come from the resource's allow-list, never from the request:

```php
// CORRECT
$row = restapi_row(db_fetch_row_prepared('SELECT id, description FROM host WHERE id = ?', [$id]));

// WRONG
$row = db_fetch_row("SELECT * FROM host WHERE id = $id");
```

### Rate Limiting
Every authenticated request passes through both the per-user bucket and the system-wide bucket in `includes/ratelimit.php`. Do not add code paths that bypass `restapi_dispatch()`.

## Plugin Participation

Other plugins expose data in one of two ways (see `docs/PLUGIN_DEVELOPERS.md`):

1. **Registration hook**: the plugin implements the `restapi_resources` hook (see `examples/restapiexample/`).
2. **Built-in definition**: restapi ships `includes/plugins/<plugin>.php`, used only when that plugin is installed and enabled and the `restapi_builtin_plugins` setting is on.

Both are validated by `restapi_validate_plugin_resource()` in `includes/registry.php`. Keep `docs/RESOURCES.md` current when you add or change a resource; it documents the columns available per view.

## Database Operations

- Tables are defined in `includes/database.php` and created or reconciled with `api_plugin_db_table_create()`/`db_update_table()`. The same definitions run on install and upgrade.
- Upgrades run from `restapi_check_upgrade()` in `setup.php`, which also calls `restapi_prune_files()`.

## Internationalization

- ALL user-facing strings use `__()`/`__esc()` with the `'restapi'` text domain: `__('API Keys', 'restapi')`.
- The tab label is **API**, never "REST API" or "Rest API".
- API response bodies (JSON error messages) are not translated, so clients can rely on them.
- The plugin ships catalogs for every Cacti locale: `locales/po/<locale>.po`, compiled to `locales/LC_MESSAGES/<locale>.mo`, which Cacti loads for the `restapi` domain. They were seeded by machine translation and are refined in Weblate.
- When strings change, run `locales/build_gettext.sh`. It regenerates `cacti.pot`, merges it into every `.po` (`msgmerge`) and rebuilds the `.mo` files; commit all three. Do not hand-edit existing translations in a feature PR, because Weblate owns their wording. CI runs `tests/bin/check-i18n-pot.php` against the base branch, and the i18n workflow validates any changed `.po` with `msgfmt -c`, msgcheck and `audit_po.py`.

## Testing

- Tests use **Pest** through Cacti's shared plugin harness and run from the Cacti root:

  ```sh
  cd /path/to/cacti && CACTI_ROOT=$PWD "$CACTI_PEST_BIN" --configuration=plugins/restapi/phpunit.xml
  ```

- `tests/bootstrap-unit.php` stubs Cacti's database and auth functions; there is no live database in unit tests. Each test file calls `beforeEach(function (): void { restapi_test_reset(); });`.
- Pull requests must cover **100% of changed lines** (`tests/bin/patch-coverage.php`). Code that only runs inside a live request (`includes/dispatch.php`, the `page_*.php` renderers and the entry points) is allow-listed there and exercised by the API smoke test in the workflow.

## Best Practices

1. **Read-only, always.** No write endpoints, no side effects beyond usage accounting and rate-limit state.
2. **Consistency over innovation.** Match existing patterns and the `restapi_` prefix.
3. **Security first.** Allow-list fields, apply the ACL, use prepared statements.
4. **Cacti integration.** Use Cacti's APIs and settings rather than reimplementing them.
5. **Stable contracts.** The OpenAPI document is generated from the resource definitions, so changing a definition changes the public contract. Note any such change in `CHANGELOG.md`.

## Version Control

- Document changes in `CHANGELOG.md` and keep `INFO` in step with releases.
- Use descriptive commit messages and reference issue numbers when applicable.

## CI & Dependency Baselines

- `.github/workflows/plugin-ci-workflow.yml` is the single CI workflow. Its jobs:
  - **PHP 8.1 lint.**
  - **Code standards:** core php-cs-fixer, PHPStan level 8, `check-signatures.php`, `check-sql-indent.php`.
  - **Vendored RapiDoc check.**
  - **Integration matrix** (PHP 8.2 to 8.6): manifest validation, Cacti install, plugin install, i18n template check, Pest with patch coverage, an HTTP smoke test of the API, a poller run, and a Cacti log scan for `FATAL`, `ERROR` and `WARNING` entries.
- Do not commit a `composer.json` or `composer.lock`. The shared CI action installs Pest into Cacti's own vendor tree.
- GitHub Actions are pinned by full commit SHA with the version in a trailing comment; Dependabot keeps them current.
- Use **pnpm** for the RapiDoc assets (`pnpm install --frozen-lockfile && pnpm run vendor`).
- Prefer Cacti's `cacti_sizeof()`/`cacti_count()` wrappers over the raw `count()`/`sizeof()` builtins in new or edited code.

## Security & Quality Conventions

These conventions apply across the Cacti plugin fleet:

- **No hardcoded third-party hosts.** Expose any external URL as a setting with secure defaults.
- **Prepared statements over `db_qstr()`.** Build dynamic `WHERE` clauses with the `$sql_where`/`$sql_params` pattern.
- **Use `html_escape_request_var()`** rather than `html_escape(get_request_var(...))`.
- **Harden `unserialize()`.** Always pass `['allowed_classes' => false]`.
- **i18n text domain.** Every `__()`/`__esc()` call includes `'restapi'` as the final argument.
- **Plugin table-creation API.** Use `api_plugin_db_table_create()`/`api_plugin_db_add_column()` instead of raw DDL.

## File manifest & upgrade pruning

The root `manifest.json` holds three arrays:
- **`tombstones`:** paths older versions shipped that have since moved or been removed.
- **`expected`:** the top-level files and directories that ship today; directories end with `/`.
- **`whitelist`:** paths holding user data that must never be touched. This includes `config.php`.

CI runs `tests/bin/validate-manifest.php`, which fails on any drift between `expected` and the real top-level tree.

On upgrade, `restapi_prune_files()`:
- Deletes the tombstoned paths, the dev-only `tests/` tree and `phpunit.xml`.
- Leaves the `whitelist` paths, `.git*` and `.md*` alone.
- Logs, without removing, any top-level entry the manifest does not account for.
- Refuses any path that resolves outside the plugin directory.
- Skips pruning entirely when the plugin directory is a Git checkout, so a developer's working tree is never pruned.

When you move or delete a shipped file, add its old path to `tombstones` and update `expected` in the same change.
