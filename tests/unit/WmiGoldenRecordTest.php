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
	require_once __DIR__ . '/../../includes/functions.php';
});

it('matches golden records for core_compat helpers', function () {
	expect(wmi_core_supports('__nonexistent_capability__'))->toBeFalse();

	expect(wmi_process_command(PHP_BINARY, ['-NoProfile', '-NonInteractive', 42]))->toBe([
		'ok'     => true,
		'binary' => PHP_BINARY,
		'args'   => ['-NoProfile', '-NonInteractive', '42'],
		'error'  => '',
	]);

	expect(wmi_process_command('', ['-NoProfile']))->toBe([
		'ok'     => false,
		'binary' => '',
		'args'   => [],
		'error'  => 'invalid_binary',
	]);

	expect(wmi_process_command(PHP_BINARY, ["bad\0arg"]))->toBe([
		'ok'     => false,
		'binary' => '',
		'args'   => [],
		'error'  => 'invalid_argument',
	]);

	expect(wmi_sql_save_ok(15))->toBeTrue()
		->and(wmi_sql_save_ok(true))->toBeTrue()
		->and(wmi_sql_save_ok('15'))->toBeTrue()
		->and(wmi_sql_save_ok(0))->toBeFalse()
		->and(wmi_sql_save_ok('0'))->toBeFalse()
		->and(wmi_sql_save_ok('15 rows'))->toBeFalse()
		->and(wmi_sql_save_ok(false))->toBeFalse()
		->and(wmi_sql_save_ok(null))->toBeFalse()
		->and(wmi_sql_save_ok(-1))->toBeFalse();
});

it('matches golden records for wmi_enhancements helpers', function () {
	$batches = wmi_batch_queries_by_host([
		['host_id' => 10, 'account_id' => 2, 'query_id' => 101, 'enabled' => true],
		['host_id' => 10, 'account_id' => 2, 'query_id' => 102, 'enabled' => 'on'],
		['host_id' => 10, 'account_id' => 2, 'query_id' => 103, 'enabled' => false],
		['host_id' => 11, 'account_id' => 3, 'query_id' => 104],
	]);

	expect($batches)->toBe([
		'10:2' => [
			'host_id'    => 10,
			'account_id' => 2,
			'queries'    => [
				['host_id' => 10, 'account_id' => 2, 'query_id' => 101, 'enabled' => true],
				['host_id' => 10, 'account_id' => 2, 'query_id' => 102, 'enabled' => 'on'],
			],
		],
		'11:3' => [
			'host_id'    => 11,
			'account_id' => 3,
			'queries'    => [
				['host_id' => 11, 'account_id' => 3, 'query_id' => 104],
			],
		],
	]);

	expect(wmi_winrm_endpoint_config('win01.example.com'))->toBe([
		'ok'         => true,
		'host'       => 'win01.example.com',
		'port'       => 5986,
		'scheme'     => 'https',
		'url'        => 'https://win01.example.com:5986/wsman',
		'verify_tls' => true,
		'auth'       => 'kerberos',
		'error'      => '',
	]);

	expect(wmi_winrm_endpoint_config('[::1]', 5986, false, 'NTLMv2'))->toBe([
		'ok'         => true,
		'host'       => '::1',
		'port'       => 5986,
		'scheme'     => 'https',
		'url'        => 'https://[::1]:5986/wsman',
		'verify_tls' => false,
		'auth'       => 'ntlmv2',
		'error'      => '',
	]);

	expect(wmi_winrm_endpoint_config('win01.example.com', 5985, true, 'basic'))->toBe([
		'ok'         => false,
		'host'       => '',
		'port'       => 0,
		'scheme'     => '',
		'url'        => '',
		'verify_tls' => false,
		'auth'       => '',
		'error'      => 'basic_requires_https',
	]);

	expect(wmi_account_health_alerts([]))->toBe([
		'No WMI accounts are configured; WMI graphs will show -nan until an enabled account is assigned.',
	]);

	expect(wmi_account_health_alerts([
		['id' => 1, 'name' => 'prod-wmi', 'username' => 'svc_wmi', 'enabled' => true],
	]))->toBe([]);

	expect(wmi_resolve_query_dir('/workspace/plugins/wmi/'))->toBe('/workspace/plugins/wmi/templates');
});

it('matches golden records for pure helpers in functions.php and winrm.php', function () {
	expect(wmi_row_index(['C:', 'NTFS'], ['DeviceID', 'FileSystem'], 'DeviceID'))->toBe('C:')
		->and(wmi_row_index(['a,b', 'c\\d'], ['K1', 'K2'], 'K1, K2'))->toBe('a\\,b,c\\\\d')
		->and(wmi_row_index(['C:'], ['DeviceID'], 'None'))->toBe('N/A');

	expect(wmi_valid_host('192.0.2.10'))->toBe('192.0.2.10')
		->and(wmi_valid_host('[2001:db8::1]'))->toBe('2001:db8::1')
		->and(wmi_valid_host('win-host.example.com'))->toBe('win-host.example.com')
		->and(wmi_valid_host('999.1.1.1'))->toBeFalse();

	expect(wmi_account_input_valid('acct', 'user', 'secret', 'secret', 0))->toBeTrue()
		->and(wmi_account_input_valid('acct', 'user', '', '', 5))->toBeTrue()
		->and(wmi_account_input_valid('acct', 'user', 'a', 'b', 5))->toBeFalse();

	expect(wmi_account_winrm_input_valid('on', '5986', 'Basic'))->toBeTrue()
		->and(wmi_account_winrm_input_valid('off', '5985', 'Basic'))->toBeFalse()
		->and(wmi_account_password_fits(str_repeat('x', 256)))->toBeTrue()
		->and(wmi_account_password_fits(str_repeat('x', 257)))->toBeFalse();

	expect(Winrm_Ntlm::split_user('CORP\\svc_wmi'))->toBe(['svc_wmi', 'CORP'])
		->and(Winrm_Ntlm::split_user('svc_wmi@corp.example'))->toBe(['svc_wmi@corp.example', ''])
		->and(bin2hex(Winrm_Ntlm::negotiate_message()))->toBe('4e544c4d5353500001000000078288a000000000000000000000000000000000')
		->and(bin2hex(Winrm_Ntlm::ntowf_v2('User', 'Domain', 'SecREt01')))->toBe('54993fb8ba7bc2d6eacaef6bdc226c49')
		->and(Winrm_Http_Transport::kerberos_principal('corp\\svc_wmi'))->toBe('svc_wmi@CORP')
		->and(Winrm_Http_Transport::kerberos_principal('svc_wmi@corp.example'))->toBe('svc_wmi@CORP.EXAMPLE');
});
