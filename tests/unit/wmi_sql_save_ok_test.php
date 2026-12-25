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
 * sql_save() returns the new id of an auto-increment table, true, or the key
 * value of a table whose primary key is not numeric.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../includes/Wmi/WmiToolkit.php';
});

it('tells a saved row from a failed save', function (mixed $result, bool $saved) {
	expect(\Cacti\Plugin\Wmi\WmiToolkit::sqlSaveOk($result))->toBe($saved);
})->with([
	'insert id'               => [7, true],
	'true'                    => [true, true],
	'numeric id'              => ['12', true],
	'non-numeric string key'  => ['host-01', true],
	'key with digits'         => ['7 rows', true],
	'zero'                    => [0, false],
	'zero string'             => ['0', false],
	'empty string'            => ['', false],
	'false'                   => [false, false],
	'null'                    => [null, false],
	'negative'                => [-3, false],
	'negative string'         => ['-3', false],
	'fraction'                => [1.5, false],
	'fraction string'         => ['1.5', false],
	'array'                   => [[7], false],
]);
