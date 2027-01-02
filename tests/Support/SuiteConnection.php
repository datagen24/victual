<?php

namespace Victual\Tests\Support;

use PDO;

/**
 * The three logins .devtools/pgsql/suite-roles.sh gives a test run, and the databases the test
 * classes run in.
 *
 * PGUSER is the application's login, so everything that reads the ordinary settings, a helper
 * process included, is the application without having to ask to be.
 */
final class SuiteConnection
{
	/** Reads and writes rows, as the serving container does. */
	public static function AsApplication(?string $database = null): PDO
	{
		return self::Connect($database, (string)getenv('PGUSER'), (string)getenv('PGPASSWORD'));
	}

	/** Owns the tables and may change them, as bin/victual-migrate does. */
	public static function AsMigrator(?string $database = null): PDO
	{
		return self::Connect($database, (string)getenv('SUITE_MIGRATE_USER'), (string)getenv('SUITE_MIGRATE_PASSWORD'));
	}

	/** The superuser, for making databases and roles and for asking the server about them. */
	public static function AsAdmin(?string $database = null): PDO
	{
		return self::Connect($database, (string)getenv('SUITE_ADMIN_USER'), (string)getenv('SUITE_ADMIN_PASSWORD'));
	}

	/** Makes a copy of the database this run migrated, and returns its name. */
	public static function CreateMigratedDatabase(): string
	{
		return self::CopyDatabase((string)getenv('SUITE_MIGRATED_DB'));
	}

	/** Makes a database that has the roles' grants and has never been migrated, and returns its name. */
	public static function CreateEmptyDatabase(): string
	{
		return self::CopyDatabase((string)getenv('SUITE_EMPTY_DB'));
	}

	private static function CopyDatabase(string $template): string
	{
		$name = 'victual_phpunit_' . bin2hex(random_bytes(8));
		$admin = self::AsAdmin('postgres');
		$admin->exec('CREATE DATABASE ' . $name . ' TEMPLATE "' . $template . '"');

		// The database's own privileges, which a copy does not have; see copy_database().
		$admin->exec('REVOKE ALL ON DATABASE ' . $name . ' FROM PUBLIC');
		$admin->exec('GRANT CONNECT ON DATABASE ' . $name . ' TO "' . getenv('PGUSER') . '", "' . getenv('SUITE_MIGRATE_USER') . '", "' . getenv('SUITE_PUBLISHER_USER') . '"');
		$admin->exec('GRANT CREATE ON DATABASE ' . $name . ' TO "' . getenv('SUITE_MIGRATE_USER') . '"');

		return $name;
	}

	public static function DropDatabase(string $name): void
	{
		self::AsAdmin('postgres')->exec('DROP DATABASE IF EXISTS ' . $name . ' WITH (FORCE)');
	}

	private static function Connect(?string $database, string $user, string $password): PDO
	{
		return new PDO('pgsql:host=' . getenv('PGHOST') . ';port=' . getenv('PGPORT') . ';dbname=' . ($database ?? getenv('PHPUNIT_DB_NAME')),
			$user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
	}
}
