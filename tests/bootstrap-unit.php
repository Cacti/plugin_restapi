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
 * web server is needed.
 *
 * CI checks out a Cacti branch with this plugin in plugins/restapi and runs
 * Pest from the shared plugin harness against Cacti's Composer-managed vendor
 * tree; this plugin has no Composer manifest of its own. tests/.cacti-version
 * names the Cacti branch the tests expect. For a local checkout that is
 * symlinked into Cacti, set CACTI_ROOT to the Cacti directory. Settings come from $GLOBALS['restapi_test_settings']
 * and database answers from $GLOBALS['restapi_test_db'].
 */

$cacti_root = getenv('CACTI_ROOT') ?: dirname(__DIR__, 3);
$autoload   = $cacti_root . '/include/vendor/autoload.php';
$version    = $cacti_root . '/include/cacti_version';
$expected   = __DIR__ . '/.cacti-version';

foreach ([$autoload, $version, $expected] as $required) {
	if (!is_readable($required)) {
		throw new RuntimeException("Required file is not readable: $required");
	}
}

$cacti_version    = trim((string) file_get_contents($version));
$expected_version = trim((string) file_get_contents($expected));

// A branch name (1.2.x, develop) accepts any version from that branch.
if (!in_array($expected_version, ['1.2.x', 'develop'], true) && $cacti_version !== $expected_version) {
	throw new RuntimeException("Expected Cacti $expected_version, found $cacti_version in $version");
}

require_once $autoload;

$GLOBALS['restapi_test_settings']     = [];
$GLOBALS['restapi_test_db']           = [];
$GLOBALS['config']                    = ['base_path' => $cacti_root, 'url_path' => '/cacti/', 'proxy_headers' => false, 'cacti_version' => $cacti_version];
$GLOBALS['user_auth_realm_filenames'] = ['host.php' => 3, 'sites.php' => 3, 'graphs.php' => 5, 'graph_view.php' => 7, 'example.php' => 120, 'backups.php' => 130, 'restapi_keys.php' => 140, 'restapi.php' => 141, 'data_sources.php' => 150, 'data_templates.php' => 151, 'plugins.php' => 101, 'restapi_edit.php' => 163, 'tree.php' => 153, 'restapi_admin.php' => 106];

if (!function_exists('__')) {
	function __(...$args) {
		$text = array_shift($args);

		if (count($args) && is_string(end($args)) && preg_match('/^[a-z_]+$/', end($args))) {
			array_pop($args);
		}

		return count($args) ? vsprintf($text, $args) : $text;
	}
}

if (!function_exists('read_config_option')) {
	function read_config_option($name, $force = false) {
		return $GLOBALS['restapi_test_settings'][$name] ?? '';
	}
}

if (!function_exists('set_config_option')) {
	function set_config_option($name, $value) {
		$GLOBALS['restapi_test_settings'][$name] = $value;
	}
}

if (!function_exists('cacti_is_https')) {
	function cacti_is_https() {
		return $GLOBALS['restapi_test_https'] ?? false;
	}
}

if (!function_exists('get_current_page')) {
	function get_current_page($basename = true) {
		return $GLOBALS['restapi_test_page'] ?? 'index.php';
	}
}

if (!function_exists('cacti_log')) {
	function cacti_log($message, $output = false, $environ = 'CMDPHP', $level = '') {
		$GLOBALS['restapi_test_log'][] = $message;
	}
}

if (!function_exists('cacti_version_compare')) {
	function cacti_version_compare($version1, $version2, $operator = '>') {
		return version_compare($version1, $version2, $operator);
	}
}

if (!function_exists('raise_message')) {
	function raise_message($message_id, $message = '', $message_level = 0) {
		$GLOBALS['restapi_test_calls'][] = ['raise_message', $message_id];
	}
}

if (!defined('MESSAGE_LEVEL_ERROR')) {
	define('MESSAGE_LEVEL_ERROR', 3);
}

if (!function_exists('cacti_sizeof')) {
	function cacti_sizeof($array) {
		return is_array($array) || $array instanceof Countable ? count($array) : 0;
	}
}

if (!function_exists('html_escape')) {
	function html_escape($string) {
		return htmlspecialchars((string) $string, ENT_QUOTES, 'UTF-8');
	}
}

if (!function_exists('__esc')) {
	function __esc(...$args) {
		return html_escape(__(...$args));
	}
}

// Core's Card API widgets live in lib/html.php; the tile helpers only need these two.
if (!function_exists('card_tiles')) {
	function card_tiles(array $tiles): string {
		return '<card_tiles>' . json_encode($tiles);
	}
}

if (!function_exists('card_severity')) {
	function card_severity($severity) {
		return in_array($severity, ['up', 'warn', 'down'], true) ? $severity : 'none';
	}
}

if (!function_exists('restapi_test_db_answer')) {
	/**
	 * Answer a stubbed query from $GLOBALS['restapi_test_db'][$kind]: a fixed
	 * value, or a callable receiving the SQL and parameters.
	 *
	 * @param string $kind    cell, row or assoc.
	 * @param string $sql     SQL text.
	 * @param array  $params  Bound parameters.
	 * @param mixed  $default Value when nothing is configured.
	 *
	 * @return mixed
	 */
	function restapi_test_db_answer(string $kind, string $sql, array $params, mixed $default): mixed {
		$GLOBALS['restapi_test_sql'][] = [$sql, $params];

		// Built-in plugin support: the backup plugin's table, for schema checks.
		if ($kind === 'assoc' && stripos($sql, 'information_schema.COLUMNS') !== false) {
			$rows = [];

			foreach (['id', 'filename', 'dirname', 'type', 'version', 'filesize', 'backup_date'] as $column) {
				$rows[] = ['t' => 'backups', 'c' => $column];
			}

			return $rows;
		}

		$answer = $GLOBALS['restapi_test_db'][$kind] ?? $default;

		return is_callable($answer) ? $answer($sql, $params) : $answer;
	}
}

if (!function_exists('db_fetch_cell_prepared')) {
	function db_fetch_cell_prepared($sql, $params = [], $col_name = '', $log = true, $db_conn = false) {
		return restapi_test_db_answer('cell', $sql, $params, false);
	}
}

if (!function_exists('db_fetch_cell')) {
	function db_fetch_cell($sql, $col_name = '', $log = true, $db_conn = false) {
		return restapi_test_db_answer('cell', $sql, [], false);
	}
}

if (!function_exists('db_fetch_row_prepared')) {
	function db_fetch_row_prepared($sql, $params = [], $log = true, $db_conn = false) {
		return restapi_test_db_answer('row', $sql, $params, []);
	}
}

if (!function_exists('db_fetch_assoc_prepared')) {
	function db_fetch_assoc_prepared($sql, $params = [], $log = true, $db_conn = false) {
		return restapi_test_db_answer('assoc', $sql, $params, []);
	}
}

if (!function_exists('db_fetch_assoc')) {
	function db_fetch_assoc($sql, $log = true, $db_conn = false) {
		return restapi_test_db_answer('assoc', $sql, [], []);
	}
}

if (!function_exists('db_execute_prepared')) {
	function db_execute_prepared($sql, $params = [], $log = true, $db_conn = false) {
		$GLOBALS['restapi_test_sql'][] = [$sql, $params];

		return $GLOBALS['restapi_test_execute_ok'] ?? true;
	}
}

if (!function_exists('db_begin_transaction')) {
	function db_begin_transaction($db_conn = false) {
		$GLOBALS['restapi_test_calls'][] = ['begin'];

		return $GLOBALS['restapi_test_begin_ok'] ?? true;
	}
}

if (!function_exists('db_commit_transaction')) {
	function db_commit_transaction($db_conn = false) {
		$GLOBALS['restapi_test_calls'][] = ['commit'];

		return $GLOBALS['restapi_test_commit_ok'] ?? true;
	}
}

if (!function_exists('db_rollback_transaction')) {
	function db_rollback_transaction($db_conn = false) {
		$GLOBALS['restapi_test_calls'][] = ['rollback'];

		return true;
	}
}

if (!function_exists('db_execute')) {
	function db_execute($sql, $log = true, $db_conn = false) {
		$GLOBALS['restapi_test_sql'][] = [$sql, []];

		return true;
	}
}

if (!function_exists('db_table_exists')) {
	function db_table_exists($table, $log = true, $db_conn = false) {
		$exists = $GLOBALS['restapi_test_tables'] ?? true;

		return is_callable($exists) ? $exists($table, $log) : (bool) $exists;
	}
}

if (!function_exists('db_update_table')) {
	function db_update_table($table, $data, $removecolumns = false, $log = true, $db_conn = false) {
		$GLOBALS['restapi_test_calls'][] = ['db_update_table', $table];

		return $GLOBALS['restapi_test_update_ok'] ?? true;
	}
}

if (!function_exists('api_plugin_db_table_create')) {
	function api_plugin_db_table_create($plugin, $table, $data) {
		$GLOBALS['restapi_test_calls'][] = ['api_plugin_db_table_create', $table];
	}
}

if (!function_exists('api_plugin_register_hook')) {
	function api_plugin_register_hook($plugin, $hook, $function, $file, $enable = false) {
		$GLOBALS['restapi_test_calls'][] = ['api_plugin_register_hook', $hook];
	}
}

if (!function_exists('api_plugin_register_realm')) {
	function api_plugin_register_realm($plugin, $file, $display, $admin = true) {
		$GLOBALS['restapi_test_calls'][] = ['api_plugin_register_realm', $file, $admin];

		if (isset($GLOBALS['restapi_test_register_realm'])) {
			($GLOBALS['restapi_test_register_realm'])($file);
		}
	}
}

if (!function_exists('api_plugin_enable_hooks')) {
	function api_plugin_enable_hooks($plugin) {
		$GLOBALS['restapi_test_calls'][] = ['api_plugin_enable_hooks', $plugin];
	}
}

if (!function_exists('db_column_exists')) {
	function db_column_exists($table, $column, $log = true, $db_conn = false) {
		if ($table === 'plugin_restapi_keys') {
			return $GLOBALS['restapi_test_key_column'] ?? true;
		}

		return $table === 'host' && $column === 'current_errors' && !empty($GLOBALS['restapi_test_errors']);
	}
}

if (!function_exists('api_plugin_is_enabled')) {
	function api_plugin_is_enabled($plugin) {
		return in_array($plugin, ['restapi', 'testplugin', 'backup'], true) || ($plugin === 'mcp' && !empty($GLOBALS['restapi_test_mcp']));
	}
}

if (!function_exists('api_plugin_hook_function')) {
	function api_plugin_hook_function($name, $data = '') {
		if ($name !== 'restapi_resources') {
			return $data;
		}

		// One plugin resource on an allowed core table, published through the hook.
		return [
			'testplugin' => [
				'contract'  => RESTAPI_PLUGIN_CONTRACT,
				'tag'       => 'Test Plugin',
				'realm'     => ['example.php'],
				'resources' => [
					'boxes' => [
						'from'   => 'host AS h',
						'id'     => 'h.id',
						'fields' => [
							'id'   => ['sql' => 'h.id', 'type' => 'int'],
							'name' => ['sql' => 'h.description', 'type' => 'string'],
						],
					],
				],
			],
		];
	}
}

if (!function_exists('is_realm_allowed')) {
	function is_realm_allowed($realm, $user_id = 0) {
		return !in_array($realm, $GLOBALS['restapi_test_denied_realms'] ?? [], true);
	}
}

if (!function_exists('get_guest_account')) {
	function get_guest_account() {
		return $GLOBALS['restapi_test_settings']['guest_user'] ?? 0;
	}
}

if (!function_exists('get_simple_device_perms')) {
	function get_simple_device_perms($user) {
		return false;
	}
}

if (!function_exists('get_simple_graph_perms')) {
	function get_simple_graph_perms($user) {
		return false;
	}
}

if (!function_exists('get_policies')) {
	function get_policies($user) {
		return [];
	}
}

if (!function_exists('get_policy_where')) {
	function get_policy_where($graph_auth_method, $policies, $sql_where) {
		return $sql_where . ' AND restapi_test_policy';
	}
}

if (!function_exists('get_allowed_trees')) {
	function get_allowed_trees($edit = false, $return_sql = false, $sql_where = '', $sql_order = 'name', $sql_limit = '', &$total_rows = 0, $user_id = 0) {
		$GLOBALS['restapi_test_calls'][] = ['get_allowed_trees', $sql_order, $sql_limit];

		return $GLOBALS['restapi_test_tree_sql'] ?? 'SELECT id FROM graph_tree';
	}
}

if (!function_exists('send_mail')) {
	function send_mail($to, $from, $subject, $body) {
		$GLOBALS['restapi_test_mail'][] = [$to, $subject];

		return array_shift($GLOBALS['restapi_test_mail_error']) ?? '';
	}
}

if (!function_exists('get_data_source_title')) {
	function get_data_source_title($local_data_id) {
		return 'Data Source ' . $local_data_id;
	}
}

if (!function_exists('db_fetch_insert_id')) {
	function db_fetch_insert_id($db_conn = false) {
		return $GLOBALS['restapi_test_insert_id'] ?? 42;
	}
}

if (!function_exists('db_affected_rows')) {
	function db_affected_rows($db_conn = false) {
		$rows = $GLOBALS['restapi_test_affected'] ?? 1;

		return is_array($rows) ? (int) array_shift($GLOBALS['restapi_test_affected']) : $rows;
	}
}

if (!function_exists('exec_background')) {
	function exec_background($filename, $args = '', $redirect_args = '') {
		$GLOBALS['restapi_test_calls'][] = ['exec_background', $filename, $args];
	}
}

if (!function_exists('cacti_escapeshellarg')) {
	function cacti_escapeshellarg($string, $quote = true) {
		return escapeshellarg((string) $string);
	}
}

if (!function_exists('register_process_start')) {
	function register_process_start($tasktype, $taskname, $taskid = 0, $timeout = 300) {
		$GLOBALS['restapi_test_calls'][] = ['register_process_start', $tasktype, $taskname, $taskid, $timeout];

		$free = $GLOBALS['restapi_test_registry'] ?? true;

		return is_array($free) ? (bool) array_shift($GLOBALS['restapi_test_registry']) : (bool) $free;
	}
}

if (!function_exists('unregister_process')) {
	function unregister_process($tasktype, $taskname, $taskid = 0, $pid = -1) {
		$GLOBALS['restapi_test_calls'][] = ['unregister_process', $tasktype, $taskname, $taskid];

		return true;
	}
}

if (!function_exists('cacti_process_still_running')) {
	function cacti_process_still_running($pid) {
		return $GLOBALS['restapi_test_alive'] ?? true;
	}
}

defined('POLLER_VERBOSITY_MEDIUM') || define('POLLER_VERBOSITY_MEDIUM', 3);

defined('GT_CUSTOM') || define('GT_CUSTOM', 0);
defined('GT_LAST_HALF_HOUR') || define('GT_LAST_HALF_HOUR', 1);
defined('GT_LAST_DAY') || define('GT_LAST_DAY', 7);
defined('GT_PREV_WEEK') || define('GT_PREV_WEEK', 26);

defined('GRAPH_ITEM_TYPE_COMMENT') || define('GRAPH_ITEM_TYPE_COMMENT', 1);
defined('GRAPH_ITEM_TYPE_LINE1') || define('GRAPH_ITEM_TYPE_LINE1', 4);
defined('GRAPH_ITEM_TYPE_LINE2') || define('GRAPH_ITEM_TYPE_LINE2', 5);
defined('GRAPH_ITEM_TYPE_AREA') || define('GRAPH_ITEM_TYPE_AREA', 7);
defined('GRAPH_ITEM_TYPE_STACK') || define('GRAPH_ITEM_TYPE_STACK', 8);
defined('GRAPH_ITEM_TYPE_GPRINT') || define('GRAPH_ITEM_TYPE_GPRINT', 9);
defined('GRAPH_ITEM_TYPE_LINESTACK') || define('GRAPH_ITEM_TYPE_LINESTACK', 20);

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

if (!function_exists('read_user_setting')) {
	function read_user_setting($name, $default = false, $force = false, $user = 0) {
		return $GLOBALS['restapi_test_settings']['user:' . $name] ?? $default;
	}
}

if (!function_exists('plugin_test_read_source')) {
	/**
	 * Source of a plugin file, for structure and compatibility tests.
	 *
	 * @param string $relative_file Path relative to the plugin root.
	 *
	 * @return string
	 */
	function plugin_test_read_source(string $relative_file): string {
		$path = realpath(dirname(__DIR__) . '/' . $relative_file);

		if ($path === false || ($contents = file_get_contents($path)) === false) {
			throw new RuntimeException("Unable to read required file: {$relative_file}");
		}

		return $contents;
	}
}

if (!function_exists('restapi_test_reset')) {
	/**
	 * Reset the stubs' state. Every test file calls this from beforeEach():
	 * Pest is run from the Cacti root, so this plugin's tests/Pest.php is not
	 * loaded and cannot install a global hook.
	 *
	 * @return void
	 */
	function restapi_test_reset(): void {
		$GLOBALS['restapi_test_settings'] = [
			'restapi_key_reminder_days' => '14',
			'restapi_page_size_default' => '50',
			'restapi_page_size_max'     => '500',
			'restapi_builtin_plugins'   => 'on',
			'restapi_writes_enabled'    => 'on',
		];
		$GLOBALS['restapi_test_db']         = [];
		$GLOBALS['restapi_test_log']        = [];
		$GLOBALS['restapi_test_sql']        = [];
		$GLOBALS['restapi_test_calls']      = [];
		$GLOBALS['restapi_test_mail']       = [];
		$GLOBALS['restapi_test_mail_error'] = [];

		unset($GLOBALS['restapi_test_key_column'], $GLOBALS['restapi_test_execute_ok'], $GLOBALS['restapi_test_begin_ok'], $GLOBALS['restapi_test_commit_ok'], $GLOBALS['restapi_test_tables'], $GLOBALS['restapi_test_update_ok'], $GLOBALS['restapi_test_tree_sql'], $GLOBALS['restapi_test_denied_realms'], $GLOBALS['restapi_test_affected'], $GLOBALS['restapi_test_registry'], $GLOBALS['restapi_test_alive'], $GLOBALS['restapi_test_register_realm']);
	}
}

$includes = dirname(__DIR__) . '/includes';

require_once $includes . '/csrf.php';
require_once $includes . '/functions.php';
require_once $includes . '/database.php';
require_once $includes . '/response.php';
require_once $includes . '/acl.php';
require_once $includes . '/context.php';
require_once $includes . '/registry.php';
require_once $includes . '/builtin.php';
require_once $includes . '/filter.php';
require_once $includes . '/query.php';
require_once $includes . '/ratelimit.php';
require_once $includes . '/openapi.php';
require_once $includes . '/proto.php';
require_once $includes . '/router.php';
require_once $includes . '/export.php';
require_once $includes . '/write.php';
require_once $includes . '/operations.php';
require_once $includes . '/mutations.php';
require_once $includes . '/batch.php';
require_once $includes . '/monitoring.php';
require_once $includes . '/dispatch.php';
require_once $includes . '/manifest.php';
require_once $includes . '/cards.php';
require_once dirname(__DIR__) . '/setup.php';
