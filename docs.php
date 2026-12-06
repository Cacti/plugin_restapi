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
	case 'export':
		top_header();
		restapi_docs_export($restapi_user);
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

	$views = [
		'docs'    => ['docs.php', __('Interactive Documentation', 'restapi')],
		'columns' => ['docs.php?action=columns', __('Column Reference', 'restapi')],
		'export'  => ['docs.php?action=export', __('Graph Export', 'restapi')],
	];

	$links = [];

	foreach ($views as $name => [$url, $label]) {
		if ($name !== $current) {
			$links[] = "<a class='linkEditMain' href='" . html_escape(restapi_ui_url($url)) . "'>" . $label . '</a>';
		}
	}

	print implode(' &middot; ', $links);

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

/**
 * Graph Export help: pick a graph template and see the columns every graph
 * of that template returns from /graphs/{id}/data, with example requests
 * and the available time spans.
 *
 * @param int $user_id User id.
 *
 * @return void
 */
function restapi_docs_export(int $user_id): void {
	restapi_docs_header('export');

	$res = restapi_resource('graph-templates');

	if ($res === null || !restapi_resource_allowed($res, $user_id) || !restapi_user_has_realm($user_id, restapi_resource('graphs')['realm'] ?? [])) {
		html_start_box(__('Graph Export', 'restapi'), '100%', '', '3', 'center', '');
		print "<tr class='even'><td>" . __('Your account cannot view graphs or graph templates.', 'restapi') . '</td></tr>';
		html_end_box();

		return;
	}

	$templates = db_fetch_assoc('SELECT gt.id, gt.name, COUNT(gl.id) AS graphs
		FROM graph_templates AS gt
		LEFT JOIN graph_local AS gl
		ON gl.graph_template_id = gt.id
		GROUP BY gt.id, gt.name
		ORDER BY gt.name');

	$selected = (int) get_filter_request_var('template_id');

	if (!$selected) {
		foreach ($templates as $t) {
			if ($t['graphs'] > 0) {
				$selected = (int) $t['id'];

				break;
			}
		}
	}

	$base = restapi_ui_absolute_base();

	html_start_box(__('Graph Data Export', 'restapi'), '100%', '', '3', 'center', '');

	print "<tr class='even'><td>";
	print '<p>' . __('%s returns the same content as Cacti\'s graph export (Export Graph CSV): Title, Vertical Label, Start and End Date, Step, Total, Expected and Missing Rows, Graph ID, Host ID, Nth Percentile and Summation lines, then one row per step with a value for each exported graph item.', '<code>GET /graphs/{id}/data</code>', 'restapi') . '</p>';
	print '<ul class="restapiHelp">';
	print '<li>' . __('Time range: %s with a Cacti time span name or id (the graph page time selector, anchored at the last poller run like Cacti, or %s), or %s and %s as unix time, relative (%s) or a date (%s). Without either, your Cacti default time span is used.', '<code>timespan=last_day</code>', '<code>anchor=now</code>', '<code>start</code>', '<code>end</code>', '<code>-6h</code>', '<code>2026-12-01T08:00:00Z</code>', 'restapi') . '</li>';
	print '<li>' . __('Columns: %s returns only those columns. The columns are numbered in graph item order; the table below lists them for every graph of the chosen template.', '<code>columns=col1,col3</code>', 'restapi') . '</li>';
	print '<li>' . __('%s returns the CSV layout of Cacti\'s export instead of JSON.', '<code>format=csv</code>', 'restapi') . '</li>';
	print '<li>' . __('Per graph, %s gives the columns with the legends filled in; per template, %s.', '<code>/graphs/{id}/columns</code>', '<code>/graph-templates/{id}/columns</code>', 'restapi') . '</li>';
	print '</ul>';
	print '</td></tr>';

	html_end_box();

	print "<form method='get' action='" . html_escape(restapi_ui_url('docs.php')) . "'><input type='hidden' name='action' value='export'>";

	html_start_box(__('Export Columns by Graph Template', 'restapi'), '100%', '', '3', 'center', '');

	print "<tr class='even'><td><table class='filterTable'><tr><td>" . __('Graph Template', 'restapi') . "</td><td><select name='template_id' class='restapiAutoSubmit'>";

	foreach ($templates as $t) {
		print "<option value='" . (int) $t['id'] . "'" . ((int) $t['id'] === $selected ? ' selected' : '') . '>' . html_escape($t['name']) . ' (' . __('%d graphs', (int) $t['graphs'], 'restapi') . ')</option>';
	}

	print "</select></td><td><button type='submit' class='ui-button ui-corner-all ui-widget'>" . __esc('Show', 'restapi') . '</button></td></tr></table></td></tr>';

	html_end_box();

	print '</form>';

	if ($selected > 0) {
		$columns = restapi_template_export_columns($selected);
		$graph   = db_fetch_cell_prepared('SELECT gl.id
			FROM graph_local AS gl
			WHERE gl.graph_template_id = ?
			AND gl.id IN (' . restapi_acl_graph_sql($user_id) . ')
			ORDER BY gl.id
			LIMIT 1',
			[$selected]);

		html_start_box(__('Columns Returned by /graphs/{id}/data', 'restapi'), '100%', '', '3', 'center', '');

		restapi_ui_header([
			['display' => __('Column', 'restapi'), 'nohide' => true],
			['display' => __('Legend (CSV header)', 'restapi'), 'nohide' => true],
			__('Item Type', 'restapi'),
			__('Data Source', 'restapi'),
			__('Consolidation', 'restapi'),
			__('CDEF', 'restapi'),
		]);

		if (!cacti_sizeof($columns)) {
			print "<tr class='tableRow'><td colspan='6'><em>" . __('This template has no exportable items (only AREA, STACK and LINE items without a VDEF are exported).', 'restapi') . '</em></td></tr>';
		}

		foreach ($columns as $column) {
			form_alternate_row('', true);

			print "<td class='restapiMono'>" . html_escape($column['name']) . '</td>';
			print '<td>' . html_escape($column['legend']) . '</td>';
			print '<td>' . html_escape($column['item_type']) . '</td>';
			print "<td class='restapiMono'>" . html_escape($column['data_source']) . '</td>';
			print '<td>' . html_escape($column['consolidation_function']) . '</td>';
			print '<td>' . html_escape($column['cdef'] ?? '') . '</td>';

			form_end_row();
		}

		html_end_box();

		$names   = array_column($columns, 'name');
		$example = $graph ? (int) $graph : '{id}';
		$sample  = implode(',', array_slice($names, 0, 2));

		html_start_box(__('Examples', 'restapi'), '100%', '', '3', 'center', '');

		print "<tr class='even'><td>";
		print '<p>' . __('Legend variables such as |host_description| or |query_ifName| are filled in per graph. Graphs of this template you may see:', 'restapi') . " <code>" . html_escape(restapi_base_url() . '/graph-templates/' . $selected . '/graphs?fields=id,title') . '</code></p>';
		print "<pre class='restapiExample'>";
		print html_escape("curl -g -H 'Authorization: Bearer <key>' \\\n  '" . $base . '/graphs/' . $example . "/data?timespan=last_day" . ($sample !== '' ? '&columns=' . $sample : '') . "'") . "\n\n";
		print html_escape("curl -g -H 'Authorization: Bearer <key>' \\\n  '" . $base . '/graphs/' . $example . "/data?start=2026-12-01T00:00:00Z&end=2026-12-02T00:00:00Z&format=csv'");
		print '</pre></td></tr>';

		html_end_box();
	}

	html_start_box(__('Time Spans (timespan=)', 'restapi'), '100%', '', '3', 'center', '');

	restapi_ui_header([__('Id', 'restapi'), __('Name', 'restapi'), __('timespan=', 'restapi'), __('Current Start', 'restapi'), __('Current End', 'restapi')]);

	foreach (restapi_timespans() as $span) {
		[$start, $end] = restapi_timespan_window($span['id'], 'poller', $user_id);

		form_alternate_row('', true);

		print '<td>' . (int) $span['id'] . '</td>';
		print '<td>' . html_escape($span['name']) . '</td>';
		print "<td class='restapiMono'>" . html_escape($span['slug']) . '</td>';
		print '<td>' . date('Y-m-d H:i:s', $start) . '</td>';
		print '<td>' . date('Y-m-d H:i:s', $end) . '</td>';

		form_end_row();
	}

	html_end_box();
}
