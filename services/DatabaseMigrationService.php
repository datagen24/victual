<?php

namespace Victual\Services;

use Victual\Services\Database\DatabaseDialect;
use Victual\Services\Database\InitialDataSeeder;
use Victual\Services\Database\Schema\ImageKey;
use Victual\Services\Database\Schema\ManagedSchema;
use Victual\Services\Database\Schema\ReleaseOptions;
use Victual\Services\Database\Schema\ReleaseRunner;
use Victual\Services\Database\Schema\RoleBinding;
use Victual\Services\Database\Schema\RoleNames;

/**
 * Brings the database schema up to date on application start.
 *
 * PostgreSQL loads a squashed baseline schema from db/pgsql/baseline/ equivalent to
 * migrations 0001-0255, records those as applied and continues with the regular migration
 * path from 0256 on. Applied migration numbers are tracked in the "migrations" table. After
 * the numbered migrations it applies the managed schema files under db/pgsql/schema/, which
 * hold the current definition of every view, function and trigger (ADR-0060). See
 * Database\Schema\ReleaseRunner for how a release commits.
 *
 * SQLite replays the numbered files from the beginning instead, and since ADR-0008's
 * retirement that path is reachable only from the differential suite (see
 * DatabaseDialect::SQLITE_TOOLING_ENV) and describes only the schemas
 * bin/victual-db-import accepts. Its line is frozen at SQLITE_FROZEN_MIGRATION_ID below.
 */
class DatabaseMigrationService extends BaseService
{
	/**
	 * This migration will be always executed, can be used to fix things manually (will never be shipped).
	 */
	const EMERGENCY_MIGRATION_ID = 9999;

	/**
	 * This migration will be always executed, is used for things which need to be checked always.
	 */
	const DOALWAYS_MIGRATION_ID = 8888;

	/**
	 * Migrations 0001-0255 are SQLite only and describe how the schema grew historically.
	 * Engines added later start from a squashed baseline equivalent to that end state
	 * rather than replaying a history they were never part of.
	 *
	 * From here up to SQLITE_FROZEN_MIGRATION_ID the two engines were maintained together,
	 * so a migration in that range is a portable NNNN.sql, a per engine
	 * NNNN.sqlite.sql / NNNN.pgsql.sql pair, or a documented engine-exclusive file where
	 * the other engine genuinely needed no change. The last case means the two engines sit
	 * at different numbers while both being fully migrated, which is why
	 * GetLatestMigrationNumber() takes a dialect. Above the freeze there is only
	 * PostgreSQL to migrate.
	 */
	const BASELINE_MIGRATION_ID = 255;

	/**
	 * The last migration the SQLite line will ever have.
	 *
	 * ADR-0008 retired SQLite as a runtime engine and kept it as an import format, and an
	 * import format needs a fixed upper bound rather than a moving one: past this number
	 * no SQLite database is produced by anything in this repository, so a
	 * NNNN.sqlite.sql above it would be a file no engine here can ever run and no source
	 * database can ever have applied. .devtools/pgsql/check-migrations.php refuses one,
	 * and DatabaseImporter uses this as the upper end of the supported import span.
	 *
	 * 265 rather than "whatever the highest sqlite file happens to be", because the point
	 * of a freeze is that it stops being computed from the tree. The two agree today, and
	 * check-migrations.php asserts they still do.
	 */
	const SQLITE_FROZEN_MIGRATION_ID = 265;

	/**
	 * The migration from which on views, functions and triggers live in db/pgsql/schema/ and
	 * numbered migrations define none of them (ADR-0060 decision 9). A fixed number, like the
	 * freeze above: a database is on one side of it or the other, whatever the tree holds.
	 */
	const SCHEMA_OBJECTS_CUTOVER_MIGRATION_ID = 322;

	/**
	 * Applies all pending migrations: ensures the migrations table exists, loads the
	 * baseline schema when the engine uses one and the database is empty, then executes
	 * every not-yet-applied migration file in ascending number order and, on PostgreSQL,
	 * the managed schema files. When anything was applied, generated-id counters are
	 * resynced (migrations insert explicit ids) and the engine's optimize statement (e.g.
	 * VACUUM/ANALYZE) is run.
	 *
	 * A database a newer build has migrated is left exactly as it is, without an error: the
	 * older instance's request-time check keeps it from serving.
	 *
	 * @param bool $seedInitialData Whether a database created from the baseline also gets
	 *                              the initial data that the migration history would have
	 *                              inserted. Only bin/victual-db-import passes false: it is
	 *                              about to fill the database from an existing one, and
	 *                              seeding first would leave it looking non-empty to its
	 *                              own overwrite check.
	 * @param callable|null $reportGeneratedAdminPassword Called with (username, password)
	 *                              when this run seeded the first administrator with a
	 *                              generated password - see ReportGeneratedAdminPassword().
	 *                              Defaults to error_log(); bin/victual-migrate prints it.
	 * @param ReleaseOptions|null $options What the operator asked of this run
	 * @param callable|null $report Called with (message, whether it is a security event) for
	 *                              each step. Defaults to error_log() for security events.
	 * @return bool False when the database belongs to another build and was left alone
	 */
	public function MigrateDatabase(bool $seedInitialData = true, ?callable $reportGeneratedAdminPassword = null, ?ReleaseOptions $options = null, ?callable $report = null): bool
	{
		$options ??= new ReleaseOptions();
		$report ??= function (string $message, bool $security)
		{
			if ($security)
			{
				error_log('Victual security event: ' . $message);
			}
		};
		$dialect = DatabaseService::GetInstance()->GetDialect();
		$this->ReportGeneratedAdminPassword = $reportGeneratedAdminPassword ?? function (string $username, string $password)
		{
			error_log(self::GeneratedAdminPasswordNotice($username, $password));
		};

		// The whole run, baseline and the always-run 8888 included, happens with the
		// engine's migration lock held: everything below is check-then-apply, so two
		// processes starting together interleave rather than one waiting for the other.
		// See DatabaseDialect::WithMigrationLock().
		$done = $dialect->WithMigrationLock(function () use ($dialect, $seedInitialData, $options, $report)
		{
			return $this->RunMigrations($dialect, $seedInitialData, $options, $report);
		});

		// Whatever the boot check read before this ran is now wrong
		self::$AppliedMigrationNumbers = null;

		return $done;
	}

	/**
	 * Refuses to go on as any login but the migrating role's. A command calls it before
	 * GetInstance(), which opens the connection: the first one to an empty database creates a table
	 * there, and the wrong login would own it.
	 */
	public static function AssertMigratingLogin(): void
	{
		$dialect = DatabaseService::GetInstance()->GetDialect();

		if ($dialect->GetName() === 'pgsql')
		{
			RoleBinding::AssertMigrator($dialect->CreateConnection(), RoleNames::FromConfiguration());
		}
	}

	/**
	 * The migration run itself, always called with the migration lock held.
	 */
	private function RunMigrations(DatabaseDialect $dialect, bool $seedInitialData, ReleaseOptions $options, callable $report): bool
	{
		$managed = $dialect->GetName() === 'pgsql';

		if ($managed)
		{
			// Before the baseline commits: a database left half built by a missing role is worse
			// than one that was never started.
			$roles = RoleNames::FromConfiguration();
			RoleBinding::AssertProvisioned(DatabaseService::GetInstance()->GetDbConnectionRaw(), $roles);
			RoleBinding::AssertMigrator(DatabaseService::GetInstance()->GetDbConnectionRaw(), $roles);
		}

		$this->EnsureMigrationsTable($dialect);
		$this->ApplyBaselineSchemaWhenNeeded($dialect, $seedInitialData);

		$everyRun = function () use ($dialect)
		{
			$files = self::GetMigrationFiles($dialect);

			foreach ([self::DOALWAYS_MIGRATION_ID, self::EMERGENCY_MIGRATION_ID] as $number)
			{
				if (isset($files[$number]))
				{
					$this->ExecuteMigrationWhenNeeded($number, $files[$number]->getPathname());
				}
			}

			$this->SyncUserSettingDefaults($dialect);
			$this->FlagGeneratedAdminPasswordForChange();
		};

		if ($managed)
		{
			$migrated = $this->RunRelease($dialect, $everyRun, $options, $report);

			if ($migrated === null)
			{
				return false;
			}

			// Here because the application's own login may not delete a row (ADR-0067 decision 8)
			$purged = AuthAuditService::GetInstance()->PurgeExpired();

			if ($purged > 0)
			{
				$report($purged . ' authentication audit row(s) older than ' . VICTUAL_AUTH_AUDIT_RETENTION_DAYS . ' days were deleted', false);
			}
		}
		else
		{
			$migrated = false;

			foreach (self::GetNumberedMigrationFiles($dialect) as $number => $file)
			{
				$migrated = $this->ExecuteMigrationWhenNeeded($number, $file) || $migrated;
			}

			$everyRun();
		}

		if ($migrated)
		{
			// Migrations routinely insert rows with explicit ids
			$dialect->ResyncGeneratedIdCounters(DatabaseService::GetInstance()->GetDbConnectionRaw());

			$optimizeStatement = $dialect->GetOptimizeStatement();

			if ($optimizeStatement !== null)
			{
				DatabaseService::GetInstance()->ExecuteDbStatement($optimizeStatement);
			}
		}

		return true;
	}

	private function RunRelease(DatabaseDialect $dialect, callable $everyRun, ReleaseOptions $options, callable $report): ?bool
	{
		$runner = new ReleaseRunner(
			DatabaseService::GetInstance(),
			ManagedSchema::Load(),
			RoleNames::FromConfiguration(),
			ImageKey::OfThisImage(),
			$options,
			self::GetNumberedMigrationFiles($dialect),
			fn (int $number, string $file) => $this->ExecuteMigrationWhenNeeded($number, $file),
			$report,
			__DIR__ . '/../migrations/post-commit'
		);

		return $runner->Run($everyRun);
	}

	/** Returns whether the migration ran and was recorded. */
	private function ExecuteMigrationWhenNeeded(int $number, string $file): bool
	{
		$counter = 0;

		if (str_ends_with($file, '.php'))
		{
			$this->ExecutePhpMigrationWhenNeeded($number, $file, $counter);
		}
		else
		{
			$this->ExecuteSqlMigrationWhenNeeded($number, file_get_contents($file), $counter);
		}

		return $counter > 0;
	}

	/**
	 * The migrations that run once, without the always-run fixups.
	 *
	 * @return array<int, string> number => path, ascending
	 */
	private static function GetNumberedMigrationFiles(DatabaseDialect $dialect): array
	{
		return array_map(
			fn ($file) => $file->getPathname(),
			array_diff_key(self::GetMigrationFiles($dialect), [self::DOALWAYS_MIGRATION_ID => true, self::EMERGENCY_MIGRATION_ID => true])
		);
	}

	/**
	 * Every migration number this database has recorded, ascending, with no gaps invented
	 * and none hidden. Empty when it has recorded none - which is also the answer for a
	 * database that is completely empty and has no migrations table yet.
	 *
	 * The whole set rather than its maximum, because the maximum is not a schema version.
	 * Migrations reach master in whatever order their pull requests merge, so a database
	 * can hold 0257 and 0259 and not 0258, and MAX(migration) then reports 259 for a
	 * schema that never ran 0258 - the gate says "current" while the table 0258 creates
	 * does not exist. Comparing the sets is the only form of this check that cannot be
	 * fooled by merge order, and it is also the only one that repairs a database which
	 * already reached that state.
	 *
	 * Memoized for the request: the boot check asks on every request and the answer
	 * cannot change underneath it, since nothing migrates during a request unless this
	 * process does it, and the memo is dropped when it does. APCu is the answer if the
	 * one query per request ever becomes measurable; ADR-0007 is explicit that a cache
	 * losing its memo on a restart is the acceptable kind of lost state.
	 *
	 * Only a missing "migrations" table reads as "nothing applied". Every other database
	 * failure - unreachable server, a role that may not read the table, a timeout -
	 * leaves the memo unset and propagates, because the schema version is then *unknown*
	 * rather than zero, and answering zero would tell an operator whose database is down
	 * to run migrations at it. See DatabaseDialect::IsMissingTableError().
	 *
	 * Negative numbers are dropped. The table is also used as bookkeeping for things that
	 * are not migrations - DemoDataGeneratorService records "the demo data already ran" as
	 * migration -1 - and a marker that no engine has a file for otherwise reads as a
	 * migration from a newer deployment, which is how demo mode made itself unserveable:
	 * the first request seeded the data and every request after it was refused with "the
	 * database is ahead of the code". Filtering here rather than in the two callers keeps
	 * this method's contract ("every migration number this database has recorded") true,
	 * and there is no migration 0 or below to hide.
	 *
	 * @return int[]
	 * @throws \PDOException When the database could not be asked at all
	 */
	public function GetAppliedMigrationNumbers(): array
	{
		if (self::$AppliedMigrationNumbers === null)
		{
			$numbers = [];

			try
			{
				$statement = DatabaseService::GetInstance()->ExecuteDbQuery('SELECT migration FROM migrations');

				if ($statement === false)
				{
					throw new \Exception('The migrations table could not be read.');
				}

				$numbers = array_filter(
					array_map('intval', $statement->fetchAll(\PDO::FETCH_COLUMN, 0)),
					fn (int $migration) => $migration >= 0
				);
			}
			catch (\PDOException $ex)
			{
				if (!DatabaseService::GetInstance()->GetDialect()->IsMissingTableError($ex))
				{
					throw $ex;
				}

				// No migrations table at all: an untouched database, which is behind by
				// every migration there is.
				$numbers = [];
			}

			sort($numbers);
			self::$AppliedMigrationNumbers = $numbers;
		}

		return self::$AppliedMigrationNumbers;
	}

	/**
	 * Test-only: clears the memoized applied-migrations list.
	 *
	 * Named for what it clears rather than "ResetInstancesForTest", which would read as an
	 * override of BaseService::ResetInstancesForTest() - it is not one: $AppliedMigrationNumbers
	 * is declared directly on this class, not on any cached BaseService instance, so clearing
	 * $Instances does not touch it. MigrateDatabase() already clears it itself once it
	 * finishes (see the comment on that assignment) - this exists for the case a previous
	 * PHPUnit class's setup threw before reaching that point, leaving the memo describing a
	 * schema this process is about to stop using instead of the one about to be migrated.
	 * Called from PgsqlSchemaTestCase::setUpBeforeClass() only.
	 *
	 * @internal Test support only
	 */
	public static function ResetCachesForTest()
	{
		self::$AppliedMigrationNumbers = null;
	}

	/**
	 * The highest migration number this database has recorded, or 0 when it has recorded
	 * none.
	 *
	 * A summary for a human reading an error message, not a schema version: two databases
	 * with the same maximum can hold different sets. Anything deciding whether the schema
	 * matches has to ask GetMissingMigrationNumbers() / GetUnknownMigrationNumbers().
	 */
	public function GetAppliedMigrationNumber(): int
	{
		$applied = $this->GetAppliedMigrationNumbers();

		return empty($applied) ? 0 : max($applied);
	}

	/**
	 * The migrations this engine has files for that this database has not recorded -
	 * everything bin/victual-migrate would apply if it ran now, ascending.
	 *
	 * @return int[]
	 */
	public function GetMissingMigrationNumbers(DatabaseDialect $dialect): array
	{
		return array_values(array_diff(self::GetRequiredMigrationNumbers($dialect), $this->GetAppliedMigrationNumbers()));
	}

	/**
	 * The migrations this database has recorded that this engine has no file for,
	 * ascending.
	 *
	 * That is the rollback case - an older image deployed against a database a newer one
	 * already migrated - and it is exactly as unserveable as being behind while looking
	 * much more like everything is fine.
	 *
	 * @return int[]
	 */
	public function GetUnknownMigrationNumbers(DatabaseDialect $dialect): array
	{
		return array_values(array_diff($this->GetAppliedMigrationNumbers(), self::GetRequiredMigrationNumbers($dialect)));
	}

	/** @var int[]|null Memo for GetAppliedMigrationNumbers(), for the life of the request */
	private static $AppliedMigrationNumbers = null;

	/**
	 * Returns the migrations which apply to the given engine, keyed and ordered by
	 * migration number.
	 *
	 * A migration file is named either NNNN.sql / NNNN.php, meaning it applies to every
	 * engine, or NNNN.<driver>.sql / NNNN.<driver>.php, meaning it applies only to that
	 * engine and takes precedence over a generic file with the same number.
	 *
	 * @return \SplFileInfo[]
	 */
	/**
	 * The highest migration number that exists for an engine.
	 *
	 * Dialect-aware on purpose. A migration can be engine-exclusive — shipped as
	 * NNNN.sqlite.sql or NNNN.pgsql.sql with no counterpart, because the other engine
	 * genuinely needs no change — and once one exists, "what number should this
	 * database be at?" has a different answer per engine. Anything comparing schema
	 * versions has to ask this rather than assume the two engines count alike.
	 */
	public static function GetLatestMigrationNumber(DatabaseDialect $dialect): int
	{
		$numbers = self::GetRequiredMigrationNumbers($dialect);

		return empty($numbers) ? 0 : max($numbers);
	}

	/**
	 * Every migration number a fully migrated database of this engine must have recorded,
	 * ascending.
	 *
	 * Dialect-aware for the reason GetLatestMigrationNumber() is, and the set rather than
	 * its maximum for the reason GetAppliedMigrationNumbers() explains: merge order can
	 * put a hole below the maximum, and only a set knows about holes.
	 *
	 * The engines legitimately require different sets. On PostgreSQL the numbers up to
	 * BASELINE_MIGRATION_ID are recorded by the baseline load rather than by running the
	 * files, so they belong here on both engines; above it, an engine-exclusive migration
	 * is required on its own engine and on no other.
	 *
	 * @return int[]
	 */
	public static function GetRequiredMigrationNumbers(DatabaseDialect $dialect): array
	{
		// The always-run migrations are fixups rather than schema versions, and they are
		// deliberately never recorded in the migrations table — requiring them would put
		// every database permanently "behind" a number it can never reach.
		$numbers = array_values(array_filter(
			array_keys(self::GetMigrationFiles($dialect)),
			fn($number) => $number !== self::DOALWAYS_MIGRATION_ID && $number !== self::EMERGENCY_MIGRATION_ID
		));

		sort($numbers);

		return $numbers;
	}

	private static function GetMigrationFiles(DatabaseDialect $dialect): array
	{
		$generic = [];
		$specific = [];

		foreach (new \FilesystemIterator(__DIR__ . '/../migrations') as $file)
		{
			$matches = [];
			$name = $file->getBasename();

			if (preg_match('/^(\d+)\.(sql|php)$/', $name, $matches))
			{
				$generic[intval($matches[1])] = $file;
			}
			elseif (preg_match('/^(\d+)\.([a-z]+)\.(sql|php)$/', $name, $matches))
			{
				// A suffix that does not name a real engine matches nothing and would
				// otherwise be skipped in silence on every engine — the migration simply
				// never runs, and nothing says so. A typo here is indistinguishable from
				// a deliberate omission at runtime, so refuse to start instead.
				if (!in_array($matches[2], DatabaseDialect::MIGRATION_DRIVERS, true))
				{
					throw new \Exception('Migration "' . $name . '" is suffixed "' . $matches[2]
						. '", which is not a database driver this fork has migrations for. '
						. 'Expected one of: ' . implode(', ', DatabaseDialect::MIGRATION_DRIVERS) . '.');
				}

				if ($matches[2] === $dialect->GetName())
				{
					$specific[intval($matches[1])] = $file;
				}
			}
			elseif (preg_match('/\.(sql|php)$/', $name))
			{
				// Same failure, different spelling: a migration whose name does not parse
				// at all is dead weight nobody would notice.
				throw new \Exception('Migration "' . $name . '" does not follow the naming '
					. 'convention. Expected NNNN.sql, NNNN.php, or NNNN.<driver>.sql / '
					. 'NNNN.<driver>.php.');
			}
		}

		$migrationFiles = $specific + $generic;
		ksort($migrationFiles);

		return $migrationFiles;
	}

	/**
	 * Creates the "migrations" bookkeeping table (applied migration number plus
	 * execution timestamp) when it does not exist yet.
	 *
	 * Looked up before it is created, the same way PostgresDialect::OnConnected() already
	 * looks up the changed-time table before creating it: PostgreSQL checks CREATE on the
	 * schema *before* it checks whether the table exists, so a bare
	 * "CREATE TABLE IF NOT EXISTS" of a table that is already there still fails 42501 for a
	 * role with no CREATE - exactly the role that serves ordinary requests
	 * (deploy/postgres/roles.sql's victual_app, ADR-0010 property 3). That turned
	 * every caller of MigrateDatabase() into a hard failure under such a role even when
	 * the table was already there and nothing needed to change. Reading first costs that
	 * role nothing beyond the USAGE/SELECT it already holds, and only a role that can
	 * actually create the table is ever asked to.
	 *
	 * No race guard is needed the way OnConnected()'s read-then-create has one: this method
	 * is only ever reached from RunMigrations(), always under WithMigrationLock(), so
	 * nothing else can create the table between the read below and the write.
	 */
	private function EnsureMigrationsTable(DatabaseDialect $dialect)
	{
		try
		{
			DatabaseService::GetInstance()->ExecuteDbQuery('SELECT 1 FROM migrations LIMIT 0');

			return;
		}
		catch (\PDOException $ex)
		{
			if (!$dialect->IsMissingTableError($ex))
			{
				throw $ex;
			}
		}

		DatabaseService::GetInstance()->ExecuteDbStatement(
			'CREATE TABLE IF NOT EXISTS migrations ('
			. 'migration INTEGER NOT NULL PRIMARY KEY, '
			. 'execution_time_timestamp ' . $dialect->GetTimestampType() . ' DEFAULT (' . $dialect->GetNowExpression() . ')'
			. ')'
		);
	}

	/**
	 * On an engine which starts from a baseline rather than from the migration history,
	 * loads that baseline into an empty database, seeds the data those migrations would
	 * have inserted, and records the migrations it stands in for as already applied.
	 *
	 * Schema and data go in together on purpose. The baseline files are DDL only, while
	 * a third of the migrations they stand in for also insert rows - the admin user, the
	 * permission hierarchy, the default quantity units - so loading the schema alone
	 * produces a database that migrates cleanly and cannot be logged into. See
	 * InitialDataSeeder.
	 *
	 * @param bool $seedInitialData False to load the schema alone, for a caller which is
	 *                              about to import an existing database into it
	 */
	private function ApplyBaselineSchemaWhenNeeded(DatabaseDialect $dialect, bool $seedInitialData)
	{
		$baselinePath = $dialect->GetBaselineSchemaPath();

		if ($baselinePath === null)
		{
			return;
		}

		$appliedCount = DatabaseService::GetInstance()->ExecuteDbQuery('SELECT COUNT(*) FROM migrations')->fetchColumn();

		if ($appliedCount > 0)
		{
			return;
		}

		$baselineFiles = glob($baselinePath . '/*.sql');
		sort($baselineFiles);

		if (empty($baselineFiles))
		{
			throw new \Exception('No baseline schema found for database engine "' . $dialect->GetName() . '" in ' . $baselinePath);
		}

		$pdo = DatabaseService::GetInstance()->GetDbConnectionRaw();
		$dialect->BeginTransaction($pdo);

		try
		{
			foreach ($baselineFiles as $baselineFile)
			{
				DatabaseService::GetInstance()->ExecuteDbStatement(file_get_contents($baselineFile));
			}

			if ($seedInitialData)
			{
				$seeder = new InitialDataSeeder($pdo, $dialect);
				$seeder->Seed();
			}

			for ($migration = 1; $migration <= self::BASELINE_MIGRATION_ID; $migration++)
			{
				DatabaseService::GetInstance()->ExecuteDbStatement('INSERT INTO migrations (migration) VALUES (' . $migration . ')');
			}
		}
		// Issue #557: \Exception here left a \TypeError/\ValueError/\Error uncaught, so the
		// rollback below never ran and this left the transaction open on $pdo - in a
		// long-lived process (the test runner, CLI tools), later statements ran inside it.
		// Commit 9fa11873 already made this fix for ExecutePhpMigrationWhenNeeded().
		catch (\Throwable $ex)
		{
			$pdo->rollback();
			throw $ex;
		}

		$pdo->commit();

		// Reported as soon as the row it describes is committed, and not after the
		// migrations that follow: were one of those to fail, the next run would find the
		// baseline already loaded and never seed again, and an administrator whose password
		// was generated and never shown is an installation nobody can log into.
		if (isset($seeder) && $seeder->GetGeneratedAdminPassword() !== null)
		{
			($this->ReportGeneratedAdminPassword)($seeder->GetAdminUsername(), $seeder->GetGeneratedAdminPassword());
		}
	}

	/** @var callable|null See MigrateDatabase() */
	private $ReportGeneratedAdminPassword = null;

	/**
	 * The text an operator reads in the migrate container's log after a first migration.
	 * Deliberately says what to do with it, because it is the only copy there is.
	 */
	public static function GeneratedAdminPasswordNotice(string $username, string $password): string
	{
		return 'Victual: created the first administrator "' . $username . '" with the generated password ' . $password
			. ' - it is shown once, here, and must be changed at first login.'
			. ' Set ' . InitialDataSeeder::BOOTSTRAP_PASSWORD_ENV . ' before the first migration to choose it instead.';
	}

	/**
	 * Marks the administrator whose password the seeder generated as having to change it
	 * (users.must_change_password, migration 0265), so the copy in a log stops being a
	 * credential after its first use.
	 *
	 * Not in InitialDataSeeder, because the seeder runs with the baseline, which stands in
	 * for migrations up to 0255, and the column arrives with 0265: at seed time there is
	 * nothing to write to. So the seeder leaves a marker row
	 * (InitialDataSeeder::PENDING_FORCED_CHANGE_KEY in user_settings) in the same
	 * transaction as the account, and this - run at the end of every migration run, once
	 * every migration has applied - turns it into the flag and removes it, in one
	 * transaction.
	 *
	 * A row rather than something this object remembers, because the baseline commits
	 * before the migrations after it run. If one of those fails, the retry finds the
	 * baseline loaded, seeds nothing, and would have nothing in memory to act on - the
	 * account would keep a password that has been printed to a log with no forced change.
	 * Found by CodeRabbit in review of PR #213.
	 *
	 * A user setting is safe for the marker even though its owner can delete it through
	 * the API (the reason 0265 is a column): nothing serves requests until a migration run
	 * has completed - the boot check refuses a database missing any required migration -
	 * and the run that completes is the one that consumes the marker.
	 */
	private function FlagGeneratedAdminPasswordForChange(): void
	{
		$pdo = DatabaseService::GetInstance()->GetDbConnectionRaw();
		$pending = $pdo->prepare('SELECT user_id FROM user_settings WHERE key = ?');
		$pending->execute([InitialDataSeeder::PENDING_FORCED_CHANGE_KEY]);
		$userIds = $pending->fetchAll(\PDO::FETCH_COLUMN);

		if (empty($userIds))
		{
			return;
		}

		// Joins the release's transaction, so the flag commits with the migrations that make the
		// database serveable and never after them.
		DatabaseService::GetInstance()->InTransaction(function () use ($pdo, $userIds)
		{
			$flag = $pdo->prepare('UPDATE users SET must_change_password = 1 WHERE id = ?');
			$clear = $pdo->prepare('DELETE FROM user_settings WHERE user_id = ? AND key = ?');

			foreach ($userIds as $userId)
			{
				$flag->execute([(int)$userId]);
				$clear->execute([(int)$userId, InitialDataSeeder::PENDING_FORCED_CHANGE_KEY]);
			}
		});
	}

	/**
	 * Mirrors the default user settings from the PHP configuration into the database, for
	 * engines which resolve settings in SQL rather than through a PHP callback.
	 *
	 * This runs on every migration run, so it writes only a default that is missing or
	 * different, and advances the changed time (GET /api/system/db-changed-time) only when
	 * it wrote one. Upserting every default unconditionally made each run - every pod start,
	 * with nothing to migrate - tell every polling client that data had changed. The issue
	 * #650 upgrade rehearsal found it, re-running an upgrade that had nothing left to do;
	 * migrations/8888.php avoids the same thing for the same reason.
	 */
	private function SyncUserSettingDefaults(DatabaseDialect $dialect)
	{
		if ($dialect->GetName() !== 'pgsql')
		{
			return;
		}

		global $VICTUAL_DEFAULT_USER_SETTINGS;

		$upsert = DatabaseService::GetInstance()->GetDbConnectionRaw()->prepare(
			'INSERT INTO user_settings_defaults (key, value) VALUES (?, ?) '
			. 'ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value '
			. 'WHERE user_settings_defaults.value IS DISTINCT FROM EXCLUDED.value'
		);
		$written = 0;

		foreach ($VICTUAL_DEFAULT_USER_SETTINGS as $key => $value)
		{
			$upsert->execute([$key, is_bool($value) ? ($value ? '1' : '0') : (string)$value]);
			$written += $upsert->rowCount();
		}

		if ($written > 0)
		{
			DatabaseService::GetInstance()->MarkDbChanged();
		}
	}

	/**
	 * Includes the given PHP migration file unless it was already applied. The special
	 * EMERGENCY/DOALWAYS ids run on every start and are never recorded as applied;
	 * regular migrations are recorded and increment $migrationCounter.
	 *
	 * The include and its version row share one transaction, via
	 * DatabaseService::InTransaction() - the same call 0266/0282/0283 already make from
	 * inside their own migration file. PostgreSQL DDL is transactional, so a PHP migration
	 * that fails partway through - 0274 creating storage_classes and then failing to add
	 * locations.storage_class_id because that column already exists, say - leaves nothing
	 * behind, and a retry sees the same starting state rather than a table the previous
	 * attempt orphaned. Before this, each statement inside the include auto-committed on
	 * its own, so a failure partway left the successful statements in place with no version
	 * row to show they ran, and a retry failed on a second, different conflict (the
	 * orphaned CREATE TABLE) instead of the original one.
	 *
	 * InTransaction() rather than a hand-rolled beginTransaction()/commit()/rollback() here,
	 * for three things a narrower fix would miss. First, it catches \Throwable, not
	 * \Exception: a \TypeError or other \Error thrown by a migration must still roll back,
	 * or the transaction is left open for whatever runs on this connection next - including
	 * DatabaseDialect::WithMigrationLock()'s own pg_advisory_unlock() in its finally, which
	 * then fails against the still-open, aborted transaction and masks the original error
	 * while leaving the lock held. Second, its rollback is guarded by inTransaction(),
	 * which matters on a dialect where a failed statement can end the transaction on its
	 * own rather than merely aborting it (see InTransaction()'s own docblock). Third, it is
	 * what actually runs RegisterBeforeOutermostCommit() listeners before the commit that is
	 * now genuinely outermost; a migration that registers one and gets a hand-rolled
	 * commit() instead would have that listener fire before some later, unrelated
	 * transaction rather than before this one. A PHP migration that calls InTransaction()
	 * itself (0266, 0282, 0283) is unaffected: InTransaction() already checks whether a
	 * transaction is open and joins this one instead of starting and committing a second.
	 *
	 * A PHP migration must not swallow a database error and continue, because it now shares
	 * this one transaction: PostgreSQL aborts the whole transaction after any failed
	 * statement, so every later statement in the same run fails too - including, for an
	 * ordinary migration, the version INSERT below, which is what would surface a swallowed
	 * failure. EMERGENCY/DOALWAYS get no such INSERT, so they get an explicit canary instead
	 * - see the SELECT 1 below.
	 */
	private function ExecutePhpMigrationWhenNeeded(int $migrationId, string $phpFile, int &$migrationCounter)
	{
		$rowCount = DatabaseService::GetInstance()->ExecuteDbQuery('SELECT COUNT(*) FROM migrations WHERE migration = ' . $migrationId)->fetchColumn();
		if ($rowCount == 0 || $migrationId == self::EMERGENCY_MIGRATION_ID || $migrationId == self::DOALWAYS_MIGRATION_ID)
		{
			DatabaseService::GetInstance()->InTransaction(function () use ($migrationId, $phpFile, &$migrationCounter)
			{
				include $phpFile;

				if ($migrationId != self::EMERGENCY_MIGRATION_ID && $migrationId != self::DOALWAYS_MIGRATION_ID)
				{
					DatabaseService::GetInstance()->ExecuteDbStatement('INSERT INTO migrations (migration) VALUES (' . $migrationId . ')');
					$migrationCounter++;
				}
				else
				{
					// EMERGENCY/DOALWAYS get no version row to prove they ran, so a database
					// error their own code swallowed would otherwise reach commit()
					// silently: PostgreSQL turns a COMMIT of an aborted transaction into a
					// rollback without raising, so InTransaction() would report success
					// while every write the run made was discarded. A plain SELECT fails
					// loudly (SQLSTATE 25P02) if anything above already aborted the
					// transaction, giving these ids the same visible failure a regular
					// migration already gets for free from its own INSERT INTO migrations.
					DatabaseService::GetInstance()->ExecuteDbQuery('SELECT 1');
				}
			});
		}
	}

	/**
	 * Executes the given SQL migration unless it was already applied, with the same special-id
	 * and bookkeeping rules as ExecutePhpMigrationWhenNeeded(), and like it in the transaction
	 * already open or in one of its own.
	 */
	private function ExecuteSqlMigrationWhenNeeded(int $migrationId, string $sql, int &$migrationCounter)
	{
		$rowCount = DatabaseService::GetInstance()->ExecuteDbQuery('SELECT COUNT(*) FROM migrations WHERE migration = ' . $migrationId)->fetchColumn();
		if ($rowCount == 0 || $migrationId == self::EMERGENCY_MIGRATION_ID || $migrationId == self::DOALWAYS_MIGRATION_ID)
		{
			DatabaseService::GetInstance()->InTransaction(function () use ($migrationId, $sql, &$migrationCounter)
			{
				// 0.5.5 retains keys when a user is deleted. Migration 0320 counts each key
				// as its owner and assumes everyone had two public reads. Only keys with
				// owners can participate in that comparison. Keep the historical file
				// unchanged and the table (including its foreign keys) intact for 0334.
				$db = DatabaseService::GetInstance();
				$filterKeys = $migrationId === 320 && $db->ExecuteDbQuery(
					'SELECT 1 FROM api_keys k WHERE NOT EXISTS (SELECT FROM users u WHERE u.id = k.user_id) LIMIT 1'
				)->fetchColumn();
				if ($filterKeys)
				{
					$db->ExecuteDbStatement('ALTER TABLE api_keys RENAME TO api_keys_before_0320');
					$db->ExecuteDbStatement('CREATE VIEW api_keys AS SELECT k.* FROM api_keys_before_0320 k
						WHERE EXISTS (SELECT FROM users u WHERE u.id = k.user_id)');
				}

				$db->ExecuteDbStatement($sql);

				// On failure the enclosing transaction rolls both DDL statements back.
				if ($filterKeys)
				{
					$db->ExecuteDbStatement('DROP VIEW api_keys');
					$db->ExecuteDbStatement('ALTER TABLE api_keys_before_0320 RENAME TO api_keys');
				}

				if ($migrationId != self::EMERGENCY_MIGRATION_ID && $migrationId != self::DOALWAYS_MIGRATION_ID)
				{
					DatabaseService::GetInstance()->ExecuteDbStatement('INSERT INTO migrations (migration) VALUES (' . $migrationId . ')');
					$migrationCounter++;
				}
			});
		}
	}
}
