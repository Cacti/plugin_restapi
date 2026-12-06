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
 * Interactive API documentation (RapiDoc, themed from the active Cacti
 * theme) and the Column Reference help page. The spec is built for the
 * logged in user, so it lists only what that user may call.
 */

include_once(__DIR__ . '/includes/root.php');
chdir(restapi_cacti_root());
include('./include/auth.php');
include_once('./plugins/restapi/setup.php');
include_once('./plugins/restapi/includes/loader.php');
include_once('./plugins/restapi/includes/ui.php');

$restapi_user = (int) $_SESSION['sess_user_id'];

set_default_action();

switch (get_request_var('action')) {
	case 'spec':
		header('Content-Type: application/json; charset=utf-8');
		header('Cache-Control: private, no-cache');
		header('X-Content-Type-Options: nosniff');

		print json_encode(restapi_openapi_spec($restapi_user), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

		exit;
	case 'columns':
		top_header();
		restapi_docs_columns($restapi_user);
		bottom_footer();

		break;
	default:
		top_header();
		restapi_docs_page();
		bottom_footer();
}

/**
 * Links shown above both documentation views.
 *
 * @param string $current docs|columns.
 *
 * @return void
 */
function restapi_docs_header(string $current): void {
	restapi_ui_assets();

	html_start_box(__('Cacti REST API', 'restapi'), '100%', '', '3', 'center', '');

	restapi_ui_header([__('Base URL', 'restapi'), __('Authentication', 'restapi'), __('Help', 'restapi')]);

	form_alternate_row('restapi_docs_row', true);

	print "<td><code class='restapiMono'>" . html_escape(restapi_ui_absolute_base()) . '</code></td>';
	print '<td>' . __('Authorization: Bearer &lt;key&gt; &mdash; manage keys under', 'restapi') . " <a class='linkEditMain' href='" . html_escape(restapi_ui_url('restapi_keys.php')) . "'>" . __('API Keys', 'restapi') . '</a></td>';
	print '<td>';

	if ($current === 'docs') {
		print "<a class='linkEditMain' href='" . html_escape(restapi_ui_url('docs.php?action=columns')) . "'>" . __('Column Reference', 'restapi') . '</a>';
	} else {
		print "<a class='linkEditMain' href='" . html_escape(restapi_ui_url('docs.php')) . "'>" . __('Interactive Documentation', 'restapi') . '</a>';
	}

	print " &middot; <a class='linkEditMain' href='" . html_escape(restapi_ui_url('docs.php?action=spec')) . "' download='cacti-openapi.json'>" . __('Download OpenAPI JSON', 'restapi') . '</a>';
	print '</td>';

	form_end_row();

	html_end_box();
}

/**
 * RapiDoc container. docs-init.js loads RapiDoc on demand, reads the Cacti
 * theme colours from the box above and feeds them to RapiDoc.
 *
 * @return void
 */
function restapi_docs_page(): void {
	restapi_docs_header('docs');

	print "<div id='restapi-docs'"
		. " data-spec='" . html_escape(restapi_ui_url('docs.php?action=spec')) . "'"
		. " data-rapidoc='" . html_escape(restapi_ui_url('assets/rapidoc/rapidoc-min.js')) . "'"
		. " data-loading='" . __esc('Loading API documentation...', 'restapi') . "'"
		. " data-failed='" . __esc('The API documentation could not be loaded.', 'restapi') . "'"
		. '></div>';

	print get_md5_include_js('plugins/restapi/js/docs-init.js');
}

/**
 * Column Reference: every view the user can query, with its columns.
 *
 * @param int $user_id User id.
 *
 * @return void
 */
function restapi_docs_columns(int $user_id): void {
	restapi_docs_header('columns');

	html_start_box(__('How to Query', 'restapi'), '100%', '', '3', 'center', '');

	print "<tr class='even'><td>";
	print '<ul class="restapiHelp">';
	print '<li>' . __('Choose columns with %s (or %s for every column you may see).', '<code>fields=id,description,status</code>', '<code>fields=*</code>', 'restapi') . '</li>';
	print '<li>' . __('Filter with %s for equality, or %s with an operator from the Filters column (eq, ne, in, like, gt, gte, lt, lte).', '<code>filter[host_template_id]=5</code>', '<code>filter[last_updated][gte]=2026-12-01</code>', 'restapi') . '</li>';
	print '<li>' . __('Combine filters freely, e.g. %s.', '<code>/devices?filter[site_id]=3&amp;filter[location][like]=NYC*&amp;filter[status][in]=1,2</code>', 'restapi') . '</li>';
	print '<li>' . __('Sort with %s (minus for descending), search with %s, page with %s and %s.', '<code>sort=-availability,description</code>', '<code>search=core</code>', '<code>page</code>', '<code>per_page</code>', 'restapi') . '</li>';
	print '<li>' . __('Only the columns and rows your Cacti permissions allow are listed and returned. Credentials such as SNMP communities and passwords are never available.', 'restapi') . '</li>';
	print '</ul>';
	print '</td></tr>';

	html_end_box();

	foreach (restapi_column_reference($user_id) as $entry) {
		restapi_ui_column_table($entry);
	}
}
