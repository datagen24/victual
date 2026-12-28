<?php

namespace Victual\Services\Database;

use Victual\Services\SessionService;

/**
 * Replaces plaintext session keys that are already in a database with their hashes.
 *
 * Migration 0321's work, applied to rows that arrived after it ran, for the reason
 * StoredApiKeyHasher gives for API keys: bin/victual-db-import migrates an empty target and
 * only then copies rows into it, so the migration finds no sessions and the copied ones land
 * as the source stored them. Every source in the supported import span (0255 to 0265)
 * predates 0321 and stores its keys in plaintext. Without this, every imported session would
 * stop working, because SessionService hashes the key it is given before the lookup, and the
 * imported table would be a set of live credentials again.
 *
 * A class of its own rather than a generalised StoredApiKeyHasher. The two share the rule
 * (SHA-256, skip a value that is already 64 hex characters) and the pattern constant, and
 * differ in everything around it: API keys exempt the calendar key type and backfill
 * key_hint, and sessions have neither. A shared method would need a parameter for each
 * difference, and a reader of either table would have to work out which branch applies.
 * Like StoredApiKeyHasher, this restates the migration's rule instead of being called by
 * it: an applied migration is history and does not change when this class does.
 */
class StoredSessionKeyHasher
{
	/**
	 * Hashes every session key that is still readable, in place.
	 *
	 * The guard is StoredApiKeyHasher::HASHED_PATTERN, and it matters for the same reason: an
	 * import can be run twice against one target with --force, and hashing a hash would log
	 * out every imported session with no error anywhere. A key SessionService generates is 50
	 * characters, so no plaintext key matches the pattern.
	 *
	 * @param \PDO $db The database to clean, already migrated and populated
	 * @param callable|null $progress Receives one human-readable line when anything changed
	 * @return int How many session keys were hashed
	 */
	public static function HashPlaintextKeys(\PDO $db, ?callable $progress = null): int
	{
		$rows = $db->query('SELECT id, session_key FROM sessions')->fetchAll(\PDO::FETCH_ASSOC);

		$update = $db->prepare('UPDATE sessions SET session_key = ? WHERE id = ?');
		$hashed = 0;

		foreach ($rows as $row)
		{
			$plaintext = (string)$row['session_key'];

			if (preg_match(StoredApiKeyHasher::HASHED_PATTERN, $plaintext) === 1)
			{
				continue;
			}

			$update->execute([SessionService::HashKey($plaintext), $row['id']]);
			$hashed++;
		}

		if ($hashed > 0 && $progress !== null)
		{
			$progress('  hashed ' . $hashed . ' session key(s) that were stored in plaintext');
		}

		return $hashed;
	}
}
