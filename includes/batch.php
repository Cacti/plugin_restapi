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
 * Batch methods (AIP-231 to AIP-235): several objects of one collection in
 * one request.  A batch of changes is not atomic, because Cacti's own
 * functions cannot be rolled back together: every item has its own result.
 */

// Most objects one :batchGet returns.
const RESTAPI_BATCH_MAX_GET = 100;

// Most changes one batch makes.
const RESTAPI_BATCH_MAX_WRITE = 50;

// Most graphs one :batchExport returns; each runs RRDtool.
const RESTAPI_BATCH_MAX_EXPORT = 20;

/**
 * Whether a collection has a batch method.
 *
 * @param RestapiResource   $res    Resource.
 * @param RestapiWrite|null $write  Write definition, null when nothing can be changed.
 * @param string            $method Custom method, such as batchGet.
 *
 * @return bool
 */
function restapi_batch_supported(array $res, ?array $write, string $method): bool {
	// operations are google.longrunning messages, which have no batch methods
	if (!$res['item'] || !empty($res['row_format'])) {
		return false;
	}

	return match ($method) {
		'batchGet'    => true,
		'batchExport' => $res['path'] === 'graphs',
		// a new object with a member shown only once, such as a key's secret, is created on its own
		'batchCreate' => isset($write['create']) && !cacti_sizeof($write['create_extra'] ?? []),
		'batchUpdate' => isset($write['update']),
		'batchDelete' => isset($write['delete']),
		default       => false,
	};
}

/**
 * Route a batch method of a collection.
 *
 * @param RestapiItemRoute $route  Route with res set.
 * @param string           $method Custom method after the colon.
 * @param string           $http   HTTP method.
 *
 * @return RestapiItemRoute
 *
 * @throws RestApiError
 */
function restapi_route_batch(array $route, string $method, string $http): array {
	if (!restapi_batch_supported($route['res'], restapi_write_definition($route['res']), $method)) {
		throw restapi_unknown_method($method);
	}

	$read = $method === 'batchGet' || $method === 'batchExport';

	if ($read ? ($http !== 'GET' && $http !== 'HEAD') : $http !== 'POST') {
		throw restapi_method_error($http, $read ? 'GET' : 'POST');
	}

	$route['type']  = 'batch-' . strtolower(substr($method, 5));
	$route['cost']  = $method === 'batchGet' ? $route['cost'] : 5;
	$route['label'] = ($read ? '' : 'POST ') . '/' . $route['res']['path'] . ':' . $method;

	return $route;
}

/**
 * What a request costs: a batch costs as much as its items would one by one.
 *
 * @param RestapiRoute $route Route.
 *
 * @return float
 */
function restapi_batch_cost(array $route): float {
	if (!str_starts_with($route['type'], 'batch-')) {
		return (float) $route['cost'];
	}

	if ($route['type'] === 'batch-get' || $route['type'] === 'batch-export') {
		$count = count(array_filter(array_map('trim', explode(',', restapi_str($_GET['ids'] ?? ''))), 'restapi_is_nonempty_string'));
	} else {
		// only counted here; a body that cannot be read is refused once the request is served
		$body     = json_decode((string) file_get_contents('php://input', false, null, 0, RESTAPI_WRITE_MAX_BODY), true);
		$requests = is_array($body) ? $body['requests'] ?? [] : [];
		$count    = is_array($requests) ? count($requests) : 1;
	}

	return (float) (max(1, $count) * $route['cost']);
}

/**
 * Why a batch can never be served: it has more items than the method takes,
 * or costs more than the caller's rate limit holds when full.
 *
 * @param RestapiRoute $route   Route.
 * @param int          $user_id Caller.
 * @param float        $cost    Cost of the batch.
 *
 * @return RestApiError|null Null for a request that can be paid, and when not even one item could.
 */
function restapi_batch_refusal(array $route, int $user_id, float $cost): ?RestApiError {
	if (!str_starts_with($route['type'], 'batch-')) {
		return null;
	}

	$max   = $route['type'] === 'batch-get' ? RESTAPI_BATCH_MAX_GET : ($route['type'] === 'batch-export' ? RESTAPI_BATCH_MAX_EXPORT : RESTAPI_BATCH_MAX_WRITE);
	$unit  = max(1, $route['cost']);
	$most  = min(restapi_user_limits($user_id)['burst'], restapi_system_limits()['burst']);
	$items = min($max, intdiv($most, $unit));

	if ($items < 1 || $cost <= $items * $unit) {
		return null;
	}

	return new RestApiError(400, 'BATCH_TOO_LARGE', 'At most ' . $items . ' items are accepted in one request of this kind' . ($items < $max ? ' under your rate limit' : '') . '; send them in smaller batches', ['limit' => $items], [], str_contains($route['label'], 'POST ') ? 'requests' : 'ids');
}

/**
 * The ids of a batch read.
 *
 * @param RestapiResource $res Resource.
 * @param mixed           $raw The ids parameter: comma separated.
 * @param int             $max Most ids accepted.
 *
 * @return array<int,int|string>
 *
 * @throws RestApiError
 */
function restapi_batch_ids(array $res, mixed $raw, int $max): array {
	$parts = array_filter(array_map('trim', explode(',', is_string($raw) ? $raw : '')), 'restapi_is_nonempty_string');

	if (!cacti_sizeof($parts)) {
		throw new RestApiError(400, 'REQUIRED_FIELD', 'ids is required: comma separated ids, such as ids=1,2,3', ['field' => 'ids'], [], 'ids');
	}

	if (count($parts) > $max) {
		throw new RestApiError(400, 'BATCH_TOO_LARGE', 'At most ' . $max . ' ids are accepted in one request', ['limit' => $max], [], 'ids');
	}

	$ids = [];

	foreach ($parts as $part) {
		$ids[] = restapi_route_id($res, $part);
	}

	return array_values(array_unique($ids));
}

/**
 * AIP-231 batch Get: the objects in the order asked for. One the caller
 * cannot see fails the request, as a Get of it would.
 *
 * @param RestapiResource     $res     Resource.
 * @param int                 $user_id Caller.
 * @param array<string,mixed> $params  Query parameters.
 *
 * @return array<string,mixed>
 *
 * @throws RestApiError
 */
function restapi_batch_get(array $res, int $user_id, array $params): array {
	$ids = restapi_batch_ids($res, $params['ids'] ?? '', RESTAPI_BATCH_MAX_GET);

	unset($params['ids']);

	$items = [];

	foreach ($ids as $id) {
		$items[] = restapi_item_document($res, $id, $user_id, $params);
	}

	return [restapi_collection_key($res) => $items];
}

/**
 * The data behind several graphs over one time window. A graph the caller
 * cannot see fails the request; one RRDtool cannot read, or without the
 * columns asked for, only its own result.
 *
 * @param RestapiResource     $res     The graphs collection.
 * @param int                 $user_id Caller.
 * @param array<string,mixed> $params  Query parameters.
 *
 * @return array<string,mixed>
 *
 * @throws RestApiError
 */
function restapi_batch_export(array $res, int $user_id, array $params): array {
	restapi_require_local_rrd();

	$ids = array_map('intval', restapi_batch_ids($res, $params['ids'] ?? '', RESTAPI_BATCH_MAX_EXPORT));

	unset($params['ids']);

	$window = restapi_graph_window($params, $user_id, ['columns']);

	foreach ($ids as $id) {
		restapi_require_graph($id, $user_id);
	}

	$results = [];

	foreach ($ids as $id) {
		try {
			$result = ['status' => 200, 'export' => restapi_graph_document($id, $user_id, $window, $params['columns'] ?? null)];
		} catch (RestApiError $e) {
			$result = restapi_batch_error($e);
		}

		$results[] = ['graph' => $res['path'] . '/' . $id] + $result;
	}

	return restapi_batch_response($results);
}

/**
 * The result of an item that failed.
 *
 * @param RestApiError $e Error.
 *
 * @return array<string,mixed>
 */
function restapi_batch_error(RestApiError $e): array {
	return ['status' => $e->status] + restapi_error_body($e);
}

/**
 * The response of a batch: one result per item, in request order.
 *
 * @param array<int,array<string,mixed>> $results Results.
 *
 * @return array<string,mixed>
 */
function restapi_batch_response(array $results): array {
	$failed = count(array_filter($results, function (array $result): bool {
		return isset($result['error']);
	}));

	return ['results' => $results, 'success_count' => count($results) - $failed, 'failure_count' => $failed];
}

/**
 * Name of the member holding the object in a batch item and its result,
 * as in the request message of a single change: device, tree_item.
 *
 * @param RestapiResource $res Resource.
 *
 * @return string
 */
function restapi_batch_member(array $res): string {
	return restapi_snake_name(restapi_proto_camel(str_replace('.', '', $res['schema'])));
}

/**
 * Read one item of a batch of changes.
 *
 * @param RestapiItemRoute $route   Batch route.
 * @param RestapiWrite     $write   Write definition.
 * @param mixed            $request Item sent.
 *
 * @return array{route:RestapiItemRoute,body:array<string,mixed>,params:array<string,mixed>}
 *
 * @throws RestApiError
 */
function restapi_batch_item(array $route, array $write, mixed $request): array {
	$res    = $route['res'];
	$action = substr($route['type'], 6);
	$member = restapi_batch_member($res);
	$known  = match ($action) {
		'create' => [$member],
		'update' => [$member, 'update_mask'],
		default  => array_merge(['name', 'etag'], $write['delete_params'] ?? []),
	};

	if (!is_array($request)) {
		throw new RestApiError(400, 'INVALID_VALUE', 'Each of the requests is an object with ' . implode(', ', restapi_json_names($known)), [], [], 'requests');
	}

	$params = [];

	foreach ($request as $name => $value) {
		$key = restapi_field_key((string) $name, array_fill_keys($known, true));

		if ($key === null) {
			throw new RestApiError(400, 'UNKNOWN_FIELD', 'A batch item has a member that is not known. Allowed: ' . implode(', ', restapi_json_names($known)), ['allowed' => restapi_json_names($known)], [], 'requests');
		}

		// parameters arrive as text when the change is made on its own
		$params[$key] = is_bool($value) ? ($value ? 'true' : 'false') : $value;
	}

	$route['type'] = $action;

	if ($action === 'delete') {
		$name = $params['name'] ?? '';

		unset($params['name']);

		if (isset($params['etag']) && !is_string($params['etag'])) {
			throw new RestApiError(400, 'INVALID_VALUE', 'etag must be text', ['field' => 'etag'], [], 'etag');
		}

		$body = [];
	} else {
		$object = $params[$member] ?? null;

		unset($params[$member]);

		if (!is_array($object)) {
			throw new RestApiError(400, 'REQUIRED_FIELD', restapi_json_name($member) . ' is required in every batch item', ['field' => restapi_json_name($member)], [], $member);
		}

		$body = [];

		foreach ($object as $key => $value) {
			$body[(string) $key] = $value;
		}

		$name = $body['name'] ?? '';
	}

	if ($action !== 'create') {
		$prefix = $res['path'] . '/';

		if (!is_string($name) || !str_starts_with($name, $prefix)) {
			throw new RestApiError(400, 'REQUIRED_FIELD', 'name is required in every batch item: the resource name of the object, such as ' . $prefix . '12', ['field' => 'name'], [], 'name');
		}

		$route['id'] = restapi_route_id($res, substr($name, strlen($prefix)));
	}

	return ['route' => $route, 'body' => $body, 'params' => $params];
}

/**
 * Make a batch of changes. Every item is checked and made as it would be on
 * its own, in order, and one that fails does not stop the ones after it.
 *
 * @param RestapiItemRoute    $route Batch route.
 * @param RestapiWrite        $write Write definition.
 * @param array<string,mixed> $ctx   Caller.
 * @param array<string,mixed> $body  Request body.
 *
 * @return array<string,mixed>
 *
 * @throws RestApiError
 */
function restapi_batch_write(array $route, array $write, array $ctx, array $body): array {
	if (restapi_str($_SERVER['HTTP_IF_MATCH'] ?? '') !== '') {
		throw new RestApiError(400, 'INVALID_VALUE', 'If-Match guards one object; send the etag of each object in its batch item instead', [], [], 'requests');
	}

	$requests = $body['requests'] ?? null;

	unset($body['requests']);

	if (cacti_sizeof($body)) {
		throw new RestApiError(400, 'UNKNOWN_FIELD', 'Unknown member "' . substr((string) array_key_first($body), 0, 64) . '". A batch has requests and requestId', ['allowed' => ['requests', 'requestId']], [], (string) array_key_first($body));
	}

	if (!is_array($requests) || !cacti_sizeof($requests) || !array_is_list($requests)) {
		throw new RestApiError(400, 'REQUIRED_FIELD', 'requests is required: a list with one item per change', ['field' => 'requests'], [], 'requests');
	}

	if (count($requests) > RESTAPI_BATCH_MAX_WRITE) {
		throw new RestApiError(400, 'BATCH_TOO_LARGE', 'At most ' . RESTAPI_BATCH_MAX_WRITE . ' changes are accepted in one request', ['limit' => RESTAPI_BATCH_MAX_WRITE], [], 'requests');
	}

	$state   = &restapi_request_state();
	$member  = restapi_batch_member($route['res']);
	$results = [];

	$items   = [];
	$named   = [];

	foreach ($requests as $request) {
		try {
			$item = restapi_batch_item($route, $write, $request);
		} catch (RestApiError $e) {
			$items[] = $e;

			continue;
		}

		$name = $item['route']['type'] === 'create' ? '' : $route['res']['path'] . '/' . $item['route']['id'];

		// Cacti keeps the device it read for the rest of the request, so the poller would get the values of the first change
		if ($name !== '' && isset($named[$name])) {
			throw new RestApiError(400, 'DUPLICATE_ITEM', 'The batch names ' . $name . ' more than once; combine its changes in one item, or send them in separate requests', ['name' => $name], [], 'requests');
		}

		$named[$name] = true;
		$items[]      = $item;
	}

	foreach ($items as $item) {
		// Cacti's functions refuse to save while an earlier error message is pending
		unset($_SESSION['sess_error_fields'], $_SESSION['sess_messages']);

		try {
			if ($item instanceof RestApiError) {
				throw $item;
			}

			$data = restapi_write_perform($item['route'], $write, $ctx, $item['body'], $item['params'], '');

			$results[] = ['status' => 200] + ($item['route']['type'] === 'delete' ? [] : [$member => $data]);
		} catch (RestApiError $e) {
			// the answer is stored for retries, so a name nobody knows, perhaps a pasted secret, is not repeated in it
			if (isset($e->metadata['changeable'])) {
				$e = new RestApiError($e->status, $e->reason, 'The item names a field that cannot be changed. Changeable fields: ' . restapi_str($e->metadata['changeable']), [], [], 'requests');
			}

			$results[] = restapi_batch_error($e);
		} catch (Throwable $e) {
			cacti_log('ERROR: ' . get_class($e) . ': ' . $e->getMessage() . ' in ' . basename($e->getFile()) . ':' . $e->getLine(), false, 'RESTAPI');

			$results[] = restapi_batch_error(new RestApiError(500, 'INTERNAL_ERROR', 'The change could not be completed. See the Cacti log for details.'));
		}

		// a later item that changes nothing must not release the retry key of the changes already made
		$state['changed'] = $state['changed'] || $state['committed'];
	}

	return restapi_batch_response($results);
}

/**
 * The stored answer to a batch, cut down item by item to what the caller
 * may still read, as restapi_write_replay_body() does for one change.
 *
 * @param RestapiItemRoute $route   Batch route.
 * @param RestapiWrite     $write   Write definition.
 * @param int              $user_id Caller.
 * @param string           $body    Stored response body.
 *
 * @return string
 */
function restapi_batch_replay_body(array $route, array $write, int $user_id, string $body): string {
	$data    = json_decode($body, true);
	$member  = restapi_json_name(restapi_batch_member($route['res']));
	$results = [];

	if (!is_array($data) || !is_array($data['results'] ?? null)) {
		return $body;
	}

	foreach ($data['results'] as $result) {
		if (is_array($result) && is_array($result[$member] ?? null)) {
			$object = restapi_response_body($result[$member], false);
			$item   = $route;

			$item['type'] = substr($route['type'], 6);
			$item['id']   = restapi_request_replay_id($object);

			try {
				$result[$member] = json_decode(restapi_write_replay_body($item, $write, $user_id, $object), true);
			} catch (RestApiError $e) {
				$result = restapi_json_keys(restapi_batch_error($e));
			}
		}

		$results[] = $result;
	}

	// an object the caller lost sight of counts as a failure in this answer
	$failed = count(array_filter($results, function (mixed $result): bool {
		return is_array($result) && isset($result['error']);
	}));

	$data['results']      = $results;
	$data['successCount'] = count($results) - $failed;
	$data['failureCount'] = $failed;

	return restapi_response_body($data, false);
}

/**
 * Describe the batch methods of a collection.
 *
 * @param array<string,array<string,mixed>>     $paths  Paths of the OpenAPI document.
 * @param RestapiResource                       $res    Resource.
 * @param RestapiWrite|null                     $write  Write definition, null when the caller may change nothing.
 * @param string                                $tag    Tag.
 * @param array<string,RestapiField>            $fields Fields the caller may read.
 * @param array<int|string,array<string,mixed>> $errors Common error responses, by HTTP status.
 *
 * @return void
 */
function restapi_openapi_add_batches(array &$paths, array $res, ?array $write, string $tag, array $fields, array $errors): void {
	$name   = str_replace('.', '', $res['schema']);
	$path   = '/' . $res['path'];
	$object = ['$ref' => '#/components/schemas/' . $res['schema']];
	$member = restapi_json_name(restapi_batch_member($res));
	$ids    = function (int $max): array {
		return ['name' => 'ids', 'in' => 'query', 'required' => true, 'description' => 'Comma separated ids, at most ' . $max . '.', 'schema' => ['type' => 'string'], 'example' => '1,2,3'];
	};
	$response = function (array $result): array {
		return ['200' => ['description' => 'One result per item, in the order sent', 'content' => ['application/json' => ['schema' => ['type' => 'object', 'properties' => [
			'results'      => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['status' => ['type' => 'integer', 'description' => 'The HTTP status the item would have had on its own.']] + $result + ['error' => ['type' => 'object', 'description' => 'Set when the item failed, as in Status.']]]],
			'successCount' => ['type' => 'integer'],
			'failureCount' => ['type' => 'integer'],
		]]]]]];
	};

	if (restapi_batch_supported($res, $write, 'batchGet')) {
		$paths[$path . ':batchGet']['get'] = [
			'tags'        => [$tag],
			'summary'     => 'Get several ' . $res['title'],
			'description' => 'AIP-231 batch Get. Returns the objects in the order of ids; one that does not exist or that you cannot see fails the request.',
			'operationId' => 'batchGet' . $name,
			'parameters'  => [$ids(RESTAPI_BATCH_MAX_GET), restapi_openapi_read_mask_param($res, $fields)],
			'responses'   => ['200' => ['description' => 'OK', 'content' => ['application/json' => ['schema' => ['type' => 'object', 'properties' => [
				restapi_json_name(restapi_collection_key($res)) => ['type' => 'array', 'items' => $object],
			]]]]]] + $errors,
		];
	}

	if (restapi_batch_supported($res, $write, 'batchExport')) {
		$paths[$path . ':batchExport']['get'] = [
			'tags'        => [$tag],
			'summary'     => 'Data of several graphs over one time range',
			'description' => 'The JSON of /graphs/{id}:export for each graph. A graph that you cannot see fails the request; one without data, or without the columns asked for, only its own result.',
			'operationId' => 'batchExportGraph',
			'parameters'  => array_merge(restapi_openapi_time_params($ids(RESTAPI_BATCH_MAX_EXPORT)), [
				['name' => 'columns', 'in' => 'query', 'description' => 'Comma separated export columns to return for every graph, for example col1,col3. Default: all.', 'schema' => ['type' => 'string']],
			]),
			'responses'   => $response(['graph' => ['type' => 'string', 'description' => 'Resource name of the graph.'], 'export' => ['$ref' => '#/components/schemas/GraphExport']]) + $errors,
		];
	}

	foreach (['create', 'update', 'delete'] as $action) {
		$method = 'batch' . ucfirst($action);

		if ($write === null || !restapi_batch_supported($res, $write, $method)) {
			continue;
		}

		if ($action === 'delete') {
			$item = ['name' => ['type' => 'string', 'description' => 'Resource name, such as ' . $res['path'] . '/12.'], 'etag' => ['type' => 'string']];

			foreach ($write['delete_params'] ?? [] as $param) {
				$item[restapi_json_name($param)] = ['type' => 'boolean', 'default' => false];
			}

			$required = ['name'];
		} else {
			$schema = restapi_openapi_write_schema($write, $action === 'create');

			if ($action === 'update') {
				$schema['properties'] = ['name' => ['type' => 'string', 'description' => 'Resource name of the object to change, such as ' . $res['path'] . '/12.']] + (array) $schema['properties'];
				$schema['required']   = ['name'];
			}

			$item     = [$member => $schema] + ($action === 'update' ? ['updateMask' => ['type' => 'string', 'description' => 'AIP-134 field mask: comma separated fields to change, or *.']] : []);
			$required = [$member];
		}

		$paths[$path . ':' . $method]['post'] = [
			'tags'        => [$tag],
			'summary'     => ucfirst($action) . ' several ' . $res['title'],
			'description' => 'Makes up to ' . RESTAPI_BATCH_MAX_WRITE . ' changes in order. The batch is not atomic: each item succeeds or fails on its own, and the answer is 200 whenever the batch ran, so check failureCount. Naming an object twice is refused, and so is a batch that costs more than the rate limit holds. One retry key covers the batch; send items that failed again with a new key.',
			'operationId' => $method . $name,
			'parameters'  => restapi_openapi_retry_params(),
			'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => ['type' => 'object', 'required' => ['requests'], 'properties' => [
				'requests'  => ['type' => 'array', 'minItems' => 1, 'maxItems' => RESTAPI_BATCH_MAX_WRITE, 'items' => ['type' => 'object', 'required' => $required, 'properties' => $item]],
				'requestId' => ['type' => 'string', 'minLength' => 8, 'maxLength' => 128, 'description' => 'The retry key of the batch, when a header cannot be set.'],
			]]]]],
			'responses'   => $response($action === 'delete' ? [] : [$member => $object]) + restapi_openapi_write_errors($errors),
		];
	}
}

/**
 * The batch rpcs of a collection and their messages.
 *
 * @param RestapiResource   $res    Resource.
 * @param RestapiWrite|null $write  Write definition, null when the caller may change nothing.
 * @param string            $msg    Message name.
 * @param string            $plural Plural used in rpc names.
 *
 * @return array{0:string,1:string} Rpcs and messages.
 */
function restapi_proto_batches(array $res, ?array $write, string $msg, string $plural): array {
	$rpcs     = '';
	$messages = '';
	$base     = '/' . RESTAPI_API_VERSION . '/' . $res['path'];
	$counts   = "  int32 success_count = 2;\n  int32 failure_count = 3;\n}\n\n";
	$result   = "  message Result {\n    // HTTP status the item would have had on its own.\n    int32 status = 1;\n    // Set when the item failed: code, message, status and details.\n    google.protobuf.Struct error = 2;\n";

	if (restapi_batch_supported($res, $write, 'batchGet')) {
		$messages .= "message BatchGet{$plural}Request {\n  // Comma separated ids, at most " . RESTAPI_BATCH_MAX_GET . ".\n  string ids = 1 [(google.api.field_behavior) = REQUIRED];\n  google.protobuf.FieldMask read_mask = 2;\n}\n\n";
		$messages .= "message BatchGet{$plural}Response {\n  repeated $msg " . restapi_collection_key($res) . " = 1;\n}\n\n";
		$rpcs .= "  rpc BatchGet$plural(BatchGet{$plural}Request) returns (BatchGet{$plural}Response) {\n    option (google.api.http) = { get: \"$base:batchGet\" };\n  }\n\n";
	}

	if (restapi_batch_supported($res, $write, 'batchExport')) {
		$messages .= "message BatchExport{$plural}Request {\n  // Comma separated ids, at most " . RESTAPI_BATCH_MAX_EXPORT . ".\n  string ids = 1 [(google.api.field_behavior) = REQUIRED];\n  // Comma separated export columns to return for every graph; all by default.\n  string columns = 2;\n" .
			"  // The time window, as in Export{$msg}Request.\n  string timespan = 3;\n  string anchor = 4;\n  string start = 5;\n  string end = 6;\n  int32 rra_id = 7;\n}\n\n";
		$messages .= "message BatchExport{$plural}Response {\n" . $result . "    // Resource name of the graph.\n    string graph = 3;\n    google.protobuf.Struct export = 4;\n  }\n\n  repeated Result results = 1;\n" . $counts;
		$rpcs .= "  // The data behind several graphs over one time window.\n  rpc BatchExport$plural(BatchExport{$plural}Request) returns (BatchExport{$plural}Response) {\n    option (google.api.http) = { get: \"$base:batchExport\" };\n  }\n\n";
	}

	foreach (['Create', 'Update', 'Delete'] as $action) {
		if ($write === null || !restapi_batch_supported($res, $write, 'batch' . $action)) {
			continue;
		}

		$rpc = 'Batch' . $action . $plural;

		$messages .= "message {$rpc}Request {\n  // At most " . RESTAPI_BATCH_MAX_WRITE . '; leave request_id' . ($action === 'Create' ? ' and parent' : '') . " unset in each.\n  repeated {$action}{$msg}Request requests = 1 [(google.api.field_behavior) = REQUIRED];\n  // AIP-155 retry key of the whole batch.\n  string request_id = 2;\n}\n\n";
		$messages .= "message {$rpc}Response {\n" . $result . ($action === 'Delete' ? '' : "    $msg " . restapi_batch_member($res) . " = 3;\n") . "  }\n\n  repeated Result results = 1;\n" . $counts;
		$rpcs .= "  // Not atomic: each item succeeds or fails on its own.\n  rpc $rpc({$rpc}Request) returns ({$rpc}Response) {\n    option (google.api.http) = { post: \"$base:batch$action\" body: \"*\" };\n  }\n\n";
	}

	return [$rpcs, $messages];
}
