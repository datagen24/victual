<?php

namespace Victual\Tests\Pgsql;

use PDO;
use Victual\Services\ApiKeyService;
use Victual\Tests\Support\PgsqlSchemaTestCase;
use Victual\Tests\Support\Subprocess;

/**
 * Issue #952 (maintainer decision 2026-10-18, option A), migration 0318: a quantity unit
 * conversion write is refused when it would make a factor the resolver evaluates, or that
 * factor's inverse, anything but a positive, finite, normal double, that is outside
 * 2^-1022..2^1022. The write rolls back. The API names the range and answers 400 for POST,
 * PUT, DELETE and barcode lookup.
 *
 * Every case builds its own quantity units, so a global conversion one case writes cannot reach
 * another. Factors are sent as %.17g strings cast to float8, which round-trip every double.
 */
class ConversionChainRangeTest extends PgsqlSchemaTestCase
{
	private static PDO $db;
	private static string $apiKey = '';
	private static int $locationId = 0;

	/** An ADMIN caller with an API key, and a location for lookup-created products. */
	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();

		self::$db = self::Pdo();
		self::$db->exec("INSERT INTO users(id, username, password) VALUES (9520, 'conversion-chain-range', 'fixture')");
		self::$db->exec("INSERT INTO user_permissions (user_id, permission_id) SELECT 9520, id FROM permission_hierarchy WHERE name = 'ADMIN'");
		self::$apiKey = bin2hex(random_bytes(25));
		self::$db->prepare("INSERT INTO api_keys (api_key, key_hint, user_id, expires, key_type) VALUES (?, ?, 9520, now() + interval '30 days', ?)")
			->execute([ApiKeyService::HashKey(self::$apiKey), substr(self::$apiKey, -4), ApiKeyService::API_KEY_TYPE_DEFAULT]);
		self::$locationId = (int)self::$db->query("INSERT INTO locations (name) VALUES ('CCR shelf') RETURNING id")->fetchColumn();
	}

	/** A quantity unit with a unique name; returns its id. */
	private static function unit(string $name): int
	{
		$statement = self::$db->prepare('INSERT INTO quantity_units (name, name_plural) VALUES (?, ?) RETURNING id');
		$statement->execute([$name . ' ' . bin2hex(random_bytes(8)), $name . 's ' . bin2hex(random_bytes(8))]);

		return (int)$statement->fetchColumn();
	}

	/** A product with the same quantity unit for buying, stocking, consuming and pricing. */
	private static function productStockedIn(int $unit): int
	{
		$statement = self::$db->prepare('INSERT INTO products (name, location_id, qu_id_purchase, qu_id_stock, qu_id_consume, qu_id_price) VALUES (?, ?, ?, ?, ?, ?) RETURNING id');
		$statement->execute(["CCR product stocked in $unit", self::$locationId, $unit, $unit, $unit, $unit]);

		return (int)$statement->fetchColumn();
	}

	/** A conversion written directly. Returns its id or throws the driver's exception on a refusal. */
	private static function conversion(int $from, int $to, float $factor, ?int $productId = null): int
	{
		$statement = self::$db->prepare('INSERT INTO quantity_unit_conversions (from_qu_id, to_qu_id, factor, product_id) VALUES (?, ?, CAST(? AS DOUBLE PRECISION), ?) RETURNING id');
		$statement->execute([$from, $to, sprintf('%.17g', $factor), $productId]);

		return (int)$statement->fetchColumn();
	}

	/** The SQLSTATE a direct conversion write raises, or null when it is accepted. */
	private static function refusal(int $from, int $to, float $factor): ?string
	{
		try
		{
			self::conversion($from, $to, $factor);
		}
		catch (\PDOException $ex)
		{
			return (string)($ex->errorInfo[0] ?? $ex->getCode());
		}

		return null;
	}

	/** Rows of quantity_unit_conversions and the resolved cache that touch $unitIds. */
	private static function touching(array $unitIds): array
	{
		$ids = implode(',', array_map('intval', $unitIds));

		return [
			'conversions' => self::$db->query("SELECT * FROM quantity_unit_conversions WHERE from_qu_id IN ($ids) OR to_qu_id IN ($ids) ORDER BY id")->fetchAll(PDO::FETCH_ASSOC),
			'cache' => self::$db->query("SELECT * FROM cache__quantity_unit_conversions_resolved WHERE from_qu_id IN ($ids) OR to_qu_id IN ($ids) ORDER BY id")->fetchAll(PDO::FETCH_ASSOC),
		];
	}

	/** One request through the real middleware as the ADMIN caller, in its own process. */
	private static function send(string $method, string $path, ?array $body = null, array $environment = [], ?callable $whileRunning = null, bool $logErrors = false): array
	{
		$spec = ['logErrors' => $logErrors, 'method' => $method, 'path' => $path, 'headers' => ['VICTUAL-API-KEY' => self::$apiKey]];
		if ($body !== null)
		{
			$spec['body'] = $body;
		}
		$env = array_merge(array_filter(array_merge($_SERVER, $_ENV), 'is_scalar'), [
			'RBAC_TEST_SCHEMA' => self::Schema(), 'PHPUNIT_DB_NAME' => getenv('PHPUNIT_DB_NAME'), 'VICTUAL_DATAPATH' => getenv('VICTUAL_DATAPATH'),
			'PGHOST' => getenv('PGHOST'), 'PGPORT' => getenv('PGPORT'), 'PGUSER' => getenv('PGUSER'), 'PGPASSWORD' => getenv('PGPASSWORD'), 'VICTUAL_ROOT' => VICTUAL_ROOT_PATH,
		], $environment);
		$process = Subprocess::start([PHP_BINARY, __DIR__ . '/request-subprocess-helper.php', base64_encode(json_encode($spec))], $env);
		try
		{
			if ($whileRunning !== null)
			{
				$whileRunning();
			}
			$finished = Subprocess::Completed($process->finish());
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
		if ($result['body'] !== '')
		{
			$result['body'] = json_decode($result['body'], true, flags: JSON_THROW_ON_ERROR);
		}

		if ($logErrors)
		{
			$result['stderr'] = $errors;
		}
		return $result;
	}

	/** Asserts the status and exact JSON body of a range refusal. */
	private static function assertRangeRefusal(array $response, string $what, string $subject): void
	{
		self::assertSame(400, $response['status'], "$what is refused: " . json_encode($response['body']));
		self::assertSame(['error_message' => "This quantity unit conversion would make $subject too large or too small to use: every conversion factor, including one reached through other conversions, and its inverse must be between 2^-1022 and 2^1022"], $response['body'], "$what says why");
	}

	private static function namedConversionSubject(int $fromId, int $toId, ?int $product = null): string
	{
		$from = self::$db->query("SELECT name FROM quantity_units WHERE id = $fromId")->fetchColumn();
		$to = self::$db->query("SELECT name FROM quantity_units WHERE id = $toId")->fetchColumn();

		return "the conversion from $from to $to" . ($product === null ? '' : " for product $product");
	}

	public static function conversionCreateBodies(): array
	{
		return [
			'global form' => [false, false],
			'product form' => [true, false],
			'API body carrying a userfields map' => [true, true],
			'global form with an empty LessQL list' => [false, false, ['notesList' => []]],
			'global form with an empty product relation' => [false, false, ['product' => []]],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('conversionCreateBodies')]
	public function testCreateReturnsTheForwardIdForTheUserfieldSave(bool $productSpecific, bool $withUserfields, array $extraFields = []): void
	{
		$from = self::unit('Form source');
		$to = self::unit('Form target');
		$product = $productSpecific ? self::productStockedIn($from) : null;
		$fieldName = "conversion_note_$from";
		$field = self::$db->prepare("INSERT INTO userfields (entity, name, caption, type) VALUES ('quantity_unit_conversions', ?, 'Conversion note', 'text-single-line') RETURNING id");
		$field->execute([$fieldName]);
		$fieldId = (int)$field->fetchColumn();

		$body = ['from_qu_id' => (string)$from, 'to_qu_id' => (string)$to, 'factor' => '4'] + $extraFields;
		if ($product !== null)
		{
			$body['product_id'] = (string)$product;
		}
		if ($withUserfields)
		{
			$body['userfields'] = [$fieldName => 'Value from a read response'];
		}
		$created = self::send('POST', '/api/objects/quantity_unit_conversions', $body);
		self::assertSame(200, $created['status'], json_encode($created['body']));

		$direction = self::$db->prepare('SELECT id FROM quantity_unit_conversions WHERE from_qu_id = ? AND to_qu_id = ? AND factor = ? AND product_id IS NOT DISTINCT FROM ?');
		$direction->execute([$to, $from, '0.25', $product]);
		self::assertNotFalse($direction->fetchColumn(), 'the inverse conversion exists');
		$direction->execute([$from, $to, '4', $product]);
		$forwardId = $direction->fetchColumn();
		self::assertNotFalse($forwardId, 'the submitted conversion exists');

		$notes = self::$db->prepare('SELECT object_id, value FROM userfield_values WHERE field_id = ?');
		$notes->execute([$fieldId]);
		self::assertSame([], $notes->fetchAll(PDO::FETCH_KEY_PAIR), 'only the userfields endpoint writes the note');
		$createdId = $created['body']['created_object_id'];
		$saved = self::send('PUT', "/api/userfields/quantity_unit_conversions/$createdId", [$fieldName => 'Four per pack']);
		self::assertSame(204, $saved['status'], json_encode($saved['body']));
		self::assertSame(['created_object_id' => (int)$forwardId], $created['body']);
		$notes->execute([$fieldId]);
		self::assertSame([(int)$forwardId => 'Four per pack'], $notes->fetchAll(PDO::FETCH_KEY_PAIR));
	}

	public static function validCreateFactors(): array
	{
		return [
			'global upper limit' => [false, '4.4942328371557898e307', 2.0 ** 1022],
			'product lower limit' => [true, '2.2250738585072014e-308', PHP_FLOAT_MIN],
			'JSON true' => [true, true, 1.0],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('validCreateFactors')]
	public function testCreateReturnsTheForwardIdAndCachesBothDirections(bool $productSpecific, string|bool $submitted, float $expected): void
	{
		$from = self::unit('Create source');
		$to = self::unit('Create target');
		$product = self::productStockedIn($to);
		$scope = $productSpecific ? $product : null;
		$response = self::send('POST', '/api/objects/quantity_unit_conversions', [
			'from_qu_id' => $from, 'to_qu_id' => $to, 'product_id' => $scope, 'factor' => $submitted,
		]);

		self::assertSame(200, $response['status']);
		$stored = self::touching([$from, $to])['conversions'];
		self::assertCount(2, $stored);
		$bySource = array_column($stored, null, 'from_qu_id');
		self::assertSame(['created_object_id' => (int)$bySource[$from]['id']], $response['body']);
		$cache = self::$db->prepare('SELECT factor FROM cache__quantity_unit_conversions_resolved WHERE product_id = ? AND from_qu_id = ? AND to_qu_id = ?');
		foreach ([[$from, $to, $expected], [$to, $from, 1.0 / $expected]] as [$source, $target, $factor])
		{
			self::assertSame($target, (int)$bySource[$source]['to_qu_id']);
			self::assertSame($scope, $bySource[$source]['product_id']);
			self::assertSame($factor, (float)$bySource[$source]['factor']);
			$cache->execute([$product, $source, $target]);
			self::assertSame($factor, (float)$cache->fetchColumn(), "cached factor from $source to $target");
		}
	}

	public function testInvalidCreateFieldsKeepTheNativeRefusalAndLeaveTheCacheAlone(): void
	{
		$from = self::unit('Invalid create source');
		$to = self::unit('Invalid create target');
		$product = self::productStockedIn($to);
		$fields = ['from_qu_id' => $from, 'to_qu_id' => $to, 'product_id' => $product];
		$before = self::touching([$from, $to]);
		$bodies = [
			'missing factor' => $fields,
			'unknown column' => $fields + ['factor' => 2, 'unknown_column' => 'rejected'],
			'empty relation overriding a unit' => $fields + ['factor' => 2, 'to_qu' => []],
			'null factor' => $fields + ['factor' => null],
			'false factor' => $fields + ['factor' => false],
			'non-finite factor' => $fields + ['factor' => 'Infinity'],
			'malformed factor' => $fields + ['factor' => 'not a factor'],
			'unrepresentable factor' => $fields + ['factor' => '1e309'],
			'missing target before the range check' => ['from_qu_id' => $from, 'factor' => '1e308'],
		];
		foreach ($bodies as $description => $body)
		{
			$response = self::send('POST', '/api/objects/quantity_unit_conversions', $body);
			self::assertSame(400, $response['status'], $description);
			self::assertSame(['error_message' => 'The database rejected this request - check that every value it carries suits the field it is for'], $response['body'], $description);
			self::assertSame($before, self::touching([$from, $to]), $description);
		}
	}

	public function testMovingBothUnitsKeepsTheConversionIdsAndReplacesBothCachedDirections(): void
	{
		$a = self::unit('Old source');
		$b = self::unit('Old target');
		$c = self::unit('New source');
		$d = self::unit('New target');
		$oldProduct = self::productStockedIn($b);
		$newProduct = self::productStockedIn($d);
		$id = self::conversion($a, $b, 4.0);
		$inverseId = self::$db->query("SELECT id FROM quantity_unit_conversions WHERE from_qu_id = $b AND to_qu_id = $a")->fetchColumn();
		$cache = fn () => self::$db->query("SELECT product_id, from_qu_id, to_qu_id, factor::double precision
			FROM cache__quantity_unit_conversions_resolved WHERE product_id IN ($oldProduct, $newProduct)
			AND from_qu_id <> to_qu_id ORDER BY product_id, from_qu_id")->fetchAll(PDO::FETCH_NUM);
		self::assertSame([[$oldProduct, $a, $b, 4.0], [$oldProduct, $b, $a, 0.25]], $cache());

		$response = self::send('PUT', "/api/objects/quantity_unit_conversions/$id", ['from_qu_id' => $c, 'to_qu_id' => $d]);

		self::assertSame(204, $response['status'], json_encode($response['body']));
		self::assertSame('', $response['body']);
		self::assertSame([[$id, $c, $d], [$inverseId, $d, $c]], self::$db->query("SELECT id, from_qu_id, to_qu_id
			FROM quantity_unit_conversions WHERE from_qu_id IN ($a, $b, $c, $d) ORDER BY from_qu_id")->fetchAll(PDO::FETCH_NUM));
		self::assertSame([[$newProduct, $c, $d, 4.0], [$newProduct, $d, $c, 0.25]], $cache());
	}

	public function testMovingBothUnitsRefusesAnInvalidChainAtTheOldPair(): void
	{
		$a = self::unit('Former source');
		$b = self::unit('Intermediate unit');
		$c = self::unit('Former target');
		$d = self::unit('Replacement source');
		$e = self::unit('Replacement target');
		self::productStockedIn($c);
		$id = self::conversion($a, $c, 1.0);
		self::conversion($b, $c, 2.0 ** 511);
		self::conversion($a, $b, 2.0 ** 512);
		$units = [$a, $b, $c, $d, $e];
		$before = self::touching($units);

		$response = self::send('PUT', "/api/objects/quantity_unit_conversions/$id", ['from_qu_id' => $d, 'to_qu_id' => $e]);

		self::assertRangeRefusal($response, 'a move that exposes an out-of-range path', self::namedConversionSubject($a, $c));
		self::assertSame($before, self::touching($units));
	}

	public function testMovingBothUnitsKeepsOneCacheRowPerDirectionAfterAConcurrentFactorEdit(): void
	{
		$a = self::unit('Moving source');
		$b = self::unit('Moving target');
		$c = self::unit('Replacement source');
		$d = self::unit('Replacement target');
		$e = self::unit('Unrelated source');
		$f = self::unit('Unrelated target');
		$product = self::productStockedIn($b);
		$move = self::conversion($a, $b, 2, $product);
		$edit = self::conversion($e, $f, 3, $product);

		self::$db->beginTransaction();
		try
		{
			self::$db->exec("UPDATE quantity_unit_conversions SET factor = 4 WHERE id = $edit");
			$response = self::send('PUT', "/api/objects/quantity_unit_conversions/$move", [
				'from_qu_id' => $c, 'to_qu_id' => $d,
			], whileRunning: function ()
			{
				self::waitForBlockedConversionWrite();
				self::$db->commit();
			});
		}
		finally
		{
			if (self::$db->inTransaction())
			{
				self::$db->rollBack();
			}
		}

		self::assertSame(204, $response['status'], json_encode($response['body']));
		self::assertSame([[$c, $d, 2.0], [$d, $c, 0.5], [$e, $f, 4.0], [$f, $e, 0.25]],
			self::$db->query("SELECT from_qu_id, to_qu_id, factor::double precision FROM cache__quantity_unit_conversions_resolved
				WHERE product_id = $product AND from_qu_id <> to_qu_id ORDER BY from_qu_id")->fetchAll(PDO::FETCH_NUM));
	}

	public function testAnOutOfRangeDirectFactorIsRefusedBeforeResolvingAChain(): void
	{
		$a = self::unit('Direct source');
		$b = self::unit('Direct target');
		$c = self::unit('Existing target');
		$product = self::productStockedIn($b);
		$precedingId = self::conversion($b, $c, 2.0);
		$before = self::touching([$a, $b, $c]);
		foreach ([['factor' => 2.0 ** 1023], ['product_id' => $product, 'factor' => '2.225073858507201e-308']] as $fields)
		{
			$response = self::send('POST', '/api/objects/quantity_unit_conversions', ['from_qu_id' => $a, 'to_qu_id' => $b] + $fields);
			self::assertRangeRefusal($response, 'a direct factor', 'its own factor');
			self::assertSame($before, self::touching([$a, $b, $c]));
		}
		// The preceding inverse and each rejected insert consumed one id.
		self::assertSame($precedingId + 4, self::conversion($a, $b, 1.0));
	}

	public function testUncommittedOrdinaryInsertDoesNotHideTheRangeRefusal(): void
	{
		$from = self::unit('Concurrent ordinary source');
		$to = self::unit('Concurrent ordinary target');
		self::$db->beginTransaction();
		try
		{
			self::conversion($from, $to, 2.0);
			$before = self::touching([$from, $to]);
			$response = self::send('POST', '/api/objects/quantity_unit_conversions', [
				'from_qu_id' => $from, 'to_qu_id' => $to, 'factor' => '1e308',
			], ['PGOPTIONS' => '-c lock_timeout=3000']);
			self::assertRangeRefusal($response, 'a concurrent insert', 'its own factor');
			self::assertSame($before, self::touching([$from, $to]));
		}
		finally
		{
			self::$db->rollBack();
		}
	}

	public function testCreateWaitsForTheMergeLockAndRefusesADuplicateBeforeItsOwnFactor(): void
	{
		$from = self::unit('Concurrent create source');
		$to = self::unit('Concurrent create target');
		$product = self::productStockedIn($to);
		self::$db->beginTransaction();
		try
		{
			self::$db->exec('LOCK TABLE quantity_unit_conversions IN SHARE MODE');
			self::conversion($from, $to, 2.0, $product);
			$before = self::touching([$from, $to]);
			$response = self::send('POST', '/api/objects/quantity_unit_conversions', [
				'from_qu_id' => $from, 'to_qu_id' => $to, 'product_id' => $product, 'factor' => '1e308',
			], whileRunning: function ()
			{
				self::waitForBlockedConversionWrite();
				self::$db->commit();
			});
		}
		finally
		{
			if (self::$db->inTransaction())
			{
				self::$db->rollBack();
			}
		}
		self::assertSame(400, $response['status']);
		self::assertSame(['error_message' => 'The database rejected this request - check that every value it carries suits the field it is for'], $response['body']);
		self::assertSame($before, self::touching([$from, $to]));
	}

	public function testCreateRollsBackAnInvalidResultAndADeferredRangeBackstop(): void
	{
		[$a, $b] = array_map(self::unit(...), ['A', 'B']);
		$product = self::productStockedIn($b);
		$before = self::touching([$a, $b]);
		$send = static fn () => self::send('POST', '/api/objects/quantity_unit_conversions', [
			'from_qu_id' => $a, 'to_qu_id' => $b, 'factor' => 2, 'product_id' => $product,
		], logErrors: true);

		$migrator = self::MigratorPdo();
		$original = $migrator->query("SELECT pg_get_functiondef('public.create_quantity_unit_conversion'::regproc)")->fetchColumn();
		try
		{
			$migrator->exec(str_replace('to_jsonb(created_id)', 'to_jsonb(false)', $original, $count));
			self::assertSame(1, $count);
			$response = $send();
			self::assertSame(500, $response['status']);
			self::assertStringContainsString('The database returned an invalid domain operation result', $response['stderr']);
			self::assertSame($before, self::touching([$a, $b]));
		}
		finally
		{
			$migrator->exec($original);
		}

		$migrator->exec("CREATE FUNCTION fail_conversion_create() RETURNS trigger LANGUAGE plpgsql AS \$\$
			BEGIN RAISE EXCEPTION 'Private diagnostic' USING ERRCODE = 'VQ952'; END \$\$;
			CREATE CONSTRAINT TRIGGER fail_conversion_create AFTER INSERT ON quantity_unit_conversions
			DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION fail_conversion_create()");
		try
		{
			$response = $send();
			self::assertSame(400, $response['status']);
			self::assertSame(['error_message' => 'This quantity unit conversion would make a conversion factor too large or too small to use'], $response['body']);
			self::assertStringContainsString('quantity_unit_conversion.create', $response['stderr']);
			self::assertStringContainsString($response['headers']['X-Request-Id'][0], $response['stderr']);
			self::assertStringNotContainsString('Private diagnostic', $response['stderr']);
			self::assertSame($before, self::touching([$a, $b]));
		}
		finally
		{
			$migrator->exec('DROP TRIGGER fail_conversion_create ON quantity_unit_conversions; DROP FUNCTION fail_conversion_create()');
		}
	}

	public static function overlappingInserts(): array
	{
		return [
			'first adjacent global' => [false, false],
			'product meets global' => [true, false],
			'global meets product through a stored pair' => [false, true],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('overlappingInserts')]
	public function testPostChainWaitsForAnOverlappingInsert(bool $productFirst, bool $bridge): void
	{
		[$a, $b, $c, $d] = array_map(self::unit(...), range('A', 'D'));
		$product = $productFirst || $bridge ? self::productStockedIn($d) : null;
		if ($bridge)
		{
			self::conversion($b, $c, 1);
		}
		self::$db->beginTransaction();
		try
		{
			self::conversion($bridge ? $c : $b, $d, 2.0 ** 511, $productFirst ? $product : null);
			$before = self::touching([$a, $b, $c, $d]);
			$response = self::send('POST', '/api/objects/quantity_unit_conversions', [
				'from_qu_id' => $a, 'to_qu_id' => $b, 'factor' => 2.0 ** 512, 'product_id' => $bridge ? $product : null,
			], whileRunning: function ()
			{
				self::waitForBlockedConversionWrite();
				self::$db->commit();
			});
		}
		finally
		{
			if (self::$db->inTransaction())
			{
				self::$db->rollBack();
			}
		}
		self::assertRangeRefusal($response, 'overlapping inserts', self::namedConversionSubject($a, $d, $product));
		self::assertSame($before, self::touching([$a, $b, $c, $d]));
	}

	public function testPostChainKeepsBothDirectionsOfAThirdProductsCacheExactlyOnce(): void
	{
		[$a, $b, $c, $d] = array_map(self::unit(...), range('A', 'D'));
		$first = self::productStockedIn($b);
		$second = self::productStockedIn($c);
		$third = self::productStockedIn($a);
		self::conversion($a, $c, 4, $third);
		self::$db->beginTransaction();
		try
		{
			self::conversion($a, $b, 2, $first);
			$response = self::send('POST', '/api/objects/quantity_unit_conversions', [
				'from_qu_id' => $c, 'to_qu_id' => $d, 'factor' => 3, 'product_id' => $second,
			], whileRunning: function ()
			{
				self::waitForBlockedConversionWrite();
				self::$db->commit();
			});
		}
		finally
		{
			if (self::$db->inTransaction())
			{
				self::$db->rollBack();
			}
		}
		self::assertSame(200, $response['status'], json_encode($response['body']));
		self::assertSame(["/$a/$c/", "/$c/$a/"], self::$db->query("SELECT path FROM cache__quantity_unit_conversions_resolved
			WHERE product_id = $third AND from_qu_id <> to_qu_id ORDER BY from_qu_id")->fetchAll(PDO::FETCH_COLUMN));
	}

	#[\PHPUnit\Framework\Attributes\TestWith(['merge'])]
	#[\PHPUnit\Framework\Attributes\TestWith(['factor'])]
	#[\PHPUnit\Framework\Attributes\TestWith(['move'])]
	#[\PHPUnit\Framework\Attributes\TestWith(['shared'])]
	public function testPostChainSeesTheFactorCommittedDuringTheWriteWait(string $change): void
	{
		[$a, $b, $c, $d, $e] = array_map(self::unit(...), range('A', 'E'));
		$product = self::productStockedIn($change === 'shared' ? $b : $c);
		$edge = match ($change)
		{
			'move' => self::conversion($d, $e, 1, $product),
			'shared' => self::conversion($d, $c, 1, $product),
			default => self::conversion($b, $c, 1, $product),
		};

		self::$db->beginTransaction();
		try
		{
			if ($change === 'merge')
			{
				self::$db->exec('LOCK TABLE quantity_unit_conversions IN SHARE MODE');
			}
			self::$db->exec("UPDATE quantity_unit_conversions SET from_qu_id = $b, to_qu_id = $c, factor = power(2::float8, 511) WHERE id = $edge");
			$before = self::touching([$a, $b, $c]);
			$response = self::send('POST', '/api/objects/quantity_unit_conversions', [
				'from_qu_id' => $a, 'to_qu_id' => $b, 'factor' => 2.0 ** 512, 'product_id' => $product,
			], whileRunning: function ()
			{
				self::waitForBlockedConversionWrite();
				self::$db->commit();
			});
		}
		finally
		{
			if (self::$db->inTransaction())
			{
				self::$db->rollBack();
			}
		}

		self::assertRangeRefusal($response, 'a newly committed product chain', self::namedConversionSubject($a, $c, $product));
		self::assertSame($before, self::touching([$a, $b, $c]));
		// Both the successful edge and the refused chain reserve two conversion ids.
		self::assertSame($edge + 4, self::conversion($a, $b, 1, $product));
	}

	public function testPostChainDoesNotWaitOnADisconnectedWrite(): void
	{
		[$a, $b, $c, $d, $e] = array_map(self::unit(...), range('A', 'E'));
		self::conversion($b, $c, 2.0 ** 511);
		$before = self::touching([$a, $b, $c]);
		self::$db->beginTransaction();
		try
		{
			self::conversion($d, $e, 3);
			$response = self::send('POST', '/api/objects/quantity_unit_conversions', [
				'from_qu_id' => $a, 'to_qu_id' => $b, 'factor' => 2.0 ** 512,
			], ['PGOPTIONS' => '-c lock_timeout=3000']);
			self::assertRangeRefusal($response, 'an independent global chain', self::namedConversionSubject($a, $c));
			self::assertSame($before, self::touching([$a, $b, $c]));
		}
		finally
		{
			self::$db->rollBack();
		}
	}

	private static function waitForBlockedConversionWrite(): void
	{
		$deadline = microtime(true) + 10;
		while (!self::$db->query('SELECT EXISTS (SELECT FROM pg_locks WHERE NOT granted AND pg_backend_pid() = ANY(pg_blocking_pids(pid)))')->fetchColumn())
		{
			if (microtime(true) >= $deadline)
			{
				self::fail('the conversion write did not wait for the concurrent transaction');
			}
			usleep(20000);
		}
	}

	/** Issue #952's case: B→C at 1e10 exists, and A→B at 1e300 would resolve A→C at 1e310. Refused through the API, with nothing written. */
	public function testAChainThatOverflowsIsRefusedWithASpecificMessageAndNothingWritten(): void
	{
		$a = self::unit('CCR a');
		$b = self::unit('CCR b');
		$c = self::unit('CCR c');
		self::conversion($b, $c, 1e10);
		$before = self::touching([$a, $b, $c]);

		$response = self::send('POST', '/api/objects/quantity_unit_conversions', ['from_qu_id' => $a, 'to_qu_id' => $b, 'factor' => 1e300]);

		self::assertRangeRefusal($response, 'a factor whose chain overflows', 'a conversion it is chained with');
		self::assertSame($before, self::touching([$a, $b, $c]), 'neither the conversion, its inverse nor a cache row was written');
		self::assertNull(self::refusal($a, $b, 1e290), 'a chain that stays in range, 1e300, is accepted');
	}

	public function testPostChainRechecksADuplicateAfterTheInsertWait(): void
	{
		[$a, $b] = array_map(self::unit(...), ['A', 'B']);
		self::$db->beginTransaction();
		try
		{
			self::conversion($a, $b, 2);
			$before = self::touching([$a, $b]);
			$response = self::send('POST', '/api/objects/quantity_unit_conversions', [
				'from_qu_id' => $b, 'to_qu_id' => $a, 'factor' => 3,
			], whileRunning: function ()
			{
				self::waitForBlockedConversionWrite();
				self::$db->commit();
			});
		}
		finally
		{
			if (self::$db->inTransaction())
			{
				self::$db->rollBack();
			}
		}
		self::assertSame(400, $response['status']);
		self::assertSame(['error_message' => 'The database rejected this request - check that every value it carries suits the field it is for'], $response['body']);
		self::assertSame($before, self::touching([$a, $b]));
	}

	/** Reproduce duplicate rows left by earlier versions using a snapshot from before the first insert. */
	public function testDuplicateConversionPrecedesTheDirectFactorRefusal(): void
	{
		$a = self::unit('Duplicate source');
		$b = self::unit('Duplicate target');
		$other = \Victual\Tests\Support\SuiteConnection::AsApplication();
		$other->beginTransaction();
		try
		{
			$other->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
			$other->query('SELECT count(*) FROM quantity_unit_conversions')->fetchColumn();
			$id = self::conversion($a, $b, 2.0);
			$other->exec("INSERT INTO quantity_unit_conversions (from_qu_id, to_qu_id, factor) VALUES ($a, $b, 3)");
			$other->commit();
		}
		finally
		{
			if ($other->inTransaction())
			{
				$other->rollBack();
			}
		}

		$before = self::touching([$a, $b]);
		self::assertCount(4, $before['conversions']);
		$response = self::send('PUT', "/api/objects/quantity_unit_conversions/$id", ['factor' => '1e-310']);
		self::assertSame(400, $response['status']);
		self::assertSame(['error_message' => 'The database rejected this request - check that every value it carries suits the field it is for'], $response['body']);
		self::assertSame($before, self::touching([$a, $b]));
	}

	/** The reciprocal: B→C at 1e-10 and A→B at 1e-300 would resolve A→C at 1e-310, a subnormal. Refused too. */
	public function testAChainThatUnderflowsToASubnormalIsRefused(): void
	{
		$a = self::unit('CCR a');
		$b = self::unit('CCR b');
		$c = self::unit('CCR c');
		self::conversion($b, $c, 1e-10);
		$before = self::touching([$a, $b, $c]);

		$response = self::send('POST', '/api/objects/quantity_unit_conversions', ['from_qu_id' => $a, 'to_qu_id' => $b, 'factor' => 1e-300]);

		self::assertRangeRefusal($response, 'a factor whose chain is subnormal', 'a conversion it is chained with');
		self::assertSame($before, self::touching([$a, $b, $c]), 'the conversions, their inverses and the cache are unchanged');
		self::assertSame([], self::touching([$a])['conversions'], 'nothing was written');
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('multilineChains')]
	public function testNamedChainQuotesOnlyMultilineUnitNames(bool $specific, string $from, string $to, string $display): void
	{
		$a = self::unit('Source');
		$b = self::unit('Box');
		$c = self::unit('Target');
		$rename = self::$db->prepare('UPDATE quantity_units SET name = ? WHERE id = ?');
		$rename->execute([$from, $a]);
		$rename->execute([$to, $c]);
		$product = $specific ? self::productStockedIn($c) : null;
		self::conversion($b, $c, 2.0 ** 511, $product);
		$before = self::touching([$a, $b, $c]);

		$response = self::send('POST', '/api/objects/quantity_unit_conversions', ['from_qu_id' => $a, 'to_qu_id' => $b, 'factor' => 2.0 ** 512, 'product_id' => $product]);

		self::assertSame($before, self::touching([$a, $b, $c]));
		self::assertSame([$from, $to], self::$db->query("SELECT name FROM quantity_units WHERE id IN ($a, $c) ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));
		self::assertRangeRefusal($response, 'a chain with a multiline unit', "the conversion from $display" . ($specific ? " for product $product" : ''));
	}

	public static function multilineChains(): array
	{
		return [
			'global source' => [false, "Scoop\nsingle", 'Crate', '"Scoop\nsingle" to Crate'],
			'product target' => [true, 'Scoop\n', "Crate\r\nlarge", 'Scoop\n to "Crate\r\nlarge"'],
			'both names' => [true, "Cuillère\n\"single\"", "Crate\n{from_unit}", '"Cuillère\n\"single\"" to "Crate\n{from_unit}"'],
		];
	}

	public function testDeletingAGlobalConversionKeepsProductMinusOneSeparateInBothDirections(): void
	{
		$a = self::unit('Global and product source');
		$b = self::unit('Global and product target');
		$statement = self::$db->prepare('INSERT INTO products (id, name, location_id, qu_id_purchase, qu_id_stock, qu_id_consume, qu_id_price) VALUES (-1, ?, ?, ?, ?, ?, ?)');
		$statement->execute(['Imported product', self::$locationId, $a, $a, $a, $a]);
		$global = self::conversion($a, $b, 3);
		$local = self::conversion($a, $b, 2, -1);
		$pair = static fn () => self::touching([$a, $b])['conversions'];
		$forProduct = array_values(array_filter($pair(), static fn ($row) => $row['product_id'] === -1));
		self::assertCount(2, $forProduct);

		$response = self::send('DELETE', "/api/objects/quantity_unit_conversions/$global");

		self::assertSame(204, $response['status']);
		self::assertSame('', $response['body']);
		self::assertSame($forProduct, $pair());

		self::conversion($a, $b, 4);
		$globals = array_values(array_filter($pair(), static fn ($row) => $row['product_id'] === null));
		self::assertCount(2, $globals);
		$response = self::send('DELETE', "/api/objects/quantity_unit_conversions/$local");
		self::assertSame(204, $response['status']);
		self::assertSame('', $response['body']);
		self::assertSame($globals, $pair());
	}

	public static function routeEndpoints(): array
	{
		return ['existing units' => [true], 'missing middle units' => [false]];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('routeEndpoints')]
	public function testDeleteRemovesDisconnectedGlobalRoutes(bool $known): void
	{
		$a = self::unit('Global source');
		$b = $known ? self::unit('Global inner source') : -9001;
		$c = $known ? self::unit('Global inner target') : -9002;
		$d = self::unit('Global target');
		self::conversion($a, $b, 1);
		$id = self::conversion($b, $c, 1);
		self::conversion($c, $d, 1);
		$p = self::productStockedIn($a);
		$query = "SELECT path FROM cache__quantity_unit_conversions_resolved WHERE product_id = $p AND (from_qu_id, to_qu_id) IN (($a, $d), ($d, $a))";
		self::assertCount(2, self::$db->query($query)->fetchAll(PDO::FETCH_COLUMN));

		$response = self::send('DELETE', "/api/objects/quantity_unit_conversions/$id");

		self::assertSame(204, $response['status']);
		self::assertSame([], self::$db->query($query)->fetchAll(PDO::FETCH_COLUMN));
	}

	public function testDeletingAGlobalEdgeWithNoNamedIntermediateUnitsRefreshesProductsAtBothEnds(): void
	{
		$a = self::unit('Named source');
		$d = self::unit('Named target');
		$p = self::productStockedIn($a);
		self::conversion(-9011, -9012, 1);
		$id = self::conversion(-9012, -9013, 1);
		self::conversion(-9013, -9014, 1);
		self::conversion($a, -9011, 1, $p);
		self::conversion(-9014, $d, 1, $p);
		$query = "SELECT path FROM cache__quantity_unit_conversions_resolved WHERE product_id = $p AND (from_qu_id, to_qu_id) IN (($a, $d), ($d, $a))";
		self::assertCount(2, self::$db->query($query)->fetchAll(PDO::FETCH_COLUMN));

		$response = self::send('DELETE', "/api/objects/quantity_unit_conversions/$id");

		self::assertSame(204, $response['status']);
		self::assertSame([], self::$db->query($query)->fetchAll(PDO::FETCH_COLUMN));
	}

	public static function routeProducts(): array
	{
		return ['existing product' => [true], 'missing product' => [false]];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('routeProducts')]
	public function testDeleteRestoresBothAlternateRoutes(bool $known): void
	{
		[$a, $b, $c, $d, $e, $f, $g] = array_map(self::unit(...), range('A', 'G'));
		$p = $known ? self::productStockedIn($a) : -9003;
		self::conversion($a, $b, 1, $p);
		$id = self::conversion($b, $c, 1, $p);
		foreach ([[$c, $d], [$a, $e], [$e, $f], [$f, $g], [$g, $d]] as [$from, $to])
		{
			self::conversion($from, $to, 1, $p);
		}
		$query = "SELECT path FROM cache__quantity_unit_conversions_resolved WHERE product_id = $p AND (from_qu_id, to_qu_id) IN (($a, $d), ($d, $a)) ORDER BY from_qu_id";
		self::assertSame(["/$a/$b/$c/$d/", "/$d/$c/$b/$a/"], self::$db->query($query)->fetchAll(PDO::FETCH_COLUMN));

		$response = self::send('DELETE', "/api/objects/quantity_unit_conversions/$id");

		self::assertSame(204, $response['status']);
		self::assertSame(["/$a/$e/$f/$g/$d/", "/$d/$g/$f/$e/$a/"], self::$db->query($query)->fetchAll(PDO::FETCH_COLUMN));
	}

	public function testDeletingAnEdgeRollsBackWhenTheAlternateProductRouteIsOutOfRange(): void
	{
		$units = array_map(self::unit(...), range('A', 'G'));
		[$a, $b, $c, $d, $e, $f, $g] = $units;
		$p = self::productStockedIn($a);
		self::conversion($a, $b, 2, $p);
		$id = self::conversion($b, $c, 1, $p);
		self::conversion($c, $d, 2, $p);

		// Only the A to D pair crosses the limit. The routes starting at B or ending at C reach exactly 2^1022.
		self::conversion($a, $e, 2.0 ** 512, $p);
		self::conversion($e, $f, 1, $p);
		self::conversion($f, $g, 1, $p);
		self::conversion($g, $d, 2.0 ** 511, $p);
		$before = self::touching($units);

		$response = self::send('DELETE', "/api/objects/quantity_unit_conversions/$id");

		self::assertRangeRefusal($response, 'a delete exposing an invalid alternate route', self::namedConversionSubject($a, $d, $p));
		self::assertSame($before, self::touching($units));
	}

	public function testDeleteWaitsForTheFirstAdjacentGlobalConversionsWithoutACachedPath(): void
	{
		[$a, $b, $c] = array_map(self::unit(...), range('A', 'C'));
		$id = self::conversion($a, $c, 1);
		self::assertSame([], self::touching([$a, $b, $c])['cache']);

		self::$db->beginTransaction();
		try
		{
			self::conversion($b, $c, 2.0 ** 511);
			self::conversion($a, $b, 2.0 ** 512);
			$before = self::touching([$a, $b, $c]);
			$response = self::send('DELETE', "/api/objects/quantity_unit_conversions/$id", whileRunning: function ()
			{
				self::waitForBlockedConversionWrite();
				self::$db->commit();
			});
		}
		finally
		{
			if (self::$db->inTransaction())
			{
				self::$db->rollBack();
			}
		}

		self::assertRangeRefusal($response, 'a newly connected global path', self::namedConversionSubject($a, $c));
		self::assertSame($before, self::touching([$a, $b, $c]));
	}

	public static function isolatedPairs(): array
	{
		return [
			'cached product' => [false, true],
			'uncached product' => [false, false],
			'cached global' => [true, true],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('isolatedPairs')]
	public function testDeletingAnIsolatedPairDoesNotWaitForAnUnrelatedFactorEdit(bool $global, bool $cached): void
	{
		[$a, $b, $c, $d] = array_map(self::unit(...), range('A', 'D'));
		$product = self::productStockedIn($a);
		$id = self::conversion($a, $b, 2, $global ? null : $product);
		if (!$cached)
		{
			// Exercise a product-specific pair with no rows available to prelock.
			self::$db->exec("DELETE FROM cache__quantity_unit_conversions_resolved WHERE product_id = $product");
		}
		self::assertSame($cached, (bool)self::$db->query("SELECT EXISTS (SELECT FROM cache__quantity_unit_conversions_resolved
			WHERE product_id = $product AND from_qu_id = $a AND to_qu_id = $b)")->fetchColumn());
		$edit = self::conversion($c, $d, 3, $product);

		self::$db->beginTransaction();
		try
		{
			self::$db->exec("UPDATE quantity_unit_conversions SET factor = 4 WHERE id = $edit");
			$response = self::send('DELETE', "/api/objects/quantity_unit_conversions/$id", environment: ['PGOPTIONS' => '-c lock_timeout=3000']);
			self::assertSame(204, $response['status'], json_encode($response['body']));
		}
		finally
		{
			self::$db->rollBack();
		}
	}

	public function testDeletingAConnectedPairKeepsOneCacheRowPerDirectionAfterAConcurrentFactorEdit(): void
	{
		[$a, $b, $c, $d, $e] = array_map(self::unit(...), range('A', 'E'));
		$product = self::productStockedIn($a);
		$id = self::conversion($a, $b, 2, $product);
		self::conversion($b, $c, 8, $product);
		$edit = self::conversion($d, $e, 3, $product);

		self::$db->beginTransaction();
		try
		{
			self::$db->exec("UPDATE quantity_unit_conversions SET factor = 4 WHERE id = $edit");
			$response = self::send('DELETE', "/api/objects/quantity_unit_conversions/$id", whileRunning: function ()
			{
				self::waitForBlockedConversionWrite();
				self::$db->commit();
			});
		}
		finally
		{
			if (self::$db->inTransaction())
			{
				self::$db->rollBack();
			}
		}

		self::assertSame(204, $response['status'], json_encode($response['body']));
		self::assertSame([[$b, $c, 8.0], [$c, $b, 0.125], [$d, $e, 4.0], [$e, $d, 0.25]],
			self::$db->query("SELECT from_qu_id, to_qu_id, factor::double precision FROM cache__quantity_unit_conversions_resolved
				WHERE product_id = $product AND from_qu_id <> to_qu_id ORDER BY from_qu_id")->fetchAll(PDO::FETCH_NUM));
	}

	public function testDeleteSeesTheCacheReplacementFromAnAdjacentInsert(): void
	{
		[$a, $b, $c] = array_map(self::unit(...), range('A', 'C'));
		$product = self::productStockedIn($a);
		$id = self::conversion($a, $b, 2, $product);

		self::$db->beginTransaction();
		try
		{
			self::conversion($b, $c, 4, $product);
			$response = self::send('DELETE', "/api/objects/quantity_unit_conversions/$id", whileRunning: function ()
			{
				self::waitForBlockedConversionWrite();
				self::$db->commit();
			});
		}
		finally
		{
			if (self::$db->inTransaction())
			{
				self::$db->rollBack();
			}
		}

		self::assertSame(204, $response['status'], json_encode($response['body']));
		self::assertSame([[$b, $c, 4.0], [$c, $b, 0.25]],
			self::$db->query("SELECT from_qu_id, to_qu_id, factor::double precision FROM cache__quantity_unit_conversions_resolved
				WHERE product_id = $product AND from_qu_id <> to_qu_id ORDER BY from_qu_id")->fetchAll(PDO::FETCH_NUM));
	}

	public function testMergeKeepsTheShorterRouteWhenBothProductsHaveTheSameMiddleEdge(): void
	{
		[$a, $b, $c, $d, $e, $f, $g] = array_map(self::unit(...), range('A', 'G'));
		$removed = self::productStockedIn($a);
		$kept = self::productStockedIn($d);
		self::$db->exec("UPDATE products SET qu_id_stock = $a, qu_id_purchase = $a, qu_id_consume = $a, qu_id_price = $a WHERE id = $kept");
		self::conversion($b, $c, 1, $kept);
		self::conversion($a, $b, 2, $removed);
		self::conversion($b, $c, 1, $removed);
		self::conversion($c, $d, 2, $removed);
		self::conversion($a, $e, 2.0 ** 512, $removed);
		self::conversion($e, $f, 1, $removed);
		self::conversion($f, $g, 1, $removed);
		self::conversion($g, $d, 2.0 ** 511, $removed);

		$response = self::send('POST', "/api/stock/products/$kept/merge/$removed", []);

		self::assertSame(204, $response['status'], json_encode($response['body']));
		self::assertSame(4.0, (float)self::$db->query("SELECT factor FROM cache__quantity_unit_conversions_resolved
			WHERE product_id = $kept AND from_qu_id = $a AND to_qu_id = $d")->fetchColumn());
	}

	public function testDeletesOnDifferentProductsLockSharedUnitPathsInTheSameOrder(): void
	{
		[$a, $b, $c] = array_map(self::unit(...), range('A', 'C'));
		$identity = self::productStockedIn($b);
		$other = self::productStockedIn($a);
		$first = self::productStockedIn($c);
		$one = self::conversion($a, $b, 2, $first);
		$two = self::conversion($b, $c, 4, $other);
		self::assertSame(1, self::$db->exec("UPDATE cache__quantity_unit_conversions_resolved SET id = -9015
			WHERE product_id = $identity AND from_qu_id = $b AND to_qu_id = $b"));

		self::$db->beginTransaction();
		try
		{
			// Both refreshes include B and the other product's pair. Hold the
			// first shared path so the request cannot finish before the second delete.
			$shared = self::$db->query("SELECT id FROM cache__quantity_unit_conversions_resolved
				WHERE path LIKE '%/$b/%' ORDER BY id LIMIT 1 FOR UPDATE")->fetchColumn();
			self::assertSame(-9015, $shared);
			$response = self::send('DELETE', "/api/objects/quantity_unit_conversions/$one", whileRunning: function () use ($two)
			{
				self::waitForBlockedConversionWrite();
				self::$db->exec("DELETE FROM quantity_unit_conversions WHERE id = $two");
				self::$db->commit();
			});
		}
		finally
		{
			if (self::$db->inTransaction())
			{
				self::$db->rollBack();
			}
		}

		self::assertSame(204, $response['status'], json_encode($response['body']));
		self::assertSame([], self::touching([$b])['conversions']);
		self::assertSame([[$b, $b]], self::$db->query("SELECT from_qu_id, to_qu_id FROM cache__quantity_unit_conversions_resolved
			WHERE from_qu_id = $b OR to_qu_id = $b")->fetchAll(PDO::FETCH_NUM));
	}

	public static function namedChains(): array
	{
		return [
			'global' => [false, 'Small scoop', 'Large crate'],
			'product-specific' => [true, 'Small scoop', 'Large crate'],
			'global with literal placeholders' => [false, 'Scoop {to_unit}', 'Crate {from_unit}'],
			'product-specific with literal placeholders' => [true, 'Cuillère "{to_unit}"', 'Crate {product_id}']
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('namedChains')]
	public function testRangeRefusalNamesBothUnitsAndTheProductWhenApplicable(bool $productSpecific, string $fromName, string $toName): void
	{
		$a = self::unit($fromName);
		$b = self::unit('Box');
		$c = self::unit($toName);
		$product = $productSpecific ? self::productStockedIn($c) : null;
		self::conversion($b, $c, 2.0 ** 511, $product);
		$before = self::touching([$a, $b, $c]);

		$response = self::send('POST', '/api/objects/quantity_unit_conversions', ['from_qu_id' => $a, 'to_qu_id' => $b, 'factor' => 2.0 ** 512, 'product_id' => $product]);

		self::assertRangeRefusal($response, 'a named chain', self::namedConversionSubject($a, $c, $product));
		self::assertSame($before, self::touching([$a, $b, $c]));
	}

	/** Chained factors of exactly 2^1022 and 2^-1022 are accepted; one step past either is refused. */
	public function testTheBoundariesOfTheNormalRangeHoldForChainedFactors(): void
	{
		foreach ([[511, 511, null], [-511, -511, null], [511, 512, 'VQ952'], [-511, -512, 'VQ952']] as [$first, $second, $expected])
		{
			$a = self::unit('CCR a');
			$b = self::unit('CCR b');
			$c = self::unit('CCR c');
			self::conversion($b, $c, 2.0 ** $first);

			self::$db->beginTransaction();
			try
			{
				self::assertSame($expected, self::refusal($a, $b, 2.0 ** $second), "2^$second after 2^$first resolves to 2^" . ($first + $second));
			}
			finally
			{
				self::$db->rollBack();
			}
		}
	}

	/** A resolved factor at the boundary is stored exactly (the lossless text cache of issue #951). */
	public function testAnAcceptedBoundaryChainIsCachedExactly(): void
	{
		$a = self::unit('CCR a');
		$b = self::unit('CCR b');
		$c = self::unit('CCR c');
		// The cache holds chains per product, so a product stocked in C is what makes the resolver
		// resolve A→C. Every unit of it is C: a purchase unit of A would give it a direct A→C of 1
		// of its own, which wins over the chain
		$product = self::productStockedIn($c);
		self::conversion($b, $c, 2.0 ** 511);
		self::conversion($a, $b, 2.0 ** 511);

		$cached = self::$db->query("SELECT factor FROM cache__quantity_unit_conversions_resolved WHERE product_id = $product AND from_qu_id = $a AND to_qu_id = $c")->fetchColumn();
		self::assertNotFalse($cached, 'the chain A→C is resolved');
		self::assertSame(2.0 ** 1022, (float)$cached, 'at exactly 2^1022');
		self::assertSame(2.0 ** -1022, (float)self::$db->query("SELECT factor FROM cache__quantity_unit_conversions_resolved WHERE product_id = $product AND from_qu_id = $c AND to_qu_id = $a")->fetchColumn(), 'and its inverse at exactly 2^-1022');
	}

	#[\PHPUnit\Framework\Attributes\TestWith(['factor'])]
	#[\PHPUnit\Framework\Attributes\TestWith(['mixed'])]
	#[\PHPUnit\Framework\Attributes\TestWith(['units'])]
	public function testPutChainAfterAnAdjacentEdit(string $edit): void
	{
		[$a, $b, $c, $d] = array_map(self::unit(...), ["Cup\n{to_unit}", 'B', 'Tray {from_unit}', 'D']);
		$product = self::productStockedIn($c);
		$adjacent = self::conversion($b, $c, 1, $product);
		$id = self::conversion($a, $edit === 'factor' ? $b : $d, $edit === 'units' ? 2.0 ** 512 : 1, $product);
		$fields = match ($edit)
		{
			'factor' => ['factor' => 2.0 ** 512],
			'mixed' => ['factor' => 2.0 ** 512, 'to_qu_id' => $b],
			'units' => ['to_qu_id' => $b],
		};
		self::$db->beginTransaction();
		try
		{
			self::$db->exec("UPDATE quantity_unit_conversions SET factor = power(2::float8, 511) WHERE id = $adjacent");
			$before = self::touching([$a, $b, $c, $d]);
			$response = self::send('PUT', "/api/objects/quantity_unit_conversions/$id", $fields,
				whileRunning: function ()
				{
					self::waitForBlockedConversionWrite();
					self::$db->commit();
				});
		}
		finally
		{
			if (self::$db->inTransaction())
			{
				self::$db->rollBack();
			}
		}
		$name = self::$db->query("SELECT name FROM quantity_units WHERE id = $a")->fetchColumn();
		$subject = str_replace($name, json_encode($name, JSON_THROW_ON_ERROR), self::namedConversionSubject($a, $c, $product));
		self::assertRangeRefusal($response, $edit, $subject);
		self::assertSame($before, self::touching([$a, $b, $c, $d]));
	}

	#[\PHPUnit\Framework\Attributes\TestWith(['notesList'])]
	#[\PHPUnit\Framework\Attributes\TestWith(['product'])]
	public function testPutEmptyReferencesKeepLessqlSemantics(string $field): void
	{
		[$a, $b, $c] = array_map(self::unit(...), ['A', 'B', 'C']);
		$product = self::productStockedIn($b);
		self::conversion($b, $c, 2.0 ** 511);
		$id = self::conversion($a, $b, 1, $product);
		$path = "/api/objects/quantity_unit_conversions/$id";
		$before = self::touching([$a, $b, $c]);
		$expected = $field === 'product' ? null : $product;
		$response = self::send('PUT', $path, [$field => [], 'factor' => 2.0 ** 512]);
		self::assertRangeRefusal($response, $field, self::namedConversionSubject($a, $c, $expected));
		self::assertSame($before, self::touching([$a, $b, $c]));
		self::assertSame(204, self::send('PUT', $path, [$field => [], 'factor' => 2])['status']);
		self::assertSame([[$expected, 2.0], [$expected, 0.5]], self::$db->query("SELECT product_id, factor
			FROM quantity_unit_conversions WHERE from_qu_id = $a OR to_qu_id = $a ORDER BY id")->fetchAll(PDO::FETCH_NUM));
	}

	public function testPutChainRechecksProductsReachedOnlyThroughTheDestination(): void
	{
		[$a, $b, $c, $d, $x, $y, $z] = array_map(self::unit(...), ['A', 'B', 'C', 'D', 'X', 'Y', 'Z']);
		$product = self::productStockedIn($x);
		self::conversion($z, $x, 2.0 ** 123, $product);
		self::conversion($x, $c, 2.0 ** 300);
		self::conversion($d, $y, 2.0 ** 300);
		$id = self::conversion($a, $b, 2.0 ** 300);
		$units = [$a, $b, $c, $d, $x, $y, $z];
		$before = self::touching($units);
		// The global X to Y path collapses to its endpoints. Only the
		// second refresh sees the invalid product path through X.
		$response = self::send('PUT', "/api/objects/quantity_unit_conversions/$id", ['from_qu_id' => $c, 'to_qu_id' => $d]);
		self::assertRangeRefusal($response, 'the newly reachable product', self::namedConversionSubject($y, $z, $product));
		self::assertSame($before, self::touching($units));
	}

	public function testPutRollsBackAnInvalidResultAndADeferredBackstop(): void
	{
		[$a, $b] = array_map(self::unit(...), ['A', 'B']);
		$id = self::conversion($a, $b, 2, self::productStockedIn($b));
		$before = self::touching([$a, $b]);
		$send = static fn () => self::send('PUT', "/api/objects/quantity_unit_conversions/$id", ['factor' => 4], logErrors: true);
		$migrator = self::MigratorPdo();
		$original = $migrator->query("SELECT pg_get_functiondef('public.update_conversion_factor'::regproc)")->fetchColumn();
		try
		{
			$migrator->exec(str_replace('RETURN result;', "result.payload := 'false'::jsonb; RETURN result;", $original, $count));
			self::assertSame(1, $count);
			$response = $send();
			self::assertSame(500, $response['status']);
			self::assertStringContainsString('The database returned an invalid domain operation result', $response['stderr']);
			self::assertSame($before, self::touching([$a, $b]));
		}
		finally
		{
			$migrator->exec($original);
		}

		$migrator->exec("CREATE FUNCTION fail_conversion_edit() RETURNS trigger LANGUAGE plpgsql AS \$\$
			BEGIN RAISE EXCEPTION 'Private diagnostic' USING ERRCODE = 'VQ952'; END \$\$;
			CREATE CONSTRAINT TRIGGER fail_conversion_edit AFTER UPDATE ON quantity_unit_conversions
			DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION fail_conversion_edit()");
		try
		{
			$response = $send();
			self::assertSame(400, $response['status']);
			self::assertSame(['error_message' => 'This quantity unit conversion would make a conversion factor too large or too small to use'], $response['body']);
			self::assertStringContainsString('quantity_unit_conversion.update', $response['stderr']);
			self::assertStringContainsString($response['headers']['X-Request-Id'][0], $response['stderr']);
			self::assertStringNotContainsString('Private diagnostic', $response['stderr']);
			self::assertSame($before, self::touching([$a, $b]));
		}
		finally
		{
			$migrator->exec('DROP TRIGGER fail_conversion_edit ON quantity_unit_conversions; DROP FUNCTION fail_conversion_edit()');
		}
	}

	/** Editing an existing conversion into an overflowing chain is refused and leaves the old factor. */
	public function testAnEditThatMakesAChainOverflowIsRefused(): void
	{
		$a = self::unit('CCR a');
		$b = self::unit('CCR b');
		$c = self::unit('CCR c');
		self::conversion($b, $c, 1e10);
		$id = self::conversion($a, $b, 1e200);
		$before = self::touching([$a, $b, $c]);

		$response = self::send('PUT', "/api/objects/quantity_unit_conversions/$id", ['factor' => 1e300]);

		self::assertRangeRefusal($response, 'an edit whose chain overflows', 'a conversion it is chained with');
		self::assertSame(1e200, (float)self::$db->query("SELECT factor FROM quantity_unit_conversions WHERE id = $id")->fetchColumn(), 'the stored factor is unchanged');
		self::assertSame($before, self::touching([$a, $b, $c]), 'the conversions, their inverses and the cache are unchanged');
	}

	public function testAnEditWithAnOutOfRangeDirectFactorPreservesTheConversionAndItsInverse(): void
	{
		$a = self::unit('Direct source');
		$b = self::unit('Direct target');
		$product = self::productStockedIn($b);
		$id = self::conversion($a, $b, 2.0);
		$before = self::touching([$a, $b]);
		self::assertCount(2, $before['conversions'], 'the conversion and its inverse exist');
		$cached = self::$db->query("SELECT factor FROM cache__quantity_unit_conversions_resolved WHERE product_id = $product AND from_qu_id = $a AND to_qu_id = $b")->fetchColumn();
		self::assertSame(2.0, (float)$cached, 'the original conversion is cached');

		foreach ([2.0 ** 1023, '2.225073858507201e-308'] as $factor)
		{
			$response = self::send('PUT', "/api/objects/quantity_unit_conversions/$id", ['factor' => $factor]);

			self::assertRangeRefusal($response, "an edit with factor $factor", 'its own factor');
			self::assertSame($before, self::touching([$a, $b]), 'the conversion, its inverse and the cache are unchanged');
		}
	}

	public function testFactorOnlyEditRoundTripsTheBoundaryAndUpdatesItsInverseAndCache(): void
	{
		$a = self::unit('Boundary source');
		$b = self::unit('Boundary target');
		$product = self::productStockedIn($b);
		$id = self::conversion($a, $b, 2.0, $product);
		$path = "/api/objects/quantity_unit_conversions/$id";
		$original = self::send('GET', $path);
		self::assertSame(200, $original['status']);
		$expected = $original['body'];
		$expected['factor'] = PHP_FLOAT_MIN;
		$cache = self::$db->prepare('SELECT factor FROM cache__quantity_unit_conversions_resolved WHERE product_id = ? AND from_qu_id = ? AND to_qu_id = ?');

		foreach (['first edit', 'repeated edit'] as $attempt)
		{
			$response = self::send('PUT', $path, ['factor' => '2.2250738585072014e-308']);
			self::assertSame(204, $response['status'], $attempt);
			self::assertSame('', $response['body']);
			$read = self::send('GET', $path);
			self::assertSame(200, $read['status']);
			self::assertSame($expected, $read['body'], 'only the factor changes');
			$inverse = self::$db->query("SELECT factor FROM quantity_unit_conversions WHERE product_id = $product AND from_qu_id = $b AND to_qu_id = $a")->fetchColumn();
			self::assertSame(1.0 / PHP_FLOAT_MIN, (float)$inverse);
			foreach ([[$a, $b, PHP_FLOAT_MIN], [$b, $a, 1.0 / PHP_FLOAT_MIN]] as [$from, $to, $factor])
			{
				$cache->execute([$product, $from, $to]);
				self::assertSame($factor, (float)$cache->fetchColumn(), "cached factor from $from to $to");
			}
		}
		// LessQL quotes a true boolean as 1.
		$response = self::send('PUT', $path, ['factor' => true]);
		self::assertSame(204, $response['status']);
		self::assertSame(1.0, (float)self::$db->query("SELECT factor FROM quantity_unit_conversions WHERE id = $id")->fetchColumn());
	}

	public function testMixedEditsUpdateTheForwardConversionItsInverseAndTheCache(): void
	{
		$from = self::unit('Mixed edit source');
		$to = self::unit('Mixed edit target');
		$newFrom = self::unit('Replacement source');
		$product = self::productStockedIn($to);
		$id = self::conversion($from, $to, 2.0, $product);
		$units = [$from, $to, $newFrom];
		$original = array_column(self::touching($units)['conversions'], 'id', 'from_qu_id');
		$edits = [
			'form resubmits both units and the product' => [
				['from_qu_id' => (string)$from, 'to_qu_id' => (string)$to, 'product_id' => (string)$product, 'factor' => '4'], $from, 4.0,
			],
			'partial edit keeps the target and the product' => [
				['from_qu_id' => $newFrom, 'factor' => 8], $newFrom, 8.0,
			],
		];

		foreach ($edits as $description => [$body, $source, $factor])
		{
			$response = self::send('PUT', "/api/objects/quantity_unit_conversions/$id", $body);
			self::assertSame(204, $response['status'], $description);
			self::assertSame('', $response['body']);
			$state = self::touching($units);
			$stored = array_column($state['conversions'], null, 'from_qu_id');
			$cached = array_filter($state['cache'], static fn ($row) => $row['from_qu_id'] !== $row['to_qu_id']);
			self::assertCount(2, $state['conversions']);
			self::assertCount(2, $cached);
			$cached = array_column($cached, null, 'from_qu_id');
			foreach ([[$source, $to, $id, $factor], [$to, $source, $original[$to], 1.0 / $factor]] as [$a, $b, $rowId, $expected])
			{
				self::assertSame($rowId, $stored[$a]['id']);
				foreach ([$stored[$a], $cached[$a]] as $row)
				{
					self::assertSame($product, $row['product_id']);
					self::assertSame($b, $row['to_qu_id']);
					self::assertSame($expected, (float)$row['factor']);
				}
			}
		}
	}

	public function testMixedEditMovesThePairToNewUnitsAndANewProduct(): void
	{
		$a = self::unit('Initial source');
		$b = self::unit('Initial target');
		$c = self::unit('New source');
		$d = self::unit('New target');
		$first = self::productStockedIn($b);
		$second = self::productStockedIn($d);
		$id = self::conversion($a, $b, 2, $first);
		$inverse = self::$db->query("SELECT id FROM quantity_unit_conversions WHERE from_qu_id = $b AND to_qu_id = $a")->fetchColumn();

		$response = self::send('PUT', "/api/objects/quantity_unit_conversions/$id", [
			'product_id' => $second, 'from_qu_id' => $c, 'to_qu_id' => $d, 'factor' => '8',
		]);

		self::assertSame(204, $response['status']);
		self::assertSame([[$id, $second, $c, $d, 8.0], [$inverse, $second, $d, $c, 0.125]],
			self::$db->query("SELECT id, product_id, from_qu_id, to_qu_id, factor FROM quantity_unit_conversions
				WHERE product_id IN ($first, $second) ORDER BY id")->fetchAll(PDO::FETCH_NUM));
		self::assertSame([[$second, $c, $d, 8.0], [$second, $d, $c, 0.125]],
			self::$db->query("SELECT product_id, from_qu_id, to_qu_id, factor::double precision FROM cache__quantity_unit_conversions_resolved
				WHERE product_id IN ($first, $second) AND from_qu_id <> to_qu_id ORDER BY from_qu_id")->fetchAll(PDO::FETCH_NUM));
	}

	public function testMixedEditRefusalsUseTheSubmittedUnitsAndProduct(): void
	{
		$from = self::unit('Refused mixed edit source');
		$to = self::unit('Refused mixed edit target');
		$newTo = self::unit('Replacement target');
		$product = self::productStockedIn($to);
		self::conversion($from, $to, 3.0);
		$id = self::conversion($from, $to, 2.0, $product);
		$units = [$from, $to, $newTo];
		$before = self::touching($units);
		$path = "/api/objects/quantity_unit_conversions/$id";

		foreach ([
			'unchanged form fields' => ['from_qu_id' => (string)$from, 'to_qu_id' => (string)$to, 'product_id' => (string)$product],
			'new target with omitted product' => ['to_qu_id' => $newTo],
			'new global conversion' => ['product_id' => null, 'to_qu_id' => $newTo],
		] as $description => $fields)
		{
			$response = self::send('PUT', $path, $fields + ['factor' => '1e308']);
			self::assertRangeRefusal($response, $description, 'its own factor');
			self::assertSame($before, self::touching($units), $description);
		}

		foreach ([
			'clearing the product collides with the existing global conversion' => ['product_id' => null, 'factor' => '1e308'],
			'unsupported column before the range check' => ['bad_unit' => $newTo, 'factor' => '1e308'],
			'null target before the range check' => ['to_qu_id' => null, 'factor' => '1e308'],
			'malformed source before the range check' => ['from_qu_id' => 'not a unit', 'factor' => '1e308'],
			'malformed factor with a new target' => ['to_qu_id' => $newTo, 'factor' => 'not a factor'],
		] as $description => $body)
		{
			$response = self::send('PUT', $path, $body);
			self::assertSame(400, $response['status'], $description);
			self::assertSame(['error_message' => 'The database rejected this request - check that every value it carries suits the field it is for'], $response['body'], $description);
			self::assertSame($before, self::touching($units), $description);
		}
	}

	public function testMovingAConversionWithANewFactorRefusesANamedChain(): void
	{
		$a = self::unit('Mixed source');
		$b = self::unit('Mixed middle');
		$c = self::unit('Mixed stock unit');
		$oldTarget = self::unit('Mixed old target');
		$product = self::productStockedIn($c);
		self::conversion($b, $c, 2.0 ** 511, $product);
		$id = self::conversion($a, $oldTarget, 2.0, $product);
		$units = [$a, $b, $c, $oldTarget];
		$before = self::touching($units);

		$response = self::send('PUT', "/api/objects/quantity_unit_conversions/$id", ['to_qu_id' => $b, 'factor' => 2.0 ** 512]);

		self::assertRangeRefusal($response, 'a new target whose chain exceeds the range', self::namedConversionSubject($a, $c, $product));
		self::assertSame($before, self::touching($units));
	}

	public function testMixedEditChecksTheOmittedTargetAfterAConcurrentEditCommits(): void
	{
		$from = self::unit('Concurrent edit source');
		$to = self::unit('Concurrent edit target');
		$newFrom = self::unit('Requested source');
		$newTo = self::unit('Concurrent replacement target');
		$id = self::conversion($from, $to, 2.0);
		self::conversion($newFrom, $newTo, 3.0);
		$units = [$from, $to, $newFrom, $newTo];

		self::$db->beginTransaction();
		try
		{
			self::$db->exec("UPDATE quantity_unit_conversions SET to_qu_id = $newTo WHERE id = $id");
			$before = self::touching($units);
			$response = self::send('PUT', "/api/objects/quantity_unit_conversions/$id", [
				'from_qu_id' => $newFrom, 'factor' => '1e308',
			], whileRunning: function ()
			{
				self::waitForBlockedConversionWrite();
				self::$db->commit();
			});
		}
		finally
		{
			if (self::$db->inTransaction())
			{
				self::$db->rollBack();
			}
		}
		self::assertSame(400, $response['status']);
		self::assertSame(['error_message' => 'The database rejected this request - check that every value it carries suits the field it is for'], $response['body']);
		self::assertSame($before, self::touching($units));
	}

	public function testInvalidFactorsKeepTheNativeRefusalAndPreserveTheConversionAndCache(): void
	{
		$a = self::unit('Invalid source');
		$b = self::unit('Invalid target');
		$product = self::productStockedIn($b);
		$id = self::conversion($a, $b, 2.0, $product);
		$before = self::touching([$a, $b]);
		foreach ([null, false, 0, -1, 'Infinity', 'not a factor', '1e309'] as $factor)
		{
			$response = self::send('PUT', "/api/objects/quantity_unit_conversions/$id", ['factor' => $factor]);
			self::assertSame(400, $response['status'], json_encode($factor));
			self::assertSame(['error_message' => 'The database rejected this request - check that every value it carries suits the field it is for'], $response['body']);
			self::assertSame($before, self::touching([$a, $b]));
		}
	}

	public function testFactorOnlyEditWaitsForConcurrentDeleteAndUpdatesZeroRows(): void
	{
		$this->assertFactorEditWaitsForRemoval(false);
	}

	public function testFactorOnlyEditWaitsForProductMergeBeforeCheckingTheRow(): void
	{
		$this->assertFactorEditWaitsForRemoval(true);
	}

	private function assertFactorEditWaitsForRemoval(bool $merge): void
	{
		$a = self::unit('Deleted source');
		$b = self::unit('Deleted target');
		$empty = self::touching([$a, $b]);
		$id = self::conversion($a, $b, 2.0);
		self::$db->beginTransaction();
		try
		{
			// MergeProducts takes SHARE before it removes redundant conversions (#930).
			$delete = "DELETE FROM quantity_unit_conversions WHERE id = $id";
			self::$db->exec($merge ? 'LOCK TABLE quantity_unit_conversions IN SHARE MODE' : $delete);
			$response = self::send('PUT', "/api/objects/quantity_unit_conversions/$id", ['factor' => '1e308'], whileRunning: function () use ($merge, $delete)
			{
				self::waitForBlockedConversionWrite();
				if ($merge)
				{
					self::$db->exec($delete);
				}
				self::$db->commit();
			});
		}
		finally
		{
			if (self::$db->inTransaction())
			{
				self::$db->rollBack();
			}
		}
		self::assertSame(204, $response['status']);
		self::assertSame('', $response['body']);
		self::assertSame($empty, self::touching([$a, $b]));
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('namedChains')]
	public function testRefusedEditNamesTheChainAndPreservesConversionsAndCache(bool $productSpecific, string $fromName, string $toName): void
	{
		$a = self::unit($fromName);
		$b = self::unit('Box');
		$c = self::unit($toName);
		$product = self::productStockedIn($c);
		$scope = $productSpecific ? $product : null;
		self::conversion($b, $c, 2.0 ** 511, $scope);
		$id = self::conversion($a, $b, 2.0 ** 511, $scope);
		$before = self::touching([$a, $b, $c]);
		self::assertCount(4, $before['conversions'], 'the two conversions and their inverses exist');
		$cached = self::$db->query("SELECT factor FROM cache__quantity_unit_conversions_resolved WHERE product_id = $product AND from_qu_id = $a AND to_qu_id = $c")->fetchColumn();
		self::assertSame(2.0 ** 1022, (float)$cached, 'the original chain is cached');

		$response = self::send('PUT', "/api/objects/quantity_unit_conversions/$id", ['factor' => 2.0 ** 512]);

		self::assertRangeRefusal($response, 'an edit that puts the named chain out of range', self::namedConversionSubject($a, $c, $scope));
		self::assertSame($before, self::touching([$a, $b, $c]), 'the conversions, their inverses and the cache are unchanged');
	}

	public static function deleteChainCases(): array
	{
		return [
			'global chain without a stocked product' => [false, 511],
			'product override' => [true, 511],
			'global arithmetic overflow' => [false, 512],
			'product arithmetic overflow' => [true, 512],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('deleteChainCases')]
	public function testDeleteRangeRefusalPreservesNamesAndBothStoredDirections(bool $specific, int $power): void
	{
		$a = self::unit("Cup {to_unit}\n\"small\"");
		$b = self::unit('Box');
		$c = self::unit('Crate {from_unit} {product_id}');
		$product = $specific ? self::productStockedIn($c) : null;
		$id = self::conversion($a, $c, 1, $product);
		self::conversion($b, $c, 2.0 ** $power, $product);
		self::conversion($a, $b, 2.0 ** 512, $product);
		$before = self::touching([$a, $b, $c]);

		$response = self::send('DELETE', "/api/objects/quantity_unit_conversions/$id");

		$names = self::$db->query("SELECT name FROM quantity_units WHERE id IN ($a, $c) ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
		$source = json_encode($names[0], JSON_THROW_ON_ERROR);
		$subject = $power === 512 ? 'a conversion it is chained with'
			: "the conversion from $source to " . $names[1] . ($specific ? " for product $product" : '');
		self::assertRangeRefusal($response, 'the route exposed by deletion', $subject);
		self::assertSame($before, self::touching([$a, $b, $c]));
	}

	public function testDeleteRangeCheckSeesTheFactorCommittedDuringTheMergeLockWait(): void
	{
		$a = self::unit('Small spoon');
		$b = self::unit('Box');
		$c = self::unit('Big crate');
		$id = self::conversion($a, $c, 1);
		self::conversion($b, $c, 2.0 ** 511);
		$changed = self::conversion($a, $b, 2);
		self::$db->beginTransaction();
		try
		{
			self::$db->exec('LOCK TABLE quantity_unit_conversions IN SHARE MODE');
			self::$db->exec("UPDATE quantity_unit_conversions SET factor = power(2::double precision, 512) WHERE id = $changed");
			$before = self::touching([$a, $b, $c]);
			$response = self::send('DELETE', "/api/objects/quantity_unit_conversions/$id", whileRunning: function ()
			{
				self::waitForBlockedConversionWrite();
				self::$db->commit();
			});
		}
		finally
		{
			if (self::$db->inTransaction())
			{
				self::$db->rollBack();
			}
		}

		self::assertRangeRefusal($response, 'the committed factor', self::namedConversionSubject($a, $c));
		self::assertSame($before, self::touching([$a, $b, $c]));
	}

	public static function deleteDirections(): array
	{
		return ['inverse' => [true], 'forward' => [false]];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('deleteDirections')]
	public function testDeleteWaitsForAnInverseEditWithoutHoldingTheForwardRow(bool $inverse): void
	{
		$a = self::unit('Edited source');
		$b = self::unit('Edited target');
		$forward = self::conversion($a, $b, 3);
		$id = (int)self::$db->query("SELECT id FROM quantity_unit_conversions WHERE from_qu_id = $b AND to_qu_id = $a")->fetchColumn();
		self::assertGreaterThan($forward, $id);

		self::$db->beginTransaction();
		try
		{
			self::$db->query("SELECT id FROM quantity_unit_conversions WHERE id = $id FOR UPDATE");
			$target = $inverse ? $id : $forward;
			$response = self::send('DELETE', "/api/objects/quantity_unit_conversions/$target", whileRunning: function () use ($id)
			{
				self::waitForBlockedConversionWrite();
				// The update trigger needs the forward row while we hold the inverse.
				self::$db->exec("UPDATE quantity_unit_conversions SET factor = 4 WHERE id = $id");
				self::$db->commit();
			});
		}
		finally
		{
			if (self::$db->inTransaction())
			{
				self::$db->rollBack();
			}
		}

		self::assertSame(204, $response['status'], json_encode($response['body']));
		self::assertSame([], self::touching([$a, $b])['conversions']);
	}

	public function testDeleteAfterAnotherRequestDeletesTheSamePairKeepsTheEmptySuccess(): void
	{
		$a = self::unit('Vanishing source');
		$b = self::unit('Vanishing target');
		$id = self::conversion($a, $b, 3);
		$path = "/api/objects/quantity_unit_conversions/$id";
		self::$db->beginTransaction();
		try
		{
			self::$db->exec("DELETE FROM quantity_unit_conversions WHERE id = $id");
			$response = self::send('DELETE', $path, whileRunning: function ()
			{
				self::waitForBlockedConversionWrite();
				self::$db->commit();
			});
		}
		finally
		{
			if (self::$db->inTransaction())
			{
				self::$db->rollBack();
			}
		}

		self::assertSame(204, $response['status']);
		self::assertSame('', $response['body']);
		self::assertSame([], self::touching([$a, $b])['conversions']);
		$missing = self::send('DELETE', $path);
		self::assertSame(404, $missing['status']);
		self::assertSame(['error_message' => 'Object not found'], $missing['body']);
	}

	public function testRefusedDeletePreservesTheDirectConversionAndItsInverse(): void
	{
		$a = self::unit('Small scoop');
		$b = self::unit('Box');
		$c = self::unit('Large crate');
		$product = self::productStockedIn($c);
		// The direct pair keeps the resolver from taking the out-of-range path through B.
		$id = self::conversion($a, $c, 1.0);
		self::conversion($b, $c, 2.0 ** 511);
		self::conversion($a, $b, 2.0 ** 512);
		$before = self::touching([$a, $b, $c]);
		self::assertCount(6, $before['conversions'], 'all three conversions and their inverses exist');
		$cached = self::$db->query("SELECT factor FROM cache__quantity_unit_conversions_resolved WHERE product_id = $product AND from_qu_id = $a AND to_qu_id = $c")->fetchColumn();
		self::assertSame(1.0, (float)$cached, 'the direct conversion is cached');

		$response = self::send('DELETE', "/api/objects/quantity_unit_conversions/$id");

		self::assertRangeRefusal($response, 'a delete that exposes an out-of-range path', self::namedConversionSubject($a, $c));
		self::assertSame($before, self::touching([$a, $b, $c]), 'the conversions, their inverses and the cache are unchanged');
	}

	/**
	 * A barcode lookup that creates a product with a purchase-to-stock factor whose chain
	 * overflows is refused as a whole: the product, its barcode and its conversion are all
	 * rolled back together.
	 */
	public function testALookupWhoseConversionChainOverflowsCreatesNothing(): void
	{
		$purchase = self::unit('CCR purchase');
		$stock = self::unit('CCR stock');
		$far = self::unit('CCR far');
		self::conversion($stock, $far, 1e10);

		$class = 'ConversionChainRangePlugin' . bin2hex(random_bytes(8));
		$directory = getenv('VICTUAL_DATAPATH') . '/plugins';
		@mkdir($directory, 0777, true);
		$location = self::$locationId;
		file_put_contents("$directory/$class.php", <<<PLUGIN
<?php

class {$class} extends \\Victual\\Helpers\\BaseBarcodeLookupPlugin
{
	public const PLUGIN_NAME = 'ConversionChainRange';

	/** A product whose purchase-to-stock factor, 1e300, overflows its chain to the far unit. */
	protected function ExecuteLookup(\$barcode)
	{
		return [
			'name' => 'CCR lookup product ' . \$barcode,
			'location_id' => {$location},
			'qu_id_purchase' => {$purchase},
			'qu_id_stock' => {$stock},
			'__qu_factor_purchase_to_stock' => 1e300,
			'__barcode' => \$barcode,
		];
	}
}
PLUGIN);
		$counts = fn () => array_map(fn ($table) => (int)self::$db->query("SELECT count(*) FROM $table")->fetchColumn(), ['products' => 'products', 'product_barcodes' => 'product_barcodes', 'quantity_unit_conversions' => 'quantity_unit_conversions']);
		$before = $counts();
		$conversions = self::touching([$purchase, $stock, $far]);

		try
		{
			$response = self::send('GET', '/api/stock/barcodes/external-lookup/952952952?add=true', null, ['VICTUAL_STOCK_BARCODE_LOOKUP_PLUGIN' => $class]);
		}
		finally
		{
			@unlink("$directory/$class.php");
		}

		self::assertRangeRefusal($response, 'a lookup whose conversion chain overflows', 'a conversion it is chained with');
		self::assertSame($before, $counts(), 'no product, barcode or conversion was created');
		self::assertSame($conversions, self::touching([$purchase, $stock, $far]), 'the conversions, their inverses and the cache are unchanged');
	}

	#[\PHPUnit\Framework\Attributes\TestWith([false], 'purchase default connects the chain')]
	#[\PHPUnit\Framework\Attributes\TestWith([true], 'consume default connects the chain')]
	public function testLookupCommitsWhenItsFactorBringsTheDefaultChainIntoRange(bool $distinctConsume): void
	{
		$units = self::lookupDefaultChain($distinctConsume);
		[$x, $purchase, $stock, $consume, $y] = $units;
		$globalRows = self::touching($units)['conversions'];

		$response = self::addLookupProduct($purchase, $stock, $consume, 0.5);

		self::assertSame(200, $response['status'], json_encode($response['body']));
		$product = (int)$response['body']['id'];
		$barcode = "952952952$purchase";
		$stored = self::$db->prepare('SELECT p.id, p.qu_id_purchase, p.qu_id_stock, p.qu_id_consume, p.qu_id_price
			FROM products p JOIN product_barcodes b ON b.product_id = p.id WHERE p.name = ? AND b.barcode = ?');
		$stored->execute(["CCR lookup product $barcode", $barcode]);
		self::assertSame([[$product, $purchase, $stock, $consume, $stock]], $stored->fetchAll(PDO::FETCH_NUM));
		$rows = self::touching($units)['conversions'];
		self::assertSame($globalRows, array_values(array_filter($rows, static fn ($row) => $row['product_id'] === null)));

		$pairs = [[$purchase, $stock, 0.5], [$stock, $purchase, 2.0]];
		if ($distinctConsume)
		{
			$pairs[] = [$consume, $stock, 1.0];
			$pairs[] = [$stock, $consume, 1.0];
		}
		// The forward and inverse conversion IDs precede the consume pair's IDs.
		$direct = self::$db->query("SELECT from_qu_id, to_qu_id, factor FROM quantity_unit_conversions
			WHERE product_id = $product ORDER BY id")->fetchAll(PDO::FETCH_NUM);
		self::assertSame($pairs, $direct);

		$cache = self::$db->prepare('SELECT factor::double precision FROM cache__quantity_unit_conversions_resolved
			WHERE product_id = ? AND from_qu_id = ? AND to_qu_id = ?');
		foreach ([...$pairs, [$x, $y, 2.0 ** 1022], [$y, $x, 2.0 ** -1022]] as [$from, $to, $factor])
		{
			$cache->execute([$product, $from, $to]);
			self::assertSame([$factor], $cache->fetchAll(PDO::FETCH_COLUMN), "one cached factor from $from to $to");
		}
	}

	#[\PHPUnit\Framework\Attributes\TestWith([false])]
	#[\PHPUnit\Framework\Attributes\TestWith([true])]
	public function testLookupPreservesTheFirstRefusalWhenAnotherDefaultWouldStillFail(bool $priceFails): void
	{
		[$x, $purchase, $stock, , $y] = self::lookupDefaultChain(false);
		[$consume, $end] = array_map(self::unit(...), ['consume', 'end']);
		self::conversion($consume, $end, 2.0 ** -513);
		$before = self::touching([$x, $purchase, $stock, $y, $consume, $end]);
		$lastId = (int)self::$db->query('SELECT last_value FROM quantity_unit_conversions_id_seq')->fetchColumn();
		$response = self::addLookupProduct($purchase, $stock, $priceFails ? self::unit('extra') : $consume, 0.5,
			price: $priceFails ? $consume : $stock);
		$product = (int)self::$db->query('SELECT last_value FROM products_id_seq')->fetchColumn();
		self::assertRangeRefusal($response, 'the initial purchase refusal', self::namedConversionSubject($x, $y, $product));
		self::assertSame($lastId + 2, (int)self::$db->query('SELECT last_value FROM quantity_unit_conversions_id_seq')->fetchColumn());
		self::assertSame($before, self::touching([$x, $purchase, $stock, $y, $consume, $end]));
	}

	#[\PHPUnit\Framework\Attributes\TestWith([0.5])]
	#[\PHPUnit\Framework\Attributes\TestWith([1.0])]
	public function testLookupCanOverrideAGlobalRouteBeforeAddingTheConsumeDefault(float $factor): void
	{
		[$purchase, $stock, $consume, $end] = array_map(self::unit(...), ['purchase', 'stock', 'consume', 'end']);
		self::conversion($purchase, $stock, 2.0 ** 511);
		self::conversion($consume, $end, 2.0 ** 512);
		$response = self::addLookupProduct($purchase, $stock, $consume, $factor);
		self::assertSame(200, $response['status'], json_encode($response['body']));
		$product = (int)$response['body']['id'];
		self::assertSame($factor * (2.0 ** 512), self::$db->query("SELECT factor::double precision FROM cache__quantity_unit_conversions_resolved
			WHERE product_id = $product AND from_qu_id = $purchase AND to_qu_id = $end")->fetchColumn());
		self::assertSame(2.0 ** 511, self::$db->query("SELECT factor FROM quantity_unit_conversions
			WHERE product_id IS NULL AND from_qu_id = $purchase AND to_qu_id = $stock")->fetchColumn());
	}

	#[\PHPUnit\Framework\Attributes\TestWith([false], 'no product marked for deferral')]
	#[\PHPUnit\Framework\Attributes\TestWith([true], 'another product marked for deferral')]
	public function testUnmarkedLookupAppliesItsOfferedFactorBeforeTheBarcodeWithAllConstraintsDeferred(bool $otherProductMarked): void
	{
		[$x, $purchase, $stock, $consume, $y] = self::lookupDefaultChain(true);
		$migrator = self::MigratorPdo();
		$mark = $otherProductMarked ? "SET LOCAL victual.barcode_product_name = 'a different product';" : '';
		$migrator->exec("CREATE FUNCTION defer_lookup_constraints() RETURNS trigger LANGUAGE plpgsql AS \$\$
			BEGIN
				SET CONSTRAINTS ALL DEFERRED;
				$mark
				RETURN NULL;
			END \$\$;
			CREATE TRIGGER defer_lookup_constraints BEFORE INSERT ON products
			FOR EACH STATEMENT EXECUTE FUNCTION defer_lookup_constraints();
			CREATE FUNCTION check_defaults_before_barcode() RETURNS trigger LANGUAGE plpgsql AS \$\$
			BEGIN
				IF (SELECT factor FROM quantity_unit_conversions
					WHERE product_id = NEW.product_id AND from_qu_id = $purchase AND to_qu_id = $stock) IS DISTINCT FROM 0.5
					OR (SELECT factor::double precision FROM cache__quantity_unit_conversions_resolved
					WHERE product_id = NEW.product_id AND from_qu_id = $x AND to_qu_id = $y) IS DISTINCT FROM power(2::double precision, 1022)
				THEN
					RAISE EXCEPTION 'Expected the offered factor and its cached chain before inserting the barcode';
				END IF;
				RETURN NEW;
			END \$\$;
			CREATE TRIGGER check_defaults_before_barcode BEFORE INSERT ON product_barcodes
			FOR EACH ROW EXECUTE FUNCTION check_defaults_before_barcode()");
		try
		{
			$response = self::addLookupProduct($purchase, $stock, $consume, 0.5);
			self::assertSame(200, $response['status'], json_encode($response['body']));
			$barcode = self::$db->prepare('SELECT product_id FROM product_barcodes WHERE barcode = ?');
			$barcode->execute(["952952952$purchase"]);
			self::assertSame((int)$response['body']['id'], $barcode->fetchColumn());
		}
		finally
		{
			$migrator->exec('DROP TRIGGER check_defaults_before_barcode ON product_barcodes; DROP FUNCTION check_defaults_before_barcode();
				DROP TRIGGER defer_lookup_constraints ON products; DROP FUNCTION defer_lookup_constraints()');
		}
	}

	public function testMarkedProductWithoutExplicitValidationRefusesAtCommitAndRollsBackTheBarcode(): void
	{
		$units = self::lookupDefaultChain(true);
		[, $purchase, $stock, $consume] = $units;
		$before = self::touching($units);
		$name = "CCR deferred product $purchase";
		$barcode = "952952952$purchase";
		$db = self::$db;
		$db->beginTransaction();
		try
		{
			$db->exec('SET CONSTRAINTS products_default_qu_conversions_deferred, products_ins_deferred DEFERRED');
			$db->prepare("SELECT set_config('victual.barcode_product_name', ?, true)")->execute([$name]);
			$insert = $db->prepare('INSERT INTO products (name, location_id, qu_id_purchase, qu_id_stock, qu_id_consume, qu_id_price)
				VALUES (?, ?, ?, ?, ?, ?) RETURNING id');
			$insert->execute([$name, self::$locationId, $purchase, $stock, $consume, $stock]);
			$product = (int)$insert->fetchColumn();
			$db->exec("SET LOCAL victual.barcode_product_name = ''");
			$db->prepare('INSERT INTO product_barcodes (product_id, barcode) VALUES (?, ?)')->execute([$product, $barcode]);
			self::assertSame($before, self::touching($units), 'Both product triggers are still deferred');

			try
			{
				$db->commit();
				self::fail('The deferred product default must refuse the out-of-range chain at commit');
			}
			catch (\PDOException $ex)
			{
				self::assertSame('VQ952', $ex->errorInfo[0]);
			}
		}
		finally
		{
			if ($db->inTransaction())
			{
				$db->rollBack();
			}
		}
		self::assertFalse($db->query("SELECT id FROM products WHERE id = $product")->fetchColumn());
		self::assertFalse($db->query("SELECT id FROM product_barcodes WHERE barcode = '$barcode'")->fetchColumn());
		self::assertSame($before, self::touching($units));
	}

	/** With a 1:1 purchase default, X -> purchase -> stock [-> consume] -> Y reaches 2^1023. */
	private static function lookupDefaultChain(bool $distinctConsume): array
	{
		[$x, $purchase, $stock, $y] = array_map(self::unit(...), ['X {to_unit}', 'purchase', 'stock', 'Y {product_id}']);
		$consume = $distinctConsume ? self::unit('consume') : $stock;
		self::productStockedIn($x);
		self::conversion($x, $purchase, 2.0 ** 511);
		self::conversion($consume, $y, 2.0 ** 512);
		return [$x, $purchase, $stock, $consume, $y];
	}

	public function testLookupRollsBackWhenItsFinalFactorLeavesTheDefaultChainOutOfRange(): void
	{
		$units = self::lookupDefaultChain(true);
		[$x, $purchase, $stock, $consume, $y] = $units;
		$before = self::touching($units);
		$lastId = (int)self::$db->query('SELECT last_value FROM quantity_unit_conversions_id_seq')->fetchColumn();
		self::assertNotEmpty($before['cache']);

		$response = self::addLookupProduct($purchase, $stock, $consume, 0.75);

		$product = (int)self::$db->query('SELECT last_value FROM products_id_seq')->fetchColumn();
		self::assertRangeRefusal($response, 'a final chain at 1.5 times the upper limit', self::namedConversionSubject($x, $y, $product));
		self::assertFalse(self::$db->query("SELECT id FROM products WHERE id = $product")->fetchColumn());
		self::assertFalse(self::$db->query("SELECT id FROM product_barcodes WHERE barcode = '952952952$purchase'")->fetchColumn());
		self::assertSame($before, self::touching($units));
		self::assertSame($lastId + 4, (int)self::$db->query('SELECT last_value FROM quantity_unit_conversions_id_seq')->fetchColumn(),
			'the refused purchase and consume pairs each reserve their two IDs once');
	}

	#[\PHPUnit\Framework\Attributes\TestWith(['purchase'], 'purchase default overflows double precision')]
	#[\PHPUnit\Framework\Attributes\TestWith(['consume'], 'consume default when purchase equals stock')]
	#[\PHPUnit\Framework\Attributes\TestWith(['price'], 'price default after an ordinary consume pair')]
	public function testLookupRefusesTheFirstOutOfRangeProductDefault(string $default): void
	{
		[$x, $stock, $source, $y] = array_map(self::unit(...), ['X {to_unit}', 'stock', 'source', 'Y {product_id}']);
		$purchase = $default === 'purchase' ? $source : $stock;
		$price = $default === 'price' ? $source : $stock;
		$consume = match ($default)
		{
			'consume' => $source,
			'price' => self::unit('ordinary consume'),
			default => $stock,
		};
		$units = [$x, $stock, $source, $y, $consume];
		$product = self::productStockedIn($x) + 1;
		self::conversion($x, $stock, 2.0 ** 511);
		self::conversion($source, $y, 2.0 ** ($default === 'purchase' ? 600 : 512));
		$before = self::touching($units);
		$lastConversion = (int)self::$db->query('SELECT last_value FROM quantity_unit_conversions_id_seq')->fetchColumn();
		$barcodeSequence = static fn () => self::$db->query('SELECT last_value, is_called FROM product_barcodes_id_seq')->fetch(PDO::FETCH_NUM);
		$beforeBarcode = $barcodeSequence();

		$response = self::addLookupProduct($purchase, $stock, $consume, 1, price: $price);

		$subject = $default === 'purchase' ? 'a conversion it is chained with' : self::namedConversionSubject($x, $y, $product);
		self::assertRangeRefusal($response, "the $default default", $subject);
		self::assertFalse(self::$db->query("SELECT id FROM products WHERE id = $product")->fetchColumn());
		self::assertFalse(self::$db->query("SELECT id FROM product_barcodes WHERE barcode = '952952952$purchase'")->fetchColumn());
		self::assertSame($before, self::touching($units));
		self::assertSame($product, (int)self::$db->query('SELECT last_value FROM products_id_seq')->fetchColumn());
		self::assertSame($lastConversion + ($default === 'price' ? 4 : 2),
			(int)self::$db->query('SELECT last_value FROM quantity_unit_conversions_id_seq')->fetchColumn());
		self::assertSame($beforeBarcode, $barcodeSequence(), 'the barcode is allocated only after the product defaults succeed');
	}

	#[\PHPUnit\Framework\Attributes\TestWith([true], 'all four units match')]
	#[\PHPUnit\Framework\Attributes\TestWith([false], 'consume and price share one default')]
	public function testLookupWithOnePurchaseAndStockUnitCreatesOnlyTheRequiredDefaults(bool $allMatch): void
	{
		$stock = self::unit('stock');
		$consume = $allMatch ? $stock : self::unit('consume and price');

		$response = self::addLookupProduct($stock, $stock, $consume, 3, price: $consume);

		self::assertSame(200, $response['status'], json_encode($response['body']));
		self::assertIsString($response['body']['id']);
		$product = (int)$response['body']['id'];
		self::assertSame("952952952$stock", self::$db->query("SELECT barcode FROM product_barcodes WHERE product_id = $product")->fetchColumn());
		$rows = self::$db->query("SELECT from_qu_id, to_qu_id, factor FROM quantity_unit_conversions WHERE product_id = $product ORDER BY id")->fetchAll(PDO::FETCH_NUM);
		self::assertSame($allMatch ? [] : [[$consume, $stock, 1.0], [$stock, $consume, 1.0]], $rows);
		$cache = self::$db->query("SELECT from_qu_id, to_qu_id, factor::double precision
			FROM cache__quantity_unit_conversions_resolved
			WHERE product_id = $product AND from_qu_id <> to_qu_id ORDER BY from_qu_id DESC")->fetchAll(PDO::FETCH_NUM);
		self::assertSame($rows, $cache);
	}

	public function testAnEarlyProductRefusalDoesNotExposeADatabaseDiagnostic(): void
	{
		[$purchase, $stock] = array_map(self::unit(...), ['purchase', 'stock']);
		$before = self::touching([$purchase, $stock]);
		$migrator = self::MigratorPdo();
		$migrator->exec("CREATE FUNCTION fail_default() RETURNS trigger LANGUAGE plpgsql AS \$\$
			BEGIN RAISE EXCEPTION 'Private default diagnostic' USING ERRCODE = 'VQ952'; END \$\$;
			CREATE TRIGGER fail_default BEFORE INSERT ON quantity_unit_conversions
			FOR EACH ROW EXECUTE FUNCTION fail_default()");
		try
		{
			$response = self::addLookupProduct($purchase, $stock, $stock, 3);
			self::assertSame(400, $response['status']);
			self::assertSame(['error_message' => 'This quantity unit conversion would make a conversion factor too large or too small to use'], $response['body']);
			self::assertFalse(self::$db->query("SELECT id FROM products WHERE name = 'CCR lookup product 952952952$purchase'")->fetchColumn());
			self::assertSame($before, self::touching([$purchase, $stock]));
		}
		finally
		{
			$migrator->exec('DROP TRIGGER fail_default ON quantity_unit_conversions; DROP FUNCTION fail_default()');
		}
	}

	public static function lookupChainRefusals(): array
	{
		return [
			'update the default, arithmetic overflow' => [false, false],
			'update the default, named chain' => [false, true],
			'insert over a global pair, arithmetic overflow' => [true, false],
			'insert over a global pair, named chain' => [true, true],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('lookupChainRefusals')]
	public function testLookupRefusesAnInvalidConversionChain(bool $globalPair, bool $named): void
	{
		$purchase = self::unit('CCR purchase {to_unit}');
		$stock = self::unit('CCR stock');
		$consume = self::unit('CCR consume');
		$far = self::unit('CCR far {product_id}');
		$units = [$purchase, $stock, $consume, $far];
		self::productStockedIn($consume);
		self::conversion($consume, $far, $named ? 2.0 ** 511 : 1e10);
		if ($globalPair)
		{
			self::conversion($purchase, $stock, 1.0);
		}

		// The product trigger connects consume to stock at 1:1. It also connects purchase
		// to stock unless the global pair covers it. The plugin factor then changes
		// purchase -> stock -> consume -> far to 2^1023 or past double precision.
		$factor = $named ? 2.0 ** 512 : 1e300;

		$counts = fn () => array_map(fn ($table) => (int)self::$db->query("SELECT count(*) FROM $table")->fetchColumn(), ['products' => 'products', 'product_barcodes' => 'product_barcodes', 'quantity_unit_conversions' => 'quantity_unit_conversions']);
		$before = $counts();
		$conversions = self::touching($units);
		self::assertCount($globalPair ? 4 : 2, $conversions['conversions']);
		self::assertNotEmpty($conversions['cache']);

		$response = self::addLookupProduct($purchase, $stock, $consume, $factor);

		// The sequence retains the id allocated to the rolled-back product in this class's database.
		$productId = (int)self::$db->query('SELECT last_value FROM products_id_seq')->fetchColumn();
		$subject = $named ? self::namedConversionSubject($purchase, $far, $productId) : 'a conversion it is chained with';
		self::assertRangeRefusal($response, 'a lookup whose conversion chain overflows', $subject);
		self::assertFalse(self::$db->query("SELECT id FROM products WHERE id = $productId")->fetchColumn());
		self::assertFalse(self::$db->query("SELECT id FROM product_barcodes WHERE barcode = '952952952$purchase'")->fetchColumn());
		self::assertSame($before, $counts(), 'no product, barcode or conversion was created');
		self::assertSame($conversions, self::touching($units), 'the conversions, their inverses and the cache are unchanged');
	}

	#[\PHPUnit\Framework\Attributes\TestWith([false])]
	#[\PHPUnit\Framework\Attributes\TestWith([true])]
	public function testLookupRollsBackAMalformedConversionAndADeferredBackstop(bool $globalPair): void
	{
		[$a, $b] = array_map(self::unit(...), ['purchase', 'stock']);
		if ($globalPair)
		{
			self::conversion($a, $b, 2);
		}
		$before = self::touching([$a, $b]);
		$send = static fn () => self::addLookupProduct($a, $b, $b, 3);
		$checkRollback = static function () use ($a, $b, $before)
		{
			self::assertFalse(self::$db->query("SELECT id FROM product_barcodes WHERE barcode = '952952952$a'")->fetchColumn());
			self::assertFalse(self::$db->query("SELECT id FROM products WHERE name = 'CCR lookup product 952952952$a'")->fetchColumn());
			self::assertSame($before, self::touching([$a, $b]));
		};
		$migrator = self::MigratorPdo();
		$operation = $globalPair ? 'create_quantity_unit_conversion' : 'update_conversion_factor';
		$original = $migrator->query("SELECT pg_get_functiondef('public.$operation'::regproc)")->fetchColumn();
		try
		{
			$migrator->exec(str_replace('RETURN result;', "result.payload := 'false'::jsonb; RETURN result;", $original, $count));
			self::assertSame(1, $count);
			$response = $send();
			self::assertSame(500, $response['status']);
			self::assertStringContainsString('The database returned an invalid domain operation result', $response['stderr']);
			$checkRollback();
		}
		finally
		{
			$migrator->exec($original);
		}

		$migrator->exec("CREATE FUNCTION fail_lookup() RETURNS trigger LANGUAGE plpgsql AS \$\$
			BEGIN RAISE EXCEPTION 'Private lookup diagnostic' USING ERRCODE = 'VQ952'; END \$\$;
			CREATE CONSTRAINT TRIGGER fail_lookup AFTER INSERT OR UPDATE ON quantity_unit_conversions
			DEFERRABLE INITIALLY DEFERRED FOR EACH ROW WHEN (NEW.factor = 3) EXECUTE FUNCTION fail_lookup()");
		try
		{
			$response = $send();
			self::assertSame(400, $response['status']);
			self::assertSame(['error_message' => 'This quantity unit conversion would make a conversion factor too large or too small to use'], $response['body']);
			self::assertStringContainsString('barcode_lookup.conversion', $response['stderr']);
			self::assertStringContainsString($response['headers']['X-Request-Id'][0], $response['stderr']);
			self::assertStringNotContainsString('Private lookup diagnostic', $response['stderr']);
			$checkRollback();
		}
		finally
		{
			$migrator->exec('DROP TRIGGER fail_lookup ON quantity_unit_conversions; DROP FUNCTION fail_lookup()');
		}
	}

	#[\PHPUnit\Framework\Attributes\TestWith([false])]
	#[\PHPUnit\Framework\Attributes\TestWith([true])]
	#[\PHPUnit\Framework\Attributes\TestWith([true, true])]
	public function testLookupWaitsWithoutBlockingTheAdjacentEditor(bool $globalPair, bool $price = false): void
	{
		[$purchase, $stock, $neighbor, $far] = array_map(self::unit(...), ['purchase', 'stock', 'consume', 'far']);
		if ($globalPair)
		{
			self::conversion($purchase, $stock, 1);
		}
		$id = self::conversion($neighbor, $far, 2);
		self::$db->beginTransaction();
		try
		{
			self::$db->query("SELECT id FROM quantity_unit_conversions WHERE id = $id FOR NO KEY UPDATE");
			$response = self::addLookupProduct($purchase, $stock, $price ? $stock : $neighbor, 2.0 ** 512, static function () use ($id, $neighbor)
			{
				self::waitForBlockedConversionWrite();
				// The editor needs this lock after taking its row. A default INSERT
				// that kept the lock while waiting for the editor would deadlock.
				self::assertTrue(self::$db->query("SELECT pg_try_advisory_xact_lock(1181, $neighbor)")->fetchColumn());
				self::assertTrue(self::$db->query("SELECT ok FROM update_conversion_factor($id, power(2::float8, 511))")->fetchColumn());
				self::$db->commit();
			}, $price ? $neighbor : $stock);
		}
		finally
		{
			if (self::$db->inTransaction())
			{
				self::$db->rollBack();
			}
		}
		$product = (int)self::$db->query('SELECT last_value FROM products_id_seq')->fetchColumn();
		self::assertRangeRefusal($response, 'lookup after the edit', self::namedConversionSubject($purchase, $far, $product));
		self::assertFalse(self::$db->query("SELECT id FROM products WHERE id = $product")->fetchColumn());
	}

	#[\PHPUnit\Framework\Attributes\TestWith([false], 'named default refusal')]
	#[\PHPUnit\Framework\Attributes\TestWith([true], 'unexpected trigger refusal')]
	public function testOrdinaryProductStillUsesTheImmediateConversionBackstop(bool $unexpected): void
	{
		$units = self::lookupDefaultChain(false);
		[$x, $purchase, $stock, , $y] = $units;
		$before = self::touching($units);
		$name = "CCR ordinary default $purchase";
		if ($unexpected)
		{
			$migrator = self::MigratorPdo();
			$migrator->exec("CREATE FUNCTION fail_ordinary_default() RETURNS trigger LANGUAGE plpgsql AS \$\$
				BEGIN RAISE EXCEPTION 'Private conversion diagnostic' USING ERRCODE = 'VQ952'; END \$\$;
				CREATE TRIGGER fail_ordinary_default BEFORE INSERT ON quantity_unit_conversions
				FOR EACH ROW EXECUTE FUNCTION fail_ordinary_default()");
		}
		try
		{
			$response = self::send('POST', '/api/objects/products', [
				'name' => $name, 'location_id' => self::$locationId,
				'qu_id_purchase' => $purchase, 'qu_id_stock' => $stock,
			]);
		}
		finally
		{
			if ($unexpected)
			{
				$migrator->exec('DROP TRIGGER fail_ordinary_default ON quantity_unit_conversions; DROP FUNCTION fail_ordinary_default()');
			}
		}

		if ($unexpected)
		{
			self::assertSame(400, $response['status']);
			self::assertSame(['error_message' => 'This quantity unit conversion would make a conversion factor too large or too small to use'], $response['body']);
		}
		else
		{
			$product = (int)self::$db->query('SELECT last_value FROM products_id_seq')->fetchColumn();
			self::assertRangeRefusal($response, 'the ordinary product default', self::namedConversionSubject($x, $y, $product));
		}
		self::assertFalse(self::$db->query("SELECT id FROM products WHERE name = '$name'")->fetchColumn());
		self::assertSame($before, self::touching($units));
	}

	public function testOrdinaryProductWithAGlobalPairDoesNotWaitForAnEditor(): void
	{
		[$a, $b] = array_map(self::unit(...), ['purchase', 'stock']);
		$id = self::conversion($a, $b, 3);
		self::$db->beginTransaction();
		try
		{
			self::$db->query("SELECT id FROM quantity_unit_conversions WHERE id = $id FOR NO KEY UPDATE");
			$response = self::send('POST', '/api/objects/products', [
				'name' => 'CCR ordinary product', 'location_id' => self::$locationId,
				'qu_id_purchase' => $a, 'qu_id_stock' => $b,
			], ['PGOPTIONS' => '-c lock_timeout=3000']);
			self::assertSame(200, $response['status'], json_encode($response['body']));
			$product = (int)$response['body']['created_object_id'];
			self::assertSame(0, self::$db->query("SELECT count(*) FROM quantity_unit_conversions WHERE product_id = $product")->fetchColumn());
		}
		finally
		{
			self::$db->rollBack();
		}
	}

	public function testLookupWithAllUnitsEqualCachesTheConcurrentGlobalEdit(): void
	{
		[$stock, $other] = array_map(self::unit(...), ['stock', 'other']);
		$id = self::conversion($stock, $other, 2);
		self::$db->beginTransaction();
		try
		{
			self::assertTrue(self::$db->query("SELECT ok FROM update_conversion_factor($id, 3)")->fetchColumn());
			$response = self::addLookupProduct($stock, $stock, $stock, 1, static function ()
			{
				self::waitForBlockedConversionWrite();
				self::$db->commit();
			});
		}
		finally
		{
			if (self::$db->inTransaction())
			{
				self::$db->rollBack();
			}
		}

		self::assertSame(200, $response['status'], json_encode($response['body']));
		$product = (int)$response['body']['id'];
		self::assertSame(3.0, self::$db->query("SELECT factor::float8 FROM cache__quantity_unit_conversions_resolved
			WHERE product_id = $product AND from_qu_id = $stock AND to_qu_id = $other")->fetchColumn());
	}

	public function testLookupDoesNotKeepTheConsumeLockWhileWaitingForPurchase(): void
	{
		// An ordinary product creates its purchase pair before its consume pair.
		// A lookup starting with the lower consume id must let that writer finish.
		[$consume, $purchase, $stock] = array_map(self::unit(...), ['consume', 'purchase', 'stock']);
		self::$db->beginTransaction();
		try
		{
			self::$db->query("SELECT pg_advisory_xact_lock(1181, $purchase)");
			$response = self::addLookupProduct($purchase, $stock, $consume, 3, static function () use ($consume)
			{
				self::waitForBlockedConversionWrite();
				self::assertTrue(self::$db->query("SELECT pg_try_advisory_xact_lock(1181, $consume)")->fetchColumn());
				self::$db->commit();
			});
		}
		finally
		{
			if (self::$db->inTransaction())
			{
				self::$db->rollBack();
			}
		}
		self::assertSame(200, $response['status'], json_encode($response['body']));
		$product = (int)$response['body']['id'];
		self::assertSame(3.0, self::$db->query("SELECT factor FROM quantity_unit_conversions
			WHERE product_id = $product AND from_qu_id = $purchase AND to_qu_id = $stock")->fetchColumn());
	}

	/** The next IDs, including sequences that have never been used. */
	private static function lookupNextIds(): array
	{
		return self::$db->query('SELECT
			p.last_value + p.is_called::int AS product,
			b.last_value + b.is_called::int AS barcode,
			q.last_value + q.is_called::int AS conversion,
			c.last_value + c.is_called::int AS cache
			FROM products_id_seq p, product_barcodes_id_seq b,
				quantity_unit_conversions_id_seq q, cache__quantity_unit_conversions_resolved_id_seq c')->fetch(PDO::FETCH_ASSOC);
	}

	public function testLookupClaimsTheNameBeforeLockingOrCheckingTheGraph(): void
	{
		[, $purchase, $stock] = self::lookupDefaultChain(false);
		$name = "CCR lookup product 952952952$purchase";
		self::$db->beginTransaction();
		try
		{
			$insert = self::$db->prepare('INSERT INTO products (name, location_id, qu_id_purchase, qu_id_stock) VALUES (?, ?, ?, ?) RETURNING id');
			$insert->execute([$name, self::$locationId, $stock, $stock]);
			$winner = $insert->fetchColumn();
			$next = self::lookupNextIds();
			$response = self::addLookupProduct($purchase, $stock, $stock, 1, static function () use ($purchase)
			{
				self::waitForBlockedConversionWrite();
				self::assertTrue(self::$db->query("SELECT pg_try_advisory_xact_lock(1181, $purchase)")->fetchColumn(),
					'the same-name writer can still acquire the lookup graph');
				self::$db->commit();
			});
		}
		finally
		{
			if (self::$db->inTransaction())
			{
				self::$db->rollBack();
			}
		}
		self::assertSame(400, $response['status']);
		self::assertSame(['error_message' => 'The database rejected this request - check that every value it carries suits the field it is for'], $response['body']);
		$next['product']++;
		self::assertSame($next, self::lookupNextIds(), 'only the losing product insert allocated an ID');
		self::assertSame([$winner], self::$db->query("SELECT id FROM products WHERE name = '$name'")->fetchAll(PDO::FETCH_COLUMN));

		$response = self::addLookupProduct($purchase, $stock, $stock, 1);
		self::assertSame(400, $response['status']);
		self::assertSame(['error_message' => 'Product "' . $name . '" already exists'], $response['body']);
		self::assertSame($next, self::lookupNextIds(), 'an already committed name is refused before the insert');
	}

	#[\PHPUnit\Framework\Attributes\TestWith([true], 'unknown consume unit')]
	#[\PHPUnit\Framework\Attributes\TestWith([false], 'unknown price unit')]
	public function testLookupChecksTheSubmittedForeignKeyBeforeThePurchaseChain(bool $invalidConsume): void
	{
		[, $purchase, $stock] = self::lookupDefaultChain(false);
		$missing = self::unit('deleted unit');
		self::$db->exec("DELETE FROM quantity_units WHERE id = $missing");
		$next = self::lookupNextIds();
		$response = self::addLookupProduct($purchase, $stock, $invalidConsume ? $missing : $stock, 1,
			price: $invalidConsume ? $stock : $missing);

		self::assertSame(400, $response['status']);
		self::assertSame(['error_message' => 'The database rejected this request - check that every value it carries suits the field it is for'], $response['body']);
		self::assertFalse(self::$db->query("SELECT id FROM products WHERE id = {$next['product']}")->fetchColumn());
		$next['product']++;
		self::assertSame($next, self::lookupNextIds());
	}

	public function testAnOccupiedCacheIdCannotMaskTheFirstPurchaseRefusal(): void
	{
		[$left, $purchase, $stock, $right] = array_map(self::unit(...), ['left', 'purchase', 'stock', 'right']);
		self::productStockedIn($left);
		self::conversion($left, $purchase, 2.0 ** 511);
		self::conversion($stock, $right, 2.0 ** 600);
		$next = self::lookupNextIds();
		$occupied = $next['cache'];
		self::$db->exec("INSERT INTO cache__quantity_unit_conversions_resolved (id) VALUES ($occupied)");
		try
		{
			$response = self::addLookupProduct($purchase, $stock, $stock, 1);
			self::assertRangeRefusal($response, 'the first purchase pair', 'a conversion it is chained with');
			$next['product']++;
			$next['conversion'] += 2;
			self::assertSame($next, self::lookupNextIds(), 'the refused pair reserved both IDs before any cache or barcode allocation');
		}
		finally
		{
			self::$db->exec("DELETE FROM cache__quantity_unit_conversions_resolved WHERE id = $occupied");
		}
	}

	public function testANestedProductCannotUseTheLookupsOfferedFactor(): void
	{
		$units = self::lookupDefaultChain(false);
		[, $purchase, $stock] = $units;
		$before = self::touching($units);
		$next = self::lookupNextIds();
		$migrator = self::MigratorPdo();
		$migrator->exec("CREATE FUNCTION add_nested_lookup_product() RETURNS trigger LANGUAGE plpgsql AS \$\$
			BEGIN
				BEGIN
					INSERT INTO products (name, location_id, qu_id_purchase, qu_id_stock)
					VALUES ('Nested ' || NEW.name, NEW.location_id, NEW.qu_id_purchase, NEW.qu_id_stock);
				EXCEPTION WHEN SQLSTATE 'VQ952' THEN
					RAISE EXCEPTION 'Private nested product diagnostic' USING ERRCODE = 'VQ952';
				END;
				RAISE EXCEPTION 'The nested purchase default should have been refused immediately';
			END \$\$;
			CREATE TRIGGER add_nested_lookup_product AFTER INSERT ON products FOR EACH ROW
			WHEN (NEW.name = 'CCR lookup product 952952952$purchase') EXECUTE FUNCTION add_nested_lookup_product()");
		try
		{
			// 0.5 rescues the outer chain. The nested product must attempt its own 1:1 default.
			$response = self::addLookupProduct($purchase, $stock, $stock, 0.5);
			self::assertSame(400, $response['status']);
			self::assertSame(['error_message' => 'This quantity unit conversion would make a conversion factor too large or too small to use'], $response['body']);
			self::assertStringContainsString('barcode_lookup.conversion', $response['stderr']);
			self::assertStringContainsString($response['headers']['X-Request-Id'][0], $response['stderr']);
			self::assertStringNotContainsString('Private nested product diagnostic', $response['stderr']);
			self::assertSame($next['barcode'], self::lookupNextIds()['barcode']);
			self::assertSame([], self::$db->query("SELECT id FROM products WHERE id >= {$next['product']}")->fetchAll(PDO::FETCH_COLUMN));
			self::assertSame($before, self::touching($units));
		}
		finally
		{
			$migrator->exec('DROP TRIGGER add_nested_lookup_product ON products; DROP FUNCTION add_nested_lookup_product()');
		}
	}

	public function testLookupRequiresTheRegistryBeforeCreatingAProductEvenWhenPurchaseEqualsStock(): void
	{
		$unit = self::unit('stock');
		$next = self::lookupNextIds();
		$migrator = self::MigratorPdo();
		$migrator->exec("INSERT INTO victual_auth.error_registry_versions VALUES (98731);
			UPDATE victual_auth.error_registry SET version = 98731 WHERE version = 1 AND code = 'VQ953'");
		try
		{
			$response = self::addLookupProduct($unit, $unit, $unit, 1);
			self::assertSame(500, $response['status']);
			self::assertStringContainsString('The database error registry is incompatible with this host', $response['stderr']);
			self::assertSame($next, self::lookupNextIds());
		}
		finally
		{
			$migrator->exec("UPDATE victual_auth.error_registry SET version = 1 WHERE version = 98731 AND code = 'VQ953';
				DELETE FROM victual_auth.error_registry_versions WHERE version = 98731");
		}
	}

	#[\PHPUnit\Framework\Attributes\TestWith([false], 'wrong default result')]
	#[\PHPUnit\Framework\Attributes\TestWith([true], 'non-integer id from the pair writer')]
	public function testLookupRollsBackAMalformedDefaultsResultBeforeAllocatingTheBarcode(bool $malformedId): void
	{
		[$stock, $consume] = array_map(self::unit(...), ['stock', 'consume']);
		$before = self::touching([$stock, $consume]);
		$next = self::lookupNextIds();
		$migrator = self::MigratorPdo();
		if ($malformedId)
		{
			$original = $migrator->query("SELECT pg_get_functiondef('public.create_quantity_unit_conversion'::regproc)")->fetchColumn();
			$migrator->exec(str_replace('to_jsonb(created_id)', 'to_jsonb(created_id::numeric(11,1))', $original, $count));
			self::assertSame(1, $count);
		}
		else
		{
			$original = $migrator->query("SELECT pg_get_functiondef(to_regprocedure('public.apply_barcode_conversion_defaults(integer,double precision)'))")->fetchColumn();
			$migrator->exec("CREATE OR REPLACE FUNCTION public.apply_barcode_conversion_defaults(p_product integer, p_factor double precision)
				RETURNS victual_auth.domain_result LANGUAGE sql AS \$\$
					INSERT INTO quantity_unit_conversions (product_id, from_qu_id, to_qu_id, factor) VALUES (p_product, $consume, $stock, 1);
					SELECT true, NULL::text, '{}'::jsonb, 'false'::jsonb
				\$\$");
		}
		try
		{
			$response = self::addLookupProduct($stock, $stock, $consume, 3);
			self::assertSame(500, $response['status']);
			self::assertStringContainsString('The database returned an invalid domain operation result', $response['stderr']);
			self::assertSame($next['barcode'], self::lookupNextIds()['barcode']);
			self::assertFalse(self::$db->query("SELECT id FROM products WHERE id = {$next['product']}")->fetchColumn());
			self::assertSame($before, self::touching([$stock, $consume]));
		}
		finally
		{
			$migrator->exec($original ?? 'DROP FUNCTION public.apply_barcode_conversion_defaults(integer,double precision)');
		}
	}

	private static function addLookupProduct(int $purchase, int $stock, int $consume, float $factor, ?callable $whileRunning = null, ?int $price = null): array
	{
		$price ??= $stock;
		$factorLiteral = var_export($factor, true);
		$class = 'ConversionChainRangePlugin' . bin2hex(random_bytes(8));
		$directory = getenv('VICTUAL_DATAPATH') . '/plugins';
		@mkdir($directory, 0777, true);
		$location = self::$locationId;
		file_put_contents("$directory/$class.php", <<<PLUGIN
<?php

class {$class} extends \\Victual\\Helpers\\BaseBarcodeLookupPlugin
{
	public const PLUGIN_NAME = 'ConversionChainRange';

	protected function ExecuteLookup(\$barcode)
	{
		return [
			'name' => 'CCR lookup product ' . \$barcode,
			'location_id' => {$location},
			'qu_id_purchase' => {$purchase},
			'qu_id_stock' => {$stock},
			'qu_id_consume' => {$consume},
			'qu_id_price' => {$price},
			'__qu_factor_purchase_to_stock' => {$factorLiteral},
			'__barcode' => \$barcode,
		];
	}
}
PLUGIN);

		try
		{
			return self::send('GET', "/api/stock/barcodes/external-lookup/952952952{$purchase}?add=true", null, ['VICTUAL_STOCK_BARCODE_LOOKUP_PLUGIN' => $class], $whileRunning, logErrors: true);
		}
		finally
		{
			@unlink("$directory/$class.php");
		}
	}

	public static function productChanges(): array
	{
		return [
			'product to product' => [true, true, []],
			'product to global' => [true, false, []],
			'global to product with a new factor' => [false, true, ['factor' => 4]],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('productChanges')]
	public function testChangingProductMovesBothConversionIdsAndRefreshesBothProducts(bool $startsOnProduct, bool $endsOnProduct, array $fields): void
	{
		$a = self::unit('Move source');
		$b = self::unit('Move target');
		$first = self::productStockedIn($a);
		$second = self::productStockedIn($b);
		$id = self::conversion($a, $b, 2, $startsOnProduct ? $first : null);
		$inverse = (int)self::$db->query("SELECT id FROM quantity_unit_conversions WHERE from_qu_id = $b AND to_qu_id = $a")->fetchColumn();
		$product = $endsOnProduct ? $second : null;

		$response = self::send('PUT', "/api/objects/quantity_unit_conversions/$id", ['product_id' => $product] + $fields);
		self::assertSame(204, $response['status']);
		self::assertSame('', $response['body']);

		$stored = self::$db->prepare('SELECT id, product_id, factor::text FROM quantity_unit_conversions WHERE from_qu_id = ? AND to_qu_id = ?');
		$cache = self::$db->prepare('SELECT product_id, factor FROM cache__quantity_unit_conversions_resolved WHERE from_qu_id = ? AND to_qu_id = ? ORDER BY product_id');
		$factor = $fields['factor'] ?? 2;
		foreach ([[$id, $a, $b, $factor], [$inverse, $b, $a, 1 / $factor]] as [$rowId, $from, $to, $expected])
		{
			$stored->execute([$from, $to]);
			self::assertSame([[$rowId, $product, (string)$expected]], $stored->fetchAll(PDO::FETCH_NUM));
			$cache->execute([$from, $to]);
			$cached = $endsOnProduct ? [$second => (string)$expected] : [$first => (string)$expected, $second => (string)$expected];
			self::assertSame($cached, $cache->fetchAll(PDO::FETCH_KEY_PAIR));
		}
	}

	public function testMovingTheInverseKeepsTheOriginalFactorExact(): void
	{
		$a = self::unit('Exact source');
		$b = self::unit('Exact target');
		$product = self::productStockedIn($b);
		// Inverting the stored reciprocal of 49 a second time rounds up.
		$id = self::conversion($a, $b, 49);
		$inverse = self::$db->query("SELECT id FROM quantity_unit_conversions WHERE from_qu_id = $b AND to_qu_id = $a")->fetchColumn();

		$response = self::send('PUT', "/api/objects/quantity_unit_conversions/$inverse", ['product_id' => $product]);

		self::assertSame(204, $response['status']);
		self::assertSame(49.0, self::$db->query("SELECT factor FROM quantity_unit_conversions WHERE id = $id AND product_id = $product")->fetchColumn());
		self::assertSame(49.0, self::$db->query("SELECT factor::double precision FROM cache__quantity_unit_conversions_resolved
			WHERE from_qu_id = $a AND to_qu_id = $b AND product_id = $product")->fetchColumn());
	}

	public function testMovingToAnExistingConversionPreservesBothPairsAndTheCache(): void
	{
		$a = self::unit('Collision source');
		$b = self::unit('Collision target');
		$first = self::productStockedIn($a);
		$second = self::productStockedIn($b);
		$id = self::conversion($a, $b, 2, $first);
		self::conversion($a, $b, 3, $second);
		$before = self::touching([$a, $b]);

		$response = self::send('PUT', "/api/objects/quantity_unit_conversions/$id", ['product_id' => $second]);
		self::assertSame(400, $response['status']);
		self::assertSame(['error_message' => 'The database rejected this request - check that every value it carries suits the field it is for'], $response['body']);
		self::assertSame($before, self::touching([$a, $b]));
	}

	public static function competingConversionMoves(): array
	{
		return [
			'insert at destination' => [false, false],
			'insert in reverse at destination' => [false, true],
			'move to destination' => [true, false],
			'move in reverse to destination' => [true, true],
			'move a restored single direction to the inverse destination' => [true, true, true],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('competingConversionMoves')]
	public function testMovingBothUnitsRefusesAConcurrentDestination(bool $moveFirst, bool $reverse, bool $singleDirection = false): void
	{
		[$a, $b, $c, $d, $e, $f] = array_map(self::unit(...), range('A', 'F'));
		self::productStockedIn($b);
		self::productStockedIn($d);
		$id = self::conversion($a, $b, 2);
		$other = $moveFirst ? self::conversion($e, $f, 3) : null;
		if ($singleDirection)
		{
			// A restored conversion can lack its reciprocal. The competing move
			// will occupy only the inverse destination of the API request.
			self::MigratorPdo()->exec("ALTER TABLE quantity_unit_conversions DISABLE TRIGGER quantity_unit_conversions_del;
				DELETE FROM quantity_unit_conversions WHERE from_qu_id = $f AND to_qu_id = $e;
				ALTER TABLE quantity_unit_conversions ENABLE TRIGGER quantity_unit_conversions_del");
		}
		[$from, $to] = $reverse ? [$d, $c] : [$c, $d];
		$this->assertMoveRefusesConcurrentDestination($id, ['from_qu_id' => $c, 'to_qu_id' => $d, 'factor' => 4],
			[$a, $b, $c, $d, $e, $f], function () use ($other, $from, $to)
			{
				if ($other === null)
				{
					self::conversion($from, $to, 3);
				}
				else
				{
					self::$db->exec("UPDATE quantity_unit_conversions SET from_qu_id = $from, to_qu_id = $to WHERE id = $other");
				}
			}, $singleDirection ? 3 : 4);
	}

	public function testMovingOnlyTheProductRefusesAConcurrentInverseInsert(): void
	{
		[$a, $b] = array_map(self::unit(...), ['A', 'B']);
		$first = self::productStockedIn($a);
		$second = self::productStockedIn($b);
		$id = self::conversion($a, $b, 49, $first);
		$this->assertMoveRefusesConcurrentDestination($id, ['product_id' => $second], [$a, $b],
			fn () => self::conversion($b, $a, 3, $second));
	}

	private function assertMoveRefusesConcurrentDestination(int $id, array $fields, array $units, callable $writeDestination, int $directions = 4): void
	{
		self::$db->beginTransaction();
		try
		{
			$writeDestination();
			$before = self::touching($units);
			self::assertCount($directions, $before['conversions']);
			self::assertCount($directions, array_filter($before['cache'], fn ($row) => $row['from_qu_id'] !== $row['to_qu_id']));
			$response = self::send('PUT', "/api/objects/quantity_unit_conversions/$id", $fields, whileRunning: function ()
			{
				self::waitForBlockedConversionWrite();
				self::$db->commit();
			});
		}
		finally
		{
			if (self::$db->inTransaction())
			{
				self::$db->rollBack();
			}
		}
		self::assertSame(400, $response['status'], json_encode($response['body']));
		self::assertSame(['error_message' => 'The database rejected this request - check that every value it carries suits the field it is for'], $response['body']);
		self::assertSame($before, self::touching($units));
	}
}
