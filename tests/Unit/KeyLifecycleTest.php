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

beforeEach(function (): void {
	restapi_test_reset();

	// A throw-away pepper file; the plugin's real config.php is never read here.
	$this->config = sys_get_temp_dir() . '/restapi-config-' . bin2hex(random_bytes(6)) . '.php';

	file_put_contents($this->config, "<?php\nreturn ['current' => 1, 'peppers' => [1 => '" . base64_encode(str_repeat('p', 32)) . "']];\n");

	restapi_config(true, $this->config);
});

afterEach(function (): void {
	@unlink($this->config);

	restapi_config(true, '/nonexistent/restapi-config.php');
});

/**
 * Stub answers for the queries key authentication runs.
 *
 * @param array<string,mixed> $key  Key row.
 * @param array<string,mixed> $user User row.
 *
 * @return void
 */
function key_lifecycle_db(array $key, array $user): void {
	$GLOBALS['restapi_test_db']['row'] = function (string $sql) use ($key, $user): array {
		return str_contains($sql, 'FROM user_auth') ? $user : $key;
	};

	$GLOBALS['restapi_test_db']['cell'] = function (string $sql): string {
		return str_contains($sql, 'plugin_realms') ? '7' : '';
	};
}

describe('key authentication', function () {
	it('accepts a valid key of an enabled user with API access', function () {
		$new   = restapi_key_generate();
		$key   = ['id' => 5, 'user_id' => 3, 'pepper_id' => 1, 'secret_hash' => restapi_key_hash($new['secret'], (string) restapi_pepper(1)), 'allowed_cidrs' => '', 'revoked' => '', 'expires' => null, 'grace_until' => null];
		$user  = ['id' => 3, 'username' => 'api', 'enabled' => 'on'];

		key_lifecycle_db($key, $user);

		$result = restapi_key_authenticate($new['token'], '192.0.2.1');

		expect($result)->toBeArray();
		expect($result['user']['username'])->toBe('api');
	});

	it('refuses a wrong secret, a disabled user and a blocked address', function () {
		$new  = restapi_key_generate();
		$key  = ['id' => 5, 'user_id' => 3, 'pepper_id' => 1, 'secret_hash' => restapi_key_hash($new['secret'], (string) restapi_pepper(1)), 'allowed_cidrs' => '', 'revoked' => '', 'expires' => null, 'grace_until' => null];

		key_lifecycle_db(['secret_hash' => str_repeat('0', 64)] + $key, ['id' => 3, 'enabled' => 'on']);
		expect(restapi_key_authenticate($new['token'], '192.0.2.1'))->toBe('invalid');

		key_lifecycle_db($key, ['id' => 3, 'enabled' => '']);
		expect(restapi_key_authenticate($new['token'], '192.0.2.1'))->toBe('user_disabled');

		key_lifecycle_db(['allowed_cidrs' => '10.0.0.0/8'] + $key, ['id' => 3, 'enabled' => 'on']);
		expect(restapi_key_authenticate($new['token'], '192.0.2.1'))->toBe('cidr');
	});

	it('reports an unknown prefix as invalid without revealing it', function () {
		key_lifecycle_db([], []);

		expect(restapi_key_authenticate(restapi_key_generate()['token'], '192.0.2.1'))->toBe('invalid');
	});
});

describe('key renewal', function () {
	it('issues a replacement and keeps the old key for the grace period', function () {
		$GLOBALS['restapi_test_settings']['restapi_key_grace_days'] = '7';
		$GLOBALS['restapi_test_db']['row']                          = ['id' => 9, 'user_id' => 3, 'name' => 'Grafana', 'scopes' => '*', 'allowed_cidrs' => '', 'rotated_to' => 0];

		$new = restapi_key_rotate(9, 3);

		expect($new)->toBeArray();
		expect($new['id'])->toBe(42);
		expect(implode("\n", array_column($GLOBALS['restapi_test_sql'], 0)))->toContain('SET rotated_to = ?, grace_until');
	});

	it('does not renew a key that is gone or already renewed', function () {
		expect(restapi_key_rotate(9, 3))->toBeFalse();

		$GLOBALS['restapi_test_db']['row'] = ['id' => 9, 'user_id' => 3, 'name' => 'x', 'scopes' => '*', 'allowed_cidrs' => '', 'rotated_to' => 10];

		expect(restapi_key_rotate(9, 3))->toBeFalse();
	});
});

describe('expiry reminders', function () {
	it('emails each owner once and marks the key', function () {
		$GLOBALS['restapi_test_db']['assoc'] = [['id' => 4, 'name' => 'Grafana', 'prefix' => 'abcd1234', 'expires' => '2027-01-01 00:00:00', 'email_address' => 'ops@example.com']];

		restapi_send_reminders();

		expect($GLOBALS['restapi_test_mail'])->toBe([['ops@example.com', 'Cacti API key "Grafana" expires on 2027-01-01 00:00:00']]);
		expect(implode("\n", array_column($GLOBALS['restapi_test_sql'], 0)))->toContain('SET reminded = 1');
	});
});
