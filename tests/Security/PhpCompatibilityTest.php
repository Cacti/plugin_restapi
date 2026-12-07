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
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

beforeEach(function (): void {
	restapi_test_reset();
});

/*
 * Verify plugin source files do not use syntax newer than the plugin's
 * PHP floor. The plugin supports PHP 8.1 (README), so PHP 8.2, 8.3 and 8.4
 * only syntax is rejected. The test suite itself needs PHP 8.2 (Pest 3).
 */

// Discovered recursively so new production PHP files are covered automatically.
$pluginRoot = realpath(__DIR__ . '/../..');

if ($pluginRoot === false) {
	throw new RuntimeException('Unable to resolve the plugin root directory');
}

$files = [];

$iterator = new RecursiveIteratorIterator(
	new RecursiveDirectoryIterator($pluginRoot, FilesystemIterator::SKIP_DOTS)
);

foreach ($iterator as $file) {
	if ($file->getExtension() !== 'php') {
		continue;
	}

	$relativeFile = ltrim(str_replace($pluginRoot, '', $file->getPathname()), DIRECTORY_SEPARATOR);
	$relativeFile = str_replace(DIRECTORY_SEPARATOR, '/', $relativeFile);

	// config.php is the site's generated secret (often readable only by the web user), not shipped code.
	if (preg_match('#^(tests|vendor|node_modules|assets)/#', $relativeFile) || $relativeFile === 'config.php') {
		continue;
	}

	$files[] = $relativeFile;
}

sort($files);

$patterns = [
	'readonly classes (PHP 8.2)'                         => '/^\s*(?:(?:final|abstract)\s+)*readonly\s+(?:(?:final|abstract)\s+)*class\s+\w+/m',
	'disjunctive normal form types (PHP 8.2)'            => '/[(,]\s*\([A-Za-z_\\\\]+\s*&[^)]*\)\s*\|/',
	'true, false or null as a standalone type (PHP 8.2)' => '/\bfunction\b[^{;]*?(?:[(,]\s*(?:true|false|null)\s+&?\$|\)\s*:\s*(?:true|false|null)\s*[{;])/',
	'constants in traits (PHP 8.2)'                      => '/\btrait\s+\w+\s*\{[^}]*\bconst\b/s',
	'the #[Override] attribute (PHP 8.3)'                => '/#\[\s*\\\\?Override\s*\]/i',
	'json_validate() (PHP 8.3)'                          => '/\bjson_validate\s*\(/',
	'typed class constants (PHP 8.3)'                    => '/\bconst\s+(?:\?\s*)?[A-Za-z_\\\\][A-Za-z0-9_\\\\]*(?:\s*\|\s*(?:\?\s*)?[A-Za-z_\\\\][A-Za-z0-9_\\\\]*)*\s+[A-Za-z_][A-Za-z0-9_]*\s*=/',
	'a dynamic class constant fetch (PHP 8.3)'           => '/::\s*\{\s*\$/',
	'asymmetric visibility (PHP 8.4)'                    => '/\bprivate\s*\(\s*set\s*\)|\bprotected\s*\(\s*set\s*\)/',
	'the #[Deprecated] attribute (PHP 8.4)'              => '/#\[\s*\\\\?Deprecated\b/i',
	'array_find()/array_any()/array_all() (PHP 8.4)'     => '/\barray_(find|any|all)\s*\(/',
	'each() (removed in PHP 8.0)'                        => '/(?<![.>$])\beach\s*\(/',
	'create_function() (removed in PHP 8.0)'             => '/(?<![.>])\bcreate_function\s*\(/',
];

foreach ($patterns as $feature => $pattern) {
	it('does not use ' . $feature, function () use ($files, $feature, $pattern) {
		foreach ($files as $relativeFile) {
			expect(preg_match($pattern, plugin_test_read_source($relativeFile)))->toBe(0, $relativeFile . ' uses ' . $feature);
		}
	});
}
