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
		expect(restapi_test_route('plugins/backup/backups')['type'])->toBe('list');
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
		['graph-templates/12:listColumns', 'template-columns', 1, '/graph-templates/{id}:listColumns'],
	]);

	it('rejects unknown paths and methods with a reason', function (string $path, int $status, string $reason) {
		$e = restapi_test_route_error($path);

		expect([$e->status, $e->reason])->toBe([$status, $reason]);
	})->with([
		'old image path'        => ['graphs/12/image', 404, 'UNKNOWN_PATH'],
		'unknown method'        => ['graphs/12:explode', 404, 'UNKNOWN_METHOD'],
		'method on a list'      => ['graphs:render', 404, 'UNKNOWN_METHOD'],
		'method on a device'    => ['devices/12:render', 404, 'UNKNOWN_METHOD'],
		'method on a child'     => ['devices/12/graphs:render', 404, 'UNKNOWN_METHOD'],
		'method on a plugin'    => ['plugins/backup/backups/1:render', 404, 'UNKNOWN_METHOD'],
		'meta with a method'    => ['me:get', 404, 'UNKNOWN_COLLECTION'],
		'unknown collection'    => ['nope', 404, 'UNKNOWN_COLLECTION'],
		'short plugin path'     => ['plugins/backup', 404, 'UNKNOWN_COLLECTION'],
		'id not a number'       => ['devices/abc', 400, 'INVALID_RESOURCE_ID'],
		'id too long'           => ['devices/12345678901', 400, 'INVALID_RESOURCE_ID'],
		'unknown child'         => ['devices/12/nope', 404, 'UNKNOWN_PATH'],
	]);

	it('names the problem with an item path', function () {
		$e = restapi_item_error(['item' => false, 'title' => 'Interfaces', 'path' => 'plugins/mikrotik/interfaces']);

		expect([$e->status, $e->reason])->toBe([404, 'NO_ITEM_ENDPOINT']);
		expect($e->getMessage())->toContain('?filter=host_id=12');

		$e = restapi_item_error(['item' => true, 'title' => 'Devices', 'path' => 'devices']);

		expect([$e->status, $e->reason, $e->field])->toBe([400, 'INVALID_RESOURCE_ID', 'name']);
		expect(restapi_unknown_method(str_repeat('x', 100))->getMessage())->toContain(':' . str_repeat('x', 64) . '"');
	});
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
