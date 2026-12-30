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
		if (!str_contains($sql, 'FROM user_auth')) {
			return $key;
		}

		// like the database, answer only with the columns the query asked for
		preg_match('/SELECT (.+?)\s+FROM/s', $sql, $match);

		return array_intersect_key($user, array_flip(array_map('trim', explode(',', $match[1]))));
	};

	$GLOBALS['restapi_test_db']['cell'] = function (string $sql): string {
		return str_contains($sql, 'plugin_realms') ? '7' : '';
	};
}

/**
 * The INSERT of the new key: its allowed networks, the expiry clause and its parameters.
 *
 * @return array{cidrs:string,sql:string,params:array<int,mixed>}
 */
function key_lifecycle_insert(): array {
	foreach ($GLOBALS['restapi_test_sql'] as [$sql, $params]) {
		if (str_contains($sql, 'INSERT INTO plugin_restapi_keys')) {
			return ['cidrs' => $params[6], 'sql' => $sql, 'params' => $params];
		}
	}

	throw new RuntimeException('no key was inserted');
}

describe('key authentication', function () {
	it('accepts a valid key of an enabled user with API access', function () {
		$new   = restapi_key_generate();
		$key   = ['id' => 5, 'user_id' => 3, 'pepper_id' => 1, 'secret_hash' => restapi_key_hash($new['secret'], (string) restapi_pepper(1)), 'allowed_cidrs' => '', 'revoked' => '', 'expires' => null, 'grace_until' => null];
		$user  = ['id' => 3, 'username' => 'api', 'enabled' => 'on', 'locked' => ''];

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

	it('refuses a locked user like a disabled one and accepts the user again once unlocked', function () {
		$new = restapi_key_generate();
		$key = ['id' => 5, 'user_id' => 3, 'pepper_id' => 1, 'secret_hash' => restapi_key_hash($new['secret'], (string) restapi_pepper(1)), 'allowed_cidrs' => '', 'revoked' => '', 'expires' => null, 'grace_until' => null];

		key_lifecycle_db($key, ['id' => 3, 'username' => 'api', 'enabled' => 'on', 'locked' => 'on', 'failed_attempts' => '0', 'lastfail' => '0']);
		expect(restapi_key_authenticate($new['token'], '192.0.2.1'))->toBe('user_disabled');

		key_lifecycle_db($key, ['id' => 3, 'username' => 'api', 'enabled' => '', 'locked' => '']);
		expect(restapi_key_authenticate($new['token'], '192.0.2.1'))->toBe('user_disabled');

		key_lifecycle_db($key, ['id' => 3, 'username' => 'api', 'enabled' => 'on', 'locked' => '']);
		expect(restapi_key_authenticate($new['token'], '192.0.2.1'))->toBeArray();
	});

	it('accepts the owner of a key again once a lock from failed sign-ins has expired', function (array $account, array $settings, bool $accepted) {
		$new = restapi_key_generate();
		$key = ['id' => 5, 'user_id' => 3, 'pepper_id' => 1, 'secret_hash' => restapi_key_hash($new['secret'], (string) restapi_pepper(1)), 'allowed_cidrs' => '', 'revoked' => '', 'expires' => null, 'grace_until' => null];

		// seconds since the last failed sign-in, or null when none is on record
		$account['lastfail'] = $account['lastfail'] === null ? 0 : time() - $account['lastfail'];

		$GLOBALS['restapi_test_settings'] = $settings + ['secpass_lockfailed' => '3', 'secpass_unlocktime' => '10'];
		key_lifecycle_db($key, $account + ['id' => 3, 'username' => 'api', 'enabled' => 'on', 'locked' => 'on', 'failed_attempts' => '3']);

		$result = restapi_key_authenticate($new['token'], '192.0.2.1');

		expect(is_array($result) ? 'accepted' : $result)->toBe($accepted ? 'accepted' : 'user_disabled');

		// the account itself stays as it is: only a sign-in or an administrator unlocks it
		expect(implode("\n", array_column($GLOBALS['restapi_test_sql'], 0)))->not->toContain('UPDATE');
	})->with([
		'unlock time passed'                      => [['lastfail' => 660], [], true],
		'unlock time not reached'                 => [['lastfail' => 540], [], false],
		'last failure in the future'              => [['lastfail' => -86400], [], false],
		'unlock time above one day, day passed'   => [['lastfail' => 86460], ['secpass_unlocktime' => '99999'], true],
		'unlock time above one day, not passed'   => [['lastfail' => 86340], ['secpass_unlocktime' => '99999'], false],
		'automatic unlock disabled'               => [['lastfail' => 660], ['secpass_unlocktime' => '0'], false],
		'account locking disabled'                => [['lastfail' => 660, 'failed_attempts' => '0'], ['secpass_lockfailed' => '0'], false],
		'settings missing'                        => [['lastfail' => 660, 'failed_attempts' => '0'], ['secpass_lockfailed' => '', 'secpass_unlocktime' => ''], false],
		'administrator, no failure'               => [['lastfail' => null, 'failed_attempts' => '0'], [], false],
		'administrator, count reached, no time'   => [['lastfail' => null], [], false],
		'administrator, after a few failures'     => [['lastfail' => 660, 'failed_attempts' => '2'], [], false],
		'more failures than the limit'            => [['lastfail' => 660, 'failed_attempts' => '4'], [], false],
		'disabled account'                        => [['lastfail' => 660, 'enabled' => ''], [], false],
	]);

	it('reports a wrong secret, a revoked key or a denied address before it looks at the lock', function (array $change, string $reason) {
		$new = restapi_key_generate();
		$key = ['id' => 5, 'user_id' => 3, 'pepper_id' => 1, 'secret_hash' => restapi_key_hash($new['secret'], (string) restapi_pepper(1)), 'allowed_cidrs' => '', 'revoked' => '', 'expires' => null, 'grace_until' => null];

		$GLOBALS['restapi_test_settings'] = ['secpass_lockfailed' => '3', 'secpass_unlocktime' => '10'];
		key_lifecycle_db($change + $key, ['id' => 3, 'username' => 'api', 'enabled' => 'on', 'locked' => 'on', 'failed_attempts' => '3', 'lastfail' => time() - 660]);

		expect(restapi_key_authenticate($new['token'], '192.0.2.1'))->toBe($reason);
		expect(implode("\n", array_column($GLOBALS['restapi_test_sql'], 0)))->not->toContain('user_auth')->not->toContain('UPDATE');
	})->with([
		'wrong secret'   => [['secret_hash' => str_repeat('0', 64)], 'invalid'],
		'revoked'        => [['revoked' => 'on'], 'revoked'],
		'denied address' => [['allowed_cidrs' => '10.0.0.0/8'], 'cidr'],
	]);

	it('reports an unknown prefix as invalid without revealing it', function () {
		key_lifecycle_db([], []);

		expect(restapi_key_authenticate(restapi_key_generate()['token'], '192.0.2.1'))->toBe('invalid');
	});
});

describe('keys created by a key', function () {
	it('gives the new key the networks of the calling key and caps its expiry at that key\'s', function () {
		$ctx = ['user_id' => 3, 'key_id' => 5, 'scopes' => '*', 'allowed_cidrs' => '10.0.0.0/8', 'expires' => '2027-01-01 00:00:00', 'grace_until' => null];

		restapi_key_create_api(['display_name' => 'child', 'lifetime_days' => 3650], $ctx);

		$insert = key_lifecycle_insert();

		expect($insert['cidrs'])->toBe('10.0.0.0/8');
		expect($insert['sql'])->toContain('LEAST(DATE_ADD(NOW(), INTERVAL ? DAY), CAST(? AS DATETIME))');
		// the administrator maximum (365 days by default) applies first, then the calling key's expiry
		expect(array_slice($insert['params'], -3))->toBe([365, '2027-01-01 00:00:00', 0]);
	});

	it('accepts networks within the calling key\'s and refuses wider ones', function (string $cidrs, ?string $reason) {
		$ctx = ['user_id' => 3, 'key_id' => 5, 'scopes' => '*', 'allowed_cidrs' => '10.0.0.0/8', 'expires' => '2027-01-01 00:00:00', 'grace_until' => null];

		if ($reason === null) {
			restapi_key_create_api(['display_name' => 'child', 'allowed_cidrs' => $cidrs], $ctx);

			expect(key_lifecycle_insert()['cidrs'])->toBe($cidrs);

			return;
		}

		try {
			restapi_key_create_api(['display_name' => 'child', 'allowed_cidrs' => $cidrs], $ctx);
		} catch (RestApiError $e) {
			expect([$e->status, $e->reason, $e->field])->toBe([403, $reason, 'allowedCidrs']);
			expect(implode("\n", array_column($GLOBALS['restapi_test_sql'], 0)))->not->toContain('INSERT INTO plugin_restapi_keys');

			return;
		}

		throw new RuntimeException('expected CIDR_ESCALATION');
	})->with([
		'narrower'   => ['10.1.0.0/16', null],
		'everywhere' => ['0.0.0.0/0', 'CIDR_ESCALATION'],
		'elsewhere'  => ['192.168.0.0/24', 'CIDR_ESCALATION'],
	]);

	it('stores a list of networks only when it fits', function (int $hosts, bool $fits) {
		// 12 characters each as entered and 15 with the prefix length that is added
		$list = implode(',', array_map(fn (int $i): string => '10.100.' . (100 + $i) . '.1', range(1, $hosts)));
		$make = fn (): array => restapi_key_create_api(['display_name' => 'long', 'allowed_cidrs' => $list], ['user_id' => 3]);

		if ($fits) {
			$make();

			expect(strlen(key_lifecycle_insert()['cidrs']))->toBeLessThanOrEqual(1024);

			return;
		}

		expect(fn () => $make())->toThrow(fn (RestApiError $e) => expect([$e->status, $e->reason, $e->field])->toBe([400, 'VALUE_TOO_LONG', 'allowedCidrs']));
		expect(implode("\n", array_column($GLOBALS['restapi_test_sql'], 0)))->not->toContain('INSERT INTO plugin_restapi_keys');
	})->with([
		'fits'                   => [64, true],
		'too long when prefixed' => [66, false],
	]);

	it('makes no key with networks or scopes that would be cut', function (string $scopes, string $cidrs) {
		expect(restapi_key_create(3, 'long', 30, $scopes, $cidrs, 3))->toBeFalse();
		expect(implode("\n", array_column($GLOBALS['restapi_test_sql'], 0)))->not->toContain('INSERT INTO plugin_restapi_keys');
	})->with([
		'networks' => ['*', str_repeat('1', 1024)],
		'scopes'   => [str_repeat('a', 2049), ''],
	]);

	it('gives a new key the entries that count of a calling key whose list fills the column', function () {
		$list = '10.0.0.0/8,' . str_repeat('192.168.100.100/32,', 53);
		$list = str_pad($list, 1022, '0') . '/3';
		$ctx  = ['user_id' => 3, 'key_id' => 5, 'scopes' => '*', 'allowed_cidrs' => $list, 'expires' => '2027-01-01 00:00:00', 'grace_until' => null];

		restapi_key_create_api(['display_name' => 'child'], $ctx);

		expect(strlen($list))->toBe(1024)
			->and(key_lifecycle_insert()['cidrs'])->toBe('10.0.0.0/8,' . implode(',', array_fill(0, 53, '192.168.100.100/32')));
	});

	it('ends the new key with the grace period of a renewed calling key', function () {
		$ctx = ['user_id' => 3, 'key_id' => 5, 'scopes' => '*', 'allowed_cidrs' => '', 'expires' => '2027-01-01 00:00:00', 'grace_until' => '2026-12-15 00:00:00'];

		restapi_key_create_api(['display_name' => 'child'], $ctx);

		$insert = key_lifecycle_insert();

		expect($insert['cidrs'])->toBe('');
		expect($insert['params'][count($insert['params']) - 2])->toBe('2026-12-15 00:00:00');
	});

	it('leaves a key made without a calling key, or by one without limits, as asked', function (array $ctx) {
		restapi_key_create_api(['display_name' => 'ui', 'allowed_cidrs' => '192.168.0.0/24'], $ctx);

		$insert = key_lifecycle_insert();

		expect($insert['cidrs'])->toBe('192.168.0.0/24');
		expect($insert['sql'])->not->toContain('LEAST(');
	})->with([
		'session'        => [['user_id' => 3]],
		'unlimited key'  => [['user_id' => 3, 'key_id' => 5, 'scopes' => '*', 'allowed_cidrs' => '', 'expires' => null, 'grace_until' => null]],
	]);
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

	it('is not renewed with a list of networks that may be incomplete', function (int $length, bool $renewed) {
		$GLOBALS['restapi_test_db']['row'] = ['id' => 9, 'user_id' => 3, 'name' => 'x', 'scopes' => '*', 'allowed_cidrs' => str_pad('10.0.0.0/8,', $length, '1'), 'rotated_to' => 0];

		expect(restapi_key_rotate(9, 3) !== false)->toBe($renewed);
		expect(str_contains(implode("\n", array_column($GLOBALS['restapi_test_sql'], 0)), 'INSERT INTO plugin_restapi_keys'))->toBe($renewed);
	})->with([[1023, true], [1024, false]]);

	it('does not renew a key while its owner holds more than the limit allows', function () {
		$GLOBALS['restapi_test_settings']['restapi_key_max_per_user'] = '2';
		$GLOBALS['restapi_test_db']['row']                            = ['id' => 9, 'user_id' => 3, 'name' => 'x', 'scopes' => '*', 'allowed_cidrs' => '', 'rotated_to' => 0];
		$GLOBALS['restapi_test_db']['cell']                           = '2';

		expect(restapi_key_rotate(9, 3))->toBeFalse();
	});

	it('revokes the old key at once without a grace period, and keeps it when the renewal fails', function () {
		$GLOBALS['restapi_test_settings']['restapi_key_grace_days'] = '0';

		$GLOBALS['restapi_test_db']['row'] = ['id' => 9, 'user_id' => 3, 'name' => 'x', 'scopes' => '*', 'allowed_cidrs' => '', 'rotated_to' => 0];

		$GLOBALS['restapi_test_insert_id'] = 0;

		try {
			expect(restapi_key_rotate(9, 3))->toBeFalse();
			expect(implode("\n", array_column($GLOBALS['restapi_test_sql'], 0)))->not->toContain('SET rotated_to = ?');
		} finally {
			unset($GLOBALS['restapi_test_insert_id']);
		}

		expect(restapi_key_rotate(9, 3))->toBeArray();
		expect(implode("\n", array_column($GLOBALS['restapi_test_sql'], 0)))->toContain('SET rotated_to = ?, revoked = "on"');
	});

	it('does not renew a key while another change to the owner\'s keys holds the lock', function () {
		$GLOBALS['restapi_test_db']['row']  = ['id' => 9, 'user_id' => 3, 'name' => 'x', 'scopes' => '*', 'allowed_cidrs' => '', 'rotated_to' => 0];
		$GLOBALS['restapi_test_affected']   = 0;

		expect(restapi_key_rotate(9, 3))->toBeFalse();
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

describe('scopes of a key made through the API', function () {
	it('refuses a scope list it cannot read before anything is stored', function () {
		$GLOBALS['restapi_test_db']['cell'] = '0';

		try {
			restapi_key_create_api(['display_name' => 'child', 'scopes' => 'graphs;trees'], ['user_id' => 3]);
		} catch (RestApiError $e) {
			expect([$e->status, $e->reason, $e->field])->toBe([400, 'INVALID_VALUE', 'scopes']);
			expect(array_filter($GLOBALS['restapi_test_sql'], fn (array $q): bool => str_contains($q[0], 'INSERT')))->toBe([]);

			return;
		}

		throw new RuntimeException('expected a RestApiError');
	});
});

describe('key revocation', function () {
	it('revokes a key once and logs it', function () {
		$GLOBALS['restapi_test_db']['cell'] = '3';

		expect(restapi_key_revoke(9, 1, str_repeat('x', 300)))->toBeTrue();
		expect($GLOBALS['restapi_test_sql'])->not->toBeEmpty();
		expect(end($GLOBALS['restapi_test_sql'])[1])->toBe([1, str_repeat('x', 255), 9]);
		expect($GLOBALS['restapi_test_log'])->toHaveCount(1);

		$GLOBALS['restapi_test_db']['cell'] = false;

		expect(restapi_key_revoke(9, 1))->toBeFalse();
		expect($GLOBALS['restapi_test_log'])->toHaveCount(1);
	});
});
