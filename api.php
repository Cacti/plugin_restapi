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

/*
 * REST API front controller, following Google's API Improvement Proposals
 * (AIP) in the gRPC HTTP/JSON transcoding style.
 *
 *   GET    /plugins/restapi/api.php/v1/<collection>[/<id>[/<child>]][:<method>]
 *   POST   /plugins/restapi/api.php/v1/<collection>            Create
 *   PATCH  /plugins/restapi/api.php/v1/<collection>/<id>       Update
 *   DELETE /plugins/restapi/api.php/v1/<collection>/<id>       Delete
 *   POST   /plugins/restapi/api.php/v1/<collection>/<id>:<method>
 *
 * Servers without PATH_INFO support can use ?route=/v1/<resource>.
 */

$restapi_method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// Methods the API never uses (PUT, TRACE, ...) are rejected before Cacti is
// even loaded, with the same google.rpc.Status body as every other error.
if (!in_array($restapi_method, ['GET', 'HEAD', 'POST', 'PATCH', 'DELETE', 'OPTIONS'], true)) {
	header('Allow: GET, HEAD, POST, PATCH, DELETE, OPTIONS');
	header('Content-Type: application/json; charset=utf-8');
	http_response_code(405);

	print json_encode([
		'error' => [
			'code'    => 405,
			'message' => 'Only GET, HEAD, POST, PATCH, DELETE and OPTIONS are supported.',
			'status'  => 'UNIMPLEMENTED',
			'details' => [[
				'@type'    => 'type.googleapis.com/google.rpc.ErrorInfo',
				'reason'   => 'METHOD_NOT_ALLOWED',
				'domain'   => 'restapi.cacti.net',
				'metadata' => ['method' => substr(preg_replace('/[^A-Z]/', '', strtoupper(is_string($restapi_method) ? $restapi_method : '')) ?? '', 0, 16)],
			]],
		],
	], JSON_UNESCAPED_SLASHES);

	exit;
}

/**
 * Session handler that stores nothing. API calls authenticate with a key on
 * every request, so they must never create a Cacti session or cookie.
 */
final class RestApiNullSession implements SessionHandlerInterface {
	/**
	 * Open the session store.
	 *
	 * @param string $path Save path (unused).
	 * @param string $name Session name (unused).
	 *
	 * @return bool
	 */
	public function open(string $path, string $name): bool {
		return true;
	}

	/**
	 * Close the session store.
	 *
	 * @return bool
	 */
	public function close(): bool {
		return true;
	}

	/**
	 * Read a session; there is never any data.
	 *
	 * @param string $id Session id (unused).
	 *
	 * @return string
	 */
	public function read(string $id): string {
		return '';
	}

	/**
	 * Write a session; the data is discarded.
	 *
	 * @param string $id   Session id (unused).
	 * @param string $data Session data (unused).
	 *
	 * @return bool
	 */
	public function write(string $id, string $data): bool {
		return true;
	}

	/**
	 * Destroy a session.
	 *
	 * @param string $id Session id (unused).
	 *
	 * @return bool
	 */
	public function destroy(string $id): bool {
		return true;
	}

	/**
	 * Garbage collection; nothing is stored, so nothing is removed.
	 *
	 * @param int $max_lifetime Maximum lifetime (unused).
	 *
	 * @return int Number of sessions removed.
	 */
	public function gc(int $max_lifetime): int {
		return 0;
	}
}

ini_set('session.use_cookies', '0');
ini_set('session.use_trans_sid', '0');
ini_set('session.gc_probability', '0');
session_cache_limiter('');
session_set_save_handler(new RestApiNullSession(), true);

/**
 * Startup function of csrf-magic, the CSRF library of Cacti 1.2.x: Cacti's
 * own, and then no check and no token in the output. The method gets its
 * name back here, so what Cacti logs from now on names the real one. Before
 * this point, and on Cacti 1.3 until it has loaded, a log entry about a
 * refused request value can say RESTAPI_POST.
 *
 * @return void
 */
function restapi_csrf_startup(): void {
	if (function_exists('csrf_startup')) {
		csrf_startup();
	}

	if (function_exists('csrf_conf')) {
		csrf_conf('defer', true);
		csrf_conf('rewrite', false);
		restapi_csrf_restore_post($_SERVER);
	}
}

$restapi_csrf            = isset($GLOBALS['csrf']) && is_array($GLOBALS['csrf']) ? $GLOBALS['csrf'] : [];
$restapi_csrf['startup'] = 'restapi_csrf_startup';
$GLOBALS['csrf']         = $restapi_csrf;

unset($restapi_csrf);

include_once(__DIR__ . '/includes/root.php');
include_once(__DIR__ . '/includes/csrf.php');
chdir(restapi_cacti_root());

restapi_csrf_hide_post($_SERVER);

// for when Cacti ends the request while it loads; runs before the shutdown functions Cacti registers
register_shutdown_function(function (): void {
	restapi_csrf_restore_post($_SERVER);
});

$restapi_ob_level = ob_get_level();

include('./include/global.php');

restapi_csrf_restore_post($_SERVER);

// Drop every output buffer opened while Cacti loaded, by Cacti or a plugin, with what it holds. Cacti 1.3
// opens one that writes its CSRF token into HTML, and a JSON value may contain HTML.
while (ob_get_level() > $restapi_ob_level && ob_end_clean()) {
}

unset($restapi_ob_level);

// a PHP warning belongs in the log; printed before the answer it would break its JSON
ini_set('display_errors', '0');

if (session_status() === PHP_SESSION_ACTIVE) {
	session_abort();
}

$_SESSION = [];

header_remove('Set-Cookie');
header_remove('Last-Modified');

include_once('./plugins/restapi/setup.php');
include_once('./plugins/restapi/includes/loader.php');

restapi_api_main();
