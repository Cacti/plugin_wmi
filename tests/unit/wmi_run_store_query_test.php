<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * run_store_wmi_query() keeps host_wmi_cache in step with what the device
 * returns. Rows are flagged present = 0 before the refresh and purged after
 * it, but only when the refresh produced data.
 */

require_once __DIR__ . '/../../includes/functions.php';

/** A transport stub that returns canned lines, or fails with an error. */
class Wmi_Test_Canned_Transport implements Wmi_Transport {
	public int $calls = 0;

	/** @param array<int, string>|false $lines */
	public function __construct(private array|false $lines, private ?string $message = null) {
	}

	public function query(Wmi_Request $request): array|false {
		$this->calls++;

		return $this->lines;
	}

	public function error(): ?string {
		return $this->message;
	}
}

/** @return array<int, string> */
function wmi_test_cache_statements(): array {
	$out = array();

	foreach ($GLOBALS['__test_db_calls'] as $call) {
		if (strpos($call['sql'] ?? '', 'host_wmi_cache') !== false) {
			$out[] = preg_replace('/\s+/', ' ', $call['sql']);
		}
	}

	return $out;
}

beforeEach(function () {
	$w = new Linux_WMI();

	$GLOBALS['__test_db_calls']       = array();
	$GLOBALS['__test_cacti_log']      = array();
	$GLOBALS['__test_fetch_row_map']  = array(
		'FROM host'         => array('id' => 5, 'hostname' => 'winsrv', 'wmi_account' => 1, 'wmi_account_host' => 'winsrv'),
		'wmi_user_accounts' => array('username' => 'u', 'password' => $w->encode('pw')),
		'wmi_wql_queries'   => array('id' => 9, 'namespace' => 'root\\CIMV2', 'query' => 'SELECT Name,State FROM Win32_Service', 'primary_key' => 'Name'),
	);
});

it('purges cache rows the device stopped returning after a successful refresh', function () {
	$t = new Wmi_Test_Canned_Transport(array('Win32_Service', 'Name|+|State', 'Spooler|+|Running'));

	ob_start();
	$ok = run_store_wmi_query(5, 9, $t);
	ob_end_clean();

	$statements = wmi_test_cache_statements();

	expect($ok)->toBeTrue();
	expect($statements[0])->toContain('UPDATE host_wmi_cache SET present = 0');
	expect($statements[1])->toContain('INSERT INTO host_wmi_cache');
	expect($statements[2])->toContain('DELETE FROM host_wmi_cache WHERE present = 0');
});

it('stops and keeps the cached rows when the new ones cannot be stored', function () {
	$rows = array('Win32_Service', 'Name|+|State');

	// more than one batch of 200 values
	for ($i = 0; $i < 150; $i++) {
		$rows[] = 'svc' . $i . '|+|Running';
	}

	$GLOBALS['__test_db_execute_fail'] = 'INSERT INTO host_wmi_cache';
	$error = null;

	ob_start();
	$ok = run_store_wmi_query(5, 9, new Wmi_Test_Canned_Transport($rows), $error);
	ob_end_clean();

	$GLOBALS['__test_db_execute_fail'] = '';

	$statements = wmi_test_cache_statements();

	expect($ok)->toBeFalse();
	expect($error)->toBe('The results could not be stored');
	expect($statements)->toHaveCount(3);
	expect($statements[2])->toContain('UPDATE host_wmi_cache SET present = 1');
});

it('leaves the cache untouched when the query fails', function () {
	$t = new Wmi_Test_Canned_Transport(false, 'ERROR: no route');

	ob_start();
	$ok = run_store_wmi_query(5, 9, $t);
	ob_end_clean();

	expect($ok)->toBeFalse();
	expect(wmi_test_cache_statements())->toBe(array());
});

it('reports a missing WMI account to the poller caller', function () {
	$GLOBALS['__test_fetch_row_map']['wmi_user_accounts'] = array();
	$error = null;

	$ok = run_store_wmi_query(5, 9, null, $error);

	expect($ok)->toBeFalse();
	expect($error)->toBe('WMI account not found');
	expect(wmi_test_cache_statements())->toBe(array());
});

it('reports a missing WMI query to the poller caller', function () {
	$GLOBALS['__test_fetch_row_map']['wmi_wql_queries'] = array();
	$error = null;

	$ok = run_store_wmi_query(5, 9, null, $error);

	expect($ok)->toBeFalse();
	expect($error)->toBe('WMI query not found');
	expect(wmi_test_cache_statements())->toBe(array());
});

it('never sends the account to a hostname it was not confirmed for', function (string $bound) {
	$GLOBALS['__test_fetch_row_map']['FROM host']['wmi_account_host'] = $bound;
	$t     = new Wmi_Test_Canned_Transport(array('Win32_Service', 'Name|+|State', 'Spooler|+|Running'));
	$error = null;

	$ok = run_store_wmi_query(5, 9, $t, $error);

	expect($ok)->toBeFalse();
	expect($error)->toBe('WMI account is not confirmed for this hostname; a user with WMI Management must save the device');
	expect($t->calls)->toBe(0);
	expect(wmi_test_cache_statements())->toBe(array());
})->with([
	'moved by a bulk change' => ['old-winsrv'],
	'never confirmed'        => [''],
]);

it('clears cached rows when the transport successfully returns no instances', function () {
	$t = new Wmi_Test_Canned_Transport(array('Win32_Service', 'Name|+|State'));

	ob_start();
	$ok = run_store_wmi_query(5, 9, $t);
	ob_end_clean();

	$statements = wmi_test_cache_statements();

	expect($ok)->toBeTrue();
	expect($statements)->toHaveCount(1);
	expect($statements[0])->toContain('DELETE FROM host_wmi_cache WHERE host_id = ? AND wmi_query_id = ?');
});

it('applies the selected account WinRM settings to its collector request', function () {
	$GLOBALS['__test_fetch_row_map']['wmi_user_accounts']['winrm_ssl'] = 'on';
	$GLOBALS['__test_fetch_row_map']['wmi_user_accounts']['winrm_port'] = '5986';
	$GLOBALS['__test_fetch_row_map']['wmi_user_accounts']['winrm_auth'] = 'Kerberos';
	$seen = [];
	$transport = new PowerShellCim_Transport('pwsh', function ($binary, $args, $script, $env) use (&$seen) {
		$seen = $env;

		return ['exit' => 0, 'stdout' => ['Win32_Service', 'Name|+|State', 'Spooler|+|Running'], 'stderr' => ''];
	});

	ob_start();
	$ok = run_store_wmi_query(5, 9, $transport);
	ob_end_clean();

	expect($ok)->toBeTrue();
	expect($seen['WMI_SSL'])->toBe('1');
	expect($seen['WMI_PORT'])->toBe('5986');
	expect($seen['WMI_AUTH'])->toBe('Kerberos');
});

it('loads per-account WinRM overrides when retrieving the host account', function () {
	$w = new Linux_WMI();
	$w->hostid = '5';
	$GLOBALS['__test_fetch_row_map']['wmi_user_accounts'] = array(
		'username' => 'u',
		'password' => $w->encode('pw'),
		'winrm_ssl' => 'on',
		'winrm_port' => '5986',
		'winrm_auth' => 'Kerberos',
	);

	expect($w->retrieve_account())->toBeTrue();
	expect($w->winrm_ssl)->toBeTrue();
	expect($w->winrm_port)->toBe(5986);
	expect($w->winrm_authentication)->toBe('Kerberos');
});

it('drops the cached rows of a device that no longer exists', function () {
	$GLOBALS['__test_fetch_row_map'] = array();

	run_store_wmi_query(5, 9, new Wmi_Test_Canned_Transport(false));

	$statements = wmi_test_cache_statements();

	expect($statements)->toHaveCount(1);
	expect($statements[0])->toContain('DELETE FROM host_wmi_cache WHERE host_id = ? AND wmi_query_id = ?');
});

it('indexes a row by a single primary key column', function () {
	expect(wmi_row_index(array('Spooler', 'Running'), array('Name', 'State'), 'Name'))->toBe('Spooler');
});

it('indexes a row by every column of a comma separated primary key', function () {
	expect(wmi_row_index(array('C:', 'D1', 'x'), array('Drive', 'Disk', 'Size'), 'Drive, Disk'))->toBe('C:,D1');
});

it('keeps composite indexes distinct when a key value contains a comma', function () {
	$headers = array('First', 'Second');
	$first   = wmi_row_index(array('a,b', 'c'), $headers, 'First,Second');
	$second  = wmi_row_index(array('a', 'b,c'), $headers, 'First,Second');

	expect($first)->toBe('a\\,b,c');
	expect($second)->toBe('a,b\\,c');
	expect($first)->not->toBe($second);
	expect(wmi_row_index(array('a\\,b', 'c'), $headers, 'First,Second'))->toBe('a' . str_repeat('\\', 3) . ',b,c');
});

it('uses the shared index when the key is None or missing from the header', function () {
	$header = array('Name', 'State');

	expect(wmi_row_index(array('a', 'b'), $header, 'None'))->toBe('N/A');
	expect(wmi_row_index(array('a', 'b'), $header, 'Name,Missing'))->toBe('N/A');
	expect(wmi_row_index(array('a'), $header, 'State'))->toBe('N/A');
});

it('caches every row of a result whose primary key spans two columns', function () {
	$GLOBALS['__test_fetch_row_map']['wmi_wql_queries']['primary_key'] = 'Name,State';

	$t = new Wmi_Test_Canned_Transport(array('Win32_Service', 'Name|+|State', 'Spooler|+|Running', 'Spooler|+|Stopped'));

	ob_start();
	run_store_wmi_query(5, 9, $t);
	ob_end_clean();

	$insert = '';

	foreach (wmi_test_cache_statements() as $statement) {
		if (strpos($statement, 'INSERT INTO') === 0) {
			$insert = $statement;
		}
	}

	expect($insert)->toContain("'Spooler,Running'");
	expect($insert)->toContain("'Spooler,Stopped'");
});

it('stores rows with distinct composite keys when key values contain commas', function () {
	$GLOBALS['__test_fetch_row_map']['wmi_wql_queries']['primary_key'] = 'Name,State';

	$t = new Wmi_Test_Canned_Transport(array(
		'Win32_Service',
		'Name|+|State',
		'a,b|+|c',
		'a|+|b,c',
	));

	ob_start();
	run_store_wmi_query(5, 9, $t);
	ob_end_clean();

	$insert = '';

	foreach (wmi_test_cache_statements() as $statement) {
		if (strpos($statement, 'INSERT INTO') === 0) {
			$insert = $statement;
		}
	}

	expect($insert)->toContain("'a\\\\,b,c'");
	expect($insert)->toContain("'a,b\\\\,c'");
});

it('logs why a query failed', function () {
	$t = new Wmi_Test_Canned_Transport(false, 'ERROR: access denied');

	ob_start();
	run_store_wmi_query(5, 9, $t);
	ob_end_clean();

	expect($GLOBALS['__test_cacti_log'])->toHaveCount(1);
	expect($GLOBALS['__test_cacti_log'][0])->toContain('WMI Query[9] for Device[5] failed: ERROR: access denied');
});

it('treats a successful empty result as authoritative without logging an error', function () {
	$t = new Wmi_Test_Canned_Transport(array('Win32_Service', 'Name|+|State'));

	ob_start();
	$ok = run_store_wmi_query(5, 9, $t);
	ob_end_clean();

	expect($ok)->toBeTrue();
	expect($GLOBALS['__test_cacti_log'])->toBe([]);
	expect(wmi_test_cache_statements())->toHaveCount(1);
	expect(wmi_test_cache_statements()[0])->toContain('DELETE FROM host_wmi_cache');
});
