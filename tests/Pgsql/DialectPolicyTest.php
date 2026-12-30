<?php

namespace Victual\Tests\Pgsql;

use PDO;
use Victual\Controllers\Api\EInvalidApiQuery;
use Victual\Controllers\Users\EntityReadPolicy;
use Victual\Controllers\Users\User;
use Victual\Services\Database\DatabaseDialect;
use Victual\Services\Database\PostgresDialect;
use Victual\Tests\Support\PgsqlSchemaTestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Victual\Tests\Support\Subprocess;
use Victual\Tests\Support\SuiteConnection;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Two small things nothing else asks: which entity a caller may read at all, and what a
 * configuration naming a retired engine is answered with.
 *
 * Both were left below the floor by a line or two each (`EntityReadPolicy` 5/7,
 * `DatabaseDialect` 22/30, `SqliteDialect` 34/47 on 2026-09-21), and in both cases the
 * uncovered lines are the refusals - which is the half worth having. ADR-0008 retired SQLite
 * as a runtime engine, and a retirement whose refusal path is untested is a retirement on
 * paper. `EntityReadPolicy`'s own comment says an entity absent from its table "throws rather
 * than reading", and fail-closed is a claim that only means something if something checks it.
 *
 * `DatabaseDialect::Create()` reads a constant, so each driver value needs its own process -
 * tests/Pgsql/dialect-subprocess-helper.php. The SQLite dialect is built there too, and only
 * through `DatabaseDialect::SQLITE_TOOLING_ENV`, which is the one way AGENTS.md permits one
 * to exist.
 */
class DialectPolicyTest extends PgsqlSchemaTestCase
{
	private static PDO $db;

	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();

		self::$db = self::Pdo();
		self::$db->exec("INSERT INTO users(id, username, password) VALUES (9000, 'dialect-caller', 'fixture')");
	}

	private static function request()
	{
		return (new ServerRequestFactory())->createServerRequest('GET', 'http://localhost/api');
	}

	private static function grant(array $names): void
	{
		self::$db->exec('DELETE FROM user_permissions WHERE user_id = 9000');
		self::$db->exec('DELETE FROM user_roles WHERE user_id = 9000');

		$statement = self::$db->prepare('INSERT INTO user_permissions (user_id, permission_id) SELECT 9000, id FROM permission_hierarchy WHERE name = ?');

		foreach ($names as $name)
		{
			$statement->execute([$name]);
		}
	}

	/**
	 * Runs the helper and returns what it printed.
	 */
	private static function helper(string $scenario, array $extraEnvironment = []): array
	{
		$inherited = array_filter(array_merge($_SERVER, $_ENV), 'is_scalar');

		$environment = array_merge($inherited, [
			'VICTUAL_DATAPATH' => getenv('VICTUAL_DATAPATH'),
			'VICTUAL_ROOT' => VICTUAL_ROOT_PATH,
		], $extraEnvironment);

		$finished = Subprocess::Completed(Subprocess::run([PHP_BINARY, __DIR__ . '/dialect-subprocess-helper.php', $scenario], $environment));
		$output = $finished['stdout'];
		$errors = $finished['stderr'];
		$status = $finished['exit'];

		self::assertSame(0, $status, "the $scenario helper failed.\nstdout: $output\nstderr: $errors");

		$result = json_decode($output, true);
		self::assertIsArray($result, "the $scenario helper printed no JSON.\nstdout: $output\nstderr: $errors");

		return $result;
	}

	// ----- EntityReadPolicy ---------------------------------------------------------

	/**
	 * Covers() is what callers ask before Check(), so that an entity nobody has heard of is
	 * the 400 the generic entity routes document rather than an exception escaping
	 * HandleApiCall as a 500. The distinction is the class's own docblock.
	 */
	public function testAnEntityWithNoPolicyIsNotCovered(): void
	{
		self::assertTrue(EntityReadPolicy::Covers('products'), 'a listed entity is covered');
		self::assertTrue(EntityReadPolicy::Covers('userentity-groceries'),
			'and so is any user entity, by prefix');
		self::assertFalse(EntityReadPolicy::Covers('not_an_entity'),
			'an entity with no policy is not covered, so the caller answers 400 itself');
	}

	/**
	 * Fail-closed, asked of the whole table rather than of one example: an entity this
	 * policy does not know throws, it does not fall through to a read. The comment above
	 * the label rows calls this "fail-closed by this class's own rule".
	 */
	public function testAnEntityWithNoPolicyIsRefusedRatherThanRead(): void
	{
		self::grant([User::PERMISSION_ADMIN]);

		$this->expectException(EInvalidApiQuery::class);

		EntityReadPolicy::Check(self::request(), 'label_artifacts');
	}

	/**
	 * A user entity carries no entry in the table, but its field values are the data of the
	 * custom-entity objects the pages show, and those pages need MASTER_DATA_EDIT (#869).
	 * Changed from asserting that a caller holding nothing is let through.
	 */
	public function testAUserEntityNeedsMasterDataEdit(): void
	{
		self::grant([User::PERMISSION_STOCK_VIEW]);

		$refused = false;
		try
		{
			EntityReadPolicy::Check(self::request(), 'userentity-groceries');
		}
		catch (\Throwable $exception)
		{
			$refused = true;
		}
		self::assertTrue($refused, 'a caller without MASTER_DATA_EDIT is refused');

		self::grant([User::PERMISSION_MASTER_DATA_EDIT]);
		EntityReadPolicy::Check(self::request(), 'userentity-groceries');
		self::assertTrue(true, 'MASTER_DATA_EDIT is enough');
	}

	/**
	 * The three outcomes the table actually encodes: a leaf that is required, a null that
	 * means "no leaf of its own", and the refusal when the leaf is missing.
	 */
	public function testTheTableIsAppliedLeafByLeaf(): void
	{
		self::grant([User::PERMISSION_STOCK_VIEW]);

		EntityReadPolicy::Check(self::request(), 'products');

		self::grant([]);

		// A null-mapped entity still in the table (userfields - ADR-0035 gave batteries and
		// equipment their own leaves, #847) stays readable with nothing granted: that is
		// what the null means, and the control that keeps the refusals below from being
		// vacuous.
		EntityReadPolicy::Check(self::request(), 'userfields');

		foreach (['products', 'batteries', 'battery_charge_cycles', 'equipment'] as $entity)
		{
			$refused = false;

			try
			{
				EntityReadPolicy::Check(self::request(), $entity);
			}
			catch (\Throwable $exception)
			{
				$refused = true;
			}

			self::assertTrue($refused, "$entity needs its view leaf and is refused without it");
		}

		self::grant([User::PERMISSION_BATTERIES_VIEW]);
		EntityReadPolicy::Check(self::request(), 'batteries');
		EntityReadPolicy::Check(self::request(), 'battery_charge_cycles');

		self::grant([User::PERMISSION_EQUIPMENT_VIEW]);
		EntityReadPolicy::Check(self::request(), 'equipment');
	}

	// ----- PostgresDialect::OnConnected ----------------------------------------------

	public function testChangeTimeCreationRecoversWhenTwoMigratorsOpenAnEmptyDatabase(): void
	{
		$database = SuiteConnection::CreateEmptyDatabase();
		$child = null;
		try
		{
			$winner = SuiteConnection::AsMigrator($database);
			$winner->beginTransaction();
			(new PostgresDialect())->OnConnected($winner);
			// Leave the table empty so only the losing connection can seed the row.
			$winner->exec('DELETE FROM system_db_changed_time');

			$child = Subprocess::start([PHP_BINARY, __DIR__ . '/dialect-subprocess-helper.php', 'change-time', $database]);
			$loserPid = (int)$child->readLine(10);
			self::assertGreaterThan(0, $loserPid);
			$waiting = $winner->prepare('SELECT pg_backend_pid() = ANY(pg_blocking_pids(?))');
			$deadline = microtime(true) + 10;
			do
			{
				$waiting->execute([$loserPid]);
				$blocked = $waiting->fetchColumn();
				if (!$blocked)
				{
					usleep(10000);
				}
			} while (!$blocked && microtime(true) < $deadline);

			self::assertTrue($blocked, 'The second migrator must block on the uncommitted CREATE.');
			$winner->commit();

			$result = Subprocess::Completed($child->finish(30));
			self::assertSame(0, $result['exit'], $result['stderr']);
			self::assertSame([1], $winner->query('SELECT id FROM system_db_changed_time')->fetchAll(PDO::FETCH_COLUMN));
		}
		finally
		{
			$child?->abort();
			SuiteConnection::DropDatabase($database);
		}
	}

	public static function changeTimeRaceCodes(): array
	{
		return [['42P07'], ['23505'], ['23P01']];
	}

	#[DataProvider('changeTimeRaceCodes')]
	public function testChangeTimeCreationSeedsTheRowAfterEachToleratedSqlstate(string $code): void
	{
		$database = SuiteConnection::CreateEmptyDatabase();
		try
		{
			// A single server need not emit every catalog error. Install the winner's DDL
			// at the losing CREATE and have PostgreSQL raise the selected code on the loser.
			$loser = new class($database, $code, SuiteConnection::AsMigrator($database)) extends PDO {
				public bool $injected = false;

				public function __construct(string $database, private string $code, private PDO $winner)
				{
					parent::__construct('pgsql:host=' . getenv('PGHOST') . ';port=' . getenv('PGPORT') . ';dbname=' . $database,
						getenv('SUITE_MIGRATE_USER'), getenv('SUITE_MIGRATE_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
				}

				public function exec(string $statement): int|false
				{
					if (str_starts_with($statement, 'CREATE TABLE '))
					{
						$this->winner->exec($statement);
						$this->injected = true;
						return parent::exec("DO \$\$ BEGIN RAISE EXCEPTION 'catalog conflict' USING ERRCODE = " . $this->quote($this->code) . "; END \$\$");
					}
					return parent::exec($statement);
				}
			};
			(new PostgresDialect())->OnConnected($loser);
			self::assertTrue($loser->injected);
			self::assertSame([1], $loser->query('SELECT id FROM system_db_changed_time')->fetchAll(PDO::FETCH_COLUMN));
		}
		finally
		{
			SuiteConnection::DropDatabase($database);
		}
	}

	public function testChangeTimeCreationPropagatesInsufficientPrivilegeOnAnEmptyDatabase(): void
	{
		$database = SuiteConnection::CreateEmptyDatabase();
		try
		{
			$this->expectException(\PDOException::class);
			$this->expectExceptionCode('42501');
			(new PostgresDialect())->OnConnected(SuiteConnection::AsApplication($database));
		}
		finally
		{
			SuiteConnection::DropDatabase($database);
		}
	}

	// ----- ADR-0008: SQLite is not a runtime engine ----------------------------------

	/**
	 * The default and only supported runtime driver. Checked in this process, where the
	 * constant is what an ordinary installation has.
	 */
	public function testThePostgresDialectIsWhatAnInstallationGets(): void
	{
		$dialect = DatabaseDialect::Create();

		self::assertInstanceOf(PostgresDialect::class, $dialect);
		self::assertSame('pgsql', $dialect->GetName());
		self::assertSame(['pgsql'], DatabaseDialect::RUNTIME_DRIVERS,
			'one runtime driver, which is what ADR-0008 decided');
		self::assertSame(['pgsql', 'sqlite'], DatabaseDialect::MIGRATION_DRIVERS,
			'and two migration drivers, because the SQLite line is frozen rather than deleted');
	}

	/**
	 * The environment variable is read on every call rather than memoized (ADR-0007 keeps
	 * process state about configuration out of this layer), and an empty value or a "0" is
	 * not a yes - otherwise a variable exported empty by a shell would turn the escape hatch
	 * on for a whole run.
	 */
	public function testTheToolingHatchIsOffUnlessItIsExplicitlyOn(): void
	{
		$original = getenv(DatabaseDialect::SQLITE_TOOLING_ENV);

		try
		{
			putenv(DatabaseDialect::SQLITE_TOOLING_ENV);
			self::assertFalse(DatabaseDialect::SqliteToolingIsPermitted(), 'unset is off');

			putenv(DatabaseDialect::SQLITE_TOOLING_ENV . '=');
			self::assertFalse(DatabaseDialect::SqliteToolingIsPermitted(), 'empty is off');

			putenv(DatabaseDialect::SQLITE_TOOLING_ENV . '=0');
			self::assertFalse(DatabaseDialect::SqliteToolingIsPermitted(), 'a zero is off');

			putenv(DatabaseDialect::SQLITE_TOOLING_ENV . '=1');
			self::assertTrue(DatabaseDialect::SqliteToolingIsPermitted(), 'and a one is on');
		}
		finally
		{
			if ($original === false)
			{
				putenv(DatabaseDialect::SQLITE_TOOLING_ENV);
			}
			else
			{
				putenv(DatabaseDialect::SQLITE_TOOLING_ENV . '=' . $original);
			}
		}
	}

	/**
	 * The retirement itself. A config.php still saying "sqlite" is refused, and the message
	 * names the way out rather than only the problem - which is the whole reason ADR-0008's
	 * retirement could land without stranding an existing installation.
	 */
	public function testASqliteConfigurationIsRefusedAndToldWhereToGo(): void
	{
		$result = self::helper('driver', [
			'VICTUAL_DB_DRIVER' => 'sqlite',
			DatabaseDialect::SQLITE_TOOLING_ENV => '',
		]);

		self::assertSame('sqlite', $result['driver']);
		self::assertFalse($result['tooling_permitted'], 'the escape hatch is off');
		self::assertFalse($result['create']['ok'], 'so no dialect is built');
		self::assertStringContainsString('ADR-0008', $result['create']['message']);
		self::assertStringContainsString('bin/victual-db-import', $result['create']['message'],
			'and the refusal names the command that moves the database across');
	}

	/**
	 * A driver value that is neither is refused too, naming what is supported. Without this
	 * the case above would be satisfied by a factory that refused everything but pgsql with
	 * the SQLite message.
	 */
	public function testAnUnsupportedDriverIsRefusedNamingWhatIsSupported(): void
	{
		$result = self::helper('driver', ['VICTUAL_DB_DRIVER' => 'mysql']);

		self::assertSame('mysql', $result['driver']);
		self::assertFalse($result['create']['ok']);
		self::assertStringContainsString('mysql', $result['create']['message']);
		self::assertStringContainsString('pgsql', $result['create']['message']);
		self::assertStringNotContainsString('ADR-0008', $result['create']['message'],
			'an unknown driver is not the retirement, and is not told about victual-db-import');
	}

	/**
	 * The one caller ADR-0008's option C keeps: the differential harness, which still builds
	 * a SQLite side and asks through the environment variable rather than a setting, so that
	 * it is not a way to run this fork.
	 */
	public function testTheDifferentialHarnessMayStillBuildASqliteDialect(): void
	{
		$result = self::helper('driver', [
			'VICTUAL_DB_DRIVER' => 'sqlite',
			DatabaseDialect::SQLITE_TOOLING_ENV => '1',
		]);

		self::assertTrue($result['tooling_permitted']);
		self::assertTrue($result['create']['ok'], 'the harness gets its dialect');
		self::assertSame('Victual\Services\Database\SqliteDialect', $result['create']['value']);
		self::assertSame('sqlite', $result['name']);
	}

	/**
	 * What that dialect answers, which is what the harness compares PostgreSQL against. The
	 * three functions it registers exist because SQLite has none of them natively, so a
	 * connection missing them makes every view that uses one fail.
	 */
	public function testTheSqliteDialectAnswersWhatTheHarnessComparesAgainst(): void
	{
		$result = self::helper('sqlite-behaviour', [
			'VICTUAL_DB_DRIVER' => 'sqlite',
			DatabaseDialect::SQLITE_TOOLING_ENV => '1',
		]);

		self::assertSame(1, $result['regexp'], 'REGEXP is backed by the mb_ereg callback');
		// Compared numerically rather than by identity: the helper's 2.0 comes back through
		// JSON, which has one number type, so a whole float arrives as an int.
		self::assertEquals(2, $result['ceiling'], 'and ceil() exists, which SQLite does not ship');
		self::assertSame('products.name REGEXP ?', $result['regexp_condition']);

		self::assertTrue($result['missing_table_threw'], 'a missing table is an error at all');
		self::assertTrue($result['missing_table_recognised'], 'and the dialect recognises it');
		self::assertFalse($result['syntax_error_recognised'],
			'a syntax error is HY000 too, and must not be read as a missing table');

		self::assertStringEndsWith('/victual.db', $result['db_file_path'],
			'an installation that is not a demo uses the plain file name');

		self::assertSame($result['expected_changed_time'], $result['set_changed_time'],
			'the changed time is the file modification time, and is rewindable');
		self::assertSame($result['set_changed_time'], $result['mark_changed_time'],
			'marking a change is a no-op on this engine, because the file stamp already is one');

		self::assertFalse($result['requires_change_tracking'],
			'so per-statement change tracking is unnecessary');
		self::assertTrue($result['supports_multi_statement_exec'],
			'and a .sql migration file may be one exec()');

		self::assertFalse($result['reads_acting_user_settings'],
			'no statement needs a transaction carrying the acting user: victual_user_setting() is a PHP callback here (#1183)');
		self::assertFalse($result['context_opened_transaction'],
			'and establishing the acting user sends nothing to the connection');
	}

	// ----- PostgresDialect::ResyncGeneratedIdCounters --------------------------------

	/**
	 * #555: resyncing used to set every identity sequence to exactly MAX(id) + 1, with no
	 * floor against where the sequence already stood - so a batch that deleted the newest
	 * rows (an undo, a rolled-back migration, a partial import) could pull the sequence
	 * *backward*, and the very next ordinary insert reissued an id that had already been
	 * handed out once. `services/StockService.php`'s own undo logic depends on an id, once
	 * issued, never coming back once it is freed; this is that guarantee's own regression
	 * test, independent of any stock scenario.
	 */
	public function testResyncNeverMovesAnIdentitySequenceBackward(): void
	{
		$dialect = new PostgresDialect();
		$insert = self::$db->prepare('INSERT INTO locations (name) VALUES (?) RETURNING id');

		$insert->execute(['Resync Backward Guard 1']);
		$insert->execute(['Resync Backward Guard 2']);
		$highestIssuedId = (int)$insert->fetchColumn();

		// Deletes the newest row, the same shape of event a consume-and-undo, a rolled-
		// back migration or a partial import leaves behind.
		self::$db->prepare('DELETE FROM locations WHERE id = ?')->execute([$highestIssuedId]);

		$dialect->ResyncGeneratedIdCounters(self::$db);

		$insert->execute(['Resync Backward Guard 3']);
		$nextId = (int)$insert->fetchColumn();

		self::assertGreaterThan($highestIssuedId, $nextId,
			'the next id issued after a resync must be above every id ever issued, not one reused from a deleted row');
	}

	// ----- PostgresDialect::AdvanceIdentitySequence ----------------------------------

	/**
	 * setval(GREATEST(...), false) reads the sequence's current position and then writes a
	 * new one in two separate steps, so a concurrent nextval() landing between the two was
	 * silently undone - a two-connection loop against that version of this method reissued
	 * 96 of the 52151 values drawn in 4s (this test's own before-fix run). AdvanceIdentitySequence()
	 * now calls nextval() itself, exactly as many times as generate_series() produces rows,
	 * rather than computing and writing a target - nextval() alone is atomic, so nothing
	 * here can undo a concurrent caller's own claim regardless of how the two interleave.
	 *
	 * The race needs genuine overlap at the database engine level, which alternating two
	 * PDO connections within one PHP process cannot produce: each blocking call fully
	 * completes before the next begins, so the two never actually overlap in wall-clock
	 * time (confirmed empirically - a same-process version of this test passed even
	 * against the unfixed setval() implementation). sequence-race-subprocess-helper.php
	 * runs as a genuinely separate OS process, calling bare nextval() - not an INSERT,
	 * which would hit the identity column's own PRIMARY KEY constraint and throw on a
	 * reissued id rather than silently produce an observable duplicate - in a tight loop,
	 * started (not yet finished) before this method's own loop of AdvanceIdentitySequence()
	 * calls on the very same sequence begins.
	 *
	 * The subprocess is wrapped in try/finally: Subprocess::abort() runs no matter how the
	 * loop below exits, so a thrown assertion or an unexpected error never leaves the
	 * subprocess running past this test. abort() after finish() - the ordinary path, since
	 * finish() below already waits until the subprocess has exited - does nothing, so this
	 * costs nothing there and only matters on the abnormal path.
	 */
	public function testAdvanceIdentitySequenceNeverReissuesAConcurrentlyClaimedId(): void
	{
		$dialect = new PostgresDialect();

		$sequenceName = self::$db->query("SELECT pg_get_serial_sequence('locations', 'id')")->fetchColumn();
		$target = (int)self::$db->query('SELECT last_value FROM ' . $sequenceName)->fetchColumn();
		$durationSeconds = 4.0;

		$inherited = array_filter(array_merge($_SERVER, $_ENV), 'is_scalar');
		$env = array_merge($inherited, [
			'RBAC_TEST_SCHEMA' => self::Schema(),
			'PHPUNIT_DB_NAME' => getenv('PHPUNIT_DB_NAME'),
			'PGHOST' => getenv('PGHOST'),
			'PGPORT' => getenv('PGPORT'),
			'PGUSER' => getenv('PGUSER'),
			'PGPASSWORD' => getenv('PGPASSWORD'),
		]);

		$process = Subprocess::start([PHP_BINARY, __DIR__ . '/sequence-race-subprocess-helper.php', $sequenceName, (string)$durationSeconds], $env);

		$output = '';
		$errors = '';
		$status = null;

		try
		{
			// The subprocess is now started, not yet finished - proc_open() returns as soon
			// as it launches, so this loop genuinely overlaps with it rather than running
			// before or after. Matches the subprocess's own wall-clock budget rather than a
			// fixed iteration count, so neither side can finish before the other has
			// properly started.
			$callCount = 0;
			$deadline = microtime(true) + $durationSeconds;
			while (microtime(true) < $deadline)
			{
				$target += 3;
				$dialect->AdvanceIdentitySequence(self::$db, 'locations', 'id', $target);
				$callCount++;
			}

			// The child runs for $durationSeconds by its own clock; the bound is that plus the
			// default 120 s, counted from start().
			$finished = Subprocess::Completed($process->finish($durationSeconds + 120.0));
			$output = $finished['stdout'];
			$errors = $finished['stderr'];
			$status = $finished['exit'];
		}
		finally
		{
			$process->abort();
		}

		self::assertSame(0, $status, "the sequence-race subprocess failed.\nstdout: $output\nstderr: $errors");

		$values = json_decode($output, true);
		self::assertIsArray($values, "the subprocess printed no JSON.\nstdout: $output\nstderr: $errors");
		self::assertGreaterThan(0, count($values), 'the subprocess drew at least one value');
		self::assertGreaterThan(0, $callCount, 'this process called AdvanceIdentitySequence at least once');

		self::assertCount(count($values), array_unique($values),
			'every value the subprocess drew from the sequence via nextval() must be unique - a duplicate means a concurrent AdvanceIdentitySequence call overwrote, rather than consumed through, a value the subprocess had already been handed');
	}

	/**
	 * PostgresDialect::MAX_SEQUENCE_ADVANCE_GAP (CodeRabbit review of PR #577, inline
	 * comment 4117658616): an unbounded gap means an unbounded number of nextval() calls,
	 * all while holding StockService::LockProductStock()'s advisory lock on a product - see
	 * the constant's own docblock for the cost measurements that set the limit. Past it,
	 * AdvanceIdentitySequence() refuses outright: false, and the sequence is left exactly
	 * where this test put it - not even the plain read of its current position turns into a
	 * draw.
	 */
	public function testAdvanceIdentitySequenceRefusesAGapAboveTheCap(): void
	{
		$dialect = new PostgresDialect();

		$sequenceName = self::$db->query("SELECT pg_get_serial_sequence('locations', 'id')")->fetchColumn();
		$before = (int)self::$db->query('SELECT last_value + CASE WHEN is_called THEN 1 ELSE 0 END FROM ' . $sequenceName)->fetchColumn();

		$result = $dialect->AdvanceIdentitySequence(self::$db, 'locations', 'id', $before + PostgresDialect::MAX_SEQUENCE_ADVANCE_GAP + 1);

		self::assertFalse($result, 'a gap one past the cap is refused');

		$after = (int)self::$db->query('SELECT last_value + CASE WHEN is_called THEN 1 ELSE 0 END FROM ' . $sequenceName)->fetchColumn();
		self::assertSame($before, $after, 'a refused advance draws no nextval() at all and leaves the sequence exactly where it was');
	}

	/**
	 * The boundary itself: a gap of exactly MAX_SEQUENCE_ADVANCE_GAP is still closed
	 * normally. The cap refuses a gap wider than the limit, not one that merely reaches it.
	 */
	public function testAdvanceIdentitySequenceAcceptsAGapExactlyAtTheCap(): void
	{
		$dialect = new PostgresDialect();

		$sequenceName = self::$db->query("SELECT pg_get_serial_sequence('locations', 'id')")->fetchColumn();
		$before = (int)self::$db->query('SELECT last_value + CASE WHEN is_called THEN 1 ELSE 0 END FROM ' . $sequenceName)->fetchColumn();
		$target = $before + PostgresDialect::MAX_SEQUENCE_ADVANCE_GAP;

		$result = $dialect->AdvanceIdentitySequence(self::$db, 'locations', 'id', $target);

		self::assertTrue($result, 'a gap of exactly the cap is still accepted');

		$after = (int)self::$db->query('SELECT last_value + CASE WHEN is_called THEN 1 ELSE 0 END FROM ' . $sequenceName)->fetchColumn();
		self::assertSame($target, $after, 'the sequence is advanced all the way to the target');
	}
}
