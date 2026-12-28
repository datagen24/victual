<?php

// ADR-0060 acceptance prerequisite 3: a prototype of decision 4's guarded batches, for the
// cut-over pass only, against an upgraded rehearsal database. Not issue 1157's runner: there
// is no schema_release table in the tree, and SchemaVersionMiddleware does not read one.
//
//   SPIKE_DB=<db> SUPER_USER=... SUPER_PASSWORD=... php batched.php --snapshot=<file>
//   SPIKE_DB=<db> ... php batched.php --release=<name> [--kill-in-batch=N]
//   SPIKE_DB=<db> ... php batched.php --middleware
//
// --snapshot writes the managed objects as the catalog renders them, with each view's comment
// and grants and each trigger's comment, to <file>. They stand in for db/pgsql/schema/.
// --release applies that snapshot in batches, each its own transaction:
//
//   batch 0           commit a spike_schema_release row: release <name> in progress
//   batch 1           drop every managed view without CASCADE (the cut-over drops all)
//   batch 2           replace every function
//   batch 3 .. 2+d    create the views of one dependency depth each
//   last batch        create or replace every trigger, run the price-cache reconcilers, and
//                     delete the in-progress row, in one transaction
//
// Each batch records its own completion in the same transaction (spike_schema_release.step,
// and spike_schema_objects for every object it applied), so a rerun after a failure resumes at
// the first batch that did not commit and skips objects whose recorded hash matches.
// --kill-in-batch=N makes batch N do its work, print "KILL-POINT", and wait, client side, inside
// its open transaction for the caller to SIGKILL the process.
// --middleware prints what the prototype check (an in-progress row means 503) and today's
// SchemaVersionMiddleware check (the migration numbers only) would each answer.

declare(strict_types=1);

require __DIR__ . '/lib.php';

$options = getopt('', ['snapshot:', 'release:', 'kill-in-batch:', 'middleware', 'files:']);
$db = spike_super();
$db->exec(<<<'SQL'
	CREATE TABLE IF NOT EXISTS spike_schema_release (release TEXT PRIMARY KEY, step INTEGER NOT NULL, started_at TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp());
	CREATE TABLE IF NOT EXISTS spike_schema_objects (kind TEXT NOT NULL, name TEXT NOT NULL, source_sha256 TEXT NOT NULL,
		catalog_sha256 TEXT NOT NULL, applied_at TIMESTAMPTZ NOT NULL, PRIMARY KEY (kind, name));
	SQL);

if (isset($options['snapshot']))
{
	$tree = spike_extract_tree($db);
	foreach ($tree['views'] as $name => &$v)
	{
		$v['extra'] = $db->query(sprintf(<<<'SQL'
			SELECT format('COMMENT ON VIEW public.%%I IS %%L', c.relname, d.description) FROM pg_class c
			JOIN pg_description d ON d.objoid = c.oid AND d.classoid = 'pg_class'::regclass AND d.objsubid = 0
			WHERE c.oid = 'public.%1$s'::regclass
			UNION ALL
			SELECT format('GRANT %%s ON public.%%I TO %%s', a.privilege_type, c.relname, CASE WHEN a.grantee = 0 THEN 'PUBLIC' ELSE quote_ident(pg_get_userbyid(a.grantee)) END)
			FROM pg_class c, aclexplode(c.relacl) a WHERE c.oid = 'public.%1$s'::regclass AND a.grantee <> c.relowner
			SQL, $name))->fetchAll(PDO::FETCH_COLUMN);
	}
	unset($v);
	foreach ($tree['triggers'] as &$t)
	{
		$st = $db->prepare(<<<'SQL'
			SELECT format('COMMENT ON TRIGGER %I ON public.%I IS %L', t.tgname, c.relname, d.description)
			FROM pg_trigger t JOIN pg_class c ON c.oid = t.tgrelid
			JOIN pg_description d ON d.objoid = t.oid AND d.classoid = 'pg_trigger'::regclass
			WHERE c.relname = ? AND t.tgname = ?
			SQL);
		$st->execute([$t['tbl'], $t['name']]);
		$t['extra'] = $st->fetchAll(PDO::FETCH_COLUMN);
	}
	unset($t);
	file_put_contents($options['snapshot'], json_encode($tree, JSON_PRETTY_PRINT));
	printf("snapshot: %d functions, %d views, %d triggers -> %s\n", count($tree['functions']), count($tree['views']), count($tree['triggers']), $options['snapshot']);
	exit(0);
}

if (isset($options['middleware']))
{
	middleware($db);
	exit(0);
}

$release = $options['release'] ?? '';
$tree = json_decode((string)file_get_contents($options['files'] ?? ''), true);
if ($release === '' || !is_array($tree))
{
	fwrite(STDERR, "usage: php batched.php --release=<name> --files=<snapshot> [--kill-in-batch=N]\n");
	exit(2);
}
$kill = isset($options['kill-in-batch']) ? intval($options['kill-in-batch']) : -1;

// View depth: 0 for a view on tables only, else one more than its deepest dependency.
$depth = [];
foreach ($tree['view_order'] as $v)
{
	$depth[$v] = 0;
	foreach ($tree['views'][$v]['deps'] as $d)
	{
		$depth[$v] = max($depth[$v], $depth[$d] + 1);
	}
}
$layers = [];
foreach ($tree['view_order'] as $v)
{
	$layers[$depth[$v]][] = $v;
}
ksort($layers);

$batches = [];
$batches[] = ['drop every managed view', function (PDO $db) use ($tree)
{
	$n = 0;
	foreach (array_reverse($tree['view_order']) as $v)
	{
		if ($db->query('SELECT to_regclass(' . $db->quote("public.$v") . ')')->fetchColumn() !== null)
		{
			$db->exec('DROP VIEW public.' . spike_quote_ident($v));
			$n++;
		}
	}
	return "$n views dropped";
}];
$batches[] = ['replace every function', function (PDO $db) use ($tree)
{
	$db->exec('SET LOCAL check_function_bodies = off');
	$n = 0;
	foreach ($tree['functions'] as $f)
	{
		$n += apply_object($db, 'function', $f['name'], [$f['def']]);
	}
	return "$n of " . count($tree['functions']) . ' functions applied';
}];
foreach ($layers as $d => $views)
{
	$batches[] = ["create the views of depth $d", function (PDO $db) use ($tree, $views)
	{
		$n = 0;
		foreach ($views as $v)
		{
			$n += apply_object($db, 'view', $v, array_merge([spike_view_create_sql($tree['views'][$v])], $tree['views'][$v]['extra']));
		}
		return "$n of " . count($views) . ' views applied: ' . implode(', ', $views);
	}];
}
$batches[] = ['create or replace every trigger, run the reconcilers, clear the in-progress row', function (PDO $db) use ($tree, $release)
{
	$n = 0;
	foreach ($tree['triggers'] as $t)
	{
		$n += apply_object($db, 'trigger', "{$t['tbl']}.{$t['name']}", array_merge([spike_trigger_create_sql($t)], $t['extra']));
	}
	$t0 = spike_now();
	$db->exec(<<<'SQL'
		DELETE FROM cache__products_average_price;
		INSERT INTO cache__products_average_price (product_id, price)
		SELECT product_id, price FROM products_average_price;
		DELETE FROM cache__products_last_purchased;
		INSERT INTO cache__products_last_purchased (product_id, amount, best_before_date, purchased_date, price, location_id, shopping_location_id)
		SELECT product_id, amount, best_before_date, purchased_date, price, location_id, shopping_location_id FROM products_last_purchased;
		SQL);
	$st = $db->prepare('DELETE FROM spike_schema_release WHERE release = ?');
	$st->execute([$release]);
	return sprintf('%d triggers applied, reconcilers %.2f s, in-progress row deleted', $n, spike_now() - $t0);
}];

$st = $db->prepare('SELECT step FROM spike_schema_release WHERE release = ?');
$st->execute([$release]);
$step = $st->fetchColumn();
if ($step === false)
{
	$db->prepare('INSERT INTO spike_schema_release (release, step) VALUES (?, 0)')->execute([$release]);
	$step = 0;
	printf("batch 0: in-progress row for release %s committed\n", $release);
}
else
{
	printf("resume: release %s is in progress; batches up to %d committed, resuming at batch %d\n", $release, $step, $step + 1);
}

$t0 = spike_now();
foreach ($batches as $i => [$label, $work])
{
	$n = $i + 1;
	if ($n <= $step)
	{
		continue;
	}
	$t = spike_now();
	$db->beginTransaction();
	$db->exec('SELECT pg_advisory_xact_lock(' . SPIKE_LOCK_KEY . ')');
	$result = $work($db);
	if ($n < count($batches))
	{
		$db->prepare('UPDATE spike_schema_release SET step = ? WHERE release = ?')->execute([$n, $release]);
	}
	$locks = spike_lock_summary($db)['total'];
	if ($n === $kill)
	{
		// The client waits with the transaction open and idle, as a runner does between two
		// statements of a batch. Killed now, its socket closes and the server rolls back. A
		// runner killed while the server is still executing a statement is different: the
		// backend finishes the statement before it notices, and holds its locks until then.
		printf("batch %d (%s): %s; %d lock entries; KILL-POINT, waiting inside the open transaction\n", $n, $label, $result, $locks);
		sleep(600);
	}
	$db->commit();
	printf("batch %d (%s): %s; %d lock entries; committed in %.2f s\n", $n, $label, $result, $locks, spike_now() - $t);
}
printf("release %s complete: %d batches in %.2f s\n", $release, count($batches), spike_now() - $t0);

/** Applies one object unless its recorded hash matches the source and the catalog. Returns 1 when applied. */
function apply_object(PDO $db, string $kind, string $name, array $statements): int
{
	$source = hash('sha256', SPIKE_FORMAT_VERSION . "\n" . implode(";\n", $statements));
	$catalog = catalog_hash($db, $kind, $name);
	$st = $db->prepare('SELECT source_sha256, catalog_sha256 FROM spike_schema_objects WHERE kind = ? AND name = ?');
	$st->execute([$kind, $name]);
	$rec = $st->fetch();
	if ($rec !== false && $catalog !== null && $rec['source_sha256'] === $source && $rec['catalog_sha256'] === $catalog)
	{
		return 0;
	}
	foreach ($statements as $sql)
	{
		$db->exec($sql);
	}
	$st = $db->prepare(<<<'SQL'
		INSERT INTO spike_schema_objects (kind, name, source_sha256, catalog_sha256, applied_at) VALUES (?, ?, ?, ?, clock_timestamp())
		ON CONFLICT (kind, name) DO UPDATE SET source_sha256 = EXCLUDED.source_sha256, catalog_sha256 = EXCLUDED.catalog_sha256, applied_at = EXCLUDED.applied_at
		SQL);
	$st->execute([$kind, $name, $source, catalog_hash($db, $kind, $name)]);
	return 1;
}

function catalog_hash(PDO $db, string $kind, string $name): ?string
{
	if ($kind === 'function')
	{
		return spike_function_state($db, $name)['hash'] ?? null;
	}
	if ($kind === 'view')
	{
		$st = $db->prepare(<<<'SQL'
			SELECT encode(sha256(convert_to(pg_get_viewdef(c.oid) || E'\nowner=' || pg_get_userbyid(c.relowner) || E'\nacl=' || coalesce(c.relacl::text, ''), 'UTF8')), 'hex')
			FROM pg_class c WHERE c.oid = to_regclass(?)
			SQL);
		$st->execute(["public.$name"]);
	}
	else
	{
		[$table, $trigger] = explode('.', $name, 2);
		$st = $db->prepare(<<<'SQL'
			SELECT encode(sha256(convert_to(pg_get_triggerdef(t.oid), 'UTF8')), 'hex')
			FROM pg_trigger t WHERE t.tgrelid = to_regclass(?) AND t.tgname = ?
			SQL);
		$st->execute(["public.$table", $trigger]);
	}
	$h = $st->fetchColumn();
	return $h === false || $h === null ? null : $h;
}

function middleware(PDO $db): void
{
	$row = $db->query('SELECT release, step, started_at FROM spike_schema_release ORDER BY started_at LIMIT 1')->fetch();
	$views = (int)$db->query("SELECT count(*) FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = 'public' AND c.relkind = 'v'")->fetchColumn();
	$max = $db->query('SELECT max(migration) FROM migrations WHERE migration < 8888')->fetchColumn();
	if ($row === false)
	{
		printf("middleware (prototype): no release in progress: serve; %d views present; migrations to %s\n", $views, $max);
	}
	else
	{
		printf("middleware (prototype): release %s in progress since %s, batches up to %d committed: answer 503; %d views present\n", $row['release'], $row['started_at'], $row['step'], $views);
	}
	printf("middleware (today's SchemaVersionMiddleware): compares recorded migration numbers with the image's files only; at %s with none missing it would serve, whatever the views\n", $max);
}
