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

/**
 * Install: hooks, realms, tables, default settings and config.php.
 *
 * @return void
 */
function plugin_restapi_install(): void {
	if (restapi_refuse_old_cacti()) {
		return;
	}

	include_once(__DIR__ . '/includes/functions.php');
	include_once(__DIR__ . '/includes/database.php');

	restapi_setup_registration();
	restapi_setup_tables();
	restapi_setup_settings();

	if (!restapi_config_generate()) {
		cacti_log('WARNING: RESTAPI installed without config.php; the API stays unavailable until it exists. See the REST API tab > Status.', false, 'RESTAPI');
	}
}

/**
 * Undo the install on a Cacti older than the compat floor in INFO. Cacti
 * 1.2.31 installs such a plugin anyway, and its tables then fail to create.
 *
 * @return bool True when this Cacti is too old.
 */
function restapi_refuse_old_cacti(): bool {
	global $config;

	$compat  = plugin_restapi_version()['compat'] ?? '';
	$version = $config['cacti_version'] ?? '';

	if (!is_string($version) || !cacti_version_compare($version, $compat, '<')) {
		return false;
	}

	$message = __('The REST API plugin needs Cacti %s or later. This is Cacti %s, so it was not installed.', $compat, $version, 'restapi');

	// Cacti records the plugin before calling its install function.
	db_execute_prepared('DELETE FROM plugin_config
		WHERE directory = ?',
		['restapi']);

	raise_message('restapi_compat', $message, MESSAGE_LEVEL_ERROR);

	// a message raised on the command line is never shown
	if (PHP_SAPI === 'cli') {
		print 'ERROR: ' . $message . PHP_EOL;
	}

	cacti_log('ERROR: RESTAPI ' . $message, false, 'RESTAPI');

	return true;
}

/**
 * Hooks, realms and Intropage panels. Safe to run again on upgrade: hooks
 * are only added once, the access realm's file list is brought up to date
 * and the panels are registered again.
 *
 * @return void
 */
function restapi_setup_registration(): void {
	api_plugin_register_hook('restapi', 'config_arrays',           'restapi_config_arrays',           'setup.php');
	api_plugin_register_hook('restapi', 'config_settings',         'restapi_config_settings',         'setup.php');
	api_plugin_register_hook('restapi', 'draw_navigation_text',    'restapi_draw_navigation_text',    'setup.php');
	api_plugin_register_hook('restapi', 'poller_bottom',           'restapi_poller_bottom',           'setup.php');
	api_plugin_register_hook('restapi', 'auth_profile_tabs',       'restapi_auth_profile_tabs',       'setup.php');
	api_plugin_register_hook('restapi', 'auth_profile_run_action', 'restapi_auth_profile_run_action', 'setup.php');
	api_plugin_register_hook('restapi', 'top_header_tabs',         'restapi_show_tab',                'setup.php');
	api_plugin_register_hook('restapi', 'top_graph_header_tabs',   'restapi_show_tab',                'setup.php');

	api_plugin_register_realm('restapi', 'restapi.php,restapi_keys.php,docs.php', __('REST API User', 'restapi'), 1);
	api_plugin_register_realm('restapi', 'restapi_admin.php', __('REST API Admin', 'restapi'), 1);

	/* Cacti gives a new realm to its admin account and to whoever is
	 * logged in when it is added. An upgrade adds this one from the first
	 * plugin page any user opens, so only the admin account gets it. */
	$edit_realm = restapi_edit_realm_id();

	api_plugin_register_realm('restapi', 'restapi_edit.php', __('REST API Edit', 'restapi'), false);

	if ($edit_realm === 0) {
		restapi_grant_edit_realm_to_admin();
	}

	include_once(__DIR__ . '/includes/intropage.php');

	restapi_intropage_sync(true);
}

/**
 * The plugin realm id of REST API Edit.
 *
 * @return int The id in plugin_realms, or 0 while the realm is not registered.
 */
function restapi_edit_realm_id(): int {
	return restapi_int(db_fetch_cell_prepared('SELECT id
		FROM plugin_realms
		WHERE plugin = ?
		AND file = ?',
		['restapi', 'restapi_edit.php']));
}

/**
 * Gives REST API Edit to Cacti's admin account (Settings > Authentication),
 * and to no one else, when the realm is first registered.
 *
 * @return void
 */
function restapi_grant_edit_realm_to_admin(): void {
	$realm_id = restapi_edit_realm_id();
	$admin_id = restapi_int(read_config_option('admin_user'));

	if ($realm_id > 0 && $admin_id > 0) {
		db_execute_prepared('REPLACE INTO user_auth_realm
			(user_id, realm_id)
			VALUES (?, ?)',
			[$admin_id, $realm_id + 100]);
	}
}

/**
 * REST API top tab, shown to users with the REST API User realm.
 *
 * @return void
 */
function restapi_show_tab(): void {
	global $config;

	if (!api_user_realm_auth('restapi.php')) {
		return;
	}

	$current = (get_current_page() === 'restapi.php');

	print '<a id="restapi" href="' . html_escape($config['url_path'] . 'plugins/restapi/restapi.php') . '"><img src="' . html_escape($config['url_path'] . 'plugins/restapi/images/tab_restapi' . ($current ? '_down' : '') . '.gif') . '" alt="' . __esc('API', 'restapi') . '"></a>';
}

/**
 * Uninstall. Cacti drops the tables recorded in plugin_db_changes; the
 * settings are removed here. config.php is left in place on purpose so a
 * reinstall keeps working keys (there are none after uninstall, but the
 * pepper is cheap to keep and the admin may want it).
 *
 * @return bool
 */
function plugin_restapi_uninstall(): bool {
	include_once(__DIR__ . '/includes/intropage.php');

	restapi_intropage_unregister();

	db_execute('DELETE FROM settings
		WHERE name LIKE "restapi\_%"');

	return true;
}

/**
 * @return bool
 */
function plugin_restapi_check_config(): bool {
	return true;
}

/**
 * @return bool
 */
function plugin_restapi_upgrade(): bool {
	return true;
}

/**
 * Plugin metadata from INFO.
 *
 * @return array<string,string>
 */
function plugin_restapi_version(): array {
	$info = parse_ini_file(__DIR__ . '/INFO', true);

	return (is_array($info) && isset($info['info'])) ? $info['info'] : [];
}

/**
 * Update the tables when the newest column is missing although the version
 * is the installed one, as after files were replaced without a new version.
 * A data collector that is cut off sees only its own database, which is not
 * the one the keys are in.
 *
 * @return void
 */
function restapi_check_tables(): void {
	global $config;

	if (($config['poller_id'] ?? 1) > 1 && ($config['connection'] ?? 'online') !== 'online') {
		return;
	}

	if (db_column_exists('plugin_restapi_keys', 'created_by_key')) {
		return;
	}

	include_once(__DIR__ . '/includes/functions.php');
	include_once(__DIR__ . '/includes/database.php');

	if (restapi_setup_tables()) {
		cacti_log('NOTE: RESTAPI tables were updated', false, 'RESTAPI');
	} else {
		cacti_log('WARNING: RESTAPI tables could not be updated; will retry. The database user of Cacti needs the ALTER and INDEX privileges.', false, 'RESTAPI');
	}
}

/**
 * Reconcile tables, settings and hooks when the INFO version changes, and
 * tables also when they lack a column. Runs only on plugin pages to keep
 * other page loads cheap.
 *
 * @param string|null $plugin_dir Plugin directory to prune; defaults to this one.
 *
 * @return void
 */
function restapi_check_upgrade(?string $plugin_dir = null): void {
	$pages = ['plugins.php', 'index.php', 'restapi.php', 'restapi_admin.php', 'restapi_keys.php', 'docs.php'];

	$self  = $_SERVER['PHP_SELF'] ?? null;

	if (!is_string($self) || !in_array(basename($self), $pages, true)) {
		return;
	}

	$info    = plugin_restapi_version();
	$current = $info['version'] ?? '';
	$old     = db_fetch_cell_prepared('SELECT version
		FROM plugin_config
		WHERE directory = ?',
		['restapi']);

	if ($current !== '' && $current == $old) {
		restapi_check_tables();
	}

	if ($current === '' || $current == $old) {
		return;
	}

	include_once(__DIR__ . '/includes/functions.php');
	include_once(__DIR__ . '/includes/database.php');

	restapi_setup_registration();

	if (api_plugin_is_enabled('restapi')) {
		api_plugin_enable_hooks('restapi');
	}

	if (!restapi_setup_tables()) {
		cacti_log('WARNING: RESTAPI schema reconciliation failed; will retry', false, 'RESTAPI');

		return;
	}

	restapi_setup_settings();

	include_once(__DIR__ . '/includes/manifest.php');

	restapi_prune_files($plugin_dir ?? __DIR__);

	db_execute_prepared('UPDATE plugin_config
		SET version = ?, name = ?, author = ?, webpage = ?
		WHERE directory = ?',
		[$current, $info['longname'] ?? 'restapi', $info['author'] ?? '', $info['homepage'] ?? '', 'restapi']);
}

/**
 * Role defaults and upgrade check. The REST API lives in its own top tab
 * (see restapi_show_tab), not in the Console menu.
 *
 * @return void
 */
function restapi_config_arrays(): void {
	restapi_augment_roles();
	restapi_check_upgrade();
}

/**
 * Place the realms in the User Permissions sections: REST API User under
 * Normal User and REST API Admin under System Administration. The realm
 * ids are read on every call; core's auth_augment_roles() caches them in
 * the session, so a reinstall (new ids) would otherwise leave both realms
 * under Plugin Permissions until the next login. The role names use the
 * core text domain, as $user_auth_roles does.
 *
 * @return void
 */
function restapi_augment_roles(): void {
	global $user_auth_roles;

	if (!is_array($user_auth_roles)) {
		return;
	}

	include_once(__DIR__ . '/includes/functions.php');

	$roles = [
		'restapi.php'       => __('Normal User'),
		'restapi_admin.php' => __('System Administration'),
		'restapi_edit.php'  => __('General Administration'),
	];

	$realms = restapi_rows(db_fetch_assoc_prepared('SELECT id + 100 AS realm, file
		FROM plugin_realms
		WHERE plugin = ?',
		['restapi']));

	foreach ($realms as $realm) {
		$first = explode(',', (string) $realm['file'])[0];
		$role  = $roles[$first] ?? null;

		if ($role === null) {
			continue;
		}

		$granted = (array) ($user_auth_roles[$role] ?? []);

		if (!in_array((int) $realm['realm'], array_map('restapi_int', $granted), true)) {
			$granted[] = (int) $realm['realm'];
		}

		$user_auth_roles[$role] = $granted;
	}
}

/**
 * Settings > REST API tab.
 *
 * @return void
 */
function restapi_config_settings(): void {
	global $tabs, $settings;

	if (get_current_page() != 'settings.php') {
		return;
	}

	include_once(__DIR__ . '/includes/functions.php');

	$days = [30 => __('%d Days', 30), 60 => __('%d Days', 60), 90 => __('%d Days', 90), 180 => __('%d Days', 180), 365 => __('1 Year'), 730 => __('%d Years', 2)];

	$tabs['restapi'] = __('REST API', 'restapi');

	$settings['restapi'] = [
		'restapi_general_header' => [
			'friendly_name' => __('General', 'restapi'),
			'method'        => 'spacer',
		],
		'restapi_enabled' => [
			'friendly_name' => __('Enable the REST API', 'restapi'),
			'description'   => __('When unchecked every API request returns 503. Keys and settings are kept.', 'restapi'),
			'method'        => 'checkbox',
			'default'       => 'on',
		],
		'restapi_require_https' => [
			'friendly_name' => __('Require HTTPS', 'restapi'),
			'description'   => __('Refuse API requests that did not arrive over HTTPS (honours trusted proxy headers). Only disable this for testing.', 'restapi'),
			'method'        => 'checkbox',
			'default'       => 'on',
		],
		'restapi_writes_enabled' => [
			'friendly_name' => __('Allow Changes Through the API', 'restapi'),
			'description'   => __('When checked, users holding the REST API Edit permission, and the Cacti permission for the object, may create, change and delete objects through the API. When unchecked the API is read-only and every change is refused.', 'restapi'),
			'method'        => 'checkbox',
			'default'       => 'on',
		],
		'restapi_cors_origins' => [
			'friendly_name' => __('Allowed Web Origins (CORS)', 'restapi'),
			'description'   => __('Web sites whose pages may call the API from a browser, one origin per line, such as https://grafana.example.com. Enter * to allow any site; API keys are still required. Leave empty to refuse browser calls from other sites.', 'restapi'),
			'method'        => 'textarea',
			'default'       => '',
			'textarea_rows' => '3',
			'textarea_cols' => '60',
		],
		'restapi_public_path' => [
			'friendly_name' => __('Short API Path', 'restapi'),
			'description'   => __('Optional public path of the API without the version, for example /cacti/api. It must be mapped to plugins/restapi/api.php by a web server rewrite (see the README). Used in key examples, the documentation and the OpenAPI servers list; API responses always use the path the client called. Leave empty for /plugins/restapi/api.php.', 'restapi'),
			'method'        => 'textbox',
			'default'       => '',
			'max_length'    => '128',
			'size'          => '30',
		],
		'restapi_page_size_default' => [
			'friendly_name' => __('Default Page Size', 'restapi'),
			'description'   => __('Rows returned when a request does not set pageSize, or sets it to 0.', 'restapi'),
			'method'        => 'textbox',
			'default'       => '50',
			'max_length'    => '5',
			'size'          => '6',
		],
		'restapi_page_size_max' => [
			'friendly_name' => __('Maximum Page Size', 'restapi'),
			'description'   => __('Largest pageSize a client receives; larger requests are reduced to it.', 'restapi'),
			'method'        => 'textbox',
			'default'       => '500',
			'max_length'    => '5',
			'size'          => '6',
		],
		'restapi_keys_header' => [
			'friendly_name' => __('API Keys', 'restapi'),
			'method'        => 'spacer',
		],
		'restapi_key_default_days' => [
			'friendly_name' => __('Default Key Lifetime', 'restapi'),
			'description'   => __('Lifetime of new and renewed keys.', 'restapi'),
			'method'        => 'drop_array',
			'default'       => '90',
			'array'         => $days,
		],
		'restapi_key_max_days' => [
			'friendly_name' => __('Maximum Key Lifetime', 'restapi'),
			'description'   => __('Users cannot choose a longer lifetime.', 'restapi'),
			'method'        => 'drop_array',
			'default'       => '365',
			'array'         => $days,
		],
		'restapi_key_max_per_user' => [
			'friendly_name' => __('Maximum Keys per User', 'restapi'),
			'description'   => __('Active keys a user may hold at once. 0 stops users from creating or renewing keys, on the web pages and through the API.', 'restapi'),
			'method'        => 'textbox',
			'default'       => '5',
			'max_length'    => '3',
			'size'          => '4',
		],
		'restapi_key_grace_days' => [
			'friendly_name' => __('Renewal Grace Period (Days)', 'restapi'),
			'description'   => __('After a key is renewed the old key keeps working this many days so clients can switch over. 0 revokes it immediately.', 'restapi'),
			'method'        => 'textbox',
			'default'       => '7',
			'max_length'    => '2',
			'size'          => '4',
		],
		'restapi_key_reminder_days' => [
			'friendly_name' => __('Expiry Reminder (Days)', 'restapi'),
			'description'   => __('Email the key owner this many days before a key expires. 0 disables reminders.', 'restapi'),
			'method'        => 'textbox',
			'default'       => '14',
			'max_length'    => '3',
			'size'          => '4',
		],
		'restapi_limits_header' => [
			'friendly_name' => __('Rate Limits', 'restapi'),
			'method'        => 'spacer',
		],
		'restapi_rate_user_rpm' => [
			'friendly_name' => __('Per User Requests per Minute', 'restapi'),
			'description'   => __('Sustained rate for each user. Administrators can override it per user under API > Limits.', 'restapi'),
			'method'        => 'textbox',
			'default'       => '600',
			'max_length'    => '7',
			'size'          => '8',
		],
		'restapi_rate_user_burst' => [
			'friendly_name' => __('Per User Burst', 'restapi'),
			'description'   => __('Requests a user may make back to back before the sustained rate applies.', 'restapi'),
			'method'        => 'textbox',
			'default'       => '120',
			'max_length'    => '7',
			'size'          => '8',
		],
		'restapi_rate_system_rpm' => [
			'friendly_name' => __('System Requests per Minute', 'restapi'),
			'description'   => __('Sustained rate for all users together. Protects Cacti from overload when many clients are busy at once.', 'restapi'),
			'method'        => 'textbox',
			'default'       => '6000',
			'max_length'    => '8',
			'size'          => '8',
		],
		'restapi_rate_system_burst' => [
			'friendly_name' => __('System Burst', 'restapi'),
			'description'   => __('Requests all users together may make back to back.', 'restapi'),
			'method'        => 'textbox',
			'default'       => '1000',
			'max_length'    => '8',
			'size'          => '8',
		],
		'restapi_auth_fail_limit' => [
			'friendly_name' => __('Failed Authentications per IP (5 Minutes)', 'restapi'),
			'description'   => __('After this many bad keys from one address within 5 minutes, that address is refused until the budget refills.', 'restapi'),
			'method'        => 'textbox',
			'default'       => '20',
			'max_length'    => '5',
			'size'          => '6',
		],
		'restapi_usage_retention' => [
			'friendly_name' => __('Usage History (Days)', 'restapi'),
			'description'   => __('How long per minute usage statistics are kept.', 'restapi'),
			'method'        => 'textbox',
			'default'       => '14',
			'max_length'    => '3',
			'size'          => '4',
		],
		'restapi_plugins_header' => [
			'friendly_name' => __('Plugin Resources', 'restapi'),
			'method'        => 'spacer',
		],
		'restapi_plugin_auto_approve' => [
			'friendly_name' => __('Automatically Approve Plugin Resources', 'restapi'),
			'description'   => __('When unchecked, resources published by other plugins stay hidden until approved under API > Plugin Resources. Changed definitions always need approval again unless this is checked.', 'restapi'),
			'method'        => 'checkbox',
			'default'       => '',
		],
		'restapi_builtin_plugins' => [
			'friendly_name' => __('Built-in Plugin Support', 'restapi'),
			'description'   => __('Serve the data of well known Cacti plugins (Thold, Syslog, Monitor, Apcupsd, HMIB, MacTrack, Weathermap and many more) as soon as they are enabled, using definitions that ship with this plugin. Individual resources can be hidden under API > Plugin Resources.', 'restapi'),
			'method'        => 'checkbox',
			'default'       => 'on',
		],
	];
}

/**
 * Breadcrumbs.
 *
 * @param array<string,array<string,string>> $nav Navigation map.
 *
 * @return array<string,array<string,string>>
 */
function restapi_draw_navigation_text(array $nav): array {
	$nav['restapi.php:'] = [
		'title'   => __('API', 'restapi'),
		'mapping' => '',
		'url'     => 'restapi.php',
		'level'   => '0',
	];

	return $nav;
}

/**
 * Hourly housekeeping.
 *
 * @return void
 */
function restapi_poller_bottom(): void {
	include_once(__DIR__ . '/includes/functions.php');

	try {
		restapi_maintenance();
	} catch (Throwable $e) {
		cacti_log('WARNING: RESTAPI maintenance failed: ' . $e->getMessage(), false, 'RESTAPI');
	}

	// queued long-running operations; device.poll ones complete now that the poller has run
	try {
		include_once(__DIR__ . '/includes/loader.php');

		restapi_operations_run(60, true);

		// a slow one must not hold up the poller
		if (restapi_operations_waiting()) {
			restapi_operations_kick();
		}
	} catch (Throwable $e) {
		cacti_log('WARNING: RESTAPI operations failed: ' . $e->getMessage(), false, 'RESTAPI');
	}

	try {
		include_once(__DIR__ . '/includes/intropage.php');

		restapi_intropage_sync();
	} catch (Throwable $e) {
		cacti_log('WARNING: RESTAPI Intropage panel sync failed: ' . $e->getMessage(), false, 'RESTAPI');
	}
}

/**
 * Add the API Keys tab to the user profile for users with API Access.
 *
 * @param array<string,array<string,string>> $tabs Profile tabs.
 *
 * @return array<string,array<string,string>>
 */
function restapi_auth_profile_tabs(array $tabs): array {
	global $config;

	include_once(__DIR__ . '/includes/functions.php');

	if (isset($_SESSION['sess_user_id']) && restapi_user_can_use_api(restapi_int($_SESSION['sess_user_id']))) {
		$tabs['restapi'] = [
			'display' => __('API Keys', 'restapi'),
			'url'     => $config['url_path'] . 'auth_profile.php?tab=restapi&header=false',
		];
	}

	return $tabs;
}

/**
 * Render the API Keys profile tab. The value is passed through unchanged;
 * hook chaining means another plugin may hand over any type.
 *
 * @param mixed $tab Current tab name.
 *
 * @return mixed
 */
function restapi_auth_profile_run_action(mixed $tab): mixed {
	if ($tab === 'restapi') {
		include_once(__DIR__ . '/includes/loader.php');
		include_once(__DIR__ . '/includes/ui.php');

		if (isset($_SESSION['sess_user_id']) && restapi_user_can_use_api(restapi_int($_SESSION['sess_user_id'])) && is_numeric($_SESSION['sess_user_id'])) {
			restapi_ui_keys_panel((int) $_SESSION['sess_user_id'], 'auth_profile.php?tab=restapi');
		}
	}

	return $tab;
}
