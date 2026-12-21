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
	$ok = wmi_process_command(PHP_BINARY, ['-NoProfile', '-Command', 'Get-CimInstance']);

	expect($ok['ok'])->toBeTrue()
		->and($ok['args'])->toBe(['-NoProfile', '-Command', 'Get-CimInstance'])
		->and(wmi_process_command('', ['-NoProfile'])['ok'])->toBeFalse()
		->and(wmi_process_command(PHP_BINARY, ["bad\0arg"])['ok'])->toBeFalse()
		->and(wmi_process_command(PHP_BINARY, [['nested']])['ok'])->toBeFalse();
});

it('negotiates core capabilities and checks sql_save results cleanly', function () {
	expect(wmi_core_supports('safe_process'))->toBeBool()
		->and(wmi_sql_save_ok(7))->toBeTrue()
		->and(wmi_sql_save_ok(0))->toBeFalse()
		->and(wmi_sql_save_ok(false))->toBeFalse()
		->and(wmi_sql_save_ok(null))->toBeFalse();
});

it('refuses a transport binary that is not an absolute path to an executable file', function (string $binary) {
	$result = wmi_process_command($binary, ['-NoProfile']);

	expect($result)->toBe(['ok' => false, 'binary' => '', 'args' => [], 'error' => 'invalid_binary']);
})->with([
	'bare name'         => ['pwsh'],
	'relative path'     => ['./bin/pwsh'],
	'missing file'      => ['/nonexistent/pwsh'],
	'directory'         => [sys_get_temp_dir()],
	'NUL in the path'   => [PHP_BINARY . "\0evil"],
]);

it('refuses a transport binary that is not executable', function () {
	$file = tempnam(sys_get_temp_dir(), 'wmi-bin');
	chmod($file, 0600);

	try {
		expect(wmi_process_command($file, [])['error'])->toBe('invalid_binary');
	} finally {
		unlink($file);
	}
});

it('treats only true and positive ids as a saved row', function (mixed $result, bool $saved) {
	expect(wmi_sql_save_ok($result))->toBe($saved);
})->with([
	'insert id'      => [7, true],
	'true'           => [true, true],
	'numeric id'     => ['12', true],
	'zero'           => [0, false],
	'zero string'    => ['0', false],
	'false'          => [false, false],
	'null'           => [null, false],
	'negative'       => [-3, false],
	'fraction'       => [1.5, false],
	'text'           => ['7 rows', false],
	'array'          => [[7], false],
]);

it('chooses the WinRM scheme from the port or an explicit use_ssl, never from verify_tls', function (int $port, bool $verify_tls, ?bool $use_ssl, string $scheme) {
	$config = wmi_winrm_endpoint_config('win01.example.com', $port, $verify_tls, 'kerberos', $use_ssl);

	expect($config['ok'])->toBeTrue()
		->and($config['scheme'])->toBe($scheme)
		->and($config['url'])->toStartWith($scheme . '://')
		->and($config['verify_tls'])->toBe($scheme === 'https' ? $verify_tls : false);
})->with([
	'custom port, TLS check off'            => [8443, false, null, 'https'],
	'custom port, TLS check on'             => [8443, true, null, 'https'],
	'the HTTP port'                         => [5985, true, null, 'http'],
	'the HTTP port with SSL asked for'      => [5985, true, true, 'https'],
	'custom port with SSL turned off'       => [8080, true, false, 'http'],
	'the HTTPS port with SSL turned off'    => [5986, false, false, 'https'],
]);

it('exposes namespaced Cacti\\Plugin\\Wmi\\WmiToolkit methods directly', function () {
	expect(WmiToolkit::coreSupports('safe_process'))->toBeBool()
		->and(WmiToolkit::processCommand(PHP_BINARY, ['-NoProfile', 123]))->toBe([
			'ok'     => true,
			'binary' => PHP_BINARY,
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
