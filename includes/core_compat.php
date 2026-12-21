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

require_once __DIR__ . '/Wmi/WmiToolkit.php';

use Cacti\Plugin\Wmi\WmiToolkit;

/**
 * Capability negotiation with Cacti core (falls back cleanly on 1.2.x).
 */
function wmi_core_supports(string $capability): bool {
	return WmiToolkit::coreSupports($capability);
}

/**
 * Builds a validated argv-only command descriptor for WMI / PowerShell
 * transport calls, delegating to core's cacti_plugin_process_command() when
 * available. Without it the binary must be an absolute path to an existing,
 * executable file; see WmiToolkit::processCommand().
 *
 * @param string            $binary Absolute path of the executable.
 * @param array<int, mixed> $args   Literal argument vector.
 *
 * @return array{ok:bool, binary:string, args:array<int, string>, error:string}
 */
function wmi_process_command(string $binary, array $args = array()): array {
	return WmiToolkit::processCommand($binary, $args);
}

/**
 * Strict sql_save() result check: true or a positive id is a saved row, false,
 * null and 0 are not.
 */
function wmi_sql_save_ok(mixed $result): bool {
	return WmiToolkit::sqlSaveOk($result);
}
