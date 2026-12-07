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
 * Request handlers. Each one ends the request with exit (return type never),
 * so they are kept apart from the routing helpers in router.php, which are
 * unit tested. They run inside a live Cacti and are exercised by the HTTP
 * checks of the CI integration job.
 */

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

	[$start, $end, $rra_id] = restapi_graph_window($_GET, $user_id, ['format', 'width', 'height', 'legend']);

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

	// RRDtool errors come back as a PNG even when SVG was requested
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
 * Export the data series behind a graph, as JSON or as the same CSV that
 * Cacti's graph_xport.php produces.
 *
 * @param array<string,mixed>  $route   Route.
 * @param int                  $user_id Caller.
 * @param array<string,string> $headers Rate limit headers.
 *
 * @return never
 *
 * @throws RestApiError
 */
function restapi_graph_data(array $route, int $user_id, array $headers): never {
	restapi_require_local_rrd();
	restapi_require_graph($route['id'], $user_id);

	[$start, $end, $rra_id, $span] = restapi_graph_window($_GET, $user_id, ['columns', 'format']);

	$format = strtolower((string) ($_GET['format'] ?? 'json'));

	if (!in_array($format, ['json', 'csv'], true)) {
		throw new RestApiError(400, 'Invalid format', 'format must be json or csv');
	}

	$columns = restapi_graph_export_columns($route['id']);
	$wanted  = restapi_export_selection($_GET['columns'] ?? null, $columns);

	$xmeta = [];
	$xport = rrdtool_function_xport($route['id'], $rra_id ?? 0, ['graph_start' => $start, 'graph_end' => $end, 'export_csv' => true], $xmeta, $user_id);

	if (!is_array($xport) || !isset($xport['meta'])) {
		throw new RestApiError(500, 'Export failed', 'RRDtool did not return data. The RRD files of this graph may not exist yet; see the Cacti log.');
	}

	$doc = restapi_export_document($xport, $xmeta, $columns, $wanted, $span);

	if ($format === 'csv') {
		$name = preg_replace('/[^A-Za-z0-9._ -]/', '', $doc['title']) ?: 'graph_export';

		header('Content-Disposition: attachment; filename="' . $name . '.csv"');

		foreach ($headers as $header => $value) {
			header($header . ': ' . $value);
		}

		restapi_send_raw(restapi_export_csv($doc), 'text/csv; charset=utf-8');
	}

	restapi_send(200, ['data' => $doc], $headers);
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

	register_shutdown_function(function (): void {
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

		if ($path !== '') {
			restapi_detect_request_base($path);
		}

		if ($path === '' && isset($_GET['route']) && is_string($_GET['route'])) {
			$path = $_GET['route'];
		}

		unset($_GET['route']);

		$segments = array_values(array_filter(explode('/', $path), 'restapi_is_nonempty_string'));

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
					'resources' => array_values(array_map(function (array $res): string {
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
					'last_update' => (empty($last) || strpos((string) $last, '0000-00-00') === 0) ? null : date('c', (int) strtotime((string) $last)),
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

			// the parent must be visible before its children are listed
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
		case 'graph-columns':
			restapi_require_graph($route['id'], $user_id);

			restapi_send(200, ['data' => [
				'graph_id' => $route['id'],
				'columns'  => restapi_graph_export_columns($route['id']),
			]], $headers);
		case 'template-columns':
			restapi_run_query($route['res'], $user_id, ['fields' => 'id'], [['id', 'eq', [$route['id']]]], true);

			restapi_send(200, ['data' => [
				'graph_template_id' => $route['id'],
				'note'              => 'Every graph created from this template exports these columns (col1, col2, ...) in this order. Legend variables such as |host_description| or |query_ifName| are filled in per graph; use /graphs/{id}/columns for the exact legends of one graph.',
				'columns'           => restapi_template_export_columns($route['id']),
			]], $headers);
		case 'timespans':
			$list = [];

			foreach (restapi_timespans() as $span) {
				[$start, $end] = restapi_timespan_window($span['id'], 'poller', $user_id);

				$list[] = $span + ['start' => $start, 'end' => $end, 'start_date' => date('Y-m-d H:i:s', $start), 'end_date' => date('Y-m-d H:i:s', $end)];
			}

			restapi_send(200, ['data' => $list], $headers);
	}

	throw new RestApiError(404, 'Not Found');
}
