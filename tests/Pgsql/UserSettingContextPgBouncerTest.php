<?php

namespace Victual\Tests\Pgsql;

use PDO;
use ReflectionProperty;
use Victual\Services\DatabaseService;
use Victual\Tests\Support\PgBouncer;

/**
 * UserSettingContextTest's questions asked through a transaction-mode PgBouncer, plus the
 * one a single direct connection cannot ask: what a different client is handed when it
 * gets the same server connection (issue #1183, ADR-0059 decision 8).
 *
 * The test starts its own PgBouncer, in front of the phase's database, with
 * `pool_mode = transaction` and `default_pool_size = 1`. Every client therefore runs on
 * the same server process, and the cases assert that with pg_backend_pid(). DatabaseService
 * is handed a PgBouncer connection, so every inherited case runs through the pooler too.
 *
 * Tests\Support\PgBouncer says when the class skips instead.
 */
class UserSettingContextPgBouncerTest extends UserSettingContextTest
{
	private static ?PgBouncer $Pooler = null;

	public static function setUpBeforeClass(): void
	{
		PgBouncer::RequireOrSkip();
		parent::setUpBeforeClass();

		try
		{
			self::$Pooler = new PgBouncer(1);
			self::install(self::pooledConnection());
		}
		catch (\Throwable $ex)
		{
			self::stopPgBouncer();
			throw $ex;
		}
	}

	public static function tearDownAfterClass(): void
	{
		// Release the pooled client DatabaseService and the cached services hold before
		// stopping PgBouncer, so nothing is left connected to it.
		if (self::$Pooler !== null)
		{
			(new ReflectionProperty(DatabaseService::class, 'DbConnectionRaw'))->setValue(null, null);
			(new ReflectionProperty(DatabaseService::class, 'DbConnection'))->setValue(null, null);
			self::ResetSchemaBoundState();
			gc_collect_cycles();
		}

		self::stopPgBouncer();

		parent::tearDownAfterClass();
	}

	private static function stopPgBouncer(): void
	{
		self::$Pooler?->Stop();
		self::$Pooler = null;
	}

	/**
	 * A new client connection to PgBouncer, set up as the application sets up its own.
	 */
	private static function pooledConnection(): PDO
	{
		$pdo = self::$Pooler->Connect((string)getenv('PHPUNIT_DB_NAME'));
		DatabaseService::GetInstance()->GetDialect()->OnConnected($pdo);

		return $pdo;
	}

	/**
	 * Makes $pdo DatabaseService's connection and starts a new request on it: everything
	 * DatabaseService keeps per request is reset, as a new PHP request would find it.
	 */
	private static function install(PDO $pdo): void
	{
		(new ReflectionProperty(DatabaseService::class, 'DbConnectionRaw'))->setValue(null, $pdo);
		(new ReflectionProperty(DatabaseService::class, 'DbConnection'))->setValue(null, null);
		self::ResetSchemaBoundState();
	}

	/**
	 * One request: $client is the connection PgBouncer sees, $userId what authentication
	 * established, if anything.
	 *
	 * @return array{0: array, 1: int} What the read paths resolved, and the server process
	 */
	private static function request(PDO $client, ?int $userId): array
	{
		self::install($client);
		DatabaseService::GetInstance()->SetCurrentUserId($userId);

		return [self::observe(), (int)$client->query('SELECT pg_backend_pid()')->fetchColumn()];
	}

	public function testClientsSharingOneServerConnectionEachReadTheirOwnSettings(): void
	{
		$first = self::pooledConnection();
		$second = self::pooledConnection();
		$backends = [];

		foreach ([[$first, self::USER_A], [$second, self::USER_B], [$first, self::USER_B], [$second, self::USER_A], [$first, 1]] as $i => [$client, $userId])
		{
			[$observed, $backends[]] = self::request($client, $userId);
			$this->assertSame(self::expected($userId), $observed, "request $i, acting as user $userId");
		}

		$this->assertCount(1, array_unique($backends), 'the requests did not share one server connection, so this case proves nothing about reuse');
	}

	public function testAClientWithNoAssignmentDoesNotInheritAnotherClientsUser(): void
	{
		$first = self::pooledConnection();
		$second = self::pooledConnection();

		[$observed, $firstBackend] = self::request($first, self::USER_A);
		$this->assertSame(self::expected(self::USER_A), $observed);

		// The second client never authenticates.
		[$observed, $secondBackend] = self::request($second, null);
		$this->assertSame($firstBackend, $secondBackend, 'the clients did not share a server connection');
		$this->assertSame(self::expected(1), $observed, "a client with no acting user resolved the previous client's user");
		$this->assertContains($second->query("SELECT current_setting('victual.user_id', true)")->fetchColumn(), [null, ''], 'the server connection still carries a user');
	}

	public function testASessionSettingWouldCrossClientsThroughThisPooler(): void
	{
		// The control. What the code did before #1183 - set_config(..., false) - does reach
		// another client through this configuration, so the cases above would have caught it.
		$first = self::pooledConnection();
		$second = self::pooledConnection();

		$first->query("SELECT set_config('victual.user_id', '" . self::USER_A . "', false)");

		try
		{
			$this->assertSame($first->query('SELECT pg_backend_pid()')->fetchColumn(), $second->query('SELECT pg_backend_pid()')->fetchColumn());
			$this->assertSame('10', $second->query("SELECT victual_user_setting('stock_due_soon_days')")->fetchColumn(), 'a session setting did not cross clients, so this configuration cannot show a leak');
		}
		finally
		{
			$first->query("SELECT set_config('victual.user_id', '', false)");
		}
	}
}
