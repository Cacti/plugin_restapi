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

// My API Keys sub-tab and the key create, renew and revoke actions.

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

	// csrf-magic documents csrf_check() as returning true; it returns false for a bad token.
	/** @var bool $csrf_ok */
	$csrf_ok = csrf_check(false);

	if (!$csrf_ok) {
		http_response_code(403);

		exit;
	}

	$return = get_nfilter_request_var('return');

	if (!in_array($return, ['auth_profile.php?tab=restapi', 'plugins/restapi/restapi.php?tab=mykeys'], true)) {
		$return = 'plugins/restapi/restapi.php?tab=mykeys';
	}

	$blocked = restapi_change_blocked($action);

	if (!restapi_config_ready()) {
		raise_message('restapi_err', __('The REST API is not configured yet.', 'restapi'), MESSAGE_LEVEL_ERROR);
	} elseif ($blocked !== '') {
		raise_message('restapi_err', $blocked, MESSAGE_LEVEL_ERROR);
	} elseif ($action === 'create') {
		restapi_keys_create($user_id);
	} else {
		$id  = restapi_int(get_filter_request_var('id'));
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
			$old = restapi_row(db_fetch_row_prepared('SELECT name, allowed_cidrs
				FROM plugin_restapi_keys
				WHERE id = ?',
				[$id]));

			$new = restapi_key_rotate($id, $user_id);

			if ($new !== false) {
				$_SESSION['restapi_new_key'] = ['name' => restapi_str($old['name'] ?? ''), 'token' => $new['token']];

				raise_message('restapi_ok', __('A replacement key was issued. The old key keeps working for %d days.', restapi_setting_int('restapi_key_grace_days', 0, 90), 'restapi'), MESSAGE_LEVEL_INFO);
			} elseif (strlen(restapi_str($old['allowed_cidrs'] ?? '')) > RESTAPI_CIDRS_MAX) {
				raise_message('restapi_err', __('The key was not renewed, because its list of allowed networks may be incomplete. Create a new key, enter the networks again, and revoke this one.', 'restapi'), MESSAGE_LEVEL_ERROR);
			} else {
				raise_message('restapi_err', __('The key could not be renewed. It has expired or was already renewed, or you have more active keys than allowed.', 'restapi'), MESSAGE_LEVEL_ERROR);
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
	// the posted form only: a cookie of the same name must not change what a key may do
	$name = trim(restapi_str($_POST['name'] ?? ''));
	$days = filter_var($_POST['days'] ?? '', FILTER_VALIDATE_INT);

	if ($name === '' || mb_strlen($name) > 64) {
		raise_message('restapi_err', __('Give the key a name of up to 64 characters.', 'restapi'), MESSAGE_LEVEL_ERROR);

		return;
	}

	if ($days === false || !isset(restapi_ui_lifetimes()[$days])) {
		raise_message('restapi_err', __('Choose a valid lifetime.', 'restapi'), MESSAGE_LEVEL_ERROR);

		return;
	}

	if (restapi_key_limit_reached($user_id)) {
		raise_message('restapi_err', __('You already have the maximum number of active keys.', 'restapi'), MESSAGE_LEVEL_ERROR);

		return;
	}

	$scopes = restapi_requested_scopes($_POST['scopes'] ?? null, restapi_scope_choices($user_id));

	if ($scopes === false) {
		raise_message('restapi_err', __('Select the resources the key may use.', 'restapi'), MESSAGE_LEVEL_ERROR);

		return;
	}

	$cidrs = $_POST['cidrs'] ?? '';
	$cidrs = is_string($cidrs) ? restapi_cidrs_normalize($cidrs) : false;

	if ($cidrs === false) {
		raise_message('restapi_err', __('Allowed Networks must be IP addresses or CIDR ranges.', 'restapi'), MESSAGE_LEVEL_ERROR);

		return;
	}

	if (strlen($cidrs) > RESTAPI_CIDRS_MAX) {
		raise_message('restapi_err', __('Allowed Networks is too long. Use fewer or wider networks.', 'restapi'), MESSAGE_LEVEL_ERROR);

		return;
	}

	try {
		$new = restapi_key_issue($user_id, 0, function () use ($user_id, $name, $days, $scopes, $cidrs): array|false {
			return restapi_key_create($user_id, $name, $days, $scopes, $cidrs, $user_id);
		});
	} catch (RestApiError $e) {
		$new = false;
	}

	if ($new === null) {
		raise_message('restapi_err', __('You already have the maximum number of active keys.', 'restapi'), MESSAGE_LEVEL_ERROR);

		return;
	}

	if ($new === false) {
		raise_message('restapi_err', __('The key could not be created. See the Cacti log.', 'restapi'), MESSAGE_LEVEL_ERROR);

		return;
	}

	$_SESSION['restapi_new_key'] = ['name' => $name, 'token' => $new['token']];
}
