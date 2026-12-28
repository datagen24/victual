<?php

// @alters *
//
// The cut-over to one source file per view, function and trigger (ADR-0060, issue #1157).
//
// This is DatabaseMigrationService::SCHEMA_OBJECTS_CUTOVER_MIGRATION_ID. It creates the tables the
// migration runner keeps its records in. The run that applies it then applies every file under
// db/pgsql/schema/, because schema_objects starts empty. From here on a numbered migration changes
// tables and data, and no numbered migration defines a view, a function or a trigger.
//
// @engine-exclusive: the SQLite line is frozen at 0265 and has no managed schema.
//
// PHP rather than SQL because the grants name roles, and role names are configuration
// (ADR-0063 decision 7). The runner has already checked that all nine roles exist.

use Victual\Services\Database\Schema\ReleaseMarker;
use Victual\Services\Database\Schema\RoleBinding;
use Victual\Services\Database\Schema\RoleNames;
use Victual\Services\DatabaseService;

$roles = RoleNames::FromConfiguration();
$pdo = DatabaseService::GetInstance()->GetDbConnectionRaw();

$pdo->exec(<<<'SQL'
	-- One row per managed object, as last applied.
	--
	-- file_sha256 is the file alone, which is what an image compares its own files with.
	-- source_sha256 is the file with role names in it. catalog_sha256 covers PostgreSQL's rendering
	-- of the object with its owner and privileges, and access_sha256 the last two alone, which is
	-- how a change of access is told from a change of definition. server_major is the version that
	-- rendered it. A reconciler has no catalog object, so its two catalog hashes are empty.
	CREATE TABLE schema_objects (
		kind TEXT NOT NULL CHECK (kind IN ('function', 'view', 'trigger', 'reconciler')),
		name TEXT NOT NULL,
		file_sha256 TEXT NOT NULL,
		source_sha256 TEXT NOT NULL,
		catalog_sha256 TEXT NOT NULL,
		access_sha256 TEXT NOT NULL,
		server_major INTEGER NOT NULL,
		applied_at TIMESTAMPTZ NOT NULL,
		applied_by_version TEXT NOT NULL,
		applied_by_revision TEXT,
		applied_by_commit_time TIMESTAMPTZ,
		PRIMARY KEY (kind, name)
	);

	-- The latest image whose files were applied. Kept apart from schema_objects because a release
	-- that only removes objects, or changes none, leaves no row there that names it.
	CREATE TABLE schema_image (
		only_row BOOLEAN NOT NULL PRIMARY KEY DEFAULT true CHECK (only_row),
		version TEXT NOT NULL,
		revision TEXT,
		commit_time TIMESTAMPTZ,
		recorded_at TIMESTAMPTZ NOT NULL
	);

	-- Changes made outside the runner, each of which it put back.
	CREATE TABLE schema_drift (
		id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
		kind TEXT NOT NULL,
		name TEXT NOT NULL,
		recorded_sha256 TEXT NOT NULL,
		found_sha256 TEXT,
		security BOOLEAN NOT NULL,
		detail TEXT NOT NULL,
		detected_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
		reverted_by_version TEXT NOT NULL
	);

	-- Emergency fixes an operator holds in place with bin/victual-migrate --pin.
	CREATE TABLE schema_pins (
		kind TEXT NOT NULL,
		name TEXT NOT NULL,
		catalog_sha256 TEXT NOT NULL,
		server_major INTEGER NOT NULL,
		reason TEXT NOT NULL CHECK (reason <> ''),
		pinned_by TEXT NOT NULL DEFAULT session_user,
		pinned_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
		PRIMARY KEY (kind, name)
	);

	-- The files under migrations/post-commit/ that have finished.
	CREATE TABLE schema_post_commit_steps (
		step INTEGER NOT NULL PRIMARY KEY,
		completed_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
	);

	CREATE SCHEMA IF NOT EXISTS victual_auth;
	REVOKE ALL ON SCHEMA victual_auth FROM PUBLIC;

	-- The role each purpose was bound to when this database was migrated.
	CREATE TABLE IF NOT EXISTS victual_auth.role_binding (
		purpose TEXT NOT NULL PRIMARY KEY,
		role_name TEXT NOT NULL UNIQUE,
		bound_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
	);
	SQL);

// A batched upgrade needed this one before it got here.
ReleaseMarker::CreateTable($pdo, $roles);

// The default privileges deploy/postgres/roles.sql sets let the application write every table the
// migrating role creates. It reads these and writes none of them.
foreach (['schema_objects', 'schema_image', 'schema_drift', 'schema_pins', 'schema_post_commit_steps'] as $table)
{
	$pdo->exec('REVOKE ALL ON ' . $table . ' FROM ' . $roles->Quoted('app'));
	$pdo->exec('GRANT SELECT ON ' . $table . ' TO ' . $roles->Quoted('app'));
}

RoleBinding::Write($pdo, $roles);
