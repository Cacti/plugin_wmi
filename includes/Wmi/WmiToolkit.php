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

namespace Cacti\Plugin\Wmi;

final class WmiToolkit {
	/**
	 * Capability negotiation with Cacti core (falls back cleanly on 1.2.x).
	 */
	public static function coreSupports(string $capability): bool {
		if (function_exists('cacti_supports')) {
			return cacti_supports($capability);
		}

		return false;
	}

	/**
	 * Builds a validated argv-only command descriptor for WMI / PowerShell
	 * transport calls. When Cacti core provides cacti_plugin_process_command()
	 * its answer is returned unchanged. Otherwise the binary must be an
	 * absolute path to an existing, executable file and every argument must be
	 * a scalar or stringable value without a NUL byte; nothing is resolved
	 * through PATH. The plugin has no list of permitted transport binaries to
	 * check the path against.
	 *
	 * @param string            $binary Absolute path of the executable.
	 * @param array<int, mixed> $args   Literal argument vector.
	 *
	 * @return array{ok:bool, binary:string, args:array<int, string>, error:string}
	 */
	public static function processCommand(string $binary, array $args = []): array {
		if (function_exists('cacti_plugin_process_command')) {
			return cacti_plugin_process_command($binary, $args);
		}

		if (!self::executableAbsolutePath($binary)) {
			return ['ok' => false, 'binary' => '', 'args' => [], 'error' => 'invalid_binary'];
		}

		$clean = [];

		foreach ($args as $arg) {
			if (!is_scalar($arg) && !(is_object($arg) && method_exists($arg, '__toString'))) {
				return ['ok' => false, 'binary' => '', 'args' => [], 'error' => 'invalid_argument'];
			}

			$s = (string) $arg;

			if (strpos($s, "\0") !== false) {
				return ['ok' => false, 'binary' => '', 'args' => [], 'error' => 'invalid_argument'];
			}

			$clean[] = $s;
		}

		return ['ok' => true, 'binary' => $binary, 'args' => $clean, 'error' => ''];
	}

	/**
	 * Strict sql_save() result check: true, a positive row id, or the key of a table
	 * with a non-numeric primary key (a non-empty string that is not a number) is a
	 * saved row; false, null, '', 0 and any other number that is not a positive
	 * whole number is a failure.
	 */
	public static function sqlSaveOk(mixed $result): bool {
		if (function_exists('cacti_sql_save_ok')) {
			return cacti_sql_save_ok($result);
		}

		if ($result === true) {
			return true;
		}

		if (is_int($result)) {
			return $result > 0;
		}

		if (!is_string($result) || $result === '') {
			return false;
		}

		if (is_numeric($result)) {
			return preg_match('/^[0-9]+$/D', $result) === 1 && (int) $result > 0;
		}

		return true;
	}

	/**
	 * Groups enabled WQL queries by host_id + account_id so one WinRM/transport
	 * session can serve all queries for a host per poller cycle.
	 *
	 * @param array<int|string, mixed> $items Query descriptors containing host_id and account_id.
	 *
	 * @return array<string, array{host_id:int, account_id:int, queries:array<int, array<string, mixed>>}>
	 */
	public static function batchQueriesByHost(array $items): array {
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
	 * Validates and builds a normalized WinRM endpoint configuration.
	 *
	 * The scheme never depends on $verify_tls: turning certificate checks off
	 * keeps an HTTPS endpoint on HTTPS.
	 *
	 * @param string    $host       Target hostname or IP address.
	 * @param int       $port       TCP port (1..65535); 5986 enforces HTTPS.
	 * @param bool      $verify_tls Whether TLS certificates are verified on HTTPS endpoints.
	 * @param string    $auth       Authentication mechanism: kerberos, ntlmv2, or basic.
	 * @param bool|null $use_ssl    True for https, false for http (except on 5986); null
	 *                              uses http for the WinRM HTTP port 5985 and https otherwise.
	 *
	 * @return array{ok:bool, host:string, port:int, scheme:string, url:string, verify_tls:bool, auth:string, error:string}
	 */
	public static function winrmEndpointConfig(string $host, int $port = 5986, bool $verify_tls = true, string $auth = 'kerberos', ?bool $use_ssl = null): array {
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
		$valid_host   = self::validateEndpointHost($trimmed_host);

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

		$scheme = ($port === 5986 || ($use_ssl ?? $port !== 5985)) ? 'https' : 'http';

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
	 * Returns clear alert messages for missing, disabled, or failing WMI accounts
	 * and host collection errors so -nan graph causes are obvious.
	 *
	 * @param array<int|string, mixed> $accounts    Configured WMI account records.
	 * @param array<int|string, mixed> $host_errors Per-host collection errors.
	 *
	 * @return array<int, string>
	 */
	public static function accountHealthAlerts(array $accounts, array $host_errors = []): array {
		$alerts = [];

		if ($accounts === []) {
			$alerts[] = 'No WMI accounts are configured; WMI graphs will show -nan until an enabled account is assigned.';
		}

		foreach ($accounts as $account) {
			if (!is_array($account)) {
				continue;
			}

			$name = self::sanitizeAlertText($account['name'] ?? ($account['id'] ?? 'unknown'));

			if ($name === '') {
				$name = 'unknown';
			}

			if (array_key_exists('enabled', $account) && !filter_var($account['enabled'], FILTER_VALIDATE_BOOLEAN)) {
				$alerts[] = "WMI account '{$name}' is disabled; associated graphs will report -nan.";
			}

			if (self::sanitizeAlertText($account['username'] ?? '') === '') {
				$alerts[] = "WMI account '{$name}' is missing a username; associated graphs will report -nan.";
			}

			$account_error = self::sanitizeAlertText($account['error'] ?? ($account['last_error'] ?? ''));

			if ($account_error !== '') {
				$alerts[] = "WMI account '{$name}' is failing ({$account_error}); associated graphs may report -nan.";
			}
		}

		foreach ($host_errors as $key => $entry) {
			if (is_array($entry)) {
				$host_label = self::sanitizeAlertText($entry['host'] ?? $key);
				$err_msg    = self::sanitizeAlertText($entry['error'] ?? '');
			} else {
				$host_label = self::sanitizeAlertText($key);
				$err_msg    = self::sanitizeAlertText($entry);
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
	public static function resolveQueryDir(string $plugin_dir): string {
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

	/**
	 * Whether a path is absolute and names an existing, executable file.
	 */
	private static function executableAbsolutePath(string $path): bool {
		if ($path === '' || strpos($path, "\0") !== false) {
			return false;
		}

		$absolute = $path[0] === '/' || preg_match('#^[A-Za-z]:[\\\\/]#', $path) === 1;

		return $absolute && is_file($path) && is_executable($path);
	}

	/**
	 * Validates a host string (IPv4, bracketed/unbracketed IPv6, or RFC 1123 name)
	 * without requiring functions.php to be loaded.
	 */
	private static function validateEndpointHost(string $host): string|false {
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
	 * Strips ASCII control characters from alert text to prevent log/UI injection.
	 */
	private static function sanitizeAlertText(mixed $value): string {
		if (!is_scalar($value) && !(is_object($value) && method_exists($value, '__toString'))) {
			return '';
		}

		$cleaned = preg_replace('/[\x00-\x1F\x7F]+/', ' ', (string) $value);

		return trim($cleaned === null ? '' : $cleaned);
	}
}
