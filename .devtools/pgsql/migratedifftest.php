<?php

// Differential test for the migration path itself.
//
// The suite's other phases all start from a PostgreSQL database that was populated by
// copying an already-migrated SQLite one, so none of them has ever looked at what
// bin/victual-migrate produces on its own. That blind spot hid a real defect: the
// PostgreSQL baseline is schema only, while a third of the migrations it stands in for
// also insert rows, so a freshly migrated PostgreSQL database had no admin user, no
// permission hierarchy and no quantity units - and reported success.
//
// So this compares two databases that have had nothing done to them but migrate.
// db/pgsql/README.md claims the baseline is "equivalent to the state SQLite reaches
// after migrations 0001-0255"; this is that sentence written as a test.
//
// Usage: php migratedifftest.php
//
//   MIGRATEDIFF_SQLITE_PATH   a freshly migrated SQLite database
//   MIGRATEDIFF_PGSQL_DSN     a freshly migrated PostgreSQL database
//   MIGRATEDIFF_PGSQL_USER, MIGRATEDIFF_PGSQL_PASSWORD

require_once (getenv('VICTUAL_ROOT') ?: '/app') . '/packages/autoload.php';

use Victual\Services\Database\DatabaseImporter;
use Victual\Services\Database\ValueComparison;

/**
 * Tables an @engine-exclusive migration created on PostgreSQL and deliberately not on
 * SQLite, so that the two engines legitimately hold different table sets.
 *
 * "files" (migrations/0258.pgsql.sql) is the first. It holds uploaded files as BYTEA when
 * FILE_STORAGE is "database", and ConfigurationValidator refuses that setting on any
 * driver but pgsql - so a SQLite counterpart would be a table nothing could ever read.
 * "stock_entry_origins" (migrations/0267.pgsql.sql) is here for a different reason from the
 * others: nothing about it is engine-specific, it is simply above the SQLite freeze, and a
 * NNNN.sqlite.sql above DatabaseMigrationService::SQLITE_FROZEN_MIGRATION_ID is a file no
 * engine here can run. Every table added from now on lands in this list for that reason
 * alone, which is what the freeze means for this phase. The suite's own SQLite side does
 * get the table, from fixtures/00_base.sql, because the rollback phase drives OpenProduct()
 * against it - but this phase deliberately compares databases that have been migrated and
 * nothing else, so the fixture is not in the picture here.
 *
 * Adding it here rather than letting the table set comparison pass by accident: this
 * phase exists to make a missing table loud, and an exemption it does not know about is a
 * missing table wearing a different hat. See db/pgsql/README.md.
 */
// Migration 0269 is also above the freeze. Label identity and its durable import epoch
// are checked against PostgreSQL by .devtools/labels/identity-tests.php.
const ENGINE_EXCLUSIVE_TABLES = ['files', 'roles', 'role_permissions', 'user_roles', 'stock_entry_origins',
 'labels', 'label_import_state',
 // Plan 25 group B, migration 0270.
 'label_workers', 'label_drivers', 'label_worker_capabilities', 'label_printers', 'label_printer_status',
 'print_jobs', 'print_attempts', 'print_evidence', 'label_worker_sessions', 'label_worker_credentials',
 // Plan 27, migrations 0271 and 0272. PostgreSQL-only for the same reason every number above
 // 0265 is: the SQLite line is frozen there, so a table added after it has no SQLite half to
 // compare against and its absence on that side is the design rather than a difference.
 'label_templates', 'label_template_drafts', 'label_template_versions', 'label_assets', 'label_media_profiles',
 'label_captures', 'label_render_requests', 'label_artifacts', 'label_idempotency_keys',
	'stock_booking_idempotency_keys',
	'price_interpretation_reports',
 // Plan 23, migration 0274. Same freeze, not a deliberate engine difference: locations
 // gains a nullable storage_class_id alongside it, which is a column on a shared table and
 // therefore already invisible to CompareTableSets - only the new table needs naming here.
 'storage_classes',
 // Plan 29, migration 0276. Same freeze; locations also gains tare_weight and tare_qu_id
 // alongside this table, which are columns on a shared table and therefore already invisible
 // to CompareTableSets - only the new table needs naming here.
 'product_location_min_stock',
 // Plan 31, migration 0279. Same freeze: the directed substitution edges have no SQLite
 // counterpart to compare against, per that migration's own Q4 reasoning (folding them into
 // the existing dual-engine products_current_substitutions view would make that view's
 // definition diverge between engines instead).
 'product_substitutions',
 // Plan 19 piece 2, migration 0281. Same freeze, and the same reason 'roles' is here: the
 // field policy that answers "which fields must this user not see" is new machinery the
 // pre-freeze permission model never had, not a column on a table that already existed on
 // both engines.
 'permission_fields',
 // ADR-0037, migration 0303. Same freeze: label retirement history exists only where labels
 // do, and its trigger and revival are PostgreSQL code checked by pgTAP 029 and PHPUnit.
 'stock_label_retirements',
	// The migration runner's record of the managed schema files (ADR-0060, migration 0322).
	'schema_objects', 'schema_image', 'schema_release', 'schema_drift', 'schema_pins', 'schema_post_commit_steps',
 // ADR-0036, migration 0304. Same freeze: lot contributions and allocations are written by
 // PostgreSQL-only writers (StockLineageService does nothing on the SQLite side) and checked by
 // pgTAP 030 and PHPUnit.
 'stock_row_lots', 'stock_booking_lots',
 // ADR-0040 and ADR-0041, migration 0305. Same freeze: private consumption recipes, their shares
 // and consumption events are PostgreSQL-only application data checked by pgTAP 031 and PHPUnit.
 'consumption_recipes', 'consumption_recipe_lines', 'consumption_recipe_shares', 'consumption_events',
 'consumption_event_lines', 'consumption_mappings',
 // ADR-0042, migration 0307. Same freeze: the refill history of a private recipe is PostgreSQL-only
 // application data checked by pgTAP 033 and PHPUnit.
 'consumption_refill_settings', 'consumption_refill_fills', 'consumption_refill_dates',
 'consumption_refill_orders', 'consumption_refill_acks',
 // Plan 47, migration 0325. Same freeze: OAuth links, clients, grants and signing keys are
 // PostgreSQL-only application data checked by pgTAP 044 and PHPUnit.
 'user_identities', 'oauth_clients', 'oauth_grants', 'oauth_signing_keys', 'oauth_link_requests', 'oauth_sessions', 'oauth_login_settings',
 // ADR-0057 decision 4, migration 0333. The SQLite line predates user groups.
 'user_groups', 'group_members', 'group_roles',
 // ADR-0044, migration 0336. Frozen SQLite keys have no permission selections.
 'api_key_permissions'];

$sqlitePath = getenv('MIGRATEDIFF_SQLITE_PATH');
$pgsqlDsn = getenv('MIGRATEDIFF_PGSQL_DSN');

if (empty($sqlitePath) || empty($pgsqlDsn))
{
	exit('MIGRATEDIFF_SQLITE_PATH and MIGRATEDIFF_PGSQL_DSN must both be set' . PHP_EOL);
}

if (!is_readable($sqlitePath))
{
	exit('  SQLite database not found or unreadable: ' . $sqlitePath . PHP_EOL);
}

$sqlite = new PDO('sqlite:' . $sqlitePath);
$sqlite->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// Not NULL_EMPTY_STRING, which the application sets on its own connections: the internal
// meal plan section really is named with an empty string, and folding that to NULL here
// would make the two sides differ over something neither engine did.
$sqlite->setAttribute(PDO::ATTR_ORACLE_NULLS, PDO::NULL_NATURAL);

$pg = new PDO($pgsqlDsn, getenv('MIGRATEDIFF_PGSQL_USER') ?: null, getenv('MIGRATEDIFF_PGSQL_PASSWORD') ?: null);
$pg->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pg->setAttribute(PDO::ATTR_ORACLE_NULLS, PDO::NULL_NATURAL);

echo '== freshly migrated databases' . PHP_EOL;

$problems = CompareTableSets($sqlite, $pg) + CompareRows($sqlite, $pg);

echo PHP_EOL . 'Excluded from comparison: the migrations table (per engine by design), the '
	. 'engine-exclusive tables (' . implode(', ', ENGINE_EXCLUSIVE_TABLES) . '), '
	. 'row_created_timestamp everywhere (clock) and users.password (hashed with a fresh '
	. 'salt per installation).' . PHP_EOL;

echo PHP_EOL . ($problems === 0 ? 'MIGRATED STATE IDENTICAL' : "$problems problem(s)") . PHP_EOL;
exit($problems === 0 ? 0 : 1);

/**
 * Reports tables that only one engine has. A missing table is the loudest possible
 * version of the defect this phase exists for, and it would otherwise be invisible:
 * comparing only the tables both sides have makes a table nobody created look like
 * agreement.
 *
 * Which is exactly why the exemptions below are a list rather than a skip: every name in
 * one is a table somebody decided one engine should not have, and the decision is written
 * down here next to the check it silences.
 */
function CompareTableSets(PDO $sqlite, PDO $pg): int
{
	$problems = 0;

	// Two families of PostgreSQL-only table. TARGET_ONLY_TABLES is what the baseline owns
	// outright - user_settings_defaults resolves settings in SQL where SQLite uses a PHP
	// callback, and system_db_changed_time replaces SQLite's file mtime; same list
	// DatabaseImporter works from. ENGINE_EXCLUSIVE_TABLES is what an @engine-exclusive
	// migration created on one engine on purpose.
	foreach (array_diff(PgTables($pg), SqliteTables($sqlite), DatabaseImporter::TARGET_ONLY_TABLES, ENGINE_EXCLUSIVE_TABLES) as $table)
	{
		echo "  DIFF  table $table exists on PostgreSQL only\n";
		$problems++;
	}

	foreach (array_diff(SqliteTables($sqlite), PgTables($pg)) as $table)
	{
		echo "  DIFF  table $table exists on SQLite only\n";
		$problems++;
	}

	return $problems;
}

/**
 * Compares the contents of every table both engines have, column by column.
 */
function CompareRows(PDO $sqlite, PDO $pg): int
{
	$problems = 0;

	foreach (array_intersect(PgTables($pg), SqliteTables($sqlite)) as $table)
	{
		// Per engine by design - PostgreSQL replaces migrations 0001-0255 with the
		// baseline, and 0256.sqlite.sql applies to one side only, so two fully migrated
		// databases hold different rows here and always will.
		if ($table === 'migrations')
		{
			continue;
		}

		$columns = array_values(array_diff(
			array_intersect(
				array_map(fn($c) => $c['name'], $sqlite->query('PRAGMA table_info("' . $table . '")')->fetchAll(PDO::FETCH_ASSOC)),
				$pg->query("SELECT column_name FROM information_schema.columns
					WHERE table_schema = current_schema() AND table_name = " . $pg->quote($table))->fetchAll(PDO::FETCH_COLUMN)
			),
			IgnoredColumns($table)
		));

		if (empty($columns))
		{
			continue;
		}

		$list = implode(', ', array_map(fn($c) => '"' . $c . '"', $columns));

		$a = array_map([ValueComparison::class, 'NormaliseRow'], $sqlite->query('SELECT ' . $list . ' FROM "' . $table . '"')->fetchAll(PDO::FETCH_ASSOC));
		// Wave 3a adds six read leaves and their upgrade backfill only on PostgreSQL.
		// Compare the entire frozen permission model; the new model has rbac-tests.php.
		$where = $table === 'permission_hierarchy' ? ' WHERE id <= 30' : ($table === 'user_permissions' ? ' WHERE permission_id <= 30' : '');
		$b = array_map([ValueComparison::class, 'NormaliseRow'], $pg->query('SELECT ' . $list . ' FROM "' . $table . '"' . $where)->fetchAll(PDO::FETCH_ASSOC));

		sort($a);
		sort($b);

		if ($a === $b)
		{
			continue;
		}

		$problems++;
		echo "  DIFF  table $table -- SQLite " . count($a) . " rows, PostgreSQL " . count($b) . " rows\n";

		foreach (array_slice(array_diff($a, $b), 0, 4) as $only) echo "        only SQLite: $only\n";
		foreach (array_slice(array_diff($b, $a), 0, 4) as $only) echo "        only PgSQL:  $only\n";
	}

	return $problems;
}

/**
 * Columns excluded from the comparison, and why. Both entries are non-deterministic
 * rather than inconvenient.
 *
 * @return string[]
 */
function IgnoredColumns(string $table): array
{
	// Set from the clock, so it legitimately differs between the two migration runs
	$ignored = ['row_created_timestamp'];

	// The admin account's password is hashed per installation, salt and all, rather than
	// shipped as a fixed digest - so the same password produces a different string on
	// every run, on one engine as much as on two.
	if ($table === 'users')
	{
		$ignored[] = 'password';
	}

	return $ignored;
}

/**
 * @return string[]
 */
function PgTables(PDO $pg): array
{
	return $pg->query("SELECT table_name FROM information_schema.tables
		WHERE table_schema = current_schema() AND table_type = 'BASE TABLE'
		ORDER BY table_name")->fetchAll(PDO::FETCH_COLUMN);
}

/**
 * @return string[]
 */
function SqliteTables(PDO $sqlite): array
{
	return $sqlite->query("SELECT name FROM sqlite_master
		WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
}
