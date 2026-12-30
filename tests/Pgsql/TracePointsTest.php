<?php

namespace Victual\Tests\Pgsql;

use PHPUnit\Framework\Attributes\DataProvider;
use Victual\Tests\Support\PgsqlSchemaTestCase;
use Victual\Tests\Support\Subprocess;

/**
 * The lines the triggers of a stock booking write while a transaction is traced (ADR-0062 decision 3,
 * issue #1158): what a line holds, and that each trigger that fires has one, in the order they fire.
 *
 * The session has its log lines sent to it, which the application never does, and psql prints them.
 */
class TracePointsTest extends PgsqlSchemaTestCase
{
	private const BOOKING = <<<'SQL'
		INSERT INTO stock_next_use (id, product_id, amount, stock_id, best_before_date, purchased_date, price, open)
			VALUES (NULL, 9901, 2, 'trace', DATE '2030-01-01', DATE '2026-01-01', 1.5, 0);
		INSERT INTO labels (uid, kind, target_id) SELECT '9TRACE0000000', 'stock_entry', id FROM stock WHERE product_id = 9901;
		INSERT INTO stock_log (product_id, amount, stock_id, transaction_type, price, purchased_date, user_id)
			VALUES (9901, -2, 'trace', 'consume', 1.5, DATE '2026-01-01', 1);
		UPDATE stock_next_use SET amount = 1 WHERE product_id = 9901;
		DELETE FROM stock_next_use WHERE product_id = 9901;
		UPDATE stock_log SET undone = 1 WHERE product_id = 9901;
		DELETE FROM stock_log WHERE product_id = 9901;
		SQL;

	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();
		self::Pdo()->exec("INSERT INTO locations (id, name) VALUES (9901, 'trace-shelf')");
		self::Pdo()->exec("INSERT INTO quantity_units (id, name, name_plural) VALUES (9901, 'trace-unit', 'trace-units')");
		self::Pdo()->exec("INSERT INTO products (id, name, location_id, qu_id_purchase, qu_id_stock) VALUES (9901, 'trace', 9901, 9901, 9901)");
	}

	/** @return array<int, array<string, mixed>> The trace lines of one transaction, which is rolled back */
	private static function Lines(string $trace, string $sql): array
	{
		$script = 'SET search_path TO ' . self::Schema() . ", public;\nSET client_min_messages = log;\nBEGIN;\n"
			. "SELECT set_config('victual.request_id', 'trace-test', true), set_config('victual.trace', '$trace', true);\n$sql\nROLLBACK;\n";
		$finished = Subprocess::Completed(Subprocess::run(['psql', '-X', '-q', '-v', 'ON_ERROR_STOP=1', '-d', getenv('PHPUNIT_DB_NAME'), '-c', $script], getenv()));
		self::assertSame(0, $finished['exit'], $finished['stderr']);
		preg_match_all('/victual_trace (\{.*\})$/m', $finished['stderr'], $found);

		return array_map(fn (string $line) => json_decode($line, true, flags: JSON_THROW_ON_ERROR), $found[1]);
	}

	public function testABookingNamesEveryTriggerInTheOrderTheyFire(): void
	{
		$lines = self::Lines('on', self::BOOKING);

		$this->assertSame([
			// A purchase through the view
			[1, 'stock_next_use_ins', 'INSERT', 'stock_next_use'],
			[2, 'set_products_default_location_if_empty_stock', 'INSERT', 'stock'],
			[2, 'prevent_adding_no_own_stock_products_to_stock', 'INSERT', 'stock'],
			// The booking, and what it does to the entry and its label
			[1, 'set_products_default_location_if_empty_stock_log', 'INSERT', 'stock_log'],
			[1, 'stock_log_ins', 'INSERT', 'stock_log'],
			[1, 'stock_next_use_upd', 'UPDATE', 'stock_next_use'],
			[1, 'stock_next_use_del', 'DELETE', 'stock_next_use'],
			[2, 'retire_stock_entry_labels', 'DELETE', 'stock'],
			[3, 'record_stock_label_retirement', 'UPDATE', 'labels'],
			// Undone, then deleted
			[1, 'stock_log_upd', 'UPDATE', 'stock_log'],
			[1, 'stock_log_del', 'DELETE', 'stock_log']
		], array_map(fn (array $line) => [$line['depth'], $line['object'], $line['detail']['op'], $line['detail']['table']], $lines));

		$this->assertSame(['trace-test'], array_unique(array_column($lines, 'request_id')));
		$this->assertSame(['enter'], array_unique(array_column($lines, 'event')));
		$this->assertCount(1, array_unique(array_filter(array_column($lines, 'txid'))));
		$times = array_column($lines, 'clock');
		$this->assertSame($times, (function (array $sorted) { sort($sorted); return $sorted; })($times));
		// By key and by count, and nothing else of the row
		$this->assertSame([['id', 'op', 'table'], ['op', 'uid', 'table'], ['op', 'rows', 'table']], array_values(array_unique(array_map(fn (array $line) => array_keys($line['detail']), $lines), SORT_REGULAR)));
	}

	public function testOnlyLegacyEventInsertsTraceTheVersionTrigger(): void
	{
		$sql = "INSERT INTO outbox (id, event_type, payload) VALUES (99001, 'stock.transaction_booked', '{}');
			INSERT INTO outbox (id, event_type, event_version, payload) VALUES (99002, 'label.print_requested', 1, '{}');";
		$lines = self::Lines('on', $sql);
		self::assertCount(1, $lines);
		self::assertSame('outbox_version_legacy_event', $lines[0]['object']);
		self::assertSame('enter', $lines[0]['event']);
		self::assertSame('trace-test', $lines[0]['request_id']);
		self::assertSame(['id' => 99001, 'op' => 'INSERT', 'table' => 'outbox'], $lines[0]['detail']);
		self::assertSame([], self::Lines('off', $sql));
	}

	public function testClosingARetirementNamesItsGuard(): void
	{
		$close = "INSERT INTO labels (uid, kind, retired_at, retirement_snapshot) VALUES ('9TRACEG000000', 'stock_entry', now(), '{}');
			INSERT INTO stock_label_retirements (id, label_uid, retired_at, snapshot, cause, import_epoch, booking_id, product_id, amount, jobs_through_id, revivable_until)
				VALUES (99001, '9TRACEG000000', now(), '{}', 'consumption', label_current_import_epoch(), 1, 9901, 1, 0, now() + interval '1 hour');
			UPDATE stock_label_retirements SET outcome = 'declined', reason = 'expired', closed_at = now() WHERE id = 99001;";

		$this->assertSame([['guard_stock_label_retirement_history', 99001]], array_map(fn (array $line) => [$line['object'], $line['detail']['id']], self::Lines('on', $close)));
	}

	#[DataProvider('Off')]
	public function testNothingIsWrittenWhileTracingIsOff(string $value): void
	{
		$this->assertSame([], self::Lines($value, self::BOOKING));
	}

	public static function Off(): array
	{
		return [['off'], [''], ['true']];
	}
}
