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

	$this->config = sys_get_temp_dir() . '/restapi-config-' . bin2hex(random_bytes(6)) . '.php';

	file_put_contents($this->config, "<?php\nreturn ['current' => 1, 'peppers' => [1 => '" . base64_encode(str_repeat('q', 32)) . "']];\n");

	restapi_config(true, $this->config);
});

afterEach(function (): void {
	@unlink($this->config);

	restapi_config(true, '/nonexistent/restapi-config.php');
});

function restapi_test_signed_token(string $payload): string {
	return restapi_base64url($payload) . '.' . restapi_base64url(hash_hmac('sha256', $payload, restapi_page_token_key(), true));
}

function restapi_test_devices(): array {
	$res = restapi_normalize_resource(restapi_core_resources()['devices']);

	return [$res, $res['fields']];
}

function restapi_test_error(callable $fn): RestApiError {
	try {
		$fn();
	} catch (RestApiError $e) {
		return $e;
	}

	throw new RuntimeException('expected a RestApiError');
}

function restapi_test_handler_rows(RestApiContext $context): array {
	$GLOBALS['restapi_test_context'] = $context;

	return [
		['id' => 1, 'name' => 'Inlet', 'temp' => 21.0],
		['id' => 2, 'name' => 'Outlet', 'temp' => 30.5],
		['id' => 3, 'name' => 'Inlet B', 'temp' => 25.0],
		'not a row',
	];
}

describe('read_mask', function () {
	it('uses the default fields and always includes id', function () {
		[$res, $fields] = restapi_test_devices();

		expect(restapi_parse_query($fields, $res, [])['fields'])->toBe($res['default_fields']);
		expect(restapi_parse_query($fields, $res, ['read_mask' => 'description,status,name'])['fields'])->toBe(['id', 'description', 'status']);
	});

	it('expands * to every visible field and returns all fields for a Get', function () {
		[$res, $fields] = restapi_test_devices();

		expect(restapi_parse_query($fields, $res, ['read_mask' => '*'])['fields'])->toBe(array_keys($fields));
		expect(restapi_parse_query($fields, $res, [], true)['fields'])->toBe(array_keys($fields));
	});

	it('refuses fields that are not published, such as SNMP credentials', function (string $field) {
		[$res, $fields] = restapi_test_devices();

		$e = restapi_test_error(fn () => restapi_parse_query($fields, $res, ['read_mask' => 'id,' . $field]));

		expect($e->status)->toBe(400);
		expect($e->reason)->toBe('UNKNOWN_FIELD');
		expect($e->field)->toBe('read_mask');
	})->with(['snmp_community', 'snmp_password', 'snmp_priv_passphrase', 'snmp_username']);

	it('rejects a read_mask that is not a string', function () {
		[$res, $fields] = restapi_test_devices();

		expect(restapi_test_error(fn () => restapi_parse_query($fields, $res, ['read_mask' => ['id']]))->reason)->toBe('INVALID_READ_MASK');
	});
});

describe('request parameters', function () {
	it('rejects parameters of the old conventions and List parameters on a Get', function (array $params, bool $single) {
		[$res, $fields] = restapi_test_devices();

		$e = restapi_test_error(fn () => restapi_parse_query($fields, $res, $params, $single));

		expect($e->reason)->toBe('UNKNOWN_PARAMETER');
		expect($e->field)->toBe((string) array_key_first($params));
	})->with([
		'page'            => [['page' => '2'], false],
		'per_page'        => [['per_page' => '10'], false],
		'offset'          => [['offset' => '10'], false],
		'sort'            => [['sort' => 'id'], false],
		'search'          => [['search' => 'x'], false],
		'fields'          => [['fields' => 'id'], false],
		'filter on a Get' => [['filter' => 'id = 1'], true],
	]);

	it('parses the filter and rejects the old filter[field] form', function () {
		[$res, $fields] = restapi_test_devices();

		expect(restapi_parse_query($fields, $res, ['filter' => 'status = 3'])['filter'])
			->toBe(['op' => 'cmp', 'field' => 'status', 'cmp' => 'eq', 'value' => 3]);

		expect(restapi_parse_query($fields, $res, [])['filter'])->toBeNull();
		expect(restapi_test_error(fn () => restapi_parse_query($fields, $res, ['filter' => ['status' => '3']]))->reason)->toBe('INVALID_FILTER');
	});
});

describe('order_by', function () {
	it('parses directions and falls back to the default order', function () {
		[$res, $fields] = restapi_test_devices();

		expect(restapi_parse_query($fields, $res, ['order_by' => 'availability desc, description'])['sort'])
			->toBe([['availability', 'DESC'], ['description', 'ASC']]);
		expect(restapi_parse_query($fields, $res, ['order_by' => 'status ASC'])['sort'])->toBe([['status', 'ASC']]);
		expect(restapi_parse_query($fields, $res, [])['sort'])->toBe([['description', 'ASC']]);
	});

	it('rejects bad order_by values', function (mixed $order_by) {
		[$res, $fields] = restapi_test_devices();

		$e = restapi_test_error(fn () => restapi_parse_query($fields, $res, ['order_by' => $order_by]));

		expect($e->reason)->toBe('INVALID_ORDER_BY');
		expect($e->field)->toBe('order_by');
	})->with([
		'unpublished field' => ['snmp_community'],
		'unsortable field'  => ['nope'],
		'bad direction'     => ['description sideways'],
		'extra words'       => ['description desc now'],
		'too many fields'   => [implode(',', array_fill(0, 11, 'id'))],
		'not a string'      => [['id']],
	]);
});

describe('JSON names', function () {
	it('derives lowerCamelCase JSON names as protoc does, and back', function () {
		expect(restapi_json_name('host_template_id'))->toBe('hostTemplateId');
		expect(restapi_json_name('snmp_sysName'))->toBe('snmpSysName');
		expect(restapi_json_name('data-source-items'))->toBe('dataSourceItems');
		expect(restapi_json_name('id'))->toBe('id');
		expect(restapi_snake_name('pageSize'))->toBe('page_size');
		expect(restapi_snake_name('rraId'))->toBe('rra_id');
		expect(restapi_snake_name('page_size'))->toBe('page_size');
	});

	it('writes every member as its JSON name but leaves map keys and @type alone', function () {
		$body = restapi_json_keys(restapi_error_body(new RestApiError(429, 'RATE_LIMIT_EXCEEDED', 'slow down', ['limit_level' => 'user'], ['Retry-After' => '30'], 'page_size')));

		expect($body['error']['details'][0])->toBe(['@type' => 'type.googleapis.com/google.rpc.ErrorInfo', 'reason' => 'RATE_LIMIT_EXCEEDED', 'domain' => RESTAPI_ERROR_DOMAIN, 'metadata' => ['limit_level' => 'user']]);
		expect($body['error']['details'][1]['fieldViolations'][0]['field'])->toBe('pageSize');
		expect($body['error']['details'][2])->toBe(['@type' => 'type.googleapis.com/google.rpc.RetryInfo', 'retryDelay' => '30s']);

		$list = restapi_json_keys(restapi_list_response(['name' => 'graphTemplates'], ['data' => [['name' => 'graphTemplates/1', 'graph_count' => 2]], 'total' => 1, 'next_page_token' => '']));

		expect($list)->toBe(['graphTemplates' => [['name' => 'graphTemplates/1', 'graphCount' => 2]], 'nextPageToken' => '', 'totalSize' => 1]);
	});

	it('builds response bodies with JSON names, scrubbed, unless the document keeps its own', function () {
		expect(restapi_response_body(['next_page_token' => 'a', 'snmp_password' => 'x']))->toBe('{"nextPageToken":"a"}');
		expect(restapi_response_body(['x-cacti-plugin' => 'thold'], false))->toBe('{"x-cacti-plugin":"thold"}');
	});

	it('accepts query parameters in camelCase or snake_case, but not both', function () {
		expect(restapi_normalize_params(['pageSize' => '5', 'order_by' => 'id', 'readMask' => 'id', 'filter' => 'x']))
			->toBe(['page_size' => '5', 'order_by' => 'id', 'read_mask' => 'id', 'filter' => 'x']);

		$e = restapi_test_error(fn () => restapi_normalize_params(['pageSize' => '5', 'page_size' => '6']));

		expect([$e->reason, $e->field])->toBe(['DUPLICATE_PARAMETER', 'pageSize']);
	});

	it('accepts field names in either form in read_mask, order_by and filter', function () {
		[$res, $fields] = restapi_test_devices();

		$query = restapi_parse_query($fields, $res, ['read_mask' => 'hostTemplateId,status_text', 'order_by' => 'hostTemplateId desc, status_text', 'filter' => 'hostTemplateId = 3 AND snmpSysName:core']);

		expect($query['fields'])->toBe(['id', 'host_template_id', 'status_text']);
		expect($query['sort'])->toBe([['host_template_id', 'DESC'], ['status_text', 'ASC']]);
		expect($query['filter']['args'][0]['field'])->toBe('host_template_id');
		expect($query['filter']['args'][1]['field'])->toBe('snmp_sysName');
	});

	it('names fields by their JSON names in errors', function () {
		[$res, $fields] = restapi_test_devices();

		$e = restapi_test_error(fn () => restapi_parse_query($fields, $res, ['read_mask' => 'nope']));

		expect($e->getMessage())->toContain('hostTemplateId')->not->toContain('host_template_id');
		expect($e->metadata['valid_fields'])->toContain('statusText');

		$e = restapi_test_error(fn () => restapi_parse_query($fields, $res, ['filter' => 'nope = 1']));

		expect($e->metadata['valid_fields'])->toContain('hostTemplateId');

		$e = restapi_test_error(fn () => restapi_parse_query($fields, $res, ['filter' => 'host_template_id = abc']));

		expect($e->getMessage())->toContain('hostTemplateId must be compared with an integer');

		$e = restapi_test_error(fn () => restapi_parse_query($fields, $res, ['pageSize' => '5']));

		expect($e->getMessage())->toContain('"pageSize"')->toContain('Allowed: filter, orderBy, pageSize, pageToken, skip, readMask, pretty');
	});
});

describe('paging', function () {
	it('defaults, bounds and coerces page_size as AIP-158 asks', function () {
		[$res, $fields] = restapi_test_devices();

		expect(restapi_parse_query($fields, $res, [])['page_size'])->toBe(50);
		expect(restapi_parse_query($fields, $res, ['page_size' => '0'])['page_size'])->toBe(50);
		expect(restapi_parse_query($fields, $res, ['page_size' => '20'])['page_size'])->toBe(20);
		expect(restapi_parse_query($fields, $res, ['page_size' => '5000'])['page_size'])->toBe(500);

		$GLOBALS['restapi_test_settings']['restapi_page_size_default'] = '25';
		$GLOBALS['restapi_test_settings']['restapi_page_size_max']     = '100';

		expect(restapi_parse_query($fields, $res, [])['page_size'])->toBe(25);
		expect(restapi_parse_query($fields, $res, ['page_size' => '101'])['page_size'])->toBe(100);
	});

	it('rejects bad page sizes and skips', function (array $params, string $reason) {
		[$res, $fields] = restapi_test_devices();

		$e = restapi_test_error(fn () => restapi_parse_query($fields, $res, $params));

		expect($e->reason)->toBe($reason);
		expect($e->field)->toBe((string) array_key_first($params));
	})->with([
		'negative page_size' => [['page_size' => '-1'], 'INVALID_PAGE_SIZE'],
		'text page_size'     => [['page_size' => 'ten'], 'INVALID_PAGE_SIZE'],
		'negative skip'      => [['skip' => '-1'], 'INVALID_SKIP'],
		'fractional skip'    => [['skip' => '1.5'], 'INVALID_SKIP'],
		'skip too large'     => [['skip' => '1000000001'], 'INVALID_SKIP'],
	]);

	it('returns any row range with skip', function () {
		[$res, $fields] = restapi_test_devices();

		expect(restapi_parse_query($fields, $res, ['skip' => '200', 'page_size' => '200']))
			->offset->toBe(200)
			->page_size->toBe(200);
	});

	it('round trips a page token bound to the collection, filter and order', function () {
		[$res, $fields] = restapi_test_devices();

		$params = ['filter' => 'status = 3', 'order_by' => 'description'];
		$first  = restapi_parse_query($fields, $res, $params, false, 'devices');
		$token  = restapi_page_token_encode(100, $first['binding']);

		expect($token)->toMatch('/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]{43}$/');
		expect(restapi_parse_query($fields, $res, $params + ['page_token' => $token], false, 'devices')['offset'])->toBe(100);
		expect(restapi_parse_query($fields, $res, $params + ['page_token' => $token, 'skip' => '5'], false, 'devices')['offset'])->toBe(105);

		$e = restapi_test_error(fn () => restapi_parse_query($fields, $res, ['filter' => 'status = 1', 'page_token' => $token], false, 'devices'));

		expect($e->reason)->toBe('PAGE_TOKEN_MISMATCH');
		expect($e->field)->toBe('page_token');
		expect(restapi_test_error(fn () => restapi_parse_query($fields, $res, $params + ['page_token' => $token], false, 'sites'))->reason)->toBe('PAGE_TOKEN_MISMATCH');

		$far = restapi_page_token_encode(RESTAPI_OFFSET_CEILING, $first['binding']);

		expect(restapi_test_error(fn () => restapi_parse_query($fields, $res, $params + ['page_token' => $far, 'skip' => '1'], false, 'devices'))->reason)->toBe('INVALID_SKIP');
	});

	it('rejects page tokens it did not issue or that were altered', function (mixed $token) {
		expect(restapi_test_error(fn () => restapi_page_token_decode($token, 'devices'))->reason)->toBe('INVALID_PAGE_TOKEN');
	})->with([
		'not a string'     => [['x']],
		'bad characters'   => ['abc$.' . str_repeat('a', 43)],
		'too long'         => [str_repeat('a', 214) . '.' . str_repeat('a', 43)],
		'unsigned'         => [rtrim(strtr(base64_encode('{"o":5,"b":"x"}'), '+/', '-_'), '=')],
		'forged signature' => [rtrim(strtr(base64_encode('{"o":5,"b":"x"}'), '+/', '-_'), '=') . '.' . str_repeat('A', 43)],
		'altered offset'   => [fn () => restapi_base64url('{"o":9,"b":"x"}') . '.' . explode('.', restapi_test_signed_token('{"o":5,"b":"x"}'))[1]],
		'signed not json'  => [fn () => restapi_test_signed_token('nope')],
		'negative offset'  => [fn () => restapi_test_signed_token('{"o":-1,"b":"x"}')],
		'string offset'    => [fn () => restapi_test_signed_token('{"o":"5","b":"x"}')],
	]);

	it('signs tokens with a key derived from the pepper', function () {
		$token = restapi_page_token_encode(50, 'devices');

		expect($token)->toMatch('/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]{43}$/');
		expect(restapi_page_token_decode($token, 'devices'))->toBe(50);

		file_put_contents($this->config, "<?php\nreturn ['current' => 1, 'peppers' => [1 => '" . base64_encode(str_repeat('r', 32)) . "']];\n");
		restapi_config(true, $this->config);

		expect(restapi_test_error(fn () => restapi_page_token_decode($token, 'devices'))->reason)->toBe('INVALID_PAGE_TOKEN');

		restapi_config(true, '/nonexistent/restapi-config.php');

		$e = restapi_test_error(fn () => restapi_page_token_encode(50, 'devices'));

		expect([$e->status, $e->reason])->toBe([503, 'API_NOT_CONFIGURED']);
	});

	it('binds the token to the read_mask as well', function () {
		[$res, $fields] = restapi_test_devices();

		$first = restapi_parse_query($fields, $res, ['read_mask' => 'description'], false, 'devices');
		$token = restapi_page_token_encode(10, $first['binding']);

		expect(restapi_parse_query($fields, $res, ['read_mask' => 'id, description', 'page_token' => $token], false, 'devices')['offset'])->toBe(10);
		expect(restapi_test_error(fn () => restapi_parse_query($fields, $res, ['read_mask' => 'status', 'page_token' => $token], false, 'devices'))->reason)->toBe('PAGE_TOKEN_MISMATCH');
	});
});

describe('SQL queries', function () {
	it('binds the filter values and pages with the next page token', function () {
		$seen = [];

		$GLOBALS['restapi_test_db']['assoc'] = function (string $sql, array $params) use (&$seen): array {
			$seen = [$sql, $params];

			return [['id' => '4', 'description' => 'core-1']];
		};
		$GLOBALS['restapi_test_db']['cell'] = '120';

		$res    = restapi_resource('devices');
		$result = restapi_run_query($res, 1, ['filter' => 'status = 3 AND description:core', 'read_mask' => 'description', 'page_size' => '50'], [], false, 'devices');

		expect($seen[0])->toContain('((h.status) = ? AND (h.description) LIKE ?)');
		expect($seen[0])->toContain('LIMIT 0, 50');
		expect($seen[1])->toBe([3, '%core%']);
		expect($result['data'])->toBe([['name' => 'devices/4', 'id' => 4, 'description' => 'core-1']]);
		expect($result['total'])->toBe(120);
		expect(restapi_page_token_decode($result['next_page_token'], $result['query']['binding']))->toBe(50);

		expect(restapi_list_response($res, $result))->toBe([
			'devices'         => $result['data'],
			'next_page_token' => $result['next_page_token'],
			'total_size'      => 120,
		]);
	});

	it('ends with an empty next page token on the last page', function () {
		$GLOBALS['restapi_test_db']['assoc'] = [['id' => '4']];
		$GLOBALS['restapi_test_db']['cell']  = '1';

		expect(restapi_run_query(restapi_resource('devices'), 1, [])['next_page_token'])->toBe('');
	});

	it('returns a Get as the resource itself, or a NOT_FOUND error', function () {
		$GLOBALS['restapi_test_db']['assoc'] = [['id' => '7', 'display_name' => 'Main']];

		$result = restapi_run_query(restapi_resource('sites'), 1, ['read_mask' => 'display_name'], [['id', 'eq', [7]]], true);

		expect($result['data'])->toBe(['name' => 'sites/7', 'id' => 7, 'display_name' => 'Main']);

		$GLOBALS['restapi_test_db']['assoc'] = [];

		$e = restapi_test_error(fn () => restapi_run_query(restapi_resource('sites'), 1, [], [['id', 'eq', [9]]], true));

		expect($e->status)->toBe(404);
		expect($e->reason)->toBe('RESOURCE_NOT_FOUND');
		expect($e->metadata)->toBe(['name' => 'sites/9']);
		expect(restapi_error_body($e)['error']['details'][1])->toBe([
			'@type'         => 'type.googleapis.com/google.rpc.ResourceInfo',
			'resource_type' => 'restapi.cacti.net/Site',
			'resource_name' => 'sites/9',
			'description'   => 'No such Sites or you do not have access to it',
		]);
	});

	it('refuses a relation to a field the resource does not define', function () {
		expect(restapi_test_error(fn () => restapi_run_query(restapi_resource('sites'), 1, [], [['nope', 'eq', [1]]]))->reason)->toBe('RESOURCE_MISCONFIGURED');
	});
});

describe('handler resources', function () {
	it('filters, orders and pages handler rows in PHP and hands the handler simple hints', function () {
		$res = restapi_normalize_resource([
			'name'    => 'probes',
			'path'    => 'plugins/x/probes',
			'scope'   => 'plugin:x',
			'plugin'  => 'x',
			'handler' => 'restapi_test_handler_rows',
			'fields'  => [
				'id'   => ['type' => 'int'],
				'name' => ['type' => 'string', 'search' => true],
				'temp' => ['type' => 'float'],
			],
			'default_sort' => '-temp',
		]);

		$result = restapi_run_query($res, 1, ['filter' => 'temp >= 22 inlet', 'read_mask' => 'display_name,temp'], [], false, 'plugins/x/probes');

		expect($result['data'])->toBe([['name' => 'plugins/x/probes/3', 'id' => 3, 'display_name' => 'Inlet B', 'temp' => 25.0]]);
		expect($result['total'])->toBe(1);
		expect($GLOBALS['restapi_test_context']->filters())->toBe([['temp', 'gte', [22.0]]]);
		expect($GLOBALS['restapi_test_context']->search())->toBe('inlet');

		$all = restapi_run_query($res, 1, ['page_size' => '1'], [], false, 'plugins/x/probes');

		expect(array_column($all['data'], 'id'))->toBe([2]);
		expect($all['next_page_token'])->not->toBe('');
	});

	it('keeps rows in the handler order when nothing is ordered', function () {
		$rows  = [['id' => 2], ['id' => 1]];
		$query = ['filter' => null, 'sort' => [], 'offset' => 0, 'page_size' => 10];

		expect(restapi_filter_rows($rows, [], $query))->toBe([$rows, 2]);

		$query['sort'] = [['id', 'ASC'], ['x', 'ASC']];

		expect(restapi_filter_rows([['id' => 1, 'x' => 2], ['id' => 1, 'x' => 1]], [], $query)[0])->toBe([['id' => 1, 'x' => 1], ['id' => 1, 'x' => 2]]);
	});
});

describe('page size settings', function () {
	it('keeps the default within the maximum', function () {
		$GLOBALS['restapi_test_settings']['restapi_page_size_default'] = '800';
		$GLOBALS['restapi_test_settings']['restapi_page_size_max']     = '200';

		expect(restapi_page_size_limits())->toBe(['default' => 200, 'max' => 200]);
	});

	it('saves valid values from the Limits tab', function () {
		expect(restapi_page_size_save('0100', '1000'))->toBeTrue();
		expect(restapi_page_size_limits())->toBe(['default' => 100, 'max' => 1000]);
	});

	it('refuses values out of range or a default above the maximum', function (mixed $default, mixed $max) {
		expect(restapi_page_size_save($default, $max))->toBeFalse();
		expect($GLOBALS['restapi_test_settings']['restapi_page_size_max'])->toBe('500');
	})->with([
		'default above max' => ['600', '500'],
		'zero'              => ['0', '500'],
		'over the ceiling'  => ['50', '10001'],
		'not a number'      => ['abc', '500'],
		'not scalar'        => [['50'], '500'],
	]);

	it('names page_size on the Settings tab', function () {
		$GLOBALS['restapi_test_page'] = 'settings.php';
		$GLOBALS['tabs']              = [];
		$GLOBALS['settings']          = [];

		restapi_config_settings();

		expect($GLOBALS['settings']['restapi']['restapi_page_size_default']['description'])->toContain('pageSize');
		expect($GLOBALS['settings']['restapi']['restapi_page_size_max']['description'])->toContain('pageSize');

		unset($GLOBALS['restapi_test_page'], $GLOBALS['tabs'], $GLOBALS['settings']);
	});
});

describe('row formatting', function () {
	it('casts declared types and nulls zero dates', function () {
		[$res, $fields] = restapi_test_devices();

		$row = restapi_format_row(
			['id' => '7', 'disabled' => '1', 'availability' => '99.5', 'status_fail_date' => '0000-00-00 00:00:00', 'description' => 42],
			$fields,
			['id', 'disabled', 'availability', 'status_fail_date', 'description']
		);

		expect($row)->toBe(['id' => 7, 'disabled' => true, 'availability' => 99.5, 'status_fail_date' => null, 'description' => '42']);
	});

	it('names rows after their collection unless the collection has no Get', function () {
		expect(restapi_add_name(['id' => 5, 'x' => 1], ['path' => 'plugins/a/b', 'item' => true]))->toBe(['name' => 'plugins/a/b/5', 'id' => 5, 'x' => 1]);
		expect(restapi_add_name(['id' => 5], ['path' => 'b', 'item' => false]))->toBe(['id' => 5]);
		expect(restapi_add_name(['x' => 1], ['path' => 'b', 'item' => true]))->toBe(['x' => 1]);
		expect(restapi_collection_key(['name' => 'graphTemplates']))->toBe('graph_templates');
	});
});
