<?php

// Does the boot check notice a schema that is wrong, and only when it is wrong?
//
//   php schemagatetest.php
//
// Runs against whichever engine VICTUAL_DATAPATH's config.php selects, so the runner can
// point it at SQLite and then at PostgreSQL. See run-tests.sh.
//
// Two failures found in review of plan 10's pull request are what this phase exists to
// keep closed, and neither is visible to any other phase: the other five compare engines
// or exercise write paths, and none of them ever asks the application what it thinks the
// schema version is.
//
// The first is that a maximum is not a schema version. Migrations reach master in the
// order their pull requests merge, so a database can hold 0257 and 0259 and never have
// run 0258 — and MAX(migration) then reports the same 259 a fully migrated database
// reports. A gate built on the maximum calls that schema current forever. Case 2 below
// digs exactly that hole and asserts both halves: that the set-based check finds it, and
// that the maximum-based check would not have.
//
// The second is that not every database failure means "nothing has been migrated". A
// catch wide enough to cover an unreachable server, a role that may not read the table or
// a malformed query, answering zero for all of them, tells an operator whose database is
// down to run migrations at it. Cases 3 to 5 pin the line: a missing migrations table is
// the one condition that reads as an empty database, and it has to be recognised on both
// engines — which is what makes this a differential question rather than a unit test.
// SQLite reports nearly everything as HY000 and PostgreSQL gives each condition its own
// SQLSTATE, so the two implementations of DatabaseDialect::IsMissingTableError() have
// nothing in common except the answer they have to agree on.
//
// Cases 6 and 7 are a third failure, found 2026-09-04 rather than in review: the migrations
// table is also a flag store, and the gate was reading its one non-migration row as a
// migration from the future. They are a pair on purpose - the fix has to stop the demo
// marker being a schema version without stopping a genuine rollback being one.
//
// Cases 8 to 11 are ADR-0060's. Views, functions and triggers have files and no numbers, so on
// PostgreSQL the numbers can all match while the objects are another build's. Case 8 asks the
// request-time check, 9 the row a batched release leaves, and 10 and 11 the migration run that
// an older image makes against a newer one's objects.
//
// The database is mutated as each case needs and restored immediately afterwards, in a
// finally: the runner builds this database from nothing, but a phase that leaves a
// database it damaged behind is a phase that will eventually be run against something
// that matters.

define('VICTUAL_ROOT_PATH', getenv('VICTUAL_ROOT') ?: dirname(__DIR__, 2));

if (!defined('VICTUAL_DATAPATH'))
{
	define('VICTUAL_DATAPATH', getenv('VICTUAL_DATAPATH') ?: VICTUAL_ROOT_PATH . '/data');
}

require_once VICTUAL_ROOT_PATH . '/packages/autoload.php';

if (file_exists(VICTUAL_DATAPATH . '/config.php'))
{
	require_once VICTUAL_DATAPATH . '/config.php';
}

require_once VICTUAL_ROOT_PATH . '/config-dist.php';

if (!defined('VICTUAL_USER_ID'))
{
	define('VICTUAL_USER_ID', 1);
}

use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Victual\Middleware\SchemaVersionMiddleware;
use Victual\Services\Database\Schema\ManagedSchema;
use Victual\Services\Database\Schema\ReleaseOptions;
use Victual\Services\Database\Schema\SchemaState;
use Victual\Services\DatabaseMigrationService;
use Victual\Services\DatabaseService;

$db = DatabaseService::GetInstance();
$pdo = $db->GetDbConnectionRaw();
$dialect = $db->GetDialect();
$engine = $dialect->GetName();
$service = DatabaseMigrationService::GetInstance();

$required = DatabaseMigrationService::GetRequiredMigrationNumbers($dialect);
$failures = 0;

/**
 * Drops the service's per-request memo of the applied migrations.
 *
 * Reached by reflection on purpose. The memo is dropped in production by the one thing
 * that can invalidate it — a migration run — and adding a public way to clear it so that
 * this file can ask the same question six times would be test scaffolding in shipped
 * code. A devtool reaching into a private static is the smaller cost.
 */
function ForgetMemo(): void
{
	$memo = new ReflectionProperty(DatabaseMigrationService::class, 'AppliedMigrationNumbers');
	$memo->setValue(null, null);
}

function Ok(string $label, string $detail): void
{
	printf("  ok     %-34s %s\n", $label, $detail);
}

function Fail(string $label, string $detail): void
{
	global $failures;

	$failures++;
	printf("  FAIL   %-34s %s\n", $label, $detail);
}

function Check(string $label, bool $condition, string $expected, string $actual): void
{
	$condition ? Ok($label, $actual) : Fail($label, 'expected ' . $expected . ', got ' . $actual);
}

/** The error the given statement fails with, or null when it does not fail. */
function ErrorFrom(PDO $pdo, string $sql): ?PDOException
{
	try
	{
		$pdo->query($sql);

		return null;
	}
	catch (PDOException $ex)
	{
		return $ex;
	}
}

echo 'The schema version gate (' . $engine . ")\n\n";

// --- 1. A migrated database is current --------------------------------------------

ForgetMemo();
$missing = $service->GetMissingMigrationNumbers($dialect);
$unknown = $service->GetUnknownMigrationNumbers($dialect);

Check('a migrated database is current',
	empty($missing) && empty($unknown),
	'nothing missing and nothing unknown',
	'missing [' . implode(',', $missing) . '], unknown [' . implode(',', $unknown) . ']');

// --- 2. A hole below the maximum --------------------------------------------------
//
// The second highest required migration, so that deleting it leaves MAX(migration)
// exactly where it was. That is the shape the review described: #36 applies 0257 and
// 0259, #34 then introduces 0258, and the maximum never notices.

$hole = $required[count($required) - 2];

try
{
	$pdo->exec('DELETE FROM migrations WHERE migration = ' . $hole);

	ForgetMemo();
	$missing = $service->GetMissingMigrationNumbers($dialect);
	$applied = $service->GetAppliedMigrationNumber();
	$latest = DatabaseMigrationService::GetLatestMigrationNumber($dialect);

	Check('an interior migration is missed',
		$missing === [$hole],
		'missing [' . $hole . ']',
		'missing [' . implode(',', $missing) . ']');

	// Not a redundant assertion of the line above: this is the half that says the case
	// is worth having. If the maximum ever stops matching here, the hole moved rather
	// than the check improving, and case 2 has quietly stopped testing anything.
	Check('...which a maximum cannot see',
		$applied === $latest,
		'the old MAX-based check to report the schema current (' . $latest . ')',
		'MAX(migration) = ' . $applied . ', code at ' . $latest);
}
finally
{
	$pdo->exec('INSERT INTO migrations (migration) VALUES (' . $hole . ')');
	ForgetMemo();
}

// --- 3. No migrations table at all ------------------------------------------------

$pdo->exec('ALTER TABLE migrations RENAME TO migrations_schemagate_probe');

try
{
	ForgetMemo();
	$applied = $service->GetAppliedMigrationNumbers();
	$missing = $service->GetMissingMigrationNumbers($dialect);

	Check('no migrations table reads as empty',
		$applied === [] && $missing === $required,
		'nothing applied and every migration missing',
		count($applied) . ' applied, ' . count($missing) . ' of ' . count($required) . ' missing');
}
catch (PDOException $ex)
{
	Fail('no migrations table reads as empty', 'the check threw: ' . $ex->getMessage());
}
finally
{
	$pdo->exec('ALTER TABLE migrations_schemagate_probe RENAME TO migrations');
	ForgetMemo();
}

// --- 4. Every other failure propagates --------------------------------------------
//
// The migrations table is there and unreadable in a different way, which is the cheapest
// stand-in for the failures that actually matter — an unreachable server, a role without
// SELECT, a statement timeout. All of them have to reach the caller rather than be
// answered with "nothing has been migrated yet".

$pdo->exec('ALTER TABLE migrations RENAME COLUMN migration TO migration_schemagate_probe');

try
{
	ForgetMemo();

	try
	{
		$applied = $service->GetAppliedMigrationNumbers();
		Fail('an unrelated failure propagates', 'the check answered [' . implode(',', $applied) . '] instead of throwing');
	}
	catch (PDOException $ex)
	{
		Ok('an unrelated failure propagates', 'SQLSTATE ' . ($ex->errorInfo[0] ?? $ex->getCode()));
	}

	// And it must not have been remembered. A memoized failure would answer every later
	// request in this process with a lie that outlives the fault.
	ForgetMemo();
}
finally
{
	$pdo->exec('ALTER TABLE migrations RENAME COLUMN migration_schemagate_probe TO migration');
	ForgetMemo();
}

// --- 5. The detection itself ------------------------------------------------------
//
// Asked of the dialect directly, because this is where the two engines differ and where
// a wrong answer would be silent: on SQLite a missing table, a missing column and a
// syntax error share one SQLSTATE.

$missingTable = ErrorFrom($pdo, 'SELECT 1 FROM schemagate_absent_table');
$missingColumn = ErrorFrom($pdo, 'SELECT schemagate_absent_column FROM migrations');
$syntax = ErrorFrom($pdo, 'SELEC 1');

if ($missingTable === null || $missingColumn === null || $syntax === null)
{
	Fail('the missing-table error is recognised', 'one of the three probe statements did not fail at all');
}
else
{
	Check('a missing table is recognised',
		$dialect->IsMissingTableError($missingTable),
		'true',
		var_export($dialect->IsMissingTableError($missingTable), true) . ' (SQLSTATE ' . ($missingTable->errorInfo[0] ?? '?') . ')');

	Check('a missing column is not',
		!$dialect->IsMissingTableError($missingColumn),
		'false',
		var_export($dialect->IsMissingTableError($missingColumn), true) . ' (SQLSTATE ' . ($missingColumn->errorInfo[0] ?? '?') . ')');

	Check('a syntax error is not',
		!$dialect->IsMissingTableError($syntax),
		'false',
		var_export($dialect->IsMissingTableError($syntax), true) . ' (SQLSTATE ' . ($syntax->errorInfo[0] ?? '?') . ')');
}

// --- 6. The demo marker is bookkeeping, not a migration ---------------------------
//
// The migrations table doubles as a flag store: DemoDataGeneratorService records "the demo
// data already ran" as migration -1. Nothing has a file for -1, so a gate that reads every
// applied row as a schema version calls a demo instance "ahead of the code" - which it did,
// from the first request that seeded the data until the process was restarted into the same
// 503. Every probe in .devtools/frontend needs a demo instance, so this one row took the
// whole frontend harness offline for two days without anything reporting it.

$pdo->exec('INSERT INTO migrations (migration) VALUES (-1)');

try
{
	ForgetMemo();
	$applied = $service->GetAppliedMigrationNumbers();
	$unknown = $service->GetUnknownMigrationNumbers($dialect);
	$missing = $service->GetMissingMigrationNumbers($dialect);

	Check('the demo marker is not a migration',
		!in_array(-1, $applied, true) && empty($unknown) && empty($missing),
		'-1 absent from applied, nothing unknown, nothing missing',
		'-1 ' . (in_array(-1, $applied, true) ? 'present' : 'absent') . ', unknown [' . implode(',', $unknown) . ']');
}
finally
{
	$pdo->exec('DELETE FROM migrations WHERE migration = -1');
	ForgetMemo();
}

// --- 7. A genuinely rolled-back database still is one -----------------------------
//
// The other half of case 6, and the reason that fix is a filter on negative numbers rather
// than on "numbers with no file". An older image deployed against a database a newer one
// migrated has to stay refused: it is the failure that looks most like success, since every
// migration the running code knows about has been applied and only the ones it has never
// heard of are extra. A filter that widened far enough to swallow the demo marker and this
// case too would leave nothing behind to notice a rollback.

$rolledBack = $required[count($required) - 1] + 1;

$pdo->exec('INSERT INTO migrations (migration) VALUES (' . $rolledBack . ')');

try
{
	ForgetMemo();
	$unknown = $service->GetUnknownMigrationNumbers($dialect);

	Check('a rollback is still refused',
		$unknown === [$rolledBack],
		'unknown [' . $rolledBack . ']',
		'unknown [' . implode(',', $unknown) . ']');
}
finally
{
	$pdo->exec('DELETE FROM migrations WHERE migration = ' . $rolledBack);
	ForgetMemo();
}

// --- 8 to 11. The managed objects (ADR-0060) --------------------------------------

/** The status and the body the request-time check answers with; 200 when it lets a request through. */
function AskTheGate(): array
{
	global $pdo;
	ForgetMemo();
	$connection = new ReflectionProperty(\Victual\Services\DatabaseService::class, 'DbConnectionRaw');

	// A request connects as the application's login, and is refused as any other
	$connection->setValue(null, new PDO('pgsql:host=' . getenv('PGHOST') . ';port=' . getenv('PGPORT') . ';dbname=' . VICTUAL_DB_NAME, getenv('SUITE_APP_USER'), getenv('SUITE_APP_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]));

	$handler = new class implements \Psr\Http\Server\RequestHandlerInterface
	{
		public function handle(\Psr\Http\Message\ServerRequestInterface $request): \Psr\Http\Message\ResponseInterface
		{
			return new Response(200);
		}
	};

	try
	{
		$response = (new SchemaVersionMiddleware(new \DI\Container(), new \Slim\Psr7\Factory\ResponseFactory()))((new ServerRequestFactory())->createServerRequest('GET', '/api/system/info'), $handler);
	}
	finally
	{
		$connection->setValue(null, $pdo);
		ForgetMemo();
	}

	return [$response->getStatusCode(), (string)$response->getBody()];
}

function CheckGate(string $label, int $status, string $text): void
{
	[$actual, $body] = AskTheGate();
	Check($label, $actual === $status && ($text === '' || str_contains($body, $text)), $status . ' "' . $text . '"', $actual . ($body === '' ? '' : ' "' . trim(explode("\n", $body)[0]) . '"'));
}

if ($engine === 'pgsql')
{
	$ours = ManagedSchema::DigestOfThisImage();
	$image = $pdo->query('SELECT version, revision, commit_time FROM schema_image')->fetch(PDO::FETCH_NUM);
	$restore = fn () => $service->MigrateDatabase(true, null, new ReleaseOptions(AllowObjectDowngrade: true), fn () => null);

	CheckGate('matching objects are served', 200, '');

	try
	{
		$pdo->exec("UPDATE schema_objects SET file_sha256 = repeat('0', 64), source_sha256 = repeat('0', 64) WHERE kind = 'view' AND name = 'tasks_current'");
		$missing = $service->GetMissingMigrationNumbers($dialect);
		CheckGate('another build\'s objects are refused', 503, 'the database\'s views, functions and');
		Check('...which the numbers cannot see', $missing === [], 'no missing migration', 'missing [' . implode(',', $missing) . ']');

		// The newer build that put them there.
		$pdo->exec("UPDATE schema_image SET version = '999.0.0', revision = NULL, commit_time = NULL");
		$said = [];
		$ran = $service->MigrateDatabase(true, null, null, function (string $message, bool $security) use (&$said)
		{
			$said[] = $message;
		});
		Check('an older build leaves newer objects',
			$ran === false && SchemaState::Digest($pdo) !== $ours && str_contains(implode(' ', $said), '--allow-object-downgrade'),
			'false, the objects untouched and the option named',
			var_export($ran, true) . ', ' . (SchemaState::Digest($pdo) === $ours ? 'replaced' : 'untouched') . ', "' . implode(' ', $said) . '"');
		CheckGate('...and the older build serves nothing', 503, 'does not match this code');

		$ran = $restore();
		Check('...until it is told to replace them',
			$ran === true && SchemaState::Digest($pdo) === $ours,
			'true and this build\'s objects',
			var_export($ran, true) . ', ' . (SchemaState::Digest($pdo) === $ours ? 'replaced' : 'untouched'));
		CheckGate('...and then it serves', 200, '');
	}
	finally
	{
		$restore();
		$pdo->prepare('UPDATE schema_image SET version = ?, revision = ?, commit_time = ?')->execute($image);
	}

	$pdo->exec("INSERT INTO schema_release (version) VALUES ('999.0.0')");

	try
	{
		CheckGate('a release in progress is refused', 503, 'part-way through an upgrade');
		ForgetMemo();
		Check('...with every number and file matching',
			$service->GetMissingMigrationNumbers($dialect) === [] && SchemaState::Digest($pdo) === $ours,
			'nothing missing and the same digest', 'nothing missing and the same digest');
	}
	finally
	{
		$pdo->exec('DELETE FROM schema_release');
	}

	CheckGate('and served once its row is gone', 200, '');
}

// --- The database is where it started ---------------------------------------------

ForgetMemo();
$missing = $service->GetMissingMigrationNumbers($dialect);
$unknown = $service->GetUnknownMigrationNumbers($dialect);

Check('the database was left as found',
	empty($missing) && empty($unknown),
	'nothing missing and nothing unknown',
	'missing [' . implode(',', $missing) . '], unknown [' . implode(',', $unknown) . ']');

echo "\n";

if ($failures === 0)
{
	echo "SCHEMA GATE OK\n";
	exit(0);
}

echo $failures . " case(s) failed\n";
exit(1);
