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
 * The REST API top tab. Every REST API page is a sub-tab of this script:
 * documentation, column reference, graph export help and the caller's own
 * keys for everyone with the REST API User realm, plus usage, keys,
 * limits, plugin resources and status for REST API administrators.
 */

include_once(__DIR__ . '/includes/root.php');
chdir(restapi_cacti_root());
include('./include/auth.php');
include_once('./plugins/restapi/setup.php');
include_once('./plugins/restapi/includes/loader.php');
include_once('./plugins/restapi/includes/ui.php');
include_once('./plugins/restapi/includes/cards.php');
include_once('./plugins/restapi/includes/page_docs.php');
include_once('./plugins/restapi/includes/page_keys.php');
include_once('./plugins/restapi/includes/page_admin.php');

$restapi_user  = restapi_int($_SESSION['sess_user_id']);
$restapi_admin = restapi_user_has_realm($restapi_user, 'restapi_admin.php');

set_default_action();

$restapi_action = get_request_var('action');

if (in_array($restapi_action, ['create', 'renew', 'revoke'], true)) {
	restapi_keys_post($restapi_action, $restapi_user);
}

if (in_array($restapi_action, ['revoke_key', 'save_limit', 'save_page_size', 'delete_limit', 'approve', 'unapprove', 'builtin_hide', 'builtin_show', 'run_maintenance', 'card', 'cards_layout', 'cards_refresh', 'ajax_users'], true)) {
	if (!$restapi_admin) {
		http_response_code(403);

		exit;
	}

	if (in_array($restapi_action, ['card', 'cards_layout', 'cards_refresh'], true)) {
		restapi_admin_cards_ajax($restapi_action, $restapi_user);
	}

	if ($restapi_action === 'ajax_users') {
		header('Content-Type: application/json; charset=utf-8');
		header('Cache-Control: private, no-cache');

		print json_encode(restapi_user_search(restapi_str(get_nfilter_request_var('term'))));

		exit;
	}

	restapi_admin_post($restapi_action, $restapi_user);
}

if ($restapi_action === 'spec') {
	header('Content-Type: application/json; charset=utf-8');
	header('Cache-Control: private, no-cache');
	header('X-Content-Type-Options: nosniff');

	print json_encode(restapi_openapi_spec($restapi_user), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

	exit;
}

$restapi_tabs = restapi_page_tabs($restapi_admin);
$restapi_tab  = restapi_str(get_nfilter_request_var('tab'));

if (!isset($restapi_tabs[$restapi_tab])) {
	$restapi_tab = (string) array_key_first($restapi_tabs);
}

general_header();

restapi_ui_assets();

print "<div class='tabs'><nav><ul role='tablist'>";

foreach ($restapi_tabs as $name => $label) {
	print "<li class='subTab'><a class='tab" . ($name === $restapi_tab ? ' selected' : '') . "' href='" . html_escape(restapi_ui_url('restapi.php?tab=' . $name)) . "'>" . html_escape($label) . '</a></li>';
}

print '</ul></nav></div>';

switch ($restapi_tab) {
	case 'columns':
		restapi_docs_columns($restapi_user);

		break;
	case 'export':
		restapi_docs_export($restapi_user);

		break;
	case 'mykeys':
		restapi_ui_keys_panel($restapi_user, 'plugins/restapi/restapi.php?tab=mykeys');

		break;
	case 'usage':
		restapi_admin_usage();

		break;
	case 'keys':
		restapi_admin_keys();

		break;
	case 'limits':
		restapi_admin_limits();

		break;
	case 'resources':
		restapi_admin_resources();

		break;
	case 'status':
		restapi_admin_status();

		break;
	default:
		restapi_docs_page();
}

bottom_footer();

/**
 * Sub-tabs of the REST API tab the user may open, in display order; the
 * first is the default. Administrators start on Status, followed by the
 * other administration tabs and then the tabs every API user has.
 *
 * @param bool $admin User holds the REST API Admin realm.
 *
 * @return array<string,string> tab => label
 */
function restapi_page_tabs(bool $admin): array {
	$tabs = [];

	if ($admin) {
		$tabs = [
			'status'    => __('Status', 'restapi'),
			'usage'     => __('Usage', 'restapi'),
			'limits'    => __('Limits', 'restapi'),
			'keys'      => __('All Keys', 'restapi'),
			'resources' => __('Plugin Resources', 'restapi'),
		];
	}

	return $tabs + [
		'docs'    => __('Endpoints', 'restapi'),
		'export'  => __('Graph Export', 'restapi'),
		'mykeys'  => __('My API Keys', 'restapi'),
		'columns' => __('Column Reference', 'restapi'),
	];
}
