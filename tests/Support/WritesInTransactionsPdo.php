<?php

namespace Victual\Tests\Support;

/**
 * The connection the request helpers serve a request on. It refuses a write that has no transaction,
 * so every route a test calls also shows that its writes carry the request's identifier (ADR-0062
 * decision 2, issue #1158).
 *
 * The statement is looked at when it is prepared: one prepared before the transaction it runs in is
 * refused as well.
 */
final class WritesInTransactionsPdo extends \PDO
{
	/**
	 * What may be written without one: the changed time, which is no part of the data, and what
	 * DatabaseService::RunAsAuthenticationUpkeep() covers.
	 */
	private const ALLOWED = '/^\s*(
		(INSERT\s+INTO|UPDATE)\s+system_db_changed_time\b
		|UPDATE\s+"(sessions|api_keys)"\s+SET\s+"last_used"\s=\s\'[^\']*\'\s+WHERE\b
		|(INSERT\s+INTO|DELETE\s+FROM)\s+"login_attempts"
	)/xi';

	public function prepare(string $query, array $options = []): \PDOStatement|false
	{
		return parent::prepare($this->Checked($query), $options);
	}

	public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): \PDOStatement|false
	{
		return parent::query($this->Checked($query), $fetchMode, ...$fetchModeArgs);
	}

	public function exec(string $statement): int|false
	{
		return parent::exec($this->Checked($statement));
	}

	private function Checked(string $sql): string
	{
		if (!$this->inTransaction() && preg_match('/^\s*(WITH\b.*\b)?(INSERT|UPDATE|DELETE|TRUNCATE|MERGE)\b/is', $sql) === 1 && preg_match(self::ALLOWED, $sql) !== 1)
		{
			throw new \LogicException('A write outside a transaction: ' . substr($sql, 0, 200));
		}

		return $sql;
	}
}
