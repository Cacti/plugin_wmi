<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The native WinRM transport used on Linux Cacti servers: NTLMv2 against the
 * MS-NLMP test vectors, request validation, the Kerberos login plumbing, and
 * real HTTPS exchanges with the stand-in WinRM listener.
 */

require_once __DIR__ . '/../../includes/linux_wmi.php';
require_once __DIR__ . '/../support/fake_winrm.php';

/**
 * An HTTP client that answers from a queue and records what it was sent.
 */
final class Wmi_Test_Winrm_Client implements Winrm_Http_Client {
	/** @var array<int, array{url: string, headers: array<int, string>, body: string}> */
	public array $sent = [];

	/** @param array<int, array<string, mixed>> $responses */
	public function __construct(private array $responses = []) {
	}

	public function post(string $url, array $headers, string $body, int $timeout): array {
		$this->sent[] = ['url' => $url, 'headers' => $headers, 'body' => $body];

		return array_shift($this->responses) + ['status' => 200, 'auth' => [], 'body' => '', 'error' => '', 'errno' => 0, 'too_large' => false, 'peer_cert' => null];
	}

	public function close(): void {
	}
}

function wmi_winrm_request(array $overrides = []): Wmi_Request {
	$values = $overrides + [
		'hostname' => '127.0.0.1', 'username' => 'FAKE\\svc', 'password' => 'S3cr3t!', 'namespace' => 'root\\\\CIMV2',
		'query' => 'SELECT Name,State FROM Win32_Service', 'separator' => '|+|', 'ssl' => true, 'port' => null,
		'auth' => 'Basic', 'counter' => false,
	];

	return new Wmi_Request($values['hostname'], $values['username'], $values['password'], $values['namespace'], $values['query'], $values['separator'], $values['ssl'], $values['port'], $values['auth'], $values['counter']);
}

function wmi_winrm_envelope(string $body, bool $declaration = true): string {
	return ($declaration ? '<?xml version="1.0" encoding="UTF-8"?>' : '') .
		'<s:Envelope xmlns:s="http://www.w3.org/2003/05/soap-envelope" xmlns:n="http://schemas.xmlsoap.org/ws/2004/09/enumeration" xmlns:w="http://schemas.dmtf.org/wbem/wsman/1/wsman.xsd"><s:Body>' . $body . '</s:Body></s:Envelope>';
}

function wmi_winrm_empty_response(): array {
	return ['body' => '<s:Envelope xmlns:s="http://www.w3.org/2003/05/soap-envelope" xmlns:n="http://schemas.xmlsoap.org/ws/2004/09/enumeration" xmlns:w="http://schemas.dmtf.org/wbem/wsman/1/wsman.xsd"><s:Body><n:EnumerateResponse><w:Items/><w:EndOfSequence/></n:EnumerateResponse></s:Body></s:Envelope>'];
}

describe('NTLMv2 messages', function () {
	it('matches the MS-NLMP NTLMv2 test vectors', function () {
		$ntowf  = Winrm_Ntlm::ntowf_v2('User', 'Domain', 'Password');
		$server = hex2bin('0123456789abcdef');
		$client = str_repeat("\xaa", 8);
		$info   = hex2bin('02000c0044006f006d00610069006e0001000c0053006500720076006500720000000000');

		expect(bin2hex($ntowf))->toBe('0c868a403bfd7a93a3001ef22ef02e3f');
		expect(bin2hex(Winrm_Ntlm::lm_response($ntowf, $server, $client)))->toBe('86c35097ac9cec102554764a57cccc19aaaaaaaaaaaaaaaa');
		expect(bin2hex(substr(Winrm_Ntlm::nt_response($ntowf, $server, $client, str_repeat("\0", 8), $info), 0, 16)))->toBe('68cd0ab851e51c96aabc927bebef6a1c');
	});

	it('splits DOMAIN\\user, DOMAIN/user and keeps a UPN whole', function (string $account, array $expected) {
		expect(Winrm_Ntlm::split_user($account))->toBe($expected);
	})->with([
		'backslash' => ['CORP\\svc', ['svc', 'CORP']],
		'slash'     => ['CORP/svc', ['svc', 'CORP']],
		'upn'       => ['svc@corp.example.com', ['svc@corp.example.com', '']],
		'local'     => ['svc', ['svc', '']],
	]);

	it('rejects challenge messages that are short, of another type or point outside the message', function (string $message) {
		expect(Winrm_Ntlm::parse_challenge($message))->toBeNull();
	})->with([
		'short'     => "NTLMSSP\0" . pack('V', 2),
		'type one'  => Winrm_Ntlm::negotiate_message() . str_repeat("\0", 16),
		'overflow'  => "NTLMSSP\0" . pack('V', 2) . str_repeat("\0", 28) . pack('vvV', 100, 100, 40) . str_repeat("\0", 8),
	]);
	it('sends an LMv2 response and its own timestamp when the server sends none', function () {
		$utf16     = fn (string $s): string => mb_convert_encoding($s, 'UTF-16LE', 'UTF-8');
		$info      = pack('vv', 2, 12) . $utf16('Domain') . pack('vv', 6, 4) . pack('V', 0x3) . pack('vv', 0, 0);
		$server    = hex2bin('0123456789abcdef');
		$client    = str_repeat("\xaa", 8);
		$before    = (int) ((microtime(true) + 11644473600) * 10000000);
		$message   = Winrm_Ntlm::authenticate_message(['flags' => Winrm_Ntlm::CLIENT_FLAGS, 'challenge' => $server, 'target_info' => $info], 'Domain\\User', 'Password', null, $client);
		$field     = function (int $offset) use ($message): string {
			['len' => $len, 'off' => $off] = unpack('vlen/vmax/Voff', $message, $offset);

			return substr($message, $off, $len);
		};
		$timestamp = unpack('P', substr($field(20), 24, 8))[1];

		expect(bin2hex($field(12)))->toBe('86c35097ac9cec102554764a57cccc19aaaaaaaaaaaaaaaa');
		expect($timestamp)->toBeGreaterThanOrEqual($before);
		expect($timestamp - $before)->toBeLessThan(600000000);
		expect(mb_convert_encoding($field(28), 'UTF-8', 'UTF-16LE'))->toBe('Domain');
		expect(mb_convert_encoding($field(36), 'UTF-8', 'UTF-16LE'))->toBe('User');

		// Without a server timestamp no MIC is sent, so its flag is cleared.
		expect(unpack('V', $message, 32)['1'])->toBe(64);
		expect(bin2hex(substr($field(20), 16 + 28 + 16, 8)))->toBe('0600040001000000');
	});

	it('hashes the certificate for the channel binding with its signature algorithm', function (string $digest, string $hash) {
		$key  = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'secp384r1']);
		$csr  = openssl_csr_new(['commonName' => 'cbt.test'], $key, ['digest_alg' => $digest]);
		$cert = openssl_csr_sign($csr, null, $key, 1, ['digest_alg' => $digest]);

		openssl_x509_export($cert, $pem);
		preg_match('/-----BEGIN CERTIFICATE-----(.+?)-----END CERTIFICATE-----/s', $pem, $m);

		$application = 'tls-server-end-point:' . hash($hash, base64_decode(preg_replace('/\s+/', '', $m[1])), true);

		expect(Winrm_Ntlm::channel_binding_hash($pem))->toBe(md5(pack('V5', 0, 0, 0, 0, strlen($application)) . $application, true)); // NOSONAR: NTLM channel binding digest is MD5 by specification
	})->with([
		'sha256' => ['sha256', 'sha256'],
		'sha384' => ['sha384', 'sha384'],
		'sha512' => ['sha512', 'sha512'],
	]);

	it('sends no channel binding for text that is not a certificate', function (string $pem) {
		expect(Winrm_Ntlm::channel_binding_hash($pem))->toBeNull();
	})->with([
		'no markers'  => ['not a certificate'],
		'not base64'  => ["-----BEGIN CERTIFICATE-----\n!!!!\n-----END CERTIFICATE-----"],
	]);
});

describe('Winrm_Http_Transport request checks', function () {
	it('refuses a request before connecting when it cannot be sent safely', function (array $overrides, string $error) {
		$client    = new Wmi_Test_Winrm_Client();
		$transport = new Winrm_Http_Transport(10, 1024, '', fn () => $client);

		expect($transport->query(wmi_winrm_request($overrides)))->toBeFalse();
		expect($transport->error())->toContain($error);
		expect($client->sent)->toBe([]);
	})->with([
		'plain HTTP'          => [['ssl' => false], 'requires HTTPS'],
		'PDH counters'        => [['counter' => true, 'namespace' => 'PDH'], 'require a Windows Cacti server'],
		'port out of range'   => [['port' => 70000], 'Invalid WinRM port'],
		'unknown auth'        => [['auth' => 'CredSSP'], 'Invalid WinRM authentication method'],
		'empty query'         => [['query' => ' '], 'WMI Query is empty'],
		'URL path in host'    => [['hostname' => 'host/wsman?x='], 'must be an IPv4 or IPv6 address or a host name'],
		'credentials in host' => [['hostname' => 'user@host'], 'must be an IPv4 or IPv6 address or a host name'],
		'port in host'        => [['hostname' => 'host:80'], 'must be an IPv4 or IPv6 address or a host name'],
		'namespace traversal' => [['namespace' => 'root\\..\\x'], 'Invalid WMI namespace'],
		'namespace markup'    => [['namespace' => 'root/<x>'], 'Invalid WMI namespace'],
	]);

	it('builds the endpoint from the host and port, bracketing IPv6', function (array $overrides, string $url) {
		$client    = new Wmi_Test_Winrm_Client([wmi_winrm_empty_response()]);
		$transport = new Winrm_Http_Transport(10, 1048576, '', fn () => $client);

		expect($transport->query(wmi_winrm_request($overrides)))->toBe([]);
		expect($client->sent[0]['url'])->toBe($url);
	})->with([
		'default port' => [[], 'https://127.0.0.1:5986/wsman'],
		'custom port'  => [['port' => 443, 'hostname' => 'win.example.com'], 'https://win.example.com:443/wsman'],
		'ipv6'         => [['hostname' => '2001:db8::1'], 'https://[2001:db8::1]:5986/wsman'],
		'bracketed'    => [['hostname' => '[2001:db8::1]'], 'https://[2001:db8::1]:5986/wsman'],
	]);

	it('maps every stored namespace form to the WMI resource URI', function (string $namespace, string $path) {
		$client    = new Wmi_Test_Winrm_Client([wmi_winrm_empty_response()]);
		$transport = new Winrm_Http_Transport(10, 1048576, '', fn () => $client);

		$transport->query(wmi_winrm_request(['namespace' => $namespace]));

		expect($client->sent[0]['body'])->toContain('<w:ResourceURI s:mustUnderstand="true">http://schemas.microsoft.com/wbem/wsman/1/wmi/' . $path . '/*</w:ResourceURI>');
	})->with([
		'doubled backslashes' => ['root\\\\CIMV2', 'root/cimv2'],
		'single backslash'    => ['root\\CIMV2', 'root/cimv2'],
		'slashes'             => ['root/MSCluster', 'root/mscluster'],
		'empty'               => ['', 'root/cimv2'],
	]);

	it('escapes the WQL text inside the SOAP filter', function () {
		$client    = new Wmi_Test_Winrm_Client([wmi_winrm_empty_response()]);
		$transport = new Winrm_Http_Transport(10, 1048576, '', fn () => $client);

		$transport->query(wmi_winrm_request(['query' => "SELECT Name FROM Win32_Service WHERE Name = '<a&b>'"]));

		expect($client->sent[0]['body'])->toContain("WHERE Name = &apos;&lt;a&amp;b&gt;&apos;</w:Filter>");
	});

	it('refuses responses with a document type declaration', function () {
		$body      = '<?xml version="1.0"?><!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><s:Envelope xmlns:s="http://www.w3.org/2003/05/soap-envelope"><s:Body>&e;</s:Body></s:Envelope>';
		$client    = new Wmi_Test_Winrm_Client([['body' => $body]]);
		$transport = new Winrm_Http_Transport(10, 1048576, '', fn () => $client);

		expect($transport->query(wmi_winrm_request()))->toBeFalse();
		expect($transport->error())->toBe('ERROR: WinRM returned a response that is not valid SOAP');
	});

	it('reports connection, timeout and certificate failures in plain words', function (int $errno, string $error) {
		$client    = new Wmi_Test_Winrm_Client([['status' => 0, 'errno' => $errno, 'error' => 'detail']]);
		$transport = new Winrm_Http_Transport(10, 1048576, '', fn () => $client);

		expect($transport->query(wmi_winrm_request()))->toBeFalse();
		expect($transport->error())->toStartWith($error);
	})->with([
		'dns'         => [6, 'ERROR: Unable to resolve the WinRM host'],
		'refused'     => [7, 'ERROR: Unable to connect to WinRM over HTTPS'],
		'timeout'     => [28, 'ERROR: WinRM did not respond within 10 seconds'],
		'handshake'   => [35, 'ERROR: TLS handshake with WinRM failed'],
		'certificate' => [60, 'ERROR: The WinRM HTTPS certificate is not trusted'],
		'other'       => [56, 'ERROR: WinRM request failed: detail'],
	]);
	it('fails a reply that is not the expected enumeration step or stops before its end', function (array $responses, string $error) {
		$client    = new Wmi_Test_Winrm_Client($responses);
		$transport = new Winrm_Http_Transport(10, 1048576, '', fn () => $client);

		expect($transport->query(wmi_winrm_request()))->toBeFalse();
		expect($transport->error())->toBe($error);
	})->with([
		'other operation'      => [[['body' => wmi_winrm_envelope('<n:ReleaseResponse/>')]], 'ERROR: WinRM did not answer with a WS-Enumeration EnumerateResponse'],
		'no end and no context' => [[['body' => wmi_winrm_envelope('<n:EnumerateResponse><w:Items/></n:EnumerateResponse>')]], 'ERROR: WinRM stopped the enumeration before its end'],
		'pull answered wrongly' => [[
			['body' => wmi_winrm_envelope('<n:EnumerateResponse><n:EnumerationContext>c1</n:EnumerationContext><w:Items/></n:EnumerateResponse>')],
			['body' => wmi_winrm_envelope('<n:EnumerateResponse><w:Items/><w:EndOfSequence/></n:EnumerateResponse>')],
		], 'ERROR: WinRM did not answer with a WS-Enumeration PullResponse'],
	]);

	it('refuses a document type declaration hidden by a UTF-16 encoding', function () {
		$xml       = '<?xml version="1.0" encoding="UTF-16"?><!DOCTYPE s:Envelope [<!ELEMENT x ANY>]>' . wmi_winrm_envelope('<n:EnumerateResponse><w:Items/><w:EndOfSequence/></n:EnumerateResponse>', false);
		$client    = new Wmi_Test_Winrm_Client([['body' => "\xFF\xFE" . mb_convert_encoding($xml, 'UTF-16LE', 'UTF-8')]]);
		$transport = new Winrm_Http_Transport(10, 1048576, '', fn () => $client);

		expect($transport->query(wmi_winrm_request()))->toBeFalse();
		expect($transport->error())->toBe('ERROR: WinRM returned a response that is not valid SOAP');
	});

	it('gives up before sending when no time is left', function () {
		$client    = new Wmi_Test_Winrm_Client();
		$transport = new Winrm_Http_Transport(0, 1048576, '', fn () => $client);

		expect($transport->query(wmi_winrm_request()))->toBeFalse();
		expect($transport->error())->toBe('ERROR: WinRM did not finish within 0 seconds');
		expect($client->sent)->toBe([]);
	});

	it('stops when the replies together pass the size limit', function () {
		$client    = new Wmi_Test_Winrm_Client([['body' => str_repeat(' ', 200)]]);
		$transport = new Winrm_Http_Transport(10, 100, '', fn () => $client);

		expect($transport->query(wmi_winrm_request()))->toBeFalse();
		expect($transport->error())->toBe('ERROR: WMI response exceeded the 100 byte limit');
	});

	it('reports SOAP faults from the WMI message, the reason, or generically', function (int $status, ?string $detail, string $error) {
		$body      = $detail === null ? '' : '<s:Envelope xmlns:s="http://www.w3.org/2003/05/soap-envelope"><s:Body><s:Fault>' . $detail . '</s:Fault></s:Body></s:Envelope>';
		$client    = new Wmi_Test_Winrm_Client([['status' => $status, 'body' => $body]]);
		$transport = new Winrm_Http_Transport(10, 1048576, '', fn () => $client);

		expect($transport->query(wmi_winrm_request()))->toBeFalse();
		expect($transport->error())->toBe($error);
	})->with([
		'fault on 200'  => [200, '<s:Detail><f:WSManFault xmlns:f="x"><f:Message>Access  is
			denied</f:Message></f:WSManFault></s:Detail>', 'ERROR: WinRM fault: Access is denied'],
		'reason only'   => [500, '<s:Reason><s:Text>Bad request</s:Text></s:Reason>', 'ERROR: WinRM request failed (HTTP 500): WinRM fault: Bad request'],
		'empty fault'   => [500, '', 'ERROR: WinRM request failed (HTTP 500): WinRM fault: WinRM returned a SOAP fault'],
		'not soap'      => [503, null, 'ERROR: WinRM request failed (HTTP 503)'],
	]);

	it('skips the whitespace between property elements', function () {
		$body      = '<s:Envelope xmlns:s="http://www.w3.org/2003/05/soap-envelope" xmlns:n="http://schemas.xmlsoap.org/ws/2004/09/enumeration" xmlns:w="http://schemas.dmtf.org/wbem/wsman/1/wsman.xsd"><s:Body><n:EnumerateResponse><w:Items>
			<w:XmlFragment>
				<Name>Spooler</Name>
				<State>Running</State>
			</w:XmlFragment>
		</w:Items><w:EndOfSequence/></n:EnumerateResponse></s:Body></s:Envelope>';
		$client    = new Wmi_Test_Winrm_Client([['body' => $body]]);
		$transport = new Winrm_Http_Transport(10, 1048576, '', fn () => $client);

		expect($transport->query(wmi_winrm_request()))->toBe(['Win32_Service', 'Name|+|State', 'Spooler|+|Running']);
	});

	it('uses the reply when a host answers Negotiate without a challenge', function () {
		$client    = new Wmi_Test_Winrm_Client([wmi_winrm_empty_response()]);
		$transport = new Winrm_Http_Transport(10, 1048576, '', fn () => $client);

		expect($transport->query(wmi_winrm_request(['auth' => 'Negotiate'])))->toBe([]);
		expect($client->sent)->toHaveCount(1);
		expect($client->sent[0]['headers'][1])->toStartWith('Authorization: Negotiate TlRMTVNTUAAB');
	});

	it('stops after a 401 without a usable NTLM challenge', function () {
		$client    = new Wmi_Test_Winrm_Client([['status' => 401, 'auth' => ['Negotiate', 'Basic realm="x"']]]);
		$transport = new Winrm_Http_Transport(10, 1048576, '', fn () => $client);

		expect($transport->query(wmi_winrm_request(['auth' => 'Negotiate'])))->toBeFalse();
		expect($transport->error())->toStartWith('ERROR: WinRM authentication failed (HTTP 401) using Negotiate');
		expect($client->sent)->toHaveCount(1);
	});
});

describe('Kerberos', function () {
	it('derives the principal from the account name', function (string $account, string $principal) {
		expect(Winrm_Http_Transport::kerberos_principal($account))->toBe($principal);
	})->with([
		'upn'       => ['svc@corp.example.com', 'svc@CORP.EXAMPLE.COM'],
		'netbios'   => ['corp\\svc', 'svc@CORP'],
		'no domain' => ['svc', 'svc'],
	]);

	it('logs in with the account password into a private cache that GSS-API uses only for the query', function () {
		$seen      = [];
		$kinit     = function (string $principal, string $password, string $ccache) use (&$seen): ?string {
			$seen = ['principal' => $principal, 'password' => $password, 'ccache' => $ccache, 'dir_mode' => fileperms(dirname(substr($ccache, 5))) & 0777];
			file_put_contents(substr($ccache, 5), 'ticket');

			return null;
		};
		$client    = new Wmi_Test_Winrm_Client_Base([wmi_winrm_empty_response()]);
		$transport = new Winrm_Http_Transport(10, 1048576, '', function () use ($client) {
			return $client;
		}, $kinit);

		putenv('KRB5CCNAME=FILE:/tmp/original');

		try {
			expect($transport->query(wmi_winrm_request(['auth' => 'Kerberos', 'username' => 'svc@corp.example.com'])))->toBe([]);
		} finally {
			$after = getenv('KRB5CCNAME');
			putenv('KRB5CCNAME');
		}

		expect($seen['principal'])->toBe('svc@CORP.EXAMPLE.COM');
		expect($seen['password'])->toBe('S3cr3t!');
		expect($seen['dir_mode'])->toBe(0700);
		expect($client->ccache_during_post)->toBe($seen['ccache']);
		expect($after)->toBe('FILE:/tmp/original');
		expect(file_exists(dirname(substr($seen['ccache'], 5))))->toBeFalse();

		foreach ($client->sent[0]['headers'] as $header) {
			expect($header)->not->toStartWith('Authorization:');
		}
	});

	it('reports a failed login without connecting and removes the cache directory', function () {
		$dirs      = [];
		$client    = new Wmi_Test_Winrm_Client();
		$transport = new Winrm_Http_Transport(10, 1048576, '', fn () => $client, function (string $principal, string $password, string $ccache) use (&$dirs): ?string {
			$dirs[] = dirname(substr($ccache, 5));

			return 'Password incorrect while getting initial credentials';
		});

		expect($transport->query(wmi_winrm_request(['auth' => 'Kerberos'])))->toBeFalse();
		expect($transport->error())->toBe('ERROR: Kerberos login failed: Password incorrect while getting initial credentials');
		expect($client->sent)->toBe([]);
		expect(is_dir($dirs[0]))->toBeFalse();
	});

	it('refuses a Kerberos password kinit could not read safely, without running kinit', function (string $password) {
		$called    = false;
		$client    = new Wmi_Test_Winrm_Client();
		$transport = new Winrm_Http_Transport(10, 1048576, '', fn () => $client, function () use (&$called): ?string {
			$called = true;

			return null;
		});

		expect($transport->query(wmi_winrm_request(['auth' => 'Kerberos', 'password' => $password])))->toBeFalse();
		expect($transport->error())->toBe('ERROR: A Kerberos password must be one line of at most 1024 bytes');
		expect($called)->toBeFalse();
		expect($client->sent)->toBe([]);
	})->with([
		'too long'   => [str_repeat('p', 1025)],
		'line break' => ["first\nsecond"],
	]);

	it('reports a credential cache directory it cannot create', function () {
		$client    = new Wmi_Test_Winrm_Client();
		$transport = new Winrm_Http_Transport(10, 1048576, '', fn () => $client, fn () => null, '/nonexistent-wmi-test-dir');

		expect($transport->query(wmi_winrm_request(['auth' => 'Kerberos'])))->toBeFalse();
		expect($transport->error())->toBe('ERROR: Unable to create a private Kerberos credential cache directory');
		expect($client->sent)->toBe([]);
	});

	it('runs kinit from PATH with the password on standard input only', function (string $script, int $timeout, ?string $error) {
		$bin  = sys_get_temp_dir() . '/wmi-kinit-' . bin2hex(random_bytes(6));
		$path = getenv('PATH');

		mkdir($bin, 0700);

		if ($script !== '') {
			file_put_contents($bin . '/kinit', "#!/bin/sh\n" . $script);
			chmod($bin . '/kinit', 0700);
		}

		putenv('PATH=' . $bin . ($script === '' ? '' : ':/usr/bin:/bin'));

		$client    = new Wmi_Test_Winrm_Client_Base([wmi_winrm_empty_response()]);
		$transport = new Winrm_Http_Transport($timeout, 1048576, '', fn () => $client);

		try {
			$result = $transport->query(wmi_winrm_request(['auth' => 'Kerberos', 'username' => 'CORP\\svc']));
		} finally {
			putenv('PATH=' . $path);
		}

		$args = is_file($bin . '/args') ? file($bin . '/args', FILE_IGNORE_NEW_LINES) : [];

		foreach (glob($bin . '/*') ?: [] as $file) {
			unlink($file);
		}

		rmdir($bin);

		if ($error === null) {
			expect($result)->toBe([]);
			expect($args[0])->toBe('-c');
			expect($args[1])->toStartWith('FILE:');
			expect($args[2])->toBe('--');
			expect($args[3])->toBe('svc@CORP');
			expect(implode(' ', $args))->not->toContain('S3cr3t!');
			expect($client->ccache_during_post)->toBe($args[1]);
		} else {
			expect($result)->toBeFalse();
			expect($transport->error())->toBe('ERROR: Kerberos login failed: ' . $error);
			expect($client->sent)->toBe([]);
		}
	})->with([
		'ticket issued'   => [<<<'SH'
			D="$(dirname "$0")"
			printf '%s\n' "$@" > "$D/args"
			read -r P
			[ "$P" = 'S3cr3t!' ] || exit 9
			printf ticket > "${2#FILE:}"

			SH, 10, null],
		'wrong password'  => ["cat > /dev/null\necho 'kinit: Password incorrect while getting initial credentials' >&2\nexit 1\n", 10, 'kinit: Password incorrect while getting initial credentials'],
		'silent failure'  => ["cat > /dev/null\nexit 3\n", 10, 'kinit exited with status 3'],
		'hangs'           => ["sleep 5\n", 1, 'kinit did not finish'],
		'not installed'   => ['', 10, 'kinit was not found; install the Kerberos client tools (krb5-workstation or krb5-user)'],
	]);
});

/**
 * A recording client that also notes the Kerberos cache in effect while it
 * sends, for the Kerberos test above.
 */
class Wmi_Test_Winrm_Client_Base implements Winrm_Http_Client {
	public array $sent = [];
	public string|false $ccache_during_post = false;

	public function __construct(private array $responses = []) {
	}

	public function post(string $url, array $headers, string $body, int $timeout): array {
		$this->sent[]             = ['url' => $url, 'headers' => $headers, 'body' => $body];
		$this->ccache_during_post = getenv('KRB5CCNAME');

		return array_shift($this->responses) + ['status' => 200, 'auth' => [], 'body' => '', 'error' => '', 'errno' => 0, 'too_large' => false, 'peer_cert' => null];
	}

	public function close(): void {
	}
}

describe('Winrm_Http_Transport over HTTPS', function () {
	beforeEach(function () {
		$this->server = null;
	});

	afterEach(function () {
		if ($this->server !== null) {
			wmi_fake_winrm_stop($this->server);
		}
	});

	it('authenticates with NTLMv2 and the TLS channel binding, then pages through the results', function () {
		$this->server = wmi_fake_winrm_start('ntlm', 'FAKE\\svc', 'S3cr3t!');

		wmi_fake_winrm_answers($this->server['dir'], [], [
			'class'  => 'Win32_Service',
			'header' => ['Name', 'State'],
			'rows'   => [['A', 'Running'], ['B', null], ['C|+|x', ['a', 'b']], ['D', "multi\nline"], ['E', 'Stopped']],
			'page'   => 2,
		]);

		$transport = new Winrm_Http_Transport(20, 1048576, $this->server['ca']);

		expect($transport->query(wmi_winrm_request(['auth' => 'Negotiate', 'port' => $this->server['port']])))->toBe([
			'Win32_Service', 'Name|+|State', 'A|+|Running', 'B|+|', 'C x|+|a,b', 'D|+|multi line', 'E|+|Stopped',
		]);
		expect($transport->error())->toBeNull();

		$calls = wmi_fake_winrm_calls($this->server['dir']);

		expect($calls[0])->toMatchArray(['event' => 'ntlm', 'ok' => true, 'cbt' => 'match', 'mic' => 'valid']);
		expect(array_column(array_filter($calls, fn ($c) => $c['event'] === 'soap'), 'action'))->toBe(['Enumerate', 'Pull', 'Pull']);
		expect(count(array_filter($calls, fn ($c) => $c['event'] === 'ntlm')))->toBe(1);
	});

	it('names the class from the instance element of a SELECT * result', function () {
		$this->server = wmi_fake_winrm_start('basic', 'svc', 'pw');

		wmi_fake_winrm_answers($this->server['dir'], [], ['class' => 'Win32_OperatingSystem', 'header' => ['Caption'], 'rows' => [['Windows']], 'fragment' => false]);

		$transport = new Winrm_Http_Transport(20, 1048576, $this->server['ca']);

		expect($transport->query(wmi_winrm_request(['username' => 'svc', 'password' => 'pw', 'port' => $this->server['port'], 'query' => 'SELECT * FROM Win32_OperatingSystem'])))
			->toBe(['Win32_OperatingSystem', 'Caption', 'Windows']);
	});

	it('reports rejected credentials for each authentication method', function (string $mode, string $auth) {
		$this->server = wmi_fake_winrm_start($mode, 'FAKE\\svc', 'S3cr3t!');

		$transport = new Winrm_Http_Transport(20, 1048576, $this->server['ca']);

		expect($transport->query(wmi_winrm_request(['auth' => $auth, 'password' => 'wrong', 'port' => $this->server['port']])))->toBeFalse();
		expect($transport->error())->toStartWith('ERROR: WinRM authentication failed (HTTP 401) using ' . $auth);
	})->with([
		'basic'     => ['basic', 'Basic'],
		'negotiate' => ['ntlm', 'Negotiate'],
	]);

	it('refuses a certificate the Cacti server does not trust', function () {
		$this->server = wmi_fake_winrm_start('basic', 'FAKE\\svc', 'S3cr3t!');

		$transport = new Winrm_Http_Transport(20, 1048576);

		expect($transport->query(wmi_winrm_request(['port' => $this->server['port']])))->toBeFalse();
		expect($transport->error())->toStartWith('ERROR: The WinRM HTTPS certificate is not trusted');
		expect(array_column(wmi_fake_winrm_calls($this->server['dir']), 'event'))->not->toContain('soap');
	});

	it('returns the WMI fault text, an empty result, and stops at the size limit', function () {
		$this->server = wmi_fake_winrm_start('basic', 'FAKE\\svc', 'S3cr3t!');

		wmi_fake_winrm_answers($this->server['dir'], [
			['match' => 'Win32_Nope', 'fault' => 'Invalid class'],
			['match' => 'Win32_Big', 'class' => 'Win32_Big', 'header' => ['Name'], 'rows' => array_fill(0, 200, [str_repeat('x', 100)])],
		]);

		$transport = new Winrm_Http_Transport(20, 4096, $this->server['ca']);
		$request   = fn (string $query) => wmi_winrm_request(['port' => $this->server['port'], 'query' => $query]);

		expect($transport->query($request('SELECT Name FROM Win32_Nope')))->toBeFalse();
		expect($transport->error())->toBe('ERROR: WinRM request failed (HTTP 500): WinRM fault: Invalid class');

		expect($transport->query($request('SELECT Name FROM Win32_Service')))->toBe([]);
		expect($transport->error())->toBeNull();

		expect($transport->query($request('SELECT Name FROM Win32_Big')))->toBeFalse();
		expect($transport->error())->toBe('ERROR: WMI response exceeded the 4096 byte limit');
	});

	it('reports a connection that never completes as a connection failure', function () {
		$transport = new Winrm_Http_Transport(1, 1048576);

		// 192.0.2.0/24 is TEST-NET-1: never routed, so the connect stalls or fails.
		expect($transport->query(wmi_winrm_request(['hostname' => '192.0.2.1'])))->toBeFalse();
		expect($transport->error())->toStartWith('ERROR: Unable to connect to WinRM over HTTPS');
	});

	it('stops waiting when the host does not answer in time', function () {
		$this->server = wmi_fake_winrm_start('basic', 'FAKE\\svc', 'S3cr3t!');

		wmi_fake_winrm_answers($this->server['dir'], [['match' => 'Win32_Service', 'delay' => 3, 'header' => [], 'rows' => []]]);

		$transport = new Winrm_Http_Transport(1, 1048576, $this->server['ca']);
		$started   = microtime(true);

		expect($transport->query(wmi_winrm_request(['port' => $this->server['port']])))->toBeFalse();
		expect($transport->error())->toBe('ERROR: WinRM did not respond within 1 seconds');
		expect(microtime(true) - $started)->toBeLessThan(2.5);
	});

	it('asks curl for SPNEGO with the private ticket cache when the account uses Kerberos', function () {
		$this->server = wmi_fake_winrm_start('ntlm', 'FAKE\\svc', 'S3cr3t!');

		$transport = new Winrm_Http_Transport(20, 1048576, $this->server['ca'], null, function (string $principal, string $password, string $ccache): ?string {
			file_put_contents(substr($ccache, 5), 'not a ticket');

			return null;
		});

		expect($transport->query(wmi_winrm_request(['auth' => 'Kerberos', 'port' => $this->server['port']])))->toBeFalse();
		expect($transport->error())->toEndWith('Kerberos also needs PHP curl with GSS-API support and the fully qualified host name');
		expect(array_column(wmi_fake_winrm_calls($this->server['dir']), 'event'))->not->toContain('soap');
	});

	it('collects through Linux_WMI with the account settings', function () {
		$this->server = wmi_fake_winrm_start('ntlm', 'FAKE\\svc', 'S3cr3t!');

		wmi_fake_winrm_answers($this->server['dir'], [], ['class' => 'Win32_Service', 'header' => ['Name', 'State'], 'rows' => [['Spooler', 'Running']]]);

		$wmi                       = new Linux_WMI('', new Winrm_Http_Transport(20, 1048576, $this->server['ca']));
		$wmi->hostname             = '127.0.0.1';
		$wmi->username             = 'FAKE\\svc';
		$wmi->password             = 'S3cr3t!';
		$wmi->querynspace          = 'root\\\\CIMV2';
		$wmi->command              = 'SELECT Name,State FROM Win32_Service';
		$wmi->winrm_ssl            = true;
		$wmi->winrm_port           = $this->server['port'];
		$wmi->winrm_authentication = 'Negotiate';

		expect($wmi->fetch())->not->toBeFalse();
		expect($wmi->fetch_class())->toBe('Win32_Service');
		expect($wmi->fetch_indexes())->toBe(['Name', 'State']);
		expect($wmi->fetch_data())->toBe([['Spooler', 'Running']]);
	});
});
