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

	$GLOBALS['config']['url_path'] = '/cacti/';

	unset($_SESSION['cacti_remembers'], $_SESSION['sess_user_id']);
});

afterEach(function (): void {
	unset($_SESSION['cacti_remembers'], $_SESSION['sess_user_id']);
});

describe('the page timer Cacti arms for the API pages', function () {
	it('logs out after the session lifetime', function () {
		expect(restapi_core_page_timer())->toBe(['seconds' => (int) ini_get('session.gc_maxlifetime'), 'page' => '/cacti/logout.php?action=timeout', 'logout' => true]);
	});

	it('logs out after the user\'s own auto logout time, for a console user', function () {
		$GLOBALS['restapi_test_settings']['user:user_auto_logout_time'] = '600';

		expect(restapi_core_page_timer())->toBe(['seconds' => 600, 'page' => '/cacti/logout.php?action=timeout', 'logout' => true]);

		$GLOBALS['restapi_test_denied_realms'] = [8];

		expect(restapi_core_page_timer()['seconds'])->toBe((int) ini_get('session.gc_maxlifetime'));
	});

	it('never times out a remembered session, the guest user or Basic authentication', function () {
		$never = ['seconds' => 99999999, 'page' => '', 'logout' => false];

		$GLOBALS['restapi_test_settings']['auth_cache_enabled'] = 'on';
		$_SESSION['cacti_remembers']                            = true;

		expect(restapi_core_page_timer())->toBe($never);

		restapi_test_reset();
		unset($_SESSION['cacti_remembers']);

		$GLOBALS['restapi_test_settings']['guest_user'] = '3';
		$_SESSION['sess_user_id']                       = 3;

		expect(restapi_core_page_timer())->toBe($never);

		restapi_test_reset();
		unset($_SESSION['sess_user_id']);

		$GLOBALS['restapi_test_settings']['auth_method'] = '2';

		expect(restapi_core_page_timer())->toBe($never);
	});

	it('is put back only when another page\'s timer was left in place', function () {
		$node = trim((string) shell_exec('command -v node 2>/dev/null'));

		if ($node === '') {
			$this->markTestSkipped('Node.js is not installed');
		}

		exec(escapeshellarg($node) . ' ' . escapeshellarg(dirname(__DIR__) . '/js/page_timer_reset.cjs') . ' 2>&1', $output, $status);

		expect($status)->toBe(0, implode("\n", $output));
	});
});
