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
 * Groups enabled WQL queries by host_id + account_id so one WinRM/transport
 * session can serve all queries for a host per poller cycle.
 *
 * @param array<int|string, mixed> $items Query descriptors containing host_id and account_id.
 *
 * @return array<string, array{host_id:int, account_id:int, queries:array<int, array<string, mixed>>}>
 */
function wmi_batch_queries_by_host(array $items): array {
	return WmiToolkit::batchQueriesByHost($items);
}

/**
 * Validates and builds a normalized WinRM endpoint configuration.
 *
 * @param string $host       Target hostname or IP address.
 * @param int    $port       TCP port (1..65535); 5986 enforces HTTPS.
 * @param bool   $verify_tls Whether TLS certificates are verified on HTTPS endpoints.
 * @param string $auth       Authentication mechanism: kerberos, ntlmv2, or basic.
 * @param bool|null $use_ssl True for https, false for http (except on 5986); null uses
 *                           http for port 5985 and https otherwise. verify_tls never
 *                           changes the scheme.
 *
 * @return array{ok:bool, host:string, port:int, scheme:string, url:string, verify_tls:bool, auth:string, error:string}
 */
function wmi_winrm_endpoint_config(string $host, int $port = 5986, bool $verify_tls = true, string $auth = 'kerberos', ?bool $use_ssl = null): array {
	return WmiToolkit::winrmEndpointConfig($host, $port, $verify_tls, $auth, $use_ssl);
}

/**
 * Returns clear alert messages for missing, disabled, or failing WMI accounts
 * and host collection errors so -nan graph causes are obvious.
 *
 * @param array<int|string, mixed> $accounts    Configured WMI account records.
 * @param array<int|string, mixed> $host_errors Per-host collection errors.
 *
 * @return array<int, string>
 */
function wmi_account_health_alerts(array $accounts, array $host_errors = []): array {
	return WmiToolkit::accountHealthAlerts($accounts, $host_errors);
}

/**
 * Resolves and normalizes the WMI query template directory, registering it
 * with Cacti core via cacti_register_query_dir() when available.
 */
function wmi_resolve_query_dir(string $plugin_dir): string {
	return WmiToolkit::resolveQueryDir($plugin_dir);
}
