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
});

describe('API keys', function () {
	it('generates tokens that parse back into prefix and secret', function () {
		$key = restapi_key_generate();

		expect($key['token'])->toMatch(RESTAPI_KEY_REGEX);
		expect(restapi_key_parse($key['token']))->toBe([$key['prefix'], $key['secret']]);
	});

	it('rejects malformed tokens', function (string $token) {
		expect(restapi_key_parse($token))->toBeFalse();
	})->with([
		'empty'          => [''],
		'no prefix'      => ['cacti__' . str_repeat('A', 43)],
		'short secret'   => ['cacti_0123abcd_' . str_repeat('A', 42)],
		'upper prefix'   => ['cacti_0123ABCD_' . str_repeat('A', 43)],
		'trailing junk'  => ['cacti_0123abcd_' . str_repeat('A', 43) . 'x'],
	]);

	it('hashes with the pepper so a database copy alone cannot verify keys', function () {
		$a = restapi_key_hash('secret', str_repeat('a', 32));
		$b = restapi_key_hash('secret', str_repeat('b', 32));

		expect($a)->toHaveLength(64)->not->toBe($b);
		expect(restapi_key_hash('secret', str_repeat('a', 32)))->toBe($a);
	});

	it('reads the clock of the database, which can be in another time zone', function () {
		// asked once per request, so in a process of its own
		$code = 'function db_fetch_cell(string $sql) { return date("Y-m-d H:i:s", time() + 7200); } function restapi_str(mixed $v): string { return (string) $v; }'
			. substr($source = (string) file_get_contents((string) (new ReflectionFunction('restapi_db_time'))->getFileName()), $start = (int) strpos($source, 'function restapi_db_time'), (int) strpos($source, "\n}\n", $start) + 3 - $start)
			. 'print restapi_db_time() - time();';

		expect((int) shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code)))->toBeGreaterThanOrEqual(7199)->toBeLessThanOrEqual(7201);
	});

	it('takes only scopes the user may pick from the create form, and never all of them unasked', function (mixed $requested, string|false $scopes) {
		expect(restapi_requested_scopes($requested, ['devices' => 'Devices', 'graphs' => 'Graphs']))->toBe($scopes);
	})->with([
		'one'              => [['devices'], 'devices'],
		'all'              => [['devices', '*'], '*'],
		'not a choice'     => [['devices', 'keys'], 'devices'],
		'no valid choice'  => [['keys'], false],
		'nothing'          => [[], false],
		'field left out'   => [null, false],
		'not a list'       => ['*', false],
		'nested value'     => [[['*']], false],
	]);

	it('derives status from revocation, grace and expiry', function (array $key, string $status) {
		expect(restapi_key_status($key, strtotime('2026-06-01 12:00:00')))->toBe($status);
	})->with([
		'revoked'      => [['revoked' => 'on', 'expires' => '2027-01-01 00:00:00'], 'revoked'],
		'grace'        => [['revoked' => '', 'grace_until' => '2026-06-03 00:00:00', 'expires' => '2026-09-01 00:00:00'], 'grace'],
		'grace ended'  => [['revoked' => '', 'grace_until' => '2026-05-30 00:00:00', 'expires' => '2026-09-01 00:00:00'], 'expired'],
		'expired'      => [['revoked' => '', 'expires' => '2026-05-31 00:00:00'], 'expired'],
		'expiring'     => [['revoked' => '', 'expires' => '2026-06-10 00:00:00'], 'expiring'],
		'active'       => [['revoked' => '', 'expires' => '2026-09-01 00:00:00'], 'active'],
	]);
});

describe('scopes', function () {
	it('normalises scope lists and keeps the wildcard exclusive', function () {
		expect(restapi_scopes_normalize(['graphs', 'trees', 'graphs']))->toBe('graphs,trees');
		expect(restapi_scopes_normalize(['graphs', '*']))->toBe('*');
		expect(restapi_scopes_normalize('graphs, plugin:apcupsd'))->toBe('graphs,plugin:apcupsd');
		expect(restapi_scopes_normalize(['dataSources', 'graphTemplates']))->toBe('dataSources,graphTemplates');
	});

	it('refuses a list it cannot read instead of granting more than was asked for', function (array|string $scopes) {
		expect(restapi_scopes_normalize($scopes))->toBeFalse();
	})->with([
		'nothing'         => [''],
		'no entries'      => [[]],
		'wrong separator' => ['graphs;trees'],
		'one bad entry'   => [['plugin:apcupsd', 'bad scope!']],
	]);

	it('grants only listed scopes', function () {
		expect(restapi_scope_allows('*', 'devices'))->toBeTrue();
		expect(restapi_scope_allows('graphs,trees', 'trees'))->toBeTrue();
		expect(restapi_scope_allows('graphs,trees', 'devices'))->toBeFalse();
		expect(restapi_scope_allows('graphs', 'plugin:graphs'))->toBeFalse();
	});

	it('grants the items of a tree or data source with the parent scope', function () {
		expect(restapi_scope_allows('graphs,trees', 'treeItems'))->toBeTrue();
		expect(restapi_scope_allows('data-sources', 'dataSourceItems'))->toBeTrue();
		expect(restapi_scope_allows('treeItems', 'trees'))->toBeFalse();
		expect(restapi_scope_allows('graphs', 'treeItems'))->toBeFalse();
	});

	it('still honours keys scoped before collection ids became camelCase', function () {
		expect(restapi_scope_allows('graphs,data-sources', 'dataSources'))->toBeTrue();
		expect(restapi_scope_allows('graphs,data-sources', 'dataTemplates'))->toBeFalse();
	});
});

describe('network allowlists', function () {
	it('normalises addresses and ranges', function () {
		expect(restapi_cidrs_normalize("10.0.0.0/8, 192.168.1.20\n2001:db8::/32"))->toBe('10.0.0.0/8,192.168.1.20/32,2001:db8::/32');
		expect(restapi_cidrs_normalize(''))->toBe('');
	});

	it('rejects invalid entries', function (string $input) {
		expect(restapi_cidrs_normalize($input))->toBeFalse();
	})->with(['10.0.0.0/33', 'not-an-ip', '10.0.0.0/x', '2001:db8::/129']);

	it('matches addresses against ranges', function (string $ip, string $cidrs, bool $allowed) {
		expect(restapi_ip_allowed($ip, $cidrs))->toBe($allowed);
	})->with([
		'empty list allows'     => ['203.0.113.9', '', true],
		'inside /8'             => ['10.20.30.40', '10.0.0.0/8', true],
		'outside /8'            => ['11.0.0.1', '10.0.0.0/8', false],
		'partial byte /20 in'   => ['172.16.15.255', '172.16.0.0/20', true],
		'partial byte /20 out'  => ['172.16.16.0', '172.16.0.0/20', false],
		'exact host'            => ['192.168.1.20', '192.168.1.20/32', true],
		'ipv6 in'               => ['2001:db8:1::5', '2001:db8::/32', true],
		'ipv4 vs ipv6 list'     => ['10.0.0.1', '2001:db8::/32', false],
		'garbage address'       => ['nope', '10.0.0.0/8', false],
		'any network'           => ['203.0.113.9', '0.0.0.0/0', true],
		'no prefix'             => ['203.0.113.9', '10.0.0.1', false],
		'no prefix, same host'  => ['10.0.0.1', '10.0.0.1', false],
		'empty prefix'          => ['203.0.113.9', '10.0.0.1/', false],
		'prefix with text'      => ['10.0.0.1', '10.0.0.1/3x', false],
		'negative prefix'       => ['10.0.0.1', '10.0.0.1/-1', false],
		'prefix too large'      => ['10.0.0.1', '10.0.0.1/33', false],
		'ipv6 without prefix'   => ['2001:db8::1', 'fe80::1', false],
		'ipv6 prefix too large' => ['2001:db8::1', '2001:db8::1/129', false],
		'later entry'           => ['10.0.0.1', '10.0.0,192.168.0.1/,10.0.0.0/8', true],
	]);

	it('tells whether every network of a list lies inside another list', function (string $cidrs, string $outer, bool $within) {
		expect(restapi_cidrs_within($cidrs, $outer))->toBe($within);
	})->with([
		'any outer'            => ['0.0.0.0/0', '', true],
		'any inner'            => ['', '10.0.0.0/8', false],
		'narrower inside'      => ['10.1.0.0/16,10.2.3.4/32', '10.0.0.0/8', true],
		'same range'           => ['10.0.0.0/8', '10.0.0.0/8', true],
		'wider than outer'     => ['10.0.0.0/7', '10.0.0.0/8', false],
		'everything'           => ['0.0.0.0/0', '10.0.0.0/8', false],
		'one of two outside'   => ['10.1.0.0/16,192.168.0.0/24', '10.0.0.0/8', false],
		'second outer range'   => ['192.168.1.0/24', '10.0.0.0/8,192.168.0.0/16', true],
		'ipv6 inside'          => ['2001:db8:1::/48', '2001:db8::/32', true],
		'ipv4 in ipv6 outer'   => ['10.0.0.0/8', '2001:db8::/32', false],
		'outer without prefix' => ['10.0.0.0/8', '10.0.0.1', false],
		'inner without prefix' => ['10.0.0.1', '0.0.0.0/0', false],
	]);

	it('marks a list that fills the column as possibly incomplete', function (int $length, bool $marked) {
		expect(str_contains(restapi_networks_label(str_repeat('1', $length)), 'last entry is not used'))->toBe($marked);
	})->with([[1023, false], [1024, true]]);

	it('does not use the last entry of a list that fills the column', function (string $last) {
		// 1024 characters: 10.0.0.0/8, then addresses, then the entry under test
		$list = '10.0.0.0/8,' . str_repeat('192.168.100.100/32,', 52);
		$list .= str_pad('', 1024 - strlen($list) - strlen($last) - 1, '0') . ',' . $last;

		expect(strlen($list))->toBe(1024)
			->and(restapi_ip_allowed('203.0.113.9', $list))->toBeFalse()
			->and(restapi_ip_allowed('10.1.2.3', $list))->toBeTrue()
			->and(restapi_ip_allowed('192.168.100.100', $list))->toBeTrue()
			->and(restapi_cidrs_within('203.0.113.0/24', $list))->toBeFalse()
			->and(restapi_cidrs_within('10.1.0.0/16', $list))->toBeTrue();

		// one character less is a complete list
		expect(restapi_ip_allowed('203.0.113.9', substr($list, 1)))->toBe(str_contains($last, '/'));
	})->with(['203.0.113.9/3', '203.0.113.9/32', '203.0.113.9', '0.0.0.0/0']);

	it('shows a list, or that there is none', function () {
		expect(restapi_networks_label('10.0.0.0/8,192.168.1.20/32'))->toBe('10.0.0.0/8, 192.168.1.20/32')
			->and(restapi_networks_label(''))->toBe('Anywhere');
	});
});

describe('key download', function () {
	it('names the file after the key, safely', function () {
		expect(restapi_key_filename('Grafana Prod #2'))->toBe('cacti-api-key-grafana-prod-2.env');
		expect(restapi_key_filename('../../etc/passwd'))->toBe('cacti-api-key-etc-passwd.env');
		expect(restapi_key_filename('***'))->toBe('cacti-api-key.env');
		expect(strlen(restapi_key_filename(str_repeat('a', 100))))->toBe(strlen('cacti-api-key-.env') + 40);
	});

	it('writes the URL and key as environment variables with storage advice', function () {
		$file = restapi_key_file("ci\nINJECTED=1", 'cacti_1a2b3c4d_' . str_repeat('x', 43), 'https://cacti.example.com/cacti/api/v1');

		expect($file)->toStartWith('# Cacti REST API key "ci INJECTED=1", created ')
			->toContain("CACTI_API_URL=https://cacti.example.com/cacti/api/v1\n")
			->toContain('CACTI_API_KEY=cacti_1a2b3c4d_' . str_repeat('x', 43) . "\n")
			->toContain('password manager')
			->toContain('never in version control');
		expect(preg_match_all('/^[A-Z_]+=/m', $file))->toBe(2);
	});
});
