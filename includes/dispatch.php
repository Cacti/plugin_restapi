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
 * Send a JSON body with ETag support. Exits.
 *
 * @param int                  $status     HTTP status.
 * @param mixed                $data       Body data.
 * @param array<string,string> $headers    Extra headers.
 * @param string               $type       Content type.
 * @param bool                 $json_names Write member names as JSON names; false for documents with their own names (openapi.json).
 *
 * @return never
 */
function restapi_send(int $status, mixed $data, array $headers = [], string $type = 'application/json', bool $json_names = true): never {
	$body = restapi_response_body($data, $json_names);
	$etag = '"' . sha1($body) . '"';

	restapi_common_headers();

	foreach ($headers as $name => $value) {
		header($name . ': ' . $value);
	}

	header('Cache-Control: private, no-cache');
	header('Vary: Authorization, Origin');

	if ($status === 200) {
		header('ETag: ' . $etag);

		$match = $_SERVER['HTTP_IF_NONE_MATCH'] ?? '';

		// Request headers in $_SERVER are always strings.
		/** @var string $match */
		if ($match !== '' && in_array($etag, array_map('trim', explode(',', $match)), true)) {
			http_response_code(304);
			restapi_response_bytes(0);

			exit;
		}
	}

	http_response_code($status);
	header('Content-Type: ' . $type . '; charset=utf-8');
	header('Content-Length: ' . strlen($body));

	restapi_response_bytes(strlen($body));

	if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
		print $body;
	}

	exit;
}

/**
 * Send raw bytes (images, CSV). Exits.
 *
 * @param string $content Body.
 * @param string $type    Content type.
 *
 * @return never
 */
function restapi_send_raw(string $content, string $type): never {
	restapi_common_headers();

	header('Content-Type: ' . $type);
	header('Cache-Control: private, max-age=60');
	header('Content-Length: ' . strlen($content));

	http_response_code(200);
	restapi_response_bytes(strlen($content));

	if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
		print $content;
	}

	exit;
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
		throw new RestApiError(501, 'RENDERING_UNAVAILABLE', 'Graph rendering is only available on the main Cacti server');
	}

	include_once($config['library_path'] . '/rrd.php');
}

/**
 * Render a graph image: GET /graphs/{id}:render.
 *
 * @param RestapiRoute $route   Route.
 * @param int          $user_id Caller.
 *
 * @return never
 *
 * @throws RestApiError
 */
function restapi_graph_image(array $route, int $user_id): never {
	restapi_require_local_rrd();
	restapi_require_graph((int) $route['id'], $user_id);

	[$start, $end, $rra_id] = restapi_graph_window($_GET, $user_id, ['format', 'width', 'height', 'legend']);

	$format = strtolower(restapi_str($_GET['format'] ?? 'png'));

	if (!in_array($format, ['png', 'svg'], true)) {
		throw new RestApiError(400, 'INVALID_FORMAT', 'format must be png or svg', field: 'format');
	}

	$data = [
		'graph_start'  => $start,
		'graph_end'    => $end,
		'image_format' => $format === 'svg' ? 'svg+xml' : 'png',
	];

	foreach (['width' => [50, 3000], 'height' => [30, 3000]] as $param => [$min, $max]) {
		if (isset($_GET[$param]) && $_GET[$param] !== '') {
			if (!ctype_digit(restapi_str($_GET[$param])) || restapi_int($_GET[$param]) < $min || restapi_int($_GET[$param]) > $max) {
				throw new RestApiError(400, 'VALUE_OUT_OF_RANGE', $param . ' must be between ' . $min . ' and ' . $max, ['min' => $min, 'max' => $max], field: $param);
			}

			$data['graph_' . $param] = restapi_int($_GET[$param]);
		}
	}

	if (isset($_GET['legend']) && filter_var($_GET['legend'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === false) {
		$data['graph_nolegend'] = true;
	}

	$meta   = [];
	$output = rrdtool_function_graph((int) $route['id'], $rra_id, $data, '', $meta, $user_id);

	if (!is_string($output) || $output === '') {
		throw new RestApiError(500, 'RENDER_FAILED', 'RRDtool did not return an image. See the Cacti log for details.');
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
 * Cacti's graph_xport.php produces: GET /graphs/{id}:export.
 *
 * @param RestapiRoute         $route   Route.
 * @param int                  $user_id Caller.
 * @param array<string,string> $headers Rate limit headers.
 *
 * @return never
 *
 * @throws RestApiError
 */
function restapi_graph_data(array $route, int $user_id, array $headers): never {
	restapi_require_local_rrd();
	restapi_require_graph((int) $route['id'], $user_id);

	[$start, $end, $rra_id, $span] = restapi_graph_window($_GET, $user_id, ['columns', 'format']);

	$format = strtolower(restapi_str($_GET['format'] ?? 'json'));

	if (!in_array($format, ['json', 'csv'], true)) {
		throw new RestApiError(400, 'INVALID_FORMAT', 'format must be json or csv', field: 'format');
	}

	$columns = restapi_graph_export_columns((int) $route['id']);
	$wanted  = restapi_export_selection($_GET['columns'] ?? null, $columns);

	$xmeta = [];
	$xport = rrdtool_function_xport((int) $route['id'], $rra_id ?? 0, ['graph_start' => $start, 'graph_end' => $end, 'export_csv' => true], $xmeta, $user_id);

	if (!is_array($xport) || !isset($xport['meta'])) {
		throw new RestApiError(500, 'EXPORT_FAILED', 'RRDtool did not return data. The RRD files of this graph may not exist yet; see the Cacti log.');
	}

	/** @var RestapiXport $xport */
	/** @var array<string,array<int,array<string,scalar|null>>> $xmeta */
	$doc = restapi_export_document($xport, $xmeta, $columns, $wanted, $span);

	if ($format === 'csv') {
		$name = preg_replace('/[^A-Za-z0-9._ -]/', '', $doc['title']) ?: 'graph_export';

		header('Content-Disposition: attachment; filename="' . $name . '.csv"');

		foreach ($headers as $header => $value) {
			header($header . ': ' . $value);
		}

		restapi_send_raw(restapi_export_csv($doc), 'text/csv; charset=utf-8');
	}

	restapi_send(200, $doc, $headers);
}

/**
 * Send a google.rpc.Status error response. Exits.
 *
 * @param RestApiError         $e       Error.
 * @param array<string,string> $headers Extra headers (rate limit headers).
 *
 * @return never
 */
function restapi_send_error(RestApiError $e, array $headers = []): never {
	restapi_send($e->status, restapi_error_body($e), array_merge($headers, $e->headers));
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

	// CORS headers go on every response, errors included, so a web page can read them
	$preflight = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS';

	foreach (restapi_cors_headers(restapi_str($_SERVER['HTTP_ORIGIN'] ?? ''), restapi_setting('restapi_cors_origins'), $preflight) as $name => $value) {
		header($name . ': ' . $value);
	}

	if ($preflight) {
		$state['label'] = '(preflight)';

		header('Allow: GET, HEAD, OPTIONS');
		http_response_code(204);

		exit;
	}

	try {
		if (!api_plugin_is_enabled('restapi')) {
			throw new RestApiError(404, 'NOT_FOUND', 'Not Found');
		}

		if (restapi_setting('restapi_enabled') != 'on') {
			throw new RestApiError(503, 'API_DISABLED', 'The REST API is disabled by the administrator');
		}

		if (!restapi_config_ready()) {
			throw new RestApiError(503, 'API_NOT_CONFIGURED', 'The REST API is not configured: plugins/restapi/config.php is missing or has no pepper');
		}

		if (restapi_setting('restapi_require_https') == 'on' && !restapi_request_is_https()) {
			throw new RestApiError(403, 'HTTPS_REQUIRED', 'The REST API only accepts HTTPS requests');
		}

		$path = restapi_str($_SERVER['PATH_INFO'] ?? '');

		if ($path !== '') {
			restapi_detect_request_base($path);
		}

		if ($path === '' && isset($_GET['route']) && is_string($_GET['route'])) {
			$path = $_GET['route'];
		}

		unset($_GET['route']);

		$_GET = restapi_normalize_params($_GET);

		$segments = array_values(array_filter(explode('/', $path), 'restapi_is_nonempty_string'));

		if (!cacti_sizeof($segments) || $segments[0] !== RESTAPI_API_VERSION) {
			throw new RestApiError(404, 'UNKNOWN_API_VERSION', 'Use ' . restapi_base_url() . '/', ['version' => RESTAPI_API_VERSION]);
		}

		array_shift($segments);

		$state['label'] = '(auth)';

		if (restapi_authfail_blocked($state['ip'])) {
			throw new RestApiError(429, 'AUTH_FAILURES_EXCEEDED', 'Too many failed authentication attempts from this address', [], ['Retry-After' => '300']);
		}

		$token = restapi_bearer_token();

		if ($token === '') {
			throw new RestApiError(401, 'API_KEY_MISSING', 'Send an API key as: Authorization: Bearer <key>', [], ['WWW-Authenticate' => 'Bearer realm="Cacti"']);
		}

		$auth = restapi_key_authenticate($token, $state['ip']);

		if (!is_array($auth)) {
			restapi_authfail_record($state['ip']);

			throw restapi_auth_error($auth);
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
			throw new RestApiError(429, 'RATE_LIMIT_EXCEEDED', $rate['level'] === 'system' ? 'The API is busy; the system wide rate limit was reached' : 'Your rate limit was reached', ['limit' => $rate['level']], $headers);
		}

		if ($route['res'] !== null && (!restapi_resource_allowed($route['res'], $user_id, (string) $key['scopes']) || (isset($route['parent']) && !restapi_resource_allowed($route['parent']['res'], $user_id, (string) $key['scopes'])))) {
			throw new RestApiError(404, 'UNKNOWN_COLLECTION', 'Unknown collection. See /v1/resources for the list.');
		}

		if (isset($route['parent']) && $route['res'] !== null) {
			restapi_require_child($route, $user_id);
		}

		restapi_dispatch($route, $user, $key, $headers);
	} catch (RestApiError $e) {
		restapi_send_error($e, $headers);
	} catch (Throwable $e) {
		cacti_log('ERROR: ' . get_class($e) . ': ' . $e->getMessage() . ' in ' . basename($e->getFile()) . ':' . $e->getLine(), false, 'RESTAPI');

		restapi_send_error(new RestApiError(500, 'INTERNAL_ERROR', 'The request could not be completed. See the Cacti log for details.'), $headers);
	}
}

/**
 * Execute a resolved route. Exits.
 *
 * @param RestapiRoute         $route   Route.
 * @param RestapiRow           $user    User row.
 * @param RestapiRow           $key     Key row.
 * @param array<string,string> $headers Rate limit headers.
 *
 * @return never
 *
 * @throws RestApiError
 */
function restapi_dispatch(array $route, array $user, array $key, array $headers): never {
	$user_id   = (int) $user['id'];
	$scopes    = (string) $key['scopes'];
	$base      = restapi_base_url();
	$route_res = $route['res'];

	switch ($route['type']) {
		case 'index':
			$list = [];

			foreach (restapi_user_resources($user_id, $scopes) as $res) {
				$list[] = ['name' => $res['path'], 'title' => $res['title'], 'plugin' => $res['plugin'] === '' ? null : $res['plugin'], 'href' => $base . '/' . $res['path']];
			}

			restapi_send(200, [
				'api'           => RESTAPI_API_VERSION,
				'openapi'       => $base . '/openapi.json',
				'proto'         => $base . '/restapi.proto',
				'resources_doc' => $base . '/resources',
				'resources'     => $list,
			], $headers);
		case 'me':
			$user_limits   = restapi_user_limits($user_id);
			$system_limits = restapi_system_limits();

			restapi_send(200, [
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
					'expires' => empty($key['expires']) ? null : date('c', (int) strtotime((string) $key['expires'])),
					'status'  => restapi_key_status($key),
				],
				'rate_limits' => [
					'user'   => ['requests_per_minute' => $user_limits['rpm'], 'burst' => $user_limits['burst'], 'override' => $user_limits['override']],
					'system' => ['requests_per_minute' => $system_limits['rpm'], 'burst' => $system_limits['burst']],
				],
				'resources' => array_values(array_map(function (array $res): string {
					return $res['path'];
				}, restapi_user_resources($user_id, $scopes))),
			], $headers);
		case 'version':
			$info = plugin_restapi_version();

			restapi_send(200, [
				'api'    => RESTAPI_API_VERSION,
				'plugin' => $info['version'] ?? '',
				'cacti'  => CACTI_VERSION,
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

			restapi_send(200, $data, $headers);
		case 'openapi':
			restapi_send(200, restapi_openapi_spec($user_id, $scopes), $headers, 'application/json', false);
		case 'proto':
			restapi_send_raw(restapi_proto_spec($user_id, $scopes), 'text/plain; charset=utf-8');
		case 'resources':
			restapi_send(200, ['resources' => restapi_column_reference($user_id, $scopes)], $headers);
		case 'resource-one':
			foreach (restapi_column_reference($user_id, $scopes) as $entry) {
				if ($entry['path'] === '/' . $route['child'] || $entry['name'] === $route['child']) {
					restapi_send(200, $entry, $headers);
				}
			}

			throw new RestApiError(404, 'UNKNOWN_COLLECTION', 'Unknown collection. See /v1/resources for the list.');
		case 'list':
			if ($route_res !== null) {
				restapi_send(200, restapi_list_response($route_res, restapi_run_query($route_res, $user_id, $_GET, [], false, $route_res['path'])), $headers);
			}

			break;
		case 'item':
			if ($route_res !== null) {
				$result = restapi_run_query($route_res, $user_id, $_GET, [['id', 'eq', [$route['id']]]], true);

				restapi_send(200, $result['data'], $headers);
			}

			break;
		case 'child':
			if ($route_res === null) {
				break;
			}

			$rel       = $route_res['children'][$route['child']];
			$child_res = restapi_resource($rel['resource'], $route_res['plugin']);

			if ($child_res === null || !restapi_resource_allowed($child_res, $user_id, $scopes)) {
				throw new RestApiError(404, 'UNKNOWN_COLLECTION', 'Unknown collection. See /v1/resources for the list.');
			}

			// the parent must be visible before its children are listed
			restapi_run_query($route_res, $user_id, ['read_mask' => 'id'], [['id', 'eq', [$route['id']]]], true);

			$parent = $route_res['path'] . '/' . $route['id'] . '/' . $route['child'];
			$result = restapi_run_query($child_res, $user_id, $_GET, [[$rel['field'], 'eq', [$route['id']]]], false, $parent);

			restapi_send(200, restapi_list_response($child_res, $result), $headers);
		case 'graph-render':
			restapi_graph_image($route, $user_id);
		case 'graph-export':
			restapi_graph_data($route, $user_id, $headers);
		case 'graph-columns':
			restapi_require_graph((int) $route['id'], $user_id);

			restapi_send(200, [
				'graph'   => 'graphs/' . $route['id'],
				'columns' => restapi_graph_export_columns((int) $route['id']),
			], $headers);
		case 'template-columns':
			if ($route_res === null) {
				break;
			}

			restapi_run_query($route_res, $user_id, ['read_mask' => 'id'], [['id', 'eq', [$route['id']]]], true);

			restapi_send(200, [
				'graph_template' => 'graphTemplates/' . $route['id'],
				'note'           => 'Every graph created from this template exports these columns (col1, col2, ...) in this order. Legend variables such as |host_description| or |query_ifName| are filled in per graph; use /graphs/{id}:listColumns for the exact legends of one graph.',
				'columns'        => restapi_template_export_columns((int) $route['id']),
			], $headers);
		case 'timespans':
			$list = [];

			foreach (restapi_timespans() as $span) {
				[$start, $end] = restapi_timespan_window($span['id'], 'poller', $user_id);

				$list[] = $span + ['start' => $start, 'end' => $end, 'start_date' => date('Y-m-d H:i:s', $start), 'end_date' => date('Y-m-d H:i:s', $end)];
			}

			restapi_send(200, ['timespans' => $list], $headers);
	}

	throw new RestApiError(404, 'UNKNOWN_PATH', 'Unknown path');
}
