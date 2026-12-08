# Publishing Plugin Data Through the REST API

Any Cacti plugin can publish **read-only** resources through the REST API plugin (`restapi`) without changing it. (Changes through the API cover core Cacti objects only; a plugin's collections answer `POST`, `PATCH` and `DELETE` with `405`.) Your plugin describes its data; `restapi` decides the URL, applies Cacti permissions, validates and executes queries, writes the OpenAPI document and help pages, enforces rate limits, and filters the output.

A complete, working example is in [`examples/restapiexample`](../examples/restapiexample/setup.php).

## Contents

* [How it works](#how-it-works)
* [Step 1: register the hook](#step-1-register-the-hook)
* [Step 2: describe your resources](#step-2-describe-your-resources)
* [Resource keys](#resource-keys)
* [Field keys](#field-keys)
* [Permissions](#permissions)
* [Handler resources](#handler-resources)
* [What restapi enforces](#what-restapi-enforces)
* [Approval workflow](#approval-workflow)
* [How it appears to API users](#how-it-appears-to-api-users)
* [Testing your resources](#testing-your-resources)
* [Checklist](#checklist)
* [Versioning](#versioning)

## How it works

```
your plugin                         restapi
-----------                         -------
setup.php registers the             on each request: api_plugin_hook_function('restapi_resources', [])
'restapi_resources' hook   ───────▶ validates every definition, fingerprints it,
returns a description                records it in plugin_restapi_plugin_resources,
of its resources                    serves it only once an administrator approves it
```

* If `restapi` is not installed, your hook is never called. It costs nothing and needs no `function_exists()` checks.
* If your plugin is disabled, Cacti does not call its hooks, so its resources disappear from the API and the documentation immediately.
* Your resources are served under `/v1/plugins/<your plugin>/<resource>`. A plugin cannot replace a core path or another plugin's path.

### Built-in definitions

Many Cacti plugins (thold, syslog, monitor, hmib, mactrack, weathermap and more, see the README) do not need to do anything: `restapi` ships definitions for them in [`includes/plugins/<plugin>.php`](../includes/plugins/). Each file holds one function, `restapi_builtin_<plugin>()`, returning the same descriptor your hook would return. Built-in definitions:

* are served as soon as the plugin is enabled, without approval, and can be hidden by an administrator under **API > Plugin Resources**;
* pass the same validator as hook resources, except that their tables need not be recorded in `plugin_db_changes`;
* are checked against the live schema on every request. Missing tables disable the resource and missing columns are dropped, so they keep working across plugin versions;
* may set a plugin level `connection` (`syslog` or `flowview`) to run on that plugin's own database connection.

If your plugin publishes a resource with the same name through the hook, **your definition wins** once it is approved. Use that to take over from the built-in definition when your schema changes, or send a pull request updating `includes/plugins/<plugin>.php`. To add built-in support for another plugin, add a file there; `tests/Unit/BuiltinTest.php` validates every file automatically.

## Step 1: register the hook

In your install routine (and in your upgrade routine, so existing installs pick it up):

```php
api_plugin_register_hook('myplugin', 'restapi_resources', 'myplugin_restapi_resources', 'setup.php');
```

Data should be protected by one of your plugin's realms, which you probably register already:

```php
api_plugin_register_realm('myplugin', 'myplugin.php', __('View My Plugin', 'myplugin'), 1);
```

## Step 2: describe your resources

The hook receives an array keyed by plugin name. Add your own entry and return the array:

```php
function myplugin_restapi_resources($data) {
	$data['myplugin'] = [
		'contract'  => 1,                 // required, see Versioning
		'tag'       => 'My Plugin',       // heading in the documentation
		'realm'     => 'myplugin.php',    // default realm for every resource below
		'resources' => [
			'ups' => [
				'title'       => 'UPS Units',
				'description' => 'UPS units monitored by My Plugin.',
				'from'        => 'myplugin_ups AS u
					LEFT JOIN host AS h
					ON h.id = u.host_id',
				'id'          => 'u.id',
				'acl'         => ['device' => 'u.host_id'],
				'fields'      => [
					'id'        => ['sql' => 'u.id',        'type' => 'int',      'description' => 'UPS id.'],
					'name'      => ['sql' => 'u.name',      'type' => 'string',   'description' => 'Name.', 'search' => true],
					'host_id'   => ['sql' => 'u.host_id',   'type' => 'int',      'description' => 'Device id.', 'link' => 'devices'],
					'device'    => ['sql' => 'h.description', 'type' => 'string', 'description' => 'Device description.'],
					'load_pct'  => ['sql' => 'u.load_percent', 'type' => 'float', 'description' => 'Load in percent.'],
					'on_battery'=> ['sql' => "u.status LIKE '%ONBATT%'", 'type' => 'bool', 'description' => 'True while on battery.'],
					'updated'   => ['sql' => 'u.last_updated', 'type' => 'datetime', 'description' => 'Last poll.'],
				],
				'default_fields' => ['id', 'name', 'host_id', 'load_pct', 'on_battery'],
				'default_sort'   => 'name',
			],
		],
	];

	return $data;
}
```

The resource above is served at `GET /v1/plugins/myplugin/ups` (List) and `GET /v1/plugins/myplugin/ups/{id}` (Get). `readMask`, AIP-160 `filter`, `orderBy` and page tokens work exactly as they do for core resources, and every row carries its resource name, such as `plugins/myplugin/ups/4`.

Define fields with snake_case names, as your columns are (`battery_charge`). The API writes each one under its lowerCamelCase JSON name (`batteryCharge`), as the proto3 JSON mapping does, and accepts either spelling in `filter`, `orderBy` and `readMask`.

AIP-122 reserves `name` for that resource name, so a field you call `name` (as above) is published as `display_name` (`displayName` in JSON), including in `default_fields`, `default_sort` and the column reference. Your SQL and handler rows keep using `name`.

## Resource keys

| Key | Required | Meaning |
|---|---|---|
| `title` | no | Display name. Defaults to the resource name in title case. |
| `description` | no | Shown in the OpenAPI document and the Column Reference. |
| `realm` | **yes** (here or at plugin level) | Realm file name, or a list of names (*any of*). The caller must hold one of them. Core files such as `host.php` and other plugins' files are allowed. |
| `from` | yes, unless `handler` | Table expression: one table plus explicit `JOIN`s, with aliases. Each table must be created by your plugin (recorded in `plugin_db_changes` by `api_plugin_db_table_create()`) or be one of: `host`, `sites`, `host_template`, `graph_local`, `graph_templates`, `graph_templates_graph`, `graph_tree`, `graph_tree_items`, `data_local`, `data_template`, `data_template_data`, `poller`. |
| `id` | yes, unless `handler` | Column holding the item id, for example `u.id`. |
| `where` | no | Static condition always applied, for example `u.deleted = ''`. |
| `acl` | recommended | Row permissions, see [Permissions](#permissions). |
| `acl_callback` | no | Name of a function `fn(int $user_id): string` returning extra SQL to AND in. Return `'1 = 0'` to show nothing. |
| `fields` | **yes** | Published columns, see [Field keys](#field-keys). An `id` field is required unless `item` is `false`. |
| `item` | no | Set to `false` for tables with several rows per object and no single integer key (per device processes, interfaces, ...). The collection and its parent's child path are served, but there is no Get method (`/{id}`) and rows carry no resource `name`. |
| `key` | no | Extra plain column references (`['t.name']`) appended to `ORDER BY` after `id` so paging is stable when `id` is not unique. |
| `default_fields` | no | Fields returned when the request has no `fields` parameter. Defaults to all fields. |
| `default_sort` | no | Default `orderBy`: `"time desc, host"`, or a comma list with a `-` prefix for descending (`-time,host`). Defaults to `id`. |
| `children` | no | Related collections: `'readings' => ['resource' => 'upsReadings', 'field' => 'ups_id']` serves `/plugins/myplugin/ups/{id}/readings`, and each reading through its parent at `/plugins/myplugin/ups/{id}/readings/{reading}`. The child must be one of your own resources. |
| `cost` | no | Rate limit tokens per request (1 to 50, default 1). Use more for expensive queries. |
| `handler` | no | Name of a function that returns the rows, instead of `from`. See [Handler resources](#handler-resources). |
| `schema` | no | OpenAPI schema name. Defaults to `<Plugin>.<Resource>`. |

## Field keys

| Key | Meaning |
|---|---|
| `sql` | SQL expression (column, `CASE`, comparison or function). Required unless the resource uses a `handler`. |
| `type` | `int`, `float`, `string`, `bool` or `datetime`. Output is cast to it: `bool` from `1`/`on`, and `datetime` as ISO 8601 with zero dates becoming `null`. |
| `description` | Shown in the documentation and the Column Reference. |
| `ops` | Filter operators allowed; they map to AIP-160 comparators: `eq` or `in` to `=`, `ne` to `!=`, `gt gte lt lte` to `> >= < <=`, and `like` to `=` with `*` wildcards and to `:` (substring). Every filterable field also accepts `:*` (has a value). Default by type: int `eq ne in gt gte lt lte`; float `eq gt gte lt lte`; string `eq ne in like`; bool `eq`; datetime `gt gte lt lte`. Use `[]` to make a field unfilterable (do this for free text such as notes). |
| `sort` | Set `false` to forbid ordering on the field (`orderBy`). |
| `search` | `true` to include the field in free text matching: a bare word in `filter`, such as `filter=core`. |
| `enum` | Documented list of possible values. |
| `link` | Core resource the value refers to (`devices`, `sites`, `graphs`, ...), for documentation. |
| `realm` | Extra realm(s) needed to see this field. Callers without it get `400 Unknown field`. |

Field names must match `^[a-z][a-zA-Z0-9_]*$`.

## Permissions

There are three layers, each tested on every request:

1. **Resource realm** (`realm`). Callers without it get `404`, and the resource is missing from their documentation.
2. **Row permissions** (`acl`). Give the column holding each kind of id, and restapi ANDs in the same policy SQL Cacti uses for its own pages:

   | `acl` key | Rows visible when |
   |---|---|
   | `device` | the device is permitted (graph, device and template policies, *hide disabled devices*) |
   | `graph` | the graph is permitted |
   | `tree` | the tree is permitted |
   | `site` | the site holds a permitted device (or the user has full device access) |

   Add `'<type>_allow_zero' => true` when `0` means "not tied to an object" and those rows should stay visible, for example `['device' => 'u.host_id', 'device_allow_zero' => true]`.
3. **Field realm** (`realm` on a field), for sensitive-but-not-secret details.

If your data is not tied to Cacti objects, the resource realm alone controls access. Use `acl_callback` for anything custom.

## Handler resources

When rows don't come from one query (rollups, data from files, computed values), give a `handler` instead of `from`/`id`:

```php
'summary' => [
	'handler' => 'myplugin_restapi_summary',
	'cost'    => 3,
	'fields'  => [
		'id'       => ['type' => 'int'],
		'site'     => ['type' => 'string', 'search' => true],
		'units'    => ['type' => 'int'],
		'min_load' => ['type' => 'float'],
	],
],
```

```php
function myplugin_restapi_summary(RestApiContext $ctx): array {
	return db_fetch_assoc_prepared('SELECT h.site_id AS id, s.name AS site,
		COUNT(*) AS units,
		MIN(u.load_percent) AS min_load
		FROM myplugin_ups AS u
		INNER JOIN host AS h
		ON h.id = u.host_id
		LEFT JOIN sites AS s
		ON s.id = h.site_id
		WHERE ' . $ctx->aclWhere('u.host_id') . '
		GROUP BY h.site_id, s.name',
		$ctx->aclParams());
}
```

`RestApiContext` is read-only:

| Method | Returns |
|---|---|
| `userId()` | The caller's Cacti user id |
| `resourceName()` | Your resource name |
| `aclWhere($device_col, $site_col, $graph_col, $tree_col)` | SQL limiting rows to what the caller may see (pass `''` to skip a type) |
| `aclParams()` | Parameters for `aclWhere()` (currently always empty; merge it anyway) |
| `filters()` | Conditions every returned row must meet, as `[field, op, values]` with op `eq ne gt gte lt lte like`: the parent id of a nested collection, the id of a Get, and the comparisons joined by `AND` at the top of the filter. Push them into SQL if you want; restapi applies the whole filter afterwards anyway |
| `search()` | The free text term when the filter has exactly one at the top level, else `''` |

Return an array of associative arrays. restapi then casts every value to its declared type, keeps only declared fields, and applies the filter, order and page to the rows you return, so a handler only has to get permissions right. Handlers never see the raw request.

## What restapi enforces

Every definition is validated whenever the registry is built. **Any error rejects the whole resource**; the reason is shown under **API > Plugin Resources**, logged, and printed by `cli/restapi.php --validate`.

* The resource name is a lowerCamelCase collection id ([AIP-122](https://google.aip.dev/122)) matching `^[a-z][a-zA-Z0-9]{0,63}$`, such as `upsReadings`. A kebab-case name from an older definition (`ups-readings`) is converted to camelCase, as are kebab-case `children` and `link` names. The descriptor declares `contract => 1`.
* Every realm resolves to a registered realm.
* Tables in `from` are owned by your plugin or on the allowed core list. Commas (implicit joins) are not allowed.
* `from`, `where` and every field's `sql` contain no `;`, comments, subqueries, `UNION`, DML or DDL keywords, `SLEEP`, `BENCHMARK`, file functions, `information_schema` or `mysql.` references.
* **No field name or SQL expression may match the sensitive pattern**: anything like *password, passphrase, secret, community, priv_, token, cookie, salt, credential, api_key, dbuser, dbpass, dbhost, dbssl, engine_id, snmp_context, snmp_username, auth_proto* or `*_username`. Leave those columns out of `fields`; they can never be published, even renamed.
* `id`, `acl.*` and similar references are plain column references.
* Operators are known, types are valid, and handler and callback functions exist.

When serving:

* Clients cannot inject SQL. The filter is parsed into a tree, its fields and comparators are checked against your definition, and values are bound parameters. Fields, order keys and filter size are all checked before any SQL is built.
* Only `GET`, `HEAD` and `OPTIONS` reach your resources. There is no way to declare a write.
* Responses pass through a scrubber that drops any member matching the sensitive pattern.
* Rate limits (user, then system) are charged with your `cost`.

## Approval workflow

New resources are **pending** until an administrator approves them under **API > Plugin Resources**. That page shows each resource's path, realm and complete field list.

restapi fingerprints the security-relevant parts of each definition: realms, `from`, `where`, `id`, `acl`, `acl_callback`, `handler`, and each field's SQL, type and realm. If an upgrade of your plugin changes any of them, the resource is hidden again until it is re-approved. Descriptions and titles can change freely.

Sites that trust their plugins can enable **Settings > REST API > Automatically Approve Plugin Resources**.

## How it appears to API users

* `GET /v1/` and `GET /v1/me` list your resources for callers who may use them.
* `GET /v1/resources/plugins/myplugin/ups` and **API > Column Reference** describe every field.
* `GET /v1/openapi.json` and the interactive documentation show them under your `tag`, marked with `x-cacti-plugin: myplugin`.
* Users can create keys scoped to your plugin only (`plugin:myplugin`).

## Testing your resources

```sh
php plugins/restapi/cli/restapi.php --validate
# APPROVED /plugins/myplugin/ups
# PENDING  /plugins/myplugin/summary
# INVALID  /plugins/myplugin/raw
#          - field "auth_pass" matches the sensitive name pattern and may not be published

KEY=$(php plugins/restapi/cli/restapi.php --create-key --user=admin --name=dev --days=1 --scopes=plugin:myplugin)
curl -g -H "Authorization: Bearer $KEY" "http://localhost/cacti/plugins/restapi/api.php/v1/plugins/myplugin/ups?pretty=1"
```

`--validate` exits non-zero when any resource is invalid, so it can gate your plugin's CI.

## Checklist

* [ ] Hook registered in install **and** upgrade.
* [ ] `contract => 1`.
* [ ] A realm on every resource.
* [ ] `acl` set when rows belong to devices, graphs, trees or sites.
* [ ] Only the columns you mean to publish are in `fields`, and no credentials.
* [ ] Free text fields have `'ops' => []`.
* [ ] Expensive resources have a higher `cost`.
* [ ] `--validate` reports no errors.

## Versioning

`contract` is the version of this definition format. restapi serves only the contract versions it knows (currently `1`) and reports others as invalid, so restapi and your plugin can be upgraded independently. Additive changes (new optional keys) keep contract `1`.
