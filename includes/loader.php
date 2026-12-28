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

$restapi_include = __DIR__;

require_once($restapi_include . '/functions.php');
require_once($restapi_include . '/database.php');
require_once($restapi_include . '/acl.php');
require_once($restapi_include . '/response.php');
require_once($restapi_include . '/context.php');
require_once($restapi_include . '/registry.php');
require_once($restapi_include . '/builtin.php');
require_once($restapi_include . '/filter.php');
require_once($restapi_include . '/query.php');
require_once($restapi_include . '/ratelimit.php');
require_once($restapi_include . '/openapi.php');
require_once($restapi_include . '/proto.php');
require_once($restapi_include . '/export.php');
require_once($restapi_include . '/write.php');
require_once($restapi_include . '/operations.php');
require_once($restapi_include . '/mutations.php');
require_once($restapi_include . '/batch.php');
require_once($restapi_include . '/router.php');
require_once($restapi_include . '/monitoring.php');
require_once($restapi_include . '/dispatch.php');
