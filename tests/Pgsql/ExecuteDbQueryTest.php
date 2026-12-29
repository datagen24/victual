<?php

namespace Victual\Tests\Pgsql;

use Victual\Services\DatabaseService;
use Victual\Tests\Support\PgsqlSchemaTestCase;

/**
 * DatabaseService::ExecuteDbQuery() sends its statement to the server once, and still does
 * what ExecuteDbStatement() does around it.
 *
 * It used to run every statement twice: once through ExecuteDbStatement() for the logging and
 * the change tracking, and again for the rows. nextval() makes that visible, because a
 * sequence advances with each execution and a rollback does not undo it.
 */
class ExecuteDbQueryTest extends PgsqlSchemaTestCase
{
	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();

		// The application's login can neither create these nor use them without a grant.
		self::MigratorPdo()->exec('CREATE SEQUENCE execute_once_seq');
		self::MigratorPdo()->exec('CREATE TABLE execute_once (id INTEGER GENERATED ALWAYS AS IDENTITY, note TEXT NOT NULL)');
		self::MigratorPdo()->exec('GRANT USAGE, SELECT ON SEQUENCE execute_once_seq TO PUBLIC');
		self::MigratorPdo()->exec('GRANT SELECT, INSERT ON execute_once TO PUBLIC');
	}

	protected function setUp(): void
	{
		parent::setUp();

		self::MigratorPdo()->exec('ALTER SEQUENCE execute_once_seq RESTART');
		self::MigratorPdo()->exec('TRUNCATE execute_once');
		DatabaseService::ResetForTest();
	}

	protected function tearDown(): void
	{
		DatabaseService::GetInstance()->SetCurrentUserId(null);

		parent::tearDown();
	}

	/**
	 * How often the sequence was advanced since setUp().
	 */
	private static function executions(): int
	{
		return (int)self::MigratorPdo()->query('SELECT CASE WHEN is_called THEN last_value ELSE 0 END FROM execute_once_seq')->fetchColumn();
	}

	private static function changeTracked(): array
	{
		$service = DatabaseService::GetInstance();

		return [$service->HasDataChanged(), $service->GetDialect()->CapturePendingChangeState()];
	}

	public function testAQueryWithoutParametersRunsOnce(): void
	{
		$value = DatabaseService::GetInstance()->ExecuteDbQuery("SELECT nextval('execute_once_seq')")->fetchColumn();

		$this->assertSame(1, (int)$value);
		$this->assertSame(1, self::executions());
	}

	public function testAQueryWithParametersRunsOnce(): void
	{
		$row = DatabaseService::GetInstance()->ExecuteDbQuery("SELECT nextval('execute_once_seq') AS v, ?::text AS p", ['bound'])->fetch(\PDO::FETCH_ASSOC);

		$this->assertSame('bound', $row['p']);
		$this->assertSame(1, (int)$row['v']);
		$this->assertSame(1, self::executions());
	}

	public function testAQueryReadingTheActingUsersSettingsRunsOnce(): void
	{
		// With an acting user and no open transaction, WithActingUserContext() opens one
		// around the statement.
		$service = DatabaseService::GetInstance();
		$service->SetCurrentUserId(1);

		$sql = "SELECT nextval('execute_once_seq') AS v, current_setting('victual.user_id', true) AS u, victual_user_setting('stock_due_soon_days') AS s";
		$row = $service->ExecuteDbQuery($sql)->fetch(\PDO::FETCH_ASSOC);

		$this->assertSame('1', $row['u'], 'the statement did not run in the acting user\'s context');
		$this->assertSame(1, self::executions());
		$this->assertFalse($service->GetDbConnectionRaw()->inTransaction());
	}

	public function testAReadIsNotTrackedAsAChange(): void
	{
		DatabaseService::GetInstance()->ExecuteDbQuery('SELECT COUNT(*) FROM execute_once');

		$this->assertSame([false, false], self::changeTracked());
	}

	public function testAWriteReturningRowsRunsOnceAndIsTracked(): void
	{
		$note = DatabaseService::GetInstance()->ExecuteDbQuery('INSERT INTO execute_once (note) VALUES (?) RETURNING note', ['written'])->fetchColumn();

		$this->assertSame('written', $note);
		$this->assertSame(1, (int)self::Pdo()->query('SELECT COUNT(*) FROM execute_once')->fetchColumn());
		$this->assertSame([true, true], self::changeTracked());
	}

	public function testABookkeepingWriteIsNotTracked(): void
	{
		$service = DatabaseService::GetInstance();
		$service->RunAsBookkeeping(fn() => $service->ExecuteDbQuery("INSERT INTO execute_once (note) VALUES ('ledger') RETURNING id"));

		$this->assertSame([false, false], self::changeTracked());
	}

	public function testAFailingWriteThrowsAndIsNotTracked(): void
	{
		foreach ([["INSERT INTO execute_once (note) VALUES (NULL) RETURNING id", null], ['INSERT INTO execute_once (note) VALUES (?) RETURNING id', [null]]] as [$sql, $params])
		{
			try
			{
				DatabaseService::GetInstance()->ExecuteDbQuery($sql, $params);
				$this->fail('the NOT NULL violation was not raised');
			}
			catch (\PDOException $ex)
			{
				$this->assertSame('23502', $ex->getCode());
			}

			$this->assertSame([false, false], self::changeTracked());
		}
	}

	/** Which transaction each statement ran in tells whether it had one of its own (ADR-0062 decision 2). */
	public function testAWriteHasATransactionThatNamesTheRequest(): void
	{
		self::MigratorPdo()->exec("ALTER TABLE execute_once ALTER note SET DEFAULT current_setting('victual.request_id', true)");
		$service = DatabaseService::GetInstance();
		$id = \Victual\Helpers\RequestIdentifier::Current();

		$service->ExecuteDbStatement('INSERT INTO execute_once DEFAULT VALUES');
		$service->ExecuteDbQuery('INSERT INTO execute_once DEFAULT VALUES RETURNING id');
		$service->GetDbConnection()->table('execute_once')->insert(['note' => new \LessQL\Literal("current_setting('victual.request_id', true)")]);
		$service->InTransaction(fn () => $service->ExecuteDbStatement('INSERT INTO execute_once DEFAULT VALUES'));

		self::assertSame([$id, $id, $id, $id], self::MigratorPdo()->query('SELECT note FROM execute_once')->fetchAll(\PDO::FETCH_COLUMN));

		// What authentication keeps about itself has none, and a throw does not leave that switched on
		self::MigratorPdo()->exec('TRUNCATE execute_once');
		self::MigratorPdo()->exec("ALTER TABLE execute_once ALTER note SET DEFAULT coalesce(nullif(current_setting('victual.request_id', true), ''), 'none')");
		$service->RunAsAuthenticationUpkeep(fn () => $service->ExecuteDbStatement('INSERT INTO execute_once DEFAULT VALUES'));

		try
		{
			$service->RunAsAuthenticationUpkeep(fn () => throw new \DomainException());
		}
		catch (\DomainException)
		{
			$service->ExecuteDbStatement('INSERT INTO execute_once DEFAULT VALUES');
		}

		self::assertSame(['none', $id], self::MigratorPdo()->query('SELECT note FROM execute_once ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN));
	}

	public function testARefusedRowTakesTheOthersOfItsInsertWithIt(): void
	{
		$service = DatabaseService::GetInstance();

		try
		{
			$service->GetDbConnection()->table('execute_once')->insert([['note' => 'kept?'], ['note' => new \LessQL\Literal('NULL')]]);
			self::fail('the second row was accepted');
		}
		catch (\PDOException $ex)
		{
			self::assertSame('23502', $ex->getCode());
		}

		self::assertSame(0, (int)self::MigratorPdo()->query('SELECT count(*) FROM execute_once')->fetchColumn());
		self::assertFalse($service->HasDataChanged());
	}
}
