<?php

namespace Victual\Services\Database;

use LogicException;
use PDO;
use RuntimeException;
use Victual\Services\Database\Schema\RoleNames;

/**
 * ADR-0071. Use a direct or session-pooled connection. Publication holds a session
 * lock across a read transaction, the broker send and a bookkeeping transaction.
 * Neither the PDO nor a statement may escape and keep a failed backend alive.
 */
final class PublisherSession
{
	private ?PDO $Connection = null;
	private readonly PostgresDialect $Dialect;

	// A second reference to a failed PDO would delay closing the backend.
	private function __clone()
	{
	}

	public function __construct(
		private readonly RoleNames $Roles,
		private readonly string $Host,
		private readonly int $Port,
		private readonly string $Database,
		#[\SensitiveParameter] private readonly string $Password,
		private readonly string $SslMode
	)
	{
		$this->Dialect = new PostgresDialect();
	}

	public static function FromConfiguration(): self
	{
		return new self(RoleNames::FromConfiguration(), VICTUAL_MQTT_DB_HOST, VICTUAL_MQTT_DB_PORT,
			VICTUAL_DB_NAME, VICTUAL_MQTT_DB_PASSWORD, VICTUAL_DB_SSLMODE);
	}

	/** A failed check disables publication, but must never take the web application out of service. */
	public static function CheckReadiness(): void
	{
		try
		{
			self::FromConfiguration()->Connect(true);
		}
		catch (\Throwable $error)
		{
			// Only our own refusals carry safe text. Never log configuration values or driver details.
			$reason = $error::class === RuntimeException::class ? $error->getMessage() : 'invalid publisher configuration';
			error_log('Victual MQTT publisher readiness failed: ' . $reason);
		}
	}

	private function Connect(bool $request): PDO
	{
		if ($this->Host === '' || $this->Port < 1 || $this->Port > 65535 || $this->Password === '')
		{
			throw new RuntimeException('Missing or invalid MQTT publisher database settings');
		}

		$login = $this->Roles->Get('mqtt_publisher');
		$dsn = "pgsql:host={$this->Host};port={$this->Port};dbname={$this->Database}";
		if ($this->SslMode !== '')
		{
			$dsn .= ';sslmode=' . $this->SslMode;
		}

		try
		{
			$pdo = new PDO\Pgsql($dsn, $login, $this->Password, [
				PDO::ATTR_ORACLE_NULLS => PDO::NULL_EMPTY_STRING,
				PDO::ATTR_TIMEOUT => 3
			]);
			$identity = $pdo->query('SELECT session_user, current_user, pg_catalog.current_database() AS db')->fetch(PDO::FETCH_ASSOC);
			if ($identity['session_user'] !== $login || $identity['current_user'] !== $login)
			{
				throw new RuntimeException('Unexpected MQTT publisher database login');
			}
			$pdo->exec("SET search_path = pg_catalog, public, pg_temp;
				SET SESSION CHARACTERISTICS AS TRANSACTION ISOLATION LEVEL READ COMMITTED");
			$this->Dialect->ConfigureSession($pdo);

			// Validate the actual login on every connection, even on an APCu hit.
			$key = 'victual.publisher.' . hash('sha256', serialize([$dsn, $identity, $this->Roles->All()]));
			$this->Validate($pdo, $request, $key);
			return $pdo;
		}
		catch (\PDOException)
		{
			// Do not expose libpq diagnostics or chain a credential-bearing exception.
			throw new RuntimeException('Could not open or verify the MQTT publisher database session');
		}
	}

	private function Validate(PDO $pdo, bool $request, string $key): void
	{
		if (!$request || !function_exists('apcu_enabled') || !apcu_enabled())
		{
			PublisherPrivileges::Check($pdo, $this->Roles);
			return;
		}

		// APCu can use the request start time for TTLs. Bound the lifetime from
		// the start of the check even if a worker has served a long request.
		$now = hrtime(true);
		$cached = apcu_fetch($key);
		if (is_array($cached) && $cached['until'] > $now)
		{
			if (!$cached['allowed'])
			{
				throw new RuntimeException('MQTT publisher privileges failed the last check');
			}
			return;
		}

		$allowed = false;
		try
		{
			PublisherPrivileges::Check($pdo, $this->Roles);
			$allowed = true;
		}
		finally
		{
			apcu_store($key, ['until' => $now + 60_000_000_000, 'allowed' => $allowed], 60);
		}
	}

	/** CLI publish and retract always run the full check. */
	public function WithPublicationLock(callable $work, bool $requestEnd = false): mixed
	{
		if ($this->Connection !== null)
		{
			throw new LogicException('The publisher session is already in use');
		}

		$pdo = $this->Connect($requestEnd);
		$key = PostgresDialect::PUBLICATION_ADVISORY_LOCK_KEY;
		$pid = $pdo->query("SELECT pg_backend_pid(), pg_advisory_lock($key)")->fetchColumn();
		$this->Connection = $pdo;
		try
		{
			return $work();
		}
		finally
		{
			$this->Connection = null;
			try
			{
				$released = $pdo->query("SELECT CASE WHEN pg_backend_pid() = $pid THEN pg_advisory_unlock($key) ELSE false END")->fetchColumn();
			}
			catch (\PDOException)
			{
				$released = false;
			}
			if (!$released)
			{
				throw new RuntimeException('Could not confirm release of the MQTT publication lock');
			}
		}
	}

	public function Transaction(callable $work): mixed
	{
		$pdo = $this->Connection ?? throw new LogicException('Publication requires the publisher lock');
		$this->Dialect->BeginTransaction($pdo);
		try
		{
			$result = $work();
			$pdo->commit();
			return $result;
		}
		finally
		{
			if ($pdo->inTransaction())
			{
				$pdo->rollBack();
			}
		}
	}

	public function Rows(string $sql, array $values = []): array
	{
		if (!$this->Connection?->inTransaction())
		{
			throw new LogicException('Publisher queries require a transaction');
		}

		$statement = $this->Dialect->RunBound($this->Connection, $sql, $values);
		return $statement->columnCount() === 0 ? [] : $statement->fetchAll(PDO::FETCH_ASSOC);
	}
}
