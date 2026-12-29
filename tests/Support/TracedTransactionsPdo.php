<?php

namespace Victual\Tests\Support;

/**
 * The request helpers' connection with a control in it: every transaction calls victual_trace() right
 * after its first statement and again right before it commits. The two lines, and their plans, are in
 * the server's log exactly when tracing and plan capture were on at that point of that transaction. So
 * they show that a credential written between them was written in a transaction that was traced.
 */
final class TracedTransactionsPdo extends WritesInTransactionsPdo
{
	private const CREDENTIAL_WRITE = '/^\s*(INSERT\s+INTO|UPDATE|DELETE\s+FROM)\s+"?(sessions|api_keys|users)\b(?!.*\blast_used\b)/i';

	/** @var bool[] For each transaction, by its number, whether it wrote a credential's table */
	public array $Transactions = [];

	/** What the control's lines and their statements hold */
	public readonly string $Marker;

	private ?int $Current = null;
	private bool $HasStarted = false;

	public function __construct(string $dsn, string $user, string $password, array $options)
	{
		parent::__construct($dsn, $user, $password, $options);
		$this->Marker = 'control-' . bin2hex(random_bytes(8));
	}

	public function beginTransaction(): bool
	{
		$this->Current = count($this->Transactions) + 1;
		$this->Transactions[$this->Current] = false;
		$this->HasStarted = false;

		return parent::beginTransaction();
	}

	public function commit(): bool
	{
		$this->Control('after');
		$this->Current = null;

		return parent::commit();
	}

	public function prepare(string $query, array $options = []): \PDOStatement|false
	{
		$this->Note($query);

		return parent::prepare($query, $options);
	}

	public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): \PDOStatement|false
	{
		$this->Note($query);

		return parent::query($query, $fetchMode, ...$fetchModeArgs);
	}

	public function exec(string $statement): int|false
	{
		$this->Note($statement);

		return parent::exec($statement);
	}

	private function Note(string $sql): void
	{
		// The first statement of a transaction is the one that switches tracing on
		if (!$this->inTransaction() || $this->Current === null || str_contains($sql, "set_config('victual.request_id'"))
		{
			return;
		}

		if (!$this->HasStarted)
		{
			$this->HasStarted = true;
			$this->Control('before');
		}

		$this->Transactions[$this->Current] = $this->Transactions[$this->Current] || preg_match(self::CREDENTIAL_WRITE, $sql) === 1;
	}

	private function Control(string $when): void
	{
		parent::exec("SELECT victual_trace('control', 'note', '\"$this->Marker {$this->Current} $when\"')");
	}
}
