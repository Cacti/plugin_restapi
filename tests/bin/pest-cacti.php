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
 * Run Pest inside a real Cacti, for the integration suite. Cacti 1.2's
 * include/global.php must be included in the global scope, and PHPUnit
 * includes its bootstrap from inside a method, so Cacti is loaded here and
 * Pest is started afterwards. From the Cacti directory:
 *
 *   php plugins/restapi/tests/bin/pest-cacti.php <path to pest> \
 *       --configuration=plugins/restapi/tests/phpunit-integration.xml
 *
 * RESTAPI_E2E_BASE (such as http://127.0.0.1:8080/cacti/plugins/restapi/api.php/v1)
 * also runs the HTTP tests against a web server serving this Cacti.
 */

if (PHP_SAPI !== 'cli') {
	exit(1);
}

$restapi_pest = (string) ($argv[1] ?? '');

if ($restapi_pest === '' || !is_file($restapi_pest)) {
	fwrite(STDERR, 'usage: php tests/bin/pest-cacti.php <path to pest> [pest options]' . PHP_EOL);

	exit(2);
}

$restapi_pest = (string) realpath($restapi_pest);
$restapi_root = getenv('CACTI_ROOT') ?: (is_file('include/cli_check.php') ? (string) getcwd() : dirname(__DIR__, 4));

chdir($restapi_root);

include('./include/cli_check.php');
include_once('./plugins/restapi/setup.php');
include_once('./plugins/restapi/includes/loader.php');

$_SERVER['argv'] = array_merge([$restapi_pest], array_slice($argv, 2));
$_SERVER['argc'] = count($_SERVER['argv']);
$argv            = $_SERVER['argv'];
$argc            = $_SERVER['argc'];

require($restapi_pest);
