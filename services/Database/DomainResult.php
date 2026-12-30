<?php

namespace Victual\Services\Database;

use PDO;
use PDOException;

/** Validates the shared result inside the transaction, using the operation's pinned registry entry. */
final class DomainResult
{
	private function __construct(private readonly string $code, private readonly string $message, private readonly int $status)
	{
	}

	public static function ForLocationDelete(PDO $database): self
	{
		// This v1 operation accepts an empty JSON object and no message substitutions.
		try
		{
			$entry = $database->query("SELECT code, message_template, http_status FROM victual_auth.error_registry
				WHERE version = 1 AND code = 'VQ002' AND error_key = 'location.has_stock' AND http_status = 400
				AND category = 'validation' AND wire_error IS NULL AND backstop_message IS NULL
				AND context_schema = '{\"type\":\"object\",\"properties\":{},\"required\":[],\"additionalProperties\":false}'::jsonb
				AND message_template ~ '[^[:space:]]' AND message_template !~ '[{}]'")->fetch(PDO::FETCH_ASSOC);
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

		return new self($entry['code'], $entry['message_template'], (int)$entry['http_status']);
	}

	/** The SELECT projects the composite fields, retaining the difference between SQL NULL and JSON null. */
	public function RequireBooleanPayload(array $rows, bool $expected): void
	{
		if (count($rows) === 1 && $rows[0]['context'] === '{}')
		{
			$row = $rows[0];
			if ($row['ok'] === true && $row['code'] === null && $row['payload'] === ($expected ? 'true' : 'false'))
			{
				return;
			}

			if ($row['ok'] === false && $row['code'] === $this->code && $row['payload'] === null)
			{
				throw new DomainRefusal($this->message, $this->status);
			}
		}

		throw new \Error('The database returned an invalid domain operation result');
	}
}
