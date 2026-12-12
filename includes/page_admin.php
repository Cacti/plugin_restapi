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

// Administration sub-tabs: usage, keys, limits, plugin resources and status.

// The Usage window in minutes when none is chosen.
const RESTAPI_USAGE_WINDOW = 15;

/**
 * Handle an administrative POST and redirect back to the tab.
 *
 * @param string $action  Action.
 * @param int    $user_id Administrator.
 *
 * @return never
 */
function restapi_admin_post(string $action, int $user_id): never {
	if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
		header('Allow: POST');
		http_response_code(405);

		exit;
	}

	// csrf-magic documents csrf_check() as returning true; it returns false for a bad token.
	/** @var bool $csrf_ok */
	$csrf_ok = csrf_check(false);

	if (!$csrf_ok) {
		http_response_code(403);

		exit;
	}

	$tab = 'usage';

	switch ($action) {
		case 'revoke_key':
			$tab = 'keys';

			if (restapi_key_revoke(restapi_int(get_filter_request_var('id')), $user_id, 'revoked by administrator')) {
				raise_message('restapi_ok', __('The key was revoked.', 'restapi'), MESSAGE_LEVEL_INFO);
			}

			break;
		case 'save_limit':
			$tab    = 'limits';
			$target = restapi_int(get_filter_request_var('user_id'));
			$rpm    = restapi_int(get_filter_request_var('rpm'));
			$burst  = restapi_int(get_filter_request_var('burst'));

			$exists = db_fetch_cell_prepared('SELECT id
				FROM user_auth
				WHERE id = ?',
				[$target]);

			if (empty($exists) || $rpm < 0 || $burst < 0) {
				raise_message('restapi_err', __('Choose a user and non negative limits.', 'restapi'), MESSAGE_LEVEL_ERROR);

				break;
			}

			db_execute_prepared('REPLACE INTO plugin_restapi_user_limits
				(user_id, rpm, burst, blocked, notes, updated, updated_by)
				VALUES (?, ?, ?, ?, ?, NOW(), ?)',
				[$target, $rpm, $burst, isset_request_var('blocked') ? 'on' : '', mb_substr(restapi_str(get_nfilter_request_var('notes')), 0, 255), $user_id]);

			db_execute_prepared('DELETE FROM plugin_restapi_buckets
				WHERE scope = ?',
				['user:' . $target]);

			restapi_audit('limit.save', $target, 0, $user_id, ['rpm' => $rpm, 'burst' => $burst, 'blocked' => isset_request_var('blocked') ? 'on' : '']);
			raise_message('restapi_ok', __('Limit saved.', 'restapi'), MESSAGE_LEVEL_INFO);

			break;
		case 'save_page_size':
			$tab     = 'limits';
			$default = get_nfilter_request_var('page_size_default');
			$max     = get_nfilter_request_var('page_size_max');

			if (!restapi_page_size_save($default, $max)) {
				raise_message('restapi_err', __('Page sizes must be whole numbers from 1 to %s, and the default cannot exceed the maximum.', number_format_i18n(RESTAPI_PAGE_SIZE_CEILING), 'restapi'), MESSAGE_LEVEL_ERROR);

				break;
			}

			restapi_audit('page_size.save', 0, 0, $user_id, ['default' => restapi_int($default), 'max' => restapi_int($max)]);
			raise_message('restapi_ok', __('Row limits saved.', 'restapi'), MESSAGE_LEVEL_INFO);

			break;
		case 'delete_limit':
			$tab    = 'limits';
			$target = restapi_int(get_filter_request_var('user_id'));

			db_execute_prepared('DELETE FROM plugin_restapi_user_limits
				WHERE user_id = ?',
				[$target]);

			restapi_audit('limit.delete', $target, 0, $user_id);
			raise_message('restapi_ok', __('The user now uses the default limits.', 'restapi'), MESSAGE_LEVEL_INFO);

			break;
		case 'approve':
		case 'unapprove':
			$tab      = 'resources';
			$plugin   = restapi_str(get_nfilter_request_var('plugin'));
			$resource = restapi_str(get_nfilter_request_var('resource'));

			$row = restapi_row(db_fetch_row_prepared('SELECT fingerprint, last_error
				FROM plugin_restapi_plugin_resources
				WHERE plugin = ?
				AND resource = ?',
				[$plugin, $resource]));

			if (!cacti_sizeof($row)) {
				break;
			}

			if ($action === 'approve' && $row['last_error'] === '') {
				db_execute_prepared('UPDATE plugin_restapi_plugin_resources
					SET approved = "on", approved_fp = fingerprint, approved_by = ?, approved_at = NOW()
					WHERE plugin = ?
					AND resource = ?',
					[$user_id, $plugin, $resource]);

				raise_message('restapi_ok', __('Resource approved.', 'restapi'), MESSAGE_LEVEL_INFO);
			} elseif ($action === 'unapprove') {
				db_execute_prepared('UPDATE plugin_restapi_plugin_resources
					SET approved = "", approved_fp = "", approved_by = ?, approved_at = NOW()
					WHERE plugin = ?
					AND resource = ?',
					[$user_id, $plugin, $resource]);

				raise_message('restapi_ok', __('Resource hidden from the API.', 'restapi'), MESSAGE_LEVEL_INFO);
			}

			restapi_audit('resource.' . $action, 0, 0, $user_id, ['resource' => $plugin . '/' . $resource]);

			break;
		case 'builtin_hide':
		case 'builtin_show':
			$tab    = 'resources';
			$path   = restapi_str(get_nfilter_request_var('path'));
			$known  = restapi_builtin_resources(true);
			$hidden = restapi_builtin_hidden();

			if (!isset($known[$path])) {
				break;
			}

			$hidden = array_values(array_diff($hidden, [$path]));

			if ($action === 'builtin_hide') {
				$hidden[] = $path;
			}

			set_config_option('restapi_builtin_hidden', implode(',', $hidden));

			restapi_audit('resource.' . $action, 0, 0, $user_id, ['resource' => $path]);
			raise_message('restapi_ok', $action === 'builtin_hide' ? __('Resource hidden from the API.', 'restapi') : __('Resource published.', 'restapi'), MESSAGE_LEVEL_INFO);

			break;
		case 'run_maintenance':
			$tab = 'status';

			restapi_maintenance(true);
			raise_message('restapi_ok', __('Maintenance completed.', 'restapi'), MESSAGE_LEVEL_INFO);

			break;
	}

	header('Location: ' . restapi_ui_url('restapi.php?tab=' . $tab));

	exit;
}

/**
 * Usage window choices in minutes.
 *
 * @return array<int,string>
 */
function restapi_admin_windows(): array {
	return [
		5     => __('Last %d Minutes', 5, 'restapi'),
		15    => __('Last %d Minutes', 15, 'restapi'),
		60    => __('Last Hour', 'restapi'),
		360   => __('Last %d Hours', 6, 'restapi'),
		1440  => __('Last Day', 'restapi'),
		10080 => __('Last Week', 'restapi'),
	];
}

/**
 * Column span of every dashboard card, out of 8.
 *
 * @return array<string,int>
 */
function restapi_admin_card_spans(): array {
	return [
		'summary'     => 8,
		'peak'        => 2,
		'average'     => 2,
		'tokens'      => 2,
		'health'      => 2,
		'trend'       => 4,
		'users'       => 4,
		'config'      => 4,
		'keys'        => 4,
		'traffic'     => 4,
		'limits'      => 4,
		'resources'   => 4,
		'maintenance' => 4,
	];
}

/**
 * Cards of a dashboard: key => title.
 *
 * @param string $dash status, usage (everyone) or usage_user (one user).
 *
 * @return array<string,string>
 */
function restapi_admin_card_catalog(string $dash): array {
	if ($dash === 'status') {
		return [
			'config'      => __('Configuration', 'restapi'),
			'keys'        => __('API Keys', 'restapi'),
			'traffic'     => __('Last Hour', 'restapi'),
			'limits'      => __('Rate Limits', 'restapi'),
			'resources'   => __('Plugin Resources', 'restapi'),
			'maintenance' => __('Maintenance', 'restapi'),
		];
	}

	$catalog = [
		'summary' => $dash === 'usage_user' ? __('Summary', 'restapi') : __('System Summary', 'restapi'),
		'peak'    => __('Peak Rate vs Limit', 'restapi'),
		'average' => __('Average Rate vs Limit', 'restapi'),
		'tokens'  => __('Burst Tokens Left', 'restapi'),
		'health'  => __('Throttling and Errors', 'restapi'),
		'trend'   => __('Requests per Minute', 'restapi'),
	];

	if ($dash !== 'usage_user') {
		$catalog['users'] = __('Users Nearest Their Limit', 'restapi');
	}

	return $catalog;
}

/**
 * The URL a card tile opens on an administration tab, or '' when the signed
 * in user lacks REST API Admin. Without a session (an Intropage panel built
 * by the poller) the panel owner was checked by restapi_intropage_render().
 *
 * @param string $page Page and query string.
 *
 * @return string
 */
function restapi_admin_tile_url(string $page): string {
	if (isset($_SESSION['sess_user_id']) && !restapi_user_is_admin(restapi_int($_SESSION['sess_user_id']))) {
		return '';
	}

	return restapi_ui_url($page);
}

/**
 * The Usage dashboard name for everyone or for one user; each has its own
 * card layout.
 *
 * @param int $drill User id, -1 for everyone.
 *
 * @return string
 */
function restapi_admin_usage_dash(int $drill): string {
	return $drill >= 0 ? 'usage_user' : 'usage';
}

/**
 * The Usage window and user from the request.
 *
 * @return array{0:int,1:int} Window in minutes and user id, -1 for everyone.
 */
function restapi_admin_usage_request(): array {
	$window = restapi_int(get_nfilter_request_var('window'));

	if (!isset(restapi_admin_windows()[$window])) {
		$window = RESTAPI_USAGE_WINDOW;
	}

	$drill = isset_request_var('user_id') && get_nfilter_request_var('user_id') !== '' ? restapi_int(get_filter_request_var('user_id')) : -1;

	return [$window, $drill];
}

/**
 * Everything the Usage cards show, for a window and optionally one user.
 *
 * @param int $window Minutes.
 * @param int $drill  User id, -1 for everyone.
 *
 * @return array{window:int,drill:int,requests:int,throttled:int,errors:int,users:int,ips:int,average:float|int,peak:int,current:int,series:array<int,float>,rpm:int,burst:int,level:float}
 */
function restapi_admin_usage_context(int $window, int $drill): array {
	$user_where = $drill >= 0 ? ' AND u.user_id = ' . $drill : '';

	$totals = restapi_row(db_fetch_row_prepared("SELECT COALESCE(SUM(u.requests), 0) AS requests,
		COALESCE(SUM(u.throttled), 0) AS throttled,
		COALESCE(SUM(u.errors), 0) AS errors,
		COUNT(DISTINCT IF(u.user_id > 0, u.user_id, NULL)) AS users,
		COUNT(DISTINCT u.ip) AS ips
		FROM plugin_restapi_usage AS u
		WHERE u.ts_minute >= DATE_SUB(NOW(), INTERVAL ? MINUTE)
		$user_where",
		[$window]));

	$minutes = restapi_rows(db_fetch_assoc_prepared("SELECT UNIX_TIMESTAMP(u.ts_minute) AS ts, SUM(u.requests) AS total
		FROM plugin_restapi_usage AS u
		WHERE u.ts_minute >= DATE_SUB(NOW(), INTERVAL ? MINUTE)
		$user_where
		GROUP BY u.ts_minute",
		[$window]));

	$current = db_fetch_cell("SELECT COALESCE(SUM(u.requests), 0)
		FROM plugin_restapi_usage AS u
		WHERE u.ts_minute >= DATE_FORMAT(DATE_SUB(NOW(), INTERVAL 1 MINUTE), '%Y-%m-%d %H:%i:00')
		$user_where");

	$now        = time();
	/** @var array<int,mixed> $by_minute */
	$by_minute  = array_column($minutes, 'total', 'ts');
	$per_minute = restapi_card_in_window($by_minute, $window, $now);

	if ($drill >= 0) {
		$limits = restapi_user_limits($drill);
		$level  = restapi_bucket_level('user:' . $drill, $limits['rpm'] / 60, $limits['burst']);
	} else {
		$limits = restapi_system_limits();
		$level  = restapi_bucket_level('system', $limits['rpm'] / 60, $limits['burst']);
	}

	return [
		'window'    => $window,
		'drill'     => $drill,
		'requests'  => (int) ($totals['requests'] ?? 0),
		'throttled' => (int) ($totals['throttled'] ?? 0),
		'errors'    => (int) ($totals['errors'] ?? 0),
		'users'     => (int) ($totals['users'] ?? 0),
		'ips'       => (int) ($totals['ips'] ?? 0),
		'average'   => (int) ($totals['requests'] ?? 0) / $window,
		'peak'      => $per_minute === [] ? 0 : restapi_int(max($per_minute)),
		'current'   => (int) $current,
		'series'    => restapi_card_series($per_minute, $window, $now),
		'rpm'       => (int) $limits['rpm'],
		'burst'     => (int) $limits['burst'],
		'level'     => $level,
	];
}

/**
 * Users with the highest peak rate relative to their own limit.
 *
 * @param int $window Minutes.
 * @param int $limit  Most users to return.
 *
 * @return array<int,array{label:string,peak:int,rpm:int}>
 */
function restapi_admin_usage_top_users(int $window, int $limit): array {
	$rows = restapi_rows(db_fetch_assoc_prepared('SELECT m.user_id, ua.username, MAX(m.total) AS peak
		FROM (
			SELECT u.user_id, u.ts_minute, SUM(u.requests) AS total
			FROM plugin_restapi_usage AS u
			WHERE u.ts_minute >= DATE_SUB(NOW(), INTERVAL ? MINUTE)
			AND u.user_id > 0
			GROUP BY u.user_id, u.ts_minute
		) AS m
		LEFT JOIN user_auth AS ua
		ON ua.id = m.user_id
		GROUP BY m.user_id, ua.username',
		[$window]));

	$users = [];

	foreach ($rows as $row) {
		$limits  = restapi_user_limits((int) $row['user_id']);
		$users[] = [
			'label' => (string) ($row['username'] ?? '#' . $row['user_id']),
			'peak'  => (int) $row['peak'],
			'rpm'   => $limits['rpm'],
		];
	}

	usort($users, function (array $a, array $b): int {
		return $b['peak'] / $b['rpm'] <=> $a['peak'] / $a['rpm'];
	});

	return array_slice($users, 0, $limit);
}

/**
 * A Usage card.
 *
 * @param string                                                                                                                                                                           $key Card key.
 * @param array{window:int,drill:int,requests:int,throttled:int,errors:int,users:int,ips:int,average:float|int,peak:int,current:int,series:array<int,float>,rpm:int,burst:int,level:float} $ctx Context from restapi_admin_usage_context().
 *
 * @return string '' for an unknown card.
 */
function restapi_admin_usage_card(string $key, array $ctx): string {
	$parts = restapi_admin_usage_card_parts($key, $ctx);

	if ($parts === null) {
		return '';
	}

	$catalog = restapi_admin_card_catalog(restapi_admin_usage_dash($ctx['drill']));

	return restapi_card_chrome($key, $catalog[$key], restapi_admin_card_spans()[$key], $parts['severity'], $parts['body']);
}

/**
 * The body and severity of a Usage card, without the card chrome.
 *
 * @param string                                                                                                                                                                           $key  Card key.
 * @param array{window:int,drill:int,requests:int,throttled:int,errors:int,users:int,ips:int,average:float|int,peak:int,current:int,series:array<int,float>,rpm:int,burst:int,level:float} $ctx  Context from restapi_admin_usage_context().
 * @param int|null                                                                                                                                                                         $rows Rows of a dashboard panel the card must fit, null for the API tab.
 *
 * @return array{severity:string,body:string}|null Null for an unknown card.
 */
function restapi_admin_usage_card_parts(string $key, array $ctx, ?int $rows = null): ?array {
	$catalog = restapi_admin_card_catalog(restapi_admin_usage_dash($ctx['drill']));

	if (!isset($catalog[$key])) {
		return null;
	}

	$rpm      = (float) $ctx['rpm'];
	$burst    = (float) $ctx['burst'];
	$peak_sev = restapi_card_severity($ctx['peak'], $rpm);
	$tok_sev  = restapi_card_severity($burst - $ctx['level'], $burst);
	$thr_pct  = $ctx['requests'] > 0 ? $ctx['throttled'] / $ctx['requests'] * 100 : 0.0;
	$err_pct  = $ctx['requests'] > 0 ? $ctx['errors'] / $ctx['requests'] * 100 : 0.0;
	$thr_sev  = $ctx['throttled'] > 0 ? ($thr_pct >= 1 ? 'down' : 'warn') : 'up';
	$err_sev  = restapi_card_severity($err_pct, 5);
	$severity = 'none';

	switch ($key) {
		case 'summary':
			// On the Usage tab the lists are below the card; a dashboard panel links to them.
			$usage = $rows === null ? '' : restapi_admin_tile_url('restapi.php?tab=usage&window=' . $ctx['window'] . ($ctx['drill'] >= 0 ? '&user_id=' . $ctx['drill'] : ''));
			$open  = __('Open these requests on the Usage tab', 'restapi');

			$tiles = [
				['value' => number_format_i18n($ctx['requests']), 'label' => __('Requests', 'restapi'), 'href' => $usage, 'title' => $open],
				['value' => number_format_i18n(round($ctx['average'], 1), 1), 'label' => __('Average per Minute', 'restapi'), 'severity' => restapi_card_severity($ctx['average'], $rpm)],
				['value' => number_format_i18n($ctx['peak']), 'label' => __('Peak per Minute', 'restapi'), 'severity' => $peak_sev],
				['value' => number_format_i18n($ctx['current']), 'label' => __('Last 2 Minutes', 'restapi'), 'severity' => restapi_card_severity($ctx['current'], 2 * $rpm)],
				['value' => number_format_i18n($ctx['throttled']), 'label' => __('Throttled (429)', 'restapi'), 'severity' => $thr_sev, 'href' => $usage, 'title' => $open],
				['value' => number_format_i18n($ctx['errors']), 'label' => __('Errors', 'restapi'), 'severity' => $ctx['errors'] > 0 ? 'warn' : 'up', 'href' => $usage, 'title' => $open],
			];

			if ($ctx['drill'] < 0) {
				$tiles[] = ['value' => number_format_i18n($ctx['users']), 'label' => __('Active Users', 'restapi'), 'href' => $usage, 'title' => __('List these users', 'restapi')];
				$tiles[] = ['value' => number_format_i18n($ctx['ips']), 'label' => __('Client Addresses', 'restapi'), 'href' => $usage, 'title' => __('List these addresses', 'restapi')];
			}

			$tiles[] = ['value' => __('%s/min', number_format_i18n($ctx['rpm']), 'restapi'), 'label' => $ctx['drill'] < 0 ? __('System Limit', 'restapi') : __('User Limit', 'restapi')];
			$tiles[] = ['value' => number_format_i18n((int) $ctx['level']), 'label' => __('Tokens Left of %s', number_format_i18n($ctx['burst']), 'restapi'), 'severity' => $tok_sev];

			[$tiles, $cut] = restapi_card_fit($tiles, 2, $rows);

			$body     = restapi_card_tiles($tiles) . ($cut > 0 ? restapi_card_more($cut, restapi_ui_url('restapi.php?tab=usage')) : '');
			$severity = restapi_card_worst([$peak_sev, $thr_sev, $tok_sev]);

			break;
		case 'peak':
			$body     = card_gauge(restapi_card_percent($ctx['peak'], $rpm), number_format_i18n($ctx['peak']) . ' / ' . number_format_i18n($ctx['rpm']), __('requests per minute at the peak', 'restapi'), $peak_sev, [RESTAPI_CARD_WARN_PERCENT]);
			$severity = $peak_sev;

			break;
		case 'average':
			$severity = restapi_card_severity($ctx['average'], $rpm);
			$body     = card_ring(restapi_card_percent($ctx['average'], $rpm), number_format_i18n(round($ctx['average'], 1), 1), __('of %s/min', number_format_i18n($ctx['rpm']), 'restapi'), $severity);

			break;
		case 'tokens':
			$body     = card_ring(restapi_card_percent($ctx['level'], $burst), number_format_i18n((int) $ctx['level']), __('of %s', number_format_i18n($ctx['burst']), 'restapi'), $tok_sev);
			$severity = $tok_sev;

			break;
		case 'health':
			$body = card_bar($thr_pct, __('Throttled: %s of requests', number_format_i18n(round($thr_pct, 1), 1) . '%', 'restapi'), $thr_sev)
				. card_bar($err_pct, __('Errors: %s of requests', number_format_i18n(round($err_pct, 1), 1) . '%', 'restapi'), $err_sev);
			$severity = restapi_card_worst([$thr_sev, $err_sev]);

			break;
		case 'trend':
			$body = card_columns($ctx['series'], __('Requests per minute', 'restapi'), $peak_sev)
				. "<div class='ccBarLabel'>" . __('Peak %s per minute, limit %s', number_format_i18n($ctx['peak']), number_format_i18n($ctx['rpm']), 'restapi') . '</div>';
			$severity = $peak_sev;

			break;
		default:
			$users = restapi_admin_usage_top_users($ctx['window'], $rows === null ? 6 : PHP_INT_MAX);
			$sevs  = [];
			$body  = '';

			foreach ($users as $user) {
				$sevs[] = restapi_card_severity($user['peak'], $user['rpm']);
			}

			[$shown, $cut] = restapi_card_fit($users, 1, $rows);

			foreach ($shown as $i => $user) {
				$body .= card_bar(restapi_card_percent($user['peak'], $user['rpm']), __('%s: %s of %s per minute', $user['label'], number_format_i18n($user['peak']), number_format_i18n($user['rpm']), 'restapi'), $sevs[$i]);
			}

			if ($cut > 0) {
				$body .= restapi_card_more($cut, restapi_ui_url('restapi.php?tab=usage'));
			}

			if ($body === '') {
				$body = "<p class='ccEmpty'>" . __('No API requests in this window.', 'restapi') . '</p>';
			}

			$severity = restapi_card_worst($sevs);
	}

	return ['severity' => $severity, 'body' => $body];
}

/**
 * Who is querying and how fast.
 *
 * @return void
 */
function restapi_admin_usage(): void {
	[$window, $drill] = restapi_admin_usage_request();

	$windows = restapi_admin_windows();

	// Direct toolbar children, like Add Card and Refresh, so they share its flex gap and centring.
	$reload = 'restapi.php?tab=usage' . ($drill >= 0 ? '&user_id=' . $drill : '');
	$lead   = '';

	if ($drill >= 0) {
		$lead .= "<span class='ccToolbarLabel'>" . __('User', 'restapi') . '</span>'
			. '<strong>' . html_escape(get_username($drill) ?: __('Unauthenticated', 'restapi')) . '</strong>'
			. "<a class='linkEditMain' href='" . html_escape(restapi_ui_url('restapi.php?tab=usage&window=' . $window)) . "'>" . __('Back to all users', 'restapi') . '</a>';
	}

	$lead .= "<label class='ccToolbarLabel' for='restapi_cards_window'>" . __('Window', 'restapi') . '</label>'
		. "<select id='restapi_cards_window' class='restapiCardsReload' data-param='window' data-url='" . html_escape(restapi_ui_url($reload)) . "'>";

	foreach ($windows as $minutes => $label) {
		$lead .= "<option value='" . $minutes . "'" . ($minutes === $window ? ' selected' : '') . '>' . html_escape($label) . '</option>';
	}

	$lead .= '</select>';

	$ctx     = restapi_admin_usage_context($window, $drill);
	$dash    = restapi_admin_usage_dash($drill);
	$catalog = restapi_admin_card_catalog($dash);

	print restapi_cards_grid($dash, $catalog, restapi_cards_layout($dash, $catalog), function (string $key) use ($ctx): string {
		return restapi_admin_usage_card($key, $ctx);
	}, ['window' => $window, 'user_id' => $drill], $lead);

	$user_where = $drill >= 0 ? ' AND u.user_id = ' . $drill : '';

	if ($drill < 0) {
		restapi_admin_usage_by_user($window);
	} else {
		restapi_admin_usage_by_key($window, $drill);
	}

	restapi_admin_usage_by_resource($window, $user_where);
	restapi_admin_usage_by_ip($window, $user_where);
}

/**
 * Usage per user with rates.
 *
 * @param int $window Minutes.
 *
 * @return void
 */
function restapi_admin_usage_by_user(int $window): void {
	$rows = restapi_rows(db_fetch_assoc_prepared('SELECT u.user_id, ua.username,
		COUNT(DISTINCT u.key_id) AS keys_used,
		SUM(u.requests) AS requests,
		SUM(u.throttled) AS throttled,
		SUM(u.errors) AS errors,
		SUM(u.bytes) AS bytes,
		SUM(u.msecs) AS msecs,
		MAX(u.ts_minute) AS last_seen,
		COUNT(DISTINCT u.ip) AS ips
		FROM plugin_restapi_usage AS u
		LEFT JOIN user_auth AS ua
		ON ua.id = u.user_id
		WHERE u.ts_minute >= DATE_SUB(NOW(), INTERVAL ? MINUTE)
		GROUP BY u.user_id, ua.username
		ORDER BY requests DESC
		LIMIT 100',
		[$window]));

	$peaks = array_rekey(restapi_rows(db_fetch_assoc_prepared('SELECT m.user_id, MAX(m.total) AS peak
		FROM (
			SELECT u.user_id, u.ts_minute, SUM(u.requests) AS total
			FROM plugin_restapi_usage AS u
			WHERE u.ts_minute >= DATE_SUB(NOW(), INTERVAL ? MINUTE)
			GROUP BY u.user_id, u.ts_minute
		) AS m
		GROUP BY m.user_id',
		[$window])), 'user_id', 'peak');

	html_start_box(__('Who Is Querying', 'restapi'), '100%', false, 3, 'center', '');

	restapi_ui_header([
		__('User', 'restapi'),
		restapi_ui_num(__('Keys', 'restapi')),
		restapi_ui_num(__('Requests', 'restapi')),
		restapi_ui_num(__('Avg / Min', 'restapi')),
		restapi_ui_num(__('Peak / Min', 'restapi')),
		restapi_ui_num(__('Limit / Min', 'restapi')),
		restapi_ui_num(__('Throttled', 'restapi')),
		restapi_ui_num(__('Errors', 'restapi')),
		restapi_ui_num(__('Avg ms', 'restapi')),
		restapi_ui_num(__('Data', 'restapi')),
		restapi_ui_num(__('Addresses', 'restapi')),
		__('Last Seen', 'restapi'),
	]);

	if (!cacti_sizeof($rows)) {
		print "<tr class='tableRow'><td colspan='12'><em>" . __('No API requests in this window.', 'restapi') . '</em></td></tr>';
	}

	foreach ($rows as $row) {
		$uid   = (int) $row['user_id'];
		$label = $uid > 0 ? ($row['username'] ?? '#' . $uid) : __('(unauthenticated)', 'restapi');
		$limit = $uid > 0 ? restapi_user_limits($uid) : null;
		$peak  = (int) ($peaks[$uid] ?? 0);
		$hot   = ($limit !== null && restapi_card_severity($peak, $limit['rpm']) !== 'up') || $row['throttled'] > 0;

		form_alternate_row('user' . $uid, true);

		print "<td><a class='linkEditMain' href='" . html_escape(restapi_ui_url('restapi.php?tab=usage&window=' . $window . '&user_id=' . $uid)) . "'>" . html_escape($label) . '</a></td>';
		print "<td class='right'>" . (int) $row['keys_used'] . '</td>';
		print "<td class='right'>" . number_format_i18n((int) $row['requests']) . '</td>';
		print "<td class='right'>" . number_format_i18n(round((float) $row['requests'] / $window, 1), 1) . '</td>';
		print "<td class='right" . ($hot ? ' restapiHot' : '') . "'>" . number_format_i18n($peak) . '</td>';
		print "<td class='right'>" . ($limit !== null ? number_format_i18n($limit['rpm']) . ($limit['override'] ? ' *' : '') : '-') . '</td>';
		print "<td class='right" . ($row['throttled'] > 0 ? ' restapiHot' : '') . "'>" . number_format_i18n((int) $row['throttled']) . '</td>';
		print "<td class='right'>" . number_format_i18n((int) $row['errors']) . '</td>';
		print "<td class='right'>" . number_format_i18n($row['requests'] > 0 ? round((float) $row['msecs'] / (float) $row['requests']) : 0) . '</td>';
		print "<td class='right nowrap'>" . html_escape(restapi_admin_bytes((int) $row['bytes'])) . '</td>';
		print "<td class='right'>" . (int) $row['ips'] . '</td>';
		print "<td class='nowrap'>" . restapi_ui_date($row['last_seen']) . '</td>';

		form_end_row();
	}

	html_end_box();

	print "<p class='restapiMuted'>" . __('* the user has an administrator override. Peaks at or above %d%% of the limit are highlighted.', RESTAPI_CARD_WARN_PERCENT, 'restapi') . '</p>';
}

/**
 * Usage per key for one user.
 *
 * @param int $window  Minutes.
 * @param int $user_id User.
 *
 * @return void
 */
function restapi_admin_usage_by_key(int $window, int $user_id): void {
	$rows = restapi_rows(db_fetch_assoc_prepared('SELECT u.key_id, k.name,
		SUM(u.requests) AS requests,
		SUM(u.throttled) AS throttled,
		SUM(u.errors) AS errors,
		MAX(u.ts_minute) AS last_seen
		FROM plugin_restapi_usage AS u
		LEFT JOIN plugin_restapi_keys AS k
		ON k.id = u.key_id
		WHERE u.ts_minute >= DATE_SUB(NOW(), INTERVAL ? MINUTE)
		AND u.user_id = ?
		GROUP BY u.key_id, k.name
		ORDER BY requests DESC',
		[$window, $user_id]));

	html_start_box(__('Keys', 'restapi'), '100%', false, 3, 'center', '');

	restapi_ui_header([__('Key Name', 'restapi'), restapi_ui_num(__('Requests', 'restapi')), restapi_ui_num(__('Avg / Min', 'restapi')), restapi_ui_num(__('Throttled', 'restapi')), restapi_ui_num(__('Errors', 'restapi')), __('Last Seen', 'restapi')]);

	foreach ($rows as $row) {
		form_alternate_row('', true);

		print '<td>' . html_escape($row['name'] ?? __('(deleted)', 'restapi')) . '</td>';
		print "<td class='right'>" . number_format_i18n((int) $row['requests']) . '</td>';
		print "<td class='right'>" . number_format_i18n(round((float) $row['requests'] / $window, 1), 1) . '</td>';
		print "<td class='right'>" . number_format_i18n((int) $row['throttled']) . '</td>';
		print "<td class='right'>" . number_format_i18n((int) $row['errors']) . '</td>';
		print "<td class='nowrap'>" . restapi_ui_date($row['last_seen']) . '</td>';

		form_end_row();
	}

	html_end_box();
}

/**
 * Usage per resource.
 *
 * @param int    $window     Minutes.
 * @param string $user_where Optional literal user restriction.
 *
 * @return void
 */
function restapi_admin_usage_by_resource(int $window, string $user_where): void {
	$rows = restapi_rows(db_fetch_assoc_prepared("SELECT u.resource,
		SUM(u.requests) AS requests,
		SUM(u.throttled) AS throttled,
		SUM(u.errors) AS errors,
		SUM(u.msecs) AS msecs,
		SUM(u.bytes) AS bytes
		FROM plugin_restapi_usage AS u
		WHERE u.ts_minute >= DATE_SUB(NOW(), INTERVAL ? MINUTE)
		$user_where
		GROUP BY u.resource
		ORDER BY requests DESC
		LIMIT 50",
		[$window]));

	html_start_box(__('By Endpoint', 'restapi'), '100%', false, 3, 'center', '');

	restapi_ui_header([__('Endpoint', 'restapi'), restapi_ui_num(__('Requests', 'restapi')), restapi_ui_num(__('Avg / Min', 'restapi')), restapi_ui_num(__('Throttled', 'restapi')), restapi_ui_num(__('Errors', 'restapi')), restapi_ui_num(__('Avg ms', 'restapi')), restapi_ui_num(__('Data', 'restapi'))]);

	foreach ($rows as $row) {
		form_alternate_row('', true);

		print "<td class='restapiMono'>" . html_escape($row['resource']) . '</td>';
		print "<td class='right'>" . number_format_i18n((int) $row['requests']) . '</td>';
		print "<td class='right'>" . number_format_i18n(round((float) $row['requests'] / $window, 1), 1) . '</td>';
		print "<td class='right'>" . number_format_i18n((int) $row['throttled']) . '</td>';
		print "<td class='right'>" . number_format_i18n((int) $row['errors']) . '</td>';
		print "<td class='right'>" . number_format_i18n($row['requests'] > 0 ? round((float) $row['msecs'] / (float) $row['requests']) : 0) . '</td>';
		print "<td class='right nowrap'>" . html_escape(restapi_admin_bytes((int) $row['bytes'])) . '</td>';

		form_end_row();
	}

	html_end_box();
}

/**
 * Usage per client address.
 *
 * @param int    $window     Minutes.
 * @param string $user_where Optional literal user restriction.
 *
 * @return void
 */
function restapi_admin_usage_by_ip(int $window, string $user_where): void {
	$rows = restapi_rows(db_fetch_assoc_prepared("SELECT u.ip,
		SUM(u.requests) AS requests,
		SUM(u.throttled) AS throttled,
		SUM(u.errors) AS errors,
		SUM(IF(u.user_id = 0, u.requests, 0)) AS unauthenticated,
		GROUP_CONCAT(DISTINCT NULLIF(u.user_id, 0)) AS users
		FROM plugin_restapi_usage AS u
		WHERE u.ts_minute >= DATE_SUB(NOW(), INTERVAL ? MINUTE)
		$user_where
		GROUP BY u.ip
		ORDER BY requests DESC
		LIMIT 50",
		[$window]));

	html_start_box(__('By Client Address', 'restapi'), '100%', false, 3, 'center', '');

	restapi_ui_header([__('Address', 'restapi'), restapi_ui_num(__('Requests', 'restapi')), restapi_ui_num(__('Unauthenticated', 'restapi')), restapi_ui_num(__('Throttled', 'restapi')), restapi_ui_num(__('Errors', 'restapi')), __('Users', 'restapi')]);

	foreach ($rows as $row) {
		$users = [];

		foreach (array_filter(explode(',', (string) $row['users'])) as $uid) {
			$users[] = restapi_str(get_username((int) $uid));
		}

		form_alternate_row('', true);

		print "<td class='restapiMono'>" . html_escape($row['ip']) . '</td>';
		print "<td class='right'>" . number_format_i18n((int) $row['requests']) . '</td>';
		print "<td class='right" . ($row['unauthenticated'] > 0 ? ' restapiHot' : '') . "'>" . number_format_i18n((int) $row['unauthenticated']) . '</td>';
		print "<td class='right'>" . number_format_i18n((int) $row['throttled']) . '</td>';
		print "<td class='right'>" . number_format_i18n((int) $row['errors']) . '</td>';
		print '<td>' . html_escape(implode(', ', $users)) . '</td>';

		form_end_row();
	}

	html_end_box();
}

/**
 * Human readable byte count.
 *
 * @param int $bytes Bytes.
 *
 * @return string
 */
function restapi_admin_bytes(int $bytes): string {
	$units = ['B', 'KB', 'MB', 'GB', 'TB'];
	$i     = 0;
	$value = (float) $bytes;

	while ($value >= 1024 && $i < count($units) - 1) {
		$value /= 1024;
		$i++;
	}

	return ($i === 0 ? (string) $bytes : number_format($value, 1)) . ' ' . $units[$i];
}

/**
 * Every key with revoke.
 *
 * @return void
 */
function restapi_admin_keys(): void {
	$statuses = [
		'usable'   => __('Usable', 'restapi'),
		'active'   => __('Active', 'restapi'),
		'expiring' => __('Expiring Soon', 'restapi'),
		'grace'    => __('In Grace Period', 'restapi'),
		'revoked'  => __('Revoked', 'restapi'),
		'recent'   => __('Revoked (30 Days)', 'restapi'),
		'all'      => __('All', 'restapi'),
	];

	$status = restapi_str(get_nfilter_request_var('status'));
	$status = isset($statuses[$status]) ? $status : 'usable';
	$filter = restapi_str(get_nfilter_request_var('filter'));
	// Active, Expiring Soon and In Grace Period depend on the reminder setting, so they are classified like the API Keys card.
	$exact  = in_array($status, ['active', 'expiring', 'grace'], true);

	print "<form method='get' class='restapiFilter' action='" . html_escape(restapi_ui_url('restapi.php')) . "'><input type='hidden' name='tab' value='keys'>";

	html_start_box(__('API Keys', 'restapi'), '100%', false, 3, 'center', '');

	print "<tr class='even'><td><table class='filterTable'><tr><td>" . __('Search', 'restapi') . "</td><td><input type='text' name='filter' size='25' value='" . html_escape($filter) . "' title='" . __esc('User, key name, client address, or the key prefix of a leaked key', 'restapi') . "'></td>";
	print '<td>' . __('Status', 'restapi') . "</td><td><select name='status' class='restapiAutoSubmit'>";

	foreach ($statuses as $value => $label) {
		print "<option value='" . $value . "'" . ($value === $status ? ' selected' : '') . '>' . html_escape($label) . '</option>';
	}

	print "</select></td><td><button type='submit' class='ui-button ui-corner-all ui-widget'>" . __esc('Go', 'restapi') . '</button></td></tr></table></td></tr>';

	html_end_box();

	print '</form>';

	$where  = [];
	$params = [];

	if ($status === 'usable') {
		$where[] = 'k.revoked = "" AND (k.expires IS NULL OR k.expires > NOW() OR k.grace_until > NOW())';
	} elseif ($status === 'revoked') {
		$where[] = 'k.revoked = "on"';
	} elseif ($status === 'recent') {
		$where[] = 'k.revoked <> "" AND k.revoked_at > DATE_SUB(NOW(), INTERVAL 30 DAY)';
	} elseif ($exact) {
		$where[] = 'k.revoked = ""';
	}

	if ($filter !== '') {
		$where[]  = '(k.name LIKE ? OR ua.username LIKE ? OR k.prefix LIKE ? OR k.last_ip LIKE ?)';
		$like     = '%' . $filter . '%';
		$params   = [$like, $like, $like, $like];
	}

	$sql_where = cacti_sizeof($where) ? 'WHERE ' . implode(' AND ', $where) : '';
	$sql_limit = $exact ? '' : 'LIMIT 500';

	$keys = restapi_rows(db_fetch_assoc_prepared("SELECT k.*, ua.username
		FROM plugin_restapi_keys AS k
		LEFT JOIN user_auth AS ua
		ON ua.id = k.user_id
		$sql_where
		ORDER BY k.last_used DESC, k.created DESC
		$sql_limit",
		$params));

	if ($exact) {
		$keys = array_slice(restapi_card_keys_with_status($keys, $status), 0, 500);
	}

	html_start_box('', '100%', false, 3, 'center', '');

	restapi_ui_header([
		['display' => __('User', 'restapi'), 'nohide' => true],
		['display' => __('Name', 'restapi'), 'nohide' => true],
		__('Scopes', 'restapi'),
		__('Allowed From', 'restapi'),
		__('Created', 'restapi'),
		__('Expires', 'restapi'),
		__('Last Used', 'restapi'),
		restapi_ui_num(__('Requests', 'restapi')),
		['display' => __('Status', 'restapi'), 'nohide' => true],
		['display' => __('Actions', 'restapi'), 'nohide' => true],
	]);

	if (!cacti_sizeof($keys)) {
		print "<tr class='tableRow'><td colspan='10'><em>" . __('No keys found.', 'restapi') . '</em></td></tr>';
	}

	foreach ($keys as $key) {
		$key_status = restapi_key_status($key);

		form_alternate_row('key' . $key['id'], true);

		print '<td>' . html_escape($key['username'] ?? '#' . $key['user_id']) . '</td>';
		print '<td>' . html_escape($key['name']) . '</td>';
		print '<td>' . html_escape($key['scopes'] === '*' ? __('All', 'restapi') : str_replace(',', ', ', (string) $key['scopes'])) . '</td>';
		print '<td>' . html_escape($key['allowed_cidrs'] === '' ? __('Anywhere', 'restapi') : str_replace(',', ', ', (string) $key['allowed_cidrs'])) . '</td>';
		print "<td class='nowrap'>" . restapi_ui_date($key['created']) . '</td>';
		print "<td class='nowrap'>" . restapi_ui_date($key_status === 'grace' ? $key['grace_until'] : $key['expires']) . '</td>';
		print "<td class='nowrap'>" . restapi_ui_last_used($key['last_used'], (string) $key['last_ip'], (string) $key['last_path']) . '</td>';
		print "<td class='right'>" . number_format_i18n((int) $key['use_count']) . '</td>';
		print "<td class='nowrap'>" . restapi_ui_status_badge($key_status) . ($key['revoked_reason'] !== '' ? " <span class='restapiMuted'>" . html_escape($key['revoked_reason']) . '</span>' : '') . '</td>';
		print "<td class='nowrap'>";

		if (in_array($key_status, ['active', 'expiring', 'grace'], true)) {
			print restapi_ui_button_form(restapi_ui_url('restapi.php'), ['action' => 'revoke_key', 'id' => (string) $key['id']], __('Revoke', 'restapi'), __('Revoke this key now?', 'restapi'), 'restapiDanger');
		}

		print '</td>';

		form_end_row();
	}

	html_end_box();
}

/**
 * Default and maximum rows per request. They are the Default Page Size and
 * Maximum Page Size settings, editable here next to the rate limits.
 *
 * @return void
 */
function restapi_admin_page_size(): void {
	$sizes = restapi_page_size_limits();

	print "<form method='post' action='" . html_escape(restapi_ui_url('restapi.php')) . "'>";
	print "<input type='hidden' name='action' value='save_page_size'>";

	html_start_box(__('Rows per Request', 'restapi'), '100%', false, 3, 'center', '');

	print "<tr class='even'><td><table class='restapiForm'>";
	print "<tr><td><label for='restapi_page_size_default'>" . __('Default Page Size', 'restapi') . "</label></td><td><input type='number' min='1' max='" . RESTAPI_PAGE_SIZE_CEILING . "' id='restapi_page_size_default' name='page_size_default' value='" . $sizes['default'] . "' aria-describedby='restapi_page_size_default_hint'> <span class='restapiMuted' id='restapi_page_size_default_hint'>" . __('Rows returned when a request does not set pageSize, or sets it to 0.', 'restapi') . '</span></td></tr>';
	print "<tr><td><label for='restapi_page_size_max'>" . __('Maximum Page Size', 'restapi') . "</label></td><td><input type='number' min='1' max='" . RESTAPI_PAGE_SIZE_CEILING . "' id='restapi_page_size_max' name='page_size_max' value='" . $sizes['max'] . "' aria-describedby='restapi_page_size_max_hint'> <span class='restapiMuted' id='restapi_page_size_max_hint'>" . __('Largest pageSize a client receives; larger requests are reduced to it.', 'restapi') . '</span></td></tr>';
	print "<tr><td></td><td><button type='submit' class='ui-button ui-corner-all ui-widget ui-state-active'>" . __esc('Save', 'restapi') . '</button></td></tr>';
	print '</table></td></tr>';

	html_end_box();

	print '</form>';

	restapi_ui_help_start('page_size', __('Paging and Row Limits', 'restapi'));

	print '<p>' . __('Every List request returns at most the Maximum Page Size. Clients read larger results a page at a time with %s and the %s of the previous response, or any row range with %s: %s returns rows 201 to 400. A larger %s is reduced to the maximum. These are the same values as under Settings > REST API.', '<code>page_size</code>', '<code>next_page_token</code>', '<code>skip</code>', '<code>skip=200&amp;page_size=200</code>', '<code>page_size</code>', 'restapi') . '</p>';

	restapi_ui_help_end();
}

/**
 * Per user rate limit overrides and blocks. The user is chosen with Cacti's
 * search-as-you-type callback (action=ajax_users), so the page never loads
 * the whole user table.
 *
 * @return void
 */
function restapi_admin_limits(): void {
	restapi_admin_page_size();

	$system = restapi_system_limits();
	$def    = ['rpm' => restapi_setting_int('restapi_rate_user_rpm', 1, 1000000), 'burst' => restapi_setting_int('restapi_rate_user_burst', 1, 1000000)];
	$edit   = isset_request_var('user_id') ? restapi_int(get_filter_request_var('user_id')) : 0;
	$row    = $edit > 0 ? restapi_row(db_fetch_row_prepared('SELECT * FROM plugin_restapi_user_limits WHERE user_id = ?', [$edit])) : [];
	$name   = $edit > 0 ? (string) db_fetch_cell_prepared('SELECT username FROM user_auth WHERE id = ?', [$edit]) : '';

	print "<form method='post' action='" . html_escape(restapi_ui_url('restapi.php')) . "'>";
	print "<input type='hidden' name='action' value='save_limit'>";

	html_start_box(__('Set a Per User Override', 'restapi'), '100%', false, 3, 'center', '');

	print "<tr class='even'><td><table class='restapiForm'>";
	print '<tr><td>' . __('User', 'restapi') . '</td><td>';

	form_callback('user_id', '', 'username', 'id', 'ajax_users', $name !== '' ? (string) $edit : '', $name, __('Search for a user', 'restapi'), '', 'select2-callback');

	print '</td></tr>';
	print '<tr><td>' . __('Requests per Minute', 'restapi') . "</td><td><input type='number' min='0' name='rpm' value='" . (int) ($row['rpm'] ?? $def['rpm']) . "'> <span class='restapiMuted'>" . __('0 uses the default', 'restapi') . '</span></td></tr>';
	print '<tr><td>' . __('Burst', 'restapi') . "</td><td><input type='number' min='0' name='burst' value='" . (int) ($row['burst'] ?? $def['burst']) . "'></td></tr>";
	print '<tr><td>' . __('Block API Access', 'restapi') . "</td><td><input type='checkbox' name='blocked' value='on'" . (($row['blocked'] ?? '') === 'on' ? ' checked' : '') . '></td></tr>';
	print '<tr><td>' . __('Notes', 'restapi') . "</td><td><input type='text' name='notes' size='50' maxlength='255' value='" . html_escape($row['notes'] ?? '') . "'></td></tr>";
	print "<tr><td></td><td><button type='submit' class='ui-button ui-corner-all ui-widget ui-state-active'>" . __esc('Save', 'restapi') . '</button></td></tr>';
	print '</table></td></tr>';

	html_end_box();

	print '</form>';

	restapi_ui_help_start('limits', __('Rate Limit Levels', 'restapi'));

	print '<p>' . __('Every request is charged first to the caller\'s user bucket and then to the shared system bucket. Graph images cost 10 tokens, graph data 5, everything else 1 unless a plugin sets a higher cost.', 'restapi') . '</p>';
	print '<p>' . __('System: %s requests/minute, burst %s. Default per user: %s requests/minute, burst %s. Change the defaults under Settings > REST API.', number_format_i18n($system['rpm']), number_format_i18n($system['burst']), number_format_i18n($def['rpm']), number_format_i18n($def['burst']), 'restapi') . '</p>';

	restapi_ui_help_end();

	$blocked_only = get_nfilter_request_var('blocked') === 'on';

	print "<form method='get' class='restapiFilter' action='" . html_escape(restapi_ui_url('restapi.php')) . "'><input type='hidden' name='tab' value='limits'>";

	html_start_box(__('Overrides', 'restapi'), '100%', false, 3, 'center', '');

	print "<tr class='even'><td><table class='filterTable'><tr><td>" . __('Show', 'restapi') . "</td><td><select name='blocked' class='restapiAutoSubmit'>";

	foreach (['' => __('All Overrides', 'restapi'), 'on' => __('Blocked Users', 'restapi')] as $value => $label) {
		print "<option value='" . $value . "'" . (($value === 'on') === $blocked_only ? ' selected' : '') . '>' . html_escape($label) . '</option>';
	}

	print "</select></td><td><button type='submit' class='ui-button ui-corner-all ui-widget'>" . __esc('Go', 'restapi') . '</button></td></tr></table></td></tr>';

	html_end_box();

	print '</form>';

	$sql_where = $blocked_only ? 'WHERE l.blocked = "on"' : '';

	$rows = restapi_rows(db_fetch_assoc("SELECT l.*, ua.username, ub.username AS updated_by_name
		FROM plugin_restapi_user_limits AS l
		LEFT JOIN user_auth AS ua
		ON ua.id = l.user_id
		LEFT JOIN user_auth AS ub
		ON ub.id = l.updated_by
		$sql_where
		ORDER BY ua.username"));

	html_start_box(__('Current Overrides', 'restapi'), '100%', false, 3, 'center', '');

	restapi_ui_header([__('User', 'restapi'), restapi_ui_num(__('Requests / Min', 'restapi')), restapi_ui_num(__('Burst', 'restapi')), __('Blocked', 'restapi'), __('Notes', 'restapi'), __('Updated', 'restapi'), ['display' => __('Actions', 'restapi'), 'nohide' => true]]);

	if (!cacti_sizeof($rows)) {
		print "<tr class='tableRow'><td colspan='7'><em>" . ($blocked_only ? __('No user is blocked.', 'restapi') : __('No overrides. Every user has the default limits.', 'restapi')) . '</em></td></tr>';
	}

	foreach ($rows as $r) {
		form_alternate_row('', true);

		print "<td><a class='linkEditMain' href='" . html_escape(restapi_ui_url('restapi.php?tab=limits&user_id=' . (int) $r['user_id'])) . "'>" . html_escape($r['username'] ?? '#' . $r['user_id']) . '</a></td>';
		print "<td class='right'>" . ((int) $r['rpm'] > 0 ? number_format_i18n((int) $r['rpm']) : __('Default', 'restapi')) . '</td>';
		print "<td class='right'>" . ((int) $r['burst'] > 0 ? number_format_i18n((int) $r['burst']) : __('Default', 'restapi')) . '</td>';
		print '<td>' . ($r['blocked'] === 'on' ? "<span class='restapiBadge restapiBadge-revoked'>" . __('Blocked', 'restapi') . '</span>' : '') . '</td>';
		print '<td>' . html_escape($r['notes']) . '</td>';
		print "<td class='nowrap'>" . restapi_ui_date($r['updated']) . ' ' . html_escape($r['updated_by_name'] ?? '') . '</td>';
		print "<td class='nowrap'>" . restapi_ui_button_form(restapi_ui_url('restapi.php'), ['action' => 'delete_limit', 'user_id' => (string) $r['user_id']], __('Remove', 'restapi')) . '</td>';

		form_end_row();
	}

	html_end_box();
}

/**
 * Status badge of a plugin resource row.
 *
 * @param string $status Status from restapi_resource_rows().
 *
 * @return string
 */
function restapi_admin_resource_badge(string $status): string {
	$badges = [
		'served'      => ['active', __('Served', 'restapi')],
		'approved'    => ['active', __('Approved', 'restapi')],
		'hidden'      => ['expired', __('Hidden', 'restapi')],
		'disabled'    => ['expired', __('Plugin disabled', 'restapi')],
		'pending'     => ['grace', __('Pending approval', 'restapi')],
		'changed'     => ['expiring', __('Changed since approval', 'restapi')],
		'invalid'     => ['revoked', __('Invalid', 'restapi')],
		'unavailable' => ['revoked', __('Unavailable', 'restapi')],
	];

	[$class, $label] = $badges[$status] ?? ['expired', $status];

	return "<span class='restapiBadge restapiBadge-" . $class . "'>" . html_escape($label) . '</span>';
}

/**
 * Plugin resources: one table of everything published for other plugins,
 * by restapi itself (built-in definitions) or by the plugin through the
 * restapi_resources hook, narrowed by the Plugin and Publisher filters.
 *
 * @return void
 */
function restapi_admin_resources(): void {
	$published = restapi_plugin_resources(true);
	$builtin   = restapi_builtin_resources(true);
	$hook_rows = restapi_rows(db_fetch_assoc('SELECT r.*, ua.username
		FROM plugin_restapi_plugin_resources AS r
		LEFT JOIN user_auth AS ua
		ON ua.id = r.approved_by
		ORDER BY r.plugin, r.resource'));

	$all     = restapi_resource_rows($hook_rows, $published, $builtin);
	$plugins = array_values(array_unique(array_column($all, 'plugin')));

	$publishers = [
		'api'    => __('API', 'restapi'),
		'plugin' => __('Plugin', 'restapi'),
	];

	$plugin = restapi_str(get_nfilter_request_var('plugin'));
	$plugin = in_array($plugin, $plugins, true) ? $plugin : '';

	$publisher = restapi_str(get_nfilter_request_var('publisher'));
	$publisher = isset($publishers[$publisher]) ? $publisher : '';

	$statuses = [
		'served'      => __('Served', 'restapi'),
		'hidden'      => __('Hidden', 'restapi'),
		'unavailable' => __('Unavailable', 'restapi'),
		'approved'    => __('Approved', 'restapi'),
		'pending'     => __('Pending approval', 'restapi'),
		'attention'   => __('Need Attention', 'restapi'),
		'disabled'    => __('Plugin disabled', 'restapi'),
	];

	$status = restapi_str(get_nfilter_request_var('status'));
	$status = isset($statuses[$status]) ? $status : '';

	print "<form method='get' class='restapiFilter' action='" . html_escape(restapi_ui_url('restapi.php')) . "'><input type='hidden' name='tab' value='resources'>";

	html_start_box(__('Plugins', 'restapi'), '100%', false, 3, 'center', '');

	print "<tr class='even'><td><table class='filterTable'><tr><td>" . __('Plugin', 'restapi') . "</td><td><select name='plugin' class='restapiAutoSubmit'>";
	print "<option value=''>" . __esc('All Plugins', 'restapi') . '</option>';

	foreach ($plugins as $name) {
		print "<option value='" . html_escape($name) . "'" . ($name === $plugin ? ' selected' : '') . '>' . html_escape($name) . '</option>';
	}

	print '</select></td><td>' . __('Publisher', 'restapi') . "</td><td><select name='publisher' class='restapiAutoSubmit'>";
	print "<option value=''>" . __esc('All Publishers', 'restapi') . '</option>';

	foreach ($publishers as $value => $label) {
		print "<option value='" . $value . "'" . ($value === $publisher ? ' selected' : '') . '>' . html_escape($label) . '</option>';
	}

	print '</select></td><td>' . __('Status', 'restapi') . "</td><td><select name='status' class='restapiAutoSubmit'>";
	print "<option value=''>" . __esc('All Statuses', 'restapi') . '</option>';

	foreach ($statuses as $value => $label) {
		print "<option value='" . $value . "'" . ($value === $status ? ' selected' : '') . '>' . html_escape($label) . '</option>';
	}

	print "</select></td><td><button type='submit' class='ui-button ui-corner-all ui-widget'>" . __esc('Show', 'restapi') . '</button></td></tr></table></td></tr>';

	html_end_box();

	print '</form>';

	restapi_ui_help_start('resources', __('About Plugin Resources', 'restapi'));

	print '<p>' . __('Other plugins can publish read-only resources through the restapi_resources hook. A resource is served only after an administrator approves it here, and needs approval again whenever its definition changes. See docs/PLUGIN_DEVELOPERS.md.', 'restapi') . '</p>';
	print '<p>' . __('Built-in resources ship with the REST API and are served as soon as their plugin is enabled. Columns the installed plugin version lacks are left out automatically; credentials and secrets are never published. A plugin that publishes the same resource itself through the restapi_resources hook takes precedence once approved.', 'restapi') . '</p>';

	restapi_ui_help_end();

	$rows = restapi_resource_rows($hook_rows, $published, $builtin, $plugin, $publisher);

	if ($status !== '') {
		$rows = array_values(array_filter($rows, fn (array $row): bool => restapi_card_resource_group($row['status']) === $status));
	}

	html_start_box(__('Resources', 'restapi'), '100%', false, 3, 'center', '');

	if (restapi_setting('restapi_builtin_plugins') != 'on') {
		print "<tr class='even'><td colspan='8' class='textError'>" . __('Built-in Plugin Support is turned off under Settings > REST API.', 'restapi') . '</td></tr>';
	}

	restapi_ui_header([__('Plugin', 'restapi'), __('Path', 'restapi'), __('Publisher', 'restapi'), __('Realm', 'restapi'), __('Fields', 'restapi'), __('Status', 'restapi'), __('Approved', 'restapi'), ['display' => __('Actions', 'restapi'), 'nohide' => true]]);

	if (!cacti_sizeof($rows)) {
		print "<tr class='tableRow'><td colspan='8'><em>" . __('No plugin resources match.', 'restapi') . '</em></td></tr>';
	}

	$url    = restapi_ui_url('restapi.php');
	$hidden = restapi_builtin_hidden();

	foreach ($rows as $row) {
		form_alternate_row('', true);

		print '<td>' . html_escape($row['plugin']) . '</td>';
		print "<td class='restapiMono'>/" . html_escape($row['path']) . '</td>';
		print '<td>' . html_escape($publishers[$row['publisher']]) . '</td>';
		print '<td>' . html_escape($row['realm']) . '</td>';
		print "<td class='restapiFields'>" . html_escape($row['fields']) . '</td>';
		print '<td>' . restapi_admin_resource_badge($row['status']) . ($row['detail'] !== '' ? "<br><span class='restapiMuted'>" . html_escape($row['detail']) . '</span>' : '') . '</td>';

		if ($row['publisher'] === 'api') {
			$approved = "<span class='restapiMuted' title='" . __esc('Built-in resources need no approval.', 'restapi') . "'>" . __('N/A', 'restapi') . '</span>';
		} else {
			$approved = !empty($row['source']['approved_at']) ? restapi_ui_date($row['source']['approved_at']) . ' ' . html_escape($row['source']['username'] ?? '') : '';
		}

		print "<td class='nowrap'>" . $approved . '</td>';
		print "<td class='nowrap'>";

		if ($row['publisher'] === 'api') {
			if ($row['status'] !== 'unavailable') {
				if (in_array($row['path'], $hidden, true)) {
					print restapi_ui_button_form($url, ['action' => 'builtin_show', 'path' => $row['path']], __('Show', 'restapi'));
				} else {
					print restapi_ui_button_form($url, ['action' => 'builtin_hide', 'path' => $row['path']], __('Hide', 'restapi'), '', 'restapiDanger');
				}
			}
		} else {
			$source = $row['source'];
			$form   = ['plugin' => restapi_str($source['plugin']), 'resource' => restapi_str($source['resource'])];

			if (in_array($row['status'], ['pending', 'changed'], true)) {
				print restapi_ui_button_form($url, $form + ['action' => 'approve'], __('Approve', 'restapi'), __('Publish this resource through the API?', 'restapi'));
			}

			if ($source['approved'] === 'on') {
				print restapi_ui_button_form($url, $form + ['action' => 'unapprove'], __('Hide', 'restapi'), '', 'restapiDanger');
			}
		}

		print '</td>';

		form_end_row();
	}

	html_end_box();
}

/**
 * Apache and nginx rewrite rules for the short API path, filled in with
 * this installation's URL path and directory.
 *
 * @return void
 */
function restapi_admin_rewrite_help(): void {
	global $config;

	$prefix = rtrim($config['url_path'], '/');
	$script = $prefix . '/plugins/restapi/api.php';
	$file   = $config['base_path'] . '/plugins/restapi/api.php';
	$quoted = preg_quote($prefix);

	$apache = "RewriteEngine On\n"
		. 'RewriteRule ^' . $quoted . '/api(/.*)?$ ' . $script . "\$1 [PT,L]\n\n"
		. "# PHP-FPM only: pass the Authorization header to PHP.\n"
		. '<Location "' . $script . "\">\n"
		. "    CGIPassAuth On\n"
		. '</Location>';

	$nginx = 'location ~ ^' . $prefix . "/api(?<restapi_path>/.*)?\$ {\n"
		. "    include       fastcgi_params;\n"
		. '    fastcgi_param SCRIPT_FILENAME    ' . $file . ";\n"
		. '    fastcgi_param SCRIPT_NAME        ' . $script . ";\n"
		. "    fastcgi_param PATH_INFO          \$restapi_path;\n"
		. "    fastcgi_param HTTP_AUTHORIZATION \$http_authorization;\n"
		. "    fastcgi_pass  unix:/run/php-fpm/www.sock;  # your PHP-FPM socket\n"
		. '}';

	restapi_ui_help_start('rewrite', __('Short API URL', 'restapi'));

	print '<p>' . __('To serve the API at %s instead of %s, add one of these rules to the web server configuration for Cacti, then set Settings > REST API > Short API Path to %s. The long path keeps working. More layouts, including a dedicated host name, are in contrib/ and the README.', '<code>' . html_escape($prefix . '/api/v1') . '</code>', '<code>' . html_escape($script . '/v1') . '</code>', '<code>' . html_escape($prefix . '/api') . '</code>', 'restapi') . '</p>';
	print '<p><strong>' . __('Apache (VirtualHost, requires mod_rewrite)', 'restapi') . "</strong></p><pre class='restapiExample'>" . html_escape($apache) . '</pre>';
	print '<p><strong>' . __('nginx (server block, before the generic PHP location)', 'restapi') . "</strong></p><pre class='restapiExample'>" . html_escape($nginx) . '</pre>';

	restapi_ui_help_end();
}

/**
 * A label and value row of a Status card.
 *
 * @param string $label Label, plain text.
 * @param string $value Value HTML.
 *
 * @return string
 */
function restapi_admin_status_row(string $label, string $value): string {
	return '<tr><th>' . html_escape($label) . '</th><td>' . $value . '</td></tr>';
}

/**
 * A Status card.
 *
 * @param string $key Card key.
 *
 * @return string '' for an unknown card.
 */
function restapi_admin_status_card(string $key): string {
	$parts = restapi_admin_status_card_parts($key);

	if ($parts === null) {
		return '';
	}

	return restapi_card_chrome($key, restapi_admin_card_catalog('status')[$key], restapi_admin_card_spans()[$key], $parts['severity'], $parts['body']);
}

/**
 * The body and severity of a Status card, without the card chrome.
 *
 * @param string $key   Card key.
 * @param bool   $embed Shown outside the API tab, such as on an Intropage
 *                      dashboard: leaves out the maintenance help and the
 *                      Run Now button, so the card fits a standard panel.
 *
 * @return array{severity:string,body:string}|null Null for an unknown card.
 */
function restapi_admin_status_card_parts(string $key, bool $embed = false): ?array {
	$catalog = restapi_admin_card_catalog('status');

	if (!isset($catalog[$key])) {
		return null;
	}

	switch ($key) {
		case 'config':
			$cfg     = restapi_config();
			$ready   = restapi_config_ready();
			$enabled = restapi_setting('restapi_enabled') == 'on';
			$https   = restapi_setting('restapi_require_https') == 'on';

			$body = "<table class='restapiKv'>"
				. restapi_admin_status_row(__('API Enabled', 'restapi'), card_pill($enabled ? __('Yes', 'restapi') : __('No', 'restapi'), $enabled ? 'up' : 'down'))
				. restapi_admin_status_row(__('HTTPS Required', 'restapi'), card_pill($https ? __('Yes', 'restapi') : __('No (testing only)', 'restapi'), $https ? 'up' : 'warn'))
				. restapi_admin_status_row(__('config.php', 'restapi'), $ready ? card_pill(__('Present', 'restapi'), 'up') . ' ' . __('pepper id %d, %d pepper(s) defined', $cfg['current'], count($cfg['peppers']), 'restapi') : card_pill(__('Missing or invalid', 'restapi'), 'down'))
				. restapi_admin_status_row(__('Base URL', 'restapi'), "<code class='restapiMono'>" . html_escape(restapi_ui_absolute_base()) . '</code>')
				. '</table>';

			$severity = restapi_card_worst([$enabled && $ready ? 'up' : 'down', $https ? 'up' : 'warn']);

			break;
		case 'keys':
			$counts = restapi_card_key_counts(restapi_rows(db_fetch_assoc('SELECT user_id, revoked, expires, grace_until
				FROM plugin_restapi_keys
				WHERE revoked = "" OR revoked_at > DATE_SUB(NOW(), INTERVAL 30 DAY)')));

			$keys = 'restapi.php?tab=keys&filter=&status=';
			$list = __('List these keys', 'restapi');

			$body = restapi_card_tiles([
				['value' => number_format_i18n($counts['active']), 'label' => __('Active', 'restapi'), 'severity' => 'up', 'href' => restapi_admin_tile_url($keys . 'active'), 'title' => $list],
				['value' => number_format_i18n($counts['expiring']), 'label' => __('Expiring Soon', 'restapi'), 'severity' => $counts['expiring'] > 0 ? 'warn' : 'none', 'href' => restapi_admin_tile_url($keys . 'expiring'), 'title' => $list],
				['value' => number_format_i18n($counts['grace']), 'label' => __('In Grace Period', 'restapi'), 'severity' => $counts['grace'] > 0 ? 'warn' : 'none', 'href' => restapi_admin_tile_url($keys . 'grace'), 'title' => $list],
				['value' => number_format_i18n($counts['revoked']), 'label' => __('Revoked (30 Days)', 'restapi'), 'href' => restapi_admin_tile_url($keys . 'recent'), 'title' => $list],
				['value' => number_format_i18n($counts['users']), 'label' => __('Users with Keys', 'restapi')],
			]);

			$severity = $counts['expiring'] + $counts['grace'] > 0 ? 'warn' : 'none';

			break;
		case 'traffic':
			$ctx      = restapi_admin_usage_context(60, -1);
			$thr_sev  = $ctx['throttled'] > 0 ? 'down' : 'up';
			$peak_sev = restapi_card_severity($ctx['peak'], $ctx['rpm']);
			$usage    = restapi_admin_tile_url('restapi.php?tab=usage&window=60');
			$open     = __('Open these requests on the Usage tab', 'restapi');

			$body = restapi_card_tiles([
				['value' => number_format_i18n($ctx['requests']), 'label' => __('Requests', 'restapi'), 'href' => $usage, 'title' => $open],
				['value' => number_format_i18n($ctx['peak']), 'label' => __('Peak per Minute', 'restapi'), 'severity' => $peak_sev],
				['value' => number_format_i18n($ctx['throttled']), 'label' => __('Throttled (429)', 'restapi'), 'severity' => $thr_sev, 'href' => $usage, 'title' => $open],
				['value' => number_format_i18n($ctx['errors']), 'label' => __('Errors', 'restapi'), 'severity' => $ctx['errors'] > 0 ? 'warn' : 'up', 'href' => $usage, 'title' => $open],
				['value' => number_format_i18n($ctx['users']), 'label' => __('Active Users', 'restapi'), 'href' => $usage, 'title' => __('List these users', 'restapi')],
			]);

			$severity = restapi_card_worst([$thr_sev, $peak_sev]);

			break;
		case 'limits':
			$system  = restapi_system_limits();
			$blocked = (int) db_fetch_cell('SELECT COUNT(*) FROM plugin_restapi_user_limits WHERE blocked = "on"');
			$list    = __('List these overrides', 'restapi');

			$body = restapi_card_tiles([
				['value' => __('%s/min', number_format_i18n($system['rpm']), 'restapi'), 'label' => __('System Limit', 'restapi')],
				['value' => number_format_i18n($system['burst']), 'label' => __('System Burst', 'restapi')],
				['value' => __('%s/min', number_format_i18n(restapi_setting_int('restapi_rate_user_rpm', 1, 1000000)), 'restapi'), 'label' => __('Default User Limit', 'restapi')],
				['value' => number_format_i18n((int) db_fetch_cell('SELECT COUNT(*) FROM plugin_restapi_user_limits')), 'label' => __('User Overrides', 'restapi'), 'href' => restapi_admin_tile_url('restapi.php?tab=limits&blocked='), 'title' => $list],
				['value' => number_format_i18n($blocked), 'label' => __('Blocked Users', 'restapi'), 'severity' => $blocked > 0 ? 'warn' : 'none', 'href' => restapi_admin_tile_url('restapi.php?tab=limits&blocked=on'), 'title' => $list],
			]);

			$severity = 'none';

			break;
		case 'resources':
			// Read the hook rows after restapi_plugin_resources(), which records what the plugins publish, as the tab does.
			$published = restapi_plugin_resources(true);
			$builtin   = restapi_builtin_resources(true);
			$hook_rows = restapi_rows(db_fetch_assoc('SELECT *
				FROM plugin_restapi_plugin_resources'));

			$counts = restapi_card_resource_counts(restapi_resource_rows($hook_rows, $published, $builtin));
			$res    = 'restapi.php?tab=resources&plugin=&publisher=&status=';
			$list   = __('List these resources', 'restapi');

			$body = restapi_card_tiles([
				['value' => number_format_i18n($counts['served']), 'label' => __('Built-in Served', 'restapi'), 'severity' => 'up', 'href' => restapi_admin_tile_url($res . 'served'), 'title' => $list],
				['value' => number_format_i18n($counts['unavailable']), 'label' => __('Built-in Unavailable', 'restapi'), 'severity' => $counts['unavailable'] > 0 ? 'warn' : 'none', 'href' => restapi_admin_tile_url($res . 'unavailable'), 'title' => $list],
				['value' => number_format_i18n($counts['approved']), 'label' => __('Plugin Approved', 'restapi'), 'href' => restapi_admin_tile_url($res . 'approved'), 'title' => $list],
				['value' => number_format_i18n($counts['pending']), 'label' => __('Awaiting Approval', 'restapi'), 'severity' => $counts['pending'] > 0 ? 'warn' : 'none', 'href' => restapi_admin_tile_url($res . 'pending'), 'title' => $list],
				['value' => number_format_i18n($counts['attention']), 'label' => __('Need Attention', 'restapi'), 'severity' => $counts['attention'] > 0 ? 'down' : 'none', 'href' => restapi_admin_tile_url($res . 'attention'), 'title' => $list],
			]);

			$severity = restapi_card_worst([$counts['attention'] > 0 ? 'down' : 'none', $counts['pending'] + $counts['unavailable'] > 0 ? 'warn' : 'none']);

			break;
		default:
			$last = (int) read_config_option('restapi_last_maintenance');
			$age  = $last > 0 ? time() - $last : -1;

			$severity = $age < 0 ? 'down' : ($age < 7200 ? 'up' : ($age < 90000 ? 'warn' : 'down'));

			$body = card_tiles([
				['value' => $last > 0 ? restapi_card_age($age) : __('Never', 'restapi'), 'label' => __('Since the Last Run', 'restapi'), 'severity' => $severity],
				['value' => number_format_i18n(restapi_setting_int('restapi_usage_retention', 1, 365)), 'label' => __('Usage Kept (Days)', 'restapi')],
			])
				. ($embed ? '' : "<p class='ccBarLabel'>" . __('Runs hourly from the poller: purges old usage, ends grace periods, deletes keys revoked or expired more than 90 days ago and emails expiry reminders.', 'restapi') . '</p>'
					. restapi_ui_button_form(restapi_ui_url('restapi.php'), ['action' => 'run_maintenance'], __('Run Now', 'restapi')));
	}

	return ['severity' => $severity, 'body' => $body];
}

/**
 * Status: a card dashboard, then the config.php and short URL help.
 *
 * @return void
 */
function restapi_admin_status(): void {
	$catalog = restapi_admin_card_catalog('status');

	print restapi_cards_grid('status', $catalog, restapi_cards_layout('status', $catalog), 'restapi_admin_status_card', []);

	if (!restapi_config_ready()) {
		$file   = restapi_plugin_path() . '/config.php';
		$render = restapi_config_render();

		html_start_box(__('Create config.php', 'restapi'), '100%', false, 3, 'center', '');

		print "<tr class='even'><td>";
		print '<p>' . __('The web server could not write %s. Create it with the content below (a fresh random pepper is generated on every page view), owned by root and readable by the web server group (mode 0640). Keep a backup: losing it invalidates every API key.', '<code>' . html_escape($file) . '</code>', 'restapi') . '</p>';

		if ($render !== false) {
			print "<pre class='restapiExample'>" . html_escape($render) . '</pre>';
		}

		print '</td></tr>';

		html_end_box();
	}

	restapi_admin_rewrite_help();
}

/**
 * Answer a card dashboard request: action=card returns one card as JSON
 * {"html": ...}, action=cards_layout saves the caller's layout and
 * action=cards_refresh the caller's auto-refresh interval.
 *
 * @param string $action  card, cards_layout or cards_refresh.
 * @param int    $user_id Administrator.
 *
 * @return never
 */
function restapi_admin_cards_ajax(string $action, int $user_id): never {
	header('Content-Type: application/json; charset=utf-8');
	header('Cache-Control: private, no-cache');

	$dash = restapi_str(get_nfilter_request_var('dash'));

	if (!in_array($dash, ['usage', 'usage_user', 'status'], true)) {
		$dash = 'usage';
	}

	if ($action === 'cards_refresh') {
		// csrf-magic documents csrf_check() as returning true; it returns false for a bad token.
		/** @var bool $csrf_ok */
		$csrf_ok = csrf_check(false);
		$posted  = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
		$seconds = $posted && $csrf_ok ? restapi_cards_refresh_parse(restapi_str(get_nfilter_request_var('refresh'))) : null;

		if ($seconds === null) {
			http_response_code(400);

			print json_encode(['error' => __('The refresh interval could not be saved.', 'restapi')]);

			exit;
		}

		set_user_setting(restapi_cards_setting($dash) . '_refresh', (string) $seconds, $user_id);

		print json_encode(['ok' => true]);

		exit;
	}

	if ($action === 'cards_layout') {
		// csrf-magic documents csrf_check() as returning true; it returns false for a bad token.
		/** @var bool $csrf_ok */
		$csrf_ok = csrf_check(false);
		$posted  = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
		$layout  = $posted && $csrf_ok ? restapi_cards_parse(restapi_str(get_nfilter_request_var('layout')), restapi_admin_card_catalog($dash)) : null;

		if ($layout === null) {
			http_response_code(400);

			print json_encode(['error' => __('The card layout could not be saved.', 'restapi')]);

			exit;
		}

		set_user_setting(restapi_cards_setting($dash), (string) json_encode($layout), $user_id);

		print json_encode(['ok' => true]);

		exit;
	}

	$card = restapi_str(get_nfilter_request_var('card'));

	if ($dash === 'status') {
		$html = restapi_admin_status_card($card);
	} else {
		[$window, $drill] = restapi_admin_usage_request();

		$html = restapi_admin_usage_card($card, restapi_admin_usage_context($window, $drill));
	}

	if ($html === '') {
		http_response_code(404);
	}

	print json_encode(['html' => $html]);

	exit;
}
