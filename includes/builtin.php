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
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/**
 * Built-in support for well known Cacti plugins.
 *
 * Each file in includes/plugins/ describes the resources of one plugin in
 * the same format the restapi_resources hook uses. A built-in resource is
 * served when its plugin is installed and enabled, without any change to
 * that plugin. Definitions are checked against the live database schema on
 * every request: a resource whose tables are missing is skipped and fields
 * whose columns are missing are dropped, so older and newer plugin versions
 * keep working.
 */

/**
 * Database connections a built-in resource may name. The plugin's own
 * connect function is called and its connection global is used, so plugins
 * that keep their tables in a separate database (syslog, flowview) work.
 *
 * @return array<string,array{0:string,1:string}> name => [connect function, global]
 */
function restapi_builtin_connections(): array {
	return [
		'syslog'   => ['syslog_connect', 'syslog_cnn'],
		'flowview' => ['flowview_connect', 'flowview_cnn'],
	];
}

/**
 * Plugins with built-in support, keyed by plugin directory.
 *
 * @return array<string,string> plugin => definition file
 */
function restapi_builtin_catalog(): array {
	$out = [];

	foreach (glob(__DIR__ . '/plugins/*.php') ?: [] as $file) {
		$plugin = basename($file, '.php');

		if (preg_match('/^[a-z0-9_]{1,64}$/', $plugin) && $plugin !== 'index') {
			$out[$plugin] = $file;
		}
	}

	ksort($out);

	return $out;
}

/**
 * Raw descriptor of one built-in plugin, without any schema checks.
 *
 * @param string $plugin Plugin directory name.
 *
 * @return array<string,mixed>|null
 */
function restapi_builtin_descriptor(string $plugin): ?array {
	$catalog = restapi_builtin_catalog();

	if (!isset($catalog[$plugin])) {
		return null;
	}

	require_once($catalog[$plugin]);

	$function = 'restapi_builtin_' . $plugin;

	if (!function_exists($function)) {
		return null;
	}

	$descriptor = $function();

	return is_array($descriptor) ? $descriptor : null;
}

/**
 * Connection for a built-in resource, false for the Cacti database.
 *
 * @param string $name Connection name from restapi_builtin_connections().
 *
 * @return mixed
 */
function restapi_builtin_connection(string $name): mixed {
	global $config;

	static $cache = [];

	$known = restapi_builtin_connections();

	if ($name === '' || !isset($known[$name])) {
		return false;
	}

	if (!array_key_exists($name, $cache)) {
		[$function, $global] = $known[$name];

		$cache[$name] = false;
		$setup        = $config['base_path'] . '/plugins/' . $name . '/setup.php';

		if (!function_exists($function) && file_exists($setup)) {
			include_once($setup);
		}

		if (function_exists($function)) {
			ob_start();

			try {
				$function();
			} catch (Throwable $e) {
				cacti_log('WARNING: RESTAPI could not connect to the ' . $name . ' database: ' . $e->getMessage(), false, 'RESTAPI', POLLER_VERBOSITY_MEDIUM);
			}

			ob_end_clean();

			$cache[$name] = $GLOBALS[$global] ?? false;
		}
	}

	return $cache[$name];
}

/**
 * Connection a resource's queries must use, false for the Cacti database.
 *
 * @param array<string,mixed> $res Resource.
 *
 * @return mixed
 */
function restapi_resource_connection(array $res): mixed {
	if (empty($res['connection'])) {
		return false;
	}

	return restapi_builtin_connection((string) $res['connection']);
}

/**
 * Tables and their aliases used in a FROM clause.
 *
 * @param string $from FROM clause.
 *
 * @return array<string,string> alias => table
 */
function restapi_from_tables(string $from): array {
	preg_match_all('/(?:^|\bJOIN)\s+`?([a-zA-Z0-9_]+)`?(?:\s+(?:AS\s+)?`?([a-zA-Z0-9_]+)`?)?/i', ' ' . trim($from), $matches, PREG_SET_ORDER);

	$out = [];

	foreach ($matches as $m) {
		$alias = $m[2] ?? '';

		if ($alias === '' || in_array(strtoupper($alias), ['ON', 'LEFT', 'RIGHT', 'INNER', 'JOIN', 'USING', 'WHERE'], true)) {
			$alias = $m[1];
		}

		$out[$alias] = $m[1];
	}

	return $out;
}

/**
 * Column references (alias.column) in an SQL expression.
 *
 * @param string $sql Expression.
 *
 * @return array<int,array{0:string,1:string}> [alias, column]
 */
function restapi_sql_column_refs(string $sql): array {
	$sql = preg_replace("/'(?:[^'\\\\]|\\\\.)*'/", "''", $sql);

	preg_match_all('/\b([a-zA-Z_][a-zA-Z0-9_]*)\.`?([a-zA-Z_][a-zA-Z0-9_]*)`?/', (string) $sql, $matches, PREG_SET_ORDER);

	$out = [];

	foreach ($matches as $m) {
		$out[] = [$m[1], $m[2]];
	}

	return $out;
}

/**
 * Columns of the given tables, read with one query per connection.
 *
 * @param array<string> $tables Table names.
 * @param string        $cname  Connection name ('' for Cacti).
 *
 * @return array<string,array<string,bool>> table => [column => true]
 */
function restapi_builtin_schema(array $tables, string $cname): array {
	static $cache = [];

	$missing = array_values(array_diff(array_unique($tables), array_keys($cache[$cname] ?? [])));

	if (cacti_sizeof($missing)) {
		$cnn  = restapi_builtin_connection($cname);
		$rows = restapi_rows(db_fetch_assoc_prepared('SELECT TABLE_NAME AS t, COLUMN_NAME AS c
			FROM information_schema.COLUMNS
			WHERE TABLE_SCHEMA = DATABASE()
			AND TABLE_NAME IN (' . implode(', ', array_fill(0, count($missing), '?')) . ')',
			$missing, true, $cnn));

		foreach ($missing as $table) {
			$cache[$cname][$table] = [];
		}

		foreach ((array) $rows as $row) {
			$cache[$cname][$row['t']][$row['c']] = true;
		}
	}

	return array_intersect_key($cache[$cname] ?? [], array_flip($tables));
}

/**
 * Fit a built-in resource to the installed schema.
 *
 * @param array<string,mixed>              $res    Resource definition.
 * @param array<string,array<string,bool>> $schema table => columns (empty array when the table is missing).
 *
 * @return array{0:array<string,mixed>|null,1:string} [resource or null, reason when unavailable]
 */
function restapi_builtin_fit(array $res, array $schema): array {
	$aliases = restapi_from_tables((string) ($res['from'] ?? ''));

	foreach ($aliases as $table) {
		if (empty($schema[$table])) {
			return [null, 'table ' . $table . ' not found'];
		}
	}

	$known = function (string $sql) use ($aliases, $schema): bool {
		foreach (restapi_sql_column_refs($sql) as [$alias, $column]) {
			if (isset($aliases[$alias]) && empty($schema[$aliases[$alias]][$column])) {
				return false;
			}
		}

		return true;
	};

	foreach (['where', 'id'] as $part) {
		if (!empty($res[$part]) && !$known((string) $res[$part])) {
			return [null, 'the installed version lacks a column used by ' . $part];
		}
	}

	foreach ((array) ($res['acl'] ?? []) as $sql) {
		if (!$known((string) $sql)) {
			return [null, 'the installed version lacks a column used for permissions'];
		}
	}

	$dropped = [];

	foreach ($res['fields'] as $name => $field) {
		if (!$known((string) ($field['sql'] ?? ''))) {
			$dropped[] = $name;

			unset($res['fields'][$name]);
		}
	}

	if (!isset($res['fields']['id']) && ($res['item'] ?? true) !== false) {
		return [null, 'the installed version lacks the id column'];
	}

	if (!cacti_sizeof($res['fields'])) {
		return [null, 'no known columns'];
	}

	if (!empty($res['default_fields'])) {
		$res['default_fields'] = array_values(array_intersect($res['default_fields'], array_keys($res['fields'])));
	}

	if (!empty($res['default_sort']) && !isset($res['fields'][ltrim(explode(',', $res['default_sort'])[0], '-')])) {
		unset($res['default_sort']);
	}

	$res['_dropped'] = $dropped;

	return [$res, ''];
}

/**
 * Paths an administrator has hidden.
 *
 * @return array<string>
 */
function restapi_builtin_hidden(): array {
	return array_values(array_filter(array_map('trim', explode(',', (string) read_config_option('restapi_builtin_hidden')))));
}

/**
 * Built-in resources for every enabled plugin with built-in support.
 *
 * @param bool $include_unavailable Return hidden and unavailable resources too (admin view).
 *
 * @return array<string,array<string,mixed>> Keyed by path.
 */
function restapi_builtin_resources(bool $include_unavailable = false): array {
	static $cache = null;

	if ($cache === null) {
		$cache  = [];
		$hidden = restapi_builtin_hidden();
		$global = restapi_setting('restapi_builtin_plugins') == 'on';

		foreach (array_keys(restapi_builtin_catalog()) as $plugin) {
			if (!api_plugin_is_enabled($plugin)) {
				continue;
			}

			$descriptor = restapi_builtin_descriptor($plugin);

			if ($descriptor === null) {
				continue;
			}

			$cname = (string) ($descriptor['connection'] ?? '');
			$defs  = (array) ($descriptor['resources'] ?? []);

			$tables = [];

			foreach ($defs as $res) {
				$tables = array_merge($tables, array_values(restapi_from_tables((string) ($res['from'] ?? ''))));
			}

			$schema = restapi_builtin_schema($tables, $cname);

			foreach ($defs as $name => $res) {
				$name          = (string) $name;
				$res['realm']  = $res['realm'] ?? ($descriptor['realm'] ?? []);
				$path          = 'plugins/' . $plugin . '/' . $name;

				[$fitted, $reason] = restapi_builtin_fit($res, $schema);

				$errors = [];

				if ($fitted !== null) {
					$errors = restapi_validate_plugin_resource($plugin, $name, $fitted, true);
				}

				if ($fitted === null) {
					$fitted = $res;
				}

				$fitted['name']       = $name;
				$fitted['plugin']     = $plugin;
				$fitted['path']       = $path;
				$fitted['scope']      = 'plugin:' . $plugin;
				$fitted['tag']        = $descriptor['tag'] ?? $plugin;
				$fitted['schema']     = $fitted['schema'] ?? (str_replace(' ', '', ucwords(str_replace(['_', '-'], ' ', $plugin))) . '.' . str_replace(' ', '', ucwords(str_replace('-', ' ', $name))));
				$fitted['connection'] = $cname;
				$fitted['_builtin']   = true;
				$fitted['_reason']    = $reason !== '' ? $reason : implode('; ', $errors);
				$fitted['_hidden']    = !$global || in_array($path, $hidden, true);
				$fitted['_approved']  = $fitted['_reason'] === '' && !$fitted['_hidden'];
				$fitted['_errors']    = $errors;
				$fitted['_dropped']   = $fitted['_dropped'] ?? [];

				if ($fitted['_reason'] === '') {
					$fitted = restapi_normalize_resource($fitted);
				} else {
					cacti_log('NOTE: RESTAPI built-in resource ' . $path . ' unavailable: ' . $fitted['_reason'], false, 'RESTAPI', POLLER_VERBOSITY_MEDIUM);
				}

				$cache[$path] = $fitted;
			}
		}
	}

	if ($include_unavailable) {
		return $cache;
	}

	return array_filter($cache, function (array $res): bool {
		return !empty($res['_approved']);
	});
}

/**
 * One row per plugin resource, whoever publishes it: restapi's built-in
 * definitions (publisher "api") and resources other plugins publish through
 * the restapi_resources hook (publisher "plugin"), sorted by plugin and path.
 *
 * @param array<int,array<string,mixed>>    $hook_rows Rows of plugin_restapi_plugin_resources, with the approver's username.
 * @param array<string,array<string,mixed>> $published Hook resources from restapi_plugin_resources(true), keyed by path.
 * @param array<string,array<string,mixed>> $builtin   Built-in resources from restapi_builtin_resources(true), keyed by path.
 * @param string                            $plugin    Plugin to keep, '' for all.
 * @param string                            $publisher api or plugin to keep, '' for both.
 *
 * @return array<int,array<string,mixed>> Rows with plugin, path, publisher, realm, fields, status, detail and the source row.
 */
function restapi_resource_rows(array $hook_rows, array $published, array $builtin, string $plugin = '', string $publisher = ''): array {
	$rows = [];

	foreach ($builtin as $path => $res) {
		if ($res['_reason'] !== '') {
			$status = 'unavailable';
			$detail = (string) $res['_reason'];
		} else {
			$status = $res['_hidden'] ? 'hidden' : 'served';
			$detail = cacti_sizeof($res['_dropped']) ? __('Not in this plugin version: %s', implode(', ', $res['_dropped']), 'restapi') : '';
		}

		$rows[] = [
			'plugin'    => (string) $res['plugin'],
			'path'      => (string) $path,
			'publisher' => 'api',
			'realm'     => implode(', ', (array) $res['realm']),
			'fields'    => implode(', ', array_keys((array) ($res['fields'] ?? []))),
			'status'    => $status,
			'detail'    => $detail,
			'source'    => $res,
		];
	}

	foreach ($hook_rows as $row) {
		$path = 'plugins/' . $row['plugin'] . '/' . $row['resource'];
		$res  = $published[$path] ?? null;

		if ($res === null || !api_plugin_is_enabled($row['plugin'])) {
			$status = 'disabled';
		} elseif ($row['last_error'] !== '') {
			$status = 'invalid';
		} elseif ($row['approved'] === 'on' && $row['approved_fp'] === $row['fingerprint']) {
			$status = 'approved';
		} elseif ($row['approved'] === 'on') {
			$status = 'changed';
		} else {
			$status = 'pending';
		}

		$rows[] = [
			'plugin'    => (string) $row['plugin'],
			'path'      => $path,
			'publisher' => 'plugin',
			'realm'     => $res !== null ? implode(', ', (array) $res['realm']) : '',
			'fields'    => $res !== null && isset($res['fields']) ? implode(', ', array_keys($res['fields'])) : '',
			'status'    => $status,
			'detail'    => $status === 'invalid' ? (string) $row['last_error'] : '',
			'source'    => $row,
		];
	}

	$rows = array_values(array_filter($rows, function (array $row) use ($plugin, $publisher): bool {
		return ($plugin === '' || $row['plugin'] === $plugin) && ($publisher === '' || $row['publisher'] === $publisher);
	}));

	usort($rows, function (array $a, array $b): int {
		return [$a['plugin'], $a['path'], $a['publisher']] <=> [$b['plugin'], $b['path'], $b['publisher']];
	});

	return $rows;
}
