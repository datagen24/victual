<?php

namespace Victual\Tests\Pgsql;

use Victual\Services\DatabaseService;
use Victual\Services\Mqtt\StateSnapshotAssembler;
use Victual\Tests\Support\PgsqlSchemaTestCase;

class MqttStateFactsTest extends PgsqlSchemaTestCase
{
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
