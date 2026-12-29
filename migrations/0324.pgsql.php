<?php

// @alters sessions
//
// The transaction principal (ADR-0063 decisions 1 and 2, issue #1179): the table that says who a
// transaction acts for, the registry of API key types, the packages of the special-purpose keys,
// and the privileges the functions that use them need. The functions are victual_auth.*.sql under
// db/pgsql/schema/functions/.
//
// PHP rather than SQL because the grants name roles, and role names are configuration
// (ADR-0063 decision 7).

use Victual\Services\Database\Schema\RoleNames;
use Victual\Services\DatabaseService;

$roles = RoleNames::FromConfiguration();
$pdo = DatabaseService::GetInstance()->GetDbConnectionRaw();

$pdo->exec(<<<'SQL'
	-- One row per top-level transaction, by its 64-bit id, which a server never uses twice.
	-- Unlogged: a row means nothing once its transaction ends, so a crash that empties the table
	-- loses nothing. Only victual_auth.record() writes it and only current_principal() reads it.
	CREATE UNLOGGED TABLE victual_auth.principal_context (
		xact_id XID8 NOT NULL PRIMARY KEY,
		backend_pid INTEGER NOT NULL,
		principal_type TEXT NOT NULL CHECK (principal_type IN ('user_session', 'user_api_key', 'user_token', 'service', 'special_key')),
		-- Who is acting. Null when nobody is.
		user_id INTEGER,
		-- Whose data a special-purpose key serves. It conveys no authority.
		subject_user_id INTEGER,
		service_account_id INTEGER,
		credential_id INTEGER NOT NULL,
		ceiling_kind TEXT NOT NULL CHECK (ceiling_kind IN ('none', 'leaves')),
		ceiling TEXT[],
		read_only BOOLEAN NOT NULL,
		CONSTRAINT principal_context_ceiling CHECK ((ceiling_kind = 'leaves') = (ceiling IS NOT NULL)),
		CONSTRAINT principal_context_subject CHECK ((principal_type = 'special_key') = (subject_user_id IS NOT NULL)),
		CONSTRAINT principal_context_actor CHECK (CASE principal_type
			WHEN 'service' THEN user_id IS NULL AND service_account_id IS NOT NULL AND ceiling_kind = 'leaves'
			WHEN 'special_key' THEN user_id IS NULL AND service_account_id IS NULL AND ceiling_kind = 'leaves'
			ELSE user_id IS NOT NULL AND service_account_id IS NULL END)
	);
	CREATE INDEX principal_context_backend_pid_idx ON victual_auth.principal_context (backend_pid);

	-- Packages in ADR-0057 decision 7's shape: a name, a version, and the leaves written out. A
	-- version is never changed; a different set of leaves is a new version.
	CREATE TABLE victual_auth.package_versions (
		package TEXT NOT NULL,
		version INTEGER NOT NULL CHECK (version >= 0),
		leaves TEXT[] NOT NULL CHECK (cardinality(leaves) > 0 AND array_position(leaves, NULL) IS NULL AND NOT 'ADMIN' = ANY (leaves)),
		PRIMARY KEY (package, version)
	);

	-- Every value api_keys.key_type may have. Neither entry point accepts a key whose type is not here.
	CREATE TABLE victual_auth.api_key_types (
		key_type TEXT NOT NULL PRIMARY KEY,
		class TEXT NOT NULL CHECK (class IN ('user_issued', 'special')),
		package TEXT,
		CONSTRAINT api_key_types_package CHECK ((class = 'special') = (package IS NOT NULL))
	);

	-- The LABEL_ leaves here are in no permission catalog, so no user, role or key can be given one.
	-- Each stands for routes only that key type may call today.
	INSERT INTO victual_auth.package_versions (package, version, leaves) VALUES
		('special-key/calendar-sharing', 0, ARRAY['BATTERIES_VIEW', 'CALENDAR_VIEW', 'CHORES_VIEW', 'MEALPLAN_VIEW', 'STOCK_VIEW', 'TASKS_VIEW']),
		('special-key/label-renderer', 0, ARRAY['LABEL_ASSET_BYTES_READ', 'LABEL_RENDER_FAILURES_REPORT', 'LABEL_RENDER_REQUESTS_CLAIM', 'LABEL_RENDER_RESULTS_ATTACH']),
		('special-key/label-verifier', 0, ARRAY['LABEL_ATTEMPT_EVIDENCE_REPORT']),
		('special-key/label-worker', 0, ARRAY['LABEL_ARTIFACT_BYTES_READ', 'LABEL_ATTEMPT_EVIDENCE_REPORT', 'LABEL_ATTEMPTS_CLAIM', 'LABEL_ATTEMPTS_HEARTBEAT',
			'LABEL_ATTEMPTS_REPORT', 'LABEL_PRINTER_STATUS_REPORT', 'LABEL_WORKER_REGISTER']);

	INSERT INTO victual_auth.api_key_types (key_type, class, package) VALUES
		('default', 'user_issued', NULL),
		('mcp', 'user_issued', NULL),
		('special-purpose-calendar-ical', 'special', 'special-key/calendar-sharing'),
		('label-renderer', 'special', 'special-key/label-renderer'),
		('label-verifier', 'special', 'special-key/label-verifier'),
		('label-worker', 'special', 'special-key/label-worker');

	-- How a session came to be. Where nobody logs in, because a reverse proxy names the user or
	-- authentication is off, the host keeps one session row per user for establish_session() to
	-- read. Its key is known to nobody, so it is no credential.
	ALTER TABLE sessions ADD COLUMN origin TEXT NOT NULL DEFAULT 'login'
		CONSTRAINT sessions_origin_check CHECK (origin IN ('login', 'reverse_proxy', 'default_user'));
	CREATE UNIQUE INDEX sessions_origin_user_idx ON sessions (user_id, origin) WHERE origin <> 'login';
	SQL);

$auth = $roles->Quoted('auth_owner');
$areas = implode(', ', array_map(fn ($purpose) => $roles->Quoted($purpose), ['access_owner', 'stock_owner', 'household_owner', 'catalog_owner', 'labels_owner']));

// The functions are named with their schema by everything that calls them, which needs USAGE on it.
$pdo->exec('GRANT USAGE ON SCHEMA victual_auth TO ' . $auth . ', ' . $areas . ', ' . $roles->Quoted('app'));
$pdo->exec('GRANT USAGE ON SCHEMA public TO ' . $auth);

$pdo->exec('GRANT SELECT, INSERT, DELETE ON victual_auth.principal_context TO ' . $auth);
$pdo->exec('GRANT SELECT ON victual_auth.api_key_types, victual_auth.package_versions TO ' . $auth);

// Columns rather than tables: no function here needs a stored key, a password hash or a name.
foreach ([
	'users' => 'id, disabled_at',
	'sessions' => 'id, user_id, expires',
	'api_keys' => 'id, user_id, expires, key_type, read_only',
	'permission_hierarchy' => 'id, name, parent',
	'user_permissions' => 'user_id, permission_id',
	'user_roles' => 'user_id, role_id',
	'role_permissions' => 'role_id, permission_id',
	'label_worker_credentials' => 'api_key_id, worker_id, session_id, consumed_at',
	'label_worker_sessions' => 'id, expires_at, revoked_at',
	'label_workers' => 'id, active'
] as $table => $columns)
{
	$pdo->exec('GRANT SELECT (' . $columns . ') ON ' . $table . ' TO ' . $auth);
}
