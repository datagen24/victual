<?php

namespace Victual\Tests\Support;

use PDO;
use PHPUnit\Framework\Assert;

/**
 * A PgBouncer in transaction mode, in front of the suite's server, for tests that ask what a
 * different client is handed when it gets the same server connection (ADR-0059 decision 8).
 *
 * The binary is not a dependency of the suite. Without it a test class skips with a reason;
 * VICTUAL_REQUIRE_PGBOUNCER=1, which CI sets, turns that into a failure.
 */
final class PgBouncer
{
	/**
	 * pdo_pgsql prepares statements by name on the server. PgBouncer supports that in transaction
	 * mode from this version, with max_prepared_statements above zero.
	 */
	private const MINIMUM_VERSION = '1.21';

	/** @var resource|null */
	private $Process = null;
	private string $Directory;
	public readonly int $Port;

	/** Skips the calling class, or fails it in CI, when there is no usable pgbouncer. */
	public static function RequireOrSkip(): void
	{
		$reason = self::UnavailableReason();

		if ($reason === null)
		{
			return;
		}

		if (getenv('VICTUAL_REQUIRE_PGBOUNCER') === '1')
		{
			Assert::fail("VICTUAL_REQUIRE_PGBOUNCER is set, but $reason");
		}

		Assert::markTestSkipped($reason);
	}

	private static function UnavailableReason(): ?string
	{
		if (trim((string)shell_exec('command -v pgbouncer 2>/dev/null')) === '')
		{
			return 'the pgbouncer binary is not on PATH';
		}

		if (!preg_match('/(\d+\.\d+(?:\.\d+)?)/', (string)shell_exec('pgbouncer --version 2>&1'), $matches))
		{
			return 'pgbouncer --version printed no version';
		}

		if (version_compare($matches[1], self::MINIMUM_VERSION, '<'))
		{
			return "pgbouncer {$matches[1]} is older than " . self::MINIMUM_VERSION . ', the first with prepared statement support in transaction mode';
		}

		return null;
	}

	/** @param int $poolSize Server connections per database, which every client shares */
	public function __construct(int $poolSize)
	{
		$probe = stream_socket_server('tcp://127.0.0.1:0');
		$this->Port = (int)substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
		fclose($probe);

		$this->Directory = sys_get_temp_dir() . '/victual-pgbouncer-' . bin2hex(random_bytes(6));
		mkdir($this->Directory, 0755);

		$quote = fn (string $value) => '"' . str_replace('"', '""', $value) . '"';
		file_put_contents($this->Directory . '/userlist.txt', $quote((string)getenv('PGUSER')) . ' ' . $quote((string)getenv('PGPASSWORD')) . "\n");
		file_put_contents($this->Directory . '/pgbouncer.ini', implode("\n", [
			'[databases]',
			'* = host=' . getenv('PGHOST') . ' port=' . getenv('PGPORT'),
			'[pgbouncer]',
			'listen_addr = 127.0.0.1',
			'listen_port = ' . $this->Port,
			'unix_socket_dir =',
			'auth_type = trust',
			'auth_file = ' . $this->Directory . '/userlist.txt',
			'pool_mode = transaction',
			'default_pool_size = ' . $poolSize,
			'min_pool_size = 0',
			'reserve_pool_size = 0',
			'max_client_conn = 20',
			'max_prepared_statements = 200',
			// options: the suite exports PGOPTIONS, which PgBouncer would otherwise refuse.
			'ignore_startup_parameters = extra_float_digits,options',
			''
		]));
		chmod($this->Directory . '/userlist.txt', 0644);
		chmod($this->Directory . '/pgbouncer.ini', 0644);

		// PgBouncer refuses to run as root; the dev container runs the suite as root.
		$command = ['pgbouncer'];
		if (function_exists('posix_geteuid') && posix_geteuid() === 0)
		{
			$command = array_merge($command, ['-u', 'nobody']);
		}
		$command[] = $this->Directory . '/pgbouncer.ini';

		$log = ['file', $this->Directory . '/pgbouncer.log', 'a'];
		$this->Process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => $log, 2 => $log], $pipes) ?: null;

		if ($this->Process === null)
		{
			Assert::fail('could not start pgbouncer');
		}

		$this->WaitUntilReady();
	}

	private function WaitUntilReady(): void
	{
		$deadline = microtime(true) + 10;

		while (true)
		{
			try
			{
				$this->Connect((string)getenv('PHPUNIT_DB_NAME'))->query('SELECT 1');

				return;
			}
			catch (\PDOException $ex)
			{
				if (microtime(true) > $deadline || !proc_get_status($this->Process)['running'])
				{
					$log = @file_get_contents($this->Directory . '/pgbouncer.log');
					$this->Stop();
					Assert::fail('pgbouncer did not accept connections: ' . $ex->getMessage() . "\n" . $log);
				}

				usleep(100000);
			}
		}
	}

	/** A new client connection, as the application's login. */
	public function Connect(string $database): PDO
	{
		$pdo = new \PDO\Pgsql('pgsql:host=127.0.0.1;port=' . $this->Port . ';dbname=' . $database, (string)getenv('PGUSER'), (string)getenv('PGPASSWORD'));
		$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$pdo->setAttribute(PDO::ATTR_ORACLE_NULLS, PDO::NULL_EMPTY_STRING);

		return $pdo;
	}

	public function Stop(): void
	{
		if ($this->Process !== null)
		{
			// SIGQUIT is PgBouncer's immediate shutdown. From 1.23, SIGTERM waits for every
			// client to disconnect, and proc_close() would wait with it.
			proc_terminate($this->Process, 3);
			proc_close($this->Process);
			$this->Process = null;
		}

		if (is_dir($this->Directory))
		{
			array_map('unlink', glob($this->Directory . '/*') ?: []);
			rmdir($this->Directory);
		}
	}
}
