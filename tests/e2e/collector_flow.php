<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Drives the cache refresh and the poller_wmi.php master and child against a
 * real Cacti installation and its database, with a stand-in WinRM HTTPS
 * listener (tests/support/fake_winrm_server.php) for the Windows hosts. Run by collector_flow_test.php in its own
 * process; prints one JSON document of observations on the last line.
 *
 * tests/ ships inside the plugin directory, so this file must do nothing when
 * a web server runs it. It needs the CLI and a work directory that the test
 * process names and creates; it takes no path or command from a request.
 */
$work = getenv('WMI_E2E_WORKDIR');

if (PHP_SAPI !== 'cli' || getenv('WMI_E2E') !== '1' || $work === false || !is_dir($work)) {
	http_response_code(404);

	exit;
}

require_once __DIR__ . '/e2e_common.php';

wmi_e2e_boot();

$root = $GLOBALS['wmi_e2e']['root'];
$out  = [];

const HOST_A    = 900001;
const HOST_B    = 900002;
const HOST_C    = 900003;
const QUERY_SVC = 900001;
const QUERY_PRC = 900002;
const TEMPLATE  = 900001;
const ACCOUNT   = 900001;

$svc_header = ['Name', 'State'];

wmi_e2e_add_account(ACCOUNT, 'e2e', 'dom\\user', 'pw');
wmi_e2e_add_host(HOST_A, TEMPLATE, ACCOUNT, '127.0.0.1');
wmi_e2e_add_query(QUERY_SVC, 'e2e-svc', 'root\\\\CIMV2', 'SELECT Name,State FROM Win32_Service', 'Name');

/**
 * Run the refresh quietly and report the outcome with the cache state.
 *
 * @return array<string, mixed>
 */
function refresh(int $host = HOST_A, int $query = QUERY_SVC): array {
	$result = wmi_e2e_quiet(fn () => run_store_wmi_query($host, $query));

	return [
		'result'   => $result,
		'indexes'  => wmi_e2e_cached($host, $query),
		'rows'     => wmi_e2e_cache_count($host, $query),
		'present0' => (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM host_wmi_cache WHERE host_id = ? AND wmi_query_id = ? AND present = 0', [$host, $query]),
		'soap'     => wmi_e2e_last_soap(),
	];
}

// First refresh caches every row.
wmi_e2e_answer(wmi_e2e_result('Win32_Service', $svc_header, [['A', 'Running'], ['B', 'Running'], ['C', 'Stopped']]) + ['page' => 2]);
$out['first'] = refresh();
$out['first_ntlm'] = wmi_e2e_last_ntlm();
$out['first_operations'] = array_column(wmi_e2e_soap_calls(), 'action');

// The script-server scripts, run from the command line, against the same data.
$script = function (string $file, array $arguments) use ($root): string {
	$lines = [];

	exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/plugins/wmi/' . $file) . ' ' . implode(' ', array_map('escapeshellarg', $arguments)) . ' 2>&1', $lines);

	return implode("\n", $lines);
};

foreach (['dir' => 'script/wmi-script.php', 'root' => 'wmi_script.php'] as $label => $file) {
	$out['script_' . $label] = [
		'index' => $script($file, ['127.0.0.1', (string) HOST_A, 'e2e-svc', 'query', 'index']),
		'pair'  => $script($file, ['127.0.0.1', (string) HOST_A, 'e2e-svc', 'query', 'State', 'C']),
		'list'  => $script($file, ['127.0.0.1', (string) HOST_A, 'e2e-svc', 'index']),
		'none'  => $script($file, ['127.0.0.1', (string) HOST_A, 'no-such-query', 'query', 'index']),
		'get'   => $script($file, ['127.0.0.1', (string) HOST_A, 'e2e-svc', 'get', 'State', 'C']),
	];

	// The same value through Cacti's script server, which is how the poller asks for it.
	$request = $root . '/plugins/wmi/' . $file . ' wmi_script 127.0.0.1 ' . HOST_A . ' e2e-svc get State C';
	$lines   = [];

	exec('printf ' . escapeshellarg('%s\nquit\n') . ' ' . escapeshellarg($request) . ' | ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/script_server.php') . ' 2>/dev/null', $lines);

	$out['script_' . $label]['server'] = (string) ($lines[1] ?? '');
}

// The device drops an instance, which is purged.
wmi_e2e_answer(wmi_e2e_result('Win32_Service', $svc_header, [['A', 'Running'], ['B', 'Stopped']]));
$out['dropped'] = refresh();
$out['state_b'] = db_fetch_cell_prepared("SELECT field_value FROM host_wmi_cache WHERE host_id = ? AND wmi_query_id = ? AND field_name = 'State' AND wmi_index = 'B'", [HOST_A, QUERY_SVC]);

// A result the database refuses leaves the cached rows as they were.
db_execute("CREATE TRIGGER wmi_e2e_refuse BEFORE INSERT ON host_wmi_cache FOR EACH ROW
	IF NEW.field_value = 'refuse' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused'; END IF");
wmi_e2e_answer(wmi_e2e_result('Win32_Service', $svc_header, [['A', 'refuse']]));
$out['refused'] = refresh();
db_execute('DROP TRIGGER wmi_e2e_refuse');

// Failures keep the cached rows: a WMI fault, an empty 200 reply that is not
// SOAP, and an HTTP error without a body. A successful empty enumeration is
// authoritative and clears the cache.
wmi_e2e_answer(['fault' => 'Access denied']);
$out['midway'] = refresh();

wmi_e2e_answer(['raw' => '', 'status' => 200]);
$out['empty_output'] = refresh();

wmi_e2e_answer(['raw' => '', 'status' => 500]);
$out['silent_failure'] = refresh();

wmi_e2e_answer(wmi_e2e_result('Win32_Service', $svc_header, []));
$out['header_only'] = refresh();

// Primary key shapes: duplicate values of a single key, None with one and
// with several rows, a composite key with and without spaces, and one naming
// a column the result does not have.
$key_cases = [
	'duplicate_single' => ['Name', [['A', 'Running'], ['A', 'Stopped']]],
	'none_one_row'     => ['None', [['A', 'Running']]],
	'none_many_rows'   => ['None', [['A', 'Running'], ['B', 'Running']]],
	'composite'        => ['Name,State', [['A', 'Running'], ['A', 'Stopped']]],
	'composite_spaced' => ['Name, State', [['A', 'Running'], ['A', 'Stopped']]],
	'unknown_column'   => ['Name,Nope', [['A', 'Running'], ['B', 'Running']]],
];

foreach ($key_cases as $label => [$key, $rows]) {
	db_execute_prepared('UPDATE wmi_wql_queries SET primary_key = ? WHERE id = ?', [$key, QUERY_SVC]);
	db_execute_prepared('DELETE FROM host_wmi_cache WHERE host_id = ?', [HOST_A]);
	wmi_e2e_answer(wmi_e2e_result('Win32_Service', $svc_header, $rows));

	$out['key_' . $label] = refresh();
}

db_execute_prepared('UPDATE wmi_wql_queries SET primary_key = ? WHERE id = ?', ['Name', QUERY_SVC]);
db_execute_prepared('DELETE FROM host_wmi_cache WHERE host_id = ?', [HOST_A]);
wmi_e2e_answer(wmi_e2e_result('Win32_Service', $svc_header, [['A', 'Running'], ['A', 'Stopped']]));
refresh();
$out['key_duplicate_state'] = db_fetch_cell_prepared("SELECT field_value FROM host_wmi_cache WHERE host_id = ? AND wmi_query_id = ? AND field_name = 'State'", [HOST_A, QUERY_SVC]);

// Namespace forms as they reach WinRM, in the resource URI.
$out['namespaces'] = [];

foreach (['double' => 'root\\\\CIMV2', 'single' => 'root\\CIMV2', 'empty' => '', 'cluster' => 'root\\\\MSCluster'] as $label => $namespace) {
	db_execute_prepared('UPDATE wmi_wql_queries SET namespace = ? WHERE id = ?', [$namespace, QUERY_SVC]);
	wmi_e2e_answer(wmi_e2e_result('Win32_Service', $svc_header, [['A', 'Running']]));
	refresh();

	$out['namespaces'][$label] = wmi_e2e_last_soap()['resource'] ?? '';
}

db_execute_prepared('UPDATE wmi_wql_queries SET namespace = ? WHERE id = ?', ['root\\\\CIMV2', QUERY_SVC]);

// Account, query and host problems leave the cache alone or clear it.
wmi_e2e_answer(wmi_e2e_result('Win32_Service', $svc_header, [['A', 'Running'], ['B', 'Running']]));
db_execute_prepared('DELETE FROM host_wmi_cache WHERE host_id = ?', [HOST_A]);
refresh();

db_execute_prepared('UPDATE host SET wmi_account = 0 WHERE id = ?', [HOST_A]);
$out['no_account'] = refresh();
db_execute_prepared('UPDATE host SET wmi_account = ? WHERE id = ?', [ACCOUNT, HOST_A]);

$out['no_query'] = wmi_e2e_quiet(fn () => run_store_wmi_query(HOST_A, QUERY_SVC + 50));
$out['no_query_rows'] = wmi_e2e_cache_count(HOST_A, QUERY_SVC);

db_execute_prepared('DELETE FROM host WHERE id = ?', [HOST_A]);
$out['no_host'] = refresh();

$out['log'] = wmi_e2e_log_since_boot();

// Poller: three hosts, two queries, one failing host/query pair.
db_execute_prepared('DELETE FROM host_wmi_cache WHERE host_id >= ?', [HOST_A]);
db_execute_prepared('DELETE FROM wmi_wql_queries WHERE id >= ?', [QUERY_SVC]);
wmi_e2e_add_query(QUERY_SVC, 'e2e-svc', 'root\\\\CIMV2', 'SELECT Name,State FROM Win32_Service', 'Name', 3600);
wmi_e2e_add_query(QUERY_PRC, 'e2e-prc', 'root\\\\CIMV2', 'SELECT ProcessId,Name FROM Win32_Process', 'ProcessId', 3600);
wmi_e2e_link_template(TEMPLATE, QUERY_SVC);
wmi_e2e_link_template(TEMPLATE, QUERY_PRC);

$hosts = [HOST_A => '127.0.0.1', HOST_B => '127.0.0.2', HOST_C => '127.0.0.3'];

foreach ($hosts as $id => $name) {
	wmi_e2e_add_host($id, TEMPLATE, ACCOUNT, $name);
}

$services  = wmi_e2e_result('Win32_Service', $svc_header, [['A', 'Running'], ['B', 'Running']]);
$processes = wmi_e2e_result('Win32_Process', ['ProcessId', 'Name'], [['10', 'sys'], ['11', 'app'], ['12', 'db']]);

wmi_e2e_answer([], [
	['match' => '127.0.0.3:' . wmi_e2e_winrm_port() . ' SELECT Name,State', 'fault' => 'Access denied'],
	['match' => 'Win32_Service'] + $services,
	['match' => 'Win32_Process'] + $processes,
]);

$php    = escapeshellarg(PHP_BINARY);
$script = escapeshellarg($root . '/plugins/wmi/poller_wmi.php');
$has_timeout = trim((string) shell_exec('command -v timeout')) !== '';

/**
 * Run the poller and return its output and exit status.
 *
 * @return array{output: string, status: int}
 */
$poller = function (string $arguments, int $seconds = 120) use ($php, $script, $has_timeout): array {
	$lines  = [];
	$status = 0;

	exec(($has_timeout ? 'timeout ' . $seconds . ' ' : '') . $php . ' ' . $script . ' ' . $arguments . ' 2>&1', $lines, $status);

	return ['output' => implode("\n", $lines), 'status' => $status];
};

$poll_state = function () use ($hosts): array {
	$state = ['locks' => (int) db_fetch_cell('SELECT COUNT(*) FROM wmi_processes'), 'cache' => []];

	foreach (array_keys($hosts) as $id) {
		$state['cache'][$id] = [
			'svc' => wmi_e2e_cached($id, QUERY_SVC),
			'prc' => array_column(db_fetch_assoc_prepared("SELECT DISTINCT wmi_index FROM host_wmi_cache WHERE host_id = ? AND wmi_query_id = ? AND field_name = 'Name' ORDER BY wmi_index", [$id, QUERY_PRC]), 'wmi_index'),
		];
	}

	return $state;
};

$reset = function () use ($hosts): void {
	db_execute_prepared('DELETE FROM host_wmi_cache WHERE host_id >= ?', [HOST_A]);
	db_execute_prepared('DELETE FROM host_wmi_query WHERE host_id >= ?', [HOST_A]);
	db_execute('DELETE FROM wmi_processes');
	db_execute_prepared('UPDATE host SET status = 3, disabled = ? WHERE id >= ?', ['', HOST_A]);
	db_execute_prepared('UPDATE wmi_wql_queries SET enabled = ? WHERE id >= ?', ['on', QUERY_SVC]);
	db_execute_prepared('UPDATE plugin_config SET status = 1 WHERE directory = ?', ['wmi']);
};

// A recent lock blocks the run.
$reset();
db_execute('INSERT INTO wmi_processes (pid, taskid, started) VALUES (1, 1, NOW())');
$out['live_lock'] = $poller('-M') + ['state' => $poll_state()];

// A stale lock is cleared, and the setting being absent still launches the
// collectors.
$reset();
db_execute_prepared('DELETE FROM settings WHERE name = ?', ['wmi_processes']);
db_execute('INSERT INTO wmi_processes (pid, taskid, started) VALUES (1, 1, DATE_SUB(NOW(), INTERVAL 2 HOUR))');
$out['stale_lock'] = $poller('-M') + ['state' => $poll_state()];
$out['stale_lock']['last_failed'] = db_fetch_cell_prepared('SELECT last_failed FROM host_wmi_query WHERE host_id = ? AND wmi_query_id = ?', [HOST_C, QUERY_SVC]);
$out['stale_lock']['last_failed_ok'] = db_fetch_cell_prepared('SELECT last_failed FROM host_wmi_query WHERE host_id = ? AND wmi_query_id = ?', [HOST_A, QUERY_SVC]);
$out['stale_lock']['last_success_failed'] = db_fetch_cell_prepared('SELECT last_success FROM host_wmi_query WHERE host_id = ? AND wmi_query_id = ?', [HOST_C, QUERY_SVC]);
$out['stale_lock']['last_success_ok'] = db_fetch_cell_prepared('SELECT last_success FROM host_wmi_query WHERE host_id = ? AND wmi_query_id = ?', [HOST_A, QUERY_SVC]);
$out['stale_lock']['last_error'] = db_fetch_cell_prepared('SELECT last_error FROM host_wmi_query WHERE host_id = ? AND wmi_query_id = ?', [HOST_C, QUERY_SVC]);
$out['stale_lock']['consecutive_failures'] = db_fetch_cell_prepared('SELECT consecutive_failures FROM host_wmi_query WHERE host_id = ? AND wmi_query_id = ?', [HOST_C, QUERY_SVC]);

// A second run right away finds nothing due.
$out['not_due'] = $poller('-M');

// Concurrency settings: empty string, one process, a larger value.
foreach (['empty' => '', 'one' => '1', 'many' => '8'] as $label => $value) {
	$reset();
	db_execute_prepared('REPLACE INTO settings (name, value) VALUES (?, ?)', ['wmi_processes', $value]);
	$out['concurrency_' . $label] = $poller('-M') + ['state' => $poll_state()];
}

// A collector that cannot start leaves its placeholder row. The master keeps
// waiting, the next run sees a live lock, and once the row is old it is
// cleared and the devices are polled.
$reset();
db_execute_prepared('REPLACE INTO settings (name, value) VALUES (?, ?)', ['path_php_binary', '/bin/false']);
$out['child_dies'] = $poller('-M', 8) + ['state' => $poll_state()];
db_execute_prepared('REPLACE INTO settings (name, value) VALUES (?, ?)', ['path_php_binary', $GLOBALS['wmi_e2e']['saved']['path_php_binary'] ?: PHP_BINARY]);
$out['after_dead_child_live'] = $poller('-M') + ['state' => $poll_state()];
db_execute('UPDATE wmi_processes SET started = DATE_SUB(NOW(), INTERVAL 2 HOUR)');
$out['after_dead_child_aged'] = $poller('-M') + ['state' => $poll_state()];

// A lock left by a collector that was killed does not block the next run.
$reset();
db_execute_prepared('INSERT INTO wmi_processes (pid, taskid, started) VALUES (?, 1, NOW())', [(int) shell_exec('echo $$')]);
$out['killed_lock'] = $poller('-M') + ['state' => $poll_state()];

// Collectors killed while the master waits for them do not hold it up, also
// when only one may run at a time.
$reset();
$killed = tempnam(sys_get_temp_dir(), 'wmik');
file_put_contents($killed, "#!" . PHP_BINARY . "\n<?php\n"
	. 'require ' . var_export($root . '/include/cli_check.php', true) . ";\n"
	. "preg_match('/--seed=(\\d+) --key=(\\d+)/', implode(' ', \$_SERVER['argv']), \$m);\n"
	. "db_execute_prepared('REPLACE INTO wmi_processes (pid, taskid) VALUES (?, ?)', [getmypid(), \$m[1]]);\n"
	. "db_execute_prepared('DELETE FROM wmi_processes WHERE pid = ?', [\$m[2]]);\n"
	. "posix_kill(getmypid(), 9);\n");
chmod($killed, 0755);
db_execute_prepared('REPLACE INTO settings (name, value) VALUES (?, ?)', ['path_php_binary', $killed]);
db_execute_prepared('REPLACE INTO settings (name, value) VALUES (?, ?)', ['wmi_processes', '1']);
$out['killed_child'] = $poller('-M', 40) + ['state' => $poll_state()];
db_execute_prepared('REPLACE INTO settings (name, value) VALUES (?, ?)', ['path_php_binary', $GLOBALS['wmi_e2e']['saved']['path_php_binary'] ?: PHP_BINARY]);
unlink($killed);

// Devices that are down, disabled or without an enabled query are skipped,
// and the cache of a down device is dropped.
$reset();
db_execute_prepared('UPDATE host SET status = 1 WHERE id = ?', [HOST_A]);
db_execute_prepared('UPDATE host SET disabled = ? WHERE id = ?', ['on', HOST_B]);
db_execute_prepared("INSERT INTO host_wmi_cache (host_id, wmi_query_id, field_name, field_value, wmi_index, present) VALUES (?, ?, 'Name', 'old', 'old', 1)", [HOST_A, QUERY_SVC]);
$out['skipped_hosts'] = $poller('-M') + ['state' => $poll_state()];

$reset();
db_execute_prepared('UPDATE wmi_wql_queries SET enabled = ? WHERE id >= ?', ['', QUERY_SVC]);
$out['no_enabled_query'] = $poller('-M') + ['state' => $poll_state()];

// One query of the template disabled.
$reset();
db_execute_prepared('UPDATE wmi_wql_queries SET enabled = ? WHERE id = ?', ['', QUERY_PRC]);
$out['one_query_disabled'] = $poller('-M') + ['state' => $poll_state()];

// A device that was down for one cycle is polled again as soon as it is back,
// long before the query frequency has passed.
$reset();
$poller('-M');
$healthy = fn (): array => db_fetch_assoc_prepared('SELECT wmi_query_id, last_runtime, last_started FROM host_wmi_query WHERE host_id = ? ORDER BY wmi_query_id', [HOST_B]);
$healthy_before = $healthy();
db_execute_prepared('UPDATE host SET status = 1 WHERE id = ?', [HOST_A]);
$poller('-M');
$out['down_cycle'] = ['state' => $poll_state(), 'healthy_before' => $healthy_before, 'healthy_after' => $healthy()];
db_execute_prepared('UPDATE host SET status = 3 WHERE id = ?', [HOST_A]);
$out['recovered'] = $poller('-M') + ['state' => $poll_state()];

// Every device down or disabled at once: nothing is launched, yet each one is
// cleared and due again, and the time of its last poll stays.
$last_polls = fn (): array => db_fetch_assoc_prepared('SELECT host_id, wmi_query_id, last_started FROM host_wmi_query WHERE host_id >= ? ORDER BY host_id, wmi_query_id', [HOST_A]);
$reset();
$poller('-M');
$before = $last_polls();
db_execute_prepared('UPDATE host SET status = 1 WHERE id IN (?, ?)', [HOST_A, HOST_C]);
db_execute_prepared('UPDATE host SET disabled = ? WHERE id = ?', ['on', HOST_B]);
$out['all_down'] = $poller('-M') + ['state' => $poll_state(), 'before' => $before, 'after' => $last_polls()];
db_execute_prepared('UPDATE host SET status = 3, disabled = ? WHERE id >= ?', ['', HOST_A]);
$out['all_back'] = $poller('-M') + ['state' => $poll_state()];

// An install made before the device_remove hook existed: the next request
// registers it and drops rows of deleted devices, keeping the others.
$reset();
$poller('-M');
$rows = fn (int $host): int => (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM host_wmi_cache WHERE host_id = ?', [$host])
	+ (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM host_wmi_query WHERE host_id = ?', [$host]);
db_execute_prepared("INSERT INTO host_wmi_cache (host_id, wmi_query_id, field_name, field_value, wmi_index, present) VALUES (?, ?, 'Name', 'old', 'old', 1)", [HOST_C + 1, QUERY_SVC]);
db_execute_prepared('INSERT INTO host_wmi_query (host_id, wmi_query_id) VALUES (?, ?)', [HOST_C + 1, QUERY_SVC]);
db_execute_prepared('DELETE FROM plugin_hooks WHERE name = ? AND hook = ?', ['wmi', 'device_remove']);
$live = $rows(HOST_A);
exec($php . ' -r ' . escapeshellarg('require ' . var_export($root . '/include/cli_check.php', true) . ';') . ' 2>&1');
$out['old_install'] = [
	'hook'   => db_fetch_row_prepared('SELECT `function`, status FROM plugin_hooks WHERE name = ? AND hook = ?', ['wmi', 'device_remove']),
	'orphan' => $rows(HOST_C + 1),
	'live'   => [$live, $rows(HOST_A)],
];

// The plugin disabled in Plugin Management.
$reset();
db_execute_prepared('UPDATE plugin_config SET status = 0 WHERE directory = ?', ['wmi']);
$out['plugin_disabled'] = $poller('-M') + ['state' => $poll_state()];

// A child run by itself, and the command line.
$reset();
$out['child_alone']    = $poller('--host-id=' . HOST_B . ' --debug --force') + ['state' => $poll_state()];
$out['child_no_id']    = $poller('');
$out['bad_parameter']  = $poller('--bogus');
$out['version']        = $poller('--version');
$out['help']           = $poller('--help');

$out['log_after'] = wmi_e2e_log_since_boot();

print "\n" . json_encode($out) . "\n";
