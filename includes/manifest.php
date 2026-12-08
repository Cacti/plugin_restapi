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

/**
 * Remove files an upgrade left behind, as described by manifest.json.
 *
 * Paths under "tombstones" (shipped by an older version, since moved or
 * removed), the dev-only tests/ tree and the phpunit.xml test configuration
 * are deleted. Paths under "whitelist" (user data such as config.php) and
 * any VCS metadata (.git*) are never touched. A path that resolves outside
 * the plugin directory (a tampered manifest.json) is refused, and anything
 * that cannot be removed is reported to the Cacti log. A top-level entry
 * that is neither expected nor a tombstone nor whitelisted is logged and
 * left in place. Called on a plugin version change. A development checkout
 * (a .git entry in the plugin directory) is never pruned.
 *
 * @param string $plugin_dir Absolute path of the plugin directory.
 *
 * @return void
 */
function restapi_prune_files(string $plugin_dir): void {
	$manifest_path = $plugin_dir . '/manifest.json';

	if (!is_readable($manifest_path) || file_exists($plugin_dir . '/.git')) {
		return;
	}

	$manifest = json_decode((string) file_get_contents($manifest_path), true);

	if (!is_array($manifest)) {
		cacti_log('WARNING: RESTAPI manifest.json could not be parsed; skipping file prune', false, 'RESTAPI');

		return;
	}

	$tombstones = isset($manifest['tombstones']) && is_array($manifest['tombstones']) ? $manifest['tombstones'] : [];
	$expected   = isset($manifest['expected']) && is_array($manifest['expected']) ? $manifest['expected'] : [];
	$whitelist  = isset($manifest['whitelist']) && is_array($manifest['whitelist']) ? $manifest['whitelist'] : [];

	$protected = function (string $rel) use ($whitelist): bool {
		if (str_starts_with($rel, '.git') || str_starts_with($rel, '.md')) {
			return true;
		}

		foreach ($whitelist as $entry) {
			$entry = trim(restapi_str($entry), '/');

			if ($entry !== '' && ($rel                          === $entry
				|| strncmp($rel, $entry . '/', strlen($entry) + 1) === 0
				|| strncmp($entry, $rel . '/', strlen($rel) + 1)   === 0)) {
				return true;
			}
		}

		return false;
	};

	// Resolve the plugin directory so a tampered manifest.json cannot steer the prune outside of it.
	$plugin_real = (string) realpath($plugin_dir);

	$remove   = $tombstones;
	$remove[] = 'tests/';
	$remove[] = 'phpunit.xml';

	foreach ($remove as $rel) {
		$rel = trim(restapi_str($rel), '/');

		if ($rel === '' || $protected($rel)) {
			continue;
		}

		$segments = explode('/', $rel);

		if (in_array('.', $segments, true) || in_array('..', $segments, true)) {
			cacti_log(sprintf('WARNING: RESTAPI prune refused to remove %s: path contains a traversal segment (tampered manifest.json?)', $rel), false, 'RESTAPI');

			continue;
		}

		$path = $plugin_dir . '/' . $rel;

		if (!is_link($path) && !file_exists($path)) {
			continue;
		}

		$anchor = is_link($path) ? dirname($path) : $path;
		$real   = realpath($anchor);

		if ($real === false || ($real !== $plugin_real && strncmp($real, $plugin_real . DIRECTORY_SEPARATOR, strlen($plugin_real) + 1) !== 0)) {
			cacti_log(sprintf('WARNING: RESTAPI prune refused to remove %s: path resolves outside the plugin directory (tampered manifest.json?)', $rel), false, 'RESTAPI');

			continue;
		}

		$removed = (is_dir($path) && !is_link($path)) ? restapi_rmtree($path) : restapi_remove_path($path, false);

		if (!$removed) {
			cacti_log(sprintf('WARNING: RESTAPI upgrade could not remove %s (check file/directory permissions)', $rel), false, 'RESTAPI');
		}
	}

	$known = [];

	foreach (array_merge($expected, $tombstones) as $entry) {
		$top = explode('/', trim(restapi_str($entry), '/'))[0];

		if ($top !== '') {
			$known[$top] = true;
		}
	}

	$entries = scandir($plugin_dir);

	foreach (($entries !== false ? $entries : []) as $entry) {
		if ($entry === '.' || $entry === '..' || $entry === 'tests' || $entry === 'phpunit.xml' || $protected($entry) || isset($known[$entry])) {
			continue;
		}

		cacti_log(sprintf('WARNING: RESTAPI upgrade found a file/directory not described in manifest.json: %s (left in place)', $entry), false, 'RESTAPI');
	}
}

/**
 * Recursively delete a directory. Symlinks are removed without being
 * followed. Helper for restapi_prune_files().
 *
 * @param string $dir Absolute path of the directory to remove.
 *
 * @return bool True when the directory and everything under it was removed.
 */
function restapi_rmtree(string $dir): bool {
	$entries = scandir($dir);
	$ok      = true;

	foreach (($entries !== false ? $entries : []) as $entry) {
		if ($entry === '.' || $entry === '..') {
			continue;
		}

		$path = $dir . '/' . $entry;

		if (is_dir($path) && !is_link($path)) {
			if (!restapi_rmtree($path)) {
				$ok = false;
			}
		} elseif (!restapi_remove_path($path, false)) {
			$ok = false;
		}
	}

	// Only an emptied directory can be removed.
	if ($ok && !restapi_remove_path($dir, true)) {
		$ok = false;
	}

	return $ok;
}

/**
 * Remove one file, symlink or empty directory, checking permissions first
 * so a read-only tree is reported rather than raising PHP warnings.
 *
 * @param string $path      Absolute path.
 * @param bool   $directory True to remove an empty directory.
 *
 * @return bool True when the path was removed.
 */
function restapi_remove_path(string $path, bool $directory): bool {
	if (!is_writable(dirname($path))) {
		return false;
	}

	return $directory ? rmdir($path) : unlink($path);
}
