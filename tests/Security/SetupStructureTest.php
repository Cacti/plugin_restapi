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

it('protects the web pages with Cacti authentication', function () {
	expect(plugin_test_read_source('restapi.php'))->toContain("include('./include/auth.php');");
});

it('refuses anything but GET, HEAD and OPTIONS before loading Cacti', function () {
	$api = plugin_test_read_source('api.php');

	expect(strpos($api, "['GET', 'HEAD', 'OPTIONS']"))->toBeLessThan(strpos($api, "include('./include/global.php');"));
});
