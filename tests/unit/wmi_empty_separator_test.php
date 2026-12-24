<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Regression: Linux_WMI::$separator is a public, mutable property that
 * defaults to '|+|' but can be set to ''. explode('', ...) throws a PHP 8
 * ValueError, and even after guarding that, the guard has to be applied
 * consistently: the value sent to the transport (Wmi_Request::$separator)
 * and the value used to parse the transport's output must be the SAME
 * effective separator, or a wmic/PowerShell request built with '' would
 * emit unsplit rows while the parser splits on the fallback '|+|'.
 */

if (!function_exists('cacti_escapeshellarg')) {
	function cacti_escapeshellarg($s) {
		return escapeshellarg($s);
	}
}

require_once dirname(__DIR__, 2) . '/includes/linux_wmi.php';

/** A transport stub that records the request it received and returns canned rows built with a given separator. */
class Wmi_Test_Recording_Transport implements Wmi_Transport {
	public ?Wmi_Request $seen = null;

	public function __construct(private string $built_with_separator) {
	}

	public function query(Wmi_Request $request): array|false {
		$this->seen = $request;

		return [
			'Win32_Service',
			implode($this->built_with_separator, ['Name', 'State']),
			implode($this->built_with_separator, ['Spooler', 'Running']),
		];
	}

	public function error(): ?string {
		return null;
	}
}

it('uses the same separator for the transport request and the returned rows', function (string $configured, string $expected) {
	$transport = new Wmi_Test_Recording_Transport($expected);
	$wmi       = new Linux_WMI('', $transport);

	$wmi->username  = 'u';
	$wmi->password  = 'p';
	$wmi->hostname  = 'host';
	$wmi->command   = 'SELECT Name,State FROM Win32_Service';
	$wmi->separator = $configured;

	$rows = $wmi->fetch();

	expect($transport->seen?->separator)->toBe($expected)
		->and($rows)->toBe([
			['Win32_Service'],
			['Name', 'State'],
			['Spooler', 'Running'],
		]);
})->with([
	'empty separator falls back to the default' => ['', '|+|'],
	'custom separator is preserved'              => ['##', '##'],
]);
