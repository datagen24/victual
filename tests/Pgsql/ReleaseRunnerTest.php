<?php

namespace Victual\Tests\Pgsql;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Victual\Services\Database\Schema\ImageKey;
use Victual\Services\Database\Schema\ReleaseOptions;
use Victual\Services\Database\Schema\RoleBinding;
use Victual\Services\Database\Schema\RoleNames;
use Victual\Services\Database\Schema\SchemaReleaseException;
use Victual\Services\Database\Schema\SchemaState;
use Victual\Tests\Support\ManagedSchemaTestCase;

/**
 * How a release commits, which build may replace whose objects, and what an operator can ask for
 * (ADR-0060 decisions 3 to 7, ADR-0063 decision 7).
 */
class ReleaseRunnerTest extends ManagedSchemaTestCase
{
	/** Views on a table a migration declares make way for it and come back; others are not touched. */
	public function testAMigrationChangesAColumnThatViewsRead(): void
	{
		$this->Migration($this->Last + 1, "-- @alters tasks\nALTER TABLE tasks ALTER COLUMN name TYPE TEXT COLLATE \"C\";");
		$untouched = $this->Scalar("SELECT 'stock_current'::regclass::oid::text");
		$tasks = $this->Scalar("SELECT 'tasks_current'::regclass::oid::text");

		$this->assertTrue($this->Release());
		$this->assertSame($this->Last + 1, $this->Scalar('SELECT max(migration) FROM migrations'));
		$this->assertSame($untouched, $this->Scalar("SELECT 'stock_current'::regclass::oid::text"));
		$this->assertNotSame($tasks, $this->Scalar("SELECT 'tasks_current'::regclass::oid::text"));
		$this->AssertReported('mode: one transaction - the estimate is within the limit; 1 numbered migration(s)');
		$this->assertSame(0, $this->Scalar('SELECT count(*) FROM schema_drift'));
		$this->assertFalse($this->Release(), 'the second run applies no migration');
	}

	/** One transaction: a failure in the last step leaves the database at the previous release. */
	public function testAFailureUndoesTheWholeRelease(): void
	{
		$this->Migration($this->Last + 1, "-- @alters tasks\nALTER TABLE tasks ADD COLUMN probe INTEGER;");
		$this->Write('functions/hierarchy_depth_limit.sql', str_replace('SELECT 6', 'SELECT 7', $this->Read('functions/hierarchy_depth_limit.sql')));

		try
		{
			$this->Release(null, null, fn () => throw new \RuntimeException('the last step failed'));
			$this->fail('the release succeeded');
		}
		catch (\RuntimeException $ex)
		{
			$this->assertSame('the last step failed', $ex->getMessage());
		}

		$this->assertSame($this->Last, $this->Scalar('SELECT max(migration) FROM migrations'));
		$this->assertSame(6, $this->Scalar('SELECT hierarchy_depth_limit()'));
		$this->assertSame(0, $this->Scalar("SELECT count(*) FROM pg_attribute WHERE attrelid = 'tasks'::regclass AND attname = 'probe'"));
		$this->assertSame(0, $this->Scalar('SELECT count(*) FROM schema_release'));
	}

	/**
	 * A batch is one migration and the files, and takes in the next migration when a file needs it.
	 * An interruption leaves the earlier batches and the release's row, and the next run resumes.
	 */
	public function testABatchedReleaseResumesAfterItsLastCommittedBatch(): void
	{
		$this->Migration($this->Last + 1, "-- @alters tasks\nALTER TABLE tasks ADD COLUMN probe_a INTEGER;");
		$this->Migration($this->Last + 2, "-- @alters tasks\nALTER TABLE tasks ADD COLUMN probe_b INTEGER;");
		$this->Migration($this->Last + 3, "-- @alters none\nSELECT 1;");
		$this->Write('views/probe_both.sql', 'CREATE OR REPLACE VIEW probe_both AS SELECT probe_a, probe_b FROM tasks;');

		try
		{
			$this->Release(new ReleaseOptions(Batched: true), null, fn () => throw new \RuntimeException('interrupted'));
			$this->fail('the release was not interrupted');
		}
		catch (\RuntimeException $ex)
		{
			$this->assertSame('interrupted', $ex->getMessage());
		}

		$this->AssertReported('batch committed: migration ' . ($this->Last + 1) . ', ' . ($this->Last + 2) . ' and the managed objects');
		$this->AssertReported('batch committed: migration ' . ($this->Last + 3) . ' and the managed objects');
		$this->assertSame($this->Last + 3, $this->Scalar('SELECT max(migration) FROM migrations'));
		$this->assertSame('99.0.0', $this->Scalar('SELECT version FROM schema_release'));
		$this->assertSame('99.0.0', SchemaState::ForRequest($this->Database->AsRole('app'), false)['release'], 'the application sees the release in progress');

		$this->Reported = [];
		$this->Release();
		$this->AssertReported('was interrupted and resumes from its last batch');
		$this->assertSame(0, $this->Scalar('SELECT count(*) FROM schema_release'));
	}

	/**
	 * In a batched release a file waits for the migration that makes what it uses.
	 *
	 * @return array<string, array{0: string, 1: string, 2: string}>
	 */
	public static function WhatAFileCanWaitFor(): array
	{
		$returns = fn (string $type) => "CREATE OR REPLACE FUNCTION probe_waits() RETURNS $type LANGUAGE plpgsql AS 'BEGIN RETURN NULL; END';";

		return [
			'a table' => ['CREATE TABLE probe_later (id INTEGER);', 'views/probe_waits.sql', 'CREATE OR REPLACE VIEW probe_waits AS SELECT id FROM probe_later;'],
			'a table as a type' => ['CREATE TABLE probe_later (id INTEGER);', 'functions/probe_waits.sql', $returns('probe_later')],
			'a type in another schema' => ["CREATE TABLE victual_auth.probe_later (id INTEGER);", 'functions/probe_waits.sql', $returns('victual_auth.probe_later')]
		];
	}

	#[DataProvider('WhatAFileCanWaitFor')]
	public function testABatchWaitsForWhatALaterMigrationMakes(string $later, string $path, string $file): void
	{
		$this->Migration($this->Last + 1, "-- @alters none\nSELECT 1;");
		$this->Migration($this->Last + 2, "-- @alters *\n" . $later);
		$this->Write($path, $file);

		$this->Release(new ReleaseOptions(Batched: true));

		$this->AssertReported('batch committed: migration ' . ($this->Last + 1) . ', ' . ($this->Last + 2) . ' and the managed objects');
	}

	/** A release that does not fit the server's lock table is batched without being asked. */
	public function testTheLockBudgetChoosesTheMode(): void
	{
		$tables = '';

		for ($i = 0; $i < 500; $i++)
		{
			$tables .= "CREATE TABLE probe_$i (id INTEGER PRIMARY KEY);\n";
		}

		$this->Migration($this->Last + 1, "-- @alters *\n" . $tables . implode("\n", array_map(fn ($i) => "DROP TABLE probe_$i;", range(0, 499))));
		$this->Release();
		$this->AssertReported('mode: guarded batches - the estimate is over the limit');
		$this->assertSame(0, $this->Scalar('SELECT count(*) FROM schema_release'));
	}

	public function testAMigrationWithoutAHeaderIsRefused(): void
	{
		$this->Migration($this->Last + 1, 'ALTER TABLE tasks ADD COLUMN probe INTEGER;');

		$this->expectException(SchemaReleaseException::class);
		$this->expectExceptionMessage('Migration ' . ($this->Last + 1) . ' has no "@alters" header');
		$this->Release();
	}

	/** A database that a newer image migrated is left alone, every-run steps included. */
	public function testAnUnknownMigrationStopsTheRunWithoutAnError(): void
	{
		$this->Pdo->exec('INSERT INTO migrations (migration) VALUES (400)');
		$this->Write('functions/hierarchy_depth_limit.sql', str_replace('SELECT 6', 'SELECT 7', $this->Read('functions/hierarchy_depth_limit.sql')));

		$this->assertNull($this->Release(null, null, fn () => $this->fail('an every-run step ran')));
		$this->assertSame(6, $this->Scalar('SELECT hierarchy_depth_limit()'));
		$this->AssertReported('the database records migration 400, which this build does not have');
	}

	/** @return array<string, array{0: ImageKey, 1: ImageKey, 2: string|null}> earlier build, later run, expected refusal */
	public static function Builds(): array
	{
		return [
			'a later version' => [new ImageKey('99.0.0'), new ImageKey('99.0.1'), null],
			'a hotfix' => [new ImageKey('99.0.0-MVP'), new ImageKey('99.0.0-hotfix1'), null],
			'the same version, committed later' => [new ImageKey('99.0.0', 'a', 100), new ImageKey('99.0.0', 'b', 200), null],
			'an earlier version' => [new ImageKey('99.0.10'), new ImageKey('99.0.9', 'b', 900), 'this build is older'],
			'the same version, committed earlier' => [new ImageKey('99.0.0', 'a', 200), new ImageKey('99.0.0', 'b', 100), 'this build is older'],
			'the same key' => [new ImageKey('99.0.0', 'a', 100), new ImageKey('99.0.0', 'b', 100), 'both builds have the same version and commit time and different files'],
			'no commit time' => [new ImageKey('99.0.0', 'a', 100), new ImageKey('99.0.0'), 'at least one of the two builds has no commit time'],
			'a version without an order' => [new ImageKey('99.0.0'), new ImageKey('nightly'), 'version "nightly" cannot be ordered']
		];
	}

	/** An older build puts its own files in place only when told to (decision 7). */
	#[DataProvider('Builds')]
	public function testOnlyALaterBuildReplacesTheObjects(ImageKey $first, ImageKey $second, ?string $refusal): void
	{
		$file = $this->Read('functions/hierarchy_depth_limit.sql');
		$this->Write('functions/hierarchy_depth_limit.sql', str_replace('SELECT 6', 'SELECT 7', $file));
		$this->Release(null, $first);
		$this->Write('functions/hierarchy_depth_limit.sql', str_replace('SELECT 6', 'SELECT 8', $file));
		$result = $this->Release(null, $second);

		if ($refusal === null)
		{
			$this->assertFalse($result);
			$this->assertSame(8, $this->Scalar('SELECT hierarchy_depth_limit()'));

			return;
		}

		$this->assertNull($result);
		$this->assertSame(7, $this->Scalar('SELECT hierarchy_depth_limit()'));
		$this->AssertReported($refusal);
		$this->AssertReported('--allow-object-downgrade');

		$this->assertFalse($this->Release(new ReleaseOptions(AllowObjectDowngrade: true), $second));
		$this->assertSame(8, $this->Scalar('SELECT hierarchy_depth_limit()'));
	}

	/** An older build with the same files has nothing to replace, and the later key is kept. */
	public function testAnOlderBuildWithTheSameFilesRuns(): void
	{
		$this->Release(null, new ImageKey('99.0.1'));
		$this->assertFalse($this->Release(null, new ImageKey('99.0.0')));
		$this->assertSame('99.0.1', $this->Scalar('SELECT version FROM schema_image'));
	}

	/** Statements that cannot run in a transaction run once, after the release has committed. */
	public function testPostCommitStepsRunOnce(): void
	{
		$this->Migration($this->Last + 1, "-- @alters none\nSELECT 1;");
		file_put_contents($this->Migrations . '/post-commit/0' . ($this->Last + 1) . '.sql', 'CREATE INDEX CONCURRENTLY IF NOT EXISTS probe_ix ON tasks (name);');
		$this->Release();
		$this->Release();

		$this->assertSame(1, $this->Scalar("SELECT count(*) FROM pg_indexes WHERE indexname = 'probe_ix'"));
		$this->assertSame([$this->Last + 1], $this->Column('SELECT step FROM schema_post_commit_steps'));
		$this->assertCount(1, array_filter($this->Reports(), fn ($line) => $line === 'post-commit step ' . ($this->Last + 1) . ' finished'));
	}

	/** A pin holds a fix through runs, and through a migration that needs the view out of the way, until its file changes. */
	public function testAPinHoldsUntilTheFileChanges(): void
	{
		$this->Database->AsAdmin()->exec('CREATE OR REPLACE VIEW tasks_current AS SELECT * FROM tasks WHERE false');
		[$exit, $output] = $this->Database->Migrate('--pin', 'view:tasks_current', '--reason', 'wrong due dates');
		$this->assertSame(0, $exit, $output);
		$this->Pdo->exec("INSERT INTO tasks (name) VALUES ('probe')");

		$this->Release();
		$this->assertSame(0, $this->Scalar('SELECT count(*) FROM tasks_current'));
		$this->AssertReported('pinned, left as it is: view:tasks_current (wrong due dates)');

		$this->Migration($this->Last + 1, "-- @alters tasks\nALTER TABLE tasks ALTER COLUMN name TYPE TEXT COLLATE \"C\";");
		$this->Release();
		$this->assertSame(0, $this->Scalar('SELECT count(*) FROM tasks_current'));
		$this->AssertReported('pinned, put back as it was: view:tasks_current');
		$this->assertStringContainsString('view:tasks_current - wrong due dates', $this->Database->Migrate('--status')[1]);

		$this->Write('views/tasks_current.sql', "-- the fix\n" . $this->Read('views/tasks_current.sql'));
		$this->Release(null, new ImageKey('99.0.1'));
		$this->assertSame(1, $this->Scalar('SELECT count(*) FROM tasks_current'));
		$this->assertSame(0, $this->Scalar('SELECT count(*) FROM schema_pins'));
		$this->AssertReported('pin cleared: view:tasks_current - this release changed its file');
	}

	public static function PinnedPublisherViews(): array
	{
		return [
			'managed price-free projection' => [false, false],
			'managed projection recorded on an earlier PostgreSQL major' => [false, true],
			'operator projection with price access revoked' => [true, false]
		];
	}

	#[DataProvider('PinnedPublisherViews')]
	public function testAPinnedPublisherViewKeepsItsReadBoundaryAfterAMigration(bool $private, bool $earlierMajor): void
	{
		$publisher = $this->Database->AsRole('mqtt_publisher');
		if ($earlierMajor)
		{
			$this->Pdo->exec("UPDATE schema_objects SET server_major = server_major - 1 WHERE kind = 'view' AND name = 'mqtt_state_products'");
		}
		if ($private)
		{
			$this->AddPriceToPublisherView();
			$this->Pdo->exec('REVOKE SELECT ON public.mqtt_state_products FROM ' . $this->Database->Roles->Quoted('mqtt_publisher'));
		}
		[$exit, $output] = $this->Database->Migrate('--pin', 'view:mqtt_state_products', '--reason', 'preserve publication access');
		$this->assertSame(0, $exit, $output);

		$this->Migration($this->Last + 1, "-- @alters mqtt_product_entities\nALTER TABLE mqtt_product_entities ADD COLUMN probe integer;");
		$this->assertTrue($this->Release());
		$this->AssertReported('pinned, put back as it was: view:mqtt_state_products (preserve publication access)');
		$this->assertSame(1, $this->Scalar("SELECT count(*) FROM schema_pins WHERE kind = 'view' AND name = 'mqtt_state_products'"));

		if ($private)
		{
			$this->assertSame([], $this->Pdo->query('SELECT price FROM public.mqtt_state_products LIMIT 0')->fetchAll());
			$this->expectException(\PDOException::class);
			$this->expectExceptionCode('42501');
			$publisher->query('SELECT price FROM public.mqtt_state_products LIMIT 0');
		}
		else
		{
			$this->assertSame([], $publisher->query('SELECT * FROM public.mqtt_state_products LIMIT 0')->fetchAll());
		}
	}

	public static function UnverifiablePublisherGrants(): array
	{
		return ['price-bearing view with its publisher grant' => [true], 'managed view with an additional column grant' => [false]];
	}

	#[DataProvider('UnverifiablePublisherGrants')]
	public function testAReleaseRollsBackIfItCannotRestoreAPinnedReadersAccess(bool $private): void
	{
		if ($private)
		{
			$this->AddPriceToPublisherView();
		}
		else
		{
			// Keep a managed grant that restoring a table-level SELECT cannot reproduce.
			$file = 'views/mqtt_state_products.sql';
			$this->Write($file, $this->Read($file) . "\nGRANT SELECT (product_id) ON mqtt_state_products TO {{role:labels_owner}};");
			$this->assertSame(['view:mqtt_state_products'], $this->Pass());
		}
		$key = 'view:mqtt_state_products';
		[$exit, $output] = $this->Database->Migrate('--pin', $key, '--reason', 'keep current grants');
		$this->assertSame(0, $exit, $output);
		$pin = SchemaState::Pins($this->Pdo)[$key];
		$before = SchemaState::Catalog($this->Pdo)[$key];
		$this->Migration($this->Last + 1, "-- @alters mqtt_product_entities\nALTER TABLE mqtt_product_entities ADD COLUMN probe integer;");
		try
		{
			$this->Release();
			$this->fail('the release silently changed access to a pinned view');
		}
		catch (SchemaReleaseException $ex)
		{
			$this->assertStringContainsString($key, $ex->getMessage());
		}

		$this->assertSame($this->Last, $this->Scalar('SELECT max(migration) FROM migrations'));
		$this->assertSame($before, SchemaState::Catalog($this->Pdo)[$key], 'the original OID, definition and ACL survive');
		$this->assertSame($pin, SchemaState::Pins($this->Pdo)[$key]);
		$column = $private ? 'price' : 'product_id';
		$publisher = $this->Database->AsRole('mqtt_publisher');
		$this->assertSame([], $publisher->query("SELECT $column FROM public.mqtt_state_products LIMIT 0")->fetchAll());
	}

	private function AddPriceToPublisherView(): void
	{
		$definition = rtrim($this->Scalar("SELECT pg_get_viewdef('public.mqtt_state_products'::regclass)"), ";\r\n ");
		$this->Pdo->exec("CREATE OR REPLACE VIEW public.mqtt_state_products AS
			SELECT fact.*, (SELECT max(price) FROM public.stock WHERE product_id = fact.product_id) AS price
			FROM ($definition) AS fact");
	}

	public function testAPinnedViewKeepsItsOptionsWhenAMigrationRecreatesIt(): void
	{
		$this->Pdo->exec('ALTER VIEW tasks_current SET (security_invoker = true, security_barrier = true, check_option = local)');
		$options = "SELECT unnest(reloptions) FROM pg_class WHERE oid = 'tasks_current'::regclass";
		$expected = ['security_invoker=true', 'security_barrier=true', 'check_option=local'];
		$this->assertSame($expected, $this->Column($options));
		[$exit, $output] = $this->Database->Migrate('--pin', 'view:tasks_current', '--reason', 'keep view options');
		$this->assertSame(0, $exit, $output);

		$this->Migration($this->Last + 1, "-- @alters tasks\nALTER TABLE tasks ALTER COLUMN name TYPE TEXT COLLATE \"C\";");
		$this->assertTrue($this->Release());
		$this->AssertReported('pinned, put back as it was: view:tasks_current');
		$this->assertSame($expected, $this->Column($options));
	}

	public function testAPinnedTriggerKeepsItsBehaviorWhenAMigrationRecreatesItsView(): void
	{
		$this->Write('functions/probe_stock_note.sql', <<<'SQL'
			CREATE OR REPLACE FUNCTION probe_stock_note() RETURNS trigger LANGUAGE plpgsql AS $$
			BEGIN
				NEW.note := 'pinned ' || NEW.note;
				RETURN NEW;
			END $$;
			SQL);
		$this->Pass();
		$this->Pdo->exec('CREATE OR REPLACE TRIGGER stock_next_use_ins INSTEAD OF INSERT ON stock_next_use FOR EACH ROW EXECUTE FUNCTION probe_stock_note()');
		$trigger = 'trigger:stock_next_use/stock_next_use_ins';
		[$exit, $output] = $this->Database->Migrate('--pin', $trigger, '--reason', 'keep insert behavior');
		$this->assertSame(0, $exit, $output);
		$insert = "INSERT INTO stock_next_use (note) VALUES ('note') RETURNING note";
		$this->assertSame('pinned note', $this->Scalar($insert));
		$viewOid = "SELECT 'stock_next_use'::regclass::oid::text";
		$before = $this->Scalar($viewOid);

		$this->Migration($this->Last + 1, "-- @alters stock\nALTER TABLE stock ADD COLUMN probe INTEGER;");
		$this->assertTrue($this->Release());
		$this->assertNotSame($before, $this->Scalar($viewOid));
		$this->assertSame('pinned note', $this->Scalar($insert));
		$this->AssertReported('pinned, put back as it was: ' . $trigger);
	}

	public function testAMigrationClearsAPinWhenTheViewOptionsChangedAfterPinning(): void
	{
		$this->Pdo->exec('CREATE OR REPLACE VIEW tasks_current WITH (check_option = local) AS SELECT * FROM tasks WHERE false');
		[$exit, $output] = $this->Database->Migrate('--pin', 'view:tasks_current', '--reason', 'keep task filter');
		$this->assertSame(0, $exit, $output);
		$this->Pdo->exec('ALTER VIEW tasks_current SET (check_option = cascaded)');
		$this->Pdo->exec("INSERT INTO tasks (name) VALUES ('probe')");
		$this->assertSame(0, $this->Scalar('SELECT count(*) FROM tasks_current'));

		$this->Migration($this->Last + 1, "-- @alters tasks\nALTER TABLE tasks ALTER COLUMN name TYPE TEXT COLLATE \"C\";");
		$this->assertTrue($this->Release());
		$this->assertSame(0, $this->Scalar("SELECT count(*) FROM schema_pins WHERE kind = 'view' AND name = 'tasks_current'"));
		$this->assertSame(1, $this->Scalar('SELECT count(*) FROM tasks_current'));
		$this->assertNull($this->Scalar("SELECT reloptions FROM pg_class WHERE oid = 'tasks_current'::regclass"));
		$this->AssertReported('pin cleared: view:tasks_current - the object no longer matches the pin');
	}

	/** Ending a pin by hand puts the file back on the next run. */
	public function testAnUnpinnedObjectGoesBackToItsFile(): void
	{
		$this->Database->AsAdmin()->exec('CREATE OR REPLACE VIEW tasks_current AS SELECT * FROM tasks WHERE false');
		$this->Database->Migrate('--pin', 'view:tasks_current', '--reason', 'probe');
		$this->assertSame(0, $this->Database->Migrate('--unpin', 'view:tasks_current')[0]);
		$this->Release();

		$this->Pdo->exec("INSERT INTO tasks (name) VALUES ('probe')");
		$this->assertSame(1, $this->Scalar('SELECT count(*) FROM tasks_current'));
		$this->assertSame(1, $this->Scalar("SELECT count(*) FROM schema_drift WHERE name = 'tasks_current'"));
		$this->assertStringContainsString('view:tasks_current is not pinned', $this->Database->Migrate('--unpin', 'view:tasks_current')[1]);
	}

	/** A pin may not hold a function open that runs with its owner's privileges (decision 3). */
	public function testAnUnsafeDefinerFunctionCannotBePinned(): void
	{
		$this->Database->AsAdmin()->exec('ALTER FUNCTION hierarchy_depth_limit() SECURITY DEFINER');
		[$exit, $output] = $this->Database->Migrate('--pin', 'function:hierarchy_depth_limit', '--reason', 'probe');

		$this->assertSame(1, $exit);
		$this->assertStringContainsString('function:hierarchy_depth_limit cannot be pinned: a SECURITY DEFINER function has to belong to its owner role', $output);
		$this->assertSame(0, $this->Scalar('SELECT count(*) FROM schema_pins'));
	}

	/** @return array<string, array{0: string[], 1: int, 2: string}> */
	public static function CommandLines(): array
	{
		return [
			'help' => [['--help'], 0, '--allow-object-downgrade'],
			'an unknown option' => [['--nonsense'], 2, 'Unknown or incomplete argument: --nonsense'],
			'a pin without a reason' => [['--pin', 'view:tasks_current'], 2, '--pin and --reason go together'],
			'a pin with an empty reason' => [['--pin', 'view:tasks_current', '--reason', ' '], 1, 'A pin needs a reason'],
			'a pin on nothing' => [['--pin', 'view:no_such_view', '--reason', 'x'], 1, 'view:no_such_view is not a managed object of this database'],
			'the status' => [['--status'], 0, 'Files match: yes']
		];
	}

	/** @param string[] $arguments */
	#[DataProvider('CommandLines')]
	public function testTheCommandLine(array $arguments, int $expected, string $message): void
	{
		[$exit, $output] = $this->Database->Migrate(...$arguments);
		$this->assertSame($expected, $exit, $output);
		$this->assertStringContainsString($message, $output);
	}

	/** Security-relevant drift reaches standard error even with --quiet, and the status keeps it. */
	public function testDriftIsVisibleToTheOperator(): void
	{
		$this->Database->AsAdmin()->exec('GRANT EXECUTE ON FUNCTION hierarchy_depth_limit() TO PUBLIC');
		[$exit, $output] = $this->Database->Migrate('--quiet');

		$this->assertSame(0, $exit, $output);
		$this->assertStringContainsString('SECURITY: changed outside the migration runner and put back: function:hierarchy_depth_limit', $output);
		$this->assertStringContainsString('[security] function:hierarchy_depth_limit', $this->Database->Migrate('--status')[1]);
	}

	/** The application may read the runner's records and change none of them, roles.sql run again included. */
	public function testTheApplicationCannotWriteTheRunnersRecords(): void
	{
		$app = $this->Database->AsRole('app');

		foreach (SchemaState::RECORD_TABLES as $table)
		{
			$this->assertIsArray($app->query("SELECT * FROM $table")->fetchAll());

			try
			{
				$app->exec("DELETE FROM $table");
				$this->fail("the application deleted from $table");
			}
			catch (\PDOException $ex)
			{
				$this->assertSame('42501', $ex->getCode(), $table);
			}
		}

		$this->expectExceptionMessage('permission denied for table role_binding');
		$app->query('SELECT * FROM victual_auth.role_binding');
	}

	/** A restore gives the application more on the runner's records than it had; the next run takes it back. */
	public function testARunClosesTheRunnersRecordsAgain(): void
	{
		$app = $this->Database->Roles->Quoted('app');
		$this->Database->AsRole('migrate')->exec("GRANT INSERT, UPDATE, DELETE ON schema_release, schema_pins TO $app");

		[$exit, $output] = $this->Database->Migrate();
		$this->assertSame(0, $exit, $output);
		$this->assertStringContainsString("could change the migration runner's records, and no longer can: schema_pins, schema_release", $output);

		foreach (['schema_release', 'schema_pins'] as $table)
		{
			foreach (['SELECT' => true, 'INSERT' => false, 'UPDATE' => false, 'DELETE' => false] as $privilege => $expected)
			{
				$this->assertSame($expected, $this->Scalar('SELECT has_table_privilege(' . $this->Database->AsAdmin()->quote($this->Database->Roles->Get('app')) . ", '$table', '$privilege')"), "$privilege on $table");
			}
		}

		$this->assertStringNotContainsString('no longer can', $this->Database->Migrate()[1]);
	}

	/** What a role was granted by name, beyond the views and functions whose files say who may use them. */
	private function PrivilegesOf(string $role): array
	{
		$read = $this->Database->AsAdmin()->prepare(<<<'SQL'
			SELECT format('%s %s %s', what, name, a.privilege_type) FROM (
				SELECT 'schema' AS what, nspname::TEXT AS name, nspacl AS acl FROM pg_namespace
				UNION ALL SELECT 'relation', oid::regclass::TEXT, relacl FROM pg_class WHERE relkind IN ('r', 'p', 'S')
				UNION ALL SELECT 'column', attrelid::regclass || '.' || attname, attacl FROM pg_attribute
				UNION ALL SELECT 'type', oid::regtype::TEXT, typacl FROM pg_type
			) AS o, aclexplode(o.acl) AS a WHERE a.grantee = ?::regrole ORDER BY 1
			SQL);
		$read->execute([RoleNames::Quote($role)]);

		return $read->fetchAll(\PDO::FETCH_COLUMN);
	}

	/**
	 * Different role names stop the runner until told that they were replaced. The new roles can then
	 * do what the old ones could, although the migrations that granted it do not run again.
	 */
	public function testReplacedRolesNeedAnExplicitFlagAndGetWhatTheOldOnesHad(): void
	{
		$roles = $this->Database->Roles;
		$admin = $this->Database->AsAdmin();
		$settings = $new = $before = [];
		$admin->exec('CREATE DOMAIN public.rebind_domain AS text');
		$admin->exec('REVOKE USAGE ON DOMAIN public.rebind_domain FROM PUBLIC');
		$admin->exec('GRANT USAGE ON DOMAIN public.rebind_domain TO ' . $roles->Quoted('app'));
		$admin->exec('GRANT USAGE ON DOMAIN public.rebind_domain TO ' . $roles->Quoted('migrate') . ' WITH GRANT OPTION');

		foreach (['auth_owner', 'events_owner', 'app'] as $purpose)
		{
			$new[$purpose] = $roles->Get($purpose) . '_2';
			$settings['VICTUAL_DB_ROLE_' . strtoupper($purpose)] = $new[$purpose];
			$before[$purpose] = $this->PrivilegesOf($roles->Get($purpose));
			$this->assertNotSame([], $before[$purpose]);
			$admin->exec('CREATE ROLE ' . RoleNames::Quote($new[$purpose]) . ($purpose === 'app' ? ' LOGIN' : ' NOLOGIN') . ' NOINHERIT');
		}

		$admin->exec('GRANT ' . RoleNames::Quote($new['auth_owner']) . ', ' . RoleNames::Quote($new['events_owner']) . ' TO ' . $roles->Quoted('migrate'));

		try
		{
			$command = [VICTUAL_ROOT_PATH . '/bin/victual-migrate'];
			[$exit, $output] = $this->Database->Run($command, 'migrate', $settings);
			$this->assertSame(1, $exit, $output);
			$this->assertStringContainsString('events_owner is "' . $new['events_owner'] . '" in the configuration', $output);
			$this->assertSame([], $this->PrivilegesOf($new['events_owner']));

			[$exit, $output] = $this->Database->Run([...$command, '--rebind-roles'], 'migrate', $settings);
			$this->assertSame(0, $exit, $output);
			$this->assertSame(0, $this->Scalar('SELECT count(*) FROM schema_drift'));

			$this->assertContains('type victual_auth.domain_result USAGE', $before['app']);
			$this->assertContains('type victual_auth.domain_result USAGE', $this->PrivilegesOf($new['app']));
			$this->assertFalse($this->Scalar("SELECT has_type_privilege('public', 'victual_auth.domain_result', 'USAGE')"));

			foreach ($new as $purpose => $name)
			{
				$this->assertSame($name, $this->Scalar("SELECT role_name FROM victual_auth.role_binding WHERE purpose = '$purpose'"));
				$this->assertSame($before[$purpose], $this->PrivilegesOf($name), $purpose);
				$this->assertSame($purpose === 'app' ? $before[$purpose] : [], $this->PrivilegesOf($roles->Get($purpose)), 'the old ' . $purpose);
			}
		}
		finally
		{
			$admin->exec('DROP DOMAIN public.rebind_domain');
			// The functions first, back to the roles the other tests use.
			$this->Database->Migrate('--rebind-roles');

			foreach ($new as $name)
			{
				$admin->exec('DROP OWNED BY ' . RoleNames::Quote($name) . '; DROP ROLE ' . RoleNames::Quote($name));
			}
		}
	}

	public static function ExternalTypeGrants(): array
	{
		return [
			'migrator has no access' => ['app', null],
			'migrator has usage only' => ['app', ''],
			'old owner has grants from both the type owner and the migrator' => ['events_owner', ' WITH GRANT OPTION']
		];
	}

	#[DataProvider('ExternalTypeGrants')]
	public function testRebindingAnExternalTypeIdentifiesTheGrantItsOwnerMustChange(string $purpose, ?string $grantOption): void
	{
		$roles = $this->Database->Roles;
		$admin = $this->Database->AsAdmin();
		$owner = $admin->query('SELECT current_user')->fetchColumn();
		$new = $roles->Get($purpose) . '_2';
		$replacement = RoleNames::Quote($new);
		$old = $roles->Quoted($purpose);
		$grant = 'USAGE ON TYPE public.rebind_probe';
		$command = [VICTUAL_ROOT_PATH . '/bin/victual-migrate', '--rebind-roles'];
		$settings = ['VICTUAL_DB_ROLE_' . strtoupper($purpose) => $new];

		$admin->exec('CREATE ROLE ' . $replacement . ($purpose === 'app' ? ' LOGIN' : ' NOLOGIN') . ' NOINHERIT');
		try
		{
			$admin->exec("CREATE TYPE public.rebind_probe AS ENUM ('probe')");
			$admin->exec("REVOKE $grant FROM PUBLIC");
			$admin->exec("GRANT $grant TO $old");
			if ($grantOption !== null)
			{
				$admin->exec("GRANT $grant TO " . $roles->Quoted('migrate') . $grantOption);
			}
			if ($purpose !== 'app')
			{
				$admin->exec('GRANT ' . $replacement . ' TO ' . $roles->Quoted('migrate'));
				$this->Pdo->exec("GRANT $grant TO $old");
			}

			$before = $this->PrivilegesOf($roles->Get($purpose));
			$binding = "SELECT role_name FROM victual_auth.role_binding WHERE purpose = '$purpose'";
			[$exit, $output] = $this->Database->Run($command, 'migrate', $settings);
			$this->assertSame(1, $exit, $output);
			$this->assertStringContainsString('owned by ' . RoleNames::Quote($owner), $output);
			$this->assertStringContainsString("GRANT $grant TO $replacement", $output);
			if ($purpose !== 'app')
			{
				$grantor = $admin->query('SELECT quote_ident(current_user)')->fetchColumn();
				$this->assertStringContainsString("remaining grantors ($grantor) run REVOKE $grant FROM $old", $output);
			}
			$this->assertSame($roles->Get($purpose), $this->Scalar($binding));
			$this->assertSame($before, $this->PrivilegesOf($roles->Get($purpose)));
			$this->assertSame([], $this->PrivilegesOf($new));

			$admin->exec("GRANT $grant TO $replacement");
			if ($purpose !== 'app')
			{
				$admin->exec("REVOKE $grant FROM $old");
			}
			[$exit, $output] = $this->Database->Run($command, 'migrate', $settings);
			$this->assertSame(0, $exit, $output);
			$this->assertSame($new, $this->Scalar($binding));
			$this->assertTrue($this->Scalar("SELECT has_type_privilege('$new', 'public.rebind_probe', 'USAGE')"));
			$this->assertSame($purpose === 'app', $this->Scalar("SELECT has_type_privilege('{$roles->Get($purpose)}', 'public.rebind_probe', 'USAGE')"));
		}
		finally
		{
			$admin->exec('DROP TYPE IF EXISTS public.rebind_probe');
			$this->Database->Migrate('--rebind-roles');
			$admin->exec("DROP OWNED BY $replacement; DROP ROLE $replacement");
		}
	}

	public static function PublisherUpgradeModes(): array
	{
		return ['single transaction' => [false], 'guarded batches' => [true]];
	}

	private function RemovePublisherLedgerMigration(): void
	{
		$publisher = $this->Database->Roles->Quoted('mqtt_publisher');
		$this->Pdo->exec('DELETE FROM migrations WHERE migration = 337');
		$this->Pdo->exec('REVOKE ALL ON public.mqtt_published_entities FROM ' . $publisher);
		$this->Pdo->exec('REVOKE ALL ON SEQUENCE public.mqtt_published_entities_id_seq FROM ' . $publisher);
	}

	private function InterruptPublisherReleaseAtFinish(): void
	{
		$this->Pdo->exec(<<<'SQL'
			INSERT INTO schema_release (version) SELECT version FROM schema_image;
			CREATE TABLE hold_release (marker BOOLEAN REFERENCES schema_release (only_row));
			INSERT INTO hold_release VALUES (true)
			SQL);
	}

	public function testPublisherCleanupGrantsCommitWithTheCatalogOwnerBinding(): void
	{
		$roles = $this->Database->Roles;
		$old = $roles->Quoted('catalog_owner');
		$new = $this->Database->Name . '_catalog';
		$replacement = RoleNames::Quote($new);
		$admin = $this->Database->AsAdmin();
		$admin->exec("CREATE ROLE $replacement NOLOGIN NOINHERIT; GRANT $replacement TO " . $roles->Quoted('migrate'));
		try
		{
			$this->Pdo->exec("DELETE FROM migrations WHERE migration = 339;
				REVOKE SELECT (id, active), UPDATE (row_created_timestamp) ON public.products FROM $old;
				REVOKE SELECT (product_id), UPDATE (row_created_timestamp), DELETE ON public.mqtt_product_entities FROM $old");
			$this->InterruptPublisherReleaseAtFinish();
			[$exit, $output] = $this->Database->Run([VICTUAL_ROOT_PATH . '/bin/victual-migrate', '--batched', '--rebind-roles'],
				'migrate', ['VICTUAL_DB_ROLE_CATALOG_OWNER' => $new]);
			$this->assertSame(1, $exit, $output);
			$this->assertStringContainsString('hold_release_marker_fkey', $output);
			$this->Pdo->exec('DROP TABLE hold_release');
			$this->assertSame(1, $this->Scalar('SELECT count(*) FROM migrations WHERE migration = 339'));
			$this->assertSame($new, $this->Scalar("SELECT role_name FROM victual_auth.role_binding WHERE purpose = 'catalog_owner'"));

			// A retry with the original configuration must explicitly transfer the grants back.
			[$exit, $output] = $this->Database->Migrate();
			$this->assertSame(1, $exit, $output);
			$this->assertStringContainsString('--rebind-roles', $output);
			[$exit, $output] = $this->Database->Migrate('--rebind-roles');
			$this->assertSame(0, $exit, $output);
			$this->assertSame([], $this->PrivilegesOf($new));
			$this->Pdo->exec('INSERT INTO mqtt_product_entities (product_id) VALUES (9352)');
			$this->Database->AsRole('mqtt_publisher')->exec('SELECT public.mqtt_cleanup_orphaned_flag(9352)');
			$this->assertSame([], $this->Column('SELECT product_id FROM mqtt_product_entities'));
		}
		finally
		{
			$admin->exec("DROP OWNED BY $replacement; DROP ROLE $replacement");
		}
	}

	private function AssertPublisherLedgerGrants(string $role, bool $present): void
	{
		$grants = array_filter($this->PrivilegesOf($role), static fn ($grant) => str_contains($grant, ' mqtt_published_entities'));
		$this->assertEqualsCanonicalizing($present ? [
			'relation mqtt_published_entities SELECT',
			'relation mqtt_published_entities DELETE',
			'column mqtt_published_entities.object_id INSERT',
			'column mqtt_published_entities.payload_hash INSERT',
			'column mqtt_published_entities.payload_hash UPDATE',
			'relation mqtt_published_entities_id_seq USAGE'
		] : [], array_values($grants), $role);
	}

	/** The ledger rights commit with the publisher binding and preserve the nine existing bindings. */
	#[DataProvider('PublisherUpgradeModes')]
	public function testOnlyThePublisherBindingIsAddedAtCommit(bool $batched): void
	{
		$this->RemovePublisherLedgerMigration();
		$this->Pdo->exec("DELETE FROM victual_auth.role_binding WHERE purpose = 'mqtt_publisher'");
		$old = "SELECT purpose || ':' || role_name || ':' || bound_at FROM victual_auth.role_binding WHERE purpose <> 'mqtt_publisher' ORDER BY purpose";
		$publisher = "SELECT role_name FROM victual_auth.role_binding WHERE purpose = 'mqtt_publisher'";
		$name = $this->Database->Roles->Get('mqtt_publisher');
		$before = $this->Column($old);
		$this->assertCount(9, $before);

		if ($batched)
		{
			$this->InterruptPublisherReleaseAtFinish();
			[$exit, $output] = $this->Database->Migrate('--batched');
			$this->assertSame(1, $exit, $output);
			$this->assertStringContainsString('hold_release_marker_fkey', $output);
			$this->assertSame($name, $this->Scalar($publisher));
			$this->Pdo->exec('DROP TABLE hold_release');
		}
		else
		{
			$this->Pdo->exec('ALTER TABLE migrations ADD CONSTRAINT stop_at_ledger CHECK (migration <> 337)');
			[$exit, $output] = $this->Database->Migrate();
			$this->assertSame(1, $exit, $output);
			$this->assertStringContainsString('stop_at_ledger', $output);
			$this->assertFalse($this->Scalar($publisher));
			$this->Pdo->exec('ALTER TABLE migrations DROP CONSTRAINT stop_at_ledger');
		}

		$this->AssertPublisherLedgerGrants($name, $batched);
		$this->assertSame($before, $this->Column($old));
		$this->assertSame($batched ? 1 : 0, $this->Scalar('SELECT count(*) FROM migrations WHERE migration = 337'));
		$this->assertSame($batched ? 1 : 0, $this->Scalar('SELECT count(*) FROM schema_release'));

		[$exit, $output] = $this->Database->Migrate();
		$this->assertSame(0, $exit, $output);
		$this->assertSame(0, $this->Scalar('SELECT count(*) FROM schema_release'));
		$this->assertSame($name, $this->Scalar($publisher));
		$this->assertSame($before, $this->Column($old));
		$this->AssertPublisherLedgerGrants($name, true);
	}

	/** Only the complete, matching set from the preceding release qualifies for automatic extension. */
	public static function OtherBindingDifferences(): array
	{
		return [
			'missing owner' => ["DELETE FROM victual_auth.role_binding WHERE purpose = 'catalog_owner'"],
			'different app login' => ["UPDATE victual_auth.role_binding SET role_name = 'previous_app' WHERE purpose = 'app'"],
			'extra purpose' => ["INSERT INTO victual_auth.role_binding (purpose, role_name) VALUES ('other', 'other_login')"]
		];
	}

	#[DataProvider('OtherBindingDifferences')]
	public function testPublisherAdditionRefusesOtherBindingDifferences(string $difference): void
	{
		$this->RemovePublisherLedgerMigration();
		$this->Pdo->exec("DELETE FROM victual_auth.role_binding WHERE purpose = 'mqtt_publisher'");
		$this->Pdo->exec($difference);

		[$exit, $output] = $this->Database->Migrate();
		$this->assertSame(1, $exit, $output);
		$this->assertStringContainsString('--rebind-roles', $output);
		$this->assertSame(0, $this->Scalar('SELECT count(*) FROM migrations WHERE migration = 337'));
		$this->assertFalse($this->Scalar("SELECT role_name FROM victual_auth.role_binding WHERE purpose = 'mqtt_publisher'"));
	}

	public function testAnInstalledPublisherLedgerRequiresItsRecordedBinding(): void
	{
		$publisher = "SELECT role_name FROM victual_auth.role_binding WHERE purpose = 'mqtt_publisher'";
		$this->Pdo->exec("DELETE FROM victual_auth.role_binding WHERE purpose = 'mqtt_publisher'");
		foreach ([[], ['--rebind-roles']] as $options)
		{
			[$exit, $output] = $this->Database->Migrate(...$options);
			$this->assertSame(1, $exit, $output);
			$this->assertStringContainsString('mqtt_publisher', $output);
			$this->assertFalse($this->Scalar($publisher));
		}
	}

	public function testAMissingPublisherStopsMigrationEvenWithMqttDisabled(): void
	{
		$missing = $this->Database->Name . '_missing';
		[$exit, $output] = $this->Database->Run([VICTUAL_ROOT_PATH . '/bin/victual-migrate'], 'migrate', ['VICTUAL_DB_ROLE_MQTT_PUBLISHER' => $missing]);
		$this->assertSame(1, $exit, $output);
		$this->assertStringContainsString('"' . $missing . '" (mqtt_publisher) does not exist', $output);
		$this->assertStringContainsString('deploy/postgres/roles.sql', $output);
	}

	public function testPublisherCanBookkeepItsSendsOnlyWithTheDeclaredLedgerWrites(): void
	{
		$publisher = $this->Database->AsRole('mqtt_publisher');
		$ledger = 'public.mqtt_published_entities';
		$id = $publisher->query("INSERT INTO $ledger (object_id, payload_hash) VALUES ('sensor.booked', 'first') RETURNING id")->fetchColumn();
		$this->assertGreaterThan(0, $id);
		$this->assertSame(1, $publisher->exec("UPDATE $ledger SET payload_hash = 'second' WHERE id = $id"));
		$this->assertSame('second', $publisher->query("SELECT payload_hash FROM $ledger WHERE object_id = 'sensor.booked'")->fetchColumn());

		foreach ([
			"INSERT INTO $ledger (id, object_id, payload_hash) VALUES (100, 'sensor.denied', 'hash')",
			"INSERT INTO $ledger (object_id, payload_hash, row_created_timestamp) VALUES ('sensor.denied', 'hash', now())",
			"UPDATE $ledger SET object_id = 'sensor.denied' WHERE id = $id",
			"UPDATE $ledger SET row_created_timestamp = now() WHERE id = $id",
			"UPDATE $ledger SET id = id WHERE id = $id",
			"SELECT setval('public.mqtt_published_entities_id_seq', 100)",
			'DELETE FROM public.mqtt_product_entities WHERE false',
			'SELECT price FROM public.stock LIMIT 0'
		] as $sql)
		{
			try
			{
				$publisher->query($sql);
				$this->fail('Publisher executed ' . $sql);
			}
			catch (\PDOException $ex)
			{
				$this->assertSame('42501', $ex->getCode(), $sql);
			}
		}

		$app = $this->Database->AsRole('app');
		$this->assertSame(1, $app->exec("UPDATE $ledger SET object_id = 'sensor.renamed' WHERE id = $id"));
		$this->assertSame(1, $publisher->exec("DELETE FROM $ledger WHERE object_id = 'sensor.renamed'"));
		$this->assertSame(0, $app->query("SELECT count(*) FROM $ledger WHERE id = $id")->fetchColumn());
	}

	public static function PublisherRebindModes(): array
	{
		return ['ledger installed' => [false], 'interrupted first ledger upgrade' => [true]];
	}

	#[DataProvider('PublisherRebindModes')]
	public function testChangingThePublisherLoginRequiresRebindingWithoutCopyingTableGrants(bool $upgrading): void
	{
		$old = $this->Database->Roles->Quoted('mqtt_publisher');
		$name = $this->Database->Name . '_publisher';
		$new = RoleNames::Quote($name);
		$setting = ['VICTUAL_DB_ROLE_MQTT_PUBLISHER' => $name];
		$command = [VICTUAL_ROOT_PATH . '/bin/victual-migrate'];
		$binding = "SELECT role_name FROM victual_auth.role_binding WHERE purpose = 'mqtt_publisher'";
		$admin = $this->Database->AsAdmin();
		$admin->exec('CREATE ROLE ' . $new . ' LOGIN NOINHERIT');
		try
		{
			$admin->exec('GRANT USAGE ON SCHEMA public TO ' . $new);
			$admin->exec('GRANT CONNECT ON DATABASE ' . RoleNames::Quote($this->Database->Name) . ' TO ' . $new);
			$this->Pdo->exec('GRANT SELECT (price) ON public.stock TO ' . $old);
			if ($upgrading)
			{
				$this->RemovePublisherLedgerMigration();
				$this->InterruptPublisherReleaseAtFinish();
			}

			[$exit, $output] = $this->Database->Run($command, 'migrate', $setting);
			$this->assertSame(1, $exit, $output);
			$this->assertStringContainsString('--rebind-roles', $output);
			$this->assertSame($this->Database->Roles->Get('mqtt_publisher'), $this->Scalar($binding));

			if ($upgrading)
			{
				[$exit, $output] = $this->Database->Run([...$command, '--rebind-roles', '--batched'], 'migrate', $setting);
				$this->assertSame(1, $exit, $output);
				$this->assertStringContainsString('hold_release_marker_fkey', $output);
				$this->assertSame(1, $this->Scalar('SELECT count(*) FROM migrations WHERE migration = 337'));
				$this->assertSame($name, $this->Scalar($binding));
				$this->AssertPublisherLedgerGrants($name, true);
				$this->AssertPublisherLedgerGrants($this->Database->Roles->Get('mqtt_publisher'), false);
				$this->Pdo->exec('DROP TABLE hold_release');
			}

			[$exit, $output] = $this->Database->Run($upgrading ? $command : [...$command, '--rebind-roles'], 'migrate', $setting);
			$this->assertSame(0, $exit, $output);
			$this->assertSame($name, $this->Scalar($binding));
			$this->AssertPublisherLedgerGrants($name, true);
			$this->AssertPublisherLedgerGrants($this->Database->Roles->Get('mqtt_publisher'), false);
			$canClean = $this->Pdo->prepare("SELECT has_function_privilege(?, 'public.mqtt_cleanup_orphaned_flag(integer)', 'EXECUTE')");
			$canClean->execute([$name]);
			$this->assertTrue($canClean->fetchColumn());
			$canClean->execute([$this->Database->Roles->Get('mqtt_publisher')]);
			$this->assertFalse($canClean->fetchColumn());
			$canRead = $this->Pdo->prepare("SELECT has_column_privilege(?, 'public.stock', 'price', 'SELECT')");
			$canRead->execute([$name]);
			$this->assertFalse($canRead->fetchColumn());
		}
		finally
		{
			$this->Pdo->exec('REVOKE SELECT (price) ON public.stock FROM ' . $old);
			$admin->exec('DROP OWNED BY ' . $new . '; DROP ROLE ' . $new);
		}
	}

	public function testPublisherCannotReceiveAnUnrelatedSequenceWithTheLedgerName(): void
	{
		$this->RemovePublisherLedgerMigration();
		$this->Pdo->exec('ALTER SEQUENCE public.mqtt_published_entities_id_seq RENAME TO real_ledger_identity;
			CREATE SEQUENCE public.mqtt_published_entities_id_seq');

		[$exit, $output] = $this->Database->Migrate();
		$this->assertSame(1, $exit, $output);
		$this->assertStringContainsString('mqtt_published_entities_id_seq', $output);
		$this->assertSame(0, $this->Scalar('SELECT count(*) FROM migrations WHERE migration = 337'));
		$publisher = $this->Database->AsRole('mqtt_publisher');
		$this->assertFalse($publisher->query("SELECT has_sequence_privilege('public.mqtt_published_entities_id_seq', 'USAGE')")->fetchColumn());
		$this->assertFalse($publisher->query("SELECT has_table_privilege('public.mqtt_published_entities', 'SELECT')")->fetchColumn());
	}

	public static function RenamedPublisherLogins(): array
	{
		return [
			'configure the renamed login' => ['b', 'b', false],
			'configure the renamed login after an independent reader takes the old name' => ['b', 'b', true],
			'configure a replacement' => ['retired', 'b', false],
			'configure a replacement after someone reuses the old name' => ['retired', 'b', true],
			'configure a replacement after the former publisher loses its column grants' => ['retired', 'Replacement', false, true],
			'reuse the configured name without rebinding' => ['retired', 'a', false]
		];
	}

	#[DataProvider('RenamedPublisherLogins')]
	public function testRenamingThePublisherPreservesItsLedgerGrantBoundary(string $renamedSuffix, string $configuredSuffix, bool $reuseOld, bool $removeColumnGrants = false): void
	{
		$prefix = $this->Database->Name . '_';
		$old = $prefix . 'a';
		$renamed = $prefix . $renamedSuffix;
		$configured = $prefix . $configuredSuffix;
		$binding = "SELECT role_name FROM victual_auth.role_binding WHERE purpose = 'mqtt_publisher'";
		$admin = $this->Database->AsAdmin();
		$create = function (string $name) use ($admin): void
		{
			$role = RoleNames::Quote($name);
			$admin->exec('CREATE ROLE ' . $role . ' LOGIN NOINHERIT; GRANT USAGE ON SCHEMA public TO ' . $role
				. '; GRANT CONNECT ON DATABASE ' . RoleNames::Quote($this->Database->Name) . ' TO ' . $role);
		};
		$migrate = fn (string $name, string ...$options) => $this->Database->Run(
			[VICTUAL_ROOT_PATH . '/bin/victual-migrate', ...$options], 'migrate', ['VICTUAL_DB_ROLE_MQTT_PUBLISHER' => $name]);

		$create($old);
		$logins = [$old];
		try
		{
			[$exit, $output] = $migrate($old, '--rebind-roles');
			$this->assertSame(0, $exit, $output);
			$admin->exec('ALTER ROLE ' . RoleNames::Quote($old) . ' RENAME TO ' . RoleNames::Quote($renamed));
			$logins = [$renamed];
			if ($reuseOld)
			{
				$create($old);
				$logins[] = $old;
			}
			if ($configured === $renamed)
			{
				if ($reuseOld)
				{
					$this->Pdo->exec('GRANT SELECT ON public.mqtt_published_entities TO ' . RoleNames::Quote($old));
				}
				[$exit, $output] = $migrate($configured, '--rebind-roles');
				$this->assertSame(0, $exit, $output);
				$this->assertSame($configured, $this->Scalar($binding));
				$this->AssertPublisherLedgerGrants($configured, true);
				if ($reuseOld)
				{
					$this->assertContains('relation mqtt_published_entities SELECT', $this->PrivilegesOf($old));
				}
				return;
			}

			$create($configured);
			$logins[] = $configured;
			$this->AssertPublisherLedgerGrants($renamed, true);
			if ($removeColumnGrants)
			{
				$this->Pdo->exec('REVOKE INSERT (object_id, payload_hash), UPDATE (payload_hash) ON public.mqtt_published_entities FROM ' . RoleNames::Quote($renamed));
			}
			$before = $this->PrivilegesOf($renamed);
			$options = $configured === $old ? [] : ['--rebind-roles'];
			[$exit, $output] = $migrate($configured, ...$options);
			$this->assertSame(1, $exit, $output);
			$this->assertStringContainsString($renamed, $output);
			$this->assertSame($old, $this->Scalar($binding));
			$this->assertSame($before, $this->PrivilegesOf($renamed));
			$this->AssertPublisherLedgerGrants($configured, false);

			$this->Pdo->exec('REVOKE ALL ON public.mqtt_published_entities FROM ' . RoleNames::Quote($renamed));
			$this->Pdo->exec('REVOKE ALL ON SEQUENCE public.mqtt_published_entities_id_seq FROM ' . RoleNames::Quote($renamed));
			if ($configured === $old)
			{
				[$exit, $output] = $migrate($configured);
				$this->assertSame(1, $exit, $output);
				$this->assertStringContainsString('--rebind-roles', $output);
				$this->AssertPublisherLedgerGrants($configured, false);
			}
			[$exit, $output] = $migrate($configured, '--rebind-roles');
			$this->assertSame(0, $exit, $output);
			$this->assertSame($configured, $this->Scalar($binding));
			$this->AssertPublisherLedgerGrants($configured, true);
			$this->AssertPublisherLedgerGrants($renamed, false);
		}
		finally
		{
			foreach ($logins as $login)
			{
				$role = RoleNames::Quote($login);
				$admin->exec('DROP OWNED BY ' . $role . '; DROP ROLE ' . $role);
			}
		}
	}

	public function testReleaseChecksPublisherLoginAttributesAndMembership(): void
	{
		$roles = $this->Database->Roles;
		$admin = $this->Database->AsAdmin();
		$name = $this->Database->Name . '_publisher';
		$quoted = RoleNames::Quote($name);
		$admin->exec('CREATE ROLE ' . $quoted . ' NOLOGIN NOINHERIT CREATEDB REPLICATION');
		try
		{
			$admin->exec('GRANT ' . $roles->Quoted('app') . ' TO ' . $quoted);
			RoleBinding::AssertProvisioned($this->Pdo, new RoleNames('', ['mqtt_publisher' => $name] + $roles->All()));
			$this->fail('the release accepted the publisher role');
		}
		catch (SchemaReleaseException $ex)
		{
			$this->assertStringContainsString($name, $ex->getMessage());
			foreach (['NOLOGIN', 'CREATEDB', 'REPLICATION', 'membership'] as $problem)
			{
				$this->assertStringContainsString($problem, $ex->getMessage());
			}
		}
		finally
		{
			$admin->exec('DROP ROLE ' . $quoted);
		}
	}

	/** The runner names every role that is missing or holds too much, before it changes anything. */
	public function testRolesAreCheckedBeforeAnything(): void
	{
		$roles = $this->Database->Roles;
		$admin = $this->Database->AsAdmin();
		$admin->exec('ALTER ROLE ' . $roles->Quoted('labels_owner') . ' LOGIN CREATEROLE');

		try
		{
			RoleBinding::AssertProvisioned($this->Pdo, new RoleNames('', ['stock_owner' => 'probe_missing'] + $roles->All()));
			$this->fail('the roles were accepted');
		}
		catch (SchemaReleaseException $ex)
		{
			$this->assertStringContainsString('"probe_missing" (stock_owner) does not exist', $ex->getMessage());
			$this->assertStringContainsString('(labels_owner) has LOGIN, CREATEROLE, which it must not', $ex->getMessage());
			$this->assertStringContainsString('deploy/postgres/roles.sql', $ex->getMessage());
		}
		finally
		{
			$admin->exec('ALTER ROLE ' . $roles->Quoted('labels_owner') . ' NOLOGIN NOCREATEROLE');
		}

		RoleBinding::AssertProvisioned($this->Pdo, $roles);
		$this->expectExceptionMessage('it cannot act as "' . $roles->Get('auth_owner') . '"');
		RoleBinding::AssertCanMigrate($this->Database->AsRole('app'), $roles);
	}
}
