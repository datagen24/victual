<?php

// Does bin/victual-db-import still read the SQLite databases it promises to read?
//
//   php import-tests.php
//
//   IMPORTTEST_DB_NAME                   the PostgreSQL database to import into
//   PGHOST, PGPORT, PGUSER, PGPASSWORD   how to reach it
//
// This is the phase ADR-0008 asks for by name. Once SQLite stops being a runtime engine,
// the importer reads a format nothing in this repository produces: its input drifts on
// somebody else's schedule and there is no second engine here whose behaviour would notice.
// Committed fixtures at both ends of the supported span, and assertions about what
// importing each of them produces, are what replace the engine that used to be the check.
//
// It drives the command rather than the class. DatabaseImporter is exercised in passing by
// three other phases; what has never been asserted is the thing an operator actually runs -
// its exit code, the target it leaves behind, and its refusals. The refusal cases are the
// half that only exists because of the span: a message that says "no" without saying what
// would have been accepted sends its reader to the source code.
//
// The fixtures are built by fixtures/import/make-fixtures.sh, which documents how and why
// there are two of them.

define('VICTUAL_ROOT_PATH', getenv('VICTUAL_ROOT') ?: dirname(__DIR__, 2));

require_once VICTUAL_ROOT_PATH . '/packages/autoload.php';
require_once VICTUAL_ROOT_PATH . '/tests/Support/Subprocess.php';

use Victual\Services\Database\DatabaseImporter;
use Victual\Services\Database\PostgresDialect;
use Victual\Services\Database\RoundTripFloat;
use Victual\Services\Database\ValueComparison;

const FIXTURE_DIR = __DIR__ . '/fixtures/import';

$dbName = getenv('IMPORTTEST_DB_NAME');

if (empty($dbName))
{
	exit('IMPORTTEST_DB_NAME must be set' . PHP_EOL);
}

$min = DatabaseImporter::SUPPORTED_SOURCE_MIGRATION_MIN;
$max = DatabaseImporter::SUPPORTED_SOURCE_MIGRATION_MAX;

$failures = 0;
$scratch = sys_get_temp_dir() . '/victual-import-tests-' . getmypid();

/** Prints one passing check line. */
function Ok(string $label, string $detail): void
{
	printf("  ok     %-46s %s\n", $label, $detail);
}

/** Counts a failure and prints one failing check line. */
function Fail(string $label, string $detail): void
{
	global $failures;

	$failures++;
	printf("  FAIL   %-46s %s\n", $label, $detail);
}

/** Reports a check as Ok() when the condition holds and as Fail() with the expected and actual values when it does not. */
function Check(string $label, bool $condition, string $expected, string $actual): void
{
	$condition ? Ok($label, $actual) : Fail($label, 'expected ' . $expected . ', got ' . $actual);
}

/**
 * A data directory whose config.php points at the target database, so the command under
 * test is configured the way an operator's installation is rather than through arguments
 * this command does not have.
 */
function DataPath(string $scratch, string $dbName): string
{
	$path = $scratch . '/data';

	if (!is_dir($path))
	{
		mkdir($path, 0700, true);
	}

	file_put_contents($path . '/config.php', "<?php\n"
		. "Setting('DB_DRIVER', 'pgsql');\n"
		. "Setting('DB_HOST', getenv('PGHOST'));\n"
		. "Setting('DB_PORT', intval(getenv('PGPORT')));\n"
		. "Setting('DB_NAME', " . var_export($dbName, true) . ");\n"
		. "Setting('DB_USER', getenv('PGUSER'));\n"
		. "Setting('DB_PASSWORD', getenv('PGPASSWORD'));\n");

	return $path;
}

/**
 * Runs bin/victual-db-import against $source and returns [exit code, combined output].
 *
 * The environment is passed through rather than inherited wholesale so that
 * DIFFTEST_SQLITE_RUNTIME does not reach it: the command under test must configure itself
 * as a PostgreSQL installation, and a suite that quietly handed it the escape hatch would
 * be testing something no operator can run.
 */
function RunImport(string $dataPath, string $source, array $flags = []): array
{
	$command = escapeshellcmd(PHP_BINARY) . ' ' . escapeshellarg(VICTUAL_ROOT_PATH . '/bin/victual-db-import')
		. ' ' . escapeshellarg($source);

	foreach ($flags as $flag)
	{
		$command .= ' ' . escapeshellarg($flag);
	}

	$environment = [
		'PATH' => getenv('PATH'),
		'PGHOST' => getenv('PGHOST'),
		'PGPORT' => getenv('PGPORT'),
		'PGUSER' => getenv('PGUSER'),
		'PGPASSWORD' => getenv('PGPASSWORD'),
		'VICTUAL_DB_ROLE_PREFIX' => getenv('VICTUAL_DB_ROLE_PREFIX'),
		'VICTUAL_DATAPATH' => $dataPath
	];

	// The coverage hook, when the run is measuring it: these are child processes and would
	// otherwise be the one part of the suite whose lines never show up.
	foreach (['PHP_INI_SCAN_DIR', 'VICTUAL_COVERAGE_DIR'] as $name)
	{
		if (getenv($name) !== false)
		{
			$environment[$name] = getenv($name);
		}
	}

	// The shell merges stderr into stdout, and the helper drains both pipes under a bound. A
	// string command runs through sh -c, so a timeout signals the shell, not the importer.
	try
	{
		$finished = \Victual\Tests\Support\Subprocess::run($command . ' 2>&1', $environment, VICTUAL_ROOT_PATH);
	}
	catch (RuntimeException $exception)
	{
		return [-1, 'could not start ' . $command];
	}

	if ($finished['timedOut'] || $finished['pipesHeldOpen'])
	{
		return [-1, \Victual\Tests\Support\Subprocess::Describe($finished)];
	}

	return [$finished['exit'], $finished['stdout'] . $finished['stderr']];
}

/**
 * A copy of $fixture whose recorded schema version has been moved to $version, for the
 * refusal cases.
 *
 * Only the migrations table is touched: the point is a source whose *claim* about itself is
 * outside the span, which is exactly what a database from an older grocy or a newer
 * something-else looks like from here. Rewriting the schema as well would be testing a
 * different refusal.
 */
function FixtureClaiming(string $fixture, int $version, string $scratch): string
{
	$path = $scratch . '/claims-' . $version . '.db';

	if (!is_dir($scratch))
	{
		mkdir($scratch, 0700, true);
	}

	copy($fixture, $path);

	$db = new \PDO('sqlite:' . $path);
	$db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
	$db->exec('DELETE FROM migrations');
	$db->exec('INSERT INTO migrations (migration) VALUES (' . $version . ')');
	$db = null;

	return $path;
}

/** Opens a PDO connection to the named database from the PG* environment, with exceptions on errors and empty strings kept as they are. */
function Target(string $dbName): \PDO
{
	$dsn = 'pgsql:host=' . getenv('PGHOST') . ';port=' . getenv('PGPORT') . ';dbname=' . $dbName;
	$pdo = new \PDO($dsn, getenv('PGUSER') ?: null, getenv('PGPASSWORD') ?: null);
	$pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
	$pdo->setAttribute(\PDO::ATTR_ORACLE_NULLS, \PDO::NULL_NATURAL);

	return $pdo;
}

/** Runs the query and returns the first column of its first row. */
function Scalar(\PDO $pdo, string $sql)
{
	return $pdo->query($sql)->fetchColumn();
}

/** All target rows, identity counters and trigger states, including target-only tables. */
function TargetState(\PDO $pdo): array
{
	$state = [];
	$tables = $pdo->query("SELECT table_name FROM information_schema.tables
		WHERE table_schema = current_schema() AND table_type = 'BASE TABLE' ORDER BY table_name")->fetchAll(\PDO::FETCH_COLUMN);
	foreach ($tables as $table)
	{
		$rows = $pdo->query('SELECT row_to_json(t)::text FROM "' . $table . '" t')->fetchAll(\PDO::FETCH_COLUMN);
		sort($rows);
		$state[$table] = $rows;
	}
	$sequences = $pdo->query('SELECT sequencename FROM pg_sequences
		WHERE schemaname = current_schema() ORDER BY sequencename')->fetchAll(\PDO::FETCH_COLUMN);
	foreach ($sequences as $sequence)
	{
		$state['identity sequences'][$sequence] = $pdo->query('SELECT last_value, is_called FROM "' . $sequence . '"')->fetch(\PDO::FETCH_ASSOC);
	}
	$state['trigger states'] = $pdo->query("SELECT c.relname, t.tgname, t.tgenabled
		FROM pg_trigger t JOIN pg_class c ON c.oid = t.tgrelid
		JOIN pg_namespace n ON n.oid = c.relnamespace
		WHERE n.nspname = current_schema() AND NOT t.tgisinternal
		ORDER BY c.relname, t.tgname")->fetchAll(\PDO::FETCH_ASSOC);

	return $state;
}

/** Deletes a file, or a directory and everything under it. */
function RemoveTree(string $path): void
{
	if (!is_dir($path))
	{
		@unlink($path);

		return;
	}

	foreach (scandir($path) ?: [] as $entry)
	{
		if ($entry === '.' || $entry === '..')
		{
			continue;
		}

		RemoveTree($path . '/' . $entry);
	}

	@rmdir($path);
}

echo 'SQLite import (span ' . $min . '-' . $max . ")\n";

$dataPath = DataPath($scratch, $dbName);

// Read before anything is imported: this is the policy the target's own migration run left,
// and it is what every assertion below compares an imported target against. Taken once
// rather than per fixture, because an import that dropped a row would otherwise be compared
// against its own damage on the second pass.
$policyBeforeImport = Target($dbName)->query('SELECT permission_name, entity, field FROM permission_fields
	ORDER BY permission_name, entity, field')->fetchAll(\PDO::FETCH_ASSOC);

if (empty($policyBeforeImport))
{
	Fail('the target has a price-visibility policy to keep', 'permission_fields is empty before any import - the target was not migrated past 0281');
}

// db/pgsql/view-leaves-seed.sql is migration 0299's statements carried for the importer, and
// the migration cannot be changed to read the file the way 0282 reads prices-seed.sql, so the
// two copies are held equal here. Comments and whitespace are not compared.
$statementsOf = fn(string $path) => array_values(array_filter(array_map(
	fn(string $statement) => trim(preg_replace('/\s+/', ' ', $statement)),
	explode(';', preg_replace('/--[^\n]*/', '', file_get_contents($path))))));
$seedStatements = $statementsOf(VICTUAL_ROOT_PATH . '/db/pgsql/view-leaves-seed.sql');
$migrationStatements = $statementsOf(VICTUAL_ROOT_PATH . '/migrations/0299.pgsql.sql');
Check('view-leaves-seed.sql matches migration 0299', $seedStatements === $migrationStatements && count($seedStatements) === 3,
	count($migrationStatements) . ' identical statements',
	$seedStatements === $migrationStatements ? count($seedStatements) . ' statements' : 'the statements differ');

// --- The two ends of the span import at all ----------------------------------------
//
// --force because the runner migrated the target with bin/victual-migrate, which seeds a
// fresh installation's rows - the state an operator's target is in when they reach for this
// command, and the reason the flag exists.

foreach ([$min, $max] as $version)
{
	$fixture = FIXTURE_DIR . '/victual-' . $version . '.db';

	echo PHP_EOL . 'A. A source at ' . $version . PHP_EOL;

	if (!is_readable($fixture))
	{
		Fail('the fixture exists', $fixture . ' is missing - run fixtures/import/make-fixtures.sh');

		continue;
	}

	[$code, $output] = RunImport($dataPath, $fixture, ['--force']);

	Check('the command exits 0', $code === 0, 'exit 0', 'exit ' . $code . ($code === 0 ? '' : ': ' . trim($output)));

	if ($code !== 0)
	{
		continue;
	}

	$target = Target($dbName);

	// Every row that was in the source is in the target. Asserted per table rather than as
	// a total, because a total hides a table that copied nothing against another that
	// copied twice - and the tables the older fixture does not have at all are exactly the
	// case this is here to watch.
	$source = new \PDO('sqlite:' . $fixture);
	$source->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);

	$mismatched = [];
	$compared = 0;

	foreach ($source->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'")->fetchAll(\PDO::FETCH_COLUMN) as $table)
	{
		if (in_array($table, DatabaseImporter::NOT_COPIED_TABLES, true))
		{
			continue;
		}

		try
		{
			$expected = intval(Scalar($source, 'SELECT COUNT(*) FROM "' . $table . '"'));
			// Compare the frozen source rows; separately assert the six new grants below.
			$where = $table === 'permission_hierarchy' ? ' WHERE id <= 30' : ($table === 'user_permissions' ? ' WHERE permission_id <= 30' : '');
			$actual = intval(Scalar($target, 'SELECT COUNT(*) FROM "' . $table . '"' . $where));
		}
		catch (\PDOException $ex)
		{
			// A table the target does not have is not a failure of the copy: the target is
			// migrated for its own engine and the source is a foreign schema. It is a
			// failure of this assertion to be able to say anything, so it is named.
			$mismatched[] = $table . ' (not in the target)';

			continue;
		}

		$compared++;

		if ($expected !== $actual)
		{
			$mismatched[] = $table . ' (' . $expected . ' -> ' . $actual . ')';
		}
	}

	Check('every table copied its rows', empty($mismatched), 'no differences',
		empty($mismatched) ? $compared . ' tables compared' : implode(', ', $mismatched));

	$leaves = Scalar($target, "SELECT COUNT(*) FROM permission_hierarchy WHERE name IN ('STOCK_VIEW','SHOPPINGLIST_VIEW','CHORES_VIEW','TASKS_VIEW','RECIPES_VIEW','MEALPLAN_VIEW')");
	Check('six read leaves restored after copy', (int)$leaves === 6, '6', (string)$leaves);
	$backfilled = Scalar($target, "SELECT COUNT(*) FROM user_permissions up JOIN permission_hierarchy p ON p.id=up.permission_id WHERE p.name IN ('STOCK_VIEW','SHOPPINGLIST_VIEW','CHORES_VIEW','TASKS_VIEW','RECIPES_VIEW','MEALPLAN_VIEW')");
	$expectedGrants = 6 * (int)Scalar($source, 'SELECT COUNT(*) FROM users');
	Check('imported users keep all previous reads', (int)$backfilled === $expectedGrants, (string)$expectedGrants, (string)$backfilled);
	$roleGrants = Scalar($target, 'SELECT COUNT(*) FROM role_permissions');
	// roles-seed.sql's 28, then migration 0320's: the household manager's 12 grants and the two
	// open definition reads on each of the five built-in roles.
	Check('built-in role grants restored', (int)$roleGrants === 28 + 12 + 2 * 5, '50', (string)$roleGrants);

	// Plan 19 piece 2's half of the tree. permission_fields references
	// permission_hierarchy(name), so the importer's TRUNCATE ... CASCADE empties it even
	// though it is never copied - and the source cannot restore it, the SQLite line being
	// frozen below the migration that created it. Compared against what the target held
	// before the import rather than against a row count written down here, so a policy row
	// added to db/pgsql/prices-seed.sql later is covered without this assertion being
	// edited. Issue #176 item 1.
	$policy = $target->query('SELECT permission_name, entity, field FROM permission_fields
		ORDER BY permission_name, entity, field')->fetchAll(\PDO::FETCH_ASSOC);
	Check('the price-visibility policy survived the import', $policy === $policyBeforeImport,
		count($policyBeforeImport) . ' rows, unchanged', count($policy) . ' rows'
			. ($policy === $policyBeforeImport ? '' : ' - the policy differs'));

	$pricesLeaf = Scalar($target, "SELECT COUNT(*) FROM permission_hierarchy WHERE name = 'STOCK_PRICES_VIEW'");
	Check('STOCK_PRICES_VIEW restored after copy', (int)$pricesLeaf === 1, '1', (string)$pricesLeaf);

	// It has to be a *descendant of STOCK_PURCHASE* and not merely present: the whole of
	// migration 0281's argument is that nesting is what makes "a Child holds neither STOCK
	// nor STOCK_PURCHASE, so prices stay hidden" a fact of the hierarchy rather than a rule
	// kept in sync by hand. A restored row whose parent is NULL, or is STOCK, would leave
	// every check in price-visibility-tests.php passing on a fresh database and failing on
	// an imported one.
	$parent = Scalar($target, "SELECT parent.name FROM permission_hierarchy child
		JOIN permission_hierarchy parent ON parent.id = child.parent
		WHERE child.name = 'STOCK_PRICES_VIEW'");
	Check('STOCK_PRICES_VIEW hangs off STOCK_PURCHASE', $parent === 'STOCK_PURCHASE',
		'STOCK_PURCHASE', $parent === false ? 'no parent row' : (string)$parent);

	// Migration 0299's three read leaves, which the battery, calendar and equipment pages
	// and APIs check (tests/Pgsql/ViewPermissionGatingTest.php). They are nested under their
	// parents for the same reason as STOCK_PRICES_VIEW above, so every holder of the parent
	// reaches them through permission_tree - ADMIN included, which holds no leaf directly.
	// The SQLite line is frozen below 0299, so the source cannot carry these rows and the
	// TRUNCATE ... CASCADE removes the ones the target's migration run made. Without the
	// restore every user, ADMIN too, is refused those pages after an import.
	$viewLeaves = ['BATTERIES_VIEW' => 'BATTERIES', 'CALENDAR_VIEW' => 'CALENDAR', 'EQUIPMENT_VIEW' => 'EQUIPMENT'];
	$viewLeafList = "'" . implode("', '", array_keys($viewLeaves)) . "'";

	foreach ($viewLeaves as $leaf => $expectedParent)
	{
		$parent = Scalar($target, "SELECT parent.name FROM permission_hierarchy child
			JOIN permission_hierarchy parent ON parent.id = child.parent
			WHERE child.name = '" . $leaf . "'");
		Check($leaf . ' hangs off ' . $expectedParent, $parent === $expectedParent,
			$expectedParent, $parent === false ? 'no row' : (string)$parent);
	}

	// user_permissions_resolved is what User::HasPermission() reads, so this is the check
	// User::CheckPermission() makes on those pages.
	$adminResolved = Scalar($target, "SELECT COUNT(DISTINCT permission_name) FROM user_permissions_resolved
		WHERE user_id = (SELECT id FROM users WHERE username = 'admin') AND permission_name IN (" . $viewLeafList . ')');
	Check('ADMIN resolves the three view leaves', (int)$adminResolved === 3, '3', (string)$adminResolved);

	// A role holder reaches them through role_permissions. Adult holds all three parents in
	// db/pgsql/roles-seed.sql; Child holds CALENDAR only, which keeps this from passing on a
	// view that resolved every leaf for everyone. Rolled back so the rest of the phase sees
	// the imported target unchanged.
	$target->beginTransaction();

	try
	{
		$target->exec("INSERT INTO users (username, password) VALUES ('import-test-adult', 'fixture'), ('import-test-child', 'fixture')");
		$target->exec("DELETE FROM user_permissions WHERE user_id IN (SELECT id FROM users WHERE username IN ('import-test-adult', 'import-test-child'))");
		$target->exec("INSERT INTO user_roles (user_id, role_id) SELECT u.id, r.id FROM users u JOIN roles r
			ON (u.username, r.code) IN (('import-test-adult', 'ADULT'), ('import-test-child', 'CHILD'))");
		$resolvedFor = fn(string $username) => implode(',', $target->query("SELECT permission_name FROM user_permissions_resolved
			WHERE user_id = (SELECT id FROM users WHERE username = '" . $username . "') AND permission_name IN (" . $viewLeafList . ')
			ORDER BY permission_name')->fetchAll(\PDO::FETCH_COLUMN));
		$adultResolved = $resolvedFor('import-test-adult');
		$childResolved = $resolvedFor('import-test-child');
	}
	finally
	{
		$target->rollBack();
	}
	Check('the Adult role resolves the three view leaves', $adultResolved === 'BATTERIES_VIEW,CALENDAR_VIEW,EQUIPMENT_VIEW',
		'BATTERIES_VIEW,CALENDAR_VIEW,EQUIPMENT_VIEW', $adultResolved === '' ? 'none' : $adultResolved);
	Check('the Child role resolves CALENDAR_VIEW only', $childResolved === 'CALENDAR_VIEW',
		'CALENDAR_VIEW', $childResolved === '' ? 'none' : $childResolved);

	// Migration 0308's MASTER_DATA_ADD (ADR-0043 decision 1, issue 742), restored by
	// db/pgsql/master-data-add-seed.sql for the same reason as the leaves above: the SQLite
	// line is frozen below 0308, so TRUNCATE ... CASCADE leaves the importer nothing to copy.
	// Without the restore, creating a product, location, unit, group or store through the API
	// would be refused for every account after an import, ADMIN included.
	$addParent = Scalar($target, "SELECT parent.name FROM permission_hierarchy child
		JOIN permission_hierarchy parent ON parent.id = child.parent
		WHERE child.name = 'MASTER_DATA_ADD'");
	Check('MASTER_DATA_ADD hangs off MASTER_DATA_EDIT', $addParent === 'MASTER_DATA_EDIT',
		'MASTER_DATA_EDIT', $addParent === false ? 'no row' : (string)$addParent);

	$target->beginTransaction();

	try
	{
		$target->exec("INSERT INTO users (username, password) VALUES ('import-test-adult', 'fixture'), ('import-test-child', 'fixture'), ('import-test-editor', 'fixture')");
		$target->exec("DELETE FROM user_permissions WHERE user_id IN (SELECT id FROM users WHERE username IN ('import-test-adult', 'import-test-child', 'import-test-editor'))");
		$target->exec("INSERT INTO user_roles (user_id, role_id) SELECT u.id, r.id FROM users u JOIN roles r
			ON (u.username, r.code) IN (('import-test-adult', 'ADULT'), ('import-test-child', 'CHILD'))");
		$target->exec("INSERT INTO user_permissions (user_id, permission_id) SELECT u.id, p.id FROM users u, permission_hierarchy p
			WHERE u.username = 'import-test-editor' AND p.name = 'MASTER_DATA_EDIT'");
		$resolvesAdd = fn(string $username) => (int)Scalar($target, "SELECT COUNT(*) FROM user_permissions_resolved
			WHERE user_id = (SELECT id FROM users WHERE username = '" . $username . "') AND permission_name = 'MASTER_DATA_ADD'");
		$addAdmin = $resolvesAdd('admin');
		$addEditor = $resolvesAdd('import-test-editor');
		$addAdult = $resolvesAdd('import-test-adult');
		$addChild = $resolvesAdd('import-test-child');
	}
	finally
	{
		$target->rollBack();
	}
	Check('ADMIN resolves MASTER_DATA_ADD', $addAdmin === 1, '1', (string)$addAdmin);
	Check('a MASTER_DATA_EDIT-only account resolves MASTER_DATA_ADD', $addEditor === 1, '1', (string)$addEditor);
	Check('the Adult role does not resolve MASTER_DATA_ADD', $addAdult === 0, '0', (string)$addAdult);
	Check('the Child role does not resolve MASTER_DATA_ADD', $addChild === 0, '0', (string)$addChild);

	// Migration 0320's permission catalog (ADR-0057, plan 42), restored by
	// permission_catalog_seed() after the files above. The importer ran ADR-0057 decision 2's
	// comparison over every imported user and key on the way; reaching this line means it
	// passed. What is checked here is that the restore is complete.
	$catalogMissing = (int)Scalar($target, 'SELECT COUNT(*) FROM permission_catalog_leaves() c
		LEFT JOIN permission_hierarchy ph ON ph.name = c.name
		LEFT JOIN permission_hierarchy pp ON pp.id = ph.parent
		WHERE pp.name IS DISTINCT FROM c.parent');
	Check('every catalog leaf is restored under its parent', $catalogMissing === 0, '0 misplaced or missing', (string)$catalogMissing);
	$managerGrants = (int)Scalar($target, "SELECT COUNT(*) FROM roles r JOIN role_permissions rp ON rp.role_id = r.id WHERE r.code = 'HOUSEHOLD_MANAGER' AND r.builtin = 1");
	Check('the household manager role has its 14 grants back', $managerGrants === 14, '14', (string)$managerGrants);
	$withoutOpenRead = (int)Scalar($target, "SELECT COUNT(*) FROM users u WHERE NOT EXISTS (SELECT 1 FROM user_permissions_resolved r
		WHERE r.user_id = u.id AND r.permission_name = 'USERFIELDS_READ')");
	Check('every imported user resolves USERFIELDS_READ', $withoutOpenRead === 0, '0 users without it', (string)$withoutOpenRead);
	// ADR-0057 piece 2: the same direct grant UsersService::CreateUser() writes for a new user.
	$withoutDirectRead = (int)Scalar($target, "SELECT COUNT(*) FROM users u CROSS JOIN permission_hierarchy p
		WHERE p.name IN ('USERFIELDS_READ', 'USERENTITIES_READ')
		AND NOT EXISTS (SELECT 1 FROM user_permissions up WHERE up.user_id = u.id AND up.permission_id = p.id)");
	Check('every imported user is granted both definition reads directly', $withoutDirectRead === 0, '0 missing grants', (string)$withoutDirectRead);
	$adminTaskDelete = (int)Scalar($target, "SELECT COUNT(*) FROM user_permissions_resolved WHERE user_id = (SELECT id FROM users WHERE username = 'admin') AND permission_name = 'TASKS_DELETE'");
	Check('ADMIN resolves TASKS_DELETE after an import', $adminTaskDelete === 1, '1', (string)$adminTaskDelete);

	// The two row transformations the target's own migration run could not see, because it
	// ran against an empty database and the rows arrived afterwards.
	$dangerous = Scalar($target, "SELECT COUNT(*) FROM recipes WHERE description LIKE '%<script%' OR description LIKE '%onerror%'");
	Check('stored HTML was purified', intval($dangerous) === 0, '0 rows carrying a payload', $dangerous . ' rows');

	$readable = Scalar($target, "SELECT COUNT(*) FROM api_keys WHERE key_type = 'default' AND api_key !~ '^[0-9a-f]{64}$'");
	Check('regular API keys were hashed', intval($readable) === 0, '0 readable keys', $readable . ' readable');

	// ...and the exception migration 0264 makes, which has to survive being applied twice.
	$calendar = Scalar($target, "SELECT COUNT(*) FROM api_keys WHERE key_type <> 'default' AND api_key ~ '^[0-9a-f]{64}$'");
	Check('calendar keys stay readable', intval($calendar) === 0, '0 hashed calendar keys', $calendar . ' hashed');

	// An empty string is not a NULL. The importer sets PDO::NULL_NATURAL on the source for
	// this, and the failure it prevents is silent: a NOT NULL column rejecting a row, or a
	// value that was "" coming back as nothing.
	$emptyString = Scalar($target, "SELECT COUNT(*) FROM shopping_locations WHERE description = ''");
	Check('an empty string stayed an empty string', intval($emptyString) === 1, '1 row', $emptyString . ' rows');

	// The target keeps its own migration history rather than the source's, which is what
	// stops a PostgreSQL database claiming it ran the SQLite-only files.
	$claimsSqliteOnly = Scalar($target, 'SELECT COUNT(*) FROM migrations WHERE migration = 256');
	Check('the target kept its own migration history', intval($claimsSqliteOnly) === 0,
		'no SQLite-only migration recorded', $claimsSqliteOnly . ' recorded');

	$source = null;
	$target = null;
}

// --- Importing the same source twice ------------------------------------------------
//
// An operator who runs this again - after a failed first attempt, or to refresh a staging
// copy - must get the same target rather than a doubled one, and in particular must not
// have their API keys hashed a second time. A hash of a hash is a well-formed value that
// nothing rejects and every client is locked out by.

echo PHP_EOL . 'B. The same source imported twice' . PHP_EOL;

$fixture = FIXTURE_DIR . '/victual-' . $min . '.db';

if (is_readable($fixture))
{
	[$code] = RunImport($dataPath, $fixture, ['--force']);
	$target = Target($dbName);
	$firstPass = Scalar($target, "SELECT api_key FROM api_keys WHERE key_type = 'default' ORDER BY id LIMIT 1");

	[$code, $output] = RunImport($dataPath, $fixture, ['--force']);
	Check('the second run exits 0', $code === 0, 'exit 0', 'exit ' . $code . ($code === 0 ? '' : ': ' . trim($output)));

	$secondPass = Scalar($target, "SELECT api_key FROM api_keys WHERE key_type = 'default' ORDER BY id LIMIT 1");
	Check('the key is hashed once, not twice', $firstPass === $secondPass,
		'the same hash', $firstPass === $secondPass ? substr((string)$secondPass, 0, 12) . '...' : 'it changed');

	$target = null;
}

// --- Outside the span ----------------------------------------------------------------

echo PHP_EOL . 'C. A source outside the span' . PHP_EOL;

foreach ([$min - 1, $max + 1] as $version)
{
	$doctored = FixtureClaiming(FIXTURE_DIR . '/victual-' . $max . '.db', $version, $scratch);

	[$code, $output] = RunImport($dataPath, $doctored, ['--force']);

	Check('a source at ' . $version . ' is refused', $code !== 0, 'a non-zero exit', 'exit ' . $code);

	// Both numbers, because the operator's next question is "then what would you take?" and
	// an error that does not answer it sends them to the source code.
	$namesBoth = str_contains($output, (string)$min) && str_contains($output, (string)$max);
	Check('the refusal names both ends of the span', $namesBoth,
		$min . ' and ' . $max . ' in the message', $namesBoth ? 'it does' : trim($output));

	unlink($doctored);
}

// --- A file that is not one of ours ---------------------------------------------------

echo PHP_EOL . 'D. A source that is not a grocy or Victual database' . PHP_EOL;

if (!is_dir($scratch))
{
	mkdir($scratch, 0700, true);
}

$empty = $scratch . '/empty.db';
$db = new \PDO('sqlite:' . $empty);
$db->exec('CREATE TABLE something (id INTEGER)');
$db = null;

[$code, $output] = RunImport($dataPath, $empty, ['--force']);
Check('an unrelated SQLite file is refused', $code !== 0, 'a non-zero exit', 'exit ' . $code);
unlink($empty);

[$code, $output] = RunImport($dataPath, $scratch . '/does-not-exist.db');
Check('a missing file is refused', $code !== 0, 'a non-zero exit', 'exit ' . $code);

echo PHP_EOL . 'E. Live labels guard the actual command, including --force' . PHP_EOL;
$target = Target($dbName);
$identity = new \Victual\Services\Labels\LabelIdentityService($target);
$locationId = (int)Scalar($target, "INSERT INTO locations (name) VALUES ('Import label test') RETURNING id");
$context = $identity->LocationContext($locationId);
$target->beginTransaction();
$labelUid = $identity->IssueLocation($locationId, (int)$context['import_epoch']);
$target->commit();
foreach ([[], ['--force']] as $flags)
{
	[$code, $output] = RunImport($dataPath, $fixture, $flags);
	Check('live labels refuse import ' . implode(' ', $flags), $code !== 0 && str_contains($output, '1 live label(s)'),
		'refusal naming one live label', 'exit ' . $code);
}
Check('refusal preserves the labelled location', $identity->LocationContext($locationId) === $context,
	'unchanged location and epoch', 'location and epoch compared');
$target->exec('DELETE FROM locations WHERE id = ' . $locationId);
// Resolve() takes a per-kind callable rather than a single flag since plan 32 generalised it
// past locations; this probe only ever asks about one kind, so the callable just says yes.
$allow = fn (string $kind): bool => true;
$retired = $identity->Resolve($labelUid, $allow);
[$code, $output] = RunImport($dataPath, $fixture, ['--force']);
Check('retired labels permit import and survive it', $code === 0 && $identity->Resolve($labelUid, $allow) === $retired,
	'unchanged retirement snapshot', 'exit ' . $code);
$target = null;

// --- A source stock row holds a negative amount ---------------------------------------
//
// Issue #492 (H3): migration 0297's stock_amount_non_negative_check refuses a negative
// stock.amount at the schema level, so a legacy source carrying one - an upstream bug, or
// exactly the defect #492 itself fixed on the application side, either of which can leave
// one in an existing file this importer still has to accept - would otherwise fail the row
// copy with a bare PostgreSQL SQLSTATE 23514 partway through, inside the transaction the
// truncate already opened. DatabaseImporter::AssertStockAmounts() catches this before
// truncation, the same pattern AssertStockLocations() above already established for a
// dangling location (ADR-0029), so the refusal names the row and the target survives
// untouched. Doctoring a copy of $fixture (still the min-version one from section B) rather
// than the committed file, per this file's own convention above.
echo PHP_EOL . 'F. A source stock row holds a negative amount' . PHP_EOL;

$negativeAmountSource = $scratch . '/negative-amount.db';
copy($fixture, $negativeAmountSource);
$doctor = new \PDO('sqlite:' . $negativeAmountSource);
$doctor->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
$doctor->exec('UPDATE stock SET amount = -1 WHERE id = (SELECT MIN(id) FROM stock)');
$doctor = null;

$target = Target($dbName);
$beforeCount = (int)Scalar($target, 'SELECT COUNT(*) FROM stock');
$beforeSum = (float)Scalar($target, 'SELECT COALESCE(SUM(amount), 0) FROM stock');
$target = null;

[$code, $output] = RunImport($dataPath, $negativeAmountSource, ['--force']);
Check('a source with a negative stock amount is refused', $code !== 0, 'a non-zero exit', 'exit ' . $code);
Check('the refusal names the negative row', str_contains($output, '1 source stock row(s) hold an amount more negative than'),
	'refusal naming one negative row', trim($output));
Check('the refusal explains the tolerance decision', str_contains($output, 'is imported as exactly 0, the same tolerance'),
	'refusal explaining the tolerance boundary', trim($output));
Check('the refusal cites the listing query', str_contains($output, 'SELECT id, product_id, stock_id, amount FROM stock WHERE amount < -'),
	'refusal including a listing query', trim($output));
Check('--force does not bypass the refusal', $code !== 0, 'still refused with --force', 'exit ' . $code);

$target = Target($dbName);
$afterCount = (int)Scalar($target, 'SELECT COUNT(*) FROM stock');
$afterSum = (float)Scalar($target, 'SELECT COALESCE(SUM(amount), 0) FROM stock');
Check('the target stock table is unchanged', $afterCount === $beforeCount && $afterSum === $beforeSum,
	$beforeCount . ' rows summing to ' . $beforeSum, $afterCount . ' rows summing to ' . $afterSum);
$target = null;

unlink($negativeAmountSource);

// --- A source stock row holds a negative residue within tolerance ---------------------
//
// Maintainer decision (#492 follow-up): a source amount within StockService::AMOUNT_TOLERANCE
// (1e-9) of zero on the negative side - exactly the shape a compaction or an undo can leave
// behind, per ADR-0032 - is not the case section F above refuses. It is close enough to zero
// that CompareAmounts() already treats it as zero everywhere at runtime, so the copy itself
// translates it to exactly 0 (DatabaseImporter::SourceColumnExpression()) rather than
// refusing an import over a value nobody would call negative. -3e-17 is comfortably inside
// the 1e-9 floor and is the residue shape #492's own issue evidence named.
echo PHP_EOL . 'G. A source stock row holds a within-tolerance negative residue' . PHP_EOL;

$residueSource = $scratch . '/residue-amount.db';
copy($fixture, $residueSource);
$doctor = new \PDO('sqlite:' . $residueSource);
$doctor->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
$residueStockId = (string)Scalar($doctor, 'SELECT stock_id FROM stock WHERE id = (SELECT MIN(id) FROM stock)');
$doctor->exec('UPDATE stock SET amount = -3e-17 WHERE id = (SELECT MIN(id) FROM stock)');
$doctor = null;

[$code, $output] = RunImport($dataPath, $residueSource, ['--force']);
Check('a within-tolerance residue does not refuse the import', $code === 0, 'exit 0',
	'exit ' . $code . ($code === 0 ? '' : ': ' . trim($output)));

if ($code === 0)
{
	$target = Target($dbName);
	$quotedStockId = $target->quote($residueStockId);
	$residueRowExists = (int)Scalar($target, 'SELECT COUNT(*) FROM stock WHERE stock_id = ' . $quotedStockId) === 1;
	Check('the residue row exists in the target', $residueRowExists, '1 row', $residueRowExists ? '1 row' : '0 rows');
	$residueAmount = Scalar($target, 'SELECT amount FROM stock WHERE stock_id = ' . $quotedStockId);
	Check('the residue imported as exactly 0', $residueAmount !== false && (float)$residueAmount === 0.0,
		'0', (string)$residueAmount);
	$target = null;
}

unlink($residueSource);

// --- Finite REAL precision and a value-verification rollback --------------------------
echo PHP_EOL . 'H. Finite REAL values and verification rollback' . PHP_EOL;

$precisionSource = $scratch . '/precision.db';
copy($fixture, $precisionSource);
$source = new \PDO('sqlite:' . $precisionSource);
$source->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
$source->setAttribute(\PDO::ATTR_ORACLE_NULLS, \PDO::NULL_NATURAL);
$values = [3 => PHP_FLOAT_MAX, 4 => 9223372036854775808.0, 5 => 0.12345678901234566];
foreach ($values as $id => $value)
{
	// SQL literals preserve the intended binary64 source before the importer reads it.
	$source->exec('UPDATE products SET calories = ' . RoundTripFloat::Format($value) . ' WHERE id = ' . $id);
	$stored = Scalar($source, 'SELECT calories FROM products WHERE id = ' . $id);
	Check('SQLite REAL ' . $id . ' holds the source value', is_float($stored) && $stored === $value,
		RoundTripFloat::Format($value), (string)$stored);
}

$target = Target($dbName); // Plain PDO: exercise the importer's own float binding.
$target->exec("INSERT INTO login_attempts (username) VALUES ('precision-rollback')");
$target->exec("INSERT INTO outbox (event_type, payload) VALUES ('precision-rollback', '{}')");
$before = TargetState($target);
$beforeEpoch = (int)Scalar($target, 'SELECT epoch FROM label_import_state WHERE id = 1');
$replacementObserved = false;
$source->beginTransaction(); // Import must leave a caller-owned source snapshot open.
$importer = new DatabaseImporter($source, $target, new PostgresDialect(),
	function (string $message) use ($target, $source, &$replacementObserved, $beforeEpoch): void
	{
		if (!str_contains($message, 'outbox: deleted'))
		{
			return;
		}
		$replacementObserved = $target->inTransaction()
			&& $source->inTransaction()
			&& (int)Scalar($target, 'SELECT epoch FROM label_import_state WHERE id = 1') === $beforeEpoch + 1
			&& (int)Scalar($target, "SELECT COUNT(*) FROM login_attempts WHERE username = 'precision-rollback'") === 0
			&& (int)Scalar($target, "SELECT COUNT(*) FROM outbox WHERE event_type = 'precision-rollback'") === 0;
		// The copy has finished. Corrupt one ordinary copied value so verification fails.
		$target->exec("UPDATE shopping_locations SET description = 'verification mismatch'
			WHERE id = (SELECT MIN(id) FROM shopping_locations)");
	});

$mismatch = '';
try
{
	$importer->Import(true);
}
catch (\Throwable $ex)
{
	$mismatch = $ex->getMessage();
}
Check('forced mismatch reached value verification', $replacementObserved && str_contains($mismatch, 'Values differ after import: shopping_locations'),
	'copied target, then a shopping_locations mismatch', $mismatch === '' ? 'no exception' : $mismatch);
Check('mismatch rolls back all target rows and ancillary state', TargetState($target) === $before,
	'all table rows, identities and triggers unchanged', 'full target state compared');
Check('mismatch releases only its target transaction', !$target->inTransaction() && $source->inTransaction(),
	'target closed, caller source open', 'transaction ownership checked');
$source->rollBack();

// A caller's target transaction cannot be silently committed or rolled back.
$target->beginTransaction();
$nestedRefused = false;
try
{
	(new DatabaseImporter($source, $target, new PostgresDialect()))->Import(true);
}
catch (\PDOException $ex)
{
	$nestedRefused = true;
}
Check('nested target transaction remains caller-owned', $nestedRefused && $target->inTransaction(),
	'refused with outer transaction still open', 'transaction ownership checked');
$target->rollBack();

$previousPrecision = ini_get('precision');
ini_set('precision', '14');
try
{
	$report = (new DatabaseImporter($source, $target, new PostgresDialect()))->Import(true, false);
}
finally
{
	ini_set('precision', (string)$previousPrecision);
}
Check('successful plain-PDO import commits', !$target->inTransaction() && array_sum($report) > 0,
	'committed copied rows', array_sum($report) . ' copied rows');
foreach ($values as $id => $value)
{
	$readback = Scalar($target, 'SELECT calories FROM products WHERE id = ' . $id);
	Check('PostgreSQL readback equals SQLite REAL ' . $id, $readback !== false && (float)$readback === $value,
		RoundTripFloat::Format($value), (string)$readback);
}
Check('successful import clears target-derived attempts and outbox',
	(int)Scalar($target, "SELECT COUNT(*) FROM login_attempts WHERE username = 'precision-rollback'") === 0
		&& (int)Scalar($target, "SELECT COUNT(*) FROM outbox WHERE event_type = 'precision-rollback'") === 0,
	'cleared', 'derived state checked');
Check('successful import increments the label epoch',
	(int)Scalar($target, 'SELECT epoch FROM label_import_state WHERE id = 1') === $beforeEpoch + 1,
	'epoch incremented once', 'label epoch checked');
$source = null;
[$code, $output] = RunImport($dataPath, $precisionSource, ['--force']);
Check('operator command commits post-copy processing', $code === 0, 'exit 0',
	'exit ' . $code . ($code === 0 ? '' : ': ' . trim($output)));
Check('operator command retains exact REAL values', $code === 0 && array_reduce(array_keys($values),
	fn(bool $exact, int $id): bool => $exact && (float)Scalar($target, 'SELECT calories FROM products WHERE id = ' . $id) === $values[$id], true),
	'3 exact readbacks', 'readbacks checked');
Check('operator command runs post-copy key hashing and permission seeding',
	(int)Scalar($target, "SELECT COUNT(*) FROM api_keys WHERE key_type = 'default' AND api_key !~ '^[0-9a-f]{64}$'") === 0
		&& (int)Scalar($target, "SELECT COUNT(*) FROM permission_hierarchy WHERE name = 'MASTER_DATA_ADD'") === 1,
	'hashed keys and restored leaf', 'post-copy work checked');
Check('ordinary six-decimal comparisons remain unchanged', ValueComparison::COMPARISON_PRECISION === 6
	&& ValueComparison::Normalise(1.0000004) === ValueComparison::Normalise(1.0)
	&& ValueComparison::Normalise(1.000002) !== ValueComparison::Normalise(1.0),
	'six decimals absorb a sub-micro difference and expose a larger one', 'comparison behavior checked');
$target = null;
unlink($precisionSource);

// --- ADR-0057 decision 2: the importer's permission comparison ------------------------
//
// The shared fixture's only account is the administrator, who holds every leaf before and
// after, so the comparison above had nothing to compare. This source adds accounts that hold
// the old tree's permissions without ADMIN, and a second copy plants a row the catalog does
// not expect, which must make the import refuse.
echo PHP_EOL . 'I. Permission comparison on import (ADR-0057 decision 2, migration 0320)' . PHP_EOL;

$target = Target($dbName);
$target->exec("INSERT INTO user_groups (id, name) VALUES (8100, 'prior group')");
$target->exec("INSERT INTO victual_auth.service_accounts (name) VALUES ('Prior household');
	INSERT INTO victual_auth.package_versions (package,version,leaves) VALUES ('prior',1,ARRAY['LOCATIONS_READ'])");
$target->exec("INSERT INTO group_members (group_id, user_id) SELECT 8100, id FROM users WHERE id = 1");
$target->exec("INSERT INTO group_roles (group_id, role_id) SELECT 8100, id FROM roles WHERE code = 'ADMIN'");
$target->exec("INSERT INTO api_keys (id, api_key, user_id, scoped) VALUES (8100, 'prior-scoped-key', 1, 1)");
$target->exec("INSERT INTO api_key_permissions (api_key_id, permission_id) SELECT 8100, id FROM permission_hierarchy WHERE name = 'PRODUCTS_READ'");
$target = null;
$permissionSource = $scratch . '/permissions.db';
copy($fixture, $permissionSource);
$source = new \PDO('sqlite:' . $permissionSource);
$source->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
$source->exec("INSERT INTO users (id, username, password) VALUES (8101, 'p42-tasks', 'x'), (8102, 'p42-master-data', 'x'), (8103, 'p42-none', 'x'), (8104, 'p42-stock', 'x')");
$source->exec("INSERT INTO user_permissions (user_id, permission_id) SELECT 8101, id FROM permission_hierarchy WHERE name = 'TASKS'");
$source->exec("INSERT INTO user_permissions (user_id, permission_id) SELECT 8102, id FROM permission_hierarchy WHERE name = 'MASTER_DATA_EDIT'");
$source->exec("INSERT INTO user_permissions (user_id, permission_id) SELECT 8104, id FROM permission_hierarchy WHERE name = 'STOCK'");
$source->exec("INSERT INTO user_permissions (user_id, permission_id) SELECT 8101, id FROM permission_hierarchy WHERE name = 'USERS_READ'");
$source->exec("INSERT INTO user_permissions (user_id, permission_id) SELECT 8102, id FROM permission_hierarchy WHERE name = 'USERS_EDIT'");
$source->exec("CREATE TABLE user_groups (id INTEGER PRIMARY KEY, name TEXT)");
$source->exec("INSERT INTO user_groups VALUES (8101, 'custom source group')");
$source->exec('CREATE TABLE api_key_permissions (api_key_id INTEGER, permission_id INTEGER)');
$source->exec("INSERT INTO api_key_permissions SELECT k.id, p.id FROM api_keys k CROSS JOIN permission_hierarchy p
	WHERE k.key_type = 'default' AND p.name = 'ADMIN'");

$source = null;
[$code, $output] = RunImport($dataPath, $permissionSource, ['--force']);
$target = Target($dbName);
$permissionFailure = $code === 0 ? '' : trim($output);
$messages = explode("\n", $output);
$checkLine = implode('', array_filter($messages, fn($m) => str_contains($m, 'permission check')));
Check('the comparison ran and passed', $permissionFailure === '' && $checkLine !== '',
	'a permission check line, no exception', $permissionFailure !== '' ? $permissionFailure : ($checkLine === '' ? 'no permission check line' : trim($checkLine)));
$resolves = fn(int $userId, string $leaf) => (int)Scalar($target, "SELECT COUNT(*) FROM user_permissions_resolved WHERE user_id = $userId AND permission_name = '$leaf'");
foreach (['user_groups', 'group_members', 'group_roles'] as $table)
{
	$count = (int)Scalar($target, "SELECT COUNT(*) FROM $table");
	Check("no old or source group data remains in $table", $count === 0, '0 rows', "$count rows");
}
$keyGrants = (int)Scalar($target, 'SELECT count(*) FROM api_key_permissions');
Check('an import clears prior key grants and ignores custom source grants', $keyGrants === 0, '0 rows', "$keyGrants rows");
$scopedKeys = (int)Scalar($target, 'SELECT count(*) FROM api_keys WHERE scoped <> 0');
Check('legacy keys keep the owner permissions after import', $scopedKeys === 0, '0 scoped keys', "$scopedKeys scoped keys");
Check('the old household cannot retain workload access', (int)Scalar($target,
	"SELECT (SELECT count(*) FROM victual_auth.service_accounts WHERE name = 'Prior household')
	      + (SELECT count(*) FROM victual_auth.package_versions WHERE package = 'prior')") === 0, 'no prior accounts or packages', 'old household');
Check('the import restores service account management under ADMIN', $resolves(1, 'SERVICE_ACCOUNTS_MANAGE') === 1
	&& $resolves(8102, 'SERVICE_ACCOUNTS_MANAGE') === 0, 'admin only', 'incorrect service management permission');
Check('imported calendar keys are pinned to the original service package', (int)Scalar($target,
	"SELECT count(*) FROM api_keys k LEFT JOIN victual_auth.service_credentials c ON k.id = c.api_key_id
	WHERE k.key_type = 'special-purpose-calendar-ical' AND (c.version IS DISTINCT FROM 1 OR c.package <> 'special-key/calendar-sharing')") === 0,
	'no missing or incorrect pins', 'bad pin');
Check('USERS_READ gives read-only access to groups', $resolves(8101, 'GROUPS_READ') === 1 && $resolves(8101, 'GROUP_MEMBERS_UPDATE') === 0,
	'1 and 0', $resolves(8101, 'GROUPS_READ') . ' and ' . $resolves(8101, 'GROUP_MEMBERS_UPDATE'));
foreach (['GROUPS_CREATE', 'GROUPS_READ', 'GROUPS_UPDATE', 'GROUPS_DELETE', 'GROUP_MEMBERS_UPDATE'] as $leaf)
{
	Check("USERS_EDIT gives the imported account $leaf", $resolves(8102, $leaf) === 1, '1', (string)$resolves(8102, $leaf));
}
Check('a TASKS holder gains task delete, change (a)', $resolves(8101, 'TASKS_DELETE') === 1, '1', (string)$resolves(8101, 'TASKS_DELETE'));
Check('a MASTER_DATA_EDIT holder without TASKS loses it, change (a)', $resolves(8102, 'TASKS_DELETE') === 0, '0', (string)$resolves(8102, 'TASKS_DELETE'));
Check('a MASTER_DATA_EDIT holder keeps chore delete', $resolves(8102, 'CHORES_DELETE') === 1, '1', (string)$resolves(8102, 'CHORES_DELETE'));
Check('an account with no grants keeps the reads every user had', $resolves(8103, 'STOCK_VIEW') + $resolves(8103, 'USERFIELDS_READ') === 2, '2', (string)($resolves(8103, 'STOCK_VIEW') + $resolves(8103, 'USERFIELDS_READ')));
Check('a STOCK holder resolves the stock leaves', $resolves(8104, 'STOCK_ENTRIES_UPDATE') === 1 && $resolves(8104, 'PRODUCTS_UPDATE') === 0, '1 and 0',
	$resolves(8104, 'STOCK_ENTRIES_UPDATE') . ' and ' . $resolves(8104, 'PRODUCTS_UPDATE'));

// A source tree that already places a catalog name elsewhere: the seed refuses, the
// restore rolls back, and the import reports it.
$source = new \PDO('sqlite:' . $permissionSource);
$source->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
$source->exec("INSERT INTO permission_hierarchy (name, parent) SELECT 'PRODUCTS_READ', id FROM permission_hierarchy WHERE name = 'MASTER_DATA_EDIT'");
$source = null;
[$code, $output] = RunImport($dataPath, $permissionSource, ['--force']);
$permissionFailure = $code === 0 ? '' : $output;
Check('an unexpected tree makes the import refuse', str_contains($permissionFailure, 'PRODUCTS_READ (expected under STOCK_VIEW, found under MASTER_DATA_EDIT)'),
	'the misplaced leaf named', $permissionFailure === '' ? 'no exception' : (str_contains($permissionFailure, 'PRODUCTS_READ (expected') ? 'named' : substr($permissionFailure, -300)));
Check('the refused restore left no catalog row behind', (int)Scalar($target, "SELECT COUNT(*) FROM permission_hierarchy WHERE name = 'LABELS_ADMIN'") === 0,
	'0 rows', Scalar($target, "SELECT COUNT(*) FROM permission_hierarchy WHERE name = 'LABELS_ADMIN'") . ' rows');

// The later group seed must abort the entire permission restore, including 0320.
$source = new \PDO('sqlite:' . $permissionSource);
$source->exec("DELETE FROM permission_hierarchy WHERE name = 'PRODUCTS_READ'");
$source->exec("INSERT INTO permission_hierarchy (name, parent) SELECT 'GROUPS_DELETE', id FROM permission_hierarchy WHERE name = 'USERS_READ'");
$source = null;
[$code, $output] = RunImport($dataPath, $permissionSource, ['--force']);
$refused = $code !== 0 && str_contains($output, 'GROUPS_DELETE must be under USERS_EDIT');
Check('the import refuses a misplaced group permission', $refused,
	'the misplaced leaf named', $refused ? 'named' : substr($output, -300));
$restored = (int)Scalar($target, "SELECT COUNT(*) FROM permission_hierarchy WHERE name IN ('LABELS_ADMIN', 'GROUPS_READ')");
Check('a refused group seed also rolls back the catalog', $restored === 0, '0 rows', "$restored rows");
$target = null;
unlink($permissionSource);

// The scratch directory, not the committed fixtures. Recursive because the data directory
// gains a view cache: the command under test loads the configuration, and HTMLPurifier's
// definition cache is written under VIEWCACHE_PATH, which defaults inside it.
RemoveTree($scratch);

echo PHP_EOL;

if ($failures === 0)
{
	echo "SQLITE IMPORT OK\n";
	exit(0);
}

echo $failures . " case(s) failed\n";
exit(1);
