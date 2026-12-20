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
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 |                                                                         |
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

beforeAll(function () {
	require_once __DIR__ . '/../../includes/core_compat.php';
	require_once __DIR__ . '/../../includes/wmi_enhancements.php';
});

it('handles 120+ fuzzed inputs safely in wmi_process_command', function () {
	$state = 424242;
	$next  = static function () use (&$state): int {
		$state = (1664525 * $state + 1013904223) & 0x7FFFFFFF;

		return $state;
	};

	for ($i = 0; $i < 120; $i++) {
		$mode   = $i % 6;
		$binary = $mode === 0 ? '' : ($mode === 1 ? "/usr/bin/pwsh\0evil" : '/usr/bin/pwsh');

		if ($mode === 2) {
			$args = [['nested' => $i]];
		} elseif ($mode === 3) {
			$args = ["arg\0" . $i];
		} elseif ($mode === 4) {
			$args = [new stdClass()];
		} else {
			$len  = $next() % 32;
			$str  = '';
			for ($j = 0; $j < $len; $j++) {
				$str .= chr(32 + ($next() % 95));
			}
			$args = [$str, $next() % 1000];
		}

		$res = wmi_process_command($binary, $args);

		expect($res)->toBeArray()
			->toHaveKeys(['ok', 'binary', 'args', 'error'])
			->and($res['ok'])->toBeBool()
			->and($res['binary'])->toBeString()
			->and($res['args'])->toBeArray()
			->and($res['error'])->toBeString();

		if ($res['ok']) {
			expect($res['error'])->toBe('');
		} else {
			expect($res['error'])->not->toBe('');
		}
	}
});

it('handles 120+ fuzzed inputs safely in wmi_winrm_endpoint_config', function () {
	$state = 737373;
	$next  = static function () use (&$state): int {
		$state = (1664525 * $state + 1013904223) & 0x7FFFFFFF;

		return $state;
	};

	$bad_hosts = [
		'',
		'   ',
		"win01\0.example.com",
		"win01\n.example.com",
		"win01\r.example.com",
		'-bad.example.com',
		'bad-.example.com',
		'999.999.999.999',
		'[fe80::1%eth0]',
		'host with spaces',
		str_repeat('a', 260) . '.com',
	];
	$good_hosts = ['win01.example.com', '10.0.0.5', '[::1]', '2001:db8::1'];
	$auths      = ['kerberos', 'ntlmv2', 'basic', 'digest', "basic\0", '', 'KERBEROS'];

	for ($i = 0; $i < 120; $i++) {
		$host = ($i % 3 === 0)
			? $good_hosts[$next() % count($good_hosts)]
			: $bad_hosts[$next() % count($bad_hosts)];
		$port = ($i % 4 === 0) ? 0 : (($i % 7 === 0) ? 70000 : (1 + ($next() % 65535)));
		$tls  = ($next() % 2) === 0;
		$auth = $auths[$next() % count($auths)];

		$cfg = wmi_winrm_endpoint_config($host, $port, $tls, $auth);

		expect($cfg)->toBeArray()
			->toHaveKeys(['ok', 'host', 'port', 'scheme', 'url', 'verify_tls', 'auth', 'error'])
			->and($cfg['ok'])->toBeBool()
			->and($cfg['port'])->toBeInt()
			->and($cfg['verify_tls'])->toBeBool();

		if ($cfg['ok']) {
			expect($cfg['host'])->not->toBe('')
				->and($cfg['port'])->toBeGreaterThanOrEqual(1)
				->and($cfg['port'])->toBeLessThanOrEqual(65535)
				->and(in_array($cfg['auth'], ['kerberos', 'ntlmv2', 'basic'], true))->toBeTrue();
		} else {
			expect($cfg['error'])->not->toBe('');
		}
	}
});

it('handles 120+ fuzzed inputs safely in wmi_account_health_alerts', function () {
	$state = 919191;
	$next  = static function () use (&$state): int {
		$state = (1664525 * $state + 1013904223) & 0x7FFFFFFF;

		return $state;
	};

	for ($i = 0; $i < 120; $i++) {
		$accounts = [];

		if ($i % 5 !== 0) {
			$accounts[] = ($i % 7 === 0) ? 'not-an-array' : [
				'id'       => $i,
				'name'     => "acct\0\n_" . ($next() % 100),
				'username' => ($i % 3 === 0) ? '' : 'svc_wmi_' . $i,
				'enabled'  => ($i % 4 === 0) ? 'off' : true,
				'error'    => ($i % 2 === 0) ? "timeout\r\non host" : '',
			];
		}

		$host_errors = ($i % 3 === 0)
			? ["host\0_" . $i => "auth\nfailed"]
			: [['host' => 'win' . $i, 'error' => ($i % 2 === 0 ? 'refused' : '')]];

		$alerts = wmi_account_health_alerts($accounts, $host_errors);

		expect($alerts)->toBeArray();

		foreach ($alerts as $alert) {
			expect($alert)->toBeString()
				->and(preg_match('/[\x00-\x1F\x7F]/', $alert))->toBe(0);
		}
	}
});
