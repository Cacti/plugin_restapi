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
 * An error that becomes a google.rpc.Status response (AIP-193).
 */
class RestApiError extends Exception {
	public int $status;
	public string $reason;
	public array $metadata;
	public array $headers;
	public string $field;

	/** @var array{resource_type:string,resource_name:string}|array{} ResourceInfo of a missing resource. */
	public array $resource_info = [];

	/**
	 * @param int                  $status   HTTP status; the canonical code follows from it.
	 * @param string               $reason   ErrorInfo reason, UPPER_SNAKE_CASE and stable for clients.
	 * @param string               $message  Developer facing English message.
	 * @param array<string,mixed>  $metadata ErrorInfo metadata; values are sent as strings.
	 * @param array<string,string> $headers  Extra response headers.
	 * @param string               $field    Request field at fault; adds a BadRequest field violation.
	 */
	public function __construct(int $status, string $reason, string $message, array $metadata = [], array $headers = [], string $field = '') {
		parent::__construct($message, $status);

		$this->status   = $status;
		$this->reason   = $reason;
		$this->metadata = $metadata;
		$this->headers  = $headers;
		$this->field    = $field;
	}
}

/**
 * NOT_FOUND for a resource the caller cannot see, with a ResourceInfo
 * detail whose type matches the google.api.resource type in restapi.proto.
 *
 * @param array<string,mixed> $res  Resource definition.
 * @param string              $name Resource name, such as devices/12.
 *
 * @return RestApiError
 */
function restapi_not_found(array $res, string $name): RestApiError {
	$e = new RestApiError(404, 'RESOURCE_NOT_FOUND', 'No such ' . $res['title'] . ' or you do not have access to it', ['name' => $name]);

	$e->resource_info = [
		'resource_type' => RESTAPI_ERROR_DOMAIN . '/' . restapi_proto_camel(str_replace('.', '', $res['schema'])),
		'resource_name' => $name,
	];

	return $e;
}

/**
 * Canonical google.rpc.Code name for an HTTP status, as in the gRPC HTTP
 * mapping. 405 follows grpc-gateway, which answers an unrouted method with
 * HTTP 405 and UNIMPLEMENTED.
 *
 * @param int $status HTTP status.
 *
 * @return string
 */
function restapi_status_name(int $status): string {
	return match ($status) {
		400     => 'INVALID_ARGUMENT',
		401     => 'UNAUTHENTICATED',
		403     => 'PERMISSION_DENIED',
		404     => 'NOT_FOUND',
		405     => 'UNIMPLEMENTED',
		409     => 'ABORTED',
		412     => 'FAILED_PRECONDITION',
		429     => 'RESOURCE_EXHAUSTED',
		499     => 'CANCELLED',
		500     => 'INTERNAL',
		501     => 'UNIMPLEMENTED',
		503     => 'UNAVAILABLE',
		504     => 'DEADLINE_EXCEEDED',
		default => 'UNKNOWN',
	};
}

/**
 * Build the google.rpc.Status body of an error. Field names follow the
 * protobuf names (snake_case), like every other member of this API.
 *
 * @param RestApiError $e Error.
 *
 * @return array{error:array<string,mixed>}
 */
function restapi_error_body(RestApiError $e): array {
	$metadata = [];

	foreach ($e->metadata as $key => $value) {
		$metadata[(string) $key] = is_array($value) ? implode(',', array_map('strval', $value)) : (is_bool($value) ? ($value ? 'true' : 'false') : (string) $value);
	}

	$info = [
		'@type'  => 'type.googleapis.com/google.rpc.ErrorInfo',
		'reason' => $e->reason,
		'domain' => RESTAPI_ERROR_DOMAIN,
	];

	if (cacti_sizeof($metadata)) {
		$info['metadata'] = $metadata;
	}

	$details = [$info];

	if ($e->field !== '') {
		$details[] = [
			'@type'            => 'type.googleapis.com/google.rpc.BadRequest',
			'field_violations' => [['field' => $e->field, 'description' => $e->getMessage(), 'reason' => $e->reason]],
		];
	}

	if (isset($e->resource_info['resource_type'], $e->resource_info['resource_name'])) {
		$details[] = [
			'@type'         => 'type.googleapis.com/google.rpc.ResourceInfo',
			'resource_type' => $e->resource_info['resource_type'],
			'resource_name' => $e->resource_info['resource_name'],
			'description'   => $e->getMessage(),
		];
	}

	foreach ($e->headers as $name => $value) {
		if (strcasecmp($name, 'Retry-After') === 0 && ctype_digit((string) $value)) {
			$details[] = [
				'@type'       => 'type.googleapis.com/google.rpc.RetryInfo',
				'retry_delay' => (int) $value . 's',
			];
		}
	}

	return [
		'error' => [
			'code'    => $e->status,
			'message' => $e->getMessage(),
			'status'  => restapi_status_name($e->status),
			'details' => $details,
		],
	];
}

/**
 * Response bookkeeping for usage accounting.
 *
 * @param int|null $bytes Bytes sent; null to read.
 *
 * @return int
 */
function restapi_response_bytes(?int $bytes = null): int {
	static $sent = 0;

	if ($bytes !== null) {
		$sent = $bytes;
	}

	return $sent;
}

/**
 * Remove any member whose name looks sensitive. The resource allowlists
 * already prevent this; reaching here means a definition is wrong, so it is
 * logged.
 *
 * @param mixed $data Response data.
 *
 * @return mixed
 */
function restapi_scrub(mixed $data): mixed {
	if (!is_array($data)) {
		return $data;
	}

	foreach ($data as $key => $value) {
		// AIP-158 paging member; it carries an offset, not a credential
		if ($key === 'next_page_token') {
			continue;
		}

		if (is_string($key) && $key !== '' && $key[0] !== '_' && preg_match(RESTAPI_DENY_PATTERN, $key)) {
			unset($data[$key]);

			if (function_exists('cacti_log')) {
				cacti_log('WARNING: RESTAPI scrubbed sensitive member "' . $key . '" from a response; review the resource definition', false, 'RESTAPI');
			}

			continue;
		}

		if (is_array($value)) {
			$data[$key] = restapi_scrub($value);
		}
	}

	return $data;
}

/**
 * Encode data as JSON.
 *
 * @param mixed $data Data.
 *
 * @return string
 */
function restapi_json_encode(mixed $data): string {
	$flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE;

	if (isset($_GET['pretty']) && $_GET['pretty'] !== '0') {
		$flags |= JSON_PRETTY_PRINT;
	}

	$json = json_encode($data, $flags);

	return $json === false ? '{}' : $json;
}

/**
 * Common security headers for API responses.
 *
 * @return void
 */
function restapi_common_headers(): void {
	header_remove('Set-Cookie');
	header_remove('X-Powered-By');
	header('X-Content-Type-Options: nosniff');
	header('Referrer-Policy: no-referrer');
	header('X-Frame-Options: DENY');
}

/**
 * Send a JSON body with ETag support. Exits.
 *
 * @param int                  $status  HTTP status.
 * @param mixed                $data    Body data.
 * @param array<string,string> $headers Extra headers.
 * @param string               $type    Content type.
 *
 * @return never
 */
function restapi_send(int $status, mixed $data, array $headers = [], string $type = 'application/json'): never {
	$body = restapi_json_encode(restapi_scrub($data));
	$etag = '"' . sha1($body) . '"';

	restapi_common_headers();

	foreach ($headers as $name => $value) {
		header($name . ': ' . $value);
	}

	header('Cache-Control: private, no-cache');
	header('Vary: Authorization');

	if ($status === 200) {
		header('ETag: ' . $etag);

		$match = $_SERVER['HTTP_IF_NONE_MATCH'] ?? '';

		if ($match !== '' && in_array($etag, array_map('trim', explode(',', $match)), true)) {
			http_response_code(304);
			restapi_response_bytes(0);

			exit;
		}
	}

	http_response_code($status);
	header('Content-Type: ' . $type . '; charset=utf-8');
	header('Content-Length: ' . strlen($body));

	restapi_response_bytes(strlen($body));

	if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
		print $body;
	}

	exit;
}

/**
 * Send raw bytes (images, CSV). Exits.
 *
 * @param string $content Body.
 * @param string $type    Content type.
 *
 * @return never
 */
function restapi_send_raw(string $content, string $type): never {
	restapi_common_headers();

	header('Content-Type: ' . $type);
	header('Cache-Control: private, max-age=60');
	header('Content-Length: ' . strlen($content));

	http_response_code(200);
	restapi_response_bytes(strlen($content));

	if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
		print $content;
	}

	exit;
}
