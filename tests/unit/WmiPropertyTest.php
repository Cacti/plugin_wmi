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

/**
 * Deterministic PRNG for seeded property tests (PHP 8.1+ compatible).
 *
 * @return callable(int, int): int
 */
function wmi_test_prng(int $seed = 20261219): callable {
	$state = $seed & 0x7FFFFFFF;

	return static function (int $min, int $max) use (&$state): int {
		$state = (1103515245 * $state + 12345) & 0x7FFFFFFF;

		return $min + ($state % ($max - $min + 1));
	};
}

it('conserves all enabled items across host/account partitions in wmi_batch_queries_by_host', function () {
	$rand = wmi_test_prng(1001);

	for ($trial = 0; $trial < 50; $trial++) {
		$count         = $rand(0, 40);
		$items         = [];
		$enabled_count = 0;

		for ($i = 0; $i < $count; $i++) {
			$enabled = $rand(0, 4) !== 0;

			if ($enabled) {
				$enabled_count++;
			}

			$items[] = [
				'host_id'    => $rand(1, 6),
				'account_id' => $rand(1, 3),
				'query_id'   => $i + 1,
				'enabled'    => $enabled,
			];
		}

		$batches     = wmi_batch_queries_by_host($items);
		$batched_sum = 0;

		foreach ($batches as $key => $batch) {
			expect($key)->toBe($batch['host_id'] . ':' . $batch['account_id']);

			foreach ($batch['queries'] as $q) {
				expect($q['host_id'])->toBe($batch['host_id'])
					->and($q['account_id'])->toBe($batch['account_id'])
					->and($q['enabled'])->toBeTrue();
				$batched_sum++;
			}
		}

		expect($batched_sum)->toBe($enabled_count);
	}
});

it('preserves argv elements verbatim in wmi_process_command', function () {
	$rand     = wmi_test_prng(2002);
	$binaries = ['/usr/bin/pwsh', '/usr/bin/wmic', 'powershell.exe'];

	for ($trial = 0; $trial < 50; $trial++) {
		$binary = $binaries[$rand(0, count($binaries) - 1)];
		$argc   = $rand(0, 12);
		$args   = [];

		for ($i = 0; $i < $argc; $i++) {
			$kind = $rand(0, 3);

			if ($kind === 0) {
				$args[] = $rand(-500, 500);
			} elseif ($kind === 1) {
				$args[] = $rand(0, 1) === 1;
			} elseif ($kind === 2) {
				$args[] = 'arg-' . $rand(100, 999);
			} else {
				$args[] = '-Flag' . $i;
			}
		}

		$res = wmi_process_command($binary, $args);

		expect($res['ok'])->toBeTrue()
			->and($res['binary'])->toBe($binary)
			->and($res['error'])->toBe('')
			->and($res['args'])->toHaveCount($argc);

		for ($i = 0; $i < $argc; $i++) {
			expect($res['args'][$i])->toBe((string) $args[$i]);
		}
	}
});

it('enforces port, HTTPS, and auth invariants in wmi_winrm_endpoint_config', function () {
	$rand  = wmi_test_prng(3003);
	$hosts = ['win01.example.com', '192.0.2.50', '[2001:db8::42]', 'srv-a.corp.local'];
	$auths = ['kerberos', 'ntlmv2', 'basic'];

	for ($trial = 0; $trial < 60; $trial++) {
		$host       = $hosts[$rand(0, count($hosts) - 1)];
		$port       = $trial % 3 === 0 ? 5986 : ($trial % 5 === 0 ? 5985 : $rand(1, 65535));
		$verify_tls = $rand(0, 1) === 1;
		$auth       = $auths[$rand(0, count($auths) - 1)];

		$cfg = wmi_winrm_endpoint_config($host, $port, $verify_tls, $auth);

		if ($port === 5986) {
			expect($cfg['ok'])->toBeTrue()
				->and($cfg['scheme'])->toBe('https')
				->and($cfg['verify_tls'])->toBe($verify_tls);
		}

		if ($cfg['ok']) {
			expect($cfg['port'])->toBeGreaterThanOrEqual(1)
				->and($cfg['port'])->toBeLessThanOrEqual(65535)
				->and($cfg['url'])->toStartWith($cfg['scheme'] . '://')
				->and($cfg['url'])->toEndWith(':' . $cfg['port'] . '/wsman')
				->and($cfg['error'])->toBe('');

			if ($cfg['auth'] === 'basic') {
				expect($cfg['scheme'])->toBe('https');
			}
		} else {
			expect($cfg['error'])->toBe('basic_requires_https');
		}
	}
});
