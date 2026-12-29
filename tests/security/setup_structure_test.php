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
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 */

beforeEach(function (): void {
	restapi_test_reset();
});

$source   = plugin_test_read_source('setup.php');
$infoFile = parse_ini_file(__DIR__ . '/../../INFO', true);

if (!is_array($infoFile) || !isset($infoFile['info']) || !is_array($infoFile['info'])) {
	throw new RuntimeException('Unable to parse the INFO section');
}

$info = $infoFile['info'];

it('defines the plugin lifecycle functions', function () use ($source) {
	foreach (['install', 'uninstall', 'version', 'check_config', 'upgrade'] as $name) {
		expect($source)->toContain('function plugin_restapi_' . $name . '(');
	}
});

it('registers its hooks and realms through the plugin API', function () use ($source) {
	expect($source)->toContain("api_plugin_register_hook('restapi', 'top_header_tabs'");
	expect($source)->toContain("api_plugin_register_realm('restapi', 'restapi.php,restapi_keys.php,docs.php'");
	expect($source)->toContain("api_plugin_register_realm('restapi', 'restapi_admin.php'");
});

it('declares the plugin name, version and Cacti floor in INFO', function () use ($info) {
	expect($info['name'] ?? '')->toBe('restapi');
	expect($info['version'] ?? '')->toMatch('/^\d+\.\d+(\.\d+)?$/');
	expect($info['compat'] ?? '')->toBe('1.2.32');
});

it('undoes its install on a Cacti older than the INFO floor, and only there', function (string $version, bool $refused) {
	$running = $GLOBALS['config']['cacti_version'];

	$GLOBALS['config']['cacti_version'] = $version;

	ob_start();

	try {
		expect(restapi_refuse_old_cacti())->toBe($refused);

		// The install stops there: it registers no hook and creates no table.
		if ($refused) {
			plugin_restapi_install();
		}
	} finally {
		$output = ob_get_clean();

		$GLOBALS['config']['cacti_version'] = $running;
	}

	$deletes = array_filter($GLOBALS['restapi_test_sql'], fn (array $q): bool => str_starts_with($q[0], 'DELETE FROM plugin_config') && $q[1] === ['restapi']);

	expect(count($deletes))->toBe($refused ? 2 : 0);
	expect(in_array(['raise_message', 'restapi_compat'], $GLOBALS['restapi_test_calls'], true))->toBe($refused);
	expect($output)->toBe($refused ? str_repeat("ERROR: The REST API plugin needs Cacti 1.2.32 or later. This is Cacti $version, so it was not installed." . PHP_EOL, 2) : '');
	expect(count($GLOBALS['restapi_test_sql']))->toBe(count($deletes));
	expect(count($GLOBALS['restapi_test_log']))->toBe($refused ? 2 : 0);
})->with([
	'1.2.31' => ['1.2.31', true],
	'1.2.32' => ['1.2.32', false],
	'1.3.0'  => ['1.3.0', false],
]);

it('protects the web pages with Cacti authentication', function () {
	expect(plugin_test_read_source('restapi.php'))->toContain("include('./include/auth.php');");
});

it('refuses methods the API never uses before loading Cacti', function () {
	$api   = plugin_test_read_source('api.php');
	$check = strpos($api, "['GET', 'HEAD', 'POST', 'PATCH', 'DELETE', 'OPTIONS']");

	expect($check)->toBeInt()->toBeLessThan(strpos($api, "include('./include/global.php');"));
});

it('keeps includes/functions.php self-contained for the hooks that load it alone', function () {
	$defined = [];

	foreach (glob(dirname(__DIR__, 2) . '/includes/*.php') ?: [] as $file) {
		preg_match_all('/^function (restapi_\w+)\(/m', (string) file_get_contents($file), $m);

		foreach ($m[1] as $name) {
			$defined[$name] = basename($file);
		}
	}

	preg_match_all('/\b(restapi_\w+)\s*\(/', plugin_test_read_source('includes/functions.php'), $calls);

	$elsewhere = array_filter(array_unique($calls[1]), fn (string $name): bool => ($defined[$name] ?? 'functions.php') !== 'functions.php');

	expect(array_values($elsewhere))->toBe([]);
});
