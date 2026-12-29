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

/*
 * How api.php passes Cacti's CSRF check. Loaded before Cacti, so nothing
 * here may use a Cacti function.
 *
 * While include/global.php loads, Cacti refuses every POST that carries no
 * form token, and an API client has none to send. Cacti 1.2.x (csrf-magic)
 * has a setting that skips the check, which api.php uses; Cacti 1.3 does
 * not. Both check only a request whose method is exactly POST, so api.php
 * gives a POST another name while Cacti loads, on 1.2.x until csrf-magic
 * has read that setting.
 *
 * This is for api.php alone. It accepts a bearer key and nothing else, never
 * a session or another cookie, so a forged request from a browser has no
 * identity to use. A page that accepts a Cacti session must not load this file.
 */

const RESTAPI_HIDDEN_POST = 'RESTAPI_POST';

/**
 * Give a POST the name Cacti's CSRF check does not act on.
 *
 * @param array<mixed> $server $_SERVER.
 *
 * @return void
 */
function restapi_csrf_hide_post(array &$server): void {
	if (($server['REQUEST_METHOD'] ?? '') === 'POST') {
		$server['REQUEST_METHOD'] = RESTAPI_HIDDEN_POST;
	}
}

/**
 * Give a hidden POST its name back. Does nothing when called again.
 *
 * @param array<mixed> $server $_SERVER.
 *
 * @return void
 */
function restapi_csrf_restore_post(array &$server): void {
	if (($server['REQUEST_METHOD'] ?? '') === RESTAPI_HIDDEN_POST) {
		$server['REQUEST_METHOD'] = 'POST';
	}
}
