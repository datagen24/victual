<?php

namespace Victual\Tests\Pgsql;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Depends;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Victual\Controllers\Api\RecipesApiController;
use Victual\Controllers\Api\StockApiController;
use Victual\Services\ApiKeyService;
use Victual\Services\Database\PostgresDialect;
use Victual\Services\DatabaseService;
use Victual\Tests\Support\PgsqlSchemaTestCase;
use Victual\Tests\Support\Subprocess;

/**
 * Issue #458: every stock booking path locks the product it books, so a concurrent
 * booking or undo of the same product cannot interleave with the read-then-write
 * sequence that decides what to write. This is the two-connection harness the issue asked
 * for - none of the differential or coverage suites drive two live database connections
 * against the same booking at once.
 *
 * The pattern (issue's "deterministic pattern", not a sleep-based race): a second raw PDO
 * connection ("B") takes StockService's own advisory lock on the product first and holds
 * it inside an open transaction; the booking under test is then started in a real
 * subprocess (request-subprocess-helper.php, the same harness StockCoverageTest's
 * subprocess scenarios use), so it runs the real HTTP/middleware/controller stack and
 * blocks on the same lock; the test polls pg_stat_activity - a readiness check, not a
 * timing assumption - until that subprocess's backend is actually waiting on an advisory
 * lock; only then does B perform the competing write and commit, releasing the lock the
 * subprocess was queued behind. The subprocess then runs under the lock, sees B's
 * committed state, and is asserted against.
 */
class StockConcurrencyTest extends PgsqlSchemaTestCase
{
	private const FAR_FUTURE_DATE = '2035-06-30';
	private const PAST_DATE = '2020-01-15';

	/**
	 * ADR-0033's "never expires" sentinel (2026-09-27) - the only real date value
	 * migrations/0290.pgsql.sql's stock_splits admits as a merge candidate. FAR_FUTURE_DATE
	 * above is a real, finite date and is never merge-eligible.
	 */
	private const NEVER_EXPIRES = '2999-12-31';

	private static PDO $db;
	private static \DI\Container $container;
	private static StockApiController $stock;
	private static RecipesApiController $recipes;
	private static string $apiKey = '';
	private static int $locationId;

	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();

		self::$db = self::Pdo();
		self::$container = new \DI\Container();
		self::$container->set('view', new \Victual\Helpers\SlimBladeView(VICTUAL_ROOT_PATH . '/views', VICTUAL_DATAPATH));
		self::$container->set('UrlManager', new \Victual\Helpers\UrlManager(''));
		self::$stock = new StockApiController(self::$container);
		self::$recipes = new RecipesApiController(self::$container);

		// VICTUAL_USER_ID (the identity direct controller calls act as, per
		// PgsqlSchemaTestCase::Boot()) defaults to 9000, so that is the id granted here -
		// matching StockCoverageTest's own fixture user.
		self::$db->exec("INSERT INTO users(id, username, password) VALUES (9000, 'stockconcurrency-caller', 'fixture')");
		self::$db->exec("INSERT INTO user_permissions (user_id, permission_id) SELECT 9000, id FROM permission_hierarchy WHERE name IN ('STOCK_VIEW', 'STOCK_PURCHASE', 'STOCK_CONSUME', 'STOCK_EDIT', 'STOCK_OPEN')");

		$statement = self::$db->prepare('INSERT INTO locations (name) VALUES (?) RETURNING id');
		$statement->execute(['Concurrency Pantry']);
		self::$locationId = (int)$statement->fetchColumn();

		// The subprocess-driven scenarios call through the real HTTP stack, which
		// authenticates by API key rather than by the direct-call fixture user above.
		self::$db->exec("INSERT INTO users(id, username, password) VALUES (9601, 'stockconcurrency-api', 'fixture')");
		self::$db->exec("INSERT INTO user_permissions (user_id, permission_id) SELECT 9601, id FROM permission_hierarchy WHERE name = 'ADMIN'");
		self::$apiKey = bin2hex(random_bytes(25));
		$statement = self::$db->prepare("INSERT INTO api_keys (api_key, key_hint, user_id, expires, key_type) VALUES (?, ?, 9601, now() + interval '30 days', ?)");
		$statement->execute([ApiKeyService::HashKey(self::$apiKey), substr(self::$apiKey, -4), ApiKeyService::API_KEY_TYPE_DEFAULT]);
	}

	// ------------------------------------------------------------------------------
	// Helpers
	// ------------------------------------------------------------------------------

	private static function request(string $method = 'GET', $body = null)
	{
		$request = (new ServerRequestFactory())->createServerRequest($method, 'http://localhost/api');

		if ($body !== null)
		{
			$request = $request->withParsedBody($body)->withHeader('Content-Type', 'application/json');
		}

		return $request;
	}

	private static function insertProduct(string $name): int
	{
		$statement = self::$db->prepare('INSERT INTO products (name, location_id, qu_id_purchase, qu_id_stock, qu_id_consume, qu_id_price) VALUES (?, ?, 2, 2, 2, 2) RETURNING id');
		$statement->execute([$name, self::$locationId]);

		return (int)$statement->fetchColumn();
	}

	private static function stockAmount(int $productId): float
	{
		$statement = self::$db->prepare('SELECT COALESCE(SUM(amount), 0) FROM stock WHERE product_id = ?');
		$statement->execute([$productId]);

		return (float)$statement->fetchColumn();
	}

	/**
	 * A location configured as a weighable vessel (tare_weight = 0, tare_qu_id = the
	 * fixture stock unit), for WeighLocation() scenarios. Zero tare and a gross reading
	 * that just needs to be >= 0 keeps the arithmetic irrelevant to what these tests
	 * assert - they exercise the "who is stocked here" recheck, which runs before any
	 * unit conversion.
	 */
	private static function insertVesselLocation(): int
	{
		$statement = self::$db->prepare('INSERT INTO locations (name, tare_weight, tare_qu_id) VALUES (?, 0, 2) RETURNING id');
		$statement->execute(['Concurrency Vessel ' . bin2hex(random_bytes(4))]);

		return (int)$statement->fetchColumn();
	}

	/**
	 * A second, independent PDO connection into the same test schema - "connection B" in
	 * the issue's harness description. A distinct connection from self::$db (which drives
	 * the direct-call assertions and setup) and from whatever the subprocess opens, so all
	 * three can hold locks and transactions of their own at once.
	 */
	private static function secondConnection(): PDO
	{
		$dsn = 'pgsql:host=' . getenv('PGHOST') . ';port=' . getenv('PGPORT') . ';dbname=' . getenv('PHPUNIT_DB_NAME');
		$pdo = new PDO($dsn, getenv('PGUSER'), getenv('PGPASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
		$pdo->exec('SET search_path TO ' . self::Schema() . ', public');

		return $pdo;
	}

	/**
	 * Blocks the calling PHP process (not the database) until some other backend is
	 * waiting, specifically, on the stock booking advisory lock for $productId, or fails
	 * the test after $timeoutSeconds. This is the "bounded poll of pg_locks for a waiting
	 * backend" the issue asks for - a readiness check driven by the database's own view of
	 * who is blocked on which lock, not a fixed sleep guessed to be long enough.
	 *
	 * Scoped to $productId (classid/objid, not just "waiting on any advisory lock
	 * cluster-wide") because more than one of these tests runs a two-connection scenario
	 * against its own product id, and an unscoped check could match a different test's
	 * waiter rather than this one's.
	 *
	 * @return int The waiting backend's pid, so a caller that also needs to inspect what
	 *             that specific backend already holds (pg_locks WHERE pid = ...) does not
	 *             have to re-derive it.
	 */
	private static function waitForAdvisoryWaiter(int $productId, float $timeoutSeconds = 10.0): int
	{
		$waiterCheck = self::$db->prepare(
			'SELECT pid FROM pg_locks WHERE database = (SELECT oid FROM pg_database WHERE datname = current_database()) AND locktype = \'advisory\' AND NOT granted AND classid = ? AND objid = ? LIMIT 1'
		);
		$deadline = microtime(true) + $timeoutSeconds;

		do
		{
			$waiterCheck->execute([PostgresDialect::STOCK_BOOKING_ADVISORY_LOCK_CLASS, $productId]);
			$pid = $waiterCheck->fetchColumn();

			if ($pid !== false)
			{
				return (int)$pid;
			}

			usleep(20000);
		}
		while (microtime(true) < $deadline);

		self::fail('Timed out waiting for a backend to block on the stock booking advisory lock for product ' . $productId);
	}

	/**
	 * Starts request-subprocess-helper.php (the same harness StockCoverageTest's
	 * subprocess scenarios use) without waiting for it to finish, so the calling test can
	 * do other things - here, wait for it to block on a lock and then release that lock -
	 * while it runs. finishSubprocess() collects the result afterwards.
	 *
	 * @return Subprocess The running child, nothing read yet
	 */
	private static function startSubprocess(string $method, string $path, ?array $body = null, array $headers = []): Subprocess
	{
		$spec = array_filter(
			['method' => $method, 'path' => $path, 'headers' => ['VICTUAL-API-KEY' => self::$apiKey] + $headers, 'body' => $body],
			fn ($value) => $value !== null
		);

		// $_SERVER carries non-scalar entries (argv among them) that proc_open's env
		// conversion cannot stringify - the same filter StockCoverageTest::send() uses.
		$inherited = array_filter(array_merge($_SERVER, $_ENV), 'is_scalar');
		$env = array_merge($inherited, [
			'RBAC_TEST_SCHEMA' => self::Schema(),
			'PHPUNIT_DB_NAME' => getenv('PHPUNIT_DB_NAME'),
			'VICTUAL_DATAPATH' => getenv('VICTUAL_DATAPATH'),
			'PGHOST' => getenv('PGHOST'),
			'PGPORT' => getenv('PGPORT'),
			'PGUSER' => getenv('PGUSER'),
			'PGPASSWORD' => getenv('PGPASSWORD'),
			'VICTUAL_ROOT' => VICTUAL_ROOT_PATH,
		]);

		return Subprocess::start(
			[PHP_BINARY, __DIR__ . '/request-subprocess-helper.php', base64_encode(json_encode($spec))],
			$env
		);
	}

	/**
	 * Starts compact-stock-subprocess-helper.php, which calls
	 * StockService::CompactStockEntries($productId) directly with no ambient lock or
	 * transaction already open - the one call shape none of StockService's own HTTP-driven
	 * callers produce (see that helper's own comment). Not started via startSubprocess():
	 * there is no request spec, no API key, and the result carries no response body.
	 *
	 * @return Subprocess
	 */
	private static function startCompactSubprocess(int $productId): Subprocess
	{
		$inherited = array_filter(array_merge($_SERVER, $_ENV), 'is_scalar');
		$env = array_merge($inherited, [
			'RBAC_TEST_SCHEMA' => self::Schema(),
			'PHPUNIT_DB_NAME' => getenv('PHPUNIT_DB_NAME'),
			'VICTUAL_DATAPATH' => getenv('VICTUAL_DATAPATH'),
			'PGHOST' => getenv('PGHOST'),
			'PGPORT' => getenv('PGPORT'),
			'PGUSER' => getenv('PGUSER'),
			'PGPASSWORD' => getenv('PGPASSWORD'),
			'VICTUAL_ROOT' => VICTUAL_ROOT_PATH,
		]);

		return Subprocess::start(
			[PHP_BINARY, __DIR__ . '/compact-stock-subprocess-helper.php', (string)$productId],
			$env
		);
	}

	/**
	 * @return array{status: int, stderr: string, body?: string, error_message?: string}
	 *         "stderr" is always present (this method's own addition below). "body" comes
	 *         from request-subprocess-helper.php; "error_message" (and no "body") comes
	 *         from compact-stock-subprocess-helper.php on a thrown exception - the two
	 *         helpers this method services, never both at once.
	 */
	private static function finishSubprocess(Subprocess $subprocess, string $received = ''): array
	{
		$finished = $subprocess->finish();
		self::assertFalse($finished['timedOut'], 'the subprocess outlived its bound: ' . Subprocess::Describe($finished));
		$output = $received . $finished['stdout'];
		$errors = $finished['stderr'];

		$start = strrpos($output, '{"status"');
		$result = $start === false ? null : json_decode(substr($output, $start), true);
		self::assertIsArray($result, "the request helper printed no JSON. stdout: $output\nstderr: $errors");
		$result['stderr'] = $errors;

		return $result;
	}

	// ------------------------------------------------------------------------------
	// 1. Undo vs consume (services/StockService.php UndoBooking())
	// ------------------------------------------------------------------------------

	/**
	 * Reproduces the interleaving issue #458 describes for UndoBooking(): the "any
	 * subsequent booking depends on this" guard used to run before any lock or
	 * transaction opened, so a consume landing between that check and the purchase
	 * branch's delete() booked against a stock entry the undo then removed.
	 *
	 * Connection B stands in for the concurrent consume: it takes the same advisory lock
	 * UndoBooking() itself now takes, so the undo subprocess started afterwards queues
	 * behind it exactly as it would behind a real in-flight consume transaction. B then
	 * performs the consume's writes directly (this harness has one PDO per process, so a
	 * second connection cannot drive StockService's own singleton - see the class
	 * comment) and commits, and only then does the queued undo proceed.
	 *
	 * Before the fix (guard read before any lock, checked against
	 * services/StockService.php:2559 on master), the undo already has its own
	 * (unlocked) view of "no subsequent booking" by the time it reaches this point and
	 * proceeds to delete the stock entry regardless of what connection B just committed -
	 * this test's assertion fails because the response is 204 and the consume booking
	 * this test asserts survives is instead orphaned against a deleted entry. Run
	 * `run-suite.sh <wt> <sfx> stockcoverage` (stockconcurrency uses the same phase) with
	 * PostgresDialect::LockProductStock() reverted to a no-op to see it fail with:
	 * "Failed asserting that 400 matches expected 204" is not what happens - the undo
	 * instead SUCCEEDS (204) where this test expects a refusal, i.e. the assertion
	 * `self::assertSame(400, ...)` fails with the actual value 204.
	 */
	#[Depends('testCreatesTheSubprocessApiKey')]
	public function testUndoIsRefusedWhenAConcurrentConsumeCommitsWhileItWaitsOnTheLock(): void
	{
		$productId = self::insertProduct('Concurrency Undo Vs Consume');

		$purchaseResponse = self::$stock->AddProduct(self::request('POST', [
			'amount' => 4,
			'best_before_date' => self::FAR_FUTURE_DATE,
			'purchased_date' => self::PAST_DATE,
		]), new Response(), ['productId' => $productId]);
		self::assertSame(200, $purchaseResponse->getStatusCode(), 'setup: purchase must succeed: ' . (string)$purchaseResponse->getBody());
		$purchaseBooking = json_decode((string)$purchaseResponse->getBody(), true)[0];
		$bookingId = (int)$purchaseBooking['id'];

		$stockRow = self::$db->query('SELECT id, stock_id FROM stock WHERE product_id = ' . $productId)->fetch(PDO::FETCH_ASSOC);
		self::assertIsArray($stockRow, 'setup: the purchase created a stock row');

		$connB = self::secondConnection();
		$connB->beginTransaction();
		$connB->prepare('SELECT pg_advisory_xact_lock(?, ?)')->execute([PostgresDialect::STOCK_BOOKING_ADVISORY_LOCK_CLASS, $productId]);

		$subprocess = self::startSubprocess('POST', '/api/stock/bookings/' . $bookingId . '/undo');

		self::waitForAdvisoryWaiter($productId);

		// Connection B's competing booking: a one-unit consume of the same entry,
		// committed while the undo above is queued behind B's lock.
		$connB->prepare(
			"INSERT INTO stock_log (product_id, amount, best_before_date, purchased_date, used_date, stock_id, transaction_type, price, user_id) "
			. "VALUES (?, -1, ?, ?, current_date, ?, 'consume', 0, 9600)"
		)->execute([$productId, self::FAR_FUTURE_DATE, self::PAST_DATE, $stockRow['stock_id']]);
		$connB->prepare('UPDATE stock SET amount = amount - 1 WHERE id = ?')->execute([$stockRow['id']]);
		$connB->commit();

		$result = self::finishSubprocess($subprocess);

		self::assertSame(400, $result['status'], 'The undo is refused once, under the lock, it sees the committed consume: ' . $result['body']);

		$undoneFlag = self::$db->prepare('SELECT undone FROM stock_log WHERE id = ?');
		$undoneFlag->execute([$bookingId]);
		self::assertSame(0, (int)$undoneFlag->fetchColumn(), 'The purchase booking is still live - the refused undo touched nothing');
		self::assertSame(3.0, self::stockAmount($productId), 'and the only change to stock is the one unit connection B consumed');
	}

	// ------------------------------------------------------------------------------
	// 2. Consume vs consume of the last units (services/StockService.php ConsumeProduct())
	// ------------------------------------------------------------------------------

	/**
	 * Reproduces the interleaving issue #458 describes for ConsumeProduct(): the
	 * aggregated-amount check used to run against a read taken before any lock or
	 * transaction opened, so two concurrent consumes of the same (small) stock could both
	 * read enough to satisfy their own request and both proceed.
	 *
	 * Connection B stands in for the first consume, which takes all two units and commits
	 * while the subprocess's consume of the same two units is queued behind B's lock.
	 * Before the fix, the subprocess's amount check ran unlocked against the two units
	 * that were about to be consumed out from under it and it would succeed (200) rather
	 * than being refused - this test's `self::assertSame(400, ...)` would fail with the
	 * actual value 200, and stock_log would carry two consume bookings for a product that
	 * was only ever stocked twice.
	 */
	#[Depends('testCreatesTheSubprocessApiKey')]
	public function testSecondConsumeOfTheLastUnitsIsRefusedOnceTheFirstHasCommitted(): void
	{
		$productId = self::insertProduct('Concurrency Consume Vs Consume');

		$purchaseResponse = self::$stock->AddProduct(self::request('POST', [
			'amount' => 2,
			'best_before_date' => self::FAR_FUTURE_DATE,
			'purchased_date' => self::PAST_DATE,
		]), new Response(), ['productId' => $productId]);
		self::assertSame(200, $purchaseResponse->getStatusCode(), 'setup: purchase must succeed: ' . (string)$purchaseResponse->getBody());

		$stockRow = self::$db->query('SELECT id, stock_id FROM stock WHERE product_id = ' . $productId)->fetch(PDO::FETCH_ASSOC);
		self::assertIsArray($stockRow, 'setup: the purchase created a stock row');

		$connB = self::secondConnection();
		$connB->beginTransaction();
		$connB->prepare('SELECT pg_advisory_xact_lock(?, ?)')->execute([PostgresDialect::STOCK_BOOKING_ADVISORY_LOCK_CLASS, $productId]);

		// The subprocess tries to consume everything that was in stock at the time this
		// test set up its fixture - exactly what connection B is about to take first.
		$subprocess = self::startSubprocess('POST', '/api/stock/products/' . $productId . '/consume', ['amount' => 2]);

		self::waitForAdvisoryWaiter($productId);

		// Connection B's competing booking: the first consume, taking the whole entry.
		$connB->prepare(
			"INSERT INTO stock_log (product_id, amount, best_before_date, purchased_date, used_date, stock_id, transaction_type, price, user_id) "
			. "VALUES (?, -2, ?, ?, current_date, ?, 'consume', 0, 9600)"
		)->execute([$productId, self::FAR_FUTURE_DATE, self::PAST_DATE, $stockRow['stock_id']]);
		$connB->prepare('DELETE FROM stock WHERE id = ?')->execute([$stockRow['id']]);
		$connB->commit();

		$result = self::finishSubprocess($subprocess);

		self::assertSame(400, $result['status'], 'The second consume is refused once, under the lock, it sees nothing left to take: ' . $result['body']);

		$totalConsumed = self::$db->prepare("SELECT COALESCE(SUM(amount), 0) FROM stock_log WHERE product_id = ? AND transaction_type = 'consume'");
		$totalConsumed->execute([$productId]);
		self::assertSame(-2.0, (float)$totalConsumed->fetchColumn(), 'Only connection B\'s consume booked - the refused one wrote nothing');
		self::assertSame(0.0, self::stockAmount($productId), 'and stock never goes negative or is double-deleted');
	}

	// ------------------------------------------------------------------------------
	// 3. Lock ordering for a multi-product path (RecipesService::ConsumeRecipe())
	// ------------------------------------------------------------------------------

	/**
	 * ConsumeRecipe() consumes every ingredient product in one transaction and, per issue
	 * #458, locks all of them upfront in ascending product id order specifically so that
	 * two overlapping multi-product bookings cannot each hold a lock the other needs and
	 * deadlock. Two real concurrent recipe consumes reliably contending for the same two
	 * products is not a deterministic setup (it depends on OS scheduling actually
	 * interleaving them at the right instant), so this test isolates the property that
	 * actually matters: a recipe consume that reaches its second ingredient's lock while
	 * another booking already holds it waits for that lock and then completes correctly,
	 * rather than deadlocking or writing a partial result.
	 *
	 * Connection B holds the *second* (higher id) ingredient's lock before the recipe
	 * consume starts. If ConsumeRecipe() locked ingredients in whatever order
	 * recipes_pos happens to list them (here, deliberately the descending id order) rather
	 * than sorting first, it would acquire the lower id product's lock, then block on the
	 * higher id one exactly as it does here - so this alone would not distinguish sorted
	 * from unsorted locking. What it does prove deterministically is the second half of
	 * the deadlock argument: once a recipe consume is queued behind a lock taken by
	 * another connection, releasing that lock lets it complete correctly rather than
	 * wedging, which is the failure mode a real deadlock (whichever order produced it)
	 * would show as a Postgres "deadlock detected" error surfacing as a 500 instead of
	 * this test's expected 200.
	 */
	#[Depends('testCreatesTheSubprocessApiKey')]
	public function testRecipeConsumeCompletesAfterQueuingBehindAnIngredientLock(): void
	{
		$productLow = self::insertProduct('Concurrency Recipe Ingredient A');
		$productHigh = self::insertProduct('Concurrency Recipe Ingredient B');
		self::assertLessThan($productHigh, $productLow, 'setup: ids are in the expected ascending order');

		foreach ([$productLow, $productHigh] as $productId)
		{
			$purchaseResponse = self::$stock->AddProduct(self::request('POST', [
				'amount' => 5,
				'best_before_date' => self::FAR_FUTURE_DATE,
				'purchased_date' => self::PAST_DATE,
			]), new Response(), ['productId' => $productId]);
			self::assertSame(200, $purchaseResponse->getStatusCode(), 'setup: purchase must succeed: ' . (string)$purchaseResponse->getBody());
		}

		$recipeStatement = self::$db->prepare('INSERT INTO recipes (name) VALUES (?) RETURNING id');
		$recipeStatement->execute(['Concurrency Recipe']);
		$recipeId = (int)$recipeStatement->fetchColumn();

		// Listed in descending product id order on purpose - see the method comment.
		$positionStatement = self::$db->prepare('INSERT INTO recipes_pos (recipe_id, product_id, amount) VALUES (?, ?, 1)');
		$positionStatement->execute([$recipeId, $productHigh]);
		$positionStatement->execute([$recipeId, $productLow]);

		$connB = self::secondConnection();
		$connB->beginTransaction();
		$connB->prepare('SELECT pg_advisory_xact_lock(?, ?)')->execute([PostgresDialect::STOCK_BOOKING_ADVISORY_LOCK_CLASS, $productHigh]);

		$subprocess = self::startSubprocess('POST', '/api/recipes/' . $recipeId . '/consume');

		self::waitForAdvisoryWaiter($productHigh);

		// Nothing else to do: releasing the lock is the whole point. Committing an empty
		// transaction of B's own is enough to give the queued consume the lock back.
		$connB->commit();

		$result = self::finishSubprocess($subprocess);

		self::assertSame(204, $result['status'], 'The recipe consume completes once its queued ingredient lock is released, rather than deadlocking: ' . $result['body']);
		self::assertSame(4.0, self::stockAmount($productLow), 'Both ingredients were consumed once each');
		self::assertSame(4.0, self::stockAmount($productHigh), 'Both ingredients were consumed once each');
	}

	// ------------------------------------------------------------------------------
	// 4. The re-checks the lock exists to make honest: each of these throws only
	// because it re-read fresh state after the lock rather than trusting what was read
	// before it. Same two-connection pattern as above; each scenario's own comment names
	// the exact services/StockService.php line its refusal reaches.
	// ------------------------------------------------------------------------------

	/**
	 * EditStockEntry() fetches the row once before opening its transaction (to learn the
	 * product id to lock), then re-fetches it under the lock and refuses if it is gone
	 * (StockService.php:799) rather than trusting the first, pre-lock read. Connection B
	 * removes the entry outright while the edit is queued behind B's lock.
	 */
	#[Depends('testCreatesTheSubprocessApiKey')]
	public function testEditStockEntryFindsTheRowGoneAfterQueuingBehindALock(): void
	{
		$productId = self::insertProduct('Concurrency Edit Row Vanished');

		$purchaseResponse = self::$stock->AddProduct(self::request('POST', [
			'amount' => 1,
			'best_before_date' => self::FAR_FUTURE_DATE,
			'purchased_date' => self::PAST_DATE,
		]), new Response(), ['productId' => $productId]);
		self::assertSame(200, $purchaseResponse->getStatusCode(), 'setup: purchase must succeed: ' . (string)$purchaseResponse->getBody());

		$stockRow = self::$db->query('SELECT id FROM stock WHERE product_id = ' . $productId)->fetch(PDO::FETCH_ASSOC);
		self::assertIsArray($stockRow, 'setup: the purchase created a stock row');
		$entryId = (int)$stockRow['id'];

		$destination = (int)self::$db->query("INSERT INTO locations (name) VALUES ('Concurrent edit target') RETURNING id")->fetchColumn();
		$connB = self::secondConnection();
		$connB->beginTransaction();
		$connB->prepare('SELECT pg_advisory_xact_lock(?, ?)')->execute([PostgresDialect::STOCK_BOOKING_ADVISORY_LOCK_CLASS, $productId]);

		$subprocess = self::startSubprocess('PUT', '/api/stock/entry/' . $entryId, ['amount' => 1, 'location_id' => $destination]);

		self::waitForAdvisoryWaiter($productId);

		$connB->prepare('DELETE FROM stock WHERE id = ?')->execute([$entryId]);
		$connB->prepare('DELETE FROM locations WHERE id = ?')->execute([$destination]);
		$connB->commit();

		$result = self::finishSubprocess($subprocess);

		self::assertSame(400, $result['status'], 'The edit is refused once, under the lock, it finds the row gone: ' . $result['body']);
		self::assertSame(['error_message' => 'Stock does not exist'], json_decode($result['body'], true));
	}

	/**
	 * MeasureStockEntry() re-fetches its row under the lock the same way EditStockEntry()
	 * does, and refuses if it is gone (StockService.php:933). Connection B removes the
	 * entry outright while the measurement is queued behind B's lock.
	 */
	#[Depends('testCreatesTheSubprocessApiKey')]
	public function testMeasureStockEntryFindsTheRowGoneAfterQueuingBehindALock(): void
	{
		$productId = self::insertProduct('Concurrency Measure Row Vanished');

		$purchaseResponse = self::$stock->AddProduct(self::request('POST', [
			'amount' => 1,
			'best_before_date' => self::FAR_FUTURE_DATE,
			'purchased_date' => self::PAST_DATE,
		]), new Response(), ['productId' => $productId]);
		self::assertSame(200, $purchaseResponse->getStatusCode(), 'setup: purchase must succeed: ' . (string)$purchaseResponse->getBody());

		$stockRow = self::$db->query('SELECT id FROM stock WHERE product_id = ' . $productId)->fetch(PDO::FETCH_ASSOC);
		self::assertIsArray($stockRow, 'setup: the purchase created a stock row');
		$entryId = (int)$stockRow['id'];

		$openResponse = self::$stock->OpenProduct(self::request('POST', ['amount' => 1]), new Response(), ['productId' => $productId]);
		self::assertSame(200, $openResponse->getStatusCode(), 'setup: opening the one unit must succeed: ' . (string)$openResponse->getBody());

		$connB = self::secondConnection();
		$connB->beginTransaction();
		$connB->prepare('SELECT pg_advisory_xact_lock(?, ?)')->execute([PostgresDialect::STOCK_BOOKING_ADVISORY_LOCK_CLASS, $productId]);

		$subprocess = self::startSubprocess('POST', '/api/stock/entry/' . $entryId . '/measure', ['amount' => 0.5, 'qu_id' => 2]);

		self::waitForAdvisoryWaiter($productId);

		$connB->prepare('DELETE FROM stock WHERE id = ?')->execute([$entryId]);
		$connB->commit();

		$result = self::finishSubprocess($subprocess);

		self::assertSame(400, $result['status'], 'The measurement is refused once, under the lock, it finds the row gone: ' . $result['body']);
	}

	/**
	 * WeighLocation() re-checks "who is stocked here" under the lock (StockService.php's
	 * WeighLocation, the "No product is stocked at this location" branch, :2523), because
	 * the product id it locked came from an unlocked read taken before the transaction
	 * opened. Connection B empties the vessel entirely while the weighing is queued
	 * behind B's lock on the product that used to be there.
	 */
	#[Depends('testCreatesTheSubprocessApiKey')]
	public function testWeighLocationFindsNoProductLeftAfterQueuingBehindALock(): void
	{
		$vesselId = self::insertVesselLocation();
		$productId = self::insertProduct('Concurrency Weigh Emptied');

		$purchaseResponse = self::$stock->AddProduct(self::request('POST', [
			'amount' => 3,
			'location_id' => $vesselId,
			'best_before_date' => self::FAR_FUTURE_DATE,
			'purchased_date' => self::PAST_DATE,
		]), new Response(), ['productId' => $productId]);
		self::assertSame(200, $purchaseResponse->getStatusCode(), 'setup: purchase must succeed: ' . (string)$purchaseResponse->getBody());

		$connB = self::secondConnection();
		$connB->beginTransaction();
		$connB->prepare('SELECT pg_advisory_xact_lock(?, ?)')->execute([PostgresDialect::STOCK_BOOKING_ADVISORY_LOCK_CLASS, $productId]);

		$subprocess = self::startSubprocess('POST', '/api/stock/locations/' . $vesselId . '/weigh', ['gross_amount' => 5]);

		self::waitForAdvisoryWaiter($productId);

		$connB->prepare('DELETE FROM stock WHERE product_id = ? AND location_id = ?')->execute([$productId, $vesselId]);
		$connB->commit();

		$result = self::finishSubprocess($subprocess);

		self::assertSame(400, $result['status'], 'The weighing is refused once, under the lock, the vessel is found empty: ' . $result['body']);
	}

	/**
	 * The other half of WeighLocation()'s recheck: "more than one product is stocked
	 * here" (:2527). Connection B stocks a second, different product at the same vessel
	 * while the weighing is queued behind B's lock on the first product.
	 */
	#[Depends('testCreatesTheSubprocessApiKey')]
	public function testWeighLocationFindsASecondProductAfterQueuingBehindALock(): void
	{
		$vesselId = self::insertVesselLocation();
		$productId = self::insertProduct('Concurrency Weigh Crowded');
		$otherProductId = self::insertProduct('Concurrency Weigh Crowded Other');

		$purchaseResponse = self::$stock->AddProduct(self::request('POST', [
			'amount' => 3,
			'location_id' => $vesselId,
			'best_before_date' => self::FAR_FUTURE_DATE,
			'purchased_date' => self::PAST_DATE,
		]), new Response(), ['productId' => $productId]);
		self::assertSame(200, $purchaseResponse->getStatusCode(), 'setup: purchase must succeed: ' . (string)$purchaseResponse->getBody());

		$connB = self::secondConnection();
		$connB->beginTransaction();
		$connB->prepare('SELECT pg_advisory_xact_lock(?, ?)')->execute([PostgresDialect::STOCK_BOOKING_ADVISORY_LOCK_CLASS, $productId]);

		$subprocess = self::startSubprocess('POST', '/api/stock/locations/' . $vesselId . '/weigh', ['gross_amount' => 5]);

		self::waitForAdvisoryWaiter($productId);

		$connB->prepare(
			'INSERT INTO stock (product_id, amount, stock_id, location_id, best_before_date, purchased_date) VALUES (?, 1, ?, ?, ?, ?)'
		)->execute([$otherProductId, 'concurrency-weigh-crowded-' . bin2hex(random_bytes(4)), $vesselId, self::FAR_FUTURE_DATE, self::PAST_DATE]);
		$connB->commit();

		$result = self::finishSubprocess($subprocess);

		self::assertSame(400, $result['status'], 'The weighing is refused once, under the lock, a second product is found stocked there: ' . $result['body']);
	}

	/**
	 * UndoBooking() re-fetches its own booking row under the lock and refuses if it is
	 * already undone (StockService.php:2625) - the second occurrence of "Booking does not
	 * exist or was already undone", reached only through the post-lock re-read (the first,
	 * at :2614/:2625's sibling before the lock, is what an ordinary already-undone booking
	 * hits without any race). Connection B undoes the booking itself - marking it undone
	 * and removing its stock entry, exactly what a genuine concurrent undo of the same
	 * booking would do - while this undo is queued behind B's lock.
	 */
	#[Depends('testCreatesTheSubprocessApiKey')]
	public function testUndoFindsTheBookingAlreadyUndoneAfterQueuingBehindALock(): void
	{
		$productId = self::insertProduct('Concurrency Double Undo');

		$purchaseResponse = self::$stock->AddProduct(self::request('POST', [
			'amount' => 2,
			'best_before_date' => self::FAR_FUTURE_DATE,
			'purchased_date' => self::PAST_DATE,
		]), new Response(), ['productId' => $productId]);
		self::assertSame(200, $purchaseResponse->getStatusCode(), 'setup: purchase must succeed: ' . (string)$purchaseResponse->getBody());
		$purchaseBooking = json_decode((string)$purchaseResponse->getBody(), true)[0];
		$bookingId = (int)$purchaseBooking['id'];
		$stockId = $purchaseBooking['stock_id'];

		$connB = self::secondConnection();
		$connB->beginTransaction();
		$connB->prepare('SELECT pg_advisory_xact_lock(?, ?)')->execute([PostgresDialect::STOCK_BOOKING_ADVISORY_LOCK_CLASS, $productId]);

		$subprocess = self::startSubprocess('POST', '/api/stock/bookings/' . $bookingId . '/undo');

		self::waitForAdvisoryWaiter($productId);

		$connB->prepare("UPDATE stock_log SET undone = 1, undone_timestamp = now() WHERE id = ?")->execute([$bookingId]);
		$connB->prepare('DELETE FROM stock WHERE stock_id = ?')->execute([$stockId]);
		$connB->commit();

		$result = self::finishSubprocess($subprocess);

		self::assertSame(400, $result['status'], 'The second undo is refused once, under the lock, it sees the booking already undone: ' . $result['body']);
	}

	/**
	 * DatabaseService::LockProductStock() refuses outright, rather than silently taking a
	 * lock that would protect nothing, when no transaction is open on the connection - see
	 * that method's own comment (DatabaseService.php:333). Called directly, no subprocess
	 * or second connection needed: this is a precondition check, not a race.
	 */
	// ------------------------------------------------------------------------------
	// 5. PR #471 follow-up (CodeRabbit review of the issue #458 fix): three more
	// read-then-write windows the initial fix left open, each with its own two-connection
	// or queue-then-release scenario.
	// ------------------------------------------------------------------------------

	/**
	 * CompactStockEntries() used to read stock_splits (total_amount, stock_id_group,
	 * id_group) before locking the product, then write that stale total under the lock.
	 * A booking that committed while compaction waited would be silently overwritten -
	 * stock.amount set back to a total that no longer includes what the booking consumed.
	 *
	 * Driven through compact-stock-subprocess-helper.php rather than an HTTP endpoint:
	 * every one of StockService's own callers (AddProduct, EditStockEntry, WeighLocation)
	 * already locks the product before calling CompactStockEntries(), so the stale read
	 * this fix closes cannot go stale when reached through any of them - the ambient lock
	 * already protects it, which is also why this scenario cannot be demonstrated failing
	 * through EditStockEntry or any other existing endpoint (verified: driving it that way
	 * passes identically with the fix reverted). CompactStockEntries() is public with a
	 * $productId = null sweep-every-product form, so it is called directly here exactly as
	 * a maintenance sweep or any future caller without its own lock would.
	 *
	 * Two identical-attribute stock rows are inserted directly (bypassing AddProduct's own
	 * auto-compaction, so they sit uncompacted exactly as a real split would).
	 */
	#[Depends('testCreatesTheSubprocessApiKey')]
	public function testCompactStockEntriesReflectsAConcurrentConsumeRatherThanAStaleTotal(): void
	{
		$productId = self::insertProduct('Concurrency Compact Stale Total');

		$stockIdA = 'concurrency-compact-a-' . bin2hex(random_bytes(4));
		$stockIdB = 'concurrency-compact-b-' . bin2hex(random_bytes(4));

		// Identical on every stock_splits GROUP BY column (product, dates, price, open
		// state, location, shopping location, note) so the two rows are one compactable
		// group, differing only in amount and stock_id.
		$insertStock = self::$db->prepare(
			'INSERT INTO stock (product_id, amount, stock_id, best_before_date, purchased_date, location_id) VALUES (?, ?, ?, ?, ?, ?)'
		);
		$insertStock->execute([$productId, 3, $stockIdA, self::NEVER_EXPIRES, self::PAST_DATE, self::$locationId]);
		$insertStock->execute([$productId, 5, $stockIdB, self::NEVER_EXPIRES, self::PAST_DATE, self::$locationId]);

		$connB = self::secondConnection();
		$connB->beginTransaction();
		$connB->prepare('SELECT pg_advisory_xact_lock(?, ?)')->execute([PostgresDialect::STOCK_BOOKING_ADVISORY_LOCK_CLASS, $productId]);

		$subprocess = self::startCompactSubprocess($productId);

		self::waitForAdvisoryWaiter($productId);

		// Connection B's competing booking: consumes 2 of entry B's 5 units while
		// compaction is queued behind B's lock.
		$connB->prepare('UPDATE stock SET amount = amount - 2 WHERE stock_id = ?')->execute([$stockIdB]);
		$connB->prepare(
			"INSERT INTO stock_log (product_id, amount, best_before_date, purchased_date, used_date, stock_id, transaction_type, price, user_id) VALUES (?, -2, ?, ?, current_date, ?, 'consume', 0, 9600)"
		)->execute([$productId, self::NEVER_EXPIRES, self::PAST_DATE, $stockIdB]);
		$connB->commit();

		$result = self::finishSubprocess($subprocess);

		self::assertSame(200, $result['status'], 'Compaction succeeds: ' . ($result['error_message'] ?? $result['body'] ?? ''));
		self::assertSame(6.0, self::stockAmount($productId), 'Compaction summed the entries as they stood after B\'s consume (3 + 3), not the stale pre-lock total (3 + 5 = 8)');

		$rowCount = (int)self::$db->query('SELECT COUNT(*) FROM stock WHERE product_id = ' . $productId)->fetchColumn();
		self::assertSame(1, $rowCount, 'The two entries compacted into one, as stock_splits still grouped them after B\'s amount-only change');
	}

	/**
	 * ConsumeProduct() and OpenProduct() with $allowSubproductSubstitution can read and
	 * write a sub product's own stock rows while only the parent's product id was locked,
	 * so a direct consume of the sub product raced them. SubstitutionLockSet() now locks
	 * the parent and every sub product together, upfront, before either reads anything.
	 *
	 * Connection B stands in for a direct consume of the sub product - the plain,
	 * non-substituting booking that would normally just lock the sub product's own id.
	 * The parent's substituting consume has to wait for that same lock as part of its
	 * upfront ascending pair, so it sees B's committed consume rather than a stale total,
	 * and refuses rather than reading past what B left.
	 */
	#[Depends('testCreatesTheSubprocessApiKey')]
	public function testSubstitutingConsumeIsSerialisedAgainstADirectConsumeOfTheSubProduct(): void
	{
		$parentId = self::insertProduct('Concurrency Substitution Parent');
		$subId = self::insertProduct('Concurrency Substitution Child');
		self::$db->prepare('UPDATE products SET parent_product_id = ? WHERE id = ?')->execute([$parentId, $subId]);

		$purchaseResponse = self::$stock->AddProduct(self::request('POST', [
			'amount' => 2,
			'best_before_date' => self::FAR_FUTURE_DATE,
			'purchased_date' => self::PAST_DATE,
		]), new Response(), ['productId' => $subId]);
		self::assertSame(200, $purchaseResponse->getStatusCode(), 'setup: purchasing the sub product must succeed: ' . (string)$purchaseResponse->getBody());

		$subStockRow = self::$db->query('SELECT stock_id FROM stock WHERE product_id = ' . $subId)->fetch(PDO::FETCH_ASSOC);
		self::assertIsArray($subStockRow, 'setup: the purchase created a stock row for the sub product');

		$connB = self::secondConnection();
		$connB->beginTransaction();
		// Locks only the sub product - exactly what a plain, non-substituting
		// ConsumeProduct($subId) would lock on its own.
		$connB->prepare('SELECT pg_advisory_xact_lock(?, ?)')->execute([PostgresDialect::STOCK_BOOKING_ADVISORY_LOCK_CLASS, $subId]);

		$subprocess = self::startSubprocess('POST', '/api/stock/products/' . $parentId . '/consume', [
			'amount' => 2,
			'allow_subproduct_substitution' => true,
		]);

		self::waitForAdvisoryWaiter($subId);

		// Connection B's competing booking: a direct consume of one unit of the sub
		// product, committed while the parent's substituting consume is queued behind B's
		// lock on that same sub product.
		$connB->prepare('UPDATE stock SET amount = amount - 1 WHERE stock_id = ?')->execute([$subStockRow['stock_id']]);
		$connB->prepare(
			"INSERT INTO stock_log (product_id, amount, best_before_date, purchased_date, used_date, stock_id, transaction_type, price, user_id) VALUES (?, -1, ?, ?, current_date, ?, 'consume', 0, 9600)"
		)->execute([$subId, self::FAR_FUTURE_DATE, self::PAST_DATE, $subStockRow['stock_id']]);
		$connB->commit();

		$result = self::finishSubprocess($subprocess);

		self::assertSame(400, $result['status'], 'The substituting consume is refused once, under the lock, only one unit is left to substitute: ' . $result['body']);
		self::assertSame(1.0, self::stockAmount($subId), 'Only connection B\'s one unit was consumed - the refused substituting consume drew nothing');
	}

	/**
	 * The other half of the substitution locking fix: OpenProduct()'s move_on_open
	 * transfer of a sub product entry, and any other caller that also locks a parent plus
	 * its sub products upfront (ascending), can only ever queue behind each other -  never
	 * deadlock - because both acquire the same lock set in the same order. Connection B
	 * holds that whole ascending pair (mimicking another substituting booking of the same
	 * family already in flight) while the open is queued, then releases it.
	 *
	 * PostgreSQL reports a real deadlock as SQLSTATE 40P01; its absence from the response
	 * (a clean 200) and the entry actually having moved is the assertion that no lock
	 * order inversion occurred.
	 */
	#[Depends('testCreatesTheSubprocessApiKey')]
	public function testOpenProductMoveOnOpenCompletesAfterQueuingBehindTheSubstitutionLockSet(): void
	{
		$targetLocationId = self::insertVesselLocation();
		$parentId = self::insertProduct('Concurrency Substitution Move Parent');
		$subId = self::insertProduct('Concurrency Substitution Move Child');
		self::$db->prepare('UPDATE products SET parent_product_id = ? WHERE id = ?')->execute([$parentId, $subId]);
		self::$db->prepare('UPDATE products SET move_on_open = 1, default_consume_location_id = ? WHERE id = ?')->execute([$targetLocationId, $parentId]);

		$purchaseResponse = self::$stock->AddProduct(self::request('POST', [
			'amount' => 1,
			'location_id' => self::$locationId,
			'best_before_date' => self::FAR_FUTURE_DATE,
			'purchased_date' => self::PAST_DATE,
		]), new Response(), ['productId' => $subId]);
		self::assertSame(200, $purchaseResponse->getStatusCode(), 'setup: purchasing the sub product must succeed: ' . (string)$purchaseResponse->getBody());
		$subStockRow = self::$db->query('SELECT stock_id FROM stock WHERE product_id = ' . $subId)->fetch(PDO::FETCH_ASSOC);
		self::assertIsArray($subStockRow, 'setup: the purchase created a stock row for the sub product');

		$connB = self::secondConnection();
		$connB->beginTransaction();
		$lockSet = [$parentId, $subId];
		sort($lockSet);
		foreach ($lockSet as $lockedId)
		{
			$connB->prepare('SELECT pg_advisory_xact_lock(?, ?)')->execute([PostgresDialect::STOCK_BOOKING_ADVISORY_LOCK_CLASS, $lockedId]);
		}

		$subprocess = self::startSubprocess('POST', '/api/stock/products/' . $parentId . '/open', [
			'amount' => 1,
			'stock_entry_id' => $subStockRow['stock_id'],
			'allow_subproduct_substitution' => true,
		]);

		self::waitForAdvisoryWaiter($lockSet[0]);

		// Nothing else to do: releasing the ascending pair is the whole point, exactly as
		// in the recipe lock-ordering test above.
		$connB->commit();

		$result = self::finishSubprocess($subprocess);

		self::assertSame(200, $result['status'], 'The open (and its move_on_open transfer) completes once the queued lock set is released, rather than deadlocking: ' . $result['body']);
		self::assertStringNotContainsString('40P01', $result['body'] . $result['stderr'], 'no PostgreSQL deadlock was detected on either side');

		$movedRow = self::$db->query('SELECT location_id, open FROM stock WHERE stock_id = \'' . $subStockRow['stock_id'] . '\'')->fetch(PDO::FETCH_ASSOC);
		self::assertSame($targetLocationId, (int)$movedRow['location_id'], 'The sub product entry moved to the parent\'s default consume location');
		self::assertSame(1, (int)$movedRow['open'], 'and was opened');
	}

	/**
	 * ConsumeRecipe() used to compute each ingredient's capped consume amount from
	 * recipes_pos_resolved read before the lock. A concurrent consume that shrinks an
	 * ingredient's stock while the recipe waits on the lock left the cap based on a stock
	 * level that no longer existed: the recipe would then ask ConsumeProduct() for more
	 * than was actually left, and ConsumeProduct()'s own (already lock-protected) amount
	 * check would refuse it - failing the *whole* recipe consume over one ingredient whose
	 * shortfall the recipe's own capping was supposed to absorb.
	 */
	#[Depends('testCreatesTheSubprocessApiKey')]
	public function testConsumeRecipeCapsToStockLeftAfterAConcurrentConsumeRatherThanFailing(): void
	{
		$ingredientId = self::insertProduct('Concurrency Recipe Cap Ingredient');

		$purchaseResponse = self::$stock->AddProduct(self::request('POST', [
			'amount' => 3,
			'best_before_date' => self::FAR_FUTURE_DATE,
			'purchased_date' => self::PAST_DATE,
		]), new Response(), ['productId' => $ingredientId]);
		self::assertSame(200, $purchaseResponse->getStatusCode(), 'setup: purchase must succeed: ' . (string)$purchaseResponse->getBody());
		$stockRow = self::$db->query('SELECT stock_id FROM stock WHERE product_id = ' . $ingredientId)->fetch(PDO::FETCH_ASSOC);
		self::assertIsArray($stockRow, 'setup: the purchase created a stock row');

		$recipeStatement = self::$db->prepare('INSERT INTO recipes (name) VALUES (?) RETURNING id');
		$recipeStatement->execute(['Concurrency Recipe Cap']);
		$recipeId = (int)$recipeStatement->fetchColumn();
		// Wants 2, but connection B below leaves only 1 in stock before the recipe's own
		// lock-protected read runs.
		self::$db->prepare('INSERT INTO recipes_pos (recipe_id, product_id, amount) VALUES (?, ?, 2)')->execute([$recipeId, $ingredientId]);

		$connB = self::secondConnection();
		$connB->beginTransaction();
		$connB->prepare('SELECT pg_advisory_xact_lock(?, ?)')->execute([PostgresDialect::STOCK_BOOKING_ADVISORY_LOCK_CLASS, $ingredientId]);

		$subprocess = self::startSubprocess('POST', '/api/recipes/' . $recipeId . '/consume');

		self::waitForAdvisoryWaiter($ingredientId);

		// Connection B's competing booking: consumes 2 of the 3 units, leaving 1 - less
		// than the recipe's uncapped want of 2 - while the recipe consume is queued.
		$connB->prepare('UPDATE stock SET amount = amount - 2 WHERE stock_id = ?')->execute([$stockRow['stock_id']]);
		$connB->prepare(
			"INSERT INTO stock_log (product_id, amount, best_before_date, purchased_date, used_date, stock_id, transaction_type, price, user_id) VALUES (?, -2, ?, ?, current_date, ?, 'consume', 0, 9600)"
		)->execute([$ingredientId, self::FAR_FUTURE_DATE, self::PAST_DATE, $stockRow['stock_id']]);
		$connB->commit();

		$result = self::finishSubprocess($subprocess);

		self::assertSame(204, $result['status'], 'The recipe succeeds, capped to the one unit actually left, rather than failing over asking for the pre-lock amount of two: ' . $result['body']);
		self::assertSame(0.0, self::stockAmount($ingredientId), 'The recipe consumed exactly the one remaining unit - not two, and not zero');
	}

	/**
	 * ConsumeRecipe()'s upfront lock set used to be built from recipes_pos - the recipe's
	 * own positions only - while the consume loop reads recipes_pos_resolved, which joins
	 * recipes_nestings_resolved (db/pgsql/baseline/05_views_l3.sql) and so also includes a
	 * nested recipe's ingredients. A nested ingredient was therefore never in the upfront
	 * ascending set at all: it was locked later, inside that ingredient's own
	 * ConsumeProduct() call, in whatever order the loop happened to reach it - out of
	 * ascending order whenever the nested ingredient's product id is lower than an outer
	 * ingredient's, which is exactly the lock order inversion this whole scheme exists to
	 * prevent (coordinator review of 6092d2d7).
	 *
	 * The outer recipe's own ingredient is given the higher product id and the nested
	 * recipe's ingredient the lower one. Connection B takes only the outer (high) id's lock
	 * first, then the recipe consume is started: with the fix, its single upfront
	 * LockProductsStock() call acquires the nested (low) id - uncontended - before it ever
	 * reaches the outer id, where it then queues behind connection B. So once the recipe's
	 * backend is observed queued on the outer lock, it must already hold the nested one -
	 * asserted directly via pg_locks (granted = true for that backend's pid), not inferred
	 * from whether a deadlock happened to occur. On the pre-fix lock set (recipes_pos alone,
	 * containing only the outer ingredient) the recipe queues on the same outer lock without
	 * ever having touched the nested one first, so this assertion fails deterministically -
	 * see the commit message for that failing run.
	 */
	#[Depends('testCreatesTheSubprocessApiKey')]
	public function testConsumeRecipeLocksANestedIngredientAscendingRatherThanInvertingTheOrder(): void
	{
		// Created in this order deliberately: the nested recipe's ingredient must have the
		// lower product id.
		$nestedIngredientId = self::insertProduct('Concurrency Nested Recipe Ingredient (low id)');
		$outerIngredientId = self::insertProduct('Concurrency Outer Recipe Ingredient (high id)');
		self::assertLessThan($outerIngredientId, $nestedIngredientId, 'setup: ids are in the expected ascending order');

		foreach ([$nestedIngredientId, $outerIngredientId] as $productId)
		{
			$purchaseResponse = self::$stock->AddProduct(self::request('POST', [
				'amount' => 2,
				'best_before_date' => self::FAR_FUTURE_DATE,
				'purchased_date' => self::PAST_DATE,
			]), new Response(), ['productId' => $productId]);
			self::assertSame(200, $purchaseResponse->getStatusCode(), 'setup: purchase must succeed: ' . (string)$purchaseResponse->getBody());
		}

		$nestedRecipeStatement = self::$db->prepare('INSERT INTO recipes (name) VALUES (?) RETURNING id');
		$nestedRecipeStatement->execute(['Concurrency Nested Recipe']);
		$nestedRecipeId = (int)$nestedRecipeStatement->fetchColumn();
		self::$db->prepare('INSERT INTO recipes_pos (recipe_id, product_id, amount) VALUES (?, ?, 1)')->execute([$nestedRecipeId, $nestedIngredientId]);

		$outerRecipeStatement = self::$db->prepare('INSERT INTO recipes (name) VALUES (?) RETURNING id');
		$outerRecipeStatement->execute(['Concurrency Outer Recipe']);
		$outerRecipeId = (int)$outerRecipeStatement->fetchColumn();
		self::$db->prepare('INSERT INTO recipes_pos (recipe_id, product_id, amount) VALUES (?, ?, 1)')->execute([$outerRecipeId, $outerIngredientId]);
		self::$db->prepare('INSERT INTO recipes_nestings (recipe_id, includes_recipe_id, servings) VALUES (?, ?, 1)')->execute([$outerRecipeId, $nestedRecipeId]);

		$connB = self::secondConnection();
		$connB->beginTransaction();
		// Only the outer (high) id - never the nested one - so the recipe subprocess's own
		// acquisition order is what determines whether it already holds the nested lock by
		// the time it queues here.
		$connB->prepare('SELECT pg_advisory_xact_lock(?, ?)')->execute([PostgresDialect::STOCK_BOOKING_ADVISORY_LOCK_CLASS, $outerIngredientId]);

		$subprocess = self::startSubprocess('POST', '/api/recipes/' . $outerRecipeId . '/consume');

		// Scoped to the outer id specifically - not "waiting on any advisory lock
		// cluster-wide" - so this can only match the recipe subprocess blocked on the
		// exact lock connection B holds, never an unrelated waiter. Returns that backend's
		// pid directly, reused below rather than re-derived from pg_stat_activity.
		$blockedPid = self::waitForAdvisoryWaiter($outerIngredientId);

		$holdsNestedLock = self::$db->prepare(
			'SELECT count(*) FROM pg_locks WHERE locktype = \'advisory\' AND classid = ? AND objid = ? AND granted AND pid = ?'
		);
		$holdsNestedLock->execute([PostgresDialect::STOCK_BOOKING_ADVISORY_LOCK_CLASS, $nestedIngredientId, $blockedPid]);
		self::assertGreaterThan(
			0,
			(int)$holdsNestedLock->fetchColumn(),
			'The recipe already holds the nested (low id) lock while queued on the outer (high id) one, proving the ascending set was acquired low-to-high rather than the nested id being locked late, out of order'
		);

		$connB->commit();

		$result = self::finishSubprocess($subprocess);

		self::assertSame(204, $result['status'], 'The recipe completes once connection B releases the outer lock it was queued on: ' . $result['body']);
		self::assertSame(1.0, self::stockAmount($nestedIngredientId), 'The nested ingredient was consumed once');
		self::assertSame(1.0, self::stockAmount($outerIngredientId), 'The outer ingredient was consumed once');
	}

	public function testLockProductStockOutsideATransactionThrowsLogicException(): void
	{
		self::assertFalse(self::$db->inTransaction(), 'precondition: no transaction is open on the schema connection');

		$productId = self::insertProduct('Concurrency Lock Guard');

		$this->expectException(\LogicException::class);
		$this->expectExceptionMessage('LockProductStock() requires a transaction already open');

		DatabaseService::GetInstance()->LockProductStock($productId);
	}

	/**
	 * Creates the API key request-subprocess-helper.php authenticates the concurrency
	 * scenarios above with, and proves the subprocess path itself works before any test
	 * relies on it to demonstrate a lock interaction.
	 */
	public function testCreatesTheSubprocessApiKey(): void
	{
		$probe = self::finishSubprocess(self::startSubprocess('GET', '/api/stock'));
		self::assertSame(200, $probe['status'], 'The subprocess identity can read stock: ' . $probe['body']);
	}
	/** Wait for the request to conflict with this transaction, without timing guesses. */
	private static function waitForBlockedBy(int $pid): void
	{
		$statement = self::$db->prepare('SELECT count(*) FROM pg_locks WHERE NOT granted AND ? = ANY(pg_blocking_pids(pid))');
		$deadline = microtime(true) + 10;
		do
		{
			$statement->execute([$pid]);
			if ((int)$statement->fetchColumn() > 0) { return; }
			usleep(20000);
		} while (microtime(true) < $deadline);
		self::fail('The competing request did not wait for the held transaction');
	}

	public static function competingLocationReferences(): array
	{
		return [
			'stock alone' => [false],
			'stock and a minimum' => [true],
		];
	}

	#[DataProvider('competingLocationReferences')]
	public function testDeleteRaceReturnsTheWinningReferenceAfterItsPrecheckPassed(bool $withMinimum): void
	{
		$name = $withMinimum ? 'Minimum and stock delete race' : 'Stock delete race';
		$statement = self::$db->prepare('INSERT INTO locations (name) VALUES (?) RETURNING id');
		$statement->execute([$name]);
		$location = (int)$statement->fetchColumn();
		$product = self::insertProduct($name);
		$subprocess = null;
		DatabaseService::GetInstance()->InTransaction(function () use ($location, $product, $withMinimum, &$subprocess)
		{
			// These references commit together after the request has waited on the location.
			self::$db->exec('SELECT id FROM locations WHERE id=' . $location . ' FOR UPDATE');
			$subprocess = self::startSubprocess('DELETE', '/api/objects/locations/' . $location);
			self::waitForBlockedBy((int)self::$db->query('SELECT pg_backend_pid()')->fetchColumn());
			$response = self::$stock->AddProduct(self::request('POST', ['amount' => 2, 'best_before_date' => self::FAR_FUTURE_DATE, 'location_id' => $location]), new Response(), ['productId' => $product]);
			self::assertSame(200, $response->getStatusCode(), (string)$response->getBody());
			if ($withMinimum)
			{
				self::$db->prepare('INSERT INTO product_location_min_stock (product_id, location_id) VALUES (?, ?)')->execute([$product, $location]);
			}
		});
		$result = self::finishSubprocess($subprocess);
		self::assertSame(400, $result['status']);
		// #1181: committed stock takes precedence even if the minimum also blocks the delete.
		self::assertSame(['error_message' => 'Location has stock; move or consume it before deleting the location'], json_decode($result['body'], true));
		self::assertSame((int)$withMinimum, (int)self::$db->query('SELECT count(*) FROM product_location_min_stock WHERE location_id=' . $location)->fetchColumn());
		self::assertSame(2.0, self::stockAmount($product));
		self::assertSame(1, (int)self::$db->query('SELECT count(*) FROM locations WHERE id=' . $location)->fetchColumn());
	}

	public function testWaitingDeleteKeepsAReplacementWithTheSameLocationId(): void
	{
		$location = (int)self::$db->query("INSERT INTO locations (name) VALUES ('Original delete target') RETURNING id")->fetchColumn();
		$subprocess = null;
		DatabaseService::GetInstance()->InTransaction(function () use ($location, &$subprocess)
		{
			self::$db->prepare('SELECT id FROM locations WHERE id = ? FOR UPDATE')->execute([$location]);
			$subprocess = self::startSubprocess('DELETE', '/api/objects/locations/' . $location);
			self::waitForBlockedBy((int)self::$db->query('SELECT pg_backend_pid()')->fetchColumn());
			self::$db->prepare('DELETE FROM locations WHERE id = ?')->execute([$location]);
			self::$db->prepare("INSERT INTO locations (id, name) VALUES (?, 'Replacement location')")->execute([$location]);
		});

		$result = self::finishSubprocess($subprocess);
		self::assertSame(204, $result['status'], $result['body']);
		self::assertSame('Replacement location', self::$db->query('SELECT name FROM locations WHERE id = ' . $location)->fetchColumn());
	}

	public static function writesAfterLocationDeactivation(): array
	{
		return ['purchase' => ['purchase'], 'entry edit' => ['edit']];
	}

	#[DataProvider('writesAfterLocationDeactivation')]
	public function testStockWriteUsesTheSelectedLocationIfDeactivatedAfterTheActiveCheck(string $operation): void
	{
		$target = self::$db->prepare('INSERT INTO locations (name) VALUES (?) RETURNING id');
		$target->execute(["Deactivated during $operation"]);
		$location = (int)$target->fetchColumn();
		$product = self::insertProduct("$operation during deactivation");
		if ($operation === 'edit')
		{
			$source = self::$db->prepare("INSERT INTO stock (product_id, amount, stock_id, location_id) VALUES (?, 1, 'edit-deactivation', ?) RETURNING id");
			$source->execute([$product, self::$locationId]);
			$entryId = (int)$source->fetchColumn();
		}
		$peer = self::secondConnection();
		$peer->beginTransaction();
		try
		{
			$peer->prepare('SELECT pg_advisory_xact_lock(?, ?)')->execute([PostgresDialect::STOCK_BOOKING_ADVISORY_LOCK_CLASS, $product]);
			$subprocess = $operation === 'edit'
				? self::startSubprocess('PUT', "/api/stock/entry/$entryId", ['amount' => 1, 'location_id' => $location])
				: self::startSubprocess('POST', '/api/stock/products/' . $product . '/add', [
				'amount' => 2, 'location_id' => $location, 'best_before_date' => self::FAR_FUTURE_DATE, 'stock_label_type' => 2,
			]);
			self::waitForAdvisoryWaiter($product);
			$peer->prepare('UPDATE locations SET active = 0 WHERE id = ?')->execute([$location]);
			$peer->commit();
			$result = self::finishSubprocess($subprocess);
			self::assertSame(200, $result['status'], $result['body']);
			$stock = self::$db->query("SELECT location_id FROM stock WHERE product_id = $product ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
			$log = self::$db->query("SELECT location_id FROM stock_log WHERE product_id = $product ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
			self::assertSame($operation === 'edit' ? [$location] : [$location, $location], $stock);
			self::assertSame($operation === 'edit' ? [self::$locationId, $location] : [$location, $location], $log);
		}
		finally
		{
			if ($peer->inTransaction()) { $peer->rollBack(); }
		}
	}

	private static function stockWriteState(): array
	{
		$state = [];
		foreach (['stock', 'stock_log', 'stock_row_lots', 'stock_booking_lots', 'outbox'] as $table)
		{
			$state[$table] = self::$db->query("SELECT * FROM $table ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
		}
		return $state;
	}

	public static function defaultLocationDeletionCases(): array
	{
		return [
			'split a null-location entry' => ['open', true, 'Location does not exist'],
			'restore null history' => ['undo', true, 'Location does not exist'],
			'restore the deleted historical location' => ['undo', false, 'Cannot undo booking: original location no longer exists'],
		];
	}

	#[DataProvider('defaultLocationDeletionCases')]
	public function testDefaultLocationDeletionDuringStockWrite(string $operation, bool $nullLocation, string $expectedMessage): void
	{
		$product = self::insertProduct("Default deletion $operation " . (int)$nullLocation);
		$oldDefault = (int)self::$db->query("INSERT INTO locations (name) VALUES ('Former default') RETURNING id")->fetchColumn();
		self::$db->prepare('UPDATE products SET location_id = ? WHERE id = ?')->execute([$oldDefault, $product]);
		$purchase = self::$stock->AddProduct(self::request('POST', ['amount' => 2, 'best_before_date' => self::FAR_FUTURE_DATE]), new Response(), ['productId' => $product]);
		self::assertSame(200, $purchase->getStatusCode(), (string)$purchase->getBody());

		if ($operation === 'open')
		{
			// Imported stock can retain a null location. Opening one unit inserts the unopened remainder.
			self::$db->prepare('UPDATE stock SET location_id = NULL WHERE product_id = ?')->execute([$product]);
			$path = "/api/stock/products/$product/open";
			$body = ['amount' => 1];
			$headers = ['Idempotency-Key' => 'open-default-deletion'];
		}
		else
		{
			$consume = self::$stock->ConsumeProduct(self::request('POST', ['amount' => 2]), new Response(), ['productId' => $product]);
			self::assertSame(200, $consume->getStatusCode(), (string)$consume->getBody());
			$booking = (int)json_decode((string)$consume->getBody(), true)[0]['id'];
			if ($nullLocation)
			{
				self::$db->prepare('UPDATE stock_log SET location_id = NULL, stock_row_id = NULL WHERE id = ?')->execute([$booking]);
			}
			$path = "/api/stock/bookings/$booking/undo";
			$body = null;
			$headers = [];
		}

		$before = self::stockWriteState();
		$subprocess = DatabaseService::GetInstance()->InTransaction(function () use ($product, $oldDefault, $path, $body, $headers)
		{
			// The request sees the former default until this transaction commits.
			self::$db->prepare('UPDATE products SET location_id = ? WHERE id = ?')->execute([self::$locationId, $product]);
			self::$db->prepare('DELETE FROM locations WHERE id = ?')->execute([$oldDefault]);
			$request = self::startSubprocess('POST', $path, $body, $headers);
			self::waitForBlockedBy((int)self::$db->query('SELECT pg_backend_pid()')->fetchColumn());
			return $request;
		});

		$result = self::finishSubprocess($subprocess);
		self::assertSame(400, $result['status'], $result['body']);
		self::assertSame($before, self::stockWriteState());
		self::assertSame(0, (int)self::$db->query("SELECT count(*) FROM stock_booking_idempotency_keys WHERE idempotency_key = 'open-default-deletion'")->fetchColumn());
		self::assertSame(['error_message' => $expectedMessage], json_decode($result['body'], true));
	}

	public static function invalidUndoSnapshots(): iterable
	{
		$snapshots = [
			'positive consume' => [1, null, null, null],
			'opened amount without unit' => [-1, 0.5, null, self::PAST_DATE],
			'unit without opened amount' => [-1, null, 2, self::PAST_DATE],
			'measured but unopened' => [-1, 0.5, 2, null],
			'measured amount within tolerance but not one' => [-1.00000000001, 0.5, 2, self::PAST_DATE],
		];
		foreach ($snapshots as $name => $snapshot)
		{
			yield "$name, fresh id" => [...$snapshot, false];
			yield "$name, free preferred id" => [...$snapshot, true];
		}
	}

	#[DataProvider('invalidUndoSnapshots')]
	public function testDefaultLocationDeletionDoesNotMaskInvalidUndoSnapshot(float $amount, ?float $openedAmount, ?int $openedUnit, ?string $openedDate, bool $preferId): void
	{
		$product = self::insertProduct('Historical consume ' . $this->dataName());
		$oldDefault = (int)self::$db->query("INSERT INTO locations (name) VALUES ('Invalid restore default') RETURNING id")->fetchColumn();
		self::$db->prepare('UPDATE products SET location_id = ? WHERE id = ?')->execute([$oldDefault, $product]);
		$history = self::$db->prepare("INSERT INTO stock_log
			(product_id, stock_id, transaction_type, amount, opened_amount, opened_qu_id, opened_date, user_id)
			VALUES (?, 'invalid-restore', 'consume', ?, ?, ?, ?, 9000) RETURNING id");
		$history->execute([$product, $amount, $openedAmount, $openedUnit, $openedDate]);
		$booking = (int)$history->fetchColumn();
		$preferred = $preferId ? (int)self::$db->query("SELECT nextval(pg_get_serial_sequence('stock', 'id'))")->fetchColumn() : null;
		self::$db->prepare('UPDATE stock_log SET location_id = NULL, stock_row_id = ? WHERE id = ?')->execute([$preferred, $booking]);
		$before = self::stockWriteState();

		$received = '';
		$subprocess = DatabaseService::GetInstance()->InTransaction(function () use ($product, $oldDefault, $booking, &$received)
		{
			self::$db->prepare('UPDATE products SET location_id = ? WHERE id = ?')->execute([self::$locationId, $product]);
			self::$db->prepare('DELETE FROM locations WHERE id = ?')->execute([$oldDefault]);
			$request = self::startSubprocess('POST', "/api/stock/bookings/$booking/undo");
			$blocked = self::$db->prepare('SELECT EXISTS (SELECT 1 FROM pg_locks WHERE NOT granted AND pg_backend_pid() = ANY(pg_blocking_pids(pid)))');
			$deadline = microtime(true) + 10;
			do
			{
				// A CHECK can reject the row before its location FK waits. Commit only after
				// the request has returned that error or reached the competing location lock.
				$received .= (string)$request->readLine(0.05);
				if (str_contains($received, '{"status"')) { return $request; }
				$blocked->execute();
				if ($blocked->fetchColumn()) { return $request; }
			} while (microtime(true) < $deadline);
			$request->abort();
			self::fail('The undo request neither completed nor waited for the default deletion');
		});

		$result = self::finishSubprocess($subprocess, $received);
		self::assertSame(400, $result['status'], $result['body']);
		self::assertSame($before, self::stockWriteState());
		self::assertSame(['error_message' => 'The database rejected this request - check that every value it carries suits the field it is for'], json_decode($result['body'], true));
	}

	public static function destinationWrites(): array
	{
		return ['split transfer' => ['transfer', 1], 'whole transfer' => ['transfer', 2], 'entry edit' => ['edit', 2]];
	}

	#[DataProvider('destinationWrites')]
	public function testStockWriteRollsBackWhenItsDestinationIsDeleted(string $operation, int $amount): void
	{
		$product = self::insertProduct("Destination deletion $operation $amount");
		$destination = (int)self::$db->query("INSERT INTO locations (name) VALUES ('Disappearing destination') RETURNING id")->fetchColumn();
		$purchase = self::$stock->AddProduct(self::request('POST', ['amount' => 2, 'best_before_date' => self::FAR_FUTURE_DATE]), new Response(), ['productId' => $product]);
		self::assertSame(200, $purchase->getStatusCode(), (string)$purchase->getBody());
		$before = self::stockWriteState();

		$subprocess = DatabaseService::GetInstance()->InTransaction(function () use ($product, $destination, $operation, $amount)
		{
			self::$db->prepare('DELETE FROM locations WHERE id = ?')->execute([$destination]);
			if ($operation === 'transfer')
			{
				$request = self::startSubprocess('POST', "/api/stock/products/$product/transfer", [
					'amount' => $amount, 'location_id_from' => self::$locationId, 'location_id_to' => $destination,
				], ['Idempotency-Key' => 'transfer-destination-deletion']);
			}
			else
			{
				$entryId = self::$db->query("SELECT id FROM stock WHERE product_id = $product")->fetchColumn();
				$request = self::startSubprocess('PUT', "/api/stock/entry/$entryId", ['amount' => $amount, 'location_id' => $destination]);
			}
			self::waitForBlockedBy((int)self::$db->query('SELECT pg_backend_pid()')->fetchColumn());
			return $request;
		});

		$result = self::finishSubprocess($subprocess);
		self::assertSame(400, $result['status'], $result['body']);
		self::assertSame($before, self::stockWriteState());
		self::assertSame(0, (int)self::$db->query("SELECT count(*) FROM stock_booking_idempotency_keys WHERE idempotency_key = 'transfer-destination-deletion'")->fetchColumn());
		self::assertSame(['error_message' => 'Location does not exist'], json_decode($result['body'], true));
	}

	public static function transferDestinationChanges(): array
	{
		return [
			'insufficient stock and deleted destination' => [2, true, 'Amount to be transferred cannot be > current stock amount at the source location'],
			'measured fraction and deleted destination' => [0.5, true, 'Cannot transfer a fraction of a measured container: weigh it instead (the working container flow), or transfer the whole container'],
			'whole measured entry and deactivated destination' => [1, false, null],
		];
	}

	#[DataProvider('transferDestinationChanges')]
	public function testTransferKeepsItsValidationOrderAfterTheActiveCheck(float $amount, bool $delete, ?string $expectedError): void
	{
		$product = self::insertProduct("Transfer after active check $amount");
		$location = self::$db->prepare('INSERT INTO locations (name) VALUES (?) RETURNING id');
		$location->execute(["Transfer destination $amount"]);
		$destination = (int)$location->fetchColumn();
		$purchase = self::$stock->AddProduct(self::request('POST', ['amount' => 1, 'best_before_date' => self::FAR_FUTURE_DATE]), new Response(), ['productId' => $product]);
		self::assertSame(200, $purchase->getStatusCode(), (string)$purchase->getBody());
		self::$db->prepare('UPDATE stock SET open = 1, opened_amount = 0.5, opened_qu_id = 2, opened_measured_at = now() WHERE product_id = ?')->execute([$product]);
		$before = self::stockWriteState();

		$subprocess = DatabaseService::GetInstance()->InTransaction(function () use ($product, $amount, $destination, $delete)
		{
			DatabaseService::GetInstance()->LockProductStock($product);
			$request = self::startSubprocess('POST', "/api/stock/products/$product/transfer", [
				'amount' => $amount, 'location_id_from' => self::$locationId, 'location_id_to' => $destination,
			]);
			self::waitForAdvisoryWaiter($product);
			$sql = $delete ? 'DELETE FROM locations WHERE id = ?' : 'UPDATE locations SET active = 0 WHERE id = ?';
			self::$db->prepare($sql)->execute([$destination]);
			return $request;
		});

		$result = self::finishSubprocess($subprocess);
		if ($expectedError !== null)
		{
			self::assertSame(400, $result['status'], $result['body']);
			self::assertSame(['error_message' => $expectedError], json_decode($result['body'], true));
			self::assertSame($before, self::stockWriteState());
			return;
		}

		self::assertSame(200, $result['status'], $result['body']);
		self::assertSame([$destination], self::$db->query("SELECT location_id FROM stock WHERE product_id = $product")->fetchAll(PDO::FETCH_COLUMN));
	}

	public static function locationKeyWrites(): array
	{
		return ['whole transfer' => ['transfer'], 'entry edit' => ['edit']];
	}

	public function testEditAppliesTheRequestedAmountAfterAConcurrentStockUnitRescale(): void
	{
		$product = self::insertProduct('Edit during stock unit rescale');
		$newUnit = (int)self::$db->query("INSERT INTO quantity_units (name, name_plural) VALUES ('Rescaled unit', 'Rescaled units') RETURNING id")->fetchColumn();
		self::$db->prepare('INSERT INTO quantity_unit_conversions (product_id, from_qu_id, to_qu_id, factor) VALUES (?, 2, ?, 2)')->execute([$product, $newUnit]);
		$purchase = self::$stock->AddProduct(self::request('POST', ['amount' => 2, 'price' => 6]), new Response(), ['productId' => $product]);
		self::assertSame(200, $purchase->getStatusCode(), (string)$purchase->getBody());
		$id = (int)self::$db->query("SELECT id FROM stock WHERE product_id = $product")->fetchColumn();
		$peer = self::secondConnection();
		$peer->beginTransaction();
		try
		{
			$peer->prepare('UPDATE products SET qu_id_stock = ? WHERE id = ?')->execute([$newUnit, $product]);
			self::assertSame([4.0, 3.0], $peer->query("SELECT amount, price FROM stock WHERE id = $id")->fetch(PDO::FETCH_NUM));
			// The amount is explicit in the new unit. An omitted price follows the conversion.
			$request = self::startSubprocess('PUT', "/api/stock/entry/$id", ['amount' => 2, 'note' => 'Checked']);
			self::waitForBlockedBy((int)$peer->query('SELECT pg_backend_pid()')->fetchColumn());
			$peer->commit();
		}
		finally
		{
			if ($peer->inTransaction()) { $peer->rollBack(); }
		}

		$result = self::finishSubprocess($request);
		self::assertSame(200, $result['status'], $result['body']);
		self::assertSame([2.0, 3.0, 'Checked'], self::$db->query("SELECT amount, price, note FROM stock WHERE id = $id")->fetch(PDO::FETCH_NUM));
		self::assertSame(2.0, self::$db->query("SELECT sum(amount) FROM stock_row_lots WHERE stock_row_id = $id")->fetchColumn());
		self::assertSame([['stock-edit-old', 4.0, 3.0], ['stock-edit-new', 2.0, 3.0]],
			self::$db->query("SELECT transaction_type, amount, price FROM stock_log WHERE stock_row_id = $id ORDER BY id")->fetchAll(PDO::FETCH_NUM));
		self::assertSame([], self::$db->query("SELECT * FROM stock_lineage_violations($product)")->fetchAll());
	}

	#[DataProvider('locationKeyWrites')]
	public function testStockWriteHoldsOnlyAKeyShareLockUntilItsTransactionCommits(string $operation): void
	{
		$product = self::insertProduct("$operation key share");
		$source = self::$db->prepare("INSERT INTO stock (product_id, amount, stock_id, location_id) VALUES (?, 1, 'transfer-key-share', ?) RETURNING id");
		$source->execute([$product, self::$locationId]);
		$sourceId = (int)$source->fetchColumn();
		$target = self::$db->prepare('INSERT INTO locations (name) VALUES (?) RETURNING id');
		$target->execute(["$operation key share"]);
		$destination = (int)$target->fetchColumn();
		$peer = self::secondConnection();
		$takeExclusive = $peer->prepare('SELECT id FROM locations WHERE id = ? FOR UPDATE NOWAIT');

		DatabaseService::GetInstance()->InTransaction(function () use ($operation, $sourceId, $destination, $peer, $takeExclusive)
		{
			if ($operation === 'edit')
			{
				$response = self::$stock->EditStockEntry(self::request('PUT', ['amount' => 1, 'location_id' => $destination]), new Response(), ['entryId' => $sourceId]);
				self::assertSame(200, $response->getStatusCode(), (string)$response->getBody());
			}
			else
			{
				$move = self::$db->prepare('SELECT payload FROM public.write_stock_transfer_destination(?, ?, NULL, NULL)');
				$move->execute([$sourceId, $destination]);
				self::assertSame((string)$sourceId, $move->fetchColumn());
			}

			$peer->beginTransaction();
			try
			{
				$nonKeyUpdate = $peer->prepare('SELECT id FROM locations WHERE id = ? FOR NO KEY UPDATE NOWAIT');
				$nonKeyUpdate->execute([$destination]);
				self::assertSame($destination, (int)$nonKeyUpdate->fetchColumn());

				try
				{
					$takeExclusive->execute([$destination]);
					self::fail("The peer acquired the destination for deletion during the $operation transaction");
				}
				catch (\PDOException $exception)
				{
					self::assertSame('55P03', $exception->errorInfo[0]);
				}
			}
			finally
			{
				$peer->rollBack();
			}
		});

		$peer->beginTransaction();
		try
		{
			$takeExclusive->execute([$destination]);
			self::assertSame($destination, (int)$takeExclusive->fetchColumn());
		}
		finally
		{
			$peer->rollBack();
		}
	}

	public static function purchaseLabelModes(): array
	{
		return ['single entry' => [0], 'entry per unit' => [2]];
	}

	#[DataProvider('purchaseLabelModes')]
	public function testPurchaseRaceWithCommittedDeletionIsReadableAndAtomic(int $labelType): void
	{
		$location = (int)self::$db->query("INSERT INTO locations(name) VALUES('Purchase race') RETURNING id")->fetchColumn();
		$product = self::insertProduct('Purchase race product ' . $labelType);
		$peer = self::secondConnection();
		$peer->beginTransaction();
		$peer->exec('DELETE FROM locations WHERE id=' . $location);
		$before = [];
		foreach (['stock', 'stock_log', 'outbox', 'labels', 'stock_booking_idempotency_keys'] as $table)
		{
			$before[$table] = self::$db->query('SELECT * FROM ' . $table . ' ORDER BY 1')->fetchAll(PDO::FETCH_ASSOC);
		}
		try
		{
			$subprocess = self::startSubprocess('POST', '/api/stock/products/' . $product . '/add', [
				'amount' => 2, 'best_before_date' => self::FAR_FUTURE_DATE, 'location_id' => $location, 'stock_label_type' => $labelType,
			], $labelType === 2 ? ['Idempotency-Key' => 'purchase-deletion-race'] : []);
			self::waitForBlockedBy((int)$peer->query('SELECT pg_backend_pid()')->fetchColumn());
			$peer->commit();
			$result = self::finishSubprocess($subprocess);
			self::assertSame(400, $result['status']);
			foreach ($before as $table => $rows)
			{
				self::assertSame($rows, self::$db->query('SELECT * FROM ' . $table . ' ORDER BY 1')->fetchAll(PDO::FETCH_ASSOC), $table . ' must not retain partial booking writes');
			}
			self::assertSame(['error_message' => 'Location does not exist'], json_decode($result['body'], true));
		}
		finally
		{
			if ($peer->inTransaction()) { $peer->rollBack(); }
		}
	}

}
