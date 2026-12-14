<?php
/*
 * Copyright (C) 2004-2026 The Cacti Group
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
	http_response_code(404);
	exit;
}

$setup = dirname(__DIR__, 2) . '/setup.php';
$collect = PHP_SAPI === 'phpdbg';
if ($collect) {
	phpdbg_start_oplog();
}

// The refusal path logs and translates its message through Cacti helpers that
// do not exist before Cacti is bootstrapped.
if (!function_exists('__')) {
	function __(string $text, ...$args): string {
		return $args ? vsprintf($text, $args) : $text;
	}
}

if (!function_exists('cacti_log')) {
	function cacti_log($message, $also_print = false, $log_type = ''): void {
	}
}

require $setup;

// Run before Cacti is bootstrapped so a database or hook registration call
// on an unsupported interpreter fails this probe immediately.
$supported = version_compare(PHP_VERSION, '8.2.0', '>=');
if (plugin_wmi_check_config() !== $supported) {
	throw new RuntimeException('Incorrect WMI readiness result on ' . PHP_VERSION);
}

if (!$supported && (plugin_wmi_install() !== false || plugin_wmi_upgrade() !== false)) {
	throw new RuntimeException('WMI accepted an unsupported PHP runtime');
}

if ($collect) {
	$hits = phpdbg_end_oplog()[$setup] ?? [];
	if (!$hits) {
		throw new RuntimeException('Missing setup.php execution data');
	}
	print json_encode(['sha256' => hash_file('sha256', $setup), 'hits' => $hits], JSON_THROW_ON_ERROR) . PHP_EOL;
}
