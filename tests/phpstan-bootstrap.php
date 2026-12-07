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

/*
 * PHPStan bootstrap: Cacti's constants, so the analyser knows their values.
 * Nothing here connects to a database.
 */

$restapi_cacti = getenv('CACTI_ROOT') ?: dirname(__DIR__, 3);

require_once $restapi_cacti . '/include/global_constants.php';

// Cacti defines CACTI_VERSION at runtime in include/global.php.
if (!defined('CACTI_VERSION')) {
	define('CACTI_VERSION', trim((string) file_get_contents($restapi_cacti . '/include/cacti_version')));
}
