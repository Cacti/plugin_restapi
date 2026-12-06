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

	$meta = ['me' => 'me', 'version' => 'version', 'health' => 'health', 'openapi.json' => 'openapi', 'timespans' => 'timespans'];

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

	if (($res['item'] ?? true) === false) {
		throw new RestApiError(404, 'Not Found', $res['title'] . ' has no item endpoint; filter the collection instead, for example ?filter[host_id]=12');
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

		if ($res['path'] === 'graphs' && in_array($child, ['image', 'data', 'columns'], true)) {
			$route['type']  = 'graph-' . $child;
			$route['cost']  = ['image' => 10, 'data' => 5, 'columns' => 1][$child];
			$route['label'] = '/graphs/{id}/' . $child;

			return $route;
		}

		if ($res['path'] === 'graph-templates' && $child === 'columns') {
			$route['type']  = 'template-columns';
			$route['label'] = '/graph-templates/{id}/columns';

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
 * Parse a time parameter: unix time, now, relative (-1d, -6h, -30m, -2w, -90s),
 * or an ISO 8601 date/time (2026-12-01, 2026-12-01T08:00:00Z).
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
		throw new RestApiError(400, 'Invalid time', 'Times must be unix time, now, relative like -1d, or a date');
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

	throw new RestApiError(400, 'Invalid time', 'Times must be unix time, now, relative like -1d, or a date like 2026-12-01 or 2026-12-01T08:00:00Z');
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
			throw new RestApiError(400, 'Unknown parameter', 'Unknown query parameter "' . $param . '". Allowed: ' . implode(', ', $allowed));
		}
	}

	[$start, $end, $span] = restapi_export_window($params, $user_id);

	$rra_id = null;

	if (isset($params['rra_id']) && $params['rra_id'] !== '') {
		if (!ctype_digit((string) $params['rra_id'])) {
			throw new RestApiError(400, 'Invalid rra_id', 'rra_id must be an integer');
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
		throw new RestApiError(404, 'Not Found', 'No such graph or you do not have access to it');
	}
}
