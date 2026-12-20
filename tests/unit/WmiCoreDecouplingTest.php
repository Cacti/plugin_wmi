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

use Cacti\Plugin\Wmi\WmiToolkit;

beforeAll(function () {
	require_once __DIR__ . '/../../includes/core_compat.php';
	require_once __DIR__ . '/../../includes/wmi_enhancements.php';
});

it('validates argv-only WMI transport commands and rejects NUL bytes and non-scalars', function () {
	$ok = wmi_process_command('/usr/bin/pwsh', ['-NoProfile', '-Command', 'Get-CimInstance']);

	expect($ok['ok'])->toBeTrue()
		->and($ok['args'])->toBe(['-NoProfile', '-Command', 'Get-CimInstance'])
		->and(wmi_process_command('', ['-NoProfile'])['ok'])->toBeFalse()
		->and(wmi_process_command('/usr/bin/pwsh', ["bad\0arg"])['ok'])->toBeFalse()
		->and(wmi_process_command('/usr/bin/pwsh', [['nested']])['ok'])->toBeFalse();
});

it('negotiates core capabilities and checks sql_save results cleanly', function () {
	expect(wmi_core_supports('safe_process'))->toBeBool()
		->and(wmi_sql_save_ok(7))->toBeTrue()
		->and(wmi_sql_save_ok(0))->toBeTrue()
		->and(wmi_sql_save_ok(false))->toBeFalse()
		->and(wmi_sql_save_ok(null))->toBeFalse();
});

it('exposes namespaced Cacti\\Plugin\\Wmi\\WmiToolkit methods directly', function () {
	expect(WmiToolkit::coreSupports('safe_process'))->toBeBool()
		->and(WmiToolkit::processCommand('/usr/bin/pwsh', ['-NoProfile', 123]))->toBe([
			'ok'     => true,
			'binary' => '/usr/bin/pwsh',
			'args'   => ['-NoProfile', '123'],
			'error'  => '',
		])
		->and(WmiToolkit::sqlSaveOk(42))->toBeTrue()
		->and(WmiToolkit::sqlSaveOk(false))->toBeFalse()
		->and(WmiToolkit::batchQueriesByHost([
			['host_id' => 1, 'account_id' => 2, 'enabled' => true],
			['host_id' => 1, 'account_id' => 2, 'enabled' => false],
		]))->toHaveKey('1:2')
		->and(WmiToolkit::winrmEndpointConfig('win01.example.com')['url'])->toBe('https://win01.example.com:5986/wsman')
		->and(WmiToolkit::accountHealthAlerts([]))->toHaveCount(1)
		->and(WmiToolkit::resolveQueryDir('/workspace/plugins/wmi/'))->toBe('/workspace/plugins/wmi/templates');
});

it('ignores malformed query records without dropping a valid query in the same batch', function () {
	$query = ['host_id' => 4, 'account_id' => 2, 'enabled' => true];

	expect(wmi_batch_queries_by_host([null, $query, 'invalid']))->toBe([
		'4:2' => ['host_id' => 4, 'account_id' => 2, 'queries' => [$query]],
	]);
});

it('uses a readable fallback for an account with a malformed display name', function () {
	$alerts = wmi_account_health_alerts([['name' => [], 'enabled' => false, 'username' => 'collector']]);

	expect($alerts)->toBe(["WMI account 'unknown' is disabled; associated graphs will report -nan."]);
});

it('honors optional core decisions and registers normalized query directories', function () {
	require_once __DIR__ . '/../e2e/runner.php';
	$result = wmi_e2e_run('toolkit_flow.php');

	expect($result['driver_failed'] ?? '')->toBe('')
		->and($result['capabilities'])->toBe([true, false])
		->and($result['command'])->toBe(['ok' => false, 'binary' => 'pwsh', 'args' => ['-NoProfile'], 'error' => 'disabled_by_core'])
		->and($result['saved'])->toBe([true, false])
		->and($result['directories'])->toBe([['wmi', 'templates'], ['wmi', 'C:/wmi/templates']]);
});

it('validates endpoint hosts when the full plugin library has not been loaded', function () {
	require_once __DIR__ . '/../e2e/runner.php';
	$result = wmi_e2e_run('toolkit_flow.php');

	expect($result['driver_failed'] ?? '')->toBe('')
		->and($result['endpoints'])->toBe([
			'[2001:db8::1]'   => 'https://[2001:db8::1]:5986/wsman',
			'192.0.2.10'      => 'https://192.0.2.10:5986/wsman',
			'server.example.' => 'https://server.example.:5986/wsman',
			'.'               => 'invalid_host',
			'two..labels'     => 'invalid_host',
			'server.123'      => 'invalid_host',
			'[not-ipv6]'      => 'invalid_host',
		]);
});
