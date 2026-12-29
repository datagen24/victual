<?php

namespace Victual\Tests\Support;

use PDO;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Victual\Controllers\Api\BaseApiController;
use Victual\Controllers\Users\User;
use Victual\Services\BaseService;
use Victual\Services\DatabaseMigrationService;
use Victual\Services\DatabaseService;
use Victual\Services\FieldPolicy;
use Victual\Services\LocalizationService;
use Victual\Services\Storage\FileStorage;
use Victual\Services\UsersService;

/**
 * Base class for tier 1 (ADR-0025): a migrated PostgreSQL database of its own per test class, with
 * DatabaseService's singleton connection pointed at it by reflection.
 *
 * The database is a copy of one that run-tests.sh built once with bin/victual-migrate as the
 * migrating role. A class had a schema inside a shared database before; it has a database because
 * the database functions that run with their owner's privileges name their tables with the schema,
 * `public` (ADR-0063 decision 5), and would not see tables anywhere else.
 *
 * Pdo(), the connection the application uses and every helper process are the application's login,
 * which cannot change the schema. A test that has to add a trigger or alter a table does that
 * through MigratorPdo(), and one that asks about roles or other sessions through
 * SuiteConnection::AsAdmin().
 */
abstract class PgsqlSchemaTestCase extends TestCase
{
	/**
	 * A class whose subject is a migration or the importer sets this. The connection the services use
	 * is then the migrating role's, which is what a deployment runs those two as.
	 */
	protected const RUNS_AS_MIGRATOR = false;

	private static ?PDO $Connection = null;
	private static ?PDO $MigratorConnection = null;
	private static ?string $DatabaseName = null;

	/** What PHPUNIT_DB_NAME was before the first class of the process, which a class that makes its own schemas uses. */
	private static ?string $PhaseDatabase = null;

	public static function setUpBeforeClass(): void
	{
		self::$PhaseDatabase ??= (string)getenv('PHPUNIT_DB_NAME');

		try
		{
			// Recorded as soon as the database exists, so that any failure from here on still finds
			// one to drop. Before Boot(), whose config.php reads the variable.
			self::$DatabaseName = SuiteConnection::CreateMigratedDatabase();
			self::UseDatabase(self::$DatabaseName);
			static::Boot();
			$pdo = self::$Connection = static::RUNS_AS_MIGRATOR ? SuiteConnection::AsMigrator() : SuiteConnection::AsApplication();

			// DatabaseService::GetDbConnectionRaw() is bypassed entirely (the reflection below
			// hands it a connection instead of letting it call CreateConnection()), so what
			// CreateConnection()'s caller normally gets for free - OnConnected()'s session
			// time zone and the changed-time bootstrap table - has to be asked for here.
			DatabaseService::GetInstance()->GetDialect()->OnConnected($pdo);

			(new ReflectionProperty(DatabaseService::class, 'DbConnectionRaw'))->setValue(null, $pdo);
			(new ReflectionProperty(DatabaseService::class, 'DbConnection'))->setValue(null, null);

			// Only now, with the new connection already installed on DatabaseService: issue
			// #533. A class sharing this PHPUnit process with whatever ran before it (see
			// the class docblock) must not reach that class's dropped schema through a
			// cached service instance, or through a static data cache no cache-clear of
			// BaseService::$Instances can reach because it is declared directly on the
			// class rather than on the instance. Resetting before the connection above was
			// ready would leave a window where the reset itself could construct a service
			// against the connection this class is replacing.
			self::ResetSchemaBoundState();
		}
		catch (\Throwable $ex)
		{
			// A setup that fails partway must not leave the *next* class attached to this
			// one's schema: PHPUnit does not reliably call tearDownAfterClass() when
			// setUpBeforeClass() itself throws, so the same cleanup tearDownAfterClass()
			// would have done runs here explicitly before the failure propagates. Guarded
			// so that a second failure in cleanup - the DROP itself failing on a connection
			// $ex may already have broken - cannot replace $ex, the failure a caller
			// actually needs to see, with a less informative one about teardown.
			try
			{
				self::TearDownSchema();
			}
			catch (\Throwable $tearDownEx)
			{
				error_log('Victual: cleanup after a failed PgsqlSchemaTestCase::setUpBeforeClass() itself failed: ' . $tearDownEx->getMessage());
			}

			throw $ex;
		}
	}

	public static function tearDownAfterClass(): void
	{
		self::TearDownSchema();
	}

	/**
	 * Drops this class's database, if it got far enough to have one, and detaches
	 * DatabaseService from it - unconditionally, via finally, so a database that fails to
	 * drop still does not leave a stale connection behind for the next class's
	 * setUpBeforeClass() to find. Shared by tearDownAfterClass() and setUpBeforeClass()'s
	 * own catch block, which needs exactly the same cleanup a normal teardown does.
	 */
	private static function TearDownSchema(): void
	{
		try
		{
			if (self::$DatabaseName !== null)
			{
				SuiteConnection::DropDatabase(self::$DatabaseName);
			}
		}
		finally
		{
			(new ReflectionProperty(DatabaseService::class, 'DbConnectionRaw'))->setValue(null, null);
			(new ReflectionProperty(DatabaseService::class, 'DbConnection'))->setValue(null, null);

			self::$Connection = null;
			self::$MigratorConnection = null;
			self::$DatabaseName = null;
			self::UseDatabase(self::$PhaseDatabase);
		}
	}

	/**
	 * Clears every process-global cache that holds state bound to a schema or connection,
	 * so a new test class does not inherit anything left over from whichever class ran
	 * before it in this PHPUnit process (see the class docblock). Issue #533.
	 *
	 * Every entry recreates rather than repoints: BaseService::ResetInstancesForTest()
	 * drops cached service instances from the array entirely, so the next GetInstance()
	 * call constructs a fresh one against the connection just installed above, rather than
	 * some caller reaching into an existing instance's own fields - its other instance
	 * state may also belong to the old schema, and reaching in field-by-field for every
	 * field that might matter is the workaround this method centralizes away from (see the
	 * history of tests/Pgsql/ComposedOperationAtomicityTest.php's own setUpBeforeClass()).
	 *
	 * Three of these are not BaseService subclasses, so clearing $Instances above cannot
	 * reach them either: BaseApiController is a controller, DatabaseService is what the
	 * instances above are themselves constructed from, and FileStorage is an unrelated
	 * static singleton one class outside the BaseService hierarchy with the same shape of
	 * hazard (see FileStorage::ResetInstanceForTest()).
	 *
	 * Protected rather than private: MigrationRunnerAtomicityTest overrides
	 * setUpBeforeClass() entirely (it builds its own disposable schemas per test method
	 * rather than one migrated schema per class - see that class's docblock) and so never
	 * calls this method's caller. It calls this directly, itself, once its own connection
	 * is installed.
	 */
	protected static function ResetSchemaBoundState(): void
	{
		BaseService::ResetInstancesForTest();

		// Static caches declared directly on a BaseService subclass rather than on the
		// instance BaseService::$Instances caches - clearing that array does not touch
		// these; a freshly constructed instance would still read the stale array. Named
		// ResetCachesForTest() rather than ResetInstancesForTest() precisely so a call
		// through one of these class names cannot be misread as also clearing
		// BaseService::$Instances - it does not, and the call above already did.
		LocalizationService::ResetInstancesForTest();
		UsersService::ResetCachesForTest();
		FieldPolicy::ResetCachesForTest();
		DatabaseMigrationService::ResetCachesForTest();

		// Outside the BaseService hierarchy entirely.
		User::ResetCredentialCeilingForTest();
		BaseApiController::ResetColumnTypeCacheForTest();
		FileStorage::ResetInstanceForTest();

		// The dirty-data flag, the before-outermost-commit listeners, and the cached
		// dialect (whose PostgresDialect implementation holds its own pending-change flag
		// as instance state, only cleared by recreating the dialect object that owns it).
		DatabaseService::ResetForTest();
	}

	/** Names the database for this process and for any it starts, whether that one is given getenv()'s values or $_SERVER's. */
	private static function UseDatabase(string $name): void
	{
		putenv('PHPUNIT_DB_NAME=' . $name);
		$_SERVER['PHPUNIT_DB_NAME'] = $_ENV['PHPUNIT_DB_NAME'] = $name;
	}

	/** The schema the application's tables are in, for a query of the catalog or a helper that sets search_path. */
	protected static function Schema(): string
	{
		return 'public';
	}

	/** The connection the application uses in this process, as the application's login. */
	protected static function Pdo(): PDO
	{
		return self::$Connection;
	}

	/** This class's database as the role that owns its tables, for changing the schema and nothing else. */
	protected static function MigratorPdo(): PDO
	{
		return self::$MigratorConnection ??= SuiteConnection::AsMigrator();
	}

	/**
	 * Runs bin/victual-migrate's own call as the migrating role, and then gives the services their
	 * connection back, for a class that is otherwise about the application.
	 */
	protected static function MigrateAsMigrator(): void
	{
		$raw = new ReflectionProperty(DatabaseService::class, 'DbConnectionRaw');
		$wrapped = new ReflectionProperty(DatabaseService::class, 'DbConnection');
		$application = $raw->getValue();

		try
		{
			$raw->setValue(null, self::MigratorPdo());
			$wrapped->setValue(null, null);
			DatabaseMigrationService::GetInstance()->MigrateDatabase();
		}
		finally
		{
			$raw->setValue(null, $application);
			$wrapped->setValue(null, null);
		}
	}

	/**
	 * Boots the application configuration exactly once per process - idempotent so that
	 * every test class sharing the main PHPUnit process can call it from its own
	 * setUpBeforeClass() without a "constant already defined" fatal on the second one.
	 *
	 * A scenario that needs a VICTUAL_* constant this does not set (VICTUAL_DEFAULT_ROLES,
	 * a caller identity other than 9000) runs in a fresh process instead - see
	 * tests/Pgsql/rbac-subprocess-helper.php - and defines it before calling this.
	 */
	protected static function Boot(): void
	{
		if (defined('VICTUAL_IS_EMBEDDED_INSTALL'))
		{
			return;
		}

		define('VICTUAL_DATAPATH', getenv('VICTUAL_DATAPATH'));
		define('VICTUAL_IS_EMBEDDED_INSTALL', false);
		define('VICTUAL_LOCALE', 'en');
		define('VICTUAL_AUTHENTICATED', true);

		if (!defined('VICTUAL_USER_ID'))
		{
			define('VICTUAL_USER_ID', 9000);
		}

		define('VICTUAL_USER_USERNAME', 'phpunit-caller');

		if (!defined('VICTUAL_USER_PICTURE_FILE_NAME'))
		{
			define('VICTUAL_USER_PICTURE_FILE_NAME', null);
		}

		require_once VICTUAL_DATAPATH . '/config.php';
		require_once VICTUAL_ROOT_PATH . '/config-dist.php';
	}
}
