<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
*/

/*
 * The queries against a real database and Cacti's own permission code: row
 * level access, AIP-160 filters translated to SQL, paging, and the plugins
 * and keys collections. Every row created here is removed afterwards.
 */

/**
 * Create a user with the given Cacti policies (1 allow, 2 deny), realms and
 * device exceptions.
 *
 * @param string        $name    User name.
 * @param int           $policy  Policy for graphs, trees, devices and templates.
 * @param array<string> $realms  Realm files.
 * @param array<int>    $devices Device exceptions to the policy.
 *
 * @return int
 */
function restapi_it_user(string $name, int $policy, array $realms, array $devices = []): int {
	db_execute_prepared("INSERT INTO user_auth
		(username, password, realm, full_name, enabled, policy_graphs, policy_trees, policy_hosts, policy_graph_templates)
		VALUES (?, '', 0, ?, 'on', ?, ?, ?, ?)",
		[$name, $name, $policy, $policy, $policy, $policy]);

	$user_id = (int) db_fetch_insert_id();

	foreach ($realms as $file) {
		db_execute_prepared('INSERT INTO user_auth_realm (realm_id, user_id) VALUES (?, ?)', [restapi_realm_id($file), $user_id]);
	}

	foreach ($devices as $device_id) {
		db_execute_prepared('INSERT INTO user_auth_perms (user_id, item_id, type) VALUES (?, ?, 3)', [$user_id, $device_id]);
	}

	return $user_id;
}

/**
 * Create a device with one graph.
 *
 * @param string $name        Description.
 * @param int    $template_id Graph template of the graph.
 *
 * @return array{0:int,1:int} Device and graph ids.
 */
function restapi_it_device(string $name, int $template_id): array {
	// monitor_text exists only where the monitor plugin added it, without a default
	$extra = db_column_exists('host', 'monitor_text') ? ', monitor_text' : '';
	$value = $extra !== '' ? ", ''" : '';

	db_execute_prepared("INSERT INTO host
		(description, hostname, notes, deleted, disabled, status, availability, site_id, location$extra)
		VALUES (?, ?, '', '', '', 3, 100, 0, ''$value)",
		[$name, $name . '.example.net']);

	$device_id = (int) db_fetch_insert_id();

	db_execute_prepared("INSERT INTO graph_local
		(host_id, graph_template_id, snmp_query_id, snmp_index)
		VALUES (?, ?, 0, '')",
		[$device_id, $template_id]);

	$graph_id = (int) db_fetch_insert_id();

	db_execute_prepared('INSERT INTO graph_templates_graph
		(local_graph_id, graph_template_id, title, title_cache)
		VALUES (?, ?, ?, ?)',
		[$graph_id, $template_id, $name . ' graph', $name . ' graph']);

	return [$device_id, $graph_id];
}

/**
 * Run a callback while the database refuses one kind of change to a table.
 *
 * @param string   $table Table.
 * @param string   $event DELETE or UPDATE.
 * @param callable $fn    Callback.
 *
 * @return mixed What the callback returns.
 */
function restapi_it_blocked(string $table, string $event, callable $fn): mixed {
	db_execute("CREATE TRIGGER restapi_it_block BEFORE $event ON `$table` FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused by a test'");

	try {
		return $fn();
	} finally {
		db_execute('DROP TRIGGER restapi_it_block');
	}
}

/**
 * Run a List and return the ids of the rows.
 *
 * @param string              $collection Collection path.
 * @param int                 $user_id    Caller.
 * @param array<string,mixed> $params     Query parameters.
 *
 * @return array<int,int|string>
 */
function restapi_it_ids(string $collection, int $user_id, array $params): array {
	$result = restapi_run_query(restapi_resource($collection), $user_id, $params, [], false, $collection);

	return array_column($result['data'], 'id');
}

/**
 * The error a call throws.
 *
 * @param callable $fn Call.
 *
 * @return RestApiError
 */
function restapi_it_error(callable $fn): RestApiError {
	try {
		$fn();
	} catch (RestApiError $e) {
		return $e;
	}

	throw new RuntimeException('expected a RestApiError');
}

/**
 * A second connection to the Cacti database.
 *
 * @return PDO
 */
function restapi_it_connection(): PDO {
	global $database_hostname, $database_port, $database_default, $database_username, $database_password;

	return new PDO('mysql:host=' . $database_hostname . ';port=' . $database_port . ';dbname=' . $database_default, $database_username, $database_password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
}

/**
 * Run a call while another connection holds the row of one key, so that a
 * query that needs the row is ended by the server after a moment.
 *
 * @param int      $key_id Key to hold.
 * @param callable $fn     Call.
 *
 * @return mixed
 */
function restapi_it_held(int $key_id, callable $fn): mixed {
	$other = restapi_it_connection();
	$other->beginTransaction();
	$other->query('SELECT id FROM plugin_restapi_keys WHERE id = ' . $key_id . ' FOR UPDATE')->fetchAll();

	db_execute('SET SESSION max_statement_time = 0.5');

	try {
		return $fn();
	} finally {
		db_execute('SET SESSION max_statement_time = 0');
		$other->rollBack();
	}
}

/**
 * Run a call while the server refuses changes to one column of the keys.
 *
 * @param string   $column Column.
 * @param callable $fn     Call.
 *
 * @return mixed
 */
function restapi_it_refused(string $column, callable $fn): mixed {
	db_execute("CREATE TRIGGER restapi_it_refused BEFORE UPDATE ON plugin_restapi_keys
		FOR EACH ROW IF NOT NEW.$column <=> OLD.$column THEN SIGNAL SQLSTATE '45000'; END IF");

	try {
		return $fn();
	} finally {
		db_execute('DROP TRIGGER restapi_it_refused');
	}
}

beforeAll(function (): void {
	$tag      = 'restapi-it-' . bin2hex(random_bytes(3));
	$template = (int) db_fetch_cell('SELECT MIN(id) FROM graph_templates');

	[$device_a, $graph_a] = restapi_it_device($tag . '-a', $template);
	[$device_b, $graph_b] = restapi_it_device($tag . '-b', $template);

	$realms = ['graph_view.php', 'host.php', 'restapi.php', 'plugins.php'];

	$GLOBALS['restapi_it'] = [
		'tag'        => $tag,
		'devices'    => [$device_a, $device_b],
		'graphs'     => [$graph_a, $graph_b],
		'restricted' => restapi_it_user($tag . '-restricted', 2, $realms, [$device_a]),
		'full'       => restapi_it_user($tag . '-full', 1, $realms),
	];

	foreach (['restricted', 'full'] as $who) {
		$key = restapi_key_create($GLOBALS['restapi_it'][$who], $tag . '-' . $who, 1, '*', '', 0);

		$GLOBALS['restapi_it']['keys'][$who]   = is_array($key) ? $key['id'] : 0;
		$GLOBALS['restapi_it']['tokens'][$who] = is_array($key) ? $key['token'] : '';
	}
});

afterAll(function (): void {
	$it = $GLOBALS['restapi_it'] ?? null;

	if (!is_array($it)) {
		return;
	}

	$users  = implode(',', array_map('intval', [$it['restricted'], $it['full']]));
	$graphs = implode(',', array_map('intval', $it['graphs']));

	db_execute('DELETE FROM host WHERE id IN (' . implode(',', array_map('intval', $it['devices'])) . ')');
	db_execute('DELETE FROM graph_local WHERE id IN (' . $graphs . ')');
	db_execute('DELETE FROM graph_templates_graph WHERE local_graph_id IN (' . $graphs . ')');

	foreach (['user_auth' => 'id', 'user_auth_realm' => 'user_id', 'user_auth_perms' => 'user_id', 'plugin_restapi_keys' => 'user_id', 'plugin_restapi_usage' => 'user_id', 'plugin_restapi_buckets' => 'user_id'] as $table => $column) {
		if (db_column_exists($table, $column)) {
			db_execute("DELETE FROM $table WHERE $column IN ($users)");
		}
	}
});

describe('row level permissions with Cacti policies', function () {
	it('lists only the devices a restricted user may see, and counts only those', function () {
		$it     = $GLOBALS['restapi_it'];
		$filter = ['filter' => 'description:"' . $it['tag'] . '"', 'order_by' => 'id'];

		expect(restapi_it_ids('devices', $it['full'], $filter))->toBe($it['devices']);
		expect(restapi_it_ids('devices', $it['restricted'], $filter))->toBe([$it['devices'][0]]);

		$result = restapi_run_query(restapi_resource('devices'), $it['restricted'], $filter, [], false, 'devices');

		expect($result['total'])->toBe(1);
	});

	it('answers NOT_FOUND for a device that exists but is not permitted', function () {
		$it = $GLOBALS['restapi_it'];
		$e  = restapi_it_error(fn () => restapi_run_query(restapi_resource('devices'), $it['restricted'], [], [['id', 'eq', [$it['devices'][1]]]], true));

		expect([$e->status, $e->reason])->toBe([404, 'RESOURCE_NOT_FOUND']);
	});

	it('limits graphs, and nested graphs, to permitted devices', function () {
		$it     = $GLOBALS['restapi_it'];
		$filter = ['filter' => 'title:"' . $it['tag'] . '"', 'order_by' => 'id'];

		expect(restapi_it_ids('graphs', $it['full'], $filter))->toBe($it['graphs']);
		expect(restapi_it_ids('graphs', $it['restricted'], $filter))->toBe([$it['graphs'][0]]);

		restapi_require_child(restapi_route(['devices', (string) $it['devices'][0], 'graphs', (string) $it['graphs'][0]]), $it['restricted']);

		// a graph of another device is not found under this one, even for a user who may see both
		$route = restapi_route(['devices', (string) $it['devices'][0], 'graphs', (string) $it['graphs'][1]]);
		$e     = restapi_it_error(fn () => restapi_require_child($route, $it['full']));

		expect($e->resource_info['resource_name'])->toBe('devices/' . $it['devices'][0] . '/graphs/' . $it['graphs'][1]);
	});

	it('shows each caller only its own keys', function () {
		$it = $GLOBALS['restapi_it'];

		expect(restapi_it_ids('keys', $it['restricted'], []))->toBe([$it['keys']['restricted']]);
		expect(restapi_it_ids('keys', $it['full'], []))->toBe([$it['keys']['full']]);

		$e = restapi_it_error(fn () => restapi_run_query(restapi_resource('keys'), $it['restricted'], [], [['id', 'eq', [$it['keys']['full']]]], true));

		expect($e->reason)->toBe('RESOURCE_NOT_FOUND');
	});
});

describe('deletes in MariaDB', function () {
	beforeEach(function (): void {
		// these tests make queries fail on purpose: keep that out of Cacti's log
		$this->log_path = db_fetch_row("SELECT value FROM settings WHERE name = 'path_cactilog'");
		$this->log_file = (string) tempnam(sys_get_temp_dir(), 'restapi-it-log');

		set_config_option('path_cactilog', $this->log_file);

		$this->ctx  = ['user_id' => $GLOBALS['restapi_it']['full'], 'key_id' => 0];
		$this->host = $GLOBALS['restapi_it']['devices'][0];
		$this->site = restapi_site_create(['display_name' => 'restapi-it delete'], $this->ctx);
		$this->tree = restapi_tree_create(['display_name' => 'restapi-it delete'], $this->ctx);
		$this->item = function (int $parent, int $site = 0): int {
			db_execute_prepared("INSERT INTO graph_tree_items (graph_tree_id, parent, site_id, title) VALUES (?, ?, ?, 'x')", [$this->tree, $parent, $site]);

			return (int) db_fetch_insert_id();
		};

		$this->branch = ($this->item)(0);
		$this->below  = ($this->item)($this->branch);

		($this->item)($this->below);
		($this->item)($this->below, $this->site);

		$this->other = ($this->item)(0);

		db_execute_prepared('UPDATE host SET site_id = ? WHERE id = ?', [$this->site, $this->host]);
		db_execute_prepared("INSERT INTO automation_networks (name, site_id, subnet_range) VALUES ('restapi-it delete', ?, '192.0.2.0/30')", [$this->site]);

		// what the deletes change: rows of the site, devices and networks in it, the tree and its items
		$this->state = fn (): array => array_map('intval', [
			db_fetch_cell_prepared('SELECT COUNT(*) FROM sites WHERE id = ?', [$this->site]),
			db_fetch_cell_prepared('SELECT COUNT(*) FROM host WHERE site_id = ?', [$this->site]),
			db_fetch_cell_prepared('SELECT COUNT(*) FROM automation_networks WHERE site_id = ?', [$this->site]),
			db_fetch_cell_prepared('SELECT COUNT(*) FROM graph_tree WHERE id = ?', [$this->tree]),
			db_fetch_cell_prepared('SELECT COUNT(*) FROM graph_tree_items WHERE graph_tree_id = ?', [$this->tree]),
		]);

		$this->delete = fn (string $what) => match ($what) {
			'site'   => restapi_site_delete($this->site, [], [], $this->ctx),
			'tree'   => restapi_tree_delete($this->tree, [], [], $this->ctx),
			'branch' => restapi_tree_item_delete($this->branch, [], ['tree_id' => $this->tree, 'type' => 'branch'], $this->ctx),
			'item'   => restapi_tree_item_delete($this->other, [], ['tree_id' => $this->tree, 'type' => 'branch'], $this->ctx),
		};
	});

	afterEach(function (): void {
		db_execute_prepared('UPDATE host SET site_id = 0 WHERE id = ?', [$this->host]);
		db_execute_prepared('DELETE FROM sites WHERE id = ?', [$this->site]);
		db_execute_prepared('DELETE FROM graph_tree WHERE id = ?', [$this->tree]);
		db_execute_prepared('DELETE FROM graph_tree_items WHERE graph_tree_id = ?', [$this->tree]);
		db_execute("DELETE FROM automation_networks WHERE name = 'restapi-it delete'");

		if (isset($this->log_path['value'])) {
			set_config_option('path_cactilog', $this->log_path['value']);
		} else {
			db_execute("DELETE FROM settings WHERE name = 'path_cactilog'");
			$GLOBALS['config']['config_options_array'] = [];
		}

		unlink($this->log_file);
	});

	it('take everything that belongs to the object, and nothing else', function (string $what, array $left) {
		expect(($this->state)())->toBe([1, 1, 1, 1, 5]);

		($this->delete)($what);

		expect(($this->state)())->toBe($left);
	})->with([
		'site'         => ['site', [0, 0, 0, 1, 4]],
		'tree'         => ['tree', [1, 1, 1, 0, 0]],
		'branch'       => ['branch', [1, 1, 1, 1, 1]],
		'empty branch' => ['item', [1, 1, 1, 1, 4]],
	]);

	it('change nothing and say so when one step fails, and work when repeated', function (string $what, string $table, string $event) {
		$before = ($this->state)();
		$e      = restapi_it_blocked($table, $event, fn (): RestApiError => restapi_it_error(fn () => ($this->delete)($what)));

		expect([$e->status, $e->reason])->toBe([500, 'SAVE_FAILED']);
		expect(($this->state)())->toBe($before);

		($this->delete)($what);

		expect(($this->state)())->not->toBe($before);
	})->with([
		'site, its tree items' => ['site', 'graph_tree_items', 'DELETE'],
		'site, its devices'    => ['site', 'host', 'UPDATE'],
		'site, its networks'   => ['site', 'automation_networks', 'UPDATE'],
		'site itself'          => ['site', 'sites', 'DELETE'],
		'tree, its items'      => ['tree', 'graph_tree_items', 'DELETE'],
		'tree itself'          => ['tree', 'graph_tree', 'DELETE'],
		'branch'               => ['branch', 'graph_tree_items', 'DELETE'],
	]);

	it('say so when a tree item keeps its old values or a graph is still there', function () {
		$e = restapi_it_blocked('graph_tree_items', 'UPDATE', fn (): RestApiError => restapi_it_error(fn () => restapi_tree_item_update($this->branch, ['title' => 'new'], ['tree_id' => $this->tree, 'parent_id' => 0, 'type' => 'branch', 'title' => 'x'], $this->ctx)));

		expect([$e->status, $e->reason])->toBe([500, 'SAVE_FAILED']);

		$graph = $GLOBALS['restapi_it']['graphs'][1];
		$e     = restapi_it_blocked('graph_local', 'DELETE', fn (): RestApiError => restapi_it_error(fn () => restapi_graph_delete($graph, ['keep_data_sources' => 'true'], [], $this->ctx)));

		expect([$e->status, $e->reason])->toBe([500, 'SAVE_FAILED']);
	});
});

describe('AIP-160 filters in MariaDB', function () {
	it('runs every comparator, NOT, OR and null test as valid SQL', function () {
		$it = $GLOBALS['restapi_it'];

		$filter = 'description:"' . $it['tag'] . '" AND (status = 3 OR status != 1) AND availability >= 50 AND availability <= 100 '
			. 'AND id > 0 AND id < 2000000000 AND hostname = "*.example.net" AND -disabled = true AND NOT location:* '
			. 'AND site = null AND statusText = "up" AND hostTemplateId != null OR id = 0';

		expect(restapi_it_ids('devices', $it['full'], ['filter' => $filter, 'order_by' => 'id']))->toBe($it['devices']);
	});

	it('binds OR tighter than AND, as AIP-160 specifies', function () {
		$it = $GLOBALS['restapi_it'];

		// description AND (id = a OR id = b): both devices, not only the first
		$filter = 'description:"' . $it['tag'] . '" AND id = ' . $it['devices'][0] . ' OR id = ' . $it['devices'][1];

		expect(restapi_it_ids('devices', $it['full'], ['filter' => $filter, 'order_by' => 'id']))->toBe($it['devices']);
	});

	it('pages with signed tokens and skip in a stable order', function () {
		$it     = $GLOBALS['restapi_it'];
		$params = ['filter' => 'description:"' . $it['tag'] . '"', 'order_by' => 'id desc', 'page_size' => '1'];
		$first  = restapi_run_query(restapi_resource('devices'), $it['full'], $params, [], false, 'devices');

		expect(array_column($first['data'], 'id'))->toBe([$it['devices'][1]]);
		expect($first['total'])->toBe(2);
		expect($first['next_page_token'])->not->toBe('');

		$second = restapi_run_query(restapi_resource('devices'), $it['full'], $params + ['page_token' => $first['next_page_token']], [], false, 'devices');

		expect(array_column($second['data'], 'id'))->toBe([$it['devices'][0]]);
		expect($second['next_page_token'])->toBe('');
		expect(restapi_it_ids('devices', $it['full'], $params + ['skip' => '1']))->toBe([$it['devices'][0]]);
	});
});

describe('keys created by a key', function () {
	beforeEach(function (): void {
		// these tests make queries fail on purpose, here and in child processes: keep that out of Cacti's log
		$this->log_path = db_fetch_row("SELECT value FROM settings WHERE name = 'path_cactilog'");
		$this->log_file = (string) tempnam(sys_get_temp_dir(), 'restapi-it-log');

		set_config_option('path_cactilog', $this->log_file);

		$this->user = $GLOBALS['restapi_it']['full'];
		$this->root = restapi_key_create($this->user, 'root', 30, '*', '', $this->user)['id'];
		$this->make = function (int $key_id): int {
			$ctx = db_fetch_row_prepared('SELECT user_id, id AS key_id, scopes, allowed_cidrs, expires, grace_until FROM plugin_restapi_keys WHERE id = ?', [$key_id]);

			return restapi_key_create_api(['display_name' => 'child', 'lifetime_days' => 1], $ctx)['id'];
		};
		$this->live = function (int ...$ids): array {
			return array_map(fn (int $id): bool => db_fetch_cell_prepared('SELECT revoked FROM plugin_restapi_keys WHERE id = ?', [$id]) === '', $ids);
		};
		$this->limit = (string) read_config_option('restapi_key_max_per_user', true);

		set_config_option('restapi_key_max_per_user', '100');
	});

	afterEach(function (): void {
		set_config_option('restapi_key_max_per_user', $this->limit);
		db_execute_prepared('DELETE FROM plugin_restapi_keys WHERE user_id = ? AND id >= ?', [$this->user, $this->root]);

		if (isset($this->log_path['value'])) {
			set_config_option('path_cactilog', $this->log_path['value']);
		} else {
			db_execute("DELETE FROM settings WHERE name = 'path_cactilog'");
			$GLOBALS['config']['config_options_array'] = [];
		}

		unlink($this->log_file);
	});

	it('are revoked with it at every level, and no other key is', function () {
		$child = ($this->make)($this->root);
		$grand = ($this->make)($child);
		$other = restapi_key_create($this->user, 'other', 30, '*', '', $this->user)['id'];

		expect(restapi_key_revoke($this->root, $this->user, 'test'))->toBeTrue();
		expect(($this->live)($this->root, $child, $grand, $other))->toBe([false, false, false, true]);
		expect(db_fetch_cell_prepared('SELECT revoked_reason FROM plugin_restapi_keys WHERE id = ?', [$grand]))->toBe('revoked with key ' . $this->root);
		expect(fn () => ($this->make)($child))->toThrow(RestApiError::class);
		expect(restapi_key_revoke($this->root, $this->user))->toBeFalse();
	});

	it('keep working while the key that made them is renewed, and end with its replacement', function (string $grace) {
		$before = (string) read_config_option('restapi_key_grace_days', true);

		set_config_option('restapi_key_grace_days', $grace);

		try {
			$child = ($this->make)($this->root);
			$new   = restapi_key_rotate($this->root, $this->user)['id'];

			db_execute_prepared('UPDATE plugin_restapi_keys SET grace_until = NOW() - INTERVAL 1 MINUTE WHERE id = ? AND grace_until IS NOT NULL', [$this->root]);
			restapi_maintenance(true);

			expect(($this->live)($this->root, $child, $new))->toBe([false, true, true]);

			restapi_key_revoke($new, $this->user);

			expect(($this->live)($child, $new))->toBe([false, false]);
		} finally {
			set_config_option('restapi_key_grace_days', $before);
		}
	})->with(['with a grace period' => '7', 'without one' => '0']);

	it('do not include the replacement of the revoked key, but do include that of a created key', function () {
		$child   = ($this->make)($this->root);
		$renewed = restapi_key_rotate($child, $this->user)['id'];
		$new     = restapi_key_rotate($this->root, $this->user)['id'];

		restapi_key_revoke($this->root, $this->user);

		expect(($this->live)($this->root, $child, $renewed, $new))->toBe([false, false, false, true]);
	});

	it('and the key itself are kept, and the failure reported, when the keys cannot be locked', function () {
		$child = ($this->make)($this->root);
		$row   = restapi_row(db_fetch_row_prepared('SELECT * FROM plugin_restapi_keys WHERE id = ?', [$this->root]));

		expect(restapi_it_held($child, fn (): bool => restapi_key_revoke($this->root, $this->user)))->toBeFalse();
		expect(($this->live)($this->root, $child))->toBe([true, true]);

		$e = restapi_it_held($child, fn (): RestApiError => restapi_it_error(fn () => restapi_key_revoke_api($this->root, [], $row, ['user_id' => $this->user])));

		expect([$e->status, $e->reason])->toBe([500, 'SAVE_FAILED']);
		expect(($this->live)($this->root, $child))->toBe([true, true]);
		expect(restapi_key_revoke($this->root, $this->user))->toBeTrue();
		expect(($this->live)($this->root, $child))->toBe([false, false]);
	});

	it('are left as they were, and no key is issued, when a step of the renewal fails', function (string $grace, string $step) {
		$before = (string) read_config_option('restapi_key_grace_days', true);
		$state  = fn (): array => db_fetch_assoc_prepared('SELECT id, created_by_key, rotated_to, grace_until, revoked FROM plugin_restapi_keys WHERE user_id = ? ORDER BY id', [$this->user]);

		set_config_option('restapi_key_grace_days', $grace);

		try {
			$child = ($this->make)($this->root);
			$old   = $state();
			$renew = fn (): array|false => restapi_key_rotate($this->root, $this->user);

			expect($step === 'lock' ? restapi_it_held($child, $renew) : restapi_it_refused($step, $renew))->toBeFalse();
			expect($state())->toBe($old);
			expect($renew())->toBeArray();
			expect(($this->live)($this->root, $child))->toBe([$grace !== '0', true]);
		} finally {
			set_config_option('restapi_key_grace_days', $before);
		}
	})->with([
		'lock, without a grace period'            => ['0', 'lock'],
		'lock, with a grace period'               => ['7', 'lock'],
		'hand-over'                               => ['0', 'created_by_key'],
		'link to the new key, without a period'   => ['0', 'rotated_to'],
		'link to the new key, with a period'      => ['7', 'rotated_to'],
	]);

	it('are handed over by the next maintenance run when one could not', function () {
		$child = ($this->make)($this->root);
		$new   = restapi_key_rotate($this->root, $this->user)['id'];

		db_execute_prepared('UPDATE plugin_restapi_keys SET grace_until = NOW() - INTERVAL 1 MINUTE WHERE id = ?', [$this->root]);

		restapi_it_refused('created_by_key', fn () => restapi_maintenance(true));
		restapi_it_held($child, fn () => restapi_maintenance(true));

		expect(($this->live)($this->root, $child, $new))->toBe([true, true, true]);

		restapi_maintenance(true);

		expect(($this->live)($this->root, $child, $new))->toBe([false, true, true]);
		expect(restapi_key_revoke($new, $this->user))->toBeTrue();
		expect(($this->live)($child))->toBe([false]);
	});

	it('stay under the replacement of their creator when both are renewed at the same moment', function () {
		$child = ($this->make)($this->root);
		$new   = restapi_key_create($this->user, 'new root', 30, '*', '', $this->user)['id'];
		$code  = 'chdir(' . var_export($GLOBALS['config']['base_path'], true) . '); require "include/cli_check.php"; require_once "plugins/restapi/setup.php"; require_once "plugins/restapi/includes/loader.php";
			print json_encode(restapi_key_replace(' . $child . ', ' . $this->user . '));';

		// the creator is being renewed: its keys are locked and not handed over yet
		db_begin_transaction();
		restapi_keys_lock($this->user);

		$process = proc_open([PHP_BINARY, '-d', 'xdebug.mode=off', '-r', $code], [1 => ['pipe', 'w']], $pipes);
		$waiting = "SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE USER = SUBSTRING_INDEX(CURRENT_USER(), '@', 1) AND INFO LIKE '%plugin_restapi_keys%FOR UPDATE%' AND INFO NOT LIKE '%PROCESSLIST%'";

		for ($i = 0; $i < 200 && (int) db_fetch_cell($waiting) === 0; $i++) {
			usleep(50000);
		}

		expect($i)->toBeLessThan(200);
		expect(restapi_keys_hand_over($this->root, $new))->toBeTrue();
		expect(db_commit_transaction())->toBeTrue();

		$renewed = json_decode((string) stream_get_contents($pipes[1]), true)['id'] ?? 0;

		proc_close($process);

		expect($renewed)->toBeGreaterThan($child);
		expect(restapi_key_revoke($new, $this->user))->toBeTrue();
		expect(($this->live)($renewed, $child))->toBe([false, false]);
	});

	it('and the keys of 1.3.2 can be managed before the tables are updated, and the next page load updates them', function () {
		$other = restapi_key_create($this->user, 'other', 30, '*', '', $this->user)['id'];
		$code  = 'chdir(' . var_export($GLOBALS['config']['base_path'], true) . '); require "include/cli_check.php"; require_once "plugins/restapi/setup.php"; require_once "plugins/restapi/includes/loader.php";
			$user = ' . $this->user . '; $key = ' . $this->root . '; $out = [];
			$out[] = restapi_key_create($user, "web", 1, "*", "", $user) !== false;
			$out[] = restapi_key_rotate(' . $other . ', $user) !== false;
			try { restapi_key_create_api(["display_name" => "api"], ["user_id" => $user, "key_id" => $key, "scopes" => "*"]); } catch (RestApiError $e) { $out[] = $e->reason; }
			$out[] = restapi_key_revoke($key, $user);
			print json_encode($out);';
		$check = 'chdir(' . var_export($GLOBALS['config']['base_path'], true) . '); require "include/cli_check.php"; require_once "plugins/restapi/setup.php"; $_SERVER["PHP_SELF"] = "/cacti/index.php"; restapi_check_upgrade();';
		$run   = fn (string $code): string => (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -d xdebug.mode=off -r ' . escapeshellarg($code));
		$found = fn (): int => cacti_sizeof(db_fetch_assoc("SHOW COLUMNS FROM plugin_restapi_keys LIKE 'created_by_key'"));

		db_execute('ALTER TABLE plugin_restapi_keys DROP INDEX created_by_key, DROP COLUMN created_by_key');

		try {
			expect(json_decode($run($code), true))->toBe([true, true, 'UPGRADE_PENDING', true]);
			expect($found())->toBe(0);
		} finally {
			$run($check);
		}

		expect($found())->toBe(1);
		expect(($this->live)($this->root, $other))->toBe([false, true]);
	});

	it('stay reachable from a key that expired long ago while they are in use', function () {
		$child   = ($this->make)($this->root);
		$renewed = restapi_key_rotate(($this->make)($child), $this->user)['id'];

		db_execute_prepared('UPDATE plugin_restapi_keys SET expires = NOW() - INTERVAL 100 DAY WHERE id = ?', [$child]);
		restapi_maintenance(true);
		restapi_key_revoke($this->root, $this->user);

		expect(($this->live)($renewed))->toBe([false]);

		restapi_maintenance(true);

		expect(db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_restapi_keys WHERE id = ?', [$child]))->toEqual(0);
	});
});

describe('plugins and statistics', function () {
	it('lists this plugin by its directory', function () {
		$it     = $GLOBALS['restapi_it'];
		$result = restapi_run_query(restapi_resource('plugins'), $it['full'], [], [['id', 'eq', ['restapi']]], true);

		expect($result['data'])->toMatchArray(['name' => 'plugins/restapi', 'id' => 'restapi', 'enabled' => true, 'status_text' => 'active']);
	});

	it('averages recorded usage over the poller interval for the script server', function () {
		$it  = $GLOBALS['restapi_it'];
		$now = time();

		// the last full minute is inside the window for any poller interval
		db_execute_prepared("INSERT INTO plugin_restapi_usage
			(ts_minute, key_id, user_id, resource, ip, requests, throttled, errors, bytes, msecs)
			VALUES (?, ?, ?, '/devices', '127.0.0.1', 1000000, 0, 0, 0, 0)",
			[date('Y-m-d H:i:00', $now - 60), $it['keys']['full'], $it['full']]);

		$values = [];

		foreach (explode(' ', ss_restapi_stats($now)) as $pair) {
			[$name, $value] = explode(':', $pair);
			$values[$name]  = $value;
		}

		$minutes = (int) round(max(60, (int) read_config_option('poller_interval')) / 60);

		expect((float) $values['requests'])->toBeGreaterThanOrEqual(round(1000000 / $minutes, 2));
		expect((int) $values['active_keys'])->toBeGreaterThanOrEqual(2);
	});
});

describe('alarms of Alarm Manager', function () {
	beforeEach(function (): void {
		$it          = $GLOBALS['restapi_it'];
		[$a, $b]     = $it['devices'];
		$this->realm = 0;

		// tables of this connection only; they hide those of an installed Alarm Manager
		db_execute("CREATE TEMPORARY TABLE plugin_alarmmanager_events (id INT PRIMARY KEY, resource_id VARCHAR(32), alarm_key VARCHAR(32) DEFAULT '', source VARCHAR(8) DEFAULT 'thold', transition VARCHAR(8) DEFAULT 'raised',
			severity VARCHAR(8) DEFAULT 'major', occurred_at DATETIME DEFAULT NOW(), stream_key CHAR(8), episode_id VARCHAR(8), device_id INT NULL)");
		db_execute("INSERT INTO plugin_alarmmanager_events (id, resource_id, stream_key, episode_id, device_id) VALUES
			(1, 'a1', 'sa', 'e1', $a), (2, 'b1', 'sb', 'e1', $b), (3, 'a2', 'sa', 'e2', $a), (4, 'none', 'sn', 'e1', NULL), (5, 'b2', 'sb', 'e2', $b), (6, 'gone', 'sg', 'e1', 2000000001)");
		db_execute("CREATE TEMPORARY TABLE plugin_alarmmanager_states (stream_key CHAR(8) PRIMARY KEY, episode_id VARCHAR(8) DEFAULT 'e2', active INT DEFAULT 1, acknowledged INT DEFAULT 0,
			severity VARCHAR(8) DEFAULT 'major', summary VARCHAR(32) DEFAULT '', last_sequence INT DEFAULT 1, last_event_id INT, updated_at DATETIME DEFAULT NOW())");
		db_execute("INSERT INTO plugin_alarmmanager_states (stream_key, last_event_id) VALUES ('sa', 3), ('sb', 5), ('sn', 4)");
		db_execute("CREATE TEMPORARY TABLE plugin_alarmmanager_episodes (stream_key CHAR(8), episode_id VARCHAR(8), status VARCHAR(8) DEFAULT 'active', raised_at DATETIME DEFAULT NOW(), ended_at DATETIME NULL)");
		db_execute("INSERT INTO plugin_alarmmanager_episodes (stream_key, episode_id) VALUES ('sa', 'e1'), ('sa', 'e2'), ('sb', 'e1'), ('sb', 'e2'), ('sn', 'e1'), ('sx', 'e1')");

		if (empty(db_fetch_cell("SELECT id FROM plugin_realms WHERE plugin = 'alarmmanager' AND file = 'alarmmanager_admin.php'"))) {
			db_execute("INSERT INTO plugin_realms (plugin, file, display) VALUES ('alarmmanager', 'alarmmanager_admin.php', 'test')");

			$this->realm = (int) db_fetch_insert_id();
		}

		$this->list = function (string $name, int $user_id, array $params = []): array {
			$res = restapi_normalize_resource(['name' => $name, 'plugin' => 'alarmmanager'] + restapi_builtin_descriptor('alarmmanager')['resources'][$name]);

			return restapi_run_query($res, $user_id, $params, [], false, $name);
		};
	});

	afterEach(function (): void {
		foreach (['events', 'states', 'episodes'] as $table) {
			db_execute('DROP TEMPORARY TABLE plugin_alarmmanager_' . $table);
		}

		db_execute_prepared('DELETE FROM plugin_realms WHERE id = ?', [$this->realm]);
	});

	it('lists, counts and pages only those of the devices the caller may see', function () {
		$user   = $GLOBALS['restapi_it']['restricted'];
		$events = ($this->list)('events', $user, ['page_size' => '1']);

		expect([array_column($events['data'], 'id'), $events['total']])->toBe([[3], 2]);

		$next = ($this->list)('events', $user, ['page_size' => '1', 'page_token' => $events['next_page_token']]);

		expect([array_column($next['data'], 'id'), $next['next_page_token']])->toBe([[1], '']);

		$states   = ($this->list)('states', $user);
		$episodes = ($this->list)('episodes', $user, ['order_by' => 'episode_id']);

		expect([array_column($states['data'], 'stream_key'), $states['total']])->toBe([['sa'], 1]);
		expect([array_column($episodes['data'], 'episode_id'), array_unique(array_column($episodes['data'], 'stream_key')), $episodes['total']])->toBe([['e1', 'e2'], ['sa'], 2]);
	});

	it('leaves out those without a device for a viewer who may see every device, and nothing for an administrator', function () {
		$totals = fn (int $user_id): array => array_map(fn (string $name): int => ($this->list)($name, $user_id)['total'], ['events', 'states', 'episodes']);
		$admin  = restapi_it_user($GLOBALS['restapi_it']['tag'] . '-alarms', 2, ['user_admin.php', 'alarmmanager_admin.php']);

		try {
			db_execute_prepared('REPLACE INTO user_auth_realm (realm_id, user_id) VALUES (1, ?)', [$admin]);

			expect($totals($GLOBALS['restapi_it']['full']))->toBe([4, 2, 4]);
			expect($totals($admin))->toBe([6, 3, 6]);
		} finally {
			db_execute_prepared('DELETE FROM user_auth_realm WHERE user_id = ?', [$admin]);
			db_execute_prepared('DELETE FROM user_auth WHERE id = ?', [$admin]);
		}
	});
});
