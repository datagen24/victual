<?php

namespace Victual\Services\Database\Schema;

/**
 * Whether a release fits in one transaction (ADR-0060 decision 4).
 *
 * A transaction holds every lock it takes until it ends, and all sessions of a server share one
 * lock table. Its size is max_locks_per_transaction x max_connections, both of which any role can
 * read. The estimate counts what the release's own text says it touches and is meant to come out
 * high; the runner logs what was really held next to it.
 */
class LockBudget
{
	/** Half the table is left to every other session, because the server may be shared. */
	public const MARGIN = 0.5;

	/** Locks one statement of a kind takes, at most, for what it creates. */
	private const PER_STATEMENT = [
		'/^CREATE\s+(?:UNLOGGED\s+)?TABLE\b/i' => 8,
		'/^CREATE\s+(?:UNIQUE\s+)?INDEX\b/i' => 2,
		'/^CREATE\s+(?:OR\s+REPLACE\s+)?(?:FUNCTION|VIEW|TRIGGER)\b/i' => 4,
		'/^(?:ALTER|DROP)\b/i' => 4
	];

	/** A managed object's own locks: itself, its type or table, and a view's rule. */
	private const PER_OBJECT = 4;

	/**
	 * @param array<int, string> $pending Migration number => file
	 */
	public static function Estimate(\PDO $pdo, array $pending, int $objects): int
	{
		$locks = $objects * self::PER_OBJECT;

		if ($pending !== [])
		{
			// A migration can reach every relation there is: its tables, their indexes and TOAST.
			$locks += (int)$pdo->query("SELECT count(*) + count(*) FILTER (WHERE reltoastrelid <> 0) * 2 FROM pg_class WHERE relnamespace = current_schema()::regnamespace AND relkind IN ('r', 'i', 'S', 'v')")->fetchColumn();
		}

		foreach ($pending as $file)
		{
			foreach (SqlText::Statements(SqlText::OfMigration($file)) as $statement)
			{
				$statement = ltrim(SqlText::Skeleton($statement));

				foreach (self::PER_STATEMENT as $pattern => $cost)
				{
					if (preg_match($pattern, $statement) === 1)
					{
						$locks += $cost;
						break;
					}
				}
			}
		}

		return $locks;
	}

	public static function Capacity(\PDO $pdo): int
	{
		return (int)$pdo->query('SHOW max_locks_per_transaction')->fetchColumn() * (int)$pdo->query('SHOW max_connections')->fetchColumn();
	}

	/** The locks this session holds now. */
	public static function Held(\PDO $pdo): int
	{
		return (int)$pdo->query('SELECT count(*) FROM pg_locks WHERE pid = pg_backend_pid()')->fetchColumn();
	}
}
