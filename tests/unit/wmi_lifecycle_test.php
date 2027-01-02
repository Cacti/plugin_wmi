<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for plugin_wmi_version() and the plugin lifecycle
 * contract wrappers (plugin_wmi_check_config/upgrade,
 * plugin_wmi_setup_tables) in setup.php.
 *
 * plugin_wmi_uninstall() is intentionally NOT covered here: it
 * unconditionally include_once()s Cacti core's real lib/api_data_source.php
 * and lib/api_graph.php, which is unsafe to load against this suite's
 * stubs (no real Cacti checkout available).
 */

beforeAll(function () {
	require_once __DIR__ . '/../../includes/database.php';
	require_once __DIR__ . '/../../setup.php';
});

beforeEach(function () {
	$GLOBALS['__test_db_calls']         = array();
	$GLOBALS['__test_add_column_calls'] = array();
	$GLOBALS['__test_sql_save_calls']   = array();
});

it('parses the plugin INFO file into an info array', function () {
	$info = plugin_wmi_version();

	expect($info)->toBeArray();
	expect($info)->toHaveKey('name');
	expect($info)->toHaveKey('version');
	expect($info['name'])->toBe('wmi');
});

it('requires PHP 8.2 or later before enabling WMI', function () {
	expect(plugin_wmi_check_config())->toBe(version_compare(PHP_VERSION, '8.2.0', '>='));
});

it('runs idempotent schema provisioning during upgrade', function () {
	// Sandbox base_path so the upgrade-time prune (wmi_prune_files)
	// runs against an empty temp tree, never the real checkout.
	$restore = $GLOBALS['config']['base_path'];
	$GLOBALS['config']['base_path'] = sys_get_temp_dir() . '/wmi-upg-' . uniqid();

	try {
		expect(plugin_wmi_upgrade())->toBeTrue();
		expect($GLOBALS['__test_add_column_calls'])->toHaveCount(9);
	} finally {
		$GLOBALS['config']['base_path'] = $restore;
	}
});

it('adds the wmi_account column and creates every table', function () {
	plugin_wmi_setup_tables();

	expect($GLOBALS['__test_add_column_calls'])->toHaveCount(9);
	expect($GLOBALS['__test_add_column_calls'][0]['plugin'])->toBe('wmi');
	expect($GLOBALS['__test_add_column_calls'][0]['table'])->toBe('host');
	expect($GLOBALS['__test_add_column_calls'][0]['data']['name'])->toBe('wmi_account');

	$creates = array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] === 'db_execute' && stripos($call['sql'], 'CREATE TABLE IF NOT EXISTS') !== false;
	});

	expect($creates)->toHaveCount(7);
	$schema = implode("\n", array_column($creates, 'sql'));
	expect($schema)->toContain('`winrm_ssl` varchar(8)');
	expect($schema)->toContain('`last_success` timestamp NULL');
	expect($schema)->toContain('`consecutive_failures` int(10) unsigned');
});

it('seeds both WMI data_input rows when they are not already present', function () {
	plugin_wmi_setup_tables();

	expect($GLOBALS['__test_sql_save_calls'])->toHaveCount(2);
	expect($GLOBALS['__test_sql_save_calls'][0]['table'])->toBe('data_input');
	expect($GLOBALS['__test_sql_save_calls'][0]['array']['hash'])->toBe('4af550dfe8b451579054d038ad62ba3e');
	expect($GLOBALS['__test_sql_save_calls'][1]['array']['hash'])->toBe('42e584b81075f6ad6556e62afc509179');

	$inserts = array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] === 'db_execute' && stripos($call['sql'], 'INSERT INTO `data_input_fields`') !== false;
	});

	// 2 fields for the non-indexed query, 4 for the indexed query.
	expect($inserts)->toHaveCount(6);
});

it('device_new hook loads the relocated library and returns its payload unchanged', function () {
	$save = array('id' => 123);

	expect(wmi_api_device_new($save))->toBe($save);
});

it('removes the cache and run history of deleted devices', function () {
	$ids = array(7, '8', 'x', 0);

	expect(wmi_device_remove($ids))->toBe($ids);

	$calls = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($c) => $c['fn'] === 'db_execute_prepared'));

	expect(array_column($calls, 'sql'))->toBe(array(
		'DELETE FROM host_wmi_cache WHERE host_id IN (?, ?)',
		'DELETE FROM host_wmi_query WHERE host_id IN (?, ?)',
	))->and($calls[0]['params'])->toBe(array(7, 8));
});

it('runs no query when no device id is given', function () {
	expect(wmi_device_remove(array()))->toBe(array());
	expect($GLOBALS['__test_db_calls'])->toBe(array());
});

it('registers the device removal hook and drops orphaned rows on upgrade', function () {
	$GLOBALS['__test_registered_hooks'] = array();

	$restore = $GLOBALS['config']['base_path'];
	$GLOBALS['config']['base_path'] = sys_get_temp_dir() . '/wmi-upg-' . uniqid();

	try {
		plugin_wmi_upgrade();
	} finally {
		$GLOBALS['config']['base_path'] = $restore;
	}

	expect(array_column($GLOBALS['__test_registered_hooks'], 'hook'))->toContain('device_remove');

	$sql = implode("\n", array_column($GLOBALS['__test_db_calls'], 'sql'));

	expect($sql)->toContain('DELETE c FROM host_wmi_cache AS c')
		->toContain('DELETE q FROM host_wmi_query AS q');
});

it('registers the missing hooks from config_arrays on the main poller only', function (int $poller_id, string $hooks, bool $registers) {
	$GLOBALS['__test_registered_hooks'] = array();
	$GLOBALS['__test_fetch_cell_map']   = array('FROM plugin_hooks' => $hooks);
	$GLOBALS['config']['poller_id']     = $poller_id;

	wmi_check_upgrade();

	$GLOBALS['config']['poller_id']   = 1;
	$GLOBALS['__test_fetch_cell_map'] = array();

	expect(in_array('device_remove', array_column($GLOBALS['__test_registered_hooks'], 'hook'), true))->toBe($registers);
})->with(array(
	'older install'    => array(1, '0', true),
	'up to date'       => array(1, '1', false),
	'remote collector' => array(2, '0', false),
));

/**
 * Runs wmi_check_upgrade() for a plugin recorded at $installed, against a
 * sandbox holding INFO, a manifest and a tests/ tree that an upgrade with file
 * pruning would remove.
 *
 * @return array<int, array<int, mixed>> The parameters of each plugin_config write.
 */
function wmi_test_check_upgrade(string $installed, int $poller_id = 1, ?int $php_version_id = null, bool $disabled = false): array {
	$restore = $GLOBALS['config']['base_path'];
	$sandbox = sys_get_temp_dir() . '/wmi-chk-' . uniqid();

	mkdir($sandbox . '/plugins/wmi/tests', 0700, true);
	copy(__DIR__ . '/../../INFO', $sandbox . '/plugins/wmi/INFO');
	file_put_contents($sandbox . '/plugins/wmi/manifest.json', '{"tombstones": [], "expected": ["INFO", "manifest.json"], "whitelist": []}');

	$GLOBALS['config']['base_path']     = $sandbox;
	$GLOBALS['config']['poller_id']     = $poller_id;
	$GLOBALS['__test_columns']          = [];
	$GLOBALS['__test_plugin_disabled']  = $disabled;
	$GLOBALS['__test_registered_hooks'] = [];
	$GLOBALS['__test_fetch_cell_map']   = ['FROM plugin_config' => $installed, 'FROM plugin_hooks' => '1'];

	try {
		wmi_check_upgrade($php_version_id);
	} finally {
		$GLOBALS['config']['base_path']    = $restore;
		$GLOBALS['config']['poller_id']    = 1;
		$GLOBALS['__test_plugin_disabled'] = false;
		$GLOBALS['__test_fetch_cell_map']  = [];

		$GLOBALS['__test_kept_tests_dir'] = is_dir($sandbox . '/plugins/wmi/tests');

		if ($GLOBALS['__test_kept_tests_dir']) {
			rmdir($sandbox . '/plugins/wmi/tests');
		}

		unlink($sandbox . '/plugins/wmi/manifest.json');
		unlink($sandbox . '/plugins/wmi/INFO');
		rmdir($sandbox . '/plugins/wmi');
		rmdir($sandbox . '/plugins');
		rmdir($sandbox);
	}

	return array_column(array_filter($GLOBALS['__test_db_calls'], fn ($c) => str_starts_with($c['sql'] ?? '', 'UPDATE plugin_config')), 'params');
}

it('provisions the schema and stores the version when the installed version is older', function () {
	$stored = wmi_test_check_upgrade('1.1');

	expect($GLOBALS['__test_columns'])->toHaveKey('host.wmi_account_host')
		->toHaveKey('wmi_user_accounts.winrm_auth')
		->and($stored)->toBe([[plugin_wmi_version()['version'], 'wmi']]);
});

it('confirms the accounts assigned before the binding only when its column is added', function () {
	$confirmations = function (string $columns): int {
		$GLOBALS['__test_db_calls']       = [];
		$GLOBALS['__test_fetch_cell_map'] = ['FROM information_schema.columns' => $columns];

		plugin_wmi_setup_tables();

		return count(array_filter($GLOBALS['__test_db_calls'], fn ($call) => str_contains($call['sql'] ?? '', 'SET wmi_account_host = hostname')));
	};

	try {
		expect($confirmations('0'))->toBe(1)
			->and($confirmations('1'))->toBe(0);
	} finally {
		$GLOBALS['__test_fetch_cell_map'] = [];
	}
});

it('removes no files when it upgrades from a page load', function () {
	wmi_test_check_upgrade('1.1');

	expect($GLOBALS['__test_kept_tests_dir'])->toBeTrue();
});

it('runs no upgrade and writes nothing when there is nothing to upgrade', function (string $installed, int $poller_id, ?int $php_version_id, bool $disabled = false) {
	$GLOBALS['__test_add_column_calls'] = [];

	expect(wmi_test_check_upgrade($installed, $poller_id, $php_version_id, $disabled))->toBe([]);
	expect($GLOBALS['__test_add_column_calls'])->toBe([]);
	expect(array_column($GLOBALS['__test_db_calls'], 'fn'))->toBe([]);
})->with([
	'versions match'      => [fn () => parse_ini_file(__DIR__ . '/../../INFO', true)['info']['version'], 1, null],
	'not installed'       => ['', 1, null],
	'remote collector'    => ['1.1', 2, null],
	'unsupported PHP'     => ['1.1', 1, 80134],
	'disabled plugin'     => ['1.1', 1, null, true],
]);

it('keeps the old version when the column could not be added, so the upgrade is retried', function () {
	$GLOBALS['__test_add_column_fails'] = true;
	$GLOBALS['__test_add_column_calls'] = [];

	try {
		expect(wmi_test_check_upgrade('1.1'))->toBe([]);
		expect($GLOBALS['__test_add_column_calls'])->not->toBeEmpty();
	} finally {
		$GLOBALS['__test_add_column_fails'] = false;
	}

	expect(wmi_test_check_upgrade('1.1'))->toBe([[plugin_wmi_version()['version'], 'wmi']]);
});
