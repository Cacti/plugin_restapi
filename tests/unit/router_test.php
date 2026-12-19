<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
*/

beforeEach(function (): void {
	restapi_test_reset();
});
function restapi_test_route(string $path): array {
	return restapi_route(array_values(array_filter(explode('/', $path), 'restapi_is_nonempty_string')));
}

function restapi_test_route_error(string $path): RestApiError {
	try {
		restapi_test_route($path);
	} catch (RestApiError $e) {
		return $e;
	}

	throw new RuntimeException('expected a RestApiError for ' . $path);
}

describe('routing', function () {
	it('routes the meta endpoints, including the protobuf description', function (string $path, string $type) {
		expect(restapi_test_route($path)['type'])->toBe($type);
	})->with([
		['', 'index'],
		['me', 'me'],
		['openapi.json', 'openapi'],
		['restapi.proto', 'proto'],
		['timespans', 'timespans'],
		['resources', 'resources'],
		['resources/devices', 'resource-one'],
	]);

	it('routes List, Get and nested List methods', function () {
		expect(restapi_test_route('devices'))->type->toBe('list')->label->toBe('/devices');
		expect(restapi_test_route('devices/12'))->type->toBe('item')->id->toBe(12);
		expect(restapi_test_route('devices/12/graphs'))->type->toBe('child')->child->toBe('graphs')->label->toBe('/devices/{id}/graphs');
		expect(restapi_test_route('devices/12/dataSources'))->type->toBe('child')->child->toBe('dataSources');
		expect(restapi_test_route('plugins/backup/backups')['type'])->toBe('list');
	});

	it('routes the plugins collection beside the collections plugins publish', function () {
		expect(restapi_test_route('plugins'))->type->toBe('list')->label->toBe('/plugins');
		expect(restapi_test_route('plugins/backup'))->type->toBe('item')->id->toBe('backup');
		expect(restapi_test_route('plugins/backup/backups/3'))->type->toBe('item')->id->toBe(3);
	});

	it('reads a child through its parent, custom methods included', function () {
		$route = restapi_test_route('devices/12/graphs/40');

		expect($route)->type->toBe('item')->id->toBe(40)->label->toBe('/devices/{id}/graphs/{id}');
		expect($route['res']['path'])->toBe('graphs');
		expect($route['parent'])->id->toBe(12)->field->toBe('host_id')->child->toBe('graphs');

		expect(restapi_test_route('devices/12/graphs/40:render'))->type->toBe('graph-render')->cost->toBe(10)->label->toBe('/devices/{id}/graphs/{id}:render');
	});

	it('routes the AIP-136 custom methods with their cost', function (string $path, string $type, int $cost, string $label) {
		expect(restapi_test_route($path))
			->type->toBe($type)
			->id->toBe(12)
			->cost->toBe($cost)
			->label->toBe($label);
	})->with([
		['graphs/12:render', 'graph-render', 10, '/graphs/{id}:render'],
		['graphs/12:export', 'graph-export', 5, '/graphs/{id}:export'],
		['graphs/12:listColumns', 'graph-columns', 1, '/graphs/{id}:listColumns'],
		['graphTemplates/12:listColumns', 'template-columns', 1, '/graphTemplates/{id}:listColumns'],
	]);

	it('rejects unknown paths and methods with a reason', function (string $path, int $status, string $reason) {
		$e = restapi_test_route_error($path);

		expect([$e->status, $e->reason])->toBe([$status, $reason]);
	})->with([
		'old image path'         => ['graphs/12/image', 404, 'UNKNOWN_PATH'],
		'unknown method'         => ['graphs/12:explode', 404, 'UNKNOWN_METHOD'],
		'method on a list'       => ['graphs:render', 404, 'UNKNOWN_METHOD'],
		'method on a device'     => ['devices/12:render', 404, 'UNKNOWN_METHOD'],
		'method on a child'      => ['devices/12/graphs:render', 404, 'UNKNOWN_METHOD'],
		'method on a plugin'     => ['plugins/backup/backups/1:render', 404, 'UNKNOWN_METHOD'],
		'meta with a method'     => ['me:get', 404, 'UNKNOWN_COLLECTION'],
		'unknown collection'     => ['nope', 404, 'UNKNOWN_COLLECTION'],
		'old kebab collection'   => ['data-sources', 404, 'UNKNOWN_COLLECTION'],
		'bad plugin id'          => ['plugins/Bad-Name', 400, 'INVALID_RESOURCE_ID'],
		'id not a number'        => ['devices/abc', 400, 'INVALID_RESOURCE_ID'],
		'id too long'            => ['devices/12345678901', 400, 'INVALID_RESOURCE_ID'],
		'unknown child'          => ['devices/12/nope', 404, 'UNKNOWN_PATH'],
		'nested id not a number' => ['devices/12/graphs/abc', 400, 'INVALID_RESOURCE_ID'],
		'nested unknown method'  => ['devices/12/graphs/40:explode', 404, 'UNKNOWN_METHOD'],
		'below a nested item'    => ['devices/12/graphs/40/items', 404, 'UNKNOWN_PATH'],
	]);

	it('names the problem with an item path', function () {
		$e = restapi_item_error(['item' => false, 'title' => 'Interfaces', 'path' => 'plugins/mikrotik/interfaces']);

		expect([$e->status, $e->reason])->toBe([404, 'NO_ITEM_ENDPOINT']);
		expect($e->getMessage())->toContain('?filter=hostId=12');

		$e = restapi_item_error(['item' => true, 'title' => 'Devices', 'path' => 'devices']);

		expect([$e->status, $e->reason, $e->field])->toBe([400, 'INVALID_RESOURCE_ID', 'name']);
		expect(restapi_item_error(['item' => true, 'title' => 'Plugins', 'path' => 'plugins', 'id_pattern' => '/^[a-z]+$/'])->getMessage())->toContain('list plugins for the valid ids');
		expect(restapi_unknown_method(str_repeat('x', 100))->getMessage())->toContain(':' . str_repeat('x', 64) . '"');
	});

	it('finds a nested child only under its own parent, by the name the caller used', function () {
		// device 12 has graph 40 but not graph 41
		$GLOBALS['restapi_test_db']['assoc'] = function (string $sql, array $params): array {
			return in_array(41, $params, true) ? [] : [['id' => 1]];
		};

		restapi_require_child(restapi_test_route('devices/12/graphs/40'), 1);

		$e = null;

		try {
			restapi_require_child(restapi_test_route('devices/12/graphs/41'), 1);
		} catch (RestApiError $e) {
		}

		expect($e)->not->toBeNull();
		expect([$e->status, $e->reason, $e->resource_info['resource_name']])->toBe([404, 'RESOURCE_NOT_FOUND', 'devices/12/graphs/41']);
	});
});

describe('CORS', function () {
	it('reads origins one per line and ignores malformed entries', function () {
		expect(restapi_cors_origins("https://Grafana.example.com/\nhttp://10.0.0.5:3000, ftp://x\n*\nnot a url"))
			->toBe(['https://grafana.example.com', 'http://10.0.0.5:3000', '*']);
	});

	it('answers only listed origins, never with credentials', function () {
		$setting = "https://grafana.example.com\nhttps://ops.example.com";

		expect(restapi_cors_headers('', $setting, false))->toBe([]);
		expect(restapi_cors_headers('https://evil.example.com', $setting, false))->toBe([]);
		expect(restapi_cors_headers('https://grafana.example.com', '', false))->toBe([]);

		$headers = restapi_cors_headers('https://grafana.example.com', $setting, false);

		expect($headers['Access-Control-Allow-Origin'])->toBe('https://grafana.example.com');
		expect($headers['Access-Control-Expose-Headers'])->toContain('RateLimit-Remaining')->toContain('ETag');
		expect($headers)->not->toHaveKey('Access-Control-Allow-Methods')->not->toHaveKey('Access-Control-Allow-Credentials');
	});

	it('allows any origin with * and describes the methods and write headers on a preflight', function () {
		$headers = restapi_cors_headers('https://anything.example', '*', true);

		expect($headers)
			->toMatchArray(['Access-Control-Allow-Origin' => '*', 'Access-Control-Allow-Methods' => 'GET, HEAD, POST, PATCH, DELETE, OPTIONS', 'Access-Control-Allow-Headers' => 'Authorization, Content-Type, If-Match, If-None-Match, Idempotency-Key', 'Access-Control-Max-Age' => '600']);
		expect($headers['Access-Control-Expose-Headers'])->toContain('Idempotent-Replayed');
	});
});

describe('routing of changes', function () {
	it('routes Create, Update, Delete and custom methods by HTTP method', function (string $http, string $path, string $type, int $cost, string $label) {
		expect(restapi_route(array_values(array_filter(explode('/', $path), 'restapi_is_nonempty_string')), $http))
			->type->toBe($type)
			->cost->toBe($cost)
			->label->toBe($label);
	})->with([
		'create'              => ['POST', 'devices', 'create', 5, 'POST /devices'],
		'create under parent' => ['POST', 'trees/3/items', 'create', 5, 'POST /trees/{id}/items'],
		'update'              => ['PATCH', 'devices/12', 'update', 5, 'PATCH /devices/{id}'],
		'delete'              => ['DELETE', 'sites/4', 'delete', 5, 'DELETE /sites/{id}'],
		'sync method'         => ['POST', 'devices/12:disable', 'write-method', 5, 'POST /devices/{id}:disable'],
		'long-running method' => ['POST', 'devices/12:reindex', 'write-method', 10, 'POST /devices/{id}:reindex'],
		'nested delete'       => ['DELETE', 'devices/12/graphs/40', 'delete', 5, 'DELETE /devices/{id}/graphs/{id}'],
		'head is a read'      => ['HEAD', 'devices/12', 'item', 1, '/devices'],
	]);

	it('sets the parent of a child created under it', function () {
		$route = restapi_route(['trees', '3', 'items'], 'POST');

		expect($route['res']['path'])->toBe('treeItems');
		expect($route['parent'])->toMatchArray(['id' => 3, 'field' => 'tree_id', 'child' => 'items']);
		expect(restapi_route(['devices', '12:reindex'], 'POST')['method'])->toBe('reindex');
	});

	it('answers 405 with the methods a path allows', function (string $http, string $path, string $allow) {
		try {
			restapi_route(array_values(array_filter(explode('/', $path), 'restapi_is_nonempty_string')), $http);
		} catch (RestApiError $e) {
			expect([$e->status, $e->reason])->toBe([405, 'METHOD_NOT_ALLOWED']);
			expect($e->headers['Allow'])->toBe($allow);

			return;
		}

		throw new RuntimeException('expected 405');
	})->with([
		'write to the index'          => ['POST', '', 'GET, HEAD, OPTIONS'],
		'write to a meta endpoint'    => ['POST', 'me', 'GET, HEAD, OPTIONS'],
		'write to resources'          => ['DELETE', 'resources/devices', 'GET, HEAD, OPTIONS'],
		'create where not supported'  => ['POST', 'pollers', 'GET, HEAD, OPTIONS'],
		'update a collection'         => ['PATCH', 'devices', 'GET, POST, HEAD, OPTIONS'],
		'post to an item'             => ['POST', 'devices/12', 'GET, PATCH, DELETE, HEAD, OPTIONS'],
		'update without an Update'    => ['PATCH', 'graphs/40', 'GET, DELETE, HEAD, OPTIONS'],
		'read-only collection item'   => ['DELETE', 'pollers/1', 'GET, HEAD, OPTIONS'],
		'GET a change method'         => ['GET', 'devices/12:reindex', 'POST, OPTIONS'],
		'POST a read method'          => ['POST', 'graphs/40:render', 'GET, HEAD, OPTIONS'],
		'create under a plugin child' => ['POST', 'plugins/backup/backups', 'GET, HEAD, OPTIONS'],
		'create a nested read-only'   => ['POST', 'devices/12/dataSources', 'GET, HEAD, OPTIONS'],
	]);
});

describe('authentication errors', function () {
	it('gives each key failure its own reason', function (string $failure, string $reason) {
		$e = restapi_auth_error($failure);

		expect([$e->status, $e->reason])->toBe([401, $reason]);
		expect($e->headers['WWW-Authenticate'])->toContain('invalid_token');
	})->with([
		['expired', 'API_KEY_EXPIRED'],
		['revoked', 'API_KEY_REVOKED'],
		['cidr', 'API_KEY_ADDRESS_DENIED'],
		['user_disabled', 'ACCOUNT_DISABLED'],
		['blocked', 'ACCOUNT_BLOCKED'],
		['no_realm', 'API_REALM_MISSING'],
		['unconfigured', 'API_NOT_CONFIGURED'],
		['invalid', 'API_KEY_INVALID'],
	]);
});
