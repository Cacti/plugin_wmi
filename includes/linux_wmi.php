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
 * $wmi = new Linux_WMI();
 * $wmi->hostname    = '192.168.126.1';
 * $wmi->username    = 'test';
 * $wmi->password    = 'test';
 * $wmi->querynspace = 'root\\CIMV2';
 * $wmi->command     = 'SELECT * FROM Win32_Process';
 *
 * print_r($wmi->fetch());
 */

/**
 * The parameters a transport needs to run one WMI query.
 */
class Wmi_Request {
	public function __construct(
		public string $hostname,
		public string $username,
		public string $password,
		public string $namespace,
		public string $query,
		public string $separator,
		public bool $use_ssl = false,
		public ?int $port = null,
		public string $authentication = 'Negotiate',
		public bool $counter_mode = false
	) {
	}
}

/**
 * A WMI transport runs one query against a host and returns the raw stdout
 * lines: the class name, the delimiter-joined column header, then one
 * delimiter-joined line per row. Backends (WinRM over HTTPS on Linux,
 * PowerShell/CIM on Windows) implement this contract so Linux_WMI stays
 * agnostic.
 */
interface Wmi_Transport {
	/**
	 * @return array<int, string>|false Raw stdout lines, or false on failure.
	 */
	public function query(Wmi_Request $request): array|false;

	/** Last error message, or null after a successful query. */
	public function error(): ?string;
}

/**
 * Read a started process's stdout and stderr until both close, killing it
 * once it runs past the timeout or its stdout grows past the byte limit.
 * stderr is capped at 2000 bytes because it only ever feeds an error message.
 *
 * @param resource             $process
 * @param array<int, resource> $pipes
 *
 * @return array{status: int, stdout: string, stderr: string, timed_out: bool, output_too_large: bool}
 */
function wmi_drain_process($process, array $pipes, int $timeout, int $max_output_bytes): array {
	$open      = [1 => $pipes[1], 2 => $pipes[2]];
	$buffer    = [1 => '', 2 => ''];
	$deadline  = microtime(true) + $timeout;
	$expired   = false;
	$too_large = false;

	foreach ($open as $stream) {
		stream_set_blocking($stream, false);
	}

	while ($open !== []) {
		$left = $deadline - microtime(true);

		if ($left <= 0) {
			$expired = true;

			break;
		}

		$read   = $open;
		$write  = null;
		$except = null;

		@stream_select($read, $write, $except, 0, (int) min(200000, $left * 1000000));

		foreach ($read as $key => $stream) {
			$chunk = fread($stream, 8192);

			if ($chunk === false || ($chunk === '' && feof($stream))) {
				unset($open[$key]);
			} elseif ($key === 2) {
				$buffer[2] .= substr($chunk, 0, max(0, 2000 - strlen($buffer[2])));
			} else {
				$buffer[1] .= $chunk;

				if (strlen($buffer[1]) > $max_output_bytes) {
					$too_large = true;

					break 2;
				}
			}
		}
	}

	if ($expired || $too_large) {
		proc_terminate($process, 9);
	}

	fclose($pipes[1]);
	fclose($pipes[2]);

	$status = proc_close($process);

	return [
		'status'           => ($expired || $too_large) ? -1 : $status,
		'stdout'           => $buffer[1],
		'stderr'           => substr(trim($buffer[2]), 0, 2000),
		'timed_out'        => $expired,
		'output_too_large' => $too_large,
	];
}

/**
 * PowerShell/CIM transport. Runs the query with Get-CimInstance through
 * powershell.exe on a Windows Cacti server, over WinRM/CIM for a remote
 * target.
 *
 * Credentials and every device-supplied value pass through the child process
 * environment and a fixed script on stdin, never on the command line, so
 * neither a shell nor the process table (ps) ever sees the password, and no
 * value is interpolated into the script (no PowerShell injection).
 */
class PowerShellCim_Transport implements Wmi_Transport {
	/**
	 * The PowerShell program. Reads every value from the environment and emits
	 * the class name, the separator-joined column header, then one
	 * separator-joined row per instance: the shape every transport produces.
	 */
	private const SCRIPT = <<<'PS'
		$ErrorActionPreference = 'Stop'
		$sep = $env:WMI_SEP
		$params = @{ Query = $env:WMI_QUERY; ErrorAction = 'Stop' }
		if (![string]::IsNullOrEmpty($env:WMI_NS)) {
		    $params['Namespace'] = ($env:WMI_NS -replace '\\+', '/')
		}
		$session = $null
		if (![string]::IsNullOrEmpty($env:WMI_HOST)) {
		    $secure = ConvertTo-SecureString $env:WMI_PASS -AsPlainText -Force
		    $cred = New-Object System.Management.Automation.PSCredential($env:WMI_USER, $secure)
		    if ($env:WMI_COUNTER -eq '1') {
		        $paths = @($env:WMI_QUERY -split "`n" | ForEach-Object { $_.Trim() } | Where-Object { $_ -ne '' })
		        if ($paths.Count -eq 0) { throw 'No performance counter paths were provided' }
		        if ($paths.Count -gt 64) { throw 'A PDH query can contain at most 64 counter paths' }
		        $invoke = @{ ComputerName = $env:WMI_HOST; Credential = $cred; Authentication = $env:WMI_AUTH; ErrorAction = 'Stop' }
		        if ($env:WMI_SSL -eq '1') { $invoke['UseSSL'] = $true }
		        if (![string]::IsNullOrEmpty($env:WMI_PORT)) { $invoke['Port'] = [uint32]$env:WMI_PORT }
		        $counterSamples = Invoke-Command @invoke -ScriptBlock {
		            param([string[]]$CounterPaths)
		            $samples = Get-Counter -Counter $CounterPaths -MaxSamples 2 -SampleInterval 1 -ErrorAction Stop
		            $samples[-1].CounterSamples | ForEach-Object {
					[pscustomobject]@{ Path = $_.Path; Instance = $_.InstanceName; Timestamp = $_.TimeStamp; CookedValue = [string]::Format([cultureinfo]::InvariantCulture, '{0:R}', [double]$_.CookedValue) }
		            }
		        } -ArgumentList (,$paths)
		        Write-Output 'WindowsPerformanceCounters'
		        Write-Output ('Path' + $sep + 'Instance' + $sep + 'Timestamp' + $sep + 'CookedValue')
		        foreach ($sample in $counterSamples) {
		            Write-Output ([string]$sample.Path + $sep + [string]$sample.Instance + $sep + [string]$sample.Timestamp + $sep + [string]$sample.CookedValue)
		        }
		        exit 0
		    }
		$options = New-CimSessionOption -Protocol Wsman
		if ($env:WMI_SSL -eq '1') {
		    $options = New-CimSessionOption -Protocol Wsman -UseSsl
		}
		$sessionParams = @{ ComputerName = $env:WMI_HOST; Credential = $cred; Authentication = $env:WMI_AUTH; SessionOption = $options }
		if (![string]::IsNullOrEmpty($env:WMI_PORT)) {
		    $sessionParams['Port'] = [uint32]$env:WMI_PORT
		}
		$session = New-CimSession @sessionParams
		    $params['CimSession'] = $session
		}
		try {
		    $items = @(Get-CimInstance @params)
		} finally {
		    if ($session) { Remove-CimSession -CimSession $session }
		}
		if ($items.Count -eq 0) { exit 0 }
		$props = $items[0].CimInstanceProperties.Name
		Write-Output $items[0].CimClass.CimClassName
		Write-Output ($props -join $sep)
		foreach ($item in $items) {
		    $vals = foreach ($p in $props) { [string]$item.$p }
		    Write-Output ($vals -join $sep)
		}
		PS;

	private ?string $error = null;

	/** @var callable(string, array<int, string>, string, array<string, string>): array{exit: int, stdout: array<int, string>, stderr: string} */
	private $runner;

	/**
	 * @param string        $binary The PowerShell binary (pwsh, or powershell.exe on win32).
	 * @param callable|null $runner Process runner seam; the default uses proc_open.
	 */
	public function __construct(
		public string $binary = 'pwsh',
		?callable $runner = null,
		private readonly int $timeout = 120,
		private readonly int $max_output_bytes = 16777216
	) {
		$this->runner = $runner ?? $this->default_runner();
	}

	public function query(Wmi_Request $request): array|false {
		$this->error = null;
		if ($request->counter_mode && trim($request->query) === '') {
			$this->error = __('ERROR: At least one performance counter path is required', 'wmi');

			return false;
		}

		if ($request->counter_mode && count(preg_split('/\R/', trim($request->query), -1, PREG_SPLIT_NO_EMPTY) ?: []) > 64) {
			$this->error = __('ERROR: A PDH query can contain at most 64 counter paths', 'wmi');

			return false;
		}
		if ($request->port !== null && ($request->port < 1 || $request->port > 65535)) {
			$this->error = __('ERROR: Invalid WinRM port', 'wmi');

			return false;
		}

		if (!in_array($request->authentication, ['Negotiate', 'Kerberos', 'Basic'], true)) {
			$this->error = __('ERROR: Invalid WinRM authentication method', 'wmi');

			return false;
		}

		if ($request->authentication === 'Basic' && !$request->use_ssl) {
			$this->error = __('ERROR: Basic WinRM authentication requires HTTPS', 'wmi');

			return false;
		}

		$env = [
			'WMI_HOST'  => trim($request->hostname),
			'WMI_USER'  => $request->username,
			'WMI_PASS'  => $request->password,
			'WMI_NS'    => $request->namespace,
			'WMI_QUERY' => $request->query,
			'WMI_SEP'   => $request->separator,
			'WMI_SSL'   => $request->use_ssl ? '1' : '0',
			'WMI_PORT'  => $request->port === null ? '' : (string) $request->port,
			'WMI_AUTH'  => $request->authentication,
			'WMI_COUNTER' => $request->counter_mode ? '1' : '0',
		];

		$result = ($this->runner)(
			$this->binary,
			['-NoProfile', '-NonInteractive', '-Command', '-'],
			self::SCRIPT,
			$env
		);

		if ($result['exit'] !== 0) {
			$detail      = $result['stderr'] !== '' ? $result['stderr'] : implode("\n", $result['stdout']);
			$this->error = __('ERROR:', 'wmi') . ' ' . trim($detail);

			return false;
		}

		if (count($result['stdout']) === 0) {
			return [];
		}

		return $result['stdout'];
	}

	public function error(): ?string {
		return $this->error;
	}

	private function default_runner(): callable {
		/**
		 * @param array<int, string>    $args
		 * @param array<string, string> $env
		 *
		 * @return array{exit: int, stdout: array<int, string>, stderr: string}
		 */
		return function (string $binary, array $args, string $stdin, array $env): array {
			$descriptors = [
				0 => ['pipe', 'r'],
				1 => ['pipe', 'w'],
				2 => ['pipe', 'w'],
			];

			// proc_open replaces the environment wholesale, so merge our values
			// onto the inherited one to keep PATH and friends.
			$child_env = array_merge(getenv(), $env);

			$process = proc_open(array_values(array_merge([$binary], $args)), $descriptors, $pipes, null, $child_env);

			if (!is_resource($process)) {
				return ['exit' => -1, 'stdout' => [], 'stderr' => 'proc_open failed'];
			}

			fwrite($pipes[0], $stdin);
			fclose($pipes[0]);

			$result = wmi_drain_process($process, $pipes, $this->timeout, $this->max_output_bytes);
			$exit   = $result['status'];
			$stdout = str_replace("\r\n", "\n", rtrim($result['stdout'], "\r\n"));
			$stderr = $result['stderr'];

			if ($result['timed_out']) {
				$stderr = 'PowerShell did not finish within ' . $this->timeout . ' seconds' . ($stderr === '' ? '' : "\n" . $stderr);
			} elseif ($result['output_too_large']) {
				$stderr = 'PowerShell response exceeded the ' . $this->max_output_bytes . ' byte limit';
			}

			return [
				'exit'   => $exit,
				'stdout' => $stdout === '' ? [] : explode("\n", $stdout),
				'stderr' => $stderr,
			];
		};
	}
}

require_once __DIR__ . '/winrm.php';

class Linux_WMI {
	public int|string $hostid  = '';   // Host id, to pull authentication from
	public string $hostname    = '';   // Hostname / IP to contact
	public string $username    = '';   // Username to authenticate with
	public string $password    = '';   // Password to authenticate with
	public string $command     = '';   // The WMI query to run
	public string $separator   = '|+|';
	public bool|string $error  = false; // false, or the last error message
	public string $indexkey    = '';   // Key to use as the index
	public string $keys        = '';   // Comma separated keys
	public string $queryclass  = '';   // Class name to pull
	public string $querynspace = '';  // Namespace to pull
	public ?bool $winrm_ssl = null;
	public ?int $winrm_port = null;
	public ?string $winrm_authentication = null;

	/** Hostname the loaded device account was confirmed for, or null when no device account is loaded. */
	public ?string $bound_hostname = null;

	/** @var array<int, array<int, string>> Parsed rows from the last fetch(). */
	public array $results = [];

	private readonly Wmi_Transport $transport;

	public function __construct(int|string $hostid = '', ?Wmi_Transport $transport = null) {
		$this->transport = $transport ?? self::default_transport();

		if ($hostid !== '') {
			$this->hostid = $hostid;

			// Ensure we have a username / password pair setup for this host
			$this->retrieve_account();
		}
	}

	/**
	 * Pick the transport for the Cacti server it runs on: PowerShell/CIM on a
	 * Windows server, the native WinRM over HTTPS client otherwise. An explicit
	 * transport passed to the constructor wins.
	 */
	private static function default_transport(): Wmi_Transport {
		global $config;

		if (isset($config['cacti_server_os']) && $config['cacti_server_os'] === 'win32') {
			return new PowerShellCim_Transport('powershell.exe');
		}

		$ca_file = function_exists('read_config_option') ? trim((string) read_config_option('wmi_winrm_cafile')) : '';

		return new Winrm_Http_Transport(120, 16777216, $ca_file);
	}

	public function create_query(): bool {
		$this->command = 'SELECT ';

		if ($this->keys !== '') {
			if ($this->indexkey !== '') {
				$this->command .= $this->indexkey . ',';
			}

			$this->command .= $this->keys;
		} elseif ($this->indexkey !== '') {
			$this->command .= $this->indexkey . ',';
		} else {
			$this->command = '';
			$this->error   = 'ERROR: WMI Keys and Index is Empty!';

			return false;
		}

		if ($this->queryclass === '') {
			$this->command = '';
			$this->error   = 'ERROR: WMI Query Class is empty!';

			return false;
		}

		$this->command .= ' FROM ' . $this->queryclass;

		return true;
	}

	public function fetch_key_index(string $name): int|false {
		if (!isset($this->results[1])) {
			$this->error = 'ERROR: Empty Result!';

			return false;
		}

		foreach ($this->results[1] as $i => $a) {
			if ($a === $name) {
				return $i;
			}
		}

		$this->error = 'ERROR: Key not found';

		return false;
	}

	public function fetch_value(string $keyname, string $index): string|false {
		$i = $this->fetch_key_index($this->indexkey);
		$k = $this->fetch_key_index($keyname);

		if ($i === false || $k === false) {
			return false;
		}

		foreach ($this->data_rows() as $r) {
			if (str_replace([' ', '(', ')'], '', $r[$i]) === $index) {
				return $r[$k];
			}
		}

		return false;
	}

	public function print_fetch_key_value_pair(string $keyname, string $index): void {
		$i = $this->fetch_key_index($this->indexkey);
		$k = $this->fetch_key_index($keyname);

		if ($i === false || $k === false) {
			return;
		}

		foreach ($this->data_rows() as $r) {
			if (str_replace([' ', '(', ')'], '', $r[$i]) === $index) {
				print "$keyname!" . $r[$k] . "'" . PHP_EOL;
			}
		}
	}

	public function print_indexes(): void {
		$k = $this->fetch_key_index($this->indexkey);

		if ($k === false) {
			return;
		}

		foreach ($this->data_rows() as $r) {
			// Indexes should not have spaces in their name so we remove them
			$name = str_replace([' ', '(', ')'], '', $r[$k]);
			print $name . '!' . $name . PHP_EOL;
		}
	}

	/** @return array<int, string>|false The column header, or false if unset. */
	public function fetch_indexes(): array|false {
		return $this->results[1] ?? false;
	}

	public function fetch_class(): string|false {
		return $this->results[0][0] ?? false;
	}

	/** @return array<int, array<int, string>> */
	public function fetch_data(): array {
		return $this->data_rows();
	}

	/** @return array<int, array<int, string>>|false */
	public function fetch(): array|false {
		if ($this->command === '') {
			$this->error = 'ERROR: WMI Query is empty';

			return false;
		}

		$output = $this->exec();

		if ($output === false) {
			return false;
		}

		$this->results = array_map(
			fn (string $line): array => explode($this->effective_separator(), $line),
			$output
		);

		return $this->results;
	}

	/**
	 * Run the current query through the transport and return its raw lines.
	 *
	 * @return array<int, string>|false
	 */
	public function exec(): array|false {
		if ($this->username === '' || $this->password === '') {
			$this->error = 'ERROR: Username or Password not set!';

			return false;
		}

		// A device account goes only to the hostname it was confirmed for, even
		// when a caller sets a different destination after loading it.
		if ($this->bound_hostname !== null && strcasecmp(trim($this->hostname), $this->bound_hostname) !== 0) {
			$this->error = 'ERROR: The WMI account of this device is not confirmed for host ' . trim($this->hostname);

			return false;
		}

		$output = $this->transport->query($this->request());

		if ($output === false) {
			$this->error = $this->transport->error() ?? 'ERROR: WMI query failed';

			return false;
		}

		return $output;
	}

	public function retrieve_account(): bool {
		if ($this->hostid === '') {
			$this->error = 'ERROR: hostid is not set!';

			return false;
		}

		$info = db_fetch_row_prepared('SELECT pwa.*, h.wmi_account_host AS bound_hostname
			FROM wmi_user_accounts AS pwa
			INNER JOIN host AS h
			WHERE pwa.id = h.wmi_account
			AND h.wmi_account_host = h.hostname
			AND h.id = ?',
			[$this->hostid]);

		if (!isset($info['username'])) {
			$this->error = 'ERROR: WMI Authentication account not found!';

			return false;
		}

		$this->username       = $info['username'];
		$this->password       = $this->decode($info['password']);
		$this->bound_hostname = (string) ($info['bound_hostname'] ?? '');
		if (in_array($info['winrm_ssl'] ?? '', ['on', 'off'], true)) {
			$this->winrm_ssl = $info['winrm_ssl'] === 'on';
		}
		if (($info['winrm_port'] ?? '') !== '') {
			$this->winrm_port = ctype_digit((string) $info['winrm_port']) ? (int) $info['winrm_port'] : 0;
		}
		if (in_array($info['winrm_auth'] ?? '', ['Negotiate', 'Kerberos', 'Basic'], true)) {
			$this->winrm_authentication = $info['winrm_auth'];
		}

		return true;
	}

	public function decode(string $info): string {
		$raw = base64_decode($info, true);

		if ($raw === false) {
			return '';
		}

		// allowed_classes => false forbids object instantiation, so no gadget
		// chain can run; the blob is our own base64(serialize()) from encode().
		// nosemgrep: php.lang.security.unserialize-use.unserialize-use
		$decoded = unserialize($raw, ['allowed_classes' => false]);

		return is_array($decoded) && isset($decoded['password']) ? (string) $decoded['password'] : '';
	}

	public function encode(string $info): string {
		$payload = [
			rand(1, time()) => rand(1, time()),
			'password'      => $info,
			rand(1, time()) => rand(1, time()),
		];

		return base64_encode(serialize($payload));
	}

	private function request(): Wmi_Request {
		$ssl = $this->winrm_ssl ?? (function_exists('read_config_option') && read_config_option('wmi_winrm_ssl') === 'on');
		$port = function_exists('read_config_option') ? trim((string) read_config_option('wmi_winrm_port')) : '';
		$port = $this->winrm_port ?? ($port === '' ? null : (ctype_digit($port) ? (int) $port : 0));
		$authentication = $this->winrm_authentication ?? (function_exists('read_config_option') ? (string) read_config_option('wmi_winrm_auth') : 'Negotiate');
		if (!in_array($authentication, ['Negotiate', 'Kerberos', 'Basic'], true)) {
			$authentication = 'Negotiate';
		}

		return new Wmi_Request(
			$this->hostname,
			$this->username,
			$this->password,
			$this->querynspace,
			$this->command,
			$this->effective_separator(),
			$ssl,
			$port,
			$authentication,
			// PDH in the namespace field marks a list of performance counter paths.
			strtoupper(trim($this->querynspace)) === 'PDH'
		);
	}

	/**
	 * The separator used for both the transport request and parsing its
	 * output. Falls back to the default when $separator (a public,
	 * mutable property) is empty, since an empty delimiter would make
	 * explode() throw (PHP 8) when parsing the results, and would make the
	 * WinRM/PowerShell transport emit unsplit rows.
	 *
	 * @return non-empty-string
	 */
	private function effective_separator(): string {
		return $this->separator !== '' ? $this->separator : '|+|';
	}

	/**
	 * The data rows: results with the class-name and column-header lines
	 * removed.
	 *
	 * @return array<int, array<int, string>>
	 */
	private function data_rows(): array {
		if (count($this->results) <= 2) {
			return [];
		}

		return array_slice($this->results, 2);
	}
}
