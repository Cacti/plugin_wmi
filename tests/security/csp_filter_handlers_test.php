<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Regression coverage for the CSP migration of the WMI Accounts and Queries
 * filter "rows" selects. Both entry points are excluded from the patch-
 * coverage gate, so without this source-level assertion CI would not catch a
 * reintroduced inline `onChange='applyFilter()'` handler (which trips Cacti's
 * Content-Security-Policy script-src-attr directive) or a lost ready-block
 * binding.
 */

dataset('WMI filter pages', ['wmi_accounts.php', 'wmi_queries.php']);

it('keeps inline change handlers off the rows select', function (string $file): void {
	expect(plugin_test_read_source($file))->not->toMatch('/<select\s+id=[\'"]rows[\'"][^>]*\sonChange\s*=/i');
})->with('WMI filter pages');

it('never calls applyFilter from an inline change handler', function (string $file): void {
	expect(plugin_test_read_source($file))->not->toMatch('/onChange\s*=\s*[\'"]applyFilter\(/i');
})->with('WMI filter pages');

it('binds the rows select change event from the ready block', function (string $file): void {
	expect(plugin_test_read_source($file))->toMatch('/\$\(\s*[\'"]#rows[\'"]\s*\)\s*\.change\s*\(/');
})->with('WMI filter pages');
