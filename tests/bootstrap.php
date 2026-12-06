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
 * Unit test bootstrap. The plugin code expects Cacti's global helpers; the
 * few it touches in the code under test are stubbed here so no database or
 * web server is needed. Settings come from $GLOBALS['restapi_test_settings']
 * and database answers from $GLOBALS['restapi_test_db'].
 */

require_once dirname(__DIR__) . '/vendor/autoload.php';

$GLOBALS['restapi_test_settings'] = [];
$GLOBALS['restapi_test_db']       = [];
$GLOBALS['config']                = ['url_path' => '/cacti/', 'proxy_headers' => false];
$GLOBALS['user_auth_realm_filenames'] = ['host.php' => 3, 'graph_view.php' => 7, 'example.php' => 120];

if (!function_exists('__')) {
	function __(...$args) {
		$text = array_shift($args);

		if (count($args) && is_string(end($args)) && preg_match('/^[a-z_]+$/', end($args))) {
			array_pop($args);
		}

		return count($args) ? vsprintf($text, $args) : $text;
	}
}

function read_config_option($name, $force = false) {
	return $GLOBALS['restapi_test_settings'][$name] ?? '';
}

function set_config_option($name, $value) {
	$GLOBALS['restapi_test_settings'][$name] = $value;
}

function cacti_log($message, $output = false, $environ = 'CMDPHP', $level = '') {
	$GLOBALS['restapi_test_log'][] = $message;
}

function cacti_sizeof($array) {
	return is_array($array) || $array instanceof Countable ? count($array) : 0;
}

function html_escape($string) {
	return htmlspecialchars((string) $string, ENT_QUOTES, 'UTF-8');
}

function db_fetch_cell_prepared($sql, $params = []) {
	$cell = $GLOBALS['restapi_test_db']['cell'] ?? false;

	return is_callable($cell) ? $cell($sql, $params) : $cell;
}

function db_fetch_row_prepared($sql, $params = []) {
	return $GLOBALS['restapi_test_db']['row'] ?? [];
}

function db_fetch_assoc_prepared($sql, $params = []) {
	return $GLOBALS['restapi_test_db']['assoc'] ?? [];
}

function db_execute_prepared($sql, $params = []) {
	return true;
}

define('POLLER_VERBOSITY_MEDIUM', 3);

define('GT_CUSTOM', 0);
define('GT_LAST_HALF_HOUR', 1);
define('GT_LAST_DAY', 7);
define('GT_PREV_WEEK', 26);

define('GRAPH_ITEM_TYPE_COMMENT', 1);
define('GRAPH_ITEM_TYPE_LINE1', 4);
define('GRAPH_ITEM_TYPE_LINE2', 5);
define('GRAPH_ITEM_TYPE_AREA', 7);
define('GRAPH_ITEM_TYPE_STACK', 8);
define('GRAPH_ITEM_TYPE_GPRINT', 9);
define('GRAPH_ITEM_TYPE_LINESTACK', 20);

$GLOBALS['graph_timespans'] = [GT_LAST_HALF_HOUR => 'Last Half Hour', GT_LAST_DAY => 'Last Day', GT_PREV_WEEK => 'Previous Week'];

$GLOBALS['graph_item_types'] = [
	GRAPH_ITEM_TYPE_COMMENT   => 'COMMENT',
	GRAPH_ITEM_TYPE_LINE1     => 'LINE1',
	GRAPH_ITEM_TYPE_LINE2     => 'LINE2',
	GRAPH_ITEM_TYPE_AREA      => 'AREA',
	GRAPH_ITEM_TYPE_STACK     => 'AREA:STACK',
	GRAPH_ITEM_TYPE_GPRINT    => 'GPRINT',
	GRAPH_ITEM_TYPE_LINESTACK => 'LINE:STACK',
];

$GLOBALS['consolidation_functions'] = [1 => 'AVERAGE', 2 => 'MIN', 3 => 'MAX', 4 => 'LAST'];

function read_user_setting($name, $default = false, $force = false, $user = 0) {
	return $GLOBALS['restapi_test_settings']['user:' . $name] ?? $default;
}

$includes = dirname(__DIR__) . '/includes';

require_once $includes . '/functions.php';
require_once $includes . '/response.php';
require_once $includes . '/acl.php';
require_once $includes . '/registry.php';
require_once $includes . '/builtin.php';
require_once $includes . '/query.php';
require_once $includes . '/ratelimit.php';
require_once $includes . '/router.php';
require_once $includes . '/export.php';
