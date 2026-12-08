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
 * The error for a failed key authentication.
 *
 * @param string $reason Failure reason from restapi_key_authenticate().
 *
 * @return RestApiError
 */
function restapi_auth_error(string $reason): RestApiError {
	[$code, $message] = match ($reason) {
		'expired'       => ['API_KEY_EXPIRED', 'The API key has expired'],
		'revoked'       => ['API_KEY_REVOKED', 'The API key has been revoked'],
		'cidr'          => ['API_KEY_ADDRESS_DENIED', 'The API key may not be used from this address'],
		'user_disabled' => ['ACCOUNT_DISABLED', 'The account that owns this key is disabled'],
		'blocked'       => ['ACCOUNT_BLOCKED', 'API access for this account is blocked by the administrator'],
		'no_realm'      => ['API_REALM_MISSING', 'The account that owns this key does not have API Access'],
		'unconfigured'  => ['API_NOT_CONFIGURED', 'The REST API is not configured'],
		default         => ['API_KEY_INVALID', 'Invalid API key'],
	};

	return new RestApiError(401, $code, $message, [], ['WWW-Authenticate' => 'Bearer realm="Cacti", error="invalid_token"']);
}

/**
 * Resolve the request path into a route. A custom method (AIP-136) follows
 * the resource name after a colon: /graphs/12:render.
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

	$method = '';
	$last   = count($segments) - 1;
	$colon  = strpos($segments[$last], ':');

	if ($colon !== false) {
		$method           = substr($segments[$last], $colon + 1);
		$segments[$last]  = substr($segments[$last], 0, $colon);
	}

	$first = $segments[0];

	$meta = ['me' => 'me', 'version' => 'version', 'health' => 'health', 'openapi.json' => 'openapi', 'restapi.proto' => 'proto', 'timespans' => 'timespans'];

	if ($method === '' && isset($meta[$first]) && count($segments) === 1) {
		return array_merge($route, ['type' => $meta[$first], 'label' => '/' . $first]);
	}

	if ($method === '' && $first === 'resources') {
		$name = implode('/', array_slice($segments, 1));

		return array_merge($route, ['type' => $name === '' ? 'resources' : 'resource-one', 'child' => $name, 'label' => '/resources']);
	}

	$plugin = '';

	if ($first === 'plugins') {
		if (count($segments) < 3) {
			throw new RestApiError(404, 'UNKNOWN_COLLECTION', 'Use /plugins/{plugin}/{collection}');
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
		throw new RestApiError(404, 'UNKNOWN_COLLECTION', 'Unknown collection. See /v1/resources for the list.');
	}

	$route['res']   = $res;
	$route['cost']  = $res['cost'];
	$route['label'] = '/' . $res['path'];

	if (!cacti_sizeof($rest)) {
		if ($method !== '') {
			throw restapi_unknown_method($method);
		}

		$route['type'] = 'list';

		return $route;
	}

	if (!$res['item'] || !ctype_digit($rest[0]) || strlen($rest[0]) > 10) {
		throw restapi_item_error($res);
	}

	$route['id'] = (int) $rest[0];

	if (count($rest) === 1) {
		if ($method === '') {
			$route['type'] = 'item';

			return $route;
		}

		$methods = [
			'graphs'          => ['render' => ['graph-render', 10], 'export' => ['graph-export', 5], 'listColumns' => ['graph-columns', 1]],
			'graph-templates' => ['listColumns' => ['template-columns', 1]],
		];

		if ($res['plugin'] !== '' || !isset($methods[$res['path']][$method])) {
			throw restapi_unknown_method($method);
		}

		[$route['type'], $route['cost']] = $methods[$res['path']][$method];
		$route['label']                  = '/' . $res['path'] . '/{id}:' . $method;

		return $route;
	}

	if (count($rest) === 2 && $method === '' && isset($res['children'][$rest[1]])) {
		$child = $rest[1];

		$route['type']  = 'child';
		$route['child'] = $child;
		$route['label'] = '/' . $res['path'] . '/{id}/' . $child;

		$child_res = restapi_resource($res['children'][$child]['resource'], $res['plugin']);

		if ($child_res !== null) {
			$route['cost'] = $child_res['cost'];
		}

		return $route;
	}

	if ($method !== '') {
		throw restapi_unknown_method($method);
	}

	throw new RestApiError(404, 'UNKNOWN_PATH', 'Unknown path');
}

/**
 * The error for a path below a collection that is not a valid item: the
 * collection has no Get method, or the id is not a positive integer.
 *
 * @param array<string,mixed> $res Resource.
 *
 * @return RestApiError
 */
function restapi_item_error(array $res): RestApiError {
	if (!$res['item']) {
		return new RestApiError(404, 'NO_ITEM_ENDPOINT', $res['title'] . ' has no Get method; filter the collection instead, for example ?filter=host_id=12');
	}

	return new RestApiError(400, 'INVALID_RESOURCE_ID', 'Resource ids are positive integers, as in ' . $res['path'] . '/12', [], [], 'name');
}

/**
 * The error for a custom method the resource does not have.
 *
 * @param string $method Method name after the colon.
 *
 * @return RestApiError
 */
function restapi_unknown_method(string $method): RestApiError {
	return new RestApiError(404, 'UNKNOWN_METHOD', 'Unknown custom method ":' . substr($method, 0, 64) . '". Graphs support :render, :export and :listColumns; graph templates support :listColumns.');
}

/**
 * Parse a time parameter: unix time, now, relative (-1d, -6h, -30m, -2w, -90s),
 * or an ISO 8601 date/time (2026-12-01, 2026-12-01T08:00:00Z).
 *
 * @param mixed  $value   Raw value.
 * @param int    $default Default unix time.
 * @param int    $now     Current unix time.
 * @param string $field   Parameter name, for the error.
 *
 * @return int
 *
 * @throws RestApiError
 */
function restapi_parse_time(mixed $value, int $default, int $now, string $field = 'start'): int {
	if ($value === null || $value === '') {
		return $default;
	}

	if (!is_scalar($value)) {
		throw new RestApiError(400, 'INVALID_TIME', 'Times must be unix time, now, relative like -1d, or a date', field: $field);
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

	if (preg_match('/^\d{4}-\d{2}-\d{2}([ t]\d{2}:\d{2}(:\d{2})?)?(z|[+-]\d{2}:?\d{2})?$/', $value)) {
		$ts = strtotime(strtoupper($value));

		if ($ts !== false) {
			return $ts;
		}
	}

	throw new RestApiError(400, 'INVALID_TIME', 'Times must be unix time, now, relative like -1d, or a date like 2026-12-01 or 2026-12-01T08:00:00Z', field: $field);
}

/**
 * Validate the parameters shared by the image and data endpoints and work
 * out the time window: start/end, or a Cacti time span (timespan=last_day),
 * or the user's default time span.
 *
 * @param array<string,mixed> $params  Query parameters.
 * @param int                 $user_id Caller.
 * @param array<string>       $extra   Additional allowed parameter names.
 *
 * @return array{0:int,1:int,2:int|null,3:array<string,mixed>|null}
 *
 * @throws RestApiError
 */
function restapi_graph_window(array $params, int $user_id, array $extra): array {
	$allowed = array_merge(['start', 'end', 'timespan', 'anchor', 'rra_id', 'pretty'], $extra);

	foreach (array_keys($params) as $param) {
		if (!in_array($param, $allowed, true)) {
			throw new RestApiError(400, 'UNKNOWN_PARAMETER', 'Unknown query parameter "' . $param . '". Allowed: ' . implode(', ', $allowed), ['allowed' => $allowed], field: (string) $param);
		}
	}

	[$start, $end, $span] = restapi_export_window($params, $user_id);

	$rra_id = null;

	if (isset($params['rra_id']) && $params['rra_id'] !== '') {
		if (!ctype_digit((string) $params['rra_id'])) {
			throw new RestApiError(400, 'INVALID_RRA_ID', 'rra_id must be an integer', field: 'rra_id');
		}

		$rra_id = (int) $params['rra_id'];
	}

	return [$start, $end, $rra_id, $span];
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
		throw new RestApiError(404, 'GRAPH_NOT_FOUND', 'No such graph or you do not have access to it', ['name' => 'graphs/' . $graph_id]);
	}
}
