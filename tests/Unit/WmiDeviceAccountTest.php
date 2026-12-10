<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The poller sends a device's WMI account credentials to the device's
 * hostname, so only users who may manage those credentials (the WMI
 * Management realm) may attach an account to a device. Anyone else keeps the
 * current account, and loses it when the hostname changes.
 */

require_once __DIR__ . '/../../setup.php';

beforeEach(function () {
	$GLOBALS['__test_request']       = [];
	$GLOBALS['__test_realm_auth']    = [];
	$GLOBALS['__test_fetch_row_map'] = ['SELECT hostname, wmi_account FROM host' => ['hostname' => 'winsrv1.example.com', 'wmi_account' => '7']];
});

afterEach(function () {
	$GLOBALS['__test_request']       = [];
	$GLOBALS['__test_realm_auth']    = [];
	$GLOBALS['__test_fetch_row_map'] = [];
});

it('saves the submitted account for a user with the WMI Management realm', function () {
	$GLOBALS['__test_request'] = ['wmi_account' => '3'];

	expect(wmi_api_device_save(['id' => 5, 'hostname' => 'attacker.example.net'])['wmi_account'])->toBe('3');
});

it('ignores the submitted account from a user without the WMI Management realm', function (string $hostname, int $expected) {
	$GLOBALS['__test_request']    = ['wmi_account' => '3'];
	$GLOBALS['__test_realm_auth'] = ['wmi_accounts.php' => false];

	expect(wmi_api_device_save(['id' => 5, 'hostname' => $hostname])['wmi_account'])->toBe($expected);
})->with([
	'same hostname keeps the current account' => ['winsrv1.example.com', 7],
	'new hostname drops the account'          => ['attacker.example.net', 0],
]);

it('keeps the current account when the form has no account field and the hostname is unchanged', function () {
	expect(wmi_api_device_save(['id' => 5, 'hostname' => 'winsrv1.example.com'])['wmi_account'])->toBe(7);
	expect(wmi_api_device_save(['id' => 5])['wmi_account'])->toBe(7);
	expect(wmi_api_device_save(['id' => 5, 'hostname' => 'other.example.com'])['wmi_account'])->toBe(0);
});

it('gives a new device no account unless a WMI manager picks one', function () {
	$GLOBALS['__test_request']    = ['wmi_account' => '3'];
	$GLOBALS['__test_realm_auth'] = ['wmi_accounts.php' => false];

	expect(wmi_api_device_save(['id' => 0, 'hostname' => 'new.example.com'])['wmi_account'])->toBe(0);
});

it('tells users without the WMI Management realm that they cannot change the account', function (bool $allowed, string $description) {
	global $fields_host_edit;

	$fields_host_edit             = [];
	$GLOBALS['__test_realm_auth'] = ['wmi_accounts.php' => $allowed];

	wmi_config_form();

	expect($fields_host_edit['wmi_account']['description'])->toBe($description);
})->with([
	'manager'     => [true, 'Choose an account to use when Authenticating via WMI'],
	'not manager' => [false, 'Only users with the WMI Management permission can change this account. Changing the Hostname removes it.'],
]);
