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
describe('google.rpc.Status errors', function () {
	it('maps HTTP statuses to canonical codes', function (int $http, string $code) {
		expect(restapi_status_name($http))->toBe($code);
	})->with([
		[400, 'INVALID_ARGUMENT'],
		[401, 'UNAUTHENTICATED'],
		[403, 'PERMISSION_DENIED'],
		[404, 'NOT_FOUND'],
		[405, 'UNIMPLEMENTED'],
		[409, 'ABORTED'],
		[412, 'FAILED_PRECONDITION'],
		[429, 'RESOURCE_EXHAUSTED'],
		[499, 'CANCELLED'],
		[500, 'INTERNAL'],
		[501, 'UNIMPLEMENTED'],
		[503, 'UNAVAILABLE'],
		[504, 'DEADLINE_EXCEEDED'],
		[418, 'UNKNOWN'],
	]);

	it('always carries an ErrorInfo with the reason, domain and string metadata', function () {
		$e = new RestApiError(404, 'UNKNOWN_COLLECTION', 'Unknown collection', ['count' => 3, 'list' => ['a', 'b'], 'flag' => false, 'on' => true]);

		expect(restapi_error_body($e))->toBe(['error' => [
			'code'    => 404,
			'message' => 'Unknown collection',
			'status'  => 'NOT_FOUND',
			'details' => [[
				'@type'    => 'type.googleapis.com/google.rpc.ErrorInfo',
				'reason'   => 'UNKNOWN_COLLECTION',
				'domain'   => 'restapi.cacti.net',
				'metadata' => ['count' => '3', 'list' => 'a,b', 'flag' => 'false', 'on' => 'true'],
			]],
		]]);

		expect(restapi_error_body(new RestApiError(500, 'INTERNAL_ERROR', 'x'))['error']['details'][0])->not->toHaveKey('metadata');
	});

	it('names the request field at fault with a BadRequest detail', function () {
		$details = restapi_error_body(new RestApiError(400, 'INVALID_FORMAT', 'format must be png or svg', [], [], 'format'))['error']['details'];

		expect($details[1])->toBe([
			'@type'            => 'type.googleapis.com/google.rpc.BadRequest',
			'field_violations' => [['field' => 'format', 'description' => 'format must be png or svg', 'reason' => 'INVALID_FORMAT']],
		]);
	});

	it('turns a numeric Retry-After into RetryInfo', function () {
		$e = new RestApiError(429, 'RATE_LIMIT_EXCEEDED', 'Your rate limit was reached', ['limit' => 'user'], ['RateLimit-Limit' => '120', 'retry-after' => '30']);

		expect(restapi_error_body($e)['error']['details'][1])->toBe(['@type' => 'type.googleapis.com/google.rpc.RetryInfo', 'retry_delay' => '30s']);
		expect(restapi_error_body(new RestApiError(503, 'X', 'y', [], ['Retry-After' => 'Wed, 21 Oct 2026 07:28:00 GMT']))['error']['details'])->toHaveCount(1);
	});

	it('keeps the constructor values on the exception', function () {
		$e = new RestApiError(401, 'API_KEY_MISSING', 'Send a key', ['a' => 'b'], ['WWW-Authenticate' => 'Bearer'], 'Authorization');

		expect([$e->status, $e->getCode(), $e->reason, $e->getMessage(), $e->metadata, $e->headers, $e->field])
			->toBe([401, 401, 'API_KEY_MISSING', 'Send a key', ['a' => 'b'], ['WWW-Authenticate' => 'Bearer'], 'Authorization']);
	});

	it('answers write methods in api.php with the same error shape before Cacti loads', function () {
		$source = plugin_test_read_source('api.php');

		expect($source)->toContain("'status'  => 'UNIMPLEMENTED'")
			->toContain("'reason'   => 'METHOD_NOT_ALLOWED'")
			->toContain("'domain'   => 'restapi.cacti.net'")
			->not->toContain('problem+json');
		expect(RESTAPI_ERROR_DOMAIN)->toBe('restapi.cacti.net');
	});
});

describe('graph parameter errors', function () {
	it('names the parameter of every time and column error', function (callable $call, string $reason, string $field) {
		try {
			$call();
		} catch (RestApiError $e) {
			expect([$e->reason, $e->field])->toBe([$reason, $field]);

			return;
		}

		throw new RuntimeException('expected a RestApiError');
	})->with([
		'end not a time'    => [fn () => restapi_export_window(['end' => 'soon'], 1), 'INVALID_TIME', 'end'],
		'start after end'   => [fn () => restapi_export_window(['start' => '1800003600', 'end' => '1800000000'], 1), 'INVALID_TIME_RANGE', 'start'],
		'both time styles'  => [fn () => restapi_export_window(['timespan' => 'last_day', 'start' => '-1h'], 1), 'CONFLICTING_PARAMETERS', 'timespan'],
		'unknown timespan'  => [fn () => restapi_export_window(['timespan' => 'nope'], 1), 'UNKNOWN_TIMESPAN', 'timespan'],
		'bad anchor'        => [fn () => restapi_export_window(['anchor' => 'later'], 1), 'INVALID_ANCHOR', 'anchor'],
		'non scalar time'   => [fn () => restapi_parse_time(['x'], 0, 0, 'end'), 'INVALID_TIME', 'end'],
		'columns not text'  => [fn () => restapi_export_selection(['col1'], []), 'INVALID_COLUMNS', 'columns'],
		'unknown column'    => [fn () => restapi_export_selection('col9', [['name' => 'col1']]), 'UNKNOWN_COLUMN', 'columns'],
		'unknown parameter' => [fn () => restapi_graph_window(['nope' => '1'], 1, []), 'UNKNOWN_PARAMETER', 'nope'],
		'bad rra_id'        => [fn () => restapi_graph_window(['start' => '1800000000', 'end' => '1800003600', 'rra_id' => 'x'], 1, []), 'INVALID_RRA_ID', 'rra_id'],
	]);

	it('lists the valid columns as metadata', function () {
		try {
			restapi_export_selection('col9', [['name' => 'col1'], ['name' => 'col2']]);
		} catch (RestApiError $e) {
			expect($e->metadata)->toBe(['valid_columns' => ['col1', 'col2']]);
			expect(restapi_error_body($e)['error']['details'][0]['metadata'])->toBe(['valid_columns' => 'col1,col2']);
		}
	});

	it('reports a graph the caller cannot see by its resource name', function () {
		$GLOBALS['restapi_test_db']['cell'] = false;

		try {
			restapi_require_graph(12, 1);
		} catch (RestApiError $e) {
			expect([$e->status, $e->reason, $e->metadata])->toBe([404, 'RESOURCE_NOT_FOUND', ['name' => 'graphs/12']]);
			expect($e->resource_info)->toBe(['resource_type' => 'restapi.cacti.net/Graph', 'resource_name' => 'graphs/12']);

			return;
		}

		throw new RuntimeException('expected a RestApiError');
	});
});
