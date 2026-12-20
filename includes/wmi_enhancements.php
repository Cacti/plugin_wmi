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
 * Groups enabled WQL queries by host_id + account_id so one WinRM/transport
 * session can serve all queries for a host per poller cycle.
 *
 * @param array<int|string, mixed> $items Query descriptors containing host_id and account_id.
 *
 * @return array<string, array{host_id:int, account_id:int, queries:array<int, array<string, mixed>>}>
 */
function wmi_batch_queries_by_host(array $items): array {
	$batches = [];

	foreach ($items as $item) {
		if (!is_array($item)) {
			continue;
		}

		if (array_key_exists('enabled', $item) && !filter_var($item['enabled'], FILTER_VALIDATE_BOOLEAN)) {
			continue;
		}

		$host_id    = (int) ($item['host_id'] ?? 0);
		$account_id = (int) ($item['account_id'] ?? 0);
		$key        = $host_id . ':' . $account_id;

		if (!isset($batches[$key])) {
			$batches[$key] = [
				'host_id'    => $host_id,
				'account_id' => $account_id,
				'queries'    => [],
			];
		}

		$batches[$key]['queries'][] = $item;
	}

	return $batches;
}

/**
 * Validates a host string (IPv4, bracketed/unbracketed IPv6, or RFC 1123 name)
 * without requiring functions.php to be loaded.
 *
 * @param string $host Hostname or IP address.
 *
 * @return string|false Normalized host (IPv6 brackets removed) or false.
 */
function wmi_validate_endpoint_host(string $host): string|false {
	if ($host === '' || preg_match('/[\x00-\x1F\x7F]/', $host) === 1) {
		return false;
	}

	if (function_exists('wmi_valid_host')) {
		return wmi_valid_host($host);
	}

	if ($host[0] === '[' && str_ends_with($host, ']')) {
		$inner = substr($host, 1, -1);

		return filter_var($inner, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? $inner : false;
	}

	if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
		return $host;
	}

	$name = str_ends_with($host, '.') ? substr($host, 0, -1) : $host;

	if ($name === '' || strlen($name) > 253) {
		return false;
	}

	$labels = explode('.', $name);

	foreach ($labels as $label) {
		if (preg_match('/^[A-Za-z0-9]([A-Za-z0-9-]{0,61}[A-Za-z0-9])?$/D', $label) !== 1) {
			return false;
		}
	}

	if (ctype_digit((string) end($labels))) {
		return false;
	}

	return $host;
}

/**
 * Validates and builds a normalized WinRM endpoint configuration.
 *
 * @param string $host       Target hostname or IP address.
 * @param int    $port       TCP port (1..65535); 5986 enforces HTTPS.
 * @param bool   $verify_tls Whether TLS certificates are verified on HTTPS endpoints.
 * @param string $auth       Authentication mechanism: kerberos, ntlmv2, or basic.
 *
 * @return array{ok:bool, host:string, port:int, scheme:string, url:string, verify_tls:bool, auth:string, error:string}
 */
function wmi_winrm_endpoint_config(string $host, int $port = 5986, bool $verify_tls = true, string $auth = 'kerberos'): array {
	$fail = static function (string $error): array {
		return [
			'ok'         => false,
			'host'       => '',
			'port'       => 0,
			'scheme'     => '',
			'url'        => '',
			'verify_tls' => false,
			'auth'       => '',
			'error'      => $error,
		];
	};

	if (preg_match('/[\x00-\x1F\x7F]/', $host) === 1) {
		return $fail('invalid_host');
	}

	$trimmed_host = trim($host);
	$valid_host   = wmi_validate_endpoint_host($trimmed_host);

	if ($valid_host === false) {
		return $fail('invalid_host');
	}

	if ($port < 1 || $port > 65535) {
		return $fail('invalid_port');
	}

	if (preg_match('/[\x00-\x1F\x7F]/', $auth) === 1) {
		return $fail('invalid_auth');
	}

	$norm_auth = strtolower(trim($auth));

	if (!in_array($norm_auth, ['kerberos', 'ntlmv2', 'basic'], true)) {
		return $fail('invalid_auth');
	}

	if ($port === 5986) {
		$scheme = 'https';
	} elseif ($port === 5985) {
		$scheme = 'http';
	} else {
		$scheme = $verify_tls ? 'https' : 'http';
	}

	if ($norm_auth === 'basic' && $scheme !== 'https') {
		return $fail('basic_requires_https');
	}

	$url_host = filter_var($valid_host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false
		? '[' . $valid_host . ']'
		: $valid_host;

	return [
		'ok'         => true,
		'host'       => $valid_host,
		'port'       => $port,
		'scheme'     => $scheme,
		'url'        => $scheme . '://' . $url_host . ':' . $port . '/wsman',
		'verify_tls' => $scheme === 'https' ? $verify_tls : false,
		'auth'       => $norm_auth,
		'error'      => '',
	];
}

/**
 * Strips ASCII control characters from alert text to prevent log/UI injection.
 */
function wmi_sanitize_alert_text(mixed $value): string {
	if (!is_scalar($value) && !(is_object($value) && method_exists($value, '__toString'))) {
		return '';
	}

	$cleaned = preg_replace('/[\x00-\x1F\x7F]+/', ' ', (string) $value);

	return trim($cleaned === null ? '' : $cleaned);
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
	$alerts = [];

	if ($accounts === []) {
		$alerts[] = 'No WMI accounts are configured; WMI graphs will show -nan until an enabled account is assigned.';
	}

	foreach ($accounts as $account) {
		if (!is_array($account)) {
			continue;
		}

		$name = wmi_sanitize_alert_text($account['name'] ?? ($account['id'] ?? 'unknown'));

		if ($name === '') {
			$name = 'unknown';
		}

		if (array_key_exists('enabled', $account) && !filter_var($account['enabled'], FILTER_VALIDATE_BOOLEAN)) {
			$alerts[] = "WMI account '{$name}' is disabled; associated graphs will report -nan.";
		}

		if (wmi_sanitize_alert_text($account['username'] ?? '') === '') {
			$alerts[] = "WMI account '{$name}' is missing a username; associated graphs will report -nan.";
		}

		$account_error = wmi_sanitize_alert_text($account['error'] ?? ($account['last_error'] ?? ''));

		if ($account_error !== '') {
			$alerts[] = "WMI account '{$name}' is failing ({$account_error}); associated graphs may report -nan.";
		}
	}

	foreach ($host_errors as $key => $entry) {
		if (is_array($entry)) {
			$host_label = wmi_sanitize_alert_text($entry['host'] ?? $key);
			$err_msg    = wmi_sanitize_alert_text($entry['error'] ?? '');
		} else {
			$host_label = wmi_sanitize_alert_text($key);
			$err_msg    = wmi_sanitize_alert_text($entry);
		}

		if ($err_msg !== '') {
			$host_part = $host_label !== '' ? "host '{$host_label}'" : 'unknown host';
			$alerts[]  = "WMI collection failed for {$host_part}: {$err_msg}; graphs may report -nan.";
		}
	}

	return $alerts;
}

/**
 * Resolves and normalizes the WMI query template directory, registering it
 * with Cacti core via cacti_register_query_dir() when available.
 */
function wmi_resolve_query_dir(string $plugin_dir): string {
	$base = rtrim(str_replace('\\', '/', trim($plugin_dir)), '/');

	if ($base === '') {
		$dir = 'templates';
	} elseif ($base === 'templates' || str_ends_with($base, '/templates')) {
		$dir = $base;
	} else {
		$dir = $base . '/templates';
	}

	if (function_exists('cacti_register_query_dir')) {
		cacti_register_query_dir('wmi', $dir);
	}

	return $dir;
}
