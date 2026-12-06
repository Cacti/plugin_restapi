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
 * Request state shared with the shutdown handler for usage accounting.
 *
 * @return array<string,mixed>
 */
function &restapi_request_state(): array {
	static $state = [
		'key_id'  => 0,
		'user_id' => 0,
		'label'   => '(invalid path)',
		'ip'      => '',
		'start'   => 0.0,
	];

	return $state;
}

/**
 * Extract the bearer token from the request.
 *
 * @return string
 */
function restapi_bearer_token(): string {
	$header = $_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');

	if ($header === '' && function_exists('getallheaders')) {
		foreach (getallheaders() as $name => $value) {
			if (strcasecmp($name, 'Authorization') === 0) {
				$header = $value;

				break;
			}
		}
	}

	if (preg_match('/^Bearer\s+(\S+)$/i', trim((string) $header), $matches)) {
		return $matches[1];
	}

	return '';
}

/**
 * Resolve the request path into a route.
 *
 * @param array<int,string> $segments Path segments after /v1.
 *
 * @return array<string,mixed>
 *
 * @throws RestApiError
 */
function restapi_route(array $segments): array {
	$route = ['type' => 'index', 'res' => null, 'id' => 0, 'child' => '', 'cost' => 1, 'label' => '/'];

	if (!cacti_sizeof($segments)) {
		return $route;
	}

	$first = $segments[0];

	$meta = ['me' => 'me', 'version' => 'version', 'health' => 'health', 'openapi.json' => 'openapi'];

	if (isset($meta[$first]) && count($segments) === 1) {
		return array_merge($route, ['type' => $meta[$first], 'label' => '/' . $first]);
	}

	if ($first === 'resources') {
		$name = implode('/', array_slice($segments, 1));

		return array_merge($route, ['type' => $name === '' ? 'resources' : 'resource-one', 'child' => $name, 'label' => '/resources']);
	}

	$plugin = '';

	if ($first === 'plugins') {
		if (count($segments) < 3) {
			throw new RestApiError(404, 'Not Found', 'Use /plugins/{plugin}/{resource}');
		}

		$plugin = $segments[1];
		$name   = $segments[2];
		$rest   = array_slice($segments, 3);
	} else {
		$name = $first;
		$rest = array_slice($segments, 1);
	}

	$res = restapi_resource($name, $plugin);

	if ($res === null) {
		throw new RestApiError(404, 'Not Found', 'Unknown resource. See /v1/resources for the list.');
	}

	$route['res']   = $res;
	$route['cost']  = $res['cost'];
	$route['label'] = '/' . $res['path'];

	if (!cacti_sizeof($rest)) {
		$route['type'] = 'list';

		return $route;
	}

	if (!ctype_digit($rest[0]) || strlen($rest[0]) > 10) {
		throw new RestApiError(404, 'Not Found', 'Item ids are positive integers');
	}

	$route['id'] = (int) $rest[0];

	if (count($rest) === 1) {
		$route['type'] = 'item';

		return $route;
	}

	if (count($rest) === 2) {
		$child = $rest[1];

		if ($res['path'] === 'graphs' && ($child === 'image' || $child === 'data')) {
			$route['type']  = 'graph-' . $child;
			$route['cost']  = $child === 'image' ? 10 : 5;
			$route['label'] = '/graphs/{id}/' . $child;

			return $route;
		}

		if (isset($res['children'][$child])) {
			$route['type']  = 'child';
			$route['child'] = $child;
			$route['label'] = '/' . $res['path'] . '/{id}/' . $child;

			$child_res = restapi_resource($res['children'][$child]['resource'], $res['plugin']);

			if ($child_res !== null) {
				$route['cost'] = $child_res['cost'];
			}

			return $route;
		}
	}

	throw new RestApiError(404, 'Not Found', 'Unknown path');
}

/**
 * Parse a time parameter: unix time, now, or relative (-1d, -6h, -30m, -2w, -90s).
 *
 * @param mixed $value   Raw value.
 * @param int   $default Default unix time.
 * @param int   $now     Current unix time.
 *
 * @return int
 *
 * @throws RestApiError
 */
function restapi_parse_time(mixed $value, int $default, int $now): int {
	if ($value === null || $value === '') {
		return $default;
	}

	if (!is_scalar($value)) {
		throw new RestApiError(400, 'Invalid time', 'Times must be unix time, now, or relative like -1d');
	}

	$value = strtolower(trim((string) $value));

	if ($value === 'now') {
		return $now;
	}

	if (preg_match('/^\d{9,11}$/', $value)) {
		return (int) $value;
	}

	if (preg_match('/^-(\d{1,6})([smhdw])$/', $value, $m)) {
		$mult = ['s' => 1, 'm' => 60, 'h' => 3600, 'd' => 86400, 'w' => 604800];

		return $now - (int) $m[1] * $mult[$m[2]];
	}

	throw new RestApiError(400, 'Invalid time', 'Times must be unix time, now, or relative like -1d');
}

/**
 * Validate the time window shared by the image and data endpoints.
 *
 * @param array<string,mixed> $params Query parameters.
 * @param array<string>       $extra  Additional allowed parameter names.
 *
 * @return array{0:int,1:int,2:int|null}
 *
 * @throws RestApiError
 */
function restapi_graph_window(array $params, array $extra): array {
	$allowed = array_merge(['start', 'end', 'rra_id', 'pretty'], $extra);

	foreach (array_keys($params) as $param) {
		if (!in_array($param, $allowed, true)) {
			throw new RestApiError(400, 'Unknown parameter', 'Unknown query parameter "' . $param . '". Allowed: ' . implode(', ', $allowed));
		}
	}

	$now   = time();
	$start = restapi_parse_time($params['start'] ?? null, $now - 86400, $now);
	$end   = restapi_parse_time($params['end'] ?? null, $now, $now);

	if ($start >= $end) {
		throw new RestApiError(400, 'Invalid time', 'start must be before end');
	}

	$rra_id = null;

	if (isset($params['rra_id']) && $params['rra_id'] !== '') {
		if (!ctype_digit((string) $params['rra_id'])) {
			throw new RestApiError(400, 'Invalid rra_id', 'rra_id must be an integer');
		}

		$rra_id = (int) $params['rra_id'];
	}

	return [$start, $end, $rra_id];
}

/**
 * Ensure the caller may see a graph; 404 otherwise.
 *
 * @param int $graph_id Graph id.
 * @param int $user_id  Caller.
 *
 * @return void
 *
 * @throws RestApiError
 */
function restapi_require_graph(int $graph_id, int $user_id): void {
	$ok = db_fetch_cell_prepared('SELECT gl.id
		FROM graph_local AS gl
		WHERE gl.id = ?
		AND gl.id IN (' . restapi_acl_graph_sql($user_id) . ')',
		[$graph_id]);

	if (empty($ok)) {
		throw new RestApiError(404, 'Not Found', 'No such graph or you do not have access to it');
	}
}

/**
 * Remote collectors cannot render graphs locally unless RRDtool storage
 * is centralised.
 *
 * @return void
 *
 * @throws RestApiError
 */
function restapi_require_local_rrd(): void {
	global $config;

	if ($config['poller_id'] > 1 && read_config_option('storage_location') == '') {
		throw new RestApiError(501, 'Not Implemented', 'Graph rendering is only available on the main Cacti server');
	}

	include_once($config['library_path'] . '/rrd.php');
}

/**
 * Render a graph image.
 *
 * @param array<string,mixed> $route   Route.
 * @param int                 $user_id Caller.
 *
 * @return never
 *
 * @throws RestApiError
 */
function restapi_graph_image(array $route, int $user_id): never {
	restapi_require_local_rrd();
	restapi_require_graph($route['id'], $user_id);

	[$start, $end, $rra_id] = restapi_graph_window($_GET, ['format', 'width', 'height', 'legend']);

	$format = strtolower((string) ($_GET['format'] ?? 'png'));

	if (!in_array($format, ['png', 'svg'], true)) {
		throw new RestApiError(400, 'Invalid format', 'format must be png or svg');
	}

	$data = [
		'graph_start'  => $start,
		'graph_end'    => $end,
		'image_format' => $format === 'svg' ? 'svg+xml' : 'png',
	];

	foreach (['width' => [50, 3000], 'height' => [30, 3000]] as $param => [$min, $max]) {
		if (isset($_GET[$param]) && $_GET[$param] !== '') {
			if (!ctype_digit((string) $_GET[$param]) || (int) $_GET[$param] < $min || (int) $_GET[$param] > $max) {
				throw new RestApiError(400, 'Invalid ' . $param, $param . ' must be between ' . $min . ' and ' . $max);
			}

			$data['graph_' . $param] = (int) $_GET[$param];
		}
	}

	if (isset($_GET['legend']) && filter_var($_GET['legend'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === false) {
		$data['graph_nolegend'] = true;
	}

	$meta   = [];
	$output = rrdtool_function_graph($route['id'], $rra_id, $data, '', $meta, $user_id);

	if (!is_string($output) || $output === '') {
		throw new RestApiError(500, 'Graph rendering failed', 'RRDtool did not return an image. See the Cacti log for details.');
	}

	/* RRDtool errors come back as a PNG even when SVG was requested */
	if (strncmp($output, "\x89PNG", 4) === 0) {
		$type = 'image/png';
	} elseif (preg_match('/^\s*(<\?xml|<svg)/', substr($output, 0, 256))) {
		$type = 'image/svg+xml';
	} else {
		$type = 'application/octet-stream';
	}

	restapi_send_raw($output, $type);
}

/**
 * Export the data series behind a graph.
 *
 * @param array<string,mixed> $route   Route.
 * @param int                 $user_id Caller.
 * @param array<string,string> $headers Rate limit headers.
 *
 * @return never
 *
 * @throws RestApiError
 */
function restapi_graph_data(array $route, int $user_id, array $headers): never {
	restapi_require_local_rrd();
	restapi_require_graph($route['id'], $user_id);

	[$start, $end, $rra_id] = restapi_graph_window($_GET, []);

	$meta  = [];
	$xport = rrdtool_function_xport($route['id'], $rra_id, ['graph_start' => $start, 'graph_end' => $end, 'export_csv' => true], $meta, $user_id);

	if (!is_array($xport) || !isset($xport['meta'])) {
		throw new RestApiError(500, 'Export failed', 'RRDtool did not return data. See the Cacti log for details.');
	}

	$columns = [];
	$legend  = (array) ($xport['meta']['legend'] ?? []);

	foreach ($legend as $col => $label) {
		$columns[] = ['name' => (string) $col, 'legend' => trim((string) $label)];
	}

	$rows      = [];
	$row_start = (int) ($xport['meta']['start'] ?? $start);
	$row_step  = (int) ($xport['meta']['step'] ?? 0);
	$j         = 0;

	foreach ((array) ($xport['data'] ?? []) as $values) {
		$row = ['timestamp' => isset($values['timestamp']) ? (int) $values['timestamp'] : $row_start + $j * $row_step];

		foreach ($columns as $column) {
			$value = $values[$column['name']] ?? null;

			$row[$column['name']] = (is_numeric($value) && is_finite((float) $value)) ? (float) $value : null;
		}

		$rows[] = $row;
		$j++;
	}

	restapi_send(200, [
		'data' => [
			'graph_id'       => $route['id'],
			'title'          => (string) ($xport['meta']['title_cache'] ?? ''),
			'vertical_label' => (string) ($xport['meta']['vertical_label'] ?? ''),
			'start'          => (int) ($xport['meta']['start'] ?? $start),
			'end'            => (int) ($xport['meta']['end'] ?? $end),
			'step'           => (int) ($xport['meta']['step'] ?? 0),
			'columns'        => $columns,
			'rows'           => $rows,
		],
	], $headers);
}

/**
 * Serve one request. Exits.
 *
 * @return never
 */
function restapi_api_main(): never {
	$state          = &restapi_request_state();
	$state['ip']    = (string) get_client_addr();
	$state['start'] = microtime(true);

	register_shutdown_function(function () {
		$state = restapi_request_state();

		try {
			restapi_usage_record(
				(int) $state['key_id'],
				(int) $state['user_id'],
				(string) $state['label'],
				(string) $state['ip'],
				(int) http_response_code(),
				restapi_response_bytes(),
				(int) round((microtime(true) - $state['start']) * 1000)
			);
		} catch (Throwable $e) {
			cacti_log('WARNING: RESTAPI usage accounting failed: ' . $e->getMessage(), false, 'RESTAPI');
		}
	});

	$headers = [];

	try {
		if (!api_plugin_is_enabled('restapi')) {
			throw new RestApiError(404, 'Not Found');
		}

		if (restapi_setting('restapi_enabled') != 'on') {
			throw new RestApiError(503, 'Service Unavailable', 'The REST API is disabled by the administrator');
		}

		if (!restapi_config_ready()) {
			throw new RestApiError(503, 'Service Unavailable', 'The REST API is not configured: plugins/restapi/config.php is missing or has no pepper');
		}

		if (restapi_setting('restapi_require_https') == 'on' && !restapi_request_is_https()) {
			throw new RestApiError(403, 'HTTPS Required', 'The REST API only accepts HTTPS requests');
		}

		$path = (string) ($_SERVER['PATH_INFO'] ?? '');

		if ($path === '' && isset($_GET['route']) && is_string($_GET['route'])) {
			$path = $_GET['route'];
		}

		unset($_GET['route']);

		$segments = array_values(array_filter(explode('/', $path), 'strlen'));

		if (!cacti_sizeof($segments) || $segments[0] !== RESTAPI_API_VERSION) {
			throw new RestApiError(404, 'Not Found', 'Use ' . restapi_base_url() . '/');
		}

		array_shift($segments);

		$state['label'] = '(auth)';

		if (restapi_authfail_blocked($state['ip'])) {
			throw new RestApiError(429, 'Too Many Requests', 'Too many failed authentication attempts from this address', [], ['Retry-After' => '300']);
		}

		$token = restapi_bearer_token();

		if ($token === '') {
			throw new RestApiError(401, 'Unauthorized', 'Send an API key as: Authorization: Bearer <key>', [], ['WWW-Authenticate' => 'Bearer realm="Cacti"']);
		}

		$auth = restapi_key_authenticate($token, $state['ip']);

		if (!is_array($auth)) {
			restapi_authfail_record($state['ip']);

			$detail = match ($auth) {
				'expired'       => 'The API key has expired',
				'revoked'       => 'The API key has been revoked',
				'cidr'          => 'The API key may not be used from this address',
				'user_disabled' => 'The account that owns this key is disabled',
				'blocked'       => 'API access for this account is blocked by the administrator',
				'no_realm'      => 'The account that owns this key does not have API Access',
				'unconfigured'  => 'The REST API is not configured',
				default         => 'Invalid API key',
			};

			throw new RestApiError(401, 'Unauthorized', $detail, [], ['WWW-Authenticate' => 'Bearer realm="Cacti", error="invalid_token"']);
		}

		$key     = $auth['key'];
		$user    = $auth['user'];
		$user_id = (int) $user['id'];

		$state['key_id']  = (int) $key['id'];
		$state['user_id'] = $user_id;

		restapi_key_touch($key, $state['ip'], $path);

		$route          = restapi_route($segments);
		$state['label'] = $route['label'];

		$rate    = restapi_rate_check($user_id, (float) $route['cost']);
		$headers = $rate['headers'];

		if (!$rate['allowed']) {
			throw new RestApiError(429, 'Too Many Requests', $rate['level'] === 'system' ? 'The API is busy; the system wide rate limit was reached' : 'Your rate limit was reached', ['limit' => $rate['level']], $headers);
		}

		if ($route['res'] !== null && !restapi_resource_allowed($route['res'], $user_id, (string) $key['scopes'])) {
			throw new RestApiError(404, 'Not Found', 'Unknown resource. See /v1/resources for the list.');
		}

		restapi_dispatch($route, $user, $key, $headers);
	} catch (RestApiError $e) {
		restapi_problem($e->status, $e->title, $e->getMessage() !== $e->title ? $e->getMessage() : '', $e->extra, array_merge($headers, $e->headers));
	} catch (Throwable $e) {
		cacti_log('ERROR: ' . get_class($e) . ': ' . $e->getMessage() . ' in ' . basename($e->getFile()) . ':' . $e->getLine(), false, 'RESTAPI');

		restapi_problem(500, 'Internal Server Error', 'The request could not be completed. See the Cacti log for details.', [], $headers);
	}
}

/**
 * Execute a resolved route. Exits.
 *
 * @param array<string,mixed>  $route   Route.
 * @param array<string,mixed>  $user    User row.
 * @param array<string,mixed>  $key     Key row.
 * @param array<string,string> $headers Rate limit headers.
 *
 * @return never
 *
 * @throws RestApiError
 */
function restapi_dispatch(array $route, array $user, array $key, array $headers): never {
	$user_id = (int) $user['id'];
	$scopes  = (string) $key['scopes'];
	$base    = restapi_base_url();

	switch ($route['type']) {
		case 'index':
			$list = [];

			foreach (restapi_user_resources($user_id, $scopes) as $res) {
				$list[] = ['name' => $res['name'], 'title' => $res['title'], 'plugin' => $res['plugin'] === '' ? null : $res['plugin'], 'href' => $base . '/' . $res['path']];
			}

			restapi_send(200, [
				'data' => [
					'api'           => RESTAPI_API_VERSION,
					'openapi'       => $base . '/openapi.json',
					'resources_doc' => $base . '/resources',
					'resources'     => $list,
				],
			], $headers);
		case 'me':
			$user_limits   = restapi_user_limits($user_id);
			$system_limits = restapi_system_limits();

			restapi_send(200, [
				'data' => [
					'user' => [
						'id'        => $user_id,
						'username'  => $user['username'],
						'full_name' => $user['full_name'],
					],
					'key' => [
						'id'      => (int) $key['id'],
						'name'    => $key['name'],
						'prefix'  => 'cacti_' . $key['prefix'],
						'scopes'  => $scopes === '*' ? ['*'] : explode(',', $scopes),
						'expires' => empty($key['expires']) ? null : date('c', strtotime($key['expires'])),
						'status'  => restapi_key_status($key),
					],
					'rate_limits' => [
						'user'   => ['requests_per_minute' => $user_limits['rpm'], 'burst' => $user_limits['burst'], 'override' => $user_limits['override']],
						'system' => ['requests_per_minute' => $system_limits['rpm'], 'burst' => $system_limits['burst']],
					],
					'resources' => array_values(array_map(function ($res) {
						return '/' . $res['path'];
					}, restapi_user_resources($user_id, $scopes))),
				],
			], $headers);
		case 'version':
			$info = plugin_restapi_version();

			restapi_send(200, [
				'data' => [
					'api'    => RESTAPI_API_VERSION,
					'plugin' => $info['version'] ?? '',
					'cacti'  => CACTI_VERSION,
				],
			], $headers);
		case 'health':
			$data = [
				'status'   => 'ok',
				'time'     => date('c'),
				'database' => db_fetch_cell('SELECT 1') == 1 ? 'ok' : 'error',
			];

			if (restapi_user_has_realm($user_id, ['pollers.php'])) {
				$last = db_fetch_cell('SELECT MAX(last_update) FROM poller');

				$data['poller'] = [
					'last_update' => (empty($last) || strpos((string) $last, '0000-00-00') === 0) ? null : date('c', strtotime($last)),
					'stats'       => (string) read_config_option('stats_poller'),
				];
			}

			restapi_send(200, ['data' => $data], $headers);
		case 'openapi':
			restapi_send(200, restapi_openapi_spec($user_id, $scopes), $headers);
		case 'resources':
			restapi_send(200, ['data' => restapi_column_reference($user_id, $scopes)], $headers);
		case 'resource-one':
			foreach (restapi_column_reference($user_id, $scopes) as $entry) {
				if ($entry['path'] === '/' . $route['child'] || $entry['name'] === $route['child']) {
					restapi_send(200, ['data' => $entry], $headers);
				}
			}

			throw new RestApiError(404, 'Not Found', 'Unknown resource');
		case 'list':
			$result = restapi_run_query($route['res'], $user_id, $_GET);
			$query  = $result['query'];

			restapi_send(200, [
				'data'  => $result['data'],
				'meta'  => [
					'total'    => $result['total'],
					'page'     => $query['page'],
					'per_page' => $query['per_page'],
					'pages'    => max(1, (int) ceil($result['total'] / $query['per_page'])),
				],
				'links' => restapi_page_links($route['res']['path'], $_GET, $query['page'], $query['per_page'], $result['total']),
			], $headers);
		case 'item':
			$result = restapi_run_query($route['res'], $user_id, $_GET, [['id', 'eq', [$route['id']]]], true);

			restapi_send(200, ['data' => $result['data']], $headers);
		case 'child':
			$rel       = $route['res']['children'][$route['child']];
			$child_res = restapi_resource($rel['resource'], $route['res']['plugin']);

			if ($child_res === null || !restapi_resource_allowed($child_res, $user_id, $scopes)) {
				throw new RestApiError(404, 'Not Found', 'Unknown resource');
			}

			/* the parent must be visible before its children are listed */
			restapi_run_query($route['res'], $user_id, ['fields' => 'id'], [['id', 'eq', [$route['id']]]], true);

			$result = restapi_run_query($child_res, $user_id, $_GET, [[$rel['field'], 'eq', [$route['id']]]]);
			$query  = $result['query'];

			restapi_send(200, [
				'data'  => $result['data'],
				'meta'  => [
					'total'    => $result['total'],
					'page'     => $query['page'],
					'per_page' => $query['per_page'],
					'pages'    => max(1, (int) ceil($result['total'] / $query['per_page'])),
				],
				'links' => restapi_page_links($route['res']['path'] . '/' . $route['id'] . '/' . $route['child'], $_GET, $query['page'], $query['per_page'], $result['total']),
			], $headers);
		case 'graph-image':
			restapi_graph_image($route, $user_id);
		case 'graph-data':
			restapi_graph_data($route, $user_id, $headers);
	}

	throw new RestApiError(404, 'Not Found');
}
