<?php

// Reduces one phase's coverage to two files, small enough to pass from one CI job to another.
//
//   php collect.php <coverage-dir> <phase> <output-dir>
//
// A phase leaves a .cov file for each PHP process it started, more than a gigabyte for the whole
// suite. This writes <phase>.merged.cov, which report.php reads like any other, and <phase>.loaded.json,
// the files of this repository that the phase loaded. .devtools/ci/select_checks.py uses the second
// to decide which phases a change needs.
//
// "shared" in it lists what was loaded before the phase started, to migrate the database every
// phase copies. Those files affect every phase.

require_once dirname(__DIR__, 2) . '/packages/autoload.php';

if ($argc !== 4 || preg_match('/^[a-z]+$/', $argv[2]) !== 1)
{
	fwrite(STDERR, "usage: collect.php <coverage-dir> <phase> <output-dir>\n");
	exit(2);
}

[, $directory, $phase, $output] = $argv;
$merged = null;

// The files labelled "shared" are there whether or not the phase itself was measured.
if (glob("$directory/$phase.*.cov") === [])
{
	fwrite(STDERR, "$phase left no .cov files in $directory\n");
	exit(2);
}

foreach (glob($directory . '/*.cov') as $file)
{
	$coverage = include $file;

	if ($merged === null)
	{
		$merged = $coverage;
	}
	else
	{
		$merged->merge($coverage);
	}
}

$loaded = ['phase' => [], 'shared' => []];

foreach (glob($directory . '/*.cov.loaded') as $file)
{
	$by = str_starts_with(basename($file), 'shared.') ? 'shared' : 'phase';

	foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $path)
	{
		$loaded[$by][$path] = true;
	}
}

$loaded = array_map(function (array $paths)
{
	ksort($paths);

	return array_keys($paths);
}, $loaded);

@mkdir($output, 0755, true);
(new \SebastianBergmann\CodeCoverage\Report\PHP())->process($merged, "$output/$phase.merged.cov");
file_put_contents("$output/$phase.loaded.json", json_encode($loaded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

echo count($loaded['phase']), " files loaded by $phase, ", count($loaded['shared']), " before it\n";
