<?php

namespace Victual\Tests\Pgsql;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Victual\Controllers\Api\GenericEntityApiController;
use Victual\Controllers\Api\StockApiController;
use Victual\Services\Database\DomainResult;
use Victual\Services\Database\StockLocationConstraint;
use Victual\Services\StockService;
use Victual\Tests\Support\PgsqlSchemaTestCase;

class StockLocationIntegrityTest extends PgsqlSchemaTestCase
{
	private static PDO $db;
	private static GenericEntityApiController $objects;
	private static StockApiController $api;

	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();
		self::$db = self::Pdo();
		$container = new \DI\Container();
		$container->set('view', new \Victual\Helpers\SlimBladeView(VICTUAL_ROOT_PATH . '/views', VICTUAL_DATAPATH));
		$container->set('UrlManager', new \Victual\Helpers\UrlManager(''));
		self::$objects = new GenericEntityApiController($container);
		self::$api = new StockApiController($container);
		self::$db->exec("INSERT INTO users(id, username, password) VALUES (9000, 'location-test', 'fixture')");
		self::$db->exec("INSERT INTO user_permissions(user_id, permission_id) SELECT 9000, id FROM permission_hierarchy WHERE name='ADMIN'");
	}

	protected function setUp(): void
	{
		self::MigratorPdo()->exec('TRUNCATE stock, stock_log, products, locations CASCADE');
		self::$db->exec("INSERT INTO locations(id, name) VALUES (501, 'Original'), (502, 'Current')");
		self::$db->exec("INSERT INTO products(id, name, location_id, qu_id_purchase, qu_id_stock, qu_id_consume, qu_id_price) VALUES (501, 'Fixture', 502, 2, 2, 2, 2)");
	}

	private static function request(string $method = 'POST', ?array $body = null)
	{
		return (new ServerRequestFactory())->createServerRequest($method, '/api')->withParsedBody($body)->withHeader('Content-Type', 'application/json');
	}

	private static function insertStock(?int $location, float $amount = 2): int
	{
		$stmt = self::$db->prepare("INSERT INTO stock(product_id, amount, stock_id, location_id, best_before_date) VALUES (501, ?, 'entry', ?, '2035-01-01') RETURNING id");
		$stmt->execute([$amount, $location]);
		return (int)$stmt->fetchColumn();
	}

	private static function log(string $type, float $amount, ?int $location, ?int $rowId = null, ?string $correlation = null): int
	{
		$stmt = self::$db->prepare("INSERT INTO stock_log(product_id, amount, stock_id, location_id, transaction_type, user_id, best_before_date, purchased_date, stock_row_id, correlation_id, transaction_id) VALUES (501, ?, 'entry', ?, ?, 9000, '2035-01-01', '2026-01-01', ?, ?, 'undo-group') RETURNING id");
		$stmt->execute([$amount, $location, $type, $rowId, $correlation]);
		return (int)$stmt->fetchColumn();
	}

	private static function state(): array
	{
		$result = [];
		foreach (['stock', 'stock_log', 'outbox', 'labels'] as $table)
		{
			$result[$table] = self::$db->query('SELECT * FROM ' . $table . ' ORDER BY 1')->fetchAll(PDO::FETCH_ASSOC);
		}
		return $result;
	}

	private static function assertError(Response $response, string $message): void
	{
		self::assertSame(400, $response->getStatusCode());
		self::assertSame(['error_message' => $message], json_decode((string)$response->getBody(), true));
	}

	public function testLocationDeletionRefusesEvenZeroAmountStockAndAllowsUnusedLocation(): void
	{
		self::insertStock(501, 0);
		$before = self::state();
		self::assertError(self::$objects->DeleteObject(self::request('DELETE'), new Response(), ['entity' => 'locations', 'objectId' => 501]), 'Location has stock; move or consume it before deleting the location');
		self::assertSame($before, self::state());

		// 502 is fixture product 501's own location_id (see setUp()), so migrations/
		// 0295.pgsql.sql's products_location_id_fkey (issue #552) refuses it too, through the
		// same generic reference-refusal path ReferenceRefusalTest.php and
		// ProductReferenceIntegrityTest.php already cover for the other five product foreign
		// keys - not asserted again here. A location genuinely unused by anything - no stock,
		// no product - still deletes normally.
		self::$db->exec("INSERT INTO locations(id, name) VALUES (503, 'Unused')");
		self::assertSame(204, self::$objects->DeleteObject(self::request('DELETE'), new Response(), ['entity' => 'locations', 'objectId' => 503])->getStatusCode());
	}

	public function testLocationRefusalsPreserveWriteAndDeletePrecedence(): void
	{
		$before = self::state();
		$booking = self::$api->AddProduct(self::request('POST', ['amount' => 1, 'location_id' => 999]), new Response(), ['productId' => 501]);
		self::assertError($booking, 'Location does not exist');
		self::assertSame($before, self::state());

		self::insertStock(501);
		self::$db->exec("INSERT INTO locations (name, parent_location_id) VALUES ('Child', 501)");
		$before = self::state();
		$delete = self::$objects->DeleteObject(self::request('DELETE'), new Response(), ['entity' => 'locations', 'objectId' => 501]);
		self::assertError($delete, 'Location has child locations');
		self::assertSame($before, self::state());
	}

	public function testTransferChecksBothActiveLocationsBeforeAvailableStock(): void
	{
		self::$db->exec('UPDATE locations SET active = 0 WHERE id = 501');
		$before = self::state();
		foreach ([[501, 999, 'Source location does not exist'], [502, 501, 'Destination location does not exist']] as [$source, $destination, $message])
		{
			$request = self::request('POST', ['amount' => 1, 'location_id_from' => $source, 'location_id_to' => $destination]);
			self::assertError(self::$api->TransferProduct($request, new Response(), ['productId' => 501]), $message);
			self::assertSame($before, self::state());
		}
	}

	public function testSplitTransferPreservesTheBookingPriceForAnImportedFloat(): void
	{
		$sourceId = self::insertStock(501, 2);
		self::$db->exec("UPDATE stock SET price = 1.2345678901234567 WHERE id = $sourceId");
		$request = self::request('POST', ['amount' => '0.7531234567890123', 'location_id_from' => 501, 'location_id_to' => 502]);
		$response = self::$api->TransferProduct($request, new Response(), ['productId' => 501]);
		self::assertSame(200, $response->getStatusCode(), (string)$response->getBody());

		self::assertSame(0.7531234567890123, self::$db->query('SELECT amount FROM stock WHERE product_id = 501 AND location_id = 502')->fetchColumn());
		$booking = self::$db->query("SELECT price FROM stock_log WHERE product_id = 501 AND transaction_type = 'transfer_to'")->fetchColumn();
		self::assertSame(1.2345678901234567, $booking);
		self::assertSame($booking, self::$db->query('SELECT price FROM stock WHERE product_id = 501 AND location_id = 502')->fetchColumn());
		self::assertSame(1.2345678901234567, self::$db->query("SELECT price FROM stock WHERE id = $sourceId")->fetchColumn());
	}

	public function testWholeTransferRetainsAnImportedNegativeRowId(): void
	{
		self::$db->exec("INSERT INTO stock(id, product_id, amount, stock_id, location_id) VALUES (-7, 501, 2, 'import', 501)");
		$request = self::request('POST', ['amount' => 2, 'location_id_from' => 501, 'location_id_to' => 502]);
		$response = self::$api->TransferProduct($request, new Response(), ['productId' => 501]);
		self::assertSame(200, $response->getStatusCode(), (string)$response->getBody());
		self::assertSame(-7, self::$db->query('SELECT id FROM stock WHERE product_id = 501 AND location_id = 502')->fetchColumn());
		self::assertSame([-7, -7], array_column(json_decode((string)$response->getBody(), true), 'stock_row_id'));
	}

	public static function transferAmounts(): array
	{
		return ['whole entry' => [4], 'split entry' => [1]];
	}

	#[DataProvider('transferAmounts')]
	public function testTransferPreservesTheStockFieldsAndNamesBothBookingRows(int $amount): void
	{
		self::$db->exec('UPDATE locations SET is_freezer = 1 WHERE id = 502');
		self::$db->exec('UPDATE products SET default_best_before_days_after_freezing = -1 WHERE id = 501');
		$store = self::$db->prepare('INSERT INTO shopping_locations (name) VALUES (?) RETURNING id');
		$store->execute(["Transfer source store $amount"]);
		$sourceId = self::insertStock(501, 4);
		$decorate = self::$db->prepare("UPDATE stock SET purchased_date = '2025-03-01', price = 0, legacy_zero_price = 1,
			shopping_location_id = ?, open = 1, opened_date = '2025-03-02', note = 'Open box',
			row_created_timestamp = '2025-03-01 08:15:00', import_epoch = label_current_import_epoch() + 1 WHERE id = ?");
		$decorate->execute([$store->fetchColumn(), $sourceId]);
		$before = self::$db->query("SELECT * FROM stock WHERE id = $sourceId")->fetch(PDO::FETCH_ASSOC);

		$request = self::request('POST', ['amount' => $amount, 'location_id_from' => 501, 'location_id_to' => 502]);
		$response = self::$api->TransferProduct($request, new Response(), ['productId' => 501]);
		self::assertSame(200, $response->getStatusCode(), (string)$response->getBody());

		$destination = self::$db->query('SELECT * FROM stock WHERE product_id = 501 AND location_id = 502')->fetch(PDO::FETCH_ASSOC);
		self::assertIsArray($destination);
		self::assertSame((float)$amount, (float)$destination['amount']);
		self::assertSame('2999-12-31', $destination['best_before_date']);
		$changed = ['id', 'amount', 'location_id', 'best_before_date', 'import_epoch', 'row_created_timestamp'];
		self::assertSame(array_diff_key($before, array_flip($changed)), array_diff_key($destination, array_flip($changed)));
		$atSource = self::$db->query('SELECT * FROM stock WHERE product_id = 501 AND location_id = 501')->fetchAll(PDO::FETCH_ASSOC);
		if ($amount === 4)
		{
			self::assertSame([], $atSource);
			self::assertSame($sourceId, $destination['id']);
			self::assertSame($before['import_epoch'], $destination['import_epoch']);
			self::assertSame($before['row_created_timestamp'], $destination['row_created_timestamp']);
		}
		else
		{
			self::assertNotSame($sourceId, $destination['id']);
			self::assertSame(self::$db->query('SELECT label_current_import_epoch()')->fetchColumn(), $destination['import_epoch']);
			self::assertNotNull($destination['row_created_timestamp']);
			self::assertNotSame($before['row_created_timestamp'], $destination['row_created_timestamp']);
			self::assertCount(1, $atSource);
			self::assertSame(3.0, (float)$atSource[0]['amount']);
			unset($before['amount'], $atSource[0]['amount']);
			self::assertSame($before, $atSource[0]);
		}

		$bookings = json_decode((string)$response->getBody(), true);
		self::assertCount(2, $bookings);
		$rowIds = array_column($bookings, 'stock_row_id', 'transaction_type');
		self::assertSame($sourceId, $rowIds['transfer_from']);
		self::assertSame($destination['id'], $rowIds['transfer_to']);
	}

	public static function entryEdits(): array
	{
		return [
			'kept fields on an inactive location' => [['amount' => 1], []],
			'changed dates, note, price and location' => [[
				'amount' => 1, 'location_id' => 502, 'price' => '7.123456789012345',
				'purchased_date' => '2025-06-07', 'best_before_date' => '2032-01-01', 'note' => 'On the new shelf',
			], [
				'location_id' => 502, 'price' => 7.123456789012345, 'legacy_zero_price' => 0,
				'purchased_date' => '2025-06-07', 'best_before_date' => '2032-01-01', 'note' => 'On the new shelf',
			]],
			'closed entry and cleared fields' => [[
				'amount' => '0.7531234567890123', 'open' => false, 'price' => null, 'shopping_location_id' => null, 'note' => null,
			], [
				'amount' => 0.7531234567890123, 'open' => 0, 'opened_date' => null, 'legacy_zero_price' => 0,
				'price' => null, 'shopping_location_id' => null, 'note' => null,
				'opened_amount' => null, 'opened_qu_id' => null, 'opened_tare' => null, 'opened_measured_at' => null,
			]],
		];
	}

	#[DataProvider('entryEdits')]
	public function testEditPreservesTheEntryAndBothBookingSnapshots(array $fields, array $changes): void
	{
		$store = self::$db->prepare('INSERT INTO shopping_locations (name) VALUES (?) RETURNING id');
		$store->execute(['Edit store ' . $this->dataName()]);
		$insert = self::$db->prepare("INSERT INTO stock(id, product_id, stock_id, amount, price, legacy_zero_price, location_id,
			shopping_location_id, best_before_date, purchased_date, note, open, opened_date,
			opened_amount, opened_qu_id, opened_tare, opened_measured_at)
			VALUES (-7, 501, 'imported-edit', 1, 0, 1, 501, ?, '2030-01-01', '2025-04-01', 'Measured', 1, '2025-04-02',
			0.7543210987654321, 2, 0.12345678901234568, '2025-04-02 11:30:12.123456')");
		$insert->execute([$store->fetchColumn()]);
		self::$db->exec('UPDATE locations SET active = 0 WHERE id = 501');
		$before = self::$db->query('SELECT * FROM stock WHERE id = -7')->fetch(PDO::FETCH_ASSOC);

		$response = self::$api->EditStockEntry(self::request('PUT', $fields), new Response(), ['entryId' => -7]);
		self::assertSame(200, $response->getStatusCode(), (string)$response->getBody());
		$after = array_replace($before, $changes);
		self::assertSame($after, self::$db->query('SELECT * FROM stock WHERE id = -7')->fetch(PDO::FETCH_ASSOC));

		$wire = json_decode((string)$response->getBody(), true);
		self::assertCount(2, $wire);
		self::assertSame([-7, -7], array_column($wire, 'stock_row_id'));
		self::assertNotEmpty($wire[0]['transaction_id']);
		self::assertSame($wire[0]['transaction_id'], $wire[1]['transaction_id']);
		self::assertNotEmpty($wire[0]['correlation_id']);
		self::assertSame($wire[0]['correlation_id'], $wire[1]['correlation_id']);
		$logs = self::$db->query('SELECT * FROM stock_log ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
		self::assertSame(['stock-edit-old', 'stock-edit-new'], array_column($logs, 'transaction_type'));
		self::assertSame(array_column($logs, 'id'), array_column($wire, 'id'));
		foreach ([$before, $after] as $index => $snapshot)
		{
			unset($snapshot['id'], $snapshot['open'], $snapshot['row_created_timestamp'], $snapshot['import_epoch']);
			foreach ($snapshot as $field => $value)
			{
				self::assertSame($value, $logs[$index][$field], $logs[$index]['transaction_type'] . '.' . $field);
			}
		}
	}

	public function testEditChecksTheSuppliedLocationBeforeLoadingTheEntry(): void
	{
		$id = self::insertStock(501);
		$before = self::state();
		$put = fn (int $entryId, array $fields) => self::$api->EditStockEntry(self::request('PUT', $fields), new Response(), ['entryId' => $entryId]);
		self::assertError($put($id, ['amount' => 1, 'location_id' => null]), 'The location id must be an integer');
		self::assertError($put(99999, ['amount' => 1, 'location_id' => 99999, 'shopping_location_id' => 99999]), 'Location does not exist');
		self::assertError($put(99999, ['amount' => 1, 'location_id' => 502]), 'Stock does not exist');
		self::assertSame($before, self::state());
	}

	public function testServiceEditCanClearALocationAndTheBookingUsesTheProductDefault(): void
	{
		$id = self::insertStock(501);
		$keep = StockService::KeepStoredValue();
		StockService::GetInstance()->EditStockEntry($id, 2, $keep, null, $keep, $keep, $keep, new \DateTime('2025-04-03'), false);

		self::assertSame([null, '2025-04-03', '0'], self::$db->query("SELECT location_id, purchased_date, note FROM stock WHERE id = $id")->fetch(PDO::FETCH_NUM));
		self::assertSame([501, 502], self::$db->query('SELECT location_id FROM stock_log ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
	}

	public function testEditRejectsANonfinitePriceBeforeAMissingLocation(): void
	{
		$id = self::insertStock(501);
		$before = self::state();
		$keep = StockService::KeepStoredValue();
		try
		{
			StockService::GetInstance()->EditStockEntry($id, 2, $keep, 99999, $keep, 'Infinity', $keep, $keep);
			self::fail('The stock price check should refuse the edit');
		}
		catch (\PDOException $error)
		{
			self::assertSame('23514', $error->errorInfo[0]);
		}
		self::assertSame($before, self::state());
	}

	public function testPurchaseUsesAnInactiveDefaultOnlyWhenTheLocationIsOmitted(): void
	{
		self::$db->exec('UPDATE locations SET active = 0 WHERE id = 502');
		$before = self::state();
		$purchase = fn (array $body) => self::$api->AddProduct(self::request('POST', $body), new Response(), ['productId' => 501]);

		self::assertError($purchase(['amount' => 2, 'location_id' => 502, 'transaction_type' => 'transfer']), 'Location does not exist');
		self::assertError($purchase(['amount' => 2, 'transaction_type' => 'transfer']), 'Transaction type transfer is not valid (StockService.AddProduct)');
		self::assertSame($before, self::state());

		$amount = '2.123456789012345';
		$price = '3.123456789012345';
		$response = $purchase(['amount' => $amount, 'price' => $price, 'note' => false]);
		self::assertSame(200, $response->getStatusCode(), (string)$response->getBody());
		foreach (['stock', 'stock_log'] as $table)
		{
			$rows = self::$db->query('SELECT location_id, amount, price, note FROM ' . $table)->fetchAll(PDO::FETCH_NUM);
			self::assertCount(1, $rows, $table);
			self::assertSame(502, $rows[0][0], $table);
			self::assertSame([(float)$amount, (float)$price], [(float)$rows[0][1], (float)$rows[0][2]], $table);
			self::assertSame('0', $rows[0][3], $table);
		}
	}

	public function testUnrelatedForeignKeyOnPurchaseRollsBackTheBookingAndIdempotencyKey(): void
	{
		// Make a different foreign key on the stock insert fail while its destination (502) exists.
		self::$db->exec('DELETE FROM locations WHERE id = 501');
		$migrator = self::MigratorPdo();
		$migrator->exec('ALTER TABLE stock ADD CONSTRAINT fixture_product_reference FOREIGN KEY (product_id) REFERENCES locations(id)');
		try
		{
			$before = self::state();
			$request = self::request('POST', ['amount' => 2, 'location_id' => 502])->withHeader('Idempotency-Key', 'purchase-unrelated-foreign-key');
			$response = self::$api->AddProduct($request, new Response(), ['productId' => 501]);
			self::assertError($response, 'The database rejected this request - check that every value it carries suits the field it is for');
			self::assertSame($before, self::state());
			self::assertSame(0, (int)self::$db->query("SELECT count(*) FROM stock_booking_idempotency_keys WHERE idempotency_key = 'purchase-unrelated-foreign-key'")->fetchColumn());
		}
		finally
		{
			$migrator->exec('ALTER TABLE stock DROP CONSTRAINT fixture_product_reference');
		}
	}

	public function testServicePurchaseKeepsTheSameDateInTheStockAndBookingRows(): void
	{
		StockService::GetInstance()->AddProduct(501, 1, '2035-01-01', StockService::TRANSACTION_TYPE_PURCHASE, new \DateTime('2026-11-12'), null);
		foreach (['stock', 'stock_log'] as $table)
		{
			self::assertSame(['2026-11-12'], self::$db->query('SELECT purchased_date FROM ' . $table)->fetchAll(PDO::FETCH_COLUMN), $table);
		}
	}

	public function testStockAdditionRequiresAPositiveIntegerStockRowId(): void
	{
		$mapping = DomainResult::ForStockLocation(self::$db);
		$row = ['ok' => true, 'code' => null, 'context' => '{}', 'payload' => '1'];
		self::assertSame(1, $mapping->RequireStockRowId([$row]));
		self::assertSame(2147483647, $mapping->RequireStockRowId([['payload' => '2147483647'] + $row]));
		$invalidResults = [[], [$row, $row], [['context' => '[]'] + $row], [['code' => 'VQ001'] + $row]];
		foreach (['0', '-1', '2147483648', '1.5', '"1"', 'true', 'null', null] as $payload)
		{
			$invalidResults[] = [['payload' => $payload] + $row];
		}
		foreach ($invalidResults as $rows)
		{
			try
			{
				$mapping->RequireStockRowId($rows);
				self::fail('Accepted an invalid stock row result: ' . json_encode($rows));
			}
			catch (\Error $error)
			{
				self::assertSame('The database returned an invalid domain operation result', $error->getMessage());
			}
		}
	}

	public function testWholeTransferRejectsADifferentPositiveStockRowId(): void
	{
		$mapping = DomainResult::ForStockLocation(self::$db);
		$row = ['ok' => true, 'code' => null, 'context' => '{}', 'payload' => '18'];

		$this->expectException(\Error::class);
		$this->expectExceptionMessage('The database returned an invalid domain operation result');
		$mapping->RequireExistingStockRowId([$row], 17);
	}

	public function testInvalidReturnedStockIdRollsBackBothInserts(): void
	{
		$migrator = self::MigratorPdo();
		$migrator->exec("CREATE FUNCTION fixture_invalid_stock_id() RETURNS trigger LANGUAGE plpgsql AS \$\$
			BEGIN NEW.id := -1; RETURN NEW; END \$\$;
			CREATE TRIGGER fixture_invalid_stock_id BEFORE INSERT ON stock FOR EACH ROW EXECUTE FUNCTION fixture_invalid_stock_id()");
		try
		{
			$before = self::state();
			try
			{
				self::$api->AddProduct(self::request('POST', ['amount' => 2]), new Response(), ['productId' => 501]);
				self::fail('Accepted the invalid stock id returned by the insert');
			}
			catch (\Error $error)
			{
				self::assertSame('The database returned an invalid domain operation result', $error->getMessage());
			}
			self::assertSame($before, self::state());
		}
		finally
		{
			$migrator->exec('DROP TRIGGER fixture_invalid_stock_id ON stock; DROP FUNCTION fixture_invalid_stock_id()');
		}
	}

	public static function suppressedStockWrites(): array
	{
		return [
			'transfer' => ['transfer', 'The transfer destination write did not return a stock row'],
			'edit' => ['edit', 'The stock edit did not return its stock row'],
		];
	}

	#[DataProvider('suppressedStockWrites')]
	public function testStockWriteRollsBackWhenTheUpdateProducesNoStockRow(string $operation, string $message): void
	{
		$id = self::insertStock(501);
		$before = self::state();
		$migrator = self::MigratorPdo();
		$migrator->exec('CREATE FUNCTION fixture_skip_transfer_write() RETURNS trigger LANGUAGE plpgsql AS $$
			BEGIN RETURN NULL; END; $$;
			CREATE TRIGGER fixture_skip_transfer_write BEFORE UPDATE OF location_id ON stock
			FOR EACH ROW WHEN (OLD.location_id IS DISTINCT FROM NEW.location_id) EXECUTE FUNCTION fixture_skip_transfer_write()');
		try
		{
			try
			{
				if ($operation === 'edit')
				{
					$keep = StockService::KeepStoredValue();
					StockService::GetInstance()->EditStockEntry($id, 2, $keep, 502, $keep, $keep, $keep, $keep);
				}
				else
				{
					StockService::GetInstance()->TransferProduct(501, 2, 501, 502);
				}
				self::fail("The $operation completed without updating its stock row");
			}
			catch (\Error $error)
			{
				self::assertSame($message, $error->getMessage());
				self::assertInstanceOf(\PDOException::class, $error->getPrevious());
				self::assertSame('P0002', $error->getPrevious()->errorInfo[0]);
			}
			self::assertSame($before, self::state());
		}
		finally
		{
			$migrator->exec('DROP TRIGGER fixture_skip_transfer_write ON stock; DROP FUNCTION fixture_skip_transfer_write()');
		}
	}

	public function testUnrelatedConstraintOnTheSplitInsertKeepsItsDatabaseError(): void
	{
		self::insertStock(501);
		$before = self::state();
		$migrator = self::MigratorPdo();
		$migrator->exec('ALTER TABLE stock ADD CONSTRAINT fixture_transfer_location CHECK (location_id <> 502)');
		try
		{
			try
			{
				StockService::GetInstance()->TransferProduct(501, 1, 501, 502);
				self::fail('The unrelated check should have refused the split insert');
			}
			catch (\PDOException $exception)
			{
				self::assertSame('23514', $exception->errorInfo[0]);
			}
			self::assertSame($before, self::state());
		}
		finally
		{
			$migrator->exec('ALTER TABLE stock DROP CONSTRAINT fixture_transfer_location');
		}
	}

	public function testDeleteLocationOrdersVisibleStockMappingAndMinimumRefusals(): void
	{
		$db = self::$db;
		$db->exec("INSERT INTO product_location_min_stock (product_id, location_id) VALUES (501, 501)");
		$db->exec("INSERT INTO consumption_mappings (user_id, source_system, medication_ref, target_type, product_id,
			location_mode, location_id, effective_from) VALUES (9000, 'fixture', 'private-ref', 'product', 501, 'fixed', 501, now())");
		self::insertStock(501, 0);
		$delete = fn () => self::$objects->DeleteObject(self::request('DELETE'), new Response(), ['entity' => 'locations', 'objectId' => 501]);
		$database = \Victual\Services\DatabaseService::GetInstance();
		$database->SetDbChangedTime('2020-01-01T00:00:00Z');
		$before = $database->GetDbChangedTime();

		self::assertError($delete(), 'Location has stock; move or consume it before deleting the location');
		$db->exec('DELETE FROM stock WHERE location_id = 501');
		self::assertError($delete(), 'Location is the fixed location of 1 consumption mapping(s), owned by: location-test; ask the owner to change or delete them before deleting the location');
		$db->exec('DELETE FROM consumption_mappings WHERE location_id = 501');
		self::assertError($delete(), 'Object is still referenced by other objects; remove those references before deleting it');
		self::assertFalse($database->HasDataChanged());
		self::assertSame($before, $database->GetDbChangedTime());
		self::assertSame(1, (int)$db->query('SELECT count(*) FROM locations WHERE id = 501')->fetchColumn());

		$db->exec('DELETE FROM product_location_min_stock WHERE location_id = 501');
		$response = $delete();
		self::assertSame(204, $response->getStatusCode());
		self::assertSame('', (string)$response->getBody());
		self::assertSame(0, (int)$db->query('SELECT count(*) FROM locations WHERE id = 501')->fetchColumn());
		self::assertTrue($database->HasDataChanged());
		self::assertNotSame($before, $database->GetDbChangedTime());
	}

	public function testForeignKeyAndNullableDefaultBehavior(): void
	{
		$id = self::insertStock(null);
		self::assertSame(502, (int)self::$db->query('SELECT location_id FROM stock WHERE id=' . $id)->fetchColumn());
		self::$db->exec('UPDATE stock SET location_id=NULL WHERE id=' . $id);
		self::assertNull(self::$db->query('SELECT location_id FROM stock WHERE id=' . $id)->fetchColumn());
		foreach (["INSERT INTO stock(product_id, amount, stock_id, location_id) VALUES(501, 1, 'bad', 999)", 'UPDATE stock SET location_id=999 WHERE id=' . $id] as $sql)
		{
			try { self::$db->exec($sql); self::fail('Foreign key must refuse invalid stock'); }
			catch (\PDOException $ex) { self::assertTrue(StockLocationConstraint::IsViolation($ex)); }
		}
		self::$db->exec('UPDATE locations SET active=0 WHERE id=501');
		self::insertStock(501);
		try { self::$db->exec('DELETE FROM locations WHERE id=501'); self::fail('Referenced deletion must fail'); }
		catch (\PDOException $ex) { self::assertTrue(StockLocationConstraint::IsViolation($ex)); }
	}

	/**
	 * Before migrations/0295.pgsql.sql (issue #552), this test deleted location 502
	 * directly to construct a product whose own default location had gone stale, then
	 * asserted the runtime "Location does not exist" refusal StockService::AddProduct()
	 * raises for exactly that case. products_location_id_fkey closes that path at the
	 * schema level instead: product 501 names location 502 as its own location_id
	 * (setUp()), so the direct DELETE this test used to rely on is now itself refused -
	 * proved once here rather than repeated, since ProductReferenceIntegrityTest.php
	 * already covers the same foreign key through the application's own delete route.
	 * The location is therefore never actually gone, so the runtime check this test used
	 * to exercise never fires: booking against product 501's default location succeeds.
	 */
	public function testDeletingAProductsOwnLocationIsRefusedSoItsDefaultNeverGoesStale(): void
	{
		$before = self::state();
		try
		{
			self::$db->exec('DELETE FROM locations WHERE id=502');
			self::fail('Deleting a location a product names as its own location_id must be refused');
		}
		catch (\PDOException $ex)
		{
			self::assertSame('23503', $ex->errorInfo[0] ?? $ex->getCode());
			self::assertStringContainsString('"products_location_id_fkey"', $ex->errorInfo[2] ?? $ex->getMessage());
		}
		self::assertSame($before, self::state());

		$response = self::$api->AddProduct(self::request('POST', ['amount' => 2, 'best_before_date' => '2035-01-01']), new Response(), ['productId' => 501]);
		self::assertLessThan(300, $response->getStatusCode(), 'The location was never actually deleted, so the booking must succeed: ' . (string)$response->getBody());
		self::assertSame(
			[['location_id' => 502, 'amount' => '2']],
			self::$db->query("SELECT location_id, amount::text FROM stock WHERE best_before_date='2035-01-01'")->fetchAll(PDO::FETCH_ASSOC)
		);
	}

	public static function restoringTypes(): array
	{
		return [['consume', -2], ['inventory-correction', -2], ['transfer_from', -2], ['stock-edit-old', 2]];
	}

	#[DataProvider('restoringTypes')]
	public function testDeletedHistoricalLocationRefusesWholeCorrelatedUndo(string $type, float $amount): void
	{
		$rowId = in_array($type, ['transfer_from', 'stock-edit-old'], true) ? self::insertStock(502) : null;
		if ($rowId !== null)
		{
			$stmt = self::$db->prepare("INSERT INTO labels(uid, kind, target_id) VALUES (?, 'stock_entry', ?)");
			$stmt->execute(['A' . str_pad((string)$rowId, 12, '0', STR_PAD_LEFT), $rowId]);
		}
		$oldId = self::log($type, $amount, 501, $rowId, 'pair');
		// This newer member is reversed before the failing restore. Assert it rolls back.
		self::log($type === 'transfer_from' ? 'transfer_to' : 'stock-edit-new', 2, 502, $rowId, 'pair');
		self::$db->exec('DELETE FROM locations WHERE id=501');
		$before = self::state();
		self::assertError(self::$api->UndoBooking(self::request(), new Response(), ['bookingId' => $oldId]), 'Cannot undo booking: original location no longer exists');
		self::assertSame($before, self::state());
	}

	public function testTransactionUndoRollsBackEarlierSuccessfulRestore(): void
	{
		self::log('consume', -2, 501);
		self::log('consume', -3, 502);
		self::$db->exec('DELETE FROM locations WHERE id=501');
		$before = self::state();
		self::assertError(self::$api->UndoTransaction(self::request(), new Response(), ['transactionId' => 'undo-group']), 'Cannot undo booking: original location no longer exists');
		self::assertSame($before, self::state());
	}

	public function testTransferUndoRestoresOriginalLocationInsteadOfProductDefault(): void
	{
		$rowId = self::insertStock(502);
		$id = self::log('transfer_from', -2, 501, $rowId, 'transfer');
		self::log('transfer_to', 2, 502, $rowId, 'transfer');
		StockService::GetInstance()->UndoBooking($id);
		self::assertSame([['location_id' => 501, 'amount' => '2']], self::$db->query('SELECT location_id, amount::text FROM stock')->fetchAll(PDO::FETCH_ASSOC));
		self::assertSame(2, (int)self::$db->query('SELECT count(*) FROM stock_log WHERE undone=1')->fetchColumn());
	}

	public function testOpeningPartOfANullLocationEntryDefaultsOnlyTheInsertedRemainder(): void
	{
		$id = self::insertStock(501, 3);
		self::$db->exec("UPDATE stock SET location_id = NULL WHERE id = $id");
		self::$db->exec('UPDATE locations SET active = 0 WHERE id = 502');
		StockService::GetInstance()->OpenProduct(501, 1);
		self::assertSame([[1.0, 1, null], [2.0, 0, 502]],
			self::$db->query('SELECT amount, open, location_id FROM stock ORDER BY open DESC')->fetchAll(PDO::FETCH_NUM));
		self::assertSame([], self::$db->query('SELECT * FROM stock_lineage_violations(501)')->fetchAll());
	}

	public function testUndoRollsBackAPreferredIdRestoreWhenAnEarlierTransferHasAnInconsistentAmount(): void
	{
		$rowId = self::insertStock(501, 1);
		// A malformed imported transfer has a positive source amount. Reusing this row
		// would take it below zero. Undo must not insert a replacement at the default.
		$id = self::log('transfer_from', 2, 501, $rowId);
		self::$db->exec("UPDATE stock SET location_id = NULL WHERE id = $rowId");
		self::$db->exec("UPDATE stock_log SET location_id = NULL WHERE id = $id");

		// Undo restores the newer consume first, under its original id at the current default.
		$preferred = self::insertStock(501, 1);
		self::$db->exec("DELETE FROM stock WHERE id = $preferred");
		$consume = self::log('consume', -1, 501, $preferred);
		self::$db->exec("UPDATE stock_log SET stock_id = 'consumed', location_id = NULL WHERE id = $consume");

		$before = self::state();
		$response = self::$api->UndoTransaction(self::request(), new Response(), ['transactionId' => 'undo-group']);
		self::assertError($response, 'Booking cannot be undone: its source stock entry holds less than this booking removed');
		self::assertSame($before, self::state());

		// Correct only the malformed amount. The same undo can now commit both bookings.
		self::$db->exec("UPDATE stock_log SET amount = -2 WHERE id = $id");
		StockService::GetInstance()->UndoTransaction('undo-group');
		self::assertSame([[$rowId, null, 3.0], [$preferred, 502, 1.0]],
			self::$db->query('SELECT id, location_id, amount FROM stock ORDER BY id')->fetchAll(PDO::FETCH_NUM));
		self::assertSame(2, (int)self::$db->query('SELECT count(*) FROM stock_log WHERE undone = 1')->fetchColumn());
	}

	public function testUnpairedTransferRestoresOneMeasuredUnitAtTheCurrentDefault(): void
	{
		$id = self::log('transfer_from', -1, 501);
		self::$db->exec("UPDATE stock_log SET location_id = NULL, opened_date = '2026-01-02',
			opened_amount = 0.75, opened_qu_id = 2 WHERE id = $id");
		StockService::GetInstance()->UndoBooking($id);
		self::assertSame([[502, 1.0, 1, '2026-01-02', 0.75, 2]],
			self::$db->query('SELECT location_id, amount, open, opened_date, opened_amount, opened_qu_id FROM stock')->fetchAll(PDO::FETCH_NUM));
		self::assertSame([1, null], self::$db->query("SELECT undone, location_id FROM stock_log WHERE id = $id")->fetch(PDO::FETCH_NUM));
	}

	public function testUnpairedTransferRejectsAnInconsistentMeasurementBeforeTheDefaultInsert(): void
	{
		$id = self::log('transfer_from', -2, 501);
		self::$db->exec("UPDATE stock_log SET location_id = NULL, opened_date = '2026-01-02',
			opened_amount = 0.75, opened_qu_id = 2 WHERE id = $id");
		$before = self::state();
		$response = self::$api->UndoBooking(self::request(), new Response(), ['bookingId' => $id]);
		self::assertError($response, 'Booking cannot be undone: its measured container amount is inconsistent with a single stock unit and cannot be safely restored');
		self::assertSame($before, self::state());
	}

	public function testUndoWithNullHistoryUsesTheCurrentSignedDefault(): void
	{
		$id = self::log('consume', -2, 501);
		self::$db->exec("UPDATE stock_log SET location_id = NULL WHERE id = $id");
		self::$db->exec("INSERT INTO locations (id, name, active) VALUES (-17, 'Imported', 0)");
		self::$db->exec('UPDATE products SET location_id = -17 WHERE id = 501');
		StockService::GetInstance()->UndoBooking($id);
		self::assertSame(-17, self::$db->query('SELECT location_id FROM stock')->fetchColumn());
		self::assertNull(self::$db->query("SELECT location_id FROM stock_log WHERE id = $id")->fetchColumn());
	}

	public function testNullAndInactiveHistoricalLocationsRemainRestorable(): void
	{
		$id = self::log('consume', -2, 501);
		self::$db->exec('UPDATE locations SET active=0 WHERE id=501');
		StockService::GetInstance()->UndoBooking($id);
		self::assertSame(501, (int)self::$db->query('SELECT location_id FROM stock')->fetchColumn());
		$id = self::log('consume', -1, 502);
		self::$db->exec('UPDATE stock_log SET location_id=NULL WHERE id=' . $id);
		StockService::GetInstance()->UndoBooking($id);
		self::assertSame(1, (int)self::$db->query('SELECT count(*) FROM stock WHERE location_id=502')->fetchColumn());
	}

	public function testNonRestoringUndoDoesNotRequireHistoricalLocation(): void
	{
		$id = self::log('stock-measured-new', 0, 501);
		self::$db->exec('DELETE FROM locations WHERE id=501');
		StockService::GetInstance()->UndoBooking($id);
		self::assertSame(1, (int)self::$db->query('SELECT undone FROM stock_log WHERE id=' . $id)->fetchColumn());
	}

	public function testConstraintDetectionDoesNotRelabelOtherDatabaseErrors(): void
	{
		foreach ([['23503', '"other_fkey"'], ['23505', '"stock_location_id_fkey"'], ['23503', '"stock_location_id_fkey_suffix"']] as [$code, $message])
		{
			$exception = new \PDOException($message);
			$exception->errorInfo = [$code, null, $message];
			self::assertFalse(StockLocationConstraint::IsViolation($exception));
		}
	}
}
