<?php

// Checks that .devtools/pgtap/README.md's lists say what the migrations actually made.
//
//   php check-pgtap-coverage.php [--database=NAME]
//
// ADR-0025 decision 5: tier 2 (pgTAP) is measured by completeness rather than by a
// percentage, since pcov measures PHP lines and nothing else and cannot see a trigger.
// The rule is a named list, kept in this directory's README, of every function and
// trigger the fork wrote; this is the enforcement of it, the shape of
// .devtools/pgsql/check-migrations.php.
//
// The names come from db/pgsql/schema/, one file per object (ADR-0060). Up to the cut-over
// the numbered migrations defined them too, and those are still read, with the files a PHP
// migration loads its SQL from.
//
// An object of the squashed baseline in db/pgsql/baseline/ is upstream's logic, ported, and
// needs no row while its file still says what the baseline says. Its first change makes it ours.
//
// The README's "Hot objects" list is the second rule (issue #1159, ADR-0059 decision 7):
// every hot view or function has a scaling bound. Without a database the check reads the
// test files: each listed object must be the first argument of a pg_temp.scales_linearly()
// call in the file its row names. With --database it also reads the migrated schema, from
// the PG* environment variables libpq uses, and finds what is hot by dependency rather
// than by what the list says: a trigger function on a growth table, and anything a hot
// object reads that itself reads a growth table, must be on the list. That second half is
// what catches a new view nobody thought to list.

require_once (getenv('VICTUAL_ROOT') ?: dirname(__DIR__, 2)) . '/packages/autoload.php';

use Victual\Services\Database\Schema\ManagedObject;
use Victual\Services\Database\Schema\ManagedSchema;
use Victual\Services\Database\Schema\SqlText;
use Victual\Services\DatabaseMigrationService;

$root = getenv('VICTUAL_ROOT') ?: dirname(__DIR__, 2);
$migrationsPath = $root . '/migrations';
$readmePath = __DIR__ . '/README.md';

$options = getopt('', ['database:']);
$database = $options['database'] ?? null;

/**
 * Every function or trigger name a migration up to the cut-over creates, as
 * name => [migration => file].
 *
 * A line is only counted when the CREATE keyword actually starts the statement, not
 * when it appears inside a comment describing one - migrations/0279.pgsql.sql has both
 * "CREATE OR REPLACE FUNCTION" and "CREATE TRIGGER" in a `--` comment, which a plain
 * grep would miscount as a third definition.
 *
 * @return array<string, array{migration: int, file: string}>
 */
function CreatedByMigrations(string $migrationsPath): array
{
	$created = [];

	foreach (new FilesystemIterator($migrationsPath) as $file)
	{
		$name = $file->getBasename();
		$matches = [];

		if (!preg_match('/^(\d+)\./', $name, $matches))
		{
			continue;
		}

		$number = (int)$matches[1];

		if ($number <= DatabaseMigrationService::BASELINE_MIGRATION_ID || $number > DatabaseMigrationService::SCHEMA_OBJECTS_CUTOVER_MIGRATION_ID)
		{
			continue;
		}

		foreach (file($file->getPathname()) as $line)
		{
			$trimmed = ltrim($line);

			if (str_starts_with($trimmed, '--') || str_starts_with($trimmed, '*') || str_starts_with($trimmed, '//'))
			{
				continue;
			}

			if (preg_match('/^\s*CREATE\s+(?:OR\s+REPLACE\s+)?FUNCTION\s+([A-Za-z0-9_]+)/i', $line, $found)
				|| preg_match('/^\s*CREATE\s+TRIGGER\s+([A-Za-z0-9_]+)/i', $line, $found))
			{
				$created[$found[1]] = ['migration' => $number, 'file' => $name];
			}
		}
	}

	// A PHP migration can keep its SQL in a service class rather than in the migration
	// file, and then the scan above never sees it. Each such source is named here with the
	// migration that runs it, so what it creates is held to the same list.
	foreach (MIGRATION_HELPER_SOURCES as $source => $number)
	{
		foreach (file(__DIR__ . '/../../' . $source) as $line)
		{
			if (preg_match('/^\s*CREATE\s+(?:OR\s+REPLACE\s+)?FUNCTION\s+([A-Za-z0-9_]+)/i', $line, $found)
				|| preg_match('/^\s*CREATE\s+TRIGGER\s+([A-Za-z0-9_]+)/i', $line, $found))
			{
				$created[$found[1]] = ['migration' => $number, 'file' => $source];
			}
		}
	}

	return $created;
}

/**
 * Service classes a PHP migration takes its SQL from, with that migration's number.
 */
const MIGRATION_HELPER_SOURCES = [
	'services/Database/TimestampMigration.php' => 301
];

/**
 * The managed functions and triggers that are not word for word the baseline's, as name => file.
 *
 * @return array<string, string>
 */
function ManagedOfOurOwn(string $root): array
{
	// Keywords and unquoted names in any case, spacing, comments and OR REPLACE make no difference.
	$normalize = fn (string $statement) => preg_replace(['/\s+/', '/^create or replace /'], [' ', 'create '], strtolower(trim(SqlText::WithoutComments($statement))));
	$baseline = [];

	foreach (glob($root . '/db/pgsql/baseline/*.sql') as $file)
	{
		foreach (SqlText::Statements(file_get_contents($file)) as $statement)
		{
			$baseline[$normalize($statement)] = true;
		}
	}

	$own = [];
	$schema = new ManagedSchema($root . '/db/pgsql/schema');

	foreach ([...$schema->Objects(ManagedObject::FUNCTION), ...$schema->Objects(ManagedObject::TRIGGER)] as $object)
	{
		if (!isset($baseline[$normalize(SqlText::Statements($object->Text)[0])]))
		{
			$own[basename($object->Path, '.sql')] = $object->Path;
		}
	}

	return $own;
}

/**
 * The table rows under one heading of the README, up to the next heading of the same or a
 * higher level, each as its list of cells (the text between the pipes, trimmed). The
 * header row and the separator row are left out.
 *
 * @return list<list<string>>
 */
function TableRows(string $readmePath, string $heading): array
{
	$level = strspn($heading, '#');
	$inside = false;
	$rows = [];

	foreach (file($readmePath) as $line)
	{
		$matches = [];

		if (preg_match('/^(#+)\s/', $line, $matches))
		{
			if ($inside && strlen($matches[1]) <= $level)
			{
				break;
			}

			$inside = $inside || rtrim($line) === $heading;
			continue;
		}

		if (!$inside || !str_starts_with(ltrim($line), '|'))
		{
			continue;
		}

		$cells = array_map('trim', explode('|', trim(trim($line), '|')));

		if (preg_match('/^:?-+:?$/', $cells[0]))
		{
			continue;
		}

		$rows[] = $cells;
	}

	// The first row left is the header.
	return array_slice($rows, 1);
}

/**
 * The names the list under "## The list" gives, as a flat set. A cell like
 * "`trg_locations_check_parent` (trigger `check_location_parent`)" names two
 * identifiers at once - the function and the trigger bound to it - so every
 * backtick-quoted token in the first column is taken, not only the first one.
 *
 * @return array<string, bool>
 */
function ListedNames(string $readmePath): array
{
	$listed = [];

	foreach (TableRows($readmePath, '## The list') as $cells)
	{
		if (preg_match_all('/`([^`]+)`/', $cells[0], $matches))
		{
			foreach ($matches[1] as $name)
			{
				$listed[$name] = true;
			}
		}
	}

	return $listed;
}

/**
 * The first backtick-quoted name in the first column of each row under a heading.
 *
 * @return list<string>
 */
function FirstNames(string $readmePath, string $heading): array
{
	$names = [];

	foreach (TableRows($readmePath, $heading) as $cells)
	{
		if (preg_match('/`([^`]+)`/', $cells[0], $found))
		{
			$names[] = $found[1];
		}
	}

	return $names;
}

/**
 * The hot list: name => the test files its last column names, relative to this directory.
 *
 * @return array<string, list<string>>
 */
function HotObjects(string $readmePath): array
{
	$hot = [];

	foreach (TableRows($readmePath, '### Hot objects') as $cells)
	{
		if (!preg_match('/`([^`]+)`/', $cells[0], $found))
		{
			continue;
		}

		preg_match_all('/`([^`]+\.sql)`/', end($cells), $files);
		$hot[$found[1]] = $files[1];
	}

	return $hot;
}

/**
 * For every pgTAP file in this directory and scaling/, the object names it passes as the
 * first argument of pg_temp.scales_linearly(), as file => set of names.
 *
 * @return array<string, array<string, bool>>
 */
function BoundsInTestFiles(): array
{
	$bounds = [];

	foreach (array_merge(glob(__DIR__ . '/*.sql'), glob(__DIR__ . '/scaling/*.sql')) as $path)
	{
		$relative = substr($path, strlen(__DIR__) + 1);
		$bounds[$relative] = [];

		// Comments are removed first, so a call quoted in a comment does not count.
		$text = preg_replace('/--[^\n]*/', '', file_get_contents($path));

		if (preg_match_all("/pg_temp\\.scales_linearly\\(\\s*'([A-Za-z0-9_]+)'/", $text, $matches))
		{
			foreach ($matches[1] as $name)
			{
				$bounds[$relative][$name] = true;
			}
		}
	}

	return $bounds;
}

/**
 * The parts of the schema the hot-object rule needs, read from a migrated database.
 *
 * Objects are views, materialized views, tables and functions in the public schema;
 * functions an extension installs (pgtap's own) are left out. Edges are "reads": a view to
 * what its rewrite rule depends on, and a function to every object whose name appears in
 * its source once comments and string literals are removed. A function's source is not
 * tracked by pg_depend, so its edges are textual and can over-match a column that shares
 * a name with a view; a false edge only ever demands a bound, never hides one.
 *
 * @return array{kinds: array<string, string>, edges: array<string, array<string, bool>>, triggers: list<array{table: string, function: string}>}
 */
function ReadSchema(PDO $pdo): array
{
	$kinds = [];

	foreach ($pdo->query("
		SELECT c.relname, CASE c.relkind WHEN 'r' THEN 'table' WHEN 'p' THEN 'table' ELSE 'view' END
		FROM pg_class c
		WHERE c.relnamespace = 'public'::regnamespace AND c.relkind IN ('r', 'p', 'v', 'm')
	")->fetchAll(PDO::FETCH_NUM) as [$name, $kind])
	{
		$kinds[$name] = $kind;
	}

	$sources = [];

	foreach ($pdo->query("
		SELECT p.proname, p.prosrc
		FROM pg_proc p
		WHERE p.pronamespace = 'public'::regnamespace
			AND p.prokind = 'f'
			AND NOT EXISTS (
				SELECT 1 FROM pg_depend d
				WHERE d.classid = 'pg_proc'::regclass AND d.objid = p.oid AND d.deptype = 'e'
			)
	")->fetchAll(PDO::FETCH_NUM) as [$name, $source])
	{
		$kinds[$name] = 'function';
		$sources[$name] = ($sources[$name] ?? '') . "\n" . $source;
	}

	$edges = [];

	foreach ($pdo->query("
		SELECT DISTINCT v.relname, COALESCE(r.relname, p.proname)
		FROM pg_rewrite rw
		JOIN pg_class v ON v.oid = rw.ev_class
		JOIN pg_depend d ON d.classid = 'pg_rewrite'::regclass AND d.objid = rw.oid
		LEFT JOIN pg_class r ON d.refclassid = 'pg_class'::regclass AND r.oid = d.refobjid AND r.oid <> v.oid
		LEFT JOIN pg_proc p ON d.refclassid = 'pg_proc'::regclass AND p.oid = d.refobjid
		WHERE v.relnamespace = 'public'::regnamespace AND v.relkind IN ('v', 'm')
			AND COALESCE(r.relname, p.proname) IS NOT NULL
	")->fetchAll(PDO::FETCH_NUM) as [$from, $to])
	{
		if (isset($kinds[$to]))
		{
			$edges[$from][$to] = true;
		}
	}

	foreach ($sources as $name => $source)
	{
		$code = StripCommentsAndStrings($source);

		foreach (array_unique(preg_split('/[^A-Za-z0-9_]+/', strtolower($code), -1, PREG_SPLIT_NO_EMPTY)) as $word)
		{
			if (isset($kinds[$word]) && $word !== $name)
			{
				$edges[$name][$word] = true;
			}
		}
	}

	$triggers = $pdo->query("
		SELECT c.relname AS table, p.proname AS function
		FROM pg_trigger t
		JOIN pg_class c ON c.oid = t.tgrelid
		JOIN pg_proc p ON p.oid = t.tgfoid
		WHERE NOT t.tgisinternal AND c.relnamespace = 'public'::regnamespace
	")->fetchAll(PDO::FETCH_ASSOC);

	return ['kinds' => $kinds, 'edges' => $edges, 'triggers' => $triggers];
}

/**
 * SQL or PL/pgSQL source with -- and block comments and single-quoted literals removed.
 * Identifiers in double quotes are kept, unquoted.
 */
function StripCommentsAndStrings(string $source): string
{
	$source = preg_replace('~/\*.*?\*/~s', ' ', $source);
	$source = preg_replace('/--[^\n]*/', ' ', $source);
	$source = preg_replace("/[Ee]?'(?:[^']|'')*'/", ' ', $source);

	return str_replace('"', '', $source);
}

/**
 * Whether an object reads a growth table, directly or through what it reads.
 *
 * @param array<string, array<string, bool>> $edges
 * @param array<string, bool> $growth
 * @param array<string, bool|null> $memo
 */
function ReadsGrowth(string $name, array $edges, array $growth, array &$memo): bool
{
	if (isset($growth[$name]))
	{
		return true;
	}

	if (array_key_exists($name, $memo))
	{
		// null while it is being visited: a cycle adds nothing.
		return $memo[$name] ?? false;
	}

	$memo[$name] = null;
	$result = false;

	foreach (array_keys($edges[$name] ?? []) as $next)
	{
		if (ReadsGrowth($next, $edges, $growth, $memo))
		{
			$result = true;
			break;
		}
	}

	return $memo[$name] = $result;
}

$created = CreatedByMigrations($migrationsPath);
$own = ManagedOfOurOwn($root);
$listed = ListedNames($readmePath);

$problems = [];

foreach ($created as $name => $where)
{
	if (!isset($listed[$name]))
	{
		$problems[] = $where['file'] . ' (migration ' . $where['migration'] . ') creates "' . $name
			. '", which .devtools/pgtap/README.md\'s list does not name. Add a row naming the pgTAP '
			. 'file that exercises it - there is no waiver for an untested one, unlike '
			. 'check-migrations.php\'s reserved-hole allowance, because decision 5 draws no such line.';
	}
}

// An unquoted name folds to lower case, and rows written before the files existed spell some otherwise.
$listedFolded = array_change_key_case($listed);

foreach ($own as $name => $file)
{
	if (!isset($listed[$name]) && !isset($listedFolded[$name]))
	{
		$problems[] = $file . ' defines "' . $name . '", which .devtools/pgtap/README.md\'s list does not name. Add a row naming '
			. 'the pgTAP file that exercises it.';
	}
}

echo 'Checked ' . count($own) . ' managed function(s) and trigger(s) that differ from the baseline, and ' . count($created)
	. ' definition(s) in migrations up to the cut-over (' . DatabaseMigrationService::SCHEMA_OBJECTS_CUTOVER_MIGRATION_ID . '), against '
	. count($listed) . ' listed name(s).' . PHP_EOL;

// --- Hot objects (issue #1159) ---------------------------------------------------------

$hot = HotObjects($readmePath);
$growthTables = array_fill_keys(FirstNames($readmePath, '### Growth tables'), true);
$bounds = BoundsInTestFiles();

if ($hot === [] || $growthTables === [])
{
	$problems[] = 'README.md has no "### Hot objects" or no "### Growth tables" table, so nothing is held to a scaling bound.';
}

foreach ($hot as $name => $files)
{
	if ($files === [])
	{
		$problems[] = 'The hot list names "' . $name . '" without a scaling test file. Add a pg_temp.scales_linearly(\''
			. $name . '\', ...) case to a file under .devtools/pgtap/ and name the file in the row.';
		continue;
	}

	foreach ($files as $file)
	{
		if (!isset($bounds[$file]))
		{
			$problems[] = 'The hot list names ' . $file . ' as "' . $name . '"\'s scaling test, and there is no such file.';
		}
		elseif (!isset($bounds[$file][$name]))
		{
			$problems[] = 'The hot list names ' . $file . ' as "' . $name . '"\'s scaling test, and that file has no '
				. 'pg_temp.scales_linearly(\'' . $name . '\', ...) case.';
		}
	}
}

$checkedClosure = false;

if ($database !== null)
{
	$dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s', getenv('PGHOST') ?: '127.0.0.1', getenv('PGPORT') ?: '5432', $database);
	$pdo = new PDO($dsn, getenv('PGUSER') ?: null, getenv('PGPASSWORD') ?: null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
	$schema = ReadSchema($pdo);
	$memo = [];
	$checkedClosure = true;

	foreach (array_keys($growthTables) as $table)
	{
		if (($schema['kinds'][$table] ?? null) !== 'table')
		{
			$problems[] = 'The growth table list names "' . $table . '", which is not a table in ' . $database . '.';
		}
	}

	// Roots: what the list says, plus every trigger function on a growth table, since a
	// write to one of those tables is a booking or its undo.
	$required = [];
	$queue = [];

	foreach (array_keys($hot) as $name)
	{
		$queue[] = [$name, 'listed'];
	}

	foreach ($schema['triggers'] as $trigger)
	{
		if (isset($growthTables[$trigger['table']]) && ReadsGrowth($trigger['function'], $schema['edges'], $growthTables, $memo))
		{
			$queue[] = [$trigger['function'], 'a trigger on ' . $trigger['table'] . ' runs it'];
		}
	}

	while ($queue !== [])
	{
		[$name, $why] = array_shift($queue);

		if (isset($required[$name]))
		{
			continue;
		}

		$required[$name] = $why;

		foreach (array_keys($schema['edges'][$name] ?? []) as $next)
		{
			if (($schema['kinds'][$next] ?? 'table') !== 'table' && ReadsGrowth($next, $schema['edges'], $growthTables, $memo))
			{
				$queue[] = [$next, $name . ' reads it'];
			}
		}
	}

	foreach ($required as $name => $why)
	{
		if (!isset($schema['kinds'][$name]))
		{
			$problems[] = 'The hot list names "' . $name . '", which is not a view or function in ' . $database . '.';
		}
		elseif ($schema['kinds'][$name] === 'table')
		{
			$problems[] = 'The hot list names "' . $name . '", which is a table. List the views and functions that read it.';
		}
		elseif (!ReadsGrowth($name, $schema['edges'], $growthTables, $memo))
		{
			$problems[] = 'The hot list names "' . $name . '", which reads no growth table, so it is not hot by the '
				. 'README\'s definition. Remove its row, or add the table it grows with to "Growth tables".';
		}
		elseif (!isset($hot[$name]))
		{
			$problems[] = '"' . $name . '" is hot (' . $why . ', and it reads a growth table) and the hot list does not '
				. 'name it. Add a row and a pg_temp.scales_linearly(\'' . $name . '\', ...) case.';
		}
	}
}

echo 'Checked ' . count($hot) . ' hot object(s) against ' . count($bounds) . ' pgTAP file(s)'
	. ($checkedClosure ? ' and the schema of ' . $database : ' (no --database, so the dependency closure was not checked)')
	. '.' . PHP_EOL;

if (empty($problems))
{
	echo "PGTAP COVERAGE LIST OK\n";
	exit(0);
}

foreach ($problems as $problem)
{
	echo '  ' . $problem . "\n";
}

echo "\n" . count($problems) . " pgtap coverage problem(s)\n";
exit(1);
