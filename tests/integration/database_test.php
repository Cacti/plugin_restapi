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
