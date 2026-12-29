<?php

namespace Victual\Tests\Pgsql;

use PDO;
use ReflectionProperty;
use Victual\Services\DatabaseService;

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
 * Prepared statements: pdo_pgsql prepares statements by name on the server. PgBouncer
 * supports that in transaction mode from 1.21 with `max_prepared_statements` above zero,
 * which this configuration sets; older versions are refused below rather than tested.
 *
 * The schema: the harness puts each class in its own schema with a session-level
 * search_path, which a transaction-mode pooler does not carry between server connections.
 * So this class sets it on the phase's database instead (ALTER DATABASE ... SET), which every
 * server connection PgBouncer opens picks up, and resets it afterwards. The phase's database
 * is its own, so nothing else reads that setting.
 *
 * The pgbouncer binary is not a dependency of the suite. Without it the cases skip with a
 * reason; VICTUAL_REQUIRE_PGBOUNCER=1, which CI sets, turns that into a failure.
 */
class UserSettingContextPgBouncerTest extends UserSettingContextTest
{
	private const MINIMUM_PGBOUNCER = '1.21';

	/** @var resource|null */
	private static $Process = null;
	private static string $Directory = '';
	private static int $Port = 0;

	public static function setUpBeforeClass(): void
	{
		$reason = self::unavailableReason();
		if ($reason !== null)
		{
			if (getenv('VICTUAL_REQUIRE_PGBOUNCER') === '1')
			{
				self::fail("VICTUAL_REQUIRE_PGBOUNCER is set, but $reason");
			}

			self::markTestSkipped($reason);
		}

		parent::setUpBeforeClass();

		try
		{
			self::Pdo()->exec('ALTER DATABASE ' . self::quotedDatabase() . ' SET search_path TO ' . self::Schema() . ', public');
			self::startPgBouncer();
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
		if (self::$Process !== null)
		{
			(new ReflectionProperty(DatabaseService::class, 'DbConnectionRaw'))->setValue(null, null);
			(new ReflectionProperty(DatabaseService::class, 'DbConnection'))->setValue(null, null);
			self::ResetSchemaBoundState();
			gc_collect_cycles();
		}

		self::stopPgBouncer();

		if (self::Schema() !== '')
		{
			self::Pdo()->exec('ALTER DATABASE ' . self::quotedDatabase() . ' RESET search_path');
		}

		parent::tearDownAfterClass();
	}

	private static function unavailableReason(): ?string
	{
		$binary = trim((string)shell_exec('command -v pgbouncer 2>/dev/null'));
		if ($binary === '')
		{
			return 'the pgbouncer binary is not on PATH';
		}

		if (!preg_match('/(\d+\.\d+(?:\.\d+)?)/', (string)shell_exec('pgbouncer --version 2>&1'), $matches))
		{
			return 'pgbouncer --version printed no version';
		}

		if (version_compare($matches[1], self::MINIMUM_PGBOUNCER, '<'))
		{
			return "pgbouncer {$matches[1]} is older than " . self::MINIMUM_PGBOUNCER . ', the first with prepared statement support in transaction mode';
		}

		return null;
	}

	private static function quotedDatabase(): string
	{
		return '"' . str_replace('"', '""', (string)getenv('PHPUNIT_DB_NAME')) . '"';
	}

	private static function startPgBouncer(): void
	{
		$probe = stream_socket_server('tcp://127.0.0.1:0');
		self::$Port = (int)substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
		fclose($probe);

		self::$Directory = sys_get_temp_dir() . '/victual-pgbouncer-' . bin2hex(random_bytes(6));
		mkdir(self::$Directory, 0755);

		$quote = fn(string $value) => '"' . str_replace('"', '""', $value) . '"';
		file_put_contents(self::$Directory . '/userlist.txt', $quote((string)getenv('PGUSER')) . ' ' . $quote((string)getenv('PGPASSWORD')) . "\n");
		file_put_contents(self::$Directory . '/pgbouncer.ini', implode("\n", [
			'[databases]',
			'* = host=' . getenv('PGHOST') . ' port=' . getenv('PGPORT'),
			'[pgbouncer]',
			'listen_addr = 127.0.0.1',
			'listen_port = ' . self::$Port,
			'unix_socket_dir =',
			'auth_type = trust',
			'auth_file = ' . self::$Directory . '/userlist.txt',
			'pool_mode = transaction',
			'default_pool_size = 1',
			'min_pool_size = 0',
			'reserve_pool_size = 0',
			'max_client_conn = 20',
			'max_prepared_statements = 200',
			// options: the suite exports PGOPTIONS, which PgBouncer would otherwise refuse.
			'ignore_startup_parameters = extra_float_digits,options',
			'',
		]));
		chmod(self::$Directory . '/userlist.txt', 0644);
		chmod(self::$Directory . '/pgbouncer.ini', 0644);

		// PgBouncer refuses to run as root; the dev container runs the suite as root.
		$command = ['pgbouncer'];
		if (function_exists('posix_geteuid') && posix_geteuid() === 0)
		{
			$command = array_merge($command, ['-u', 'nobody']);
		}
		$command[] = self::$Directory . '/pgbouncer.ini';

		self::$Process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['file', self::$Directory . '/pgbouncer.log', 'a'], 2 => ['file', self::$Directory . '/pgbouncer.log', 'a']], $pipes);
		if (!is_resource(self::$Process))
		{
			self::fail('could not start pgbouncer');
		}

		$deadline = microtime(true) + 10;
		while (true)
		{
			try
			{
				self::pooledConnection()->query('SELECT 1');
				return;
			}
			catch (\PDOException $ex)
			{
				if (microtime(true) > $deadline || !proc_get_status(self::$Process)['running'])
				{
					self::fail('pgbouncer did not accept connections: ' . $ex->getMessage() . "\n" . @file_get_contents(self::$Directory . '/pgbouncer.log'));
				}

				usleep(100000);
			}
		}
	}

	private static function stopPgBouncer(): void
	{
		if (is_resource(self::$Process))
		{
			// SIGQUIT is PgBouncer's immediate shutdown. From 1.23, SIGTERM waits for every
			// client to disconnect, and proc_close() would wait with it.
			proc_terminate(self::$Process, 3);
			proc_close(self::$Process);
		}
		self::$Process = null;

		if (self::$Directory !== '' && is_dir(self::$Directory))
		{
			array_map('unlink', glob(self::$Directory . '/*') ?: []);
			rmdir(self::$Directory);
		}
		self::$Directory = '';
	}

	/**
	 * A new client connection to PgBouncer, set up as the application sets up its own.
	 */
	private static function pooledConnection(): PDO
	{
		$dsn = 'pgsql:host=127.0.0.1;port=' . self::$Port . ';dbname=' . getenv('PHPUNIT_DB_NAME');
		$pdo = new \PDO\Pgsql($dsn, getenv('PGUSER'), getenv('PGPASSWORD'));
		$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$pdo->setAttribute(PDO::ATTR_ORACLE_NULLS, PDO::NULL_EMPTY_STRING);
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
