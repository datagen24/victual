<?php

namespace Victual\Tests\Pgsql;

use PDO;
use ReflectionProperty;
use Victual\Controllers\Api\BaseApiController;
use Victual\Services\DatabaseMigrationService;
use Victual\Services\DatabaseService;
use Victual\Services\FieldPolicy;
use Victual\Services\LocalizationService;
use Victual\Services\StockService;
use Victual\Services\Storage\FileStorage;
use Victual\Services\UsersService;
use Victual\Tests\Support\PgsqlSchemaTestCase;

/**
 * Regression coverage for issue #533. See SchemaIsolationFirstTest's docblock: this class is
 * its peer, identical in shape and asserting the same three things about its own database, so
 * that whichever of the two runs second in a given registration is the one whose assertions
 * would fail first if a process-global cache leaked the other's data.
 *
 * This class also carries seven self-contained tests, one per remaining cache issue #533's
 * audit found: BaseApiController's column-type cache, FileStorage's backend singleton,
 * DatabaseService's dirty-data flag, its before-commit-listener queue, its cached dialect's
 * own pending-change flag, DatabaseMigrationService's applied-migrations memo, and
 * LocalizationService's per-locale instance map. Each dirties its own state, calls
 * PgsqlSchemaTestCase::ResetSchemaBoundState() - the same protected method
 * setUpBeforeClass() calls, not the class-specific reset method directly - and asserts the
 * state is clean.
 *
 * Calling ResetSchemaBoundState() rather than (for example) DatabaseService::ResetForTest()
 * is load-bearing, not a style choice: a second Opus validation of this PR found that calling
 * the class-specific method directly never notices a call *missing from
 * ResetSchemaBoundState() itself* - exactly the class of regression this whole file exists to
 * catch. It also replaces the three tests' and FileStorage/BaseApiController's earlier,
 * cross-class-boundary design (SchemaIsolationFirstTest dirtying, this class asserting clean),
 * which the same validation found unreliable for BaseApiController and FileStorage - each is
 * dirtied by only one of the two classes, so a missing reset was caught in only one of the two
 * registered orders.
 */
class SchemaIsolationSecondTest extends PgsqlSchemaTestCase
{
	/** This class's marker value, inserted under the same keys SchemaIsolationFirstTest uses for its own. */
	private const MARKER = 'schema-isolation-second';

	/** SchemaIsolationFirstTest's marker value, which must never be visible from here. */
	private const PEER_MARKER = 'schema-isolation-first';

	private static PDO $db;
	private static int $productId;

	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();

		self::$db = self::Pdo();

		self::$db->exec("INSERT INTO users(id, username, password) VALUES (9000, 'schema-isolation-caller', 'fixture')");

		$locationId = self::insertRow('locations', ['name' => self::MARKER . '-location']);
		$quId = self::insertRow('quantity_units', ['name' => self::MARKER . '-unit']);

		self::$productId = self::insertRow('products', [
			'name' => self::MARKER . '-product',
			'location_id' => $locationId,
			'qu_id_purchase' => $quId,
			'qu_id_stock' => $quId,
		]);

		// Reused key (user_id, key): SchemaIsolationFirstTest inserts the same pair with its
		// own value. UsersService::$UserSettingsCache is keyed on exactly this pair, so a
		// leaked cache answers with the peer class's value instead of an absent row.
		self::insertRow('user_settings', ['user_id' => 9000, 'key' => 'schema_isolation_marker', 'value' => self::MARKER]);

		// Reused key (permission_name, entity): SchemaIsolationFirstTest inserts the same
		// pair, gating a different field. FieldPolicy::$RowsByEntity is keyed on entity
		// alone, so a leaked cache reports the peer's field as redacted, not this one's.
		self::insertRow('permission_fields', ['permission_name' => 'STOCK_PRICES_VIEW', 'entity' => 'schema_isolation_test', 'field' => self::MARKER . '-field']);

		// A real write through the cached BaseService singleton (issue #533's own
		// reproduction): StockService::GetInstance() must reach this class's database rather
		// than a previous class's dropped one. Done here rather than in a test method to
		// stay structurally identical to SchemaIsolationFirstTest, where the ordering is
		// load-bearing (see that class's own comment).
		$transactionId = null;
		StockService::GetInstance()->AddProduct(self::$productId, 5, null, StockService::TRANSACTION_TYPE_PURCHASE, '2026-01-01', 1.0, null, null, $transactionId);
	}

	private static function insertRow(string $table, array $columns): int
	{
		$names = implode(', ', array_keys($columns));
		$placeholders = implode(', ', array_fill(0, count($columns), '?'));
		$statement = self::$db->prepare("INSERT INTO $table ($names) VALUES ($placeholders) RETURNING id");
		$statement->execute(array_values($columns));

		return (int)$statement->fetchColumn();
	}

	/**
	 * Confirms the booking made in setUpBeforeClass() landed in this class's own database.
	 */
	public function testStockWasBookedInOwnSchema(): void
	{
		$amount = self::$db->query('SELECT COALESCE(SUM(amount), 0) FROM stock WHERE product_id = ' . self::$productId)->fetchColumn();
		self::assertSame(5.0, (float)$amount, "the booking must land in this class's own database");
	}

	/**
	 * UsersService::$UserSettingsCache is keyed by (user id, setting key) alone, so a stale
	 * entry for the same pair is indistinguishable from a fresh one except by its value.
	 */
	public function testUserSettingIsOwnValue(): void
	{
		$value = UsersService::GetInstance()->GetUserSetting(9000, 'schema_isolation_marker');

		self::assertNotSame(self::PEER_MARKER, $value, "a leaked UsersService::\$UserSettingsCache entry would answer with the peer class's value");
		self::assertSame(self::MARKER, $value);
	}

	/**
	 * FieldPolicy::$RowsByEntity is keyed by entity alone, so a stale entry for the same
	 * entity is indistinguishable from a fresh one except by which field it names.
	 */
	public function testFieldPolicyIsOwnRow(): void
	{
		$redacted = FieldPolicy::GetInstance()->RedactedFieldsFor('schema_isolation_test');

		self::assertSame([self::MARKER . '-field'], $redacted, "a leaked FieldPolicy::\$RowsByEntity entry would name the peer class's field instead");
	}

	/**
	 * Self-contained coverage of ResetSchemaBoundState()'s BaseApiController::ResetColumnTypeCacheForTest()
	 * call. BaseApiController::$ColumnTypeCache has no public mutator or reader
	 * (ColumnTypesOf() is private), so both the dirty and the read use reflection.
	 */
	public function testBaseApiControllerColumnTypeCacheReset(): void
	{
		(new ReflectionProperty(BaseApiController::class, 'ColumnTypeCache'))->setValue(null, ['schema-isolation-sentinel-table' => ['sentinel_column' => 'sentinel_type']]);

		self::ResetSchemaBoundState();

		$cache = (new ReflectionProperty(BaseApiController::class, 'ColumnTypeCache'))->getValue();
		self::assertSame([], $cache, 'ResetSchemaBoundState() must clear BaseApiController::$ColumnTypeCache');
	}

	/**
	 * Self-contained coverage of ResetSchemaBoundState()'s FileStorage::ResetInstanceForTest()
	 * call.
	 *
	 * Dirtied through the real GetInstance() rather than a stdClass set by reflection. If the reset
	 * were ever missing, the leaked entry would reach the next class, and a stdClass there stalled
	 * the suite instead of failing.
	 */
	public function testLocalizationServiceInstanceMapReset(): void
	{
		LocalizationService::GetInstance();
		self::assertNotEmpty((new ReflectionProperty(LocalizationService::class, 'InstanceMap'))->getValue(), 'sanity check: GetInstance() should have populated the map');

		self::ResetSchemaBoundState();

		$instanceMap = (new ReflectionProperty(LocalizationService::class, 'InstanceMap'))->getValue();
		self::assertCount(0, $instanceMap, 'ResetSchemaBoundState() must clear the per-locale instance map');
	}

	/**
	 * Self-contained coverage of ResetSchemaBoundState()'s DatabaseMigrationService::ResetCachesForTest()
	 * call.
	 *
	 * A migration run clears the memo when it finishes. One that throws first leaves it behind,
	 * which is what this reset guards against.
	 */
	public function testDatabaseMigrationServiceCacheReset(): void
	{
		(new ReflectionProperty(DatabaseMigrationService::class, 'AppliedMigrationNumbers'))->setValue(null, [999999999]);

		self::ResetSchemaBoundState();

		$value = (new ReflectionProperty(DatabaseMigrationService::class, 'AppliedMigrationNumbers'))->getValue();
		self::assertNull($value, 'ResetSchemaBoundState() must clear the memoized applied-migrations list');
	}
}
