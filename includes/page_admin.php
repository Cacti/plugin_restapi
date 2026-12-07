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

			if (restapi_key_revoke((int) get_filter_request_var('id'), $user_id, 'revoked by administrator')) {
				raise_message('restapi_ok', __('The key was revoked.', 'restapi'), MESSAGE_LEVEL_INFO);
			}

			break;
		case 'save_limit':
			$tab    = 'limits';
			$target = (int) get_filter_request_var('user_id');
			$rpm    = (int) get_filter_request_var('rpm');
			$burst  = (int) get_filter_request_var('burst');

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
				[$target, $rpm, $burst, isset_request_var('blocked') ? 'on' : '', mb_substr((string) get_nfilter_request_var('notes'), 0, 255), $user_id]);

			db_execute_prepared('DELETE FROM plugin_restapi_buckets
				WHERE scope = ?',
				['user:' . $target]);

			restapi_audit('limit.save', $target, 0, $user_id, ['rpm' => $rpm, 'burst' => $burst, 'blocked' => isset_request_var('blocked') ? 'on' : '']);
			raise_message('restapi_ok', __('Limit saved.', 'restapi'), MESSAGE_LEVEL_INFO);

			break;
		case 'delete_limit':
			$tab    = 'limits';
			$target = (int) get_filter_request_var('user_id');

			db_execute_prepared('DELETE FROM plugin_restapi_user_limits
				WHERE user_id = ?',
				[$target]);

			restapi_audit('limit.delete', $target, 0, $user_id);
			raise_message('restapi_ok', __('The user now uses the default limits.', 'restapi'), MESSAGE_LEVEL_INFO);

			break;
		case 'approve':
		case 'unapprove':
			$tab      = 'resources';
			$plugin   = (string) get_nfilter_request_var('plugin');
			$resource = (string) get_nfilter_request_var('resource');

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
			$path   = (string) get_nfilter_request_var('path');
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
 * A metric box cell.
 *
 * @param string $label Label.
 * @param string $value Value.
 *
 * @return string
 */
function restapi_admin_metric(string $label, string $value): string {
	return "<div class='restapiMetric'><div class='restapiMetricValue'>" . $value . "</div><div class='restapiMetricLabel'>" . html_escape($label) . '</div></div>';
}

/**
 * Who is querying and how fast.
 *
 * @return void
 */
function restapi_admin_usage(): void {
	$windows = restapi_admin_windows();
	$window  = (int) get_nfilter_request_var('window');

	if (!isset($windows[$window])) {
		$window = 15;
	}

	$drill = isset_request_var('user_id') ? (int) get_filter_request_var('user_id') : -1;

	print "<form method='get' action='" . html_escape(restapi_ui_url('restapi.php')) . "'>";
	print "<input type='hidden' name='tab' value='usage'>";

	if ($drill >= 0) {
		print "<input type='hidden' name='user_id' value='" . $drill . "'>";
	}

	html_start_box(__('REST API Usage', 'restapi'), '100%', false, 3, 'center', '');

	print "<tr class='even'><td><table class='filterTable'><tr><td>" . __('Window', 'restapi') . "</td><td><select name='window' class='restapiAutoSubmit'>";

	foreach ($windows as $minutes => $label) {
		print "<option value='" . $minutes . "'" . ($minutes === $window ? ' selected' : '') . '>' . html_escape($label) . '</option>';
	}

	print "</select></td><td><button type='submit' class='ui-button ui-corner-all ui-widget'>" . __esc('Refresh', 'restapi') . '</button></td>';

	if ($drill >= 0) {
		print "<td><a class='linkEditMain' href='" . html_escape(restapi_ui_url('restapi.php?tab=usage&window=' . $window)) . "'>" . __('Back to all users', 'restapi') . '</a></td>';
	}

	print '</tr></table></td></tr>';

	html_end_box();

	print '</form>';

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

	$peak = db_fetch_cell_prepared("SELECT COALESCE(MAX(m.total), 0)
		FROM (
			SELECT SUM(u.requests) AS total
			FROM plugin_restapi_usage AS u
			WHERE u.ts_minute >= DATE_SUB(NOW(), INTERVAL ? MINUTE)
			$user_where
			GROUP BY u.ts_minute
		) AS m",
		[$window]);

	$current = db_fetch_cell("SELECT COALESCE(SUM(u.requests), 0)
		FROM plugin_restapi_usage AS u
		WHERE u.ts_minute >= DATE_FORMAT(DATE_SUB(NOW(), INTERVAL 1 MINUTE), '%Y-%m-%d %H:%i:00')
		$user_where");

	$system = restapi_system_limits();
	$level  = restapi_bucket_level('system', $system['rpm'] / 60, $system['burst']);

	html_start_box($drill >= 0 ? __('Summary for %s', html_escape(get_username($drill) ?: __('Unauthenticated', 'restapi')), 'restapi') : __('System Summary', 'restapi'), '100%', false, 3, 'center', '');

	print "<tr class='even'><td><div class='restapiMetrics'>";
	print restapi_admin_metric(__('Requests', 'restapi'), number_format_i18n((int) $totals['requests']));
	print restapi_admin_metric(__('Average per Minute', 'restapi'), number_format_i18n(round($totals['requests'] / $window, 1), 1));
	print restapi_admin_metric(__('Peak per Minute', 'restapi'), number_format_i18n((int) $peak));
	print restapi_admin_metric(__('Last 2 Minutes', 'restapi'), number_format_i18n((int) $current));
	print restapi_admin_metric(__('Throttled (429)', 'restapi'), number_format_i18n((int) $totals['throttled']));
	print restapi_admin_metric(__('Errors', 'restapi'), number_format_i18n((int) $totals['errors']));

	if ($drill < 0) {
		print restapi_admin_metric(__('Active Users', 'restapi'), number_format_i18n((int) $totals['users']));
		print restapi_admin_metric(__('Client Addresses', 'restapi'), number_format_i18n((int) $totals['ips']));
		print restapi_admin_metric(__('System Limit', 'restapi'), __('%s/min, burst %s', number_format_i18n($system['rpm']), number_format_i18n($system['burst']), 'restapi'));
		print restapi_admin_metric(__('System Tokens Left', 'restapi'), number_format_i18n((int) $level) . ' / ' . number_format_i18n($system['burst']));
	} else {
		$limits = restapi_user_limits($drill);
		$ulevel = restapi_bucket_level('user:' . $drill, $limits['rpm'] / 60, $limits['burst']);

		print restapi_admin_metric(__('User Limit', 'restapi'), __('%s/min, burst %s', number_format_i18n($limits['rpm']), number_format_i18n($limits['burst']), 'restapi'));
		print restapi_admin_metric(__('User Tokens Left', 'restapi'), number_format_i18n((int) $ulevel) . ' / ' . number_format_i18n($limits['burst']));
	}

	print '</div></td></tr>';

	html_end_box();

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
		__('Keys', 'restapi'),
		__('Requests', 'restapi'),
		__('Avg / Min', 'restapi'),
		__('Peak / Min', 'restapi'),
		__('Limit / Min', 'restapi'),
		__('Throttled', 'restapi'),
		__('Errors', 'restapi'),
		__('Avg ms', 'restapi'),
		__('Data', 'restapi'),
		__('Addresses', 'restapi'),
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
		$hot   = ($limit !== null && $peak >= $limit['rpm'] * 0.8) || $row['throttled'] > 0;

		form_alternate_row('user' . $uid, true);

		print "<td><a class='linkEditMain' href='" . html_escape(restapi_ui_url('restapi.php?tab=usage&window=' . $window . '&user_id=' . $uid)) . "'>" . html_escape($label) . '</a></td>';
		print "<td class='right'>" . (int) $row['keys_used'] . '</td>';
		print "<td class='right'>" . number_format_i18n((int) $row['requests']) . '</td>';
		print "<td class='right'>" . number_format_i18n(round($row['requests'] / $window, 1), 1) . '</td>';
		print "<td class='right" . ($hot ? ' restapiHot' : '') . "'>" . number_format_i18n($peak) . '</td>';
		print "<td class='right'>" . ($limit !== null ? number_format_i18n($limit['rpm']) . ($limit['override'] ? ' *' : '') : '-') . '</td>';
		print "<td class='right" . ($row['throttled'] > 0 ? ' restapiHot' : '') . "'>" . number_format_i18n((int) $row['throttled']) . '</td>';
		print "<td class='right'>" . number_format_i18n((int) $row['errors']) . '</td>';
		print "<td class='right'>" . number_format_i18n($row['requests'] > 0 ? round($row['msecs'] / $row['requests']) : 0) . '</td>';
		print "<td class='right'>" . html_escape(restapi_admin_bytes((int) $row['bytes'])) . '</td>';
		print "<td class='right'>" . (int) $row['ips'] . '</td>';
		print '<td>' . restapi_ui_date($row['last_seen']) . '</td>';

		form_end_row();
	}

	html_end_box();

	print "<p class='restapiMuted'>" . __('* the user has an administrator override. Peaks at or above %d%% of the limit are highlighted.', 80, 'restapi') . '</p>';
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
	$rows = restapi_rows(db_fetch_assoc_prepared('SELECT u.key_id, k.name, k.prefix,
		SUM(u.requests) AS requests,
		SUM(u.throttled) AS throttled,
		SUM(u.errors) AS errors,
		MAX(u.ts_minute) AS last_seen
		FROM plugin_restapi_usage AS u
		LEFT JOIN plugin_restapi_keys AS k
		ON k.id = u.key_id
		WHERE u.ts_minute >= DATE_SUB(NOW(), INTERVAL ? MINUTE)
		AND u.user_id = ?
		GROUP BY u.key_id, k.name, k.prefix
		ORDER BY requests DESC',
		[$window, $user_id]));

	html_start_box(__('Keys', 'restapi'), '100%', false, 3, 'center', '');

	restapi_ui_header([__('Key', 'restapi'), __('Requests', 'restapi'), __('Avg / Min', 'restapi'), __('Throttled', 'restapi'), __('Errors', 'restapi'), __('Last Seen', 'restapi')]);

	foreach ($rows as $row) {
		form_alternate_row('', true);

		print '<td>' . html_escape(($row['name'] ?? __('(deleted)', 'restapi')) . ($row['prefix'] ? ' (cacti_' . $row['prefix'] . '_…)' : '')) . '</td>';
		print "<td class='right'>" . number_format_i18n((int) $row['requests']) . '</td>';
		print "<td class='right'>" . number_format_i18n(round($row['requests'] / $window, 1), 1) . '</td>';
		print "<td class='right'>" . number_format_i18n((int) $row['throttled']) . '</td>';
		print "<td class='right'>" . number_format_i18n((int) $row['errors']) . '</td>';
		print '<td>' . restapi_ui_date($row['last_seen']) . '</td>';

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

	restapi_ui_header([__('Endpoint', 'restapi'), __('Requests', 'restapi'), __('Avg / Min', 'restapi'), __('Throttled', 'restapi'), __('Errors', 'restapi'), __('Avg ms', 'restapi'), __('Data', 'restapi')]);

	foreach ($rows as $row) {
		form_alternate_row('', true);

		print "<td class='restapiMono'>" . html_escape($row['resource']) . '</td>';
		print "<td class='right'>" . number_format_i18n((int) $row['requests']) . '</td>';
		print "<td class='right'>" . number_format_i18n(round($row['requests'] / $window, 1), 1) . '</td>';
		print "<td class='right'>" . number_format_i18n((int) $row['throttled']) . '</td>';
		print "<td class='right'>" . number_format_i18n((int) $row['errors']) . '</td>';
		print "<td class='right'>" . number_format_i18n($row['requests'] > 0 ? round($row['msecs'] / $row['requests']) : 0) . '</td>';
		print "<td class='right'>" . html_escape(restapi_admin_bytes((int) $row['bytes'])) . '</td>';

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

	restapi_ui_header([__('Address', 'restapi'), __('Requests', 'restapi'), __('Unauthenticated', 'restapi'), __('Throttled', 'restapi'), __('Errors', 'restapi'), __('Users', 'restapi')]);

	foreach ($rows as $row) {
		$users = [];

		foreach (array_filter(explode(',', (string) $row['users'])) as $uid) {
			$users[] = get_username((int) $uid);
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
	$status = get_nfilter_request_var('status');
	$status = in_array($status, ['all', 'usable', 'revoked'], true) ? $status : 'usable';
	$filter = (string) get_nfilter_request_var('filter');

	print "<form method='get' action='" . html_escape(restapi_ui_url('restapi.php')) . "'><input type='hidden' name='tab' value='keys'>";

	html_start_box(__('API Keys', 'restapi'), '100%', false, 3, 'center', '');

	print "<tr class='even'><td><table class='filterTable'><tr><td>" . __('Search', 'restapi') . "</td><td><input type='text' name='filter' size='25' value='" . html_escape($filter) . "'></td>";
	print '<td>' . __('Status', 'restapi') . "</td><td><select name='status' class='restapiAutoSubmit'>";

	foreach (['usable' => __('Usable', 'restapi'), 'revoked' => __('Revoked', 'restapi'), 'all' => __('All', 'restapi')] as $value => $label) {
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
	}

	if ($filter !== '') {
		$where[]  = '(k.name LIKE ? OR ua.username LIKE ? OR k.prefix LIKE ? OR k.last_ip LIKE ?)';
		$like     = '%' . $filter . '%';
		$params   = [$like, $like, $like, $like];
	}

	$sql_where = cacti_sizeof($where) ? 'WHERE ' . implode(' AND ', $where) : '';

	$keys = restapi_rows(db_fetch_assoc_prepared("SELECT k.*, ua.username
		FROM plugin_restapi_keys AS k
		LEFT JOIN user_auth AS ua
		ON ua.id = k.user_id
		$sql_where
		ORDER BY k.last_used DESC, k.created DESC
		LIMIT 500",
		$params));

	html_start_box('', '100%', false, 3, 'center', '');

	restapi_ui_header([
		['display' => __('User', 'restapi'), 'nohide' => true],
		['display' => __('Name', 'restapi'), 'nohide' => true],
		__('Key', 'restapi'),
		__('Scopes', 'restapi'),
		__('Allowed From', 'restapi'),
		__('Created', 'restapi'),
		__('Expires', 'restapi'),
		__('Last Used', 'restapi'),
		__('Requests', 'restapi'),
		['display' => __('Status', 'restapi'), 'nohide' => true],
		['display' => __('Actions', 'restapi'), 'nohide' => true],
	]);

	if (!cacti_sizeof($keys)) {
		print "<tr class='tableRow'><td colspan='11'><em>" . __('No keys found.', 'restapi') . '</em></td></tr>';
	}

	foreach ($keys as $key) {
		$key_status = restapi_key_status($key);

		form_alternate_row('key' . $key['id'], true);

		print '<td>' . html_escape($key['username'] ?? '#' . $key['user_id']) . '</td>';
		print '<td>' . html_escape($key['name']) . '</td>';
		print "<td class='restapiMono'>cacti_" . html_escape($key['prefix']) . '_…</td>';
		print '<td>' . html_escape($key['scopes'] === '*' ? __('All', 'restapi') : str_replace(',', ', ', $key['scopes'])) . '</td>';
		print '<td>' . html_escape($key['allowed_cidrs'] === '' ? __('Anywhere', 'restapi') : str_replace(',', ', ', $key['allowed_cidrs'])) . '</td>';
		print '<td>' . restapi_ui_date($key['created']) . '</td>';
		print '<td>' . restapi_ui_date($key_status === 'grace' ? $key['grace_until'] : $key['expires']) . '</td>';
		print '<td>' . restapi_ui_date($key['last_used']) . ($key['last_ip'] !== '' ? '<br><span class="restapiMuted">' . html_escape($key['last_ip']) . ' ' . html_escape($key['last_path']) . '</span>' : '') . '</td>';
		print "<td class='right'>" . number_format_i18n((int) $key['use_count']) . '</td>';
		print '<td>' . restapi_ui_status_badge($key_status) . ($key['revoked_reason'] !== '' ? '<br><span class="restapiMuted">' . html_escape($key['revoked_reason']) . '</span>' : '') . '</td>';
		print '<td>';

		if (in_array($key_status, ['active', 'expiring', 'grace'], true)) {
			print restapi_ui_button_form(restapi_ui_url('restapi.php'), ['action' => 'revoke_key', 'id' => (string) $key['id']], __('Revoke', 'restapi'), __('Revoke this key now?', 'restapi'), 'restapiDanger');
		}

		print '</td>';

		form_end_row();
	}

	html_end_box();
}

/**
 * Per user rate limit overrides and blocks.
 *
 * @return void
 */
function restapi_admin_limits(): void {
	$user   = restapi_system_limits();
	$def    = ['rpm' => restapi_setting_int('restapi_rate_user_rpm', 1, 1000000), 'burst' => restapi_setting_int('restapi_rate_user_burst', 1, 1000000)];
	$edit   = isset_request_var('user_id') ? (int) get_filter_request_var('user_id') : 0;
	$row    = $edit > 0 ? db_fetch_row_prepared('SELECT * FROM plugin_restapi_user_limits WHERE user_id = ?', [$edit]) : [];

	html_start_box(__('Rate Limit Levels', 'restapi'), '100%', false, 3, 'center', '');

	print "<tr class='even'><td>";
	print '<p>' . __('Every request is charged first to the caller\'s user bucket and then to the shared system bucket. Graph images cost 10 tokens, graph data 5, everything else 1 unless a plugin sets a higher cost.', 'restapi') . '</p>';
	print '<p>' . __('System: %s requests/minute, burst %s. Default per user: %s requests/minute, burst %s. Change the defaults under Settings > REST API.', number_format_i18n($user['rpm']), number_format_i18n($user['burst']), number_format_i18n($def['rpm']), number_format_i18n($def['burst']), 'restapi') . '</p>';
	print '</td></tr>';

	html_end_box();

	$users = restapi_rows(db_fetch_assoc('SELECT id, username, full_name
		FROM user_auth
		WHERE enabled = "on"
		ORDER BY username'));

	print "<form method='post' action='" . html_escape(restapi_ui_url('restapi.php')) . "'>";
	print "<input type='hidden' name='action' value='save_limit'>";

	html_start_box(__('Set a Per User Override', 'restapi'), '100%', false, 3, 'center', '');

	print "<tr class='even'><td><table class='restapiForm'>";
	print '<tr><td>' . __('User', 'restapi') . "</td><td><select name='user_id'>";

	foreach ($users as $u) {
		print "<option value='" . (int) $u['id'] . "'" . ((int) $u['id'] === $edit ? ' selected' : '') . '>' . html_escape($u['username'] . ($u['full_name'] !== '' ? ' (' . $u['full_name'] . ')' : '')) . '</option>';
	}

	print '</select></td></tr>';
	print '<tr><td>' . __('Requests per Minute', 'restapi') . "</td><td><input type='number' min='0' name='rpm' value='" . (int) ($row['rpm'] ?? $def['rpm']) . "'> <span class='restapiMuted'>" . __('0 uses the default', 'restapi') . '</span></td></tr>';
	print '<tr><td>' . __('Burst', 'restapi') . "</td><td><input type='number' min='0' name='burst' value='" . (int) ($row['burst'] ?? $def['burst']) . "'></td></tr>";
	print '<tr><td>' . __('Block API Access', 'restapi') . "</td><td><input type='checkbox' name='blocked' value='on'" . (($row['blocked'] ?? '') === 'on' ? ' checked' : '') . '></td></tr>';
	print '<tr><td>' . __('Notes', 'restapi') . "</td><td><input type='text' name='notes' size='50' maxlength='255' value='" . html_escape($row['notes'] ?? '') . "'></td></tr>";
	print "<tr><td></td><td><button type='submit' class='ui-button ui-corner-all ui-widget ui-state-active'>" . __esc('Save', 'restapi') . '</button></td></tr>';
	print '</table></td></tr>';

	html_end_box();

	print '</form>';

	$rows = restapi_rows(db_fetch_assoc('SELECT l.*, ua.username, ub.username AS updated_by_name
		FROM plugin_restapi_user_limits AS l
		LEFT JOIN user_auth AS ua
		ON ua.id = l.user_id
		LEFT JOIN user_auth AS ub
		ON ub.id = l.updated_by
		ORDER BY ua.username'));

	html_start_box(__('Current Overrides', 'restapi'), '100%', false, 3, 'center', '');

	restapi_ui_header([__('User', 'restapi'), __('Requests / Min', 'restapi'), __('Burst', 'restapi'), __('Blocked', 'restapi'), __('Notes', 'restapi'), __('Updated', 'restapi'), ['display' => __('Actions', 'restapi'), 'nohide' => true]]);

	if (!cacti_sizeof($rows)) {
		print "<tr class='tableRow'><td colspan='7'><em>" . __('No overrides. Every user has the default limits.', 'restapi') . '</em></td></tr>';
	}

	foreach ($rows as $r) {
		form_alternate_row('', true);

		print "<td><a class='linkEditMain' href='" . html_escape(restapi_ui_url('restapi.php?tab=limits&user_id=' . (int) $r['user_id'])) . "'>" . html_escape($r['username'] ?? '#' . $r['user_id']) . '</a></td>';
		print "<td class='right'>" . ((int) $r['rpm'] > 0 ? number_format_i18n((int) $r['rpm']) : __('Default', 'restapi')) . '</td>';
		print "<td class='right'>" . ((int) $r['burst'] > 0 ? number_format_i18n((int) $r['burst']) : __('Default', 'restapi')) . '</td>';
		print '<td>' . ($r['blocked'] === 'on' ? "<span class='restapiBadge restapiBadge-revoked'>" . __('Blocked', 'restapi') . '</span>' : '') . '</td>';
		print '<td>' . html_escape($r['notes']) . '</td>';
		print '<td>' . restapi_ui_date($r['updated']) . ' ' . html_escape($r['updated_by_name'] ?? '') . '</td>';
		print '<td>' . restapi_ui_button_form(restapi_ui_url('restapi.php'), ['action' => 'delete_limit', 'user_id' => (string) $r['user_id']], __('Remove', 'restapi')) . '</td>';

		form_end_row();
	}

	html_end_box();
}

/**
 * Plugin resource approvals.
 *
 * @return void
 */
function restapi_admin_resources(): void {
	$resources = restapi_plugin_resources(true);
	$rows      = restapi_rows(db_fetch_assoc('SELECT r.*, ua.username
		FROM plugin_restapi_plugin_resources AS r
		LEFT JOIN user_auth AS ua
		ON ua.id = r.approved_by
		ORDER BY r.plugin, r.resource'));

	html_start_box(__('Plugin Resources', 'restapi'), '100%', false, 3, 'center', '');

	print "<tr class='even'><td colspan='8'>" . __('Other plugins can publish read-only resources through the restapi_resources hook. A resource is served only after an administrator approves it here, and needs approval again whenever its definition changes. See docs/PLUGIN_DEVELOPERS.md.', 'restapi') . '</td></tr>';

	restapi_ui_header([__('Plugin', 'restapi'), __('Resource', 'restapi'), __('Path', 'restapi'), __('Realm', 'restapi'), __('Fields', 'restapi'), __('Status', 'restapi'), __('Approved', 'restapi'), ['display' => __('Actions', 'restapi'), 'nohide' => true]]);

	if (!cacti_sizeof($rows)) {
		print "<tr class='tableRow'><td colspan='8'><em>" . __('No plugin has published a resource yet.', 'restapi') . '</em></td></tr>';
	}

	foreach ($rows as $row) {
		$path    = 'plugins/' . $row['plugin'] . '/' . $row['resource'];
		$res     = $resources[$path] ?? null;
		$enabled = api_plugin_is_enabled($row['plugin']);

		if (!$enabled || $res === null) {
			$state = "<span class='restapiBadge restapiBadge-expired'>" . __('Plugin disabled', 'restapi') . '</span>';
		} elseif ($row['last_error'] !== '') {
			$state = "<span class='restapiBadge restapiBadge-revoked'>" . __('Invalid', 'restapi') . "</span><br><span class='restapiMuted'>" . html_escape($row['last_error']) . '</span>';
		} elseif ($row['approved'] === 'on' && $row['approved_fp'] === $row['fingerprint']) {
			$state = "<span class='restapiBadge restapiBadge-active'>" . __('Approved', 'restapi') . '</span>';
		} elseif ($row['approved'] === 'on') {
			$state = "<span class='restapiBadge restapiBadge-expiring'>" . __('Changed since approval', 'restapi') . '</span>';
		} else {
			$state = "<span class='restapiBadge restapiBadge-grace'>" . __('Pending approval', 'restapi') . '</span>';
		}

		form_alternate_row('', true);

		print '<td>' . html_escape($row['plugin']) . '</td>';
		print '<td>' . html_escape($row['resource']) . '</td>';
		print "<td class='restapiMono'>/" . html_escape($path) . '</td>';
		print '<td>' . html_escape($res !== null ? implode(', ', (array) $res['realm']) : '') . '</td>';
		print '<td>' . html_escape($res !== null && isset($res['fields']) ? implode(', ', array_keys($res['fields'])) : '') . '</td>';
		print '<td>' . $state . '</td>';
		print '<td>' . ($row['approved_at'] ? restapi_ui_date($row['approved_at']) . ' ' . html_escape($row['username'] ?? '') : '') . '</td>';
		print '<td>';

		$hidden = ['plugin' => $row['plugin'], 'resource' => $row['resource']];

		if ($row['last_error'] === '' && $res !== null && !($row['approved'] === 'on' && $row['approved_fp'] === $row['fingerprint'])) {
			print restapi_ui_button_form(restapi_ui_url('restapi.php'), $hidden + ['action' => 'approve'], __('Approve', 'restapi'), __('Publish this resource through the API?', 'restapi'));
		}

		if ($row['approved'] === 'on') {
			print restapi_ui_button_form(restapi_ui_url('restapi.php'), $hidden + ['action' => 'unapprove'], __('Hide', 'restapi'), '', 'restapiDanger');
		}

		print '</td>';

		form_end_row();
	}

	html_end_box();

	restapi_admin_builtin();
}

/**
 * Built-in plugin support: every resource restapi serves for an enabled
 * plugin without that plugin's help, with a Hide/Show switch.
 *
 * @return void
 */
function restapi_admin_builtin(): void {
	$resources = restapi_builtin_resources(true);
	$global    = restapi_setting('restapi_builtin_plugins') == 'on';

	html_start_box(__('Built-in Plugin Support', 'restapi'), '100%', false, 3, 'center', '');

	print "<tr class='even'><td colspan='6'>" . __('These resources ship with the REST API and are served as soon as their plugin is enabled. Columns the installed plugin version lacks are left out automatically; credentials and secrets are never published. A plugin that publishes the same resource itself through the restapi_resources hook takes precedence once approved above.', 'restapi');

	if (!$global) {
		print "<br><span class='textError'>" . __('Built-in Plugin Support is turned off under Settings > REST API.', 'restapi') . '</span>';
	}

	print '</td></tr>';

	restapi_ui_header([__('Plugin', 'restapi'), __('Path', 'restapi'), __('Realm', 'restapi'), __('Fields', 'restapi'), __('Status', 'restapi'), ['display' => __('Actions', 'restapi'), 'nohide' => true]]);

	if (!cacti_sizeof($resources)) {
		print "<tr class='tableRow'><td colspan='6'><em>" . __('None of the plugins with built-in support is enabled.', 'restapi') . '</em></td></tr>';
	}

	foreach ($resources as $path => $res) {
		if ($res['_reason'] !== '') {
			$state = "<span class='restapiBadge restapiBadge-revoked'>" . __('Unavailable', 'restapi') . "</span><br><span class='restapiMuted'>" . html_escape($res['_reason']) . '</span>';
		} elseif ($res['_hidden']) {
			$state = "<span class='restapiBadge restapiBadge-expired'>" . __('Hidden', 'restapi') . '</span>';
		} else {
			$state = "<span class='restapiBadge restapiBadge-active'>" . __('Served', 'restapi') . '</span>';
		}

		if (cacti_sizeof($res['_dropped'])) {
			$state .= "<br><span class='restapiMuted'>" . __('Not in this plugin version: %s', html_escape(implode(', ', $res['_dropped'])), 'restapi') . '</span>';
		}

		form_alternate_row('', true);

		print '<td>' . html_escape($res['plugin']) . '</td>';
		print "<td class='restapiMono'>/" . html_escape($path) . '</td>';
		print '<td>' . html_escape(implode(', ', (array) $res['realm'])) . '</td>';
		print '<td>' . html_escape(implode(', ', array_keys((array) ($res['fields'] ?? [])))) . '</td>';
		print '<td>' . $state . '</td>';
		print '<td>';

		if ($res['_reason'] === '') {
			if (in_array($path, restapi_builtin_hidden(), true)) {
				print restapi_ui_button_form(restapi_ui_url('restapi.php'), ['action' => 'builtin_show', 'path' => $path], __('Show', 'restapi'));
			} else {
				print restapi_ui_button_form(restapi_ui_url('restapi.php'), ['action' => 'builtin_hide', 'path' => $path], __('Hide', 'restapi'), '', 'restapiDanger');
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

	html_start_box(__('Short API URL', 'restapi'), '100%', false, 3, 'center', '');

	print "<tr class='even'><td>";
	print '<p>' . __('To serve the API at %s instead of %s, add one of these rules to the web server configuration for Cacti, then set Settings > REST API > Short API Path to %s. The long path keeps working. More layouts, including a dedicated host name, are in contrib/ and the README.', '<code>' . html_escape($prefix . '/api/v1') . '</code>', '<code>' . html_escape($script . '/v1') . '</code>', '<code>' . html_escape($prefix . '/api') . '</code>', 'restapi') . '</p>';
	print '<p><strong>' . __('Apache (VirtualHost, requires mod_rewrite)', 'restapi') . "</strong></p><pre class='restapiExample'>" . html_escape($apache) . '</pre>';
	print '<p><strong>' . __('nginx (server block, before the generic PHP location)', 'restapi') . "</strong></p><pre class='restapiExample'>" . html_escape($nginx) . '</pre>';
	print '</td></tr>';

	html_end_box();
}

/**
 * Configuration status and help.
 *
 * @return void
 */
function restapi_admin_status(): void {
	$cfg   = restapi_config();
	$ready = restapi_config_ready();
	$file  = restapi_plugin_path() . '/config.php';

	html_start_box(__('Configuration', 'restapi'), '100%', false, 3, 'center', '');

	$rows = [
		__('API Enabled', 'restapi')        => restapi_setting('restapi_enabled') == 'on' ? __('Yes', 'restapi') : __('No', 'restapi'),
		__('HTTPS Required', 'restapi')     => restapi_setting('restapi_require_https') == 'on' ? __('Yes', 'restapi') : __('No (testing only)', 'restapi'),
		__('Base URL', 'restapi')           => '<code>' . html_escape(restapi_ui_absolute_base()) . '</code>',
		__('config.php', 'restapi')         => $ready ? __('Present, current pepper id %d, %d pepper(s) defined', $cfg['current'], count($cfg['peppers']), 'restapi') : "<span class='textError'>" . __('Missing or invalid', 'restapi') . '</span>',
		__('Active Keys', 'restapi')        => number_format_i18n((int) db_fetch_cell('SELECT COUNT(*) FROM plugin_restapi_keys WHERE revoked = "" AND (expires IS NULL OR expires > NOW())')),
		__('Last Maintenance', 'restapi')   => read_config_option('restapi_last_maintenance') ? date('Y-m-d H:i:s', (int) read_config_option('restapi_last_maintenance')) : __('Never', 'restapi'),
	];

	foreach ($rows as $label => $value) {
		form_alternate_row('', true);
		print "<td class='nowrap' style='width:20%'>" . html_escape($label) . '</td><td>' . $value . '</td>';
		form_end_row();
	}

	html_end_box();

	if (!$ready) {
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

	print "<form method='post' action='" . html_escape(restapi_ui_url('restapi.php')) . "'><input type='hidden' name='action' value='run_maintenance'>";

	html_start_box(__('Maintenance', 'restapi'), '100%', false, 3, 'center', '');

	print "<tr class='even'><td>" . __('Maintenance runs hourly from the poller: it purges old usage, ends grace periods, deletes keys revoked or expired more than 90 days ago and emails expiry reminders.', 'restapi');
	print " <button type='submit' class='ui-button ui-corner-all ui-widget'>" . __esc('Run Now', 'restapi') . '</button></td></tr>';

	html_end_box();

	print '</form>';
}
