#!/usr/bin/php -q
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

chdir(__DIR__);
chdir('../..');

require('./include/cli_check.php');
require_once('./lib/poller.php');
require_once('./lib/ping.php');
require_once('./plugins/wmi/includes/functions.php');

// process calling arguments
$parms = $_SERVER['argv'];
array_shift($parms);

global $debug, $start, $seed, $forcerun;

$debug          = false;
$forcerun       = false;
$mainrun        = false;
$host_id        = '';
$start          = '';
$seed           = '';
$key            = '';

if (sizeof($parms)) {
	foreach ($parms as $parameter) {
		if (strpos($parameter, '=')) {
			[$arg, $value] = explode('=', $parameter);
		} else {
			$arg   = $parameter;
			$value = '';
		}

		switch ($arg) {
			case '-d':
			case '--debug':
				$debug = true;

				break;
			case '--host-id':
				$host_id = $value;

				break;
			case '--seed':
				$seed = $value;

				break;
			case '--key':
				$key = $value;

				break;
			case '-f':
			case '--force':
				$forcerun = true;

				break;
			case '-M':
				$mainrun = true;

				break;
			case '-s':
			case '--start':
				$start = $value;

				break;
			case '--version':
			case '-V':
			case '-v':
				display_version();
				exit;
			case '--help':
			case '-H':
			case '-h':
				display_help();
				exit;
			default:
				print 'ERROR: Invalid Parameter ' . $parameter . PHP_EOL . PHP_EOL;
				display_help();
				exit;
		}
	}
}

// Check for mandatory parameters
if (!$mainrun && $host_id == '') {
	print 'FATAL: You must specify a Cacti host-id run' . PHP_EOL;
	exit;
}

// Do not process if not enabled
if (!api_plugin_is_enabled('wmi')) {
	print 'WARNING: The Host WMI Collection is Down!  Exiting' . PHP_EOL;
	exit(0);
}

if ($seed == '') {
	$seed = rand();
}

if ($start == '') {
	$start = microtime(true);
}

if ($mainrun) {
	process_all_devices();
} else {
	process_device((int) $host_id);
}

exit(0);

/**
 * Writes $message to standard output, prefixed 'DEBUG:', when this script
 * was invoked with the '-d'/'--debug' option. Called throughout this
 * script's device-processing functions to trace progress.
 *
 * @param string $message The message to print when debugging is enabled.
 *
 * @return void
 *
 * @global bool $debug Whether debug output is enabled, set from this
 *                      script's own CLI argument parsing.
 */
function debug($message) {
	global $debug;

	if ($debug) {
		print 'DEBUG: ' . trim($message) . PHP_EOL;
	}
}

/**
 * Master-run entry point: finds every enabled, up, non-disabled device
 * due for a WMI query refresh, launches a background poller_wmi.php
 * child process (bounded by the 'wmi_processes' concurrency setting) for
 * each, waits for all children to finish (tracked via the wmi_processes
 * table), optionally auto-purges cache/mapping rows for devices that no
 * longer exist, and logs overall polling statistics. Called from this
 * script's main flow when invoked with the '-M' (master) option.
 *
 * @return void
 *
 * @global float $start Set from this script's own CLI argument parsing
 *                       (or the current time); used to compute total
 *                       elapsed run time for the stats log.
 * @global int   $seed  Set from this script's own CLI argument parsing
 *                       (or a random value); used to tag/track this run's
 *                       child processes in the wmi_processes table.
 */
function process_all_devices() {
	global $start, $seed;

	print 'NOTE: Processing Hosts Begins' . PHP_EOL;

	wmi_purge_stale_processes();

	// Do not process collectors are still running
	if (db_fetch_cell('SELECT COUNT(*) FROM wmi_processes') > 0) {
		print 'WARNING: Another WMI Collector is still running!  Exiting' . PHP_EOL;
		exit(0);
	}

	/* The devices to scan will
	 *  1) Not be disabled,
	 *  2) Be linked to the host table
	 *  3) Be up and operational
	 */
	$devices = db_fetch_assoc("SELECT DISTINCT h.id AS host_id, h.description, h.hostname
        FROM host_template_wmi_query AS htwq
        LEFT JOIN host AS h
        ON htwq.host_template_id = h.host_template_id
        LEFT JOIN host_wmi_query AS hwq
        ON hwq.host_id = h.id
        AND hwq.wmi_query_id = htwq.wmi_query_id
        INNER JOIN wmi_wql_queries AS wwq
        ON wwq.id = htwq.wmi_query_id
        WHERE (UNIX_TIMESTAMP(NOW()) >= UNIX_TIMESTAMP(last_started)+frequency OR last_started IS NULL OR last_runtime < 0)
		AND h.status != 1
		AND h.disabled != 'on'
		AND wwq.enabled = 'on'
        AND wmi_account > 0");

	// Remove entries from  down and disabled devices
	db_execute("DELETE FROM host_wmi_cache
		WHERE host_id IN(
			SELECT id
			FROM host
			WHERE disabled='on'
			OR host.status=1
		)");

	// Their queries are due again as soon as they are back, as the cache is
	// empty. A negative runtime marks them; last_started stays, being the
	// "Last Poll" shown for the query.
	db_execute("UPDATE host_wmi_query AS hwq
		INNER JOIN host AS h
		ON h.id = hwq.host_id
		SET hwq.last_runtime = -1
		WHERE h.disabled = 'on'
		OR h.status = 1");

	$concurrent_processes = read_config_option('wmi_processes');

	if (empty($concurrent_processes)) {
		$concurrent_processes = 10;

		set_config_option('wmi_processes', '10');
	}

	print 'NOTE: Launching Collectors Starting' . PHP_EOL;

	$i = 0;

	if (sizeof($devices)) {
		foreach ($devices as $device) {
			while (true) {
				wmi_release_dead_collectors();

				$processes = db_fetch_cell('SELECT COUNT(*) FROM wmi_processes');

				if ($processes < $concurrent_processes) {
					// put a placeholder in place to prevent overloads on slow systems
					$key = random_int(WMI_PLACEHOLDER_KEY, 2147483647);

					db_execute_prepared('INSERT INTO wmi_processes (pid, taskid, started) VALUES (?, ?, NOW())', [$key, $seed]);

					print "NOTE: Launching WMI Collector For: '" . $device['description'] . '[' . $device['hostname'] . "]'" . PHP_EOL;

					process_background_device($device['host_id'], $seed, $key);

					usleep(10000);

					break;
				} else {
					sleep(1);
				}
			}
		}

		print 'NOTE: All WMI Devices Launched, proceeding to wait for completion' . PHP_EOL;

		// wait for all processes to end or max run time
		$wait_began = time();

		while (true) {
			$processes_left = wmi_collectors_running($seed, $wait_began);
			$pl             = db_fetch_cell('SELECT COUNT(*) FROM wmi_processes');

			if ($processes_left == 0) {
				print 'NOTE: All Processes Complete, Exiting' . PHP_EOL;

				break;
			} else {
				print "NOTE: Waiting on '$processes_left' Processes" . PHP_EOL;
				sleep(2);
			}
		}
	} else {
		print 'NOTE: No Devices found this pass to launch' . PHP_EOL;
	}

	if (read_config_option('wmi_autopurge') == 'on') {
		print 'NOTE: Auto Purging Devices' . PHP_EOL;

		$dead_devices = db_fetch_assoc('SELECT host_id
			FROM host_wmi_cache AS hwc
			LEFT JOIN host
			ON host.id = hwc.host_id
			WHERE host.id IS NULL');

		if (sizeof($dead_devices)) {
			foreach ($dead_devices as $device) {
				db_execute_prepared('DELETE FROM host_wmi_cache WHERE host_id = ?', [$device['host_id']]);
				db_execute_prepared('DELETE FROM host_wmi_query WHERE host_id = ?', [$device['host_id']]);
				print "Purged WMI Device with ID '" . $device['host_id'] . "'" . PHP_EOL;
			}
		}
	}

	// take time and log performance data
	$end = microtime(true);

	$cacti_stats = sprintf(
		'Time:%01.2f ' .
		'Processes:%s ' .
		'Devices:%s',
		$end - $start,
		$concurrent_processes,
		cacti_sizeof($devices));

	// log to the database
	set_config_option('stats_wmi', $cacti_stats);

	// log to the logfile
	cacti_log('WMI STATS: ' . $cacti_stats , true, 'SYSTEM');

	print "NOTE: Device WMI Polling Completed, $cacti_stats" . PHP_EOL;
}

/**
 * Launches a background poller_wmi.php child process to poll a single
 * device's WMI queries, passing along the master run's shared seed/start
 * time and the device's process-lock placeholder key. Called from
 * process_all_devices() for each device due for a WMI query refresh.
 *
 * @param int $host_id The Cacti host id to poll in the background.
 * @param int $seed    The master run's shared task/seed identifier,
 *                     used to track this run's child processes.
 * @param int $key     The wmi_processes placeholder row's pid value to
 *                     replace once the child process starts.
 *
 * @return void
 *
 * @global array  $config    Cacti global configuration array; used to
 *                            locate the PHP binary and this script.
 * @global bool   $debug     Whether debug output is enabled, propagated
 *                            to the child process.
 * @global float  $start     The master run's shared start time,
 *                            propagated to the child process.
 * @global bool   $forcerun  Whether a forced run was requested,
 *                            propagated to the child process.
 */
function process_background_device($host_id, $seed, $key) {
	global $config, $debug, $start, $forcerun;

	exec_background(read_config_option('path_php_binary'),' -q ' .
		$config['base_path'] . '/plugins/wmi/poller_wmi.php' .
		' --host-id=' . $host_id .
		' --start=' . $start .
		' --seed=' . $seed .
		' --key=' . $key .
		($forcerun ? ' --force' : '') .
		($debug ? ' --debug' : ''));
}

/**
 * Child-process entry point: runs every WMI query due for a single
 * device (via run_store_wmi_query()), recording each query's last-run
 * time, runtime, and failure status in host_wmi_query, then releases this
 * process's lock row in wmi_processes. Called from this script's main
 * flow when invoked with '--host-id=N' (i.e. as a background child of
 * process_background_device()).
 *
 * @param int $host_id The Cacti host id to poll.
 *
 * @return void
 *
 * @global array  $config       Reserved/declared for parity with other
 *                               device-processing functions; not used
 *                               directly here.
 * @global float  $start        Reserved/declared for parity with other
 *                               device-processing functions; not used
 *                               directly here.
 * @global int    $seed         The current run's shared task identifier,
 *                               used to release this device's process
 *                               lock row.
 * @global int    $key          This device's wmi_processes placeholder
 *                               pid value, replaced with the real pid at
 *                               the start of processing.
 * @global int    $snmp_errors  Reserved/declared for parity with other
 *                               device-processing functions; not used
 *                               directly here.
 */
function process_device($host_id) {
	global $config, $start, $seed, $key, $snmp_errors;

	$wmi_errors = 0;

	$queries_to_run = db_fetch_assoc_prepared('SELECT h.id, h.wmi_account, htwq.wmi_query_id, wwq.*
		FROM host_template_wmi_query AS htwq
		LEFT JOIN host AS h
		ON htwq.host_template_id = h.host_template_id
		LEFT JOIN host_wmi_query AS hwq
		ON hwq.host_id = h.id
		AND hwq.wmi_query_id = htwq.wmi_query_id
		INNER JOIN wmi_wql_queries AS wwq
		ON wwq.id = htwq.wmi_query_id
		WHERE (UNIX_TIMESTAMP(NOW()) >= UNIX_TIMESTAMP(last_started)+frequency OR last_started IS NULL OR last_runtime < 0)
		AND h.id = ?
		AND wwq.enabled = \'on\'
		AND wmi_account > 0',
		[$host_id]);

	// remove the key process and insert the set a process lock
	db_execute_prepared('REPLACE INTO wmi_processes (pid, taskid) VALUES (?, ?)', [getmypid(), $seed]);
	db_execute_prepared('DELETE FROM wmi_processes WHERE pid = ? AND taskid = ?', [$key, $seed]);

	// last_started is compared with NOW() in SQL, so take the time from the
	// database clock: PHP and the database session may use different time zones.
	$qstart = db_fetch_cell('SELECT NOW()');

	if (cacti_sizeof($queries_to_run)) {
		foreach ($queries_to_run as $q) {
			$qmstart = microtime(true);

			cacti_log('NOTE: Executing WMI Query[' . $q['wmi_query_id'] . "] for Device [$host_id].", false, 'WMI', POLLER_VERBOSITY_MEDIUM);

			$run_before = db_fetch_row_prepared('SELECT *
				FROM host_wmi_query
				WHERE host_id = ?
				AND wmi_query_id = ?',
				[$host_id, $q['wmi_query_id']]);

			$run_before = is_array($run_before) ? $run_before : [];

			if (!cacti_sizeof($run_before)) {
				$last_failed = '0000-00-00 00:00:00';
				$last_success = null;
				$failure_count = 0;
				$timeout_count = 0;
			} else {
				$last_failed   = $run_before['last_failed'];
				$last_success  = $run_before['last_success'] ?? null;
				$failure_count = (int) ($run_before['consecutive_failures'] ?? 0);
				$timeout_count = (int) ($run_before['timeout_count'] ?? 0);
			}

			// Run the query and store the data
			$query_error = null;
			$status = run_store_wmi_query($host_id, $q['wmi_query_id'], null, $query_error) ? 0 : 1;

			$qmend = microtime(true);

			if ($status != 0) {
				$last_failed = $qstart;
				$failure_count++;
				$wmi_errors++;

				if (preg_match('/timed? ?out|did not finish within/i', (string) $query_error)) {
					$timeout_count++;
				}

				cacti_log('WARNING: Errored WMI Query[' . $q['wmi_query_id'] . "] for Device [$host_id] in " . round($qmend - $qmstart, 2) . ' seconds.', false, 'WMI');
			} else {
				$last_success = $qstart;
				$failure_count = 0;
				$query_error = '';

				cacti_log('NOTE: Finished WMI Query[' . $q['wmi_query_id'] . "] for Device [$host_id] in " . round($qmend - $qmstart, 2) . ' seconds.', false, 'WMI', POLLER_VERBOSITY_MEDIUM);
			}

			db_execute_prepared('REPLACE INTO host_wmi_query
				(host_id, wmi_query_id, sort_field, title_format, last_started, last_runtime, last_failed, last_success, last_error, consecutive_failures, timeout_count)
				VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
				[$host_id, $q['wmi_query_id'], '', '', $qstart, ($qmend - $qmstart), $last_failed, $last_success, substr((string) $query_error, 0, 1024), $failure_count, $timeout_count]
			);
		}
	} else {
		cacti_log("NOTE: WMI Device[$host_id] had no WMI Queries to run this cycle.", false, 'WMI', POLLER_VERBOSITY_MEDIUM);
	}

	// remove the process lock
	db_execute_prepared('DELETE FROM wmi_processes WHERE pid = ?', [getmypid()]);

	if ($wmi_errors > 0) {
		cacti_log("WARNING: WMI Device[$host_id] experienced $wmi_errors WMI Errors while performing data collection.  Increase logging to HIGH for this device to see the errors.", false, 'WMI');
	}
}

/**
 * Prints this script's name, plugin version, and copyright banner.
 * Called from this script's own CLI argument parsing when
 * '--version'/'-V'/'-v' is passed, and from display_help() before
 * printing usage text.
 *
 * @return void
 *
 * @global array $config Cacti global configuration array; used to load
 *                        this plugin's setup.php if needed to determine
 *                        the plugin version.
 */
function display_version() {
	global $config;

	if (!function_exists('plugin_wmi_version')) {
		require_once($config['base_path'] . '/plugins/wmi/setup.php');
	}

	$info = plugin_wmi_version();

	if (!isset($info['version'])) {
		cacti_log('ERROR: WMI plugin INFO file is missing required fields, skipping version display', false, 'WMI');

		return;
	}

	print 'Device WMI Poller Process, Version ' . $info['version'] . ', ' . COPYRIGHT_YEARS . PHP_EOL;
}

/**
 * Prints this script's usage/help text for both master and child process
 * invocations. Called from this script's own CLI argument parsing when
 * '--help'/'-H'/'-h' is passed.
 *
 * @return void
 */
function display_help() {
	display_version();

	print PHP_EOL;
	print 'The Device WMI poller process script for Cacti.' . PHP_EOL . PHP_EOL;
	print 'usage:' . PHP_EOL;
	print 'master process: poller_wmi.php [-M] [-f] [-d]' . PHP_EOL;
	print 'child  process: poller_wmi.php --host-id=N [--seed=N] [-f] [-d]' . PHP_EOL . PHP_EOL;
}
