<?php

// @alters none
//
// The authentication audit table and the permission to read it (ADR-0067 decision 8, plan 47
// piece 2). ADR-0056 decision 11 describes each column. The functions are guard_auth_audit.sql and
// victual_auth.purge_auth_audit.sql under db/pgsql/schema/functions/.
//
// The table is not in public, where a restore gives the application what deploy/postgres/roles.sql
// grants by default. The application may add a row and read rows. It cannot change or delete one,
// and it cannot choose a row's id or time.
//
// user_id, actor_user_id and grant_id have no foreign key: the history outlives a deleted user, and
// a row may not be updated to forget one. An import replaces users, so issuer and subject say who an
// older row is about.
//
// PHP rather than SQL because the grants name roles, and role names are configuration
// (ADR-0063 decision 7).

use Victual\Services\Database\Schema\RoleNames;
use Victual\Services\DatabaseService;

$roles = RoleNames::FromConfiguration();
$pdo = DatabaseService::GetInstance()->GetDbConnectionRaw();

$pdo->exec(<<<'SQL'
	CREATE TABLE victual_auth.auth_audit (
		id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
		occurred_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
		event TEXT NOT NULL CHECK (event IN ('provider_login', 'provider_login_refused', 'link', 'unlink', 'token_exchange_used')),
		user_id INTEGER,
		issuer TEXT NOT NULL CHECK (issuer <> ''),
		subject TEXT NOT NULL CHECK (subject <> ''),
		actor_user_id INTEGER,
		client_id TEXT,
		exchanger TEXT,
		grant_id INTEGER,
		attribution_source TEXT CHECK (attribution_source IN ('act', 'azp')),
		act_subject TEXT,
		token_id TEXT UNIQUE,
		reason TEXT,
		remote_address INET,
		CONSTRAINT auth_audit_user CHECK (user_id IS NOT NULL OR event = 'provider_login_refused'),
		CONSTRAINT auth_audit_actor CHECK (actor_user_id IS NULL OR event IN ('link', 'unlink')),
		CONSTRAINT auth_audit_reason CHECK ((reason IS NOT NULL) = (event = 'provider_login_refused')),
		CONSTRAINT auth_audit_attribution CHECK ((exchanger IS NULL) = (attribution_source IS NULL)),
		CONSTRAINT auth_audit_exchange CHECK (event <> 'token_exchange_used' OR (exchanger IS NOT NULL AND token_id IS NOT NULL))
	);
	CREATE INDEX auth_audit_occurred_at_idx ON victual_auth.auth_audit (occurred_at);

	-- Whoever may inspect users keeps doing so, the audit included: it is a child of USERS_READ.
	INSERT INTO permission_hierarchy (name, parent)
	SELECT 'AUTH_AUDIT_VIEW', id FROM permission_hierarchy WHERE name = 'USERS_READ'
	AND NOT EXISTS (SELECT 1 FROM permission_hierarchy WHERE name = 'AUTH_AUDIT_VIEW');
	SQL);

$pdo->exec('GRANT SELECT, INSERT (event, user_id, issuer, subject, actor_user_id, client_id, exchanger, grant_id, attribution_source, act_subject, token_id, reason, remote_address)
	ON victual_auth.auth_audit TO ' . $roles->Quoted('app'));
// The time decides what may be deleted. The owner of the functions needs nothing else of a row.
$pdo->exec('GRANT SELECT (occurred_at), DELETE ON victual_auth.auth_audit TO ' . $roles->Quoted('auth_owner'));
