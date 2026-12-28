<?php

// This is executed inside DatabaseMigrationService class/context

use Victual\Services\DatabaseService;
use Victual\Services\SessionService;

// Replaces every session key with its SHA-256 hash. Issue #1209.
//
// sessions.session_key held each live session key in plain text, so a copy of the table - a
// backup, a replica, a dump, an operator's psql session, a query plan captured in the server
// log - was every active session. Migration 0264 fixed the same exposure for API keys, and
// this follows it: SHA-256, 64 hex characters, and the same already-hashed guard.
// SessionService::HashKey() says why SHA-256 rather than password_hash().
//
// In place, and it logs nobody out. A browser keeps sending the key its cookie holds;
// SessionService hashes what it is given before every lookup, so a row hashed here matches
// the same cookie it matched before. Only what is on disk changes.
//
// The guard skips a value that is already 64 hex characters. A generated key is 50
// characters, so no real key is skipped, and running this over a table that is already
// partly or wholly hashed (a retry, or rows written by the new code before the migration
// was recorded) cannot hash a hash and log those sessions out.
//
// Rows that arrive by import after this ran are StoredSessionKeyHasher's, which restates
// this rule rather than being called here, for the reason StoredApiKeyHasher gives.
//
// The runner wraps a PHP migration and its version row in one transaction, so a failure
// part way leaves every row as it was.

$db = DatabaseService::GetInstance()->GetDbConnectionRaw();

$rows = $db->query('SELECT id, session_key FROM sessions')->fetchAll(PDO::FETCH_ASSOC);

$update = $db->prepare('UPDATE sessions SET session_key = :hashed WHERE id = :id');

foreach ($rows as $row)
{
	$plaintext = (string)$row['session_key'];

	// Already hashed
	if (preg_match('/^[0-9a-f]{64}$/', $plaintext))
	{
		continue;
	}

	$update->execute([
		':hashed' => SessionService::HashKey($plaintext),
		':id' => $row['id']
	]);
}
