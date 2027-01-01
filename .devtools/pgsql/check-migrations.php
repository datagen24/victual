<?php

// Checks that the migrations directory says what it means.
//
//   php check-migrations.php [--allow-reserved-holes]
//
// --allow-reserved-holes waives exactly one failure — a missing number that
// migrations/RESERVATIONS.md says belongs to a branch which has not merged yet — so that the
// rest of the suite can still be run on a branch that is knowingly not mergeable. It is for
// a person at a terminal; CI and run-tests.sh do not pass it.
//
// The runtime loader (DatabaseMigrationService::GetMigrationFiles) already refuses to
// start on a migration whose name does not parse or whose suffix is not a real engine.
// That catches the file nobody would notice. This catches the subtler things: a migration
// number whose *meaning* differs between engines, and a number that is missing entirely.
//
// The number recorded in the migrations table is the migration's identity, and the
// dialect suffix only selects which file supplies it. So "0260" has to mean one logical
// change. Nothing at runtime enforces that — two databases can each record 260, have run
// different files, and end up with different schemas without a word of complaint. This
// script is that enforcement, and it runs before the suite because a numbering mistake
// invalidates everything the suite would go on to say.
//
// The second check is about a *hole* rather than a disagreement, and it exists because
// parallel plan branches each need a number before any of them merges. A tree carrying
// 0257 and 0259 but not 0258 migrates to a database recording MAX(migration) = 259, which
// satisfies every gate built on the maximum — GetLatestMigrationNumber(), DatabaseImporter's
// two-sided comparison, plan 10's boot check — while 0258 never ran. The runner itself is
// not fooled (it asks per number whether a row exists), so a 0258 merged later is applied;
// what is fooled is whatever decides a database is up to date, and that is what decides
// whether a deployment serves. So the sequence above the baseline has to be contiguous in a
// mergeable tree, and migrations/RESERVATIONS.md is the record of who owns which number and
// therefore of which branch has to merge first.
//
// Migrations up to the baseline (0001-0255) are SQLite-only history that PostgreSQL
// replaces wholesale, so they are exempt by definition.
//
// The third check is the freeze. ADR-0008 retired SQLite as a runtime engine and kept it as
// an import format, and an import format's upper bound has to stop moving: past
// DatabaseMigrationService::SQLITE_FROZEN_MIGRATION_ID nothing in this repository produces
// a SQLite database, so a NNNN.sqlite.sql above it is a file no engine here can run and no
// source database can have applied - it would look like coverage and be none. Below the
// freeze the old two-engine rules still apply unchanged, because that range is history and
// history does not get rewritten. Above it, "a complete per engine set" means PostgreSQL.

// The fourth check starts at the cut-over, DatabaseMigrationService::
// SCHEMA_OBJECTS_CUTOVER_MIGRATION_ID (ADR-0060). From there on views, functions and triggers have
// a file each under db/pgsql/schema/, applied after the numbered migrations. A numbered migration
// changes tables and data, names the tables in an "@alters" header, runs inside the release's
// transaction, and neither defines nor uses a managed object. check-schema-files.php checks the
// files themselves.

require_once (getenv('VICTUAL_ROOT') ?: dirname(__DIR__, 2)) . '/packages/autoload.php';
require_once __DIR__ . '/managed-names.php';

use Victual\Services\Database\DatabaseDialect;
use Victual\Services\Database\Schema\ManagedObject;
use Victual\Services\Database\Schema\ManagedSchema;
use Victual\Services\Database\Schema\ReleaseRunner;
use Victual\Services\Database\Schema\SqlText;
use Victual\Services\DatabaseMigrationService;

const MARKER_ENGINE_EXCLUSIVE = '@engine-exclusive';
const MARKER_OVERRIDES_GENERIC = '@overrides-generic';

$migrationsPath = (getenv('VICTUAL_ROOT') ?: dirname(__DIR__, 2)) . '/migrations';
$reservationsFile = $migrationsPath . '/RESERVATIONS.md';

/** @var array<int, array{generic: ?string, specific: array<string, string>}> */
$byNumber = [];

foreach (new FilesystemIterator($migrationsPath) as $file)
{
	$name = $file->getBasename();
	$matches = [];

	if (preg_match('/^(\d+)\.(sql|php)$/', $name, $matches))
	{
		$byNumber[intval($matches[1])]['generic'] = $name;
	}
	elseif (preg_match('/^(\d+)\.([a-z]+)\.(sql|php)$/', $name, $matches))
	{
		$byNumber[intval($matches[1])]['specific'][$matches[2]] = $name;
	}
}

ksort($byNumber);

$problems = [];
$warnings = [];
$checked = 0;

// Downgrades exactly one class of failure — a hole whose number RESERVATIONS.md says belongs
// to a branch that has not merged — from fatal to a printed warning, so that the rest of the
// suite can be run on a branch which is knowingly not yet mergeable. Nothing else is
// downgraded, and CI does not pass it: a tree that cannot merge should not go green.
$allowReservedHoles = in_array('--allow-reserved-holes', array_slice($argv, 1), true);

function FileContains(string $path, string $marker): bool
{
	return str_contains(file_get_contents($path), $marker);
}

/**
 * The "Claimed numbers" table of migrations/RESERVATIONS.md, as number => owner.
 *
 * Parsed rather than duplicated here, because a list that exists twice is a list that will
 * eventually disagree with itself — the same reason this script exists at all. The table is
 * the record a person reads and this is the enforcement of it; there is no second copy.
 *
 * @return array<int, string>
 */
function ReadReservations(string $path): array
{
	$reserved = [];

	if (!file_exists($path))
	{
		return $reserved;
	}

	foreach (file($path) as $line)
	{
		$matches = [];

		// | 0258 | plan 01 — the files table (PR #34) | claimed, not in this tree |
		if (preg_match('/^\|\s*(\d{4})\s*\|([^|]*)\|/', $line, $matches) === 1)
		{
			// Markdown links flattened to their text: the owner is quoted back in an error
			// message a person reads at a terminal, not rendered
			$reserved[intval($matches[1])] = trim(preg_replace('/\[([^\]]*)\]\([^)]*\)/', '$1', $matches[2]));
		}
	}

	return $reserved;
}

$reserved = ReadReservations($reservationsFile);

foreach ($byNumber as $number => $files)
{
	// The always-run fixups are not schema versions and have no per engine story.
	if ($number === DatabaseMigrationService::DOALWAYS_MIGRATION_ID
		|| $number === DatabaseMigrationService::EMERGENCY_MIGRATION_ID)
	{
		continue;
	}

	if ($number <= DatabaseMigrationService::BASELINE_MIGRATION_ID)
	{
		continue;
	}

	$checked++;

	$generic = $files['generic'] ?? null;
	$specific = $files['specific'] ?? [];
	$drivers = array_keys($specific);

	// Which engines a migration at this number has to satisfy. Below the freeze, both -
	// that is the range the two engines were maintained together over. Above it, only the
	// engines a running installation can be configured for.
	$frozen = $number > DatabaseMigrationService::SQLITE_FROZEN_MIGRATION_ID;
	$expectedDrivers = $frozen ? DatabaseDialect::RUNTIME_DRIVERS : DatabaseDialect::MIGRATION_DRIVERS;
	$missing = array_diff($expectedDrivers, $drivers);

	if ($frozen && isset($specific['sqlite']))
	{
		$problems[] = "$number: \"" . $specific['sqlite'] . '" is a SQLite migration above the '
			. 'frozen SQLite line (DatabaseMigrationService::SQLITE_FROZEN_MIGRATION_ID = '
			. DatabaseMigrationService::SQLITE_FROZEN_MIGRATION_ID . '). Nothing in this '
			. 'repository migrates a SQLite database past that number, so this file would '
			. 'never run anywhere and no database bin/victual-db-import accepts could have '
			. 'applied it. Write the PostgreSQL migration alone.';

		continue;
	}

	if ($generic !== null && !empty($specific))
	{
		// Legal — an engine specific file wins over a generic one with the same number —
		// but only ever on purpose. Left implicit it means one engine silently skips the
		// portable migration, which is how two databases at the same number end up with
		// different schemas.
		foreach ($specific as $driver => $name)
		{
			if (!FileContains($migrationsPath . '/' . $name, MARKER_OVERRIDES_GENERIC))
			{
				$problems[] = "$number: \"$name\" shadows the portable \"$generic\", so $driver "
					. 'never runs the portable file. If that is intended, say so with a "'
					. MARKER_OVERRIDES_GENERIC . '" comment in it; otherwise write a complete per '
					. 'engine set and drop the generic file.';
			}
		}

		continue;
	}

	if ($generic !== null)
	{
		// Portable, applies everywhere. Nothing to check.
		continue;
	}

	if (empty($missing))
	{
		// A complete per engine set: every supported driver has its own file.
		continue;
	}

	// One or more engines have no file for this number at all. That is allowed, but it
	// is the case that makes the two engines sit at different migration numbers, so it
	// has to be a decision somebody wrote down rather than a file somebody forgot.
	foreach ($specific as $driver => $name)
	{
		if (!FileContains($migrationsPath . '/' . $name, MARKER_ENGINE_EXCLUSIVE))
		{
			$problems[] = "$number: \"$name\" exists for $driver but not for "
				. implode(', ', $missing) . '. If the other engine genuinely needs no change, mark '
				. 'the file with a "' . MARKER_ENGINE_EXCLUSIVE . '" comment saying why; otherwise '
				. 'the counterpart is missing.';
		}
	}
}

// --- The freeze constant still describes the tree ----------------------------------------
//
// SQLITE_FROZEN_MIGRATION_ID is a decision rather than a measurement - that is the point of
// freezing it - so nothing recomputes it at runtime. But a decision that has quietly stopped
// describing the tree is worse than a measurement: DatabaseImporter would advertise a span
// whose upper end names a schema no file here produces. The per-number check above refuses a
// new SQLite migration past the freeze; this refuses the other direction, a freeze number
// that no SQLite migration reaches.

$sqliteNumbers = array_keys(array_filter($byNumber, fn($files) => isset($files['specific']['sqlite'])));
$highestSqlite = empty($sqliteNumbers) ? 0 : max($sqliteNumbers);

if ($highestSqlite !== DatabaseMigrationService::SQLITE_FROZEN_MIGRATION_ID)
{
	$problems[] = 'The SQLite line is frozen at '
		. DatabaseMigrationService::SQLITE_FROZEN_MIGRATION_ID . ' (DatabaseMigrationService::'
		. 'SQLITE_FROZEN_MIGRATION_ID), but the highest NNNN.sqlite migration in the tree is '
		. $highestSqlite . '. The freeze is the upper end of the import span '
		. 'bin/victual-db-import advertises, so the two have to agree: either a file was '
		. 'removed, or the constant was changed without one.';
}

// --- The sequence has no holes, and the record says who owns each number -----------------
//
// Everything above the baseline that is not one of the always-run fixups. Those two are
// 8888 and 9999, are never recorded in the migrations table, and would otherwise make every
// tree look like it had a five-thousand-number hole.
$present = array_values(array_filter(
	array_keys($byNumber),
	fn($number) => $number > DatabaseMigrationService::BASELINE_MIGRATION_ID
		&& $number !== DatabaseMigrationService::DOALWAYS_MIGRATION_ID
		&& $number !== DatabaseMigrationService::EMERGENCY_MIGRATION_ID
));

if (!file_exists($reservationsFile))
{
	$problems[] = 'migrations/RESERVATIONS.md is missing. It is the record of which plan owns '
		. 'which migration number, and the check below cannot say whether a hole in the '
		. 'sequence is an unmerged branch or a mistake without it.';
}

if (!empty($present))
{
	$highest = str_pad((string)max($present), 4, '0', STR_PAD_LEFT);
	$highestNumber = max($present);

	for ($number = DatabaseMigrationService::BASELINE_MIGRATION_ID + 1; $number < $highestNumber; $number++)
	{
		if (in_array($number, $present, true))
		{
			continue;
		}

		$padded = str_pad((string)$number, 4, '0', STR_PAD_LEFT);

		if (isset($reserved[$number]))
		{
			$message = "$padded: no file, but migrations/RESERVATIONS.md claims it for "
				. $reserved[$number] . ", and $highest is here. A database migrated against this "
				. "tree records $highest while never having run $padded, and every check built on "
				. 'the highest recorded number then reads it as up to date. This tree is not '
				. "mergeable until the branch owning $padded merges first — see "
				. 'migrations/RESERVATIONS.md for the order.';

			if ($allowReservedHoles)
			{
				$warnings[] = $message;
			}
			else
			{
				$problems[] = $message;
			}

			continue;
		}

		$problems[] = "$padded: no file and nothing in migrations/RESERVATIONS.md claims it, "
			. "while $highest is here. Either a migration was lost, a number was skipped, or the "
			. 'reservation was never written down. All three end with a database that records a '
			. 'number it did not reach.';
	}

	foreach ($present as $number)
	{
		if (!isset($reserved[$number]))
		{
			$problems[] = str_pad((string)$number, 4, '0', STR_PAD_LEFT)
				. ': on disk but not claimed in migrations/RESERVATIONS.md. Add the row, so the '
				. 'next branch picking a number can see this one is taken.';
		}
	}
}

// --- From the cut-over on, a numbered migration is about tables --------------------------

/** What PostgreSQL refuses inside a transaction, plus what would end the release's own. */
const NOT_IN_A_TRANSACTION = [
	'/^(?:CREATE|DROP)\s+(?:UNIQUE\s+)?INDEX\s+CONCURRENTLY\b/i' => 'CONCURRENTLY',
	'/^REINDEX\b.*\bCONCURRENTLY\b/is' => 'REINDEX CONCURRENTLY',
	'/^REINDEX\s+(?:\([^)]*\)\s*)?(?:DATABASE|SYSTEM|SCHEMA)\b/i' => 'REINDEX DATABASE, SYSTEM or SCHEMA',
	'/^ALTER\s+TABLE\b.*\bDETACH\s+PARTITION\b.*\bCONCURRENTLY\b/is' => 'DETACH PARTITION CONCURRENTLY',
	'/^VACUUM\b/i' => 'VACUUM',
	'/^CLUSTER\s*$/i' => 'CLUSTER without a table',
	'/^ALTER\s+SYSTEM\b/i' => 'ALTER SYSTEM',
	'/^(?:CREATE|DROP)\s+(?:DATABASE|TABLESPACE|SUBSCRIPTION)\b/i' => 'CREATE or DROP DATABASE, TABLESPACE or SUBSCRIPTION',
	'/^(?:BEGIN|START\s+TRANSACTION|COMMIT|END|ROLLBACK(?!\s+TO\b)|ABORT)\b/i' => 'a transaction command'
];

/** A DO body and literal EXECUTE commands inside it are SQL. Other strings are data. */
function MigrationBlockCode(string $statement): ?string
{
	$unwrap = static function (string $kind, string $text): string
	{
		if ($kind === 'dollar')
		{
			$length = strpos($text, '$', 1) + 1;
			return substr($text, $length, -$length);
		}
		return str_replace("''", "'", substr($text, 1, -1));
	};

	$body = null;
	foreach (SqlText::Tokens($statement) as [$kind, $text])
	{
		if ($kind === 'estring' || ($body !== null && in_array($kind, ['string', 'dollar'], true)))
		{
			return null;
		}
		if ($kind === 'string' || $kind === 'dollar')
		{
			$body = $unwrap($kind, $text);
		}
	}
	if ($body === null)
	{
		return null;
	}

	$code = SqlText::Skeleton($body);
	$execute = false;
	foreach (SqlText::Tokens($body) as [$kind, $text])
	{
		if ($kind === 'line' || $kind === 'block' || trim($text) === '')
		{
			continue;
		}
		if ($execute && $kind === 'estring')
		{
			return null;
		}
		if ($execute && ($kind === 'string' || $kind === 'dollar'))
		{
			$code .= ';' . SqlText::Skeleton($unwrap($kind, $text));
		}
		$execute = $kind === 'other' && strtoupper($text) === 'EXECUTE';
	}
	return $code;
}

/** @return string[] What is wrong with one migration at or above the cut-over */
function CutoverProblems(int $number, string $file, ManagedSchema $schema): array
{
	$name = basename($file);
	$found = [];

	if (ReleaseRunner::DeclaredTables(file_get_contents($file)) === [])
	{
		$found[] = "$number: \"$name\" has no \"@alters\" header. Name the tables it changes, e.g. "
			. '"-- @alters stock, stock_log", or "none", or "*" for any table. The views on them are dropped before it runs.';
	}

	// The cut-over itself defines nothing either; it is held to the header alone because it is
	// written in PHP around the classes the runner uses.
	if ($number === DatabaseMigrationService::SCHEMA_OBJECTS_CUTOVER_MIGRATION_ID)
	{
		return $found;
	}

	foreach (SqlText::Statements(SqlText::OfMigration($file)) as $statement)
	{
		$skeleton = trim(SqlText::Skeleton($statement));

		foreach (NOT_IN_A_TRANSACTION as $pattern => $what)
		{
			if (preg_match($pattern, $skeleton) === 1)
			{
				$found[] = "$number: \"$name\" uses $what, which cannot run in the release's transaction. "
					. 'Put the statement in migrations/post-commit/' . str_pad((string)$number, 4, '0', STR_PAD_LEFT) . '.sql.';
			}
		}

		// A table-bound function is dropped by a numbered migration (ADR-0060 decision 9).
		if (preg_match('/^DROP\s+FUNCTION\b/i', $skeleton) === 1)
		{
			continue;
		}

		// A DO block may hold several definitions. Outside a block, only a statement
		// starting with CREATE defines a trigger.
		$inBlock = preg_match('/^DO\b/i', $skeleton) === 1;
		$triggerCode = $inBlock ? MigrationBlockCode($statement) : $skeleton;
		if ($triggerCode === null)
		{
			$found[] = "$number: \"$name\" must use a dollar-quoted or standard single-quoted DO body and EXECUTE literal so the checker can inspect the SQL.";
			continue;
		}

		$triggerDefinition = '/' . ($inBlock ? '\b' : '^') . 'CREATE\s+(?:OR\s+REPLACE\s+)?(?:CONSTRAINT\s+)?TRIGGER\s+(' . MANAGED_IDENTIFIER
			. ')\s+[^;]*?\sON\s+(' . MANAGED_NAME . ')/is';
		$code = SqlText::Code($statement);
		preg_match_all($triggerDefinition, $triggerCode, $triggers, PREG_SET_ORDER);

		foreach ($triggers as $trigger)
		{
			$triggerName = ManagedName($trigger[1]);
			$table = ManagedName($trigger[2]);
			$local = str_starts_with($table, 'public.') ? substr($table, strlen('public.')) : $table;
			$qualified = str_contains($table, '.') ? $table : 'public.' . $table;
			if ($schema->Get('trigger:' . $local . '/' . $triggerName) !== null
				|| $schema->Get('trigger:' . $qualified . '/' . $triggerName) !== null)
			{
				$found[] = "$number: \"$name\" creates the trigger $triggerName on $local, which db/pgsql/schema/ defines. Change its file instead.";
			}
		}

		foreach ($schema->Objects() as $object)
		{
			$pattern = match ($object->Kind)
			{
				// A column may share a function's name, and only a call or a definition has the parenthesis.
				ManagedObject::FUNCTION => '/(?<![\w$])"?' . preg_quote($object->Name, '/') . '"?\s*\(/i',
				ManagedObject::VIEW => '/(?<![\w$])' . preg_quote($object->Name, '/') . '(?![\w$])/i',
				default => null
			};

			if ($pattern !== null && preg_match($pattern, $code) === 1)
			{
				$found[] = "$number: \"$name\" names the {$object->Kind} {$object->Name}, which db/pgsql/schema/ defines. A numbered "
					. 'migration uses tables only, so that it does the same on every upgrade path: change the object in its '
					. 'file, and write the SQL the migration needs into the migration.';
			}
		}
	}

	return array_values(array_unique($found));
}

/**
 * The triggers on a declared table whose functions name a view the declaration drops. A migration
 * that writes the table fails when one fires.
 *
 * @param string[] $tables
 * @return string[]
 */
function TriggersThatWillFail(array $tables, ManagedSchema $schema): array
{
	$views = $schema->Objects(ManagedObject::VIEW);
	$names = fn (ManagedObject $object) => array_map('strtolower', preg_split('/[^\w$]+/', SqlText::Code($object->Text)));
	$dropped = [];

	foreach ($views as $view)
	{
		$reads = $names($view);

		foreach (array_keys($schema->DependencyClosure($view)) as $key)
		{
			array_push($reads, ...$names($schema->Get($key)));
		}

		if ($tables === ['*'] || array_intersect($tables, $reads) !== [])
		{
			$dropped[] = strtolower($view->Name);
		}
	}

	$failing = [];

	foreach ($schema->Objects(ManagedObject::TRIGGER) as $trigger)
	{
		$table = strtok($trigger->Name, '/');

		if ($tables !== ['*'] && !in_array($table, $tables, true))
		{
			continue;
		}

		foreach ($schema->Objects(ManagedObject::FUNCTION) as $function)
		{
			if (preg_match('/\bEXECUTE\s+(?:FUNCTION|PROCEDURE)\s+"?' . preg_quote($function->Name, '/') . '"?\s*\(/i', SqlText::Code($trigger->Text)) === 1
				&& array_intersect($dropped, $names($function)) !== [])
			{
				$failing[] = $trigger->Name;
			}
		}
	}

	return $failing;
}

$managed = ManagedSchema::Load((getenv('VICTUAL_ROOT') ?: dirname(__DIR__, 2)) . '/db/pgsql/schema');

foreach ($byNumber as $number => $files)
{
	if ($number < DatabaseMigrationService::SCHEMA_OBJECTS_CUTOVER_MIGRATION_ID
		|| $number === DatabaseMigrationService::DOALWAYS_MIGRATION_ID || $number === DatabaseMigrationService::EMERGENCY_MIGRATION_ID)
	{
		continue;
	}

	foreach ([$files['generic'] ?? null, ...array_values($files['specific'] ?? [])] as $name)
	{
		if ($name === null)
		{
			continue;
		}

		array_push($problems, ...CutoverProblems($number, $migrationsPath . '/' . $name, $managed));
		$tables = ReleaseRunner::DeclaredTables(file_get_contents($migrationsPath . '/' . $name));

		if ($number > DatabaseMigrationService::SCHEMA_OBJECTS_CUTOVER_MIGRATION_ID && ($failing = TriggersThatWillFail($tables, $managed)) !== [])
		{
			echo "  NOTE $number: these triggers read a view this migration's \"@alters\" drops: " . implode(', ', $failing)
				. '. If it writes their table, disable them by name in the same file and enable them again.' . "\n";
		}
	}
}

foreach (glob($migrationsPath . '/post-commit/*') as $file)
{
	if (preg_match('/^(\d{4})\.sql$/', basename($file), $match) !== 1 || !isset($byNumber[(int)$match[1]]) || (int)$match[1] <= DatabaseMigrationService::SCHEMA_OBJECTS_CUTOVER_MIGRATION_ID)
	{
		$problems[] = 'migrations/post-commit/' . basename($file) . ' does not carry the number of a migration above the cut-over ('
			. DatabaseMigrationService::SCHEMA_OBJECTS_CUTOVER_MIGRATION_ID . ').';
	}
}

echo 'Checked ' . $checked . ' migration number(s) above the baseline ('
	. DatabaseMigrationService::BASELINE_MIGRATION_ID . '), '
	. count($reserved) . " claimed in migrations/RESERVATIONS.md.\n";

foreach ($warnings as $warning)
{
	echo "  WARNING (--allow-reserved-holes): $warning\n";
}

if (empty($problems))
{
	echo (empty($warnings) ? "MIGRATION NUMBERING OK\n"
		: "MIGRATION NUMBERING OK, EXCEPT " . count($warnings) . " WAIVED HOLE(S)\n");
	exit(0);
}

foreach ($problems as $problem)
{
	echo '  ' . $problem . "\n";
}

echo "\n" . count($problems) . " migration numbering problem(s)\n";
exit(1);
