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
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * Native WS-Management (WinRM) client used by a Linux Cacti server to run WQL
 * queries against Windows hosts. It speaks the WS-Enumeration Enumerate and
 * Pull operations over HTTPS with PHP's curl extension, so no external client
 * runs, no shell is involved and credentials never leave this process except
 * in the HTTP Authorization header of the TLS session (or, for Kerberos, on
 * kinit's standard input).
 */

/**
 * The HTTP side of the WinRM transport. One instance holds one connection so a
 * connection-oriented NTLM handshake stays on the same TLS session.
 */
interface Winrm_Http_Client {
	/**
	 * @param array<int, string> $headers
	 *
	 * @return array{status: int, auth: array<int, string>, body: string, error: string, errno: int, too_large: bool, peer_cert: ?string}
	 */
	public function post(string $url, array $headers, string $body, int $timeout): array;

	public function close(): void;
}

/**
 * Default HTTP client: libcurl, HTTPS only, peer certificate and host name
 * always verified, no proxy, no redirects, response size bounded.
 */
final class Winrm_Curl_Client implements Winrm_Http_Client {
	private ?CurlHandle $handle = null;
	private ?string $peer_cert  = null;

	public function __construct(
		private readonly int $max_bytes,
		private readonly string $ca_file = '',
		private readonly bool $kerberos = false
	) {
	}

	public function post(string $url, array $headers, string $body, int $timeout): array {
		if ($this->handle === null) {
			$this->handle = curl_init();
		}

		$received  = '';
		$auth      = [];
		$too_large = false;
		$limit     = $this->max_bytes;

		$options = [
			CURLOPT_URL            => $url,
			CURLOPT_POST           => true,
			CURLOPT_POSTFIELDS     => $body,
			CURLOPT_HTTPHEADER     => array_merge($headers, ['Expect:']),
			CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_PROXY          => '',
			CURLOPT_SSL_VERIFYPEER => true,
			CURLOPT_SSL_VERIFYHOST => 2,
			CURLOPT_CERTINFO       => true,
			CURLOPT_CONNECTTIMEOUT => max(1, min(30, $timeout)),
			CURLOPT_TIMEOUT        => max(1, $timeout),
			CURLOPT_HEADERFUNCTION => function ($handle, string $line) use (&$auth): int {
				if (preg_match('#^HTTP/\S+\s+\d+#', $line)) {
					$auth = [];
				} elseif (stripos($line, 'WWW-Authenticate:') === 0) {
					$auth[] = trim(substr($line, 17));
				}

				return strlen($line);
			},
			CURLOPT_WRITEFUNCTION  => function ($handle, string $chunk) use (&$received, &$too_large, $limit): int {
				if (strlen($received) + strlen($chunk) > $limit) {
					$too_large = true;

					return 0;
				}

				$received .= $chunk;

				return strlen($chunk);
			},
		];

		if ($this->ca_file !== '') {
			$options[CURLOPT_CAINFO] = $this->ca_file;
		}

		if ($this->kerberos) {
			$options[CURLOPT_HTTPAUTH] = CURLAUTH_NEGOTIATE;
			$options[CURLOPT_USERPWD]  = ':';
		}

		curl_setopt_array($this->handle, $options);
		curl_exec($this->handle);

		$errno = curl_errno($this->handle);

		// A timeout before the TCP connection completed is a connection failure.
		$errno = $errno === 28 && curl_getinfo($this->handle, CURLINFO_CONNECT_TIME) == 0.0 ? 7 : $errno;

		if ($this->peer_cert === null) {
			$info = curl_getinfo($this->handle, CURLINFO_CERTINFO);

			if (is_array($info) && isset($info[0]['Cert']) && is_string($info[0]['Cert'])) {
				$this->peer_cert = $info[0]['Cert'];
			}
		}

		return [
			'status'    => (int) curl_getinfo($this->handle, CURLINFO_RESPONSE_CODE),
			'auth'      => $auth,
			'body'      => $received,
			'error'     => $errno !== 0 ? curl_error($this->handle) : '',
			'errno'     => $too_large ? 0 : $errno,
			'too_large' => $too_large,
			'peer_cert' => $this->peer_cert,
		];
	}

	public function close(): void {
		$this->handle    = null;
		$this->peer_cert = null;
	}
}

/**
 * NTLMv2 (MS-NLMP) messages for HTTP Negotiate authentication. Only the
 * authentication exchange is implemented; WinRM over HTTPS does not need NTLM
 * message signing or sealing, so no key is exchanged. The session base key is
 * derived only to compute the message integrity code (MIC).
 */
final class Winrm_Ntlm {
	private const NEGOTIATE_UNICODE        = 0x00000001;
	private const NEGOTIATE_OEM            = 0x00000002;
	private const REQUEST_TARGET           = 0x00000004;
	private const NEGOTIATE_NTLM           = 0x00000200;
	private const NEGOTIATE_ALWAYS_SIGN    = 0x00008000;
	private const NEGOTIATE_EXTENDED_SEC   = 0x00080000;
	private const NEGOTIATE_TARGET_INFO    = 0x00800000;
	private const NEGOTIATE_128            = 0x20000000;
	private const NEGOTIATE_56             = 0x80000000;

	public const CLIENT_FLAGS = self::NEGOTIATE_UNICODE | self::NEGOTIATE_OEM | self::REQUEST_TARGET |
		self::NEGOTIATE_NTLM | self::NEGOTIATE_ALWAYS_SIGN | self::NEGOTIATE_EXTENDED_SEC |
		self::NEGOTIATE_TARGET_INFO | self::NEGOTIATE_128 | self::NEGOTIATE_56;

	private const AV_EOL              = 0x0000;
	private const AV_FLAGS            = 0x0006;
	private const AV_TIMESTAMP        = 0x0007;
	private const AV_CHANNEL_BINDINGS = 0x000A;

	/** The NEGOTIATE_MESSAGE (type 1). */
	public static function negotiate_message(): string {
		return "NTLMSSP\0" . pack('V', 1) . pack('V', self::CLIENT_FLAGS) . str_repeat("\0", 16);
	}

	/**
	 * Parse a CHALLENGE_MESSAGE (type 2).
	 *
	 * @return array{flags: int, challenge: string, target_info: string, message: string}|null
	 */
	public static function parse_challenge(string $message): ?array {
		if (strlen($message) < 48 || substr($message, 0, 8) !== "NTLMSSP\0" || unpack('V', $message, 8)[1] !== 2) {
			return null;
		}

		$flags = unpack('V', $message, 20)[1];
		$info  = unpack('vlen/vmax/Voffset', $message, 40);

		if ($info['offset'] + $info['len'] > strlen($message)) {
			return null;
		}

		return [
			'flags'       => $flags,
			'challenge'   => substr($message, 24, 8),
			'target_info' => (string) substr($message, $info['offset'], $info['len']),
			'message'     => $message,
		];
	}

	/**
	 * Split an account name into the NTLM user and domain. DOMAIN\user and
	 * DOMAIN/user carry a domain; a UPN (user@domain) goes whole as the user.
	 *
	 * @return array{0: string, 1: string} user, domain
	 */
	public static function split_user(string $account): array {
		if (preg_match('#^([^\\\\/@]+)[\\\\/](.+)$#', $account, $match)) {
			return [$match[2], $match[1]];
		}

		return [$account, ''];
	}

	public static function ntowf_v2(string $user, string $domain, string $password): string {
		$nt_hash = hash('md4', self::utf16($password), true); // NOSONAR: MS-NLMP defines the NT hash as MD4 of the password; protocol input, not storage

		return hash_hmac('md5', self::utf16(mb_strtoupper($user, 'UTF-8') . $domain), $nt_hash, true);
	}

	/**
	 * The NTLMv2 response: NTProofStr followed by the client blob.
	 */
	public static function nt_response(string $ntowf, string $server_challenge, string $client_challenge, string $timestamp, string $target_info): string {
		$blob = "\x01\x01" . str_repeat("\0", 6) . $timestamp . $client_challenge . str_repeat("\0", 4) . $target_info . str_repeat("\0", 4);

		return hash_hmac('md5', $server_challenge . $blob, $ntowf, true) . $blob;
	}

	public static function lm_response(string $ntowf, string $server_challenge, string $client_challenge): string {
		return hash_hmac('md5', $server_challenge . $client_challenge, $ntowf, true) . $client_challenge;
	}

	/**
	 * The MD5 of the gss_channel_bindings_struct for the TLS server
	 * certificate (RFC 5929 tls-server-end-point), for Extended Protection.
	 */
	public static function channel_binding_hash(string $pem): ?string {
		if (!preg_match('/-----BEGIN CERTIFICATE-----(.+?)-----END CERTIFICATE-----/s', $pem, $match)) {
			return null;
		}

		$der = base64_decode(preg_replace('/\s+/', '', $match[1]), true);

		if ($der === false || $der === '') {
			return null;
		}

		$algorithm = 'sha256';
		$parsed    = function_exists('openssl_x509_parse') ? openssl_x509_parse($pem) : false;
		$signature = is_array($parsed) ? strtoupper((string) ($parsed['signatureTypeSN'] ?? '')) : '';

		if (str_contains($signature, 'SHA384')) {
			$algorithm = 'sha384';
		} elseif (str_contains($signature, 'SHA512')) {
			$algorithm = 'sha512';
		}

		$application = 'tls-server-end-point:' . hash($algorithm, $der, true);

		return md5(pack('V5', 0, 0, 0, 0, strlen($application)) . $application, true); // NOSONAR: the NTLM channel binding token is the MD5 of gss_channel_bindings_struct by specification
	}

	/**
	 * Build the AUTHENTICATE_MESSAGE (type 3). When the server sends a
	 * timestamp the message carries a MIC over all three messages, flagged in
	 * MsvAvFlags, as MS-NLMP requires of clients in that case.
	 *
	 * @param array{flags: int, challenge: string, target_info: string, message?: string} $challenge
	 */
	public static function authenticate_message(array $challenge, string $account, string $password, ?string $channel_binding = null, ?string $client_challenge = null, ?string $timestamp = null): string {
		[$user, $domain] = self::split_user($account);

		$client_challenge ??= random_bytes(8);
		$pairs              = self::av_pairs($challenge['target_info']);
		$has_timestamp      = isset($pairs[self::AV_TIMESTAMP]);
		$timestamp        ??= $has_timestamp ? $pairs[self::AV_TIMESTAMP] : self::filetime();

		if ($channel_binding !== null) {
			$pairs[self::AV_CHANNEL_BINDINGS] = $channel_binding;
		}

		// Bit 0x2 announces a MIC; claim it only when one is sent.
		$av_flags = isset($pairs[self::AV_FLAGS]) ? unpack('V', str_pad($pairs[self::AV_FLAGS], 4, "\0"))[1] : 0;
		$av_flags = $has_timestamp ? $av_flags | 0x2 : $av_flags & ~0x2;

		if ($has_timestamp || isset($pairs[self::AV_FLAGS])) {
			$pairs[self::AV_FLAGS] = pack('V', $av_flags);
		}

		$target_info = '';

		foreach ($pairs as $id => $value) {
			$target_info .= pack('vv', $id, strlen($value)) . $value;
		}

		$target_info .= pack('vv', self::AV_EOL, 0);

		$ntowf = self::ntowf_v2($user, $domain, $password);
		$nt    = self::nt_response($ntowf, $challenge['challenge'], $client_challenge, $timestamp, $target_info);

		// With a server timestamp the client sends an all-zero LM response.
		$lm = $has_timestamp ? str_repeat("\0", 24) : self::lm_response($ntowf, $challenge['challenge'], $client_challenge);

		$flags   = ($challenge['flags'] & self::CLIENT_FLAGS) | self::NEGOTIATE_UNICODE | self::NEGOTIATE_NTLM;
		$flags  &= ~self::NEGOTIATE_OEM;
		$fields  = [self::utf16($domain), self::utf16($user), '', $lm, $nt, ''];
		$offset  = $has_timestamp ? 88 : 64;
		$headers = [];
		$payload = '';

		foreach ($fields as $field) {
			$headers[] = pack('vvV', strlen($field), strlen($field), $offset);
			$payload  .= $field;
			$offset   += strlen($field);
		}

		// Field order on the wire: LM, NT, domain, user, workstation, session key;
		// with a MIC, an (empty) version and the MIC follow the flags.
		$message = "NTLMSSP\0" . pack('V', 3) .
			$headers[3] . $headers[4] . $headers[0] . $headers[1] . $headers[2] . $headers[5] .
			pack('V', $flags) . ($has_timestamp ? str_repeat("\0", 24) : '') . $payload;

		if ($has_timestamp) {
			$session_key = hash_hmac('md5', substr($nt, 0, 16), $ntowf, true);
			$mic         = hash_hmac('md5', self::negotiate_message() . ($challenge['message'] ?? '') . $message, $session_key, true);
			$message     = substr_replace($message, $mic, 72, 16);
		}

		return $message;
	}

	/**
	 * @return array<int, string> AV pairs by id, without the terminator.
	 */
	private static function av_pairs(string $info): array {
		$pairs  = [];
		$offset = 0;

		while ($offset + 4 <= strlen($info)) {
			['id' => $id, 'len' => $len] = unpack('vid/vlen', $info, $offset);

			if ($id === self::AV_EOL || $offset + 4 + $len > strlen($info)) {
				break;
			}

			$pairs[$id] = substr($info, $offset + 4, $len);
			$offset    += 4 + $len;
		}

		return $pairs;
	}

	private static function filetime(): string {
		$ticks = (int) ((microtime(true) + 11644473600) * 10000000);

		return pack('P', $ticks);
	}

	private static function utf16(string $value): string {
		return mb_convert_encoding($value, 'UTF-16LE', 'UTF-8');
	}
}

/**
 * WinRM transport for a Linux Cacti server: WQL over WS-Management/HTTPS.
 *
 * Authentication:
 * - Basic: HTTP Basic inside TLS (local accounts with Basic enabled).
 * - Negotiate: NTLMv2 in an HTTP Negotiate header, with TLS channel binding.
 * - Kerberos: kinit obtains a ticket for the account into a private cache,
 *   then libcurl's GSS-API SPNEGO authenticates to HTTP/<host>.
 */
final class Winrm_Http_Transport implements Wmi_Transport {
	private const DEFAULT_HTTPS_PORT = 5986;
	private const PAGE_SIZE          = 250;
	private const MAX_ENVELOPE       = 512000;

	private const NS_SOAP = 'http://www.w3.org/2003/05/soap-envelope';
	private const NS_ADDR = 'http://schemas.xmlsoap.org/ws/2004/08/addressing';
	private const NS_ENUM = 'http://schemas.xmlsoap.org/ws/2004/09/enumeration';
	private const NS_WSMAN = 'http://schemas.dmtf.org/wbem/wsman/1/wsman.xsd'; // NOSONAR: XML namespace name, never fetched
	private const NS_XSI  = 'http://www.w3.org/2001/XMLSchema-instance';

	private const ACTION_ENUMERATE = 'http://schemas.xmlsoap.org/ws/2004/09/enumeration/Enumerate';
	private const ACTION_PULL      = 'http://schemas.xmlsoap.org/ws/2004/09/enumeration/Pull';
	private const DIALECT_WQL      = 'http://schemas.microsoft.com/wbem/wsman/1/WQL';
	private const RESOURCE_BASE    = 'http://schemas.microsoft.com/wbem/wsman/1/wmi/';

	private ?string $error = null;

	/** @var callable(Wmi_Request): Winrm_Http_Client */
	private $client_factory;

	/** @var callable(string, string, string, int): ?string */
	private $kinit;

	private ?Winrm_Http_Client $client = null;
	private bool $ntlm_authenticated   = false;
	private float $deadline            = 0.0;
	private int $received              = 0;

	/**
	 * @param callable|null $client_factory Builds the HTTP client for a request (test seam).
	 * @param callable|null $kinit          Obtains a Kerberos ticket: (principal, password, ccache, timeout) => error|null.
	 * @param string|null   $temp_dir       Parent of the private Kerberos credential cache; the system temporary directory when null.
	 */
	public function __construct(
		private readonly int $timeout = 120,
		private readonly int $max_output_bytes = 16777216,
		private readonly string $ca_file = '',
		?callable $client_factory = null,
		?callable $kinit = null,
		private readonly ?string $temp_dir = null
	) {
		$this->client_factory = $client_factory ?? fn (Wmi_Request $request): Winrm_Http_Client => new Winrm_Curl_Client(
			$this->max_output_bytes,
			$this->ca_file,
			$request->authentication === 'Kerberos'
		);

		$this->kinit = $kinit ?? self::default_kinit(...);
	}

	public function query(Wmi_Request $request): array|false {
		$this->error              = null;
		$this->ntlm_authenticated = false;
		$this->received           = 0;
		$this->deadline           = microtime(true) + $this->timeout;

		$url = $this->validate($request);

		if ($url === null) {
			return false;
		}

		$namespace = $this->namespace_path($request->namespace);

		if ($namespace === null) {
			$this->error = 'ERROR: Invalid WMI namespace';

			return false;
		}

		$kerberos = null;

		if ($request->authentication === 'Kerberos') {
			$kerberos = $this->kerberos_login($request);

			if ($kerberos === null) {
				return false;
			}
		}

		$this->client = ($this->client_factory)($request);

		try {
			return $this->enumerate($request, $url, self::RESOURCE_BASE . $namespace . '/*');
		} finally {
			$this->client->close();
			$this->client = null;

			if ($kerberos !== null) {
				$this->kerberos_logout($kerberos);
			}
		}
	}

	public function error(): ?string {
		return $this->error;
	}

	/**
	 * The WinRM endpoint URL, or null with $error set.
	 */
	private function validate(Wmi_Request $request): ?string {
		if ($request->counter_mode) {
			$this->error = 'ERROR: PDH performance counter queries require a Windows Cacti server; query the Win32_PerfFormattedData classes with WQL instead';

			return null;
		}

		if (!$request->use_ssl) {
			$this->error = 'ERROR: WinRM from a Linux Cacti server requires HTTPS; enable HTTPS for this account or in Settings > Misc';

			return null;
		}

		if ($request->port !== null && ($request->port < 1 || $request->port > 65535)) {
			$this->error = 'ERROR: Invalid WinRM port';

			return null;
		}

		if (!in_array($request->authentication, ['Negotiate', 'Kerberos', 'Basic'], true)) {
			$this->error = 'ERROR: Invalid WinRM authentication method';

			return null;
		}

		if (trim($request->query) === '') {
			$this->error = 'ERROR: WMI Query is empty';

			return null;
		}

		// Stored device hostnames may carry an IPv6 literal in URL brackets.
		$host = preg_replace('/^\[([0-9A-Fa-f:.]+)\]$/', '$1', trim($request->hostname));

		if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
			$host = '[' . $host . ']';
		} elseif (!preg_match('/^[A-Za-z0-9]([A-Za-z0-9-]{0,62})(\.[A-Za-z0-9]([A-Za-z0-9-]{0,62}))*\.?$/', $host) || strlen($host) > 253) {
			$this->error = 'ERROR: The host must be an IPv4 or IPv6 address or a host name';

			return null;
		}

		return 'https://' . $host . ':' . ($request->port ?? self::DEFAULT_HTTPS_PORT) . '/wsman';
	}

	/**
	 * Convert a stored namespace (root\\CIMV2, root\CIMV2 or root/cimv2) to the
	 * path form of a WMI resource URI. Empty means root/cimv2.
	 */
	private function namespace_path(string $namespace): ?string {
		$path = trim(preg_replace('#[\\\\/]+#', '/', trim($namespace)), '/');

		if ($path === '') {
			return 'root/cimv2';
		}

		return preg_match('#^[A-Za-z0-9_]+(/[A-Za-z0-9_]+)*$#', $path) ? strtolower($path) : null;
	}

	/**
	 * Run Enumerate, then Pull until the end of the sequence, and render the
	 * items as the class line, the header line and one line per instance.
	 *
	 * @return array<int, string>|false
	 */
	private function enumerate(Wmi_Request $request, string $url, string $resource_uri): array|false {
		$body = '<n:Enumerate><w:OptimizeEnumeration/><w:MaxElements>' . self::PAGE_SIZE . '</w:MaxElements>' .
			'<w:Filter Dialect="' . self::DIALECT_WQL . '">' . $this->xml($request->query) . '</w:Filter></n:Enumerate>';

		$items    = [];
		$context  = null;
		$expected = 'EnumerateResponse';
		$message  = $this->envelope($url, $resource_uri, self::ACTION_ENUMERATE, $body);

		while (true) {
			$document = $this->call($request, $url, $message);

			if ($document === null) {
				return false;
			}

			$xpath    = $this->xpath($document);
			$response = '/s:Envelope/s:Body/n:' . $expected;
			$found    = $xpath->query($response);

			// Only a complete enumeration may stand for the device's data: an empty
			// result clears the cache, so anything else is an error.
			if ($found === false || $found->length !== 1) {
				$this->error = 'ERROR: WinRM did not answer with a WS-Enumeration ' . $expected;

				return false;
			}

			foreach ($xpath->query($response . '/w:Items/* | ' . $response . '/n:Items/*') ?: [] as $item) {
				if ($item instanceof DOMElement) {
					$items[] = $item;
				}
			}

			$end      = $xpath->query($response . '/w:EndOfSequence | ' . $response . '/n:EndOfSequence');
			$context  = trim((string) $xpath->evaluate('string(' . $response . '/n:EnumerationContext)'));
			$expected = 'PullResponse';

			if ($end !== false && $end->length > 0) {
				break;
			}

			if ($context === '') {
				$this->error = 'ERROR: WinRM stopped the enumeration before its end';

				return false;
			}

			$message = $this->envelope(
				$url,
				$resource_uri,
				self::ACTION_PULL,
				'<n:Pull><n:EnumerationContext>' . $this->xml($context) . '</n:EnumerationContext><n:MaxElements>' . self::PAGE_SIZE . '</n:MaxElements></n:Pull>'
			);
		}

		return $this->render($items, $request);
	}

	/**
	 * @param array<int, DOMElement> $items
	 *
	 * @return array<int, string>
	 */
	private function render(array $items, Wmi_Request $request): array {
		if ($items === []) {
			return [];
		}

		$class   = null;
		$columns = [];
		$rows    = [];

		foreach ($items as $item) {
			if ($class === null && $item->localName !== 'XmlFragment') {
				$class = $item->localName;
			}

			$row = [];

			foreach ($item->childNodes as $property) {
				if (!$property instanceof DOMElement) {
					continue;
				}

				$name  = $property->localName;
				$value = $property->getAttributeNS(self::NS_XSI, 'nil') === 'true' ? '' : trim($property->textContent);

				$row[$name] = isset($row[$name]) ? $row[$name] . ',' . $value : $value;

				if (!in_array($name, $columns, true)) {
					$columns[] = $name;
				}
			}

			$rows[] = $row;
		}

		if ($class === null) {
			$class = preg_match('/\bFROM\s+([A-Za-z0-9_]+)/i', $request->query, $match) ? $match[1] : 'WMI';
		}

		$separator = $request->separator;
		$clean     = fn (string $value): string => str_replace([$separator, "\r", "\n"], ' ', $value);
		$lines     = [$class, implode($separator, array_map($clean, $columns))];

		foreach ($rows as $row) {
			$values = [];

			foreach ($columns as $column) {
				$values[] = $clean($row[$column] ?? '');
			}

			$lines[] = implode($separator, $values);
		}

		return $lines;
	}

	/**
	 * Send one SOAP message and return the parsed response, or null with
	 * $error set.
	 */
	private function call(Wmi_Request $request, string $url, string $message): ?DOMDocument {
		$response = $this->send($request, $url, $message);

		if ($response === null) {
			return null;
		}

		if ($response['too_large']) {
			$this->error = 'ERROR: WMI response exceeded the ' . $this->max_output_bytes . ' byte limit';

			return null;
		}

		if ($response['errno'] !== 0) {
			$this->error = $this->transport_error($response['errno'], $response['error']);

			return null;
		}

		$this->received += strlen($response['body']);

		if ($this->received > $this->max_output_bytes) {
			$this->error = 'ERROR: WMI response exceeded the ' . $this->max_output_bytes . ' byte limit';

			return null;
		}

		if ($response['status'] === 401) {
			$this->error = 'ERROR: WinRM authentication failed (HTTP 401) using ' . $request->authentication . '; check the account, the WinRM Auth service settings and that the account may use WinRM' .
				($request->authentication === 'Kerberos' ? '; Kerberos also needs PHP curl with GSS-API support and the fully qualified host name' : '');

			return null;
		}

		$document = $this->parse($response['body']);

		if ($response['status'] !== 200) {
			$fault = $document !== null ? $this->fault($document) : '';

			$this->error = 'ERROR: WinRM request failed (HTTP ' . $response['status'] . ')' . ($fault !== '' ? ': ' . $fault : '');

			return null;
		}

		if ($document === null) {
			$this->error = 'ERROR: WinRM returned a response that is not valid SOAP';

			return null;
		}

		$fault = $this->fault($document);

		if ($fault !== '') {
			$this->error = 'ERROR: ' . $fault;

			return null;
		}

		return $document;
	}

	/**
	 * POST a message with the request's authentication.
	 *
	 * @return array{status: int, auth: array<int, string>, body: string, error: string, errno: int, too_large: bool, peer_cert: ?string}|null
	 */
	private function send(Wmi_Request $request, string $url, string $message): ?array {
		$headers = ['Content-Type: application/soap+xml;charset=UTF-8'];

		if ($request->authentication === 'Basic') {
			return $this->post($url, array_merge($headers, ['Authorization: Basic ' . base64_encode($request->username . ':' . $request->password)]), $message);
		}

		if ($request->authentication === 'Kerberos') {
			return $this->post($url, $headers, $message);
		}

		if ($this->ntlm_authenticated) {
			$response = $this->post($url, $headers, $message);

			if ($response === null || $response['status'] !== 401) {
				return $response;
			}
		}

		$response = $this->post($url, array_merge($headers, ['Authorization: Negotiate ' . base64_encode(Winrm_Ntlm::negotiate_message())]), $message);

		if ($response === null || $response['status'] !== 401) {
			return $response;
		}

		$challenge = null;

		foreach ($response['auth'] as $header) {
			if (preg_match('/^(?:Negotiate|NTLM)\s+([A-Za-z0-9+\/=]+)\s*$/i', $header, $match)) {
				$challenge = Winrm_Ntlm::parse_challenge((string) base64_decode($match[1], true));

				break;
			}
		}

		if ($challenge === null) {
			return $response;
		}

		$binding  = $response['peer_cert'] !== null ? Winrm_Ntlm::channel_binding_hash($response['peer_cert']) : null;
		$token    = Winrm_Ntlm::authenticate_message($challenge, $request->username, $request->password, $binding);
		$response = $this->post($url, array_merge($headers, ['Authorization: Negotiate ' . base64_encode($token)]), $message);

		if ($response !== null && $response['status'] !== 401) {
			$this->ntlm_authenticated = true;
		}

		return $response;
	}

	/**
	 * @param array<int, string> $headers
	 *
	 * @return array{status: int, auth: array<int, string>, body: string, error: string, errno: int, too_large: bool, peer_cert: ?string}|null
	 */
	private function post(string $url, array $headers, string $body): ?array {
		$left = (int) ceil($this->deadline - microtime(true));

		if ($left <= 0) {
			$this->error = 'ERROR: WinRM did not finish within ' . $this->timeout . ' seconds';

			return null;
		}

		return $this->client->post($url, $headers, $body, $left);
	}

	private function transport_error(int $errno, string $message): string {
		return match ($errno) {
			6       => 'ERROR: Unable to resolve the WinRM host: ' . $message,
			7       => 'ERROR: Unable to connect to WinRM over HTTPS: ' . $message,
			28      => 'ERROR: WinRM did not respond within ' . $this->timeout . ' seconds',
			35      => 'ERROR: TLS handshake with WinRM failed: ' . $message,
			51, 60  => 'ERROR: The WinRM HTTPS certificate is not trusted or does not match the host name; install the issuing CA on the Cacti server or set the WinRM CA Certificate File: ' . $message,
			default => 'ERROR: WinRM request failed: ' . $message,
		};
	}

	private function parse(string $body): ?DOMDocument {
		if ($body === '' || stripos($body, '<!DOCTYPE') !== false) {
			return null;
		}

		$document = new DOMDocument();
		$previous = libxml_use_internal_errors(true);
		$loaded   = $document->loadXML($body, LIBXML_NONET);

		libxml_clear_errors();
		libxml_use_internal_errors($previous);

		// The byte check above cannot see a DOCTYPE in UTF-16 or another encoding.
		return $loaded && $document->doctype === null ? $document : null;
	}

	private function xpath(DOMDocument $document): DOMXPath {
		$xpath = new DOMXPath($document);

		$xpath->registerNamespace('s', self::NS_SOAP);
		$xpath->registerNamespace('n', self::NS_ENUM);
		$xpath->registerNamespace('w', self::NS_WSMAN);

		return $xpath;
	}

	/**
	 * The text of a SOAP fault, preferring the WMI/WSMan message, or ''.
	 */
	private function fault(DOMDocument $document): string {
		$xpath  = $this->xpath($document);
		$faults = $xpath->query('/s:Envelope/s:Body/s:Fault');

		if ($faults === false || $faults->length !== 1) {
			return '';
		}

		$text = trim((string) $xpath->evaluate("string(/s:Envelope/s:Body/s:Fault/s:Detail//*[local-name()='Message'])"));

		if ($text === '') {
			$text = trim((string) $xpath->evaluate('string(/s:Envelope/s:Body/s:Fault/s:Reason/s:Text)'));
		}

		$text = preg_replace('/\s+/', ' ', $text !== '' ? $text : 'WinRM returned a SOAP fault');

		return 'WinRM fault: ' . substr($text, 0, 1000);
	}

	private function envelope(string $url, string $resource_uri, string $action, string $body): string {
		$seconds = max(1, min(60, (int) ceil($this->deadline - microtime(true))));

		return '<?xml version="1.0" encoding="UTF-8"?>' .
			'<s:Envelope xmlns:s="' . self::NS_SOAP . '" xmlns:a="' . self::NS_ADDR . '" xmlns:n="' . self::NS_ENUM . '" xmlns:w="' . self::NS_WSMAN . '">' .
			'<s:Header>' .
			'<a:To>' . $this->xml($url) . '</a:To>' .
			'<w:ResourceURI s:mustUnderstand="true">' . $this->xml($resource_uri) . '</w:ResourceURI>' .
			'<a:ReplyTo><a:Address s:mustUnderstand="true">http://schemas.xmlsoap.org/ws/2004/08/addressing/role/anonymous</a:Address></a:ReplyTo>' .
			'<a:Action s:mustUnderstand="true">' . $action . '</a:Action>' .
			'<w:MaxEnvelopeSize s:mustUnderstand="true">' . self::MAX_ENVELOPE . '</w:MaxEnvelopeSize>' .
			'<a:MessageID>uuid:' . $this->uuid() . '</a:MessageID>' .
			'<w:Locale xml:lang="en-US" s:mustUnderstand="false"/>' .
			'<w:OperationTimeout>PT' . $seconds . 'S</w:OperationTimeout>' .
			'</s:Header>' .
			'<s:Body>' . $body . '</s:Body>' .
			'</s:Envelope>';
	}

	private function xml(string $value): string {
		return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
	}

	private function uuid(): string {
		$bytes    = random_bytes(16);
		$bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
		$bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

		return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
	}

	/**
	 * Kerberos principal for an account: user@REALM as given, or DOMAIN\user
	 * as user@DOMAIN. The realm part is upper cased.
	 */
	public static function kerberos_principal(string $account): string {
		[$user, $domain] = Winrm_Ntlm::split_user($account);

		if ($domain !== '') {
			return $user . '@' . strtoupper($domain);
		}

		$at = strrpos($account, '@');

		return $at === false ? $account : substr($account, 0, $at) . '@' . strtoupper(substr($account, $at + 1));
	}

	/**
	 * Get a ticket for the account into a private credential cache and point
	 * GSS-API at it. Returns the state to undo, or null with $error set.
	 *
	 * @return array{dir: string, previous: string|false}|null
	 */
	private function kerberos_login(Wmi_Request $request): ?array {
		// kinit reads one line from a blocking pipe written before the timeout
		// starts, so keep the password to one short line.
		if (strlen($request->password) > 1024 || preg_match('/[\r\n\0]/', $request->password)) {
			$this->error = 'ERROR: A Kerberos password must be one line of at most 1024 bytes';

			return null;
		}

		$dir = rtrim($this->temp_dir ?? sys_get_temp_dir(), '/') . '/wmi-krb5-' . bin2hex(random_bytes(8));

		if (!is_dir(dirname($dir)) || !mkdir($dir, 0700)) {
			$this->error = 'ERROR: Unable to create a private Kerberos credential cache directory';

			return null;
		}

		$ccache  = 'FILE:' . $dir . '/ccache';
		$failure = ($this->kinit)(self::kerberos_principal($request->username), $request->password, $ccache, $this->timeout);

		if ($failure !== null) {
			$this->remove_ccache($dir);
			$this->error = 'ERROR: Kerberos login failed: ' . $failure;

			return null;
		}

		$previous = getenv('KRB5CCNAME');

		putenv('KRB5CCNAME=' . $ccache);

		return ['dir' => $dir, 'previous' => $previous];
	}

	/**
	 * @param array{dir: string, previous: string|false} $state
	 */
	private function kerberos_logout(array $state): void {
		putenv($state['previous'] === false ? 'KRB5CCNAME' : 'KRB5CCNAME=' . $state['previous']);

		$this->remove_ccache($state['dir']);
	}

	private function remove_ccache(string $dir): void {
		foreach (glob($dir . '/*') ?: [] as $file) {
			@unlink($file);
		}

		@rmdir($dir);
	}

	/**
	 * Run MIT kinit with the password on standard input. No shell is used and
	 * the password is never an argument.
	 */
	private static function default_kinit(string $principal, string $password, string $ccache, int $timeout): ?string {
		$kinit = null;

		foreach (explode(':', (string) getenv('PATH')) as $directory) {
			if ($directory !== '' && is_file($directory . '/kinit') && is_executable($directory . '/kinit')) {
				$kinit = $directory . '/kinit';

				break;
			}
		}

		if ($kinit === null) {
			return 'kinit was not found; install the Kerberos client tools (krb5-workstation or krb5-user)';
		}

		$process = proc_open(
			[$kinit, '-c', $ccache, '--', $principal],
			[0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
			$pipes,
			null,
			array_merge(getenv(), ['LANG' => 'C', 'LC_ALL' => 'C'])
		);

		$result = is_resource($process) ? self::feed_kinit($process, $pipes, $password, min(30, $timeout)) : ['status' => -1, 'stdout' => '', 'stderr' => 'kinit could not be started', 'timed_out' => false];

		if ($result['timed_out']) {
			return 'kinit did not finish';
		}

		if ($result['status'] !== 0) {
			$detail = trim(preg_replace('/^Password for \S+:\s*/', '', $result['stderr'] !== '' ? $result['stderr'] : $result['stdout']));

			return $detail !== '' ? $detail : 'kinit exited with status ' . $result['status'];
		}

		return null;
	}

	/**
	 * @param resource             $process
	 * @param array<int, resource> $pipes
	 *
	 * @return array{status: int, stdout: string, stderr: string, timed_out: bool, output_too_large: bool}
	 */
	private static function feed_kinit($process, array $pipes, string $password, int $timeout): array {
		fwrite($pipes[0], $password . "\n");
		fclose($pipes[0]);

		return wmi_drain_process($process, $pipes, $timeout, 65536);
	}
}
