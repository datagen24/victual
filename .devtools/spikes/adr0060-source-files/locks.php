<?php

// ADR-0060 acceptance prerequisite 2: lock counts on a server with default settings, and the
// row-type check of decision 5. Runs as victual_migrate against a database bin/victual-migrate
// built from this tree, or as the superuser on a rehearsal database (SPIKE_CONNECT_AS=super). Every case rolls back: the database is left as it was.
//
//   SPIKE_DB=... MIGRATE_PASSWORD=... php locks.php
//
// 1. A full cut-over pass over every view, function and trigger in schema public, extracted
//    from the catalog, applied the way decisions 2, 5 and 9 describe: every managed view
//    dropped without CASCADE (the cut-over drops all of them), then functions with
//    check_function_bodies off, views in pg_depend order, triggers.
// 2. Typical releases: a numbered migration that declares `@alters` for a few tables. The
//    managed views that depend on those tables are dropped, the migration runs, the views and
//    their INSTEAD OF triggers are recreated, and three functions are reapplied as changed.
//
// Each count is taken from pg_locks for this backend just before ROLLBACK, which is the
// footprint a COMMIT would release.

declare(strict_types=1);

require __DIR__ . '/lib.php';

// The rehearsal databases belong to the superuser that built them, so run-rehearsal-pass.sh
// sets SPIKE_CONNECT_AS=super to measure there.
$db = getenv('SPIKE_CONNECT_AS') === 'super' ? spike_super() : spike_migrate();
$budget = spike_lock_budget($db);
printf("server: %s\n", $db->query('SELECT version()')->fetchColumn());
foreach ($budget as $k => $v)
{
	printf("  %s = %d\n", $k, $v);
}

$tree = spike_extract_tree($db);
printf("tree: %d functions, %d views, %d triggers in schema public\n", count($tree['functions']), count($tree['views']), count($tree['triggers']));
$constraintTriggers = array_filter($tree['triggers'], fn($t) => str_starts_with($t['def'], 'CREATE CONSTRAINT TRIGGER'));
printf("tree: %d constraint triggers (CREATE OR REPLACE does not apply to them)\n", count($constraintTriggers));

/** Drops $names (views) dependents first, without CASCADE. */
function drop_views(PDO $db, array $order, array $names): int
{
	$set = array_flip($names);
	$n = 0;
	foreach (array_reverse($order) as $v)
	{
		if (isset($set[$v]))
		{
			$db->exec('DROP VIEW public.' . spike_quote_ident($v));
			$n++;
		}
	}
	return $n;
}

function create_views(PDO $db, array $tree, array $names): int
{
	$set = array_flip($names);
	$n = 0;
	foreach ($tree['view_order'] as $v)
	{
		if (isset($set[$v]))
		{
			$db->exec(spike_view_create_sql($tree['views'][$v]));
			$n++;
		}
	}
	return $n;
}

function create_triggers(PDO $db, array $tree, ?array $onRelations = null): int
{
	$n = 0;
	foreach ($tree['triggers'] as $t)
	{
		if ($onRelations !== null && !in_array($t['tbl'], $onRelations, true))
		{
			continue;
		}
		$db->exec(spike_trigger_create_sql($t));
		$n++;
	}
	return $n;
}

// --- 1. The full cut-over pass ------------------------------------------------------------

$db->beginTransaction();
$db->exec('SELECT pg_advisory_xact_lock(' . SPIKE_LOCK_KEY . ')');
$db->exec('SET LOCAL check_function_bodies = off');
$t0 = spike_now();
$dropped = drop_views($db, $tree['view_order'], array_keys($tree['views']));
foreach ($tree['functions'] as $f)
{
	$db->exec($f['def']);
}
$created = create_views($db, $tree, array_keys($tree['views']));
$triggers = create_triggers($db, $tree);
$elapsed = spike_now() - $t0;
$locks = spike_lock_summary($db);
$db->rollBack();
printf("\ncut-over: dropped %d views without CASCADE, replaced %d functions, created %d views, created or replaced %d triggers in %.0f ms\n",
	$dropped, count($tree['functions']), $created, $triggers, 1000 * $elapsed);
spike_print_locks('cut-over', $locks, $budget);
$cutover = $locks['total'];

// --- 2. Typical releases ------------------------------------------------------------------

$releases = [
	'chores' => [
		'alters' => ['chores', 'chores_log'],
		'migration' => ['ALTER TABLE chores_log ADD COLUMN spike_note TEXT', 'ALTER TABLE chores ADD COLUMN spike_note TEXT'],
		'functions' => [],
	],
	'stock ledger' => [
		'alters' => ['stock', 'stock_log'],
		'migration' => ['ALTER TABLE stock_log ADD COLUMN spike_note TEXT', 'ALTER TABLE stock ADD COLUMN spike_note TEXT'],
		// A data migration that writes stock_log while the views stock_log's cache triggers
		// read are dropped. Decision 5: it fails loudly, so the migration disables those
		// triggers by name, writes, and re-enables them; a reconciler rebuilds the caches.
		'data' => "UPDATE stock_log SET spike_note = 'x' WHERE id IN (SELECT id FROM stock_log ORDER BY id LIMIT 10)",
		'disable' => ['stock_log', ['stock_log_upd']],
		'functions' => ['trg_stock_log_ins', 'trg_stock_log_upd', 'rebuild_stock_log_cache_for_product'],
	],
	'products' => [
		'alters' => ['products'],
		'migration' => ['ALTER TABLE products ADD COLUMN spike_note TEXT'],
		'functions' => ['trg_cascade_product_removal'],
	],
];

$byName = [];
foreach ($tree['functions'] as $f)
{
	$byName[$f['name']] = $f;
}

foreach ($releases as $label => $r)
{
	$db->beginTransaction();
	$db->exec('SELECT pg_advisory_xact_lock(' . SPIKE_LOCK_KEY . ')');
	$db->exec('SET LOCAL check_function_bodies = off');
	$t0 = spike_now();
	$affected = spike_views_on_tables($db, $r['alters']);
	drop_views($db, $tree['view_order'], $affected);
	foreach ($r['migration'] as $sql)
	{
		$db->exec($sql);
	}
	if (isset($r['data']))
	{
		$db->exec('SAVEPOINT data');
		try
		{
			$n = $db->exec($r['data']);
			printf("\nrelease '%s': the data statement with the cache triggers enabled updated %d rows\n", $label, $n);
			$db->exec('RELEASE SAVEPOINT data');
		}
		catch (PDOException $e)
		{
			printf("\nrelease '%s': the data statement with the cache triggers enabled failed: SQLSTATE %s, %s\n", $label, spike_sqlstate($e), spike_message($e));
			$db->exec('ROLLBACK TO SAVEPOINT data');
		}
		[$table, $names] = $r['disable'];
		foreach ($names as $t)
		{
			$db->exec("ALTER TABLE public.$table DISABLE TRIGGER $t");
		}
		$n = $db->exec($r['data']);
		foreach ($names as $t)
		{
			$db->exec("ALTER TABLE public.$table ENABLE TRIGGER $t");
		}
		printf("release '%s': with %s disabled by name, it updated %d rows; the triggers were re-enabled in the same transaction\n", $label, implode(', ', $names), $n);
	}
	$reapplied = 0;
	foreach ($r['functions'] as $name)
	{
		if (isset($byName[$name]))
		{
			$db->exec($byName[$name]['def']);
			$reapplied++;
		}
	}
	create_views($db, $tree, $affected);
	$recreatedTriggers = create_triggers($db, $tree, $affected);
	$elapsed = spike_now() - $t0;
	$locks = spike_lock_summary($db);
	$db->rollBack();
	printf("\nrelease '%s': @alters %s; %d dependent managed views dropped and recreated, %d INSTEAD OF triggers recreated, %d functions reapplied, %d migration statements, %.0f ms\n",
		$label, implode(', ', $r['alters']), count($affected), $recreatedTriggers, $reapplied, count($r['migration']), 1000 * $elapsed);
	printf("release '%s': views: %s\n", $label, implode(', ', $affected));
	spike_print_locks("release '$label'", $locks, $budget);
}

// --- 3. No function's row type depends on a managed view (decision 5) --------------------

echo "\nrow types: objects that depend on a view in schema public, by catalog and dependency type\n";
foreach ($db->query(<<<'SQL'
	SELECT d.classid::regclass AS catalog, d.deptype, count(*) AS n
	FROM pg_depend d
	JOIN pg_class v ON v.oid = d.refobjid AND d.refclassid = 'pg_class'::regclass AND v.relkind = 'v'
	JOIN pg_namespace n ON n.oid = v.relnamespace AND n.nspname = 'public'
	GROUP BY 1, 2 ORDER BY 1, 2
	SQL) as $row)
{
	printf("    %-12s deptype=%s %4d\n", $row['catalog'], $row['deptype'], $row['n']);
}

$rowTypeFunctions = $db->query(<<<'SQL'
	SELECT p.oid::regprocedure::text AS f, v.relname AS view, 'argument or result type' AS how
	FROM pg_proc p
	JOIN pg_namespace pn ON pn.oid = p.pronamespace AND pn.nspname = 'public'
	CROSS JOIN LATERAL unnest(coalesce(p.proallargtypes, p.proargtypes::oid[]) || p.prorettype) AS a(typ)
	JOIN pg_type t ON t.oid = a.typ OR t.typarray = a.typ
	JOIN pg_class v ON v.oid = t.typrelid AND v.relkind = 'v'
	UNION ALL
	SELECT d.objid::regprocedure::text, v.relname, 'pg_depend on the view''s row type'
	FROM pg_depend d
	JOIN pg_type t ON d.refclassid = 'pg_type'::regclass AND t.oid = d.refobjid
	JOIN pg_class v ON v.oid = t.typrelid AND v.relkind = 'v'
	WHERE d.classid = 'pg_proc'::regclass
	UNION ALL
	SELECT d.objid::regprocedure::text, v.relname, 'pg_depend on the view'
	FROM pg_depend d
	JOIN pg_class v ON d.refclassid = 'pg_class'::regclass AND v.oid = d.refobjid AND v.relkind = 'v'
	WHERE d.classid = 'pg_proc'::regclass
	SQL)->fetchAll();
printf("row types: %d functions take, return or depend on a view's row type or a view\n", count($rowTypeFunctions));
foreach ($rowTypeFunctions as $row)
{
	printf("    %s -> %s (%s)\n", $row['f'], $row['view'], $row['how']);
}

$atomic = (int)$db->query(<<<'SQL'
	SELECT count(*) FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
	WHERE n.nspname = 'public' AND p.prosqlbody IS NOT NULL
	SQL)->fetchColumn();
printf("row types: %d functions have a BEGIN ATOMIC or SQL-standard body (pg_proc.prosqlbody), which records pg_depend edges\n", $atomic);

$columns = $db->query(<<<'SQL'
	SELECT c.relname || '.' || a.attname AS col, v.relname AS view
	FROM pg_attribute a
	JOIN pg_class c ON c.oid = a.attrelid AND c.relkind IN ('r', 'p', 'v', 'm', 'c')
	JOIN pg_namespace n ON n.oid = c.relnamespace AND n.nspname = 'public'
	JOIN pg_type t ON t.oid = a.atttypid OR t.typarray = a.atttypid
	JOIN pg_class v ON v.oid = t.typrelid AND v.relkind = 'v'
	WHERE a.attnum > 0 AND NOT a.attisdropped
	SQL)->fetchAll();
printf("row types: %d table or view columns have a view's row type\n", count($columns));
foreach ($columns as $row)
{
	printf("    %s -> %s\n", $row['col'], $row['view']);
}

$ok = count($rowTypeFunctions) === 0 && $atomic === 0;
printf("row types: %s\n", $ok ? 'PASS: no function depends on a view, so DROP VIEW without CASCADE cannot fail for that reason' : 'FAIL');
printf("cut-over: %s\n", $cutover <= $budget['decision4_budget'] ? 'within the decision 4 budget' : 'OVER the decision 4 budget');
exit($ok ? 0 : 1);
