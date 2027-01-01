<?php

namespace Victual\Services\Database;

use PDO;
use PDOException;
use Victual\Helpers\RequestIdentifier;
use Victual\Helpers\StderrLogger;

/** Validates the shared result inside the transaction, using the operation's pinned registry entries. */
final class DomainResult
{
	public const PRODUCT_NUMBER_COLUMNS = ['calories', 'min_stock_amount', 'quick_consume_amount', 'quick_open_amount', 'quick_refill_amount', 'tare_weight'];

	private const CONVERSION_FACTOR_ERROR = ['VQ954' => 'conversion.range.factor'];
	private const CONVERSION_CHAIN_ERRORS = [
		'VQ952' => 'conversion.range.units',
		'VQ953' => 'conversion.range.product_units',
		'VQ955' => 'conversion.range.chain',
	];

	private function __construct(private readonly array $entries, private readonly int $status, private readonly ?string $wireError, private readonly array $finiteColumns, private readonly ?string $backstopOperation)
	{
	}

	public static function ForStockLocation(PDO $database): self
	{
		return self::ForValidation($database, ['VQ001' => 'location.missing'], 400, null);
	}

	public static function ForLocationDelete(PDO $database): self
	{
		return self::ForValidation($database, ['VQ002' => 'location.has_stock'], 400, null);
	}

	public static function ForRefillOrder(PDO $database): self
	{
		return self::ForValidation($database, ['VQ004' => 'refill.order_open'], 409, 'order_open');
	}

	public static function ForRefillDate(PDO $database): self
	{
		return self::ForValidation($database, ['VQ005' => 'refill.date_conflict'], 409, 'conflict');
	}

	public static function ForFiniteNumber(PDO $database): self
	{
		return self::ForValidation($database, ['VQ003' => 'number.non_finite'], 400, null, ['max_temp_c', 'min_temp_c']);
	}

	public static function ForProductNumbers(PDO $database): self
	{
		return self::ForValidation($database, ['VQ003' => 'number.non_finite'], 400, null, self::PRODUCT_NUMBER_COLUMNS);
	}

	public static function ForConversionCreate(PDO $database): self
	{
		return self::ForValidation($database, self::CONVERSION_FACTOR_ERROR + self::CONVERSION_CHAIN_ERRORS, 400, null,
			backstopOperation: 'quantity_unit_conversion.create');
	}

	public static function ForConversionUpdate(PDO $database): self
	{
		return self::ForValidation($database, self::CONVERSION_FACTOR_ERROR + self::CONVERSION_CHAIN_ERRORS, 400, null,
			backstopOperation: 'quantity_unit_conversion.update');
	}

	public static function ForBarcodeConversion(PDO $database): self
	{
		return self::ForValidation($database, self::CONVERSION_FACTOR_ERROR + self::CONVERSION_CHAIN_ERRORS, 400, null,
			backstopOperation: 'barcode_lookup.conversion');
	}

	public static function ForConversionDelete(PDO $database): self
	{
		return self::ForValidation($database, self::CONVERSION_CHAIN_ERRORS, 400, null,
			backstopOperation: 'quantity_unit_conversion.delete');
	}

	private static function ContextFields(string $code): array
	{
		return match ($code) {
			'VQ003' => ['column' => 'string'],
			'VQ952' => ['from_unit' => 'string', 'to_unit' => 'string'],
			'VQ953' => ['from_unit' => 'string', 'to_unit' => 'string', 'product_id' => 'integer'],
			default => [],
		};
	}

	private static function HasSubstitutions(string $template, array $fields): bool
	{
		foreach (array_keys($fields) as $field)
		{
			if (substr_count($template, '{' . $field . '}') !== 1)
			{
				return false;
			}
		}
		return substr_count($template, '{') === count($fields) && substr_count($template, '}') === count($fields);
	}

	private static function ForValidation(PDO $database, array $keys, int $status, ?string $wireError, array $finiteColumns = [], ?string $backstopOperation = null): self
	{
		$conditions = [];
		$parameters = [$status, $wireError];
		foreach ($keys as $code => $key)
		{
			$fields = self::ContextFields($code);
			$schema = [
				'type' => 'object',
				'properties' => (object)array_map(static fn ($type) => ['type' => $type], $fields),
				'required' => array_keys($fields),
				'additionalProperties' => false,
			];
			$conditions[] = '(code = ? AND error_key = ? AND context_schema = ?::jsonb)';
			array_push($parameters, $code, $key, json_encode($schema, JSON_THROW_ON_ERROR));
		}

		try
		{
			$statement = $database->prepare("SELECT code, message_template, backstop_message FROM victual_auth.error_registry
				WHERE version = 1 AND category = 'validation' AND http_status = ? AND wire_error IS NOT DISTINCT FROM ?
				AND message_template ~ '[^[:space:]]'
				AND CASE WHEN code = 'VQ952' THEN backstop_message ~ '[^[:space:]]' AND backstop_message !~ '[{}]'
					ELSE backstop_message IS NULL END
				AND (" . implode(' OR ', $conditions) . ')');
			$statement->execute($parameters);
			$entries = $statement->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
		}
		catch (PDOException $exception)
		{
			if (!in_array($exception->errorInfo[0] ?? $exception->getCode(), ['3F000', '42P01', '42703'], true))
			{
				throw $exception;
			}
			throw new \Error('The database error registry is incompatible with this host', 0, $exception);
		}
		foreach ($keys as $code => $key)
		{
			if (!isset($entries[$code]) || !self::HasSubstitutions($entries[$code]['message_template'], self::ContextFields($code)))
			{
				throw new \Error('The database error registry is incompatible with this host');
			}
		}

		return new self($entries, $status, $wireError, $finiteColumns, $backstopOperation);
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

	/** @return array{status: int, message: string, error: ?string}|null */
	public function ForException(PDOException $exception): ?array
	{
		$sqlstate = $exception->errorInfo[0] ?? $exception->getCode();
		if ($sqlstate !== 'VQ952' || $this->backstopOperation === null)
		{
			return null;
		}

		(new StderrLogger())->warning('Database integrity backstop fired', [
			'operation' => $this->backstopOperation,
			'sqlstate' => $sqlstate,
			'code' => $sqlstate,
		] + RequestIdentifier::LogContext());
		return ['status' => $this->status, 'message' => $this->entries[$sqlstate]['backstop_message'], 'error' => $this->wireError];
	}

	private function Refusal(string $code, string $json): DomainRefusal
	{
		$context = json_decode($json);
		$fields = self::ContextFields($code);
		if (!is_object($context) || count(get_object_vars($context)) !== count($fields))
		{
			throw new \Error('The database returned an invalid domain operation result');
		}

		$substitutions = [];
		foreach ($fields as $field => $type)
		{
			$value = $context->$field ?? null;
			$valid = $type === 'integer' ? is_int($value) && $value >= -2147483648 && $value <= 2147483647 : is_string($value);
			if (!$valid)
			{
				throw new \Error('The database returned an invalid domain operation result');
			}
			if ($field === 'column')
			{
				if (!in_array($value, $this->finiteColumns, true))
				{
					throw new \Error('The database returned an invalid domain operation result');
				}
				$value = str_replace('_', ' ', $value);
			}
			$substitutions['{' . $field . '}'] = (string)$value;
		}

		return new DomainRefusal(strtr($this->entries[$code]['message_template'], $substitutions), $this->status, $this->wireError);
	}

	/** The SELECT projects the composite fields, retaining the difference between SQL NULL and JSON null. */
	private function Payload(array $rows): string
	{
		$row = $rows[0] ?? null;
		if (count($rows) === 1 && is_array($row) && array_diff(['ok', 'code', 'context', 'payload'], array_keys($row)) === [])
		{
			if ($row['context'] === '{}' && $row['ok'] === true && $row['code'] === null && is_string($row['payload']))
			{
				return $row['payload'];
			}

			if ($row['ok'] === false && is_string($row['code']) && isset($this->entries[$row['code']]) && $row['payload'] === null && is_string($row['context']))
			{
				throw $this->Refusal($row['code'], $row['context']);
			}
		}

		throw new \Error('The database returned an invalid domain operation result');
	}
}
