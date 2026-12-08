<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
*/

/*
 * Bootstrap of the integration suite. Cacti and the plugin are already
 * loaded by tests/bin/pest-cacti.php; this only refuses to run without them
 * so the suite never touches a database by accident.
 */

if (!function_exists('db_fetch_cell') || !function_exists('restapi_run_query')) {
	fwrite(STDERR, 'The integration suite runs inside Cacti: php plugins/restapi/tests/bin/pest-cacti.php <pest> --configuration=plugins/restapi/tests/phpunit-integration.xml' . PHP_EOL);

	exit(1);
}

$called_by_script_server = true;

require_once(__DIR__ . '/../scripts/ss_restapi_stats.php');
