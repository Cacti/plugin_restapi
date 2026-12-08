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

/*
 * End to end: real HTTP requests to api.php served by a web server for this
 * Cacti. Set RESTAPI_E2E_BASE to the API base URL, for example
 * http://127.0.0.1:8080/cacti/plugins/restapi/api.php/v1; without it these
 * tests are skipped. A key for the admin account is created and removed.
 */

/**
 * Make a request.
 *
 * @param string               $path    Path below the API base, or an absolute URL.
 * @param array<string,string> $headers Request headers; Authorization is added unless given.
 * @param string               $method  HTTP method.
 *
 * @return array{status:int,headers:array<string,string>,body:string,json:mixed}
 */
function restapi_e2e(string $path, array $headers = [], string $method = 'GET'): array {
	if (!array_key_exists('Authorization', $headers)) {
		$headers['Authorization'] = 'Bearer ' . $GLOBALS['restapi_e2e_key'];
	}

	$lines = [];

	foreach ($headers as $name => $value) {
		if ($value !== '') {
			$lines[] = $name . ': ' . $value;
		}
	}

	$context = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $lines), 'ignore_errors' => true, 'timeout' => 30]]);
	$url     = str_starts_with($path, 'http') ? $path : getenv('RESTAPI_E2E_BASE') . $path;
	$body    = (string) @file_get_contents($url, false, $context);
	$status  = 0;
	$out     = [];

	foreach ($http_response_header ?? [] as $line) {
		if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
			$status = (int) $m[1];
			$out    = [];
		} elseif (strpos($line, ':') !== false) {
			[$name, $value]           = explode(':', $line, 2);
			$out[strtolower($name)]   = trim($value);
		}
	}

	return ['status' => $status, 'headers' => $out, 'body' => $body, 'json' => json_decode($body, true)];
}

/**
 * The ErrorInfo reason of an error response.
 *
 * @param array{json:mixed} $response Response.
 *
 * @return string
 */
function restapi_e2e_reason(array $response): string {
	return (string) ($response['json']['error']['details'][0]['reason'] ?? '');
}

beforeAll(function (): void {
	if (getenv('RESTAPI_E2E_BASE') === false) {
		return;
	}

	$key = restapi_key_create(1, 'e2e-' . bin2hex(random_bytes(3)), 1, '*', '', 1);

	$GLOBALS['restapi_e2e_id']   = is_array($key) ? $key['id'] : 0;
	$GLOBALS['restapi_e2e_key']  = is_array($key) ? $key['token'] : '';
	$GLOBALS['restapi_e2e_cors'] = read_config_option('restapi_cors_origins', true);
});

afterAll(function (): void {
	if (!empty($GLOBALS['restapi_e2e_id'])) {
		db_execute_prepared('DELETE FROM plugin_restapi_keys WHERE id = ?', [$GLOBALS['restapi_e2e_id']]);
		set_config_option('restapi_cors_origins', (string) ($GLOBALS['restapi_e2e_cors'] ?? ''));
	}
});

beforeEach(function (): void {
	if (getenv('RESTAPI_E2E_BASE') === false) {
		$this->markTestSkipped('RESTAPI_E2E_BASE is not set');
	}
});

describe('HTTP: authentication and read-only methods', function () {
	it('refuses a missing or unknown key with google.rpc.Status', function () {
		$missing = restapi_e2e('/version', ['Authorization' => '']);

		expect($missing['status'])->toBe(401);
		expect($missing['json']['error']['status'])->toBe('UNAUTHENTICATED');
		expect(restapi_e2e_reason($missing))->toBe('API_KEY_MISSING');
		expect($missing['headers']['www-authenticate'])->toContain('Bearer');

		$bad = restapi_e2e('/me', ['Authorization' => 'Bearer cacti_00000000_' . str_repeat('A', 43)]);

		expect([$bad['status'], restapi_e2e_reason($bad)])->toBe([401, 'API_KEY_INVALID']);
	});

	it('answers writes with 405 UNIMPLEMENTED', function (string $method) {
		$response = restapi_e2e('/devices', [], $method);

		expect($response['status'])->toBe(405);
		expect($response['json']['error']['status'])->toBe('UNIMPLEMENTED');
		expect($response['headers']['allow'])->toBe('GET, HEAD, OPTIONS');
	})->with(['POST', 'PATCH', 'DELETE']);

	it('serves the meta endpoints', function () {
		expect(restapi_e2e('/version')['json'])->toHaveKeys(['api', 'plugin', 'cacti']);
		expect(restapi_e2e('/me')['json'])->toHaveKeys(['user', 'key', 'rateLimits', 'resources']);
		expect(restapi_e2e('/openapi.json')['json']['openapi'])->toBe('3.1.0');
		expect(restapi_e2e('/restapi.proto')['body'])->toContain('rpc ListDevices(ListDevicesRequest) returns (ListDevicesResponse)');
		expect(restapi_e2e('/timespans')['json'])->toHaveKey('timespans');
	});
});

describe('HTTP: JSON names and parameters', function () {
	it('writes lowerCamelCase members and accepts both parameter spellings', function () {
		$camel = restapi_e2e('/devices?pageSize=1&readMask=id,hostTemplateId');
		$snake = restapi_e2e('/devices?page_size=1&read_mask=id,host_template_id');

		expect($camel['status'])->toBe(200);
		expect($camel['json'])->toHaveKeys(['devices', 'nextPageToken', 'totalSize']);
		expect($camel['json']['devices'][0] ?? ['name' => '', 'id' => 0, 'hostTemplateId' => 0])->toHaveKeys(['name', 'id', 'hostTemplateId']);
		expect($snake['body'])->toBe($camel['body']);

		$dup = restapi_e2e('/devices?pageSize=1&page_size=2');

		expect([$dup['status'], restapi_e2e_reason($dup)])->toBe([400, 'DUPLICATE_PARAMETER']);
		expect($dup['json']['error']['details'][1]['fieldViolations'][0]['field'])->toBe('pageSize');
	});

	it('refuses old conventions, bad filters and credential fields', function (string $query, string $reason) {
		$response = restapi_e2e('/devices?' . $query);

		expect([$response['status'], restapi_e2e_reason($response)])->toBe([400, $reason]);
	})->with([
		'old paging'        => ['offset=1&page=2', 'UNKNOWN_PARAMETER'],
		'filter syntax'     => ['filter=' . rawurlencode('status = ('), 'INVALID_FILTER'],
		'credential filter' => ['filter=' . rawurlencode('snmp_community = public'), 'UNKNOWN_FIELD'],
		'credential mask'   => ['readMask=snmp_community', 'UNKNOWN_FIELD'],
		'bad page token'    => ['pageToken=nope', 'INVALID_PAGE_TOKEN'],
	]);

	it('pages with a signed token and refuses a forged one', function () {
		$first = restapi_e2e('/devices?pageSize=1&orderBy=id');
		$token = (string) ($first['json']['nextPageToken'] ?? '');

		if ($token === '') {
			$this->markTestSkipped('needs at least two devices');
		}

		expect(restapi_e2e('/devices?pageSize=1&orderBy=id&pageToken=' . rawurlencode($token))['status'])->toBe(200);

		$forged = restapi_e2e('/devices?pageSize=1&orderBy=id&pageToken=' . rawurlencode(explode('.', $token)[0] . '.' . str_repeat('A', 43)));

		expect([$forged['status'], restapi_e2e_reason($forged)])->toBe([400, 'INVALID_PAGE_TOKEN']);
	});

	it('runs an AIP-160 filter and never returns credentials', function () {
		expect(restapi_e2e('/devices?filter=' . rawurlencode('(status = 3 OR status = 1) AND NOT disabled = true AND site != null OR site = null'))['status'])->toBe(200);
		expect(restapi_e2e('/devices?readMask=*')['body'])->not->toMatch('/snmp_?community|snmp_?password|passphrase/i');
	});

	it('names a missing resource with ResourceInfo and answers 304 to a matching ETag', function () {
		$missing = restapi_e2e('/devices/999999999');

		expect($missing['status'])->toBe(404);
		expect($missing['json']['error']['details'][1])->toMatchArray(['@type' => 'type.googleapis.com/google.rpc.ResourceInfo', 'resourceName' => 'devices/999999999']);

		$first = restapi_e2e('/version');

		expect(restapi_e2e('/version', ['If-None-Match' => $first['headers']['etag']])['status'])->toBe(304);
	});
});

describe('HTTP: collections added for read-only parity', function () {
	it('reads a graph through its device, custom methods included', function () {
		$list  = restapi_e2e('/graphs?pageSize=1&readMask=id,hostId&filter=' . rawurlencode('hostId > 0'));
		$graph = $list['json']['graphs'][0] ?? null;

		if ($graph === null) {
			$this->markTestSkipped('needs a graph on a device');
		}

		$nested = restapi_e2e('/devices/' . $graph['hostId'] . '/graphs/' . $graph['id']);

		expect($nested['status'])->toBe(200);
		expect($nested['json']['name'])->toBe('graphs/' . $graph['id']);
		expect(restapi_e2e('/devices/' . $graph['hostId'] . '/graphs/' . $graph['id'] . ':listColumns')['json']['graph'])->toBe('graphs/' . $graph['id']);

		$elsewhere = restapi_e2e('/devices/999999999/graphs/' . $graph['id']);

		expect([$elsewhere['status'], restapi_e2e_reason($elsewhere)])->toBe([404, 'RESOURCE_NOT_FOUND']);
	});

	it('lists plugins by directory and the caller\'s own keys without secrets', function () {
		$plugin = restapi_e2e('/plugins/restapi');

		expect($plugin['json'])->toMatchArray(['name' => 'plugins/restapi', 'id' => 'restapi', 'enabled' => true]);

		$keys = restapi_e2e('/keys?readMask=*');

		expect(array_column($keys['json']['keys'], 'id'))->toContain($GLOBALS['restapi_e2e_id']);
		expect($keys['body'])->not->toContain('secret')->not->toContain(substr($GLOBALS['restapi_e2e_key'], 15));
	});

	it('answers CORS only for listed origins, preflight included', function () {
		set_config_option('restapi_cors_origins', 'https://grafana.example.com');

		$allowed   = restapi_e2e('/version', ['Origin' => 'https://grafana.example.com']);
		$other     = restapi_e2e('/version', ['Origin' => 'https://elsewhere.example.com']);
		$preflight = restapi_e2e('/devices', ['Authorization' => '', 'Origin' => 'https://grafana.example.com', 'Access-Control-Request-Method' => 'GET'], 'OPTIONS');

		expect($allowed['headers']['access-control-allow-origin'])->toBe('https://grafana.example.com');
		expect($allowed['headers']['vary'])->toContain('Origin');
		expect($other['headers'])->not->toHaveKey('access-control-allow-origin');
		expect($preflight['status'])->toBe(204);
		expect($preflight['headers'])->toMatchArray(['access-control-allow-methods' => 'GET, HEAD, OPTIONS', 'access-control-allow-headers' => 'Authorization, If-None-Match']);
	});
});
