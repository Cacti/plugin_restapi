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

/**
 * The error a call throws.
 *
 * @param callable $fn Call.
 *
 * @return RestApiError
 */
function restapi_test_write_error(callable $fn): RestApiError {
	try {
		$fn();
	} catch (RestApiError $e) {
		return $e;
	}

	throw new RuntimeException('expected a RestApiError');
}

/**
 * Writable fields used by the tests below.
 *
 * @return array<string,array<string,mixed>>
 */
function restapi_test_writable(): array {
	return [
		'description' => ['type' => 'string', 'required' => true, 'max' => 10],
		'port'        => ['type' => 'int', 'min' => 1, 'max_value' => 65535, 'default' => 161],
		'ratio'       => ['type' => 'float'],
		'disabled'    => ['type' => 'bool'],
		'level'       => ['type' => 'int', 'enum' => [1, 2]],
		'code'        => ['type' => 'string', 'pattern' => '/^[A-Z]+$/'],
	];
}

describe('request bodies', function () {
	it('decodes a JSON object and treats an empty body as no body', function () {
		expect(restapi_write_parse_body('{"a":1}', 'application/json; charset=utf-8'))->toBe(['a' => 1]);
		expect(restapi_write_parse_body('{}', 'application/merge-patch+json'))->toBe([]);
		expect(restapi_write_parse_body('  ', ''))->toBe([]);
	});

	it('refuses other media types, non-objects and oversized bodies', function (string $raw, string $type, int $status, string $reason) {
		$e = restapi_test_write_error(fn () => restapi_write_parse_body($raw, $type));

		expect([$e->status, $e->reason, restapi_status_name($e->status)])->toBe([$status, $reason, 'INVALID_ARGUMENT']);
	})->with([
		'form post'  => ['a=1', 'application/x-www-form-urlencoded', 415, 'UNSUPPORTED_MEDIA_TYPE'],
		'array'      => ['[1,2]', 'application/json', 400, 'INVALID_BODY'],
		'scalar'     => ['"x"', 'application/json', 400, 'INVALID_BODY'],
		'broken'     => ['{"a":', 'application/json', 400, 'INVALID_BODY'],
		'too large'  => [str_repeat(' ', RESTAPI_WRITE_MAX_BODY + 1), 'application/json', 413, 'BODY_TOO_LARGE'],
	]);
});

describe('writable values', function () {
	it('takes JSON or protobuf names, converts types and ignores output only members', function () {
		$values = restapi_write_values(['description' => 'core', 'port' => '162', 'ratio' => 2, 'disabled' => true, 'name' => 'devices/1', 'etag' => 'x', 'status' => 3], restapi_test_writable(), ['description', 'status'], true);

		expect($values)->toBe(['description' => 'core', 'port' => 162, 'ratio' => 2.0, 'disabled' => true]);
	});

	it('requires required fields on Create, not on Update', function () {
		$e = restapi_test_write_error(fn () => restapi_write_values(['port' => 1], restapi_test_writable(), [], true));

		expect([$e->reason, $e->field])->toBe(['REQUIRED_FIELD', 'description']);
		expect(restapi_write_values(['port' => 1], restapi_test_writable(), [], false))->toBe(['port' => 1]);

		$e = restapi_test_write_error(fn () => restapi_write_values(['description' => null], restapi_test_writable(), [], true));

		expect($e->reason)->toBe('REQUIRED_FIELD');
	});

	it('resets a field sent as null on Update to its default', function () {
		expect(restapi_write_values(['port' => null, 'disabled' => null, 'ratio' => null, 'code' => null], restapi_test_writable(), [], false))
			->toBe(['port' => 161, 'disabled' => false, 'ratio' => 0, 'code' => '']);
	});

	it('changes exactly the masked fields, resetting masked ones the body leaves out', function () {
		$mask = restapi_write_mask('port,ratio', restapi_test_writable());

		expect($mask)->toBe(['port', 'ratio']);
		expect(restapi_write_values(['port' => 2, 'description' => 'ignored'], restapi_test_writable(), [], false, $mask))->toBe(['port' => 2, 'ratio' => 0]);
		expect(restapi_write_mask('*', restapi_test_writable()))->toBe(array_keys(restapi_test_writable()));
		expect(restapi_write_mask(null, restapi_test_writable()))->toBeNull();
		expect(restapi_write_mask('', restapi_test_writable()))->toBeNull();

		$e = restapi_test_write_error(fn () => restapi_write_values([], restapi_test_writable(), [], false, ['description']));

		expect($e->reason)->toBe('REQUIRED_FIELD');
	});

	it('refuses masks naming fields that cannot change', function (mixed $mask) {
		$e = restapi_test_write_error(fn () => restapi_write_mask($mask, restapi_test_writable()));

		expect([$e->reason, $e->field])->toBe(['INVALID_UPDATE_MASK', 'update_mask']);
	})->with([
		'unknown'  => ['nope'],
		'not text' => [['port']],
	]);

	it('refuses unknown fields and values of the wrong type or range', function (array $body, string $reason, string $field) {
		$e = restapi_test_write_error(fn () => restapi_write_values($body + ['description' => 'x'], restapi_test_writable(), ['description'], true));

		expect([$e->status, $e->reason, $e->field])->toBe([400, $reason, $field]);
	})->with([
		'unknown field' => [['bogus' => 1], 'UNKNOWN_FIELD', 'bogus'],
		'int as text'   => [['port' => 'x'], 'INVALID_VALUE', 'port'],
		'int as float'  => [['port' => 1.5], 'INVALID_VALUE', 'port'],
		'float as text' => [['ratio' => 'x'], 'INVALID_VALUE', 'ratio'],
		'bool as text'  => [['disabled' => 'on'], 'INVALID_VALUE', 'disabled'],
		'string as int' => [['code' => 5], 'INVALID_VALUE', 'code'],
		'too long'      => [['description' => str_repeat('x', 11)], 'VALUE_TOO_LONG', 'description'],
		'pattern'       => [['code' => 'abc'], 'INVALID_VALUE', 'code'],
		'enum'          => [['level' => 3], 'INVALID_VALUE', 'level'],
		'below min'     => [['port' => 0], 'VALUE_OUT_OF_RANGE', 'port'],
		'above max'     => [['port' => 70000], 'VALUE_OUT_OF_RANGE', 'port'],
	]);
});

describe('update guards', function () {
	it('derives a stable etag from what the resource shows', function () {
		$a = restapi_etag(['id' => 1, 'city' => 'Ottawa']);

		expect($a)->toMatch('/^[0-9a-f]{32}$/');
		expect(restapi_etag(['city' => 'Ottawa', 'id' => 1, 'etag' => 'old']))->toBe($a);
		expect(restapi_etag(['id' => 1, 'city' => 'Quebec']))->not->toBe($a);
	});

	it('matches quoted, weak, listed and wildcard etags', function () {
		expect(restapi_etag_matches('abc', 'abc'))->toBeTrue();
		expect(restapi_etag_matches('"abc"', 'abc'))->toBeTrue();
		expect(restapi_etag_matches('W/"abc"', 'abc'))->toBeTrue();
		expect(restapi_etag_matches('"x", "abc"', 'abc'))->toBeTrue();
		expect(restapi_etag_matches('*', 'abc'))->toBeTrue();
		expect(restapi_etag_matches('"x"', 'abc'))->toBeFalse();
	});

	it('answers a stale If-Match with 412 and a stale body etag with 409', function () {
		restapi_etag_check('', [], 'abc', 'sites/1');
		restapi_etag_check('"abc"', ['etag' => 'abc'], 'abc', 'sites/1');

		$e = restapi_test_write_error(fn () => restapi_etag_check('"old"', [], 'abc', 'sites/1'));

		expect([$e->status, $e->reason, restapi_status_name($e->status)])->toBe([412, 'ETAG_MISMATCH', 'FAILED_PRECONDITION']);

		$e = restapi_test_write_error(fn () => restapi_etag_check('', ['etag' => 'old'], 'abc', 'sites/1'));

		expect([$e->status, restapi_status_name($e->status), $e->field])->toBe([409, 'ABORTED', 'etag']);
		expect(restapi_test_write_error(fn () => restapi_etag_check('', ['etag' => 5], 'abc', 'sites/1'))->status)->toBe(409);
	});
});

describe('retry keys', function () {
	it('reads the header first, then requestId, and validates the key', function () {
		expect(restapi_request_id('', null))->toBe('');
		expect(restapi_request_id(' 0f8c-11aa-22bb ', 'ignored-key'))->toBe('0f8c-11aa-22bb');
		expect(restapi_request_id('', 'request-0001'))->toBe('request-0001');
		expect(restapi_test_write_error(fn () => restapi_request_id('short', null))->reason)->toBe('INVALID_REQUEST_ID');
		expect(restapi_test_write_error(fn () => restapi_request_id('', 'has spaces in it'))->field)->toBe('request_id');
	});

	it('fingerprints the request without the retry key or pretty', function () {
		$a = restapi_request_fingerprint('POST', '/devices', ['request_id' => 'a', 'pretty' => '1'], ['x' => 1]);

		expect($a)->toBe(restapi_request_fingerprint('POST', '/devices', [], ['x' => 1]));
		expect($a)->not->toBe(restapi_request_fingerprint('POST', '/devices', [], ['x' => 2]));
	});

	it('runs a new request, replays a finished one and refuses reuse or a request still running', function () {
		// new: no row, the insert wins
		expect(restapi_request_begin(7, 'request-0001', 'fp'))->toBeNull();

		$GLOBALS['restapi_test_db']['row'] = ['fingerprint' => 'fp', 'status' => 200, 'response' => '{"id":1}'];

		expect(restapi_request_begin(7, 'request-0001', 'fp'))->toBe(['status' => 200, 'body' => '{"id":1}']);
		expect(restapi_test_write_error(fn () => restapi_request_begin(7, 'request-0001', 'other'))->reason)->toBe('REQUEST_ID_REUSED');

		$GLOBALS['restapi_test_db']['row'] = ['fingerprint' => 'fp', 'status' => 0, 'response' => null];

		$e = restapi_test_write_error(fn () => restapi_request_begin(7, 'request-0001', 'fp'));

		expect([$e->status, $e->reason, $e->headers['Retry-After']])->toBe([409, 'REQUEST_IN_PROGRESS', '2']);

		// lost the insert race
		$GLOBALS['restapi_test_db']['row'] = [];
		$GLOBALS['restapi_test_affected']  = 0;

		expect(restapi_test_write_error(fn () => restapi_request_begin(7, 'request-0001', 'fp'))->reason)->toBe('REQUEST_IN_PROGRESS');
	});

	it('stores a final answer and forgets errors worth retrying', function (int $status, string $body, string $sql) {
		restapi_request_finish(7, 'request-0001', $status, $body);

		expect(end($GLOBALS['restapi_test_sql'])[0])->toContain($sql);
	})->with([
		'success'      => [200, '{}', 'UPDATE plugin_restapi_requests'],
		'client error' => [400, '{}', 'UPDATE plugin_restapi_requests'],
		'server error' => [500, '{}', 'DELETE FROM plugin_restapi_requests'],
		'throttled'    => [429, '{}', 'DELETE FROM plugin_restapi_requests'],
		'in progress'  => [409, '{"reason":"REQUEST_IN_PROGRESS"}', 'DELETE FROM plugin_restapi_requests'],
	]);
});

describe('who may write', function () {
	it('needs writes enabled, REST API Edit and the Cacti realm of the object', function () {
		$write = ['realm' => ['tree.php']];

		$GLOBALS['restapi_test_settings']['restapi_writes_enabled'] = '';

		expect(restapi_test_write_error(fn () => restapi_write_allowed($write, 501))->reason)->toBe('API_WRITES_DISABLED');

		$GLOBALS['restapi_test_settings']['restapi_writes_enabled'] = 'on';

		restapi_write_allowed($write, 502);

		$GLOBALS['restapi_test_denied_realms'] = [163];

		$e = restapi_test_write_error(fn () => restapi_write_allowed($write, 503));

		expect([$e->status, $e->reason, restapi_status_name($e->status)])->toBe([403, 'API_EDIT_REALM_MISSING', 'PERMISSION_DENIED']);

		$GLOBALS['restapi_test_denied_realms'] = [153];

		expect(restapi_test_write_error(fn () => restapi_write_allowed($write, 504))->metadata['realm'])->toBe('tree.php');
	});
});

describe('long-running operations', function () {
	it('describes a queued, a finished and a failed operation as google.longrunning.Operation', function () {
		$queued = restapi_operation_document(['id' => 7, 'verb' => 'device.reindex', 'target' => 'devices/3', 'state' => 'queued', 'progress' => 0, 'created' => '2026-12-08 10:00:00']);

		expect($queued)->toMatchArray(['name' => 'operations/7', 'done' => false]);
		expect($queued['metadata'])->toMatchArray(['@type' => 'type.googleapis.com/cacti.restapi.v1.OperationMetadata', 'verb' => 'device.reindex', 'state' => 'queued', 'startTime' => null]);
		expect($queued['metadata']['createTime'])->toEndWith('Z');
		expect($queued)->not->toHaveKey('response')->not->toHaveKey('error');

		$done = restapi_operation_document(['id' => 7, 'state' => 'succeeded', 'result' => '{"@type":"x","id":3}', 'cancel_requested' => true, 'started' => '0000-00-00 00:00:00']);

		expect($done)->toMatchArray(['done' => true, 'response' => ['@type' => 'x', 'id' => 3]]);
		expect($done['metadata'])->toMatchArray(['cancelRequested' => true, 'startTime' => null]);

		expect(restapi_operation_document(['id' => 7, 'state' => 'failed', 'error' => '{"code":5,"message":"gone"}'])['error'])->toBe(['code' => 5, 'message' => 'gone']);
		expect(restapi_operation_document(['id' => 7, 'state' => 'cancelled'])['error'])->toMatchArray(['code' => 2]);
	});

	it('carries a failure as a google.rpc.Status with a numeric code', function () {
		$error = restapi_operation_error(new RestApiError(404, 'RESOURCE_NOT_FOUND', 'gone'));

		expect($error)->toMatchArray(['code' => 5, 'message' => 'gone']);
		expect($error['details'][0]['reason'])->toBe('RESOURCE_NOT_FOUND');
	});

	it('queues, reports progress, cancels and finishes operations', function () {
		$GLOBALS['restapi_test_insert_id'] = 9;

		expect(restapi_operation_create(1, 2, 'device.reindex', 'devices/3', ['device_id' => 3]))->toBe(9);

		$GLOBALS['restapi_test_db']['cell'] = 'on';

		expect(restapi_operation_progress(9, 150))->toBeTrue();

		restapi_operation_cancel(9);
		restapi_operation_finish(9, 'succeeded', ['id' => 3]);

		$sql = implode("\n", array_column($GLOBALS['restapi_test_sql'], 0));

		expect($sql)->toContain("state = 'cancelled'")->toContain("cancel_requested = 'on'")->toContain('progress = IF(');
		expect(restapi_operation_row(9))->toBe([]);
	});

	it('runs queued operations, keeping poll operations for after a poller run', function () {
		$GLOBALS['restapi_test_ops'] = [['id' => 1, 'verb' => 'test.ok', 'params' => '{"n":2}'], ['id' => 2, 'verb' => 'test.fail', 'params' => ''], ['id' => 3, 'verb' => 'test.crash', 'params' => '']];

		$GLOBALS['restapi_test_db']['row'] = function (string $sql, array $params): array {
			return array_shift($GLOBALS['restapi_test_ops']) ?? [];
		};

		$handlers = static function (): array {
			return [
				'test.ok'    => ['handler' => static fn (int $id, array $row, array $params): array => ['n' => $params['n']], 'after_poll' => false],
				'test.fail'  => ['handler' => static function (): array {
					throw new RestApiError(499, 'CANCELLED', 'stopped');
				}, 'after_poll' => false],
				'test.crash' => ['handler' => static function (): array {
					throw new RuntimeException('boom');
				}, 'after_poll' => false],
			];
		};

		expect(restapi_operations_run(60, false, $handlers()))->toBe(3);

		$finished = array_values(array_filter($GLOBALS['restapi_test_sql'], fn (array $q): bool => str_contains($q[0], 'SET state = ?')));

		expect(array_column(array_column($finished, 1), 0))->toBe(['succeeded', 'cancelled', 'failed']);
		expect(implode("\n", $GLOBALS['restapi_test_log']))->toContain('boom');

		// only the poll-after verbs that are allowed now, and none to run
		$GLOBALS['restapi_test_db']['row'] = [];

		expect(restapi_operations_run(60, false, ['test.poll' => ['handler' => 'strval', 'after_poll' => true]]))->toBe(0);
		expect(restapi_operations_run(60, true, ['test.poll' => ['handler' => 'strval', 'after_poll' => true]]))->toBe(0);
	});

	it('skips an operation another worker claimed first', function () {
		$GLOBALS['restapi_test_ops']       = [['id' => 1, 'verb' => 'test.ok', 'params' => '']];
		$GLOBALS['restapi_test_affected']  = [0];
		$GLOBALS['restapi_test_db']['row'] = function (): array {
			return array_shift($GLOBALS['restapi_test_ops']) ?? [];
		};

		expect(restapi_operations_run(60, false, ['test.ok' => ['handler' => static fn (): array => [], 'after_poll' => false]]))->toBe(0);
	});

	it('starts a background worker when the PHP binary is known', function () {
		restapi_operations_kick();

		expect($GLOBALS['restapi_test_calls'])->toBe([]);

		$GLOBALS['restapi_test_settings']['path_php_binary'] = '/usr/bin/php';

		restapi_operations_kick();

		expect($GLOBALS['restapi_test_calls'][0][0])->toBe('exec_background');
		expect($GLOBALS['restapi_test_calls'][0][2])->toContain('cli/restapi.php')->toContain('--run-operations');
	});
});

describe('housekeeping of changes', function () {
	it('starts every request without a retry key', function () {
		expect(restapi_request_state()['request_id'])->toBe('');
	});

	it('names the operation verbs and which wait for the poller', function () {
		$handlers = restapi_operation_handlers();

		expect(array_keys($handlers))->toBe(['device.reindex', 'device.poll']);
		expect($handlers['device.poll']['after_poll'])->toBeTrue();
		expect($handlers['device.reindex']['after_poll'])->toBeFalse();
	});

	it('forgets retry keys after a day and finished operations after a week', function () {
		restapi_maintenance(true);

		$sql = implode("\n", array_column($GLOBALS['restapi_test_sql'], 0));

		expect($sql)->toContain('DELETE FROM plugin_restapi_requests')->toContain('INTERVAL 1 DAY');
		expect($sql)->toContain('DELETE FROM plugin_restapi_operations')->toContain('INTERVAL 7 DAY');
	});

	it('runs queued operations, including poll ones, after each poller run', function () {
		$GLOBALS['restapi_test_settings']['restapi_last_maintenance'] = (string) time();

		restapi_poller_bottom();

		$sql = implode("\n", array_column($GLOBALS['restapi_test_sql'], 0));

		expect($sql)->toContain("WHERE state = 'queued'");
		expect(end($GLOBALS['restapi_test_sql'])[1])->toContain('device.poll');
	});

	it('logs a failed operations run and carries on', function () {
		$GLOBALS['restapi_test_settings']['restapi_last_maintenance'] = (string) time();
		$GLOBALS['restapi_test_db']['row']                            = function (): array {
			throw new RuntimeException('database gone');
		};

		restapi_poller_bottom();

		expect(implode("\n", $GLOBALS['restapi_test_log']))->toContain('RESTAPI operations failed: database gone');
	});
});
