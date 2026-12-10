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
 * Report line coverage for the lines a branch changes.
 *
 * Whole-file coverage is not a useful gate here: most of the plugin only runs
 * inside a live Cacti, so the repository figure would sit near zero no matter
 * how well a change is tested.  What a reviewer wants to know is whether the
 * lines this branch adds are exercised, which is what this measures.
 *
 * Usage: php tests/bin/patch-coverage.php <clover.xml> <base-ref> [min-percent] [floor-coverage.json] [e2e-dump-dir]
 *
 * The optional dump directory holds the per-process line dumps that
 * tests/E2E/coverage_prepend.php writes when the end-to-end suites run with
 * WMI_E2E_COV set. Entry points that cannot load in the unit process (the
 * console pages, the script-server scripts and the poller) are measured
 * through them.
 *
 * Exits 1 if coverage is below the threshold, 2 on bad input.
 */

if ($argc < 3) {
	fwrite(STDERR, "usage: patch-coverage.php <clover.xml> <base-ref> [min-percent] [floor-coverage.json]\n");

	exit(2);
}

$clover_path = $argv[1];
$base_ref    = $argv[2];
$minimum     = isset($argv[3]) ? (float) $argv[3] : 100.0;

if (!is_readable($clover_path)) {
	fwrite(STDERR, "cannot read coverage report: $clover_path\n");

	exit(2);
}

/**
 * Line numbers each measured file changed, keyed by repository-relative path.
 *
 * Only added and modified lines count. Deletions have nothing left to cover,
 * and context lines were not part of this change.
 *
 * Paths stay repository-relative so the report can be produced in a container
 * and evaluated on the host, where the absolute paths differ.
 *
 * @param string $base_ref Git ref to diff against.
 *
 * @return array<string, array<int, bool>>
 */
function changed_lines($base_ref) {
	$command = 'git diff --no-ext-diff --unified=0 --no-color --diff-filter=AM ' . escapeshellarg($base_ref) . '...HEAD -- "*.php"';
	$output  = [];
	$status  = 0;

	$last_line = exec($command, $output, $status);

	if ($last_line === false || $status !== 0) {
		fwrite(STDERR, "git diff failed\n");

		exit(2);
	}

	$diff = implode("\n", $output);

	$changed = [];
	$file    = null;

	foreach (explode("\n", $diff) as $line) {
		if (strncmp($line, '+++ b/', 6) === 0) {
			$file           = substr($line, 6);

			if (strncmp($file, 'tests/', 6) === 0) {
				$file = null;

				continue;
			}

			$changed[$file] = [];
		} elseif (strncmp($line, '@@', 2) === 0 && $file !== null) {
			if (preg_match('/\+(\d+)(?:,(\d+))?/', $line, $match)) {
				$start = (int) $match[1];
				$count = isset($match[2]) ? (int) $match[2] : 1;

				for ($i = 0; $i < $count; $i++) {
					$changed[$file][$start + $i] = true;
				}
			}
		}
	}

	return $changed;
}

$changed = changed_lines($base_ref);
$clover  = simplexml_load_file($clover_path);

if ($clover === false) {
	fwrite(STDERR, "cannot parse coverage report: $clover_path\n");

	exit(2);
}

$covered  = 0;
$total    = 0;
$missing  = [];
$measured = [];
$floor_hits = [];

// PHP 8.1 takes the early returns that the supported-runtime suite cannot reach.
if (isset($argv[4]) && $argv[4] !== '') {
	$floor = json_decode(file_get_contents($argv[4]), true, 512, JSON_THROW_ON_ERROR);
	if (($floor['sha256'] ?? '') !== hash_file('sha256', __DIR__ . '/../../setup.php') || empty($floor['hits'])) {
		fwrite(STDERR, "Missing or mismatched PHP floor coverage\n");
		exit(2);
	}
	$floor_hits = $floor['hits'];
}

/*
 * Line state per repository-relative file: true when a statement line ran,
 * false when it is executable but did not run.
 */
$lines = [];

foreach ($clover->xpath('//file') as $file) {
	$path = (string) $file['name'];

	foreach (array_keys($changed) as $candidate) {
		if ($path === $candidate || substr($path, -strlen('/' . $candidate)) === '/' . $candidate) {
			$measured[$candidate] = true;

			foreach ($file->line as $line) {
				// Only statement lines are measurable; method markers double-count.
				if ((string) $line['type'] === 'stmt') {
					$number = (int) $line['num'];

					$lines[$candidate][$number] = ($lines[$candidate][$number] ?? false) || (int) $line['count'] > 0;
				}
			}

			break;
		}
	}
}

// End-to-end dumps: per driver, per process, { file: { lines: { n: 1 ran | -1 not run | -2 dead } } }.
if (isset($argv[5])) {
	if (!is_dir($argv[5])) {
		fwrite(STDERR, "cannot read end-to-end coverage dumps: {$argv[5]}\n");

		exit(2);
	}

	foreach (glob(rtrim($argv[5], '/') . '/*/*.json') ?: [] as $dump) {
		$data = json_decode((string) file_get_contents($dump), true);

		foreach (is_array($data) ? $data : [] as $relative => $entry) {
			if (!isset($changed[$relative])) {
				continue;
			}

			$measured[$relative] = true;

			$source = file($relative, FILE_IGNORE_NEW_LINES) ?: [];

			foreach ($entry['lines'] ?? [] as $number => $state) {
				// Xdebug reports a closing brace when every path returns earlier.
				if ((int) $state === -2 || in_array(trim($source[(int) $number - 1] ?? ''), ['}', '};', '{'], true)) {
					continue;
				}

				$lines[$relative][(int) $number] = ($lines[$relative][(int) $number] ?? false) || (int) $state === 1;
			}
		}
	}
}

foreach ($lines as $relative => $states) {
	foreach ($states as $number => $ran) {
		if (!isset($changed[$relative][$number])) {
			continue;
		}

		$total++;

		if ($ran || ($relative === 'setup.php' && ($floor_hits[$number] ?? 0) > 0)) {
			$covered++;
		} else {
			$missing[] = $relative . ':' . $number;
		}
	}
}

$unmeasured = array_diff(array_keys($changed), array_keys($measured));
if ($unmeasured !== []) {
	fwrite(STDERR, "Missing coverage for changed production PHP files:\n  " . implode("\n  ", $unmeasured) . "\n");
	exit(1);
}

if ($total === 0) {
	print "Patch coverage: no measured lines changed.\n";

	exit(0);
}

$percent = ($covered / $total) * 100;

printf("Patch coverage: %.2f%% (%d/%d lines)\n", $percent, $covered, $total);

if ($missing !== []) {
	print "Uncovered changed lines:\n  " . implode("\n  ", $missing) . "\n";
}

if ($percent + 0.005 < $minimum) {
	printf("FAIL: below the %.2f%% minimum.\n", $minimum);

	exit(1);
}

exit(0);
