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
 * @param int                  $status      HTTP status.
 * @param mixed                $data        Body data.
 * @param array<string,string> $headers     Extra headers.
 * @param string               $type        Content type.
 * @param bool                 $json_names  Write member names as JSON names; false for documents with their own names (openapi.json).
 * @param bool                 $conditional Answer a matching If-None-Match with 304; false when the ETag does not change with every member of the body.
 *
 * @return never
 */
function restapi_send(int $status, mixed $data, array $headers = [], string $type = 'application/json', bool $json_names = true, bool $conditional = true): never {
	$body = restapi_response_body($data, $json_names);
	$etag = isset($headers['ETag']) ? $headers['ETag'] : '"' . sha1($body) . '"';

	unset($headers['ETag']);

	// a change made with a retry key keeps its answer for the retries
	$state = restapi_request_state();

	if ($state['request_id'] !== '') {
		restapi_request_finish($state['key_id'], $state['request_id'], $status, $body, $state['committed']);
	}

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
		if ($conditional && $match !== '' && in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true) && in_array($etag, array_map('trim', explode(',', $match)), true)) {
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
 * @param string $cache   Cache policy.
 *
 * @return never
 */
function restapi_send_raw(string $content, string $type, string $cache = 'private, max-age=60'): never {
	restapi_common_headers();

	header('Content-Type: ' . $type);
	header('Cache-Control: ' . $cache);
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
 * The export of one graph as a document. The caller has checked that the
 * graph is visible and that this host has the RRD files.
 *
 * @param int                                                      $graph_id Graph.
 * @param int                                                      $user_id  Caller.
 * @param array{0:int,1:int,2:int|null,3:array<string,mixed>|null} $window   Time window from restapi_graph_window().
 * @param mixed                                                    $columns  Export columns asked for, null for all.
 *
 * @return RestapiExportDoc
 *
 * @throws RestApiError
 */
function restapi_graph_document(int $graph_id, int $user_id, array $window, mixed $columns): array {
	[$start, $end, $rra_id, $span] = $window;

	$available = restapi_graph_export_columns($graph_id);
	$wanted    = restapi_export_selection($columns, $available);

	$xmeta = [];
	$xport = rrdtool_function_xport($graph_id, $rra_id ?? 0, ['graph_start' => $start, 'graph_end' => $end, 'export_csv' => true], $xmeta, $user_id);

	if (!is_array($xport) || !isset($xport['meta'])) {
		throw new RestApiError(500, 'EXPORT_FAILED', 'RRDtool did not return data. The RRD files of this graph may not exist yet; see the Cacti log.');
	}

	/** @var RestapiXport $xport */
	/** @var array<string,array<int,array<string,scalar|null>>> $xmeta */
	return restapi_export_document($xport, $xmeta, $available, $wanted, $span);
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

	$window = restapi_graph_window($_GET, $user_id, ['columns', 'format']);

	$format = strtolower(restapi_str($_GET['format'] ?? 'json'));

	if (!in_array($format, ['json', 'csv'], true)) {
		throw new RestApiError(400, 'INVALID_FORMAT', 'format must be json or csv', field: 'format');
	}

	$doc = restapi_graph_document((int) $route['id'], $user_id, $window, $_GET['columns'] ?? null);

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
			restapi_request_abandoned();
		} catch (Throwable $e) {
			cacti_log('WARNING: RESTAPI could not release a retry key: ' . $e->getMessage(), false, 'RESTAPI');
		}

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

		header('Allow: GET, HEAD, POST, PATCH, DELETE, OPTIONS');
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
			// only guesses count: a client that still uses an old key would block every other client at its address
			if ($auth === 'malformed' || $auth === 'invalid') {
				restapi_authfail_record($state['ip']);
			}

			throw restapi_auth_error($auth);
		}

		$key     = $auth['key'];
		$user    = $auth['user'];
		$user_id = (int) $user['id'];

		$state['key_id']  = (int) $key['id'];
		$state['user_id'] = $user_id;

		restapi_key_touch($key, $state['ip'], $path);

		// operations return the resource they acted on only as this caller may read it now
		restapi_operation_viewer($user_id, (string) $key['scopes']);

		$route          = restapi_route($segments, restapi_str($_SERVER['REQUEST_METHOD'] ?? 'GET'));
		$state['label'] = $route['label'];

		$cost    = restapi_batch_cost($route);
		$refusal = restapi_batch_refusal($route, $user_id, $cost);

		// a refused batch still costs one of its items
		$rate    = restapi_rate_check($user_id, $refusal === null ? $cost : (float) $route['cost']);
		$headers = $rate['headers'];

		if (!$rate['allowed']) {
			throw new RestApiError(429, 'RATE_LIMIT_EXCEEDED', $rate['level'] === 'system' ? 'The API is busy; the system wide rate limit was reached' : 'Your rate limit was reached', ['limit' => $rate['level']], $headers);
		}

		if ($refusal !== null) {
			throw $refusal;
		}

		if ($route['res'] !== null && (!restapi_resource_allowed($route['res'], $user_id, (string) $key['scopes']) || (isset($route['parent']) && !restapi_resource_allowed($route['parent']['res'], $user_id, (string) $key['scopes'])))) {
			throw new RestApiError(404, 'UNKNOWN_COLLECTION', 'Unknown collection. See /v1/resources for the list.');
		}

		$writing = in_array($route['type'], ['create', 'update', 'delete', 'write-method', 'batch-create', 'batch-update', 'batch-delete'], true);

		// a change must find the object it changes, even a device the user hides once disabled, through its parent too
		if ($writing) {
			restapi_acl_hide_disabled(false);
		}

		// a change checks its parent after its retry key and under its lock, so a retried Delete is replayed rather than 404
		if (isset($route['parent']) && $route['res'] !== null && $route['type'] !== 'create' && !$writing) {
			restapi_require_child($route, $user_id);
		}

		if ($writing) {
			restapi_write_dispatch($route, $user, $key, $headers);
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
		case 'insight':
			$tool = restapi_insights($user_id, $scopes)[RESTAPI_INSIGHTS[$route['child']]] ?? null;

			if ($tool === null) {
				throw new RestApiError(404, 'UNKNOWN_PATH', 'Monitoring operation unavailable');
			}

			if (str_starts_with($route['child'], 'graphs/')) {
				restapi_require_local_rrd();
				restapi_require_graph((int) $route['id'], $user_id);
			}

			restapi_send(200, restapi_insight_run($route, $tool, $_GET), $headers, 'application/json', false);
		case 'metrics':
			if ($scopes !== '*' || !restapi_user_is_admin($user_id) || !restapi_user_has_realm($user_id, 'host.php')) {
				throw new RestApiError(403, 'PERMISSION_DENIED', 'Metrics require an unrestricted key, API administration and device access');
			}

			foreach ($headers as $name => $value) {
				header($name . ': ' . $value);
			}

			restapi_send_raw(restapi_metrics($user_id), 'text/plain; version=0.0.4; charset=utf-8', 'private, no-store');
		case 'sync':
			if ($route_res === null || array_diff(array_keys($_GET), ['pretty'])) {
				throw new RestApiError(400, 'UNKNOWN_PARAMETER', 'Send inventory cursors in the request body');
			}

			restapi_send(200, restapi_inventory_sync($route_res, $user_id, restapi_request_body()), $headers);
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
				$data = restapi_item_document($route_res, $route['id'], $user_id, $_GET);

				// a resource that can be changed carries its etag (AIP-154); without a read mask it is also the ETag header, for If-Match
				if (isset($data['etag']) && !isset($_GET['read_mask'])) {
					$headers['ETag'] = '"' . restapi_str($data['etag']) . '"';
				}

				// the edit guard leaves out members that change on their own, so it cannot tell the client its copy is current
				restapi_send(200, $data, $headers, 'application/json', true, !isset($data['etag']) || !cacti_sizeof(restapi_write_definition($route_res)['etag_ignore'] ?? []));
			}

			break;
		case 'batch-get':
			if ($route_res !== null) {
				restapi_send(200, restapi_batch_get($route_res, $user_id, $_GET), $headers);
			}

			break;
		case 'batch-export':
			if ($route_res !== null) {
				restapi_send(200, restapi_batch_export($route_res, $user_id, $_GET), $headers);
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

/**
 * One object as a Get returns it, with its etag when it can be changed.
 *
 * @param RestapiResource     $res     Resource.
 * @param int|string          $id      Id.
 * @param int                 $user_id Caller.
 * @param array<string,mixed> $params  Query parameters.
 *
 * @return array<string,mixed>
 *
 * @throws RestApiError
 */
function restapi_item_document(array $res, int|string $id, int $user_id, array $params): array {
	$data  = restapi_run_query($res, $user_id, $params, [['id', 'eq', [$id]]], true)['data'];
	$data  = is_array($data) ? $data : [];
	$write = restapi_write_definition($res);

	if ($write !== null && empty($res['row_format'])) {
		$full         = isset($params['read_mask']) ? restapi_run_query($res, $user_id, [], [['id', 'eq', [$id]]], true)['data'] : $data;
		$data['etag'] = restapi_write_etag($write, $id, is_array($full) ? $full : []);
	}

	return $data;
}

/**
 * Read and decode the request body.
 *
 * @return array<string,mixed>
 *
 * @throws RestApiError
 */
function restapi_request_body(): array {
	$raw = file_get_contents('php://input', false, null, 0, RESTAPI_WRITE_MAX_BODY + 1);

	return restapi_write_parse_body($raw === false ? '' : $raw, restapi_str($_SERVER['CONTENT_TYPE'] ?? ($_SERVER['HTTP_CONTENT_TYPE'] ?? '')));
}

/**
 * Query parameters a change accepts besides the retry key and pretty.
 *
 * @param string       $type  Route type.
 * @param RestapiWrite $write Write definition.
 *
 * @return array<string>
 */
function restapi_write_params(string $type, array $write): array {
	return match ($type) {
		'update' => ['update_mask'],
		'delete' => array_merge(['etag'], $write['delete_params'] ?? []),
		default  => [],
	};
}

/**
 * The function that makes a Create, Update or Delete of a collection.
 *
 * @param RestapiWrite $write  Write definition.
 * @param string       $action create, update or delete.
 *
 * @return callable-string
 *
 * @throws RestApiError
 */
function restapi_write_handler(array $write, string $action): string {
	$handler = match ($action) {
		'create' => $write['create'] ?? null,
		'update' => $write['update'] ?? null,
		default  => $write['delete'] ?? null,
	};

	if ($handler === null) {
		throw new RestApiError(500, 'INTERNAL_ERROR', 'The collection has no ' . $action . ' handler');
	}

	return $handler;
}

/**
 * Make a change: Create, Update, Delete or a custom method. The caller
 * must hold REST API Edit and the Cacti permission for the object; the
 * object must be visible to them; an etag or If-Match guards against
 * changing something that changed meanwhile; a retry key makes a repeat
 * of the same request return the first answer. Exits.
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
function restapi_write_dispatch(array $route, array $user, array $key, array $headers): never {
	$res = $route['res'];

	if ($res === null) {
		throw new RestApiError(404, 'UNKNOWN_PATH', 'Unknown path');
	}

	$route['res'] = $res;

	$write   = restapi_write_definition($res) ?? ['fields' => []];
	$user_id = (int) $user['id'];
	$key_id  = (int) $key['id'];
	$type    = $route['type'];
	$batch   = str_starts_with($type, 'batch-');
	$ctx     = ['user_id' => $user_id, 'key_id' => $key_id, 'scopes' => (string) $key['scopes'], 'allowed_cidrs' => (string) $key['allowed_cidrs'], 'expires' => $key['expires'] ?? null, 'grace_until' => $key['grace_until'] ?? null, 'username' => (string) $user['username']];

	restapi_write_allowed($write, $user_id);

	// a change must find the object it changes, even a device the user hides once disabled
	restapi_acl_hide_disabled(false);

	$allowed = array_merge(['request_id', 'pretty'], restapi_write_params($type, $write));

	if (in_array($type, ['create', 'update'], true) && in_array($res['path'], ['devices', 'sites'], true)) {
		$allowed[] = 'validate_only';

		if (array_key_exists('validate_only', $_GET) && !in_array($_GET['validate_only'], ['true', 'false'], true)) {
			throw new RestApiError(400, 'INVALID_VALUE', 'validateOnly must be true or false', field: 'validateOnly');
		}
	}

	foreach (array_keys($_GET) as $param) {
		if (!in_array($param, $allowed, true)) {
			$names = restapi_json_names($allowed);

			throw new RestApiError(400, 'UNKNOWN_PARAMETER', 'Unknown query parameter "' . substr(restapi_json_name((string) $param), 0, 64) . '". Allowed: ' . implode(', ', $names), ['allowed' => $names], [], (string) $param);
		}
	}

	$body = restapi_request_body();

	// Cacti functions record who made a change from the session
	$_SESSION['sess_user_id'] = $user_id;

	// a custom method's whole request message is its body, retry key included
	$body_request_ids = $type === 'write-method' || $batch ? restapi_request_id_from_body($body) : [];
	$request_id       = restapi_request_id(restapi_str($_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? ''), $_GET['request_id'] ?? null, ...$body_request_ids);

	if (($_GET['validate_only'] ?? '') === 'true') {
		// A preview consumes no retry key. A later write with the same key must run.
		$preview = restapi_write_perform($route, $write, $ctx, $body, $_GET, restapi_str($_SERVER['HTTP_IF_MATCH'] ?? ''));

		restapi_send(200, $preview, $headers);
	}

	if ($request_id !== '') {
		$stored = restapi_request_begin($key_id, $request_id, restapi_request_fingerprint($type, restapi_route_target($route), $_GET, $body));

		if ($stored !== null) {
			if ($stored['status'] === 200 && $batch) {
				$stored['body'] = restapi_batch_replay_body($route, $write, $user_id, $stored['body']);
			} elseif ($stored['status'] === 200 && $type !== 'delete') {
				$stored['body'] = restapi_write_replay_body($route, $write, $user_id, $stored['body']);
			}

			restapi_common_headers();

			foreach ($headers as $name => $value) {
				header($name . ': ' . $value);
			}

			header('Idempotent-Replayed: true');
			header('Content-Type: application/json; charset=utf-8');
			http_response_code($stored['status']);
			restapi_response_bytes(strlen($stored['body']));

			print $stored['body'];

			exit;
		}

		$state               = &restapi_request_state();
		$state['request_id'] = $request_id;
	}

	$data = $batch ? restapi_batch_write($route, $write, $ctx, $body) : restapi_write_perform($route, $write, $ctx, $body, $_GET, restapi_str($_SERVER['HTTP_IF_MATCH'] ?? ''));

	if (is_array($data) && isset($data['etag'])) {
		$headers['ETag'] = '"' . restapi_str($data['etag']) . '"';
	}

	restapi_send(200, $data, $headers);
}

/**
 * Make one change: check it, make it and read the object back.
 *
 * @param RestapiItemRoute    $route    Route.
 * @param RestapiWrite        $write    Write definition.
 * @param array<string,mixed> $ctx      Caller.
 * @param array<string,mixed> $body     Request body, without the retry key.
 * @param array<string,mixed> $params   Query parameters.
 * @param string              $if_match If-Match header.
 *
 * @return array<string,mixed>|stdClass The object or operation; empty for a Delete.
 *
 * @throws RestApiError
 */
function restapi_write_perform(array $route, array $write, array $ctx, array $body, array $params, string $if_match): array|stdClass {
	$res     = $route['res'];
	$type    = $route['type'];
	$user_id = restapi_int($ctx['user_id']);

	$name = $res['path'] . '/' . $route['id'];

	if ($type === 'create') {
		if (isset($route['parent'])) {
			$parent = $route['parent'];

			// the parent must be visible, and the body may not name another one
			restapi_run_query($parent['res'], $user_id, ['read_mask' => 'id'], [['id', 'eq', [$parent['id']]]], true);

			foreach (array_keys($body) as $member) {
				if (restapi_field_key((string) $member, [$parent['field'] => true]) !== null) {
					if ($body[$member] != $parent['id']) {
						throw new RestApiError(400, 'INVALID_VALUE', restapi_json_name($parent['field']) . ' must be ' . $parent['id'] . ', the parent in the path', [], [], restapi_json_name($parent['field']));
					}

					unset($body[$member]);
				}
			}

			$body[$parent['field']] = (int) $parent['id'];
		}

		$values = restapi_write_values($body, restapi_write_fields($write, true), array_keys($res['fields']), true);

		if (($params['validate_only'] ?? '') === 'true') {
			return restapi_preview($res, $write, $user_id, $values);
		}

		// a core function can write rows and then exit or fail, so from here a retry must not create a second object
		restapi_request_committed();

		$created = call_user_func(restapi_write_handler($write, 'create'), $values, $ctx);
		$id      = is_array($created) ? $created['id'] : $created;

		if (!is_int($id) && !is_string($id)) {
			throw new RestApiError(500, 'SAVE_FAILED', 'The object was not created. See the Cacti log for details.');
		}

		// the object exists now: log it even if the caller cannot read it back
		restapi_write_log($ctx, 'create', $res['path'] . '/' . $id);

		$data         = restapi_write_read_created($res, $user_id, $id, $values, restapi_write_fields($write, true));
		$data['etag'] = restapi_write_etag($write, $id, $data);

		return restapi_request_created($data, is_array($created) ? (array) ($created['extra'] ?? []) : []);
	}

	// read, check the guards and change under one lock, so two changes from the same etag cannot both succeed
	$lock = restapi_write_lock($name);

	// also when a Cacti function exits
	register_shutdown_function('restapi_write_unlock', $name, $lock);

	try {
		return restapi_write_change($route, $write, $ctx, $body, $params, $if_match);
	} finally {
		restapi_write_unlock($name, $lock);
	}
}

/**
 * Update, delete or run a custom method on an object whose lock is held.
 *
 * @param RestapiItemRoute    $route    Route.
 * @param RestapiWrite        $write    Write definition.
 * @param array<string,mixed> $ctx      Caller.
 * @param array<string,mixed> $body     Request body, without the retry key.
 * @param array<string,mixed> $params   Query parameters.
 * @param string              $if_match If-Match header.
 *
 * @return array<string,mixed>|stdClass The object or operation; empty for a Delete.
 *
 * @throws RestApiError
 */
function restapi_write_change(array $route, array $write, array $ctx, array $body, array $params, string $if_match): array|stdClass {
	$res     = $route['res'];
	$id      = $route['id'];
	$type    = $route['type'];
	$name    = $res['path'] . '/' . $id;
	$user_id = restapi_int($ctx['user_id']);

	$get = function (int|string $id) use ($res, $user_id): array {
		$data = restapi_run_query($res, $user_id, [], [['id', 'eq', [$id]]], true)['data'];

		return is_array($data) ? $data : [];
	};

	if (isset($route['parent'])) {
		restapi_require_child($route, $user_id);
	}

	$current = $get($id);
	$etag    = restapi_write_etag($write, $id, $current);

	if (isset($write['authorize'])) {
		call_user_func($write['authorize'], (int) $id, $user_id);
	}

	if ($type === 'delete' && isset($params['etag']) && is_string($params['etag'])) {
		$body['etag'] = $params['etag'];
	}

	if (empty($res['row_format'])) {
		restapi_etag_check($if_match, $body, $etag, $name);
	}

	switch ($type) {
		case 'update':
			$fields = restapi_write_fields($write, false);

			// AIP-203: an immutable field may be sent back unchanged, never changed
			foreach ($write['fields'] as $field_name => $field) {
				if (empty($field['create_only'])) {
					continue;
				}

				foreach ($body as $member => $value) {
					if (restapi_field_key((string) $member, [$field_name => true]) !== null && array_key_exists($field_name, $current) && $value != $current[$field_name]) {
						throw new RestApiError(400, 'IMMUTABLE_FIELD', restapi_json_name($field_name) . ' cannot be changed after the object is created', ['field' => restapi_json_name($field_name)], [], restapi_json_name($field_name));
					}
				}
			}

			$values = restapi_write_values($body, $fields, array_keys($res['fields']), false, restapi_write_mask($params['update_mask'] ?? null, $fields, $body));

			if (($params['validate_only'] ?? '') === 'true') {
				return restapi_preview($res, $write, $user_id, $values, $current);
			}

			if (cacti_sizeof($values)) {
				call_user_func(restapi_write_handler($write, 'update'), $id, $values, $current, $ctx);

				restapi_request_committed();
				restapi_write_log($ctx, 'update', $name, array_keys($values));
			}

			$data         = $get($id);
			$data['etag'] = restapi_write_etag($write, $id, $data);

			return $data;
		case 'delete':
			call_user_func(restapi_write_handler($write, 'delete'), $id, $params, $current, $ctx);

			restapi_request_committed();
			restapi_write_log($ctx, 'delete', $name);

			// google.protobuf.Empty
			return new stdClass();
		case 'write-method':
			$method = $route['method'] ?? '';
			$def    = $write['methods'][$method] ?? [];

			if (isset($def['operation'])) {
				$arguments = ['device_id' => (int) $id];

				if (isset($def['prepare'])) {
					$extra     = call_user_func($def['prepare'], (int) $id);
					$arguments = is_array($extra) ? $arguments + $extra : $arguments;
				}

				$operation = restapi_operation_create($user_id, restapi_int($ctx['key_id']), $def['operation'], $name, $arguments);
				$handler   = restapi_operation_handlers()[$def['operation']] ?? null;

				restapi_request_committed();

				if ($handler !== null && !$handler['after_poll']) {
					restapi_operations_kick();
				}

				restapi_write_log($ctx, $method, $name, ['operations/' . $operation]);

				return restapi_operation_document_for_viewer(restapi_operation_row($operation));
			}

			if (!isset($def['handler'])) {
				throw new RestApiError(500, 'INTERNAL_ERROR', 'The method ' . $method . ' has no handler');
			}

			call_user_func($def['handler'], $id, $body, $current, $ctx);

			restapi_request_committed();
			restapi_write_log($ctx, $method, $name);

			if (!empty($def['empty'])) {
				return new stdClass();
			}

			$data         = $get($id);
			$data['etag'] = restapi_write_etag($write, $id, $data);

			return $data;
	}

	throw new RestApiError(404, 'UNKNOWN_PATH', 'Unknown path');
}

/**
 * The stored answer to a change, as it may be replayed to the caller now.
 * The change is not made again, but the object it answered with is read
 * again: one the caller can no longer read is refused as a Get would be,
 * and only the members the caller may still read are replayed. A Create
 * whose object the caller cannot read now is replayed with only its id
 * and name: the answer stored for it cannot tell an object hidden from
 * the start from one the caller has since lost, and those two members
 * reveal nothing the caller did not make.
 * Operations are replayed whole once their target is readable; their
 * response is filtered whenever they are read.
 *
 * @param RestapiRoute $route   Route.
 * @param RestapiWrite $write   Write definition.
 * @param int          $user_id Caller.
 * @param string       $body    Stored response body.
 *
 * @return string
 *
 * @throws RestApiError
 */
function restapi_write_replay_body(array $route, array $write, int $user_id, string $body): string {
	$res = $route['res'];
	$def = $route['type'] === 'write-method' ? (($write['methods'] ?? [])[$route['method'] ?? ''] ?? []) : [];

	if ($res === null || !empty($def['empty'])) {
		return $body;
	}

	$id = $route['type'] === 'create' ? restapi_request_replay_id($body) : $route['id'];

	try {
		$fresh = restapi_run_query($res, $user_id, [], [['id', 'eq', [$id]]], true)['data'];
	} catch (RestApiError $e) {
		if ($route['type'] !== 'create' || $e->status !== 404) {
			throw $e;
		}

		return restapi_request_replay_filter($body, ['id'], false);
	}

	if (isset($def['operation'])) {
		return $body;
	}

	return restapi_request_replay_filter($body, array_keys(is_array($fresh) ? $fresh : []));
}

/**
 * Record a change in the Cacti log.
 *
 * @param array<string,mixed> $ctx    Caller.
 * @param string              $action create, update, delete or a method.
 * @param string              $name   Resource name.
 * @param array<string>       $detail Changed fields or the operation.
 *
 * @return void
 */
function restapi_write_log(array $ctx, string $action, string $name, array $detail = []): void {
	cacti_log('RESTAPI event=write action=' . $action . ' name=' . $name . ' user=' . restapi_str($ctx['username'] ?? '') . ' key=' . restapi_int($ctx['key_id'] ?? 0) . (cacti_sizeof($detail) ? ' detail=' . implode(',', $detail) : ''), false, 'RESTAPI');
}
