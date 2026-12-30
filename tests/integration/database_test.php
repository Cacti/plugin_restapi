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
