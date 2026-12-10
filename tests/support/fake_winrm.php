<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Test helpers around tests/support/fake_winrm_server.php: create a work
 * directory with a self-signed certificate for the loopback addresses, start
 * the server in the background, set its canned answers, read what it recorded
 * and stop it again. Only test processes load this file.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

/**
 * Start a fake WinRM HTTPS listener.
 *
 * @param string             $auth      'basic' or 'ntlm'.
 * @param array<int, string> $addresses Loopback addresses to listen on.
 *
 * @return array{dir: string, port: int, process: resource, ca: string}
 */
function wmi_fake_winrm_start(string $auth, string $user, string $password, array $addresses = ['127.0.0.1'], ?string $dir = null): array {
	$dir ??= sys_get_temp_dir() . '/wmi-winrm-' . bin2hex(random_bytes(6));

	if (!is_dir($dir)) {
		mkdir($dir, 0700, true);
	}

	wmi_fake_winrm_cert($dir, $addresses);

	file_put_contents($dir . '/server.json', json_encode(['auth' => $auth, 'addresses' => $addresses]));
	wmi_fake_winrm_users($dir, [$user => $password]);

	$env = array_merge(getenv(), ['WMI_FAKE_WINRM' => '1', 'WMI_FAKE_WINRM_DIR' => $dir]);

	// Coverage instrumentation of the test run must not slow the stand-in down.
	unset($env['PHP_INI_SCAN_DIR'], $env['XDEBUG_MODE']);

	$process = proc_open(
		[PHP_BINARY, '-d', 'xdebug.mode=off', __DIR__ . '/fake_winrm_server.php'],
		[0 => ['file', '/dev/null', 'r'], 1 => ['file', $dir . '/server.out', 'a'], 2 => ['file', $dir . '/server.out', 'a']],
		$pipes,
		null,
		$env
	);

	$deadline = microtime(true) + 10;

	while (!is_file($dir . '/port') && microtime(true) < $deadline) {
		usleep(20000);
	}

	if (!is_file($dir . '/port')) {
		throw new RuntimeException('The fake WinRM server did not start: ' . @file_get_contents($dir . '/server.out'));
	}

	return ['dir' => $dir, 'port' => (int) file_get_contents($dir . '/port'), 'process' => $process, 'ca' => $dir . '/cert.pem'];
}

/**
 * Replace the accounts the server accepts.
 *
 * @param array<string, string> $users user => password
 */
function wmi_fake_winrm_users(string $dir, array $users): void {
	file_put_contents($dir . '/users.json', json_encode($users));
}

/**
 * Stop the server and remove its work directory.
 *
 * @param array{dir: string, port: int, process: resource, ca: string} $server
 */
function wmi_fake_winrm_stop(array $server, bool $remove = true): void {
	touch($server['dir'] . '/stop');

	$deadline = microtime(true) + 5;

	while (proc_get_status($server['process'])['running'] && microtime(true) < $deadline) {
		usleep(20000);
	}

	proc_terminate($server['process']);
	proc_close($server['process']);

	if ($remove) {
		foreach (glob($server['dir'] . '/*') ?: [] as $file) {
			unlink($file);
		}

		rmdir($server['dir']);
	}
}

/**
 * Write a self-signed certificate and key valid for the given addresses and
 * localhost.
 *
 * @param array<int, string> $addresses
 */
function wmi_fake_winrm_cert(string $dir, array $addresses): void {
	$san = implode(',', array_merge(['DNS:localhost'], array_map(fn ($a) => 'IP:' . $a, $addresses)));
	$cnf = $dir . '/openssl.cnf';

	file_put_contents($cnf, "[req]\ndistinguished_name = dn\nprompt = no\n[dn]\nCN = localhost\n[v3]\nsubjectAltName = $san\nbasicConstraints = critical,CA:TRUE\nkeyUsage = digitalSignature,keyEncipherment,keyCertSign\nextendedKeyUsage = serverAuth\n");

	$options = ['config' => $cnf, 'digest_alg' => 'sha256', 'x509_extensions' => 'v3', 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
	$key     = openssl_pkey_new($options);
	$csr     = openssl_csr_new(['commonName' => 'localhost'], $key, $options);
	$cert    = openssl_csr_sign($csr, null, $key, 2, $options, random_int(1, PHP_INT_MAX));

	openssl_x509_export($cert, $pem);
	openssl_pkey_export($key, $private, null, ['config' => $cnf]);

	file_put_contents($dir . '/cert.pem', $pem);
	file_put_contents($dir . '/key.pem', $private);
	chmod($dir . '/key.pem', 0600);
}

/**
 * Set the canned answers: rules tried in order (first 'match' substring of
 * "<local address:port> <WQL>" wins), then the default.
 *
 * A rule or default holds 'class', 'header', 'rows' (null value = xsi:nil, an
 * array value = repeated element), and optionally 'page' (items per message),
 * 'fragment' (false = full class elements as for SELECT *), 'fault' (SOAP
 * fault text), 'raw' with 'status' (literal response body) or 'delay'.
 *
 * @param array<int, array<string, mixed>> $rules
 * @param array<string, mixed>|null        $default
 */
function wmi_fake_winrm_answers(string $dir, array $rules, ?array $default = null): void {
	file_put_contents($dir . '/rules.json', json_encode($rules));
	file_put_contents($dir . '/default.json', json_encode($default ?? ['class' => 'Win32_Service', 'header' => [], 'rows' => []]));
	if (is_file($dir . '/calls.jsonl')) {
		unlink($dir . '/calls.jsonl');
	}
}

/**
 * What the server recorded since the answers were last set.
 *
 * @return array<int, array<string, mixed>>
 */
function wmi_fake_winrm_calls(string $dir): array {
	$path = $dir . '/calls.jsonl';

	if (!is_file($path)) {
		return [];
	}

	return array_map(fn ($line) => json_decode($line, true), array_values(array_filter(explode("\n", (string) file_get_contents($path)), 'strlen')));
}
