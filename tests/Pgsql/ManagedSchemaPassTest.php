<?php

namespace Victual\Tests\Pgsql;

use PHPUnit\Framework\Attributes\DataProvider;
use Victual\Services\Database\Schema\ImageKey;
use Victual\Services\Database\Schema\ManagedObjectException;
use Victual\Services\Database\Schema\ManagedSchema;
use Victual\Services\Database\Schema\ManagedSchemaPass;
use Victual\Services\Database\Schema\ReleaseOptions;
use Victual\Services\Database\Schema\SchemaReleaseException;
use Victual\Services\Database\Schema\SchemaState;
use Victual\Tests\Support\ManagedSchemaTestCase;
use Victual\Tests\Support\Subprocess;

/**
 * What the pass over db/pgsql/schema/ does to a database (ADR-0060 decisions 2, 3, 6 and 9).
 */
class ManagedSchemaPassTest extends ManagedSchemaTestCase
{
	public function testPublisherLoginCannotActAsTheApplication(): void
	{
		$publisher = $this->Database->AsRole('mqtt_publisher');
		$this->assertSame($this->Database->Roles->Get('mqtt_publisher'), $publisher->query('SELECT session_user')->fetchColumn());

		foreach ([
			'SELECT price FROM public.stock',
			'SELECT * FROM public.outbox',
			'SELECT victual_auth.establish_api_key(1)',
			'DELETE FROM public.mqtt_product_entities WHERE false',
			'CREATE TABLE public.publisher_probe (id integer)',
			'SET ROLE ' . $this->Database->Roles->Quoted('app')
		] as $sql)
		{
			try
			{
				$publisher->exec($sql);
				$this->fail('publisher allowed to run ' . $sql);
			}
			catch (\PDOException $error)
			{
				$this->assertSame('42501', $error->getCode(), $sql);
			}
		}
	}

	public function testPublisherReadsOnlyThePublishedFactsAfterInstallAndRepair(): void
	{
		$this->Pdo->exec("INSERT INTO locations (id, name) VALUES (9640, 'Publisher shelf');
			INSERT INTO quantity_units (id, name) VALUES (9640, 'Bag');
			INSERT INTO products (id, name, location_id, qu_id_purchase, qu_id_stock, qu_id_consume, qu_id_price, due_type)
				VALUES (9640, 'Lentils', 9640, 9640, 9640, 9640, 9640, 2);
			INSERT INTO stock (product_id, location_id, stock_id, amount, best_before_date, price)
				VALUES (9640, 9640, 'publisher read', 3, '2160-02-01', 47.25);
			INSERT INTO mqtt_product_entities (product_id) VALUES (9640), (9641);
			INSERT INTO shopping_lists (id, name) VALUES (9640, 'Market');
			INSERT INTO shopping_list (product_id, shopping_list_id, amount, qu_id, note)
				VALUES (9640, 9640, 5, 9640, 'private shopping note');
			INSERT INTO tasks (id, name, due_date) VALUES (9640, 'Buy lentils', '2160-02-01')");

		$publisher = $this->Database->AsRole('mqtt_publisher');
		$this->assertSame($this->Database->Roles->Get('mqtt_publisher'), $publisher->query('SELECT session_user')->fetchColumn());
		$assertReads = function (\PDO $reader)
		{
			$reader->exec("SET TIME ZONE 'UTC'");
			// Read whole projections. An extra price or note would be observable to this login.
			$checks = [
				'mqtt_state_products WHERE product_id = 9640' => [
					'product_id' => 9640, 'product_name' => 'Lentils', 'amount' => 3, 'qu_stock_name' => 'Bag',
					'best_before_date' => '2160-02-01', 'opted_in' => true
				],
				'mqtt_state_shopping_list WHERE product_id = 9640' => [
					'shopping_list_id' => 9640, 'product_id' => 9640, 'product_name' => 'Lentils', 'amount' => 5, 'qu_name' => 'Bag'
				],
				"mqtt_state_earliest WHERE topic = 'next_task' AND entity_id = 9640" => [
					'topic' => 'next_task', 'entity_id' => 9640, 'entity_name' => 'Buy lentils', 'due_at' => '2160-02-01T23:59:59+00:00'
				],
				'mqtt_state_stock_dates WHERE product_id = 9640' => ['product_id' => 9640, 'best_before_date' => '2160-02-01', 'due_type' => 2],
				'mqtt_state_orphaned_flags WHERE product_id = 9641' => ['product_id' => 9641]
			];
			foreach ($checks as $query => $expected)
			{
				$json = $reader->query('SELECT row_to_json(fact) FROM (SELECT * FROM public.' . $query . ') AS fact')->fetchColumn();
				$this->assertIsString($json, $query);
				$row = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
				if (str_starts_with($query, 'mqtt_state_shopping_list ') || str_starts_with($query, 'mqtt_state_earliest '))
				{
					$this->assertGreaterThan(0, $row['position']);
					unset($row['position']);
				}
				$this->assertSame($expected, $row, $query);
			}
			$this->assertSame(1, $reader->query("SELECT due_soon FROM public.mqtt_state_due_counts('2160-02-01', '2160-02-01')")->fetchColumn());
			$this->assertTrue($reader->query("SELECT public.victual_local_to_instant(timestamp '2160-02-01 23:59:59', 'UTC', false)
				= timestamptz '2160-02-01 23:59:59+00'")->fetchColumn());
		};
		$assertReads($this->Database->AsRole('app'));
		$assertReads($publisher);

		$name = $this->Database->Roles->Quoted('mqtt_publisher');
		$this->Pdo->exec('DROP VIEW public.mqtt_state_orphaned_flags;
			DROP FUNCTION public.mqtt_state_due_counts(date,date);
			REVOKE SELECT ON public.mqtt_state_shopping_list FROM ' . $name . ';
			GRANT UPDATE ON public.mqtt_state_products TO ' . $name);
		$this->Pass();
		$assertReads($publisher);
		$this->assertFalse($publisher->query("SELECT has_table_privilege('public.mqtt_state_products', 'UPDATE')")->fetchColumn());
		$this->assertSame([], $this->Pass());
	}

	private function SeedOrphanCandidate(bool $withProduct): void
	{
		$this->Pdo->exec("INSERT INTO locations (id, name) VALUES (9350, 'Shelf');
			INSERT INTO quantity_units (id, name) VALUES (9350, 'Bag');
			INSERT INTO mqtt_product_entities (product_id) VALUES (9351)");
		if ($withProduct)
		{
			$this->InsertCandidateProduct($this->Pdo, 0);
		}
	}

	private function InsertCandidateProduct(\PDO $connection, int $active): void
	{
		$connection->prepare("INSERT INTO products (id, name, location_id, qu_id_purchase, qu_id_stock, qu_id_consume, qu_id_price, active)
			VALUES (9351, 'Peas', 9350, 9350, 9350, 9350, 9350, ?)")->execute([$active]);
	}

	public function testPublisherCleanupRechecksTheSnapshotAfterRepair(): void
	{
		$this->SeedOrphanCandidate(true);
		$this->Pdo->exec('INSERT INTO mqtt_product_entities (product_id) VALUES (9352)');
		$publisher = $this->Database->AsRole('mqtt_publisher');
		$stale = $publisher->query('SELECT product_id FROM public.mqtt_state_orphaned_flags')->fetchAll(\PDO::FETCH_COLUMN);
		$this->assertEqualsCanonicalizing([9351, 9352], $stale);
		$this->assertSame(1, $this->Database->AsRole('app')->exec('UPDATE products SET active = 1 WHERE id = 9351'));

		$this->Pdo->exec('DROP FUNCTION public.mqtt_cleanup_orphaned_flag(integer)');
		$this->Pass();
		$this->assertSame([], $this->Pass());
		$this->assertFalse($this->Database->AsRole('app')->query(
			"SELECT has_function_privilege('public.mqtt_cleanup_orphaned_flag(integer)', 'EXECUTE')"
		)->fetchColumn());
		$this->assertSame(0, $this->Scalar("SELECT count(*) FROM pg_proc p, aclexplode(coalesce(p.proacl, acldefault('f', p.proowner))) a
			WHERE p.oid = 'public.mqtt_cleanup_orphaned_flag(integer)'::regprocedure AND a.grantee = 0"));
		$before = $this->Scalar('SELECT changed_time FROM system_db_changed_time WHERE id = 1');
		$this->assertNotFalse($before);
		$publisher->exec("SET victual.trace = 'on'");
		$cleanup = $publisher->prepare('SELECT public.mqtt_cleanup_orphaned_flag(?)');
		foreach ($stale as $productId)
		{
			$cleanup->execute([$productId]);
		}
		$this->assertSame([9351], $this->Column('SELECT product_id FROM mqtt_product_entities'));
		$this->assertSame($before, $this->Scalar('SELECT changed_time FROM system_db_changed_time WHERE id = 1'));
	}

	public function testPublisherCleanupDefersMissingProductsWithAStaleSnapshot(): void
	{
		$this->SeedOrphanCandidate(false);
		$publisher = $this->Database->AsRole('mqtt_publisher');
		$publisher->exec('BEGIN ISOLATION LEVEL REPEATABLE READ');
		$this->assertSame(9351, $publisher->query('SELECT product_id FROM public.mqtt_state_orphaned_flags')->fetchColumn());
		$this->InsertCandidateProduct($this->Pdo, 1);
		$publisher->exec('SELECT public.mqtt_cleanup_orphaned_flag(9351); COMMIT');
		$this->assertSame([9351], $this->Column('SELECT product_id FROM mqtt_product_entities'));
	}

	public function testPublisherCleanupTraceRunsUnderTheCatalogOwner(): void
	{
		$child = $this->Database->StartSql('mqtt_publisher', "SET client_min_messages = log;
			SET victual.request_id = 'cleanup-test';
			SET victual.trace = 'off';
			SELECT public.mqtt_cleanup_orphaned_flag(9351);
			SET victual.trace = 'on';
			SELECT public.mqtt_cleanup_orphaned_flag(9352)");
		$result = Subprocess::Completed($child->finish(10));
		$this->assertSame(0, $result['exit'], $result['stderr']);
		preg_match_all('/victual_trace (\{.*\})$/m', $result['stderr'], $matches);
		$lines = array_map(fn (string $line) => json_decode($line, true, flags: JSON_THROW_ON_ERROR), $matches[1]);
		$this->assertSame(['enter', 'exit'], array_column($lines, 'event'));
		foreach ($lines as $line)
		{
			$this->assertSame('cleanup-test', $line['request_id']);
			$this->assertSame('mqtt_cleanup_orphaned_flag', $line['object']);
			$this->assertSame(['id' => 9352], $line['detail']);
		}
	}

	public static function cleanupRaces(): array
	{
		return [
			'reactivation holds the product' => ['reactivate', [9351]],
			'cleanup holds the product while waiting for the flag' => ['cleanup', []],
			'active product appears during flag wait' => ['insert', [9351]],
			'reactivation locks a newly inserted product' => ['late', [9351]],
			'new opt-in replaces the locked flag' => ['replace', [9351]]
		];
	}

	/** @param int[] $remaining */
	#[DataProvider('cleanupRaces')]
	public function testPublisherCleanupLocksProductBeforeFlag(string $race, array $remaining): void
	{
		$this->SeedOrphanCandidate($race !== 'insert' && $race !== 'late');
		$this->assertTrue($this->Scalar("SELECT to_regprocedure('public.mqtt_cleanup_orphaned_flag(integer)') IS NOT NULL"));
		$app = $this->Database->AsRole('app');
		$app->beginTransaction();
		$app->exec($race === 'reactivate' ? 'UPDATE products SET active = 1 WHERE id = 9351'
			: 'SELECT product_id FROM mqtt_product_entities WHERE product_id = 9351 FOR UPDATE');
		$child = $this->Database->StartSql('mqtt_publisher', 'SELECT public.mqtt_cleanup_orphaned_flag(9351)');
		try
		{
			$pid = (int)$child->readLine(10);
			$this->assertGreaterThan(0, $pid);
			$waiting = $app->prepare('SELECT pg_backend_pid() = ANY(pg_blocking_pids(?))');
			$deadline = microtime(true) + 10;
			do
			{
				$waiting->execute([$pid]);
				if ($waiting->fetchColumn())
				{
					break;
				}
				if (microtime(true) >= $deadline)
				{
					$this->fail('The publisher never waited for the locked row');
				}
				usleep(10000);
			} while (true);

			if ($race === 'cleanup')
			{
				// A normal reactivation takes NO KEY UPDATE, compatible with KEY SHARE.
				try
				{
					$this->Pdo->exec('SELECT id FROM products WHERE id = 9351 FOR NO KEY UPDATE NOWAIT');
					$this->fail('Cleanup must block reactivation before trying to lock the flag');
				}
				catch (\PDOException $error)
				{
					$this->assertSame('55P03', $error->getCode());
				}
			}
			elseif ($race === 'insert')
			{
				$this->InsertCandidateProduct($app, 1);
			}
			elseif ($race === 'late')
			{
				// No product existed when cleanup started waiting on the flag.
				$this->InsertCandidateProduct($this->Pdo, 0);
				$this->Pdo->beginTransaction();
				$this->Pdo->exec('UPDATE products SET active = 1 WHERE id = 9351');
			}
			elseif ($race === 'replace')
			{
				$app->exec('DELETE FROM mqtt_product_entities WHERE product_id = 9351;
					INSERT INTO mqtt_product_entities (product_id) VALUES (9351)');
			}
			$app->commit();
			$result = Subprocess::Completed($child->finish(10));
			$this->assertSame(0, $result['exit'], $result['stderr']);
			if ($race === 'late')
			{
				$this->Pdo->commit();
			}
			$this->assertSame($remaining, $this->Column('SELECT product_id FROM mqtt_product_entities'));
		}
		finally
		{
			if ($app->inTransaction())
			{
				$app->rollBack();
			}
			if ($this->Pdo->inTransaction())
			{
				$this->Pdo->rollBack();
			}
			$child->abort();
		}
	}

	private const DEFINER = <<<'SQL'
		-- @owner: {{role:stock_owner}}
		CREATE OR REPLACE FUNCTION probe_secret(wanted integer) RETURNS integer
		LANGUAGE sql STABLE SECURITY DEFINER
		SET search_path = pg_catalog, pg_temp
		AS $$ SELECT wanted + 1 $$;

		GRANT EXECUTE ON FUNCTION probe_secret(integer) TO {{role:app}};
		SQL;

	/** A pass with nothing to do applies nothing and takes no lock that a reader would wait for. */
	public function testAnUnchangedTreeAppliesNothing(): void
	{
		$this->assertSame([], $this->Pass());
		$this->assertSame([], $this->Reports());

		$this->Pdo->beginTransaction();
		(new ManagedSchemaPass($this->Pdo, new ManagedSchema($this->Tree), $this->Database->Roles, new ImageKey('99.0.0'), fn () => null))->Run();
		$locked = $this->Column("SELECT c.relname FROM pg_locks l JOIN pg_class c ON c.oid = l.relation WHERE l.pid = pg_backend_pid() AND l.mode <> 'AccessShareLock' AND c.relnamespace = 'public'::regnamespace");
		$this->Pdo->rollBack();
		$this->assertSame([], $locked);
	}

	/** An edited file replaces its object and no other, and the application keeps its access. */
	public function testAChangedFunctionIsReplacedAlone(): void
	{
		$this->Write('functions/hierarchy_depth_limit.sql', str_replace('SELECT 6', 'SELECT 7', $this->Read('functions/hierarchy_depth_limit.sql')));

		$this->assertSame(['function:hierarchy_depth_limit'], $this->Pass());
		$this->assertSame(7, $this->Scalar('SELECT hierarchy_depth_limit()'));
		$this->assertTrue($this->MayExecute('app', 'hierarchy_depth_limit()'));
		$this->assertFalse($this->MayExecute('public', 'hierarchy_depth_limit()'));
		$this->assertSame([], $this->Reports(), 'a release is not an outside change');
	}

	/** CREATE OR REPLACE VIEW refuses a new leading column; the view and everything on top of it come back. */
	public function testAViewWithOtherColumnsIsRecreatedWithItsDependents(): void
	{
		$this->Write('functions/probe_one.sql', 'CREATE OR REPLACE FUNCTION probe_one() RETURNS integer LANGUAGE sql AS $$ SELECT 1 $$;');
		$this->Write('views/probe_base.sql', "-- @depends: probe_one\nCREATE OR REPLACE VIEW probe_base AS SELECT id, probe_one() AS one FROM products;");
		$this->Write('views/probe_top.sql', "-- @depends: probe_base\nCREATE OR REPLACE VIEW probe_top AS SELECT id FROM probe_base;");
		$this->Write('functions/probe_instead.sql', 'CREATE OR REPLACE FUNCTION probe_instead() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN RETURN NULL; END $$;');
		$this->Write('triggers/probe_top/probe_top_ins.sql', 'CREATE OR REPLACE TRIGGER probe_top_ins INSTEAD OF INSERT ON probe_top FOR EACH ROW EXECUTE FUNCTION probe_instead();');
		$this->assertCount(5, $this->Pass());

		$this->Write('views/probe_base.sql', "-- @depends: probe_one\nCREATE OR REPLACE VIEW probe_base AS SELECT 'new' AS first, id, probe_one() AS one FROM products;");
		$this->assertSame(['view:probe_base', 'view:probe_top', 'trigger:probe_top/probe_top_ins'], $this->Pass());
		$this->assertSame(['first', 'id', 'one'], $this->Column("SELECT attname FROM pg_attribute WHERE attrelid = 'probe_base'::regclass AND attnum > 0 ORDER BY attnum"));
		$this->assertTrue($this->Scalar('SELECT has_table_privilege(' . $this->Pdo->quote($this->Database->Roles->Get('app')) . ", 'probe_top', 'SELECT')"));

		// A function's result type cannot be replaced either, and two views hang on this one.
		$this->Write('functions/probe_one.sql', "CREATE OR REPLACE FUNCTION probe_one() RETURNS text LANGUAGE sql AS \$\$ SELECT 'one' \$\$;");
		$this->assertSame(['function:probe_one', 'view:probe_base', 'view:probe_top', 'trigger:probe_top/probe_top_ins'], $this->Pass());
		$this->assertTrue($this->MayExecute('app', 'probe_one()'));
		$this->assertFalse($this->MayExecute('public', 'probe_one()'));
	}

	/** New argument types replace the old function rather than standing next to it. */
	public function testAChangedSignatureLeavesOneFunction(): void
	{
		$this->Write('functions/probe_double.sql', 'CREATE OR REPLACE FUNCTION probe_double(value integer) RETURNS integer LANGUAGE sql AS $$ SELECT value * 2 $$;');
		$this->Pass();
		$this->Write('functions/probe_double.sql', 'CREATE OR REPLACE FUNCTION probe_double(value numeric) RETURNS numeric LANGUAGE sql AS $$ SELECT value * 2 $$;');
		$this->Pass();

		$this->assertSame(['numeric'], $this->Column("SELECT format_type(proargtypes[0], NULL) FROM pg_proc WHERE proname = 'probe_double'"));
	}

	/**
	 * ADR-0059 decision 3c: a SECURITY DEFINER function belongs to its owner role, is closed to
	 * everyone its file does not name, and leaves its owner without CREATE on the schema - when
	 * created, when replaced, and when dropped and created again.
	 */
	public function testASecurityDefinerFunctionKeepsItsOwnerAndGrants(): void
	{
		$versions = [
			'created' => self::DEFINER,
			'replaced' => str_replace('wanted + 1', 'wanted + 2', self::DEFINER),
			'dropped and created' => str_replace(['RETURNS integer', 'wanted + 1'], ['RETURNS bigint', 'wanted + 3'], self::DEFINER)
		];
		$expected = ['created' => 2, 'replaced' => 3, 'dropped and created' => 4];

		foreach ($versions as $how => $file)
		{
			$this->Write('functions/probe_secret.sql', $file);
			$this->assertSame(['function:probe_secret'], $this->Pass(), $how);

			$this->assertSame($this->Database->Roles->Get('stock_owner'), $this->Scalar("SELECT pg_get_userbyid(proowner) FROM pg_proc WHERE proname = 'probe_secret'"), $how);
			$this->assertTrue($this->MayExecute('app', 'probe_secret(integer)'), $how);
			$this->assertFalse($this->MayExecute('public', 'probe_secret(integer)'), $how);
			$this->assertFalse($this->MayExecute('labels_owner', 'probe_secret(integer)'), $how);
			$this->assertFalse($this->Scalar('SELECT has_schema_privilege(' . $this->Pdo->quote($this->Database->Roles->Get('stock_owner')) . ", 'public', 'CREATE')"), $how);
			$this->assertSame($expected[$how], (int)$this->Database->AsRole('app')->query('SELECT probe_secret(1)')->fetchColumn(), $how);
		}

		// Without the file's own GRANT nobody but the owner may call it.
		$this->Write('functions/probe_secret.sql', strstr(self::DEFINER, 'GRANT', true));
		$this->Pass();
		$this->assertFalse($this->MayExecute('app', 'probe_secret(integer)'));
		$this->assertSame(0, $this->Scalar("SELECT count(*) FROM pg_proc WHERE prosecdef AND proowner = current_user::regrole"));
	}

	/** The header and the function have to agree, or a definer would belong to the migrating role. */
	public function testASecurityDefinerFunctionWithoutAnOwnerIsRefused(): void
	{
		$this->Write('functions/probe_secret.sql', str_replace('-- @owner: {{role:stock_owner}}', '', self::DEFINER));

		try
		{
			$this->Pass();
			$this->fail('the function was accepted');
		}
		catch (SchemaReleaseException $ex)
		{
			$this->assertStringContainsString('has no "-- @owner:" header', $ex->getMessage());
		}

		$this->assertSame(0, $this->Scalar("SELECT count(*) FROM pg_proc WHERE proname = 'probe_secret'"));
	}

	/** Every kind of outside change is put back and recorded; a change of access is a security event. */
	public function testOutsideChangesArePutBackAndRecorded(): void
	{
		$this->Write('functions/probe_secret.sql', self::DEFINER);
		$this->Pass();
		$before = $this->Column("SELECT kind || ':' || name || ' ' || catalog_sha256 FROM schema_objects ORDER BY 1");

		$admin = $this->Database->AsAdmin();
		$admin->exec("CREATE OR REPLACE VIEW tasks_current AS SELECT * FROM tasks WHERE false");
		$admin->exec('ALTER TABLE products DISABLE TRIGGER products_upd');
		$admin->exec('DROP TRIGGER check_location_parent ON locations');
		$admin->exec('GRANT EXECUTE ON FUNCTION probe_secret(integer) TO PUBLIC');
		$admin->exec('ALTER VIEW stock_current OWNER TO ' . $admin->query('SELECT current_user')->fetchColumn());
		$admin->exec('CREATE FUNCTION hierarchy_depth_limit(integer) RETURNS integer LANGUAGE sql AS $$ SELECT $1 $$');
		$admin->exec('ALTER FUNCTION label_current_import_epoch() SECURITY DEFINER');
		$this->Pass();

		$this->assertSame($before, $this->Column("SELECT kind || ':' || name || ' ' || catalog_sha256 FROM schema_objects ORDER BY 1"));
		$this->assertSame([], $this->Pass(), 'the second pass finds nothing left to put back');
		$this->assertFalse($this->MayExecute('public', 'probe_secret(integer)'));

		$drift = $this->Pdo->query("SELECT kind || ':' || name, security FROM schema_drift")->fetchAll(\PDO::FETCH_KEY_PAIR);
		ksort($drift);
		$this->assertSame([
			'function:hierarchy_depth_limit' => false,
			'function:label_current_import_epoch' => true,
			'function:probe_secret' => true,
			'trigger:locations/check_location_parent' => false,
			'trigger:products/products_upd' => false,
			'view:stock_current' => true,
			'view:tasks_current' => false
		], $drift);
		$this->AssertReported('function:probe_secret - its owner or privileges changed', true);
		$this->assertCount(3, $this->Reports(true));
	}

	/** Stored state is rebuilt when a view it is computed from changes, and only then. */
	public function testAReconcilerRunsWhenItsViewsChange(): void
	{
		$this->Pdo->exec("INSERT INTO cache__products_average_price (product_id, price) VALUES (4711, 1)");
		$this->Write('views/tasks_current.sql', "-- a comment\n" . $this->Read('views/tasks_current.sql'));
		$this->assertSame(['view:tasks_current'], $this->Pass());
		$this->assertSame(1, $this->Scalar('SELECT count(*) FROM cache__products_average_price'));

		$this->Write('views/stock_edited_entries.sql', "-- a comment\n" . $this->Read('views/stock_edited_entries.sql'));
		$this->assertSame(['view:stock_edited_entries', 'reconciler:price_caches'], $this->Pass());
		$this->assertSame(0, $this->Scalar('SELECT count(*) FROM cache__products_average_price'));
	}

	/** The release drops views before ALTER COLUMN, but a trigger still needs products.name. */
	public function testATypeChangeBlockedByProductTriggersRollsBackTheViewDrops(): void
	{
		$view = "SELECT 'products_view'::regclass::oid::text";
		$before = $this->Scalar($view);
		$this->Migration($this->Last + 1, "-- @alters products\nALTER TABLE products ALTER COLUMN name TYPE TEXT COLLATE \"C\";");
		try
		{
			$this->Release();
			$this->fail('The product triggers still depend on the column');
		}
		catch (\PDOException $ex)
		{
			$this->assertSame('0A000', $ex->errorInfo[0]);
		}
		$this->assertSame($before, $this->Scalar($view));
		$this->assertSame($this->Last, $this->Scalar('SELECT max(migration) FROM migrations'));
		$this->assertSame([], $this->Pass());
	}

	/** ADR-0072 requires a runner that understands both forms until both product paths are ordinary again. */
	public function testProductTriggersSurvivePinRecoveryDriftAndDowngrade(): void
	{
		$directory = 'triggers/products/';
		$defaults = 'products_default_qu_conversions_ins';
		$cache = 'products_ins';
		$deferred = ['products_default_qu_conversions_deferred', 'products_ins_deferred'];
		$constraints = "SELECT tgname FROM pg_trigger WHERE tgrelid = 'products'::regclass AND NOT tgisinternal AND tgconstraint <> 0 ORDER BY tgname";
		$this->assertSame($deferred, $this->Column($constraints));
		$this->Pass('99.0.2');

		// A local firing mode on the cache pair must survive replacement of its function.
		foreach ([$cache, $deferred[1]] as $trigger)
		{
			$this->Pdo->exec("ALTER TABLE products ENABLE ALWAYS TRIGGER $trigger");
		}
		$catalog = SchemaState::Catalog($this->Pdo);
		foreach ([$cache, $deferred[1]] as $trigger)
		{
			$this->Pdo->prepare("INSERT INTO schema_pins (kind, name, catalog_sha256, server_major, reason) VALUES ('trigger', ?, ?, ?, 'fixture')")
				->execute(["products/$trigger", $catalog["trigger:products/$trigger"][0]['catalog_sha256'], SchemaState::ServerMajor($this->Pdo)]);
		}
		$this->Database->AsAdmin()->exec('ALTER FUNCTION trg_products_ins() OWNER TO CURRENT_USER');
		$this->Pdo->exec("DROP TRIGGER $deferred[0] ON products");
		$this->Pass('99.0.2');
		$this->assertSame($deferred, $this->Column($constraints));
		$this->assertSame(2, $this->Scalar("SELECT count(*) FROM pg_trigger WHERE tgrelid = 'products'::regclass AND tgfoid = 'trg_products_ins()'::regprocedure AND tgenabled = 'A'"));
		$this->assertCount(2, SchemaState::Pins($this->Pdo));

		// Revert both files and explicitly retire both constraints in one release.
		foreach ([$defaults, $cache] as $trigger)
		{
			$this->Write($directory . $trigger . '.sql', "CREATE OR REPLACE TRIGGER $trigger AFTER INSERT ON products FOR EACH ROW EXECUTE FUNCTION trg_{$trigger}();");
		}
		foreach ($deferred as $trigger)
		{
			$this->Remove($directory . $trigger . '.sql', "trigger:products/$trigger 99.0.1");
		}
		$this->Release(new ReleaseOptions(AllowObjectDowngrade: true), new ImageKey('99.0.1'));
		$this->assertSame([], $this->Column($constraints));
		$this->assertSame([], SchemaState::Pins($this->Pdo));
		$this->assertSame([$defaults, $cache], $this->Column(<<<'SQL'
			SELECT tgname FROM pg_trigger WHERE tgrelid = 'products'::regclass
				AND tgfoid IN ('trg_products_default_qu_conversions_ins()'::regprocedure, 'trg_products_ins()'::regprocedure)
				AND tgtype = 5 AND tgenabled = 'O' AND tgqual IS NULL ORDER BY tgname
			SQL));
	}

	/** A removal needs a line in removed.list; a file that is merely gone stops the release. */
	public function testAnObjectIsDroppedOnlyWithATombstone(): void
	{
		$views = 'SELECT viewname FROM pg_views WHERE schemaname = current_schema() ORDER BY viewname';
		$originalViews = $this->Column($views);
		$record = "SELECT count(*) FROM schema_objects WHERE kind = 'view' AND name = 'probe_removal'";
		$this->Write('views/probe_removal.sql', 'CREATE OR REPLACE VIEW probe_removal AS SELECT 1 AS marker;');
		$this->assertSame(['view:probe_removal'], $this->Pass());
		$this->assertSame(1, $this->Scalar($record));
		$this->Remove('views/probe_removal.sql');

		try
		{
			$this->Pass();
			$this->fail('the missing file went unnoticed');
		}
		catch (SchemaReleaseException $ex)
		{
			$this->assertStringContainsString('view:probe_removal was applied by an earlier release and has neither a file nor a line', $ex->getMessage());
		}

		$this->assertSame(1, $this->Scalar('SELECT marker FROM probe_removal'));
		$this->assertSame(1, $this->Scalar($record));
		file_put_contents($this->Tree . '/removed.list', "view:probe_removal 99.0.0\n", FILE_APPEND);
		$this->Pass();
		$this->assertSame($originalViews, $this->Column($views));
		$this->assertSame(0, $this->Scalar($record));
		$this->AssertReported('removed: view:probe_removal');
	}

	/** A trigger, its function and a view go in one release, whatever order the list names them in. */
	public function testAFunctionAndWhatUsesItGoTogether(): void
	{
		$this->Write('functions/probe_noop.sql', 'CREATE OR REPLACE FUNCTION probe_noop() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN RETURN NEW; END $$;');
		$this->Write('triggers/tasks/probe_noop_ins.sql', 'CREATE OR REPLACE TRIGGER probe_noop_ins BEFORE INSERT ON tasks FOR EACH ROW EXECUTE FUNCTION probe_noop();');
		$this->Pass();
		$this->Remove('functions/probe_noop.sql', 'function:probe_noop 99.0.0');
		$this->Remove('triggers/tasks/probe_noop_ins.sql', 'trigger:tasks/probe_noop_ins 99.0.0');
		$this->Pass();

		$this->assertSame(0, $this->Scalar("SELECT count(*) FROM pg_proc WHERE proname = 'probe_noop'"));
	}

	/** The application's schema holds nothing without a file, and the refusal says what and what to do. */
	public function testAnObjectWithoutAFileIsRefused(): void
	{
		$this->Database->AsAdmin()->exec('CREATE VIEW my_report AS SELECT 1 AS one');

		$this->expectException(SchemaReleaseException::class);
		$this->expectExceptionMessage('The database holds objects that no file under db/pgsql/schema/ defines: view:my_report');
		$this->Pass();
	}

	/** Another schema's view on top of a managed one is never dropped, and is named. */
	public function testAForeignDependentIsNeverDropped(): void
	{
		$admin = $this->Database->AsAdmin();
		$admin->exec('CREATE SCHEMA reports');
		$admin->exec('CREATE VIEW reports.tasks AS SELECT id FROM tasks_current');
		$this->Write('views/tasks_current.sql', preg_replace('/\bSELECT\b/', "SELECT 'x' AS probe_first,", $this->Read('views/tasks_current.sql'), 1));

		try
		{
			$this->Pass();
			$this->fail('the view was replaced');
		}
		catch (SchemaReleaseException $ex)
		{
			$this->assertStringContainsString('Victual does not manage view:reports.tasks', $ex->getMessage());
		}

		$this->assertSame(1, $admin->query("SELECT count(*) FROM pg_views WHERE schemaname = 'reports'")->fetchColumn());
	}

	/** A function in a table's definition is a table change, and the message says so. */
	public function testAFunctionATableUsesIsNotDropped(): void
	{
		$this->Write('functions/label_current_import_epoch.sql', str_replace('RETURNS BIGINT', 'RETURNS INTEGER', $this->Read('functions/label_current_import_epoch.sql')));

		$this->expectException(SchemaReleaseException::class);
		$this->expectExceptionMessage('A numbered migration has to change a function that a table definition uses');
		$this->Pass();
	}

	/** A failing file is named, and nothing of the pass stays behind. */
	public function testAFailingFileIsNamedAndRollsTheWholePassBack(): void
	{
		$this->Write('functions/hierarchy_depth_limit.sql', str_replace('SELECT 6', 'SELECT 7', $this->Read('functions/hierarchy_depth_limit.sql')));
		$this->Write('views/probe_broken.sql', 'CREATE OR REPLACE VIEW probe_broken AS SELECT no_such_column FROM products;');

		try
		{
			$this->Pass();
			$this->fail('the broken view was accepted');
		}
		catch (ManagedObjectException $ex)
		{
			$this->assertStringContainsString('views/probe_broken.sql', $ex->getMessage());
			$this->assertSame('42703', $ex->SqlState);
		}

		$this->assertSame(6, $this->Scalar('SELECT hierarchy_depth_limit()'));
	}
}
