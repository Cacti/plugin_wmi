<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Verify setup.php defines required plugin hooks and info function.
 */

it('declares the WMI lifecycle hook in setup.php', function (string $hook): void {
	expect(plugin_test_read_source('setup.php'))->toMatch('/\bfunction\s+' . $hook . '\s*\(/');
})->with(['plugin_wmi_install', 'plugin_wmi_version', 'plugin_wmi_uninstall']);

it('provides nonempty plugin metadata in INFO', function (string $field): void {
	$info = parse_ini_file(dirname(__DIR__, 2) . '/INFO', true);

	expect($info['info'])->toHaveKey($field)
		->and($info['info'][$field])->not->toBeEmpty();
})->with(['name', 'version']);
