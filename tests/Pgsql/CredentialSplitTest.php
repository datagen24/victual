<?php

namespace Victual\Tests\Pgsql;

use PDO;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\TestCase;
use Victual\Tests\Support\ProvisionedDatabase;

/**
 * Plan 20 verification 8 (issue #133): deploy/postgres/roles.sql really does split the
 * database credential in two, and the application still works on the restricted half.
 *
 * This is the database half of that check - the pod half is the boot test in the nix
 * workflow, which needs the images - and it exists because the first attempt at the
 * restricted role found something reading could not: PostgresDialect::OnConnected() ran
 * CREATE TABLE IF NOT EXISTS on every connection, PostgreSQL checks CREATE on the schema
 * before it checks whether the table is already there, and so a role with no DDL rights
 * could not connect at all. Nothing in the suite noticed because every phase connects as a
 * superuser.
 *
 * It does not extend PgsqlSchemaTestCase. That class puts each test into a schema of its
 * own inside one shared database, and the script under test grants on the `public` schema
 * of a database it is pointed at - so this class makes a database of its own, runs the
 * real script with psql, and drives bin/victual-migrate and a probe as the two roles in
 * subprocesses, which is also the only way to be a second role (the connection settings
 * are constants, defined once per process).
 */
class CredentialSplitTest extends TestCase
{
	private static ProvisionedDatabase $database;

	/**
	 * Creates a throwaway database with roles of its own, and runs deploy/postgres/roles.sql a second time to check it is repeatable.
	 */
	public static function setUpBeforeClass(): void
	{
		self::$database = new ProvisionedDatabase();
		self::$database->Provision();
	}

	public static function tearDownAfterClass(): void
	{
		self::$database->Drop();
	}

	/**
	 * The app role fails to run bin/victual-migrate on an unmigrated database, the migrate role succeeds, and a second run by the migrate role also succeeds.
	 */
	public function testTheMigrateRoleCanMigrateAnEmptyDatabaseAndTheAppRoleCannot(): void
	{
		// The role that cannot migrate first, against a database nobody has migrated. If it
		// could, "the credential split is real" would be false in the way that matters: the
		// serving container's role is the one an attacker in php-fpm gets.
		[$appExit, $appOutput] = self::$database->Run([VICTUAL_ROOT_PATH . '/bin/victual-migrate', '--quiet'], 'app');
		$this->assertNotSame(0, $appExit, "the app role migrated a database:\n" . $appOutput);

		[$migrateExit, $migrateOutput] = self::$database->Migrate('--quiet');
		$this->assertSame(0, $migrateExit, "the migrate role could not migrate:\n" . $migrateOutput);

		// And a second run is a no-op that still succeeds, which is what the initContainer
		// does on every pod start after the first.
		[$again, $againOutput] = self::$database->Migrate('--quiet');
		$this->assertSame(0, $again, "a second migrate run failed:\n" . $againOutput);
	}

	/**
	 * The app role can connect, read, write and use sequences, including on a table created later by the migrate role, but is refused with SQLSTATE 42501 for DDL, TRUNCATE, triggers and schemas.
	 */
	#[Depends('testTheMigrateRoleCanMigrateAnEmptyDatabaseAndTheAppRoleCannot')]
	public function testTheAppRoleConnectsAndWritesRowsButCannotChangeStructure(): void
	{
		// A table the migrate role creates after the script ran: what a later migration
		// looks like to the app role, and what ALTER DEFAULT PRIVILEGES is for.
		self::$database->AsRole('migrate')->exec('CREATE TABLE credential_split_later (id serial PRIMARY KEY, note text)');

		$report = $this->probeAsAppRole();

		$this->assertNull($report['connect_error'], 'the app role could not connect: ' . ($report['connect_error'] ?? ''));
		$this->assertSame(self::$database->Roles->Get('app'), $report['connected_as']);

		foreach (['select_view', 'insert', 'update', 'delete', 'sequence', 'sequence_setval', 'later_table_insert', 'later_table_select'] as $allowed)
		{
			$this->assertNull($report['attempts'][$allowed], "the app role was refused {$allowed}: SQLSTATE " . var_export($report['attempts'][$allowed], true));
		}

		// 42501 is insufficient_privilege. Any other code would mean the statement failed
		// for a reason unrelated to the role - a typo in this test - and would pass a plain
		// "was refused" assertion while proving nothing.
		foreach (['create_table', 'alter_table', 'drop_table', 'drop_view', 'truncate', 'create_trigger', 'create_schema'] as $refused)
		{
			$this->assertSame('42501', $report['attempts'][$refused], "{$refused} should be refused with 42501 for the app role, got " . var_export($report['attempts'][$refused], true));
		}
	}

	/**
	 * roles.sql turns JIT compilation off for both logins, as a setting of the role that a connection reset keeps.
	 */
	#[Depends('testTheMigrateRoleCanMigrateAnEmptyDatabaseAndTheAppRoleCannot')]
	public function testBothLoginsConnectWithJitCompilationOff(): void
	{
		foreach (['app', 'migrate'] as $purpose)
		{
			$pdo = self::$database->AsRole($purpose);
			$settings = $pdo->query('SELECT unnest(rolconfig) FROM pg_roles WHERE rolname = current_user')->fetchAll(PDO::FETCH_COLUMN);
			$this->assertSame(['jit=off'], $settings, "the settings of the {$purpose} role");
		}

		// The suite turns JIT off through PGOPTIONS, which would hide what the role does.
		$report = $this->probeAsAppRole(['PGOPTIONS' => '']);
		$this->assertNull($report['connect_error'], 'the app role could not connect: ' . ($report['connect_error'] ?? ''));
		$this->assertSame(['off from user', 'off from user'], $report['jit'], 'jit on the application\'s connection, before and after DISCARD ALL');
	}

	/**
	 * Every table in the public schema is owned by the migrate role, and the app role's probe left no structure or rows behind.
	 */
	#[Depends('testTheAppRoleConnectsAndWritesRowsButCannotChangeStructure')]
	public function testNothingWasLeftBehindByTheRestrictedRoleAndTheMigrateRoleStillOwnsTheSchema(): void
	{
		// pg_tables is per-database, so this has to ask through a connection to the throwaway
		// one; the admin connection is to the suite's shared database.
		$pdo = self::$database->AsAdmin();
		$owners = $pdo->query("SELECT DISTINCT tableowner FROM pg_tables WHERE schemaname = 'public'")->fetchAll(PDO::FETCH_COLUMN);
		$this->assertSame([self::$database->Roles->Get('migrate')], $owners, 'every table in the schema should belong to the migrate role');

		$leftovers = $pdo->query("SELECT relname FROM pg_class WHERE relname LIKE 'credential_split_probe%'")->fetchAll(PDO::FETCH_COLUMN);
		$this->assertSame([], $leftovers, 'a structural change by the app role took effect');

		$this->assertSame(
			0,
			(int)$pdo->query("SELECT count(*) FROM locations WHERE name LIKE 'credential-split-probe%'")->fetchColumn(),
			'the probe left rows behind'
		);
	}

	/**
	 * Runs credential-split-helper.php as the app role and returns its decoded JSON report of connection and statement attempts.
	 *
	 * @param array<string, string> $environment Variables to set for the process
	 */
	private function probeAsAppRole(array $environment = []): array
	{
		[$exit, $output] = self::$database->Run([__DIR__ . '/credential-split-helper.php'], 'app', $environment);
		$this->assertSame(0, $exit, "the probe process failed:\n" . $output);

		$decoded = json_decode($output, true);
		$this->assertIsArray($decoded, "the probe printed something other than JSON:\n" . $output);

		return $decoded;
	}
}
