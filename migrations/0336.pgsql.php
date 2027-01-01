<?php

// @alters api_keys, api_key_permissions
// ADR-0044. Existing keys keep their owner's full permission set. A scoped
// key that loses its last grant stays scoped and authorizes no permissions.

use Victual\Services\Database\Schema\RoleNames;
use Victual\Services\DatabaseService;

$pdo = DatabaseService::GetInstance()->GetDbConnectionRaw();
$pdo->exec(<<<'SQL'
	ALTER TABLE api_keys
		ADD COLUMN scoped SMALLINT NOT NULL DEFAULT 0 CHECK (scoped IN (0, 1)),
		ADD CONSTRAINT api_keys_user_scope CHECK (scoped = 0 OR key_type IN ('default', 'mcp'));

	CREATE TABLE api_key_permissions (
		api_key_id INTEGER REFERENCES api_keys(id) ON DELETE CASCADE,
		permission_id INTEGER REFERENCES permission_hierarchy(id),
		PRIMARY KEY (api_key_id, permission_id)
	);
	CREATE INDEX api_key_permissions_permission_idx ON api_key_permissions(permission_id);
	SQL);

$pdo->exec('GRANT SELECT (scoped) ON api_keys TO ' . RoleNames::FromConfiguration()->Quoted('auth_owner'));
