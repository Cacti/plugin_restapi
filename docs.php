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

// Moved to restapi.php (the REST API tab). Kept so old links and bookmarks keep working.

$action = $_GET['action'] ?? '';
$target = match ($action) {
	'spec'    => 'restapi.php?action=spec',
	'columns' => 'restapi.php?tab=columns',
	'export'  => 'restapi.php?tab=export' . (isset($_GET['template_id']) && is_scalar($_GET['template_id']) ? '&template_id=' . (int) $_GET['template_id'] : ''),
	default   => 'restapi.php?tab=docs',
};

header('Location: ' . $target, true, 301);

exit;
