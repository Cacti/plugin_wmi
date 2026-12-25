<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The remove-query confirmation dialog is printed by a hook that ends in
 * exit, so the form_start() stub throws once it has recorded the action URL.
 */

if (!function_exists('form_start')) {
	function form_start($url, $name = '', $multipart = false) {
		throw new RuntimeException($url);
	}
}

require_once __DIR__ . '/../../setup.php';

afterEach(function (): void {
	$GLOBALS['__test_request'] = [];
});

it('builds the confirmation form action with an id parameter', function (): void {
	$GLOBALS['__test_request'] = ['action' => 'item_remove_wq_confirm', 'host_template_id' => '12'];

	expect(fn () => wmi_device_template_top())->toThrow(function (RuntimeException $error): void {
		expect($error->getMessage())->toBe('host_templates.php?action=edit&id=12');
	});
});
