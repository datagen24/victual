<?php

namespace Victual\Tests\Pgsql;

use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Victual\Services\ApiKeyService;
use Victual\Services\Database\DomainRefusal;
use Victual\Services\Database\DomainResult;
use Victual\Services\Database\NativeOperationBackstop;
use Victual\Tests\Support\PgsqlSchemaTestCase;
use Victual\Tests\Support\Subprocess;

/**
 * Regression coverage for issue #515 (audit finding M15): DELETE /api/objects/{entity}/{id}
 * for an object another row still references answered 500, because
 * GenericEntityApiController::DeleteObject() only special-cased one specific foreign key
 * (locations.id via stock.location_id) and rethrew every other \PDOException uncaught,
 * reaching ExceptionController as an unclassified server fault.
 *
 * This runs at the httpboot phase (through request-subprocess-helper.php, the same harness
 * StockConcurrencyTest.php and #527's ComposedOperationAtomicityTest.php use) rather than by
 * calling GenericEntityApiController::DeleteObject() directly, because the defect is
 * specifically about what happens to an *uncaught* exception - a direct controller call
 * would just let a \PDOException escape the test method itself rather than exercising the
 * real routing/error-middleware pipeline (Slim's error middleware -> ExceptionController)
 * that turns an uncaught throwable into the 500 this issue is about. Only a real request
 * through the application's own bootstrap can show that symptom, and the fix, at all.
 *
 * Every case covers a distinct, *actually enforced* foreign key - confirmed by reading
 * db/pgsql/baseline/01_tables.sql and every migration, not assumed - so this exercises the
 * fix's "any entity" generality:
 *
 * - product_location_min_stock.product_id REFERENCES products(id) (migrations/0276.pgsql.sql)
 * - product_location_min_stock.location_id REFERENCES locations(id) (migrations/0276.pgsql.sql)
 * - locations.storage_class_id REFERENCES storage_classes(id) (migrations/0274.pgsql.php)
 * - locations.tare_qu_id REFERENCES quantity_units(id) (migrations/0276.pgsql.sql)
 *
 * What is deliberately not covered here: the audit's own list also named "quantity unit /
 * product group referenced by products" (products.location_id/qu_id_purchase/qu_id_stock/
 * qu_id_consume/qu_id_price, products.product_group_id). At the time this was written, none
 * of those columns carried a FOREIGN KEY anywhere in the schema, so deleting a location,
 * quantity unit or product group a product depended on succeeded and left a dangling
 * reference rather than raising a \PDOException at all.
 *
 * Issue #552 (D4, #487 remediation) resolved that for all six via migrations/0295.pgsql.sql -
 * a plain foreign key on every one of them, no repair step (see that migration's own header
 * comment for why: the migration system is one-time and runs on a fresh install, so the only
 * route by which a dangling reference reaches these columns is
 * `bin/victual-db-import`, validated separately by
 * `DatabaseImporter::AssertProductReferences()`). Those six cases are covered by
 * tests/Pgsql/ProductReferenceIntegrityTest.php, in this same shape.
 */
class ReferenceRefusalTest extends PgsqlSchemaTestCase
{
	private const USER_ID = 9700;

	private static PDO $db;
	private static string $apiKey = '';

	/**
	 * Creates the caller user with MASTER_DATA_EDIT and issues it a default API key for the
	 * subprocess requests.
	 */
	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();

		self::$db = self::Pdo();

		self::$db->exec("INSERT INTO users(id, username, password) VALUES (" . self::USER_ID . ", 'reference-refusal-caller', 'fixture')");
		self::$db->exec('INSERT INTO user_permissions (user_id, permission_id) SELECT ' . self::USER_ID . " , id FROM permission_hierarchy WHERE name = 'MASTER_DATA_EDIT'");

		self::$apiKey = bin2hex(random_bytes(25));
		$statement = self::$db->prepare('INSERT INTO api_keys (api_key, key_hint, user_id, expires, key_type) '
			. "VALUES (?, ?, ?, now() + interval '30 days', ?)");
		$statement->execute([
			ApiKeyService::HashKey(self::$apiKey),
			substr(self::$apiKey, -4),
			self::USER_ID,
			ApiKeyService::API_KEY_TYPE_DEFAULT
		]);
	}

	// ------------------------------------------------------------------------------
	// Helpers
	// ------------------------------------------------------------------------------

	/** Inserts one row built from the column map and returns the new id. */
	private static function insertRow(string $table, array $columns): int
	{
		$names = implode(', ', array_keys($columns));
		$placeholders = implode(', ', array_fill(0, count($columns), '?'));
		$statement = self::$db->prepare("INSERT INTO $table ($names) VALUES ($placeholders) RETURNING id");
		$statement->execute(array_values($columns));

		return (int)$statement->fetchColumn();
	}

	/** labels has no id column - migrations/0269.pgsql.sql's primary key is uid, supplied by the caller. */
	private static function insertLabel(array $columns): void
	{
		$names = implode(', ', array_keys($columns));
		$placeholders = implode(', ', array_fill(0, count($columns), '?'));
		$statement = self::$db->prepare("INSERT INTO labels ($names) VALUES ($placeholders)");
		$statement->execute(array_values($columns));
	}

	/**
	 * Inserts a product at the given location with quantity unit 2 as purchase and stock unit, and
	 * returns its id.
	 */
	private static function insertProduct(string $name, int $locationId): int
	{
		return self::insertRow('products', [
			'name' => $name,
			'location_id' => $locationId,
			'qu_id_purchase' => 2,
			'qu_id_stock' => 2,
		]);
	}

	/** Returns whether a row with the given id is still present in the table. */
	private static function rowExists(string $table, int $id): bool
	{
		$statement = self::$db->prepare("SELECT count(*) FROM $table WHERE id = ?");
		$statement->execute([$id]);

		return (int)$statement->fetchColumn() > 0;
	}

	/**
	 * DELETE /api/objects/{entity}/{id} through the real application bootstrap - see class
	 * docblock for why this cannot be a direct controller call. Mirrors
	 * ComposedOperationAtomicityTest::requestWithInfluxEnabled(), minus the InfluxDB flag this
	 * fix has no use for.
	 *
	 * @return array{status: int, body?: string, stderr: string}
	 */
	private static function delete(string $entity, int $objectId, bool $logErrors = false): array
	{
		$spec = [
			'method' => 'DELETE',
			'path' => '/api/objects/' . $entity . '/' . $objectId,
			'logErrors' => $logErrors,
			'headers' => ['VICTUAL-API-KEY' => self::$apiKey],
		];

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

		$finished = Subprocess::Completed(Subprocess::run([PHP_BINARY, __DIR__ . '/request-subprocess-helper.php', base64_encode(json_encode($spec))], $env));
		$output = $finished['stdout'];
		$errors = $finished['stderr'];

		$start = strrpos($output, '{"status"');
		$result = $start === false ? null : json_decode(substr($output, $start), true);
		self::assertIsArray($result, "the request helper printed no JSON. stdout: $output\nstderr: $errors");
		$result['stderr'] = $errors;

		return $result;
	}

	/** The entity-list dialog displays this message verbatim. */
	private function assertOrdinaryReferenceRefusal(array $result, string $message): void
	{
		self::assertSame(400, $result['status'], "$message: expected 400, got {$result['status']} (body: {$result['body']}, stderr: {$result['stderr']})");

		$body = json_decode((string)$result['body'], true);
		self::assertIsArray($body, "$message: response body must be JSON");
		self::assertSame(
			['error_message' => 'Object is still referenced by other objects; remove those references before deleting it'],
			$body,
			"$message: must carry the fixed, actionable refusal message - not driver text, and not any other wording"
		);
	}

	private static function assertDeleteBackstop(array $result): void
	{
		$log = array_values(array_filter(explode("\n", $result['stderr']), fn (string $line) => str_contains($line, 'Database integrity backstop fired')));
		self::assertCount(1, $log);
		$context = json_decode(strstr($log[0], '{'), true, flags: JSON_THROW_ON_ERROR);
		self::assertSame('object.delete', $context['operation']);
		self::assertSame('23503', $context['sqlstate']);
		self::assertSame('VQ006', $context['code']);
		self::assertSame($result['headers']['X-Request-Id'][0], $context['request_id']);
	}

	public static function deferredDeleteEntities(): array
	{
		return [['storage_classes', ['name' => 'Deferred class', 'treats_as_freezer' => 0, 'sort_order' => 999]],
			['locations', ['name' => 'Deferred location']]];
	}

	#[DataProvider('deferredDeleteEntities')]
	public function testADeferredReferenceRefusalRollsBackTheDeletionAtCommit(string $entity, array $fields): void
	{
		$id = self::insertRow($entity, $fields);
		$migrator = self::MigratorPdo();
		$migrator->exec("CREATE FUNCTION deferred_class_reference() RETURNS trigger LANGUAGE plpgsql AS \$\$
			BEGIN RAISE EXCEPTION 'deferred reference' USING ERRCODE = '23503'; END \$\$;
			CREATE CONSTRAINT TRIGGER deferred_class_reference AFTER DELETE ON $entity
			DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION deferred_class_reference()");
		try
		{
			$response = self::delete($entity, $id);
			$this->assertOrdinaryReferenceRefusal($response, 'A reference refusal at commit');
			self::assertDeleteBackstop($response);
			self::assertTrue(self::rowExists($entity, $id));
		}
		finally
		{
			$migrator->exec("DROP TRIGGER deferred_class_reference ON $entity; DROP FUNCTION deferred_class_reference()");
		}
	}

	public function testLocationDeleteRollsBackWritesBeforeARefusalOrInvalidResult(): void
	{
		$location = self::insertRow('locations', ['name' => 'Result rollback location']);
		$migrator = self::MigratorPdo();
		$signature = 'public.delete_location(integer,boolean)';
		$original = $migrator->query("SELECT pg_get_functiondef('$signature'::regprocedure)")->fetchColumn();
		$stock = "(false, 'VQ002', '{}'::jsonb, NULL)";
		$success = "(true, NULL, '{}'::jsonb, 'true'::jsonb)";
		$invalid = 'The database returned an invalid domain operation result';
		$cases = [
			'refusal after a write' => [$stock, 400, 'Location has stock; move or consume it before deleting the location'],
			'unknown refusal' => ["(false, 'VQ999', '{}'::jsonb, NULL)", 500, $invalid],
			'context array' => ["(false, 'VQ002', '[]'::jsonb, NULL)", 500, $invalid],
			'unknown context property' => ["(false, 'VQ002', '{\"id\":1}'::jsonb, NULL)", 500, $invalid],
			'refusal with a payload' => ["(false, 'VQ002', '{}'::jsonb, 'null'::jsonb)", 500, $invalid],
			'unknown ok flag' => ["(NULL, NULL, '{}'::jsonb, 'true'::jsonb)", 500, $invalid],
			'success with a code' => ["(true, 'VQ002', '{}'::jsonb, 'true'::jsonb)", 500, $invalid],
			'check-only result for a delete' => ["(true, NULL, '{}'::jsonb, 'false'::jsonb)", 500, $invalid],
			'wrong payload type' => ["(true, NULL, '{}'::jsonb, '\"true\"'::jsonb)", 500, $invalid],
			'no result' => ['', 500, $invalid],
			'two results' => ["$success, $success", 500, $invalid],
		];
		$migrator->exec("DROP FUNCTION $signature");
		try
		{
			foreach ($cases as $case => [$rows, $status, $message])
			{
				$result = $rows === '' ? '' : "RETURN QUERY SELECT v.ok::boolean, v.code::text, v.context::jsonb, v.payload::jsonb
					FROM (VALUES $rows) AS v(ok, code, context, payload);";
				$migrator->exec("CREATE OR REPLACE FUNCTION public.delete_location(p_location_id integer, p_check_only boolean)
					RETURNS SETOF victual_auth.domain_result LANGUAGE plpgsql SECURITY INVOKER AS \$\$
					BEGIN
						DELETE FROM public.locations WHERE id = p_location_id;
						$result
					END; \$\$");
				$response = self::delete('locations', $location);
				self::assertSame($status, $response['status'], $case . ': ' . $response['body']);
				self::assertSame($message, json_decode($response['body'], true)['error_message'], $case);
				self::assertTrue(self::rowExists('locations', $location), $case);
			}
		}
		finally
		{
			$migrator->exec("DROP FUNCTION IF EXISTS $signature");
			$migrator->exec($original);
		}
	}

	// ------------------------------------------------------------------------------
	// product_location_min_stock.product_id REFERENCES products(id)
	// ------------------------------------------------------------------------------

	/**
	 * Given a product is named by a location's minimum stock, when it is deleted, then the
	 * request answers 400 rather than 500, and both the product and the minimum-stock row are
	 * left exactly as they were. This is the audit's own reproduction (M15 / issue #515).
	 */
	public function testDeletingAProductReferencedByALocationMinimumIsRefused(): void
	{
		$locationId = self::insertRow('locations', ['name' => 'M15 Min Stock Location']);
		$productId = self::insertProduct('M15 Referenced Product', $locationId);
		$minStockId = self::insertRow('product_location_min_stock', [
			'product_id' => $productId,
			'location_id' => $locationId,
			'min_stock_amount' => 1,
		]);

		$result = self::delete('products', $productId);

		$this->assertOrdinaryReferenceRefusal($result, 'Deleting a product referenced by product_location_min_stock');
		self::assertDeleteBackstop($result);
		self::assertTrue(self::rowExists('products', $productId), 'The product must survive the refused delete');
		self::assertTrue(self::rowExists('product_location_min_stock', $minStockId), 'The referencing row must be untouched');
	}

	public function testAnOlderHostKeepsItsDeleteRefusalWhileTwoRegistryVersionsAreInstalled(): void
	{
		$class = self::insertRow('storage_classes', ['name' => 'Registry overlap', 'treats_as_freezer' => 0, 'sort_order' => 999]);
		self::insertRow('locations', ['name' => 'Registry overlap shelf', 'storage_class_id' => $class]);
		$migrator = self::MigratorPdo();
		$migrator->exec("INSERT INTO victual_auth.error_registry_versions VALUES (2);
			INSERT INTO victual_auth.error_registry (version, code, error_key, category, http_status, message_template, backstop_message)
				VALUES (2, 'VQ006', 'object.referenced', 'integrity', 409, 'Version two delete', 'Version two delete');
			INSERT INTO victual_auth.native_error_registry VALUES (2, 'object.delete', '23503', 'VQ006')");
		try
		{
			$this->assertOrdinaryReferenceRefusal(self::delete('storage_classes', $class), 'The version-one host during a rolling upgrade');
			self::assertTrue(self::rowExists('storage_classes', $class));
		}
		finally
		{
			$migrator->exec('DELETE FROM victual_auth.native_error_registry WHERE version = 2;
				DELETE FROM victual_auth.error_registry WHERE version = 2;
				DELETE FROM victual_auth.error_registry_versions WHERE version = 2');
		}
	}

	public function testAHostWithoutItsRegistryVersionReportsACorrelatedDeploymentError(): void
	{
		$class = self::insertRow('storage_classes', ['name' => 'Incompatible registry', 'treats_as_freezer' => 0, 'sort_order' => 999]);
		self::insertRow('locations', ['name' => 'Incompatible registry shelf', 'storage_class_id' => $class]);
		$migrator = self::MigratorPdo();
		$moveVersion = static function (int $from, int $to) use ($migrator): void
		{
			$migrator->exec("INSERT INTO victual_auth.error_registry_versions VALUES ($to);
				INSERT INTO victual_auth.error_registry
					SELECT $to, code, error_key, category, http_status, wire_error, message_template, context_schema, backstop_message
					FROM victual_auth.error_registry WHERE version = $from;
				INSERT INTO victual_auth.native_error_registry
					SELECT $to, operation, sqlstate, code FROM victual_auth.native_error_registry WHERE version = $from;
				DELETE FROM victual_auth.native_error_registry WHERE version = $from;
				DELETE FROM victual_auth.error_registry WHERE version = $from;
				DELETE FROM victual_auth.error_registry_versions WHERE version = $from");
		};
		$moveVersion(1, 2);
		try
		{
			// The shared DELETE handler must authorize the entity before looking up either registry.
			// This caller may delete locations. That grant must not authorize other kinds of deletion.
			foreach ([
				'shopping_lists' => 'SHOPPING_LISTS_DELETE',
				'recipes' => 'RECIPES_DELETE',
				'meal_plan' => 'MEAL_PLAN_ENTRIES_DELETE',
				'equipment' => 'EQUIPMENT_DELETE',
			] as $entity => $permission)
			{
				$denied = self::delete($entity, $class);
				self::assertSame(403, $denied['status'], $entity);
				self::assertSame(['error_message' => 'Permission missing: ' . $permission], json_decode($denied['body'], true), $entity);
			}

			$missing = self::delete('locations', 2147483647);
			self::assertSame(404, $missing['status']);
			self::assertSame(['error_message' => 'Object not found'], json_decode($missing['body'], true));

			$response = self::delete('storage_classes', $class, logErrors: true);
			self::assertSame(500, $response['status']);
			$message = 'The database error registry is incompatible with this host';
			self::assertSame($message, json_decode($response['body'], true)['error_message']);
			self::assertStringContainsString($message, $response['stderr']);
			self::assertStringContainsString($response['headers']['X-Request-Id'][0], $response['stderr']);
			self::assertTrue(self::rowExists('storage_classes', $class));
		}
		finally
		{
			$moveVersion(2, 1);
		}
	}

	public function testAHostBeforeTheRegistryMigrationReportsADeploymentFailure(): void
	{
		$migrator = self::MigratorPdo();
		$migrator->beginTransaction();
		try
		{
			$migrator->exec('ALTER TABLE victual_auth.native_error_registry RENAME TO saved_native_error_registry');
			NativeOperationBackstop::ForObjectDelete($migrator);
			self::fail('The missing registry was accepted');
		}
		catch (\Error $error)
		{
			self::assertSame('The database error registry is incompatible with this host', $error->getMessage());
			self::assertInstanceOf(PDOException::class, $error->getPrevious());
			self::assertSame('42P01', $error->getPrevious()->getCode());
		}
		finally
		{
			$migrator->rollBack();
		}
	}

	public function testCreatedEntityIdsMustBeSignedIntegers(): void
	{
		$mapping = DomainResult::ForFiniteNumber(self::$db);
		$row = ['ok' => true, 'code' => null, 'context' => '{}'];
		foreach ([-2147483648, -1, 0, 1, 2147483647] as $id)
		{
			self::assertSame($id, $mapping->RequireEntityId([['payload' => (string)$id] + $row]));
		}
		foreach (['-2147483649', '2147483648', '1.0', '"1"', 'false', 'null', null] as $payload)
		{
			try
			{
				$mapping->RequireEntityId([['payload' => $payload] + $row]);
				self::fail('The created entity id must be a signed integer');
			}
			catch (\Error $error)
			{
				self::assertSame('The database returned an invalid domain operation result', $error->getMessage());
			}
		}
	}

	private static function assertConversionRefusal(DomainRefusal $refusal, string $subject): void
	{
		self::assertSame(400, $refusal->getCode());
		self::assertNull($refusal->wireError);
		self::assertSame("This quantity unit conversion would make $subject too large or too small to use: every conversion factor, including one reached through other conversions, and its inverse must be between 2^-1022 and 2^1022", $refusal->getMessage());
	}

	public static function conversionChainRefusals(): array
	{
		return [
			'unit names supplied for display' => ['VQ952', ['from_unit' => '"Cuillère\n{to_unit}"', 'to_unit' => 'Crate {from_unit}'],
				'the conversion from "Cuillère\n{to_unit}" to Crate {from_unit}'],
			'minimum imported product id' => ['VQ953', ['product_id' => -2147483648, 'to_unit' => 'Tray', 'from_unit' => 'Scoop {product_id}'],
				'the conversion from Scoop {product_id} to Tray for product -2147483648'],
			'zero product id' => ['VQ953', ['from_unit' => 'Cup', 'to_unit' => 'Tray', 'product_id' => 0],
				'the conversion from Cup to Tray for product 0'],
			'maximum product id' => ['VQ953', ['from_unit' => 'Cup', 'to_unit' => 'Tray', 'product_id' => 2147483647],
				'the conversion from Cup to Tray for product 2147483647'],
			'unnamed chain' => ['VQ955', [], 'a conversion it is chained with'],
		];
	}

	#[DataProvider('conversionChainRefusals')]
	public function testConversionDeleteRendersItsRegisteredRefusal(string $code, array $context, string $subject): void
	{
		$mapping = DomainResult::ForConversionDelete(self::$db);
		try
		{
			$mapping->RequireBooleanPayload([['ok' => false, 'code' => $code, 'context' => json_encode((object)$context, JSON_THROW_ON_ERROR), 'payload' => null]], true);
			self::fail('The database refused the deletion');
		}
		catch (DomainRefusal $refusal)
		{
			self::assertConversionRefusal($refusal, $subject);
		}
	}

	public static function conversionCreateAndUpdateRefusals(): array
	{
		return self::conversionChainRefusals() + ['direct factor' => ['VQ954', [], 'its own factor']];
	}

	#[DataProvider('conversionCreateAndUpdateRefusals')]
	public function testConversionCreateRendersItsRegisteredRefusal(string $code, array $context, string $subject): void
	{
		$mapping = DomainResult::ForConversionCreate(self::$db);
		try
		{
			$mapping->RequireEntityId([['ok' => false, 'code' => $code, 'context' => json_encode((object)$context, JSON_THROW_ON_ERROR), 'payload' => null]]);
			self::fail('The database refused the creation');
		}
		catch (DomainRefusal $refusal)
		{
			self::assertConversionRefusal($refusal, $subject);
		}
	}

	#[TestWith(['VQ954', '{"from_unit":"Cup"}'])]
	#[TestWith(['VQ953', '{"from_unit":"Cup","to_unit":"Tray","product_id":"0"}'])]
	#[TestWith(['VQ001', '{}'])]
	public function testConversionCreateRejectsAnInvalidRefusal(string $code, string $context): void
	{
		$mapping = DomainResult::ForConversionCreate(self::$db);
		$this->expectException(\Error::class);
		$this->expectExceptionMessage('The database returned an invalid domain operation result');
		$mapping->RequireEntityId([['ok' => false, 'code' => $code, 'context' => $context, 'payload' => null]]);
	}

	#[DataProvider('conversionCreateAndUpdateRefusals')]
	public function testConversionUpdateRendersItsRegisteredRefusal(string $code, array $context, string $subject): void
	{
		$mapping = DomainResult::ForConversionUpdate(self::$db);
		try
		{
			$mapping->RequireBooleanPayload([['ok' => false, 'code' => $code, 'context' => json_encode((object)$context, JSON_THROW_ON_ERROR), 'payload' => null]], true);
			self::fail('The database refused the update');
		}
		catch (DomainRefusal $refusal)
		{
			self::assertConversionRefusal($refusal, $subject);
		}
	}

	#[TestWith(['VQ954', '{"from_unit":"Cup"}'])]
	#[TestWith(['VQ953', '{"from_unit":"Cup","to_unit":"Tray","product_id":"0"}'])]
	#[TestWith(['VQ001', '{}'])]
	public function testConversionUpdateRejectsAnInvalidRefusal(string $code, string $context): void
	{
		$mapping = DomainResult::ForConversionUpdate(self::$db);
		$this->expectException(\Error::class);
		$this->expectExceptionMessage('The database returned an invalid domain operation result');
		$mapping->RequireBooleanPayload([['ok' => false, 'code' => $code, 'context' => $context, 'payload' => null]], true);
	}

	#[DataProvider('conversionCreateAndUpdateRefusals')]
	public function testBarcodeConversionRendersItsRegisteredRefusal(string $code, array $context, string $subject): void
	{
		$mapping = DomainResult::ForBarcodeConversion(self::$db);
		try
		{
			$mapping->RequireBooleanPayload([['ok' => false, 'code' => $code, 'context' => json_encode((object)$context, JSON_THROW_ON_ERROR), 'payload' => null]], true);
			self::fail('The database refused the barcode conversion');
		}
		catch (DomainRefusal $refusal)
		{
			self::assertConversionRefusal($refusal, $subject);
		}
	}

	#[TestWith(['VQ954', '{"from_unit":"Cup"}'])]
	#[TestWith(['VQ953', '{"from_unit":"Cup","to_unit":"Tray","product_id":"0"}'])]
	#[TestWith(['VQ001', '{}'])]
	public function testBarcodeConversionRejectsAnInvalidRefusal(string $code, string $context): void
	{
		$mapping = DomainResult::ForBarcodeConversion(self::$db);
		$this->expectException(\Error::class);
		$this->expectExceptionMessage('The database returned an invalid domain operation result');
		$mapping->RequireEntityId([['ok' => false, 'code' => $code, 'context' => $context, 'payload' => null]]);
	}

	public static function invalidConversionDeleteResults(): array
	{
		return [
			'insert or edit code' => ['VQ954', '{}'],
			'malformed JSON' => ['VQ952', '{'],
			'absent context' => ['VQ952', null],
			'missing source' => ['VQ952', '{"to_unit":"Tray"}'],
			'non-string destination' => ['VQ952', '{"from_unit":"Cup","to_unit":3}'],
			'product attached to global units' => ['VQ952', '{"from_unit":"Cup","to_unit":"Tray","product_id":7}'],
			'product missing' => ['VQ953', '{"from_unit":"Cup","to_unit":"Tray"}'],
			'product is a string' => ['VQ953', '{"from_unit":"Cup","to_unit":"Tray","product_id":"7"}'],
			'product is fractional' => ['VQ953', '{"from_unit":"Cup","to_unit":"Tray","product_id":1.5}'],
			'product below int32' => ['VQ953', '{"from_unit":"Cup","to_unit":"Tray","product_id":-2147483649}'],
			'product above int32' => ['VQ953', '{"from_unit":"Cup","to_unit":"Tray","product_id":2147483648}'],
			'chain has fields' => ['VQ955', '{"from_unit":"Cup"}'],
			'chain has an array' => ['VQ955', '[]'],
			'refusal with a JSON null payload' => ['VQ955', '{}', 'null'],
			'success with a false payload' => [null, '{}', 'false'],
		];
	}

	#[DataProvider('invalidConversionDeleteResults')]
	public function testConversionDeleteRejectsAnInvalidResult(?string $code, ?string $context, ?string $payload = null): void
	{
		$mapping = DomainResult::ForConversionDelete(self::$db);
		$this->expectException(\Error::class);
		$this->expectExceptionMessage('The database returned an invalid domain operation result');
		$mapping->RequireBooleanPayload([['ok' => $code === null, 'code' => $code, 'context' => $context, 'payload' => $payload]], true);
	}

	public static function incompatibleConversionDeleteMappings(): array
	{
		return [
			'missing units entry' => ["DELETE FROM victual_auth.error_registry WHERE version = 1 AND code = 'VQ952'"],
			'missing product entry' => ["DELETE FROM victual_auth.error_registry WHERE version = 1 AND code = 'VQ953'"],
			'missing chain entry' => ["DELETE FROM victual_auth.error_registry WHERE version = 1 AND code = 'VQ955'"],
			'wrong key' => ["UPDATE victual_auth.error_registry SET error_key = 'other' WHERE version = 1 AND code = 'VQ953'"],
			'wrong category' => ["UPDATE victual_auth.error_registry SET category = 'integrity' WHERE version = 1 AND code = 'VQ952'"],
			'wrong status' => ["UPDATE victual_auth.error_registry SET http_status = 409 WHERE version = 1 AND code = 'VQ955'"],
			'wrong wire error' => ["UPDATE victual_auth.error_registry SET wire_error = 'other' WHERE version = 1 AND code = 'VQ952'"],
			'wrong schema' => ["UPDATE victual_auth.error_registry SET context_schema = DEFAULT WHERE version = 1 AND code = 'VQ952'"],
			'substitution repeated' => ["UPDATE victual_auth.error_registry SET message_template = '{to_unit} {from_unit} {to_unit}' WHERE version = 1 AND code = 'VQ952'"],
			'substitution missing' => ["UPDATE victual_auth.error_registry SET message_template = '{to_unit} {from_unit}' WHERE version = 1 AND code = 'VQ953'"],
			'unexpected substitution' => ["UPDATE victual_auth.error_registry SET message_template = '{extra}' WHERE version = 1 AND code = 'VQ955'"],
			'blank backstop' => ["UPDATE victual_auth.error_registry SET backstop_message = '  ' WHERE version = 1 AND code = 'VQ952'"],
			'dynamic backstop' => ["UPDATE victual_auth.error_registry SET backstop_message = '{to_unit}' WHERE version = 1 AND code = 'VQ952'"],
			'unexpected backstop' => ["UPDATE victual_auth.error_registry SET backstop_message = 'wrong' WHERE version = 1 AND code = 'VQ953'"],
		];
	}

	#[DataProvider('incompatibleConversionDeleteMappings')]
	public function testConversionDeleteRequiresAllThreeCompatibleVersionOneEntries(string $change): void
	{
		$db = self::MigratorPdo();
		$db->beginTransaction();
		try
		{
			$db->exec("INSERT INTO victual_auth.error_registry_versions VALUES (2);
				INSERT INTO victual_auth.error_registry
					SELECT 2, code, error_key, category, http_status, wire_error, message_template, context_schema, backstop_message
					FROM victual_auth.error_registry WHERE version = 1 AND code IN ('VQ952', 'VQ953', 'VQ955')");
			$mapping = DomainResult::ForConversionDelete($db);
			$mapping->RequireBooleanPayload([['ok' => true, 'code' => null, 'context' => '{}', 'payload' => 'true']], true);
			$db->exec($change);
			$this->expectException(\Error::class);
			$this->expectExceptionMessage('The database error registry is incompatible with this host');
			DomainResult::ForConversionDelete($db);
		}
		finally
		{
			$db->rollBack();
		}
	}

	#[TestWith(['VQ952'])]
	#[TestWith(['VQ953'])]
	#[TestWith(['VQ954'])]
	#[TestWith(['VQ955'])]
	public function testConversionWritesWithAFactorRequireEveryVersionOneEntry(string $code): void
	{
		$db = self::MigratorPdo();
		$db->beginTransaction();
		try
		{
			$db->exec("INSERT INTO victual_auth.error_registry_versions VALUES (2);
				INSERT INTO victual_auth.error_registry
					SELECT 2, code, error_key, category, http_status, wire_error, message_template, context_schema, backstop_message
					FROM victual_auth.error_registry WHERE version = 1 AND code IN ('VQ952', 'VQ953', 'VQ954', 'VQ955')");
			$create = DomainResult::ForConversionCreate($db);
			$update = DomainResult::ForConversionUpdate($db);
			$barcode = DomainResult::ForBarcodeConversion($db);
			self::assertSame(0, $barcode->RequireEntityId([['ok' => true, 'code' => null, 'context' => '{}', 'payload' => '0']]));
			self::assertSame(0, $create->RequireEntityId([['ok' => true, 'code' => null, 'context' => '{}', 'payload' => '0']]));
			$update->RequireBooleanPayload([['ok' => true, 'code' => null, 'context' => '{}', 'payload' => 'true']], true);
			$db->prepare('DELETE FROM victual_auth.error_registry WHERE version = 1 AND code = ?')->execute([$code]);
			if ($code === 'VQ954')
			{
				DomainResult::ForConversionDelete($db);
			}
			foreach ([DomainResult::ForConversionCreate(...), DomainResult::ForConversionUpdate(...), DomainResult::ForBarcodeConversion(...)] as $loadMapping)
			{
				try
				{
					$loadMapping($db);
					self::fail("The host accepted a registry without version one of $code");
				}
				catch (\Error $error)
				{
					self::assertSame('The database error registry is incompatible with this host', $error->getMessage());
				}
			}
		}
		finally
		{
			$db->rollBack();
		}
	}

	public static function conversionBackstops(): array
	{
		return [
			'raised range backstop' => ['VQ952', ['status' => 400, 'message' => 'Fixed conversion backstop', 'error' => null]],
			'foreign key uses its own mapping' => ['23503', null],
		];
	}

	#[DataProvider('conversionBackstops')]
	public function testConversionOperationsUseOnlyTheirBackstopHeldBeforeTheTransactionFailed(string $sqlstate, ?array $expected): void
	{
		$db = self::MigratorPdo();
		$db->beginTransaction();
		try
		{
			$db->exec("UPDATE victual_auth.error_registry SET backstop_message = 'Fixed conversion backstop' WHERE version = 1 AND code = 'VQ952'");
			$delete = DomainResult::ForConversionDelete($db);
			$create = DomainResult::ForConversionCreate($db);
			$update = DomainResult::ForConversionUpdate($db);
			$barcode = DomainResult::ForBarcodeConversion($db);
			$db->exec("DO \$\$ BEGIN RAISE EXCEPTION 'Conversion diagnostic' USING ERRCODE = '$sqlstate'; END \$\$");
			self::fail('The statement should raise a database error');
		}
		catch (PDOException $exception)
		{
			self::assertSame($sqlstate, $exception->errorInfo[0]);
			self::assertSame($expected, $delete->ForException($exception));
			self::assertSame($expected, $create->ForException($exception));
			self::assertSame($expected, $update->ForException($exception));
			self::assertSame($expected, $barcode->ForException($exception));
		}
		finally
		{
			$db->rollBack();
		}
	}

	public static function invalidFiniteResults(): array
	{
		return [
			'empty' => ['{}'],
			'null' => [null],
			'unexpected column' => ['{"column":"price"}'],
			'product column in a storage class refusal' => ['{"column":"calories"}'],
			'wrong type' => ['{"column":true}'],
			'unknown parameter' => ['{"column":"max_temp_c","extra":0}'],
			'wrong code' => ['{"column":"min_temp_c"}', 'VQ001'],
			'refusal with a payload' => ['{"column":"min_temp_c"}', 'VQ003', 'true'],
			'success with context' => ['{"column":"max_temp_c"}', null, 'true'],
		];
	}

	#[DataProvider('invalidFiniteResults')]
	public function testFiniteRefusalAcceptsOnlyTheDeclaredColumnContext(?string $context, ?string $code = 'VQ003', ?string $payload = null): void
	{
		$mapping = DomainResult::ForFiniteNumber(self::$db);
		$this->expectException(\Error::class);
		$this->expectExceptionMessage('The database returned an invalid domain operation result');
		$mapping->RequireBooleanPayload([['ok' => $code === null, 'code' => $code, 'context' => $context, 'payload' => $payload]], true);
	}

	public function testProductNumericRefusalRejectsAStorageClassColumn(): void
	{
		$mapping = DomainResult::ForProductNumbers(self::$db);
		$this->expectException(\Error::class);
		$this->expectExceptionMessage('The database returned an invalid domain operation result');
		$mapping->RequireBooleanPayload([['ok' => false, 'code' => 'VQ003', 'context' => '{"column":"min_temp_c"}', 'payload' => null]], true);
	}

	public static function incompatibleFiniteMappings(): array
	{
		return [
			'empty schema' => ["context_schema = DEFAULT"],
			'no substitution' => ["message_template = 'Invalid number'"],
			'wrong substitution' => ["message_template = 'The {field} is invalid'"],
			'repeated substitution' => ["message_template = '{column} {column}'"],
		];
	}

	#[DataProvider('incompatibleFiniteMappings')]
	public function testFiniteMappingRequiresOneColumnAndOneSubstitution(string $change): void
	{
		$migrator = self::MigratorPdo();
		$migrator->beginTransaction();
		try
		{
			$migrator->exec("UPDATE victual_auth.error_registry SET $change WHERE version = 1 AND code = 'VQ003'");
			$this->expectException(\Error::class);
			$this->expectExceptionMessage('The database error registry is incompatible with this host');
			DomainResult::ForFiniteNumber($migrator);
		}
		finally
		{
			$migrator->rollBack();
		}
	}

	public function testLocationDeleteRejectsAnIncompatibleValidationMappingBeforeItDeletes(): void
	{
		$id = self::insertRow('locations', ['name' => 'Incompatible location delete mapping']);
		$migrator = self::MigratorPdo();
		$migrator->exec("UPDATE victual_auth.error_registry SET context_schema = '{\"type\":\"array\"}' WHERE version = 1 AND code = 'VQ002'");
		try
		{
			$response = self::delete('locations', $id);
			self::assertSame(500, $response['status']);
			self::assertSame('The database error registry is incompatible with this host', json_decode($response['body'], true)['error_message']);
			self::assertTrue(self::rowExists('locations', $id));
		}
		finally
		{
			$migrator->exec("UPDATE victual_auth.error_registry SET context_schema = DEFAULT WHERE version = 1 AND code = 'VQ002'");
		}
	}

	public function testLocationDeleteReportsMissingRegistryAndPreservesOtherDatabaseErrors(): void
	{
		$migrator = self::MigratorPdo();
		$migrator->beginTransaction();
		try
		{
			$migrator->exec('ALTER TABLE victual_auth.error_registry RENAME TO saved_error_registry');
			DomainResult::ForLocationDelete($migrator);
			self::fail('Missing error registry');
		}
		catch (\Error $error)
		{
			self::assertSame('The database error registry is incompatible with this host', $error->getMessage());
			self::assertInstanceOf(PDOException::class, $error->getPrevious());
			self::assertSame('42P01', $error->getPrevious()->getCode());
		}
		finally
		{
			$migrator->rollBack();
		}

		$migrator->beginTransaction();
		self::$db->beginTransaction();
		try
		{
			$migrator->exec('LOCK TABLE victual_auth.error_registry IN ACCESS EXCLUSIVE MODE');
			self::$db->exec("SET LOCAL lock_timeout = '100ms'");
			DomainResult::ForLocationDelete(self::$db);
			self::fail('The exception raised while reading the registry should be preserved');
		}
		catch (PDOException $exception)
		{
			self::assertSame('55P03', $exception->getCode());
		}
		finally
		{
			self::$db->rollBack();
			$migrator->rollBack();
		}
	}

	public function testARegistryReadLockTimeoutKeepsItsNativeException(): void
	{
		$migrator = self::MigratorPdo();
		$migrator->beginTransaction();
		self::$db->beginTransaction();
		try
		{
			$migrator->exec('LOCK TABLE victual_auth.native_error_registry IN ACCESS EXCLUSIVE MODE');
			self::$db->exec("SET LOCAL lock_timeout = '100ms'");
			NativeOperationBackstop::ForObjectDelete(self::$db);
			self::fail('The registry read should be blocked by the other transaction');
		}
		catch (PDOException $exception)
		{
			self::assertSame('55P03', $exception->getCode());
		}
		finally
		{
			self::$db->rollBack();
			$migrator->rollBack();
		}
	}

	public function testAChangedLinkMappingCannotRenderARefusalForVersionOne(): void
	{
		$migrator = self::MigratorPdo();
		foreach ([
			"UPDATE victual_auth.native_error_registry SET sqlstate = '23503' WHERE version = 1 AND operation = 'consumption.event.link'",
			"UPDATE victual_auth.native_error_registry SET code = 'VQ006' WHERE version = 1 AND operation = 'consumption.event.link'",
			"UPDATE victual_auth.error_registry SET error_key = 'other.key' WHERE version = 1 AND code = 'VQ007'",
			"UPDATE victual_auth.error_registry SET category = 'validation' WHERE version = 1 AND code = 'VQ007'",
			"UPDATE victual_auth.error_registry SET wire_error = NULL WHERE version = 1 AND code = 'VQ007'",
		] as $change)
		{
			$migrator->beginTransaction();
			try
			{
				self::assertSame(1, $migrator->exec($change));
				NativeOperationBackstop::ForConsumptionLink($migrator);
				self::fail('An incompatible registry mapping was accepted: ' . $change);
			}
			catch (\Error $error)
			{
				self::assertSame('The database error registry is incompatible with this host', $error->getMessage());
			}
			finally
			{
				$migrator->rollBack();
			}
		}
	}

	public function testARaisedErrorUsesTheFixedRegistryTextHeldBeforeTheTransactionFailed(): void
	{
		$migrator = self::MigratorPdo();
		$migrator->beginTransaction();
		try
		{
			$migrator->exec("UPDATE victual_auth.error_registry SET http_status = 409, message_template = 'Validation template',
				backstop_message = 'Fixed backstop' WHERE version = 1 AND code = 'VQ006'");
			$mapping = NativeOperationBackstop::ForObjectDelete($migrator);
			$migrator->exec("DO \$\$ BEGIN RAISE EXCEPTION 'Diagnostic text' USING ERRCODE = '23503'; END \$\$");
			self::fail('The statement should raise a foreign key violation');
		}
		catch (PDOException $exception)
		{
			self::assertSame(['status' => 409, 'message' => 'Fixed backstop', 'error' => null], $mapping->ForException($exception));
		}
		finally
		{
			$migrator->rollBack();
		}
	}

	public function testConversionDeleteRollsBackABadResultAndADeferredBackstop(): void
	{
		$from = self::insertRow('quantity_units', ['name' => 'Rollback source']);
		$to = self::insertRow('quantity_units', ['name' => 'Rollback target']);
		$id = self::insertRow('quantity_unit_conversions', ['from_qu_id' => $from, 'to_qu_id' => $to, 'factor' => 4]);
		$pair = "SELECT * FROM quantity_unit_conversions WHERE from_qu_id IN ($from, $to) ORDER BY id";
		$before = self::$db->query($pair)->fetchAll(PDO::FETCH_ASSOC);
		self::assertCount(2, $before);

		$migrator = self::MigratorPdo();
		$original = $migrator->query("SELECT pg_get_functiondef('public.delete_quantity_unit_conversion(integer)'::regprocedure)")->fetchColumn();
		$migrator->exec("CREATE OR REPLACE FUNCTION public.delete_quantity_unit_conversion(p_id integer)
			RETURNS victual_auth.domain_result LANGUAGE plpgsql AS \$\$
			BEGIN
				DELETE FROM public.quantity_unit_conversions WHERE id = p_id;
				RETURN (true, NULL, '{}'::jsonb, 'false'::jsonb)::victual_auth.domain_result;
			END;\$\$");
		try
		{
			$response = self::delete('quantity_unit_conversions', $id, logErrors: true);
			self::assertSame(500, $response['status']);
			self::assertStringContainsString('The database returned an invalid domain operation result', $response['stderr']);
			self::assertSame($before, self::$db->query($pair)->fetchAll(PDO::FETCH_ASSOC));
		}
		finally
		{
			$migrator->exec($original);
		}

		$migrator->exec("CREATE FUNCTION fail_conversion_commit() RETURNS trigger LANGUAGE plpgsql AS \$\$
			BEGIN RAISE EXCEPTION 'Private diagnostic' USING ERRCODE = 'VQ952'; END \$\$;
			CREATE CONSTRAINT TRIGGER fail_conversion_commit AFTER DELETE ON quantity_unit_conversions
			DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION fail_conversion_commit()");
		try
		{
			$response = self::delete('quantity_unit_conversions', $id, logErrors: true);
			self::assertSame(400, $response['status']);
			self::assertSame(['error_message' => 'This quantity unit conversion would make a conversion factor too large or too small to use'],
				json_decode($response['body'], true, flags: JSON_THROW_ON_ERROR));
			self::assertStringContainsString('quantity_unit_conversion.delete', $response['stderr']);
			self::assertStringContainsString($response['headers']['X-Request-Id'][0], $response['stderr']);
			self::assertStringNotContainsString('Private diagnostic', $response['stderr']);
			self::assertSame($before, self::$db->query($pair)->fetchAll(PDO::FETCH_ASSOC));
		}
		finally
		{
			$migrator->exec('DROP TRIGGER fail_conversion_commit ON quantity_unit_conversions; DROP FUNCTION fail_conversion_commit()');
		}
	}

	public function testAUniqueViolationDuringDeletionKeepsItsServerError(): void
	{
		$class = self::insertRow('storage_classes', ['name' => 'Unexpected delete error', 'treats_as_freezer' => 0, 'sort_order' => 999]);
		$migrator = self::MigratorPdo();
		$migrator->exec("CREATE FUNCTION fail_class_delete() RETURNS trigger LANGUAGE plpgsql AS \$\$
			BEGIN RAISE EXCEPTION 'unrelated unique violation' USING ERRCODE = '23505'; END \$\$;
			CREATE TRIGGER fail_class_delete BEFORE DELETE ON storage_classes FOR EACH ROW EXECUTE FUNCTION fail_class_delete()");
		try
		{
			$response = self::delete('storage_classes', $class);
			self::assertSame(500, $response['status']);
			self::assertSame('The database rejected this request - check that every value it carries suits the field it is for',
				json_decode($response['body'], true)['error_message']);
			self::assertTrue(self::rowExists('storage_classes', $class));
		}
		finally
		{
			$migrator->exec('DROP TRIGGER fail_class_delete ON storage_classes; DROP FUNCTION fail_class_delete()');
		}
	}

	// ------------------------------------------------------------------------------
	// product_location_min_stock.location_id REFERENCES locations(id)
	// ------------------------------------------------------------------------------

	/**
	 * The same table's other foreign key, in the other direction: a location named by a
	 * minimum-stock row cannot be deleted either, and answers the same documented refusal
	 * rather than 500 - "location (referenced by) products", per the issue's own reference
	 * class list, through the table that actually links the two.
	 */
	public function testDeletingALocationReferencedByAProductLocationMinimumIsRefused(): void
	{
		$locationId = self::insertRow('locations', ['name' => 'M15 Min Stock Location Itself']);
		$productId = self::insertProduct('M15 Product For Location Case', $locationId);
		$minStockId = self::insertRow('product_location_min_stock', [
			'product_id' => $productId,
			'location_id' => $locationId,
			'min_stock_amount' => 1,
		]);

		$result = self::delete('locations', $locationId);

		$this->assertOrdinaryReferenceRefusal($result, 'Deleting a location referenced by product_location_min_stock');
		self::assertTrue(self::rowExists('locations', $locationId), 'The location must survive the refused delete');
		self::assertTrue(self::rowExists('product_location_min_stock', $minStockId), 'The referencing row must be untouched');
	}

	// ------------------------------------------------------------------------------
	// locations.storage_class_id REFERENCES storage_classes(id)
	// ------------------------------------------------------------------------------

	/**
	 * A storage class still assigned to a location cannot be deleted either - a second,
	 * unrelated entity pair covered by the same generic fix, with no per-entity code of its
	 * own.
	 */
	public function testDeletingAStorageClassReferencedByALocationIsRefused(): void
	{
		$classId = self::insertRow('storage_classes', [
			'name' => 'M15 Referenced Class',
			'treats_as_freezer' => 0,
			'sort_order' => 999,
		]);
		$locationId = self::insertRow('locations', [
			'name' => 'M15 Classified Location',
			'storage_class_id' => $classId,
		]);

		$result = self::delete('storage_classes', $classId);

		$this->assertOrdinaryReferenceRefusal($result, 'Deleting a storage class referenced by a location');
		self::assertTrue(self::rowExists('storage_classes', $classId), 'The storage class must survive the refused delete');

		$storedClassId = self::$db->prepare('SELECT storage_class_id FROM locations WHERE id = ?');
		$storedClassId->execute([$locationId]);
		self::assertSame($classId, (int)$storedClassId->fetchColumn(), 'The referencing location must still name the class');
	}

	// ------------------------------------------------------------------------------
	// locations.tare_qu_id REFERENCES quantity_units(id)
	// ------------------------------------------------------------------------------

	/**
	 * A quantity unit still used as a location's tare unit cannot be deleted either. This is
	 * the "quantity unit" reference class the issue names, through the one column that
	 * actually enforces it - see the class docblock for why products.qu_id_purchase/stock/
	 * consume/price do not (no FOREIGN KEY at all) and are out of this fix's scope.
	 */
	public function testDeletingAQuantityUnitReferencedByALocationsTareIsRefused(): void
	{
		$quId = self::insertRow('quantity_units', ['name' => 'M15 Referenced Unit']);
		$locationId = self::insertRow('locations', [
			'name' => 'M15 Tare Location',
			'tare_qu_id' => $quId,
			'tare_weight' => 100,
		]);

		$result = self::delete('quantity_units', $quId);

		$this->assertOrdinaryReferenceRefusal($result, 'Deleting a quantity unit referenced by a location tare');
		self::assertTrue(self::rowExists('quantity_units', $quId), 'The quantity unit must survive the refused delete');

		$storedQuId = self::$db->prepare('SELECT tare_qu_id FROM locations WHERE id = ?');
		$storedQuId->execute([$locationId]);
		self::assertSame($quId, (int)$storedQuId->fetchColumn(), 'The referencing location must still name the unit');
	}

	// ------------------------------------------------------------------------------
	// migrations/0269.pgsql.sql's retire_location_labels: a BEFORE DELETE trigger, so its own
	// write has to roll back with a refused delete too, not only the row DeleteObject() itself
	// targeted.
	// ------------------------------------------------------------------------------

	/**
	 * Given a location carries a live label and is also referenced by a product's minimum
	 * stock, when it is deleted, then the request is refused (400) and the label is left
	 * exactly as it was - not retired. retire_location_labels() runs BEFORE the DELETE it is
	 * attached to, inside the same statement; PostgreSQL's statement-level atomicity means a
	 * statement that ultimately fails undoes everything it - and anything it fired - already
	 * did, not only the row named in its own FROM/WHERE. Probed in review round 2; pinned
	 * here so a future change to this trigger, or to how DeleteObject() catches the failure,
	 * cannot silently retire a label out from under a delete that never actually happened.
	 */
	public function testDeletingAReferencedLocationLeavesItsLabelUnretired(): void
	{
		$locationId = self::insertRow('locations', ['name' => 'M15 Labeled Location']);
		$productId = self::insertProduct('M15 Product For Label Case', $locationId);
		self::insertRow('product_location_min_stock', [
			'product_id' => $productId,
			'location_id' => $locationId,
			'min_stock_amount' => 1,
		]);
		self::insertLabel([
			'uid' => '0ABCDEFGHJKMN',
			'kind' => 'location',
			'target_id' => $locationId,
		]);

		$result = self::delete('locations', $locationId);

		$this->assertOrdinaryReferenceRefusal($result, 'Deleting a labeled location referenced by product_location_min_stock');

		$label = self::$db->prepare('SELECT target_id, retired_at, retirement_snapshot FROM labels WHERE uid = ?');
		$label->execute(['0ABCDEFGHJKMN']);
		$stored = $label->fetch(PDO::FETCH_ASSOC);

		self::assertSame($locationId, (int)$stored['target_id'], 'The label must still point at the location - not retired to a null target');
		self::assertNull($stored['retired_at'], 'The refused delete must not have retired the label');
		self::assertNull($stored['retirement_snapshot'], 'A live label carries no retirement snapshot');
	}

	// ------------------------------------------------------------------------------
	// Negative control: an unreferenced row of the same entities still deletes normally
	// ------------------------------------------------------------------------------

	/**
	 * The fix must not turn every delete into a 400 - an object nothing references still
	 * deletes normally. Exercises the same four entities as the refusal cases above, each
	 * with no referencing row.
	 */
	public function testDeletingAnUnreferencedObjectOfEachEntityStillSucceeds(): void
	{
		$locationId = self::insertRow('locations', ['name' => 'M15 Unreferenced Location']);
		$productId = self::insertProduct('M15 Unreferenced Product', $locationId);
		$classId = self::insertRow('storage_classes', ['name' => 'M15 Unreferenced Class', 'treats_as_freezer' => 0, 'sort_order' => 998]);
		$quId = self::insertRow('quantity_units', ['name' => 'M15 Unreferenced Unit']);

		$productResult = self::delete('products', $productId);
		self::assertSame(204, $productResult['status'], "An unreferenced product must still delete: {$productResult['body']}");
		self::assertFalse(self::rowExists('products', $productId));

		$classResult = self::delete('storage_classes', $classId);
		self::assertSame(204, $classResult['status'], "An unreferenced storage class must still delete: {$classResult['body']}");
		self::assertFalse(self::rowExists('storage_classes', $classId));

		$quResult = self::delete('quantity_units', $quId);
		self::assertSame(204, $quResult['status'], "An unreferenced quantity unit must still delete: {$quResult['body']}");
		self::assertFalse(self::rowExists('quantity_units', $quId));

		// Last: the location itself, once nothing above references it any more.
		$locationResult = self::delete('locations', $locationId);
		self::assertSame(204, $locationResult['status'], "An unreferenced location must still delete: {$locationResult['body']}");
		self::assertFalse(self::rowExists('locations', $locationId));
	}
}
