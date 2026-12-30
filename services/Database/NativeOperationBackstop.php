<?php

namespace Victual\Services\Database;

use PDO;
use PDOException;
use Victual\Helpers\RequestIdentifier;
use Victual\Helpers\StderrLogger;

/** A fixed registry backstop, read before its operation can abort the transaction. */
final class NativeOperationBackstop
{
	private const REGISTRY_VERSION = 1;
	private readonly array $entry;

	public static function ForObjectDelete(PDO $database): self
	{
		return new self($database, 'object.delete', '23503', 'VQ006', 'object.referenced', null);
	}

	public static function ForConsumptionLink(PDO $database): self
	{
		return new self($database, 'consumption.event.link', '23505', 'VQ007', 'consumption.invalid_link', 'invalid_link');
	}

	private function __construct(PDO $database, private readonly string $operation, private readonly string $sqlstate,
		string $code, string $key, ?string $wireError)
	{
		try
		{
			$statement = $database->prepare("SELECT e.code, e.http_status, e.wire_error, e.backstop_message
				FROM victual_auth.native_error_registry n
				JOIN victual_auth.error_registry e USING (version, code)
				WHERE n.version = ? AND n.operation = ? AND n.sqlstate = ? AND e.code = ? AND e.error_key = ?
				AND e.category = 'integrity' AND e.wire_error IS NOT DISTINCT FROM ? AND e.backstop_message IS NOT NULL");
			$statement->execute([self::REGISTRY_VERSION, $operation, $sqlstate, $code, $key, $wireError]);
			$entry = $statement->fetch(PDO::FETCH_ASSOC);
		}
		catch (PDOException $exception)
		{
			// A host deployed before the registry migration must report a deployment failure.
			// Other SQLSTATEs retain their transaction and infrastructure handling.
			if (!in_array($exception->errorInfo[0] ?? $exception->getCode(), ['3F000', '42P01', '42703'], true))
			{
				throw $exception;
			}
			throw new \Error('The database error registry is incompatible with this host', 0, $exception);
		}

		// Versions coexist during a rolling upgrade. Only this host's rows are usable.
		if ($entry === false)
		{
			throw new \Error('The database error registry is incompatible with this host');
		}
		$this->entry = $entry;
	}

	/** @return array{status: int, message: string, error: ?string}|null */
	public function ForException(PDOException $exception): ?array
	{
		$sqlstate = $exception->errorInfo[0] ?? $exception->getCode();
		if ($sqlstate !== $this->sqlstate)
		{
			return null;
		}

		(new StderrLogger())->warning('Database integrity backstop fired', [
			'operation' => $this->operation,
			'sqlstate' => $sqlstate,
			'code' => $this->entry['code'],
		] + RequestIdentifier::LogContext());
		return ['status' => (int)$this->entry['http_status'], 'message' => $this->entry['backstop_message'], 'error' => $this->entry['wire_error']];
	}
}
