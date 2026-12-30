<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The script-server resource must point at a script that exists, the scripts
 * must load the Cacti files they need from where those files are, and they
 * collect over WinRM HTTPS on a Linux server.
 */

if (!function_exists('cacti_escapeshellarg')) {
	function cacti_escapeshellarg($string, $quote = true) {
		return escapeshellarg($string);
	}
}

require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../setup.php';
require_once __DIR__ . '/../support/fake_winrm.php';

const WMI_SS_PLUGIN = __DIR__ . '/../..';

it('points the shipped Exchange resource at a script that exists', function () {
	$xml = (string) file_get_contents(WMI_SS_PLUGIN . '/templates/resource/script_server/exchange_messages.xml');

	expect(preg_match('#<script_path>\|path_cacti\|/plugins/wmi/([^<]+)</script_path>#', $xml, $m))->toBe(1);
	expect(is_file(WMI_SS_PLUGIN . '/' . $m[1]))->toBeTrue();
});

it('exports a resource that points at a script that exists', function () {
	$GLOBALS['__test_fetch_row_map'] = array('wmi_wql_queries' => array('id' => 3, 'name' => 'svc', 'primary_key' => 'Name'));

	$xml = plugin_wmi_create_resource_xml(3);

	$GLOBALS['__test_fetch_row_map'] = array();

	expect(preg_match('#<script_path>\|path_cacti\|/plugins/wmi/([^<]+)</script_path>#', $xml, $m))->toBe(1);
	expect(is_file(WMI_SS_PLUGIN . '/' . $m[1]))->toBeTrue();
	expect($xml)->toContain('<script_function>wmi_script</script_function>');
});

it('loads Cacti files the scripts need from where they are', function (string $script) {
	$source = (string) file_get_contents(WMI_SS_PLUGIN . '/' . $script);

	expect(preg_match_all("#require(?:_once)?\(__DIR__ \. '([^']+)'\)#", $source, $m))->toBeGreaterThan(0);

	foreach ($m[1] as $relative) {
		expect(is_file(dirname(WMI_SS_PLUGIN . '/' . $script) . $relative))->toBeTrue();
	}

	expect($source)->not->toContain('global.php');
	expect($source)->not->toContain('/plugins/wmi/wmic');
})->with(['wmi_script.php', 'script/wmi-script.php']);

it('registers explicit CIM and WinRM transport settings', function () {
	global $settings, $tabs;

	$settings = array();
	$tabs     = array();

	wmi_config_settings();

	expect($settings['misc']['wmi_winrm_ssl']['method'])->toBe('checkbox');
	expect($settings['misc']['wmi_winrm_port']['max_length'])->toBe('5');
	expect(array_keys($settings['misc']['wmi_winrm_auth']['array']))->toBe(['Negotiate', 'Kerberos', 'Basic']);
	expect($settings['misc']['wmi_winrm_ssl']['default'])->toBe('on');
	expect($settings['misc']['wmi_winrm_cafile']['method'])->toBe('filepath');
});

it('no longer adds a wmic client path to the path tab', function () {
	global $settings, $tabs;

	$settings = array('path' => array('path_rrdtool' => array('default' => '/usr/bin/rrdtool')));
	$tabs     = array();

	wmi_config_settings();

	expect(array_keys($settings['path']))->toBe(array('path_rrdtool'));
});

/**
 * A fake WinRM listener answering one result, and the settings that reach it.
 *
 * @param array<int, string>             $header
 * @param array<int, array<int, string>> $rows
 *
 * @return array{0: array<string, mixed>, 1: array<string, string>}
 */
function wmi_ss_server(string $class, array $header, array $rows): array {
	$server = wmi_fake_winrm_start('basic', 'svc', 'pw');

	wmi_fake_winrm_answers($server['dir'], [], ['class' => $class, 'header' => $header, 'rows' => $rows]);

	return array($server, array(
		'wmi_winrm_ssl'    => 'on',
		'wmi_winrm_port'   => (string) $server['port'],
		'wmi_winrm_auth'   => 'Basic',
		'wmi_winrm_cafile' => $server['ca'],
	));
}

/**
 * Run the script-server function against the fake WinRM listener.
 *
 * @param array<string, string> $config
 */
function wmi_ss_run(array $config, string $command, string $arg1, string $arg2, string $hostname = '127.0.0.1', string $key = 'Name'): string {
	$called_by_script_server = true;

	require_once WMI_SS_PLUGIN . '/script/wmi-script.php';

	$w = new Linux_WMI();

	$GLOBALS['__test_config']        = $config;
	$GLOBALS['__test_fetch_row_map'] = array(
		'wmi_user_accounts' => array('username' => 'svc', 'password' => $w->encode('pw'), 'bound_hostname' => '127.0.0.1'),
		'wmi_wql_queries'   => array('query' => 'SELECT Name,State FROM Win32_Service', 'primary_key' => $key, 'namespace' => 'root\\CIMV2'),
	);

	ob_start();

	try {
		$returned = wmi_script($hostname, 5, 'svc', $command, $arg1, $arg2);
	} finally {
		$output = ob_get_clean();
	}

	$GLOBALS['__test_config']        = array();
	$GLOBALS['__test_fetch_row_map'] = array();

	// The script server discards what a function prints and keeps what it returns.
	$GLOBALS['__test_wmi_ss'] = array('printed' => $output, 'returned' => $returned);

	return $output . (is_string($returned) ? $returned : '');
}

it('runs the script-server query over WinRM HTTPS with the configured settings', function () {
	[$server, $config] = wmi_ss_server('Win32_Service', ['Name', 'State'], [['Spooler', 'Running'], ['Dhcp', 'Stopped']]);

	try {
		expect(wmi_ss_run($config, 'get', 'State', 'Spooler'))->toContain('Running');
		expect($GLOBALS['__test_wmi_ss'])->toBe(array('printed' => '', 'returned' => 'Running'));
		expect(wmi_ss_run($config, 'query', 'index', ''))->toContain('Spooler!Spooler');
		expect(wmi_ss_run($config, 'query', 'State', 'Dhcp'))->toContain("State!Stopped");
		expect(wmi_ss_run($config, 'index', '', ''))->toContain('Spooler');

		$soap = array_values(array_filter(wmi_fake_winrm_calls($server['dir']), fn ($c) => $c['event'] === 'soap'));

		expect($soap)->toHaveCount(4);

		// The account of device 5 is confirmed for 127.0.0.1 only; another
		// destination named on the script's command line gets nothing.
		expect(wmi_ss_run($config, 'get', 'State', 'Spooler', '127.0.0.2'))->toBe('');
		expect(array_filter(wmi_fake_winrm_calls($server['dir']), fn ($c) => $c['event'] === 'soap'))->toHaveCount(4);
		expect($soap[0]['resource'])->toBe('http://schemas.microsoft.com/wbem/wsman/1/wmi/root/cimv2/*');
		expect($soap[0]['filter'])->toBe('SELECT Name,State FROM Win32_Service');
	} finally {
		wmi_fake_winrm_stop($server);
	}
});

it('collects nothing when WinRM over HTTPS is turned off on a Linux server', function () {
	expect(wmi_ss_run(array('wmi_winrm_ssl' => ''), 'get', 'State', 'Spooler'))->toBe('');
});

it('lists the values of the primary key for index, whatever it is called', function () {
	[$server, $config] = wmi_ss_server('Win32_LogicalDisk', ['FreeSpace', 'DeviceID'], [['111', 'C:'], ['222', 'D:']]);

	try {
		expect(wmi_ss_run($config, 'index', '', '', '127.0.0.1', 'DeviceID'))->toBe("C:\nD:\n");
		expect(wmi_ss_run($config, 'index', '', '', '127.0.0.1', 'Missing'))->toBe('');
	} finally {
		wmi_fake_winrm_stop($server);
	}
});

it('lists index keys from the configured primary key in both script entry points', function (string $script) {
	expect((string) file_get_contents(WMI_SS_PLUGIN . '/' . $script))
		->toContain($script === 'wmi_script.php'
			? "require_once(__DIR__ . '/script/wmi-script.php');"
			: '$wmi->fetch_key_index($wmi->indexkey)');
})->with(['wmi_script.php', 'script/wmi-script.php']);
