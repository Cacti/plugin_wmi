<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

// Discover new production files automatically and keep failures addressable by path.
dataset('WMI production PHP files', function (): array {
	$root  = dirname(__DIR__, 2);
	$files = [];

	$iterator = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
	);

	foreach ($iterator as $file) {
		if ($file->getExtension() !== 'php') {
			continue;
		}

		$path = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($root) + 1));

		if (str_starts_with($path, 'tests/') || str_starts_with($path, 'vendor/') || str_starts_with($path, 'include/vendor/')) {
			continue;
		}

		$files[$path] = $path;
	}

	ksort($files);

	return $files;
});

it('avoids syntax and functions incompatible with PHP 8.2', function (string $file, string $pattern): void {
	expect(plugin_test_read_source($file))->not->toMatch($pattern);
})->with('WMI production PHP files')->with([
	'asymmetric visibility (PHP 8.4)'          => '/\bprivate\s*\(\s*set\s*\)|\bprotected\s*\(\s*set\s*\)/',
	'#[Override] attribute (PHP 8.3)'          => '/#\[\s*\\\\?Override\s*\]/i',
	'#[Deprecated] attribute (PHP 8.4)'        => '/#\[\s*\\\\?Deprecated\b/i',
	'json_validate() (PHP 8.3)'                => '/\bjson_validate\s*\(/',
	'array_find, array_any, array_all (8.4)'   => '/\barray_(find|any|all)\s*\(/',
	'typed class constants (PHP 8.3)'          => '/\bconst\s+(?:\?\s*)?[A-Za-z_\\\\][A-Za-z0-9_\\\\]*(?:\s*\|\s*(?:\?\s*)?[A-Za-z_\\\\][A-Za-z0-9_\\\\]*)*\s+[A-Za-z_][A-Za-z0-9_]*\s*=/',
	'dynamic class constant fetch (PHP 8.3)'   => '/::\s*\{\s*\$/',
	// Exclude jQuery and PHP method calls from the removed global function checks.
	'each() (removed in PHP 8.0)'              => '/(?<![.>])\beach\s*\(/',
	'create_function() (removed in PHP 8.0)'   => '/(?<![.>])\bcreate_function\s*\(/',
]);
