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

/*
 * Intropage panels: every card of the API tab's Status and Usage dashboards
 * is registered as an Intropage panel while Intropage is installed. Every
 * panel is a per user panel shown only to holders of REST API Admin, like
 * the Status and Usage tabs. Not to be confused with
 * includes/plugins/intropage.php, which serves Intropage data through the API.
 */

// Intropage keeps panel HTML in a MySQL TEXT column.
const RESTAPI_INTROPAGE_MAX_HTML = 60000;

/**
 * Load what the card renderers need. Intropage includes this file on its
 * own, from the poller and from the dashboard.
 *
 * @return void
 */
function restapi_intropage_load(): void {
	include_once(__DIR__ . '/loader.php');
	include_once(__DIR__ . '/ui.php');
	include_once(__DIR__ . '/cards.php');
	include_once(__DIR__ . '/page_admin.php');
}

/**
 * The panel definitions: one per card of the Status and Usage dashboards.
 * Every panel is one Intropage column wide, like the core panels.
 *
 * @return array<int,array<string,mixed>>
 */
function restapi_intropage_panels(): array {
	restapi_intropage_load();

	$panels = [];

	foreach (['status', 'usage'] as $dash) {
		foreach (restapi_admin_card_catalog($dash) as $key => $title) {
			$description = $dash === 'status'
				? __('The %s card of API > Status.', $title, 'restapi')
				: __('The %s card of API > Usage for all users, over the last %d minutes.', $title, RESTAPI_USAGE_WINDOW, 'restapi');

			// Intropage limits are in bytes; a translation must not be cut mid character.
			$panels[] = [
				'panel_id'     => 'restapi_' . $dash . '_' . $key,
				'plugin'       => 'restapi',
				'name'         => mb_strcut($title, 0, 30, 'UTF-8'),
				'description'  => mb_strcut($description, 0, 200, 'UTF-8'),
				'class'        => 'restapi',
				'level'        => defined('PANEL_USER') ? PANEL_USER : 1,
				'width'        => 'quarter-panel',
				'height'       => 'normal',
				'refresh'      => 300,
				'trefresh'     => 0,
				'update_func'  => 'restapi_intropage_update',
				'include_file' => 'plugins/restapi/includes/intropage.php',
				'enabled'      => true,
				'request_vars' => [],
			];
		}
	}

	return $panels;
}

/**
 * Register the panels with Intropage. Cheap when nothing changed: the
 * definitions and plugin version are hashed and compared with the last
 * successful sync. Panels registered earlier that are no longer defined
 * are withdrawn, a panel an administrator disabled stays disabled, and a
 * panel that was a system panel loses its shared render (see
 * restapi_intropage_drop_system_row()).
 *
 * @param bool $force Register even when nothing changed.
 *
 * @return void
 */
function restapi_intropage_sync(bool $force = false): void {
	if (!function_exists('intropage_register_panel') || !function_exists('intropage_get_panel_registrations')) {
		return;
	}

	$panels     = restapi_intropage_panels();
	$info       = plugin_restapi_version();
	$hash       = hash('sha256', (string) json_encode($panels) . ($info['version'] ?? ''));
	$current    = restapi_rows(intropage_get_panel_registrations('restapi'));
	$ids        = restapi_str_list(array_column($panels, 'panel_id'));
	$registered = restapi_str_list(array_column($current, 'panel_id'));

	sort($ids);
	sort($registered);

	if (!$force && read_config_option('restapi_intropage_sync') === $hash && $registered === $ids) {
		return;
	}

	foreach ($registered as $panel_id) {
		if (!in_array($panel_id, $ids, true) && function_exists('intropage_unregister_panel')) {
			intropage_unregister_panel($panel_id);
		}
	}

	$rows = array_column($current, null, 'panel_id');
	$ok   = true;

	foreach ($panels as $panel) {
		$row = $rows[restapi_str($panel['panel_id'])] ?? null;

		if ($row !== null) {
			$panel['enabled'] = (bool) restapi_int($row['enabled'] ?? 1);
		}

		$result = intropage_register_panel($panel);

		if ($result !== true) {
			$ok = false;

			cacti_log('WARNING: RESTAPI could not register Intropage panel ' . restapi_str($panel['panel_id']) . ': ' . implode(' ', restapi_str_list($result)), false, 'RESTAPI');
		} elseif ($row !== null && restapi_int($row['level'] ?? 1) === 0) {
			restapi_intropage_drop_system_row(restapi_str($panel['panel_id']));
		}
	}

	if ($ok) {
		set_config_option('restapi_intropage_sync', $hash);
	}
}

/**
 * Remove the shared render of a panel that was registered as a system
 * panel. Intropage serves a user the user 0 row before their own, and
 * re-registering does not remove it, so without this every user granted
 * the panel would keep seeing the render made for no user in particular.
 * Dashboard placements of that row go with it; users add the panel again.
 *
 * @param string $panel_id Panel id.
 *
 * @return void
 */
function restapi_intropage_drop_system_row(string $panel_id): void {
	if (db_table_exists('plugin_intropage_panel_dashboard')) {
		db_execute_prepared('DELETE pda
			FROM plugin_intropage_panel_dashboard AS pda
			INNER JOIN plugin_intropage_panel_data AS pd
			ON pd.id = pda.panel_id
			WHERE pd.panel_id = ?
			AND pd.user_id = 0',
			[$panel_id]);
	}

	db_execute_prepared('DELETE FROM plugin_intropage_panel_data
		WHERE panel_id = ?
		AND user_id = 0',
		[$panel_id]);
}

/**
 * Withdraw every panel from Intropage, on uninstall.
 *
 * @return void
 */
function restapi_intropage_unregister(): void {
	if (function_exists('intropage_unregister_plugin_panels')) {
		intropage_unregister_plugin_panels('restapi');
	}

	db_execute_prepared('DELETE FROM settings
		WHERE name = ?',
		['restapi_intropage_sync']);
}

/**
 * Intropage alarm colour of a card severity.
 *
 * @param string $severity Card severity.
 *
 * @return string red|yellow|green|grey
 */
function restapi_intropage_alarm(string $severity): string {
	return match ($severity) {
		'down', 'crit', 'error' => 'red',
		'warn'                  => 'yellow',
		'up', 'ok'              => 'green',
		default                 => 'grey',
	};
}

/**
 * The dashboard and card key of a panel id.
 *
 * @param string $panel_id Panel id, such as restapi_status_config.
 *
 * @return array{0:string,1:string}|null Null when the panel is not one of ours.
 */
function restapi_intropage_card(string $panel_id): ?array {
	if (!preg_match('/^restapi_(status|usage)_([a-z]+)$/', $panel_id, $match)) {
		return null;
	}

	return [$match[1], $match[2]];
}

/**
 * Rows a panel has room for, as Intropage sizes its own panels: the user's
 * Number of Lines (5 by default), doubled or tripled for taller panels.
 *
 * @param array<string,mixed> $panel   Intropage panel.
 * @param int                 $user_id Intropage user.
 *
 * @return int
 */
function restapi_intropage_lines(array $panel, int $user_id): int {
	return function_exists('get_panel_lines_count') ? restapi_int(get_panel_lines_count(restapi_str($panel['height'] ?? 'normal'), $user_id)) : 5;
}

/**
 * The all-users Usage context the Usage panels share. Intropage collects
 * the seven panels for every administrator in one run, so the aggregates
 * are read once per minute of a run rather than once per panel and user.
 *
 * @return array{window:int,drill:int,requests:int,throttled:int,errors:int,users:int,ips:int,average:float|int,peak:int,current:int,series:array<int,float>,rpm:int,burst:int,level:float}
 */
function restapi_intropage_usage_context(): array {
	static $cache = [];

	$minute = intdiv(time(), 60);

	if (!isset($cache[$minute])) {
		$cache = [$minute => restapi_admin_usage_context(RESTAPI_USAGE_WINDOW, -1)];
	}

	return $cache[$minute];
}

/**
 * The body and severity a panel shows to a user: only holders of REST API
 * Admin see a card, as only they see the Status and Usage tabs. Status
 * cards are at most four rows, within the smallest panel; Usage cards are
 * cut to $rows.
 *
 * The check runs whenever Intropage renders the panel for the user, so an
 * administrator who loses the realm keeps the stored render until the
 * panel's next refresh (at most its 5 minute interval). That is accepted:
 * the render holds only what they could see moments before, and the next
 * refresh replaces it with the permission notice.
 *
 * @param string $panel_id Panel id.
 * @param int    $user_id  Intropage user, 0 for a system panel.
 * @param int    $rows     Rows the panel has room for.
 *
 * @return array{severity:string,body:string}
 */
function restapi_intropage_render(string $panel_id, int $user_id, int $rows = 5): array {
	$card  = restapi_intropage_card($panel_id);
	$parts = null;

	if ($card !== null && ($user_id <= 0 || !restapi_user_is_admin($user_id))) {
		return [
			'severity' => 'none',
			'body'     => "<p class='ccEmpty'>" . __('REST API panels are shown to users with the REST API Admin permission.', 'restapi') . '</p>',
		];
	}

	if ($card !== null) {
		$parts = $card[0] === 'status'
			? restapi_admin_status_card_parts($card[1], true)
			: restapi_admin_usage_card_parts($card[1], restapi_intropage_usage_context(), $rows);
	}

	return $parts ?? [
		'severity' => 'none',
		'body'     => "<p class='ccEmpty'>" . __('This card is no longer available.', 'restapi') . '</p>',
	];
}

/**
 * Panel HTML that fits Intropage's data column: the card body, or a short
 * notice when the body is too large.
 *
 * @param string $html Card body.
 * @param int    $max  Largest size in bytes.
 *
 * @return string
 */
function restapi_intropage_fit(string $html, int $max = RESTAPI_INTROPAGE_MAX_HTML): string {
	if (strlen($html) <= $max) {
		return $html;
	}

	return "<p class='ccEmpty'>" . __('This card is too large for a dashboard panel. Open it on the API tab.', 'restapi') . '</p>';
}

/**
 * The stylesheet link every panel starts with: Intropage loads only the
 * Card API stylesheet, and the Configuration card uses the plugin's
 * key/value table. css/intropage.css holds only rules scoped to restapi
 * classes, so nothing leaks into the dashboard.
 *
 * @return string
 */
function restapi_intropage_css_link(): string {
	global $config;

	$info = plugin_restapi_version();
	$url  = restapi_str($config['url_path'] ?? '/') . 'plugins/restapi/css/intropage.css?v=' . rawurlencode($info['version'] ?? '');

	return "<link rel='stylesheet' href='" . html_escape($url) . "'>";
}

/**
 * Intropage update function of every panel: renders the card body and
 * saves it as the panel's data.
 *
 * @param array<string,mixed> $panel   Intropage panel (panel_id, id, ...).
 * @param int                 $user_id Intropage user, 0 for a system panel.
 *
 * @return void
 */
function restapi_intropage_update(array $panel, int $user_id): void {
	restapi_intropage_load();

	$parts = restapi_intropage_render(restapi_str($panel['panel_id'] ?? ''), $user_id, restapi_intropage_lines($panel, $user_id));
	$link  = restapi_intropage_css_link();

	$panel['data']  = $link . restapi_intropage_fit($parts['body'], RESTAPI_INTROPAGE_MAX_HTML - strlen($link));
	$panel['alarm'] = restapi_intropage_alarm($parts['severity']);

	if (function_exists('save_panel_result')) {
		save_panel_result($panel, $user_id);
	}
}
