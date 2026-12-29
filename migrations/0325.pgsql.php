<?php

// @alters outbox
//
// Integration events recorded by the database (ADR-0063 decision 6, issue #1179): the version an
// event carries, the list of event types, and what events_owner may do with them. The functions are
// record_integration_event_core.sql and record_<area>_event.sql under db/pgsql/schema/functions/.
//
// PHP rather than SQL because the grants name roles, and role names are configuration
// (ADR-0063 decision 7).

use Victual\Services\Database\Schema\RoleNames;
use Victual\Services\DatabaseService;

$roles = RoleNames::FromConfiguration();
$pdo = DatabaseService::GetInstance()->GetDbConnectionRaw();

$pdo->exec(<<<'SQL'
	-- Null for an event OutboxService wrote: its two types get a version in issue #1178.
	ALTER TABLE outbox ADD COLUMN event_version INTEGER
		CONSTRAINT outbox_event_version_check CHECK (event_version > 0);

	-- The events an area's functions may record. One row per type, so a type has one area. It is
	-- empty until an operation that records an event moves into the database, and the migration that
	-- moves it adds the row. It is not in public, where a restore gives the application what
	-- deploy/postgres/roles.sql grants by default: leave to write every table.
	CREATE TABLE victual_auth.event_types (
		event_type TEXT NOT NULL PRIMARY KEY,
		area TEXT NOT NULL CHECK (area IN ('auth', 'access', 'stock', 'household', 'catalog', 'labels')),
		versions INTEGER[] NOT NULL CHECK (cardinality(versions) > 0 AND array_position(versions, NULL) IS NULL AND 0 < ALL (versions))
	);
	SQL);

$events = $roles->Quoted('events_owner');
$areas = implode(', ', array_map(fn ($purpose) => $roles->Quoted($purpose), ['auth_owner', 'access_owner', 'stock_owner', 'household_owner', 'catalog_owner', 'labels_owner']));

// An area's functions name record_<area>_event() with its schema.
$pdo->exec('GRANT USAGE ON SCHEMA public TO ' . $events . ', ' . $areas);

$pdo->exec('GRANT USAGE ON SCHEMA victual_auth TO ' . $events);
$pdo->exec('GRANT SELECT ON victual_auth.event_types TO ' . $events);
// Not the delivery columns, which belong to the drain. The id is what a function gives its caller.
$pdo->exec('GRANT INSERT (event_type, event_version, payload), SELECT (id) ON outbox TO ' . $events);
