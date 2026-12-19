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
