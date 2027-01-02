<?php

namespace Victual\Tests\Pgsql;

use PHPUnit\Framework\Attributes\DataProvider;
use Victual\Services\Database\PublisherSession;
use Victual\Services\Database\Schema\RoleNames;
use Victual\Services\DatabaseService;
use Victual\Services\Mqtt\PublicationLedger;
use Victual\Services\Mqtt\StateSnapshotAssembler;
use Victual\Tests\Support\PgsqlSchemaTestCase;
use Victual\Tests\Support\SuiteConnection;

class MqttStateFactsTest extends PgsqlSchemaTestCase
{
	public function testStockAndOptedInTopicsPreserveVisibilityOwnAmountsAndFamilyDates(): void
	{
		$pdo = self::Pdo();
		$pdo->beginTransaction();
		try
		{
			$pdo->exec('DELETE FROM stock; DELETE FROM mqtt_product_entities');
			$assembler = new StateSnapshotAssembler();
			self::assertSame(['state' => 0, 'attributes' => ['products' => []]], $assembler->Assemble()['stock']);
			self::assertSame([], $assembler->AssemblePerProductEntities());

			$pdo->exec("INSERT INTO quantity_units (id, name) VALUES (9300, 'Carton');
				INSERT INTO products (id, name, location_id, qu_id_purchase, qu_id_stock, qu_id_consume, qu_id_price,
					parent_product_id, hide_on_stock_overview, active, min_stock_amount) VALUES
				(9301, 'Zucchini', 2, 9300, 9300, 9300, 9300, NULL, 0, 1, 0),
				(9302, 'Apples',   2, 9300, 9300, 9300, 9300, 9301, 0, 1, 0),
				(9303, 'Hidden',   2, 9300, 9300, 9300, 9300, NULL, 1, 1, 0),
				(9304, 'Inactive', 2, 9300, 9300, 9300, 9300, NULL, 0, 0, 0),
				(9305, 'Undated',  2, 9300, 9300, 9300, 9300, NULL, 0, 1, 0),
				(9306, 'Below minimum', 2, 9300, 9300, 9300, 9300, NULL, 0, 1, 5),
				(9307, 'Sentinel', 2, 9300, 9300, 9300, 9300, NULL, 0, 1, 0),
				(9308, 'Empty parent', 2, 9300, 9300, 9300, 9300, NULL, 0, 1, 0),
				(9309, 'Beans',    2, 9300, 9300, 9300, 9300, 9308, 0, 1, 0);
				INSERT INTO stock (product_id, location_id, amount, stock_id, best_before_date, price) VALUES
				(9301, 2, 1.125, 'z1', '2031-03-01', 8.71), (9301, 2, 2.25, 'z2', NULL, 12.72),
				(9302, 2, 5.25, 'a', '2030-01-01', 18),
				(9303, 2, 4, 'h', '2031-01-01', 16), (9304, 2, 5, 'i', '2031-01-01', 20),
				(9305, 2, 6, 'n', NULL, 24), (9307, 2, 7, 's', '2888-01-01', 28),
				(9309, 2, 2, 'b', '2030-06-01', 32);
				INSERT INTO mqtt_product_entities (product_id) VALUES
				(9308), (9307), (9306), (9305), (9304), (9303), (9301), (9399)");

			$expectedStock = [];
			foreach ([[9302, 'Apples', 5.25, '2030-01-01'], [9309, 'Beans', 2.0, '2030-06-01'],
				[9307, 'Sentinel', 7.0, null], [9301, 'Zucchini', 3.375, '2030-01-01']] as [$id, $name, $amount, $date])
			{
				$expectedStock[] = ['product_id' => $id, 'product_name' => $name, 'amount' => $amount,
					'unit' => 'Carton', 'best_before_date' => $date];
			}
			self::assertSame(['state' => 4, 'attributes' => ['products' => $expectedStock]], $assembler->Assemble()['stock']);

			$expectedEntities = [];
			foreach ([[9301, 'Zucchini', 3.375, '2030-01-01'], [9303, 'Hidden', 0.0, null],
				[9305, 'Undated', 0.0, null], [9306, 'Below minimum', 0.0, null], [9307, 'Sentinel', 7.0, null],
				[9308, 'Empty parent', 0.0, '2030-06-01']] as [$id, $name, $amount, $date])
			{
				$expectedEntities['product_' . $id] = ['product_id' => $id, 'state' => $amount,
					'attributes' => ['product_id' => $id, 'product_name' => $name, 'unit' => 'Carton', 'best_before_date' => $date]];
			}
			self::assertSame($expectedEntities, $assembler->AssemblePerProductEntities());
		}
		finally
		{
			$pdo->rollBack();
		}
	}

	public function testTheLedgerRefusesTheApplicationConnection(): void
	{
		$this->expectException(\LogicException::class);
		new PublicationLedger(null);
	}

	private static function DropFlags(array $candidates): void
	{
		$session = new PublisherSession(RoleNames::FromConfiguration(), getenv('PGHOST'), (int)getenv('PGPORT'),
			getenv('PHPUNIT_DB_NAME'), getenv('PGPASSWORD'), '');
		$session->WithPublicationLock(fn() => (new PublicationLedger($session))->DropFlags($candidates));
	}

	public function testReactivationBeforeCleanupPreservesOptIn(): void
	{
		$publisher = self::Pdo();
		$writer = SuiteConnection::AsApplication();
		self::assertNotEquals($publisher->query('SELECT pg_backend_pid()')->fetchColumn(),
			$writer->query('SELECT pg_backend_pid()')->fetchColumn());
		try
		{
			$writer->exec("INSERT INTO products (id, name, location_id, qu_id_purchase, qu_id_stock, active)
				VALUES (9351, 'Peas', 2, 2, 2, 0);
				INSERT INTO mqtt_product_entities (product_id) VALUES (9351), (9352)");
			$stale = (new StateSnapshotAssembler())->GetOrphanedFlagProductIds();
			self::assertEqualsCanonicalizing([9351, 9352], $stale);
			self::assertSame(1, $writer->exec('UPDATE products SET active = 1 WHERE id = 9351'));
			self::assertSame(1, (int)$publisher->query('SELECT active FROM products WHERE id = 9351')->fetchColumn());

			self::DropFlags($stale);
			self::assertSame([9351], array_map('intval', $publisher->query(
				'SELECT product_id FROM mqtt_product_entities ORDER BY product_id')->fetchAll(\PDO::FETCH_COLUMN)));
		}
		finally
		{
			$writer->exec('DELETE FROM mqtt_product_entities WHERE product_id IN (9351, 9352);
				DELETE FROM products WHERE id = 9351');
		}
	}

	public static function FlagCleanupChanges(): array
	{
		return [
			'reactivated product' => ['UPDATE products SET active = 1 WHERE id = 9354', 1],
			'withdrawn opt-in' => ['DELETE FROM mqtt_product_entities WHERE product_id = 9354', 0],
			'still inactive' => [null, 0],
		];
	}

	#[DataProvider('FlagCleanupChanges')]
	public function testPublisherCleanupLeavesChangedTimeAlone(?string $writerChange, int $remainingFlags): void
	{
		$database = DatabaseService::GetInstance();
		$writer = SuiteConnection::AsApplication();
		try
		{
			$writer->exec("INSERT INTO products (id, name, location_id, qu_id_purchase, qu_id_stock, active)
				VALUES (9354, 'Beans', 2, 2, 2, 0);
				INSERT INTO mqtt_product_entities (product_id) VALUES (9354)");
			$candidates = (new StateSnapshotAssembler())->GetOrphanedFlagProductIds();
			self::assertSame([9354], $candidates);
			if ($writerChange !== null)
			{
				self::assertSame(1, $writer->exec($writerChange));
			}

			$database->SetDbChangedTime('2026-10-01T00:00:00Z');
			$before = $writer->query('SELECT xmin FROM system_db_changed_time')->fetchColumn();
			self::DropFlags($candidates);
			self::assertSame($before, $writer->query('SELECT xmin FROM system_db_changed_time')->fetchColumn());
			self::assertSame($remainingFlags, (int)$writer->query(
				'SELECT count(*) FROM mqtt_product_entities WHERE product_id = 9354')->fetchColumn());
			self::assertSame([false, false],
				[$database->HasDataChanged(), $database->GetDialect()->CapturePendingChangeState()]);
		}
		finally
		{
			$writer->exec('DELETE FROM mqtt_product_entities WHERE product_id = 9354;
				DELETE FROM products WHERE id = 9354');
		}
	}

	public function testFixedSnapshotPreservesFlagWhenAProductAppearedAfterTheSnapshot(): void
	{
		$publisher = self::Pdo();
		$writer = SuiteConnection::AsApplication();
		$writer->exec('INSERT INTO mqtt_product_entities (product_id) VALUES (9353)');
		try
		{
			$publisher->beginTransaction();
			$publisher->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
			$stale = (new StateSnapshotAssembler())->GetOrphanedFlagProductIds();
			self::assertSame([9353], $stale);
			$writer->exec("INSERT INTO products (id, name, location_id, qu_id_purchase, qu_id_stock)
				VALUES (9353, 'Restored peas', 2, 2, 2)");

			self::DropFlags($stale);
			$publisher->commit();
			self::assertSame(1, (int)$writer->query(
				'SELECT count(*) FROM mqtt_product_entities WHERE product_id = 9353')->fetchColumn());
		}
		finally
		{
			if ($publisher->inTransaction())
			{
				$publisher->rollBack();
			}
			$writer->exec('DELETE FROM mqtt_product_entities WHERE product_id = 9353;
				DELETE FROM products WHERE id = 9353');
		}
	}

	public function testOrphanedFlagIdsFollowFlagOrderAndLeaveOptInsForThePublisher(): void
	{
		$pdo = self::Pdo();
		$pdo->beginTransaction();
		try
		{
			$pdo->exec('DELETE FROM mqtt_product_entities');
			$assembler = new StateSnapshotAssembler();
			self::assertSame([], $assembler->GetOrphanedFlagProductIds());

			$pdo->exec("INSERT INTO products (id, name, location_id, qu_id_purchase, qu_id_stock, active, hide_on_stock_overview) VALUES
				(9401, 'Hidden', 2, 2, 2, 1, 1), (9402, 'Empty', 2, 2, 2, 1, 0),
				(9403, 'Inactive', 2, 2, 2, 0, 0), (9404, 'Inactive without opt-in', 2, 2, 2, 0, 0);
				INSERT INTO stock (product_id, location_id, amount, stock_id, price) VALUES
				(9401, 2, 3, 'hidden', 12.25), (9403, 2, 4, 'inactive', 8.75);
				INSERT INTO mqtt_product_entities (id, product_id) VALUES
				(9414, 9499), (9415, 9401), (9411, 9403), (9413, 9498), (9412, 9402)");

			// The differential CLI emits a JSON array in flag encounter order.
			// The original flag scan has no ORDER BY on either ID.
			$database = DatabaseService::GetInstance()->GetDbConnection();
			foreach (['on', 'off'] as $hashJoin)
			{
				$pdo->exec("SET LOCAL enable_hashjoin = $hashJoin");
				$expected = [];
				foreach ($database->mqtt_product_entities() as $flag)
				{
					$id = (int)$flag['product_id'];
					if (in_array($id, [9403, 9498, 9499], true))
					{
						$expected[] = $id;
					}
				}
				self::assertCount(3, $expected);
				self::assertSame($expected, $assembler->GetOrphanedFlagProductIds(), "enable_hashjoin=$hashJoin");
			}

			self::assertSame([9401, 9402, 9403, 9498, 9499], array_map('intval',
				$pdo->query('SELECT product_id FROM mqtt_product_entities ORDER BY product_id')->fetchAll(\PDO::FETCH_COLUMN)));
		}
		finally
		{
			$pdo->rollBack();
		}
	}

	public function testShoppingTopicPreservesAllListsCompletedItemsAnonymousNotesAndNameOrder(): void
	{
		$pdo = self::Pdo();
		$pdo->beginTransaction();
		try
		{
			$pdo->exec('DELETE FROM shopping_list');
			$assembler = new StateSnapshotAssembler();
			self::assertSame(['state' => 0, 'attributes' => ['items' => []]], $assembler->Assemble()['shopping_list']);

			$pdo->exec("INSERT INTO quantity_units (id, name) VALUES (9350, 'Bag'), (9351, 'Box');
				INSERT INTO products (id, name, location_id, qu_id_purchase, qu_id_stock) VALUES
				(9351, 'Yams', 2, 9350, 9351), (9352, 'Almonds', 2, 9351, 9351);
				INSERT INTO shopping_lists (id, name) VALUES (9350, 'Weekend');
				INSERT INTO shopping_list (id, product_id, shopping_list_id, amount, qu_id, done, note) VALUES
				(9354, 9351, 9350, 2.5, 9350, 1, 'Private done item'), (9351, NULL, 1, 0.5, NULL, 0, 'Private loose item'),
				(9353, 9352, 1, 1, 9351, 0, NULL), (9352, 9351, 1, 3, 9351, 0, 'Private second list')");

			$expected = [];
			foreach ([
				9354 => [9350, 9351, 'Yams', 2.5, 'Bag'], 9352 => [1, 9351, 'Yams', 3.0, 'Box'],
				9351 => [1, null, null, 0.5, null], 9353 => [1, 9352, 'Almonds', 1.0, 'Box'],
			] as $id => [$list, $product, $name, $amount, $unit])
			{
				$expected[$id] = ['shopping_list_id' => $list, 'product_id' => $product, 'product_name' => $name,
					'amount' => $amount, 'unit' => $unit];
			}

			// Two lists carry the same product name. The old query orders by name alone.
			$database = DatabaseService::GetInstance()->GetDbConnection();
			foreach (['on', 'off'] as $hashJoin)
			{
				$pdo->exec("SET LOCAL enable_hashjoin = $hashJoin");
				$tied = [];
				foreach ($database->uihelper_shopping_list()->orderBy('product_name') as $row)
				{
					if ($row['product_name'] === 'Yams')
					{
						$tied[] = $expected[(int)$row['id']];
					}
				}
				self::assertCount(2, $tied);
				self::assertSame(['state' => 4, 'attributes' => ['items' => [$expected[9353], ...$tied, $expected[9351]]]],
					$assembler->Assemble()['shopping_list'], "enable_hashjoin=$hashJoin");
			}
		}
		finally
		{
			$pdo->rollBack();
		}
	}

	public function testEarliestTopicsKeepTheEligibleRowsInDueOrderAndPreserveSourceTies(): void
	{
		$pdo = self::Pdo();
		$zone = date_default_timezone_get();
		$pdo->beginTransaction();
		try
		{
			date_default_timezone_set('America/Los_Angeles');
			$pdo->exec("SET LOCAL TIME ZONE 'America/Los_Angeles'");
			$assembler = new StateSnapshotAssembler();
			$empty = $assembler->Assemble();
			foreach (['next_chore' => 'chores', 'next_battery' => 'batteries', 'next_task' => 'tasks'] as $topic => $attribute)
			{
				self::assertSame('{"state":null,"attributes":{"' . $attribute . '":[]}}', StateSnapshotAssembler::EncodePayload($empty[$topic]));
			}

			$pdo->exec("INSERT INTO chores (id, name, period_type, start_date, track_date_only, active) VALUES
				(9203, 'Chore 9203', 'daily', '2030-03-10 16:00:00.123456+00', 0, 1),
				(9202, 'Chore 9202', 'daily', '2030-03-10 10:00:00+00', 1, 1),
				(9201, 'Chore 9201', 'daily', '2030-03-10 16:00:00.123456+00', 0, 1),
				(9204, 'Inactive', 'daily', '2020-01-01 00:00:00+00', 0, 0),
				(9205, 'Manual', 'manually', NULL, 0, 1),
				(9206, 'Sentinel', 'daily', '2888-01-01 00:00:00+00', 0, 1)");
			$pdo->exec("INSERT INTO batteries (id, name, charge_interval_days, active) VALUES
				(9203, 'Battery 9203', 1, 1), (9202, 'Battery 9202', 2, 1), (9201, 'Battery 9201', 1, 1),
				(9204, 'Inactive', 1, 0), (9205, 'No schedule', 0, 1), (9206, 'Never charged', 1, 1);
				INSERT INTO battery_charge_cycles (battery_id, tracked_time, undone) VALUES
				(9203, '2030-03-09 17:00:00.123456+00', 0), (9202, '2030-03-09 17:00:00.123456+00', 0),
				(9201, '2030-03-09 17:00:00.123456+00', 0), (9201, '2031-03-09 17:00:00+00', 1),
				(9204, '2020-01-01 00:00:00+00', 0)");
			$pdo->exec("INSERT INTO tasks (id, name, due_date, done) VALUES
				(9203, 'Task 9203', '2030-03-10', 0), (9202, 'Task 9202', '2887-12-31', 0),
				(9201, 'Task 9201', '2030-03-10', 0), (9204, 'Done', '2020-01-01', 1),
				(9205, 'Undated', NULL, 0), (9206, 'Sentinel', '2888-01-01', 0)");

			// The old publisher stably sorts each source by its date alone. Its queries have no ID tie-break.
			// Vary the aggregate plan so the expected source order is not coupled to one server's planner.
			$database = DatabaseService::GetInstance()->GetDbConnection();
			foreach (['on', 'off'] as $hashAggregate)
			{
				$pdo->exec("SET LOCAL enable_hashagg = $hashAggregate");
				$snapshot = $assembler->Assemble();
				foreach ([
					['chore', 'chores', 'next_estimated_execution_time', '2030-03-10T16:00:00.123456Z', '2030-03-11T06:59:59.000000Z'],
					['battery', 'batteries', 'next_estimated_charge_time', '2030-03-10T16:00:00.123456Z', '2030-03-11T16:00:00.123456Z'],
					['task', 'tasks', 'due_date', '2030-03-11T06:59:59.000000Z', '2888-01-01T07:59:59.000000Z'],
				] as [$kind, $collection, $dateKey, $earliest, $later])
				{
					$rows = [];
					foreach ($database->{$collection . '_current'}() as $source)
					{
						$id = (int)$source['id'];
						if (in_array($id, [9201, 9203], true))
						{
							$rows[] = [$kind . '_id' => $id, $kind . '_name' => ucfirst($kind) . " $id", $dateKey => $earliest];
						}
					}
					self::assertCount(2, $rows);
					$rows[] = [$kind . '_id' => 9202, $kind . '_name' => ucfirst($kind) . ' 9202', $dateKey => $later];
					self::assertSame(StateSnapshotAssembler::EncodePayload(['state' => $earliest, 'attributes' => [$collection => $rows]]),
						StateSnapshotAssembler::EncodePayload($snapshot['next_' . $kind]), "$kind, enable_hashagg=$hashAggregate");
				}
			}
		}
		finally
		{
			$pdo->rollBack();
			date_default_timezone_set($zone);
		}
	}

	public function testDueAndExpiredTopicsCountProductsUsingTheConfiguredHouseholdHorizon(): void
	{
		$pdo = self::Pdo();
		$pdo->exec("INSERT INTO users (id, username, password) VALUES (9000, 'mqtt-facts', 'fixture')");
		$pdo->exec("INSERT INTO user_settings (user_id, key, value) VALUES
			(1, 'stock_due_soon_days', '0'), (9000, 'stock_due_soon_days', '9')
			ON CONFLICT (user_id, key) DO UPDATE SET value = EXCLUDED.value");
		$pdo->exec("INSERT INTO products (id, name, due_type, hide_on_stock_overview, location_id, qu_id_stock, qu_id_purchase)
			VALUES (9101, 'Expires soon',      2, 0, 2, 2, 2),
			       (9102, 'Hidden at cutoff',   1, 1, 2, 2, 2),
			       (9103, 'Beyond cutoff',      1, 0, 2, 2, 2),
			       (9104, 'Expired yesterday',  2, 0, 2, 2, 2),
			       (9105, 'Past best before',   1, 0, 2, 2, 2),
			       (9106, 'Undated',            2, 0, 2, 2, 2),
			       (9107, 'Parent with stock',  2, 0, 2, 2, 2),
			       (9108, 'Empty parent',       1, 0, 2, 2, 2)");
		$pdo->exec("INSERT INTO products (id, name, due_type, parent_product_id, location_id, qu_id_stock, qu_id_purchase)
			VALUES (9109, 'Past child', 1, 9107, 2, 2, 2), (9110, 'Future child', 1, 9107, 2, 2, 2),
			       (9111, 'Only stocked child', 2, 9108, 2, 2, 2)");

		// Keep the same counts if midnight passes during this test. Two lots of one
		// product still count once, even when both dates fall within the window.
		$pdo->prepare("INSERT INTO stock (product_id, location_id, stock_id, amount, best_before_date, price)
			SELECT product_id, 2, lot, 1, CAST(? AS date) + days, 4.75
			FROM (VALUES (9101, 'soon', 1), (9101, 'second', 2), (9102, 'cutoff', 3),
			             (9103, 'later', 5), (9104, 'expired', -1), (9105, 'past', -1),
			             (9106, 'undated', NULL), (9107, 'parent', 2), (9109, 'past-child', -1),
			             (9110, 'future-child', 3), (9111, 'only-child', 1)) AS lots(product_id, lot, days)")
			->execute([date('Y-m-d')]);

		global $VICTUAL_DEFAULT_USER_SETTINGS;
		$originalDefaults = $VICTUAL_DEFAULT_USER_SETTINGS;
		$database = DatabaseService::GetInstance();
		$assembler = new StateSnapshotAssembler();
		try
		{
			$VICTUAL_DEFAULT_USER_SETTINGS['stock_due_soon_days'] = 3;
			foreach ([null, 1, 9000] as $userId)
			{
				$database->SetCurrentUserId($userId);
				$snapshot = $assembler->Assemble();
				// 9101, 9102, 9110 and both 9108 and 9111 qualify. The older
				// child of 9107 makes that parent expired under its own due type.
				self::assertSame('{"state":5,"attributes":{"due_soon_days":3}}',
					StateSnapshotAssembler::EncodePayload($snapshot['products_due_soon']));
				self::assertSame('{"state":2,"attributes":{}}',
					StateSnapshotAssembler::EncodePayload($snapshot['products_expired']));
			}

			unset($VICTUAL_DEFAULT_USER_SETTINGS['stock_due_soon_days']);
			$snapshot = $assembler->Assemble();
			self::assertSame('{"state":6,"attributes":{"due_soon_days":5}}',
				StateSnapshotAssembler::EncodePayload($snapshot['products_due_soon']));
		}
		finally
		{
			$database->SetCurrentUserId(null);
			$VICTUAL_DEFAULT_USER_SETTINGS = $originalDefaults;
		}
	}
}
