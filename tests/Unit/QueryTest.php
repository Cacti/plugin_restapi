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

describe('query parsing', function () {
	it('uses the default fields and always includes id', function () {
		[$res, $fields] = restapi_test_devices();

		$q = restapi_parse_query($fields, $res, []);
		expect($q['fields'])->toBe($res['default_fields']);

		$q = restapi_parse_query($fields, $res, ['fields' => 'description,status']);
		expect($q['fields'])->toBe(['id', 'description', 'status']);
	});

	it('expands * to every visible field and returns all fields for single items', function () {
		[$res, $fields] = restapi_test_devices();

		expect(restapi_parse_query($fields, $res, ['fields' => '*'])['fields'])->toBe(array_keys($fields));
		expect(restapi_parse_query($fields, $res, [], true)['fields'])->toBe(array_keys($fields));
	});

	it('refuses fields that are not published, such as SNMP credentials', function (string $field) {
		[$res, $fields] = restapi_test_devices();

		$e = restapi_test_error(fn () => restapi_parse_query($fields, $res, ['fields' => 'id,' . $field]));

		expect($e->status)->toBe(400);
	})->with(['snmp_community', 'snmp_password', 'snmp_priv_passphrase', 'snmp_username']);

	it('parses equality, list, comparison and pattern filters', function () {
		[$res, $fields] = restapi_test_devices();

		$q = restapi_parse_query($fields, $res, ['filter' => [
			'host_template_id' => '5,7',
			'location'         => 'NYC, Floor 2',
			'last_updated'     => ['gte' => '2026-12-01'],
			'description'      => ['like' => 'core-*_1%'],
			'disabled'         => 'false',
		]]);

		expect($q['filters'])->toBe([
			['host_template_id', 'in', [5, 7]],
			['location', 'eq', ['NYC, Floor 2']],
			['last_updated', 'gte', ['2026-12-01 00:00:00']],
			['description', 'like', ['core-%\\_1\\%']],
			['disabled', 'eq', [0]],
		]);
	});

	it('rejects bad filters with a 400', function (array $filter) {
		[$res, $fields] = restapi_test_devices();

		expect(restapi_test_error(fn () => restapi_parse_query($fields, $res, ['filter' => $filter]))->status)->toBe(400);
	})->with([
		'unknown field'      => [['snmp_community' => 'public']],
		'unsupported op'     => [['description' => ['gt' => 'a']]],
		'not an integer'     => [['id' => 'abc']],
		'not a boolean'      => [['disabled' => 'maybe']],
		'not filterable'     => [['notes' => 'x']],
		'nested value'       => [['id' => ['eq' => ['1']]]],
		'too many in values' => [['id' => ['in' => implode(',', range(1, 101))]]],
	]);

	it('parses sort direction and rejects unknown sort fields', function () {
		[$res, $fields] = restapi_test_devices();

		expect(restapi_parse_query($fields, $res, ['sort' => '-availability,description'])['sort'])
			->toBe([['availability', 'DESC'], ['description', 'ASC']]);

		expect(restapi_test_error(fn () => restapi_parse_query($fields, $res, ['sort' => 'snmp_community']))->status)->toBe(400);
	});

	it('bounds paging and rejects unknown parameters', function () {
		[$res, $fields] = restapi_test_devices();

		expect(restapi_parse_query($fields, $res, ['page' => '3', 'per_page' => '20']))
			->page->toBe(3)
			->per_page->toBe(20);

		expect(restapi_test_error(fn () => restapi_parse_query($fields, $res, ['per_page' => '501']))->status)->toBe(400);
		expect(restapi_test_error(fn () => restapi_parse_query($fields, $res, ['page' => '0']))->status)->toBe(400);
		expect(restapi_test_error(fn () => restapi_parse_query($fields, $res, ['page' => '99999999999999999999']))->status)->toBe(400);
		expect(restapi_test_error(fn () => restapi_parse_query($fields, $res, ['start' => '5']))->status)->toBe(400);
	});

	it('returns any row range with offset and limit', function () {
		[$res, $fields] = restapi_test_devices();

		expect(restapi_parse_query($fields, $res, ['offset' => '200', 'limit' => '200']))
			->offset->toBe(200)
			->per_page->toBe(200)
			->page->toBe(2)
			->paging->toBe('offset');

		expect(restapi_parse_query($fields, $res, ['offset' => '199']))
			->offset->toBe(199)
			->per_page->toBe(50)
			->page->toBe(4);

		expect(restapi_parse_query($fields, $res, ['limit' => '10']))
			->offset->toBe(0)
			->per_page->toBe(10);

		expect(restapi_parse_query($fields, $res, ['page' => '3', 'per_page' => '20']))
			->offset->toBe(40)
			->paging->toBe('page');
	});

	it('rejects bad offsets and limits, and mixing them with page and per_page', function (array $params) {
		[$res, $fields] = restapi_test_devices();

		expect(restapi_test_error(fn () => restapi_parse_query($fields, $res, $params))->status)->toBe(400);
	})->with([
		'limit over max'      => [['limit' => '501']],
		'zero limit'          => [['limit' => '0']],
		'negative offset'     => [['offset' => '-1']],
		'offset not integer'  => [['offset' => '1.5']],
		'offset too large'    => [['offset' => '1000000001']],
		'offset with page'    => [['offset' => '10', 'page' => '2']],
		'limit with per_page' => [['limit' => '10', 'per_page' => '10']],
	]);

	it('follows the configured default and maximum page size', function () {
		[$res, $fields] = restapi_test_devices();

		$GLOBALS['restapi_test_settings']['restapi_page_size_default'] = '25';
		$GLOBALS['restapi_test_settings']['restapi_page_size_max']     = '100';

		expect(restapi_parse_query($fields, $res, [])['per_page'])->toBe(25);
		expect(restapi_parse_query($fields, $res, ['limit' => '100'])['per_page'])->toBe(100);
		expect(restapi_test_error(fn () => restapi_parse_query($fields, $res, ['limit' => '101']))->getMessage())->toContain('between 1 and 100');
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

	it('names offset and limit next to per_page on the Settings tab', function () {
		$GLOBALS['restapi_test_page'] = 'settings.php';
		$GLOBALS['tabs']              = [];
		$GLOBALS['settings']          = [];

		restapi_config_settings();

		expect($GLOBALS['settings']['restapi']['restapi_page_size_default']['description'])->toContain('per_page or limit');
		expect($GLOBALS['settings']['restapi']['restapi_page_size_max']['description'])->toContain('per_page or limit');

		unset($GLOBALS['restapi_test_page'], $GLOBALS['tabs'], $GLOBALS['settings']);
	});
});

describe('handler row filtering', function () {
	it('filters, sorts and pages rows in PHP', function () {
		$res = restapi_normalize_resource([
			'name'   => 'x',
			'fields' => [
				'id'   => ['type' => 'int'],
				'name' => ['type' => 'string', 'search' => true],
				'temp' => ['type' => 'float'],
			],
		]);

		$rows = [
			['id' => 1, 'name' => 'Inlet', 'temp' => 21.0],
			['id' => 2, 'name' => 'Outlet', 'temp' => 30.5],
			['id' => 3, 'name' => 'Inlet B', 'temp' => 25.0],
		];

		$query = ['filters' => [['temp', 'gte', [22.0]]], 'search' => '', 'sort' => [['temp', 'DESC']], 'page' => 1, 'per_page' => 1];

		[$out, $total] = restapi_filter_rows($rows, $res['fields'], $query);

		expect($total)->toBe(2);
		expect($out)->toBe([['id' => 2, 'name' => 'Outlet', 'temp' => 30.5]]);

		[$out] = restapi_filter_rows($rows, $res['fields'], ['filters' => [['name', 'like', ['Inlet%']]], 'search' => '', 'sort' => [], 'page' => 1, 'per_page' => 10]);

		expect(array_column($out, 'id'))->toBe([1, 3]);

		[$out, $total] = restapi_filter_rows($rows, $res['fields'], ['filters' => [], 'search' => '', 'sort' => [], 'page' => 1, 'per_page' => 2, 'offset' => 1]);

		expect($total)->toBe(3);
		expect(array_column($out, 'id'))->toBe([2, 3]);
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
});

describe('handler row filters', function () {
	it('applies every comparison operator with the declared types', function () {
		$fields = restapi_normalize_resource(['name' => 'x', 'fields' => [
			'id'      => ['type' => 'int'],
			'name'    => ['type' => 'string'],
			'seen'    => ['type' => 'datetime'],
			'enabled' => ['type' => 'bool'],
		]])['fields'];

		$rows = [
			['id' => 1, 'name' => 'a', 'seen' => '2026-01-01 00:00:00', 'enabled' => true],
			['id' => 2, 'name' => 'b', 'seen' => '2026-06-01 00:00:00', 'enabled' => false],
			['id' => 3, 'name' => 'c', 'seen' => '2026-12-01 00:00:00', 'enabled' => true],
		];

		$ids = function (array $filters) use ($rows, $fields): array {
			$query = ['filters' => $filters, 'search' => '', 'sort' => [], 'page' => 1, 'per_page' => 50];

			return array_column(restapi_filter_rows($rows, $fields, $query)[0], 'id');
		};

		expect($ids([['id', 'eq', [2]]]))->toBe([2]);
		expect($ids([['id', 'ne', [2]]]))->toBe([1, 3]);
		expect($ids([['id', 'in', [1, 3]]]))->toBe([1, 3]);
		expect($ids([['name', 'in', ['b']]]))->toBe([2]);
		expect($ids([['id', 'gt', [1]]]))->toBe([2, 3]);
		expect($ids([['id', 'gte', [2]]]))->toBe([2, 3]);
		expect($ids([['id', 'lt', [3]]]))->toBe([1, 2]);
		expect($ids([['id', 'lte', [1]]]))->toBe([1]);
		expect($ids([['seen', 'gte', ['2026-06-01 00:00:00']]]))->toBe([2, 3]);
		expect($ids([['enabled', 'eq', [1]]]))->toBe([1, 3]);
	});

	it('matches in-lists strictly, so a numeric string is not an id', function () {
		$fields = restapi_normalize_resource(['name' => 'x', 'fields' => ['id' => ['type' => 'int']]])['fields'];
		$query  = ['filters' => [['id', 'in', ['1']]], 'search' => '', 'sort' => [], 'page' => 1, 'per_page' => 50];

		expect(restapi_filter_rows([['id' => 1]], $fields, $query)[0])->toBe([]);
	});
});

describe('paging links', function () {
	it('links the first, previous, next and last pages and keeps the query', function () {
		$links = restapi_page_links('devices', ['fields' => 'id,description'], 2, 10, 35);

		expect(array_keys($links))->toBe(['self', 'first', 'last', 'prev', 'next']);
		expect($links['self'])->toEndWith('/devices?fields=id%2Cdescription&page=2&per_page=10');
		expect($links['last'])->toContain('page=4');
		expect($links['prev'])->toContain('page=1');
		expect($links['next'])->toContain('page=3');
	});

	it('links offset windows when the request used offset and limit', function () {
		$links = restapi_page_links('devices', ['offset' => '199', 'limit' => '100'], 2, 100, 450, 199);

		expect(array_keys($links))->toBe(['self', 'first', 'last', 'prev', 'next']);
		expect($links['self'])->toEndWith('/devices?offset=199&limit=100');
		expect($links['first'])->toEndWith('offset=0&limit=100');
		expect($links['last'])->toEndWith('offset=350&limit=100');
		expect($links['prev'])->toEndWith('offset=99&limit=100');
		expect($links['next'])->toEndWith('offset=299&limit=100');

		$links = restapi_page_links('devices', [], 1, 100, 40, 0);

		expect(array_keys($links))->toBe(['self', 'first', 'last']);
		expect($links['last'])->toEndWith('offset=0&limit=100');

		expect(restapi_page_links('devices', [], 1, 10, 30, 500)['prev'])->toEndWith('offset=20&limit=10');
	});

	it('reports the offset and limit in the paging metadata', function () {
		$query = ['page' => 3, 'per_page' => 20, 'offset' => 40];

		expect(restapi_page_meta($query, 45))->toBe(['total' => 45, 'page' => 3, 'per_page' => 20, 'pages' => 3, 'offset' => 40, 'limit' => 20]);
		expect(restapi_page_meta($query, 0)['pages'])->toBe(1);
	});
});
