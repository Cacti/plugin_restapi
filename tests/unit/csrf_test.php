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
 * Run api.php from a stand-in Cacti root whose include/global.php is the
 * given code, and return what the script printed. The stand-in setup.php
 * and loader print the method the plugin sees once Cacti has loaded.
 *
 * @param string $method Request method.
 * @param string $global Body of the stand-in include/global.php.
 *
 * @return string
 */
function restapi_run_front_controller(string $method, string $global): string {
	$root   = sys_get_temp_dir() . '/restapi-front-' . bin2hex(random_bytes(6));
	$plugin = $root . '/plugins/restapi';
	$files  = [
		$root . '/include/global.php'          => "<?php\nprint 'loading:' . \$_SERVER['REQUEST_METHOD'] . ';';\n" . $global,
		$root . '/prepend.php'                 => '<?php $_SERVER["REQUEST_METHOD"] = ' . var_export($method, true) . '; $_SERVER["SCRIPT_FILENAME"] = ' . var_export($plugin . '/api.php', true) . ';',
		$plugin . '/setup.php'                 => '<?php',
		$plugin . '/includes/loader.php'       => "<?php function restapi_api_main() { print 'serving:' . \$_SERVER['REQUEST_METHOD'] . ';'; }",
		$plugin . '/api.php'                   => plugin_test_read_source('api.php'),
		$plugin . '/includes/root.php'         => plugin_test_read_source('includes/root.php'),
		$plugin . '/includes/csrf.php'         => plugin_test_read_source('includes/csrf.php'),
	];

	mkdir($root . '/include', 0700, true);
	mkdir($plugin . '/includes', 0700, true);

	try {
		foreach ($files as $file => $source) {
			file_put_contents($file, $source);
		}

		$process = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=0', '-d', 'auto_prepend_file=' . $root . '/prepend.php', $plugin . '/api.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

		if ($process === false) {
			throw new RuntimeException('Unable to start PHP');
		}

		$output = (string) stream_get_contents($pipes[1]);

		stream_get_contents($pipes[2]);
		proc_close($process);

		return $output;
	} finally {
		array_map('unlink', array_keys($files));
		array_map('rmdir', [$plugin . '/includes', $plugin, $root . '/plugins', $root . '/include', $root]);
	}
}

describe('the request method while Cacti loads', function () {
	it('hides only POST, and restores it', function (string $method, string $hidden) {
		$server = ['REQUEST_METHOD' => $method, 'HTTP_X_HTTP_METHOD_OVERRIDE' => 'POST'];

		restapi_csrf_hide_post($server);

		expect($server['REQUEST_METHOD'])->toBe($hidden);

		restapi_csrf_restore_post($server);
		restapi_csrf_restore_post($server);

		expect($server)->toBe(['REQUEST_METHOD' => $method, 'HTTP_X_HTTP_METHOD_OVERRIDE' => 'POST']);
	})->with([
		['POST', 'RESTAPI_POST'],
		['GET', 'GET'],
		['HEAD', 'HEAD'],
		['PATCH', 'PATCH'],
		['DELETE', 'DELETE'],
		['OPTIONS', 'OPTIONS'],
	]);

	it('leaves a request without a method alone', function () {
		$server = [];

		restapi_csrf_hide_post($server);
		restapi_csrf_restore_post($server);

		expect($server)->toBe([]);
	});

	it('gives the API the real method back', function (string $method, string $loading) {
		expect(restapi_run_front_controller($method, ''))->toBe('loading:' . $loading . ';serving:' . $method . ';');
	})->with([['POST', 'RESTAPI_POST'], ['GET', 'GET'], ['PATCH', 'PATCH']]);

	it('gives it back to Cacti\'s shutdown handler when Cacti stops while loading', function (string $end) {
		$global = "register_shutdown_function(function () { print 'shutdown:' . \$_SERVER['REQUEST_METHOD'] . ';'; });\n" . $end;

		expect(restapi_run_front_controller('POST', $global))->toBe('loading:RESTAPI_POST;shutdown:POST;');
	})->with(['exit' => 'exit;', 'exception' => "throw new RuntimeException('no database');", 'fatal error' => 'restapi_no_such_function();']);

	it('never lets a client name the hidden method itself', function () {
		expect(restapi_run_front_controller('RESTAPI_POST', ''))->toContain('METHOD_NOT_ALLOWED')->not->toContain('loading:');
	});

	it('gives it back as soon as csrf-magic starts, with the check deferred', function () {
		$global = "function csrf_startup() { print 'startup;'; }\n"
			. "function csrf_conf(\$key, \$value) { print \$key . '=' . var_export(\$value, true) . ';'; }\n"
			. "\$GLOBALS['csrf']['startup']();\n"
			. "print 'later:' . \$_SERVER['REQUEST_METHOD'] . ';';";

		expect(restapi_run_front_controller('POST', $global))->toBe('loading:RESTAPI_POST;startup;defer=true;rewrite=false;later:POST;serving:POST;');
	});

	it('takes off the output filter Cacti adds for its web pages', function () {
		$global = "ob_start(fn (\$buffer) => str_replace('serving', 'rewritten', \$buffer));";

		expect(restapi_run_front_controller('GET', $global))->toBe('loading:GET;serving:GET;');
	});
});
