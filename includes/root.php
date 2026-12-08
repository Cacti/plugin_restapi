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
 * Locate the Cacti root by walking up the requested script path. This is
 * done on the path as requested rather than the resolved one, so a plugin
 * directory that is a symlink still finds the Cacti it is linked into.
 *
 * @return string
 */
function restapi_cacti_root(): string {
	// Runs before functions.php is loaded, so it cannot use restapi_str().
	$script = $_SERVER['SCRIPT_FILENAME'] ?? '';
	$script = is_string($script) ? $script : '';

	if ($script !== '') {
		if ($script[0] !== '/' && !preg_match('#^[A-Za-z]:[\\\\/]#', $script)) {
			$script = getcwd() . '/' . $script;
		}

		$dir = dirname($script);

		for ($i = 0; $i < 4; $i++) {
			$dir = dirname($dir);

			if (is_file($dir . '/include/global.php')) {
				return $dir;
			}
		}
	}

	return dirname(__DIR__, 3);
}
