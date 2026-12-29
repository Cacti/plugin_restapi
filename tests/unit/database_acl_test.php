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

beforeEach(function (): void {
	restapi_test_reset();
});

describe('schema', function () {
	it('defines every plugin table with a primary key', function () {
		$tables = restapi_table_definitions();

		expect(array_keys($tables))->toBe(['plugin_restapi_keys', 'plugin_restapi_user_limits', 'plugin_restapi_buckets', 'plugin_restapi_usage', 'plugin_restapi_plugin_resources', 'plugin_restapi_operations', 'plugin_restapi_requests', 'plugin_restapi_locks']);

		foreach ($tables as $table => $data) {
			expect($data)->toHaveKey('primary');
			expect($data['columns'])->not->toBeEmpty();
		}

		expect(array_column($tables['plugin_restapi_keys']['columns'], 'name'))->toContain('secret_hash', 'pepper_id', 'allowed_cidrs', 'revoked_reason');
	});

	it('creates missing tables and reconciles existing ones', function () {
		$created                         = [];
		$GLOBALS['restapi_test_tables']  = function (string $table, bool $log) use (&$created): bool {
			// Missing on the first look; present after api_plugin_db_table_create().
			return !$log || $table !== 'plugin_restapi_usage';
		};

		expect(restapi_setup_tables())->toBeTrue();

		$calls = $GLOBALS['restapi_test_calls'];

		expect($calls)->toContain(['api_plugin_db_table_create', 'plugin_restapi_usage']);
		expect($calls)->toContain(['db_update_table', 'plugin_restapi_keys']);
	});

	it('reports a table it could neither create nor reconcile', function () {
		$GLOBALS['restapi_test_tables']    = false;
		$GLOBALS['restapi_test_update_ok'] = false;

		expect(restapi_setup_tables())->toBeFalse();
	});

	it('treats a failed query as no rows', function () {
		expect(restapi_rows(false))->toBe([]);
		expect(restapi_rows([['id' => 1]]))->toBe([['id' => 1]]);
		expect(restapi_row(false))->toBe([]);
		expect(restapi_row(['id' => 1]))->toBe(['id' => 1]);
	});
});

describe('row permissions', function () {
	it('restricts devices and graphs with Cacti policies unless the user has simple permissions', function () {
		expect(restapi_acl_device_sql(901))->toContain('restapi_test_policy');
		expect(restapi_acl_device_sql(901))->toContain('FROM host AS h');
		expect(restapi_acl_graph_sql(901))->toContain('restapi_test_policy');
		expect(restapi_acl_graph_sql(901))->toContain('FROM graph_templates_graph AS gtg');
	});

	it('asks Cacti for the tree query without ordering or a limit', function () {
		$GLOBALS['restapi_test_tree_sql'] = 'SELECT id FROM graph_tree WHERE id IN (1, 2)';

		expect(restapi_acl_tree_sql(902))->toBe("SELECT restapi_trees.id\n\t\tFROM (SELECT id FROM graph_tree WHERE id IN (1, 2)) AS restapi_trees");
		expect($GLOBALS['restapi_test_calls'])->toContain(['get_allowed_trees', '', -1]);
	});

	it('also finds unpublished trees while writing, keeping the tree policies', function (int $user, string $cacti, string $writing) {
		$GLOBALS['restapi_test_tree_sql'] = $cacti;

		restapi_acl_hide_disabled(false);

		try {
			expect(restapi_acl_tree_sql($user))->toBe($writing === 'SELECT 0' ? $writing : "SELECT restapi_trees.id\n\t\tFROM ($writing) AS restapi_trees");
		} finally {
			restapi_acl_hide_disabled(true);
		}

		// reads keep Cacti's published-only query, cached apart from the one for writes
		expect(restapi_acl_tree_sql($user))->toBe($cacti === '' ? 'SELECT 0' : "SELECT restapi_trees.id\n\t\tFROM ($cacti) AS restapi_trees");

		$GLOBALS['restapi_test_tree_sql'] = 'SELECT changed';

		expect(restapi_acl_tree_sql($user))->not->toContain('changed');
	})->with([
		'tree policies' => [903, 'SELECT id, name FROM graph_tree AS gt LEFT JOIN x WHERE (gt.enabled="on") AND (uap0.user_id IS NULL)', 'SELECT id, name FROM graph_tree AS gt LEFT JOIN x WHERE (uap0.user_id IS NULL)'],
		'no auth'       => [904, "SELECT id, name FROM graph_tree WHERE enabled='on' ", 'SELECT id, name FROM graph_tree  '],
		'no auth where' => [905, "SELECT id, name FROM graph_tree WHERE enabled='on' AND id > 0 ", 'SELECT id, name FROM graph_tree WHERE id > 0 '],
		'no trees'      => [906, '', 'SELECT 0'],
	]);

	it('removes every published-only condition Cacti\'s get_allowed_trees() writes', function () {
		$source = (string) file_get_contents($GLOBALS['config']['base_path'] . '/lib/auth.php');

		expect(preg_match('/^function get_allowed_trees\(.*?^}/ms', $source, $match))->toBe(1);

		$core = $match[0];

		// the fragments must still be there as Cacti writes them, and none may be left once they are removed
		expect($core)->toContain('(gt.enabled="on") AND ');

		// only Cacti 1.2.x has a second query, for installs without authentication
		if (version_compare($GLOBALS['config']['cacti_version'], '1.3', '<')) {
			expect($core)->toContain("WHERE enabled='on'");
		}

		expect(preg_match_all('/(?<!uag\.)\benabled\s*=\s*[\'"]on/', $core))->toBeGreaterThan(0);
		expect(preg_match_all('/(?<!uag\.)\benabled\s*=\s*[\'"]on/', restapi_acl_tree_unpublished($core)))->toBe(0);
	});
});
