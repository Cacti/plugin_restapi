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

// Documentation sub-tabs: interactive documentation, Column Reference and Graph Export.

/**
 * Base URL and authentication summary shown above the documentation
 * sub-tabs.
 *
 * @return void
 */
function restapi_docs_header(): void {
	restapi_ui_help_start('connect', __('Cacti REST API', 'restapi'), true);

	restapi_ui_header([__('Base URL', 'restapi'), __('Authentication', 'restapi'), __('OpenAPI', 'restapi')]);

	form_alternate_row('restapi_docs_row', true);

	print "<td><code class='restapiMono'>" . html_escape(restapi_ui_absolute_base()) . '</code></td>';
	print '<td>' . __('Authorization: Bearer &lt;key&gt; &mdash; manage keys under', 'restapi') . " <a class='linkEditMain' href='" . html_escape(restapi_ui_url('restapi.php?tab=mykeys')) . "'>" . __('My API Keys', 'restapi') . '</a></td>';
	print "<td><a class='linkEditMain' href='" . html_escape(restapi_ui_url('restapi.php?action=spec')) . "' download='cacti-openapi.json'>" . __('Download OpenAPI JSON', 'restapi') . '</a></td>';

	form_end_row();

	restapi_ui_help_end(true);
}

/**
 * RapiDoc container. docs-init.js loads RapiDoc on demand, reads the Cacti
 * theme colours from the box above and feeds them to RapiDoc.
 *
 * @return void
 */
function restapi_docs_page(): void {
	restapi_docs_header();

	print "<div id='restapi-docs'"
		. " data-spec='" . html_escape(restapi_ui_url('restapi.php?action=spec')) . "'"
		. " data-rapidoc='" . html_escape(restapi_ui_url('assets/rapidoc/rapidoc-min.js')) . "'"
		. " data-loading='" . __esc('Loading API documentation...', 'restapi') . "'"
		. " data-failed='" . __esc('The API documentation could not be loaded.', 'restapi') . "'"
		. '></div>';

	print get_md5_include_js('plugins/restapi/js/docs-init.js');
}

/**
 * Column Reference: the columns of the view chosen in the Object dropdown,
 * or of every view the user can query.
 *
 * @param int $user_id User id.
 *
 * @return void
 */
function restapi_docs_columns(int $user_id): void {
	restapi_docs_header();

	$entries  = restapi_column_reference($user_id);
	$paths    = array_column($entries, 'path');
	$selected = restapi_str(get_nfilter_request_var('resource'));

	if ($selected !== 'all' && !in_array($selected, $paths, true)) {
		$selected = restapi_str($paths[0] ?? 'all');
	}

	print "<form method='get' class='restapiFilter' action='" . html_escape(restapi_ui_url('restapi.php')) . "'><input type='hidden' name='tab' value='columns'>";

	html_start_box(__('Columns', 'restapi'), '100%', false, 3, 'center', '');

	print "<tr class='even'><td><table class='filterTable'><tr><td>" . __('Object', 'restapi') . "</td><td><select name='resource' class='restapiAutoSubmit'>";
	print "<option value='all'" . ($selected === 'all' ? ' selected' : '') . '>' . __esc('All Objects', 'restapi') . '</option>';

	foreach ($entries as $entry) {
		print "<option value='" . html_escape($entry['path']) . "'" . ($entry['path'] === $selected ? ' selected' : '') . '>' . html_escape($entry['title'] . ' (' . $entry['path'] . ')') . '</option>';
	}

	print "</select></td><td><button type='submit' class='ui-button ui-corner-all ui-widget'>" . __esc('Show', 'restapi') . '</button></td></tr></table></td></tr>';

	html_end_box();

	print '</form>';

	restapi_ui_help_start('columns', __('How to Query', 'restapi'));

	print '<ul class="restapiHelp">';
	print '<li>' . __('Choose columns with %s (or %s for every column you may see). Every row also carries its resource name, such as %s.', '<code>readMask=id,description,status</code>', '<code>readMask=*</code>', '<code>devices/12</code>', 'restapi') . '</li>';
	print '<li>' . __('Filter with one AIP-160 expression using the comparators in the Filters column, e.g. %s or %s.', '<code>filter=host_template_id = 5</code>', '<code>filter=last_updated &gt;= &quot;2026-12-01&quot;</code>', 'restapi') . '</li>';
	print '<li>' . __('Combine restrictions with AND, OR, NOT and parentheses; %s matches a substring, %s a non-empty value, and a bare word searches the Search columns, e.g. %s.', '<code>:</code>', '<code>:*</code>', '<code>/devices?filter=site_id = 3 AND location = &quot;NYC*&quot; AND (status = 1 OR status = 2)</code>', 'restapi') . '</li>';
	print '<li>' . __('Order with %s. Page with %s and the %s of the previous response, or read any row range with %s.', '<code>orderBy=availability desc, description</code>', '<code>pageSize</code>', '<code>nextPageToken</code>', '<code>skip</code>', 'restapi') . '</li>';
	print '<li>' . __('Only the columns and rows your Cacti permissions allow are listed and returned. Credentials such as SNMP communities and passwords are never available.', 'restapi') . '</li>';
	print '</ul>';

	restapi_ui_help_end();

	foreach ($entries as $entry) {
		if ($selected === 'all' || $entry['path'] === $selected) {
			restapi_ui_column_table($entry);
		}
	}
}

/**
 * Graph Export help: pick a graph template and see the columns every graph
 * of that template returns from /graphs/{id}:export, with example requests
 * and the available time spans.
 *
 * @param int $user_id User id.
 *
 * @return void
 */
function restapi_docs_export(int $user_id): void {
	restapi_docs_header();

	$res = restapi_resource('graphTemplates');

	if ($res === null || !restapi_resource_allowed($res, $user_id) || !restapi_user_has_realm($user_id, restapi_resource('graphs')['realm'] ?? [])) {
		html_start_box(__('Graph Export', 'restapi'), '100%', false, 3, 'center', '');
		print "<tr class='even'><td>" . __('Your account cannot view graphs or graph templates.', 'restapi') . '</td></tr>';
		html_end_box();

		return;
	}

	$templates = restapi_rows(db_fetch_assoc('SELECT gt.id, gt.name, COUNT(gl.id) AS graphs
		FROM graph_templates AS gt
		INNER JOIN graph_local AS gl
		ON gl.graph_template_id = gt.id
		GROUP BY gt.id, gt.name
		ORDER BY gt.name'));

	$selected = restapi_int(get_filter_request_var('template_id'));

	if (!in_array($selected, array_map('intval', array_column($templates, 'id')), true)) {
		$selected = cacti_sizeof($templates) ? (int) $templates[0]['id'] : 0;
	}

	$base = restapi_ui_absolute_base();

	print "<form method='get' class='restapiFilter' action='" . html_escape(restapi_ui_url('restapi.php')) . "'><input type='hidden' name='tab' value='export'>";

	html_start_box(__('Export Columns by Graph Template', 'restapi'), '100%', false, 3, 'center', '');

	print "<tr class='even'><td><table class='filterTable'><tr><td>" . __('Graph Template', 'restapi') . "</td><td><select name='template_id' class='restapiAutoSubmit'>";

	foreach ($templates as $t) {
		print "<option value='" . (int) $t['id'] . "'" . ((int) $t['id'] === $selected ? ' selected' : '') . '>' . html_escape($t['name']) . ' (' . __('%d graphs', (int) $t['graphs'], 'restapi') . ')</option>';
	}

	print "</select></td><td><button type='submit' class='ui-button ui-corner-all ui-widget'>" . __esc('Show', 'restapi') . '</button></td></tr></table></td></tr>';

	html_end_box();

	print '</form>';

	restapi_ui_help_start('export', __('Graph Data Export', 'restapi'));

	print '<p>' . __('%s returns the same content as Cacti\'s graph export (Export Graph CSV): Title, Vertical Label, Start and End Date, Step, Total, Expected and Missing Rows, Graph ID, Host ID, Nth Percentile and Summation lines, then one row per step with a value for each exported graph item.', '<code>GET /graphs/{id}:export</code>', 'restapi') . '</p>';
	print '<ul class="restapiHelp">';
	print '<li>' . __('Time range: %s with a Cacti time span name or id (the graph page time selector, anchored at the last poller run like Cacti, or %s), or %s and %s as unix time, relative (%s) or a date (%s). Without either, your Cacti default time span is used.', '<code>timespan=last_day</code>', '<code>anchor=now</code>', '<code>start</code>', '<code>end</code>', '<code>-6h</code>', '<code>2026-12-01T08:00:00Z</code>', 'restapi') . '</li>';
	print '<li>' . __('Columns: %s returns only those columns. The columns are numbered in graph item order; the table below lists them for every graph of the chosen template.', '<code>columns=col1,col3</code>', 'restapi') . '</li>';
	print '<li>' . __('%s returns the CSV layout of Cacti\'s export instead of JSON.', '<code>format=csv</code>', 'restapi') . '</li>';
	print '<li>' . __('Per graph, %s gives the columns with the legends filled in; per template, %s.', '<code>/graphs/{id}:listColumns</code>', '<code>/graphTemplates/{id}:listColumns</code>', 'restapi') . '</li>';
	print '</ul>';

	restapi_ui_help_end();

	if ($selected > 0) {
		$columns = restapi_template_export_columns($selected);
		$graph   = db_fetch_cell_prepared('SELECT gl.id
			FROM graph_local AS gl
			WHERE gl.graph_template_id = ?
			AND gl.id IN (' . restapi_acl_graph_sql($user_id) . ')
			ORDER BY gl.id
			LIMIT 1',
			[$selected]);

		html_start_box(__('Columns Returned by /graphs/{id}:export', 'restapi'), '100%', false, 3, 'center', '');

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

		html_start_box(__('Examples', 'restapi'), '100%', false, 3, 'center', '');

		print "<tr class='even'><td>";
		print '<p>' . __('Legend variables such as |host_description| or |query_ifName| are filled in per graph. Graphs of this template you may see:', 'restapi') . ' <code>' . html_escape(restapi_base_url() . '/graphTemplates/' . $selected . '/graphs?readMask=id,title') . '</code></p>';
		print "<pre class='restapiExample'>";
		print html_escape("curl -g -H 'Authorization: Bearer <key>' \\\n  '" . $base . '/graphs/' . $example . ':export?timespan=last_day' . ($sample !== '' ? '&columns=' . $sample : '') . "'") . "\n\n";
		print html_escape("curl -g -H 'Authorization: Bearer <key>' \\\n  '" . $base . '/graphs/' . $example . ":export?start=2026-12-01T00:00:00Z&end=2026-12-02T00:00:00Z&format=csv'");
		print '</pre></td></tr>';

		html_end_box();
	}

	restapi_ui_help_start('timespans', __('Time Spans (timespan=)', 'restapi'), true);

	restapi_ui_header([__('Id', 'restapi'), __('Name', 'restapi'), __('timespan=', 'restapi'), restapi_ui_num(__('Current Start', 'restapi')), restapi_ui_num(__('Current End', 'restapi'))]);

	foreach (restapi_timespans() as $span) {
		[$start, $end] = restapi_timespan_window($span['id'], 'poller', $user_id);

		form_alternate_row('', true);

		print '<td>' . (int) $span['id'] . '</td>';
		print '<td>' . html_escape($span['name']) . '</td>';
		print "<td class='restapiMono'>" . html_escape($span['slug']) . '</td>';
		print "<td class='right'>" . date('Y-m-d H:i:s', $start) . '</td>';
		print "<td class='right'>" . date('Y-m-d H:i:s', $end) . '</td>';

		form_end_row();
	}

	restapi_ui_help_end(true);
}
