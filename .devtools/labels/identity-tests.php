<?php

// Uses a disposable schema, never the configured application's tables.
// see README.md for the variables, then with-suite-roles.sh victual_label_tests php .devtools/labels/identity-tests.php
define('VICTUAL_ROOT_PATH', dirname(__DIR__, 2));
require_once VICTUAL_ROOT_PATH . '/tests/Support/Subprocess.php';
spl_autoload_register(function ($class)
{
	foreach (['Victual\\Services\\' => '/services/', 'Victual\\Helpers\\' => '/helpers/'] as $prefix => $directory)
	{
		if (str_starts_with($class, $prefix))
		{
			require_once VICTUAL_ROOT_PATH . $directory . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
		}
	}
});

use Victual\Services\Labels\LabelIdentityService as Identity;
use Victual\Services\Database\DatabaseImporter;
use Victual\Services\Database\PostgresDialect;

/**
 * The highest migration number on disk.
 *
 * Hard-coded here until plan 27 added 0271, at which point this fixture started failing for
 * a reason that had nothing to do with what it tests: DatabaseImporter compares what the
 * target recorded against what the code ships, so a fixture claiming an older number is
 * refused before the guard under test ever runs.
 */
function LatestMigrationNumber(): int
{
	$highest = 0;
	foreach (glob(VICTUAL_ROOT_PATH . '/migrations/*') as $file)
	{
		// DOALWAYS_MIGRATION_ID (8888) runs on every boot and is not part of the sequence
		// GetLatestMigrationNumber() reports, so it is excluded here for the same reason.
		if (preg_match('/^(\\d{4})\\./', basename($file), $matches)
			&& (int)$matches[1] !== \Victual\Services\DatabaseMigrationService::DOALWAYS_MIGRATION_ID)
		{
			$highest = max($highest, (int)$matches[1]);
		}
	}
	return $highest;
}

/**
 * Opens a PostgreSQL connection from LABEL_TEST_DSN with an 8 second statement timeout and the
 * search path set to $schema. As the migrating role: the script makes the tables, empties them
 * and runs the importer over them.
 */
function Connect(string $schema): PDO
{
	$db = new PDO(getenv('LABEL_TEST_DSN'), getenv('SUITE_MIGRATE_USER'), getenv('SUITE_MIGRATE_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
	$db->exec('SET search_path TO ' . $schema);
	$db->exec("SET statement_timeout = '8s'");
	return $db;
}

/**
 * Runs DatabaseImporter into $db from a small in-memory SQLite source (migration 265, an empty
 * stock table and one location named 'Replacement').
 */
function Import(PDO $db, ?callable $progress = null, bool $force = true): void
{
	$source = new PDO('sqlite::memory:');
	$source->exec("CREATE TABLE migrations (migration INTEGER); INSERT INTO migrations VALUES (265);
		CREATE TABLE stock (id INTEGER, product_id INTEGER, location_id INTEGER);
		CREATE TABLE locations (id INTEGER, name TEXT); INSERT INTO locations VALUES (1, 'Replacement')");
	(new DatabaseImporter($source, $db, new PostgresDialect(), $progress))->Import($force, false);
}

if (($argv[1] ?? '') === 'child')
{
	$db = Connect($argv[2]);
	$db->exec("SET application_name = '" . $argv[2] . "_child'");
	// A transaction of the importer's renames its connection after the request (ADR-0062 decision 2)
	(new ReflectionProperty(Victual\Helpers\RequestIdentifier::class, 'Id'))->setValue(null, $argv[2] . '_child');
	try
	{
		if ($argv[3] === 'import')
		{
			Import($db);
			echo 'imported';
		}
		elseif ($argv[3] === 'delete')
		{
			$db->exec('DELETE FROM locations WHERE id = 1');
			echo 'deleted';
		}
		else
		{
			$db->beginTransaction();
			echo (new Identity($db))->IssueLocation(1, (int)$argv[3]);
			$db->commit();
		}
	}
	catch (Throwable $e)
	{
		echo $e->getMessage();
	}
	exit;
}

$checks = 0;
/** Counts a passed check, or throws a RuntimeException with $message when $ok is false. */
function Check(bool $ok, string $message): void
{
	global $checks;
	if (!$ok) { throw new RuntimeException($message); }
	$checks++;
}

/**
 * Runs $work and requires it to throw an exception whose message contains $message; throws if it
 * does not throw or the message differs.
 */
function Refused(callable $work, string $message): void
{
	try { $work(); } catch (Throwable $e)
	{
		Check(str_contains($e->getMessage(), $message), 'Unexpected refusal: ' . $e->getMessage());
		return;
	}
	throw new RuntimeException('Expected refusal: ' . $message);
}

/**
 * Starts a child process for the operation on the schema and waits up to 5 seconds until it is
 * blocked on the wait event, then returns it; throws if it never blocks.
 */
function Child(PDO $db, string $schema, string $operation, string $event = 'advisory'): \Victual\Tests\Support\Subprocess
{
	$process = \Victual\Tests\Support\Subprocess::start([PHP_BINARY, __FILE__, 'child', $schema, $operation]);
	$deadline = microtime(true) + 5;
	do
	{
		$db->query('SELECT pg_stat_clear_snapshot()')->fetchColumn();
		$query = $db->query("SELECT count(*) FROM pg_stat_activity WHERE application_name IN ('{$schema}_child', 'victual/{$schema}_child') AND wait_event = '$event'");
		if ((int)$query->fetchColumn() === 1) { return $process; }
		usleep(10000);
	} while (microtime(true) < $deadline);
	throw new RuntimeException('Concurrent operation did not block on the shared lock');
}

/**
 * Waits for the child process, checks it exited cleanly with no timeout and no stderr, and returns
 * its stdout.
 */
function Finish(\Victual\Tests\Support\Subprocess $child): string
{
	$finished = $child->finish();
	$output = $finished['stdout'];
	$error = $finished['stderr'];
	Check($finished['exit'] === 0 && !$finished['timedOut'] && $error === '', 'Child failed: ' . $error);
	return $output;
}

$schema = 'label_test_' . bin2hex(random_bytes(6));
$cachePath = sys_get_temp_dir() . '/' . $schema;
$db = Connect($schema);
try
{
	$db->exec('CREATE SCHEMA ' . $schema);
	$db->exec("CREATE TABLE locations (id INTEGER GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY, name TEXT NOT NULL, active SMALLINT DEFAULT 1, parent_location_id INTEGER);
		CREATE TABLE migrations (migration INTEGER); INSERT INTO migrations VALUES (" . LatestMigrationNumber() . ");
		INSERT INTO locations (name) VALUES ('Original')");
	// Plan 08's locations_resolved and hierarchy_depth_limit() (migrations/0273.pgsql.sql),
	// copied rather than loaded: 0273 also drops and replaces locations_name_key and adds
	// the nesting-guard triggers this fixture's concurrency scenarios do not exercise, and
	// dropping a constraint this stub never declared would refuse outright. Resolve() reads
	// this view for the path issue 137 adds, and it is a plain view rather than a snapshot,
	// so it stays correct through this file's TRUNCATE/DELETE/INSERT churn on `locations`.
	$db->exec(<<<'SQL'
		CREATE FUNCTION hierarchy_depth_limit() RETURNS INTEGER LANGUAGE sql IMMUTABLE PARALLEL SAFE AS $$ SELECT 6 $$;
		CREATE VIEW locations_resolved AS
		WITH RECURSIVE tree(id, level, path, id_path) AS (
			SELECT l.id, 0, l.name, '/' || l.id::text || '/'
			FROM locations l
			WHERE l.parent_location_id IS NULL OR NOT EXISTS (SELECT 1 FROM locations p WHERE p.id = l.parent_location_id)
			UNION ALL
			SELECT c.id, t.level + 1, t.path || ' / ' || c.name, t.id_path || c.id::text || '/'
			FROM tree t JOIN locations c ON c.parent_location_id = t.id
			WHERE t.level + 1 < hierarchy_depth_limit() AND t.id_path NOT LIKE ('%/' || c.id::text || '/%')
		),
		pairs(ancestor_location_id, descendant_location_id, depth) AS (
			SELECT t.id, t.id, 0 FROM tree t
			UNION ALL
			SELECT l.parent_location_id, p.descendant_location_id, p.depth + 1
			FROM pairs p JOIN locations l ON l.id = p.ancestor_location_id JOIN locations a ON a.id = l.parent_location_id
			WHERE p.depth + 1 < hierarchy_depth_limit()
		)
		SELECT p.ancestor_location_id, p.descendant_location_id, p.depth, t.path, 1 AS id
		FROM pairs p JOIN tree t ON t.id = p.descendant_location_id
		SQL);
	$db->exec(file_get_contents(VICTUAL_ROOT_PATH . '/migrations/0269.pgsql.sql'));
	$db->exec('CREATE TABLE api_keys(id INTEGER PRIMARY KEY)');
	$db->exec(file_get_contents(VICTUAL_ROOT_PATH . '/migrations/0259.pgsql.sql'));
	$db->exec(file_get_contents(VICTUAL_ROOT_PATH . '/migrations/0270.pgsql.sql'));
	$db->exec("INSERT INTO label_workers(name,configuration_mode) VALUES('retained worker','paired');
		INSERT INTO label_worker_sessions(worker_id,created_by_user_id,pairing_material_hash,material_expires_at) VALUES(1,42,'fixture',CURRENT_TIMESTAMP+INTERVAL '1 hour')");
	$identity = new Identity($db);
	// Resolve() now takes a per-kind callable rather than a single flag (plan 32): $allow
	// answers yes for every kind, $deny for none, matching the old true/false exactly for a
	// location-only fixture.
	$allow = fn(string $kind): bool => true;
	$deny = fn(string $kind): bool => false;

	// Negative control FIRST: the original precheck window, including a real issuance.
	Check((int)$db->query('SELECT count(*) FROM labels')->fetchColumn() === 0, 'Precheck sees no labels');
	$db->beginTransaction(); $uid = $identity->IssueLocation(1, 0); $db->commit();
	$db->exec("TRUNCATE locations RESTART IDENTITY CASCADE; INSERT INTO locations (name) VALUES ('Replacement')");
	Check($identity->Resolve($uid, $allow)['target']['name'] === 'Replacement', 'Negative control must reproduce label aliasing');
	$db->exec("TRUNCATE labels; UPDATE locations SET name = 'Original'");

	$uids = [];
	for ($i = 0; $i < 10000; $i++)
	{
		$value = Identity::GenerateUid();
		Check((bool)preg_match('/^[0-9A-F][0-9A-HJKMNP-TV-Z]{12}$/D', $value), '64-bit Crockford encoding');
		$uids[$value] = true;
	}
	Check(count($uids) === 10000, 'No duplicate random uids');
	Check(Identity::Canonicalize('vCtL:oill000000000') === '0111000000000', 'Decode aliases and case');
	foreach (['', 'grcy:l:1', '000000000000U', 'Z000000000000', '0000000000000\n'] as $bad)
	{
		Check(Identity::Canonicalize($bad) === null, 'Reject malformed uid');
	}
	Refused(fn() => $identity->IssueLocation(1, 0), 'requires a transaction');
	$db->beginTransaction(); $uid = $identity->IssueLocation(1, 0); $db->rollBack();
	Check($identity->Resolve($uid, $allow) === ['status' => 'unknown'], 'Rollback removes identity');
	$db->beginTransaction(); $uid = $identity->IssueLocation(1, 0); $db->commit();
	$db->beginTransaction(); Check($identity->IssueLocation(1, 0) === $uid, 'Repeated issuance shares live uid'); $db->commit();
	Check($identity->Resolve('VCTL:' . strtolower($uid), $allow)['target']['name'] === 'Original', 'Live resolution');
	Check($identity->Resolve($uid, $allow)['target']['path'] === 'Original', 'Live resolution path for a root location matches its name');
	Check($identity->Resolve($uid, $deny) === $identity->Resolve('0000000000000', $deny), 'Denied known and unknown match');
	// A caller denied every kind must not even touch the label table, regardless of existence.
	$db->beginTransaction(); $db->exec('ALTER TABLE labels RENAME TO hidden_labels');
	Check($identity->Resolve($uid, $deny) === ['status' => 'unknown'], 'Denied lookup performs no label query'); $db->rollBack();
	$db->exec("UPDATE locations SET active = 0, name = 'Renamed' WHERE id = 1");
	Check($identity->Resolve($uid, $allow)['target']['name'] === 'Renamed', 'Rename and deactivation preserve identity');
	Refused(fn() => Import($db), '1 live label(s)');
	Refused(fn() => Import($db, null, false), '1 live label(s)');
	Check($identity->LocationContext(1)['import_epoch'] === 0, 'Refused import preserves epoch');

	// Actual importer waits on an in-flight issuance, then refuses after it commits.
	$db->beginTransaction(); Identity::LockImport($db);
	$child = Child($db, $schema, 'import'); $db->commit();
	Check(str_contains(Finish($child), '1 live label(s)'), 'Concurrent import refuses live label');
	$db->beginTransaction(); $db->exec('DELETE FROM locations WHERE id = 1'); $db->rollBack();
	Check($identity->Resolve($uid, $allow)['status'] === 'resolved', 'Delete rollback also undoes retirement');
	$db->exec('DELETE FROM locations WHERE id = 1');
	$retired = $identity->Resolve($uid, $allow);
	Check($retired['status'] === 'retired' && $retired['snapshot']['name'] === 'Renamed', 'Hard delete captures last historical name');
	Import($db);
	Check($identity->Resolve($uid, $allow) === $retired, 'Retired snapshot survives actual import');
	Check($identity->LocationContext(1)['import_epoch'] === 1, 'Import advances location epoch');
	$db->beginTransaction(); Refused(fn() => $identity->IssueLocation(1, 0), 'epoch 0 -> 1'); $db->rollBack();

	// Import wins: the waiting issuance must use its old request epoch, not the new row.
	$child = null;
	Import($db, function ($message) use ($db, $schema, &$child)
	{
		if (preg_match('/^  locations\s+1 rows$/', $message))
		{
			$child = Child($db, $schema, '1');
		}
	});
	Check(str_contains(Finish($child), 'epoch 1 -> 2'), 'Waiting stale issuance mints nothing');
	Check((int)$db->query('SELECT count(*) FROM labels WHERE retired_at IS NULL')->fetchColumn() === 0, 'No stale mapping');

	// Force a primary-key collision, then exercise the real retry inside the transaction.
	$collision = new class($db, $uid) extends Identity
	{
		private int $calls = 0;
		/** Takes the connection and the uid that the first NewUid() call should return. */
		public function __construct(PDO $db, private string $duplicate) { parent::__construct($db); }
		/**
		 * Returns the fixed duplicate uid on the first call and a generated uid after that, to
		 * force one collision.
		 */
		protected function NewUid(): string { return $this->calls++ === 0 ? $this->duplicate : parent::NewUid(); }
	};
	$db->beginTransaction(); $newUid = $collision->IssueLocation(1, 2); $db->commit();
	Check($newUid !== $uid && $identity->Resolve($newUid, $allow)['target']['name'] === 'Replacement', 'Collision retries and reused target gets new uid');
	Refused(fn() => $db->exec("INSERT INTO labels (uid, kind, target_id) VALUES ('0000000000000', 'location', 1)"), 'labels_one_live_per_target');
	Check($identity->Resolve($uid, $allow) === $retired, 'Reused target never revives retired uid');

	$db->beginTransaction(); $identity->IssueLocation(1, 2);
	$child = Child($db, $schema, 'delete', 'transactionid'); $db->commit();
	Check(Finish($child) === 'deleted' && $identity->Resolve($newUid, $allow)['status'] === 'retired', 'Delete waits for issuance and retires it');
	$db->exec("INSERT INTO locations (id, name) VALUES (1, 'Fourth')");
	$db->beginTransaction(); $db->exec('DELETE FROM locations WHERE id = 1');
	$child = Child($db, $schema, '2', 'transactionid'); $db->commit();
	Check(str_contains(Finish($child), 'Location not found'), 'Issuance waits for deletion and refuses');
	Check((int)$db->query('SELECT count(*) FROM labels WHERE retired_at IS NULL')->fetchColumn() === 0, 'Concurrent deletion leaves no dangling live label');

	// Exercise the HTTP controllers with the same connection and real permission helper.
	$loader = require VICTUAL_ROOT_PATH . '/packages/autoload.php';
	define('VICTUAL_USER_ID', 1);
	define('VICTUAL_DATAPATH', sys_get_temp_dir());
	mkdir($cachePath, 0700);
	define('VICTUAL_VIEWCACHE_PATH', $cachePath);
	define('VICTUAL_MODE', 'production');
	require VICTUAL_ROOT_PATH . '/config-dist.php';
	$lessql = new LessQL\Database($db);
	$lessql->setIdentifierDelimiter('"');
	foreach (['DbConnectionRaw' => $db, 'DbConnection' => $lessql] as $property => $value)
	{
		(new ReflectionProperty(Victual\Services\DatabaseService::class, $property))->setValue(null, $value);
	}
	$db->exec("CREATE TABLE user_permissions_resolved (id INTEGER, user_id INTEGER, permission_name TEXT);
		INSERT INTO user_permissions_resolved VALUES (1, 1, 'LOCATIONS_READ');
		CREATE TABLE permission_fields (permission_name TEXT, entity TEXT, field TEXT);
		ALTER TABLE locations ADD COLUMN description TEXT;
		ALTER TABLE locations ADD COLUMN row_created_timestamp TIMESTAMP DEFAULT CURRENT_TIMESTAMP;
		ALTER TABLE locations ADD COLUMN is_freezer SMALLINT DEFAULT 0;
		ALTER TABLE locations ADD COLUMN storage_class_id INTEGER;
		ALTER TABLE locations ADD COLUMN tare_weight DOUBLE PRECISION;
		ALTER TABLE locations ADD COLUMN tare_qu_id INTEGER;
		CREATE TABLE userfields (id INTEGER, entity TEXT, sort_number INTEGER, name TEXT);
		CREATE TABLE userentities (id INTEGER, name TEXT);
		CREATE COLLATION nocase (provider = libc, locale = 'C');
		CREATE TABLE userfield_values (id INTEGER, field_id INTEGER, object_id INTEGER, value TEXT);
		CREATE TABLE userfield_values_resolved (id INTEGER, entity TEXT, object_id INTEGER, name TEXT, value TEXT);
		INSERT INTO locations (id, name) VALUES (1, 'API shelf')");
	$container = new DI\Container(); $container->set('view', null);
	$controller = new Victual\Controllers\Api\LabelsApiController($container);
	$request = (new Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('GET', '/');
	$db->beginTransaction(); $apiUid = $identity->IssueLocation(1, 2); $db->commit();
	$reply = $controller->Resolve($request, new Slim\Psr7\Response(), ['code' => 'vctl:' . $apiUid]);
	Check($reply->getStatusCode() === 200 && json_decode((string)$reply->getBody(), true)['status'] === 'resolved', 'Authorized HTTP resolution: ' . (string)$reply->getBody());
	$reply = $controller->LocationContext($request, new Slim\Psr7\Response(), ['locationId' => '1']);
	Check(json_decode((string)$reply->getBody(), true)['import_epoch'] === 2, 'HTTP context carries epoch');
	// This fixture supplies resolved permissions directly. Exercise each generic route with its own grant.
	$db->exec("UPDATE user_permissions_resolved SET permission_name = 'LOCATIONS_READ' WHERE id = 1");
	$generic = new Victual\Controllers\Api\GenericEntityApiController($container);
	foreach (['GetObject' => ['entity' => 'locations', 'objectId' => 1], 'GetObjects' => ['entity' => 'locations']] as $method => $args)
	{
		$reply = $generic->$method($request, new Slim\Psr7\Response(), $args);
		Check($reply->getStatusCode() === 200 && !str_contains((string)$reply->getBody(), 'import_epoch'), 'Existing ' . $method . ' response excludes epoch');
	}
	$db->exec("UPDATE user_permissions_resolved SET permission_name = 'LOCATIONS_UPDATE' WHERE id = 1");
	$edit = $request->withMethod('PUT')->withHeader('Content-Type', 'application/json')->withParsedBody(['name' => 'Edited shelf', 'import_epoch' => 999]);
	$reply = $generic->EditObject($edit, new Slim\Psr7\Response(), ['entity' => 'locations', 'objectId' => 1]);
	Check($reply->getStatusCode() === 204 && $identity->LocationContext(1)['import_epoch'] === 2, 'Generic edit cannot forge import epoch');
	$db->exec("UPDATE user_permissions_resolved SET permission_name = 'LOCATIONS_READ' WHERE id = 1");
	$db->exec('DELETE FROM locations WHERE id = 1');
	$reply = $controller->Resolve($request, new Slim\Psr7\Response(), ['code' => $apiUid]);
	Check(json_decode((string)$reply->getBody(), true)['status'] === 'retired', 'HTTP retirement is distinct');
	$reply = $controller->Resolve($request, new Slim\Psr7\Response(), ['code' => '0000000000000']);
	Check((string)$reply->getBody() === '{"status":"unknown"}', 'HTTP unknown is distinct');
	$db->exec('DELETE FROM user_permissions_resolved');
	$denied = $controller->Resolve($request, new Slim\Psr7\Response(), ['code' => $apiUid]);
	$unknown = $controller->Resolve($request, new Slim\Psr7\Response(), ['code' => '0000000000000']);
	Check($denied->getStatusCode() === $unknown->getStatusCode() && (string)$denied->getBody() === (string)$unknown->getBody(), 'HTTP denied existence is indistinguishable');
	Check($db->query('SELECT revoked_reason FROM label_worker_sessions WHERE worker_id=1')->fetchColumn() === 'admin', 'Import invalidates pairing material bound to replaced users');
	echo "PASS: $checks label identity assertions, including precheck negative control and concurrent import/issuance\n";
}
finally
{
	if ($db->inTransaction()) { $db->rollBack(); }
	$db->exec('DROP SCHEMA ' . $schema . ' CASCADE');
	if (is_dir($cachePath))
	{
		$entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($cachePath, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
		foreach ($entries as $entry)
		{
			$entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
		}
		rmdir($cachePath);
	}
}
