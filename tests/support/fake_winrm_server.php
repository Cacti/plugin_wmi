<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * A stand-in Windows WinRM HTTPS listener for the tests. It accepts TLS on
 * loopback addresses, checks Basic or NTLMv2 (Negotiate) credentials the way
 * Windows does, including the TLS channel binding, answers WS-Enumeration
 * Enumerate and Pull with canned WMI instances, and records every request.
 *
 * tests/ ships inside the plugin directory, so this file does nothing unless
 * it runs from the CLI with WMI_FAKE_WINRM=1 and a work directory the test
 * created. It reads its configuration only from that directory.
 */

if (PHP_SAPI !== 'cli' || getenv('WMI_FAKE_WINRM') !== '1' || !is_dir((string) getenv('WMI_FAKE_WINRM_DIR'))) {
	http_response_code(404);

	exit;
}

$dir    = rtrim((string) getenv('WMI_FAKE_WINRM_DIR'), '/');
$config = json_decode((string) file_get_contents($dir . '/server.json'), true);

$context = stream_context_create(['ssl' => [
	'local_cert'  => $dir . '/cert.pem',
	'local_pk'    => $dir . '/key.pem',
	'verify_peer' => false,
]]);

$servers = [];
$port    = 0;

foreach ($config['addresses'] as $address) {
	$server = @stream_socket_server('ssl://' . $address . ':' . $port, $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);

	if ($server === false) {
		fwrite(STDERR, "bind $address:$port failed: $errstr\n");

		exit(1);
	}

	if ($port === 0) {
		$port = (int) substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1);
	}

	$servers[] = $server;
}

file_put_contents($dir . '/port.tmp', (string) $port);
rename($dir . '/port.tmp', $dir . '/port');

$idle_until = time() + 600;

while (!is_file($dir . '/stop') && time() < $idle_until) {
	$read   = $servers;
	$write  = null;
	$except = null;

	if (!@stream_select($read, $write, $except, 0, 200000)) {
		continue;
	}

	foreach ($read as $server) {
		$connection = @stream_socket_accept($server, 5);

		if ($connection === false) {
			fake_winrm_record($dir, ['event' => 'handshake_failed']);

			continue;
		}

		$idle_until = time() + 600;

		fake_winrm_connection($dir, $config, $connection, (string) stream_socket_get_name($connection, false));

		@fclose($connection);
	}
}

exit(0);

/**
 * Serve the requests of one keep-alive connection.
 *
 * @param resource $connection
 */
function fake_winrm_connection(string $dir, array $config, $connection, string $local): void {
	$authenticated = false;
	$challenge     = null;

	stream_set_timeout($connection, 10);

	while (true) {
		$request = fake_winrm_read($connection);

		if ($request === null) {
			return;
		}

		$header = $request['headers']['authorization'] ?? '';
		$user   = null;

		$users = fake_winrm_users($dir);

		if ($config['auth'] === 'basic') {
			[$given_user, $given_password] = preg_match('/^Basic\s+(\S+)$/i', $header, $match) ? explode(':', (string) base64_decode($match[1]), 2) + [1 => null] : [null, null];

			if ($given_user === null || !isset($users[$given_user]) || $users[$given_user] !== $given_password) {
				fake_winrm_record($dir, ['event' => 'auth_failed', 'local' => $local, 'scheme' => 'basic']);
				fake_winrm_reply($connection, 401, '', ['WWW-Authenticate: Basic realm="WSMAN"']);

				continue;
			}

			$user = $given_user;
		} elseif (preg_match('/^Negotiate\s+(\S+)$/i', $header, $match)) {
			$token = (string) base64_decode($match[1]);
			$type  = strlen($token) >= 12 ? unpack('V', $token, 8)[1] : 0;

			if ($type === 1) {
				$challenge = fake_winrm_challenge() + ['negotiate' => $token];

				fake_winrm_reply($connection, 401, '', ['WWW-Authenticate: Negotiate ' . base64_encode($challenge['message'])]);

				continue;
			}

			$verdict = $type === 3 && $challenge !== null ? fake_winrm_verify($dir, $users, $token, $challenge) : ['ok' => false, 'cbt' => null, 'user' => null];

			fake_winrm_record($dir, ['event' => 'ntlm', 'local' => $local, 'ok' => $verdict['ok'], 'cbt' => $verdict['cbt'], 'mic' => $verdict['mic'] ?? null, 'user' => $verdict['user']]);

			if (!$verdict['ok']) {
				fake_winrm_reply($connection, 401, '', ['WWW-Authenticate: Negotiate']);

				continue;
			}

			$authenticated = $verdict['user'];
			$user          = $authenticated;
		} elseif ($authenticated !== false) {
			$user = $authenticated;
		} else {
			fake_winrm_reply($connection, 401, '', ['WWW-Authenticate: Negotiate']);

			continue;
		}

		fake_winrm_soap($dir, $connection, $request['body'], $local, (string) $user);
	}
}

/**
 * @param resource $connection
 *
 * @return array{headers: array<string, string>, body: string}|null
 */
function fake_winrm_read($connection): ?array {
	$line = fgets($connection);

	if ($line === false || trim($line) === '') {
		return null;
	}

	$headers = [];

	while (($line = fgets($connection)) !== false && trim($line) !== '') {
		[$name, $value] = array_map('trim', explode(':', $line, 2)) + [1 => ''];

		$headers[strtolower($name)] = $value;
	}

	$length = (int) ($headers['content-length'] ?? 0);
	$body   = '';

	while (strlen($body) < $length) {
		$chunk = fread($connection, $length - strlen($body));

		if ($chunk === false || $chunk === '') {
			return null;
		}

		$body .= $chunk;
	}

	return ['headers' => $headers, 'body' => $body];
}

/**
 * @param resource           $connection
 * @param array<int, string> $headers
 */
function fake_winrm_reply($connection, int $status, string $body, array $headers = []): void {
	$text = [200 => 'OK', 401 => 'Unauthorized', 500 => 'Internal Server Error'][$status] ?? 'Status';

	$response = 'HTTP/1.1 ' . $status . ' ' . $text . "\r\n" .
		'Content-Length: ' . strlen($body) . "\r\n" .
		($body !== '' ? "Content-Type: application/soap+xml;charset=UTF-8\r\n" : '') .
		implode('', array_map(fn ($h) => $h . "\r\n", $headers)) .
		"\r\n" . $body;

	@fwrite($connection, $response);
}

function fake_winrm_record(string $dir, array $entry): void {
	file_put_contents($dir . '/calls.jsonl', json_encode($entry) . "\n", FILE_APPEND | LOCK_EX);
}

/**
 * @return array{message: string, challenge: string}
 */
function fake_winrm_challenge(): array {
	$server = random_bytes(8);
	$utf16  = fn (string $s): string => mb_convert_encoding($s, 'UTF-16LE', 'UTF-8');
	$name   = $utf16('FAKE');
	$time   = pack('P', (int) ((microtime(true) + 11644473600) * 10000000));
	$info   = pack('vv', 2, strlen($name)) . $name .
		pack('vv', 1, strlen($utf16('WINSRV'))) . $utf16('WINSRV') .
		pack('vv', 7, 8) . $time .
		pack('vv', 0, 0);

	$flags   = 0x00000001 | 0x00000004 | 0x00000200 | 0x00008000 | 0x00080000 | 0x00800000 | 0x20000000 | 0x80000000;
	$message = "NTLMSSP\0" . pack('V', 2) .
		pack('vvV', strlen($name), strlen($name), 48) .
		pack('V', $flags) . $server . str_repeat("\0", 8) .
		pack('vvV', strlen($info), strlen($info), 48 + strlen($name)) .
		$name . $info;

	return ['message' => $message, 'challenge' => $server];
}

/**
 * Accepted accounts, user => password, read for every request so a test can
 * change them while the server runs.
 *
 * @return array<string, string>
 */
function fake_winrm_users(string $dir): array {
	$users = json_decode((string) @file_get_contents($dir . '/users.json'), true);

	return is_array($users) ? $users : [];
}

/**
 * Check an AUTHENTICATE_MESSAGE the way a domain controller would: recompute
 * the NTProofStr from the account's password and compare. Also report whether
 * the channel binding matches this server's certificate.
 *
 * @param array<string, string>                                         $users
 * @param array{message: string, challenge: string, negotiate: string} $challenge
 *
 * @return array{ok: bool, cbt: ?string, user: ?string, mic?: string}
 */
function fake_winrm_verify(string $dir, array $users, string $token, array $challenge): array {
	$field = function (int $offset) use ($token): string {
		['len' => $len, 'off' => $off] = unpack('vlen/vmax/Voff', $token, $offset);

		return (string) substr($token, $off, $len);
	};

	$from16 = fn (string $s): string => mb_convert_encoding($s, 'UTF-8', 'UTF-16LE');
	$nt     = $field(20);
	$domain = $from16($field(28));
	$user   = $from16($field(36));

	$account = null;

	foreach (array_keys($users) as $candidate) {
		[$want_user, $want_domain] = preg_match('#^([^\\\\/@]+)[\\\\/](.+)$#', $candidate, $m) ? [$m[2], $m[1]] : [$candidate, ''];

		if (strcasecmp($user, $want_user) === 0 && strcasecmp($domain, $want_domain) === 0) {
			$account = $candidate;

			break;
		}
	}

	if ($account === null || strlen($nt) < 48) {
		return ['ok' => false, 'cbt' => null, 'user' => null];
	}

	$hash  = hash('md4', mb_convert_encoding($users[$account], 'UTF-16LE', 'UTF-8'), true); // NOSONAR: MS-NLMP NT hash
	$ntowf = hash_hmac('md5', mb_convert_encoding(mb_strtoupper($user) . $domain, 'UTF-16LE', 'UTF-8'), $hash, true);
	$proof = substr($nt, 0, 16);
	$blob  = substr($nt, 16);

	$ok = hash_equals(hash_hmac('md5', $challenge['challenge'] . $blob, $ntowf, true), $proof);

	// AV pairs start after the 28-byte blob header.
	$cbt    = 'absent';
	$mic    = 'absent';
	$offset = 28;

	while ($offset + 4 <= strlen($blob)) {
		['id' => $id, 'len' => $len] = unpack('vid/vlen', $blob, $offset);

		if ($id === 0) {
			break;
		}

		if ($id === 0x0006 && (unpack('V', substr($blob, $offset + 4, 4))[1] & 0x2)) {
			$session = hash_hmac('md5', $proof, $ntowf, true);
			$zeroed  = substr_replace($token, str_repeat("\0", 16), 72, 16);
			$want    = hash_hmac('md5', $challenge['negotiate'] . $challenge['message'] . $zeroed, $session, true);

			$mic = hash_equals($want, substr($token, 72, 16)) ? 'valid' : 'invalid';
		}

		if ($id === 0x000A) {
			$pem         = (string) file_get_contents($dir . '/cert.pem');
			preg_match('/-----BEGIN CERTIFICATE-----(.+?)-----END CERTIFICATE-----/s', $pem, $c);
			$der         = base64_decode(preg_replace('/\s+/', '', $c[1]));
			$application = 'tls-server-end-point:' . hash('sha256', $der, true);
			$expected    = md5(pack('V5', 0, 0, 0, 0, strlen($application)) . $application, true); // NOSONAR: NTLM channel binding digest

			$cbt = hash_equals($expected, substr($blob, $offset + 4, $len)) ? 'match' : 'mismatch';
		}

		$offset += 4 + $len;
	}

	return ['ok' => $ok && $cbt !== 'mismatch' && $mic !== 'invalid', 'cbt' => $cbt, 'mic' => $mic, 'user' => $ok ? $account : null];
}

/**
 * Answer one Enumerate or Pull.
 *
 * @param resource $connection
 */
function fake_winrm_soap(string $dir, $connection, string $body, string $local, string $user): void {
	$document = new DOMDocument();

	if (!@$document->loadXML($body)) {
		fake_winrm_reply($connection, 500, fake_winrm_fault('Malformed SOAP'));

		return;
	}

	$xpath = new DOMXPath($document);
	$xpath->registerNamespace('a', 'http://schemas.xmlsoap.org/ws/2004/08/addressing');
	$xpath->registerNamespace('w', 'http://schemas.dmtf.org/wbem/wsman/1/wsman.xsd'); // NOSONAR: XML namespace name
	$xpath->registerNamespace('n', 'http://schemas.xmlsoap.org/ws/2004/09/enumeration');

	$action   = (string) $xpath->evaluate('string(//a:Action)');
	$resource = (string) $xpath->evaluate('string(//w:ResourceURI)');
	$filter   = (string) $xpath->evaluate('string(//w:Filter)');
	$dialect  = (string) $xpath->evaluate('string(//w:Filter/@Dialect)');
	$pull     = (string) $xpath->evaluate('string(//n:Pull/n:EnumerationContext)');

	fake_winrm_record($dir, ['event' => 'soap', 'local' => $local, 'user' => $user, 'action' => basename($action), 'resource' => $resource, 'filter' => $filter, 'dialect' => $dialect, 'context' => $pull]);

	if (str_ends_with($action, '/Pull')) {
		$file = $dir . '/ctx-' . preg_replace('/[^a-f0-9]/', '', $pull) . '.json';

		if (!is_file($file)) {
			fake_winrm_reply($connection, 500, fake_winrm_fault('The enumeration context is not valid'));

			return;
		}

		$state = json_decode((string) file_get_contents($file), true);
		unlink($file);

		fake_winrm_page($dir, $connection, $state['rule'], $state['offset'], 'n');

		return;
	}

	$rule = fake_winrm_rule($dir, $local . ' ' . $filter);

	if (!empty($rule['delay'])) {
		sleep((int) $rule['delay']);
	}

	if (isset($rule['raw'])) {
		fake_winrm_reply($connection, (int) ($rule['status'] ?? 200), (string) $rule['raw']);

		return;
	}

	if (isset($rule['fault'])) {
		fake_winrm_reply($connection, 500, fake_winrm_fault((string) $rule['fault']));

		return;
	}

	fake_winrm_page($dir, $connection, $rule, 0, 'w');
}

/**
 * The first matching rule from rules.json, or default.json.
 */
function fake_winrm_rule(string $dir, string $subject): array {
	$rules = is_file($dir . '/rules.json') ? json_decode((string) file_get_contents($dir . '/rules.json'), true) : [];

	foreach ($rules as $rule) {
		if (str_contains($subject, (string) $rule['match'])) {
			return $rule;
		}
	}

	return is_file($dir . '/default.json') ? json_decode((string) file_get_contents($dir . '/default.json'), true) : ['class' => 'Win32_Service', 'header' => [], 'rows' => []];
}

/**
 * @param resource $connection
 */
function fake_winrm_page(string $dir, $connection, array $rule, int $offset, string $prefix): void {
	$rows  = $rule['rows'] ?? [];
	$page  = max(1, (int) ($rule['page'] ?? 1000));
	$slice = array_slice($rows, $offset, $page);
	$more  = $offset + $page < count($rows);
	$items = '';

	foreach ($slice as $row) {
		$items .= fake_winrm_item($rule, $row);
	}

	$context = '';

	if ($more) {
		$id = bin2hex(random_bytes(8));

		file_put_contents($dir . '/ctx-' . $id . '.json', json_encode(['rule' => $rule, 'offset' => $offset + $page]));

		$context = '<n:EnumerationContext>' . $id . '</n:EnumerationContext>';
	}

	$element = $prefix === 'w' ? 'n:EnumerateResponse' : 'n:PullResponse';
	$end     = $more ? '' : '<' . $prefix . ':EndOfSequence/>';
	$body    = '<' . $element . '>' . $context . '<' . $prefix . ':Items>' . $items . '</' . $prefix . ':Items>' . $end . '</' . $element . '>';

	fake_winrm_reply($connection, 200, fake_winrm_envelope($body));
}

function fake_winrm_item(array $rule, array $row): string {
	$fragment = $rule['fragment'] ?? true;
	$class    = (string) ($rule['class'] ?? 'Win32_Service');
	$prefix   = $fragment ? '' : 'p:';
	$xml      = '';

	foreach ($rule['header'] as $i => $name) {
		$values = $row[$i] ?? null;

		foreach (is_array($values) ? $values : [$values] as $value) {
			$xml .= $value === null
				? '<' . $prefix . $name . ' xsi:nil="true"/>'
				: '<' . $prefix . $name . '>' . htmlspecialchars((string) $value, ENT_XML1) . '</' . $prefix . $name . '>';
		}
	}

	if ($fragment) {
		return '<w:XmlFragment>' . $xml . '</w:XmlFragment>';
	}

	return '<p:' . $class . ' xmlns:p="http://schemas.microsoft.com/wbem/wsman/1/wmi/root/cimv2/' . $class . '">' . $xml . '</p:' . $class . '>';
}

function fake_winrm_envelope(string $body): string {
	return '<?xml version="1.0" encoding="UTF-8"?>' .
		'<s:Envelope xmlns:s="http://www.w3.org/2003/05/soap-envelope" xmlns:a="http://schemas.xmlsoap.org/ws/2004/08/addressing"' .
		' xmlns:n="http://schemas.xmlsoap.org/ws/2004/09/enumeration" xmlns:w="http://schemas.dmtf.org/wbem/wsman/1/wsman.xsd"' .
		' xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">' .
		'<s:Header><a:Action>response</a:Action></s:Header><s:Body>' . $body . '</s:Body></s:Envelope>';
}

function fake_winrm_fault(string $message): string {
	return fake_winrm_envelope(
		'<s:Fault><s:Code><s:Value>s:Sender</s:Value></s:Code><s:Reason><s:Text xml:lang="en-US">The WS-Management service cannot process the request.</s:Text></s:Reason>' .
		'<s:Detail><f:WSManFault xmlns:f="http://schemas.microsoft.com/wbem/wsman/1/wsmanfault" Code="2150858778"><f:Message>' . htmlspecialchars($message, ENT_XML1) . '</f:Message></f:WSManFault></s:Detail></s:Fault>'
	);
}
