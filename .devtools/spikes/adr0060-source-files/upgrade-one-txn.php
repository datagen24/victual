<?php

// ADR-0060 acceptance prerequisite 3: a prototype of decision 4's within-budget mode, against a
// restore of the rehearsal's source database. Not issue 1157's runner.
//
//   VICTUAL_DATAPATH=<dir with config.php> php -d date.timezone=America/New_York \
//     upgrade-one-txn.php --app=<target tree> [--commit]
//
// In one transaction, under a transaction-scoped advisory lock:
//
// 1. every pending numbered migration of <target tree>, in number order, the way
//    DatabaseMigrationService runs each one (SQL through ExecuteDbStatement(), PHP by include,
//    each followed by its INSERT INTO migrations) but with no commit between them;
// 2. a prototype cut-over pass over the catalog as the migrations left it (decision 9: the
//    cut-over drops every managed view): every view dropped without CASCADE, every function
//    replaced with check_function_bodies off, every view created in pg_depend order, every
//    trigger created or replaced;
// 3. the two price-cache reconcilers (decision 5), in migration 0316's shape.
//
// It prints the elapsed time of each step, the lock entries held before COMMIT, and the budget
// decision 4 compares them with. --commit commits; without it the transaction rolls back.
// The always-run 8888 and 9999 and the post-commit steps (setting defaults, the generated-id
// resync, the optimize statement) are not part of it.

declare(strict_types=1);

require __DIR__ . '/lib.php';

$options = getopt('', ['app:', 'commit']);
$app = rtrim($options['app'] ?? '', '/');
if ($app === '' || !is_file("$app/packages/autoload.php"))
{
	fwrite(STDERR, "usage: php upgrade-one-txn.php --app=<target tree> [--commit]\n");
	exit(2);
}
define('VICTUAL_DATAPATH', getenv('VICTUAL_DATAPATH'));
require_once "$app/packages/autoload.php";
require_once VICTUAL_DATAPATH . '/config.php';
require_once "$app/config-dist.php";
define('VICTUAL_USER_ID', 1);

use Victual\Services\DatabaseService;

$service = DatabaseService::GetInstance();
$pdo = $service->GetDbConnectionRaw();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$budget = spike_lock_budget($pdo);
printf("server %s; decision 4 budget %d (max_locks_per_transaction %d x max_connections %d); lock table slots %d\n",
	$pdo->query('SHOW server_version')->fetchColumn(), $budget['decision4_budget'], $budget['max_locks_per_transaction'],
	$budget['max_connections'], $budget['lock_table_slots']);
printf("ledger: %s\n", $pdo->query("SELECT format('stock_log=%s products=%s', (SELECT count(*) FROM stock_log), (SELECT count(*) FROM products))")->fetchColumn());

$applied = array_flip($pdo->query('SELECT migration FROM migrations')->fetchAll(PDO::FETCH_COLUMN));
$pending = [];
foreach (glob("$app/migrations/*.pgsql.{sql,php}", GLOB_BRACE) as $file)
{
	$n = intval(basename($file));
	if ($n > 0 && $n < 8888 && !isset($applied[$n]))
	{
		$pending[$n] = $file;
	}
}
ksort($pending);
printf("pending: %d numbered migrations, %04d to %04d\n", count($pending), array_key_first($pending), array_key_last($pending));

$t0 = spike_now();
$pdo->beginTransaction();
$pdo->exec('SELECT pg_advisory_xact_lock(' . SPIKE_LOCK_KEY . ')');
$peak = 0;
foreach ($pending as $migrationId => $file)
{
	$t = spike_now();
	if (str_ends_with($file, '.php'))
	{
		include $file;
	}
	else
	{
		$service->ExecuteDbStatement((string)file_get_contents($file));
	}
	$service->ExecuteDbStatement('INSERT INTO migrations (migration) VALUES (' . $migrationId . ')');
	$locks = spike_lock_summary($pdo)['total'];
	$peak = max($peak, $locks);
	$took = spike_now() - $t;
	if ($took > 1.0)
	{
		printf("  migration %04d: %.1f s, %d lock entries held so far\n", $migrationId, $took, $locks);
	}
}
$tMigrations = spike_now() - $t0;
$afterMigrations = spike_lock_summary($pdo);
printf("step 1: %d migrations in %.1f s; %d lock entries held after them\n", count($pending), $tMigrations, $afterMigrations['total']);

$t = spike_now();
$pdo->exec('SET LOCAL check_function_bodies = off');
$tree = spike_extract_tree($pdo);
foreach (array_reverse($tree['view_order']) as $v)
{
	$pdo->exec('DROP VIEW public.' . spike_quote_ident($v));
}
foreach ($tree['functions'] as $f)
{
	$pdo->exec($f['def']);
}
foreach ($tree['view_order'] as $v)
{
	$pdo->exec(spike_view_create_sql($tree['views'][$v]));
}
foreach ($tree['triggers'] as $tr)
{
	$pdo->exec(spike_trigger_create_sql($tr));
}
$tPass = spike_now() - $t;
printf("step 2: cut-over pass over %d functions, %d views, %d triggers in %.2f s\n", count($tree['functions']), count($tree['views']), count($tree['triggers']), $tPass);

$t = spike_now();
$pdo->exec(<<<'SQL'
	DELETE FROM cache__products_average_price;
	INSERT INTO cache__products_average_price (product_id, price)
	SELECT product_id, price FROM products_average_price;
	DELETE FROM cache__products_last_purchased;
	INSERT INTO cache__products_last_purchased (product_id, amount, best_before_date, purchased_date, price, location_id, shopping_location_id)
	SELECT product_id, amount, best_before_date, purchased_date, price, location_id, shopping_location_id FROM products_last_purchased;
	SQL);
$tReconcile = spike_now() - $t;
printf("step 3: price-cache reconcilers in %.2f s\n", $tReconcile);

$locks = spike_lock_summary($pdo);
spike_print_locks('one-transaction release', $locks, $budget);
$mode = $locks['total'] <= $budget['decision4_budget'] ? 'one transaction (within budget)' : 'guarded batches (over budget)';
printf("decision 4 would choose: %s, on the measured footprint; the runner's margin is not decided yet\n", $mode);
if (isset($options['commit']))
{
	$pdo->commit();
	echo "committed\n";
}
else
{
	$pdo->rollBack();
	echo "rolled back\n";
}
printf("total: %.1f s\n", spike_now() - $t0);
