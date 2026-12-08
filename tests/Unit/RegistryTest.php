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

function restapi_test_plugin_resource(array $overrides = []): array {
	return array_replace_recursive([
		'realm'  => 'example.php',
		'from'   => 'example_items AS i LEFT JOIN host AS h ON h.id = i.host_id',
		'id'     => 'i.id',
		'acl'    => ['device' => 'i.host_id'],
		'fields' => [
			'id'      => ['sql' => 'i.id', 'type' => 'int'],
			'name'    => ['sql' => 'i.name', 'type' => 'string'],
			'host_id' => ['sql' => 'i.host_id', 'type' => 'int'],
		],
	], $overrides);
}

describe('plugin resource validation', function () {
	beforeEach(function () {
		// plugin_db_changes says the plugin owns example_items; unknown realm files do not resolve
		$GLOBALS['restapi_test_db']['cell'] = function ($sql) {
			return strpos($sql, 'plugin_realms') !== false ? false : 1;
		};
	});

	it('accepts a well formed resource', function () {
		expect(restapi_validate_plugin_resource('example', 'items', restapi_test_plugin_resource()))->toBe([]);
	});

	it('rejects sensitive field names and columns', function (array $field) {
		$res    = restapi_test_plugin_resource(['fields' => $field]);
		$errors = restapi_validate_plugin_resource('example', 'items', $res);

		expect(implode(' ', $errors))->toContain('sensitive');
	})->with([
		'password column'  => [['password' => ['sql' => 'i.password', 'type' => 'string']]],
		'aliased secret'   => [['label' => ['sql' => 'i.api_token', 'type' => 'string']]],
		'snmp community'   => [['community' => ['sql' => 'h.snmp_community', 'type' => 'string']]],
		'nut username'     => [['owner' => ['sql' => 'i.nut_username', 'type' => 'string']]],
	]);

	it('rejects SQL that could reach other data', function (array $overrides, string $expected) {
		$errors = restapi_validate_plugin_resource('example', 'items', restapi_test_plugin_resource($overrides));

		expect(implode(' ', $errors))->toContain($expected);
	})->with([
		'subquery in from'     => [['from' => 'example_items AS i WHERE i.id IN (SELECT id FROM user_auth)'], 'from contains a forbidden token'],
		'comment in field'     => [['fields' => ['name' => ['sql' => 'i.name -- x', 'type' => 'string']]], 'forbidden token'],
		'union in where'       => [['where' => '1 = 1 UNION SELECT 1'], 'where contains a forbidden token'],
		'comma join'           => [['from' => 'example_items AS i, user_auth AS u'], 'forbidden token'],
		'bad id reference'     => [['id' => 'i.id + 1'], 'id must be a plain column reference'],
		'bad acl reference'    => [['acl' => ['device' => '1 OR 1=1']], 'acl.device must be a plain column reference'],
		'unknown operator'     => [['fields' => ['name' => ['sql' => 'i.name', 'type' => 'string', 'ops' => ['regexp']]]], 'unknown operator'],
		'unknown realm'        => [['realm' => 'nope.php'], 'is not a registered realm file'],
	]);

	it('rejects tables the plugin does not own', function () {
		$GLOBALS['restapi_test_db']['cell'] = fn () => 0;

		$errors = restapi_validate_plugin_resource('example', 'items', restapi_test_plugin_resource());

		expect(implode(' ', $errors))->toContain('table "example_items" is not owned by plugin example');
	});

	it('requires an existing handler function when no SQL is given', function () {
		$res = ['realm' => 'example.php', 'handler' => 'no_such_function_anywhere', 'fields' => ['id' => ['type' => 'int']]];

		expect(implode(' ', restapi_validate_plugin_resource('example', 'summary', $res)))->toContain('handler must be the name of an existing function');
	});

	it('changes the fingerprint when security relevant parts change', function () {
		$a = restapi_resource_fingerprint(restapi_test_plugin_resource());
		$b = restapi_resource_fingerprint(restapi_test_plugin_resource(['fields' => ['name' => ['sql' => 'UPPER(i.name)']]]));
		$c = restapi_resource_fingerprint(restapi_test_plugin_resource(['description' => 'cosmetic']));

		expect($a)->not->toBe($b)->toBe($c);
	});
});

describe('core resources', function () {
	it('never publish a field matching the sensitive pattern', function () {
		foreach (restapi_core_resources() as $name => $res) {
			foreach ($res['fields'] as $field => $def) {
				expect(preg_match(RESTAPI_DENY_PATTERN, $field . ' ' . $def['sql']))->toBe(0, "$name.$field");
			}
		}
	});
});

describe('response scrubbing', function () {
	it('removes sensitive members at any depth and keeps links', function () {
		$data = restapi_scrub([
			'data' => [
				['id' => 1, 'snmp_password' => 'x', '_links' => ['self' => '/a']],
				['id' => 2, 'nested' => ['dbpass' => 'y', 'ok' => true]],
			],
		]);

		expect($data)->toBe([
			'data' => [
				['id' => 1, '_links' => ['self' => '/a']],
				['id' => 2, 'nested' => ['ok' => true]],
			],
		]);

		expect(restapi_scrub(['devices' => [], 'next_page_token' => 'abc', 'token' => 'x', 'properties' => ['next_page_token' => ['type' => 'string']]]))
			->toBe(['devices' => [], 'next_page_token' => 'abc', 'properties' => ['next_page_token' => ['type' => 'string']]]);
	});
});

describe('AIP resource normalization', function () {
	it('publishes a name column as display_name and keeps the handler key as its source', function () {
		$res = restapi_normalize_resource([
			'name'           => 'x',
			'fields'         => ['id' => ['type' => 'int'], 'name' => ['sql' => 't.name', 'search' => true], 'kind' => []],
			'default_fields' => ['id', 'name'],
			'default_sort'   => '-name,kind',
			'links'          => ['image' => 'x/{id}/image'],
		]);

		expect(array_keys($res['fields']))->toBe(['id', 'display_name', 'kind']);
		expect($res['fields']['display_name'])->toMatchArray(['sql' => 't.name', 'source' => 'name', 'search' => true]);
		expect($res['default_fields'])->toBe(['id', 'display_name']);
		expect($res['default_sort'])->toBe('display_name desc, kind');
		expect($res)->not->toHaveKey('links');
		expect(restapi_normalize_resource($res)['fields'])->toBe($res['fields']);
	});

	it('drops a name column when display_name is already defined', function () {
		$res = restapi_normalize_resource(['name' => 'x', 'fields' => ['name' => [], 'display_name' => ['sql' => 'a']]]);

		expect(array_keys($res['fields']))->toBe(['display_name']);
		expect($res['fields']['display_name']['sql'])->toBe('a');
		expect($res['default_fields'])->toBe(['display_name']);
	});

	it('converts default sorts to order_by syntax', function (string $sort, string $order_by) {
		expect(restapi_order_by_normalize($sort))->toBe($order_by);
	})->with([
		['', 'id'],
		['-time', 'time desc'],
		['+host, -time', 'host, time desc'],
		['time desc, host', 'time desc, host'],
		['name desc', 'display_name desc'],
		['tree_id,parent_id,position', 'tree_id, parent_id, position'],
	]);
});
