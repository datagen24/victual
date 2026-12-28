<?php

namespace Victual\Services\Database\Schema;

/**
 * The row that says a release is partly committed (ADR-0060 decision 4). While it is there no
 * instance serves a request, whatever the migration numbers say.
 */
class ReleaseMarker
{
	/** Migration 0322 creates the table. A batched upgrade that has not reached 0322 needs it earlier. */
	private const TABLE_SQL = <<<'SQL'
		CREATE TABLE IF NOT EXISTS schema_release (
			only_row BOOLEAN NOT NULL PRIMARY KEY DEFAULT true CHECK (only_row),
			version TEXT NOT NULL,
			revision TEXT,
			started_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
		)
		SQL;

	public static function CreateTable(\PDO $pdo, RoleNames $roles): void
	{
		if (!self::TableExists($pdo))
		{
			$pdo->exec(self::TABLE_SQL);
		}

		$pdo->exec('REVOKE ALL ON schema_release FROM ' . $roles->Quoted('app'));
		$pdo->exec('GRANT SELECT ON schema_release TO ' . $roles->Quoted('app'));
	}

	/** @return array{version: string, started_at: string}|null */
	public static function Read(\PDO $pdo): ?array
	{
		if (!self::TableExists($pdo))
		{
			return null;
		}

		return $pdo->query('SELECT version, started_at::text AS started_at FROM schema_release')->fetch(\PDO::FETCH_ASSOC) ?: null;
	}

	public static function Set(\PDO $pdo, ImageKey $image): void
	{
		$pdo->prepare('INSERT INTO schema_release (version, revision) VALUES (?, ?) ON CONFLICT (only_row) DO UPDATE SET version = EXCLUDED.version, revision = EXCLUDED.revision')
			->execute([$image->Version, $image->Revision]);
	}

	public static function Clear(\PDO $pdo): void
	{
		$pdo->exec('DELETE FROM schema_release');
	}

	private static function TableExists(\PDO $pdo): bool
	{
		return $pdo->query("SELECT to_regclass(quote_ident(current_schema()) || '.schema_release') IS NOT NULL")->fetchColumn() === true;
	}
}
