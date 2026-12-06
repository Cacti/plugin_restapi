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
 * An error that becomes an RFC 7807 problem response.
 */
class RestApiError extends Exception {
	public int $status;
	public string $title;
	public array $extra;
	public array $headers;

	/**
	 * @param int                  $status  HTTP status.
	 * @param string               $title   Short summary.
	 * @param string               $detail  Human readable detail.
	 * @param array<string,mixed>  $extra   Extra problem members.
	 * @param array<string,string> $headers Extra response headers.
	 */
	public function __construct(int $status, string $title, string $detail = '', array $extra = [], array $headers = []) {
		parent::__construct($detail !== '' ? $detail : $title, $status);

		$this->status  = $status;
		$this->title   = $title;
		$this->extra   = $extra;
		$this->headers = $headers;
	}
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
 * Send an RFC 7807 problem response. Exits.
 *
 * @param int                  $status  HTTP status.
 * @param string               $title   Summary.
 * @param string               $detail  Detail.
 * @param array<string,mixed>  $extra   Extra members.
 * @param array<string,string> $headers Extra headers.
 *
 * @return never
 */
function restapi_problem(int $status, string $title, string $detail = '', array $extra = [], array $headers = []): never {
	$body = ['type' => 'about:blank', 'title' => $title, 'status' => $status];

	if ($detail !== '') {
		$body['detail'] = $detail;
	}

	restapi_send($status, array_merge($body, $extra), $headers, 'application/problem+json');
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
