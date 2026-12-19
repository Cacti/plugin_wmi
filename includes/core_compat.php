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

/**
 * Capability negotiation with Cacti core (falls back cleanly on 1.2.x).
 */
function wmi_core_supports(string $capability): bool {
	if (function_exists('cacti_supports')) {
		return cacti_supports($capability);
	}

	return false;
}

/**
 * Builds a validated argv-only command descriptor for WMI / PowerShell
 * transport calls, delegating to core's cacti_plugin_process_command() when
 * available.
 *
 * @param string            $binary Executable path.
 * @param array<int, mixed> $args   Literal argument vector.
 *
 * @return array{ok:bool, binary:string, args:array<int, string>, error:string}
 */
function wmi_process_command(string $binary, array $args = array()): array {
	if (function_exists('cacti_plugin_process_command')) {
		return cacti_plugin_process_command($binary, $args);
	}

	if ($binary === '' || strpos($binary, "\0") !== false) {
		return array('ok' => false, 'binary' => '', 'args' => array(), 'error' => 'invalid_binary');
	}

	$clean = array();

	foreach ($args as $arg) {
		if (!is_scalar($arg) && !(is_object($arg) && method_exists($arg, '__toString'))) {
			return array('ok' => false, 'binary' => '', 'args' => array(), 'error' => 'invalid_argument');
		}

		$s = (string) $arg;

		if (strpos($s, "\0") !== false) {
			return array('ok' => false, 'binary' => '', 'args' => array(), 'error' => 'invalid_argument');
		}

		$clean[] = $s;
	}

	return array('ok' => true, 'binary' => $binary, 'args' => $clean, 'error' => '');
}

/**
 * Strict sql_save() result check (false/null vs valid id).
 */
function wmi_sql_save_ok(mixed $result): bool {
	if (function_exists('cacti_sql_save_ok')) {
		return cacti_sql_save_ok($result);
	}

	return $result !== false && $result !== null && is_numeric($result) && (int) $result >= 0;
}
