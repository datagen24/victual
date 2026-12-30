<?php

namespace Victual\Tests\Pgsql;

use Victual\Services\DatabaseService;
use Victual\Services\Mqtt\StateSnapshotAssembler;
use Victual\Tests\Support\PgsqlSchemaTestCase;

class MqttStateFactsTest extends PgsqlSchemaTestCase
{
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
