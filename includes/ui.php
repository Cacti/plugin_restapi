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
 * Absolute URL of a plugin page.
 *
 * @param string $page Page and query string.
 *
 * @return string
 */
function restapi_ui_url(string $page): string {
	global $config;

	return $config['url_path'] . 'plugins/restapi/' . $page;
}

/**
 * Include the plugin stylesheet and script once per page, with the page timer
 * Cacti's footer would arm for these pages, which js/restapi.js restores when
 * another page's timer was left in place.
 *
 * @return void
 */
function restapi_ui_assets(): void {
	static $done = false;

	if ($done) {
		return;
	}

	$done = true;

	print get_md5_include_css('plugins/restapi/css/restapi.css');
	print get_md5_include_js('plugins/restapi/js/restapi.js');
	print "<span id='restapi_page_timeout' data-core-timer='" . html_escape((string) json_encode(restapi_core_page_timer())) . "' hidden></span>";
}

/**
 * Table header row. Items given as ['display' => ..., 'nohide' => true] keep
 * their column when Cacti narrows a table; tuneTable() looks for the noHide
 * class, which html_header() in 1.2.x does not emit with that spelling.
 * 'align' => 'right' right aligns the header over a numeric column, so it
 * lines up with the right aligned cells below it.
 *
 * @param array<int,string|array<string,mixed>> $items Header items.
 *
 * @return void
 */
function restapi_ui_header(array $items): void {
	print "<tr class='tableHeader'>";

	foreach ($items as $item) {
		if (!is_array($item)) {
			$item = ['display' => $item];
		}

		$classes = [];

		if (!empty($item['nohide'])) {
			$classes[] = 'noHide';
		}

		if (($item['align'] ?? '') === 'right') {
			$classes[] = 'right';
		}

		print '<th' . (cacti_sizeof($classes) ? " class='" . implode(' ', $classes) . "'" : '') . '>' . html_escape($item['display']) . '</th>';
	}

	print '</tr>';
}

/**
 * Header item for a right aligned, numeric column.
 *
 * @param string $display Header text.
 *
 * @return array<string,string>
 */
function restapi_ui_num(string $display): array {
	return ['display' => $display, 'align' => 'right'];
}

/**
 * Start a help box that folds away. It starts folded; clicking its title
 * opens it, and js/restapi.js remembers the choice per box in the browser,
 * like the syslog filters, so experienced users keep a compact page.
 *
 * @param string $key   Stable name of the box, for the remembered state.
 * @param string $title Title, plain text.
 * @param bool   $rows  The caller prints table rows itself instead of text.
 *
 * @return void
 */
function restapi_ui_help_start(string $key, string $title, bool $rows = false): void {
	print "<div class='restapiHelpBox restapiFolded' data-help='" . html_escape($key) . "' data-label='" . html_escape(__('%s (help)', $title, 'restapi')) . "'>";

	// js/restapi.js names this toggle after the section and keeps aria-expanded and aria-controls current.
	html_start_box(html_escape($title), '100%', false, 3, 'center', [[
		'id'    => 'restapi_help_' . preg_replace('/[^a-z0-9_]/', '_', strtolower($key)),
		'class' => 'fa fa-chevron-down restapiHelpIcon',
		'title' => __('Show or hide help', 'restapi'),
	]]);

	if (!$rows) {
		print "<tr class='even'><td>";
	}
}

/**
 * End a help box started by restapi_ui_help_start().
 *
 * @param bool $rows The box was started with $rows.
 *
 * @return void
 */
function restapi_ui_help_end(bool $rows = false): void {
	if (!$rows) {
		print '</td></tr>';
	}

	html_end_box();

	print '</div>';
}

/**
 * A small POST form with a single button. csrf-magic adds the token.
 *
 * @param string               $action  Form action URL.
 * @param array<string,string> $hidden  Hidden inputs.
 * @param string               $label   Button label.
 * @param string               $confirm Confirmation text, '' for none.
 * @param string               $class   Extra button class.
 *
 * @return string
 */
function restapi_ui_button_form(string $action, array $hidden, string $label, string $confirm = '', string $class = ''): string {
	$html = "<form class='restapiInline' method='post' action='" . html_escape($action) . "'";

	if ($confirm !== '') {
		$html .= " data-confirm='" . html_escape($confirm) . "' data-confirm-title='" . html_escape($label) . "' data-cancel='" . __esc('Cancel', 'restapi') . "'";
	}

	$html .= '>';

	foreach ($hidden as $name => $value) {
		$html .= "<input type='hidden' name='" . html_escape($name) . "' value='" . html_escape($value) . "'>";
	}

	$html .= "<button type='submit' class='ui-button ui-corner-all ui-widget " . html_escape($class) . "'>" . html_escape($label) . '</button></form>';

	return $html;
}

/**
 * Status badge for a key.
 *
 * @param string $status Status.
 *
 * @return string
 */
function restapi_ui_status_badge(string $status): string {
	return "<span class='restapiBadge restapiBadge-" . html_escape($status) . "'>" . html_escape(restapi_key_status_label($status)) . '</span>';
}

/**
 * Format a datetime column for display.
 *
 * @param mixed $value Value.
 *
 * @return string
 */
function restapi_ui_date(mixed $value): string {
	if (empty($value) || strpos(restapi_str($value), '0000-00-00') === 0) {
		return __('Never', 'restapi');
	}

	return html_escape(substr(restapi_str($value), 0, 16));
}

/**
 * When a key was last used, on one line; the client address (and path)
 * is in the tooltip.
 *
 * @param mixed  $value Last use.
 * @param string $ip    Client address.
 * @param string $path  Last path, '' to leave out.
 *
 * @return string
 */
function restapi_ui_last_used(mixed $value, string $ip, string $path = ''): string {
	$detail = trim($ip . ' ' . $path);

	if ($detail === '') {
		return restapi_ui_date($value);
	}

	return "<span class='restapiHint' title='" . html_escape($detail) . "'>" . restapi_ui_date($value) . '</span>';
}

/**
 * Show a freshly created key exactly once.
 *
 * @return void
 */
function restapi_ui_new_key_notice(): void {
	if (empty($_SESSION['restapi_new_key']) || !is_array($_SESSION['restapi_new_key'])) {
		return;
	}

	$new = $_SESSION['restapi_new_key'];

	unset($_SESSION['restapi_new_key']);

	$name  = isset($new['name']) && is_string($new['name']) ? $new['name'] : '';
	$token = isset($new['token']) && is_string($new['token']) ? $new['token'] : '';

	html_start_box(__('New API Key: %s', html_escape($name), 'restapi'), '100%', false, 3, 'center', '');

	print "<tr class='even'><td>";
	print "<div class='restapiNewKey'>";
	print '<p><strong>' . __('Copy or download this key now. It is shown only once and cannot be retrieved later. Keep it in a password manager or a secrets store.', 'restapi') . '</strong></p>';
	print "<div class='restapiTokenRow'><input type='text' readonly class='restapiToken' id='restapi_token' value='" . html_escape($token) . "' size='80'>";
	print " <button type='button' class='ui-button ui-corner-all ui-widget restapiCopy' data-target='restapi_token'>" . __esc('Copy', 'restapi') . '</button>';
	print " <button type='button' class='ui-button ui-corner-all ui-widget restapiDownload' data-filename='" . html_escape(restapi_key_filename($name)) . "' data-content='" . html_escape(restapi_key_file($name, $token, restapi_ui_absolute_base())) . "'>" . __esc('Download', 'restapi') . '</button></div>';
	print '<p>' . __('Example:', 'restapi') . '</p>';
	print "<pre class='restapiExample'>curl -H 'Authorization: Bearer " . html_escape($token) . "' \\\n     '" . html_escape(restapi_ui_absolute_base()) . "/devices?readMask=id,description,status'</pre>";
	print '</div>';
	print '</td></tr>';

	html_end_box();
}

/**
 * Absolute API base URL for examples.
 *
 * @return string
 */
function restapi_ui_absolute_base(): string {
	$base_url = (string) read_config_option('base_url');

	if ($base_url !== '' && ($parts = parse_url($base_url)) && !empty($parts['host'])) {
		$origin = ($parts['scheme'] ?? 'https') . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
	} else {
		$scheme = restapi_request_is_https() ? 'https' : 'http';
		$host   = preg_replace('/[^A-Za-z0-9.\-:\[\]]/', '', restapi_str($_SERVER['HTTP_HOST'] ?? 'cacti.example.com'));
		$origin = $scheme . '://' . $host;
	}

	return $origin . restapi_base_url();
}

/**
 * Count of a user's usable keys (not revoked, not expired, not replaced).
 *
 * @param int $user_id User id.
 *
 * @return int
 */
function restapi_ui_active_key_count(int $user_id): int {
	return (int) db_fetch_cell_prepared('SELECT COUNT(*)
		FROM plugin_restapi_keys
		WHERE user_id = ?
		AND revoked = ""
		AND rotated_to = 0
		AND (expires IS NULL OR expires > NOW())',
		[$user_id]);
}

/**
 * Lifetime choices limited by the maximum lifetime setting.
 *
 * @return array<int,string>
 */
function restapi_ui_lifetimes(): array {
	$max = restapi_setting_int('restapi_key_max_days', 1, 3650);
	$out = [];

	foreach ([7, 30, 60, 90, 180, 365, 730] as $days) {
		if ($days <= $max) {
			$out[$days] = $days >= 365 ? __('%d Year(s)', intdiv($days, 365), 'restapi') : __('%d Days', $days, 'restapi');
		}
	}

	if (!isset($out[$max])) {
		$out[$max] = __('%d Days', $max, 'restapi');
	}

	ksort($out);

	return $out;
}

/**
 * The API Keys panel: list, create, renew and revoke. Used by the profile
 * tab and by restapi_keys.php.
 *
 * @param int    $user_id User id.
 * @param string $return  Where to come back to after an action (relative to url_path).
 *
 * @return void
 */
function restapi_ui_keys_panel(int $user_id, string $return): void {
	restapi_ui_assets();

	$action_url = restapi_ui_url('restapi.php?tab=mykeys');

	if (!restapi_config_ready()) {
		html_start_box(__('REST API', 'restapi'), '100%', false, 3, 'center', '');
		print "<tr class='even'><td class='textError'>" . __('The REST API is not configured yet (plugins/restapi/config.php is missing). Ask your Cacti administrator to open the API tab.', 'restapi') . '</td></tr>';
		html_end_box();

		return;
	}

	restapi_ui_new_key_notice();

	$keys = restapi_rows(db_fetch_assoc_prepared('SELECT *
		FROM plugin_restapi_keys
		WHERE user_id = ?
		AND (revoked = "" OR revoked_at > DATE_SUB(NOW(), INTERVAL 30 DAY))
		ORDER BY revoked ASC, created DESC',
		[$user_id]));

	html_start_box(__('My API Keys', 'restapi'), '100%', false, 3, 'center', '');

	$header = [
		['display' => __('Name', 'restapi'), 'nohide' => true],
		__('Scopes', 'restapi'),
		__('Allowed From', 'restapi'),
		__('Created', 'restapi'),
		__('Expires', 'restapi'),
		__('Last Used', 'restapi'),
		restapi_ui_num(__('Requests', 'restapi')),
		['display' => __('Status', 'restapi'), 'nohide' => true],
		['display' => __('Actions', 'restapi'), 'nohide' => true],
	];

	restapi_ui_header($header);

	if (cacti_sizeof($keys)) {
		foreach ($keys as $key) {
			$status = restapi_key_status($key);

			form_alternate_row('key' . $key['id'], true);

			print "<td class='nowrap'>" . html_escape($key['name']) . '</td>';
			print '<td>' . html_escape($key['scopes'] === '*' ? __('All', 'restapi') : str_replace(',', ', ', (string) $key['scopes'])) . '</td>';
			print '<td>' . html_escape($key['allowed_cidrs'] === '' ? __('Anywhere', 'restapi') : str_replace(',', ', ', (string) $key['allowed_cidrs'])) . '</td>';
			print "<td class='nowrap'>" . restapi_ui_date($key['created']) . '</td>';
			print "<td class='nowrap'>" . restapi_ui_date($status === 'grace' ? $key['grace_until'] : $key['expires']) . '</td>';
			print "<td class='nowrap'>" . restapi_ui_last_used($key['last_used'], (string) $key['last_ip']) . '</td>';
			print "<td class='right'>" . number_format_i18n((int) $key['use_count']) . '</td>';
			print '<td>' . restapi_ui_status_badge($status) . '</td>';
			print "<td class='nowrap'>";

			if (in_array($status, ['active', 'expiring'], true)) {
				print restapi_ui_button_form($action_url, ['action' => 'renew', 'id' => (string) $key['id'], 'return' => $return], __('Renew', 'restapi'), __('Issue a replacement key? The current key keeps working for the grace period.', 'restapi'));
			}

			if (in_array($status, ['active', 'expiring', 'grace'], true)) {
				print restapi_ui_button_form($action_url, ['action' => 'revoke', 'id' => (string) $key['id'], 'return' => $return], __('Revoke', 'restapi'), __('Revoke this key now? Clients using it will stop working immediately.', 'restapi'), 'restapiDanger');
			}

			print '</td>';

			form_end_row();
		}
	} else {
		print "<tr class='tableRow'><td colspan='" . count($header) . "'><em>" . __('You have no API keys yet.', 'restapi') . '</em></td></tr>';
	}

	html_end_box();

	$max    = restapi_setting_int('restapi_key_max_per_user', 0, 1000);
	$active = restapi_ui_active_key_count($user_id);

	html_start_box(__('Create an API Key', 'restapi'), '100%', false, 3, 'center', '');

	print "<tr class='even'><td>";

	if ($active >= $max) {
		print '<p>' . __('You already have the maximum of %d active keys. Revoke one to create another.', $max, 'restapi') . '</p>';
	} else {
		$default_days = restapi_setting_int('restapi_key_default_days', 1, 3650);
		$choices      = restapi_scope_choices($user_id);

		print "<form method='post' action='" . html_escape($action_url) . "' class='restapiCreate'>";
		print "<input type='hidden' name='action' value='create'>";
		print "<input type='hidden' name='return' value='" . html_escape($return) . "'>";
		print "<table class='restapiForm'>";

		print '<tr><td>' . __('Name', 'restapi') . "</td><td><input type='text' name='name' maxlength='64' size='40' required placeholder='" . __esc('e.g. Grafana dashboard', 'restapi') . "'></td></tr>";

		print '<tr><td>' . __('Lifetime', 'restapi') . "</td><td><select name='days'>";

		foreach (restapi_ui_lifetimes() as $days => $label) {
			print "<option value='" . (int) $days . "'" . ($days == $default_days ? ' selected' : '') . '>' . html_escape($label) . '</option>';
		}

		print '</select></td></tr>';

		print '<tr><td>' . __('Scopes', 'restapi') . "</td><td><div class='restapiScopes'>";
		print "<label><input type='checkbox' name='scopes[]' value='*' checked class='restapiScopeAll'> <strong>" . __('All resources I can see', 'restapi') . '</strong></label>';

		foreach ($choices as $scope => $label) {
			print "<label><input type='checkbox' name='scopes[]' value='" . html_escape($scope) . "' class='restapiScope'> " . html_escape($label) . '</label>';
		}

		print '</div></td></tr>';

		print '<tr><td>' . __('Allowed Networks', 'restapi') . "</td><td><textarea name='cidrs' rows='2' cols='40' placeholder='" . __esc('Optional, e.g. 10.0.0.0/8, 192.168.1.20', 'restapi') . "'></textarea><br><span class='restapiMuted'>" . __('Leave empty to allow the key from anywhere.', 'restapi') . '</span></td></tr>';

		print "<tr><td></td><td><button type='submit' class='ui-button ui-corner-all ui-widget ui-state-active'>" . __esc('Create Key', 'restapi') . '</button></td></tr>';
		print '</table></form>';
	}

	print '</td></tr>';

	html_end_box();

	restapi_ui_help_start('mykeys', __('Using the API', 'restapi'));

	print '<p>' . __('Base URL:', 'restapi') . " <code class='restapiMono'>" . html_escape(restapi_ui_absolute_base()) . '</code></p>';
	print '<p>' . __('Send the key in the Authorization header as a bearer token. Keys inherit exactly your Cacti permissions, narrowed by their scopes.', 'restapi') . '</p>';
	print "<p><a class='linkEditMain' href='" . html_escape(restapi_ui_url('restapi.php?tab=docs')) . "'>" . __('Endpoints', 'restapi') . '</a> &middot; ';
	print "<a class='linkEditMain' href='" . html_escape(restapi_ui_url('restapi.php?tab=columns')) . "'>" . __('Column Reference', 'restapi') . '</a></p>';

	restapi_ui_help_end();
}

/**
 * Render a list of fields as an HTML table (Column Reference help).
 *
 * @param RestapiColumnRef $entry Entry from restapi_column_reference().
 *
 * @return void
 */
function restapi_ui_column_table(array $entry): void {
	$title = $entry['title'] . ' — ' . restapi_base_url() . $entry['path'];

	html_start_box(html_escape($title), '100%', false, 3, 'center', '');

	print "<tr class='even'><td colspan='7'>" . html_escape($entry['description']);

	if (cacti_sizeof($entry['children'])) {
		print '<br>' . __('Related collections:', 'restapi') . ' ';

		$links = [];

		foreach ($entry['children'] as $child) {
			$links[] = '<code>' . html_escape($entry['path'] . '/{id}/' . $child) . '</code>';
		}

		print implode(', ', $links);
	}

	print '<br>' . __('Default sort: %s. Scope: %s. Request cost: %d.', '<code>' . html_escape($entry['default_sort']) . '</code>', '<code>' . html_escape($entry['scope']) . '</code>', (int) $entry['cost'], 'restapi');
	print '</td></tr>';

	restapi_ui_header([
		__('Field', 'restapi'),
		__('Type', 'restapi'),
		__('Default', 'restapi'),
		__('Filters', 'restapi'),
		__('Sort', 'restapi'),
		__('Search', 'restapi'),
		__('Description', 'restapi'),
	]);

	foreach ($entry['fields'] as $field) {
		form_alternate_row('', true);

		print "<td class='restapiMono'>" . html_escape($field['name']) . '</td>';
		print '<td>' . html_escape($field['type']) . '</td>';
		print '<td>' . ($field['default'] ? __('Yes', 'restapi') : '') . '</td>';
		print "<td class='restapiMono'>" . html_escape(implode(' ', $field['filters'])) . '</td>';
		print '<td>' . ($field['sortable'] ? __('Yes', 'restapi') : '') . '</td>';
		print '<td>' . ($field['searchable'] ? __('Yes', 'restapi') : '') . '</td>';
		print '<td>' . html_escape($field['description']);

		if (!empty($field['enum'])) {
			print ' <span class="restapiMuted">(' . html_escape(implode(', ', $field['enum'])) . ')</span>';
		}

		if (!empty($field['link'])) {
			print ' <span class="restapiMuted">&rarr; /' . html_escape($field['link']) . '</span>';
		}

		print '</td>';

		form_end_row();
	}

	html_end_box();
}
