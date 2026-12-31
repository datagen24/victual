<?php

namespace Victual\Services\Database;

use PDO;
use PDOException;

/** Validates the shared result inside the transaction, using the operation's pinned registry entry. */
final class DomainResult
{
	public const PRODUCT_NUMBER_COLUMNS = ['calories', 'min_stock_amount', 'quick_consume_amount', 'quick_open_amount', 'quick_refill_amount', 'tare_weight'];

	private function __construct(private readonly string $code, private readonly string $message, private readonly int $status, private readonly ?string $wireError, private readonly array $finiteColumns)
	{
	}

	public static function ForStockLocation(PDO $database): self
	{
		return self::ForValidation($database, 'VQ001', 'location.missing', 400, null);
	}

	public static function ForLocationDelete(PDO $database): self
	{
		return self::ForValidation($database, 'VQ002', 'location.has_stock', 400, null);
	}

	public static function ForRefillOrder(PDO $database): self
	{
		return self::ForValidation($database, 'VQ004', 'refill.order_open', 409, 'order_open');
	}

	public static function ForRefillDate(PDO $database): self
	{
		return self::ForValidation($database, 'VQ005', 'refill.date_conflict', 409, 'conflict');
	}

	public static function ForFiniteNumber(PDO $database): self
	{
		return self::ForValidation($database, 'VQ003', 'number.non_finite', 400, null, ['max_temp_c', 'min_temp_c']);
	}

	public static function ForProductNumbers(PDO $database): self
	{
		return self::ForValidation($database, 'VQ003', 'number.non_finite', 400, null, self::PRODUCT_NUMBER_COLUMNS);
	}

	public static function ForConversionFactor(PDO $database): self
	{
		return self::ForValidation($database, 'VQ954', 'conversion.range.factor', 400, null);
	}

	private static function ForValidation(PDO $database, string $code, string $key, int $status, ?string $wireError, array $finiteColumns = []): self
	{
		// Only VQ003 interpolates a column. All other supported v1 messages are fixed.
		$schema = $code === 'VQ003'
			? '{"type":"object","properties":{"column":{"type":"string"}},"required":["column"],"additionalProperties":false}'
			: '{"type":"object","properties":{},"required":[],"additionalProperties":false}';
		$template = $code === 'VQ003' ? '^[^{}]*[{]column[}][^{}]*$' : '^[^{}]*$';
		try
		{
			$statement = $database->prepare("SELECT code, message_template, http_status, wire_error FROM victual_auth.error_registry
				WHERE version = 1 AND code = ? AND error_key = ? AND http_status = ?
				AND category = 'validation' AND wire_error IS NOT DISTINCT FROM ? AND backstop_message IS NULL
				AND context_schema = ?::jsonb AND message_template ~ '[^[:space:]]' AND message_template ~ ?");
			$statement->execute([$code, $key, $status, $wireError, $schema, $template]);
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

		return new self($entry['code'], $entry['message_template'], (int)$entry['http_status'], $entry['wire_error'], $finiteColumns);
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

	/** Generic entity ids are signed PostgreSQL integers, including after an import. */
	public function RequireEntityId(array $rows): int
	{
		$payload = $this->Payload($rows);
		$id = (int)$payload;
		if ((string)$id !== $payload || $id < -2147483648 || $id > 2147483647)
		{
			throw new \Error('The database returned an invalid domain operation result');
		}
		return $id;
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
		if (count($rows) === 1)
		{
			$row = $rows[0];
			if ($row['context'] === '{}' && $row['ok'] === true && $row['code'] === null && is_string($row['payload']))
			{
				return $row['payload'];
			}

			if ($row['ok'] === false && $row['code'] === $this->code && $row['payload'] === null)
			{
				if ($this->code === 'VQ003')
				{
					$context = json_decode($row['context'] ?? '', true);
					if (is_array($context) && array_keys($context) === ['column'] && in_array($context['column'], $this->finiteColumns, true))
					{
						$column = str_replace('_', ' ', $context['column']);
						throw new DomainRefusal(str_replace('{column}', $column, $this->message), $this->status);
					}
				}
				elseif ($row['context'] === '{}')
				{
					throw new DomainRefusal($this->message, $this->status, $this->wireError);
				}
			}
		}

		throw new \Error('The database returned an invalid domain operation result');
	}
}
