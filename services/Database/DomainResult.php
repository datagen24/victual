<?php

namespace Victual\Services\Database;

use PDO;
use PDOException;

/** Validates the shared result inside the transaction, using the operation's pinned registry entry. */
final class DomainResult
{
	private function __construct(private readonly string $code, private readonly string $message, private readonly int $status, private readonly ?string $wireError)
	{
	}

	public static function ForStockLocation(PDO $database): self
	{
		return self::ForFixedRefusal($database, 'VQ001', 'location.missing', 400, null);
	}

	public static function ForLocationDelete(PDO $database): self
	{
		return self::ForFixedRefusal($database, 'VQ002', 'location.has_stock', 400, null);
	}

	public static function ForRefillOrder(PDO $database): self
	{
		return self::ForFixedRefusal($database, 'VQ004', 'refill.order_open', 409, 'order_open');
	}

	public static function ForRefillDate(PDO $database): self
	{
		return self::ForFixedRefusal($database, 'VQ005', 'refill.date_conflict', 409, 'conflict');
	}

	/** These v1 operations use an empty context and have no message substitutions. */
	private static function ForFixedRefusal(PDO $database, string $code, string $key, int $status, ?string $wireError): self
	{
		try
		{
			$statement = $database->prepare("SELECT code, message_template, http_status, wire_error FROM victual_auth.error_registry
				WHERE version = 1 AND code = ? AND error_key = ? AND http_status = ?
				AND category = 'validation' AND wire_error IS NOT DISTINCT FROM ? AND backstop_message IS NULL
				AND context_schema = '{\"type\":\"object\",\"properties\":{},\"required\":[],\"additionalProperties\":false}'::jsonb
				AND message_template ~ '[^[:space:]]' AND message_template !~ '[{}]'");
			$statement->execute([$code, $key, $status, $wireError]);
			$entry = $statement->fetch(PDO::FETCH_ASSOC);
		}
		catch (PDOException $exception)
		{
			if (!in_array($exception->errorInfo[0] ?? $exception->getCode(), ['3F000', '42P01', '42703'], true))
			{
				throw $exception;
			}
			throw new \Error('The database error registry is incompatible with this host', 0, $exception);
		}
		if ($entry === false)
		{
			throw new \Error('The database error registry is incompatible with this host');
		}

		return new self($entry['code'], $entry['message_template'], (int)$entry['http_status'], $entry['wire_error']);
	}

	public function RequireBooleanPayload(array $rows, bool $expected): void
	{
		if ($this->Payload($rows) !== ($expected ? 'true' : 'false'))
		{
			throw new \Error('The database returned an invalid domain operation result');
		}
	}

	public function RequireExistingStockRowId(array $rows, int $expected): int
	{
		if ($this->Payload($rows) !== (string)$expected)
		{
			throw new \Error('The database returned an invalid domain operation result');
		}
		return $expected;
	}

	public function RequireStockRowId(array $rows): int
	{
		$id = filter_var($this->Payload($rows), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);
		if ($id === false)
		{
			throw new \Error('The database returned an invalid domain operation result');
		}
		return $id;
	}

	/** The SELECT projects the composite fields, retaining the difference between SQL NULL and JSON null. */
	private function Payload(array $rows): string
	{
		if (count($rows) === 1 && $rows[0]['context'] === '{}')
		{
			$row = $rows[0];
			if ($row['ok'] === true && $row['code'] === null && is_string($row['payload']))
			{
				return $row['payload'];
			}

			if ($row['ok'] === false && $row['code'] === $this->code && $row['payload'] === null)
			{
				throw new DomainRefusal($this->message, $this->status, $this->wireError);
			}
		}

		throw new \Error('The database returned an invalid domain operation result');
	}
}
