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

	/** Canonical code when the HTTP status alone does not decide it (FAILED_PRECONDITION is 400, ALREADY_EXISTS 409). */
	public string $canonical = '';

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
 * @param array{title:string,schema:string} $res  Resource definition (title and schema are used).
 * @param string                            $name Resource name, such as devices/12.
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
		413     => 'INVALID_ARGUMENT',
		415     => 'INVALID_ARGUMENT',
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
 * Build the google.rpc.Status body of an error. Members carry their
 * protobuf names here; restapi_send() writes them as JSON names
 * (fieldViolations, retryDelay) like every other response.
 *
 * @param RestApiError $e Error.
 *
 * @return array{error:array<string,mixed>}
 */
function restapi_error_body(RestApiError $e): array {
	$metadata = [];

	foreach ($e->metadata as $key => $value) {
		$metadata[(string) $key] = is_array($value) ? implode(',', array_map('restapi_str', $value)) : (is_bool($value) ? ($value ? 'true' : 'false') : (string) $value);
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
			'field_violations' => [['field' => restapi_json_name($e->field), 'description' => $e->getMessage(), 'reason' => $e->reason]],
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
			'status'  => $e->canonical !== '' ? $e->canonical : restapi_status_name($e->status),
			'details' => $details,
		],
	];
}

/**
 * The lowerCamelCase JSON name of a field, as protoc derives json_name:
 * an underscore (or hyphen) is dropped and the next character upper cased.
 *
 * @param string $name Field or collection name (host_template_id, data-sources).
 *
 * @return string
 */
function restapi_json_name(string $name): string {
	return (string) preg_replace_callback('/[_-]+(.)/', function (array $m): string {
		return strtoupper($m[1]);
	}, $name);
}

/**
 * The snake_case form of a lowerCamelCase name: pageSize becomes page_size.
 *
 * @param string $name Name.
 *
 * @return string
 */
function restapi_snake_name(string $name): string {
	return strtolower((string) preg_replace('/(?<=[a-z0-9])([A-Z])/', '_$1', $name));
}

/**
 * Field key for a name given in either its JSON (lowerCamelCase) or its
 * protobuf (snake_case) form, as Google APIs accept both.
 *
 * @param string              $name   Name sent by the client.
 * @param array<string,mixed> $fields Fields keyed by protobuf name.
 *
 * @return string|null
 */
function restapi_field_key(string $name, array $fields): ?string {
	if (isset($fields[$name])) {
		return $name;
	}

	foreach (array_keys($fields) as $key) {
		if (restapi_json_name((string) $key) === $name) {
			return (string) $key;
		}
	}

	return null;
}

/**
 * JSON names of a list of fields, for error messages and metadata.
 *
 * @param array<int|string> $names Protobuf names.
 *
 * @return array<string>
 */
function restapi_json_names(array $names): array {
	return array_map(function (int|string $name): string {
		return restapi_json_name((string) $name);
	}, array_values($names));
}

/**
 * Convert every member name of a response to its JSON name, as proto3 JSON
 * does. Map values (ErrorInfo metadata) and @type keep their keys.
 *
 * @param mixed $data Response data.
 *
 * @return mixed
 */
function restapi_json_keys(mixed $data): mixed {
	if (!is_array($data)) {
		return $data;
	}

	$out = [];

	foreach ($data as $key => $value) {
		if (is_string($key) && $key !== '' && $key[0] !== '@') {
			$value = $key === 'metadata' ? $value : restapi_json_keys($value);
			$key   = restapi_json_name($key);
		} else {
			$value = restapi_json_keys($value);
		}

		$out[$key] = $value;
	}

	return $out;
}

/**
 * Query parameters with lowerCamelCase names (pageSize) folded to their
 * protobuf names (page_size), as gRPC transcoding accepts both.
 *
 * @param array<int|string,mixed> $params Query parameters.
 *
 * @return array<int|string,mixed>
 *
 * @throws RestApiError
 */
function restapi_normalize_params(array $params): array {
	$out = [];

	foreach ($params as $name => $value) {
		$key = is_string($name) ? restapi_snake_name($name) : $name;

		if (array_key_exists($key, $out)) {
			throw new RestApiError(400, 'DUPLICATE_PARAMETER', 'Send "' . restapi_json_name((string) $key) . '" once, in either its camelCase or snake_case form', [], [], restapi_json_name((string) $key));
		}

		$out[$key] = $value;
	}

	return $out;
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
		// AIP-158 paging member, under its protobuf or JSON name (openapi.json); it carries an offset, not a credential
		if ($key === 'next_page_token' || $key === 'nextPageToken') {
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
 * The JSON body of a response: sensitive members scrubbed, then member
 * names written as JSON names. A document with its own names (openapi.json)
 * describes fields and holds no data, so it is neither renamed nor
 * scrubbed: write-only credential fields must stay in its request schemas.
 *
 * @param mixed $data       Body data.
 * @param bool  $json_names Write member names as JSON names; false for a document with its own.
 *
 * @return string
 */
function restapi_response_body(mixed $data, bool $json_names = true): string {
	return restapi_json_encode($json_names ? restapi_json_keys(restapi_scrub($data)) : $data);
}
