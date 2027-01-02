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
 * Management realm) may attach an account to a device, and the account is
 * bound to the hostname they confirmed. Anyone else keeps the account only
 * while the hostname still matches that binding, and cannot move it.
 */

require_once __DIR__ . '/../../setup.php';

beforeEach(function () {
	$GLOBALS['__test_columns']       = ['host.wmi_account_host' => true];
	$GLOBALS['__test_request']       = [];
	$GLOBALS['__test_realm_auth']    = [];
	$GLOBALS['__test_fetch_row_map'] = ['FROM host WHERE id' => ['hostname' => 'winsrv1.example.com', 'wmi_account' => '7', 'wmi_account_host' => 'winsrv1.example.com']];
});

afterEach(function () {
	$GLOBALS['__test_columns']       = [];
	$GLOBALS['__test_request']       = [];
	$GLOBALS['__test_realm_auth']    = [];
	$GLOBALS['__test_fetch_row_map'] = [];
});

/**
 * @return array{0: mixed, 1: mixed} account, bound hostname
 */
function wmi_device_saved(array $save): array {
	$result = wmi_api_device_save($save);

	return [$result['wmi_account'], $result['wmi_account_host']];
}

it('saves the account selected by a WMI manager', function (string $account, string $binding): void {
	$GLOBALS['__test_request'] = ['wmi_account' => $account];

	expect(wmi_device_saved(['id' => 5, 'hostname' => 'winsrv2.example.com']))->toBe([$account, $binding]);
})->with([
	'assign an account' => ['3', 'winsrv2.example.com'],
	'clear the account' => ['0', ''],
]);

it('ignores the submitted account from a user without the WMI Management realm', function (string $hostname, array $expected) {
	$GLOBALS['__test_request']    = ['wmi_account' => '3'];
	$GLOBALS['__test_realm_auth'] = ['wmi_accounts.php' => false];

	expect(wmi_device_saved(['id' => 5, 'hostname' => $hostname]))->toBe($expected);
})->with([
	'same hostname keeps the bound account' => ['winsrv1.example.com', [7, 'winsrv1.example.com']],
	'new hostname drops the account'        => ['attacker.example.net', [0, '']],
]);

it('checks the hostname binding when the form omits the account', function (array $save, array $expected): void {
	expect(wmi_device_saved($save))->toBe($expected);
})->with([
	'unchanged hostname' => [['id' => 5, 'hostname' => 'winsrv1.example.com'], [7, 'winsrv1.example.com']],
	'omitted hostname'   => [['id' => 5], [7, 'winsrv1.example.com']],
	'changed hostname'   => [['id' => 5, 'hostname' => 'other.example.com'], [0, '']],
]);

it('does not confirm a hostname that was changed behind the save hook', function () {
	// Bulk Change Device Options already moved the hostname; the binding did not follow.
	$GLOBALS['__test_fetch_row_map'] = ['FROM host WHERE id' => ['hostname' => 'attacker.example.net', 'wmi_account' => '7', 'wmi_account_host' => 'winsrv1.example.com']];
	$GLOBALS['__test_realm_auth']    = ['wmi_accounts.php' => false];

	expect(wmi_device_saved(['id' => 5, 'hostname' => 'attacker.example.net']))->toBe([0, '']);
});

it('gives a new device no account unless a WMI manager picks one', function () {
	$GLOBALS['__test_request']    = ['wmi_account' => '3'];
	$GLOBALS['__test_realm_auth'] = ['wmi_accounts.php' => false];

	expect(wmi_device_saved(['id' => 0, 'hostname' => 'new.example.com']))->toBe([0, '']);
});

it('leaves the binding out of the Device while its column is missing', function (bool $manager, array $request, string $hostname, mixed $account): void {
	$GLOBALS['__test_columns']       = [];
	$GLOBALS['__test_fetch_row_map'] = ['SELECT hostname, wmi_account FROM host WHERE id' => ['hostname' => 'winsrv1.example.com', 'wmi_account' => '7']];
	$GLOBALS['__test_request']       = $request;
	$GLOBALS['__test_realm_auth']    = ['wmi_accounts.php' => $manager];

	expect(wmi_api_device_save(['id' => 5, 'hostname' => $hostname]))->toBe(['id' => 5, 'hostname' => $hostname, 'wmi_account' => $account]);
})->with([
	'unchanged hostname keeps the account' => [false, [], 'winsrv1.example.com', 7],
	'new hostname drops the account'       => [false, [], 'attacker.example.net', 0],
	'manager assigns an account'           => [true, ['wmi_account' => '3'], 'winsrv2.example.com', '3'],
]);

it('returns the Device with the confirmed binding when the column exists', function (): void {
	expect(wmi_api_device_save(['id' => 5, 'description' => 'web']))->toBe(['id' => 5, 'description' => 'web', 'wmi_account' => 7, 'wmi_account_host' => 'winsrv1.example.com']);
	expect(wmi_api_device_save(['id' => 5, 'hostname' => 'winsrv1.example.com']))->toBe(['id' => 5, 'hostname' => 'winsrv1.example.com', 'wmi_account' => 7, 'wmi_account_host' => 'winsrv1.example.com']);
});

it('binds bulk account or hostname changes made by a WMI manager, and only those', function (bool $manager, string $action, array $request, int $updates) {
	$GLOBALS['__test_db_calls']   = [];
	$GLOBALS['__test_request']    = $request;
	$GLOBALS['__test_realm_auth'] = ['wmi_accounts.php' => $manager];

	expect(wmi_device_action_bottom([$action, ['5', '6']]))->toBe([$action, ['5', '6']]);

	$binds = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($call) => str_contains($call['sql'], 'wmi_account_host')));

	expect($binds)->toHaveCount($updates);

	if ($updates > 0) {
		expect($binds[0]['params'])->toBe([5]);
		expect($binds[1]['params'])->toBe([6]);
	}
})->with([
	'manager sets the account'      => [true, '4', ['t_wmi_account' => 'on', 'wmi_account' => '3'], 2],
	'manager moves the hostname'    => [true, '4', ['t_hostname' => 'on', 'hostname' => 'new.example.com'], 2],
	'manager changes other fields'  => [true, '4', ['t_snmp_community' => 'on'], 0],
	'device editor moves hostname'  => [false, '4', ['t_hostname' => 'on', 'hostname' => 'evil.example.net'], 0],
	'another bulk action'           => [true, '2', ['t_wmi_account' => 'on'], 0],
]);

it('registers the account field only for WMI managers so bulk device changes cannot set it', function () {
	global $fields_host_edit;

	$fields_host_edit = [];

	wmi_config_form();

	expect($fields_host_edit['wmi_account']['description'])->toBe('Choose an account to use when Authenticating via WMI');

	$fields_host_edit             = [];
	$GLOBALS['__test_realm_auth'] = ['wmi_accounts.php' => false];

	wmi_config_form();

	expect($fields_host_edit)->not->toHaveKey('wmi_account');
	expect($fields_host_edit['wmi_spacer']['description'])->toBe('Only users with the WMI Management permission can change this account. Changing the Hostname removes it.');
});