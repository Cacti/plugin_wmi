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

// Keep optional core functions local to this process and leave wmi_valid_host unloaded.
$work = getenv('WMI_E2E_WORKDIR');

if (PHP_SAPI !== 'cli' || getenv('WMI_E2E') !== '1' || $work === false || !is_dir($work)) {
	http_response_code(404);

	exit;
}

require_once __DIR__ . '/../../includes/core_compat.php';
require_once __DIR__ . '/../../includes/wmi_enhancements.php';

function cacti_supports(string $capability): bool {
	return $capability === 'safe_process';
}

function cacti_plugin_process_command(string $binary, array $args): array {
	return ['ok' => false, 'binary' => $binary, 'args' => $args, 'error' => 'disabled_by_core'];
}

function cacti_sql_save_ok(mixed $result): bool {
	return $result === 42;
}

function cacti_register_query_dir(string $plugin, string $dir): void {
	$GLOBALS['registered'][] = [$plugin, $dir];
}

$endpoints = [];

foreach (['[2001:db8::1]', '192.0.2.10', 'server.example.', '.', 'two..labels', 'server.123', '[not-ipv6]'] as $host) {
	$endpoint         = wmi_winrm_endpoint_config($host);
	$endpoints[$host] = $endpoint['ok'] ? $endpoint['url'] : $endpoint['error'];
}

wmi_resolve_query_dir('');
wmi_resolve_query_dir('C:\\wmi\\templates\\');

echo json_encode([
	'capabilities' => [wmi_core_supports('safe_process'), wmi_core_supports('unknown')],
	'command'      => wmi_process_command('pwsh', ['-NoProfile']),
	'saved'        => [wmi_sql_save_ok(42), wmi_sql_save_ok(0)],
	'directories'  => $GLOBALS['registered'],
	'endpoints'    => $endpoints,
], JSON_THROW_ON_ERROR);
