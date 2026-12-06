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
 * Self service API keys: create, renew and revoke. Protected by the
 * "REST API Access" realm. The same panel is shown on the profile page.
 */

include_once(__DIR__ . '/includes/root.php');
chdir(restapi_cacti_root());
include('./include/auth.php');
include_once('./plugins/restapi/setup.php');
include_once('./plugins/restapi/includes/loader.php');
include_once('./plugins/restapi/includes/ui.php');

$restapi_user = (int) $_SESSION['sess_user_id'];

set_default_action();

switch (get_request_var('action')) {
	case 'create':
	case 'renew':
	case 'revoke':
		restapi_keys_post(get_request_var('action'), $restapi_user);

		break;
	default:
		top_header();
		restapi_ui_keys_panel($restapi_user, 'plugins/restapi/restapi_keys.php');
		bottom_footer();
}

/**
 * Handle a key action and redirect back.
 *
 * @param string $action  create|renew|revoke.
 * @param int    $user_id Acting user.
 *
 * @return never
 */
function restapi_keys_post(string $action, int $user_id): never {
	global $config;

	if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
		header('Allow: POST');
		http_response_code(405);

		exit;
	}

	if (!csrf_check(false)) {
		http_response_code(403);

		exit;
	}

	$return = get_nfilter_request_var('return');

	if (!in_array($return, ['auth_profile.php?tab=restapi', 'plugins/restapi/restapi_keys.php'], true)) {
		$return = 'plugins/restapi/restapi_keys.php';
	}

	if (!restapi_config_ready()) {
		raise_message('restapi_err', __('The REST API is not configured yet.', 'restapi'), MESSAGE_LEVEL_ERROR);
	} elseif ($action === 'create') {
		restapi_keys_create($user_id);
	} else {
		$id  = (int) get_filter_request_var('id');
		$own = db_fetch_cell_prepared('SELECT user_id
			FROM plugin_restapi_keys
			WHERE id = ?',
			[$id]);

		if (empty($own) || (int) $own !== $user_id) {
			raise_message('restapi_err', __('That key does not exist.', 'restapi'), MESSAGE_LEVEL_ERROR);
		} elseif ($action === 'revoke') {
			if (restapi_key_revoke($id, $user_id, 'revoked by owner')) {
				raise_message('restapi_ok', __('The key was revoked.', 'restapi'), MESSAGE_LEVEL_INFO);
			} else {
				raise_message('restapi_err', __('The key could not be revoked.', 'restapi'), MESSAGE_LEVEL_ERROR);
			}
		} else {
			$name = db_fetch_cell_prepared('SELECT name
				FROM plugin_restapi_keys
				WHERE id = ?',
				[$id]);

			$new = restapi_key_rotate($id, $user_id);

			if ($new !== false) {
				$_SESSION['restapi_new_key'] = ['name' => $name, 'token' => $new['token']];

				raise_message('restapi_ok', __('A replacement key was issued. The old key keeps working for %d days.', restapi_setting_int('restapi_key_grace_days', 0, 90), 'restapi'), MESSAGE_LEVEL_INFO);
			} else {
				raise_message('restapi_err', __('The key could not be renewed.', 'restapi'), MESSAGE_LEVEL_ERROR);
			}
		}
	}

	header('Location: ' . $config['url_path'] . $return);

	exit;
}

/**
 * Validate the create form and issue a key.
 *
 * @param int $user_id Acting user.
 *
 * @return void
 */
function restapi_keys_create(int $user_id): void {
	$name = trim((string) get_nfilter_request_var('name'));
	$days = (int) get_filter_request_var('days');

	if ($name === '' || mb_strlen($name) > 64) {
		raise_message('restapi_err', __('Give the key a name of up to 64 characters.', 'restapi'), MESSAGE_LEVEL_ERROR);

		return;
	}

	if (!isset(restapi_ui_lifetimes()[$days])) {
		raise_message('restapi_err', __('Choose a valid lifetime.', 'restapi'), MESSAGE_LEVEL_ERROR);

		return;
	}

	if (restapi_ui_active_key_count($user_id) >= restapi_setting_int('restapi_key_max_per_user', 0, 1000)) {
		raise_message('restapi_err', __('You already have the maximum number of active keys.', 'restapi'), MESSAGE_LEVEL_ERROR);

		return;
	}

	$requested = isset($_POST['scopes']) && is_array($_POST['scopes']) ? $_POST['scopes'] : ['*'];
	$choices   = restapi_scope_choices($user_id);
	$scopes    = [];

	foreach ($requested as $scope) {
		$scope = (string) $scope;

		if ($scope === '*') {
			$scopes = ['*'];

			break;
		}

		if (isset($choices[$scope])) {
			$scopes[] = $scope;
		}
	}

	$cidrs = restapi_cidrs_normalize((string) get_nfilter_request_var('cidrs'));

	if ($cidrs === false) {
		raise_message('restapi_err', __('Allowed Networks must be IP addresses or CIDR ranges.', 'restapi'), MESSAGE_LEVEL_ERROR);

		return;
	}

	$new = restapi_key_create($user_id, $name, $days, restapi_scopes_normalize($scopes ?: ['*']), $cidrs, $user_id);

	if ($new === false) {
		raise_message('restapi_err', __('The key could not be created. See the Cacti log.', 'restapi'), MESSAGE_LEVEL_ERROR);

		return;
	}

	$_SESSION['restapi_new_key'] = ['name' => $name, 'token' => $new['token']];
}
