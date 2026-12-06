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
 * Pest configuration file. Pest runs from the Cacti root (see
 * .github/workflows/plugin-ci-workflow.yml), so it loads Cacti's
 * tests/Pest.php, not this one. The bootstrap is loaded through
 * phpunit.xml (tests/bootstrap-unit.php) and every test file resets the
 * stubs with beforeEach(restapi_test_reset(...)).
 */
