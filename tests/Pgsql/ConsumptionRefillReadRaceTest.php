<?php

namespace Victual\Tests\Pgsql;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use Victual\Services\BaseService;
use Victual\Services\ConsumptionException;
use Victual\Services\ConsumptionRecipeService;
use Victual\Services\ConsumptionRefillService;
use Victual\Services\StockService;
use Victual\Tests\Support\PgsqlSchemaTestCase;
use Victual\Tests\Support\Subprocess;

/**
 * ConsumptionRefillService::ListRefills() and ::Notices() against a revoke, on a fixed schedule.
 *
 * Both reads select candidates, lock the recipe rows, then check permissions before reading refill
 * facts. The second connection can hold a recipe FOR UPDATE, the settings table ACCESS EXCLUSIVE,
 * or both. The tests change the fixture after PostgreSQL reports that the reader is waiting.
 */
class ConsumptionRefillReadRaceTest extends PgsqlSchemaTestCase
{
	private const OWNER = 9611;
	private const READER = 9612;
	private const AS_OF = '2026-03-01';
	private const WAIT_SECONDS = 15;

	private static PDO $db;
	private static ?PDO $other = null;
	private static ConsumptionRefillService $service;
	private static ConsumptionRecipeService $recipes;
	private static int $unit;
	private static int $product;

	/** Creates an owner and a reader with stock permissions, a second connection for the scripted revoke, and a product with ten units in stock. */
	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();

		self::$db = self::Pdo();
		self::$service = ConsumptionRefillService::GetInstance();
		self::$recipes = ConsumptionRecipeService::GetInstance();

		// A second connection for the scripted revoke, so it is never the one the in-process services use.
		self::$other = new PDO('pgsql:host=' . getenv('PGHOST') . ';port=' . getenv('PGPORT') . ';dbname=' . getenv('PHPUNIT_DB_NAME'),
			getenv('PGUSER'), getenv('PGPASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
		self::$other->exec('SET search_path TO ' . self::Schema() . ', public');

		foreach ([self::OWNER => 'owner', self::READER => 'reader'] as $id => $name)
		{
			self::$db->exec("INSERT INTO users (id, username, password) VALUES ($id, 'rfread-$name', 'fixture')");
			self::$db->exec("INSERT INTO user_permissions (user_id, permission_id) SELECT $id, id FROM permission_hierarchy WHERE name IN ('STOCK_VIEW', 'STOCK_CONSUME', 'STOCK_EDIT')");
		}

		self::$unit = (int)self::$db->query("INSERT INTO quantity_units (name) VALUES ('RFRead tablet') RETURNING id")->fetchColumn();
		$location = (int)self::$db->query("INSERT INTO locations (name) VALUES ('RFRead organizer') RETURNING id")->fetchColumn();
		$statement = self::$db->prepare('INSERT INTO products (name, location_id, qu_id_purchase, qu_id_stock, qu_id_consume, qu_id_price) VALUES (?, ?, ?, ?, ?, ?) RETURNING id');
		$statement->execute(['RFRead product', $location, self::$unit, self::$unit, self::$unit, self::$unit]);
		self::$product = (int)$statement->fetchColumn();
		StockService::GetInstance()->AddProduct(self::$product, 10, '2999-12-31', StockService::TRANSACTION_TYPE_PURCHASE, '2026-01-01', null, $location);
	}

	/** Drops the second connection, then runs the parent teardown. */
	public static function tearDownAfterClass(): void
	{
		self::$other = null;
		parent::tearDownAfterClass();
	}

	/** A recipe the owner holds and the reader may read, whose last fill makes it due on AS_OF. */
	private static function fixture(string $namePrefix = 'Read race'): array
	{
		$name = $namePrefix . ' ' . bin2hex(random_bytes(8));
		$recipe = self::$recipes->CreateRecipe($name, null, [['product_id' => self::$product, 'amount' => 1, 'qu_id' => self::$unit]], self::OWNER);
		self::$recipes->SetShare($recipe, self::READER, [], self::OWNER);
		self::$service->RecordFill($recipe, ['filled_on' => '2026-01-01', 'supplied_days' => 30], self::AS_OF, self::OWNER);

		return [$recipe, $name];
	}

	/** Starts one service call in its own process and returns once it has been released. */
	private function start(string $method, array $args): Subprocess
	{
		$inherited = array_filter(array_merge($_SERVER, $_ENV), 'is_scalar');
		$env = array_merge($inherited, [
			'RBAC_TEST_SCHEMA' => self::Schema(), 'PHPUNIT_DB_NAME' => getenv('PHPUNIT_DB_NAME'), 'VICTUAL_DATAPATH' => getenv('VICTUAL_DATAPATH'),
			'PGHOST' => getenv('PGHOST'), 'PGPORT' => getenv('PGPORT'), 'PGUSER' => getenv('PGUSER'), 'PGPASSWORD' => getenv('PGPASSWORD'), 'VICTUAL_ROOT' => VICTUAL_ROOT_PATH,
		]);
		$spec = ['method' => $method, 'args' => $args, 'service' => $method === 'RemoveShare' ? 'recipe' : 'refill', 'delay_us' => 0];
		$process = Subprocess::start([PHP_BINARY, __DIR__ . '/consumption-refill-race-subprocess-helper.php', base64_encode(json_encode($spec))], $env, null, true);

		self::assertSame("ready\n", $process->readLine(), 'the helper connected');
		$process->write("go\n");
		$process->closeStdin();

		return $process;
	}

	/** Waits for a helper subprocess to exit and returns its decoded JSON output, failing if it printed none. */
	private function finish(Subprocess $process): array
	{
		$finished = Subprocess::Completed($process->finish());
		$output = $finished['stdout'];
		$errors = $finished['stderr'];
		$decoded = json_decode($output, true);
		self::assertIsArray($decoded, "the helper printed no JSON. stdout: $output stderr: $errors");

		return $decoded;
	}

	/** Waits until at least $count backends of this database are waiting on a lock, which is the scripted pause. */
	private function awaitBlocked(int $count): void
	{
		$deadline = microtime(true) + self::WAIT_SECONDS;
		$blocked = 0;
		while (microtime(true) < $deadline)
		{
			// Inside a transaction PostgreSQL serves pg_stat_activity from a cached snapshot, so clear it before each look.
			self::$other->query('SELECT pg_stat_clear_snapshot()');
			$blocked = (int)self::$other->query("SELECT count(*) FROM pg_stat_activity WHERE datname = current_database() AND wait_event_type = 'Lock'")->fetchColumn();
			if ($blocked >= $count)
			{
				return;
			}
			usleep(20000);
		}

		self::fail("expected $count backend(s) waiting on a lock within " . self::WAIT_SECONDS . " s, saw $blocked");
	}

	/**
	 * Holds the schedule open, applies $change on the revoking connection while the reader is paused,
	 * commits, and returns the reader's decoded result.
	 */
	private function readAcross(string $method, int $recipe, callable $change, int $userId = self::READER): array
	{
		self::$other->beginTransaction();
		self::$other->query("SELECT id FROM consumption_recipes WHERE id = $recipe FOR UPDATE");
		self::$other->exec('LOCK TABLE consumption_refill_settings IN ACCESS EXCLUSIVE MODE');

		try
		{
			$reader = $this->start($method, [self::AS_OF, $userId]);
			$this->awaitBlocked(1);
			$change(self::$other);
			self::$other->commit();
		}
		catch (\Throwable $exception)
		{
			if (self::$other->inTransaction())
			{
				self::$other->rollBack();
			}
			throw $exception;
		}

		return $this->finish($reader);
	}

	/** Revokes the reader's share and records a fill on $filledOn, the way a revoke and an owner's write interleave. */
	private static function revokeAndRecordFill(int $recipe, string $filledOn, int $days): callable
	{
		return function (PDO $db) use ($recipe, $filledOn, $days): void
		{
			$db->exec('DELETE FROM consumption_recipe_shares WHERE recipe_id = ' . $recipe . ' AND user_id = ' . self::READER);
			$db->exec("INSERT INTO consumption_refill_fills (recipe_id, filled_on, supplied_days, note) VALUES ($recipe, '$filledOn', $days, 'filled while the read was paused')");
		};
	}

	/** @return list<int> the recipe ids a ListRefills or Notices result names */
	private static function recipeIds(array $result, string $key): array
	{
		return array_map(fn(array $row) => (int)$row['recipe_id'], $result[$key]);
	}

	/** A ListRefills read paused while the share is revoked and a fill is recorded omits that recipe, does not disclose its name or the new fill, and keeps the result envelope. */
	public function testAListRefillsPausedAcrossARevokeReturnsNothingOfThatRecipe(): void
	{
		[$recipe, $name] = self::fixture();
		self::assertContains($recipe, self::recipeIds(self::$service->ListRefills(self::AS_OF, self::READER), 'refills'), 'the reader sees the recipe before the revoke');

		$result = $this->readAcross('ListRefills', $recipe, self::revokeAndRecordFill($recipe, '2026-02-28', 60));

		self::assertTrue($result['ok'], json_encode($result));
		self::assertNotContains($recipe, self::recipeIds($result['result'], 'refills'), 'a recipe revoked before the read took its lock is absent');
		self::assertStringNotContainsString($name, json_encode($result['result']), 'and its name is not disclosed');
		self::assertStringNotContainsString('filled while the read was paused', json_encode($result['result']));
		self::assertSame(['as_of', 'as_of_source', 'refills'], array_keys($result['result']), 'the envelope is unchanged');
	}

	/** A Notices read paused while the share is revoked raises no notice for that recipe even though the new fill leaves it due. */
	public function testNoticesPausedAcrossARevokeRaiseNothingForThatRecipe(): void
	{
		[$recipe] = self::fixture();
		self::assertContains($recipe, self::recipeIds(self::$service->Notices(self::AS_OF, self::READER), 'notices'), 'the reader has a notice before the revoke');

		$result = $this->readAcross('Notices', $recipe, self::revokeAndRecordFill($recipe, '2026-01-10', 30));

		self::assertTrue($result['ok'], json_encode($result));
		self::assertNotContains($recipe, self::recipeIds($result['result'], 'notices'), 'a recipe revoked before the read took its lock raises no notice, though its new fill keeps it due');
		self::assertSame(['as_of', 'as_of_source', 'notices'], array_keys($result['result']), 'the envelope is unchanged');
	}

	/** A ListRefills read paused while a fill and an order are committed reports the new fill and the open order together. */
	public function testAListRefillsPausedAcrossAnOrderAndFillReadsOneCompleteState(): void
	{
		[$recipe] = self::fixture();

		$result = $this->readAcross('ListRefills', $recipe, function (PDO $db) use ($recipe): void
		{
			$db->exec("INSERT INTO consumption_refill_fills (recipe_id, filled_on, supplied_days) VALUES ($recipe, '2026-03-01', 90)");
			$db->exec("INSERT INTO consumption_refill_orders (recipe_id, ordered_on) VALUES ($recipe, '2026-02-27')");
		});

		self::assertTrue($result['ok'], json_encode($result));
		$state = array_values(array_filter($result['result']['refills'], fn(array $row) => (int)$row['recipe_id'] === $recipe));
		self::assertCount(1, $state, 'a recipe still shared is listed');
		self::assertSame('2026-03-01', $state[0]['current_fill']['filled_on'], 'the new fill, not the one the candidate list was chosen against');
		self::assertSame('ordered', $state[0]['status']);
		self::assertSame('2026-02-27', $state[0]['open_order']['ordered_on'], 'the order recorded in the same transaction is seen with the fill');
	}

	public function testListsOnlyReportTheirOriginalCandidatesUsingTheNameAfterTheLock(): void
	{
		foreach (['ListRefills' => 'refills', 'Notices' => 'notices'] as $method => $key)
		{
			[$locked] = self::fixture();
			[$other] = self::fixture();
			[$newShare, $privateName] = self::fixture();
			self::$recipes->RemoveShare($newShare, self::READER, self::OWNER);
			$rename = self::$db->prepare('UPDATE consumption_recipes SET name = ? WHERE id = ?');
			$rename->execute(['A first before the lock ' . $locked, $locked]);
			$rename->execute(['B second before the lock ' . $other, $other]);
			$newName = 'Z last after the lock ' . $locked;

			$result = $this->readAcross($method, $locked, function (PDO $db) use ($locked, $newName, $newShare): void
			{
				$db->prepare('UPDATE consumption_recipes SET name = ? WHERE id = ?')->execute([$newName, $locked]);
				$db->prepare('INSERT INTO consumption_recipe_shares (recipe_id, user_id) VALUES (?, ?)')->execute([$newShare, self::READER]);
			});

			self::assertTrue($result['ok'], json_encode($result));
			$rows = array_column($result['result'][$key], null, 'recipe_id');
			self::assertArrayNotHasKey($newShare, $rows, 'the grant after candidate selection enters the next read');
			self::assertStringNotContainsString($privateName, json_encode($result['result']));
			self::assertSame($newName, $rows[$locked]['recipe_name']);
			self::assertSame([$locked, $other], array_values(array_intersect(array_keys($rows), [$locked, $other])), 'list uses the candidate order and notices with the same reorder date use recipe id');
			self::assertContains($newShare, self::recipeIds(self::$service->$method(self::AS_OF, self::READER), $key));
		}
	}

	public function testReadsLockInIdOrderAndOmitACandidateDeletedDuringTheWait(): void
	{
		foreach (['ListRefills' => 'refills', 'Notices' => 'notices'] as $method => $key)
		{
			[$lowerId, $survivingName] = self::fixture('Z last by name');
			[$higherId, $deletedName] = self::fixture('A first by name');

			$result = $this->readAcross($method, $higherId, function (PDO $db) use ($lowerId, $higherId): void
			{
				// While waiting for the higher id, the reader must already hold the lower id.
				self::assertFalse($db->query("SELECT id FROM consumption_recipes WHERE id = $lowerId FOR UPDATE SKIP LOCKED")->fetchColumn());
				$db->exec("DELETE FROM consumption_recipes WHERE id = $higherId");
			});

			self::assertTrue($result['ok'], json_encode($result));
			$rows = array_column($result['result'][$key], null, 'recipe_id');
			self::assertSame($survivingName, $rows[$lowerId]['recipe_name']);
			self::assertArrayNotHasKey($higherId, $rows);
			self::assertStringNotContainsString($deletedName, json_encode($result['result']));
		}
	}

	public function testRevokingStockViewWhileACandidateLockWaitsRefusesTheWholeRead(): void
	{
		[$first] = self::fixture();
		self::fixture(); // Another candidate still needs its permission check after the first lock.
		$permission = (int)self::$db->query("SELECT id FROM permission_hierarchy WHERE name = 'STOCK_VIEW'")->fetchColumn();
		foreach (['ListRefills', 'Notices'] as $method)
		{
			try
			{
				$result = $this->readAcross($method, $first, function (PDO $db) use ($permission): void
				{
					self::assertSame(1, $db->exec('DELETE FROM user_permissions WHERE user_id = ' . self::READER . ' AND permission_id = ' . $permission));
				});
				self::assertSame(['ok' => false, 'status' => 403, 'code' => 'permission_missing', 'message' => 'Permission missing: CONSUMPTION_PRESETS_READ'], $result, $method);
			}
			finally
			{
				self::$db->prepare('INSERT INTO user_permissions (user_id, permission_id) VALUES (?, ?) ON CONFLICT DO NOTHING')->execute([self::READER, $permission]);
			}
		}
	}

	public static function finalCandidateReads(): array
	{
		return [
			'list with one candidate' => ['ListRefills', 1],
			'list with two candidates' => ['ListRefills', 2],
			'notices with one candidate' => ['Notices', 1],
			'notices with two candidates' => ['Notices', 2],
		];
	}

	#[DataProvider('finalCandidateReads')]
	public function testRevokingStockViewDuringTheFinalLockWaitRefusesTheWholeRead(string $method, int $count): void
	{
		$insert = self::$db->prepare("INSERT INTO users (username, password) VALUES (?, 'fixture') RETURNING id");
		$insert->execute(['rfread-final-' . $method . '-' . $count]);
		$reader = (int)$insert->fetchColumn();
		$grant = self::$db->prepare("INSERT INTO user_permissions (user_id, permission_id) SELECT ?, id FROM permission_hierarchy WHERE name = 'STOCK_VIEW'");
		$grant->execute([$reader]);
		for ($i = 0; $i < $count; $i++)
		{
			[$last] = self::fixture();
			self::$recipes->SetShare($last, $reader, [], self::OWNER);
		}
		self::assertCount($count, self::$recipes->ListRecipes($reader));

		$result = $this->readAcross($method, $last, function (PDO $db) use ($reader): void
		{
			self::assertSame(1, $db->exec("DELETE FROM user_permissions WHERE user_id = $reader"));
		}, $reader);

		self::assertFalse($result['ok']);
		self::assertSame(['ok' => false, 'status' => 403, 'code' => 'permission_missing', 'message' => 'Permission missing: CONSUMPTION_PRESETS_READ'], $result);
	}

	/** A Notices read paused while a fill that clears the due date is committed raises no notice for the recipe. */
	public function testNoticesPausedAcrossAFillThatClearsTheDueDateRaiseNothing(): void
	{
		[$recipe] = self::fixture();
		self::assertContains($recipe, self::recipeIds(self::$service->Notices(self::AS_OF, self::READER), 'notices'));

		$result = $this->readAcross('Notices', $recipe, function (PDO $db) use ($recipe): void
		{
			$db->exec("INSERT INTO consumption_refill_fills (recipe_id, filled_on, supplied_days) VALUES ($recipe, '2026-03-01', 90)");
		});

		self::assertTrue($result['ok'], json_encode($result));
		self::assertNotContains($recipe, self::recipeIds($result['result'], 'notices'), 'the notice reflects the fill committed while the read was paused');
	}

	/** A refusal other than "not found" (the recipe lock cannot raise one on its own) is the caller's to see, not a reason to drop the recipe. */
	public function testARefusalOtherThanNotFoundEscapesTheReadInsteadOfDroppingTheRecipe(): void
	{
		self::fixture();
		$refusing = new class extends ConsumptionRecipeService
		{
			/** Return the refusal from the candidate lock and permission check. */
			public function LockReadableRefillRecipeIds(int $userId): array
			{
				throw new ConsumptionException(403, 'permission_missing', 'Permission missing: CONSUMPTION_PRESETS_READ');
			}
		};

		$instances = new ReflectionProperty(BaseService::class, 'Instances');
		$original = $instances->getValue();
		$instances->setValue(null, [ConsumptionRecipeService::class => $refusing] + $original);

		try
		{
			foreach (['ListRefills', 'Notices'] as $method)
			{
				try
				{
					self::$service->$method(self::AS_OF, self::READER);
					self::fail("$method answered when a candidate's lock was refused with a 403");
				}
				catch (ConsumptionException $exception)
				{
					self::assertSame([403, 'permission_missing'], [$exception->status, $exception->errorCode], $method);
				}
			}
		}
		finally
		{
			$instances->setValue(null, $original);
		}
	}

	public function testDetailReturnsNotFoundWhenSqlNoLongerFindsTheLockedRecipesShare(): void
	{
		[$recipe] = self::fixture();
		self::assertCount(1, self::$service->GetRefill($recipe, self::AS_OF, self::READER)['fills']);
		$revoking = new class extends ConsumptionRecipeService
		{
			public bool $shareRemoved = false;

			public function AuthoriseRefill(int $recipeId, int $userId, ?string $right, bool $forUpdate, string $permission, string ...$additional): array
			{
				$locked = parent::AuthoriseRefill($recipeId, $userId, $right, $forUpdate, $permission, ...$additional);
				// Another transaction would wait on the recipe lock. Remove the share in this one.
				$this->RemoveShare($recipeId, $userId, $userId);
				$this->shareRemoved = true;
				return $locked;
			}
		};
		$instances = new ReflectionProperty(BaseService::class, 'Instances');
		$original = $instances->getValue();
		$instances->setValue(null, [ConsumptionRecipeService::class => $revoking] + $original);
		try
		{
			self::$service->GetRefill($recipe, self::AS_OF, self::READER);
			self::fail('The reader received refill history after losing the share.');
		}
		catch (ConsumptionException $exception)
		{
			self::assertTrue($revoking->shareRemoved);
			self::assertSame([404, 'not_found', 'Consumption recipe does not exist'], [$exception->status, $exception->errorCode, $exception->getMessage()]);
		}
		finally
		{
			$instances->setValue(null, $original);
		}
	}

	/** A revoke started while a ListRefills read holds the recipe lock waits for it; both then complete, the read still lists the recipe and the share is gone. */
	public function testARevokeWaitsForAListRefillsThatHoldsTheRecipeLock(): void
	{
		[$recipe] = self::fixture();

		// Pause the reader on the settings table only. It has no recipe-row conflict, so under the fix it
		// takes the recipe lock FOR SHARE and then waits here, still holding it.
		self::$other->beginTransaction();
		self::$other->exec('LOCK TABLE consumption_refill_settings IN ACCESS EXCLUSIVE MODE');

		try
		{
			$reader = $this->start('ListRefills', [self::AS_OF, self::READER]);
			$this->awaitBlocked(1);
			$revoke = $this->start('RemoveShare', [$recipe, self::READER, self::OWNER]);
			// Two waiters: the reader on the settings table and the revoke on the recipe row the reader holds.
			$this->awaitBlocked(2);
			self::$other->commit();
		}
		catch (\Throwable $exception)
		{
			if (self::$other->inTransaction())
			{
				self::$other->rollBack();
			}
			throw $exception;
		}

		$read = $this->finish($reader);
		$revoked = $this->finish($revoke);

		self::assertTrue($read['ok'] && $revoked['ok'], json_encode([$read, $revoked]));
		self::assertContains($recipe, self::recipeIds($read['result'], 'refills'), 'the read that took the lock first completes with the recipe');
		self::assertSame(0, (int)self::$db->query("SELECT count(*) FROM consumption_recipe_shares WHERE recipe_id = $recipe AND user_id = " . self::READER)->fetchColumn(), 'and the revoke then completes');
	}
}
