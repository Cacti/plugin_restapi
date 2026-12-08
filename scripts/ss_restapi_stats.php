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
 * Script server function that lets Cacti graph its own REST API. Import
 * templates/cacti_graph_template_rest_api_usage.xml and add the graph to
 * the device of the Cacti server. Rates are averages over the last full
 * poller interval, taken from the per-minute usage table.
 *
 *   php plugins/restapi/scripts/ss_restapi_stats.php
 */

error_reporting(0);

if (!isset($called_by_script_server)) {
	include_once(__DIR__ . '/../../../include/cli_check.php');

	print call_user_func('ss_restapi_stats') . PHP_EOL;
}

/**
 * REST API usage as Cacti script server output (name:value pairs).
 *
 * @param int|null $now Current unix time, for tests.
 *
 * @return string
 */
function ss_restapi_stats(?int $now = null): string {
	$names = ['requests', 'errors', 'throttled', 'kbytes', 'avg_ms', 'callers', 'active_keys', 'expiring_keys'];

	if (!function_exists('db_table_exists') || !db_table_exists('plugin_restapi_usage') || !db_table_exists('plugin_restapi_keys')) {
		return implode(' ', array_map(function (string $name): string {
			return $name . ':U';
		}, $names));
	}

	$now      = $now ?? time();
	$interval = max(60, (int) read_config_option('poller_interval'));
	$minutes  = (int) round($interval / 60);
	$end      = date('Y-m-d H:i:00', $now);
	$start    = date('Y-m-d H:i:00', $now - $minutes * 60);

	$usage = db_fetch_row_prepared('SELECT COALESCE(SUM(requests), 0) AS requests,
		COALESCE(SUM(errors), 0) AS errors,
		COALESCE(SUM(throttled), 0) AS throttled,
		COALESCE(SUM(bytes), 0) AS bytes,
		COALESCE(SUM(msecs), 0) AS msecs,
		COUNT(DISTINCT IF(key_id > 0, key_id, NULL)) AS callers
		FROM plugin_restapi_usage
		WHERE ts_minute >= ?
		AND ts_minute < ?',
		[$start, $end]);

	$reminder = read_config_option('restapi_key_reminder_days');
	$reminder = ($reminder === '' || $reminder === false || $reminder === null) ? 14 : (int) $reminder;

	$keys = db_fetch_row_prepared("SELECT SUM(revoked = '' AND grace_until IS NULL AND (expires IS NULL OR expires > NOW())) AS active,
		SUM(revoked = '' AND grace_until IS NULL AND expires > NOW() AND expires <= NOW() + INTERVAL ? DAY) AS expiring
		FROM plugin_restapi_keys",
		[$reminder]);

	$requests = (int) ($usage['requests'] ?? 0);

	$values = [
		'requests'      => round($requests / $minutes, 2),
		'errors'        => round((int) ($usage['errors'] ?? 0) / $minutes, 2),
		'throttled'     => round((int) ($usage['throttled'] ?? 0) / $minutes, 2),
		'kbytes'        => round((int) ($usage['bytes'] ?? 0) / 1024 / $minutes, 2),
		'avg_ms'        => $requests > 0 ? round((int) ($usage['msecs'] ?? 0) / $requests, 1) : 0,
		'callers'       => (int) ($usage['callers'] ?? 0),
		'active_keys'   => (int) ($keys['active'] ?? 0),
		'expiring_keys' => (int) ($keys['expiring'] ?? 0),
	];

	$out = [];

	foreach ($names as $name) {
		$out[] = $name . ':' . $values[$name];
	}

	return implode(' ', $out);
}
