<?php

// @alters users
// ADR-0057 decision 4. Existing users, including proxy accounts without
// a usable password, remain people. No credential changes hands.

use Victual\Services\Database\Schema\RoleNames;
use Victual\Services\DatabaseService;

$pdo = DatabaseService::GetInstance()->GetDbConnectionRaw();
$pdo->exec(<<<'SQL'
	ALTER TABLE users
		ADD COLUMN kind TEXT NOT NULL DEFAULT 'human',
		ADD COLUMN administrator_id INTEGER REFERENCES users(id),
		ADD CONSTRAINT users_agent_identity CHECK (
			(kind = 'human' AND administrator_id IS NULL)
			OR (kind = 'agent' AND administrator_id IS NOT NULL AND administrator_id <> id
				AND password = '' AND password_unusable = 1 AND must_change_password = 0)
		);
	CREATE INDEX users_administrator_idx ON users(administrator_id) WHERE administrator_id IS NOT NULL;
	SQL);

$pdo->exec('GRANT SELECT (kind) ON users TO ' . RoleNames::FromConfiguration()->Quoted('auth_owner'));
