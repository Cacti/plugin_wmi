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
