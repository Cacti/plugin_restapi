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

/**
 * Temporary plugin directory with a manifest.json and the given files.
 *
 * @param array<string,mixed> $manifest Manifest content, or null for none.
 * @param array<int,string>   $files    Relative paths to create (trailing / for directories).
 *
 * @return string
 */
function prune_test_dir(?array $manifest, array $files = []): string {
	$dir = sys_get_temp_dir() . '/restapi-prune-' . bin2hex(random_bytes(6));

	mkdir($dir);

	if ($manifest !== null) {
		file_put_contents($dir . '/manifest.json', json_encode($manifest));
	}

	foreach ($files as $file) {
		if (str_ends_with($file, '/')) {
			mkdir($dir . '/' . $file, 0777, true);
		} else {
			if (!is_dir(dirname($dir . '/' . $file))) {
				mkdir(dirname($dir . '/' . $file), 0777, true);
			}

			file_put_contents($dir . '/' . $file, 'x');
		}
	}

	return $dir;
}

afterEach(function () {
	foreach (glob(sys_get_temp_dir() . '/restapi-prune-*') ?: [] as $dir) {
		if (is_dir($dir . '/locked')) {
			chmod($dir . '/locked', 0777);
		}

		restapi_rmtree($dir);
	}
});

describe('manifest pruning', function () {
	it('removes tombstones, the tests tree and phpunit.xml but keeps shipped and whitelisted files', function () {
		$dir = prune_test_dir(
			['tombstones' => ['composer.json', 'vendor/'], 'expected' => ['manifest.json', 'setup.php', 'includes/'], 'whitelist' => ['config.php']],
			['composer.json', 'vendor/autoload.php', 'vendor/sub/x.php', 'tests/unit/a.php', 'phpunit.xml', 'setup.php', 'includes/a.php', 'config.php', '.gitattributes']
		);

		restapi_prune_files($dir);

		expect(file_exists($dir . '/composer.json'))->toBeFalse();
		expect(is_dir($dir . '/vendor'))->toBeFalse();
		expect(is_dir($dir . '/tests'))->toBeFalse();
		expect(file_exists($dir . '/phpunit.xml'))->toBeFalse();
		expect(file_exists($dir . '/setup.php'))->toBeTrue();
		expect(file_exists($dir . '/includes/a.php'))->toBeTrue();
		expect(file_exists($dir . '/config.php'))->toBeTrue();
		expect(file_exists($dir . '/.gitattributes'))->toBeTrue();
		expect($GLOBALS['restapi_test_log'])->toBe([]);
	});

	it('never prunes a whitelisted path or anything below it', function () {
		$dir = prune_test_dir(['tombstones' => ['data/', 'data/cache.txt'], 'expected' => [], 'whitelist' => ['data']], ['data/cache.txt']);

		restapi_prune_files($dir);

		expect(file_exists($dir . '/data/cache.txt'))->toBeTrue();
	});

	it('refuses tombstones that try to leave the plugin directory', function () {
		$outside = prune_test_dir(null, ['victim.txt']);
		$dir     = prune_test_dir(['tombstones' => ['../' . basename($outside) . '/victim.txt', 'link/'], 'expected' => [], 'whitelist' => []]);

		symlink($outside, $dir . '/link');

		restapi_prune_files($dir);

		expect(file_exists($outside . '/victim.txt'))->toBeTrue();
		expect(implode("\n", $GLOBALS['restapi_test_log']))->toContain('traversal segment');
	});

	it('refuses a symlinked tombstone that resolves outside the plugin directory', function () {
		$outside = prune_test_dir(null, ['victim.txt']);
		$dir     = prune_test_dir(['tombstones' => ['escape/victim.txt'], 'expected' => [], 'whitelist' => []]);

		symlink($outside, $dir . '/escape');

		restapi_prune_files($dir);

		expect(file_exists($outside . '/victim.txt'))->toBeTrue();
		expect(implode("\n", $GLOBALS['restapi_test_log']))->toContain('outside the plugin directory');
	});

	it('removes a tombstoned symlink without following it', function () {
		$outside = prune_test_dir(null, ['keep.txt']);
		$dir     = prune_test_dir(['tombstones' => ['old-link'], 'expected' => [], 'whitelist' => []]);

		symlink($outside, $dir . '/old-link');

		restapi_prune_files($dir);

		expect(is_link($dir . '/old-link'))->toBeFalse();
		expect(file_exists($outside . '/keep.txt'))->toBeTrue();
	});

	it('logs files it cannot remove and entries the manifest does not describe', function () {
		$dir = prune_test_dir(['tombstones' => ['locked/'], 'expected' => ['setup.php'], 'whitelist' => []], ['locked/inner/file.txt', 'locked/direct.txt', 'stray.txt', 'setup.php']);

		chmod($dir . '/locked', 0555);

		restapi_prune_files($dir);

		$log = implode("\n", $GLOBALS['restapi_test_log']);

		expect($log)->toContain('could not remove locked');
		expect($log)->toContain('not described in manifest.json: stray.txt');
		expect(file_exists($dir . '/stray.txt'))->toBeTrue();
	});

	it('does nothing without a manifest or in a development checkout', function () {
		$plain = prune_test_dir(null, ['tests/a.php']);
		$git   = prune_test_dir(['tombstones' => [], 'expected' => [], 'whitelist' => []], ['.git/HEAD', 'tests/a.php']);

		restapi_prune_files($plain);
		restapi_prune_files($git);

		expect(file_exists($plain . '/tests/a.php'))->toBeTrue();
		expect(file_exists($git . '/tests/a.php'))->toBeTrue();
	});

	it('warns and stops when manifest.json is not valid JSON', function () {
		$dir = prune_test_dir(null, ['tests/a.php']);

		file_put_contents($dir . '/manifest.json', '{not json');

		restapi_prune_files($dir);

		expect(file_exists($dir . '/tests/a.php'))->toBeTrue();
		expect(implode("\n", $GLOBALS['restapi_test_log']))->toContain('could not be parsed');
	});
});

describe('upgrade', function () {
	it('reconciles tables, settings, hooks and files when the version changes', function () {
		$dir = prune_test_dir(['tombstones' => ['composer.json'], 'expected' => [], 'whitelist' => []], ['composer.json']);

		$_SERVER['PHP_SELF']                   = '/cacti/plugins.php';
		$GLOBALS['restapi_test_db']['cell']    = '1.0.0';

		restapi_check_upgrade($dir);

		$calls = array_column($GLOBALS['restapi_test_calls'], 0);

		expect($calls)->toContain('api_plugin_register_hook');
		expect($calls)->toContain('api_plugin_enable_hooks');
		expect($calls)->toContain('db_update_table');
		expect(file_exists($dir . '/composer.json'))->toBeFalse();
		expect(implode("\n", array_column($GLOBALS['restapi_test_sql'], 0)))->toContain('UPDATE plugin_config');
	});

	it('gives a newly added REST API Edit realm to the admin account only', function () {
		$_SERVER['PHP_SELF']                              = '/cacti/index.php';
		$_SESSION['sess_user_id']                         = 9;
		$GLOBALS['restapi_test_settings']['admin_user']   = 1;
		$registered                                       = false;

		// the plugin row still records 1.2.1, and the Edit realm gets id 63 once registered
		$GLOBALS['restapi_test_db']['cell'] = function (string $sql) use (&$registered) {
			if (str_contains($sql, 'plugin_realms')) {
				return $registered ? 63 : false;
			}

			return '1.2.1';
		};

		$GLOBALS['restapi_test_register_realm'] = function (string $file) use (&$registered): void {
			$registered = $registered || $file === 'restapi_edit.php';
		};

		restapi_check_upgrade(prune_test_dir(null));

		unset($_SESSION['sess_user_id']);

		$edit = array_values(array_filter($GLOBALS['restapi_test_calls'], static fn (array $call): bool => $call[0] === 'api_plugin_register_realm' && $call[1] === 'restapi_edit.php'));

		expect($edit)->toBe([['api_plugin_register_realm', 'restapi_edit.php', false]]);

		$grants = array_values(array_filter($GLOBALS['restapi_test_sql'], static fn (array $query): bool => str_contains($query[0], 'user_auth_realm')));

		expect($grants)->toHaveCount(1);
		expect($grants[0][1])->toBe([1, 163]);
	});

	it('leaves the REST API Edit grants alone when the realm already exists', function () {
		$_SERVER['PHP_SELF']                            = '/cacti/index.php';
		$GLOBALS['restapi_test_settings']['admin_user'] = 1;
		$GLOBALS['restapi_test_db']['cell']             = static fn (string $sql): mixed => str_contains($sql, 'plugin_realms') ? 63 : '1.2.1';

		restapi_check_upgrade(prune_test_dir(null));

		expect(array_filter($GLOBALS['restapi_test_sql'], static fn (array $query): bool => str_contains($query[0], 'user_auth_realm')))->toBe([]);
	});

	it('does nothing on other pages or when the version is unchanged', function () {
		$_SERVER['PHP_SELF']                   = '/cacti/graph_view.php';

		restapi_check_upgrade();

		$_SERVER['PHP_SELF']                   = '/cacti/plugins.php';
		$GLOBALS['restapi_test_db']['cell']    = plugin_restapi_version()['version'];

		restapi_check_upgrade();

		expect($GLOBALS['restapi_test_calls'])->toBe([]);
	});

	it('adds a missing column of the keys table although the version is unchanged', function (bool $ok, string $log) {
		$_SERVER['PHP_SELF']                  = '/cacti/index.php';
		$GLOBALS['restapi_test_db']['cell']   = plugin_restapi_version()['version'];
		$GLOBALS['restapi_test_key_column']   = false;
		$GLOBALS['restapi_test_update_ok']    = $ok;

		restapi_check_upgrade();

		// the tables only: hooks, realms and files belong to a new version
		expect(array_values(array_unique(array_column($GLOBALS['restapi_test_calls'], 0))))->toBe(['db_update_table']);
		expect(end($GLOBALS['restapi_test_log']))->toContain($log);
	})->with([
		'done'   => [true, 'NOTE: RESTAPI tables were updated'],
		'failed' => [false, 'WARNING: RESTAPI tables could not be updated'],
	]);

	it('does not touch the own database of a data collector that is cut off', function () {
		global $config;

		$before = $config;

		$config['poller_id']                = 2;
		$config['connection']               = 'offline';
		$_SERVER['PHP_SELF']                = '/cacti/index.php';
		$GLOBALS['restapi_test_db']['cell'] = plugin_restapi_version()['version'];
		$GLOBALS['restapi_test_key_column'] = false;

		try {
			restapi_check_upgrade();

			expect($GLOBALS['restapi_test_calls'])->toBe([]);

			$config['connection'] = 'online';

			restapi_check_upgrade();

			expect(array_column($GLOBALS['restapi_test_calls'], 0))->toContain('db_update_table');
		} finally {
			$config = $before;
		}
	});
});
