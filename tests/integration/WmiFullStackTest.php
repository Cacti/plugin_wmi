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

it('runs a healthy full-stack polling flow across core_compat and wmi_enhancements', function () {
	$supports_safe_process = wmi_core_supports('safe_process');
	expect($supports_safe_process)->toBeBool();

	$query_dir = wmi_resolve_query_dir(dirname(__DIR__, 2) . '/');
	expect($query_dir)->toBe(str_replace('\\', '/', dirname(__DIR__, 2)) . '/templates');

	$endpoint_v4 = wmi_winrm_endpoint_config('192.0.2.10', 5986, true, 'kerberos');
	$endpoint_v6 = wmi_winrm_endpoint_config('[2001:db8::10]', 5986, true, 'ntlmv2');
	expect($endpoint_v4['ok'])->toBeTrue()
		->and($endpoint_v6['ok'])->toBeTrue()
		->and($endpoint_v6['url'])->toBe('https://[2001:db8::10]:5986/wsman');

	$cmd = wmi_process_command('/usr/bin/pwsh', [
		'-NoProfile',
		'-NonInteractive',
		'-Command',
		'Get-CimInstance',
		$endpoint_v4['url'],
	]);
	expect($cmd['ok'])->toBeTrue()
		->and($cmd['args'])->toContain('https://192.0.2.10:5986/wsman');

	$batches = wmi_batch_queries_by_host([
		['host_id' => 1, 'account_id' => 10, 'query_id' => 100, 'enabled' => true],
		['host_id' => 1, 'account_id' => 10, 'query_id' => 101, 'enabled' => true],
		['host_id' => 2, 'account_id' => 11, 'query_id' => 102, 'enabled' => true],
		['host_id' => 2, 'account_id' => 11, 'query_id' => 103, 'enabled' => false],
	]);

	expect($batches)->toHaveCount(2)
		->and($batches['1:10']['queries'])->toHaveCount(2)
		->and($batches['2:11']['queries'])->toHaveCount(1);

	$alerts = wmi_account_health_alerts([
		['id' => 10, 'name' => 'dc-wmi', 'username' => 'CORP\\svc_wmi', 'enabled' => true],
		['id' => 11, 'name' => 'app-wmi', 'username' => 'svc_app', 'enabled' => 'on'],
	]);
	expect($alerts)->toBeEmpty();
});

it('surfaces -nan diagnostic alerts and blocks unsafe endpoints in a degraded full-stack flow', function () {
	$bad_endpoint = wmi_winrm_endpoint_config('192.0.2.20', 5985, true, 'basic');
	expect($bad_endpoint['ok'])->toBeFalse()
		->and($bad_endpoint['error'])->toBe('basic_requires_https');

	$bad_cmd = wmi_process_command('/usr/bin/pwsh', ["bad\0host"]);
	expect($bad_cmd['ok'])->toBeFalse()
		->and($bad_cmd['error'])->toBe('invalid_argument');

	$alerts = wmi_account_health_alerts(
		[
			['id' => 1, 'name' => 'legacy-wmi', 'username' => 'svc_old', 'enabled' => 'off'],
			['id' => 2, 'name' => 'broken-wmi', 'username' => '', 'enabled' => true, 'last_error' => 'Kerberos ticket expired'],
		],
		[
			'win-sql01' => 'HTTP 401 Unauthorized',
		]
	);

	expect($alerts)->toHaveCount(4)
		->and($alerts[0])->toContain('legacy-wmi')->toContain('-nan')
		->and($alerts[1])->toContain('broken-wmi')->toContain('missing a username')
		->and($alerts[2])->toContain('Kerberos ticket expired')
		->and($alerts[3])->toContain('win-sql01')->toContain('HTTP 401 Unauthorized');
});
