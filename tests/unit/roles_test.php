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

beforeEach(function (): void {
	restapi_test_reset();
});

afterEach(function (): void {
	unset($GLOBALS['user_auth_roles']);
});

describe('user permission sections', function () {
	it('puts REST API User under Normal User and REST API Admin under System Administration', function () {
		$GLOBALS['user_auth_roles'] = [
			'Normal User'            => [7, 19],
			'General Administration' => [8, 3],
			'System Administration'  => [8, 15],
		];

		$GLOBALS['restapi_test_db']['assoc'] = [
			['realm' => '105', 'file' => 'restapi.php,restapi_keys.php,docs.php'],
			['realm' => '106', 'file' => 'restapi_admin.php'],
			['realm' => '107', 'file' => 'something_else.php'],
		];

		restapi_augment_roles();
		restapi_augment_roles();

		expect($GLOBALS['user_auth_roles'])->toBe([
			'Normal User'            => [7, 19, 105],
			'General Administration' => [8, 3],
			'System Administration'  => [8, 15, 106],
		]);

		[$sql, $params] = end($GLOBALS['restapi_test_sql']);

		expect($sql)->toContain('FROM plugin_realms');
		expect($params)->toBe(['restapi']);
	});

	it('does nothing before Cacti has defined its roles', function () {
		unset($GLOBALS['user_auth_roles']);

		restapi_augment_roles();

		expect($GLOBALS['restapi_test_sql'])->toBe([]);
		expect(isset($GLOBALS['user_auth_roles']))->toBeFalse();
	});

	it('places the realms from the config_arrays hook', function () {
		$GLOBALS['user_auth_roles']          = ['Normal User' => [7], 'System Administration' => [8]];
		$GLOBALS['restapi_test_db']['assoc'] = [['realm' => '105', 'file' => 'restapi.php,restapi_keys.php,docs.php']];

		restapi_config_arrays();

		expect($GLOBALS['user_auth_roles']['Normal User'])->toBe([7, 105]);
	});
});
