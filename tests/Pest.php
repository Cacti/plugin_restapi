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

uses()->beforeEach(function () {
	$GLOBALS['restapi_test_settings'] = [
		'restapi_key_reminder_days' => '14',
		'restapi_page_size_default' => '50',
		'restapi_page_size_max'     => '500',
	];
	$GLOBALS['restapi_test_db']  = [];
	$GLOBALS['restapi_test_log'] = [];
})->in(__DIR__);
