<?php

namespace Victual\Tests\Pgsql;

use PDO;
use PDOException;
use Victual\Services\ApiKeyService;
use Victual\Services\Database\DatabaseImporter;
use Victual\Services\DatabaseMigrationService;
use Victual\Tests\Support\PgsqlSchemaTestCase;
use Victual\Tests\Support\Subprocess;

/**
 * Issue #916: migration 0313's `<table>_<column>_finite` CHECKs, which refuse NaN and ±Infinity
 * in every double precision and numeric column that had no finite-number check. Maintainer
 * decisions D4 (an invalid supplied value is a 400 and changes nothing) and D7 (gate R2:
 * refuse non-finite values, report existing rows without rewriting them).
 *
 * The preflight half follows ChoreConsumeFlagCheckTest: an app upgrade runs the migration over
 * live data, so the test drops the constraints and the migrations row, seeds offenders, and
 * calls MigrateDatabase(). The legacy-import half is ImportFiniteNumbersTest.
 */
class FiniteNumericColumnsTest extends PgsqlSchemaTestCase
{
	protected const RUNS_AS_MIGRATOR = true;

	private const USER_ID = 9916;

	private static PDO $db;
	private static string $apiKey;
	private static int $locationId;
	private static int $quId;
	private static int $storageClassId;

	/** An ADMIN caller with an API key, and the location and quantity unit every product fixture uses. */
	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();

		self::$db = self::Pdo();
		self::$db->exec('INSERT INTO users(id, username, password) VALUES (' . self::USER_ID . ", 'finite-user', 'fixture')");
		self::$db->exec('INSERT INTO user_permissions (user_id, permission_id) SELECT ' . self::USER_ID . " , id FROM permission_hierarchy WHERE name = 'ADMIN'");
		self::$apiKey = bin2hex(random_bytes(25));
		$statement = self::$db->prepare("INSERT INTO api_keys (api_key, key_hint, user_id, expires, key_type) VALUES (?, ?, ?, now() + interval '30 days', ?)");
		$statement->execute([ApiKeyService::HashKey(self::$apiKey), substr(self::$apiKey, -4), self::USER_ID, ApiKeyService::API_KEY_TYPE_DEFAULT]);

		self::$db->exec("INSERT INTO storage_classes (name) VALUES ('finite occupied class')");
		self::$storageClassId = (int)self::$db->query("INSERT INTO storage_classes (name, min_temp_c, max_temp_c) VALUES ('finite update class', 2, 6) RETURNING id")->fetchColumn();
		self::$locationId = (int)self::$db->query("INSERT INTO locations (name) VALUES ('finite-location') RETURNING id")->fetchColumn();
		self::$quId = (int)self::$db->query("INSERT INTO quantity_units (name, name_plural) VALUES ('finite-piece', 'finite-pieces') RETURNING id")->fetchColumn();
	}

	/** Every test starts from, and the preflight tests end in, a fully migrated schema. */
	protected function setUp(): void
	{
		DatabaseMigrationService::GetInstance()->MigrateDatabase();
	}

	/** Inserts a product whose min_stock_amount is the given literal and returns its id. */
	private static function product(string $name, string $minStock = '0'): int
	{
		$statement = self::$db->prepare("INSERT INTO products (name, location_id, qu_id_purchase, qu_id_stock, min_stock_amount) VALUES (?, ?, ?, ?, ?::double precision) RETURNING id");
		$statement->execute([$name . ' ' . uniqid(), self::$locationId, self::$quId, self::$quId, $minStock]);
		return (int)$statement->fetchColumn();
	}

	/** Runs $sql and returns the SQLSTATE it fails with, or 'accepted'. */
	private static function sqlState(string $sql): string
	{
		try { self::$db->exec($sql); }
		catch (PDOException $ex) { return (string)$ex->getCode(); }
		return 'accepted';
	}

	/** @return string[] "table.column" for every constraint migration 0313 adds, as it stands */
	private static function finiteConstraints(): array
	{
		return self::$db->query("SELECT conname FROM pg_constraint WHERE connamespace = current_schema()::regnamespace AND contype = 'c' AND conname LIKE '%\\_finite' ORDER BY conname")->fetchAll(PDO::FETCH_COLUMN);
	}

	/** Puts the schema back to before migration 0313: every one of its constraints dropped and its migrations row deleted. */
	private static function dropFiniteConstraints(): void
	{
		foreach (DatabaseImporter::FINITE_NUMBER_COLUMNS as $table => $columns)
		{
			foreach ($columns as $column)
			{
				self::$db->exec("ALTER TABLE $table DROP CONSTRAINT IF EXISTS {$table}_{$column}_finite");
			}
		}
		self::$db->exec('DELETE FROM migrations WHERE migration=313');
	}

	/** The constraint names migration 0313 adds, derived from DatabaseImporter::FINITE_NUMBER_COLUMNS and sorted. */
	private static function expectedConstraintNames(): array
	{
		$names = [];
		foreach (DatabaseImporter::FINITE_NUMBER_COLUMNS as $table => $columns)
		{
			foreach ($columns as $column)
			{
				$names[] = "{$table}_{$column}_finite";
			}
		}
		sort($names);
		return $names;
	}

	// -------------------------------------------------------------------------------
	// The constraints
	// -------------------------------------------------------------------------------

	/**
	 * The drift guard: a double precision, real or numeric column added to a base table later
	 * without a finite-number check fails here, by name. The eight columns that had one before
	 * 0313 (a positive or non-zero amount, or a conversion factor) count, because `> 0` refuses
	 * -Infinity just as `> '-Infinity'` does.
	 */
	public function testEveryFloatAndNumericColumnOfABaseTableRefusesNonFiniteValues(): void
	{
		$columns = self::$db->query(
			"SELECT c.table_name, c.column_name FROM information_schema.columns c
			 JOIN information_schema.tables t ON t.table_schema = c.table_schema AND t.table_name = c.table_name
			 WHERE c.table_schema = current_schema() AND t.table_type = 'BASE TABLE' AND c.data_type IN ('double precision', 'real', 'numeric')
			 ORDER BY 1, 2"
		)->fetchAll(PDO::FETCH_NUM);
		self::assertGreaterThan(40, count($columns));

		$unprotected = [];
		foreach ($columns as [$table, $column])
		{
			$statement = self::$db->prepare("SELECT pg_get_constraintdef(oid) FROM pg_constraint WHERE conrelid = ?::regclass AND contype = 'c' AND convalidated");
			$statement->execute([$table]);
			$protected = false;
			foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $definition)
			{
				$upper = str_contains($definition, "($column < 'Infinity'::");
				$lower = str_contains($definition, "($column > '-Infinity'::") || str_contains($definition, "($column > (0)::");
				$protected = $protected || ($upper && $lower);
			}
			if (!$protected)
			{
				$unprotected[] = "$table.$column";
			}
		}

		self::assertSame([], $unprotected, 'every one of these columns needs a CHECK refusing NaN and both infinities (see migration 0313)');
	}

	/** The migration's constraints and the importer's list name the same 35 columns, and every constraint is validated. */
	public function testTheMigrationAndTheImporterNameTheSameColumns(): void
	{
		self::assertSame(self::expectedConstraintNames(), self::finiteConstraints());
		self::assertSame(1, (int)self::$db->query('SELECT count(*) FROM migrations WHERE migration=313')->fetchColumn());
		self::assertSame(0, (int)self::$db->query("SELECT count(*) FROM pg_constraint WHERE connamespace = current_schema()::regnamespace AND conname LIKE '%\\_finite' AND NOT convalidated")->fetchColumn(), 'every one is validated, never NOT VALID');
	}

	/** Each special value is refused on a double precision and on a numeric column; the largest finite double and NULL are kept. */
	public function testNonFiniteValuesAreRefusedAndFiniteOnesAndNullAreKept(): void
	{
		$id = self::product('finite kept', '2.5');
		foreach (["'NaN'", "'Infinity'", "'-Infinity'", "'inf'", "'-inf'"] as $literal)
		{
			self::assertSame('23514', self::sqlState("UPDATE products SET min_stock_amount = $literal WHERE id = $id"), "products.min_stock_amount = $literal");
			self::assertSame('23514', self::sqlState("UPDATE products SET calories = $literal WHERE id = $id"), "products.calories = $literal");
			// numeric, the other type the template covers
			self::assertSame('23514', self::sqlState("INSERT INTO storage_classes (name, max_temp_c) VALUES ('finite bad " . uniqid() . "', $literal)"), "storage_classes.max_temp_c = $literal");
		}

		self::assertSame('accepted', self::sqlState("UPDATE products SET calories = NULL, min_stock_amount = -1.7976931348623157e308 WHERE id = $id"));
		self::assertSame('accepted', self::sqlState("INSERT INTO storage_classes (name, max_temp_c, min_temp_c) VALUES ('finite good " . uniqid() . "', 99999.5, NULL)"));
		self::assertSame(-1.7976931348623157e308, (float)self::$db->query("SELECT min_stock_amount FROM products WHERE id = $id")->fetchColumn());
	}

	// -------------------------------------------------------------------------------
	// The API
	// -------------------------------------------------------------------------------

	/**
	 * @return array{status: int, body: string}
	 */
	private static function send(string $method, string $path, ?array $body = null, ?string $rawBody = null, ?callable $whileRunning = null, float $timeout = 120.0): array
	{
		$spec = ['method' => $method, 'path' => $path, 'headers' => ['VICTUAL-API-KEY' => self::$apiKey]];
		if ($rawBody !== null)
		{
			$spec['rawBody'] = $rawBody;
			$spec['headers']['Content-Type'] = 'application/json';
		}
		elseif ($body !== null)
		{
			$spec['body'] = $body;
		}

		$env = array_merge(array_filter(array_merge($_SERVER, $_ENV), 'is_scalar'), [
			'RBAC_TEST_SCHEMA' => self::Schema(),
			'PHPUNIT_DB_NAME' => getenv('PHPUNIT_DB_NAME'),
			'VICTUAL_DATAPATH' => getenv('VICTUAL_DATAPATH'),
			'PGHOST' => getenv('PGHOST'),
			'PGPORT' => getenv('PGPORT'),
			'PGUSER' => getenv('PGUSER'),
			'PGPASSWORD' => getenv('PGPASSWORD'),
			'VICTUAL_ROOT' => VICTUAL_ROOT_PATH
		]);
		$process = Subprocess::start([PHP_BINARY, __DIR__ . '/request-subprocess-helper.php', base64_encode(json_encode($spec))], $env);
		try
		{
			if ($whileRunning !== null)
			{
				$whileRunning();
			}
			$finished = Subprocess::Completed($process->finish($timeout));
		}
		finally
		{
			$process->abort();
		}
		$output = $finished['stdout'];
		$errors = $finished['stderr'];

		$start = strrpos($output, '{"status"');
		$result = $start === false ? null : json_decode(substr($output, $start), true);
		self::assertIsArray($result, "the request helper printed no JSON for $method $path. stdout: $output\nstderr: $errors");
		return $result;
	}

	/** Raw JSON values, so the out-of-range number reaches the server as written. */
	public static function nonFiniteBodies(): array
	{
		return [
			'"NaN"' => ['"NaN"'],
			'"Infinity"' => ['"Infinity"'],
			'"-Infinity"' => ['"-Infinity"'],
			'"inf"' => ['"inf"'],
			'1e309' => ['1e309'],
			'-1e309' => ['-1e309'],
		];
	}

	/** The issue's first reproduction, on POST and PUT: a 400 naming the field, no row written, and the record still readable. */
	#[\PHPUnit\Framework\Attributes\DataProvider('nonFiniteBodies')]
	public function testTheGenericApiRefusesNonFiniteValuesWith400AndWritesNothing(string $literal): void
	{
		// The issue's first reproduction: POST /api/objects/products with min_stock_amount "NaN"
		$name = 'finite api ' . uniqid();
		$create = self::send('POST', '/api/objects/products', null, sprintf('{"name":"%s","location_id":%d,"qu_id_purchase":%d,"qu_id_stock":%d,"min_stock_amount":%s}', $name, self::$locationId, self::$quId, self::$quId, $literal));
		self::assertSame(400, $create['status'], $create['body']);
		self::assertSame(['error_message' => 'The min stock amount must be a finite number'], json_decode($create['body'], true, flags: JSON_THROW_ON_ERROR));
		self::assertSame(0, (int)self::$db->query("SELECT count(*) FROM products WHERE name = " . self::$db->quote($name))->fetchColumn());

		$id = self::product('finite api edit', '3');
		$before = self::$db->query("SELECT * FROM products WHERE id = $id")->fetch(PDO::FETCH_ASSOC);
		$update = self::send('PUT', '/api/objects/products/' . $id, null, sprintf('{"calories":%s}', $literal));
		self::assertSame(400, $update['status'], $update['body']);
		self::assertSame(['error_message' => 'The calories must be a finite number'], json_decode($update['body'], true, flags: JSON_THROW_ON_ERROR));
		self::assertSame($before, self::$db->query("SELECT * FROM products WHERE id = $id")->fetch(PDO::FETCH_ASSOC));

		$read = self::send('GET', '/api/objects/products/' . $id);
		self::assertSame(200, $read['status'], 'and the record can still be read');
	}

	/** A numeric-typed column (storage_classes.max_temp_c) gets the same 400 as a double precision one. */
	public function testANumericColumnIsRefusedTheSameWay(): void
	{
		$name = 'finite class ' . uniqid();
		$create = self::send('POST', '/api/objects/storage_classes', null, sprintf('{"name":"%s","max_temp_c":"Infinity"}', $name));
		self::assertSame(400, $create['status'], $create['body']);
		self::assertSame(['error_message' => 'The max temp c must be a finite number'], json_decode($create['body'], true, flags: JSON_THROW_ON_ERROR));
		self::assertSame(0, (int)self::$db->query("SELECT count(*) FROM storage_classes WHERE name = " . self::$db->quote($name))->fetchColumn());
	}

	public static function storageClassRefusals(): array
	{
		$max = 'The max temp c must be a finite number';
		$min = 'The min temp c must be a finite number';
		$generic = 'The database rejected this request - check that every value it carries suits the field it is for';

		return [
			'only minimum is non-finite' => [['min_temp_c' => 'NaN'], $min],
			'minimum supplied first' => [['min_temp_c' => 'NaN', 'max_temp_c' => 'Infinity'], $max],
			'maximum supplied first' => [['max_temp_c' => 'Infinity', 'min_temp_c' => 'NaN'], $max],
			'malformed numeric input' => [['max_temp_c' => 'Infinity', 'min_temp_c' => 'cold'], $generic],
			'null name' => [['max_temp_c' => 'Infinity', 'name' => null], $generic],
			'active check before temperature' => [['max_temp_c' => 'Infinity', 'active' => 2], $generic],
			'freezer flag check after temperature' => [['treats_as_freezer' => 2, 'max_temp_c' => 'Infinity'], $max],
			'duplicate name' => [['name' => 'finite occupied class', 'max_temp_c' => 'Infinity'], $max],
			'unknown column' => [['max_temp_c' => 'Infinity', 'not_a_column' => 1], $generic],
			'server-owned columns are dropped' => [['id' => 9999, 'userfields' => [], 'max_temp_c' => 'NaN'], $max],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('storageClassRefusals')]
	public function testStorageClassRefusalPrecedence(array $fields, string $expected): void
	{
		$path = '/api/objects/storage_classes';
		$fields += ['name' => 'finite new class'];
		$before = self::storageClasses();
		foreach (['POST' => $path, 'PUT' => $path . '/' . self::$storageClassId] as $method => $target)
		{
			$result = self::send($method, $target, $fields);
			self::assertSame(400, $result['status'], "$method $target: " . $result['body']);
			self::assertSame(['error_message' => $expected], json_decode($result['body'], true, flags: JSON_THROW_ON_ERROR), $method);
			self::assertSame($before, self::storageClasses(), $method);
		}
	}

	private static function storageClasses(): array
	{
		return self::$db->query('SELECT * FROM storage_classes ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
	}

	public function testStorageClassMissingRowPrecedesFiniteCheck(): void
	{
		$before = self::storageClasses();
		$missingId = (int)self::$db->query('SELECT max(id) + 1 FROM storage_classes')->fetchColumn();
		$result = self::send('PUT', '/api/objects/storage_classes/' . $missingId, ['max_temp_c' => 'NaN']);
		self::assertSame(404, $result['status'], $result['body']);
		self::assertSame(['error_message' => 'Object not found'], json_decode($result['body'], true, flags: JSON_THROW_ON_ERROR));
		self::assertSame($before, self::storageClasses());
	}

	public function testStorageClassNullAndOmittedTemperatures(): void
	{
		$path = '/api/objects/storage_classes';
		$create = self::send('POST', $path, ['name' => 'finite nullable class', 'min_temp_c' => null]);
		self::assertSame(200, $create['status'], $create['body']);
		$id = json_decode($create['body'], true, flags: JSON_THROW_ON_ERROR)['created_object_id'];
		self::assertIsInt($id);
		$temperatures = self::$db->prepare('SELECT min_temp_c, max_temp_c FROM storage_classes WHERE id = ?');
		$temperatures->execute([$id]);
		self::assertSame([null, null], $temperatures->fetch(PDO::FETCH_NUM));

		$update = self::send('PUT', "$path/$id", ['min_temp_c' => -4, 'max_temp_c' => 5]);
		self::assertSame(204, $update['status'], $update['body']);
		$temperatures->execute([$id]);
		self::assertSame(['-4', '5'], $temperatures->fetch(PDO::FETCH_NUM));

		$clear = self::send('PUT', "$path/$id", ['max_temp_c' => null]);
		self::assertSame(204, $clear['status'], $clear['body']);
		$temperatures->execute([$id]);
		self::assertSame(['-4', null], $temperatures->fetch(PDO::FETCH_NUM));
	}

	public function testStorageClassKeepsNumericPrecisionAndAcceptsLessQlBooleanValues(): void
	{
		$path = '/api/objects/storage_classes';
		$decimal = '0.123456789012345678901234567890123456789';
		$response = self::send('POST', $path, [
			'name' => 'finite decimal class', 'min_temp_c' => false, 'max_temp_c' => $decimal, 'active' => false,
		]);
		self::assertSame(200, $response['status'], $response['body']);
		$id = json_decode($response['body'], true, flags: JSON_THROW_ON_ERROR)['created_object_id'];
		$read = self::$db->prepare('SELECT min_temp_c, max_temp_c FROM storage_classes WHERE id = ?');
		$read->execute([$id]);
		self::assertSame(['0', $decimal], $read->fetch(PDO::FETCH_NUM));

		$response = self::send('PUT', "$path/$id", ['min_temp_c' => $decimal, 'max_temp_c' => true]);
		self::assertSame(204, $response['status'], $response['body']);
		$read->execute([$id]);
		self::assertSame([$decimal, '1'], $read->fetch(PDO::FETCH_NUM));
	}

	public function testStorageClassEditTargetsOnlyChangedFieldsAndPropagatesTheSubmittedFreezerFlag(): void
	{
		$db = self::MigratorPdo();
		$id = (int)$db->query("INSERT INTO storage_classes (name, min_temp_c, max_temp_c, treats_as_freezer)
			VALUES ('finite update columns', 2, 5, 1) RETURNING id")->fetchColumn();
		$location = (int)$db->query("INSERT INTO locations (name, storage_class_id, is_freezer)
			VALUES ('finite freezer sync', $id, 0) RETURNING id")->fetchColumn();
		$db->exec("CREATE FUNCTION refuse_unchanged_temperature() RETURNS trigger LANGUAGE plpgsql AS $$
			BEGIN RAISE EXCEPTION 'unchanged minimum or name was targeted'; END; $$;
			CREATE TRIGGER refuse_unchanged_temperature BEFORE UPDATE OF min_temp_c, name ON storage_classes
			FOR EACH ROW EXECUTE FUNCTION refuse_unchanged_temperature()");
		try
		{
			$path = "/api/objects/storage_classes/$id";
			$noChanges = self::send('PUT', $path, ['min_temp_c' => '2']);
			self::assertSame(204, $noChanges['status'], $noChanges['body']);
			$edit = self::send('PUT', $path, ['min_temp_c' => '2', 'max_temp_c' => '6']);
			self::assertSame(204, $edit['status'], $edit['body']);
			self::assertSame('6', $db->query("SELECT max_temp_c FROM storage_classes WHERE id = $id")->fetchColumn());
			$sync = self::send('PUT', $path, ['min_temp_c' => '2', 'treats_as_freezer' => 1]);
			self::assertSame(204, $sync['status'], $sync['body']);
			self::assertSame(1, (int)$db->query("SELECT is_freezer FROM locations WHERE id = $location")->fetchColumn());
		}
		finally
		{
			$db->exec('DROP TRIGGER refuse_unchanged_temperature ON storage_classes; DROP FUNCTION refuse_unchanged_temperature()');
		}
	}

	public function testStorageClassRefusesNonFiniteUpdateWhileDeleteIsUncommitted(): void
	{
		$id = self::$storageClassId;
		self::$db->beginTransaction();
		try
		{
			self::$db->exec("DELETE FROM storage_classes WHERE id = $id");
			$response = self::send('PUT', "/api/objects/storage_classes/$id", ['max_temp_c' => 'Infinity'], timeout: 10);
			self::assertSame(400, $response['status'], $response['body']);
			self::assertSame(['error_message' => 'The max temp c must be a finite number'], json_decode($response['body'], true, flags: JSON_THROW_ON_ERROR));
		}
		finally
		{
			self::$db->rollBack();
		}
	}

	public function testStorageClassUpdateAffectsZeroRowsAfterConcurrentDeleteCommits(): void
	{
		$id = (int)self::$db->query("INSERT INTO storage_classes (name) VALUES ('finite concurrently deleted') RETURNING id")->fetchColumn();
		$db = self::MigratorPdo();
		$db->beginTransaction();
		try
		{
			// Pause after EditObject's lookup, before the temperature decision.
			$db->exec('LOCK TABLE victual_auth.error_registry IN ACCESS EXCLUSIVE MODE');
			$response = self::send('PUT', "/api/objects/storage_classes/$id", ['max_temp_c' => 'NaN'], whileRunning: function () use ($db, $id)
			{
				$deadline = microtime(true) + 10;
				while (!$db->query('SELECT EXISTS (SELECT FROM pg_locks WHERE NOT granted AND pg_backend_pid() = ANY(pg_blocking_pids(pid)))')->fetchColumn())
				{
					if (microtime(true) >= $deadline)
					{
						self::fail('the request did not reach the registry');
					}
					usleep(20000);
				}
				$db->exec("DELETE FROM storage_classes WHERE id = $id");
				$db->commit();
			});
		}
		finally
		{
			if ($db->inTransaction())
			{
				$db->rollBack();
			}
		}
		self::assertSame(204, $response['status'], $response['body']);
		self::assertSame('', $response['body']);
		self::assertFalse(self::$db->query("SELECT id FROM storage_classes WHERE id = $id")->fetchColumn());
	}

	private static function newProductFields(string $name): array
	{
		return ['name' => $name, 'location_id' => self::$locationId, 'qu_id_purchase' => self::$quId, 'qu_id_stock' => self::$quId];
	}

	public static function productCreateRefusals(): array
	{
		$generic = 'The database rejected this request - check that every value it carries suits the field it is for';
		$calories = 'The calories must be a finite number';
		return [
			'first finite column despite body order' => [['tare_weight' => 'NaN', 'calories' => '-Infinity'], $calories, 1],
			'nullable calories before invalid minimum' => [['calories' => null, 'min_stock_amount' => 'NaN'], 'The min stock amount must be a finite number', 1],
			'consume before open' => [['quick_open_amount' => 'NaN', 'quick_consume_amount' => 'inf'], 'The quick consume amount must be a finite number', 1],
			'open before refill' => [['quick_refill_amount' => 'NaN', 'quick_open_amount' => 'Infinity'], 'The quick open amount must be a finite number', 1],
			'refill before tare' => [['tare_weight' => 'NaN', 'quick_refill_amount' => '-Infinity'], 'The quick refill amount must be a finite number', 1],
			'last finite check before later flag check' => [['treat_opened_as_out_of_stock' => 2, 'tare_weight' => 'NaN'], 'The tare weight must be a finite number', 1],
			'required nonnumeric field' => [['name' => null, 'calories' => 'NaN'], $generic, 1],
			'required numeric field with a default' => [['quick_refill_amount' => null, 'calories' => 'NaN'], $generic, 1],
			'first flag check before calories' => [['calories' => 'NaN', 'active' => 2], $generic, 1],
			'calories before due type' => [['due_type' => 4, 'calories' => 'NaN'], $calories, 1],
			'due type before minimum' => [['min_stock_amount' => 'NaN', 'due_type' => 4], $generic, 1],
			'freezing flag before tare' => [['tare_weight' => 'NaN', 'should_not_be_frozen' => 2], $generic, 1],
			'foreign key after finite checks' => [['location_id' => 2147483647, 'calories' => 'NaN'], $calories, 1],
			'non-numeric text for integer' => [['calories' => 'NaN', 'due_type' => 'several'], $generic, 0],
			'non-numeric text for double' => [['calories' => 'NaN', 'tare_weight' => 'heavy'], $generic, 0],
			'case-sensitive column spelling' => [['calories' => 'NaN', 'CALORIES' => 'NaN'], $generic, 0],
			'legacy tare enable' => [['calories' => 'NaN', 'enable_tare_weight_handling' => 1],
				'enable_tare_weight_handling can no longer be enabled - weigh an opened purchased container on the stock entry instead (docs/plans/landed/28-open-container-measurement.md), or a refillable vessel on its location (docs/plans/landed/29-working-container-replenishment.md)', 0],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('productCreateRefusals')]
	public function testProductCreateRefusalPrecedence(array $changes, string $message, int $consumedIds): void
	{
		$lastId = self::product('create sequence marker');
		$count = self::$db->query('SELECT count(*) FROM products')->fetchColumn();
		$response = self::send('POST', '/api/objects/products', $changes + self::newProductFields('refused creation'));
		self::assertSame(400, $response['status'], $response['body']);
		self::assertSame(['error_message' => $message], json_decode($response['body'], true, flags: JSON_THROW_ON_ERROR));
		self::assertSame($count, self::$db->query('SELECT count(*) FROM products')->fetchColumn());
		self::assertSame($lastId + $consumedIds, (int)self::$db->query('SELECT last_value FROM products_id_seq')->fetchColumn());
	}

	public function testProductCreateChecksNestingAndMissingColumnsBeforeFiniteValues(): void
	{
		$root = self::product('create root');
		$child = self::product('create child');
		self::$db->exec("UPDATE products SET parent_product_id = $root WHERE id = $child");
		$fields = self::newProductFields('refused nesting') + ['calories' => 'NaN'];
		$missing = $fields;
		unset($missing['qu_id_purchase']);
		foreach ([$missing, ['parent_product_id' => $child] + $fields] as $body)
		{
			$response = self::send('POST', '/api/objects/products', $body);
			self::assertSame(400, $response['status'], $response['body']);
			self::assertSame(['error_message' => 'The database rejected this request - check that every value it carries suits the field it is for'],
				json_decode($response['body'], true, flags: JSON_THROW_ON_ERROR));
		}

		// A parent id has no foreign key. An existing row can name the next generated id.
		$nextId = (int)self::$db->query('SELECT last_value + 1 FROM products_id_seq')->fetchColumn();
		self::$db->exec("UPDATE products SET parent_product_id = $nextId WHERE id = $child");
		$response = self::send('POST', '/api/objects/products', ['parent_product_id' => $root] + $fields);
		self::assertSame(400, $response['status'], $response['body']);
		self::assertSame(['error_message' => 'The database rejected this request - check that every value it carries suits the field it is for'],
			json_decode($response['body'], true, flags: JSON_THROW_ON_ERROR));
		self::assertSame($nextId, (int)self::$db->query('SELECT last_value FROM products_id_seq')->fetchColumn());
		self::assertSame(0, (int)self::$db->query("SELECT count(*) FROM products WHERE name = 'refused nesting'")->fetchColumn());
	}

	public function testProductCreateWaitsForTableWriterBeforeDecidingNestingAndTakingId(): void
	{
		$root = self::product('concurrent create root');
		$parent = self::product('concurrent create parent');
		$fields = self::newProductFields('refused concurrent create') + ['parent_product_id' => $parent, 'calories' => 'NaN'];
		$db = self::$db;
		$db->beginTransaction();
		try
		{
			$db->exec('LOCK TABLE products IN SHARE ROW EXCLUSIVE MODE');
			$response = self::send('POST', '/api/objects/products', $fields, whileRunning: function () use ($db, $root, $parent)
			{
				$deadline = microtime(true) + 10;
				$waiting = "SELECT EXISTS (SELECT FROM pg_locks WHERE relation = 'public.products'::regclass
					AND mode = 'RowExclusiveLock' AND NOT granted AND pg_backend_pid() = ANY(pg_blocking_pids(pid)))";
				while (!$db->query($waiting)->fetchColumn())
				{
					if (microtime(true) >= $deadline)
					{
						self::fail('the product creation did not wait for the table writer');
					}
					usleep(20000);
				}
				self::assertSame($parent, (int)$db->query('SELECT last_value FROM products_id_seq')->fetchColumn());
				$db->exec("UPDATE products SET parent_product_id = $root WHERE id = $parent");
				$db->commit();
			});
		}
		finally
		{
			if ($db->inTransaction())
			{
				$db->rollBack();
			}
		}
		self::assertSame(400, $response['status'], $response['body']);
		self::assertSame(['error_message' => 'The database rejected this request - check that every value it carries suits the field it is for'],
			json_decode($response['body'], true, flags: JSON_THROW_ON_ERROR));
		self::assertSame($parent + 1, (int)$db->query('SELECT last_value FROM products_id_seq')->fetchColumn());
		self::assertSame(0, (int)$db->query("SELECT count(*) FROM products WHERE name = 'refused concurrent create'")->fetchColumn());
	}

	public function testProductCreateChecksFiniteValuesBeforeDuplicateName(): void
	{
		$id = self::product('duplicate finite name');
		$name = self::$db->query("SELECT name FROM products WHERE id = $id")->fetchColumn();
		$response = self::send('POST', '/api/objects/products', self::newProductFields($name) + ['quick_open_amount' => 'NaN']);
		self::assertSame(400, $response['status'], $response['body']);
		self::assertSame(['error_message' => 'The quick open amount must be a finite number'], json_decode($response['body'], true, flags: JSON_THROW_ON_ERROR));
	}

	public function testProductCreateKeepsParentAndColumnDefaultsExplicitNullsAndTypedId(): void
	{
		$parent = self::product('creation defaults parent');
		$fields = self::newProductFields('creation defaults child') + [
			'id' => 1000000, 'parent_product_id' => $parent, 'qu_id_consume' => null, 'qu_id_price' => 0,
			'calories' => null, 'quick_consume_amount' => false, 'quick_open_amount' => true,
			'quick_refill_amount' => '6.25', 'not_check_stock_fulfillment_for_recipes' => null,
			'picture_file_name' => "Jo's peas & beans.png"
		];
		unset($fields['qu_id_stock']);
		$response = self::send('POST', '/api/objects/products', $fields);
		self::assertSame(200, $response['status'], $response['body']);
		self::assertSame(['created_object_id' => $parent + 1], json_decode($response['body'], true, flags: JSON_THROW_ON_ERROR));
		$row = self::$db->query("SELECT qu_id_stock, qu_id_consume, qu_id_price, active, calories::text, min_stock_amount::text,
			quick_consume_amount::text, quick_open_amount::text, quick_refill_amount::text, tare_weight::text, not_check_stock_fulfillment_for_recipes, picture_file_name
			FROM products WHERE name = 'creation defaults child'")->fetch(PDO::FETCH_NUM);
		self::assertSame([self::$quId, self::$quId, self::$quId, 1, null, '0', '0', '1', '6.25', '0', null, "Jo's peas & beans.png"], $row);
	}

	public function testProductWritesCommitOrRollBackWithTheirShoppingListItem(): void
	{
		$list = (int)self::$db->query("INSERT INTO shopping_lists (name) VALUES ('Numeric product list') RETURNING id")->fetchColumn();
		$user = self::USER_ID;
		self::$db->exec("INSERT INTO user_settings (user_id, key, value) VALUES
			($user, 'shopping_list_auto_add_below_min_stock_amount', '1'),
			($user, 'shopping_list_auto_add_below_min_stock_amount_list_id', '$list')");
		try
		{
			$response = self::send('POST', '/api/objects/products', self::newProductFields('add to shopping') + ['min_stock_amount' => '3']);
			self::assertSame(200, $response['status'], $response['body']);
			$product = json_decode($response['body'], true, flags: JSON_THROW_ON_ERROR)['created_object_id'];
			self::assertIsInt($product);
			self::assertSame('3', self::$db->query("SELECT amount::text FROM shopping_list WHERE shopping_list_id = $list AND product_id = $product")->fetchColumn());

			self::$db->exec("UPDATE user_settings SET value = '2147483647' WHERE user_id = $user AND key = 'shopping_list_auto_add_below_min_stock_amount_list_id'");
			$response = self::send('POST', '/api/objects/products', self::newProductFields('roll back numeric product') + ['min_stock_amount' => '4']);
			self::assertSame(400, $response['status'], $response['body']);
			self::assertSame(['error_message' => 'Shopping list does not exist'], json_decode($response['body'], true, flags: JSON_THROW_ON_ERROR));
			self::assertSame(0, (int)self::$db->query("SELECT count(*) FROM products WHERE name = 'roll back numeric product'")->fetchColumn());

			$response = self::send('PUT', "/api/objects/products/$product", ['name' => 'rolled back rename', 'min_stock_amount' => '7']);
			self::assertSame(400, $response['status'], $response['body']);
			self::assertSame(['error_message' => 'Shopping list does not exist'], json_decode($response['body'], true, flags: JSON_THROW_ON_ERROR));
			self::assertSame(['add to shopping', '3'], self::$db->query("SELECT name, min_stock_amount::text FROM products WHERE id = $product")->fetch(PDO::FETCH_NUM));
			self::assertSame('3', self::$db->query("SELECT amount::text FROM shopping_list WHERE shopping_list_id = $list AND product_id = $product")->fetchColumn());
		}
		finally
		{
			self::$db->exec("DELETE FROM user_settings WHERE user_id = $user AND key IN ('shopping_list_auto_add_below_min_stock_amount', 'shopping_list_auto_add_below_min_stock_amount_list_id')");
		}
	}

	public function testProductCreateBodyGuardsAndPermissionPrecedeFiniteValues(): void
	{
		$path = '/api/objects/products';
		foreach ([
			['', 'Request body could not be parsed (probably invalid JSON format or missing/wrong Content-Type header)'],
			['{"calories":NaN}', 'Bad Request: the request body must be a JSON object'],
			['{"id":1,"userfields":{}}', 'The request body sets no column of this entity, so there is nothing to create']
		] as [$body, $message])
		{
			$response = self::send('POST', $path, null, $body);
			self::assertSame(400, $response['status'], $response['body']);
			self::assertSame(['error_message' => $message], json_decode($response['body'], true, flags: JSON_THROW_ON_ERROR));
		}

		$grants = self::$db->query('DELETE FROM user_permissions WHERE user_id = ' . self::USER_ID . ' RETURNING permission_id')->fetchAll(PDO::FETCH_COLUMN);
		try
		{
			$response = self::send('POST', $path, ['calories' => 'NaN']);
			self::assertSame(403, $response['status'], $response['body']);
			self::assertSame(['error_message' => 'Permission missing: PRODUCTS_CREATE'], json_decode($response['body'], true, flags: JSON_THROW_ON_ERROR));
		}
		finally
		{
			$restore = self::$db->prepare('INSERT INTO user_permissions (user_id, permission_id) VALUES (?, ?)');
			foreach ($grants as $grant)
			{
				$restore->execute([self::USER_ID, $grant]);
			}
		}
	}

	public static function productNumericRefusals(): array
	{
		$generic = 'The database rejected this request - check that every value it carries suits the field it is for';
		$calories = 'The calories must be a finite number';
		return [
			'calories after another invalid field' => [['tare_weight' => 'NaN', 'calories' => 'Infinity'], $calories],
			'calories before another invalid field' => [['calories' => '-Infinity', 'min_stock_amount' => 'NaN'], $calories],
			'minimum before quick amounts' => [['quick_open_amount' => 'NaN', 'min_stock_amount' => 'inf'], 'The min stock amount must be a finite number'],
			'consume before open' => [['quick_open_amount' => 'NaN', 'quick_consume_amount' => 'NaN'], 'The quick consume amount must be a finite number'],
			'open before refill' => [['quick_refill_amount' => 'NaN', 'quick_open_amount' => 'NaN'], 'The quick open amount must be a finite number'],
			'refill before tare' => [['tare_weight' => 'NaN', 'quick_refill_amount' => '-Infinity'], 'The quick refill amount must be a finite number'],
			'null calories pass the check' => [['calories' => null, 'tare_weight' => 'NaN'], 'The tare weight must be a finite number'],
			'malformed double' => [['calories' => 'NaN', 'tare_weight' => 'heavy'], $generic],
			'non-nullable double' => [['calories' => 'NaN', 'quick_refill_amount' => null], $generic],
			'mixed with a text edit' => [['name' => 'must roll back', 'calories' => 'NaN'], $calories],
			'null name before finite check' => [['name' => null, 'calories' => 'NaN'], $generic],
			'malformed amount before mixed finite check' => [['picture_file_name' => 'rollback.png', 'calories' => 'NaN', 'tare_weight' => 'heavy'], $generic],
			'unknown mixed column before finite check' => [['description' => 'must roll back', 'unknown_column' => 1, 'calories' => 'NaN'], $generic],
			'flag check before mixed finite check' => [['name' => 'must roll back', 'active' => 2, 'calories' => 'NaN'], $generic],
			'quoted column names are case sensitive' => [['CALORIES' => 'NaN', 'min_stock_amount' => 'NaN'], $generic],
			'retired tare flag' => [['calories' => 'NaN', 'enable_tare_weight_handling' => 1],
				'enable_tare_weight_handling can no longer be enabled - weigh an opened purchased container on the stock entry instead (docs/plans/landed/28-open-container-measurement.md), or a refillable vessel on its location (docs/plans/landed/29-working-container-replenishment.md)'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('productNumericRefusals')]
	public function testProductNumericUpdateRefusalPrecedence(array $fields, string $message): void
	{
		$id = self::product('finite refusal ' . uniqid());
		$before = self::$db->query("SELECT * FROM products WHERE id = $id")->fetch(PDO::FETCH_ASSOC);
		$response = self::send('PUT', "/api/objects/products/$id", $fields);
		self::assertSame(400, $response['status'], $response['body']);
		self::assertSame(['error_message' => $message], json_decode($response['body'], true, flags: JSON_THROW_ON_ERROR));
		self::assertSame($before, self::$db->query("SELECT * FROM products WHERE id = $id")->fetch(PDO::FETCH_ASSOC));
	}

	public function testProductNumericUpdateDistinguishesMissingBodyFromInvalidJsonAndExplicitNull(): void
	{
		$id = self::product('finite body');
		self::$db->exec("UPDATE products SET calories = 123 WHERE id = $id");
		$path = "/api/objects/products/$id";
		$before = self::$db->query("SELECT * FROM products WHERE id = $id")->fetch(PDO::FETCH_ASSOC);
		foreach ([
			['', 'Request body could not be parsed (probably invalid JSON format or missing/wrong Content-Type header)'],
			['{"calories":NaN}', 'Bad Request: the request body must be a JSON object'],
			['{"calories":"NaN"}', 'The calories must be a finite number']
		] as [$body, $message])
		{
			$response = self::send('PUT', $path, null, $body);
			self::assertSame(400, $response['status'], $response['body']);
			self::assertSame(['error_message' => $message], json_decode($response['body'], true, flags: JSON_THROW_ON_ERROR));
			self::assertSame($before, self::$db->query("SELECT * FROM products WHERE id = $id")->fetch(PDO::FETCH_ASSOC));
		}

		$response = self::send('PUT', $path, null, '{"calories":null}');
		self::assertSame(204, $response['status'], $response['body']);
		self::assertNull(self::$db->query("SELECT calories FROM products WHERE id = $id")->fetchColumn());
	}

	public static function productUpdatesWithNonFiniteCalories(): array
	{
		return [
			'numeric' => [['calories' => 'NaN']],
			'mixed' => [['calories' => 'NaN', 'description' => 'must roll back']]
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('productUpdatesWithNonFiniteCalories')]
	public function testProductNumericUpdateChecksPermissionAndRowBeforeFiniteValues(array $fields): void
	{
		$id = self::product('finite permission');
		$missing = $id + 1000000;
		$grants = self::$db->query('DELETE FROM user_permissions WHERE user_id = ' . self::USER_ID . ' RETURNING permission_id')->fetchAll(PDO::FETCH_COLUMN);
		try
		{
			foreach ([$id, $missing] as $target)
			{
				$response = self::send('PUT', "/api/objects/products/$target", $fields);
				self::assertSame(403, $response['status'], $response['body']);
				self::assertSame(['error_message' => 'Permission missing: PRODUCTS_UPDATE'], json_decode($response['body'], true, flags: JSON_THROW_ON_ERROR));
			}
		}
		finally
		{
			$restore = self::$db->prepare('INSERT INTO user_permissions (user_id, permission_id) VALUES (?, ?)');
			foreach ($grants as $grant)
			{
				$restore->execute([self::USER_ID, $grant]);
			}
		}
		$response = self::send('PUT', "/api/objects/products/$missing", $fields);
		self::assertSame(404, $response['status'], $response['body']);
		self::assertSame(['error_message' => 'Object not found'], json_decode($response['body'], true, flags: JSON_THROW_ON_ERROR));
	}

	public function testProductNumericUpdatesKeepBooleansNullAndOmittedFields(): void
	{
		$id = self::product('finite product values', '2.5');
		$path = "/api/objects/products/$id";
		$fields = ['calories' => '4.5', 'quick_consume_amount' => false, 'quick_open_amount' => true, 'quick_refill_amount' => '6.25', 'tare_weight' => '-0.5'];
		$response = self::send('PUT', $path, $fields);
		self::assertSame(204, $response['status'], $response['body']);
		self::assertSame('', $response['body']);
		$values = "SELECT calories::text, min_stock_amount::text, quick_consume_amount::text, quick_open_amount::text, quick_refill_amount::text, tare_weight::text FROM products WHERE id = $id";
		self::assertSame(['4.5', '2.5', '0', '1', '6.25', '-0.5'], self::$db->query($values)->fetch(PDO::FETCH_NUM));
		$response = self::send('PUT', $path, ['calories' => null]);
		self::assertSame(204, $response['status'], $response['body']);
		self::assertSame([null, '2.5', '0', '1', '6.25', '-0.5'], self::$db->query($values)->fetch(PDO::FETCH_NUM));

		foreach (array_keys($fields + ['min_stock_amount' => null]) as $column)
		{
			self::assertSame('23514', self::sqlState("UPDATE products SET $column = 'NaN' WHERE id = $id"), $column);
		}
	}

	public function testProductUpdateStoresMixedTextAndNumbers(): void
	{
		$id = self::product('mixed product values', '2.5');
		$path = "/api/objects/products/$id";
		$values = "SELECT name, description, picture_file_name, calories::text, min_stock_amount::text,
			quick_consume_amount::text, quick_open_amount::text, quick_refill_amount::text, tare_weight::text FROM products WHERE id = $id";
		$name = "Élodie's chèvre";
		$description = '<p>Crème &amp; sel</p>';
		$picture = "Élodie's chèvre & poivre.png";
		$response = self::send('PUT', $path, [
			'name' => $name, 'description' => $description, 'picture_file_name' => $picture,
			'calories' => 4.5, 'quick_consume_amount' => false, 'quick_open_amount' => true, 'quick_refill_amount' => '6.25', 'tare_weight' => '-0.5'
		]);
		self::assertSame(204, $response['status'], $response['body']);
		self::assertSame('', $response['body']);
		self::assertSame([$name, $description, $picture, '4.5', '2.5', '0', '1', '6.25', '-0.5'], self::$db->query($values)->fetch(PDO::FETCH_NUM));

		$response = self::send('PUT', $path, ['description' => null, 'picture_file_name' => null, 'calories' => null, 'min_stock_amount' => '1.25']);
		self::assertSame(204, $response['status'], $response['body']);
		self::assertSame([$name, null, null, null, '1.25', '0', '1', '6.25', '-0.5'], self::$db->query($values)->fetch(PDO::FETCH_NUM));

		$response = self::send('PUT', $path, ['description' => false, 'min_stock_amount' => '1.25']);
		self::assertSame(204, $response['status'], $response['body']);
		self::assertSame([$name, '0', null, null, '1.25', '0', '1', '6.25', '-0.5'], self::$db->query($values)->fetch(PDO::FETCH_NUM));

		$rowVersion = "SELECT xmin::text FROM products WHERE id = $id";
		$before = self::$db->query($rowVersion)->fetchColumn();
		$response = self::send('PUT', $path, ['name' => $name, 'description' => '0']);
		self::assertSame(204, $response['status'], $response['body']);
		self::assertSame($before, self::$db->query($rowVersion)->fetchColumn(), 'Submitting the same text did not update the row');
	}

	public function testMixedProductEditAndUserfieldSaveCommitIndependently(): void
	{
		$id = self::product('mixed edit with userfield');
		$field = (int)self::$db->query("INSERT INTO userfields (entity, name, caption, type)
			VALUES ('products', 'supplier_note', 'Supplier note', 'text') RETURNING id")->fetchColumn();
		self::$db->exec("INSERT INTO userfield_values (field_id, object_id, value) VALUES ($field, '$id', 'original note')");
		$readProduct = "SELECT * FROM products WHERE id = $id";
		$readNote = "SELECT value FROM userfield_values WHERE field_id = $field AND object_id = '$id'";

		$response = self::send('PUT', "/api/objects/products/$id", [
			'name' => 'Renamed flour', 'description' => 'Stone ground', 'min_stock_amount' => '2.5',
			'userfields' => ['supplier_note' => 'ignored by the product edit']
		]);
		self::assertSame(204, $response['status'], $response['body']);
		self::assertSame('', $response['body']);
		$committed = self::$db->query($readProduct)->fetch(PDO::FETCH_ASSOC);
		self::assertSame('Renamed flour', $committed['name']);
		self::assertSame('Stone ground', $committed['description']);
		self::assertSame(2.5, (float)$committed['min_stock_amount']);
		self::assertSame('original note', self::$db->query($readNote)->fetchColumn());

		$path = "/api/userfields/products/$id";
		$response = self::send('PUT', $path);
		self::assertSame(400, $response['status'], $response['body']);
		self::assertSame(['error_message' => 'Request body could not be parsed (probably invalid JSON format or missing/wrong Content-Type header)'],
			json_decode($response['body'], true, flags: JSON_THROW_ON_ERROR));
		self::assertSame($committed, self::$db->query($readProduct)->fetch(PDO::FETCH_ASSOC));
		self::assertSame('original note', self::$db->query($readNote)->fetchColumn());

		$response = self::send('PUT', $path, ['supplier_note' => 'updated note']);
		self::assertSame(204, $response['status'], $response['body']);
		self::assertSame('', $response['body']);
		self::assertSame($committed, self::$db->query($readProduct)->fetch(PDO::FETCH_ASSOC));
		self::assertSame('updated note', self::$db->query($readNote)->fetchColumn());
	}

	public function testProductUpdateChecksFiniteValuesBeforeDuplicateName(): void
	{
		$id = self::product('mixed update target');
		$other = self::product('occupied product name');
		$name = self::$db->query("SELECT name FROM products WHERE id = $other")->fetchColumn();
		$query = "SELECT * FROM products WHERE id = $id";
		$before = self::$db->query($query)->fetch(PDO::FETCH_ASSOC);
		foreach ([
			['NaN', 'The quick open amount must be a finite number'],
			['2', 'The database rejected this request - check that every value it carries suits the field it is for']
		] as [$amount, $message])
		{
			$response = self::send('PUT', "/api/objects/products/$id", ['description' => 'must roll back', 'name' => $name, 'quick_open_amount' => $amount]);
			self::assertSame(400, $response['status'], $response['body']);
			self::assertSame(['error_message' => $message], json_decode($response['body'], true, flags: JSON_THROW_ON_ERROR));
			self::assertSame($before, self::$db->query($query)->fetch(PDO::FETCH_ASSOC));
		}
	}

	public function testProductNumericUpdateRunsChildMinimumTriggerOnlyForChangedRows(): void
	{
		$parent = self::product('finite parent', '3');
		$child = self::product('finite child', '5');
		self::$db->exec("UPDATE products SET cumulate_min_stock_amount_of_sub_products = 1 WHERE id = $parent");
		self::$db->exec("UPDATE products SET parent_product_id = $parent WHERE id = $child");
		$minimum = "SELECT min_stock_amount::text FROM products WHERE id = $child";
		self::assertSame('5', self::$db->query($minimum)->fetchColumn());
		$response = self::send('PUT', "/api/objects/products/$parent", ['id' => $parent]);
		self::assertSame(204, $response['status'], $response['body']);
		self::assertSame('5', self::$db->query($minimum)->fetchColumn());
		// The purifier converts JSON 3 to text. LessQL therefore considers it changed
		// even though PostgreSQL stores the same double before and after the edit.
		$response = self::send('PUT', "/api/objects/products/$parent", ['min_stock_amount' => 3]);
		self::assertSame(204, $response['status'], $response['body']);
		self::assertSame('0', self::$db->query($minimum)->fetchColumn());
		self::$db->exec("UPDATE products SET min_stock_amount = 5 WHERE id = $child");
		$response = self::send('PUT', "/api/objects/products/$parent", ['calories' => '10.5']);
		self::assertSame(204, $response['status'], $response['body']);
		self::assertSame('0', self::$db->query($minimum)->fetchColumn());
	}

	public function testProductNumericUpdatePreservesEarlierNestingRefusal(): void
	{
		$first = self::product('finite first parent');
		$second = self::product('finite second parent');
		// Each update sees the other product as a root until the first commits.
		self::$db->beginTransaction();
		try
		{
			self::$db->exec("UPDATE products SET parent_product_id = $second WHERE id = $first");
			self::MigratorPdo()->exec("UPDATE products SET parent_product_id = $first WHERE id = $second");
			self::$db->commit();
		}
		finally
		{
			if (self::$db->inTransaction())
			{
				self::$db->rollBack();
			}
		}
		$response = self::send('PUT', "/api/objects/products/$first", ['calories' => 'NaN']);
		self::assertSame(400, $response['status'], $response['body']);
		self::assertSame(['error_message' => 'The database rejected this request - check that every value it carries suits the field it is for'],
			json_decode($response['body'], true, flags: JSON_THROW_ON_ERROR));
		self::assertNull(self::$db->query("SELECT calories FROM products WHERE id = $first")->fetchColumn());
	}

	private static function commitWhenProductUpdateWaits(): void
	{
		$deadline = microtime(true) + 10;
		while (!self::$db->query('SELECT EXISTS (SELECT FROM pg_locks WHERE NOT granted AND pg_backend_pid() = ANY(pg_blocking_pids(pid)))')->fetchColumn())
		{
			if (microtime(true) >= $deadline)
			{
				self::fail('the product update did not wait for the fixture transaction');
			}
			usleep(20000);
		}
		self::$db->commit();
	}

	public function testProductUpdateWaitsForKeyShareOnlyWhenChangingTheName(): void
	{
		$id = self::product('key share product');
		$path = "/api/objects/products/$id";
		$query = "SELECT * FROM products WHERE id = $id";
		$before = self::$db->query($query)->fetch(PDO::FETCH_ASSOC);
		self::$db->beginTransaction();
		try
		{
			self::$db->query("SELECT id FROM products WHERE id = $id FOR KEY SHARE")->fetchColumn();
			$response = self::send('PUT', $path, ['calories' => 'NaN', 'description' => 'must roll back', 'name' => $before['name']], timeout: 10);
			self::assertSame(400, $response['status'], $response['body']);
			self::assertSame(['error_message' => 'The calories must be a finite number'], json_decode($response['body'], true, flags: JSON_THROW_ON_ERROR));

			$response = self::send('PUT', $path, ['calories' => 'NaN', 'name' => 'changed under key share'], whileRunning: self::commitWhenProductUpdateWaits(...));
			self::assertSame(400, $response['status'], $response['body']);
			self::assertSame(['error_message' => 'The calories must be a finite number'], json_decode($response['body'], true, flags: JSON_THROW_ON_ERROR));
		}
		finally
		{
			if (self::$db->inTransaction())
			{
				self::$db->rollBack();
			}
		}
		self::assertSame($before, self::$db->query($query)->fetch(PDO::FETCH_ASSOC));
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('productUpdatesWithNonFiniteCalories')]
	public function testProductNumericUpdateWaitsForConcurrentDelete(array $fields): void
	{
		$id = self::product('finite deleted product');
		self::$db->beginTransaction();
		try
		{
			self::$db->exec("DELETE FROM products WHERE id = $id");
			$response = self::send('PUT', "/api/objects/products/$id", $fields, whileRunning: self::commitWhenProductUpdateWaits(...));
		}
		finally
		{
			if (self::$db->inTransaction())
			{
				self::$db->rollBack();
			}
		}
		self::assertSame(204, $response['status'], $response['body']);
		self::assertSame('', $response['body']);
		self::assertFalse(self::$db->query("SELECT id FROM products WHERE id = $id")->fetchColumn());
	}

	/** Finite numbers, as a numeric string and as a JSON number, are written as before. */
	public function testFiniteValuesStillWrite(): void
	{
		$id = self::product('finite api fine', '1');
		$update = self::send('PUT', '/api/objects/products/' . $id, null, '{"min_stock_amount":"2.5","calories":120}');
		self::assertSame(204, $update['status'], $update['body']);
		self::assertSame(2.5, (float)self::$db->query("SELECT min_stock_amount FROM products WHERE id = $id")->fetchColumn());
	}

	// -------------------------------------------------------------------------------
	// The upgrade
	// -------------------------------------------------------------------------------

	/** An upgrade over NaN and infinite values is refused with one report covering every column, changes nothing, and succeeds once the rows are repaired. */
	public function testExistingNonFiniteRowsRefuseTheUpgradeWithOneReportAndAreNotRewritten(): void
	{
		$db = self::$db;
		self::dropFiniteConstraints();
		$good = self::product('upgrade good', '1');
		$nan = self::product('upgrade nan', 'NaN');
		$infinite = self::product('upgrade infinite', '0');
		$db->exec("UPDATE products SET calories = 'Infinity' WHERE id = $infinite");
		$classId = (int)$db->query("INSERT INTO storage_classes (name, min_temp_c) VALUES ('upgrade class " . uniqid() . "', '-Infinity') RETURNING id")->fetchColumn();
		$before = [
			$db->query('SELECT id, min_stock_amount::text, calories::text FROM products ORDER BY id')->fetchAll(PDO::FETCH_NUM),
			$db->query('SELECT id, min_temp_c::text FROM storage_classes ORDER BY id')->fetchAll(PDO::FETCH_NUM),
		];

		try
		{
			DatabaseMigrationService::GetInstance()->MigrateDatabase();
			self::fail('The upgrade must refuse while a numeric column holds NaN or an infinity');
		}
		catch (PDOException $ex)
		{
			$message = $ex->getMessage();
			self::assertStringContainsString('Migration refused: 3 value(s) are NaN or infinite', $message);
			// One report for every column, so a repair of one does not reveal the next on rerun
			self::assertStringContainsString("products.calories: 1 row(s), sample (id, value): ($infinite, Infinity)", $message);
			self::assertStringContainsString("products.min_stock_amount: 1 row(s), sample (id, value): ($nan, NaN)", $message);
			self::assertStringContainsString("storage_classes.min_temp_c: 1 row(s), sample (id, value): ($classId, -Infinity)", $message);
			self::assertStringContainsString('No row has been changed', $message);
			self::assertStringContainsString('Choose an explicit repair and rerun migration', $message);
			self::assertStringContainsString("SELECT id, min_stock_amount FROM products WHERE NOT (min_stock_amount > '-Infinity' AND min_stock_amount < 'Infinity') ORDER BY id;", $message);
			self::assertStringNotContainsString("($good,", $message);
		}

		self::assertFalse($db->inTransaction());
		self::assertSame($before, [
			$db->query('SELECT id, min_stock_amount::text, calories::text FROM products ORDER BY id')->fetchAll(PDO::FETCH_NUM),
			$db->query('SELECT id, min_temp_c::text FROM storage_classes ORDER BY id')->fetchAll(PDO::FETCH_NUM),
		], 'no value was rewritten');
		self::assertSame(0, (int)$db->query('SELECT count(*) FROM migrations WHERE migration=313')->fetchColumn());
		self::assertSame([], self::finiteConstraints());

		$db->exec("UPDATE products SET min_stock_amount = 0 WHERE id = $nan; UPDATE products SET calories = NULL WHERE id = $infinite; UPDATE storage_classes SET min_temp_c = NULL WHERE id = $classId");
		DatabaseMigrationService::GetInstance()->MigrateDatabase();

		self::assertSame(self::expectedConstraintNames(), self::finiteConstraints());
		self::assertSame(1, (int)$db->query('SELECT count(*) FROM migrations WHERE migration=313')->fetchColumn());
	}

	/** The report counts every offending row but samples at most ten per column. */
	public function testTheSampleIsLimitedToTenRowsButTheCountIsComplete(): void
	{
		self::dropFiniteConstraints();
		for ($i = 0; $i < 12; $i++) { self::product('upgrade many ' . $i, 'Infinity'); }

		try
		{
			DatabaseMigrationService::GetInstance()->MigrateDatabase();
			self::fail('The upgrade must refuse');
		}
		catch (PDOException $ex)
		{
			self::assertStringContainsString('products.min_stock_amount: 12 row(s)', $ex->getMessage());
			preg_match('/products\.min_stock_amount: 12 row\(s\), sample \(id, value\): ([^.]*)\./', $ex->getMessage(), $match);
			self::assertSame(10, substr_count($match[1] ?? '', ', Infinity)'));
		}
		finally
		{
			self::$db->exec("UPDATE products SET min_stock_amount = 0 WHERE NOT (min_stock_amount > '-Infinity' AND min_stock_amount < 'Infinity')");
			DatabaseMigrationService::GetInstance()->MigrateDatabase();
		}
	}

	/** ADR-0029's lock-timeout case: a booking holding a product row lock makes the migration give up, not queue. */
	public function testMigrationGivesUpOnALockedRowAndRollsBackCleanly(): void
	{
		$db = self::$db;
		self::dropFiniteConstraints();
		$id = self::product('lock held', '1');

		$other = new PDO('pgsql:host=' . getenv('PGHOST') . ';port=' . getenv('PGPORT') . ';dbname=' . getenv('PHPUNIT_DB_NAME'),
			getenv('PGUSER'), getenv('PGPASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
		$other->exec('SET search_path TO ' . self::Schema() . ', public');
		$other->beginTransaction();

		try
		{
			$other->query('SELECT id FROM products WHERE id = ' . $id . ' FOR UPDATE')->fetchAll();
			$start = microtime(true);
			try
			{
				DatabaseMigrationService::GetInstance()->MigrateDatabase();
				self::fail('The migration must give up while a product row is locked');
			}
			catch (PDOException $ex)
			{
				self::assertSame('55P03', (string)$ex->getCode(), $ex->getMessage());
			}
			self::assertLessThan(20, microtime(true) - $start, 'the wait is bounded by lock_timeout');

			self::assertFalse($db->inTransaction());
			self::assertSame(0, (int)$db->query('SELECT count(*) FROM migrations WHERE migration=313')->fetchColumn());
			self::assertSame([], self::finiteConstraints());
		}
		finally
		{
			$other->rollBack();
			DatabaseMigrationService::GetInstance()->MigrateDatabase();
		}

		self::assertSame(self::expectedConstraintNames(), self::finiteConstraints());
	}
}
