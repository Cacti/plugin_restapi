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

require_once dirname(__DIR__, 2) . '/includes/intropage.php';

/**
 * Stand-ins for Intropage's registration API and Cacti's card widgets. They
 * are declared on first use, so the first test sees Intropage absent.
 *
 * @return void
 */
function restapi_test_intropage_stubs(): void {
	if (function_exists('intropage_register_panel')) {
		return;
	}

	function intropage_register_panel(array $panel) {
		$GLOBALS['restapi_test_intropage']['register'][]                  = $panel['panel_id'];
		$GLOBALS['restapi_test_intropage']['panels'][$panel['panel_id']]  = $panel;

		return $GLOBALS['restapi_test_intropage']['result'][$panel['panel_id']] ?? true;
	}

	function intropage_get_panel_registrations(string $plugin = ''): array {
		if (isset($GLOBALS['restapi_test_intropage']['throw'])) {
			throw new RuntimeException($GLOBALS['restapi_test_intropage']['throw']);
		}

		return $GLOBALS['restapi_test_intropage']['rows'] ?? [];
	}

	function intropage_unregister_panel(string $panel_id): bool {
		$GLOBALS['restapi_test_intropage']['unregister'][] = $panel_id;

		return true;
	}

	function intropage_unregister_plugin_panels(string $plugin): int {
		$GLOBALS['restapi_test_intropage']['unregister'][] = 'plugin:' . $plugin;

		return 0;
	}

	function get_panel_lines_count(string $height, int $user_id): int {
		$lines = $GLOBALS['restapi_test_intropage']['lines'] ?? 5;

		return $lines * (['double' => 2, 'triple' => 3][$height] ?? 1);
	}

	function save_panel_result(array $panel, int $user_id = 0): void {
		$GLOBALS['restapi_test_intropage']['saved'][] = [$panel, $user_id];
	}

	if (!function_exists('card_tiles')) {
		function card_tiles(array $tiles): string {
			return '<card_tiles>' . json_encode($tiles);
		}

		function card_pill(string $label, string $severity = 'none'): string {
			return '<card_pill>' . $label;
		}

		function card_gauge(float $percent, ...$args): string {
			return '<card_gauge>' . $percent;
		}

		function card_ring(float $percent, ...$args): string {
			return '<card_ring>' . $percent;
		}

		function card_bar(float $percent, ...$args): string {
			return '<card_bar>' . $percent;
		}

		function card_columns(array $values, ...$args): string {
			return '<card_columns>' . json_encode($values);
		}
	}

	if (!function_exists('number_format_i18n')) {
		function number_format_i18n(mixed $number, mixed $decimals = 0): string {
			return number_format((float) $number, (int) $decimals);
		}
	}
}

beforeEach(function (): void {
	restapi_test_reset();
	restapi_intropage_load();

	$GLOBALS['restapi_test_intropage'] = [];
});

describe('Intropage panel sync', function () {
	it('does nothing while Intropage is not installed', function () {
		restapi_intropage_sync(true);

		expect($GLOBALS['restapi_test_intropage'])->toBe([]);
		expect(restapi_intropage_lines(['height' => 'double'], 1))->toBe(5);
		expect($GLOBALS['restapi_test_settings'])->not->toHaveKey('restapi_intropage_sync');
	});

	it('registers every card once and remembers the definitions', function () {
		restapi_test_intropage_stubs();

		restapi_intropage_sync();

		expect($GLOBALS['restapi_test_intropage']['register'])->toHaveCount(13);
		expect($GLOBALS['restapi_test_settings']['restapi_intropage_sync'])->toMatch('/^[0-9a-f]{64}$/');
	});

	it('skips an unchanged sync unless forced', function () {
		restapi_test_intropage_stubs();

		restapi_intropage_sync();

		$GLOBALS['restapi_test_intropage']['rows']     = array_map(fn (array $panel): array => ['panel_id' => $panel['panel_id']], restapi_intropage_panels());
		$GLOBALS['restapi_test_intropage']['register'] = [];

		restapi_intropage_sync();

		expect($GLOBALS['restapi_test_intropage']['register'])->toBe([]);

		restapi_intropage_sync(true);

		expect($GLOBALS['restapi_test_intropage']['register'])->toHaveCount(13);
	});

	it('registers again when a panel is missing and withdraws panels no longer defined', function () {
		restapi_test_intropage_stubs();

		restapi_intropage_sync();

		$GLOBALS['restapi_test_intropage']['rows']     = [['panel_id' => 'restapi_status_config'], ['panel_id' => 'restapi_status_gone']];
		$GLOBALS['restapi_test_intropage']['register'] = [];

		restapi_intropage_sync();

		expect($GLOBALS['restapi_test_intropage']['register'])->toHaveCount(13);
		expect($GLOBALS['restapi_test_intropage']['unregister'])->toBe(['restapi_status_gone']);
	});

	it('registers again when the panel count matches but the ids do not', function () {
		restapi_test_intropage_stubs();

		restapi_intropage_sync();

		$rows = array_map(fn (array $panel): array => ['panel_id' => $panel['panel_id']], restapi_intropage_panels());

		$rows[0] = ['panel_id' => 'restapi_status_gone'];

		$GLOBALS['restapi_test_intropage']['rows']     = $rows;
		$GLOBALS['restapi_test_intropage']['register'] = [];

		restapi_intropage_sync();

		expect($GLOBALS['restapi_test_intropage']['register'])->toHaveCount(13);
		expect($GLOBALS['restapi_test_intropage']['unregister'])->toBe(['restapi_status_gone']);
	});

	it('keeps a panel an administrator disabled disabled', function () {
		restapi_test_intropage_stubs();

		$GLOBALS['restapi_test_intropage']['rows'] = [
			['panel_id' => 'restapi_status_config', 'level' => '1', 'enabled' => '0'],
			['panel_id' => 'restapi_status_keys', 'level' => '1', 'enabled' => '1'],
		];

		restapi_intropage_sync(true);

		$panels = $GLOBALS['restapi_test_intropage']['panels'];

		expect($panels['restapi_status_config']['enabled'])->toBeFalse();
		expect($panels['restapi_status_keys']['enabled'])->toBeTrue();
		expect($panels['restapi_usage_peak']['enabled'])->toBeTrue();
	});

	it('drops the shared render of a panel that was a system panel', function () {
		restapi_test_intropage_stubs();

		$GLOBALS['restapi_test_intropage']['rows'] = [
			['panel_id' => 'restapi_status_config', 'level' => '0', 'enabled' => '1'],
			['panel_id' => 'restapi_status_keys', 'level' => '1', 'enabled' => '1'],
		];

		restapi_intropage_sync(true);

		$deletes = array_values(array_filter($GLOBALS['restapi_test_sql'], fn (array $query): bool => str_starts_with($query[0], 'DELETE')));

		expect($deletes)->toHaveCount(2);
		expect($deletes[0][0])->toContain('plugin_intropage_panel_dashboard')->toContain('pd.user_id = 0');
		expect($deletes[1][0])->toContain('FROM plugin_intropage_panel_data')->toContain('user_id = 0');
		expect(array_column($deletes, 1))->toBe([['restapi_status_config'], ['restapi_status_config']]);
		expect($GLOBALS['restapi_test_intropage']['panels']['restapi_status_config']['level'])->toBe(1);
	});

	it('drops only the panel data row where Intropage has no dashboard placements', function () {
		restapi_test_intropage_stubs();

		$GLOBALS['restapi_test_tables'] = fn (string $table): bool => $table !== 'plugin_intropage_panel_dashboard';

		restapi_intropage_drop_system_row('restapi_usage_peak');

		expect(array_column($GLOBALS['restapi_test_sql'], 1))->toBe([['restapi_usage_peak']]);
	});

	it('logs a rejected panel and syncs again next time', function () {
		restapi_test_intropage_stubs();

		$GLOBALS['restapi_test_intropage']['result']['restapi_usage_peak'] = ['name too long'];

		restapi_intropage_sync();

		expect(implode("\n", $GLOBALS['restapi_test_log']))->toContain('Intropage panel restapi_usage_peak: name too long');
		expect($GLOBALS['restapi_test_settings'])->not->toHaveKey('restapi_intropage_sync');
	});

	it('syncs from the poller and logs a failure', function () {
		restapi_test_intropage_stubs();

		$GLOBALS['restapi_test_settings']['restapi_last_maintenance'] = (string) time();
		$GLOBALS['restapi_test_intropage']['throw']                   = 'intropage gone';

		restapi_poller_bottom();

		expect(implode("\n", $GLOBALS['restapi_test_log']))->toContain('Intropage panel sync failed: intropage gone');
	});

	it('forces a sync when the plugin registers its hooks', function () {
		restapi_test_intropage_stubs();

		$GLOBALS['restapi_test_db']['cell'] = '5';

		restapi_setup_registration();

		expect($GLOBALS['restapi_test_intropage']['register'])->toHaveCount(13);
	});

	it('withdraws the panels and the sync marker on uninstall', function () {
		restapi_test_intropage_stubs();

		plugin_restapi_uninstall();

		expect($GLOBALS['restapi_test_intropage']['unregister'])->toBe(['plugin:restapi']);
		expect(array_column($GLOBALS['restapi_test_sql'], 1))->toContain(['restapi_intropage_sync']);
	});
});

describe('Intropage panel definitions', function () {
	it('stays within the Intropage limits with unique ids', function () {
		$panels = restapi_intropage_panels();
		$ids    = array_column($panels, 'panel_id');

		expect($ids)->toHaveCount(13)->toBe(array_unique($ids));

		foreach ($panels as $panel) {
			expect($panel['panel_id'])->toMatch('/^restapi_(status|usage)_[a-z]+$/');
			expect(strlen($panel['panel_id']))->toBeLessThanOrEqual(50);
			expect(strlen($panel['name']))->toBeLessThanOrEqual(30);
			expect(strlen($panel['description']))->toBeLessThanOrEqual(200);
			expect(strlen($panel['update_func']))->toBeLessThanOrEqual(30);
			expect($panel['level'])->toBe(1);
			expect($panel['request_vars'])->toBe([]);
		}
	});

	it('makes every panel one column wide', function () {
		expect(array_unique(array_column(restapi_intropage_panels(), 'width')))->toBe(['quarter-panel']);
	});
});

describe('Intropage panel rendering', function () {
	it('maps card severities to alarms', function () {
		expect(restapi_intropage_alarm('down'))->toBe('red');
		expect(restapi_intropage_alarm('warn'))->toBe('yellow');
		expect(restapi_intropage_alarm('up'))->toBe('green');
		expect(restapi_intropage_alarm('none'))->toBe('grey');
	});

	it('replaces a body too large for the panel with a notice', function () {
		expect(restapi_intropage_fit('<p>ok</p>', 9))->toBe('<p>ok</p>');
		expect(restapi_intropage_fit('<p>ok!</p>', 9))->toContain('too large');
	});

	it('links the scoped panel stylesheet with the Cacti URL path and plugin version', function () {
		$GLOBALS['config']['url_path'] = '/cacti/';

		expect(restapi_intropage_css_link())->toBe("<link rel='stylesheet' href='/cacti/plugins/restapi/css/intropage.css?v=" . plugin_restapi_version()['version'] . "'>");
	});

	it('saves a Status card body without the card chrome or the Run Now button', function () {
		restapi_test_intropage_stubs();

		$GLOBALS['restapi_test_settings']['restapi_last_maintenance'] = (string) time();

		restapi_intropage_update(['id' => 7, 'panel_id' => 'restapi_status_maintenance'], 3);

		[$panel, $user_id] = $GLOBALS['restapi_test_intropage']['saved'][0];

		expect($user_id)->toBe(3);
		expect($panel['alarm'])->toBe('green');
		expect($panel['data'])->toStartWith(restapi_intropage_css_link())->toContain('<card_tiles>')->not->toContain('ccCardHeader')->not->toContain('run_maintenance');
		expect(substr_count($panel['data'], '<link '))->toBe(1);
	});

	it('shows the everyone Usage card to a REST API administrator', function () {
		restapi_test_intropage_stubs();

		$GLOBALS['restapi_test_db']['row'] = ['requests' => 10, 'throttled' => 0, 'errors' => 0, 'users' => 1, 'ips' => 1];

		restapi_intropage_update(['id' => 8, 'panel_id' => 'restapi_usage_peak'], 3);

		[$panel, $user_id] = $GLOBALS['restapi_test_intropage']['saved'][0];

		expect($user_id)->toBe(3);
		expect($panel['data'])->toContain('<card_gauge>');
		expect(substr_count($panel['data'], '<link '))->toBe(1);
		expect($panel['alarm'])->toBe('green');
	});

	it('sizes panels by the Intropage lines setting and height', function () {
		restapi_test_intropage_stubs();

		expect(restapi_intropage_lines([], 1))->toBe(5);
		expect(restapi_intropage_lines(['height' => 'normal'], 1))->toBe(5);
		expect(restapi_intropage_lines(['height' => 'double'], 1))->toBe(10);
		expect(restapi_intropage_lines(['height' => 'triple'], 1))->toBe(15);

		$GLOBALS['restapi_test_intropage']['lines'] = 10;

		expect(restapi_intropage_lines(['height' => 'normal'], 1))->toBe(10);
	});

	it('keeps a row for "+N more" when a list is cut, and at least one row of items', function () {
		expect(restapi_card_fit([1, 2, 3], 1, 3))->toBe([[1, 2, 3], 0]);
		expect(restapi_card_fit([1, 2, 3, 4], 1, 3))->toBe([[1, 2], 2]);
		expect(restapi_card_fit([1, 2, 3, 4, 5], 2, 1))->toBe([[1, 2], 3]);
		expect(restapi_card_fit([1, 2, 3, 4], 1, null))->toBe([[1, 2, 3, 4], 0]);
	});

	it('cuts the users card to a normal panel and links to the Usage tab, leaving the tab unchanged', function () {
		restapi_test_intropage_stubs();

		$GLOBALS['restapi_test_db']['assoc'] = function (string $sql): array {
			return str_contains($sql, 'MAX(m.total)') ? array_map(fn (int $id): array => ['user_id' => $id, 'username' => 'user' . $id, 'peak' => 10], range(1, 8)) : [];
		};

		restapi_intropage_update(['id' => 9, 'panel_id' => 'restapi_usage_users', 'height' => 'normal'], 3);

		$data = $GLOBALS['restapi_test_intropage']['saved'][0][0]['data'];

		expect(substr_count($data, '<card_bar>') + substr_count($data, '+4 more'))->toBe(5);
		expect($data)->toContain("href='/cacti/plugins/restapi/restapi.php?tab=usage'>+4 more</a>");

		$tab = restapi_admin_usage_card_parts('users', restapi_admin_usage_context(RESTAPI_USAGE_WINDOW, -1));

		expect(substr_count((string) $tab['body'], '<card_bar>'))->toBe(6);
		expect($tab['body'])->not->toContain('more');
	});

	it('reads the Usage aggregates once for all Usage panels', function () {
		restapi_test_intropage_stubs();

		foreach (['restapi_usage_peak', 'restapi_usage_average', 'restapi_usage_tokens'] as $panel_id) {
			restapi_intropage_update(['id' => 10, 'panel_id' => $panel_id], 3);
		}

		$totals = array_filter(array_column($GLOBALS['restapi_test_sql'], 0), fn (string $sql): bool => str_contains($sql, 'COUNT(DISTINCT u.ip)'));

		expect(count($totals))->toBeLessThanOrEqual(1);
		expect($GLOBALS['restapi_test_intropage']['saved'])->toHaveCount(3);
	});

	it('shows Status and Usage panels only to holders of REST API Admin', function () {
		restapi_test_intropage_stubs();

		$GLOBALS['restapi_test_denied_realms'] = [restapi_realm_id('restapi_admin.php')];

		foreach (['restapi_status_config', 'restapi_usage_peak'] as $panel_id) {
			$parts = restapi_intropage_render($panel_id, 4);

			expect($parts['severity'])->toBe('none');
			expect($parts['body'])->toContain('REST API Admin');
		}

		restapi_intropage_update(['id' => 11, 'panel_id' => 'restapi_status_config'], 5);

		$panel = $GLOBALS['restapi_test_intropage']['saved'][0][0];

		expect($panel['alarm'])->toBe('grey');
		expect($panel['data'])->toContain('REST API Admin')->not->toContain('restapiKv')->not->toContain('<card_');
	});

	it('shows no card to the system user', function () {
		expect(restapi_intropage_render('restapi_status_config', 0)['body'])->toContain('REST API Admin');
	});

	it('answers a panel that is not a known card with a notice', function () {
		foreach (['restapi_status_gone', 'monitor_fleet_down'] as $panel_id) {
			expect(restapi_intropage_render($panel_id, 3))->toBe(['severity' => 'none', 'body' => "<p class='ccEmpty'>This card is no longer available.</p>"]);
		}
	});
});
