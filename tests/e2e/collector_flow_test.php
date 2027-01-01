<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * End-to-end collector flow: a real Cacti installation and database, the
 * real poller_wmi.php master and child processes, and a stand-in WinRM HTTPS
 * listener.
 * It needs the installed Cacti tree and database the CI workflow starts, so
 * it runs only when WMI_E2E=1 and include/config.php is present.
 */

require_once __DIR__ . '/runner.php';

/** @return array<string, mixed> */
function wmi_e2e_collector(): array {
	return wmi_e2e_run('collector_flow.php');
}

describe('cache refresh against a real Cacti', function () {
	beforeEach(function () {
		$reason = wmi_e2e_unready();

		if ($reason !== '') {
			$this->markTestSkipped($reason);
		}
	});

	it('runs the driver to completion', function () {
		// Comparing the text, not the key, puts the driver's output in the failure.
		expect(wmi_e2e_collector()['driver_failed'] ?? '')->toBe('');
	});

	it('caches every row of the first refresh', function () {
		$o = wmi_e2e_collector()['first'];

		expect($o['result'])->toBeTrue();
		expect($o['indexes'])->toBe(['A', 'B', 'C']);
		expect($o['rows'])->toBe(6);
		expect($o['present0'])->toBe(0);
	});

	it('sends the query to the device over WinRM as the account and pages through the result', function () {
		$o = wmi_e2e_collector();

		expect($o['first']['soap']['local'])->toStartWith('127.0.0.1:');
		expect($o['first']['soap']['user'])->toBe('dom\\user');
		expect($o['first_operations'])->toBe(['Enumerate', 'Pull']);
		expect($o['first']['soap']['resource'])->toBe('http://schemas.microsoft.com/wbem/wsman/1/wmi/root/cimv2/*');
	});

	it('authenticates with NTLMv2 bound to the TLS certificate', function () {
		$o = wmi_e2e_collector()['first_ntlm'];

		expect($o['ok'])->toBeTrue();
		expect($o['cbt'])->toBe('match');
		expect($o['mic'])->toBe('valid');
		expect($o['user'])->toBe('dom\\user');
	});

	it('runs the script-server scripts from the command line against the cache data', function (string $script) {
		$o = wmi_e2e_collector()['script_' . $script];

		expect($o['index'])->toContain('A!A');
		expect($o['index'])->toContain('C!C');
		expect($o['pair'])->toContain('State!Stopped');
		expect($o['list'])->toContain('B');
		expect($o['none'])->toBe('');
		expect($o['get'])->toBe('Stopped');
		expect($o['server'])->toBe('Stopped');
	})->with(['dir', 'root']);

	it('purges an instance the device stopped returning and updates the rest', function () {
		$o = wmi_e2e_collector();

		expect($o['dropped']['result'])->toBeTrue();
		expect($o['dropped']['indexes'])->toBe(['A', 'B']);
		expect($o['dropped']['rows'])->toBe(4);
		expect($o['dropped']['present0'])->toBe(0);
		expect($o['state_b'])->toBe('Stopped');
	});

	it('keeps the cached rows when the query fails in each way', function (string $case) {
		$o = wmi_e2e_collector()[$case];

		expect($o['result'])->toBeFalse();
		expect($o['indexes'])->toBe(['A', 'B']);
		expect($o['rows'])->toBe(4);
		expect($o['present0'])->toBe(0);
	})->with(['midway', 'empty_output', 'silent_failure']);

	it('clears the cache after a successful header-only result', function () {
		$o = wmi_e2e_collector()['header_only'];

		expect($o['result'])->toBeTrue();
		expect($o['indexes'])->toBe([]);
		expect($o['rows'])->toBe(0);
		expect($o['present0'])->toBe(0);
	});

	it('indexes rows by the primary key shape', function (string $case, array $indexes, int $rows) {
		$o = wmi_e2e_collector()['key_' . $case];

		expect($o['result'])->toBeTrue();
		expect($o['indexes'])->toBe($indexes);
		expect($o['rows'])->toBe($rows);
	})->with([
		'duplicate single key keeps one row' => ['duplicate_single', ['A'], 2],
		'None with one row'                  => ['none_one_row', ['N/A'], 2],
		'None with several rows'             => ['none_many_rows', ['N/A'], 2],
		'composite key'                      => ['composite', ['A,Running', 'A,Stopped'], 4],
		'composite key with a space'         => ['composite_spaced', ['A,Running', 'A,Stopped'], 4],
		'unknown key column'                 => ['unknown_column', ['N/A'], 2],
	]);

	it('keeps the last row when two rows share a single-column key', function () {
		expect(wmi_e2e_collector()['key_duplicate_state'])->toBe('Stopped');
	});

	it('maps every namespace form to the WMI resource URI', function (string $form, string $expected) {
		expect(wmi_e2e_collector()['namespaces'][$form])->toBe('http://schemas.microsoft.com/wbem/wsman/1/wmi/' . $expected . '/*');
	})->with([
		'doubled backslash' => ['double', 'root/cimv2'],
		'single backslash'  => ['single', 'root/cimv2'],
		'empty'             => ['empty', 'root/cimv2'],
		'another namespace' => ['cluster', 'root/mscluster'],
	]);

	it('leaves the cache alone without an account or a query', function () {
		$o = wmi_e2e_collector();

		expect($o['no_account']['result'])->toBeFalse();
		expect($o['no_account']['indexes'])->toBe(['A', 'B']);
		expect($o['no_query'])->toBeFalse();
		expect($o['no_query_rows'])->toBe(4);
	});

	it('drops the cached rows of a device that no longer exists', function () {
		$o = wmi_e2e_collector()['no_host'];

		expect($o['result'])->toBeNull();
		expect($o['rows'])->toBe(0);
	});

	it('logs why a query failed', function () {
		$log = wmi_e2e_collector()['log'];

		expect($log)->toContain('WMI Query[900001] for Device[900001] failed: ERROR: WinRM returned a response that is not valid SOAP');
		expect($log)->toContain('failed: ERROR: WinRM request failed (HTTP 500): WinRM fault: Access denied');
		expect($log)->toContain('failed: ERROR: ');
	});
});

describe('poller master and child against a real Cacti', function () {
	beforeEach(function () {
		$reason = wmi_e2e_unready();

		if ($reason !== '') {
			$this->markTestSkipped($reason);
		}
	});

	/** The cache every healthy device and query ends up with. */
	$polled = ['svc' => ['A', 'B'], 'prc' => ['10', '11', '12']];

	it('does not start while a recent collector lock exists', function () {
		$o = wmi_e2e_collector()['live_lock'];

		expect($o['output'])->toContain('still running');
		expect($o['state']['locks'])->toBe(1);

		foreach ($o['state']['cache'] as $cache) {
			expect($cache)->toBe(['svc' => [], 'prc' => []]);
		}
	});

	it('clears a stale lock, polls every device and query, and records the failing pair', function () use ($polled) {
		$o = wmi_e2e_collector()['stale_lock'];

		expect($o['output'])->toContain('All Processes Complete');
		expect($o['state']['locks'])->toBe(0);
		expect($o['state']['cache']['900001'])->toBe($polled);
		expect($o['state']['cache']['900002'])->toBe($polled);
		expect($o['state']['cache']['900003'])->toBe(['svc' => [], 'prc' => $polled['prc']]);
		expect($o['last_failed'])->not->toBe('0000-00-00 00:00:00');
		expect($o['last_failed_ok'])->toBe('0000-00-00 00:00:00');
		expect($o['last_success_failed'])->toBeNull();
		expect($o['last_success_ok'])->not->toBeNull();
		expect($o['last_error'])->not->toBe('');
		expect((int) $o['consecutive_failures'])->toBe(1);
	});

	it('finds nothing due right after a run', function () {
		expect(wmi_e2e_collector()['not_due']['output'])->toContain('No Devices found this pass');
	});

	it('polls all devices whatever the concurrency setting holds', function (string $case) use ($polled) {
		$o = wmi_e2e_collector()['concurrency_' . $case];

		expect($o['status'])->toBe(0);
		expect($o['output'])->toContain('All Processes Complete');
		expect($o['state']['locks'])->toBe(0);
		expect($o['state']['cache']['900001'])->toBe($polled);
		expect($o['state']['cache']['900002'])->toBe($polled);
	})->with(['empty', 'one', 'many']);

	it('keeps waiting while a collector cannot start, then recovers once its lock is old', function () use ($polled) {
		$o = wmi_e2e_collector();

		expect($o['child_dies']['status'])->toBe(124);
		expect($o['child_dies']['state']['locks'])->toBe(3);
		expect($o['after_dead_child_live']['output'])->toContain('still running');
		expect($o['after_dead_child_live']['state']['locks'])->toBe(3);
		expect($o['after_dead_child_aged']['output'])->toContain('All Processes Complete');
		expect($o['after_dead_child_aged']['state']['locks'])->toBe(0);
		expect($o['after_dead_child_aged']['state']['cache']['900001'])->toBe($polled);
	});

	it('skips down and disabled devices and drops the cache of a down device', function () use ($polled) {
		$o = wmi_e2e_collector()['skipped_hosts'];

		expect($o['output'])->toContain("wmi-e2e-900003[127.0.0.3]");
		expect($o['output'])->not->toContain('wmi-e2e-900001');
		expect($o['output'])->not->toContain('wmi-e2e-900002');
		expect($o['state']['cache']['900001'])->toBe(['svc' => [], 'prc' => []]);
		expect($o['state']['cache']['900002'])->toBe(['svc' => [], 'prc' => []]);
	});

	it('finds nothing to poll when no query is enabled', function () {
		expect(wmi_e2e_collector()['no_enabled_query']['output'])->toContain('No Devices found this pass');
	});

	it('runs only the enabled queries of a device', function () use ($polled) {
		$o = wmi_e2e_collector()['one_query_disabled'];

		expect($o['state']['cache']['900001'])->toBe(['svc' => $polled['svc'], 'prc' => []]);
	});

	it('polls a recovered device again without waiting for the query frequency', function () use ($polled) {
		$o = wmi_e2e_collector();

		expect($o['down_cycle']['state']['cache']['900001'])->toBe(['svc' => [], 'prc' => []]);
		expect($o['recovered']['state']['cache']['900001'])->toBe($polled);
	});

	it('clears every device that is down or disabled and keeps the time of its last poll', function () use ($polled) {
		$o = wmi_e2e_collector();

		foreach ($o['all_down']['state']['cache'] as $cache) {
			expect($cache)->toBe(['svc' => [], 'prc' => []]);
		}

		expect($o['all_down']['before'])->not->toBeEmpty()
			->and($o['all_down']['after'])->toBe($o['all_down']['before']);
		expect($o['all_back']['state']['cache']['900001'])->toBe($polled);
	});

	it('gives an older install the device removal hook on the next request', function () {
		$o = wmi_e2e_collector()['old_install'];

		expect($o['hook']['function'] ?? '')->toBe('wmi_device_remove')
			->and((int) ($o['hook']['status'] ?? 0))->toBe(1)
			->and($o['orphan'])->toBe(0)
			->and($o['live'][0])->toBeGreaterThan(0)
			->and($o['live'][1])->toBe($o['live'][0]);
	});

	it('does nothing while the plugin is disabled', function () {
		$o = wmi_e2e_collector()['plugin_disabled'];

		expect($o['output'])->toContain('Collection is Down');
		expect($o['state']['cache']['900001'])->toBe(['svc' => [], 'prc' => []]);
	});

	it('polls one device when run as a child, and reports bad command lines', function () use ($polled) {
		$o = wmi_e2e_collector();

		expect($o['child_alone']['state']['cache']['900002'])->toBe($polled);
		expect($o['child_alone']['state']['cache']['900001'])->toBe(['svc' => [], 'prc' => []]);
		expect($o['child_no_id']['output'])->toContain('You must specify a Cacti host-id');
		expect($o['bad_parameter']['output'])->toContain('Invalid Parameter --bogus');
		expect($o['version']['output'])->toContain('Device WMI Poller Process, Version');
		expect($o['help']['output'])->toContain('usage:');
	});

	it('keeps the cached rows when the database refuses the result', function () {
		$o = wmi_e2e_collector()['refused'];

		expect($o['result'])->toBeFalse();
		expect($o['indexes'])->toBe(['A', 'B']);
		expect($o['present0'])->toBe(0);
	});

	it('does not wait for a collector that was killed', function () use ($polled) {
		$o = wmi_e2e_collector();

		expect($o['killed_lock']['output'])->not->toContain('still running');
		expect($o['killed_lock']['state']['cache']['900001'])->toBe($polled);
		expect($o['killed_child']['status'])->toBe(0);
		expect($o['killed_child']['output'])->toContain('All Processes Complete');
		expect($o['killed_child']['state']['locks'])->toBe(0);
	});

	it('does not mark the queries of a healthy device due when another one is down', function () {
		$o = wmi_e2e_collector()['down_cycle'];

		expect($o['healthy_before'])->toHaveCount(2)
			->and($o['healthy_after'])->toBe($o['healthy_before']);
	});
});
