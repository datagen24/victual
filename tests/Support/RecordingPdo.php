<?php

namespace Victual\Tests\Support;

/** A connection that writes down what is sent over it, in order. */
class RecordingPdo extends \PDO
{
	/** @var string[] */
	public array $Statements = [];

	public function beginTransaction(): bool
	{
		$this->Statements[] = 'BEGIN';

		return parent::beginTransaction();
	}

	public function prepare(string $query, array $options = []): \PDOStatement|false
	{
		$this->Statements[] = $query;

		return parent::prepare($query, $options);
	}

	public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): \PDOStatement|false
	{
		$this->Statements[] = $query;

		return parent::query($query, $fetchMode, ...$fetchModeArgs);
	}

	public function exec(string $statement): int|false
	{
		$this->Statements[] = $statement;

		return parent::exec($statement);
	}
}
