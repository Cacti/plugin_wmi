<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * The plugin's minimum PHP version is declared as `php` in INFO and enforced
 * by setup.php. Cacti reads no PHP requirement from INFO, but it honours a
 * false return from plugin_wmi_install() (the plugin is left needing
 * configuration with its hooks disabled) and from plugin_wmi_check_config()
 * (enable is refused).
 */

beforeAll(function () {
	require_once __DIR__ . '/../../includes/database.php';
	require_once __DIR__ . '/../../setup.php';
});

beforeEach(function () {
	$GLOBALS['__test_db_calls']  = [];
	$GLOBALS['__test_cacti_log'] = [];
});

it('reports every PHP release below 8.2 as unsupported', function (int $version_id) {
	expect(wmi_php_supported($version_id))->toBeFalse();
})->with([
	'PHP 7.4.33' => [70433],
	'PHP 8.1.34' => [80134],
	'PHP 8.1.99' => [80199],
]);

it('reports PHP 8.2 and later as supported', function (int $version_id) {
	expect(wmi_php_supported($version_id))->toBeTrue();
})->with([
	'PHP 8.2.0'  => [80200],
	'PHP 8.5.1'  => [80501],
	'PHP 8.6.0'  => [80600],
]);

it('checks the running interpreter when no version is given', function () {
	expect(wmi_php_supported())->toBe(PHP_VERSION_ID >= 80200);
});

it('names the required and running versions in the message', function () {
	$message = wmi_php_unsupported_message(80134);

	expect($message)->toContain('8.2')->toContain('8.1.34');
	expect(wmi_php_unsupported_message())->toContain(PHP_VERSION);
});

it('declares the same minimum in INFO as the code enforces', function () {
	$info = parse_ini_file(dirname(__DIR__, 2) . '/INFO', true);

	expect($info['info']['php'] ?? null)->toBe('8.2');
	expect(wmi_php_supported(80200))->toBeTrue();
	expect(wmi_php_supported(80199))->toBeFalse();
});

it('declares a Cacti floor that runs on PHP 8.2 and is not newer than 1.2.31', function () {
	$info = parse_ini_file(dirname(__DIR__, 2) . '/INFO', true);

	expect($info['info']['compat'])->toBe('1.2.29');
	expect(version_compare($info['info']['compat'], '1.2.23', '>='))->toBeTrue();
	expect(version_compare($info['info']['compat'], '1.2.31', '<='))->toBeTrue();
});

it('refuses to install on an unsupported PHP before touching anything', function () {
	expect(plugin_wmi_install(80134))->toBeFalse();
	expect($GLOBALS['__test_db_calls'])->toBeEmpty();
	expect($GLOBALS['__test_cacti_log'])->toHaveCount(1);
	expect($GLOBALS['__test_cacti_log'][0])->toContain('8.1.34');
});

it('refuses to be enabled on an unsupported PHP and logs why', function () {
	expect(plugin_wmi_check_config(70433))->toBeFalse();
	expect($GLOBALS['__test_cacti_log'][0])->toContain('7.4.33');
});

it('refuses to upgrade on an unsupported PHP before touching anything', function () {
	expect(plugin_wmi_upgrade(80134))->toBeFalse();
	expect($GLOBALS['__test_db_calls'])->toBeEmpty();
});

it('accepts a supported PHP without logging', function () {
	expect(plugin_wmi_check_config(80200))->toBeTrue();
	expect($GLOBALS['__test_cacti_log'])->toBeEmpty();
});
