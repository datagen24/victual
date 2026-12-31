<?php

// @alters none
//
// Plan 42 piece 12. All changed tables are in victual_auth, outside the public
// view graph. The reconciler checks the old credentials against their new pins
// after the managed functions have been installed (ADR-0060 decision 5).

use Victual\Services\Database\Schema\RoleNames;
use Victual\Services\DatabaseService;

$roles = RoleNames::FromConfiguration();
$pdo = DatabaseService::GetInstance()->GetDbConnectionRaw();

$pdo->exec(<<<'SQL'
	CREATE TABLE victual_auth.service_accounts (
		id INTEGER GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
		name TEXT NOT NULL UNIQUE CHECK (name ~ '[^[:space:]]'),
		builtin_package TEXT UNIQUE,
		revoked_at TIMESTAMPTZ,
		CHECK (builtin_package IS NULL OR revoked_at IS NULL)
	);

	CREATE TABLE victual_auth.service_credentials (
		id INTEGER GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
		service_account_id INTEGER NOT NULL REFERENCES victual_auth.service_accounts(id),
		api_key_id INTEGER UNIQUE REFERENCES public.api_keys(id) ON DELETE CASCADE,
		issuer TEXT,
		client_id TEXT,
		subject TEXT,
		worker_id INTEGER REFERENCES public.label_workers(id),
		package TEXT NOT NULL,
		version INTEGER NOT NULL CHECK (version > 0),
		maximum_package TEXT,
		revoked_at TIMESTAMPTZ,
		FOREIGN KEY (package, version) REFERENCES victual_auth.package_versions(package, version),
		UNIQUE (issuer, client_id),
		UNIQUE (issuer, subject),
		-- Revocation never frees a client name or subject for another service.
		CONSTRAINT credential_source CHECK (
			CASE WHEN api_key_id IS NULL THEN
				issuer IS NOT NULL AND issuer <> '' AND client_id IS NOT NULL AND client_id <> ''
				AND subject IS NOT NULL AND subject <> ''
				AND package <> 'special-key/calendar-sharing'
				AND (worker_id IS NOT NULL) = (maximum_package IS NOT NULL)
			ELSE issuer IS NULL AND client_id IS NULL AND subject IS NULL AND worker_id IS NULL
				AND maximum_package IS NOT NULL END),
		CONSTRAINT credential_package CHECK (
			CASE WHEN maximum_package IS NULL THEN package NOT LIKE 'special-key/%' AND worker_id IS NULL
			ELSE package = maximum_package AND maximum_package LIKE 'special-key/%' END)
	);
	CREATE INDEX service_credentials_account_idx ON victual_auth.service_credentials(service_account_id);
	CREATE INDEX service_credentials_package_idx ON victual_auth.service_credentials(package, version);
	CREATE INDEX service_credentials_worker_idx ON victual_auth.service_credentials(worker_id) WHERE worker_id IS NOT NULL;

	-- Retirement leaves the version and its stored permissions intact. The first
	-- version of a built-in package is the issuance target for classic keys.
	CREATE TABLE victual_auth.retired_package_versions (
		package TEXT NOT NULL,
		version INTEGER NOT NULL CHECK (version > 0 AND (version > 1 OR package NOT LIKE 'special-key/%')),
		PRIMARY KEY (package, version),
		FOREIGN KEY (package, version) REFERENCES victual_auth.package_versions(package, version)
	);
	SQL);

$app = $roles->Quoted('app');
$auth = $roles->Quoted('auth_owner');
$pdo->exec(<<<SQL
	GRANT SELECT ON victual_auth.service_accounts, victual_auth.service_credentials,
		victual_auth.retired_package_versions TO $app, $auth;
	GRANT SELECT ON victual_auth.api_key_types, victual_auth.package_versions TO $app;
	GRANT INSERT (name), UPDATE (revoked_at) ON victual_auth.service_accounts TO $app;
	GRANT INSERT (service_account_id, issuer, client_id, subject, worker_id, package, version, maximum_package),
		UPDATE (package, version, revoked_at) ON victual_auth.service_credentials TO $app;
	GRANT INSERT ON victual_auth.retired_package_versions TO $app;
	GRANT USAGE ON SEQUENCE victual_auth.service_accounts_id_seq, victual_auth.service_credentials_id_seq TO $app;

	-- The app cannot create a static pin or write to the package table. Those
	-- operations use the key trigger and add_package_version respectively.
	GRANT INSERT (service_account_id, api_key_id, package, version, maximum_package)
		ON victual_auth.service_credentials TO $auth;
	-- PostgreSQL also requires an UPDATE privilege for FOR SHARE at rotation.
	GRANT UPDATE (version) ON victual_auth.service_credentials TO $auth;
	GRANT USAGE ON SEQUENCE victual_auth.service_credentials_id_seq TO $auth;
	GRANT INSERT ON victual_auth.package_versions TO $auth;
	REVOKE SELECT (user_id, role_id) ON user_roles FROM $auth;
	SQL);
