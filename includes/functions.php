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

if (!defined('RESTAPI_API_VERSION')) {
	define('RESTAPI_API_VERSION', 'v1');
	define('RESTAPI_PLUGIN_CONTRACT', 1);
	define('RESTAPI_KEY_REGEX', '/^cacti_([a-f0-9]{8})_([A-Za-z0-9_-]{43})$/');

	// Upper bound for the page size settings, and for skip and page token offsets.
	define('RESTAPI_PAGE_SIZE_CEILING', 10000);
	define('RESTAPI_OFFSET_CEILING', 1000000000);

	// Longest scopes and allowed networks of a key. The column for the networks has
	// room for one more character, so a list that fills it was cut when it was stored.
	define('RESTAPI_SCOPES_MAX', 2048);
	define('RESTAPI_CIDRS_MAX', 1023);

	// ErrorInfo.domain of every error (AIP-193).
	define('RESTAPI_ERROR_DOMAIN', 'restapi.cacti.net');

	// Bounds on an AIP-160 filter string, so one request cannot build huge SQL.
	define('RESTAPI_FILTER_MAX_LENGTH', 2048);
	define('RESTAPI_FILTER_MAX_TERMS', 50);
	define('RESTAPI_FILTER_MAX_DEPTH', 8);

	/* Any public field name or SQL expression matching this is refused. It
	 * is a backstop to the per-resource allowlists, not a replacement. */
	define('RESTAPI_DENY_PATTERN', '/(pass(word|phrase|wd)?|secret|communit|priv_|_priv|token|cookie|salt|credential|api_?key|dbuser|dbpass|dbhost|dbssl|engine_id|snmp_context|snmp_username|auth_proto|[a-z]+_username)/i');
}

/**
 * Default values for every plugin setting. They are written to the settings
 * table on install so that read_config_option() sees real values, and are
 * used as a fallback when a numeric setting is blank.
 *
 * @return array<string,string>
 */
function restapi_defaults(): array {
	return [
		'restapi_enabled'             => 'on',
		'restapi_require_https'       => 'on',
		'restapi_key_default_days'    => '90',
		'restapi_key_max_days'        => '365',
		'restapi_key_max_per_user'    => '5',
		'restapi_key_grace_days'      => '7',
		'restapi_key_reminder_days'   => '14',
		'restapi_page_size_default'   => '50',
		'restapi_page_size_max'       => '500',
		'restapi_rate_user_rpm'       => '600',
		'restapi_rate_user_burst'     => '120',
		'restapi_rate_system_rpm'     => '6000',
		'restapi_rate_system_burst'   => '1000',
		'restapi_auth_fail_limit'     => '20',
		'restapi_usage_retention'     => '14',
		'restapi_plugin_auto_approve' => '',
		'restapi_builtin_plugins'     => 'on',
		'restapi_public_path'         => '',
		'restapi_cors_origins'        => '',
		'restapi_writes_enabled'      => 'on',
	];
}

/**
 * True for a non-empty string; used as an array_filter() callback for
 * split path segments and comma lists.
 *
 * @param string $value Value to test.
 *
 * @return bool
 */
function restapi_is_nonempty_string(string $value): bool {
	return $value !== '';
}

/**
 * Read a plugin setting, falling back to the default for blank numeric
 * values. Checkbox settings are returned verbatim because '' means off.
 *
 * @param string $name Setting name.
 *
 * @return string
 */
function restapi_setting(string $name): string {
	$defaults = restapi_defaults();
	$value    = read_config_option($name);

	if (($value === '' || $value === null || $value === false) && isset($defaults[$name]) && is_numeric($defaults[$name])) {
		return $defaults[$name];
	}

	return (string) $value;
}

/**
 * Integer setting clamped to a sane range.
 *
 * @param string $name Setting name.
 * @param int    $min  Lower bound.
 * @param int    $max  Upper bound.
 *
 * @return int
 */
function restapi_setting_int(string $name, int $min, int $max): int {
	$value = (int) restapi_setting($name);

	return max($min, min($max, $value));
}

/**
 * Row limits for collection requests: the rows returned when a request does
 * not set page_size, and the most a client may ask for.
 *
 * @return array{default:int,max:int}
 */
function restapi_page_size_limits(): array {
	$max = restapi_setting_int('restapi_page_size_max', 1, RESTAPI_PAGE_SIZE_CEILING);

	return [
		'default' => min($max, restapi_setting_int('restapi_page_size_default', 1, RESTAPI_PAGE_SIZE_CEILING)),
		'max'     => $max,
	];
}

/**
 * A whole number within bounds, as sent in a query string or form.
 *
 * @param mixed $value Raw value.
 * @param int   $min   Lower bound.
 * @param int   $max   Upper bound.
 *
 * @return int|null The number, or null when it is not a whole number within bounds.
 */
function restapi_bounded_int(mixed $value, int $min, int $max): ?int {
	if (!is_scalar($value) || !ctype_digit((string) $value) || strlen(ltrim((string) $value, '0')) > strlen((string) $max)) {
		return null;
	}

	$value = (int) $value;

	return $value >= $min && $value <= $max ? $value : null;
}

/**
 * Save the default and maximum page size from the Limits tab.
 *
 * @param mixed $default Rows returned when a request sets no page size.
 * @param mixed $max     Largest page size a client may request.
 *
 * @return bool False, and nothing saved, when a value is out of range or the default exceeds the maximum.
 */
function restapi_page_size_save(mixed $default, mixed $max): bool {
	$default = restapi_bounded_int($default, 1, RESTAPI_PAGE_SIZE_CEILING);
	$max     = restapi_bounded_int($max, 1, RESTAPI_PAGE_SIZE_CEILING);

	if ($default === null || $max === null || $default > $max) {
		return false;
	}

	set_config_option('restapi_page_size_default', (string) $default);
	set_config_option('restapi_page_size_max', (string) $max);

	return true;
}

/**
 * Absolute path of the plugin directory.
 *
 * @return string
 */
function restapi_plugin_path(): string {
	return dirname(__DIR__);
}

/**
 * Load the plugin's config.php (peppers). The file returns an array and
 * prints nothing, so a direct web request reveals nothing.
 *
 * @param bool        $reload Force a reread.
 * @param string|null $file   Read this file instead of the plugin's config.php (tools and tests).
 *
 * @return array{current:int,peppers:array<int,string>}
 */
function restapi_config(bool $reload = false, ?string $file = null): array {
	static $cfg = null;

	if ($cfg === null || $reload) {
		$cfg  = ['current' => 0, 'peppers' => []];
		$file = $file ?? restapi_plugin_path() . '/config.php';

		if (is_readable($file)) {
			$data = include($file);

			if (is_array($data)) {
				$cfg['current'] = isset($data['current']) ? restapi_int($data['current']) : 0;
				$cfg['peppers'] = isset($data['peppers']) && is_array($data['peppers']) ? $data['peppers'] : [];
			}
		}
	}

	return $cfg;
}

/**
 * Return the raw pepper bytes for an id, or the current pepper.
 *
 * @param int|null $id Pepper id, null for the current pepper.
 *
 * @return string|false Raw pepper (at least 32 bytes), or false when missing/invalid.
 */
function restapi_pepper(?int $id = null): string|false {
	$cfg = restapi_config();

	if ($id === null) {
		$id = $cfg['current'];
	}

	if (empty($cfg['peppers'][$id])) {
		return false;
	}

	$raw = base64_decode((string) $cfg['peppers'][$id], true);

	if ($raw === false || strlen($raw) < 32) {
		return false;
	}

	return $raw;
}

/**
 * True when config.php exists and holds a usable current pepper.
 *
 * @return bool
 */
function restapi_config_ready(): bool {
	return restapi_pepper() !== false;
}

/**
 * Build config.php contents from config.php.dist with a fresh pepper.
 *
 * @return string|false
 */
function restapi_config_render(): string|false {
	$dist = restapi_plugin_path() . '/config.php.dist';

	if (!is_readable($dist)) {
		return false;
	}

	$template = file_get_contents($dist);

	if ($template === false || strpos($template, '__RESTAPI_PEPPER__') === false) {
		return false;
	}

	return str_replace('__RESTAPI_PEPPER__', base64_encode(random_bytes(32)), $template);
}

/**
 * Create config.php from config.php.dist when it does not exist yet. An
 * existing file is never overwritten, because that would invalidate every
 * issued key.
 *
 * @return bool True when a usable config.php exists afterwards.
 */
function restapi_config_generate(): bool {
	$file = restapi_plugin_path() . '/config.php';

	if (file_exists($file)) {
		return restapi_config_ready();
	}

	$contents = restapi_config_render();

	if ($contents === false) {
		cacti_log('ERROR: RESTAPI could not read config.php.dist to generate config.php', false, 'RESTAPI');

		return false;
	}

	if (!is_writable(dirname($file)) || @file_put_contents($file, $contents, LOCK_EX) === false) {
		cacti_log('WARNING: RESTAPI could not write ' . $file . '. Copy config.php.dist to config.php and set a pepper; see README.md', false, 'RESTAPI');

		return false;
	}

	@chmod($file, 0640);

	restapi_config(true);

	return restapi_config_ready();
}

/**
 * Resolve a realm file name (core or plugin) to its realm id.
 *
 * @param string $file Realm file name, e.g. host.php or upses.php.
 *
 * @return int|null
 */
function restapi_realm_id(string $file): ?int {
	global $user_auth_realm_filenames;

	static $cache = [];

	if (array_key_exists($file, $cache)) {
		return $cache[$file];
	}

	if (isset($user_auth_realm_filenames[$file])) {
		return $cache[$file] = (int) $user_auth_realm_filenames[$file];
	}

	$id = db_fetch_cell_prepared('SELECT id
		FROM plugin_realms
		WHERE FIND_IN_SET(?, REPLACE(file, " ", "")) > 0
		LIMIT 1',
		[$file]);

	return $cache[$file] = ($id === false || $id === null || $id === '' ? null : (int) $id + 100);
}

/**
 * True when the user holds at least one of the listed realms.
 *
 * @param int                  $user_id User id.
 * @param array<string>|string $files   Realm file name(s), any-of.
 *
 * @return bool
 */
function restapi_user_has_realm(int $user_id, array|string $files): bool {
	static $cache = [];

	foreach ((array) $files as $file) {
		$key = $user_id . ':' . $file;

		if (!isset($cache[$key])) {
			$realm_id    = restapi_realm_id($file);
			$cache[$key] = ($realm_id !== null && is_realm_allowed($realm_id, $user_id));
		}

		if ($cache[$key]) {
			return true;
		}
	}

	return false;
}

/**
 * The user may hold API keys and call the API.
 *
 * @param int $user_id User id.
 *
 * @return bool
 */
function restapi_user_can_use_api(int $user_id): bool {
	return restapi_user_has_realm($user_id, 'restapi_keys.php');
}

/**
 * The user may administer the API (all keys, usage, limits, approvals).
 *
 * @param int $user_id User id.
 *
 * @return bool
 */
function restapi_user_is_admin(int $user_id): bool {
	return restapi_user_has_realm($user_id, 'restapi_admin.php');
}

/**
 * Generate a new key. The token is only ever returned to the caller once.
 *
 * @return array{prefix:string,secret:string,token:string}
 */
function restapi_key_generate(): array {
	$prefix = bin2hex(random_bytes(4));
	$secret = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

	return [
		'prefix' => $prefix,
		'secret' => $secret,
		'token'  => 'cacti_' . $prefix . '_' . $secret,
	];
}

/**
 * Split a presented token into prefix and secret.
 *
 * @param string $token Token from the Authorization header.
 *
 * @return array{0:string,1:string}|false
 */
function restapi_key_parse(string $token): array|false {
	if (!preg_match(RESTAPI_KEY_REGEX, $token, $matches)) {
		return false;
	}

	return [$matches[1], $matches[2]];
}

/**
 * HMAC-SHA256 of the secret with the given pepper.
 *
 * @param string $secret Key secret.
 * @param string $pepper Raw pepper bytes.
 *
 * @return string Lower case hex digest.
 */
function restapi_key_hash(string $secret, string $pepper): string {
	return hash_hmac('sha256', $secret, $pepper);
}

/**
 * The scopes picked in the create form. Choosing nothing is refused rather
 * than read as every scope.
 *
 * @param mixed                $requested Posted scopes.
 * @param array<string,string> $choices   Scopes the user may pick, with their labels.
 *
 * @return string|false Comma separated scopes, or false when none is valid.
 */
function restapi_requested_scopes(mixed $requested, array $choices): string|false {
	$requested = array_map('restapi_str', is_array($requested) ? $requested : []);

	return restapi_scopes_normalize(in_array('*', $requested, true) ? ['*'] : array_values(array_intersect($requested, array_map('strval', array_keys($choices)))));
}

/**
 * Normalise a scope list. '*' means every resource the user may see. An empty
 * list or an entry that is no scope name is refused, not read as '*'.
 *
 * @param array<string>|string $scopes Scope names.
 *
 * @return string|false Comma separated list stored on the key.
 */
function restapi_scopes_normalize(array|string $scopes): string|false {
	if (is_string($scopes)) {
		$scopes = explode(',', $scopes);
	}

	$clean = [];

	foreach ($scopes as $scope) {
		$scope = trim((string) $scope);

		if ($scope === '*') {
			return '*';
		}

		if (!preg_match('/^(plugin:)?[a-z0-9][a-zA-Z0-9_-]{0,63}$/', $scope)) {
			return false;
		}

		$clean[$scope] = $scope;
	}

	return count($clean) ? implode(',', $clean) : false;
}

/**
 * True when a key's scope list grants a resource. A collection whose items
 * are parts of another object (a tree's items, a data source's items) is
 * granted with its parent's scope.
 *
 * @param string $scopes Stored scope list.
 * @param string $scope  Resource scope, e.g. devices or plugin:apcupsd.
 *
 * @return bool
 */
function restapi_scope_allows(string $scopes, string $scope): bool {
	if ($scopes === '' || $scopes === '*') {
		return true;
	}

	// keys created before collection ids became camelCase hold data-sources
	$granted = array_map(function (string $item): string {
		return (string) preg_replace_callback('/-(.)/', function (array $m): string {
			return strtoupper($m[1]);
		}, $item);
	}, explode(',', $scopes));

	$parents = ['treeItems' => 'trees', 'dataSourceItems' => 'dataSources'];

	return in_array($scope, $granted, true) || (isset($parents[$scope]) && in_array($parents[$scope], $granted, true));
}

/**
 * Validate a newline or comma separated CIDR allowlist.
 *
 * @param string $cidrs Raw input.
 *
 * @return string|false Normalised list, or false when an entry is invalid.
 */
function restapi_cidrs_normalize(string $cidrs): string|false {
	$out = [];

	foreach (preg_split('/[\s,]+/', trim($cidrs)) ?: [] as $cidr) {
		if ($cidr === '') {
			continue;
		}

		if (strpos($cidr, '/') === false) {
			$cidr .= (strpos($cidr, ':') !== false ? '/128' : '/32');
		}

		[$net, $bits] = explode('/', $cidr, 2);

		$packed = @inet_pton($net);

		if ($packed === false || !ctype_digit($bits) || (int) $bits > strlen($packed) * 8) {
			return false;
		}

		$out[] = $net . '/' . (int) $bits;
	}

	return implode(',', $out);
}

/**
 * Split one stored network into its packed address and prefix length. Lists
 * are stored with a prefix length on every entry, single addresses included,
 * so an entry without a valid one is incomplete and matches nothing.
 *
 * @param string $cidr Entry of a normalised list.
 *
 * @return array{0:string,1:int}|null Null when the entry is not a network.
 */
function restapi_cidr_parse(string $cidr): ?array {
	[$net, $bits] = array_pad(explode('/', trim($cidr), 2), 2, '');

	$net = @inet_pton($net);

	if ($net === false || !ctype_digit($bits) || (int) $bits > strlen($net) * 8) {
		return null;
	}

	return [$net, (int) $bits];
}

/**
 * The entries of a stored list that count. The last entry of a list that fills
 * the column may be cut, and a cut entry can still look like a network.
 *
 * @param string $cidrs Stored list.
 *
 * @return string The list without that entry.
 */
function restapi_cidrs_usable(string $cidrs): string {
	$end = strlen($cidrs) > RESTAPI_CIDRS_MAX ? strrpos($cidrs, ',') : false;

	return $end === false ? $cidrs : substr($cidrs, 0, $end);
}

/**
 * The allowed networks of a key as shown on the key pages, with a note when
 * the last entry does not count.
 *
 * @param string $cidrs Stored list.
 *
 * @return string HTML.
 */
function restapi_networks_label(string $cidrs): string {
	if ($cidrs === '') {
		return html_escape(__('Anywhere', 'restapi'));
	}

	$label = html_escape(str_replace(',', ', ', $cidrs));

	if (strlen($cidrs) > RESTAPI_CIDRS_MAX) {
		$label .= "<br><span class='textError'>" . __('This list may be incomplete, so its last entry is not used. Create a new key with a shorter list and revoke this one.', 'restapi') . '</span>';
	}

	return $label;
}

/**
 * True when the IP matches one of the CIDRs, or the list is empty.
 *
 * @param string $ip    Client address.
 * @param string $cidrs Normalised comma separated list.
 *
 * @return bool
 */
function restapi_ip_allowed(string $ip, string $cidrs): bool {
	if (trim($cidrs) === '') {
		return true;
	}

	$addr = @inet_pton($ip);

	if ($addr === false) {
		return false;
	}

	foreach (explode(',', restapi_cidrs_usable($cidrs)) as $cidr) {
		[$net, $bits] = restapi_cidr_parse($cidr) ?? ['', 0];

		if (strlen($net) !== strlen($addr)) {
			continue;
		}

		$bytes = intdiv($bits, 8);
		$rem   = $bits % 8;

		if ($bytes > 0 && substr($addr, 0, $bytes) !== substr($net, 0, $bytes)) {
			continue;
		}

		if ($rem > 0) {
			$mask = (0xff << (8 - $rem)) & 0xff;

			if ((ord($addr[$bytes]) & $mask) !== (ord($net[$bytes]) & $mask)) {
				continue;
			}
		}

		return true;
	}

	return false;
}

/**
 * True when every network of a list lies inside one of the networks of
 * another, so a key limited to the first list is never usable from more
 * places than one limited to the second. An empty outer list allows any
 * network.
 *
 * @param string $cidrs Normalised comma separated list to check; empty means any network.
 * @param string $outer Normalised comma separated list it must stay within.
 *
 * @return bool
 */
function restapi_cidrs_within(string $cidrs, string $outer): bool {
	if (trim($outer) === '') {
		return true;
	}

	if (trim($cidrs) === '') {
		return false;
	}

	foreach (explode(',', $cidrs) as $cidr) {
		$network = restapi_cidr_parse($cidr);
		$inside  = false;

		if ($network === null) {
			return false;
		}

		foreach (explode(',', restapi_cidrs_usable($outer)) as $range) {
			$bits = restapi_cidr_parse($range)[1] ?? PHP_INT_MAX;

			// a network at least as narrow whose address falls in the range lies wholly inside it
			if ($network[1] >= $bits && restapi_ip_allowed((string) inet_ntop($network[0]), $range)) {
				$inside = true;

				break;
			}
		}

		if (!$inside) {
			return false;
		}
	}

	return true;
}

/**
 * Lock the keys of a user until the current transaction ends, so that a key
 * is not issued by another key while that one is being revoked. Revoking,
 * renewing and issuing start with this one query and so lock in the same order.
 * It names no columns: until the tables are updated created_by_key is missing,
 * and a key must be revocable then too.
 *
 * @param int $user_id Owner.
 *
 * @return array<int,RestapiRow>|false Rows by key id, false when they could not be locked.
 */
function restapi_keys_lock(int $user_id): array|false {
	$keys = [];

	$rows = db_fetch_assoc_prepared('SELECT *
		FROM plugin_restapi_keys
		WHERE user_id = ?
		FOR UPDATE',
		[$user_id]);

	if (!is_array($rows)) {
		return false;
	}

	foreach (restapi_rows($rows) as $row) {
		$keys[(int) $row['id']] = $row;
	}

	return $keys;
}

/**
 * A key and every key created with it, directly or through another key.
 *
 * @param array<int,RestapiRow> $keys   Keys of one user by id.
 * @param int                   $key_id Key to start from.
 *
 * @return array<int> Key ids, the given one first.
 */
function restapi_key_tree(array $keys, int $key_id): array {
	$tree = [$key_id];

	for ($i = 0; isset($tree[$i]); $i++) {
		foreach ($keys as $id => $key) {
			if ((int) ($key['created_by_key'] ?? 0) === $tree[$i] && !in_array($id, $tree, true)) {
				$tree[] = $id;
			}
		}
	}

	return $tree;
}

/**
 * Create a new key for a user. A key created by another key is only stored
 * while that one is not revoked.
 *
 * @param int    $user_id        Owner.
 * @param string $name           Label.
 * @param int    $days           Lifetime in days.
 * @param string $scopes         Normalised scopes.
 * @param string $cidrs          Normalised CIDR allowlist.
 * @param int    $created_by     Acting user.
 * @param string $expires_max    Latest expiry (Y-m-d H:i:s), '' for none.
 * @param int    $created_by_key Key that made the request, 0 for a user.
 *
 * @return array{id:int,token:string}|false
 */
function restapi_key_create(int $user_id, string $name, int $days, string $scopes, string $cidrs, int $created_by, string $expires_max = '', int $created_by_key = 0): array|false {
	if ($created_by_key > 0) {
		if (!db_begin_transaction()) {
			return false;
		}

		$keys = restapi_keys_lock($user_id);

		if (isset($keys[$created_by_key]) && !array_key_exists('created_by_key', $keys[$created_by_key])) {
			db_rollback_transaction();

			cacti_log('ERROR: RESTAPI cannot create a key through the API: plugin_restapi_keys has no created_by_key column. Open the Console or REST API page to update the tables; the database user of Cacti needs the ALTER and INDEX privileges for it.', false, 'RESTAPI');

			return false;
		}

		$new = isset($keys[$created_by_key]) && empty($keys[$created_by_key]['revoked'])
			? restapi_key_store($user_id, $name, $days, $scopes, $cidrs, $created_by, 0, $expires_max, $created_by_key)
			: false;

		if ($new === false) {
			db_rollback_transaction();

			return false;
		}

		if (!db_commit_transaction()) {
			return false;
		}
	} else {
		$new = restapi_key_store($user_id, $name, $days, $scopes, $cidrs, $created_by, 0, $expires_max, 0);
	}

	if ($new !== false) {
		restapi_audit('key.create', $user_id, $new['id'], $created_by, $created_by_key > 0 ? ['created_by_key' => $created_by_key] : []);
	}

	return $new;
}

/**
 * Store a new key. A key renewed from, or created by, another key is stored
 * in the caller's transaction, which holds the lock of the owner's keys.
 *
 * @param int    $user_id        Owner.
 * @param string $name           Label.
 * @param int    $days           Lifetime in days.
 * @param string $scopes         Normalised scopes.
 * @param string $cidrs          Normalised CIDR allowlist.
 * @param int    $created_by     Acting user.
 * @param int    $rotated_from   Previous key id when renewing, 0 for none.
 * @param string $expires_max    Latest expiry (Y-m-d H:i:s), '' for none.
 * @param int    $created_by_key Key that created it, 0 for a user.
 *
 * @return array{id:int,token:string}|false
 */
function restapi_key_store(int $user_id, string $name, int $days, string $scopes, string $cidrs, int $created_by, int $rotated_from, string $expires_max, int $created_by_key): array|false {
	$cfg    = restapi_config();
	$pepper = restapi_pepper();

	if ($pepper === false) {
		return false;
	}

	// the database would cut a longer value and report success
	if (strlen($cidrs) > RESTAPI_CIDRS_MAX || strlen($scopes) > RESTAPI_SCOPES_MAX) {
		cacti_log('ERROR: RESTAPI did not create a key: its list of networks or scopes is too long', false, 'RESTAPI');

		return false;
	}

	$max_days = restapi_setting_int('restapi_key_max_days', 1, 3650);
	$days     = max(1, min($max_days, $days));
	$key      = null;

	for ($attempt = 0; $attempt < 5; $attempt++) {
		$candidate = restapi_key_generate();

		$exists = db_fetch_cell_prepared('SELECT id
			FROM plugin_restapi_keys
			WHERE prefix = ?',
			[$candidate['prefix']]);

		if (empty($exists)) {
			$key = $candidate;

			break;
		}
	}

	if ($key === null) {
		return false;
	}

	$name = trim(mb_substr($name, 0, 64));

	if ($name === '') {
		$name = __('API Key', 'restapi');
	}

	$expires = 'DATE_ADD(NOW(), INTERVAL ? DAY)';
	$params  = [$user_id, $name, $key['prefix'], restapi_key_hash($key['secret'], $pepper), $cfg['current'], $scopes, $cidrs, $created_by, $days];

	if ($expires_max !== '') {
		$expires  = 'LEAST(' . $expires . ', CAST(? AS DATETIME))';
		$params[] = $expires_max;
	}

	$params[] = $rotated_from;

	// a user's key leaves the column out, as it is missing until the tables are updated
	if ($created_by_key > 0) {
		$params[] = $created_by_key;
	}

	$stored = db_execute_prepared('INSERT INTO plugin_restapi_keys
		(user_id, name, prefix, secret_hash, pepper_id, scopes, allowed_cidrs, created, created_by, expires, rotated_from' . ($created_by_key > 0 ? ', created_by_key' : '') . ')
		VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), ?, ' . $expires . ', ?' . ($created_by_key > 0 ? ', ?' : '') . ')',
		$params);

	$id = $stored ? (int) db_fetch_insert_id() : 0;

	if ($id <= 0) {
		return false;
	}

	return ['id' => $id, 'token' => $key['token']];
}

/**
 * Whether a user may hold no further key. A renewed key in its grace period
 * is not counted while its replacement works, since that one is. A limit of
 * 0 allows no keys at all.
 *
 * @param int $user_id   User.
 * @param int $replacing Key the new one replaces, 0 for none.
 *
 * @return bool
 */
function restapi_key_limit_reached(int $user_id, int $replacing = 0): bool {
	$active = restapi_int(db_fetch_cell_prepared('SELECT COUNT(*)
		FROM plugin_restapi_keys AS k
		LEFT JOIN plugin_restapi_keys AS r
		ON r.id = k.rotated_to
		AND r.revoked = ""
		AND (COALESCE(r.grace_until, r.expires) IS NULL OR COALESCE(r.grace_until, r.expires) > NOW())
		WHERE k.user_id = ?
		AND k.id <> ?
		AND k.revoked = ""
		AND r.id IS NULL
		AND (COALESCE(k.grace_until, k.expires) IS NULL OR COALESCE(k.grace_until, k.expires) > NOW())',
		[$user_id, $replacing]));

	return $active >= restapi_setting_int('restapi_key_max_per_user', 0, 1000);
}

/**
 * Revoke a key immediately, with every key created with it. All of them are
 * revoked or none, and each is logged. The replacement of a renewed key is
 * not one of them and keeps working.
 *
 * @param int    $key_id Key id.
 * @param int    $by     Acting user.
 * @param string $reason Free text reason.
 * @param bool   $retire The key was renewed: a replacement that still works takes over the keys it created.
 *
 * @return bool True when a key was revoked.
 */
function restapi_key_revoke(int $key_id, int $by, string $reason = '', bool $retire = false): bool {
	$owner = restapi_int(db_fetch_cell_prepared('SELECT user_id
		FROM plugin_restapi_keys
		WHERE id = ?',
		[$key_id]));

	if ($owner <= 0) {
		return false;
	}

	if (!db_begin_transaction()) {
		return false;
	}

	$keys = restapi_keys_lock($owner);

	if (!isset($keys[$key_id])) {
		db_rollback_transaction();

		return false;
	}

	$tree = restapi_key_tree($keys, $key_id);
	$next = (int) $keys[$key_id]['rotated_to'];
	$done = [];
	$ok   = true;

	// the replacement may have been renewed and revoked since; ids only grow, so this ends
	while (isset($keys[$next]) && !empty($keys[$next]['revoked']) && (int) $keys[$next]['rotated_to'] > $next) {
		$next = (int) $keys[$next]['rotated_to'];
	}

	if ($retire && isset($keys[$next]) && empty($keys[$next]['revoked'])) {
		$ok   = !array_key_exists('created_by_key', $keys[$key_id]) || restapi_keys_hand_over($key_id, $next);
		$tree = [$key_id];
	}

	foreach ($tree as $id) {
		if ($ok && empty($keys[$id]['revoked'])) {
			$done[$id] = $id === $key_id ? $reason : 'revoked with key ' . $key_id;

			$ok = (bool) db_execute_prepared('UPDATE plugin_restapi_keys
				SET revoked = "on", revoked_at = NOW(), revoked_by = ?, revoked_reason = ?
				WHERE id = ?',
				[$by, mb_substr($done[$id], 0, 255), $id]);
		}
	}

	if (!$ok) {
		db_rollback_transaction();

		return false;
	}

	if (!db_commit_transaction()) {
		return false;
	}

	foreach ($done as $id => $why) {
		restapi_audit('key.revoke', $owner, $id, $by, ['reason' => $why]);
	}

	return cacti_sizeof($done) > 0;
}

/**
 * Let the replacement of a renewed key take over the keys created with it,
 * so that revoking the replacement revokes them.
 *
 * @param int $from Renewed key.
 * @param int $to   Its replacement.
 *
 * @return bool
 */
function restapi_keys_hand_over(int $from, int $to): bool {
	return (bool) db_execute_prepared('UPDATE plugin_restapi_keys
		SET created_by_key = ?
		WHERE created_by_key = ?',
		[$to, $from]);
}

/**
 * The current time as strtotime() reads the database's clock.
 *
 * Expiry times are written with NOW().  PHP and the database can be set to
 * different time zones, and time() would then be hours off.
 *
 * @return int
 */
function restapi_db_time(): int {
	static $offset = null;

	if ($offset === null) {
		$now    = restapi_str(db_fetch_cell('SELECT NOW()'));
		$offset = preg_match('/^\d{4}-/', $now) ? (int) strtotime($now) - time() : 0;
	}

	return time() + $offset;
}

/**
 * Lifecycle status of a key row.
 *
 * @param RestapiRow $key Key row.
 * @param int|null   $now Unix time, for tests.
 *
 * @return string active|expiring|grace|expired|revoked
 */
function restapi_key_status(array $key, ?int $now = null): string {
	if (!empty($key['revoked'])) {
		return 'revoked';
	}

	$now = $now ?? (empty($key['grace_until']) && empty($key['expires']) ? time() : restapi_db_time());

	if (!empty($key['grace_until'])) {
		return strtotime((string) $key['grace_until']) > $now ? 'grace' : 'expired';
	}

	if (!empty($key['expires']) && strtotime((string) $key['expires']) <= $now) {
		return 'expired';
	}

	$reminder = restapi_setting_int('restapi_key_reminder_days', 0, 365);

	if (!empty($key['expires']) && strtotime((string) $key['expires']) <= $now + $reminder * 86400) {
		return 'expiring';
	}

	return 'active';
}

/**
 * Status of a plugin_config row as text, after Cacti's plugins.php.
 *
 * @return array<int,string>
 */
function restapi_plugin_status_names(): array {
	return [
		-5 => 'directory_missing',
		-4 => 'no_info_file',
		-3 => 'invalid_directory',
		-2 => 'naming_errors',
		-1 => 'not_compatible',
		0  => 'not_installed',
		1  => 'active',
		2  => 'configuration_issues',
		3  => 'awaiting_upgrade',
		4  => 'disabled',
		7  => 'disabled_by_error',
		8  => 'archived',
	];
}

/**
 * Name of the file a new key is downloaded as: cacti-api-key-<name>.env.
 *
 * @param string $name Key name.
 *
 * @return string
 */
function restapi_key_filename(string $name): string {
	$slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-');

	return 'cacti-api-key' . ($slug === '' ? '' : '-' . substr($slug, 0, 40)) . '.env';
}

/**
 * Contents of the file a new key is downloaded as, in .env form for
 * scripts and tools that read environment files.
 *
 * @param string $name  Key name.
 * @param string $token The key.
 * @param string $base  API base URL.
 *
 * @return string
 */
function restapi_key_file(string $name, string $token, string $base): string {
	$name = (string) preg_replace('/[\r\n]+/', ' ', $name);

	return '# Cacti REST API key "' . $name . '", created ' . date('Y-m-d H:i T') . "\n" .
		"# Cacti shows a key only once. Keep this file in a password manager or a secrets\n" .
		"# store, never in version control. If it is lost, renew or revoke the key under\n" .
		"# API > My API Keys.\n" .
		'CACTI_API_URL=' . $base . "\n" .
		'CACTI_API_KEY=' . $token . "\n";
}

/**
 * ACL of the keys collection: a caller only ever sees its own keys.
 *
 * @param int $user_id Caller.
 *
 * @return string SQL condition.
 */
function restapi_acl_own_keys(int $user_id): string {
	return 'k.user_id = ' . $user_id;
}

/**
 * ACL of the operations collection: REST API administrators see every
 * operation, others only their own.
 *
 * @param int $user_id Caller.
 *
 * @return string SQL condition.
 */
function restapi_acl_own_operations(int $user_id): string {
	return restapi_user_has_realm($user_id, ['restapi_admin.php']) ? '1 = 1' : 'o.user_id = ' . $user_id;
}

/**
 * Translated label for a key status.
 *
 * @param string $status Status from restapi_key_status().
 *
 * @return string
 */
function restapi_key_status_label(string $status): string {
	return match ($status) {
		'active'   => __('Active', 'restapi'),
		'expiring' => __('Expiring Soon', 'restapi'),
		'grace'    => __('Renewed (Grace Period)', 'restapi'),
		'expired'  => __('Expired', 'restapi'),
		'revoked'  => __('Revoked', 'restapi'),
		default    => $status,
	};
}

/**
 * Whether a lock came from failed sign-ins and Cacti's Auto Unlock time for it has passed.
 *
 * Cacti lifts such a lock only at the next sign-in, which an account used only through the API never makes.
 * Nothing is written here: the account stays locked for sign-in until Cacti or an administrator unlocks it.
 *
 * Cacti does not record who locked an account. Failed sign-ins lock it when their count reaches Lock Accounts,
 * and sign-ins to a locked account are not counted, so the count stays equal to that setting. An administrator's
 * lock normally leaves the count below it. Any count but the exact one is treated as an administrator's lock.
 *
 * @param array<string,bool|float|int|string|null> $user The failed_attempts and lastfail columns of the locked account.
 *
 * @return bool
 */
function restapi_lock_expired(array $user): bool {
	$limit   = (int) read_config_option('secpass_lockfailed');
	$minutes = min((int) read_config_option('secpass_unlocktime'), 1440);
	$failed  = (int) $user['lastfail'];

	return $limit > 0 && $minutes > 0 && $failed > 0
		&& (int) $user['failed_attempts'] === $limit
		&& time() - $failed > $minutes * 60;
}

/**
 * Authenticate a bearer token.
 *
 * @param string $token Presented token.
 * @param string $ip    Client address.
 *
 * @return array{key:RestapiRow,user:RestapiRow}|string Key and user rows, or a failure code.
 */
function restapi_key_authenticate(string $token, string $ip): array|string {
	$parts = restapi_key_parse($token);

	if ($parts === false) {
		return 'malformed';
	}

	[$prefix, $secret] = $parts;

	$key = restapi_row(db_fetch_row_prepared('SELECT *
		FROM plugin_restapi_keys
		WHERE prefix = ?',
		[$prefix]));

	// hash even when the prefix is unknown so timing does not reveal it
	$pepper = restapi_pepper(cacti_sizeof($key) ? (int) $key['pepper_id'] : null);

	if ($pepper === false) {
		return 'unconfigured';
	}

	$calc = restapi_key_hash($secret, $pepper);

	if (!cacti_sizeof($key) || !hash_equals((string) $key['secret_hash'], $calc)) {
		return 'invalid';
	}

	$status = restapi_key_status($key);

	if ($status === 'revoked' || $status === 'expired') {
		return $status;
	}

	if (!restapi_ip_allowed($ip, (string) $key['allowed_cidrs'])) {
		return 'cidr';
	}

	$user = restapi_row(db_fetch_row_prepared('SELECT id, username, full_name, email_address, enabled, locked, failed_attempts, lastfail
		FROM user_auth
		WHERE id = ?',
		[$key['user_id']]));

	if (!cacti_sizeof($user) || $user['enabled'] != 'on' || ($user['locked'] == 'on' && !restapi_lock_expired($user))) {
		return 'user_disabled';
	}

	$blocked = db_fetch_cell_prepared('SELECT blocked
		FROM plugin_restapi_user_limits
		WHERE user_id = ?',
		[$user['id']]);

	if ($blocked == 'on') {
		return 'blocked';
	}

	if (!restapi_user_can_use_api((int) $user['id'])) {
		return 'no_realm';
	}

	return ['key' => $key, 'user' => $user];
}

/**
 * Record key usage, throttled to one write per key every 10 seconds.
 *
 * @param RestapiRow $key  Key row.
 * @param string     $ip   Client address.
 * @param string     $path Request path.
 *
 * @return void
 */
function restapi_key_touch(array $key, string $ip, string $path): void {
	if (!empty($key['last_used']) && strtotime((string) $key['last_used']) > restapi_db_time() - 10 && $key['last_ip'] === $ip) {
		db_execute_prepared('UPDATE plugin_restapi_keys
			SET use_count = use_count + 1
			WHERE id = ?',
			[$key['id']]);

		return;
	}

	db_execute_prepared('UPDATE plugin_restapi_keys
		SET last_used = NOW(), last_ip = ?, last_path = ?, use_count = use_count + 1
		WHERE id = ?',
		[$ip, mb_substr($path, 0, 255), $key['id']]);
}

/**
 * Write a key lifecycle event to the Cacti log.
 *
 * @param string              $event   Event name.
 * @param int                 $user_id Key owner.
 * @param int                 $key_id  Key id.
 * @param int                 $by      Acting user.
 * @param array<string,mixed> $extra   Extra context.
 *
 * @return void
 */
function restapi_audit(string $event, int $user_id, int $key_id, int $by, array $extra = []): void {
	$parts = [
		'event=' . $event,
		'key_id=' . $key_id,
		'owner=' . $user_id,
		'by=' . $by,
	];

	foreach ($extra as $name => $value) {
		$parts[] = $name . '=' . str_replace(["\r", "\n"], ' ', restapi_str($value));
	}

	cacti_log(implode(' ', $parts), false, 'RESTAPI');
}

/**
 * True when the current request arrived over TLS, honouring trusted proxy
 * headers the same way Cacti does.
 *
 * @return bool
 */
function restapi_request_is_https(): bool {
	return cacti_is_https();
}

/**
 * Remember the public path prefix of the current API request, so links in
 * responses use the same short URL the client called (for example /cacti/api
 * when the web server rewrites it to plugins/restapi/api.php).
 *
 * @param string $path_info PATH_INFO of the request (/v1/...).
 *
 * @return void
 */
function restapi_detect_request_base(string $path_info): void {
	$uri  = rawurldecode((string) parse_url(restapi_str($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH));
	$len  = strlen($path_info);

	if ($len === 0 || strlen($uri) < $len || substr($uri, -$len) !== $path_info) {
		return;
	}

	$prefix = rtrim(substr($uri, 0, -$len), '/');

	// '' is an API served from the root of its own host name
	if ($prefix === '' || restapi_is_valid_path($prefix)) {
		restapi_request_base($prefix);
	}
}

/**
 * Get or set the detected request prefix.
 *
 * @param string|null $prefix Prefix to store, null to read.
 *
 * @return string|null
 */
function restapi_request_base(?string $prefix = null): ?string {
	static $base = null;

	if ($prefix !== null) {
		$base = $prefix;
	}

	return $base;
}

/**
 * A URL path made of safe characters only, starting with /.
 *
 * @param string $path Path.
 *
 * @return bool
 */
function restapi_is_valid_path(string $path): bool {
	return (bool) preg_match('#^(/[A-Za-z0-9._~-]+)+$#', $path) && strpos($path, '..') === false;
}

/**
 * Public API path without the version: the prefix of the current API
 * request, else the Short API Path setting, else the plugin path.
 *
 * @return string
 */
function restapi_public_path(): string {
	global $config;

	$detected = restapi_request_base();

	if ($detected !== null) {
		return $detected;
	}

	$setting = trim((string) read_config_option('restapi_public_path'));

	if ($setting === '/') {
		return '';
	}

	$setting = rtrim($setting, '/');

	if ($setting !== '' && restapi_is_valid_path($setting)) {
		return $setting;
	}

	return rtrim($config['url_path'], '/') . '/plugins/restapi/api.php';
}

/**
 * Base URL of the API (ending in /v1) for links and the OpenAPI servers list.
 *
 * @return string
 */
function restapi_base_url(): string {
	return restapi_public_path() . '/' . RESTAPI_API_VERSION;
}

/**
 * Remove expired data, finish grace periods and send expiry reminders. Runs
 * from poller_bottom at most once an hour.
 *
 * @param bool $force Ignore the hourly guard.
 *
 * @return void
 */
function restapi_maintenance(bool $force = false): void {
	$last = (int) read_config_option('restapi_last_maintenance', true);

	if (!$force && $last > time() - 3600) {
		return;
	}

	set_config_option('restapi_last_maintenance', time());

	$retention = restapi_setting_int('restapi_usage_retention', 1, 365);

	db_execute_prepared('DELETE FROM plugin_restapi_usage
		WHERE ts_minute < DATE_SUB(NOW(), INTERVAL ? DAY)',
		[$retention]);

	db_execute('DELETE FROM plugin_restapi_buckets
		WHERE updated < UNIX_TIMESTAMP() - 86400');

	$ended = restapi_rows(db_fetch_assoc('SELECT id
		FROM plugin_restapi_keys
		WHERE revoked = ""
		AND grace_until IS NOT NULL
		AND grace_until < NOW()'));

	foreach ($ended as $key) {
		restapi_key_revoke((int) $key['id'], 0, 'renewed, grace period ended', true);
	}

	// keep revoked and expired keys for 90 days for the audit trail, and longer while a key created with one is in use
	$tracked = db_column_exists('plugin_restapi_keys', 'created_by_key');

	db_execute('DELETE k
		FROM plugin_restapi_keys AS k' . ($tracked ? '
		LEFT JOIN plugin_restapi_keys AS c
		ON c.created_by_key = k.id
		AND c.revoked = ""
		WHERE c.id IS NULL
		AND ' : '
		WHERE ') . '((k.revoked = "on" AND k.revoked_at < DATE_SUB(NOW(), INTERVAL 90 DAY))
		OR (k.expires IS NOT NULL AND k.expires < DATE_SUB(NOW(), INTERVAL 90 DAY)))');

	// retry keys answer repeats for a day; finished operations stay a week
	db_execute('DELETE FROM plugin_restapi_requests
		WHERE created < DATE_SUB(NOW(), INTERVAL 1 DAY)');

	db_execute("DELETE FROM plugin_restapi_operations
		WHERE state IN ('succeeded', 'failed', 'cancelled')
		AND ended < DATE_SUB(NOW(), INTERVAL 7 DAY)");

	// write locks left by a request that died
	db_execute('DELETE FROM plugin_restapi_locks
		WHERE expires < NOW()');

	restapi_send_reminders();
}

/**
 * Email key owners once when a key enters the reminder window.
 *
 * @return void
 */
function restapi_send_reminders(): void {
	$days = restapi_setting_int('restapi_key_reminder_days', 0, 365);

	if ($days <= 0 || !function_exists('send_mail')) {
		return;
	}

	$keys = restapi_rows(db_fetch_assoc_prepared('SELECT k.id, k.name, k.prefix, k.expires, ua.email_address
		FROM plugin_restapi_keys AS k
		INNER JOIN user_auth AS ua
		ON ua.id = k.user_id
		WHERE k.revoked = ""
		AND k.reminded = 0
		AND k.rotated_to = 0
		AND k.expires IS NOT NULL
		AND k.expires BETWEEN NOW() AND DATE_ADD(NOW(), INTERVAL ? DAY)
		AND ua.email_address != ""',
		[$days]));

	foreach ($keys as $key) {
		$subject = __('Cacti API key "%s" expires on %s', $key['name'], $key['expires'], 'restapi');
		$body    = __('Your Cacti API key "%s" (cacti_%s_...) expires on %s. Open your Cacti profile, API Keys tab, and choose Renew to issue a replacement.', $key['name'], $key['prefix'], $key['expires'], 'restapi');

		// send_mail() returns the error text; a key left unmarked is tried again on the next run
		if (restapi_str(send_mail($key['email_address'], '', $subject, $body)) !== '') {
			continue;
		}

		db_execute_prepared('UPDATE plugin_restapi_keys
			SET reminded = 1
			WHERE id = ?',
			[$key['id']]);
	}
}

/**
 * Rows of a db_fetch_assoc*() result. Cacti returns false when the query
 * fails, which is treated as no rows.
 *
 * @param mixed $result Return value of db_fetch_assoc() or db_fetch_assoc_prepared().
 *
 * @return array<int,RestapiRow>
 */
function restapi_rows(mixed $result): array {
	/** @var array<int,RestapiRow> */
	return is_array($result) ? $result : [];
}

/**
 * Row of a db_fetch_row*() result. Cacti returns false when the query
 * fails, which is treated as no row.
 *
 * @param mixed $result Return value of db_fetch_row() or db_fetch_row_prepared().
 *
 * @return RestapiRow
 */
function restapi_row(mixed $result): array {
	/** @var RestapiRow */
	return is_array($result) ? $result : [];
}

/**
 * A loosely typed value (database column, request variable, definition
 * entry) as an integer, the way an (int) cast converts a scalar or an array.
 *
 * @param mixed $value Value.
 *
 * @return int 0 for an object or resource.
 */
function restapi_int(mixed $value): int {
	if (is_array($value)) {
		return $value === [] ? 0 : 1;
	}

	return is_scalar($value) || $value === null ? (int) $value : 0;
}

/**
 * A loosely typed value as a float, the way a (float) cast converts a scalar.
 *
 * @param mixed $value Value.
 *
 * @return float 0.0 for an array, object or resource.
 */
function restapi_float(mixed $value): float {
	return is_scalar($value) || $value === null ? (float) $value : 0.0;
}

/**
 * A loosely typed value as a string, the way a (string) cast converts a scalar.
 *
 * @param mixed $value Value.
 *
 * @return string '' for an array, object or resource.
 */
function restapi_str(mixed $value): string {
	return is_scalar($value) || $value === null ? (string) $value : '';
}

/**
 * A list from a loosely typed definition entry (realm, field names) with
 * each value as a string, see restapi_str(). A scalar becomes a one item list.
 *
 * @param mixed $value Array or scalar.
 *
 * @return array<string>
 */
function restapi_str_list(mixed $value): array {
	return array_map('restapi_str', (array) $value);
}

/**
 * Write default settings without overwriting existing values.
 *
 * @return void
 */
function restapi_setup_settings(): void {
	foreach (restapi_defaults() as $name => $value) {
		db_execute_prepared('INSERT IGNORE INTO settings
			(name, value)
			VALUES (?, ?)',
			[$name, $value]);
	}
}

/**
 * The page timer Cacti's footer (include/global_session.php) arms on a page
 * that sets no refresh of its own: remembered sessions, the guest user and
 * Basic authentication never time out, a console user's own auto logout time
 * applies, and otherwise the session lifetime.  A never is given no page.
 *
 * @return array{seconds: int, page: string, logout: bool}
 */
function restapi_core_page_timer(): array {
	global $config;

	$never  = ['seconds' => 99999999, 'page' => '', 'logout' => false];
	$logout = ($config['url_path'] ?? '/') . 'logout.php?action=timeout';
	$auto   = read_user_setting('user_auto_logout_time', 0);
	$auto   = is_numeric($auto) ? (int) $auto : 0;

	if (read_config_option('auth_cache_enabled') == 'on' && !empty($_SESSION['cacti_remembers'])) {
		$timer = $never;
	} elseif ($auto > 0 && is_realm_allowed(8)) {
		$timer = ['seconds' => $auto, 'page' => $logout, 'logout' => true];
	} else {
		$timer = ['seconds' => (int) ini_get('session.gc_maxlifetime'), 'page' => $logout, 'logout' => true];
	}

	$guest = isset($_SESSION['sess_user_id']) && $_SESSION['sess_user_id'] == read_config_option('guest_user');

	if ($guest || read_config_option('auth_method') == 2) {
		$timer = $never;
	}

	return $timer;
}

/**
 * Why the web pages may not make a change to the API's keys and settings
 * now. A remote data collector that lost its connection would write to its
 * own database: the main server would never know the new key, and a revoked
 * key would keep working there.
 *
 * @param string $action create, renew, or another change.
 *
 * @return string Message for the user, '' when the change may be made.
 */
function restapi_change_blocked(string $action): string {
	global $config;

	if (restapi_int($config['poller_id'] ?? 1) > 1 && ($config['connection'] ?? 'online') !== 'online') {
		return __('This data collector cannot reach the main Cacti server. Make the change there, or try again once it is connected.', 'restapi');
	}

	if (($action === 'create' || $action === 'renew') && restapi_setting('restapi_enabled') !== 'on') {
		return __('The REST API is switched off, so no keys can be created.', 'restapi');
	}

	return '';
}
