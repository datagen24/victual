<?php

namespace Victual\Tests\Pgsql;

use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Depends;
use Slim\Exception\HttpException;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Victual\Services\Time\Instant;
use Victual\Controllers\Api\StockApiController;
use Victual\Controllers\StockReportsController;
use Victual\Services\ApiKeyService;
use Victual\Services\DatabaseService;
use Victual\Services\Labels\LabelIdentityService;
use Victual\Services\StockReportsService;
use Victual\Services\StockService;
use Victual\Services\UsersService;
use Victual\Tests\Support\PgsqlSchemaTestCase;
use Victual\Tests\Support\StockLineage;
use Victual\Tests\Support\Subprocess;

/**
 * Plan 33's "Stock bookings" and "Stock reads and lists" rows, for the behaviour the
 * existing stock coverage does not reach: what each booking endpoint *refuses*, and that
 * a refusal leaves the ledger exactly as it found it.
 *
 * The happy paths of these endpoints are already asserted elsewhere and are not repeated
 * here: `.devtools/pgsql/rollback-tests.php` owns "a write failing halfway leaves no
 * partial row", `price-visibility-tests.php` owns price and cost redaction,
 * `average-price-tests.php`, `open-container-measurement-tests.php` and
 * `working-container-tests.php` own the plan 28/29 measurement arithmetic,
 * `tests/Pgsql/ContractTest.php` owns the response shapes and
 * `tests/Pgsql/WireContractTest.php` owns the `spoiled`/`is_aggregated_amount` boolean
 * contract. What none of them do is drive an endpoint with input it must reject, so the
 * validation arms of StockApiController and StockService were the largest uncovered
 * region of both files. Each refusal here is therefore paired with a before/after
 * comparison of every `stock` and `stock_log` row: "it answered 400" and "it wrote
 * nothing" are two different claims and only the second one catches a half-write.
 *
 * Controllers are called directly (RbacTest's pattern), so a permission refusal thrown by
 * User::CheckPermission() above HandleApiCall() arrives as a thrown HttpException rather
 * than a response - see expectStatus().
 *
 * Every date in the fixture graph is pinned. An unpinned best_before_date has already
 * flipped a golden file's JSON type with the calendar day in this repository, and the
 * overdue/expired shopping-list adders below select on exactly that column.
 */
class StockCoverageTest extends PgsqlSchemaTestCase
{
	/** Pinned far in the past, so the overdue and expired selections below are date-independent. */
	private const LONG_PAST_DATE = '2020-01-15';

	/** Pinned far in the future, so an entry carrying it is never due during a run. */
	private const FAR_FUTURE_DATE = '2035-06-30';

	/**
	 * ADR-0033's "never expires" sentinel (2026-09-27) - the only real date value
	 * migrations/0290.pgsql.sql's stock_splits admits as a merge candidate. FAR_FUTURE_DATE
	 * above is a real, finite date and is never merge-eligible; a fixture that needs
	 * CompactStockEntries() to actually merge two rows must use this one, or NULL, instead.
	 */
	private const NEVER_EXPIRES = '2999-12-31';

	/** Pinned in a month that is always over, so the spendings default range must exclude it. */
	private const CLOSED_MONTH_DATE = '2026-03-05';

	private static PDO $db;
	private static \DI\Container $container;
	private static StockApiController $stock;

	/** Fixture ids, filled by testCreatesFixtures() and read by every method after it. */
	private static array $ids = [];

	/** The API key the subprocess-driven scenarios at the bottom of this class act with. */
	private static string $apiKey = '';

	/**
	 * Builds the DI container and the StockApiController the tests call directly, and inserts the
	 * in-
	 * process caller (id 9000).
	 */
	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();

		self::$db = self::Pdo();
		self::$container = new \DI\Container();
		self::$container->set('view', new \Victual\Helpers\SlimBladeView(VICTUAL_ROOT_PATH . '/views', VICTUAL_DATAPATH));
		self::$container->set('UrlManager', new \Victual\Helpers\UrlManager(''));
		self::$stock = new StockApiController(self::$container);

		self::$db->exec("INSERT INTO users(id, username, password) VALUES (9000, 'stockcoverage-caller', 'fixture')");
	}

	// ------------------------------------------------------------------------------
	// Helpers
	// ------------------------------------------------------------------------------

	/**
	 * Builds a PSR-7 request for the stock controller: the HTTP method, an optional parsed JSON
	 * body
	 * (sent with a JSON content type) and an optional query string.
	 */
	private static function request(string $method = 'GET', $body = null, array $query = [])
	{
		$uri = 'http://localhost/api' . (empty($query) ? '' : ('?' . http_build_query($query)));
		$request = (new ServerRequestFactory())->createServerRequest($method, $uri);

		if ($body !== null)
		{
			$request = $request->withParsedBody($body)->withHeader('Content-Type', 'application/json');
		}

		return $request;
	}

	/**
	 * Replaces the in-process caller's permissions and roles with exactly the named permissions.
	 */
	private static function grant(array $names): void
	{
		self::$db->exec('DELETE FROM user_permissions WHERE user_id = 9000; DELETE FROM user_roles WHERE user_id = 9000');
		$statement = self::$db->prepare('INSERT INTO user_permissions (user_id, permission_id) SELECT 9000, id FROM permission_hierarchy WHERE name = ?');

		foreach ($names as $name)
		{
			$statement->execute([$name]);
		}
	}

	/** The leaves every method other than the permission-refusal ones acts with. */
	private static function grantStockAndList(): void
	{
		self::grant([
			'STOCK_VIEW', 'STOCK_PURCHASE', 'STOCK_CONSUME', 'STOCK_OPEN', 'STOCK_TRANSFER',
			'STOCK_INVENTORY', 'STOCK_EDIT', 'STOCK_PRICES_VIEW',
			'SHOPPINGLIST_ITEMS_ADD', 'SHOPPINGLIST_ITEMS_DELETE',
		]);
	}

	/**
	 * Every column of every `stock` and `stock_log` row, in id order, as JSON. Compared
	 * before and after a refusal: a booking that half-wrote, wrote a log row without a
	 * stock row, or merely bumped an amount shows up as a different string.
	 */
	private static function ledger(): string
	{
		return json_encode([
			'stock' => self::$db->query('SELECT * FROM stock ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
			'stock_log' => self::$db->query('SELECT * FROM stock_log ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
		]);
	}

	/**
	 * Calls $work, recovering a thrown HttpException (a permission refusal raised above
	 * HandleApiCall()) into its status, and asserts the status. Returns the decoded body
	 * for a response that carries one.
	 */
	private function expectStatus(callable $work, int $expected, string $message): array
	{
		try
		{
			$response = $work();
			$actual = $response->getStatusCode();
			$body = (string)$response->getBody();
		}
		catch (HttpException $exception)
		{
			$actual = $exception->getCode();
			$body = $exception->getMessage();
		}

		self::assertSame($expected, $actual, "$message: expected $expected, got $actual ($body)");
		$decoded = json_decode($body, true);
		return is_array($decoded) ? $decoded : ['error_message' => $body];
	}

	/** Asserts $work is refused with $status AND that it wrote nothing to the ledger. */
	private function expectRefusalWithUntouchedLedger(callable $work, int $status, string $message): array
	{
		$before = self::ledger();
		$decoded = $this->expectStatus($work, $status, $message);
		self::assertSame($before, self::ledger(), "$message: the refusal must leave stock and stock_log unchanged");
		return $decoded;
	}

	/**
	 * Returns the total amount of the product currently held in the stock table, 0 when there is
	 * none.
	 */
	private static function stockAmount(int $productId): float
	{
		$statement = self::$db->prepare('SELECT COALESCE(SUM(amount), 0) FROM stock WHERE product_id = ?');
		$statement->execute([$productId]);
		return (float)$statement->fetchColumn();
	}

	/**
	 * Inserts a product at the pantry with quantity unit 2 for the purchase, stock, consume and
	 * price
	 * units, with $columns overriding any default, and returns its id.
	 */
	private static function insertProduct(string $name, array $columns = []): int
	{
		$columns = array_merge([
			'name' => $name,
			'location_id' => self::$ids['pantry'],
			'qu_id_purchase' => 2,
			'qu_id_stock' => 2,
			'qu_id_consume' => 2,
			'qu_id_price' => 2,
		], $columns);

		$names = implode(', ', array_keys($columns));
		$placeholders = implode(', ', array_fill(0, count($columns), '?'));
		$statement = self::$db->prepare("INSERT INTO products ($names) VALUES ($placeholders) RETURNING id");
		$statement->execute(array_values($columns));

		return (int)$statement->fetchColumn();
	}

	/** Inserts one row built from the column map and returns the new id. */
	private static function insertRow(string $table, array $columns): int
	{
		$names = implode(', ', array_keys($columns));
		$placeholders = implode(', ', array_fill(0, count($columns), '?'));
		$statement = self::$db->prepare("INSERT INTO $table ($names) VALUES ($placeholders) RETURNING id");
		$statement->execute(array_values($columns));

		return (int)$statement->fetchColumn();
	}

	// ------------------------------------------------------------------------------
	// Fixture graph
	// ------------------------------------------------------------------------------

	/**
	 * Grants the stock permissions and creates the locations, quantity units, shopping locations,
	 * product groups, shopping list, products, unit conversions and barcodes the other tests use,
	 * booking no stock.
	 */
	public function testCreatesFixtures(): void
	{
		self::grantStockAndList();

		self::$ids['pantry'] = self::insertRow('locations', ['name' => 'Coverage Pantry']);
		self::$ids['freezer'] = self::insertRow('locations', ['name' => 'Coverage Freezer', 'is_freezer' => 1]);
		self::$ids['gram'] = self::insertRow('quantity_units', ['name' => 'Coverage Gram', 'name_plural' => 'Coverage Grams']);
		self::$ids['kilogram'] = self::insertRow('quantity_units', ['name' => 'Coverage Kilogram', 'name_plural' => 'Coverage Kilograms']);
		self::$ids['vessel'] = self::insertRow('locations', ['name' => 'Coverage Vessel', 'tare_weight' => 120.0, 'tare_qu_id' => self::$ids['gram']]);
		self::$ids['grocer'] = self::insertRow('shopping_locations', ['name' => 'Coverage Grocer']);
		self::$ids['market'] = self::insertRow('shopping_locations', ['name' => 'Coverage Market']);
		self::$ids['group'] = self::insertRow('product_groups', ['name' => 'Coverage Group']);
		self::$ids['other_group'] = self::insertRow('product_groups', ['name' => 'Coverage Other Group']);
		self::$ids['second_list'] = self::insertRow('shopping_lists', ['name' => 'Coverage Second List']);

		self::$ids['staple'] = self::insertProduct('Coverage Staple', ['product_group_id' => self::$ids['group']]);
		self::$ids['spare'] = self::insertProduct('Coverage Spare', ['product_group_id' => self::$ids['other_group']]);
		self::$ids['zero_stock'] = self::insertProduct('Coverage Never Stocked');
		self::$ids['retired'] = self::insertProduct('Coverage Retired', ['active' => 0]);
		self::$ids['sealed'] = self::insertProduct('Coverage Sealed', ['disable_open' => 1]);
		self::$ids['forever'] = self::insertProduct('Coverage Forever', ['default_best_before_days' => -1]);
		self::$ids['twenty_days'] = self::insertProduct('Coverage Twenty Days', ['default_best_before_days' => 20]);
		self::$ids['freezable'] = self::insertProduct('Coverage Freezable', [
			'default_best_before_days_after_freezing' => -1,
			'default_best_before_days_after_thawing' => 3,
		]);
		self::$ids['jar'] = self::insertProduct('Coverage Jar', [
			'qu_id_purchase' => self::$ids['kilogram'],
			'qu_id_stock' => self::$ids['kilogram'],
			'qu_id_consume' => self::$ids['kilogram'],
			'qu_id_price' => self::$ids['kilogram'],
		]);
		self::$ids['bulk'] = self::insertProduct('Coverage Bulk Rice', [
			'location_id' => self::$ids['vessel'],
			'qu_id_purchase' => self::$ids['kilogram'],
			'qu_id_stock' => self::$ids['kilogram'],
			'qu_id_consume' => self::$ids['kilogram'],
			'qu_id_price' => self::$ids['kilogram'],
		]);
		self::$ids['understocked'] = self::insertProduct('Coverage Understocked', ['min_stock_amount' => 4]);
		self::$ids['overdue'] = self::insertProduct('Coverage Overdue', ['due_type' => 1]);
		self::$ids['expired'] = self::insertProduct('Coverage Expired', ['due_type' => 2]);

		// A gram reading has to reach the kilogram stock unit for these two products, or a
		// measurement of them is refused as unconvertible (ADR-0022 decision 3).
		$conversions = self::$db->prepare('INSERT INTO quantity_unit_conversions (from_qu_id, to_qu_id, factor, product_id) VALUES (?, ?, ?, ?)');
		$conversions->execute([self::$ids['gram'], self::$ids['kilogram'], 0.001, self::$ids['jar']]);
		$conversions->execute([self::$ids['gram'], self::$ids['kilogram'], 0.001, self::$ids['bulk']]);

		self::insertRow('product_barcodes', ['product_id' => self::$ids['staple'], 'barcode' => '4006381333931']);
		self::insertRow('product_barcodes', ['product_id' => self::$ids['retired'], 'barcode' => 'COVERAGE-RETIRED']);

		self::assertGreaterThan(0, self::$ids['staple'], 'Fixture products created');
		self::assertSame(0.0, self::stockAmount(self::$ids['staple']), 'The fixture graph books no stock of its own');
	}

	// ------------------------------------------------------------------------------
	// Purchases: POST /api/stock/products/{productId}/add
	// ------------------------------------------------------------------------------

	/**
	 * A purchase body naming every optional field is accepted and writes one stock_log row and one
	 * stock entry carrying the amount, price, dates, location, shop and note.
	 */
	#[Depends('testCreatesFixtures')]
	public function testPurchaseCarriesEveryOptionalBodyFieldOntoTheLedger(): void
	{
		$body = [
			'amount' => 4,
			'price' => 1.25,
			'best_before_date' => self::FAR_FUTURE_DATE,
			'purchased_date' => self::CLOSED_MONTH_DATE,
			'location_id' => self::$ids['freezer'],
			'shopping_location_id' => self::$ids['grocer'],
			'transaction_type' => StockService::TRANSACTION_TYPE_PURCHASE,
			'stock_label_type' => 0,
			'note' => 'Coverage purchase note',
		];

		$rows = $this->expectStatus(
			fn() => self::$stock->AddProduct(self::request('POST', $body), new Response(), ['productId' => self::$ids['staple']]),
			200,
			'A purchase naming every documented optional field is accepted'
		);

		self::assertCount(1, $rows, 'An unlabelled purchase books one stock_log row whatever the amount');
		self::assertSame(4.0, (float)$rows[0]['amount'], 'The booking records the purchased amount');
		self::assertSame(StockService::TRANSACTION_TYPE_PURCHASE, $rows[0]['transaction_type']);
		self::assertSame(self::FAR_FUTURE_DATE, $rows[0]['best_before_date'], 'The supplied due date is used, not a derived one');
		self::assertSame(self::CLOSED_MONTH_DATE, $rows[0]['purchased_date']);
		self::assertSame('Coverage purchase note', $rows[0]['note']);
		self::assertSame(self::$ids['freezer'], (int)$rows[0]['location_id'], 'The body location wins over the product default location');
		self::assertSame(self::$ids['grocer'], (int)$rows[0]['shopping_location_id']);
		self::assertSame(1.25, (float)$rows[0]['price']);

		$entry = self::$db->prepare('SELECT * FROM stock WHERE stock_id = ?');
		$entry->execute([$rows[0]['stock_id']]);
		$entry = $entry->fetch(PDO::FETCH_ASSOC);

		self::assertNotFalse($entry, 'The booking has a stock entry behind it, not only a log row');
		self::assertSame(4.0, (float)$entry['amount']);
		self::assertSame(self::$ids['freezer'], (int)$entry['location_id']);
		self::assertSame(1.25, (float)$entry['price']);
		self::assertSame('Coverage purchase note', $entry['note']);
		self::assertSame(self::FAR_FUTURE_DATE, $entry['best_before_date']);
		self::assertSame(4.0, self::stockAmount(self::$ids['staple']), 'Stock of the product is exactly what was purchased');
	}

	/**
	 * stock_label_type 2 is documented as "one label (and stock entry) per unit", which is
	 * the only body field of this endpoint that changes how many rows a single booking
	 * writes - and the reason those entries must survive the compaction that immediately
	 * follows every purchase.
	 */
	#[Depends('testPurchaseCarriesEveryOptionalBodyFieldOntoTheLedger')]
	public function testPurchasePerUnitLabelTypeWritesOneStockEntryPerUnit(): void
	{
		$spec = json_decode(file_get_contents(VICTUAL_ROOT_PATH . '/victual.openapi.json'), true, flags: JSON_THROW_ON_ERROR);
		foreach (['/stock/products/{productId}/add', '/stock/products/{productId}/inventory'] as $path)
		{
			$description = $spec['paths'][$path]['post']['requestBody']['content']['application/json']['schema']['properties']['stock_label_type']['description'];
			self::assertStringContainsString('`0` = No label, `1` = Single label, `2` = Label per unit', $description, "$path documents the selected modes");
			self::assertStringContainsString('including `3`, books a single entry without a label', $description, "$path documents other accepted numbers");
		}

		$body = [
			'amount' => 3,
			'price' => 2.0,
			'best_before_date' => self::FAR_FUTURE_DATE,
			'purchased_date' => self::CLOSED_MONTH_DATE,
			'stock_label_type' => 2,
		];

		$rows = $this->expectStatus(
			fn() => self::$stock->AddProduct(self::request('POST', $body), new Response(), ['productId' => self::$ids['spare']]),
			200,
			'A per-unit labelled purchase is accepted'
		);

		self::assertCount(3, $rows, 'Three units, three bookings');
		self::assertSame([1.0, 1.0, 1.0], array_map(fn($row) => (float)$row['amount'], $rows), 'Each booking is one unit');
		self::assertCount(3, array_unique(array_column($rows, 'stock_id')), 'Each unit gets its own stock entry id');

		$entries = self::$db->prepare('SELECT amount FROM stock WHERE product_id = ? ORDER BY id');
		$entries->execute([self::$ids['spare']]);
		self::assertSame([1.0, 1.0, 1.0], array_map('floatval', $entries->fetchAll(PDO::FETCH_COLUMN)), 'Three separate entries of one unit each');

		// Negative control for the split: the same product, the same due date and price,
		// bought again without per-unit labels, is one entry - so the three above are the
		// label type's doing and not something every purchase does.
		$this->expectStatus(
			fn() => self::$stock->AddProduct(self::request('POST', array_merge($body, ['stock_label_type' => 0])), new Response(), ['productId' => self::$ids['spare']]),
			200,
			'The same purchase without per-unit labels is accepted'
		);

		$entries->execute([self::$ids['spare']]);
		$amounts = array_map('floatval', $entries->fetchAll(PDO::FETCH_COLUMN));
		sort($amounts);
		self::assertSame([1.0, 1.0, 1.0, 3.0], $amounts, 'The unlabelled units are one entry; the labelled ones are not merged into it');
		self::assertSame(6.0, self::stockAmount(self::$ids['spare']), 'Six units in stock either way');

		// The document names all three selected modes and the accepted out-of-range mode.
		// A value of 3 must not silently acquire the per-unit meaning the old description gave it.
		foreach ([1, 3] as $labelType)
		{
			$booked = $this->expectStatus(
				fn() => self::$stock->AddProduct(self::request('POST', array_merge($body, ['stock_label_type' => $labelType])), new Response(), ['productId' => self::$ids['spare']]),
				200,
				"Label mode $labelType is accepted"
			);
			self::assertCount(1, $booked, "Label mode $labelType books one entry for three units");
			self::assertSame(3.0, (float)$booked[0]['amount']);
		}
	}

	/**
	 * The product's own default_best_before_days is what a purchase that names no due date
	 * derives one from: -1 means "never due", a positive number means that many days out.
	 */
	#[Depends('testCreatesFixtures')]
	public function testPurchaseWithoutDueDateDerivesItFromTheProductDefault(): void
	{
		$rows = $this->expectStatus(
			fn() => self::$stock->AddProduct(self::request('POST', ['amount' => 1]), new Response(), ['productId' => self::$ids['forever']]),
			200,
			'A purchase of a never-expiring product is accepted'
		);
		self::assertSame('2999-12-31', $rows[0]['best_before_date'], 'default_best_before_days = -1 books the never-due date');

		$rows = $this->expectStatus(
			fn() => self::$stock->AddProduct(self::request('POST', ['amount' => 1]), new Response(), ['productId' => self::$ids['twenty_days']]),
			200,
			'A purchase of a product with a shelf life default is accepted'
		);
		$expected = (new \DateTimeImmutable('today'))->modify('+20 days')->format('Y-m-d');
		self::assertSame($expected, $rows[0]['best_before_date'], 'default_best_before_days = 20 books twenty days out');
	}

	/**
	 * A purchase with a zero, negative or missing amount is refused with 400 and leaves the ledger
	 * untouched.
	 */
	#[Depends('testPurchaseCarriesEveryOptionalBodyFieldOntoTheLedger')]
	public function testPurchaseRefusesInvalidQuantitiesAndWritesNothing(): void
	{
		foreach ([0, -3, '0', -0.5] as $amount)
		{
			$this->expectRefusalWithUntouchedLedger(
				fn() => self::$stock->AddProduct(self::request('POST', ['amount' => $amount]), new Response(), ['productId' => self::$ids['staple']]),
				400,
				'A purchase of ' . var_export($amount, true) . ' units is refused'
			);
		}

		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->AddProduct(self::request('POST', ['price' => 1.0]), new Response(), ['productId' => self::$ids['staple']]),
			400,
			'A purchase body with no amount at all is refused'
		);
	}

	/**
	 * A purchase against a product id that does not exist, or against an inactive product, is
	 * refused
	 * with 400 and writes nothing.
	 */
	#[Depends('testPurchaseCarriesEveryOptionalBodyFieldOntoTheLedger')]
	public function testPurchaseRefusesMissingProduct(): void
	{
		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->AddProduct(self::request('POST', ['amount' => 1]), new Response(), ['productId' => 987654]),
			400,
			'A purchase against a product id that does not exist is refused'
		);

		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->AddProduct(self::request('POST', ['amount' => 1]), new Response(), ['productId' => self::$ids['retired']]),
			400,
			'A purchase against an inactive product is refused'
		);
	}

	/**
	 * A location id nothing maps to is refused - but only on the path that reads the
	 * location, which is the one where no due date was supplied. See
	 * testPurchaseAcceptsAMissingLocationWhenADueDateIsSupplied() for the other half.
	 */
	#[Depends('testPurchaseCarriesEveryOptionalBodyFieldOntoTheLedger')]
	public function testPurchaseRefusesMissingLocation(): void
	{
		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->AddProduct(self::request('POST', ['amount' => 1, 'location_id' => 987654]), new Response(), ['productId' => self::$ids['staple']]),
			400,
			'A purchase into a location id that does not exist is refused'
		);
	}

	/**
	 * `amount` is passed straight into a `float` parameter (services/StockService.php:221),
	 * so a non-numeric amount raises a PHP TypeError. HandleApiCall()
	 * (controllers/Api/BaseApiController.php) now catches TypeError/ValueError from
	 * caller-supplied values and answers the same 400 every other invalid amount gets.
	 */
	#[Depends('testPurchaseCarriesEveryOptionalBodyFieldOntoTheLedger')]
	public function testPurchaseWithNonNumericAmountIsRefusedWithoutWriting(): void
	{
		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->AddProduct(self::request('POST', ['amount' => 'a handful']), new Response(), ['productId' => self::$ids['staple']]),
			400,
			'A non-numeric amount is refused'
		);
	}

	/**
	 * A purchase naming a location that does not exist is refused whether or not a
	 * best_before_date is supplied. The location check runs unconditionally like it does
	 * in ConsumeProduct() and TransferProduct(), and the ledger is untouched.
	 */
	#[Depends('testPurchaseCarriesEveryOptionalBodyFieldOntoTheLedger')]
	public function testPurchaseRefusesAMissingLocationEvenWhenADueDateIsSupplied(): void
	{
		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->AddProduct(self::request('POST', ['amount' => 1, 'location_id' => 987654, 'best_before_date' => self::FAR_FUTURE_DATE]), new Response(), ['productId' => self::$ids['staple']]),
			400,
			'A purchase naming a location that does not exist is refused even when a due date is supplied'
		);
	}

	/**
	 * A purchase that declares itself a consume booking is refused with 400 and writes nothing.
	 */
	#[Depends('testPurchaseCarriesEveryOptionalBodyFieldOntoTheLedger')]
	public function testPurchaseRefusesATransactionTypeThatIsNotAnAddition(): void
	{
		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->AddProduct(self::request('POST', ['amount' => 1, 'transaction_type' => StockService::TRANSACTION_TYPE_CONSUME]), new Response(), ['productId' => self::$ids['staple']]),
			400,
			'A purchase declaring itself a consume booking is refused'
		);
	}

	// ------------------------------------------------------------------------------
	// Consume: POST /api/stock/products/{productId}/consume
	// ------------------------------------------------------------------------------

	/**
	 * A consume naming a stock entry, location and recipe books a negative, spoiled row for that
	 * entry
	 * only, taking one unit from the pantry entry and leaving the freezer entry alone.
	 */
	#[Depends('testPurchaseCarriesEveryOptionalBodyFieldOntoTheLedger')]
	public function testConsumeTakesOnlyTheNamedEntryAtTheNamedLocation(): void
	{
		self::$ids['recipe'] = self::insertRow('recipes', ['name' => 'Coverage Recipe']);

		$this->expectStatus(
			fn() => self::$stock->AddProduct(self::request('POST', ['amount' => 2, 'location_id' => self::$ids['pantry'], 'best_before_date' => self::FAR_FUTURE_DATE, 'purchased_date' => self::CLOSED_MONTH_DATE]), new Response(), ['productId' => self::$ids['staple']]),
			200,
			'A second purchase into the pantry is accepted'
		);

		$pantryEntry = self::$db->prepare('SELECT stock_id FROM stock WHERE product_id = ? AND location_id = ?');
		$pantryEntry->execute([self::$ids['staple'], self::$ids['pantry']]);
		$pantryStockId = $pantryEntry->fetchColumn();

		$rows = $this->expectStatus(
			fn() => self::$stock->ConsumeProduct(self::request('POST', [
				'amount' => 1,
				'spoiled' => true,
				'transaction_type' => StockService::TRANSACTION_TYPE_CONSUME,
				'stock_entry_id' => $pantryStockId,
				'location_id' => self::$ids['pantry'],
				'recipe_id' => self::$ids['recipe'],
				'exact_amount' => false,
				'allow_subproduct_substitution' => false,
			]), new Response(), ['productId' => self::$ids['staple']]),
			200,
			'A consume naming every documented optional field is accepted'
		);

		self::assertCount(1, $rows, 'One entry touched, one booking');
		self::assertSame(-1.0, (float)$rows[0]['amount'], 'A consume books a negative amount');
		self::assertTrue($rows[0]['spoiled'], 'spoiled is carried onto the booking as the documented boolean');
		self::assertSame(self::$ids['recipe'], (int)$rows[0]['recipe_id']);
		self::assertSame(self::$ids['pantry'], (int)$rows[0]['location_id']);

		$amounts = self::$db->prepare('SELECT location_id, amount FROM stock WHERE product_id = ? ORDER BY location_id');
		$amounts->execute([self::$ids['staple']]);
		$byLocation = [];
		foreach ($amounts->fetchAll(PDO::FETCH_ASSOC) as $row)
		{
			$byLocation[(int)$row['location_id']] = (float)$row['amount'];
		}

		self::assertSame(1.0, $byLocation[self::$ids['pantry']], 'The named entry lost exactly one unit');
		// Negative control: the freezer entry is the older one and would be consumed first
		// in default order, so "the location was honoured" is only meaningful if it is intact.
		self::assertSame(4.0, $byLocation[self::$ids['freezer']], 'The entry at the other location was not touched');
	}

	/**
	 * A consume of zero, a negative, a non-numeric or a missing amount is refused with 400 and
	 * leaves
	 * the ledger untouched.
	 */
	#[Depends('testConsumeTakesOnlyTheNamedEntryAtTheNamedLocation')]
	public function testConsumeRefusesInvalidQuantitiesAndWritesNothing(): void
	{
		foreach ([0, -1, '0', 'a handful'] as $amount)
		{
			$this->expectRefusalWithUntouchedLedger(
				fn() => self::$stock->ConsumeProduct(self::request('POST', ['amount' => $amount]), new Response(), ['productId' => self::$ids['staple']]),
				400,
				'Consuming ' . var_export($amount, true) . ' units is refused'
			);
		}

		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->ConsumeProduct(self::request('POST', ['spoiled' => true]), new Response(), ['productId' => self::$ids['staple']]),
			400,
			'A consume body with no amount at all is refused'
		);
	}

	/**
	 * Consuming more than is in stock, or anything from a product with no stock, is refused with
	 * 400
	 * and writes nothing.
	 */
	#[Depends('testConsumeTakesOnlyTheNamedEntryAtTheNamedLocation')]
	public function testConsumeRefusesMoreThanIsInStockAndWritesNothing(): void
	{
		$inStock = self::stockAmount(self::$ids['staple']);
		self::assertGreaterThan(0.0, $inStock, 'The product is stocked, so the refusal below is about the amount');

		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->ConsumeProduct(self::request('POST', ['amount' => $inStock + 0.5]), new Response(), ['productId' => self::$ids['staple']]),
			400,
			'Consuming more than is in stock is refused'
		);

		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->ConsumeProduct(self::request('POST', ['amount' => 1]), new Response(), ['productId' => self::$ids['zero_stock']]),
			400,
			'Consuming from a product with no stock at all is refused'
		);
	}

	/**
	 * A consume naming a product, location or transaction type that does not exist is refused with
	 * 400
	 * and writes nothing.
	 */
	#[Depends('testConsumeTakesOnlyTheNamedEntryAtTheNamedLocation')]
	public function testConsumeRefusesMissingEntities(): void
	{
		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->ConsumeProduct(self::request('POST', ['amount' => 1]), new Response(), ['productId' => 987654]),
			400,
			'Consuming a product id that does not exist is refused'
		);

		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->ConsumeProduct(self::request('POST', ['amount' => 1, 'location_id' => 987654]), new Response(), ['productId' => self::$ids['staple']]),
			400,
			'Consuming from a location id that does not exist is refused'
		);

		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->ConsumeProduct(self::request('POST', ['amount' => 1, 'transaction_type' => 'not-a-transaction-type']), new Response(), ['productId' => self::$ids['staple']]),
			400,
			'Consuming under an unknown transaction type is refused'
		);
	}

	/**
	 * A stock entry id that belongs to a different product selects nothing to consume. The
	 * endpoint must not fall back to consuming in default order - that would book against
	 * entries the caller did not name - and must not answer 200 for a booking it did not
	 * make.
	 */
	#[Depends('testPurchasePerUnitLabelTypeWritesOneStockEntryPerUnit')]
	public function testConsumeOfAStockEntryBelongingToAnotherProductBooksNothing(): void
	{
		$foreign = self::$db->prepare('SELECT stock_id FROM stock WHERE product_id = ? LIMIT 1');
		$foreign->execute([self::$ids['spare']]);
		$foreignStockId = $foreign->fetchColumn();
		self::assertNotFalse($foreignStockId, 'The other product has an entry to name');

		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->ConsumeProduct(self::request('POST', ['amount' => 1, 'stock_entry_id' => $foreignStockId]), new Response(), ['productId' => self::$ids['staple']]),
			400,
			'Consuming a stock entry that belongs to another product books nothing and is refused'
		);
	}

	// ------------------------------------------------------------------------------
	// Inventory corrections: POST /api/stock/products/{productId}/inventory
	// ------------------------------------------------------------------------------

	/**
	 * An inventory count above the recorded amount books only the difference as an inventory
	 * correction, with the supplied optional fields, and a count below it books the reduction; the
	 * stock ends at the counted amount each time.
	 */
	#[Depends('testConsumeTakesOnlyTheNamedEntryAtTheNamedLocation')]
	public function testInventorySetsStockToTheGivenAbsoluteAmountInBothDirections(): void
	{
		$before = self::stockAmount(self::$ids['staple']);
		$raised = $before + 3;

		$rows = $this->expectStatus(
			fn() => self::$stock->InventoryProduct(self::request('POST', [
				'new_amount' => $raised,
				'best_before_date' => self::FAR_FUTURE_DATE,
				'purchased_date' => self::CLOSED_MONTH_DATE,
				'location_id' => self::$ids['pantry'],
				'price' => 3.5,
				'shopping_location_id' => self::$ids['market'],
				'stock_label_type' => 0,
				'note' => 'Coverage inventory note',
			]), new Response(), ['productId' => self::$ids['staple']]),
			200,
			'Raising the counted amount is accepted'
		);

		self::assertSame(3.0, (float)$rows[0]['amount'], 'Only the difference is booked, not the new total');
		self::assertSame(StockService::TRANSACTION_TYPE_INVENTORY_CORRECTION, $rows[0]['transaction_type']);
		self::assertSame('Coverage inventory note', $rows[0]['note']);
		self::assertSame(self::$ids['market'], (int)$rows[0]['shopping_location_id']);
		self::assertSame($raised, self::stockAmount(self::$ids['staple']), 'Stock now equals the counted amount');

		$rows = $this->expectStatus(
			fn() => self::$stock->InventoryProduct(self::request('POST', ['new_amount' => $before]), new Response(), ['productId' => self::$ids['staple']]),
			200,
			'Lowering the counted amount is accepted'
		);

		self::assertSame(-3.0, (float)$rows[0]['amount'], 'The correction downwards books the difference as a removal');
		self::assertSame($before, self::stockAmount(self::$ids['staple']), 'Stock is back at the counted amount');
	}

	/**
	 * An inventory count equal to the recorded amount, a body with no new_amount, or a product that
	 * does not exist is refused with 400 and writes nothing.
	 */
	#[Depends('testInventorySetsStockToTheGivenAbsoluteAmountInBothDirections')]
	public function testInventoryRefusesANoOpAndMissingInput(): void
	{
		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->InventoryProduct(self::request('POST', ['new_amount' => self::stockAmount(self::$ids['staple'])]), new Response(), ['productId' => self::$ids['staple']]),
			400,
			'Counting the amount that is already recorded is refused rather than booked as a zero correction'
		);

		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->InventoryProduct(self::request('POST', ['note' => 'no amount here']), new Response(), ['productId' => self::$ids['staple']]),
			400,
			'An inventory body with no new_amount is refused'
		);

		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->InventoryProduct(self::request('POST', ['new_amount' => 5]), new Response(), ['productId' => 987654]),
			400,
			'An inventory correction of a product id that does not exist is refused'
		);
	}

	// ------------------------------------------------------------------------------
	// Opening and measuring: POST /api/stock/products/{productId}/open,
	// POST /api/stock/entry/{entryId}/measure
	// ------------------------------------------------------------------------------

	/**
	 * Opening is refused with 400 and writes nothing for a missing product or amount, a product
	 * whose
	 * opening is disabled, more than the unopened stock, and a measurement that names no entry,
	 * opens
	 * more than one unit, or targets an entry holding less than one unit.
	 */
	#[Depends('testCreatesFixtures')]
	public function testOpenRefusesMissingEntitiesAndImpossibleAmounts(): void
	{
		// Two entries of different sizes, kept apart by different due dates so compaction
		// cannot merge them: the small one is what the measurement coherence check refuses.
		$this->expectStatus(
			fn() => self::$stock->AddProduct(self::request('POST', ['amount' => 1, 'best_before_date' => self::FAR_FUTURE_DATE, 'purchased_date' => self::CLOSED_MONTH_DATE, 'price' => 4.0]), new Response(), ['productId' => self::$ids['jar']]),
			200,
			'A full jar is purchased'
		);
		$this->expectStatus(
			fn() => self::$stock->AddProduct(self::request('POST', ['amount' => 0.5, 'best_before_date' => '2034-01-31', 'purchased_date' => self::CLOSED_MONTH_DATE, 'price' => 2.0]), new Response(), ['productId' => self::$ids['jar']]),
			200,
			'A part jar is purchased'
		);

		$entries = self::$db->prepare('SELECT stock_id, amount FROM stock WHERE product_id = ? ORDER BY amount');
		$entries->execute([self::$ids['jar']]);
		$byAmount = [];
		foreach ($entries->fetchAll(PDO::FETCH_ASSOC) as $row)
		{
			$byAmount[(string)(float)$row['amount']] = $row['stock_id'];
		}
		self::$ids['jar_full_entry'] = $byAmount['1'];
		self::$ids['jar_part_entry'] = $byAmount['0.5'];

		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->OpenProduct(self::request('POST', ['amount' => 1]), new Response(), ['productId' => 987654]),
			400,
			'Opening a product id that does not exist is refused'
		);

		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->OpenProduct(self::request('POST', ['spoiled' => true]), new Response(), ['productId' => self::$ids['jar']]),
			400,
			'An open body with no amount is refused'
		);

		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->OpenProduct(self::request('POST', ['amount' => 1]), new Response(), ['productId' => self::$ids['sealed']]),
			400,
			'A product whose opening is disabled is refused'
		);

		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->OpenProduct(self::request('POST', ['amount' => 99]), new Response(), ['productId' => self::$ids['jar']]),
			400,
			'Opening more than is unopened in stock is refused'
		);
	}

	/**
	 * A measurement describes one physical container (ADR-0022 decision 8), so the endpoint
	 * refuses every shape of request that would attach one to something else: no named
	 * entry, more than one unit, or an entry that does not even hold a whole unit.
	 */
	#[Depends('testOpenRefusesMissingEntitiesAndImpossibleAmounts')]
	public function testOpenRefusesAMeasurementThatCannotDescribeOneContainer(): void
	{
		$measurement = ['amount' => 850, 'qu_id' => self::$ids['gram'], 'gross' => true, 'tare' => 50];

		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->OpenProduct(self::request('POST', ['amount' => 1, 'measurement' => $measurement]), new Response(), ['productId' => self::$ids['jar']]),
			400,
			'A measurement without a named stock entry is refused'
		);

		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->OpenProduct(self::request('POST', ['amount' => 1.5, 'stock_entry_id' => self::$ids['jar_full_entry'], 'measurement' => $measurement]), new Response(), ['productId' => self::$ids['jar']]),
			400,
			'A measurement opening more than one unit is refused'
		);

		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->OpenProduct(self::request('POST', ['amount' => 1, 'stock_entry_id' => self::$ids['jar_part_entry'], 'measurement' => $measurement]), new Response(), ['productId' => self::$ids['jar']]),
			400,
			'A measurement of an entry holding less than one unit is refused'
		);
	}

	/**
	 * Opening with a measurement that is zero, negative, non-numeric, in a non-numeric or non-
	 * convertible unit, gross without a tare, or whose tare is not below the reading is refused
	 * with
	 * 400 and writes nothing.
	 */
	#[Depends('testOpenRefusesAMeasurementThatCannotDescribeOneContainer')]
	public function testOpenRefusesAnIncoherentMeasurementReading(): void
	{
		$named = ['amount' => 1, 'stock_entry_id' => self::$ids['jar_full_entry']];

		foreach ([
			'a zero reading' => ['amount' => 0, 'qu_id' => self::$ids['gram']],
			'a negative reading' => ['amount' => -10, 'qu_id' => self::$ids['gram']],
			'a non-numeric reading' => ['amount' => 'heavy', 'qu_id' => self::$ids['gram']],
			'a non-numeric unit' => ['amount' => 850, 'qu_id' => 'grams please'],
			'a gross reading with no tare' => ['amount' => 850, 'qu_id' => self::$ids['gram'], 'gross' => true],
			'a tare at least as large as the reading' => ['amount' => 50, 'qu_id' => self::$ids['gram'], 'gross' => true, 'tare' => 50],
			'a unit that does not convert to the stock unit' => ['amount' => 3, 'qu_id' => 2],
		] as $case => $measurement)
		{
			$this->expectRefusalWithUntouchedLedger(
				fn() => self::$stock->OpenProduct(self::request('POST', array_merge($named, ['measurement' => $measurement])), new Response(), ['productId' => self::$ids['jar']]),
				400,
				"Opening with $case is refused"
			);
		}
	}

	/**
	 * The happy path the refusals above are the boundary of, and the only place in the
	 * suite where opened_measured_at carries a real value: every other fixture leaves it
	 * null, so the rendering the OpenAPI document pins
	 * (StockLogEntry.opened_measured_at, the wire pattern Instant::WIRE_PATTERN, ADR-0027 decision 2)
	 * has never been asserted against one.
	 */
	#[Depends('testOpenRefusesAnIncoherentMeasurementReading')]
	public function testOpenWithAGrossMeasurementStoresNetContentsAndWhenTheyWereMeasured(): void
	{
		$before = Instant::Now();

		$rows = $this->expectStatus(
			fn() => self::$stock->OpenProduct(self::request('POST', [
				'amount' => 1,
				'stock_entry_id' => self::$ids['jar_full_entry'],
				'allow_subproduct_substitution' => false,
				'measurement' => ['amount' => 850, 'qu_id' => self::$ids['gram'], 'gross' => true, 'tare' => 50],
			]), new Response(), ['productId' => self::$ids['jar']]),
			200,
			'Opening one named jar with a gross reading is accepted'
		);

		$after = Instant::Now();

		$opened = null;
		foreach ($rows as $row)
		{
			if ($row['transaction_type'] === StockService::TRANSACTION_TYPE_PRODUCT_OPENED)
			{
				$opened = $row;
			}
		}
		self::assertNotNull($opened, 'The transaction contains the product-opened booking');

		self::assertSame(800.0, (float)$opened['opened_amount'], 'The gross reading minus the tare is what is stored as contents');
		self::assertSame(self::$ids['gram'], (int)$opened['opened_qu_id'], 'The contents keep the unit they were read in');
		self::assertSame(50.0, (float)$opened['opened_tare'], 'The tare that was subtracted is recorded rather than lost');
		self::assertMatchesRegularExpression('/' . Instant::WIRE_PATTERN . '/D', (string)$opened['opened_measured_at'], 'opened_measured_at is rendered as the document says');
		self::assertGreaterThanOrEqual($before, (string)$opened['opened_measured_at'], 'The measurement is stamped no earlier than the call');
		self::assertLessThanOrEqual($after, (string)$opened['opened_measured_at'], 'The measurement is stamped no later than the call');

		$entry = self::$db->prepare('SELECT open, amount, opened_amount, opened_qu_id, opened_tare, opened_measured_at FROM stock WHERE stock_id = ?');
		$entry->execute([self::$ids['jar_full_entry']]);
		$entry = $entry->fetch(PDO::FETCH_ASSOC);

		self::assertSame(1, (int)$entry['open'], 'The entry is now open');
		self::assertSame(1.0, (float)$entry['amount'], 'Opening a container does not change how much of it there is');
		self::assertSame(800.0, (float)$entry['opened_amount'], 'The durable entry carries the same contents as the booking');
		self::assertSame($opened['opened_measured_at'], $entry['opened_measured_at'], 'Entry and booking agree on when it was measured');

		// Negative control: the other entry of the same product was not opened or measured.
		$other = self::$db->prepare('SELECT open, opened_amount, opened_measured_at FROM stock WHERE stock_id = ?');
		$other->execute([self::$ids['jar_part_entry']]);
		$other = $other->fetch(PDO::FETCH_ASSOC);
		self::assertSame(0, (int)$other['open'], 'The entry that was not named stays sealed');
		self::assertNull($other['opened_amount'], 'and carries no contents figure');
		self::assertNull($other['opened_measured_at'], 'and no measurement time');
	}

	/**
	 * Measuring an entry that does not exist, is neither open nor a single unit, or a body missing
	 * amount, qu_id or the tare of a gross reading is refused with 400 and writes nothing.
	 */
	#[Depends('testOpenWithAGrossMeasurementStoresNetContentsAndWhenTheyWereMeasured')]
	public function testMeasureRefusesEntriesThatAreNotOneOpenContainer(): void
	{
		$partEntryId = self::$db->prepare('SELECT id FROM stock WHERE stock_id = ?');
		$partEntryId->execute([self::$ids['jar_part_entry']]);
		$partEntryId = (int)$partEntryId->fetchColumn();

		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->MeasureStockEntry(self::request('POST', ['amount' => 700, 'qu_id' => self::$ids['gram']]), new Response(), ['entryId' => 987654]),
			400,
			'Measuring a stock entry id that does not exist is refused'
		);

		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->MeasureStockEntry(self::request('POST', ['amount' => 700, 'qu_id' => self::$ids['gram']]), new Response(), ['entryId' => $partEntryId]),
			400,
			'Measuring an entry that is neither open nor a single unit is refused'
		);

		$openEntryId = self::$db->prepare('SELECT id FROM stock WHERE stock_id = ?');
		$openEntryId->execute([self::$ids['jar_full_entry']]);
		$openEntryId = (int)$openEntryId->fetchColumn();

		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->MeasureStockEntry(self::request('POST', ['qu_id' => self::$ids['gram']]), new Response(), ['entryId' => $openEntryId]),
			400,
			'A measure body with no amount is refused'
		);

		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->MeasureStockEntry(self::request('POST', ['amount' => 700]), new Response(), ['entryId' => $openEntryId]),
			400,
			'A measure body with no qu_id is refused'
		);

		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->MeasureStockEntry(self::request('POST', ['amount' => 700, 'qu_id' => self::$ids['gram'], 'gross' => true]), new Response(), ['entryId' => $openEntryId]),
			400,
			'A gross measure reading with no tare is refused'
		);
	}

	#[Depends('testOpenWithAGrossMeasurementStoresNetContentsAndWhenTheyWereMeasured')]
	public function testMeasurementConvertibilityChecksWhetherTheCacheRowExists(): void
	{
		$entry = self::$db->prepare('SELECT id FROM stock WHERE stock_id = ?');
		$entry->execute([self::$ids['jar_full_entry']]);
		$entryId = (int)$entry->fetchColumn();
		$measure = fn() => self::$stock->MeasureStockEntry(
			self::request('POST', ['amount' => 700, 'qu_id' => 2, 'gross' => true]),
			new Response(),
			['entryId' => $entryId]
		);

		$response = $this->expectRefusalWithUntouchedLedger($measure, 400, 'A missing conversion is refused before checking the tare');
		self::assertSame('This measurement unit cannot be converted to the product\'s stock unit', $response['error_message']);

		$cacheRow = self::insertRow('cache__quantity_unit_conversions_resolved', [
			'product_id' => self::$ids['jar'], 'from_qu_id' => 2, 'to_qu_id' => self::$ids['kilogram'], 'factor' => null
		]);
		try
		{
			$response = $this->expectRefusalWithUntouchedLedger($measure, 400, 'A stored NULL passes the conversion existence check');
			self::assertSame('A gross measurement requires a tare weight', $response['error_message']);
		}
		finally
		{
			self::$db->prepare('DELETE FROM cache__quantity_unit_conversions_resolved WHERE id = ?')->execute([$cacheRow]);
		}
	}

	// ------------------------------------------------------------------------------
	// Transfers: POST /api/stock/products/{productId}/transfer
	// ------------------------------------------------------------------------------

	/**
	 * A transfer naming a stock entry books a leaving and an arriving row, moves the amount from
	 * the
	 * freezer to the pantry, and leaves the total stock unchanged.
	 */
	#[Depends('testCreatesFixtures')]
	public function testTransferMovesOnlyTheNamedEntryBetweenLocations(): void
	{
		// Its own product, so the amounts asserted below do not depend on what the purchase,
		// consume and inventory methods above left behind.
		self::$ids['movable'] = self::insertProduct('Coverage Movable');

		$this->expectStatus(
			fn() => self::$stock->AddProduct(self::request('POST', ['amount' => 5, 'location_id' => self::$ids['freezer'], 'best_before_date' => self::FAR_FUTURE_DATE, 'purchased_date' => self::CLOSED_MONTH_DATE]), new Response(), ['productId' => self::$ids['movable']]),
			200,
			'Five units are purchased into the freezer'
		);

		$named = self::$db->prepare('SELECT stock_id FROM stock WHERE product_id = ? AND location_id = ?');
		$named->execute([self::$ids['movable'], self::$ids['freezer']]);
		$freezerStockId = $named->fetchColumn();

		$rows = $this->expectStatus(
			fn() => self::$stock->TransferProduct(self::request('POST', [
				'amount' => 2,
				'location_id_from' => self::$ids['freezer'],
				'location_id_to' => self::$ids['pantry'],
				'stock_entry_id' => $freezerStockId,
			]), new Response(), ['productId' => self::$ids['movable']]),
			200,
			'Transferring a named entry between two locations is accepted'
		);

		$types = array_column($rows, 'transaction_type');
		self::assertContains(StockService::TRANSACTION_TYPE_TRANSFER_FROM, $types, 'A transfer books the leaving half');
		self::assertContains(StockService::TRANSACTION_TYPE_TRANSFER_TO, $types, 'and the arriving half');
		self::assertSame(5.0, self::stockAmount(self::$ids['movable']), 'A transfer moves stock, it does not create or destroy it');

		$atLocation = self::$db->prepare('SELECT COALESCE(SUM(amount), 0) FROM stock WHERE product_id = ? AND location_id = ?');
		$atLocation->execute([self::$ids['movable'], self::$ids['pantry']]);
		self::assertSame(2.0, (float)$atLocation->fetchColumn(), 'The destination gained the transferred units');
		$atLocation->execute([self::$ids['movable'], self::$ids['freezer']]);
		self::assertSame(3.0, (float)$atLocation->fetchColumn(), 'The source kept the rest');
	}

	/**
	 * A transfer with no amount, source or destination location, or naming a product or location
	 * that
	 * does not exist, is refused with 400 and writes nothing.
	 */
	#[Depends('testTransferMovesOnlyTheNamedEntryBetweenLocations')]
	public function testTransferRefusesMissingInputAndMissingEntities(): void
	{
		$complete = ['amount' => 1, 'location_id_from' => self::$ids['freezer'], 'location_id_to' => self::$ids['pantry']];

		foreach (['amount', 'location_id_from', 'location_id_to'] as $omitted)
		{
			$body = $complete;
			unset($body[$omitted]);
			$this->expectRefusalWithUntouchedLedger(
				fn() => self::$stock->TransferProduct(self::request('POST', $body), new Response(), ['productId' => self::$ids['movable']]),
				400,
				"A transfer body with no $omitted is refused"
			);
		}

		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->TransferProduct(self::request('POST', $complete), new Response(), ['productId' => 987654]),
			400,
			'Transferring a product id that does not exist is refused'
		);

		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->TransferProduct(self::request('POST', array_merge($complete, ['location_id_from' => 987654])), new Response(), ['productId' => self::$ids['movable']]),
			400,
			'Transferring from a location id that does not exist is refused'
		);

		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->TransferProduct(self::request('POST', array_merge($complete, ['location_id_to' => 987654])), new Response(), ['productId' => self::$ids['movable']]),
			400,
			'Transferring to a location id that does not exist is refused'
		);

		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->TransferProduct(self::request('POST', array_merge($complete, ['amount' => 99])), new Response(), ['productId' => self::$ids['movable']]),
			400,
			'Transferring more than the source location holds is refused'
		);
	}

	/**
	 * location_id_from and location_id_to are passed to a service method typed as int.
	 * RequireIntegerId() (controllers/Api/StockApiController.php) validates them before
	 * the service method is called: it rejects non-integer values (including booleans,
	 * arrays, floats, integers outside PHP_INT_MIN..PHP_INT_MAX, and strings with
	 * decoration like whitespace or scientific notation) with a 400 error, leaving the
	 * ledger untouched.
	 */
	#[Depends('testTransferRefusesMissingInputAndMissingEntities')]
	public function testTransferWithNonIntegerLocationIdFromIsRefusedWithoutWriting(): void
	{
		$complete = ['amount' => 1, 'location_id_from' => self::$ids['freezer'], 'location_id_to' => self::$ids['pantry']];

		foreach (['pantry', null, 1.5, '1.5', '99999999999999999999', true, [], '', '1e5', "5\n"] as $invalidValue)
		{
			$this->expectRefusalWithUntouchedLedger(
				fn() => self::$stock->TransferProduct(self::request('POST', array_merge($complete, ['location_id_from' => $invalidValue])), new Response(), ['productId' => self::$ids['movable']]),
				400,
				"A transfer with location_id_from = " . json_encode($invalidValue) . " is refused"
			);
		}
	}

	/**
	 * location_id_to validates the same way: rejects non-integer values before the
	 * service method is called, leaving the ledger untouched.
	 */
	#[Depends('testTransferWithNonIntegerLocationIdFromIsRefusedWithoutWriting')]
	public function testTransferWithNonIntegerLocationIdToIsRefusedWithoutWriting(): void
	{
		$complete = ['amount' => 1, 'location_id_from' => self::$ids['freezer'], 'location_id_to' => self::$ids['pantry']];

		foreach (['pantry', null, 1.5, '1.5', '99999999999999999999', true, [], '', '1e5', "5\n"] as $invalidValue)
		{
			$this->expectRefusalWithUntouchedLedger(
				fn() => self::$stock->TransferProduct(self::request('POST', array_merge($complete, ['location_id_to' => $invalidValue])), new Response(), ['productId' => self::$ids['movable']]),
				400,
				"A transfer with location_id_to = " . json_encode($invalidValue) . " is refused"
			);
		}
	}

	/**
	 * A valid numeric string id still transfers successfully: integer-valued numeric
	 * strings like "123" are accepted just as the integer 123 is.
	 */
	#[Depends('testTransferWithNonIntegerLocationIdToIsRefusedWithoutWriting')]
	public function testTransferWithNumericStringLocationIdsSucceeds(): void
	{
		$this->expectStatus(
			fn() => self::$stock->TransferProduct(self::request('POST', [
				'amount' => 1,
				'location_id_from' => (string)self::$ids['freezer'],
				'location_id_to' => (string)self::$ids['pantry'],
			]), new Response(), ['productId' => self::$ids['movable']]),
			200,
			'A transfer with numeric string location ids is accepted'
		);
	}

	/**
	 * Moving stock into and out of a freezer rewrites the entry's due date from the
	 * product's freezing and thawing defaults - the one transfer effect that is not just
	 * a change of location_id.
	 */
	#[Depends('testCreatesFixtures')]
	public function testTransferIntoAndOutOfAFreezerRewritesTheDueDate(): void
	{
		$this->expectStatus(
			fn() => self::$stock->AddProduct(self::request('POST', ['amount' => 1, 'location_id' => self::$ids['pantry'], 'best_before_date' => self::FAR_FUTURE_DATE, 'purchased_date' => self::CLOSED_MONTH_DATE]), new Response(), ['productId' => self::$ids['freezable']]),
			200,
			'A freezable product is purchased into the pantry'
		);

		$dueDate = self::$db->prepare('SELECT best_before_date FROM stock WHERE product_id = ?');
		$dueDate->execute([self::$ids['freezable']]);
		self::assertSame(self::FAR_FUTURE_DATE, $dueDate->fetchColumn(), 'It starts on the purchased due date');

		$this->expectStatus(
			fn() => self::$stock->TransferProduct(self::request('POST', ['amount' => 1, 'location_id_from' => self::$ids['pantry'], 'location_id_to' => self::$ids['freezer']]), new Response(), ['productId' => self::$ids['freezable']]),
			200,
			'Freezing it is accepted'
		);
		$dueDate->execute([self::$ids['freezable']]);
		self::assertSame('2999-12-31', $dueDate->fetchColumn(), 'default_best_before_days_after_freezing = -1 makes a frozen entry never due');

		$this->expectStatus(
			fn() => self::$stock->TransferProduct(self::request('POST', ['amount' => 1, 'location_id_from' => self::$ids['freezer'], 'location_id_to' => self::$ids['pantry']]), new Response(), ['productId' => self::$ids['freezable']]),
			200,
			'Thawing it is accepted'
		);
		$dueDate->execute([self::$ids['freezable']]);
		self::assertSame(
			(new \DateTimeImmutable('today'))->modify('+3 days')->format('Y-m-d'),
			$dueDate->fetchColumn(),
			'default_best_before_days_after_thawing = 3 makes a thawed entry due in three days'
		);
	}

	// ------------------------------------------------------------------------------
	// Weighing a vessel: POST /api/stock/locations/{locationId}/weigh and
	// POST /api/stock/locations/by-label/{code}/weigh
	// ------------------------------------------------------------------------------

	/**
	 * Weighing a vessel location subtracts its tare from the gross reading, converts the net weight
	 * to
	 * the stock unit, and books the difference as an inventory correction so the entry holds the
	 * weighed amount.
	 */
	#[Depends('testCreatesFixtures')]
	public function testWeighingAVesselCorrectsItsOneEntryToTheNetReading(): void
	{
		$this->expectStatus(
			fn() => self::$stock->AddProduct(self::request('POST', ['amount' => 2, 'location_id' => self::$ids['vessel'], 'best_before_date' => self::FAR_FUTURE_DATE, 'purchased_date' => self::CLOSED_MONTH_DATE]), new Response(), ['productId' => self::$ids['bulk']]),
			200,
			'The vessel is filled'
		);

		// 1120 g gross - 120 g of vessel = 1000 g, and a gram is a thousandth of the
		// kilogram this product is stocked in. The vessel holds 2 kg, so this is a lower
		// reading: ADR-0033 decision 5 (2026-09-27) consumes the difference through the
		// ordinary inventory-correction path rather than editing the one row in place.
		$rows = $this->expectStatus(
			fn() => self::$stock->WeighLocation(self::request('POST', ['gross_amount' => 1120, 'gross_qu_id' => self::$ids['gram']]), new Response(), ['locationId' => self::$ids['vessel']]),
			200,
			'Weighing the vessel in its own tare unit is accepted'
		);

		$types = array_column($rows, 'transaction_type');
		self::assertContains(StockService::TRANSACTION_TYPE_INVENTORY_CORRECTION, $types, 'The correction is booked as an ordinary inventory correction');
		$correction = array_values(array_filter($rows, fn($row) => $row['transaction_type'] === StockService::TRANSACTION_TYPE_INVENTORY_CORRECTION))[0];
		self::assertSame(-1.0, (float)$correction['amount'], 'for exactly the difference between the 2 kg on hand and the 1 kg weighed');
		self::assertSame(1.0, self::stockAmount(self::$ids['bulk']), 'The entry now holds the weighed net contents in the stock unit');
	}

	/**
	 * A weigh request with no gross amount, for a location that does not exist, or in a unit other
	 * than the vessel's tare unit is refused with 400 and writes nothing.
	 */
	#[Depends('testWeighingAVesselCorrectsItsOneEntryToTheNetReading')]
	public function testWeighingRefusesMissingInputAndUnknownVessels(): void
	{
		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->WeighLocation(self::request('POST', ['gross_qu_id' => self::$ids['gram']]), new Response(), ['locationId' => self::$ids['vessel']]),
			400,
			'A weigh body with no gross_amount is refused'
		);

		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->WeighLocation(self::request('POST', ['gross_amount' => 500]), new Response(), ['locationId' => 987654]),
			400,
			'Weighing a location id that does not exist is refused'
		);

		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->WeighLocation(self::request('POST', ['gross_amount' => 500, 'gross_qu_id' => 2]), new Response(), ['locationId' => self::$ids['vessel']]),
			400,
			'A reading declared in a unit other than the vessel tare unit is refused rather than misweighed'
		);
	}

	/**
	 * Issue #813: gross_amount was only checked for presence, so a JSON null, "", "abc",
	 * true or an array was cast to 0.0 and, at a vessel whose tare is 0, booked a
	 * correction of the vessel's stock to zero. Both routes must refuse each with the
	 * same message the booking routes use for `amount`, before anything is booked;
	 * numeric input (number or numeric string) keeps booking as before.
	 */
	#[Depends('testWeighingAVesselCorrectsItsOneEntryToTheNetReading')]
	public function testWeighingRefusesANonNumericGrossAmountAtAZeroTareVessel(): void
	{
		$zeroTare = self::insertRow('locations', ['name' => 'Coverage Zero Tare Vessel', 'tare_weight' => 0.0, 'tare_qu_id' => self::$ids['gram']]);
		$product = self::insertProduct('Coverage Zero Tare Rice', [
			'location_id' => $zeroTare,
			'qu_id_purchase' => self::$ids['kilogram'],
			'qu_id_stock' => self::$ids['kilogram'],
			'qu_id_consume' => self::$ids['kilogram'],
			'qu_id_price' => self::$ids['kilogram'],
		]);
		self::$db->prepare('INSERT INTO quantity_unit_conversions (from_qu_id, to_qu_id, factor, product_id) VALUES (?, ?, ?, ?)')
			->execute([self::$ids['gram'], self::$ids['kilogram'], 0.001, $product]);

		$this->expectStatus(
			fn() => self::$stock->AddProduct(self::request('POST', ['amount' => 2, 'location_id' => $zeroTare, 'best_before_date' => self::FAR_FUTURE_DATE, 'purchased_date' => self::CLOSED_MONTH_DATE]), new Response(), ['productId' => $product]),
			200,
			'The zero-tare vessel is filled'
		);

		$identity = new LabelIdentityService(DatabaseService::GetInstance()->GetDbConnectionRaw());
		$epoch = (int)self::$db->query('SELECT epoch FROM label_import_state WHERE id = 1')->fetchColumn();
		self::$db->beginTransaction();
		$uid = $identity->IssueLocation($zeroTare, $epoch);
		self::$db->commit();

		$routes = [
			'by id' => fn(array $body) => self::$stock->WeighLocation(self::request('POST', $body), new Response(), ['locationId' => $zeroTare]),
			'by label' => fn(array $body) => self::$stock->WeighLocationByLabel(self::request('POST', $body), new Response(), ['code' => 'vctl:' . $uid]),
		];

		$refused = [
			'null' => [null, 'The gross amount must be a number'],
			'an empty string' => ['', 'The gross amount must be a number'],
			'a word' => ['abc', 'The gross amount must be a number'],
			'a boolean' => [true, 'The gross amount must be a number'],
			'an array' => [[], 'The gross amount must be a number'],
			// Numeric to is_numeric() but not finite: refused by the service's own finite-amount
			// check before it books anything (StockService::CompareAmounts()).
			'a non-finite number' => ['1e999', 'Stock amounts must be finite'],
		];

		foreach ($routes as $route => $weigh)
		{
			foreach ($refused as $label => [$value, $expectedMessage])
			{
				$decoded = $this->expectRefusalWithUntouchedLedger(
					fn() => $weigh(['gross_amount' => $value]),
					400,
					"Weighing $route with gross_amount $label is refused"
				);
				self::assertSame($expectedMessage, $decoded['error_message'], "Weighing $route with gross_amount $label names the cause");
				self::assertSame(2.0, self::stockAmount($product), "Weighing $route with gross_amount $label leaves the vessel's stock alone");
			}
		}

		// Numeric strings stay accepted, exactly as for `amount`.
		$this->expectStatus(fn() => $routes['by id'](['gross_amount' => '1000']), 200, 'A numeric string gross_amount is still accepted');
		self::assertSame(1.0, self::stockAmount($product), '1000 g gross at zero tare is 1 kg net');
		$this->expectStatus(fn() => $routes['by label'](['gross_amount' => 500]), 200, 'A numeric gross_amount is still accepted by label');
		self::assertSame(0.5, self::stockAmount($product), '500 g gross at zero tare is 0.5 kg net');
	}

	/**
	 * Weighing by a scanned label payload corrects the vessel the label was issued for, while a
	 * payload that maps to nothing is refused with 400.
	 */
	#[Depends('testWeighingAVesselCorrectsItsOneEntryToTheNetReading')]
	public function testWeighingByLabelResolvesTheVesselAndRefusesAnUnknownCode(): void
	{
		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->WeighLocationByLabel(self::request('POST', ['gross_amount' => 620]), new Response(), ['code' => 'vctl:0000000000000']),
			400,
			'A label payload that maps to nothing is refused'
		);

		// Issue() takes the import lock, which requires the caller's transaction so that a
		// rollback also undoes the mapping.
		$identity = new LabelIdentityService(DatabaseService::GetInstance()->GetDbConnectionRaw());
		$epoch = (int)self::$db->query('SELECT epoch FROM label_import_state WHERE id = 1')->fetchColumn();
		self::$db->beginTransaction();
		$uid = $identity->IssueLocation(self::$ids['vessel'], $epoch);
		self::$db->commit();

		$this->expectStatus(
			fn() => self::$stock->WeighLocationByLabel(self::request('POST', ['gross_amount' => 620]), new Response(), ['code' => 'vctl:' . $uid]),
			200,
			'Weighing the vessel by its own scanned label is accepted'
		);

		self::assertSame(0.5, self::stockAmount(self::$ids['bulk']), 'The scanned vessel is the one that was corrected');
	}

	// ------------------------------------------------------------------------------
	// Undo and merge
	// ------------------------------------------------------------------------------

	/**
	 * Undoing, or reading, a booking id or transaction id that does not exist is refused with 400
	 * and
	 * writes nothing.
	 */
	#[Depends('testCreatesFixtures')]
	public function testUndoRefusesBookingsAndTransactionsThatDoNotExist(): void
	{
		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->UndoBooking(self::request('POST'), new Response(), ['bookingId' => 987654]),
			400,
			'Undoing a booking id that does not exist is refused'
		);

		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->UndoTransaction(self::request('POST'), new Response(), ['transactionId' => 'no-such-transaction']),
			400,
			'Undoing a transaction id that does not exist is refused'
		);

		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->StockBooking(self::request(), new Response(), ['bookingId' => 987654]),
			400,
			'Reading a booking id that does not exist is refused'
		);

		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->StockTransactions(self::request(), new Response(), ['transactionId' => 'no-such-transaction']),
			400,
			'Reading a transaction id that does not exist is refused'
		);
	}

	/**
	 * Grants the merge permission for this test only, runs the merge refusal checks, and restores
	 * the
	 * default grants afterwards.
	 */
	#[Depends('testCreatesFixtures')]
	public function testMergeRefusesUnusableProductPairs(): void
	{
		// A merge needs MASTER_DATA_EDIT as well as STOCK_EDIT (issue #782), and the
		// permission checks run before the id checks this method is about. Granted for this
		// method only, so every other method keeps acting with the stock leaves alone.
		self::grant([
			'STOCK_VIEW', 'STOCK_PURCHASE', 'STOCK_CONSUME', 'STOCK_OPEN', 'STOCK_TRANSFER',
			'STOCK_INVENTORY', 'STOCK_EDIT', 'STOCK_PRICES_VIEW',
			'SHOPPINGLIST_ITEMS_ADD', 'SHOPPINGLIST_ITEMS_DELETE', 'MASTER_DATA_EDIT',
		]);

		try
		{
			$this->expectMergeRefusals();
		}
		finally
		{
			self::grantStockAndList();
		}
	}

	/**
	 * Asserts that a merge is refused with 400, leaving the ledger untouched, for a non-integer id,
	 * a
	 * product that does not exist on either side, and a product merged into itself.
	 */
	private function expectMergeRefusals(): void
	{
		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->MergeProducts(self::request('POST'), new Response(), ['productIdToKeep' => 'not-an-id', 'productIdToRemove' => self::$ids['spare']]),
			400,
			'A merge naming a product id that is not an integer is refused'
		);

		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->MergeProducts(self::request('POST'), new Response(), ['productIdToKeep' => 987654, 'productIdToRemove' => self::$ids['spare']]),
			400,
			'A merge into a product that does not exist is refused'
		);

		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->MergeProducts(self::request('POST'), new Response(), ['productIdToKeep' => self::$ids['staple'], 'productIdToRemove' => 987654]),
			400,
			'A merge of a product that does not exist is refused'
		);

		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->MergeProducts(self::request('POST'), new Response(), ['productIdToKeep' => self::$ids['staple'], 'productIdToRemove' => self::$ids['staple']]),
			400,
			'A merge of a product into itself is refused'
		);
	}

	// ------------------------------------------------------------------------------
	// Barcodes: the by-barcode booking variants and the unresolved cases
	// ------------------------------------------------------------------------------

	/**
	 * Looking up product details by a barcode that no product carries, one that maps to an inactive
	 * product, or a Grocycode that is not a product is refused with 400; a barcode a product does
	 * carry resolves to that product.
	 */
	#[Depends('testCreatesFixtures')]
	public function testProductDetailsByBarcodeRefusesBarcodesThatResolveToNothing(): void
	{
		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->ProductDetailsByBarcode(self::request(), new Response(), ['barcode' => 'NOTHING-MAPS-HERE']),
			400,
			'A barcode no product carries is refused'
		);

		// The barcode row still exists; the product behind it is inactive. The endpoint
		// must refuse rather than answer with a product the rest of the API treats as gone.
		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->ProductDetailsByBarcode(self::request(), new Response(), ['barcode' => 'COVERAGE-RETIRED']),
			400,
			'A barcode mapping to an inactive product is refused'
		);

		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->ProductDetailsByBarcode(self::request(), new Response(), ['barcode' => 'grcy:r:1']),
			400,
			'A Grocycode naming something that is not a product is refused'
		);

		$details = $this->expectStatus(
			fn() => self::$stock->ProductDetailsByBarcode(self::request(), new Response(), ['barcode' => '4006381333931']),
			200,
			'A barcode a product does carry resolves'
		);
		self::assertSame(self::$ids['staple'], (int)$details['product']['id'], 'and resolves to that product');
	}

	/**
	 * A product Grocycode may carry the stock entry it was printed for, which the by-barcode
	 * booking routes inject as stock_entry_id - the scanner's way of saying "this jar", not
	 * "this product".
	 */
	#[Depends('testCreatesFixtures')]
	public function testByBarcodeBookingsHonourTheStockEntryInTheGrocycode(): void
	{
		// Two purchases rather than a purchase and a transfer: a transfer copies the source
		// entry's stock_id onto the new row, so the two halves of a transferred entry cannot
		// be told apart by the id a Grocycode carries.
		self::$ids['scanned'] = self::insertProduct('Coverage Scanned');

		$this->expectStatus(
			fn() => self::$stock->AddProduct(self::request('POST', ['amount' => 2, 'location_id' => self::$ids['pantry'], 'best_before_date' => self::FAR_FUTURE_DATE, 'purchased_date' => self::CLOSED_MONTH_DATE]), new Response(), ['productId' => self::$ids['scanned']]),
			200,
			'The later-due entry is purchased into the pantry'
		);
		$this->expectStatus(
			fn() => self::$stock->AddProduct(self::request('POST', ['amount' => 3, 'location_id' => self::$ids['freezer'], 'best_before_date' => '2034-01-31', 'purchased_date' => self::CLOSED_MONTH_DATE]), new Response(), ['productId' => self::$ids['scanned']]),
			200,
			'The sooner-due entry is purchased into the freezer'
		);

		$entryAt = self::$db->prepare('SELECT stock_id FROM stock WHERE product_id = ? AND location_id = ?');
		$entryAt->execute([self::$ids['scanned'], self::$ids['pantry']]);
		$pantryStockId = $entryAt->fetchColumn();
		$grocycode = 'grcy:p:' . self::$ids['scanned'] . ':' . $pantryStockId;

		$amountAt = self::$db->prepare('SELECT COALESCE(SUM(amount), 0) FROM stock WHERE product_id = ? AND location_id = ?');

		// Default consume order would take the sooner-due freezer entry, so the freezer
		// amount below is the negative control for the id having been honoured at all.
		$this->expectStatus(
			fn() => self::$stock->ConsumeProductByBarcode(self::request('POST', ['amount' => 1]), new Response(), ['barcode' => $grocycode]),
			200,
			'Consuming by a Grocycode carrying a stock entry is accepted'
		);
		$amountAt->execute([self::$ids['scanned'], self::$ids['pantry']]);
		self::assertSame(1.0, (float)$amountAt->fetchColumn(), 'The entry the code names lost the unit');
		$amountAt->execute([self::$ids['scanned'], self::$ids['freezer']]);
		self::assertSame(3.0, (float)$amountAt->fetchColumn(), 'The entry that would have been consumed by default was not touched');

		$this->expectStatus(
			fn() => self::$stock->OpenProductByBarcode(self::request('POST', ['amount' => 1]), new Response(), ['barcode' => $grocycode]),
			200,
			'Opening by the same Grocycode is accepted'
		);
		$openState = self::$db->prepare('SELECT open FROM stock WHERE stock_id = ?');
		$openState->execute([$pantryStockId]);
		self::assertSame(1, (int)$openState->fetchColumn(), 'The entry the code names is the one that was opened');

		$entryAt->execute([self::$ids['scanned'], self::$ids['freezer']]);
		$freezerStockId = $entryAt->fetchColumn();

		$this->expectStatus(
			fn() => self::$stock->TransferProductByBarcode(self::request('POST', ['amount' => 1, 'location_id_from' => self::$ids['freezer'], 'location_id_to' => self::$ids['pantry']]), new Response(), ['barcode' => 'grcy:p:' . self::$ids['scanned'] . ':' . $freezerStockId]),
			200,
			'Transferring by a Grocycode carrying a stock entry is accepted'
		);
		$amountAt->execute([self::$ids['scanned'], self::$ids['freezer']]);
		self::assertSame(2.0, (float)$amountAt->fetchColumn(), 'The named entry gave up one unit');
		self::assertSame(4.0, self::stockAmount(self::$ids['scanned']), 'and the transfer neither created nor destroyed stock');
	}

	// ------------------------------------------------------------------------------
	// Reads: product details, entries, locations, volatile stock, price history
	// ------------------------------------------------------------------------------

	/**
	 * A product with no stock_current row at all: every stock figure reads zero, and
	 * is_aggregated_amount has to reach the wire as the documented `false` rather than the
	 * `0` the fallback object carries (services/WireBooleans.php, issue #230). No other
	 * test drives this route for an unstocked product.
	 */
	#[Depends('testCreatesFixtures')]
	public function testProductDetailsOfAnUnstockedProductReportsZeroAndABooleanFlag(): void
	{
		$details = $this->expectStatus(
			fn() => self::$stock->ProductDetails(self::request(), new Response(), ['productId' => self::$ids['zero_stock']]),
			200,
			'Details of a product that was never stocked are readable'
		);

		self::assertSame(0.0, (float)$details['stock_amount'], 'No stock means an amount of zero, not a missing key');
		self::assertSame(0.0, (float)$details['stock_amount_aggregated']);
		self::assertSame(0.0, (float)$details['stock_amount_opened']);
		self::assertSame(0.0, (float)$details['stock_value']);
		self::assertArrayHasKey('is_aggregated_amount', $details, 'The flag is present even with no stock row to read it from');
		self::assertIsBool($details['is_aggregated_amount'], 'It is a boolean on the wire, not the 0 the fallback object holds');
		self::assertFalse($details['is_aggregated_amount'], 'A product with no stock aggregates nothing');

		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->ProductDetails(self::request(), new Response(), ['productId' => 987654]),
			400,
			'Details of a product id that does not exist are refused'
		);
	}

	/**
	 * include_sub_products is documented on both entry and location reads; with a real
	 * parent/child pair the difference between the two answers is what proves it was read.
	 */
	#[Depends('testCreatesFixtures')]
	public function testSubProductEntriesAndLocationsAppearOnlyWhenAskedFor(): void
	{
		self::$ids['parent'] = self::insertProduct('Coverage Parent');
		self::$ids['child'] = self::insertProduct('Coverage Child', ['parent_product_id' => self::$ids['parent'], 'location_id' => self::$ids['pantry']]);

		$this->expectStatus(
			fn() => self::$stock->AddProduct(self::request('POST', ['amount' => 2, 'best_before_date' => self::FAR_FUTURE_DATE, 'purchased_date' => self::CLOSED_MONTH_DATE]), new Response(), ['productId' => self::$ids['child']]),
			200,
			'The sub product is stocked'
		);

		$plain = $this->expectStatus(
			fn() => self::$stock->ProductStockEntries(self::request(), new Response(), ['productId' => self::$ids['parent']]),
			200,
			'The parent product entry list is readable'
		);
		self::assertSame([], $plain, 'The parent has no stock of its own');

		$withSubs = $this->expectStatus(
			fn() => self::$stock->ProductStockEntries(self::request('GET', null, ['include_sub_products' => 'true']), new Response(), ['productId' => self::$ids['parent']]),
			200,
			'The parent product entry list including sub products is readable'
		);
		self::assertCount(1, $withSubs, 'Asking for sub products returns the child stock entry');
		self::assertSame(self::$ids['child'], (int)$withSubs[0]['product_id']);

		$plainLocations = $this->expectStatus(
			fn() => self::$stock->ProductStockLocations(self::request(), new Response(), ['productId' => self::$ids['parent']]),
			200,
			'The parent product location list is readable'
		);
		self::assertSame([], $plainLocations, 'The parent is stocked nowhere of its own');

		$withSubLocations = $this->expectStatus(
			fn() => self::$stock->ProductStockLocations(self::request('GET', null, ['include_sub_products' => 'true']), new Response(), ['productId' => self::$ids['parent']]),
			200,
			'The parent product location list including sub products is readable'
		);
		self::assertCount(1, $withSubLocations, 'Asking for sub products returns the location the child is stocked at');
		self::assertSame(self::$ids['pantry'], (int)$withSubLocations[0]['location_id']);
	}

	/**
	 * The due_soon_days query parameter sets the volatile stock horizon: a product due in three
	 * days
	 * is absent with a one day horizon and listed with a ten day one.
	 */
	#[Depends('testCreatesFixtures')]
	public function testVolatileStockDueSoonHorizonIsTheQueryParameter(): void
	{
		self::$ids['due_soon'] = self::insertProduct('Coverage Due Soon');
		$dueInThreeDays = (new \DateTimeImmutable('today'))->modify('+3 days')->format('Y-m-d');

		$this->expectStatus(
			fn() => self::$stock->AddProduct(self::request('POST', ['amount' => 1, 'best_before_date' => $dueInThreeDays, 'purchased_date' => self::CLOSED_MONTH_DATE]), new Response(), ['productId' => self::$ids['due_soon']]),
			200,
			'A product due in three days is stocked'
		);

		$narrow = $this->expectStatus(
			fn() => self::$stock->CurrentVolatileStock(self::request('GET', null, ['due_soon_days' => 1]), new Response(), []),
			200,
			'Volatile stock with a one day horizon is readable'
		);
		self::assertNotContains(self::$ids['due_soon'], array_map('intval', array_column($narrow['due_products'], 'product_id')), 'A one day horizon does not reach three days out');

		$wide = $this->expectStatus(
			fn() => self::$stock->CurrentVolatileStock(self::request('GET', null, ['due_soon_days' => 10]), new Response(), []),
			200,
			'Volatile stock with a ten day horizon is readable'
		);
		self::assertContains(self::$ids['due_soon'], array_map('intval', array_column($wide['due_products'], 'product_id')), 'A ten day horizon does');
	}

	/**
	 * The price history of a purchased product is returned and non-empty, and one for a product id
	 * that does not exist is refused with 400.
	 */
	#[Depends('testPurchaseCarriesEveryOptionalBodyFieldOntoTheLedger')]
	public function testPriceHistoryReadsPurchasesAndRefusesAnUnknownProduct(): void
	{
		$history = $this->expectStatus(
			fn() => self::$stock->ProductPriceHistory(self::request(), new Response(), ['productId' => self::$ids['staple']]),
			200,
			'The price history of a purchased product is readable'
		);
		self::assertNotEmpty($history, 'The purchases above are in the history');

		$this->expectStatus(
			fn() => self::$stock->ProductPriceHistory(self::request(), new Response(), ['productId' => 987654]),
			400,
			'The price history of a product id that does not exist is refused'
		);
	}

	// ------------------------------------------------------------------------------
	// Editing a single entry: PUT /api/stock/entry/{entryId}
	// ------------------------------------------------------------------------------

	/**
	 * Editing a stock entry to open writes old and new edit rows, stamps today as the opened date
	 * and
	 * stores the edited price and note; an unknown entry id or a body with no amount is refused
	 * with
	 * 400.
	 */
	#[Depends('testCreatesFixtures')]
	public function testEditingAnEntryOpenFlagStampsTheOpenedDateAndRefusesUnknownEntries(): void
	{
		self::$ids['editable'] = self::insertProduct('Coverage Editable');
		$this->expectStatus(
			fn() => self::$stock->AddProduct(self::request('POST', ['amount' => 2, 'best_before_date' => self::FAR_FUTURE_DATE, 'purchased_date' => self::CLOSED_MONTH_DATE, 'price' => 1.0]), new Response(), ['productId' => self::$ids['editable']]),
			200,
			'The editable product is stocked'
		);

		$entryId = self::$db->prepare('SELECT id FROM stock WHERE product_id = ?');
		$entryId->execute([self::$ids['editable']]);
		$entryId = (int)$entryId->fetchColumn();

		// `open` and `purchased_date` are read unconditionally by this route (see its
		// docblock), so a complete body carries them.
		$edit = [
			'amount' => 2,
			'open' => true,
			'purchased_date' => self::CLOSED_MONTH_DATE,
			'best_before_date' => self::FAR_FUTURE_DATE,
			'price' => 1.5,
			'location_id' => self::$ids['pantry'],
			'shopping_location_id' => self::$ids['grocer'],
			'note' => 'Coverage edit note',
		];

		$rows = $this->expectStatus(
			fn() => self::$stock->EditStockEntry(self::request('PUT', $edit), new Response(), ['entryId' => $entryId]),
			200,
			'Editing an entry open is accepted'
		);

		$types = array_column($rows, 'transaction_type');
		self::assertContains(StockService::TRANSACTION_TYPE_STOCK_EDIT_OLD, $types, 'An edit records what the entry was');
		self::assertContains(StockService::TRANSACTION_TYPE_STOCK_EDIT_NEW, $types, 'and what it became');

		$entry = self::$db->prepare('SELECT open, opened_date, price, note FROM stock WHERE id = ?');
		$entry->execute([$entryId]);
		$entry = $entry->fetch(PDO::FETCH_ASSOC);
		self::assertSame(1, (int)$entry['open'], 'The entry is open');
		self::assertSame(date('Y-m-d'), $entry['opened_date'], 'Opening it through an edit stamps today as the opened date');
		self::assertSame(1.5, (float)$entry['price'], 'The edited price is stored');
		self::assertSame('Coverage edit note', $entry['note']);

		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->EditStockEntry(self::request('PUT', $edit), new Response(), ['entryId' => 987654]),
			400,
			'Editing a stock entry id that does not exist is refused'
		);

		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->EditStockEntry(self::request('PUT', ['open' => false, 'purchased_date' => self::CLOSED_MONTH_DATE]), new Response(), ['entryId' => $entryId]),
			400,
			'An edit body with no amount is refused'
		);
	}

	// ------------------------------------------------------------------------------
	// Shopping list writes
	// ------------------------------------------------------------------------------

	/**
	 * Adding a product to a named shopping list inserts an entry with the given unit, note and
	 * list,
	 * and adding the same product again raises that entry's amount instead of creating a second
	 * one.
	 */
	#[Depends('testCreatesFixtures')]
	public function testShoppingListAddProductInsertsThenAccumulates(): void
	{
		self::$db->exec('DELETE FROM shopping_list');

		$this->expectStatus(
			fn() => self::$stock->AddProductToShoppingList(self::request('POST', [
				'product_id' => self::$ids['staple'],
				'product_amount' => 2,
				'qu_id' => 2,
				'note' => 'Coverage list note',
				'list_id' => self::$ids['second_list'],
			]), new Response(), []),
			204,
			'Adding a product to a named list is accepted'
		);

		$entryQuery = self::$db->prepare('SELECT amount, qu_id, note, shopping_list_id FROM shopping_list WHERE product_id = ?');
		$entryQuery->execute([self::$ids['staple']]);
		$entry = $entryQuery->fetch(PDO::FETCH_ASSOC);
		self::assertSame(2.0, (float)$entry['amount']);
		self::assertSame(2, (int)$entry['qu_id'], 'The named quantity unit is used, not the product default');
		self::assertSame('Coverage list note', $entry['note']);
		self::assertSame(self::$ids['second_list'], (int)$entry['shopping_list_id'], 'The item is on the named list');

		$this->expectStatus(
			fn() => self::$stock->AddProductToShoppingList(self::request('POST', ['product_id' => self::$ids['staple'], 'product_amount' => 3, 'list_id' => self::$ids['second_list']]), new Response(), []),
			204,
			'Adding the same product again is accepted'
		);

		$entryQuery->execute([self::$ids['staple']]);
		$entry = $entryQuery->fetch(PDO::FETCH_ASSOC);
		self::assertSame(5.0, (float)$entry['amount'], 'A second add accumulates onto the existing entry');
		self::assertSame(1, (int)self::$db->query('SELECT COUNT(*) FROM shopping_list')->fetchColumn(), 'and does not create a second one');
	}

	/**
	 * Adding to the shopping list with no product id, to a list that does not exist, or a product
	 * that
	 * does not exist is refused with 400 and adds no row.
	 */
	#[Depends('testShoppingListAddProductInsertsThenAccumulates')]
	public function testShoppingListAddProductRefusesMissingEntities(): void
	{
		$before = self::$db->query('SELECT COUNT(*) FROM shopping_list')->fetchColumn();

		$this->expectStatus(
			fn() => self::$stock->AddProductToShoppingList(self::request('POST', ['product_amount' => 1]), new Response(), []),
			400,
			'Adding to the shopping list with no product id is refused'
		);

		$this->expectStatus(
			fn() => self::$stock->AddProductToShoppingList(self::request('POST', ['product_id' => self::$ids['staple'], 'list_id' => 987654]), new Response(), []),
			400,
			'Adding to a shopping list that does not exist is refused'
		);

		$this->expectStatus(
			fn() => self::$stock->AddProductToShoppingList(self::request('POST', ['product_id' => 987654]), new Response(), []),
			400,
			'Adding a product that does not exist is refused'
		);

		self::assertSame($before, self::$db->query('SELECT COUNT(*) FROM shopping_list')->fetchColumn(), 'None of the refusals added a row');
	}

	/**
	 * The entry the removals work on is written here rather than inherited from the adder
	 * above. Several tests in this class clear the shopping list as their own first step,
	 * so an amount left behind by a predecessor is an amount any of them can take away,
	 * and the removal would then be asserted against a row that is not there.
	 */
	#[Depends('testCreatesFixtures')]
	public function testShoppingListRemoveProductDecrementsThenDeletes(): void
	{
		self::$db->exec('DELETE FROM shopping_list');
		self::insertRow('shopping_list', [
			'product_id' => self::$ids['staple'],
			'amount' => 5,
			'qu_id' => 2,
			'shopping_list_id' => self::$ids['second_list'],
		]);

		$this->expectStatus(
			fn() => self::$stock->RemoveProductFromShoppingList(self::request('POST', ['product_id' => self::$ids['staple'], 'product_amount' => 2, 'list_id' => self::$ids['second_list']]), new Response(), []),
			204,
			'Removing part of the amount is accepted'
		);

		$amount = self::$db->prepare('SELECT amount FROM shopping_list WHERE product_id = ?');
		$amount->execute([self::$ids['staple']]);
		self::assertSame(3.0, (float)$amount->fetchColumn(), 'The entry keeps the rest of the amount');

		$this->expectStatus(
			fn() => self::$stock->RemoveProductFromShoppingList(self::request('POST', ['product_id' => self::$ids['staple'], 'product_amount' => 3, 'list_id' => self::$ids['second_list']]), new Response(), []),
			204,
			'Removing the rest is accepted'
		);
		$amount->execute([self::$ids['staple']]);
		self::assertFalse($amount->fetchColumn(), 'An entry taken down to nothing is deleted rather than left at zero');

		$this->expectStatus(
			fn() => self::$stock->RemoveProductFromShoppingList(self::request('POST', ['product_amount' => 1]), new Response(), []),
			400,
			'Removing with no product id is refused'
		);

		$this->expectStatus(
			fn() => self::$stock->RemoveProductFromShoppingList(self::request('POST', ['product_id' => self::$ids['staple'], 'list_id' => 987654]), new Response(), []),
			400,
			'Removing from a shopping list that does not exist is refused'
		);
	}

	/**
	 * Clearing a list with done_only removes just the done item, and clearing it without that flag
	 * empties the list.
	 */
	#[Depends('testShoppingListRemoveProductDecrementsThenDeletes')]
	public function testShoppingListClearRemovesDoneItemsOnlyWhenAsked(): void
	{
		self::$db->exec('DELETE FROM shopping_list');
		$list = self::$ids['second_list'];
		self::insertRow('shopping_list', ['product_id' => self::$ids['staple'], 'amount' => 1, 'shopping_list_id' => $list, 'done' => 1]);
		self::insertRow('shopping_list', ['product_id' => self::$ids['spare'], 'amount' => 1, 'shopping_list_id' => $list, 'done' => 0]);

		$this->expectStatus(
			fn() => self::$stock->ClearShoppingList(self::request('POST', ['list_id' => $list, 'done_only' => true]), new Response(), []),
			204,
			'Clearing only the done items is accepted'
		);

		$remaining = self::$db->query('SELECT product_id FROM shopping_list')->fetchAll(PDO::FETCH_COLUMN);
		self::assertSame([self::$ids['spare']], array_map('intval', $remaining), 'The done item went and the undone one stayed');

		$this->expectStatus(
			fn() => self::$stock->ClearShoppingList(self::request('POST', ['list_id' => $list]), new Response(), []),
			204,
			'Clearing the whole list is accepted'
		);
		self::assertSame(0, (int)self::$db->query('SELECT COUNT(*) FROM shopping_list')->fetchColumn(), 'The list is empty');

		$this->expectStatus(
			fn() => self::$stock->ClearShoppingList(self::request('POST', ['list_id' => 987654]), new Response(), []),
			400,
			'Clearing a shopping list that does not exist is refused'
		);
	}

	/**
	 * The three bulk adders each select a different set and each skip products already on
	 * a list, so they are asserted in sequence against one list: expired first, then
	 * overdue (which must not re-add the expired product), then missing.
	 */
	#[Depends('testShoppingListClearRemovesDoneItemsOnlyWhenAsked')]
	public function testShoppingListBulkAddersSelectTheirOwnSets(): void
	{
		self::$db->exec('DELETE FROM shopping_list');
		$list = self::$ids['second_list'];

		$this->expectStatus(
			fn() => self::$stock->AddProduct(self::request('POST', ['amount' => 1, 'best_before_date' => self::LONG_PAST_DATE, 'purchased_date' => self::LONG_PAST_DATE]), new Response(), ['productId' => self::$ids['expired']]),
			200,
			'A long expired entry is stocked'
		);
		$this->expectStatus(
			fn() => self::$stock->AddProduct(self::request('POST', ['amount' => 1, 'best_before_date' => self::LONG_PAST_DATE, 'purchased_date' => self::LONG_PAST_DATE]), new Response(), ['productId' => self::$ids['overdue']]),
			200,
			'A long overdue entry is stocked'
		);

		$onList = function () use ($list): array
		{
			$rows = self::$db->prepare('SELECT product_id FROM shopping_list WHERE shopping_list_id = ? ORDER BY product_id');
			$rows->execute([$list]);
			return array_map('intval', $rows->fetchAll(PDO::FETCH_COLUMN));
		};

		$this->expectStatus(
			fn() => self::$stock->AddExpiredProductsToShoppingList(self::request('POST', ['list_id' => $list]), new Response(), []),
			204,
			'Adding expired products to a named list is accepted'
		);
		self::assertSame([self::$ids['expired']], $onList(), 'Only the product whose due type is expiration was added');

		$this->expectStatus(
			fn() => self::$stock->AddOverdueProductsToShoppingList(self::request('POST', ['list_id' => $list]), new Response(), []),
			204,
			'Adding overdue products to a named list is accepted'
		);
		$afterOverdue = $onList();
		self::assertContains(self::$ids['overdue'], $afterOverdue, 'The overdue product was added');
		self::assertCount(2, $afterOverdue, 'and the expired one was not added a second time');

		$this->expectStatus(
			fn() => self::$stock->AddMissingProductsToShoppingList(self::request('POST', ['list_id' => $list]), new Response(), []),
			204,
			'Adding products below their minimum stock to a named list is accepted'
		);
		self::assertContains(self::$ids['understocked'], $onList(), 'The product below its minimum stock amount was added');

		$missing = self::$db->prepare('SELECT amount, qu_id FROM shopping_list WHERE product_id = ?');
		$missing->execute([self::$ids['understocked']]);
		$missing = $missing->fetch(PDO::FETCH_ASSOC);
		self::assertSame(4.0, (float)$missing['amount'], 'The amount added is the shortfall to the minimum stock amount');
		self::assertSame(2, (int)$missing['qu_id'], 'in the purchase quantity unit');

		// Negative control: a well stocked product is in none of the three sets.
		self::assertNotContains(self::$ids['staple'], $onList(), 'A stocked product that is not due is added by none of the three');

		foreach (['AddExpiredProductsToShoppingList', 'AddOverdueProductsToShoppingList', 'AddMissingProductsToShoppingList'] as $method)
		{
			$this->expectStatus(
				fn() => self::$stock->{$method}(self::request('POST', ['list_id' => 987654]), new Response(), []),
				400,
				"$method against a shopping list that does not exist is refused"
			);
		}
	}

	// ------------------------------------------------------------------------------
	// Spendings report: StockReportsService
	// ------------------------------------------------------------------------------

	private static function spendingsRows(
		?string $start = '2026-05-01',
		?string $end = '2026-05-31',
		string $groupBy = StockReportsService::GROUP_BY_PRODUCT,
		$productGroup = null
	): array
	{
		return array_map('get_object_vars', StockReportsService::GetInstance()->GetSpendings($start, $end, $groupBy, $productGroup));
	}

	private function bookSpending(int $productId, float $amount, float $price, string $date, ?int $store = null, string $type = StockService::TRANSACTION_TYPE_PURCHASE): void
	{
		$this->expectStatus(
			fn() => self::$stock->AddProduct(self::request('POST', [
				'amount' => $amount,
				'price' => $price,
				'purchased_date' => $date,
				'best_before_date' => self::FAR_FUTURE_DATE,
				'shopping_location_id' => $store,
				'transaction_type' => $type,
			]), new Response(), ['productId' => $productId]),
			200,
			"A $type of product $productId on $date is accepted"
		);
	}

	/** Purchases on and around the pinned report range, with different group and store totals. */
	#[Depends('testCreatesFixtures')]
	public function testCreatesSpendingsFixture(): void
	{
		self::grantStockAndList();
		// Each lowercase first name sorts ahead of its uppercase counterpart under NOCASE.
		self::$ids['spend_group_a'] = self::insertRow('product_groups', ['name' => 'coverage spend Group']);
		self::$ids['spend_group_b'] = self::insertRow('product_groups', ['name' => 'Coverage Spend Other Group']);
		self::$ids['spend_grocer'] = self::insertRow('shopping_locations', ['name' => 'coverage spend Grocer']);
		self::$ids['spend_market'] = self::insertRow('shopping_locations', ['name' => 'Coverage Spend Market']);
		self::$ids['spend_a'] = self::insertProduct('coverage spend A', ['product_group_id' => self::$ids['spend_group_a']]);
		self::$ids['spend_b'] = self::insertProduct('Coverage Spend B', ['product_group_id' => self::$ids['spend_group_b']]);
		self::$ids['spend_c'] = self::insertProduct('Coverage Spend C');
		self::$ids['spend_d'] = self::insertProduct('Coverage Spend D', ['product_group_id' => self::$ids['spend_group_a']]);

		$this->bookSpending(self::$ids['spend_a'], 1, 11, '2026-04-30', self::$ids['spend_grocer']);
		$this->bookSpending(self::$ids['spend_a'], 4, 2.50, '2026-05-01', self::$ids['spend_grocer']);
		$this->bookSpending(self::$ids['spend_b'], 2, 1.25, '2026-05-12', self::$ids['spend_market']);
		$this->bookSpending(self::$ids['spend_a'], 3, 9.00, '2026-05-15', self::$ids['spend_grocer'], StockService::TRANSACTION_TYPE_SELF_PRODUCTION);
		$this->bookSpending(self::$ids['spend_c'], 1, 7.00, '2026-05-20');
		$this->bookSpending(self::$ids['spend_d'], 2, 1.50, '2026-05-20', self::$ids['spend_grocer']);
		$this->bookSpending(self::$ids['spend_a'], 0.75, 0.125, '2026-05-31', self::$ids['spend_market']);
		$this->bookSpending(self::$ids['spend_a'], 1, 13, '2026-06-01', self::$ids['spend_market']);
	}

	/** Product records retain their group metadata, unrounded float totals and name order. */
	#[Depends('testCreatesSpendingsFixture')]
	public function testSpendingsByProductSumsAmountTimesPriceAndExcludesSelfProduction(): void
	{
		self::assertSame([
			['id' => self::$ids['spend_a'], 'name' => 'coverage spend A', 'group_id' => self::$ids['spend_group_a'], 'group_name' => 'coverage spend Group', 'total' => 10.09375],
			['id' => self::$ids['spend_b'], 'name' => 'Coverage Spend B', 'group_id' => self::$ids['spend_group_b'], 'group_name' => 'Coverage Spend Other Group', 'total' => 2.5],
			['id' => self::$ids['spend_c'], 'name' => 'Coverage Spend C', 'group_id' => null, 'group_name' => null, 'total' => 7.0],
			['id' => self::$ids['spend_d'], 'name' => 'Coverage Spend D', 'group_id' => self::$ids['spend_group_a'], 'group_name' => 'coverage spend Group', 'total' => 3.0],
		], self::spendingsRows());
	}

	/** Each aggregate returns only id, name and total, with the unassigned row last. */
	#[Depends('testCreatesSpendingsFixture')]
	public function testSpendingsGroupedByProductGroupAndByStore(): void
	{
		self::assertSame([
			['id' => self::$ids['spend_group_a'], 'name' => 'coverage spend Group', 'total' => 13.09375],
			['id' => self::$ids['spend_group_b'], 'name' => 'Coverage Spend Other Group', 'total' => 2.5],
			['id' => null, 'name' => null, 'total' => 7.0],
		], self::spendingsRows(groupBy: StockReportsService::GROUP_BY_PRODUCTGROUP, productGroup: 'ungrouped'));

		self::assertSame([
			['id' => self::$ids['spend_grocer'], 'name' => 'coverage spend Grocer', 'total' => 13.0],
			['id' => self::$ids['spend_market'], 'name' => 'Coverage Spend Market', 'total' => 2.59375],
			['id' => null, 'name' => null, 'total' => 7.0],
		], self::spendingsRows(groupBy: StockReportsService::GROUP_BY_STORE, productGroup: self::$ids['spend_group_a']));
	}

	#[Depends('testCreatesSpendingsFixture')]
	public function testSpendingsIncludesBothDateBoundsAndAcceptsAnEmptyRange(): void
	{
		self::assertSame([10.0], array_column(self::spendingsRows('2026-05-01', '2026-05-01'), 'total'));
		self::assertSame([0.09375], array_column(self::spendingsRows('2026-05-31', '2026-05-31'), 'total'));
		self::assertSame([], self::spendingsRows('2026-05-31', '2026-05-01'));
	}

	#[Depends('testCreatesSpendingsFixture')]
	public function testSpendingsProductGroupFilterNarrowsTheProductReport(): void
	{
		$all = self::spendingsRows();
		foreach ([self::$ids['spend_group_a'], (string)self::$ids['spend_group_a']] as $groupId)
		{
			self::assertSame([$all[0], $all[3]], self::spendingsRows(productGroup: $groupId));
		}
		self::assertSame([$all[2]], self::spendingsRows(productGroup: 'ungrouped'));
		self::assertSame([], self::spendingsRows(productGroup: '987654'));
		self::assertSame($all, self::spendingsRows(productGroup: 'all'));
		self::assertSame($all, self::spendingsRows(productGroup: 'not-a-group'));
		self::assertSame($all, self::spendingsRows(groupBy: 'unknown-grouping'));
	}

	#[Depends('testCreatesSpendingsFixture')]
	public function testSpendingsProductGroupFilterPreservesPostgresIntegerRange(): void
	{
		// A PHP-valid integer beyond PostgreSQL's group id range fails at the database.
		$this->expectException(PDOException::class);
		$this->expectExceptionCode('22003');
		self::spendingsRows(productGroup: '2147483648');
	}

	/** A month in which nothing was bought yields an empty report under every grouping. */
	#[Depends('testCreatesSpendingsFixture')]
	public function testSpendingsOfAMonthWithNoPurchasesIsEmpty(): void
	{
		foreach ([StockReportsService::GROUP_BY_PRODUCT, StockReportsService::GROUP_BY_PRODUCTGROUP, StockReportsService::GROUP_BY_STORE] as $groupBy)
		{
			self::assertSame([], self::spendingsRows('2026-01-01', '2026-01-31', $groupBy));
		}
	}

	#[Depends('testCreatesSpendingsFixture')]
	public function testSpendingsDefaultRangeStartsAtTheCurrentMonthAndHasNoUpperBound(): void
	{
		$productId = self::insertProduct('Coverage Spend Current and Future Months');
		$firstDay = new \DateTimeImmutable(date('Y-m-01'));
		$this->bookSpending($productId, 1, 20, $firstDay->modify('-1 day')->format('Y-m-d'));
		$this->bookSpending($productId, 2, 3, $firstDay->format('Y-m-d'));
		$this->bookSpending($productId, 1, 5, $firstDay->modify('+1 month')->format('Y-m-d'));

		foreach ([
			[null, null],
			['2026-05-01', null],
			[null, '2026-05-31'],
			['not a date', '2026-05-31'],
			['2026-05-01', 'not a date'],
			['2026-05-01 00:00:00', '2026-05-31'],
			['2026-05-01', '2026-04-31'],
		] as [$start, $end])
		{
			$totals = array_column(self::spendingsRows($start, $end), 'total', 'id');
			self::assertSame(11.0, $totals[$productId] ?? null);
		}
	}

	#[Depends('testCreatesSpendingsFixture')]
	public function testSpendingsPageRequiresStockAndPriceVisibilityBeforeRendering(): void
	{
		$controller = new StockReportsController(self::$container);
		$request = self::request()->withQueryParams(['start_date' => '2026-05-01', 'end_date' => '2026-05-31']);
		$report = fn() => $controller->Spendings($request, new Response(), []);

		try
		{
			self::grant([]);
			$denial = $this->expectStatus($report, 403, 'The spending report requires stock access');
			self::assertSame('Permission missing: STOCK_JOURNAL_READ', $denial['error_message']);

			self::grant(['STOCK_VIEW']);
			$denial = $this->expectStatus($report, 403, 'Stock access alone cannot read the spending report');
			self::assertSame('Permission missing: STOCK_PRICES_VIEW', $denial['error_message']);

			$reportReads = ['STOCK_JOURNAL_READ', 'STOCK_PRICES_VIEW', 'PRODUCT_GROUPS_READ'];
			self::grant($reportReads);
			$this->expectStatus($report, 403, 'Grouping by product also reads products');
			self::grant([...$reportReads, 'PRODUCTS_READ']);
			$response = $report();
			self::assertSame(200, $response->getStatusCode());
			self::assertStringContainsString('coverage spend A', (string)$response->getBody());
			self::assertStringContainsString('data-chart-value="10.09375"', (string)$response->getBody());

			$storeRequest = $request->withQueryParams($request->getQueryParams() + ['group-by' => 'store']);
			$this->expectStatus(fn () => $controller->Spendings($storeRequest, new Response(), []), 403, 'Grouping by store also reads stores');
			self::grant([...$reportReads, 'STORES_READ']);
			$byStore = $controller->Spendings($storeRequest, new Response(), []);
			self::assertSame(200, $byStore->getStatusCode());
			preg_match_all('/data-chart-value="([^"]+)"/', (string)$byStore->getBody(), $totals);
			self::assertSame(['13', '2.59375', '7'], $totals[1]);
		}
		finally
		{
			self::grantStockAndList();
		}
	}

	// ------------------------------------------------------------------------------
	// Permission refusal: every booking route, with the acting user holding every stock
	// leaf except the one the route names.
	// ------------------------------------------------------------------------------

	/**
	 * With every other stock permission granted, each booking route, the price read and the related
	 * edit routes refuse with 403 a caller who lacks that route's own permission leaf, and answer
	 * once
	 * the leaf is granted back.
	 */
	#[Depends('testCreatesFixtures')]
	public function testEveryBookingRouteRefusesTheCallerWithoutItsOwnLeaf(): void
	{
		$everyLeaf = [
			'STOCK_VIEW', 'STOCK_PURCHASE', 'STOCK_CONSUME', 'STOCK_OPEN', 'STOCK_TRANSFER',
			'STOCK_INVENTORY', 'STOCK_EDIT', 'STOCK_PRICES_VIEW',
			'SHOPPINGLIST_ITEMS_ADD', 'SHOPPINGLIST_ITEMS_DELETE',
		];

		$entryId = self::$db->prepare('SELECT id FROM stock WHERE product_id = ?');
		$entryId->execute([self::$ids['staple']]);
		$entryId = (int)$entryId->fetchColumn();

		$routes = [
			'STOCK_PURCHASE' => fn() => self::$stock->AddProduct(self::request('POST', ['amount' => 1]), new Response(), ['productId' => self::$ids['staple']]),
			'STOCK_CONSUME' => fn() => self::$stock->ConsumeProduct(self::request('POST', ['amount' => 1]), new Response(), ['productId' => self::$ids['staple']]),
			'STOCK_OPEN' => fn() => self::$stock->OpenProduct(self::request('POST', ['amount' => 1]), new Response(), ['productId' => self::$ids['staple']]),
			'STOCK_TRANSFER' => fn() => self::$stock->TransferProduct(self::request('POST', ['amount' => 1, 'location_id_from' => self::$ids['pantry'], 'location_id_to' => self::$ids['freezer']]), new Response(), ['productId' => self::$ids['staple']]),
			'STOCK_INVENTORY' => fn() => self::$stock->InventoryProduct(self::request('POST', ['new_amount' => 1]), new Response(), ['productId' => self::$ids['staple']]),
			'STOCK_EDIT' => fn() => self::$stock->EditStockEntry(self::request('PUT', ['amount' => 1, 'open' => false, 'purchased_date' => self::CLOSED_MONTH_DATE]), new Response(), ['entryId' => $entryId]),
			'SHOPPINGLIST_ITEMS_ADD' => fn() => self::$stock->AddProductToShoppingList(self::request('POST', ['product_id' => self::$ids['staple']]), new Response(), []),
			'SHOPPINGLIST_ITEMS_DELETE' => fn() => self::$stock->ClearShoppingList(self::request('POST', []), new Response(), []),
		];

		try
		{
			foreach ($routes as $leaf => $call)
			{
				self::grant(array_values(array_diff($everyLeaf, [$leaf])));
				$this->expectRefusalWithUntouchedLedger($call, 403, "The route requiring $leaf refuses a caller holding every other stock leaf");
			}

			// The same three STOCK_EDIT routes that share the leaf, so the refusal is not
			// only asserted for the one route that happens to be listed above.
			self::grant(array_values(array_diff($everyLeaf, ['STOCK_EDIT'])));
			$this->expectRefusalWithUntouchedLedger(fn() => self::$stock->MeasureStockEntry(self::request('POST', ['amount' => 1, 'qu_id' => 2]), new Response(), ['entryId' => $entryId]), 403, 'Measuring refuses a caller without STOCK_EDIT');
			$this->expectRefusalWithUntouchedLedger(fn() => self::$stock->WeighLocation(self::request('POST', ['gross_amount' => 500]), new Response(), ['locationId' => self::$ids['vessel']]), 403, 'Weighing refuses a caller without STOCK_EDIT');
			$this->expectRefusalWithUntouchedLedger(fn() => self::$stock->UndoTransaction(self::request('POST'), new Response(), ['transactionId' => 'whatever']), 403, 'Undoing a transaction refuses a caller without STOCK_EDIT');

			// A read whose whole body is prices: refusal, not an empty array. STOCK_PURCHASE
			// goes too - STOCK_PRICES_VIEW hangs under it in the permission hierarchy, so a
			// caller holding the parent resolves the child (docs/plans/19-rbac.md piece 2).
			self::grant(array_values(array_diff($everyLeaf, ['STOCK_PRICES_VIEW', 'STOCK_PURCHASE'])));
			$this->expectStatus(fn() => self::$stock->ProductPriceHistory(self::request(), new Response(), ['productId' => self::$ids['staple']]), 403, 'The price history refuses a caller without STOCK_PRICES_VIEW');

			// Negative control: with the leaf back, the same call is answered.
			self::grantStockAndList();
			$this->expectStatus(fn() => self::$stock->ProductPriceHistory(self::request(), new Response(), ['productId' => self::$ids['staple']]), 200, 'and answers the same caller once the leaf is granted');
		}
		finally
		{
			self::grantStockAndList();
		}
	}

	/**
	 * The current stock, volatile stock, product details, product entries and single booking reads
	 * refuse with 403 a caller without STOCK_VIEW.
	 */
	#[Depends('testCreatesFixtures')]
	public function testStockReadsRefuseACallerWithoutStockView(): void
	{
		try
		{
			self::grant(['SHOPPINGLIST_ITEMS_ADD']);

			foreach ([
				'the current stock list' => fn() => self::$stock->CurrentStock(self::request(), new Response(), []),
				'the volatile stock list' => fn() => self::$stock->CurrentVolatileStock(self::request(), new Response(), []),
				'product details' => fn() => self::$stock->ProductDetails(self::request(), new Response(), ['productId' => self::$ids['staple']]),
				'product stock entries' => fn() => self::$stock->ProductStockEntries(self::request(), new Response(), ['productId' => self::$ids['staple']]),
				'a single booking' => fn() => self::$stock->StockBooking(self::request(), new Response(), ['bookingId' => 1]),
			] as $what => $call)
			{
				$this->expectStatus($call, 403, "Reading $what refuses a caller without STOCK_VIEW");
			}
		}
		finally
		{
			self::grantStockAndList();
		}
	}

	// ------------------------------------------------------------------------------
	// Undoing bookings: what each transaction type puts back
	// ------------------------------------------------------------------------------

	/**
	 * Undoing a transfer transaction removes the destination row, restores the units at the source,
	 * creates or destroys no stock, and marks both halves of the transfer undone.
	 */
	#[Depends('testCreatesFixtures')]
	public function testUndoingATransferPutsTheStockBackWhereItCameFrom(): void
	{
		self::$ids['undo_transfer'] = self::insertProduct('Coverage Undo Transfer');
		$this->expectStatus(
			fn() => self::$stock->AddProduct(self::request('POST', ['amount' => 5, 'location_id' => self::$ids['pantry'], 'best_before_date' => self::FAR_FUTURE_DATE, 'purchased_date' => self::CLOSED_MONTH_DATE]), new Response(), ['productId' => self::$ids['undo_transfer']]),
			200,
			'The product is stocked in the pantry'
		);

		$rows = $this->expectStatus(
			fn() => self::$stock->TransferProduct(self::request('POST', ['amount' => 2, 'location_id_from' => self::$ids['pantry'], 'location_id_to' => self::$ids['freezer']]), new Response(), ['productId' => self::$ids['undo_transfer']]),
			200,
			'Two units are moved to the freezer'
		);
		$transactionId = $rows[0]['transaction_id'];

		$atLocation = self::$db->prepare('SELECT COALESCE(SUM(amount), 0) FROM stock WHERE product_id = ? AND location_id = ?');
		$atLocation->execute([self::$ids['undo_transfer'], self::$ids['freezer']]);
		self::assertSame(2.0, (float)$atLocation->fetchColumn(), 'The freezer holds the moved units before the undo');

		$this->expectStatus(
			fn() => self::$stock->UndoTransaction(self::request('POST'), new Response(), ['transactionId' => $transactionId]),
			204,
			'Undoing the transfer transaction is accepted'
		);

		$atLocation->execute([self::$ids['undo_transfer'], self::$ids['freezer']]);
		self::assertSame(0.0, (float)$atLocation->fetchColumn(), 'The destination row is gone again');
		$atLocation->execute([self::$ids['undo_transfer'], self::$ids['pantry']]);
		self::assertSame(5.0, (float)$atLocation->fetchColumn(), 'and every unit is back at the source');
		self::assertSame(5.0, self::stockAmount(self::$ids['undo_transfer']), 'with nothing created or destroyed on the way');

		$stillOpen = self::$db->prepare('SELECT COUNT(*) FROM stock_log WHERE transaction_id = ? AND undone = 0');
		$stillOpen->execute([$transactionId]);
		self::assertSame(0, (int)$stillOpen->fetchColumn(), 'Both halves of the transfer are marked undone, not just one');
	}

	/**
	 * Undoing an edit transaction restores the entry's amount, due date, price, location, sealed
	 * state, opened date and note to their values before the edit.
	 */
	#[Depends('testCreatesFixtures')]
	public function testUndoingAStockEditRestoresTheEntryAsItWas(): void
	{
		self::$ids['undo_edit'] = self::insertProduct('Coverage Undo Edit');
		$this->expectStatus(
			fn() => self::$stock->AddProduct(self::request('POST', ['amount' => 3, 'price' => 1.0, 'location_id' => self::$ids['pantry'], 'best_before_date' => self::FAR_FUTURE_DATE, 'purchased_date' => self::CLOSED_MONTH_DATE, 'note' => 'before the edit']), new Response(), ['productId' => self::$ids['undo_edit']]),
			200,
			'The product is stocked'
		);

		$entryId = self::$db->prepare('SELECT id FROM stock WHERE product_id = ?');
		$entryId->execute([self::$ids['undo_edit']]);
		$entryId = (int)$entryId->fetchColumn();

		$rows = $this->expectStatus(
			fn() => self::$stock->EditStockEntry(self::request('PUT', [
				'amount' => 1,
				'open' => true,
				'purchased_date' => self::CLOSED_MONTH_DATE,
				'best_before_date' => '2033-03-03',
				'price' => 9.0,
				'location_id' => self::$ids['freezer'],
				'note' => 'after the edit',
			]), new Response(), ['entryId' => $entryId]),
			200,
			'The entry is edited'
		);

		$this->expectStatus(
			fn() => self::$stock->UndoTransaction(self::request('POST'), new Response(), ['transactionId' => $rows[0]['transaction_id']]),
			204,
			'Undoing the edit transaction is accepted'
		);

		$entry = self::$db->prepare('SELECT amount, best_before_date, price, location_id, open, opened_date, note FROM stock WHERE id = ?');
		$entry->execute([$entryId]);
		$entry = $entry->fetch(PDO::FETCH_ASSOC);

		self::assertSame(3.0, (float)$entry['amount'], 'The amount is back');
		self::assertSame(self::FAR_FUTURE_DATE, $entry['best_before_date'], 'and the due date');
		self::assertSame(1.0, (float)$entry['price'], 'and the price');
		self::assertSame(self::$ids['pantry'], (int)$entry['location_id'], 'and the location');
		self::assertSame(0, (int)$entry['open'], 'and the entry is sealed again');
		self::assertNull($entry['opened_date'], 'with no opened date left behind');
		self::assertSame('before the edit', $entry['note'], 'and the note');
	}

	/**
	 * Undoing a re-measurement of an open jar restores every measurement column to the reading
	 * taken
	 * at opening.
	 */
	#[Depends('testOpenWithAGrossMeasurementStoresNetContentsAndWhenTheyWereMeasured')]
	public function testUndoingAMeasurementRestoresThePreviousReading(): void
	{
		$entryId = self::$db->prepare('SELECT id FROM stock WHERE stock_id = ?');
		$entryId->execute([self::$ids['jar_full_entry']]);
		$entryId = (int)$entryId->fetchColumn();

		$before = self::$db->prepare('SELECT opened_amount, opened_qu_id, opened_tare, opened_measured_at FROM stock WHERE id = ?');
		$before->execute([$entryId]);
		$before = $before->fetch(PDO::FETCH_ASSOC);

		$rows = $this->expectStatus(
			fn() => self::$stock->MeasureStockEntry(self::request('POST', ['amount' => 300, 'qu_id' => self::$ids['gram']]), new Response(), ['entryId' => $entryId]),
			200,
			'Re-measuring the open jar is accepted'
		);

		$types = array_column($rows, 'transaction_type');
		self::assertContains(StockService::TRANSACTION_TYPE_STOCK_MEASURED_OLD, $types, 'A measurement records the reading it replaced');
		self::assertContains(StockService::TRANSACTION_TYPE_STOCK_MEASURED_NEW, $types, 'and the new one');

		$after = self::$db->prepare('SELECT opened_amount, opened_tare, amount FROM stock WHERE id = ?');
		$after->execute([$entryId]);
		$after = $after->fetch(PDO::FETCH_ASSOC);
		self::assertSame(300.0, (float)$after['opened_amount'], 'The entry now carries the new reading');
		self::assertNull($after['opened_tare'], 'A net reading records no tare');
		self::assertSame(1.0, (float)$after['amount'], 'and measuring never changes how many containers there are');

		$this->expectStatus(
			fn() => self::$stock->UndoTransaction(self::request('POST'), new Response(), ['transactionId' => $rows[0]['transaction_id']]),
			204,
			'Undoing the measurement is accepted'
		);

		$restored = self::$db->prepare('SELECT opened_amount, opened_qu_id, opened_tare, opened_measured_at FROM stock WHERE id = ?');
		$restored->execute([$entryId]);
		self::assertSame($before, $restored->fetch(PDO::FETCH_ASSOC), 'Every measurement column is back to the reading taken at opening');
	}

	/**
	 * A booking can only be undone while no later booking on the same entry depends on it:
	 * reversing an older one would restore stock a later booking has already spoken for.
	 */
	#[Depends('testCreatesFixtures')]
	public function testUndoRefusesABookingThatACorrelatedLaterBookingDependsOn(): void
	{
		self::$ids['undo_chain'] = self::insertProduct('Coverage Undo Chain');
		$purchase = $this->expectStatus(
			fn() => self::$stock->AddProduct(self::request('POST', ['amount' => 4, 'best_before_date' => self::FAR_FUTURE_DATE, 'purchased_date' => self::CLOSED_MONTH_DATE]), new Response(), ['productId' => self::$ids['undo_chain']]),
			200,
			'The product is stocked'
		);

		$entryId = self::$db->prepare('SELECT id FROM stock WHERE product_id = ?');
		$entryId->execute([self::$ids['undo_chain']]);
		$entryId = (int)$entryId->fetchColumn();

		$this->expectStatus(
			fn() => self::$stock->EditStockEntry(self::request('PUT', ['amount' => 4, 'open' => false, 'purchased_date' => self::CLOSED_MONTH_DATE, 'note' => 'edited after the purchase']), new Response(), ['entryId' => $entryId]),
			200,
			'The entry is edited afterwards'
		);

		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->UndoBooking(self::request('POST'), new Response(), ['bookingId' => (int)$purchase[0]['id']]),
			400,
			'Undoing the purchase underneath a later edit of the same entry is refused'
		);
	}

	/**
	 * The "has subsequent dependent bookings" guard used to be written as
	 * `(correlation_id IS NOT NULL OR correlation_id != :3)`, which is only ever true for
	 * a *correlated* later booking. An ordinary consume has no correlation_id, so both
	 * sides were false or NULL and the guard never fired for it: undoing the purchase
	 * deleted the whole stock entry by stock_id, taking the units the later consume never
	 * touched with it, and left that consume standing as a live booking against stock
	 * that no longer existed (issue #240). The guard is now a plain stock_id/id/undone
	 * check, so an uncorrelated later booking refuses the undo exactly like a correlated
	 * one already did.
	 */
	#[Depends('testUndoRefusesABookingThatACorrelatedLaterBookingDependsOn')]
	public function testUndoRefusesABookingThatALaterUncorrelatedBookingDependsOn(): void
	{
		self::$ids['undo_gap'] = self::insertProduct('Coverage Undo Gap');

		$purchase = $this->expectStatus(
			fn() => self::$stock->AddProduct(self::request('POST', ['amount' => 4, 'best_before_date' => self::FAR_FUTURE_DATE, 'purchased_date' => self::CLOSED_MONTH_DATE]), new Response(), ['productId' => self::$ids['undo_gap']]),
			200,
			'Four units are purchased'
		);
		$this->expectStatus(
			fn() => self::$stock->ConsumeProduct(self::request('POST', ['amount' => 1]), new Response(), ['productId' => self::$ids['undo_gap']]),
			200,
			'One unit is consumed'
		);
		self::assertSame(3.0, self::stockAmount(self::$ids['undo_gap']), 'Three units are left');

		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->UndoBooking(self::request('POST'), new Response(), ['bookingId' => (int)$purchase[0]['id']]),
			400,
			'Undoing the purchase underneath a later consume of the same entry is refused'
		);
		self::assertSame(3.0, self::stockAmount(self::$ids['undo_gap']), 'and the remaining stock is untouched');
	}

	/**
	 * A booking with no later dependents of its own can still be undone even though it
	 * sits under an earlier one: only bookings *after* the one being undone count.
	 */
	#[Depends('testUndoRefusesABookingThatALaterUncorrelatedBookingDependsOn')]
	public function testUndoAllowsAConsumeWithNoLaterDependents(): void
	{
		self::$ids['undo_gap_consume'] = self::insertProduct('Coverage Undo Gap Consume');

		$this->expectStatus(
			fn() => self::$stock->AddProduct(self::request('POST', ['amount' => 10, 'best_before_date' => self::FAR_FUTURE_DATE, 'purchased_date' => self::CLOSED_MONTH_DATE]), new Response(), ['productId' => self::$ids['undo_gap_consume']]),
			200,
			'Ten units are purchased'
		);
		$consume = $this->expectStatus(
			fn() => self::$stock->ConsumeProduct(self::request('POST', ['amount' => 3]), new Response(), ['productId' => self::$ids['undo_gap_consume']]),
			200,
			'Three units are consumed'
		);
		self::assertSame(7.0, self::stockAmount(self::$ids['undo_gap_consume']), 'Seven units are left');

		$this->expectStatus(
			fn() => self::$stock->UndoBooking(self::request('POST'), new Response(), ['bookingId' => (int)$consume[0]['id']]),
			204,
			'Undoing the consume, which has no later dependents, is accepted'
		);
		self::assertSame(10.0, self::stockAmount(self::$ids['undo_gap_consume']), 'and all ten units are back');

		$purchaseId = self::$db->prepare("SELECT id FROM stock_log WHERE product_id = ? AND transaction_type = 'purchase'");
		$purchaseId->execute([self::$ids['undo_gap_consume']]);
		$purchaseId = (int)$purchaseId->fetchColumn();

		$this->expectStatus(
			fn() => self::$stock->UndoBooking(self::request('POST'), new Response(), ['bookingId' => $purchaseId]),
			204,
			'An already-undone dependent does not block undoing the purchase underneath it'
		);
		self::assertSame(0.0, self::stockAmount(self::$ids['undo_gap_consume']), 'and the purchase itself is now undone too');
	}

	/**
	 * AddProduct() runs CompactStockEntries() after every purchase (StockService.php:384),
	 * which merges stock rows that agree on every grouping column of the stock_splits view -
	 * product, due date, purchased date, price, open/opened_date, location, shopping location -
	 * into one row holding their summed amount, and rewrites every stock_log row of the group
	 * onto the surviving stock_id. Two same-day purchases that agree on all of those land on
	 * one stock entry sharing one stock_id but two separate stock_log bookings.
	 *
	 * Before the fix (issue #457), undoing the later purchase ran
	 * `stock()->where('stock_id', $logRow->stock_id)->delete()`, which took the whole merged
	 * row - both purchases' units - with it, leaving the earlier purchase's booking live
	 * against stock that no longer existed. The fix subtracts only the undone booking's own
	 * amount, deleting the row only when nothing is left, mirroring how the TRANSFER_TO branch
	 * already shares a stock_id with another location.
	 */
	#[Depends('testCreatesFixtures')]
	public function testUndoingTheLaterOfTwoCompactedPurchasesLeavesTheEarlierOnesUnits(): void
	{
		self::$ids['undo_compacted'] = self::insertProduct('Coverage Undo Compacted Purchase');

		$firstPurchase = $this->expectStatus(
			fn() => self::$stock->AddProduct(self::request('POST', ['amount' => 2, 'best_before_date' => self::NEVER_EXPIRES, 'purchased_date' => self::CLOSED_MONTH_DATE, 'price' => 1.5]), new Response(), ['productId' => self::$ids['undo_compacted']]),
			200,
			'Two units are purchased'
		);
		$secondPurchase = $this->expectStatus(
			fn() => self::$stock->AddProduct(self::request('POST', ['amount' => 3, 'best_before_date' => self::NEVER_EXPIRES, 'purchased_date' => self::CLOSED_MONTH_DATE, 'price' => 1.5]), new Response(), ['productId' => self::$ids['undo_compacted']]),
			200,
			'Three more, matching every grouping column, are purchased the same day'
		);
		// ADR-0033 (2026-09-27): no purchase compacts inline any more - only an explicit
		// maintenance run merges never-expiring, unlabelled matches like these two.
		StockService::GetInstance()->CompactStockEntries(self::$ids['undo_compacted']);

		$entries = self::$db->query('SELECT id, stock_id, amount FROM stock WHERE product_id = ' . self::$ids['undo_compacted'])->fetchAll(PDO::FETCH_ASSOC);
		self::assertCount(1, $entries, 'The two purchases were compacted into a single stock entry');
		self::assertSame(5.0, (float)$entries[0]['amount'], 'holding the combined five units');
		$sharedStockId = $entries[0]['stock_id'];

		$secondLogId = (int)$secondPurchase[0]['id'];

		$this->expectStatus(
			fn() => self::$stock->UndoBooking(self::request('POST'), new Response(), ['bookingId' => $secondLogId]),
			204,
			'Undoing the later (second) purchase is accepted'
		);

		$remaining = self::$db->query('SELECT id, amount FROM stock WHERE product_id = ' . self::$ids['undo_compacted'])->fetchAll(PDO::FETCH_ASSOC);
		self::assertCount(1, $remaining, 'The compacted entry still exists');
		self::assertSame(2.0, (float)$remaining[0]['amount'], 'holding only the first purchase\'s two units, not zero');
		self::assertSame(2.0, self::stockAmount(self::$ids['undo_compacted']), 'and the product\'s on-hand amount agrees');

		$firstLogId = (int)$firstPurchase[0]['id'];
		// ADR-0036: the merge no longer rewrites stock_log.stock_id, so the two bookings keep
		// their own stock_ids and are looked up by id. The old final assertion summed live
		// bookings by the shared stock_id; the lot record is what now ties the surviving row to
		// the first purchase.
		$undoneFlags = self::$db->query('SELECT id, undone FROM stock_log WHERE id IN (' . $firstLogId . ', ' . $secondLogId . ') ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);
		self::assertSame(0, (int)$undoneFlags[$firstLogId], 'The first (earlier) booking is still live');
		self::assertSame(1, (int)$undoneFlags[$secondLogId], 'The second (later) booking is now undone');

		self::assertSame([(int)$remaining[0]['id'] => [$firstLogId => 2.0]], StockLineage::Lots(self::$db, self::$ids['undo_compacted']),
			'The surviving row holds exactly the first purchase\'s lot');
		StockLineage::AssertHolds(self::$db, self::$ids['undo_compacted']);
	}

	/**
	 * Continues the fixture above: undoing the remaining (first, earlier) purchase now that
	 * the later one is undone succeeds, deletes the entry (nothing is left to hold), and
	 * leaves the product with no stock.
	 */
	#[Depends('testUndoingTheLaterOfTwoCompactedPurchasesLeavesTheEarlierOnesUnits')]
	public function testUndoingTheRemainingCompactedPurchaseDeletesTheEntry(): void
	{
		$firstLogId = self::$db->prepare("SELECT id FROM stock_log WHERE product_id = ? AND transaction_type = 'purchase' AND undone = 0");
		$firstLogId->execute([self::$ids['undo_compacted']]);
		$firstLogId = (int)$firstLogId->fetchColumn();

		$this->expectStatus(
			fn() => self::$stock->UndoBooking(self::request('POST'), new Response(), ['bookingId' => $firstLogId]),
			204,
			'Undoing the remaining purchase, now that nothing later depends on it, is accepted'
		);

		$remaining = self::$db->query('SELECT id FROM stock WHERE product_id = ' . self::$ids['undo_compacted'])->fetchAll(PDO::FETCH_ASSOC);
		self::assertCount(0, $remaining, 'No stock entry is left');
		self::assertSame(0.0, self::stockAmount(self::$ids['undo_compacted']), 'and the product has no stock on hand');
	}

	/**
	 * Undoing the earlier of two compacted purchases while the later one is still live used to
	 * be refused: the "no live subsequent booking" guard (#442) compared stock_ids, and the
	 * merge had given both purchases one. ADR-0036 section 7 rule 3 applies that guard per lot,
	 * and nothing later touched the earlier purchase's lot, so the undo is accepted and removes
	 * exactly its two units (ADR-0036 worked example 1 and Consequences). Changed from a refusal
	 * for that reason.
	 */
	#[Depends('testCreatesFixtures')]
	public function testUndoOfTheEarlierOfTwoCompactedPurchasesRemovesOnlyItsLotWhileTheLaterIsLive(): void
	{
		self::$ids['undo_compacted_refused'] = self::insertProduct('Coverage Undo Compacted Refused');

		$firstPurchase = $this->expectStatus(
			fn() => self::$stock->AddProduct(self::request('POST', ['amount' => 2, 'best_before_date' => self::NEVER_EXPIRES, 'purchased_date' => self::CLOSED_MONTH_DATE, 'price' => 2.0]), new Response(), ['productId' => self::$ids['undo_compacted_refused']]),
			200,
			'Two units are purchased'
		);
		$secondPurchase = $this->expectStatus(
			fn() => self::$stock->AddProduct(self::request('POST', ['amount' => 3, 'best_before_date' => self::NEVER_EXPIRES, 'purchased_date' => self::CLOSED_MONTH_DATE, 'price' => 2.0]), new Response(), ['productId' => self::$ids['undo_compacted_refused']]),
			200,
			'Three more, matching every grouping column, are purchased the same day'
		);
		StockService::GetInstance()->CompactStockEntries(self::$ids['undo_compacted_refused']);
		self::assertSame(5.0, self::stockAmount(self::$ids['undo_compacted_refused']), 'The two purchases are compacted into one entry of five');

		$firstLogId = (int)$firstPurchase[0]['id'];

		$this->expectStatus(
			fn() => self::$stock->UndoBooking(self::request('POST'), new Response(), ['bookingId' => $firstLogId]),
			204,
			'Undoing the earlier compacted purchase while the later one is still live is accepted'
		);
		self::assertSame(3.0, self::stockAmount(self::$ids['undo_compacted_refused']), 'and only its two units leave');
		$rows = self::$db->query('SELECT id FROM stock WHERE product_id = ' . self::$ids['undo_compacted_refused'])->fetchAll(PDO::FETCH_COLUMN);
		self::assertCount(1, $rows);
		self::assertSame([(int)$rows[0] => [(int)$secondPurchase[0]['id'] => 3.0]], StockLineage::Lots(self::$db, self::$ids['undo_compacted_refused']),
			'The merged row keeps the later purchase\'s three units');
		StockLineage::AssertHolds(self::$db, self::$ids['undo_compacted_refused']);
	}

	/**
	 * Regression guard for the #457 fix: an ordinary, never-compacted purchase must still be
	 * deleted outright when undone, not left behind as a zero-amount row.
	 */
	#[Depends('testCreatesFixtures')]
	public function testUndoingANonCompactedPurchaseStillDeletesItsRow(): void
	{
		self::$ids['undo_uncompacted'] = self::insertProduct('Coverage Undo Uncompacted Purchase');

		$purchase = $this->expectStatus(
			fn() => self::$stock->AddProduct(self::request('POST', ['amount' => 4, 'best_before_date' => self::FAR_FUTURE_DATE, 'purchased_date' => self::CLOSED_MONTH_DATE]), new Response(), ['productId' => self::$ids['undo_uncompacted']]),
			200,
			'Four units are purchased'
		);
		self::assertSame(4.0, self::stockAmount(self::$ids['undo_uncompacted']), 'Four units are on hand');

		$this->expectStatus(
			fn() => self::$stock->UndoBooking(self::request('POST'), new Response(), ['bookingId' => (int)$purchase[0]['id']]),
			204,
			'Undoing the purchase is accepted'
		);

		$remaining = self::$db->query('SELECT id FROM stock WHERE product_id = ' . self::$ids['undo_uncompacted'])->fetchAll(PDO::FETCH_ASSOC);
		self::assertCount(0, $remaining, 'The stock row is deleted outright, not left as a zero-amount row');
		self::assertSame(0.0, self::stockAmount(self::$ids['undo_uncompacted']), 'and no stock remains');
	}

	/**
	 * stock.amount is DOUBLE PRECISION (db/pgsql/baseline/01_tables.sql:319) and
	 * CompactStockEntries() sums it with SQL SUM(), which can leave a compacted row a
	 * few ULPs off an exact decimal (e.g. summing 0.1 and 0.2 as doubles gives
	 * 0.30000000000000004, not 0.3). An exact `$newAmount == 0` comparison would miss that
	 * by a hair and leave a phantom near-zero row behind forever. Ordinary decimal purchase
	 * amounts do not reliably reproduce that residue here, because every write of a PHP
	 * float into this column already passes through PHP's own float-to-string conversion
	 * (default 14 significant digits) on its way into a parameterized query, which happens
	 * to launder plain sums like 0.1 + 0.2 back to a clean decimal before this branch ever
	 * sees them. So this test injects the kind of residue an unluckier SUM() (or a future
	 * write path that does not launder) can leave, via a raw UPDATE using a literal SQL
	 * float rather than a bound parameter - the same reason the negative-remainder test
	 * below reaches its case with a raw UPDATE. The residue (1e-10) is far larger than a
	 * double's own arithmetic error (~1e-16) so it is not itself an artifact of this test,
	 * and far smaller than the two-decimal-place rounding this fix applies.
	 *
	 * The fix rounds to two places before comparing, matching this file's existing
	 * convention (StockService.php:590 etc).
	 */
	#[Depends('testCreatesFixtures')]
	public function testUndoingBothCompactedPurchasesLeavesNoPhantomRowFromFloatResidue(): void
	{
		self::$ids['undo_compacted_residue'] = self::insertProduct('Coverage Undo Compacted Float Residue');

		$firstPurchase = $this->expectStatus(
			fn() => self::$stock->AddProduct(self::request('POST', ['amount' => 2, 'best_before_date' => self::NEVER_EXPIRES, 'purchased_date' => self::CLOSED_MONTH_DATE, 'price' => 1.0]), new Response(), ['productId' => self::$ids['undo_compacted_residue']]),
			200,
			'Two units are purchased'
		);
		$secondPurchase = $this->expectStatus(
			fn() => self::$stock->AddProduct(self::request('POST', ['amount' => 3, 'best_before_date' => self::NEVER_EXPIRES, 'purchased_date' => self::CLOSED_MONTH_DATE, 'price' => 1.0]), new Response(), ['productId' => self::$ids['undo_compacted_residue']]),
			200,
			'Three more, matching every grouping column, are purchased the same day'
		);
		StockService::GetInstance()->CompactStockEntries(self::$ids['undo_compacted_residue']);
		self::assertSame(5.0, self::stockAmount(self::$ids['undo_compacted_residue']), 'The two purchases are compacted into one entry of five');

		// Simulates a SUM()-over-doubles residue: a literal SQL float (not a bound parameter,
		// which this codebase's write paths launder to ~14 significant digits) leaves the row
		// 1e-10 above the exact total the two purchases (2 + 3) added.
		self::$db->exec('UPDATE stock SET amount = 5.0000000001 WHERE product_id = ' . self::$ids['undo_compacted_residue']);

		$this->expectStatus(
			fn() => self::$stock->UndoBooking(self::request('POST'), new Response(), ['bookingId' => (int)$secondPurchase[0]['id']]),
			204,
			'Undoing the second (three-unit) purchase is accepted'
		);
		$this->expectStatus(
			fn() => self::$stock->UndoBooking(self::request('POST'), new Response(), ['bookingId' => (int)$firstPurchase[0]['id']]),
			204,
			'Undoing the first (two-unit) purchase afterwards is accepted'
		);

		$remaining = self::$db->query('SELECT id, amount FROM stock WHERE product_id = ' . self::$ids['undo_compacted_residue'])->fetchAll(PDO::FETCH_ASSOC);
		self::assertCount(0, $remaining, 'No phantom near-zero row from the float residue is left behind');
		self::assertSame(0.0, self::stockAmount(self::$ids['undo_compacted_residue']), 'and the product has no stock on hand');
	}

	/**
	 * Reaches UndoBooking's purchase-branch refusal for a remaining amount that would go
	 * negative. This state is not reachable through any documented API path - the guard
	 * above already refuses whenever a live later booking on the same stock_id could have
	 * reduced it below this one's own contribution - so the fixture forces it directly with
	 * a raw UPDATE, standing in for an out-of-band correction (e.g. a direct database edit,
	 * or a future booking type this guard does not yet know about) that left the entry
	 * holding less than what this purchase originally added.
	 */
	#[Depends('testCreatesFixtures')]
	public function testUndoRefusesAPurchaseWhoseEntryHoldsLessThanItAdded(): void
	{
		self::$ids['undo_negative_remainder'] = self::insertProduct('Coverage Undo Negative Remainder');

		$purchase = $this->expectStatus(
			fn() => self::$stock->AddProduct(self::request('POST', ['amount' => 2, 'best_before_date' => self::FAR_FUTURE_DATE, 'purchased_date' => self::CLOSED_MONTH_DATE]), new Response(), ['productId' => self::$ids['undo_negative_remainder']]),
			200,
			'Two units are purchased'
		);

		// Simulates an out-of-band reduction of the entry to less than this purchase's own
		// amount, without going through any UndoBooking-guarded path.
		self::$db->prepare('UPDATE stock SET amount = 0.5 WHERE product_id = ?')->execute([self::$ids['undo_negative_remainder']]);

		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->UndoBooking(self::request('POST'), new Response(), ['bookingId' => (int)$purchase[0]['id']]),
			400,
			'Undoing a purchase whose entry now holds less than it added is refused'
		);
		self::assertSame(0.5, self::stockAmount(self::$ids['undo_negative_remainder']), 'and the forced state is untouched');
	}

	/**
	 * Reaches UndoBooking's "no row at all shares this stock_id and location" refusal - the
	 * `count($stockRows) === 0` branch. Also not reachable through any documented API path:
	 * every write path that could remove the stock row (undoing a later dependent booking,
	 * a transfer) is already caught by the "no live subsequent booking" guard above, so the
	 * fixture forces it directly with a raw DELETE, standing in for an out-of-band removal
	 * of the row (e.g. a direct database edit) that leaves a live purchase booking with
	 * nothing left to subtract its amount from.
	 */
	#[Depends('testCreatesFixtures')]
	public function testUndoRefusesAPurchaseWhoseEntryWasRemovedOutright(): void
	{
		self::$ids['undo_row_gone'] = self::insertProduct('Coverage Undo Row Gone');

		$purchase = $this->expectStatus(
			fn() => self::$stock->AddProduct(self::request('POST', ['amount' => 2, 'best_before_date' => self::FAR_FUTURE_DATE, 'purchased_date' => self::CLOSED_MONTH_DATE]), new Response(), ['productId' => self::$ids['undo_row_gone']]),
			200,
			'Two units are purchased'
		);

		// Simulates an out-of-band removal of the entry, without going through any
		// UndoBooking-guarded path.
		self::$db->prepare('DELETE FROM stock WHERE product_id = ?')->execute([self::$ids['undo_row_gone']]);

		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->UndoBooking(self::request('POST'), new Response(), ['bookingId' => (int)$purchase[0]['id']]),
			400,
			'Undoing a purchase whose entry was removed outright is refused'
		);

		$stillLive = self::$db->prepare('SELECT undone FROM stock_log WHERE id = ?');
		$stillLive->execute([(int)$purchase[0]['id']]);
		self::assertSame(0, (int)$stillLive->fetchColumn(), 'The booking stays live rather than being marked undone');
	}

	/**
	 * Was: reaches UndoBooking's "more than one row shares this stock_id and location" refusal.
	 * ADR-0036 section 7 finds a purchase's units by lot, so the ambiguity this test pinned no
	 * longer exists: the consume of 1 drew FIFO from the earlier (2-unit) purchase's lot, its
	 * undo returned that unit as a second row, and the 3-unit purchase's lot is still wholly
	 * on the first row. Undoing it is accepted and removes exactly those three units
	 * (ADR-0036 worked example 2 and Option C's note on "split across multiple rows"). Changed
	 * from a refusal for that reason. The old description follows.
	 *
	 * Two compacted purchases (2 + 3, matching every grouping column) land on one row of 5.
	 * A partial consume of 1 (row becomes 4) is then undone, which - like the CONSUME undo
	 * branch always does - recreates the taken amount as a *new* row (1) rather than
	 * incrementing the row that is still there, leaving two live rows (4 and 1) sharing the
	 * purchases' stock_id and location. Undoing the second (3-unit) purchase now has no
	 * single row it can unambiguously subtract 3 from (5 - 3 = 2, split unknowably between
	 * the two rows), so it must refuse rather than guess.
	 */
	#[Depends('testCreatesFixtures')]
	public function testUndoOfAPurchaseWhoseRowsWereSplitByAConsumeUndoFollowsItsLot(): void
	{
		self::$ids['undo_ambiguous_split'] = self::insertProduct('Coverage Undo Ambiguous Split');

		$firstPurchase = $this->expectStatus(
			fn() => self::$stock->AddProduct(self::request('POST', ['amount' => 2, 'best_before_date' => self::NEVER_EXPIRES, 'purchased_date' => self::CLOSED_MONTH_DATE, 'price' => 1.0]), new Response(), ['productId' => self::$ids['undo_ambiguous_split']]),
			200,
			'Two units are purchased'
		);
		$secondPurchase = $this->expectStatus(
			fn() => self::$stock->AddProduct(self::request('POST', ['amount' => 3, 'best_before_date' => self::NEVER_EXPIRES, 'purchased_date' => self::CLOSED_MONTH_DATE, 'price' => 1.0]), new Response(), ['productId' => self::$ids['undo_ambiguous_split']]),
			200,
			'Three more, matching every grouping column, are purchased the same day'
		);
		StockService::GetInstance()->CompactStockEntries(self::$ids['undo_ambiguous_split']);
		self::assertSame(5.0, self::stockAmount(self::$ids['undo_ambiguous_split']), 'The two purchases are compacted into one entry of five');

		$consume = $this->expectStatus(
			fn() => self::$stock->ConsumeProduct(self::request('POST', ['amount' => 1]), new Response(), ['productId' => self::$ids['undo_ambiguous_split']]),
			200,
			'One unit is consumed, partially reducing the compacted row'
		);
		$this->expectStatus(
			fn() => self::$stock->UndoBooking(self::request('POST'), new Response(), ['bookingId' => (int)$consume[0]['id']]),
			204,
			'Undoing that consume recreates the unit as a second, separate row'
		);

		$rows = self::$db->query('SELECT id, amount FROM stock WHERE product_id = ' . self::$ids['undo_ambiguous_split'] . ' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
		self::assertCount(2, $rows, 'Two rows now share the purchases\' stock_id and location');
		self::assertSame(5.0, self::stockAmount(self::$ids['undo_ambiguous_split']), 'and their amounts still total five');

		$firstLogId = (int)$firstPurchase[0]['id'];
		$secondLogId = (int)$secondPurchase[0]['id'];
		self::assertSame([(int)$rows[0]['id'] => [$firstLogId => 1.0, $secondLogId => 3.0], (int)$rows[1]['id'] => [$firstLogId => 1.0]],
			StockLineage::Lots(self::$db, self::$ids['undo_ambiguous_split']), 'The consume took FIFO from the first purchase; its undo returned that unit as its own row');

		$this->expectStatus(
			fn() => self::$stock->UndoBooking(self::request('POST'), new Response(), ['bookingId' => $secondLogId]),
			204,
			'Undoing the second purchase is accepted: its lot is wholly on the first row'
		);
		self::assertSame(2.0, self::stockAmount(self::$ids['undo_ambiguous_split']), 'and exactly its three units leave');
		self::assertSame([(int)$rows[0]['id'] => [$firstLogId => 1.0], (int)$rows[1]['id'] => [$firstLogId => 1.0]],
			StockLineage::Lots(self::$db, self::$ids['undo_ambiguous_split']));
		StockLineage::AssertHolds(self::$db, self::$ids['undo_ambiguous_split']);
	}

	/**
	 * Undoing an inventory correction that raised stock from zero removes the added units and marks
	 * the booking undone rather than deleting it.
	 */
	#[Depends('testCreatesFixtures')]
	public function testUndoingAnUpwardInventoryCorrectionRemovesWhatItAdded(): void
	{
		self::$ids['undo_inventory'] = self::insertProduct('Coverage Undo Inventory');
		$rows = $this->expectStatus(
			fn() => self::$stock->InventoryProduct(self::request('POST', ['new_amount' => 3, 'best_before_date' => self::FAR_FUTURE_DATE, 'purchased_date' => self::CLOSED_MONTH_DATE]), new Response(), ['productId' => self::$ids['undo_inventory']]),
			200,
			'Counting three of a product that had none is accepted'
		);
		self::assertSame(3.0, self::stockAmount(self::$ids['undo_inventory']), 'The correction added the counted units');

		$this->expectStatus(
			fn() => self::$stock->UndoBooking(self::request('POST'), new Response(), ['bookingId' => (int)$rows[0]['id']]),
			204,
			'Undoing an upward inventory correction is accepted'
		);

		self::assertSame(0.0, self::stockAmount(self::$ids['undo_inventory']), 'and takes back exactly what it added');
		$undone = self::$db->prepare('SELECT undone FROM stock_log WHERE id = ?');
		$undone->execute([(int)$rows[0]['id']]);
		self::assertSame(1, (int)$undone->fetchColumn(), 'The booking is marked undone rather than deleted');
	}

	// ------------------------------------------------------------------------------
	// Product group tree reads
	// ------------------------------------------------------------------------------

	/**
	 * The product group listing returns groups in pre-order with name-sorted siblings, a slash-
	 * joined
	 * path and a level for each, includes inactive groups unless only active ones are requested,
	 * and
	 * lists each group's ancestors starting with itself.
	 */
	#[Depends('testCreatesFixtures')]
	public function testProductGroupsAreReturnedInTreeOrderWithTheirPaths(): void
	{
		$spices = self::insertRow('product_groups', ['name' => 'Coverage Spices']);
		$garlic = self::insertRow('product_groups', ['name' => 'Coverage Garlic', 'parent_product_group_id' => $spices]);
		$basil = self::insertRow('product_groups', ['name' => 'Coverage Basil', 'parent_product_group_id' => $spices]);
		$fresh = self::insertRow('product_groups', ['name' => 'Coverage Fresh', 'parent_product_group_id' => $garlic]);
		$retired = self::insertRow('product_groups', ['name' => 'Coverage Retired Group', 'active' => 0]);

		$groups = StockService::GetInstance()->GetProductGroupsWithPaths();
		$byId = [];
		$order = [];
		foreach ($groups as $group)
		{
			$byId[(int)$group->id] = $group;
			$order[] = (int)$group->id;
		}

		self::assertSame('Coverage Spices', $byId[$spices]->path, 'A root group is its own path');
		self::assertSame('Coverage Spices / Coverage Garlic', $byId[$garlic]->path, 'A child carries its parent in its path');
		self::assertSame('Coverage Spices / Coverage Garlic / Coverage Fresh', $byId[$fresh]->path, 'and so does a grandchild');
		self::assertSame(0, (int)$byId[$spices]->level, 'A root group is at level zero');
		self::assertSame(1, (int)$byId[$garlic]->level);
		self::assertSame(2, (int)$byId[$fresh]->level);

		$positions = array_flip($order);
		self::assertSame($positions[$garlic] + 1, $positions[$fresh], 'Pre-order: a group is immediately followed by its own subtree');
		self::assertLessThan($positions[$garlic], $positions[$basil], 'Siblings are ordered by name');
		self::assertLessThan($positions[$basil], $positions[$spices], 'and a parent comes before its children');

		self::assertArrayHasKey($retired, $byId, 'An inactive group is listed by default');
		$activeOnly = StockService::GetInstance()->GetProductGroupsWithPaths(true);
		self::assertNotContains($retired, array_map(fn($group) => (int)$group->id, $activeOnly), 'and left out when only active groups are asked for');
		self::assertContains($spices, array_map(fn($group) => (int)$group->id, $activeOnly), 'while the active ones stay');

		$ancestors = StockService::GetInstance()->GetProductGroupAncestorIds();
		self::assertSame([$fresh, $garlic, $spices], $ancestors[$fresh], 'A group lists itself first, then its ancestors outwards');
		self::assertSame([$spices], $ancestors[$spices], 'A root group lists only itself');
	}

	// ------------------------------------------------------------------------------
	// The printable shopping list (thermal printer output)
	// ------------------------------------------------------------------------------

	/**
	 * The printable shopping list gives one line per row, pads the amount column to a common width,
	 * uses the plural unit name above one and the singular at one, appends the note in brackets,
	 * and
	 * prints the note alone for a row with no product; an unknown list is refused.
	 */
	#[Depends('testCreatesFixtures')]
	public function testPrintableShoppingListRendersAmountsUnitsNotesAndFreeTextRows(): void
	{
		self::$db->exec('DELETE FROM shopping_list');
		$list = self::$ids['second_list'];

		// Stocked in kilograms, listed in kilograms: no conversion, plural unit name.
		self::insertRow('shopping_list', ['product_id' => self::$ids['jar'], 'amount' => 3, 'qu_id' => self::$ids['kilogram'], 'shopping_list_id' => $list, 'note' => 'the big one']);
		// A single unit keeps the singular name.
		self::insertRow('shopping_list', ['product_id' => self::$ids['staple'], 'amount' => 1, 'qu_id' => 2, 'shopping_list_id' => $list]);
		// A row with no product at all prints its note instead of a product name.
		self::insertRow('shopping_list', ['amount' => 12, 'shopping_list_id' => $list, 'note' => 'Ask about the cheese']);

		$lines = StockService::GetInstance()->GetShoppinglistInPrintableStrings($list);
		self::assertCount(3, $lines, 'One line per shopping list row');

		// Every amount is right-padded to the width of the longest one ("3 Coverage
		// Kilograms", 20 characters) and separated from the text by two spaces, so the
		// product column lines up on a fixed-width printer.
		$rendered = [];
		foreach ($lines as $line)
		{
			self::assertSame('  ', substr($line, 20, 2), 'The amount column is padded to a common width');
			$rendered[substr($line, 22)] = rtrim(substr($line, 0, 20));
		}

		self::assertSame('3 Coverage Kilograms', $rendered['Coverage Jar (the big one)'] ?? null, 'An amount above one uses the plural unit name, and the note follows the product in brackets');
		self::assertSame('1 Piece', $rendered['Coverage Staple'] ?? null, 'An amount of one uses the singular unit name, and a row with no note prints none');
		self::assertSame('12', $rendered['Ask about the cheese'] ?? null, 'A row with no product prints its note as the line text and no unit name');

		try
		{
			StockService::GetInstance()->GetShoppinglistInPrintableStrings(987654);
			self::fail('Printing a shopping list that does not exist must be refused');
		}
		catch (\Exception $exception)
		{
			self::assertStringContainsString('Shopping list does not exist', $exception->getMessage(), 'and refused by name');
		}
	}

	#[Depends('testCreatesFixtures')]
	public function testPrintableShoppingListUsesTheStoredPointConversion(): void
	{
		$list = self::insertRow('shopping_lists', ['name' => 'Coverage Imported Factors']);
		$product = self::insertProduct('Coverage Imported Product');
		$unit = self::insertRow('quantity_units', ['name' => 'Packet', 'name_plural' => 'Packets']);
		$listRow = self::insertRow('shopping_list', ['product_id' => $product, 'amount' => 5, 'qu_id' => $unit, 'shopping_list_id' => $list]);
		$cacheKey = ['product_id' => $product, 'from_qu_id' => 2, 'to_qu_id' => $unit];

		try
		{
			$stock = StockService::GetInstance();
			self::assertSame(['5 Packets  Coverage Imported Product'], $stock->GetShoppinglistInPrintableStrings($list));

			$cacheRow = self::insertRow('cache__quantity_unit_conversions_resolved', $cacheKey + ['factor' => null]);
			$updateFactor = self::$db->prepare('UPDATE cache__quantity_unit_conversions_resolved SET factor = ? WHERE id = ?');
			self::assertSame(['0 Packet  Coverage Imported Product'], $stock->GetShoppinglistInPrintableStrings($list), 'A stored NULL is multiplied as zero');
			$updateFactor->execute(['0', $cacheRow]);
			self::assertSame(['0 Packet  Coverage Imported Product'], $stock->GetShoppinglistInPrintableStrings($list));
			$updateFactor->execute([' 5e-1 ', $cacheRow]);
			self::assertSame(['3 Packets  Coverage Imported Product'], $stock->GetShoppinglistInPrintableStrings($list), 'The converted 2.5 rounds to 3');

			$duplicate = self::insertRow('cache__quantity_unit_conversions_resolved', $cacheKey + ['factor' => '2']);
			$legacyRow = DatabaseService::GetInstance()->GetDbConnection()->cache__quantity_unit_conversions_resolved()
				->where('product_id = :1 AND from_qu_id = :2 AND to_qu_id = :3', $product, 2, $unit)->fetch();
			$printedAmount = $legacyRow->factor === '2' ? '10' : '3';
			self::assertSame([$printedAmount . ' Packets  Coverage Imported Product'], $stock->GetShoppinglistInPrintableStrings($list), 'A duplicate uses the same unordered point lookup');

			self::$db->prepare('DELETE FROM cache__quantity_unit_conversions_resolved WHERE id = ?')->execute([$duplicate]);
			$updateFactor->execute(['unknown', $cacheRow]);
			$this->expectException(\TypeError::class);
			$this->expectExceptionMessage('Unsupported operand types');
			$stock->GetShoppinglistInPrintableStrings($list);
		}
		finally
		{
			self::$db->prepare('DELETE FROM cache__quantity_unit_conversions_resolved WHERE product_id = ? AND from_qu_id = ? AND to_qu_id = ?')
				->execute(array_values($cacheKey));
			self::$db->prepare('DELETE FROM shopping_list WHERE id = ?')->execute([$listRow]);
			self::$db->prepare('DELETE FROM shopping_lists WHERE id = ?')->execute([$list]);
		}
	}

	// ------------------------------------------------------------------------------
	// Opening: derived due dates, moving on open, sub product substitution
	// ------------------------------------------------------------------------------

	/**
	 * "Default due days after opened" shortens an entry's due date when it is opened, but
	 * may never push it past the due date the entry already had.
	 */
	#[Depends('testCreatesFixtures')]
	public function testOpeningShortensTheDueDateButNeverExtendsIt(): void
	{
		self::$ids['opened_soon'] = self::insertProduct('Coverage Opened Soon', ['default_best_before_days_after_open' => 5]);
		$soon = (new \DateTimeImmutable('today'))->modify('+1 day')->format('Y-m-d');

		foreach ([self::FAR_FUTURE_DATE, $soon] as $dueDate)
		{
			$this->expectStatus(
				fn() => self::$stock->AddProduct(self::request('POST', ['amount' => 1, 'best_before_date' => $dueDate, 'purchased_date' => self::CLOSED_MONTH_DATE]), new Response(), ['productId' => self::$ids['opened_soon']]),
				200,
				"An entry due $dueDate is stocked"
			);
		}

		$entries = self::$db->prepare('SELECT stock_id, best_before_date FROM stock WHERE product_id = ?');
		$entries->execute([self::$ids['opened_soon']]);
		$stockIdByDueDate = [];
		foreach ($entries->fetchAll(PDO::FETCH_ASSOC) as $row)
		{
			$stockIdByDueDate[$row['best_before_date']] = $row['stock_id'];
		}

		$this->expectStatus(
			fn() => self::$stock->OpenProduct(self::request('POST', ['amount' => 1, 'stock_entry_id' => $stockIdByDueDate[self::FAR_FUTURE_DATE]]), new Response(), ['productId' => self::$ids['opened_soon']]),
			200,
			'Opening the long-dated entry is accepted'
		);

		$dueDateOf = self::$db->prepare('SELECT best_before_date FROM stock WHERE stock_id = ?');
		$dueDateOf->execute([$stockIdByDueDate[self::FAR_FUTURE_DATE]]);
		self::assertSame(
			(new \DateTimeImmutable('today'))->modify('+5 days')->format('Y-m-d'),
			$dueDateOf->fetchColumn(),
			'Opening moves the due date to five days from today'
		);

		$this->expectStatus(
			fn() => self::$stock->OpenProduct(self::request('POST', ['amount' => 1, 'stock_entry_id' => $stockIdByDueDate[$soon]]), new Response(), ['productId' => self::$ids['opened_soon']]),
			200,
			'Opening the short-dated entry is accepted'
		);

		$dueDateOf->execute([$stockIdByDueDate[$soon]]);
		self::assertSame($soon, $dueDateOf->fetchColumn(), 'and leaves a due date that is already sooner than that alone');
	}

	/**
	 * "Move on open" sends the opened entry to the product's default consume location -
	 * the fridge a jar lives in once it is open, rather than the pantry it was bought into.
	 */
	#[Depends('testCreatesFixtures')]
	public function testOpeningMovesTheEntryToTheDefaultConsumeLocation(): void
	{
		self::$ids['moves_on_open'] = self::insertProduct('Coverage Moves On Open', [
			'location_id' => self::$ids['freezer'],
			'move_on_open' => 1,
			'default_consume_location_id' => self::$ids['pantry'],
		]);

		$this->expectStatus(
			fn() => self::$stock->AddProduct(self::request('POST', ['amount' => 1, 'location_id' => self::$ids['freezer'], 'best_before_date' => self::FAR_FUTURE_DATE, 'purchased_date' => self::CLOSED_MONTH_DATE]), new Response(), ['productId' => self::$ids['moves_on_open']]),
			200,
			'It is stocked at its own location'
		);

		$details = $this->expectStatus(
			fn() => self::$stock->ProductDetails(self::request(), new Response(), ['productId' => self::$ids['moves_on_open']]),
			200,
			'Its details are readable'
		);
		self::assertSame(self::$ids['pantry'], (int)$details['default_consume_location']['id'], 'The details name the default consume location');

		$this->expectStatus(
			fn() => self::$stock->OpenProduct(self::request('POST', ['amount' => 1]), new Response(), ['productId' => self::$ids['moves_on_open']]),
			200,
			'Opening it is accepted'
		);

		$where = self::$db->prepare('SELECT location_id, open FROM stock WHERE product_id = ?');
		$where->execute([self::$ids['moves_on_open']]);
		$row = $where->fetch(PDO::FETCH_ASSOC);
		self::assertSame(self::$ids['pantry'], (int)$row['location_id'], 'The opened entry moved to the default consume location');
		self::assertSame(1, (int)$row['open'], 'and is open');
		self::assertSame(1.0, self::stockAmount(self::$ids['moves_on_open']), 'and the move created no extra stock');
	}

	/**
	 * With substitution allowed, a booking against a parent product may be satisfied from a
	 * sub product's stock, converting the amount through the sub product's own quantity
	 * unit conversion.
	 */
	#[Depends('testCreatesFixtures')]
	public function testConsumingAParentProductMaySubstituteASubProductThroughItsConversion(): void
	{
		[$parent, $child] = self::makeSubstitutablePair('Coverage Bundle', 4);

		$this->expectStatus(
			fn() => self::$stock->ConsumeProduct(self::request('POST', ['amount' => 1, 'allow_subproduct_substitution' => true]), new Response(), ['productId' => $parent]),
			200,
			'Consuming one parent unit with substitution allowed is accepted'
		);

		self::assertSame(2.0, self::stockAmount($child), 'One parent unit took two sub product units through the conversion factor');
		self::assertSame(2.0, self::stockAmount($parent), 'and the parent own stock was not touched');

		$booking = self::$db->prepare('SELECT amount FROM stock_log WHERE product_id = ? ORDER BY id DESC LIMIT 1');
		$booking->execute([$child]);
		self::assertSame(-2.0, (float)$booking->fetchColumn(), 'The booking is against the sub product, in the sub product unit');
	}

	/**
	 * Opening one parent unit with substitution allowed opens two units of the sub product via its
	 * conversion, opens none of the parent's own stock, and changes no amounts.
	 */
	#[Depends('testCreatesFixtures')]
	public function testOpeningAParentProductMaySubstituteASubProductThroughItsConversion(): void
	{
		[$parent, $child] = self::makeSubstitutablePair('Coverage Open Bundle', 4);

		$this->expectStatus(
			fn() => self::$stock->OpenProduct(self::request('POST', ['amount' => 1, 'allow_subproduct_substitution' => true]), new Response(), ['productId' => $parent]),
			200,
			'Opening one parent unit with substitution allowed is accepted'
		);

		$opened = self::$db->prepare('SELECT COALESCE(SUM(amount), 0) FROM stock WHERE product_id = ? AND open = 1');
		$opened->execute([$child]);
		self::assertSame(2.0, (float)$opened->fetchColumn(), 'Two sub product units were opened for the one parent unit asked for');
		$openedParent = self::$db->prepare('SELECT COUNT(*) FROM stock WHERE product_id = ? AND open = 1');
		$openedParent->execute([$parent]);
		self::assertSame(0, (int)$openedParent->fetchColumn(), 'and nothing of the parent own stock was opened');
		self::assertSame(4.0, self::stockAmount($child), 'Opening changes no amounts');
	}

	/**
	 * A parent product with its own stock and a sub product whose stock is due sooner (so
	 * it is reached first in default order) and is counted in a different quantity unit.
	 *
	 * @return array{0: int, 1: int} parent id, sub product id
	 */
	private static function makeSubstitutablePair(string $name, float $childAmount): array
	{
		$parent = self::insertProduct($name);
		$child = self::insertProduct($name . ' Part', ['parent_product_id' => $parent, 'qu_id_purchase' => 3, 'qu_id_stock' => 3, 'qu_id_consume' => 3, 'qu_id_price' => 3]);

		// One parent unit is two sub product units.
		self::$db->prepare('INSERT INTO quantity_unit_conversions (from_qu_id, to_qu_id, factor, product_id) VALUES (2, 3, 2, ?)')->execute([$child]);

		$stock = self::$stock;
		$response = $stock->AddProduct(self::request('POST', ['amount' => 2, 'best_before_date' => self::FAR_FUTURE_DATE, 'purchased_date' => self::CLOSED_MONTH_DATE]), new Response(), ['productId' => $parent]);
		self::assertSame(200, $response->getStatusCode(), 'The parent own stock is booked: ' . (string)$response->getBody());
		$response = $stock->AddProduct(self::request('POST', ['amount' => $childAmount, 'best_before_date' => '2033-01-01', 'purchased_date' => self::CLOSED_MONTH_DATE]), new Response(), ['productId' => $child]);
		self::assertSame(200, $response->getStatusCode(), 'The sub product stock is booked: ' . (string)$response->getBody());

		return [$parent, $child];
	}

	// ------------------------------------------------------------------------------
	// Derived due dates on purchase, and the auto-add user setting
	// ------------------------------------------------------------------------------

	/**
	 * A purchase straight into a freezer with no due date of its own takes the product's
	 * freezing default rather than its shelf default - the entry is frozen on arrival.
	 */
	#[Depends('testCreatesFixtures')]
	public function testPurchaseIntoAFreezerWithoutADueDateUsesTheFreezingDefault(): void
	{
		$neverDue = self::insertProduct('Coverage Frozen Forever', ['default_best_before_days' => 2, 'default_best_before_days_after_freezing' => -1]);
		$sevenDays = self::insertProduct('Coverage Frozen Seven', ['default_best_before_days' => 2, 'default_best_before_days_after_freezing' => 7]);

		$rows = $this->expectStatus(
			fn() => self::$stock->AddProduct(self::request('POST', ['amount' => 1, 'location_id' => self::$ids['freezer']]), new Response(), ['productId' => $neverDue]),
			200,
			'Buying straight into the freezer is accepted'
		);
		self::assertSame('2999-12-31', $rows[0]['best_before_date'], 'default_best_before_days_after_freezing = -1 wins over the two day shelf default');

		$rows = $this->expectStatus(
			fn() => self::$stock->AddProduct(self::request('POST', ['amount' => 1, 'location_id' => self::$ids['freezer']]), new Response(), ['productId' => $sevenDays]),
			200,
			'Buying the other product into the freezer is accepted'
		);
		self::assertSame(
			(new \DateTimeImmutable('today'))->modify('+7 days')->format('Y-m-d'),
			$rows[0]['best_before_date'],
			'and a positive freezing default is seven days out, not the two day shelf default'
		);

		// Negative control: the same product bought onto a shelf takes the shelf default.
		$rows = $this->expectStatus(
			fn() => self::$stock->AddProduct(self::request('POST', ['amount' => 1, 'location_id' => self::$ids['pantry']]), new Response(), ['productId' => $sevenDays]),
			200,
			'Buying it into the pantry is accepted'
		);
		self::assertSame(
			(new \DateTimeImmutable('today'))->modify('+2 days')->format('Y-m-d'),
			$rows[0]['best_before_date'],
			'A non-freezer location uses the shelf default'
		);
	}

	/**
	 * With "automatically add products below their minimum stock amount to the shopping
	 * list" on, a booking that takes a product below its minimum puts it on the configured
	 * list as a side effect of the booking itself.
	 */
	#[Depends('testCreatesFixtures')]
	public function testConsumingBelowTheMinimumStockAmountAutoAddsToTheConfiguredList(): void
	{
		$product = self::insertProduct('Coverage Auto Add', ['min_stock_amount' => 3]);
		$this->expectStatus(
			fn() => self::$stock->AddProduct(self::request('POST', ['amount' => 4, 'best_before_date' => self::FAR_FUTURE_DATE, 'purchased_date' => self::CLOSED_MONTH_DATE]), new Response(), ['productId' => $product]),
			200,
			'Four units are stocked, one above the minimum'
		);

		self::$db->exec('DELETE FROM shopping_list');
		$onList = self::$db->prepare('SELECT amount, shopping_list_id FROM shopping_list WHERE product_id = ?');

		// Negative control: with the setting off, a booking below the minimum adds nothing.
		$this->expectStatus(
			fn() => self::$stock->ConsumeProduct(self::request('POST', ['amount' => 2]), new Response(), ['productId' => $product]),
			200,
			'Two units are consumed with the setting off'
		);
		$onList->execute([$product]);
		self::assertFalse($onList->fetch(PDO::FETCH_ASSOC), 'Nothing is added while the setting is off');

		$users = UsersService::GetInstance();

		try
		{
			$users->SetUserSetting(9000, 'shopping_list_auto_add_below_min_stock_amount', 1);
			$users->SetUserSetting(9000, 'shopping_list_auto_add_below_min_stock_amount_list_id', self::$ids['second_list']);

			$this->expectStatus(
				fn() => self::$stock->ConsumeProduct(self::request('POST', ['amount' => 1]), new Response(), ['productId' => $product]),
				200,
				'One more unit is consumed with the setting on'
			);

			$onList->execute([$product]);
			$row = $onList->fetch(PDO::FETCH_ASSOC);
			self::assertNotFalse($row, 'The product below its minimum was added to the shopping list');
			self::assertSame(2.0, (float)$row['amount'], 'with the shortfall to its minimum as the amount');
			self::assertSame(self::$ids['second_list'], (int)$row['shopping_list_id'], 'on the configured list');

			// The same side effect on the open path, which has its own copy of the check.
			$opened = self::insertProduct('Coverage Auto Add On Open', ['min_stock_amount' => 5]);
			$this->expectStatus(
				fn() => self::$stock->AddProduct(self::request('POST', ['amount' => 1, 'best_before_date' => self::FAR_FUTURE_DATE, 'purchased_date' => self::CLOSED_MONTH_DATE]), new Response(), ['productId' => $opened]),
				200,
				'One unit of a product well below its minimum is stocked'
			);
			$this->expectStatus(
				fn() => self::$stock->OpenProduct(self::request('POST', ['amount' => 1]), new Response(), ['productId' => $opened]),
				200,
				'Opening it is accepted'
			);
			$onList->execute([$opened]);
			self::assertNotFalse($onList->fetch(PDO::FETCH_ASSOC), 'Opening also adds the product below its minimum to the list');
		}
		finally
		{
			$users->SetUserSetting(9000, 'shopping_list_auto_add_below_min_stock_amount', 0);
			self::$db->exec('DELETE FROM shopping_list');
		}
	}

	/**
	 * The missing-products adder raises an entry that is already on a list up to the
	 * shortfall and moves it to the target list, but never lowers one.
	 */
	#[Depends('testCreatesFixtures')]
	public function testAddMissingRaisesAnExistingEntryButNeverLowersIt(): void
	{
		self::$db->exec('DELETE FROM shopping_list');
		$plenty = self::insertProduct('Coverage Understocked Two', ['min_stock_amount' => 2]);

		self::insertRow('shopping_list', ['product_id' => self::$ids['understocked'], 'amount' => 1, 'shopping_list_id' => 1]);
		self::insertRow('shopping_list', ['product_id' => $plenty, 'amount' => 9, 'shopping_list_id' => 1]);

		$this->expectStatus(
			fn() => self::$stock->AddMissingProductsToShoppingList(self::request('POST', ['list_id' => self::$ids['second_list']]), new Response(), []),
			204,
			'Adding the missing products to the second list is accepted'
		);

		$entry = self::$db->prepare('SELECT amount, shopping_list_id FROM shopping_list WHERE product_id = ?');
		$entry->execute([self::$ids['understocked']]);
		$row = $entry->fetch(PDO::FETCH_ASSOC);
		self::assertSame(4.0, (float)$row['amount'], 'The too-small entry was raised to the shortfall');
		self::assertSame(self::$ids['second_list'], (int)$row['shopping_list_id'], 'and moved to the named list');

		$entry->execute([$plenty]);
		$row = $entry->fetch(PDO::FETCH_ASSOC);
		self::assertSame(9.0, (float)$row['amount'], 'An entry already larger than the shortfall is left alone');
		self::assertSame(1, (int)$row['shopping_list_id'], 'and not moved');

		self::$db->exec('DELETE FROM shopping_list');
	}

	// ------------------------------------------------------------------------------
	// Location-scoped reads
	// ------------------------------------------------------------------------------

	/**
	 * LocationStockEntries() wraps its work in HandleApiCall() like every other by-id
	 * stock read, so StockService::GetLocationStockEntries()'s "Location does not exist"
	 * answers the same 400 the other by-id reads answer with instead of escaping as a 500.
	 */
	// The predecessor is the purchase that puts the spare product's six units in the pantry
	// - its default location - because that is the stock this read has to find. Nothing in
	// this class consumes that product, so the pantry is still not empty however the rest of
	// the class is ordered.
	/**
	 * The stock entries at a real location are returned, while a location id that does not exist is
	 * refused with 400 and nothing is written.
	 */
	#[Depends('testPurchasePerUnitLabelTypeWritesOneStockEntryPerUnit')]
	public function testLocationStockEntriesRefusesALocationThatDoesNotExist(): void
	{
		$entries = $this->expectStatus(
			fn() => self::$stock->LocationStockEntries(self::request(), new Response(), ['locationId' => self::$ids['pantry']]),
			200,
			'The entries at a real location are readable'
		);
		self::assertNotEmpty($entries, 'The pantry holds stock');

		$before = self::ledger();

		$this->expectStatus(
			fn() => self::$stock->LocationStockEntries(self::request(), new Response(), ['locationId' => 987654]),
			400,
			'A location id that does not exist is refused'
		);

		self::assertSame($before, self::ledger(), 'and nothing was written');
	}

	/**
	 * The per-location content read has an "also list products that are out of stock at
	 * their default location" mode, which is what makes an empty shelf visible on the
	 * location overview instead of simply absent.
	 */
	#[Depends('testCreatesFixtures')]
	public function testLocationContentCanIncludeProductsThatAreOutOfStock(): void
	{
		$stocked = StockService::GetInstance()->GetCurrentStockLocationContent();
		self::assertNotContains(self::$ids['zero_stock'], array_map(fn($row) => (int)$row->product_id, $stocked), 'A product with no stock is absent by default');

		$withEmpty = StockService::GetInstance()->GetCurrentStockLocationContent(true);
		$rows = [];
		foreach ($withEmpty as $row)
		{
			$rows[(int)$row->product_id] = $row;
		}

		self::assertArrayHasKey(self::$ids['zero_stock'], $rows, 'and present when out-of-stock products are asked for');
		self::assertSame(0.0, (float)$rows[self::$ids['zero_stock']]->amount, 'with an amount of zero');
		self::assertSame(self::$ids['pantry'], (int)$rows[self::$ids['zero_stock']]->location_id, 'at its own default location');
	}

	// ------------------------------------------------------------------------------
	// Undoing one booking of a correlated pair, and what an undo refuses
	// ------------------------------------------------------------------------------

	/**
	 * A transfer's two halves are only meaningful undone together, so undoing either one
	 * by its own booking id undoes the pair - including rebuilding the source entry when
	 * the transfer emptied it.
	 */
	#[Depends('testCreatesFixtures')]
	public function testUndoingOneHalfOfATransferUndoesBothAndRebuildsTheSourceEntry(): void
	{
		$product = self::insertProduct('Coverage Whole Transfer');
		$this->expectStatus(
			fn() => self::$stock->AddProduct(self::request('POST', ['amount' => 3, 'location_id' => self::$ids['pantry'], 'price' => 2.0, 'best_before_date' => self::FAR_FUTURE_DATE, 'purchased_date' => self::CLOSED_MONTH_DATE, 'note' => 'whole transfer']), new Response(), ['productId' => $product]),
			200,
			'Three units are stocked in the pantry'
		);

		$rows = $this->expectStatus(
			fn() => self::$stock->TransferProduct(self::request('POST', ['amount' => 3, 'location_id_from' => self::$ids['pantry'], 'location_id_to' => self::$ids['freezer']]), new Response(), ['productId' => $product]),
			200,
			'All three are moved to the freezer'
		);

		$atPantry = self::$db->prepare('SELECT COUNT(*) FROM stock WHERE product_id = ? AND location_id = ?');
		$atPantry->execute([$product, self::$ids['pantry']]);
		self::assertSame(0, (int)$atPantry->fetchColumn(), 'The emptied source entry is gone before the undo');

		$transferTo = null;
		foreach ($rows as $row)
		{
			if ($row['transaction_type'] === StockService::TRANSACTION_TYPE_TRANSFER_TO)
			{
				$transferTo = (int)$row['id'];
			}
		}

		$this->expectStatus(
			fn() => self::$stock->UndoBooking(self::request('POST'), new Response(), ['bookingId' => $transferTo]),
			204,
			'Undoing the arriving half alone is accepted'
		);

		$entry = self::$db->prepare('SELECT amount, best_before_date, price, note FROM stock WHERE product_id = ? AND location_id = ?');
		$entry->execute([$product, self::$ids['pantry']]);
		$entry = $entry->fetch(PDO::FETCH_ASSOC);
		self::assertNotFalse($entry, 'The source entry was rebuilt');
		self::assertSame(3.0, (float)$entry['amount'], 'with the amount that left it');
		self::assertSame(self::FAR_FUTURE_DATE, $entry['best_before_date'], 'its due date');
		self::assertSame(2.0, (float)$entry['price'], 'its price');
		self::assertSame('whole transfer', $entry['note'], 'and its note');

		$atFreezer = self::$db->prepare('SELECT COUNT(*) FROM stock WHERE product_id = ? AND location_id = ?');
		$atFreezer->execute([$product, self::$ids['freezer']]);
		self::assertSame(0, (int)$atFreezer->fetchColumn(), 'and the destination entry is gone');

		$live = self::$db->prepare('SELECT COUNT(*) FROM stock_log WHERE transaction_id = ? AND undone = 0');
		$live->execute([$rows[0]['transaction_id']]);
		self::assertSame(0, (int)$live->fetchColumn(), 'Undoing one half marked the leaving half undone too');
		self::assertSame(3.0, self::stockAmount($product), 'and nothing was created or destroyed');
	}

	/**
	 * When the destination already holds part of the same stock entry from an earlier
	 * transfer, undoing one of them takes back only what that one moved.
	 */
	#[Depends('testCreatesFixtures')]
	public function testUndoingOneOfTwoTransfersLeavesTheRestAtTheDestination(): void
	{
		$product = self::insertProduct('Coverage Twice Transferred');
		$this->expectStatus(
			fn() => self::$stock->AddProduct(self::request('POST', ['amount' => 6, 'location_id' => self::$ids['pantry'], 'best_before_date' => self::FAR_FUTURE_DATE, 'purchased_date' => self::CLOSED_MONTH_DATE]), new Response(), ['productId' => $product]),
			200,
			'Six units are stocked in the pantry'
		);

		$transactions = [];
		foreach ([2, 1] as $amount)
		{
			$rows = $this->expectStatus(
				fn() => self::$stock->TransferProduct(self::request('POST', ['amount' => $amount, 'location_id_from' => self::$ids['pantry'], 'location_id_to' => self::$ids['freezer']]), new Response(), ['productId' => $product]),
				200,
				"$amount units are moved to the freezer"
			);
			$transactions[] = $rows[0]['transaction_id'];
		}

		$atFreezer = self::$db->prepare('SELECT COALESCE(SUM(amount), 0) FROM stock WHERE product_id = ? AND location_id = ?');
		$atFreezer->execute([$product, self::$ids['freezer']]);
		self::assertSame(3.0, (float)$atFreezer->fetchColumn(), 'Three units arrived in total');

		$this->expectStatus(
			fn() => self::$stock->UndoTransaction(self::request('POST'), new Response(), ['transactionId' => $transactions[1]]),
			204,
			'Undoing the second transfer is accepted'
		);

		$atFreezer->execute([$product, self::$ids['freezer']]);
		self::assertSame(2.0, (float)$atFreezer->fetchColumn(), 'Only the unit that transfer moved came back');
		$atPantry = self::$db->prepare('SELECT COALESCE(SUM(amount), 0) FROM stock WHERE product_id = ? AND location_id = ?');
		$atPantry->execute([$product, self::$ids['pantry']]);
		self::assertSame(4.0, (float)$atPantry->fetchColumn(), 'and it is back at the source');
		self::assertSame(6.0, self::stockAmount($product), 'with the total untouched');
	}

	/**
	 * Each of the three undo branches that restore an entry refuses when that entry has
	 * since been consumed away: reversing the booking would otherwise write a row nothing
	 * points at, or silently do nothing.
	 */
	#[Depends('testCreatesFixtures')]
	public function testUndoRefusesWhenTheEntryItWouldRestoreIsGone(): void
	{
		// 1. A transfer whose arrived units have since been consumed.
		$transferred = self::insertProduct('Coverage Transferred Then Eaten');
		$this->expectStatus(
			fn() => self::$stock->AddProduct(self::request('POST', ['amount' => 2, 'location_id' => self::$ids['pantry'], 'best_before_date' => self::FAR_FUTURE_DATE, 'purchased_date' => self::CLOSED_MONTH_DATE]), new Response(), ['productId' => $transferred]),
			200,
			'Two units are stocked'
		);
		$transfer = $this->expectStatus(
			fn() => self::$stock->TransferProduct(self::request('POST', ['amount' => 1, 'location_id_from' => self::$ids['pantry'], 'location_id_to' => self::$ids['freezer']]), new Response(), ['productId' => $transferred]),
			200,
			'One unit is moved to the freezer'
		);
		$this->expectStatus(
			fn() => self::$stock->ConsumeProduct(self::request('POST', ['amount' => 1, 'location_id' => self::$ids['freezer']]), new Response(), ['productId' => $transferred]),
			200,
			'and then eaten out of the freezer'
		);
		$transferTo = array_values(array_filter($transfer, fn($row) => $row['transaction_type'] === StockService::TRANSACTION_TYPE_TRANSFER_TO))[0];
		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->UndoBooking(self::request('POST'), new Response(), ['bookingId' => (int)$transferTo['id']]),
			400,
			'Undoing a transfer whose arrived units are gone is refused'
		);

		// 2. An edit whose entry has since been consumed.
		$edited = self::insertProduct('Coverage Edited Then Eaten');
		$this->expectStatus(
			fn() => self::$stock->AddProduct(self::request('POST', ['amount' => 2, 'best_before_date' => self::FAR_FUTURE_DATE, 'purchased_date' => self::CLOSED_MONTH_DATE]), new Response(), ['productId' => $edited]),
			200,
			'Two units are stocked'
		);
		$entryId = self::$db->prepare('SELECT id FROM stock WHERE product_id = ?');
		$entryId->execute([$edited]);
		$entryId = (int)$entryId->fetchColumn();
		$edit = $this->expectStatus(
			fn() => self::$stock->EditStockEntry(self::request('PUT', ['amount' => 2, 'open' => false, 'purchased_date' => self::CLOSED_MONTH_DATE, 'note' => 'edited']), new Response(), ['entryId' => $entryId]),
			200,
			'The entry is edited'
		);
		$this->expectStatus(
			fn() => self::$stock->ConsumeProduct(self::request('POST', ['amount' => 2]), new Response(), ['productId' => $edited]),
			200,
			'and then eaten entirely'
		);
		$editOld = array_values(array_filter($edit, fn($row) => $row['transaction_type'] === StockService::TRANSACTION_TYPE_STOCK_EDIT_OLD))[0];
		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->UndoBooking(self::request('POST'), new Response(), ['bookingId' => (int)$editOld['id']]),
			400,
			'Undoing an edit of an entry that no longer exists is refused'
		);

		// 3. A measurement whose entry has since been consumed.
		$measured = self::insertProduct('Coverage Measured Then Eaten');
		$this->expectStatus(
			fn() => self::$stock->AddProduct(self::request('POST', ['amount' => 1, 'best_before_date' => self::FAR_FUTURE_DATE, 'purchased_date' => self::CLOSED_MONTH_DATE]), new Response(), ['productId' => $measured]),
			200,
			'One unit is stocked'
		);
		$measuredEntryId = self::$db->prepare('SELECT id FROM stock WHERE product_id = ?');
		$measuredEntryId->execute([$measured]);
		$measuredEntryId = (int)$measuredEntryId->fetchColumn();
		$this->expectStatus(
			fn() => self::$stock->OpenProduct(self::request('POST', ['amount' => 1]), new Response(), ['productId' => $measured]),
			200,
			'It is opened'
		);
		$measurement = $this->expectStatus(
			fn() => self::$stock->MeasureStockEntry(self::request('POST', ['amount' => 0.4, 'qu_id' => 2]), new Response(), ['entryId' => $measuredEntryId]),
			200,
			'and measured in its own stock unit'
		);
		$this->expectStatus(
			fn() => self::$stock->ConsumeProduct(self::request('POST', ['amount' => 1]), new Response(), ['productId' => $measured]),
			200,
			'and then eaten'
		);
		$measuredOld = array_values(array_filter($measurement, fn($row) => $row['transaction_type'] === StockService::TRANSACTION_TYPE_STOCK_MEASURED_OLD))[0];
		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->UndoBooking(self::request('POST'), new Response(), ['bookingId' => (int)$measuredOld['id']]),
			400,
			'Undoing a measurement of an entry that no longer exists is refused'
		);
	}

	/**
	 * The three scenarios above each add a later consume on the same stock entry to make it
	 * "gone", which is exactly what UndoBooking's "no later booking depends on this" guard
	 * now catches first (issue #240) - the branch-specific "does the row I'd restore still
	 * exist" checks below it never run. Reaching each of those checks honestly needs the row
	 * gone for a reason the guard cannot see: removed directly, with nothing later logged
	 * against the entry at all.
	 *
	 * Not run inside a rolled-back transaction (unlike the raw-SQL row deletion further
	 * up this file): the edit and measurement cases each undo a correlated pair whose NEW
	 * half succeeds before the OLD half hits its missing-row check and throws, and
	 * UndoBooking's own transaction only rolls that first write back when it is genuinely
	 * the outermost one - an ambient transaction here would swallow that guarantee and
	 * leave the NEW half wrongly marked undone.
	 */
	#[Depends('testCreatesFixtures')]
	public function testUndoRefusesEachBranchsOwnMissingStockRowCheck(): void
	{
		// 1. TRANSACTION_TYPE_TRANSFER_TO (StockService.php:2560): the destination row.
		$transferred = self::insertProduct('Coverage Transfer Row Vanished');
		$this->expectStatus(
			fn() => self::$stock->AddProduct(self::request('POST', ['amount' => 2, 'location_id' => self::$ids['pantry'], 'best_before_date' => self::FAR_FUTURE_DATE, 'purchased_date' => self::CLOSED_MONTH_DATE]), new Response(), ['productId' => $transferred]),
			200,
			'Two units are stocked'
		);
		$transfer = $this->expectStatus(
			fn() => self::$stock->TransferProduct(self::request('POST', ['amount' => 2, 'location_id_from' => self::$ids['pantry'], 'location_id_to' => self::$ids['freezer']]), new Response(), ['productId' => $transferred]),
			200,
			'Both units are moved to the freezer'
		);
		$transferTo = array_values(array_filter($transfer, fn($row) => $row['transaction_type'] === StockService::TRANSACTION_TYPE_TRANSFER_TO))[0];
		self::$db->prepare('DELETE FROM stock WHERE stock_id = ? AND location_id = ?')->execute([$transferTo['stock_id'], self::$ids['freezer']]);

		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->UndoBooking(self::request('POST'), new Response(), ['bookingId' => (int)$transferTo['id']]),
			400,
			'Undoing a transfer whose destination row was removed outright is refused'
		);

		// 2. TRANSACTION_TYPE_STOCK_EDIT_OLD (StockService.php:2641): the edited row.
		$edited = self::insertProduct('Coverage Edit Row Vanished');
		$this->expectStatus(
			fn() => self::$stock->AddProduct(self::request('POST', ['amount' => 2, 'best_before_date' => self::FAR_FUTURE_DATE, 'purchased_date' => self::CLOSED_MONTH_DATE]), new Response(), ['productId' => $edited]),
			200,
			'Two units are stocked'
		);
		$entryId = self::$db->prepare('SELECT id FROM stock WHERE product_id = ?');
		$entryId->execute([$edited]);
		$entryId = (int)$entryId->fetchColumn();
		$edit = $this->expectStatus(
			fn() => self::$stock->EditStockEntry(self::request('PUT', ['amount' => 2, 'open' => false, 'purchased_date' => self::CLOSED_MONTH_DATE, 'note' => 'edited']), new Response(), ['entryId' => $entryId]),
			200,
			'The entry is edited'
		);
		$editOld = array_values(array_filter($edit, fn($row) => $row['transaction_type'] === StockService::TRANSACTION_TYPE_STOCK_EDIT_OLD))[0];
		self::$db->prepare('DELETE FROM stock WHERE id = ?')->execute([$entryId]);

		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->UndoBooking(self::request('POST'), new Response(), ['bookingId' => (int)$editOld['id']]),
			400,
			'Undoing an edit whose row was removed outright is refused'
		);

		// 3. TRANSACTION_TYPE_STOCK_MEASURED_OLD (StockService.php:2684): the measured row.
		$measured = self::insertProduct('Coverage Measured Row Vanished');
		$this->expectStatus(
			fn() => self::$stock->AddProduct(self::request('POST', ['amount' => 1, 'best_before_date' => self::FAR_FUTURE_DATE, 'purchased_date' => self::CLOSED_MONTH_DATE]), new Response(), ['productId' => $measured]),
			200,
			'One unit is stocked'
		);
		$measuredEntryId = self::$db->prepare('SELECT id FROM stock WHERE product_id = ?');
		$measuredEntryId->execute([$measured]);
		$measuredEntryId = (int)$measuredEntryId->fetchColumn();
		$this->expectStatus(
			fn() => self::$stock->OpenProduct(self::request('POST', ['amount' => 1]), new Response(), ['productId' => $measured]),
			200,
			'It is opened'
		);
		$measurement = $this->expectStatus(
			fn() => self::$stock->MeasureStockEntry(self::request('POST', ['amount' => 0.4, 'qu_id' => 2]), new Response(), ['entryId' => $measuredEntryId]),
			200,
			'and measured in its own stock unit'
		);
		$measuredOld = array_values(array_filter($measurement, fn($row) => $row['transaction_type'] === StockService::TRANSACTION_TYPE_STOCK_MEASURED_OLD))[0];
		self::$db->prepare('DELETE FROM stock WHERE id = ?')->execute([$measuredEntryId]);

		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->UndoBooking(self::request('POST'), new Response(), ['bookingId' => (int)$measuredOld['id']]),
			400,
			'Undoing a measurement whose row was removed outright is refused'
		);
	}

	/**
	 * A booking against a sub product whose whole entry is taken converts the remaining
	 * amount back into the parent's unit before looking at the next entry.
	 */
	#[Depends('testCreatesFixtures')]
	public function testSubstitutionConvertsTheRemainderBackAfterTakingAWholeSubProductEntry(): void
	{
		[$parent, $child] = self::makeSubstitutablePair('Coverage Exact Bundle', 2);

		$this->expectStatus(
			fn() => self::$stock->ConsumeProduct(self::request('POST', ['amount' => 1, 'allow_subproduct_substitution' => true]), new Response(), ['productId' => $parent]),
			200,
			'One parent unit is consumed, which is exactly the whole sub product entry'
		);

		self::assertSame(0.0, self::stockAmount($child), 'The sub product entry was taken whole');
		self::assertSame(2.0, self::stockAmount($parent), 'and the parent own stock was left alone, so no second helping was taken');
	}

	#[Depends('testCreatesFixtures')]
	public function testConsumeRestoresParentUnitsAfterSkippingAMeasuredChild(): void
	{
		[$parent, $child] = self::makeSubstitutablePair('Coverage Measured Child Bundle', 1);
		$stock = StockService::GetInstance();
		$entry = $stock->GetProductStockEntries($child)->fetch();
		$stock->OpenProduct($child, 1.0, $entry->stock_id, measurement: ['amount' => 0.75, 'qu_id' => 3]);

		$candidates = $stock->GetProductStockEntries($parent, false, true)->fetchAll();
		self::assertSame([$child, $parent], array_map(fn($entry) => (int)$entry->product_id, $candidates));
		self::assertSame(0.75, (float)$candidates[0]->opened_amount);

		$childRow = self::$db->prepare('SELECT * FROM stock WHERE product_id = ?');
		$childRow->execute([$child]);
		$before = $childRow->fetchAll(PDO::FETCH_ASSOC);

		// A quarter of a parent unit would split the measured child by half of its unit.
		$transaction = $stock->ConsumeProduct($parent, 0.25, false, StockService::TRANSACTION_TYPE_CONSUME, allowSubproductSubstitution: true);

		$childRow->execute([$child]);
		self::assertSame($before, $childRow->fetchAll(PDO::FETCH_ASSOC));
		self::assertSame(1.75, self::stockAmount($parent));
		$booking = self::$db->prepare('SELECT product_id, amount FROM stock_log WHERE transaction_id = ?');
		$booking->execute([$transaction]);
		self::assertSame([[$parent, -0.25]], $booking->fetchAll(PDO::FETCH_NUM));
	}

	// ------------------------------------------------------------------------------
	// Scenarios that need a different value of a VICTUAL_* setting constant, and so a
	// process of their own (tests/Pgsql/request-subprocess-helper.php drives the real
	// middleware stack; Setting() reads a VICTUAL_-prefixed environment variable in
	// preference to config-dist.php, which is how the overrides below take effect).
	// ------------------------------------------------------------------------------

	/** @return array{status: int, body: string} */
	private static function send(string $method, string $path, array $settingOverrides = [], ?array $body = null, array $headers = []): array
	{
		$spec = array_filter(
			['method' => $method, 'path' => $path, 'headers' => $headers + ['VICTUAL-API-KEY' => self::$apiKey], 'body' => $body],
			fn ($value) => $value !== null
		);

		// $_SERVER carries non-scalar entries (argv among them) that proc_open's env
		// conversion cannot stringify.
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
		], $settingOverrides);

		$finished = Subprocess::Completed(Subprocess::run([PHP_BINARY, __DIR__ . '/request-subprocess-helper.php', base64_encode(json_encode($spec))], $env));
		$output = $finished['stdout'];
		$errors = $finished['stderr'];

		// A PHP diagnostic printed before the response (see the null-body test below) would
		// otherwise make this unparseable; the response object is the last thing written.
		$start = strrpos($output, '{"status"');
		$result = $start === false ? null : json_decode(substr($output, $start), true);
		self::assertIsArray($result, "the request helper printed no JSON for $method $path. stdout: $output\nstderr: $errors");
		$result['stderr'] = $errors;

		return $result;
	}

	/**
	 * Creates an ADMIN user with a default API key for the requests sent to a separate PHP process,
	 * and checks that the key can read stock.
	 */
	#[Depends('testCreatesFixtures')]
	public function testCreatesTheSubprocessApiKey(): void
	{
		self::$db->exec("INSERT INTO users(id, username, password) VALUES (9500, 'stockcoverage-api', 'fixture')");
		self::$db->exec("INSERT INTO user_permissions (user_id, permission_id) SELECT 9500, id FROM permission_hierarchy WHERE name = 'ADMIN'");

		self::$apiKey = bin2hex(random_bytes(25));
		$statement = self::$db->prepare("INSERT INTO api_keys (api_key, key_hint, user_id, expires, key_type) VALUES (?, ?, 9500, now() + interval '30 days', ?)");
		$statement->execute([ApiKeyService::HashKey(self::$apiKey), substr(self::$apiKey, -4), ApiKeyService::API_KEY_TYPE_DEFAULT]);

		$probe = self::send('GET', '/api/stock');
		self::assertSame(200, $probe['status'], 'The subprocess identity can read stock: ' . $probe['body']);
	}

	/**
	 * A request that types itself application/json but carries no body at all parses to
	 * null. GetParsedAndFilteredRequestBody() (controllers/Api/BaseApiController.php)
	 * returns that null without iterating it, so each route's own null check produces the
	 * documented 400 with no PHP warning along the way.
	 */
	#[Depends('testCreatesTheSubprocessApiKey')]
	public function testEveryWriteRouteRefusesAnEmptyJsonBody(): void
	{
		$routes = [
			['POST', '/api/stock/products/' . self::$ids['staple'] . '/add'],
			['POST', '/api/stock/products/' . self::$ids['staple'] . '/consume'],
			['POST', '/api/stock/products/' . self::$ids['staple'] . '/inventory'],
			['POST', '/api/stock/products/' . self::$ids['staple'] . '/open'],
			['POST', '/api/stock/products/' . self::$ids['staple'] . '/transfer'],
			['POST', '/api/stock/locations/' . self::$ids['vessel'] . '/weigh'],
		];

		$before = self::ledger();

		foreach ($routes as [$method, $path])
		{
			$response = self::send($method, $path, [], null, ['Content-Type' => 'application/json']);
			self::assertSame(400, $response['status'], "$method $path with an empty JSON body is refused: " . $response['body']);
			self::assertStringContainsString('could not be parsed', $response['body'], 'and says the body could not be parsed');
		}

		// The entry edit and measure routes take an entry id rather than a product id.
		$entryId = self::$db->prepare('SELECT id FROM stock WHERE product_id = ? LIMIT 1');
		$entryId->execute([self::$ids['staple']]);
		$entryId = (int)$entryId->fetchColumn();

		foreach ([['PUT', '/api/stock/entry/' . $entryId], ['POST', '/api/stock/entry/' . $entryId . '/measure']] as [$method, $path])
		{
			$response = self::send($method, $path, [], null, ['Content-Type' => 'application/json']);
			self::assertSame(400, $response['status'], "$method $path with an empty JSON body is refused: " . $response['body']);
		}

		self::assertSame($before, self::ledger(), 'None of the eight refusals wrote anything');
	}

	/**
	 * The external barcode lookup answers 400 when the plugin setting is empty or names a plugin
	 * that
	 * is not installed.
	 */
	#[Depends('testCreatesTheSubprocessApiKey')]
	public function testExternalBarcodeLookupRefusesWhenNoUsablePluginIsConfigured(): void
	{
		// An empty environment variable is indistinguishable from an unset one, so the
		// "no plugin configured" case is expressed the other way config supports: an empty
		// setting override file in the data directory.
		$overrideDirectory = getenv('VICTUAL_DATAPATH') . '/settingoverrides';
		@mkdir($overrideDirectory, 0777, true);
		file_put_contents($overrideDirectory . '/STOCK_BARCODE_LOOKUP_PLUGIN.txt', '');

		try
		{
			$none = self::send('GET', '/api/stock/barcodes/external-lookup/12345');
			self::assertSame(400, $none['status'], 'With no plugin configured the lookup is refused: ' . $none['body']);
			self::assertStringContainsString('No barcode lookup plugin defined', $none['body']);
		}
		finally
		{
			@unlink($overrideDirectory . '/STOCK_BARCODE_LOOKUP_PLUGIN.txt');
		}

		$missing = self::send('GET', '/api/stock/barcodes/external-lookup/12345', ['VICTUAL_STOCK_BARCODE_LOOKUP_PLUGIN' => 'NoSuchLookupPlugin']);
		self::assertSame(400, $missing['status'], 'With a plugin that is not installed the lookup is refused: ' . $missing['body']);
		self::assertStringContainsString('was not found', $missing['body']);
	}

	/**
	 * With the demo plugin, an unknown barcode answers 200 with null, a plugin error answers 400
	 * with
	 * its message, and a found product is returned without being created unless add=true, which
	 * creates the product and its barcode.
	 */
	#[Depends('testCreatesTheSubprocessApiKey')]
	public function testExternalBarcodeLookupReturnsAndOptionallyCreatesTheFoundProduct(): void
	{
		$demo = ['VICTUAL_STOCK_BARCODE_LOOKUP_PLUGIN' => 'DemoBarcodeLookupPlugin'];
		$productCount = fn () => (int)self::$db->query('SELECT COUNT(*) FROM products')->fetchColumn();

		$nothing = self::send('GET', '/api/stock/barcodes/external-lookup/nothing', $demo);
		self::assertSame(200, $nothing['status'], 'A barcode the plugin knows nothing about answers 200: ' . $nothing['body']);
		self::assertSame('null', trim($nothing['body']), 'with a null result rather than an error');

		$failed = self::send('GET', '/api/stock/barcodes/external-lookup/error', $demo);
		self::assertSame(400, $failed['status'], 'A plugin error is answered as a refusal');
		self::assertStringContainsString('error message from the plugin', $failed['body'], 'carrying the plugin message');

		$before = $productCount();
		$found = self::send('GET', '/api/stock/barcodes/external-lookup/5901234123457', $demo);
		self::assertSame(200, $found['status'], 'A successful lookup answers 200: ' . $found['body']);
		$data = json_decode($found['body'], true);
		self::assertArrayHasKey('name', $data, 'and returns the product it found');
		self::assertArrayNotHasKey('id', $data, 'which has not been created, because adding was not asked for');
		self::assertSame($before, $productCount(), 'A lookup alone creates no product');

		$added = self::send('GET', '/api/stock/barcodes/external-lookup/5901234123457?add=true', $demo);
		self::assertSame(200, $added['status'], 'A lookup that also adds answers 200: ' . $added['body']);
		$data = json_decode($added['body'], true);
		self::assertArrayHasKey('id', $data, 'and returns the id of the product it created');
		self::assertSame($before + 1, $productCount(), 'and one product was created');

		$created = self::$db->prepare('SELECT name, location_id, qu_id_purchase, qu_id_stock FROM products WHERE id = ?');
		$created->execute([$data['id']]);
		$created = $created->fetch(PDO::FETCH_ASSOC);
		self::assertSame($data['name'], $created['name'], 'The created product carries the looked-up name');

		$barcode = self::$db->prepare('SELECT barcode FROM product_barcodes WHERE product_id = ?');
		$barcode->execute([$data['id']]);
		self::assertSame('5901234123457', $barcode->fetchColumn(), 'and the barcode that was scanned');
	}

	/**
	 * A plugin file in the data directory takes precedence over the bundled one, and a
	 * lookup that carries an inline image gets it stored as the new product's picture.
	 * Both are documented behaviour of this endpoint that no bundled plugin exercises.
	 */
	#[Depends('testCreatesTheSubprocessApiKey')]
	public function testAUserPluginTakesPrecedenceAndItsInlineImageBecomesThePicture(): void
	{
		// A one pixel GIF, inline, so nothing is fetched over the network.
		$pluginFile = self::writeUserLookupPlugin('Coverage Looked Up ', 2, 2, "'data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7'");

		try
		{
			$response = self::send('GET', '/api/stock/barcodes/external-lookup/4000417025005?add=true', ['VICTUAL_STOCK_BARCODE_LOOKUP_PLUGIN' => 'CoverageBarcodeLookupPlugin']);
			self::assertSame(200, $response['status'], 'The data directory plugin answered the lookup: ' . $response['body']);

			$data = json_decode($response['body'], true);
			self::assertSame('Coverage Looked Up 4000417025005', $data['name'], 'The user plugin was used, not the bundled one');

			$created = self::$db->prepare('SELECT picture_file_name FROM products WHERE id = ?');
			$created->execute([$data['id']]);
			self::assertSame('4000417025005.gif', $created->fetchColumn(), 'The inline image was stored under the barcode, with the image type as the extension');

			$picture = getenv('VICTUAL_DATAPATH') . '/storage/productpictures/4000417025005.gif';
			self::assertFileExists($picture, 'and written to the product picture storage');
			self::assertSame("GIF8", substr((string)file_get_contents($picture), 0, 4), 'as the decoded image rather than its base64 text');
		}
		finally
		{
			@unlink($pluginFile);
		}
	}

	/**
	 * When a looked-up product's purchase and stock units differ, the products INSERT fires
	 * products_default_qu_conversions_INS, which creates the 1:1 conversion for that unit
	 * pair only when no conversion (including a global, product_id IS NULL one) already
	 * resolves it. The plugin's __qu_factor_purchase_to_stock is written onto that
	 * trigger-created row when it exists, and the product, its barcode and the conversion are
	 * all written in one transaction so a failure leaves nothing behind.
	 */
	#[Depends('testCreatesTheSubprocessApiKey')]
	public function testAddingALookedUpProductWhosePurchaseUnitDiffersSucceedsWithOneConversion(): void
	{
		$pluginFile = self::writeUserLookupPlugin('Coverage Differing Units ', 3, 2, 'null');

		try
		{
			$response = self::send('GET', '/api/stock/barcodes/external-lookup/4000417025012?add=true', ['VICTUAL_STOCK_BARCODE_LOOKUP_PLUGIN' => 'CoverageBarcodeLookupPlugin']);
			self::assertSame(200, $response['status'], 'the add succeeds instead of refusing after already writing the product');

			$product = self::$db->prepare('SELECT id FROM products WHERE name = ?');
			$product->execute(['Coverage Differing Units 4000417025012']);
			$productId = $product->fetchColumn();
			self::assertNotFalse($productId, 'the product row was written');

			$barcode = self::$db->prepare('SELECT COUNT(*) FROM product_barcodes WHERE product_id = ?');
			$barcode->execute([$productId]);
			self::assertSame(1, (int)$barcode->fetchColumn(), 'together with its barcode');

			$conversions = self::$db->prepare('SELECT factor FROM quantity_unit_conversions WHERE product_id = ? AND from_qu_id = 3 AND to_qu_id = 2');
			$conversions->execute([$productId]);
			$factors = $conversions->fetchAll(\PDO::FETCH_COLUMN);
			self::assertCount(1, $factors, 'exactly one purchase->stock conversion, not the trigger default plus a duplicate');
			self::assertSame(6.0, (float)$factors[0], 'carrying the factor the lookup plugin found, not the trigger default of 1');
		}
		finally
		{
			@unlink($pluginFile);
		}
	}

	/**
	 * Seeds, if absent, a global (product_id IS NULL) conversion and a conversion belonging to
	 * another product, so a "the rest of quantity_unit_conversions is unchanged" comparison is
	 * made over rows that can actually be damaged. Issue #842.
	 */
	private static function ensureGlobalAndOtherProductConversions(string $suffix): void
	{
		if ((int)self::$db->query('SELECT COUNT(*) FROM quantity_unit_conversions WHERE product_id IS NULL')->fetchColumn() === 0)
		{
			$from = self::insertRow('quantity_units', ['name' => 'Cov842 G From ' . $suffix, 'name_plural' => 'Cov842 G From ' . $suffix . 's']);
			$to = self::insertRow('quantity_units', ['name' => 'Cov842 G To ' . $suffix, 'name_plural' => 'Cov842 G To ' . $suffix . 's']);
			self::$db->prepare('INSERT INTO quantity_unit_conversions (from_qu_id, to_qu_id, factor, product_id) VALUES (?, ?, 3, NULL)')->execute([$from, $to]);
		}

		if ((int)self::$db->query('SELECT COUNT(*) FROM quantity_unit_conversions WHERE product_id IS NOT NULL')->fetchColumn() === 0)
		{
			$from = self::insertRow('quantity_units', ['name' => 'Cov842 P From ' . $suffix, 'name_plural' => 'Cov842 P From ' . $suffix . 's']);
			$to = self::insertRow('quantity_units', ['name' => 'Cov842 P To ' . $suffix, 'name_plural' => 'Cov842 P To ' . $suffix . 's']);
			$other = self::insertProduct('Cov842 Other ' . $suffix);
			self::$db->prepare('INSERT INTO quantity_unit_conversions (from_qu_id, to_qu_id, factor, product_id) VALUES (?, ?, 5, ?)')->execute([$from, $to, $other]);
		}
	}

	/** @return array<string, array{0: string, 1: string}> Issue #842: factor expression written into the plugin source, and a barcode of its own. */
	public static function nonFiniteOrUnusableLookupFactorProvider(): array
	{
		return [
			'string that overflows to INF' => ["'1e400'", '4000417842001'],
			'native INF' => ['INF', '4000417842002'],
			'native NAN' => ['NAN', '4000417842003'],
			'zero' => ['0', '4000417842004'],
			'negative number' => ['-2.5', '4000417842005'],
			'non-numeric string' => ["'six'", '4000417842006'],
		];
	}

	/**
	 * Issue #842: a plugin factor that is non-finite, zero, negative or not a number is
	 * refused with a 400 and nothing is written - no product, no barcode, no conversion -
	 * even though is_numeric() accepts "1e400" and NAN and "NAN <= 0" is false.
	 */
	#[DataProvider('nonFiniteOrUnusableLookupFactorProvider')]
	#[Depends('testCreatesTheSubprocessApiKey')]
	public function testAddingALookedUpProductWithAnUnusableFactorIsRefusedAndWritesNothing(string $factorExpression, string $barcode): void
	{
		$pluginFile = self::writeUserLookupPlugin('Coverage Bad Factor ', 3, 2, 'null', $factorExpression);

		$snapshot = function (): array
		{
			return [
				'products' => (int)self::$db->query('SELECT COUNT(*) FROM products')->fetchColumn(),
				'products_max' => (int)self::$db->query('SELECT COALESCE(MAX(id), 0) FROM products')->fetchColumn(),
				'product_barcodes' => (int)self::$db->query('SELECT COUNT(*) FROM product_barcodes')->fetchColumn(),
				'product_barcodes_max' => (int)self::$db->query('SELECT COALESCE(MAX(id), 0) FROM product_barcodes')->fetchColumn(),
				'conversions' => (int)self::$db->query('SELECT COUNT(*) FROM quantity_unit_conversions')->fetchColumn(),
				'conversions_max' => (int)self::$db->query('SELECT COALESCE(MAX(id), 0) FROM quantity_unit_conversions')->fetchColumn(),
				'conversion_rows' => self::$db->query('SELECT * FROM quantity_unit_conversions ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC),
			];
		};

		try
		{
			self::ensureGlobalAndOtherProductConversions('r' . $barcode);
			self::assertGreaterThan(0, (int)self::$db->query('SELECT COUNT(*) FROM quantity_unit_conversions WHERE product_id IS NULL')->fetchColumn(), 'the comparison covers at least one global conversion');
			self::assertGreaterThan(0, (int)self::$db->query('SELECT COUNT(*) FROM quantity_unit_conversions WHERE product_id IS NOT NULL')->fetchColumn(), 'and at least one other product\'s conversion');

			$before = $snapshot();

			$response = self::send('GET', '/api/stock/barcodes/external-lookup/' . $barcode . '?add=true', ['VICTUAL_STOCK_BARCODE_LOOKUP_PLUGIN' => 'CoverageBarcodeLookupPlugin']);
			self::assertSame(400, $response['status'], "the lookup is refused: {$response['body']}");
			self::assertStringContainsString('Provided __qu_factor_purchase_to_stock must be a finite number greater than zero', $response['body']);

			self::assertSame($before, $snapshot(), 'no product, product_barcodes or quantity_unit_conversions row was written, and the conversions table is unchanged');

			$product = self::$db->prepare('SELECT COUNT(*) FROM products WHERE name = ?');
			$product->execute(['Coverage Bad Factor ' . $barcode]);
			self::assertSame(0, (int)$product->fetchColumn(), 'and the product by the name the plugin proposed does not exist');
		}
		finally
		{
			@unlink($pluginFile);
		}
	}

	/** @return array<string, array{0: string, 1: string}> */
	public static function finiteLookupFactorProvider(): array
	{
		return [
			'float' => ['2.5', '4000417842011'],
			'numeric string' => ["'2.5'", '4000417842012'],
		];
	}

	/** Positive control for issue #842: a finite positive factor still creates the product and the conversion at that factor. */
	#[DataProvider('finiteLookupFactorProvider')]
	#[Depends('testCreatesTheSubprocessApiKey')]
	public function testAddingALookedUpProductWithAFiniteFactorWritesTheConversionAtThatFactor(string $factorExpression, string $barcode): void
	{
		$pluginFile = self::writeUserLookupPlugin('Coverage Good Factor ', 3, 2, 'null', $factorExpression);

		try
		{
			self::ensureGlobalAndOtherProductConversions('g' . $barcode);
			$allConversions = fn (): array => self::$db->query('SELECT * FROM quantity_unit_conversions ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
			$conversionsBefore = $allConversions();

			$response = self::send('GET', '/api/stock/barcodes/external-lookup/' . $barcode . '?add=true', ['VICTUAL_STOCK_BARCODE_LOOKUP_PLUGIN' => 'CoverageBarcodeLookupPlugin']);
			self::assertSame(200, $response['status'], "the add succeeds: {$response['body']}");

			$product = self::$db->prepare('SELECT id FROM products WHERE name = ?');
			$product->execute(['Coverage Good Factor ' . $barcode]);
			$productId = $product->fetchColumn();
			self::assertNotFalse($productId, 'the product row was written');

			$barcodes = self::$db->prepare('SELECT COUNT(*) FROM product_barcodes WHERE product_id = ?');
			$barcodes->execute([$productId]);
			self::assertSame(1, (int)$barcodes->fetchColumn(), 'with its barcode');

			$conversions = self::$db->prepare('SELECT factor FROM quantity_unit_conversions WHERE product_id = ? AND from_qu_id = 3 AND to_qu_id = 2');
			$conversions->execute([$productId]);
			$factors = $conversions->fetchAll(\PDO::FETCH_COLUMN);
			self::assertCount(1, $factors, 'exactly one purchase->stock conversion');
			self::assertSame(2.5, (float)$factors[0], 'at the factor the plugin found');

			// The only differences in the whole table are this product's purchase->stock row and
			// the inverse (stock->purchase) row quantity_unit_conversions_INS/_UPD maintain for it.
			$conversionsAfter = $allConversions();
			$beforeById = array_column($conversionsBefore, null, 'id');
			$changed = [];
			foreach ($conversionsAfter as $row)
			{
				if (!isset($beforeById[$row['id']]) || $beforeById[$row['id']] != $row)
				{
					$changed[] = $row;
				}
			}
			self::assertCount(0, array_diff_key($beforeById, array_column($conversionsAfter, null, 'id')), 'no conversion row was removed');
			self::assertCount(2, $changed, 'only the purchase->stock row and its inverse are new or updated');
			foreach ($changed as $row)
			{
				self::assertSame((int)$productId, (int)$row['product_id'], 'each belongs to the created product');
			}
			$byDirection = [];
			foreach ($changed as $row)
			{
				$byDirection[(int)$row['from_qu_id'] . '>' . (int)$row['to_qu_id']] = (float)$row['factor'];
			}
			self::assertEqualsWithDelta(['3>2' => 2.5, '2>3' => 0.4], $byDirection, 1e-9, 'the purchase->stock row carries the factor and its inverse its reciprocal');
		}
		finally
		{
			@unlink($pluginFile);
		}
	}

	/**
	 * products_default_qu_conversions_INS creates the product-specific 1:1 conversion only
	 * "when no default QU conversion apply" (db/pgsql/baseline/06_triggers_a.sql), i.e. it
	 * checks quantity_unit_conversions_resolved, which a global (product_id IS NULL)
	 * conversion between the same two units already satisfies. When one exists, the trigger
	 * inserts nothing, so the add must insert the product-specific conversion itself instead
	 * of updating a row that was never created.
	 */
	#[Depends('testCreatesTheSubprocessApiKey')]
	public function testAddingALookedUpProductSucceedsWhenAGlobalConversionAlreadyCoversTheUnits(): void
	{
		$quIdPurchase = self::insertRow('quantity_units', ['name' => 'Coverage Global Purchase', 'name_plural' => 'Coverage Global Purchases']);
		$quIdStock = self::insertRow('quantity_units', ['name' => 'Coverage Global Stock', 'name_plural' => 'Coverage Global Stocks']);
		self::$db->prepare('INSERT INTO quantity_unit_conversions (from_qu_id, to_qu_id, factor, product_id) VALUES (?, ?, 4, NULL)')
			->execute([$quIdPurchase, $quIdStock]);

		$pluginFile = self::writeUserLookupPlugin('Coverage Global Conversion ', $quIdPurchase, $quIdStock, 'null');

		try
		{
			$response = self::send('GET', '/api/stock/barcodes/external-lookup/4000417025036?add=true', ['VICTUAL_STOCK_BARCODE_LOOKUP_PLUGIN' => 'CoverageBarcodeLookupPlugin']);
			self::assertSame(200, $response['status'], 'a pre-existing global conversion between the units does not stop the add from succeeding');

			$product = self::$db->prepare('SELECT id FROM products WHERE name = ?');
			$product->execute(['Coverage Global Conversion 4000417025036']);
			$productId = $product->fetchColumn();
			self::assertNotFalse($productId, 'the product row was written');

			$barcode = self::$db->prepare('SELECT COUNT(*) FROM product_barcodes WHERE product_id = ?');
			$barcode->execute([$productId]);
			self::assertSame(1, (int)$barcode->fetchColumn(), 'together with its barcode');

			$conversions = self::$db->prepare('SELECT factor FROM quantity_unit_conversions WHERE product_id = ? AND from_qu_id = ? AND to_qu_id = ?');
			$conversions->execute([$productId, $quIdPurchase, $quIdStock]);
			$factors = $conversions->fetchAll(\PDO::FETCH_COLUMN);
			self::assertCount(1, $factors, 'exactly one product-specific purchase->stock conversion, inserted since the trigger created none');
			self::assertSame(6.0, (float)$factors[0], 'carrying the factor the lookup plugin found, not the pre-existing global factor of 4');
		}
		finally
		{
			@unlink($pluginFile);
		}
	}

	/**
	 * The barcode this case's injected trigger fails on - a fixed, test-owned literal
	 * (never request or database-sourced), so interpolating it into the trigger function's
	 * body below carries no injection risk.
	 */
	private const FAILED_ADD_BARCODE = '4000417025043';

	/**
	 * The picture is downloaded/decoded before the transaction that writes the product, its
	 * barcode and its conversion, but must not be written to storage until that transaction
	 * has committed - otherwise a rollback (injected here via a trigger that raises on the
	 * barcode insert, a separate statement after the product insert has succeeded) would
	 * leave the product behind, or an orphaned file in productpictures unreferenced by
	 * anything.
	 */
	#[Depends('testCreatesTheSubprocessApiKey')]
	public function testAFailedAddLeavesNoProductNoBarcodeAndNoOrphanedPicture(): void
	{
		// Fails the product_barcodes INSERT, a separate statement that runs only after the
		// products INSERT before it has already succeeded. A trigger on
		// quantity_unit_conversions instead would fire from inside that same INSERT (via
		// products_default_qu_conversions_INS) and only prove that PostgreSQL rolls back a
		// single failed statement on its own, which needs no transaction of ours - this has
		// to fail a later, separate statement to prove the multi-write atomicity.
		self::MigratorPdo()->exec(
			"CREATE FUNCTION coverage_fail_barcode_insert() RETURNS trigger LANGUAGE plpgsql AS \$\$ "
			. "BEGIN IF NEW.barcode = '" . self::FAILED_ADD_BARCODE . "' THEN RAISE EXCEPTION 'injected'; END IF; RETURN NEW; END \$\$;"
			. 'CREATE TRIGGER coverage_fail_barcode_insert BEFORE INSERT ON product_barcodes '
			. 'FOR EACH ROW EXECUTE FUNCTION coverage_fail_barcode_insert()'
		);

		$pluginFile = self::writeUserLookupPlugin(
			'Coverage Failed Add ',
			2,
			2,
			"'data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7'"
		);

		try
		{
			$response = self::send('GET', '/api/stock/barcodes/external-lookup/' . self::FAILED_ADD_BARCODE . '?add=true', ['VICTUAL_STOCK_BARCODE_LOOKUP_PLUGIN' => 'CoverageBarcodeLookupPlugin']);
			self::assertSame(400, $response['status'], 'the injected barcode-insert failure refuses the add: ' . $response['body']);

			$product = self::$db->prepare('SELECT COUNT(*) FROM products WHERE name = ?');
			$product->execute(['Coverage Failed Add ' . self::FAILED_ADD_BARCODE]);
			self::assertSame(0, (int)$product->fetchColumn(), 'no product row survives the rollback, even though its own INSERT succeeded');

			$barcode = self::$db->prepare('SELECT COUNT(*) FROM product_barcodes WHERE barcode = ?');
			$barcode->execute([self::FAILED_ADD_BARCODE]);
			self::assertSame(0, (int)$barcode->fetchColumn(), 'nor its barcode');

			$picture = getenv('VICTUAL_DATAPATH') . '/storage/productpictures/' . self::FAILED_ADD_BARCODE . '.gif';
			self::assertFileDoesNotExist($picture, 'and the picture is not written when the product it belongs to never survives');
		}
		finally
		{
			@unlink($pluginFile);
			self::MigratorPdo()->exec('DROP TRIGGER coverage_fail_barcode_insert ON product_barcodes; DROP FUNCTION coverage_fail_barcode_insert()');
		}
	}

	/**
	 * The post-commit picture write is wrapped in its own try/catch, same as the
	 * pre-transaction download/decode above it: a write failure there must still leave the
	 * product it belongs to in place, just without a picture, rather than surfacing as a
	 * fatal error after the transaction already committed successfully.
	 */
	#[Depends('testCreatesTheSubprocessApiKey')]
	public function testAPictureWriteFailureAfterCommitLeavesTheProductWithoutAPicture(): void
	{
		$pluginFile = self::writeUserLookupPlugin(
			'Coverage Picture Write Failure ',
			2,
			2,
			"'data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7'"
		);

		// Occupies the exact path FileStorage::Write would open for writing, as a
		// directory rather than a file, so fopen(..., 'wb') fails regardless of
		// permissions - the write fails deterministically without relying on filesystem
		// ownership, which the test process (root) would otherwise bypass.
		$storagePath = getenv('VICTUAL_DATAPATH') . '/storage/productpictures';
		@mkdir($storagePath, 0777, true);
		$blockingDirectory = $storagePath . '/4000417025050.gif';
		mkdir($blockingDirectory);

		try
		{
			$response = self::send('GET', '/api/stock/barcodes/external-lookup/4000417025050?add=true', ['VICTUAL_STOCK_BARCODE_LOOKUP_PLUGIN' => 'CoverageBarcodeLookupPlugin']);
			self::assertSame(200, $response['status'], 'a picture write failure does not fail the add, which already committed: ' . $response['body']);

			$data = json_decode($response['body'], true);
			$created = self::$db->prepare('SELECT id, picture_file_name FROM products WHERE id = ?');
			$created->execute([$data['id']]);
			$row = $created->fetch(\PDO::FETCH_ASSOC);
			self::assertNotFalse($row, 'the product itself is still created');
			self::assertNull($row['picture_file_name'], 'but without a picture, since writing it failed');
		}
		finally
		{
			@unlink($pluginFile);
			@rmdir($blockingDirectory);
		}
	}

	// ------------------------------------------------------------------------------
	// Issue 742 / ADR-0043: the external lookup needs MASTER_DATA_ADD only when it
	// creates (add=true), never MASTER_DATA_EDIT, and its picture write never replaces
	// an existing file.
	// ------------------------------------------------------------------------------

	/** @var array<string, string> API keys by account label, filled by lookupKey() */
	private static array $lookupKeys = [];

	/**
	 * An API key for a throwaway account that holds exactly $permissions, created once per
	 * label. Keys are direct grants, so nothing is inherited from a role.
	 *
	 * @param string[] $permissions
	 */
	private static function lookupKey(string $label, int $userId, array $permissions): string
	{
		if (!isset(self::$lookupKeys[$label]))
		{
			self::$db->exec("INSERT INTO users(id, username, password) VALUES ($userId, 'stockcoverage-$label', 'fixture')");
			$grant = self::$db->prepare("INSERT INTO user_permissions (user_id, permission_id) SELECT $userId, id FROM permission_hierarchy WHERE name = ?");
			foreach ($permissions as $permission)
			{
				$grant->execute([$permission]);
				self::assertSame(1, $grant->rowCount(), "permission $permission exists");
			}

			$key = bin2hex(random_bytes(25));
			self::$db->prepare("INSERT INTO api_keys (api_key, key_hint, user_id, expires, key_type) VALUES (?, ?, $userId, now() + interval '30 days', ?)")
				->execute([ApiKeyService::HashKey($key), substr($key, -4), ApiKeyService::API_KEY_TYPE_DEFAULT]);
			self::$lookupKeys[$label] = $key;
		}

		return self::$lookupKeys[$label];
	}

	/** Returns an API key for a user holding only MASTER_DATA_ADD and STOCK_VIEW. */
	private static function addOnlyKey(): string
	{
		return self::lookupKey('add-only', 9510, ['MASTER_DATA_ADD', 'STOCK_VIEW']);
	}

	/** Returns an API key for a user holding only STOCK_VIEW. */
	private static function viewOnlyKey(): string
	{
		return self::lookupKey('view-only', 9511, ['STOCK_VIEW']);
	}

	private const LOOKUP_PLUGIN = ['VICTUAL_STOCK_BARCODE_LOOKUP_PLUGIN' => 'CoverageBarcodeLookupPlugin'];

	/** @return array{status: int, body: string, stderr: string} */
	private static function lookupAs(string $key, string $barcode, bool $add, array $settingOverrides = []): array
	{
		return self::send('GET', '/api/stock/barcodes/external-lookup/' . $barcode . ($add ? '?add=true' : ''), self::LOOKUP_PLUGIN + $settingOverrides, null, ['VICTUAL-API-KEY' => $key]);
	}

	/** @return array<int, array<string, mixed>> quantity_unit_conversions only (never the cache__ resolved table), by id */
	private static function conversionsById(): array
	{
		$rows = [];
		foreach (self::$db->query('SELECT * FROM quantity_unit_conversions ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $row)
		{
			$rows[(int)$row['id']] = $row;
		}

		return $rows;
	}

	/**
	 * Every conversion that existed before still exists, byte for byte, and every row that
	 * is new belongs to $productId. Asserts that the comparison had a global and another
	 * product's conversion to damage in the first place.
	 *
	 * @return array<int, array<string, mixed>> the new rows by id
	 */
	private static function assertOnlyTheNewProductsConversionsAdded(array $before, int $productId): array
	{
		self::assertNotEmpty(array_filter($before, fn ($row) => $row['product_id'] === null), 'the comparison covers at least one global conversion');
		self::assertNotEmpty(array_filter($before, fn ($row) => $row['product_id'] !== null && (int)$row['product_id'] !== $productId), 'and at least one other product\'s conversion');

		$after = self::conversionsById();
		foreach ($before as $id => $row)
		{
			self::assertArrayHasKey($id, $after, "conversion $id still exists");
			self::assertSame($row, $after[$id], "conversion $id is unchanged");
		}

		$new = array_diff_key($after, $before);
		foreach ($new as $id => $row)
		{
			self::assertSame($productId, (int)$row['product_id'], "new conversion $id belongs to the created product");
		}

		return $new;
	}

	/** Returns the id of the product with the given name, or null if there is none. */
	private static function productIdByName(string $name): ?int
	{
		$statement = self::$db->prepare('SELECT id FROM products WHERE name = ?');
		$statement->execute([$name]);
		$id = $statement->fetchColumn();

		return $id === false ? null : (int)$id;
	}

	/**
	 * Returns the row counts of the products, product_barcodes and quantity_unit_conversions
	 * tables.
	 */
	private static function counts(): array
	{
		return [
			'products' => (int)self::$db->query('SELECT COUNT(*) FROM products')->fetchColumn(),
			'product_barcodes' => (int)self::$db->query('SELECT COUNT(*) FROM product_barcodes')->fetchColumn(),
			'quantity_unit_conversions' => (int)self::$db->query('SELECT COUNT(*) FROM quantity_unit_conversions')->fetchColumn(),
		];
	}

	/**
	 * A STOCK_VIEW holder can look a barcode up, but asking to add is refused with 403 naming
	 * PRODUCTS_CREATE, and no product, barcode or conversion is written.
	 */
	#[Depends('testCreatesTheSubprocessApiKey')]
	public function testALookupWithoutAddNeedsOnlyStockViewAndAddNeedsMasterDataAdd(): void
	{
		$pluginFile = self::writeUserLookupPlugin('Coverage Gate View ', 3, 2, 'null');

		try
		{
			$before = self::counts();
			$beforeConversions = self::conversionsById();

			$read = self::lookupAs(self::viewOnlyKey(), '4000417743001', false);
			self::assertSame(200, $read['status'], 'A STOCK_VIEW holder can look a barcode up: ' . $read['body']);
			self::assertSame('Coverage Gate View 4000417743001', json_decode($read['body'], true)['name']);

			$add = self::lookupAs(self::viewOnlyKey(), '4000417743001', true);
			self::assertSame(403, $add['status'], 'but cannot create from it: ' . $add['body']);
			self::assertStringContainsString('PRODUCTS_CREATE', $add['body'], 'and is told which permission it lacks');

			self::assertSame($before, self::counts(), 'no product, barcode or conversion was written');
			self::assertSame($beforeConversions, self::conversionsById());
			self::assertNull(self::productIdByName('Coverage Gate View 4000417743001'));
		}
		finally
		{
			@unlink($pluginFile);
		}
	}

	/**
	 * An account with MASTER_DATA_ADD and STOCK_VIEW can create the product and its barcode from a
	 * lookup, while MASTER_DATA_ADD without STOCK_VIEW is refused with 403.
	 */
	#[Depends('testCreatesTheSubprocessApiKey')]
	public function testAnAddOnlyAccountCanCreateTheProductAndItsBarcodeFromALookup(): void
	{
		$pluginFile = self::writeUserLookupPlugin('Coverage Gate Add ', 2, 2, 'null');

		try
		{
			$response = self::lookupAs(self::addOnlyKey(), '4000417743002', true);
			self::assertSame(200, $response['status'], 'MASTER_DATA_ADD with STOCK_VIEW is enough: ' . $response['body']);

			$productId = self::productIdByName('Coverage Gate Add 4000417743002');
			self::assertNotNull($productId, 'the product exists');
			self::assertSame($productId, (int)json_decode($response['body'], true)['id']);

			$barcode = self::$db->prepare('SELECT COUNT(*) FROM product_barcodes WHERE product_id = ? AND barcode = ?');
			$barcode->execute([$productId, '4000417743002']);
			self::assertSame(1, (int)$barcode->fetchColumn(), 'with its barcode');

			$noView = self::lookupAs(self::lookupKey('add-no-view', 9512, ['MASTER_DATA_ADD']), '4000417743002', false);
			self::assertSame(403, $noView['status'], 'PRODUCTS_READ is required first: ' . $noView['body']);
			self::assertStringContainsString('PRODUCTS_READ', $noView['body']);
		}
		finally
		{
			@unlink($pluginFile);
		}
	}

	/**
	 * Decision 2: a purchase unit that differs from the stock unit writes the plugin's
	 * factor onto the purchase->stock conversion the products trigger created for the new
	 * product, and touches no other product's or global conversion.
	 */
	#[Depends('testCreatesTheSubprocessApiKey')]
	public function testTheTriggerCreatedConversionIsUpdatedInPlaceAndNothingElseChanges(): void
	{
		$pluginFile = self::writeUserLookupPlugin('Coverage Conv Inplace ', 3, 2, 'null', '4');

		// Logs every insert and delete on quantity_unit_conversions, so "updated in place"
		// is shown by the id the trigger gave the row and by the absence of any delete,
		// not inferred from the final table alone.
		self::MigratorPdo()->exec(
			'CREATE TABLE coverage_conversion_log (op text, id integer, product_id integer, from_qu_id integer, to_qu_id integer);'
			. 'CREATE FUNCTION coverage_log_conversion() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN '
			. "IF TG_OP = 'DELETE' THEN INSERT INTO coverage_conversion_log VALUES ('DELETE', OLD.id, OLD.product_id, OLD.from_qu_id, OLD.to_qu_id); RETURN OLD; END IF; "
			. "INSERT INTO coverage_conversion_log VALUES ('INSERT', NEW.id, NEW.product_id, NEW.from_qu_id, NEW.to_qu_id); RETURN NEW; END $$;"
			. 'CREATE TRIGGER coverage_log_conversion AFTER INSERT OR DELETE ON quantity_unit_conversions FOR EACH ROW EXECUTE FUNCTION coverage_log_conversion()'
		);

		try
		{
			self::ensureGlobalAndOtherProductConversions('742a');
			$before = self::conversionsById();

			$response = self::lookupAs(self::addOnlyKey(), '4000417743003', true);
			self::assertSame(200, $response['status'], $response['body']);
			$productId = self::productIdByName('Coverage Conv Inplace 4000417743003');
			self::assertNotNull($productId);

			$log = self::$db->prepare('SELECT op, id, from_qu_id, to_qu_id FROM coverage_conversion_log WHERE product_id = ? ORDER BY id');
			$log->execute([$productId]);
			$log = $log->fetchAll(PDO::FETCH_ASSOC);
			self::assertSame([], array_filter($log, fn ($entry) => $entry['op'] === 'DELETE'), 'no conversion of the new product was ever deleted');
			$triggerInserted = array_values(array_filter($log, fn ($entry) => (int)$entry['from_qu_id'] === 3 && (int)$entry['to_qu_id'] === 2));
			self::assertCount(1, $triggerInserted, 'the products trigger inserted the purchase->stock row exactly once');
			$keptId = self::$db->prepare('SELECT id FROM quantity_unit_conversions WHERE product_id = ? AND from_qu_id = 3 AND to_qu_id = 2');
			$keptId->execute([$productId]);
			self::assertSame((int)$triggerInserted[0]['id'], (int)$keptId->fetchColumn(), 'and that same row, with that id, carries the plugin factor');

			$new = self::assertOnlyTheNewProductsConversionsAdded($before, $productId);
			self::assertCount(2, $new, 'exactly the purchase->stock row and its inverse appear');

			$forward = array_values(array_filter($new, fn ($row) => (int)$row['from_qu_id'] === 3 && (int)$row['to_qu_id'] === 2));
			$inverse = array_values(array_filter($new, fn ($row) => (int)$row['from_qu_id'] === 2 && (int)$row['to_qu_id'] === 3));
			self::assertCount(1, $forward, 'one purchase->stock row, not the trigger default plus a second');
			self::assertEqualsWithDelta(4.0, (float)$forward[0]['factor'], 1e-9, 'at the plugin factor');
			self::assertCount(1, $inverse);
			self::assertEqualsWithDelta(0.25, (float)$inverse[0]['factor'], 1e-9, 'with the trigger-maintained inverse at 1/factor');
		}
		finally
		{
			@unlink($pluginFile);
			self::MigratorPdo()->exec('DROP TRIGGER coverage_log_conversion ON quantity_unit_conversions; DROP FUNCTION coverage_log_conversion(); DROP TABLE coverage_conversion_log');
		}
	}

	/**
	 * When a global conversion already covers the purchase and stock units, adding a looked-up
	 * product
	 * creates one product-specific row at the plugin's factor and leaves the global conversion and
	 * other products' conversions unchanged.
	 */
	#[Depends('testCreatesTheSubprocessApiKey')]
	public function testAGlobalConversionCoveringThePairGetsOneProductSpecificRowAndStaysUnchanged(): void
	{
		$from = self::insertRow('quantity_units', ['name' => 'Cov742 B From', 'name_plural' => 'Cov742 B Froms']);
		$to = self::insertRow('quantity_units', ['name' => 'Cov742 B To', 'name_plural' => 'Cov742 B Tos']);
		self::$db->prepare('INSERT INTO quantity_unit_conversions (from_qu_id, to_qu_id, factor, product_id) VALUES (?, ?, 2, NULL)')->execute([$from, $to]);
		$pluginFile = self::writeUserLookupPlugin('Coverage Conv Global ', $from, $to, 'null', '9');

		try
		{
			self::ensureGlobalAndOtherProductConversions('742b');
			$before = self::conversionsById();

			$response = self::lookupAs(self::addOnlyKey(), '4000417743004', true);
			self::assertSame(200, $response['status'], $response['body']);
			$productId = self::productIdByName('Coverage Conv Global 4000417743004');
			self::assertNotNull($productId);

			$new = self::assertOnlyTheNewProductsConversionsAdded($before, $productId);
			$forward = array_values(array_filter($new, fn ($row) => (int)$row['from_qu_id'] === $from && (int)$row['to_qu_id'] === $to));
			self::assertCount(1, $forward, 'one product-specific row for the pair');
			self::assertEqualsWithDelta(9.0, (float)$forward[0]['factor'], 1e-9);

			$global = self::$db->prepare('SELECT factor FROM quantity_unit_conversions WHERE product_id IS NULL AND from_qu_id = ? AND to_qu_id = ?');
			$global->execute([$from, $to]);
			self::assertEqualsWithDelta(2.0, (float)$global->fetchColumn(), 1e-9, 'and the global conversion keeps its factor');
		}
		finally
		{
			@unlink($pluginFile);
		}
	}

	/**
	 * A looked-up product with distinct consume and price units gets conversions to the stock unit
	 * at
	 * factor 1 for those two, while the purchase conversion carries the plugin factor.
	 */
	#[Depends('testCreatesTheSubprocessApiKey')]
	public function testConsumeAndPriceConversionsOfTheNewProductStayAtFactorOne(): void
	{
		$consume = self::insertRow('quantity_units', ['name' => 'Cov742 C Consume', 'name_plural' => 'Cov742 C Consumes']);
		$price = self::insertRow('quantity_units', ['name' => 'Cov742 C Price', 'name_plural' => 'Cov742 C Prices']);
		$pluginFile = self::writeUserLookupPlugin('Coverage Conv Consume ', 3, 2, 'null', '5', "'qu_id_consume' => {$consume}, 'qu_id_price' => {$price},");

		try
		{
			self::ensureGlobalAndOtherProductConversions('742c');
			$before = self::conversionsById();

			$response = self::lookupAs(self::addOnlyKey(), '4000417743005', true);
			self::assertSame(200, $response['status'], $response['body']);
			$productId = self::productIdByName('Coverage Conv Consume 4000417743005');
			self::assertNotNull($productId);

			$new = self::assertOnlyTheNewProductsConversionsAdded($before, $productId);
			$byPair = [];
			foreach ($new as $row)
			{
				$byPair[$row['from_qu_id'] . '>' . $row['to_qu_id']] = (float)$row['factor'];
			}

			self::assertEqualsWithDelta(5.0, $byPair['3>2'], 1e-9, 'purchase->stock carries the plugin factor');
			self::assertEqualsWithDelta(1.0, $byPair[$consume . '>2'], 1e-9, 'consume->stock stays 1');
			self::assertEqualsWithDelta(1.0, $byPair[$price . '>2'], 1e-9, 'price->stock stays 1');
		}
		finally
		{
			@unlink($pluginFile);
		}
	}

	/** A holder of MASTER_DATA_ADD can create through the lookup but cannot later change what it created. */
	#[Depends('testCreatesTheSubprocessApiKey')]
	public function testAnAddOnlyAccountCannotLaterEditOrCreateConversionsDirectly(): void
	{
		$pluginFile = self::writeUserLookupPlugin('Coverage Conv Edit ', 3, 2, 'null', '3');

		try
		{
			$response = self::lookupAs(self::addOnlyKey(), '4000417743006', true);
			self::assertSame(200, $response['status'], $response['body']);
			$productId = self::productIdByName('Coverage Conv Edit 4000417743006');

			$row = self::$db->prepare('SELECT id FROM quantity_unit_conversions WHERE product_id = ? AND from_qu_id = 3 AND to_qu_id = 2');
			$row->execute([$productId]);
			$conversionId = (int)$row->fetchColumn();
			$before = self::conversionsById();

			$key = ['VICTUAL-API-KEY' => self::addOnlyKey()];
			$put = self::send('PUT', '/api/objects/quantity_unit_conversions/' . $conversionId, [], ['factor' => 99], $key);
			self::assertSame(403, $put['status'], 'editing the conversion needs MASTER_DATA_EDIT: ' . $put['body']);

			$post = self::send('POST', '/api/objects/quantity_unit_conversions', [], ['from_qu_id' => 2, 'to_qu_id' => 3, 'factor' => 7, 'product_id' => $productId], $key);
			self::assertSame(403, $post['status'], 'so does creating one: ' . $post['body']);

			self::assertSame($before, self::conversionsById(), 'and the table is exactly as it was');
		}
		finally
		{
			@unlink($pluginFile);
		}
	}

	/** Issue #842's refusals hold for the narrower credential too: nothing is written. */
	#[DataProvider('nonFiniteOrUnusableLookupFactorProvider')]
	#[Depends('testCreatesTheSubprocessApiKey')]
	public function testAnAddOnlyAccountAddingWithAnUnusableFactorIsRefusedAndWritesNothing(string $factorExpression, string $barcode): void
	{
		$pluginFile = self::writeUserLookupPlugin('Coverage Add Only Bad Factor ', 3, 2, 'null', $factorExpression);

		try
		{
			self::ensureGlobalAndOtherProductConversions('742d' . $barcode);
			$before = self::counts();
			$beforeConversions = self::conversionsById();

			$response = self::lookupAs(self::addOnlyKey(), $barcode, true);
			self::assertSame(400, $response['status'], $response['body']);
			self::assertStringContainsString('Provided __qu_factor_purchase_to_stock must be a finite number greater than zero', $response['body']);

			self::assertSame($before, self::counts(), 'no product, barcode or conversion row was written');
			self::assertSame($beforeConversions, self::conversionsById());
			self::assertNull(self::productIdByName('Coverage Add Only Bad Factor ' . $barcode));
		}
		finally
		{
			@unlink($pluginFile);
		}
	}

	/** A failure of the conversion write itself rolls the product and its barcode back. */
	#[Depends('testCreatesTheSubprocessApiKey')]
	public function testAFailedConversionWriteLeavesNoProductAndNoBarcode(): void
	{
		self::MigratorPdo()->exec(
			'CREATE FUNCTION coverage_fail_conversion_write() RETURNS trigger LANGUAGE plpgsql AS $$ '
			. "BEGIN IF NEW.product_id IS NOT NULL AND ABS(NEW.factor - 7.77) < 0.000001 THEN RAISE EXCEPTION 'injected'; END IF; RETURN NEW; END $$;"
			. 'CREATE TRIGGER coverage_fail_conversion_write BEFORE INSERT OR UPDATE ON quantity_unit_conversions '
			. 'FOR EACH ROW EXECUTE FUNCTION coverage_fail_conversion_write()'
		);
		$pluginFile = self::writeUserLookupPlugin('Coverage Conv Rollback ', 3, 2, 'null', '7.77');

		try
		{
			$before = self::counts();
			$beforeConversions = self::conversionsById();

			$response = self::lookupAs(self::addOnlyKey(), '4000417743007', true);
			self::assertSame(400, $response['status'], 'the injected failure refuses the add: ' . $response['body']);

			self::assertSame($before, self::counts(), 'no product, barcode or conversion survives');
			self::assertSame($beforeConversions, self::conversionsById());
			self::assertNull(self::productIdByName('Coverage Conv Rollback 4000417743007'));
		}
		finally
		{
			@unlink($pluginFile);
			self::MigratorPdo()->exec('DROP TRIGGER coverage_fail_conversion_write ON quantity_unit_conversions; DROP FUNCTION coverage_fail_conversion_write()');
		}
	}

	/** @return array<string, array{0: string, 1: string}> */
	public static function pictureCallerAndBackendProvider(): array
	{
		$cases = [];
		foreach (['filesystem', 'database'] as $backend)
		{
			foreach (['admin', 'add-only', 'edit-only'] as $caller)
			{
				$cases["$caller on $backend storage"] = [$backend, $caller];
			}
		}

		return $cases;
	}

	private const PICTURE_GIF = 'data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7';

	/**
	 * Returns the stored product picture's bytes by name from the files table or the storage
	 * directory, depending on the backend, or null if it is absent.
	 */
	private static function pictureBytes(string $backend, string $name): ?string
	{
		if ($backend === 'database')
		{
			$statement = self::$db->prepare("SELECT content FROM files WHERE file_group = 'productpictures' AND name = ?");
			$statement->execute([$name]);
			$statement->bindColumn(1, $content, PDO::PARAM_LOB);

			if ($statement->fetch(PDO::FETCH_BOUND) === false)
			{
				return null;
			}

			return is_resource($content) ? stream_get_contents($content) : (string)$content;
		}

		$path = getenv('VICTUAL_DATAPATH') . '/storage/productpictures/' . $name;

		return is_file($path) ? file_get_contents($path) : null;
	}

	/**
	 * Stores the bytes as a product picture of that name in the files table or the storage
	 * directory,
	 * depending on the backend.
	 */
	private static function putPicture(string $backend, string $name, string $bytes): void
	{
		if ($backend === 'database')
		{
			$statement = self::$db->prepare("INSERT INTO files (file_group, name, mime_type, size_bytes, is_derivative, content) VALUES ('productpictures', ?, 'image/gif', ?, 0, ?)");
			$statement->bindValue(1, $name);
			$statement->bindValue(2, strlen($bytes), PDO::PARAM_INT);
			$statement->bindValue(3, $bytes, PDO::PARAM_LOB);
			$statement->execute();

			return;
		}

		$directory = getenv('VICTUAL_DATAPATH') . '/storage/productpictures';
		@mkdir($directory, 0777, true);
		file_put_contents($directory . '/' . $name, $bytes);
	}

	/**
	 * Deletes the product picture of that name from the files table or the storage directory,
	 * depending on the backend.
	 */
	private static function removePicture(string $backend, string $name): void
	{
		if ($backend === 'database')
		{
			self::$db->prepare("DELETE FROM files WHERE file_group = 'productpictures' AND name = ?")->execute([$name]);

			return;
		}

		@unlink(getenv('VICTUAL_DATAPATH') . '/storage/productpictures/' . $name);
	}

	/**
	 * The fetched picture is stored only when no file of that name exists, for every caller:
	 * an add=true caller can no longer replace another product's picture by naming a barcode
	 * that collides with it.
	 */
	#[DataProvider('pictureCallerAndBackendProvider')]
	#[Depends('testCreatesTheSubprocessApiKey')]
	public function testTheLookupPictureIsCreatedNeverOverwritten(string $backend, string $caller): void
	{
		$key = match ($caller)
		{
			'admin' => self::$apiKey,
			'add-only' => self::addOnlyKey(),
			'edit-only' => self::lookupKey('edit-only', 9513, ['MASTER_DATA_EDIT', 'STOCK_VIEW']),
		};
		$overrides = ['VICTUAL_FILE_STORAGE' => $backend];
		$suffix = ($backend === 'database' ? '1' : '0') . ['admin' => '1', 'add-only' => '0', 'edit-only' => '2'][$caller];
		$freshBarcode = '40004177440' . $suffix;
		$takenBarcode = '40004177441' . $suffix;
		$pluginFile = self::writeUserLookupPlugin('Coverage Picture Create ', 2, 2, "'" . self::PICTURE_GIF . "'");

		try
		{
			self::removePicture($backend, $freshBarcode . '.gif');
			$fresh = self::lookupAs($key, $freshBarcode, true, $overrides);
			self::assertSame(200, $fresh['status'], $fresh['body']);
			$freshProduct = self::$db->prepare('SELECT picture_file_name FROM products WHERE id = ?');
			$freshProduct->execute([json_decode($fresh['body'], true)['id']]);
			self::assertSame($freshBarcode . '.gif', $freshProduct->fetchColumn(), 'a new name gets the fetched picture');
			self::assertSame('GIF8', substr((string)self::pictureBytes($backend, $freshBarcode . '.gif'), 0, 4));

			self::putPicture($backend, $takenBarcode . '.gif', 'sentinel picture bytes');
			$taken = self::lookupAs($key, $takenBarcode, true, $overrides);
			self::assertSame(200, $taken['status'], 'a taken picture name does not fail the add: ' . $taken['body']);
			$takenProduct = self::$db->prepare('SELECT picture_file_name FROM products WHERE id = ?');
			$takenProduct->execute([json_decode($taken['body'], true)['id']]);
			self::assertNull($takenProduct->fetchColumn(), 'the product is created without a picture');
			self::assertSame('sentinel picture bytes', self::pictureBytes($backend, $takenBarcode . '.gif'), 'and the existing file is untouched');
		}
		finally
		{
			@unlink($pluginFile);
			self::removePicture($backend, $freshBarcode . '.gif');
			self::removePicture($backend, $takenBarcode . '.gif');
		}
	}

	/**
	 * Create succeeded but recording the name on the product failed: the file is this call's
	 * own, so it is removed rather than left to block the next add of the same barcode.
	 */
	#[DataProvider('backendProvider')]
	#[Depends('testCreatesTheSubprocessApiKey')]
	public function testAFailedPictureNameUpdateRemovesTheFileThisCallCreated(string $backend): void
	{
		$barcode = $backend === 'database' ? '4000417745011' : '4000417745001';
		self::MigratorPdo()->exec(
			'CREATE FUNCTION coverage_fail_picture_update() RETURNS trigger LANGUAGE plpgsql AS $$ '
			. "BEGIN IF NEW.picture_file_name IS NOT NULL AND NEW.name LIKE 'Coverage Update Fail %' THEN RAISE EXCEPTION 'injected'; END IF; RETURN NEW; END \$\$;"
			. 'CREATE TRIGGER coverage_fail_picture_update BEFORE UPDATE ON products FOR EACH ROW EXECUTE FUNCTION coverage_fail_picture_update()'
		);
		$overrides = ['VICTUAL_FILE_STORAGE' => $backend];
		$pluginFile = self::writeUserLookupPlugin('Coverage Update Fail ', 2, 2, "'" . self::PICTURE_GIF . "'");

		try
		{
			self::removePicture($backend, $barcode . '.gif');
			$first = self::lookupAs(self::addOnlyKey(), $barcode, true, $overrides);
			self::assertSame(200, $first['status'], 'the committed add still answers 200: ' . $first['body']);
			$picture = self::$db->prepare('SELECT picture_file_name FROM products WHERE id = ?');
			$picture->execute([json_decode($first['body'], true)['id']]);
			self::assertNull($picture->fetchColumn(), 'the product has no picture');
			self::assertNull(self::pictureBytes($backend, $barcode . '.gif'), 'and the file this call created is not left behind');

			// The first product is renamed away and releases the barcode, as a user fixing it up
			// would; the file name must be free again for the next add.
			self::$db->prepare('DELETE FROM product_barcodes WHERE barcode = ?')->execute([$barcode]);
			@unlink($pluginFile);
			$pluginFile = self::writeUserLookupPlugin('Coverage Update Retry ', 2, 2, "'" . self::PICTURE_GIF . "'");
			$second = self::lookupAs(self::addOnlyKey(), $barcode, true, $overrides);
			self::assertSame(200, $second['status'], $second['body']);
			$picture->execute([json_decode($second['body'], true)['id']]);
			self::assertSame($barcode . '.gif', $picture->fetchColumn(), 'so a later add of the same barcode gets its picture');
		}
		finally
		{
			@unlink($pluginFile);
			self::MigratorPdo()->exec('DROP TRIGGER coverage_fail_picture_update ON products; DROP FUNCTION coverage_fail_picture_update()');
			self::removePicture($backend, $barcode . '.gif');
		}
	}

	/** @return array<string, array{0: string}> */
	public static function backendProvider(): array
	{
		return ['filesystem storage' => ['filesystem'], 'database storage' => ['database']];
	}

	/** A plugin cannot name the picture: only the lookup itself sets picture_file_name. */
	#[Depends('testCreatesTheSubprocessApiKey')]
	public function testAPluginCannotSetThePictureFileName(): void
	{
		$planted = "'picture_file_name' => 'planted.gif',";
		$pluginFile = self::writeUserLookupPlugin('Coverage Planted Picture ', 2, 2, "'" . self::PICTURE_GIF . "'", '6', $planted);

		try
		{
			self::putPicture('filesystem', '4000417745002.gif', 'sentinel picture bytes');
			$taken = self::lookupAs(self::addOnlyKey(), '4000417745002', true);
			self::assertSame(200, $taken['status'], $taken['body']);

			$noImage = self::writeUserLookupPlugin('Coverage Planted Picture ', 2, 2, 'null', '6', $planted);
			$none = self::lookupAs(self::addOnlyKey(), '4000417745003', true);
			self::assertSame(200, $none['status'], $none['body']);

			$picture = self::$db->prepare('SELECT picture_file_name FROM products WHERE id = ?');
			foreach ([$taken, $none] as $response)
			{
				$picture->execute([json_decode($response['body'], true)['id']]);
				self::assertNull($picture->fetchColumn(), 'the name the plugin proposed is not stored on the product');
			}

			self::assertSame('sentinel picture bytes', self::pictureBytes('filesystem', '4000417745002.gif'), 'and the taken file is untouched');
		}
		finally
		{
			@unlink($pluginFile);
			self::removePicture('filesystem', '4000417745002.gif');
		}
	}

	// ------------------------------------------------------------------------------
	// Issue #459 (sweep finding S14, docs/security-sweep.md): the picture extension
	// allow-list and the outbound host policy, exercised end to end through the real
	// StockApiController route and StockService::ExternalBarcodeLookup(), with
	// tests/Pgsql/barcodelookup-picture-subprocess-helper.php substituting GuzzleHttp\Client
	// so that a "permitted" case proves itself without a real network call, and a "refused"
	// case proves the refusal by recording that request() was never invoked at all - the
	// distinguishing fact a connection failure alone could not establish.
	// ------------------------------------------------------------------------------

	/**
	 * An SVG payload is the shape a stored-XSS attempt would take (an SVG can carry a
	 * <script>), which is exactly why it is not on the allow-list. The URL's own path names
	 * the extension, so the fix skips the fetch entirely rather than downloading a file it
	 * is going to discard - asserted here by request_made being false even though the host
	 * itself (a public literal address) would otherwise be allowed.
	 */
	#[Depends('testCreatesTheSubprocessApiKey')]
	public function testADisallowedExtensionNamedInTheUrlSkipsTheFetchAndLeavesNoPicture(): void
	{
		$pluginFile = self::writeUserLookupPlugin('Coverage Bad Extension ', 2, 2, "'https://93.184.216.34/payload.svg'");

		try
		{
			$response = self::sendWithPictureFetchStandIn('GET', '/api/stock/barcodes/external-lookup/4000417025071?add=true', ['VICTUAL_STOCK_BARCODE_LOOKUP_PLUGIN' => 'CoverageBarcodeLookupPlugin']);
			self::assertSame(200, $response['status'], 'the product is still created: ' . $response['body']);
			self::assertFalse($response['request_made'], 'an extension outside the allow-list is refused before any fetch is attempted');

			$data = json_decode($response['body'], true);
			$created = self::$db->prepare('SELECT id, picture_file_name FROM products WHERE id = ?');
			$created->execute([$data['id']]);
			$row = $created->fetch(\PDO::FETCH_ASSOC);
			self::assertNotFalse($row, 'the product itself is still created');
			self::assertNull($row['picture_file_name'], 'but without a picture');
			self::assertFileDoesNotExist(getenv('VICTUAL_DATAPATH') . '/storage/productpictures/4000417025071.svg', 'nothing was ever written to disk under the disallowed extension');
		}
		finally
		{
			@unlink($pluginFile);
		}
	}

	/**
	 * A payload with no extension in its path and a disallowed Content-Type still has to be
	 * fetched to learn that - the allow-list check happens after the response, but before
	 * anything is stored.
	 */
	#[Depends('testCreatesTheSubprocessApiKey')]
	public function testADisallowedContentTypeFallbackLeavesNoPicture(): void
	{
		$pluginFile = self::writeUserLookupPlugin('Coverage Bad Content Type ', 2, 2, "'https://93.184.216.34/payload'");

		try
		{
			$response = self::sendWithPictureFetchStandIn(
				'GET',
				'/api/stock/barcodes/external-lookup/4000417025088?add=true',
				['VICTUAL_STOCK_BARCODE_LOOKUP_PLUGIN' => 'CoverageBarcodeLookupPlugin'],
				['status' => 200, 'headers' => ['Content-Type' => ['text/html']], 'body_base64' => base64_encode('<html>not an image</html>')]
			);
			self::assertSame(200, $response['status'], 'the product is still created: ' . $response['body']);
			self::assertTrue($response['request_made'], 'the path names no extension, so the fetch has to happen to read Content-Type');

			$data = json_decode($response['body'], true);
			$created = self::$db->prepare('SELECT id, picture_file_name FROM products WHERE id = ?');
			$created->execute([$data['id']]);
			$row = $created->fetch(\PDO::FETCH_ASSOC);
			self::assertNotFalse($row, 'the product itself is still created');
			self::assertNull($row['picture_file_name'], 'but without a picture: text/html is not on the image allow-list');
		}
		finally
		{
			@unlink($pluginFile);
		}
	}

	/**
	 * The SSRF half of S14. A loopback __image_url is refused before any request is made -
	 * request_made stays false, which is the only way to tell "refused" apart from "the
	 * request happened and merely failed", since both would otherwise leave the product
	 * without a picture.
	 */
	#[Depends('testCreatesTheSubprocessApiKey')]
	public function testALoopbackImageUrlIsRefusedWithNoOutboundRequestAndNoPicture(): void
	{
		$pluginFile = self::writeUserLookupPlugin('Coverage Loopback ', 2, 2, "'http://127.0.0.1:9/x.jpg'");

		try
		{
			$response = self::sendWithPictureFetchStandIn('GET', '/api/stock/barcodes/external-lookup/4000417025095?add=true', ['VICTUAL_STOCK_BARCODE_LOOKUP_PLUGIN' => 'CoverageBarcodeLookupPlugin']);
			self::assertSame(200, $response['status'], 'the product is still created: ' . $response['body']);
			self::assertFalse($response['request_made'], 'a loopback host is refused before GuzzleHttp\\Client::request() is ever called');

			$data = json_decode($response['body'], true);
			$created = self::$db->prepare('SELECT id, picture_file_name FROM products WHERE id = ?');
			$created->execute([$data['id']]);
			$row = $created->fetch(\PDO::FETCH_ASSOC);
			self::assertNotFalse($row, 'the product itself is still created');
			self::assertNull($row['picture_file_name'], 'but without a picture');
		}
		finally
		{
			@unlink($pluginFile);
		}
	}

	/**
	 * The private-address twin of the loopback case, using a different RFC 1918 range so the
	 * two are not testing the same CIDR check twice.
	 */
	#[Depends('testCreatesTheSubprocessApiKey')]
	public function testAPrivateAddressImageUrlIsRefusedWithNoOutboundRequestAndNoPicture(): void
	{
		$pluginFile = self::writeUserLookupPlugin('Coverage Private Address ', 2, 2, "'http://192.168.1.1/x.jpg'");

		try
		{
			$response = self::sendWithPictureFetchStandIn('GET', '/api/stock/barcodes/external-lookup/4000417025101?add=true', ['VICTUAL_STOCK_BARCODE_LOOKUP_PLUGIN' => 'CoverageBarcodeLookupPlugin']);
			self::assertSame(200, $response['status'], 'the product is still created: ' . $response['body']);
			self::assertFalse($response['request_made'], 'a private-range host is refused before any request is made');

			$data = json_decode($response['body'], true);
			$created = self::$db->prepare('SELECT id, picture_file_name FROM products WHERE id = ?');
			$created->execute([$data['id']]);
			$row = $created->fetch(\PDO::FETCH_ASSOC);
			self::assertNotFalse($row, 'the product itself is still created');
			self::assertNull($row['picture_file_name'], 'but without a picture');
		}
		finally
		{
			@unlink($pluginFile);
		}
	}

	/**
	 * The happy path with the fix in place: a permitted host and a permitted extension still
	 * produce a stored picture. GuzzleHttp\Client is substituted so this proves itself
	 * without a real network call, and the request options prove the request would have been
	 * pinned to the validated address (CURLOPT_RESOLVE), would not have followed a redirect,
	 * and would not have honoured an HTTP_PROXY/HTTPS_PROXY environment variable - Guzzle's
	 * curl handler picks one of those up by default, which would let the proxy resolve the
	 * host instead of the pinned address, making CURLOPT_RESOLVE worthless.
	 */
	#[Depends('testCreatesTheSubprocessApiKey')]
	public function testAPermittedHostAndExtensionAreStillFetchedAndStored(): void
	{
		$pluginFile = self::writeUserLookupPlugin('Coverage Permitted Fetch ', 2, 2, "'https://93.184.216.34/products/x.png'");

		// A minimal, valid one pixel PNG.
		$pngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');

		try
		{
			$response = self::sendWithPictureFetchStandIn(
				'GET',
				'/api/stock/barcodes/external-lookup/4000417025118?add=true',
				['VICTUAL_STOCK_BARCODE_LOOKUP_PLUGIN' => 'CoverageBarcodeLookupPlugin'],
				['status' => 200, 'headers' => ['Content-Type' => ['image/png']], 'body_base64' => base64_encode($pngBytes)]
			);
			self::assertSame(200, $response['status'], 'lookup and add succeeded: ' . $response['body']);
			self::assertTrue($response['request_made'], 'a permitted host and extension are actually fetched');
			self::assertSame('GET https://93.184.216.34/products/x.png', $response['request_uri']);
			self::assertFalse($response['request_options']['allow_redirects'], 'the fetch must not follow a redirect');
			self::assertSame('', $response['request_options']['proxy'], 'an explicit empty proxy overrides any HTTP_PROXY/HTTPS_PROXY in the environment');
			// Issue #460: the picture download no longer builds its own Guzzle client - it
			// calls $plugin->Fetch(), the same seam OpenFoodFactsBarcodeLookupPlugin::ExecuteLookup()
			// goes through (see BarcodeLookupTest::testOpenFoodFactsRequestGoesThroughTheSharedFetchSeam
			// for that caller's half of this proof). A timeout is Fetch()'s own addition -
			// nothing set one here before issue #460 - so its presence is evidence of the
			// seam, not just of this call's own options.
			// (float) restores the int/float distinction JSON round-tripping a whole-number
			// timeout (10.0) through the subprocess helper loses.
			self::assertSame(10.0, (float)$response['request_options']['timeout'], 'Fetch() sets a timeout for every request it makes');

			$resolveOptions = $response['request_options']['curl'][CURLOPT_RESOLVE] ?? [];
			self::assertNotEmpty($resolveOptions, 'the request is pinned to the address the host policy validated (DNS-rebinding guard)');
			self::assertStringContainsString('93.184.216.34:443:93.184.216.34', $resolveOptions[0], 'the pinned entry names the exact validated address');

			$data = json_decode($response['body'], true);
			$created = self::$db->prepare('SELECT id, picture_file_name FROM products WHERE id = ?');
			$created->execute([$data['id']]);
			$row = $created->fetch(\PDO::FETCH_ASSOC);
			self::assertNotFalse($row, 'the product itself is created');
			self::assertSame('4000417025118.png', $row['picture_file_name'], 'and the picture is stored under the barcode with the allowed extension');

			$picture = getenv('VICTUAL_DATAPATH') . '/storage/productpictures/4000417025118.png';
			self::assertFileExists($picture);
			self::assertSame($pngBytes, file_get_contents($picture), 'the exact bytes the (substituted) fetch returned were written');
		}
		finally
		{
			@unlink($pluginFile);
			@unlink(getenv('VICTUAL_DATAPATH') . '/storage/productpictures/4000417025118.png');
		}
	}

	/**
	 * A public IPv6 literal is fetched without a CURLOPT_RESOLVE entry. No DNS lookup
	 * happens for a literal, so there is nothing to pin, and the host:port:address form
	 * cannot express an IPv6 host, so the entry used to make the download fail.
	 */
	#[Depends('testCreatesTheSubprocessApiKey')]
	public function testAPublicIpv6LiteralIsFetchedWithoutAResolvePin(): void
	{
		$pluginFile = self::writeUserLookupPlugin('Coverage Ipv6 Fetch ', 2, 2, "'https://[2001:4860:4860::8888]/products/x.png'");
		$pngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');

		try
		{
			$response = self::sendWithPictureFetchStandIn(
				'GET',
				'/api/stock/barcodes/external-lookup/4000417025132?add=true',
				['VICTUAL_STOCK_BARCODE_LOOKUP_PLUGIN' => 'CoverageBarcodeLookupPlugin'],
				['status' => 200, 'headers' => ['Content-Type' => ['image/png']], 'body_base64' => base64_encode($pngBytes)]
			);
			self::assertSame(200, $response['status'], 'lookup and add succeeded: ' . $response['body']);
			self::assertTrue($response['request_made'], 'a public IPv6 literal is fetched');
			self::assertArrayNotHasKey(CURLOPT_RESOLVE, $response['request_options']['curl'] ?? [], 'no resolve entry is built for an IPv6 literal');
			self::assertFalse($response['request_options']['allow_redirects']);
			self::assertSame('', $response['request_options']['proxy']);

			$data = json_decode($response['body'], true);
			$created = self::$db->prepare('SELECT picture_file_name FROM products WHERE id = ?');
			$created->execute([$data['id']]);
			self::assertSame('4000417025132.png', $created->fetchColumn(), 'the picture is stored');
		}
		finally
		{
			@unlink($pluginFile);
			@unlink(getenv('VICTUAL_DATAPATH') . '/storage/productpictures/4000417025132.png');
		}
	}

	/**
	 * A redirect is not an HTTP error to Guzzle, and allow_redirects is off, so a 3xx comes
	 * back as an ordinary response. Before the status check, a URL whose path ends .jpg had
	 * $fileExtension already decided as "jpg" from the path alone, so the redirect page's own
	 * body - here an HTML error page, exactly the shape a stored-XSS attempt could take -
	 * would have been written out as the picture. A 2xx status is now required before the
	 * body is used at all.
	 */
	#[Depends('testCreatesTheSubprocessApiKey')]
	public function testARedirectResponseForAnImageExtensionUrlLeavesNoPicture(): void
	{
		$pluginFile = self::writeUserLookupPlugin('Coverage Redirect ', 2, 2, "'https://93.184.216.34/products/x.jpg'");

		try
		{
			$response = self::sendWithPictureFetchStandIn(
				'GET',
				'/api/stock/barcodes/external-lookup/4000417025125?add=true',
				['VICTUAL_STOCK_BARCODE_LOOKUP_PLUGIN' => 'CoverageBarcodeLookupPlugin'],
				['status' => 302, 'headers' => ['Location' => ['https://attacker.example/x.jpg']], 'body_base64' => base64_encode('<html>redirecting...</html>')]
			);
			self::assertSame(200, $response['status'], 'the product is still created: ' . $response['body']);
			self::assertTrue($response['request_made'], 'the URL names a permitted extension and host, so the fetch happens');

			$data = json_decode($response['body'], true);
			$created = self::$db->prepare('SELECT id, picture_file_name FROM products WHERE id = ?');
			$created->execute([$data['id']]);
			$row = $created->fetch(\PDO::FETCH_ASSOC);
			self::assertNotFalse($row, 'the product itself is still created');
			self::assertNull($row['picture_file_name'], 'but without a picture: a 302 is not a 2xx, whatever extension the URL implied');
			self::assertFileDoesNotExist(getenv('VICTUAL_DATAPATH') . '/storage/productpictures/4000417025125.jpg', 'the redirect page body was never written out as the picture');
		}
		finally
		{
			@unlink($pluginFile);
		}
	}

	/**
	 * A __barcode outside issue #459's [0-9A-Za-z_-] allow-list is refused before any of the
	 * add logic runs at all - the same route, driven with a barcode a scanner would never
	 * actually produce.
	 */
	#[Depends('testCreatesTheSubprocessApiKey')]
	public function testADisallowedBarcodeCharacterIsRefused(): void
	{
		$pluginFile = self::writeUserLookupPlugin('Coverage Bad Barcode ', 2, 2, "''");

		try
		{
			$response = self::send('GET', '/api/stock/barcodes/external-lookup/' . rawurlencode('bad barcode') . '?add=true', ['VICTUAL_STOCK_BARCODE_LOOKUP_PLUGIN' => 'CoverageBarcodeLookupPlugin']);
			self::assertSame(400, $response['status'], 'a space is outside the __barcode allow-list: ' . $response['body']);
			self::assertStringContainsString('Provided __barcode is not a valid file name component', $response['body']);
		}
		finally
		{
			@unlink($pluginFile);
		}
	}

	/**
	 * Runs $spec through barcodelookup-picture-subprocess-helper.php (send()'s sibling),
	 * whose substituted GuzzleHttp\Client both cans the picture-fetch response and records
	 * whether, and how, it was called.
	 *
	 * @return array{status: int, body: string, request_made: bool, request_uri: ?string, request_options: array}
	 */
	private static function sendWithPictureFetchStandIn(string $method, string $path, array $settingOverrides = [], array $guzzle = []): array
	{
		$spec = array_filter(
			['method' => $method, 'path' => $path, 'headers' => ['VICTUAL-API-KEY' => self::$apiKey], 'guzzle' => $guzzle],
			fn ($value) => $value !== null && $value !== []
		);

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
		], $settingOverrides);

		$finished = Subprocess::Completed(Subprocess::run([PHP_BINARY, __DIR__ . '/barcodelookup-picture-subprocess-helper.php', base64_encode(json_encode($spec))], $env));
		$output = $finished['stdout'];
		$errors = $finished['stderr'];

		$start = strrpos($output, '{"status"');
		$result = $start === false ? null : json_decode(substr($output, $start), true);
		self::assertIsArray($result, "the picture-fetch helper printed no JSON for $method $path. stdout: $output\nstderr: $errors");
		$result['stderr'] = $errors;

		return $result;
	}

	/** Writes a lookup plugin into the data directory and returns its path. */
	private static function writeUserLookupPlugin(string $namePrefix, int $quIdPurchase, int $quIdStock, string $imageUrlExpression, string $factorExpression = '6', string $extraFields = ''): string
	{
		$pluginDirectory = getenv('VICTUAL_DATAPATH') . '/plugins';
		$pluginFile = $pluginDirectory . '/CoverageBarcodeLookupPlugin.php';
		@mkdir($pluginDirectory, 0777, true);

		$locationId = (int)self::$db->query('SELECT id FROM locations WHERE active = 1 ORDER BY id LIMIT 1')->fetchColumn();

		file_put_contents($pluginFile, <<<PLUGIN
<?php

class CoverageBarcodeLookupPlugin extends \\Victual\\Helpers\\BaseBarcodeLookupPlugin
{
	public const PLUGIN_NAME = 'Coverage';

	protected function ExecuteLookup(\$barcode)
	{
		return [
			'name' => '{$namePrefix}' . \$barcode,
			'location_id' => {$locationId},
			'qu_id_purchase' => {$quIdPurchase},
			'qu_id_stock' => {$quIdStock},
			'__qu_factor_purchase_to_stock' => {$factorExpression},
			'__barcode' => \$barcode,
			'__image_url' => {$imageUrlExpression},
			{$extraFields}
		];
	}
}
PLUGIN);

		return $pluginFile;
	}

	/**
	 * With label printing enabled, a due date that a booking rewrites triggers a reprint
	 * for products configured for it - but only for an entry that already carries a live
	 * label. An entry nobody has printed a label for is not pulled into the label
	 * subsystem by a due date shifting under it.
	 */
	#[Depends('testCreatesTheSubprocessApiKey')]
	public function testADueDateChangeDoesNotMintALabelForAnUnlabelledEntry(): void
	{
		$labels = ['VICTUAL_FEATURE_FLAG_LABELS' => 'true'];
		$product = self::insertProduct('Coverage Auto Reprint', [
			'auto_reprint_stock_label' => 1,
			'default_best_before_days_after_open' => 3,
			'default_best_before_days_after_freezing' => 30,
		]);

		$add = self::send('POST', '/api/stock/products/' . $product . '/add', $labels, ['amount' => 2, 'location_id' => self::$ids['pantry'], 'best_before_date' => self::FAR_FUTURE_DATE, 'purchased_date' => self::CLOSED_MONTH_DATE]);
		self::assertSame(200, $add['status'], 'The product is stocked: ' . $add['body']);

		$labelCount = fn () => (int)self::$db->query("SELECT COUNT(*) FROM labels WHERE kind = 'stock_entry'")->fetchColumn();
		$before = $labelCount();

		$open = self::send('POST', '/api/stock/products/' . $product . '/open', $labels, ['amount' => 1]);
		self::assertSame(200, $open['status'], 'Opening it, which shortens its due date, is accepted: ' . $open['body']);

		$transfer = self::send('POST', '/api/stock/products/' . $product . '/transfer', $labels, ['amount' => 1, 'location_id_from' => self::$ids['pantry'], 'location_id_to' => self::$ids['freezer']]);
		self::assertSame(200, $transfer['status'], 'Freezing it, which rewrites its due date, is accepted: ' . $transfer['body']);

		self::assertSame($before, $labelCount(), 'Neither due date change minted a label for an entry that had none');

		$frozen = self::$db->prepare('SELECT best_before_date FROM stock WHERE product_id = ? AND location_id = ?');
		$frozen->execute([$product, self::$ids['freezer']]);
		self::assertSame(
			(new \DateTimeImmutable('today'))->modify('+30 days')->format('Y-m-d'),
			$frozen->fetchColumn(),
			'and the freeze did rewrite the due date, so the reprint check really ran'
		);
	}

	/**
	 * Adding the same looked-up product a second time is refused with 400 saying the name already
	 * exists, and no duplicate product is created.
	 */
	#[Depends('testAUserPluginTakesPrecedenceAndItsInlineImageBecomesThePicture')]
	public function testAddingALookedUpProductTwiceIsRefusedByName(): void
	{
		$pluginFile = self::writeUserLookupPlugin('Coverage Looked Up ', 2, 2, 'null');

		try
		{
			// The same barcode the test above already added, so the name it derives is taken.
			$response = self::send('GET', '/api/stock/barcodes/external-lookup/4000417025005?add=true', ['VICTUAL_STOCK_BARCODE_LOOKUP_PLUGIN' => 'CoverageBarcodeLookupPlugin']);
			self::assertSame(400, $response['status'], 'Adding a product whose name already exists is refused');
			self::assertStringContainsString('already exists', $response['body'], 'and says so by name');

			$count = self::$db->prepare('SELECT COUNT(*) FROM products WHERE name = ?');
			$count->execute(['Coverage Looked Up 4000417025005']);
			self::assertSame(1, (int)$count->fetchColumn(), 'and no duplicate was created');
		}
		finally
		{
			@unlink($pluginFile);
		}
	}

	/**
	 * A data: image URL that carries no data does not fail the add: the product is created with no
	 * picture file name.
	 */
	#[Depends('testCreatesTheSubprocessApiKey')]
	public function testAnUnusableInlineImageLeavesTheProductWithoutAPicture(): void
	{
		$pluginFile = self::writeUserLookupPlugin('Coverage No Picture ', 2, 2, "'data:image/gif;base64,'");

		try
		{
			$response = self::send('GET', '/api/stock/barcodes/external-lookup/4000417025029?add=true', ['VICTUAL_STOCK_BARCODE_LOOKUP_PLUGIN' => 'CoverageBarcodeLookupPlugin']);
			self::assertSame(200, $response['status'], 'An image that carries no data does not fail the add: ' . $response['body']);

			$data = json_decode($response['body'], true);
			$created = self::$db->prepare('SELECT picture_file_name FROM products WHERE id = ?');
			$created->execute([$data['id']]);
			self::assertNull($created->fetchColumn(), 'The product is created without a picture rather than with an empty one');
		}
		finally
		{
			@unlink($pluginFile);
		}
	}

	/**
	 * With "print the quantity names" off, the thermal shopping list prints the bare
	 * amount. Driven through the real print endpoint with the printer connector pointed at
	 * a file, so what is asserted is the bytes that would have reached the printer.
	 */
	#[Depends('testCreatesTheSubprocessApiKey')]
	public function testThermalShoppingListOmitsQuantityNamesWhenTheSettingIsOff(): void
	{
		self::$db->exec('DELETE FROM shopping_list');
		$list = self::$ids['second_list'];
		self::insertRow('shopping_list', ['product_id' => self::$ids['staple'], 'amount' => 4, 'qu_id' => 2, 'shopping_list_id' => $list]);

		$spool = getenv('VICTUAL_DATAPATH') . '/coverage-printer.bin';
		@unlink($spool);

		try
		{
			$response = self::send('GET', '/api/print/shoppinglist/thermal?list=' . $list . '&printHeader=false', [
				'VICTUAL_TPRINTER_PRINT_QUANTITY_NAME' => 'false',
				'VICTUAL_TPRINTER_IS_NETWORK_PRINTER' => 'false',
				'VICTUAL_TPRINTER_CONNECTOR' => $spool,
			]);
			self::assertSame(200, $response['status'], 'Printing the list is accepted: ' . $response['body']);

			$printed = (string)file_get_contents($spool);
			self::assertStringContainsString('Coverage Staple', $printed, 'The product name was printed');
			self::assertStringContainsString('4', $printed, 'with its amount');
			self::assertStringNotContainsString('Piece', $printed, 'and no quantity unit name, because the setting is off');
		}
		finally
		{
			@unlink($spool);
			self::$db->exec('DELETE FROM shopping_list');
		}
	}

	/**
	 * A vessel holding two separate, differently-dated entries of the SAME product is no
	 * longer refused (ADR-0033 decision 5, 2026-09-27): WeighLocation() sums every row it
	 * finds there and corrects the total, precisely so a vessel need not have been merged
	 * down to one row first. A second PRODUCT at the same vessel is still refused - weighing
	 * a shared shelf still makes no sense, and that half of the old rule is unchanged.
	 * StockMaintenanceCompactionTest covers the sum-and-correct behaviour itself in depth
	 * (its own testWeighTwoIdenticalDatedRefillsThenALowerReadingConsumesTheDifference and
	 * neighbours); this regression is specifically about the multi-product refusal surviving
	 * that change.
	 */
	#[Depends('testWeighingByLabelResolvesTheVesselAndRefusesAnUnknownCode')]
	public function testWeighingRefusesAVesselHoldingMoreThanOneEntry(): void
	{
		$this->expectStatus(
			fn() => self::$stock->AddProduct(self::request('POST', ['amount' => 1, 'location_id' => self::$ids['vessel'], 'best_before_date' => '2032-02-02', 'purchased_date' => self::CLOSED_MONTH_DATE]), new Response(), ['productId' => self::$ids['bulk']]),
			200,
			'A second, differently dated entry of the same product arrives in the vessel'
		);
		$entries = self::$db->prepare('SELECT COUNT(*) FROM stock WHERE product_id = ? AND location_id = ?');
		$entries->execute([self::$ids['bulk'], self::$ids['vessel']]);
		self::assertSame(2, (int)$entries->fetchColumn(), 'Sanity: the vessel now holds two entries of the one product');

		$beforeSecondProduct = self::stockAmount(self::$ids['bulk']);
		$this->expectStatus(
			fn() => self::$stock->WeighLocation(self::request('POST', ['gross_amount' => 620]), new Response(), ['locationId' => self::$ids['vessel']]),
			200,
			'Weighing a vessel holding two dated entries of the same product is now accepted - it sums them rather than requiring one merged row'
		);
		self::assertNotSame($beforeSecondProduct, self::stockAmount(self::$ids['bulk']), 'Sanity: the weighing actually corrected something, rather than happening to already match');

		$secondProduct = self::insertProduct('Coverage Weigh Vessel Second Product');
		$this->expectStatus(
			fn() => self::$stock->AddProduct(self::request('POST', ['amount' => 1, 'location_id' => self::$ids['vessel'], 'best_before_date' => self::FAR_FUTURE_DATE, 'purchased_date' => self::CLOSED_MONTH_DATE]), new Response(), ['productId' => $secondProduct]),
			200,
			'A different product also arrives in the vessel'
		);

		$this->expectRefusalWithUntouchedLedger(
			fn() => self::$stock->WeighLocation(self::request('POST', ['gross_amount' => 620]), new Response(), ['locationId' => self::$ids['vessel']]),
			400,
			'Weighing a vessel that holds more than one PRODUCT is still refused'
		);
	}
}
