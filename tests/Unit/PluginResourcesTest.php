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
 * The bootstrap enables two plugins: "testplugin", which publishes one
 * resource through the restapi_resources hook, and "backup", which has
 * built-in support (its table columns come from the information_schema stub).
 */

beforeEach(function (): void {
	restapi_test_reset();
});

describe('plugin resources', function () {
	it('records hook resources and serves them only once approved', function () {
		$all = restapi_plugin_resources(true);

		expect($all)->toHaveKey('plugins/testplugin/boxes');
		expect($all['plugins/testplugin/boxes']['scope'])->toBe('plugin:testplugin');
		expect($all['plugins/testplugin/boxes']['schema'])->toBe('Testplugin.Boxes');
		expect($all['plugins/testplugin/boxes']['_approved'])->toBeFalse();
		expect(restapi_plugin_resources())->not->toHaveKey('plugins/testplugin/boxes');
	});

	it('serves built-in resources of enabled plugins, fitted to the installed schema', function () {
		$all = restapi_builtin_resources(true);

		expect($all)->toHaveKey('plugins/backup/backups');
		expect($all['plugins/backup/backups']['_reason'])->toBe('');
		expect(restapi_builtin_resources())->toHaveKey('plugins/backup/backups');
		expect(restapi_registry())->toHaveKey('plugins/backup/backups');
	});

	it('reads each table\'s columns with one query per connection', function () {
		$schema = restapi_builtin_schema(['backups', 'restapi_missing_table'], '');

		expect(array_keys($schema['backups']))->toContain('filename', 'backup_date');
		expect($schema['restapi_missing_table'])->toBe([]);
	});
});

describe('OpenAPI document', function () {
	it('describes core, built-in plugin and meta paths for the caller', function () {
		$spec = restapi_openapi_spec(1);

		expect($spec['openapi'])->toBe('3.1.0');
		expect($spec['info']['description'])->toContain('per_page');
		expect($spec['paths'])->toHaveKey('/devices');
		expect($spec['paths'])->toHaveKey('/plugins/backup/backups');
		expect($spec['paths'])->toHaveKey('/me');

		$tags = array_column($spec['tags'], 'description', 'name');

		expect($tags['Backup'])->toBe('Data of the backup plugin (built-in support).');
	});
});

describe('SQL resources', function () {
	it('selects only the requested fields and counts the matches', function () {
		$GLOBALS['restapi_test_db']['assoc'] = [['id' => '4', 'name' => 'Cisco Router']];
		$GLOBALS['restapi_test_db']['cell']  = '1';

		$result = restapi_run_query(restapi_resource('device-templates'), 1, ['fields' => 'id,name']);

		expect($result['total'])->toBe(1);
		expect($result['data'][0]['id'])->toBe(4);
		expect($result['data'][0]['name'])->toBe('Cisco Router');
	});

	it('turns a failed query into a 500 problem', function () {
		$GLOBALS['restapi_test_db']['assoc'] = false;

		expect(fn () => restapi_run_query(restapi_resource('device-templates'), 1, []))
			->toThrow(RestApiError::class, 'The query could not be completed');
	});
});

describe('user limits', function () {
	it('uses a per user override when one exists', function () {
		$GLOBALS['restapi_test_db']['row'] = ['rpm' => '30', 'burst' => '0'];

		expect(restapi_user_limits(7))->toBe(['rpm' => 30, 'burst' => 30, 'override' => true]);
	});

	it('falls back to the system defaults', function () {
		$limits = restapi_user_limits(7);

		expect($limits['override'])->toBeFalse();
		expect($limits['rpm'])->toBeGreaterThan(0);
	});
});
