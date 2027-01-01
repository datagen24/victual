<?php

namespace Victual\Tests\Pgsql;

use PHPUnit\Framework\Attributes\DataProvider;
use Victual\Services\Database\Schema\ImageKey;
use Victual\Services\Database\Schema\ManagedObjectException;
use Victual\Services\Database\Schema\ReleaseOptions;
use Victual\Services\Database\Schema\SchemaReleaseException;
use Victual\Services\Database\Schema\SchemaState;
use Victual\Tests\Support\ManagedSchemaTestCase;

class ManagedConstraintTriggerTest extends ManagedSchemaTestCase
{
	private const NOW = 'triggers/probe_input/probe_now.sql';
	private const LATER = 'triggers/probe_input/probe_wait.sql';

	protected function setUp(): void
	{
		parent::setUp();
		$this->Pdo->exec('CREATE TABLE probe_input (id integer, marked boolean); CREATE TABLE probe_fired (id integer)');
		$this->Write('functions/probe_record.sql', <<<'SQL'
			CREATE OR REPLACE FUNCTION probe_record() RETURNS trigger LANGUAGE plpgsql AS $$
			BEGIN
				INSERT INTO probe_fired VALUES (NEW.id);
				RETURN NULL;
			END $$;
			SQL);
		$this->Pass();
	}

	private function Trigger(bool $constraint, string $name, string $condition = ''): string
	{
		$create = $constraint ? 'CREATE CONSTRAINT TRIGGER' : 'CREATE OR REPLACE TRIGGER';
		$timing = $constraint ? ' DEFERRABLE INITIALLY IMMEDIATE' : '';
		$when = $condition === '' ? '' : ' WHEN (' . $condition . ')';

		return "-- @depends: probe_record\n$create $name AFTER INSERT ON probe_input$timing FOR EACH ROW$when EXECUTE FUNCTION probe_record();";
	}

	private function WritePair(string $expression = 'NEW.marked'): void
	{
		$this->Write(self::NOW, $this->Trigger(false, 'probe_now', '(' . $expression . ') IS NOT TRUE'));
		$this->Write(self::LATER, $this->Trigger(true, 'probe_wait', '(' . $expression . ') IS TRUE'));
	}

	/** NULL and false fire immediately. True fires exactly once, at the requested constraint check. */
	private function AssertPairFires(): void
	{
		$this->Pdo->beginTransaction();
		try
		{
			$this->Pdo->exec('SET CONSTRAINTS probe_wait DEFERRED');
			$this->Pdo->exec('INSERT INTO probe_input VALUES (1, false), (2, true), (3, NULL)');
			$this->assertSame([1, 3], $this->Column('SELECT id FROM probe_fired ORDER BY id'));
			$this->Pdo->exec('SET CONSTRAINTS probe_wait IMMEDIATE');
			$this->assertSame([1, 2, 3], $this->Column('SELECT id FROM probe_fired ORDER BY id'));
		}
		finally
		{
			$this->Pdo->rollBack();
		}
	}

	private function AssertRefused(callable $release, string $object): void
	{
		try
		{
			$release();
			$this->fail('The runner accepted an unsafe trigger change');
		}
		catch (SchemaReleaseException $ex)
		{
			$this->assertNotInstanceOf(ManagedObjectException::class, $ex, 'The release must refuse the conflict before submitting the replacement SQL');
			$this->assertStringContainsString($object, $ex->getMessage());
		}
	}

	private function TriggerOid(string $name): mixed
	{
		return $this->Scalar("SELECT oid::text FROM pg_trigger WHERE tgrelid = 'probe_input'::regclass AND tgname = " . $this->Pdo->quote($name));
	}

	/** The operator command reads the installed tree. Record the same catalog pin for this fixture's private tree. */
	private function Pin(string $name): void
	{
		$key = 'trigger:probe_input/' . $name;
		$this->Pdo->prepare("INSERT INTO schema_pins (kind, name, catalog_sha256, server_major, reason) VALUES ('trigger', ?, ?, ?, 'fixture')")
			->execute(['probe_input/' . $name, SchemaState::Catalog($this->Pdo)[$key][0]['catalog_sha256'], SchemaState::ServerMajor($this->Pdo)]);
	}

	public function testInstallsAndReplacesBothFormsAtTheSameRecordedKey(): void
	{
		$key = 'trigger:probe_input/probe_wait';
		$ordinary = $this->Trigger(false, 'probe_wait');
		$constraint = $this->Trigger(true, 'probe_wait') . "\nCOMMENT ON TRIGGER probe_wait ON probe_input IS 'defer inserts';";
		$this->Write(self::LATER, $ordinary);
		$this->assertSame([$key], $this->Pass());
		$ordinaryOid = $this->TriggerOid('probe_wait');

		$this->Write(self::LATER, $constraint);
		$this->assertSame([$key], $this->Pass());
		$constraintOid = $this->TriggerOid('probe_wait');
		$this->assertNotSame($ordinaryOid, $constraintOid);
		$this->assertTrue($this->Scalar("SELECT tgconstraint <> 0 AND tgdeferrable AND NOT tginitdeferred FROM pg_trigger WHERE oid = $constraintOid"));
		$this->assertSame('defer inserts', $this->Scalar("SELECT obj_description($constraintOid, 'pg_trigger')"));
		$this->assertSame([], $this->Pass());
		$this->assertSame($constraintOid, $this->TriggerOid('probe_wait'));
		$this->assertSame(SchemaState::Catalog($this->Pdo)[$key][0]['catalog_sha256'], SchemaState::Recorded($this->Pdo)[$key]['catalog_sha256']);

		$this->Write(self::LATER, $ordinary);
		$this->assertSame([$key], $this->Pass());
		$this->assertTrue($this->Scalar("SELECT tgconstraint = 0 FROM pg_trigger WHERE tgrelid = 'probe_input'::regclass AND tgname = 'probe_wait'"));
		$this->assertSame(0, $this->Scalar("SELECT count(*) FROM pg_constraint WHERE conname = 'probe_wait'"));
	}

	public function testDriftInTimingConditionOrEnabledStateIsRepaired(): void
	{
		$this->WritePair();
		$this->Pass();
		$declared = $this->Read(self::LATER);
		foreach (['timing', 'condition', 'enabled'] as $change)
		{
			if ($change === 'enabled')
			{
				$this->Pdo->exec('ALTER TABLE probe_input DISABLE TRIGGER probe_wait');
			}
			else
			{
				$this->Pdo->exec('DROP TRIGGER probe_wait ON probe_input');
				$this->Pdo->exec($change === 'timing'
					? str_replace('INITIALLY IMMEDIATE', 'INITIALLY DEFERRED', $declared)
					: str_replace('IS TRUE', 'IS NOT TRUE', $declared));
			}

			$this->assertSame(['trigger:probe_input/probe_wait'], $this->Pass());
			$this->AssertPairFires();
		}
		$this->assertSame(3, $this->Scalar("SELECT count(*) FROM schema_drift WHERE name = 'probe_input/probe_wait'"));
	}

	public function testAConditionalConstraintRequiresOneComplementaryImmediatePath(): void
	{
		$this->Write(self::NOW, $this->Trigger(false, 'probe_now'));
		$this->Write(self::LATER, $this->Trigger(true, 'probe_wait'));
		$this->AssertRefused(fn () => $this->Pass(), 'probe_');

		$this->WritePair();
		$this->Write(self::NOW, $this->Trigger(false, 'probe_now', 'NEW.marked IS TRUE'));
		$this->AssertRefused(fn () => $this->Pass(), 'probe_');
		$this->assertFalse($this->TriggerOid('probe_now'));
		$this->assertFalse($this->TriggerOid('probe_wait'));

		$this->Remove(self::NOW);
		$this->AssertRefused(fn () => $this->Pass(), 'probe_wait');
		$this->assertFalse($this->TriggerOid('probe_wait'));
	}

	public function testBatchedReplacementRollsBackTheWholeSetAndResumes(): void
	{
		$this->WritePair();
		$this->Pass();
		$before = SchemaState::Digest($this->Pdo);
		$oldOid = $this->TriggerOid('probe_wait');
		// Apply the first member, drop the second and fail its CREATE.
		$this->WritePair('NOT NEW.marked');
		$this->Write(self::LATER, str_replace('EXECUTE FUNCTION probe_record()', 'EXECUTE FUNCTION probe_missing()', $this->Read(self::LATER)));
		$this->Migration($this->Last + 1, "-- @alters none\nSELECT 1;");

		try
		{
			$this->Release(new ReleaseOptions(Batched: true), new ImageKey('99.0.1'));
			$this->fail('The broken replacement succeeded');
		}
		catch (ManagedObjectException $ex)
		{
			$this->assertSame('42883', $ex->SqlState);
		}
		$this->AssertPairFires();
		$this->assertSame($oldOid, $this->TriggerOid('probe_wait'));
		$this->assertSame($before, SchemaState::Digest($this->Pdo));
		$this->assertSame($this->Last, $this->Scalar('SELECT max(migration) FROM migrations'));
		$this->assertSame('99.0.1', $this->Scalar('SELECT version FROM schema_release'));

		$this->WritePair();
		$this->Write(self::LATER, $this->Read(self::LATER) . "\nCOMMENT ON TRIGGER probe_wait ON probe_input IS 'recovered';");
		$this->assertTrue($this->Release(null, new ImageKey('99.0.1')));
		$this->assertSame(0, $this->Scalar('SELECT count(*) FROM schema_release'));
		$this->assertNotSame($oldOid, $this->TriggerOid('probe_wait'));
		$this->AssertPairFires();
	}

	public static function Collisions(): array
	{
		return [
			'unrecorded trigger' => ['CREATE TRIGGER probe_wait AFTER INSERT ON probe_input FOR EACH ROW EXECUTE FUNCTION probe_record()', 'pg_trigger', 'tgname'],
			'other table constraint' => ['CREATE TABLE probe_other (id integer CONSTRAINT probe_wait CHECK (id > 0))', 'pg_constraint', 'conname'],
			'same table constraint' => ['ALTER TABLE probe_input ADD CONSTRAINT probe_wait CHECK (id > 0)', 'pg_constraint', 'conname']
		];
	}

	#[DataProvider('Collisions')]
	public function testRefusesAnUnmanagedNameCollision(string $setup, string $catalog, string $column): void
	{
		$this->Pdo->exec($setup);
		$catalogOid = "SELECT oid::text FROM $catalog WHERE $column = 'probe_wait'";
		$before = $this->Scalar($catalogOid);
		$this->Write(self::LATER, $this->Trigger(true, 'probe_wait'));

		$this->AssertRefused(fn () => $this->Pass(), 'probe_wait');
		$this->assertSame($before, $this->Scalar($catalogOid));
		$this->assertSame(0, $this->Scalar("SELECT count(*) FROM schema_objects WHERE name = 'probe_input/probe_wait'"));
	}

	public function testAnUnchangedFileStillChecksForANewConstraintNameCollision(): void
	{
		$this->Write(self::LATER, $this->Trigger(true, 'probe_wait'));
		$this->Pass();
		$before = $this->TriggerOid('probe_wait');
		$this->Pdo->exec('CREATE TABLE probe_other (id int CONSTRAINT probe_wait CHECK (id > 0))');
		$this->AssertRefused(fn () => $this->Pass(), 'probe_wait');
		$this->assertSame($before, $this->TriggerOid('probe_wait'));
	}

	public function testForeignKeyTriggersStayInternal(): void
	{
		$this->Pdo->exec('CREATE TABLE probe_parent (id integer PRIMARY KEY); ALTER TABLE probe_input ADD FOREIGN KEY (id) REFERENCES probe_parent(id)');
		$name = $this->Scalar("SELECT tgname FROM pg_trigger WHERE tgrelid = 'probe_input'::regclass AND tgisinternal ORDER BY oid LIMIT 1");
		$before = $this->TriggerOid($name);
		$this->Write("triggers/probe_input/$name.sql", $this->Trigger(true, '"' . $name . '"'));
		$this->AssertRefused(fn () => $this->Pass(), $name);
		$this->assertSame($before, $this->TriggerOid($name));
	}

	public function testRefusesReplacementWhenTheTableHasChangedOwner(): void
	{
		$this->Write(self::LATER, $this->Trigger(true, 'probe_wait'));
		$this->Pass();
		$admin = $this->Database->AsAdmin();
		$admin->exec('ALTER TABLE probe_input OWNER TO CURRENT_USER');
		$before = $this->TriggerOid('probe_wait');
		$this->Write(self::LATER, $this->Trigger(false, 'probe_wait'));
		$this->AssertRefused(fn () => $this->Pass(), 'probe_wait');
		$this->assertSame($before, $this->TriggerOid('probe_wait'));
	}

	public function testRetainedConstraintPinKeepsItsFiringStateAcrossFunctionReplacement(): void
	{
		$this->Write(self::LATER, $this->Trigger(true, 'probe_wait'));
		$this->Pass();
		$this->Pdo->exec('ALTER TABLE probe_input ENABLE ALWAYS TRIGGER probe_wait');
		$this->Pin('probe_wait');
		$before = $this->TriggerOid('probe_wait');
		$this->Database->AsAdmin()->exec('ALTER FUNCTION probe_record() OWNER TO CURRENT_USER');

		$this->Pass();
		$after = $this->TriggerOid('probe_wait');
		$this->assertNotSame($before, $after);
		$this->assertTrue($this->Scalar("SELECT tgconstraint <> 0 AND tgenabled = 'A' FROM pg_trigger WHERE oid = $after"));
		$this->assertSame(1, $this->Scalar("SELECT count(*) FROM schema_pins WHERE name = 'probe_input/probe_wait'"));
	}

	public function testARejectedPinRestoreCannotFallBackToTheSourceFile(): void
	{
		$this->Write(self::LATER, $this->Trigger(true, 'probe_wait'));
		$this->Pass();
		$this->Pdo->exec('ALTER TABLE probe_input ENABLE ALWAYS TRIGGER probe_wait');
		$this->Pin('probe_wait');
		$before = $this->TriggerOid('probe_wait');
		$this->Database->AsAdmin()->exec(<<<'SQL'
			ALTER FUNCTION probe_record() OWNER TO CURRENT_USER;
			CREATE SCHEMA probe_watch;
			CREATE FUNCTION probe_watch.reject_enable() RETURNS event_trigger LANGUAGE plpgsql AS $$
			BEGIN RAISE EXCEPTION 'cannot restore the firing mode'; END $$;
			CREATE EVENT TRIGGER probe_watch_mode ON ddl_command_start WHEN TAG IN ('ALTER TABLE') EXECUTE FUNCTION probe_watch.reject_enable();
			SQL);
		$this->AssertRefused(fn () => $this->Pass(), 'Cannot restore the retained pin');
		$this->assertSame($before, $this->TriggerOid('probe_wait'));
		$this->assertSame('A', $this->Scalar("SELECT tgenabled FROM pg_trigger WHERE oid = $before"));
		$this->assertArrayHasKey('trigger:probe_input/probe_wait', SchemaState::Pins($this->Pdo));
	}

	public function testRefusesAGapOrDoubleFireFromARetainedPinBeforeDroppingItsDependency(): void
	{
		$this->WritePair();
		$this->Pass();
		$this->Pdo->exec($this->Trigger(false, 'probe_now', 'NEW.marked IS TRUE'));
		$this->Pin('probe_now');
		$this->Database->AsAdmin()->exec('ALTER FUNCTION probe_record() OWNER TO CURRENT_USER');

		// A sequence survives a transaction rollback, revealing any attempted DROP TRIGGER.
		$this->Pdo->exec('CREATE SEQUENCE probe_trigger_drops');
		$this->Database->AsAdmin()->exec(<<<'SQL'
			CREATE SCHEMA probe_watch;
			CREATE FUNCTION probe_watch.record_drop() RETURNS event_trigger LANGUAGE plpgsql AS $$
			BEGIN PERFORM nextval('public.probe_trigger_drops'); END $$;
			CREATE EVENT TRIGGER probe_watch_drops ON sql_drop WHEN TAG IN ('DROP TRIGGER') EXECUTE FUNCTION probe_watch.record_drop();
			SQL);
		$this->AssertRefused(fn () => $this->Pass(), 'probe_now');
		$this->assertFalse($this->Scalar('SELECT is_called FROM probe_trigger_drops'));
		$this->assertSame(1, $this->Scalar("SELECT count(*) FROM schema_pins WHERE name = 'probe_input/probe_now'"));

		$this->Write(self::NOW, $this->Read(self::NOW) . "\n-- supply the fix");
		$this->Pass();
		$this->assertSame(0, $this->Scalar("SELECT count(*) FROM schema_pins WHERE name = 'probe_input/probe_now'"));
		$this->AssertPairFires();
	}

	public static function BeforeRemoval(): array
	{
		return ['installed' => ['installed'], 'missing' => ['missing'], 'replaced with ordinary' => ['ordinary'], 'different function' => ['regrouped']];
	}

	#[DataProvider('BeforeRemoval')]
	public function testPartialRemovalIsRefusedEvenForAnAllowedDowngrade(string $state): void
	{
		$this->WritePair();
		$this->Pass('99.0.2');
		if ($state === 'regrouped')
		{
			$this->Write('functions/probe_new.sql', str_replace('probe_record', 'probe_new', $this->Read('functions/probe_record.sql')));
			$this->Write(self::NOW, str_replace('probe_record', 'probe_new', $this->Read(self::NOW)));
		}
		elseif ($state !== 'installed')
		{
			$this->Pdo->exec('DROP TRIGGER probe_wait ON probe_input');
			if ($state === 'ordinary')
			{
				$this->Pdo->exec($this->Trigger(false, 'probe_wait'));
			}
		}
		$this->Remove(self::LATER, 'trigger:probe_input/probe_wait 99.0.1');
		$downgrade = new ReleaseOptions(AllowObjectDowngrade: true);
		$image = new ImageKey('99.0.1');
		$this->AssertRefused(fn () => $this->Release($downgrade, $image), 'probe_now');
		$this->assertSame(1, $this->Scalar("SELECT count(*) FROM schema_objects WHERE name = 'probe_input/probe_wait'"));
		if ($state === 'installed')
		{
			$this->AssertPairFires();
		}

		$this->Write(self::NOW, $this->Trigger(false, 'probe_now'));
		$this->assertFalse($this->Release($downgrade, $image));
		$this->assertFalse($this->TriggerOid('probe_wait'));
		$this->Pdo->exec('INSERT INTO probe_input VALUES (1, false), (2, true), (3, NULL)');
		$this->assertSame([1, 2, 3], $this->Column('SELECT id FROM probe_fired ORDER BY id'));
	}

	public function testAFailedPassCanRetryWithAPinnedTriggerAndALaterTable(): void
	{
		$this->Write(self::LATER, $this->Trigger(true, 'probe_wait'));
		$this->Pass();
		$this->Pdo->exec("COMMENT ON TRIGGER probe_wait ON probe_input IS 'keep ''this''; comment'");
		$this->Pdo->exec('ALTER TABLE probe_input ENABLE REPLICA TRIGGER probe_wait');
		$this->Pin('probe_wait');
		$pin = SchemaState::Pins($this->Pdo)['trigger:probe_input/probe_wait'];
		$this->Database->AsAdmin()->exec('ALTER FUNCTION probe_record() OWNER TO CURRENT_USER');

		// The second trigger comes after the pinned one in the pass, but its table needs another batch.
		$this->Migration($this->Last + 1, "-- @alters none\nSELECT 1;");
		$this->Migration($this->Last + 2, "-- @alters probe_new\nCREATE TABLE probe_new (id integer);");
		$this->Write('triggers/probe_new/probe_delayed.sql', str_replace('ON probe_input', 'ON probe_new', $this->Trigger(true, 'probe_delayed')));
		$this->assertTrue($this->Release(new ReleaseOptions(Batched: true), new ImageKey('99.0.1')));
		$this->AssertReported('batch committed: migration ' . ($this->Last + 1) . ', ' . ($this->Last + 2) . ' and the managed objects');
		$this->assertSame($pin, SchemaState::Pins($this->Pdo)['trigger:probe_input/probe_wait']);
		$oid = $this->TriggerOid('probe_wait');
		$this->assertSame('R', $this->Scalar("SELECT tgenabled FROM pg_trigger WHERE oid = $oid"));
		$this->assertSame("keep 'this'; comment", $this->Scalar("SELECT obj_description($oid, 'pg_trigger')"));
		$this->assertSame([], $this->Pass());
	}

	public function testPairComparisonKeepsTheSettingNameAndRejectsVolatileConditions(): void
	{
		// The two WHEN expressions run separately. Alternating results would fire both.
		$this->Pdo->exec('CREATE SEQUENCE probe_pick');
		$this->WritePair("nextval('probe_pick') % 2 = 0");
		$this->AssertRefused(fn () => $this->Pass(), 'probe_');

		$this->Pdo->exec('ALTER TABLE probe_input ADD COLUMN name text');
		$this->WritePair("NULLIF(current_setting('probe.target', true), '') = NEW.name");
		$this->Write(self::NOW, str_replace('probe.target', 'probe.other', $this->Read(self::NOW)));
		$this->AssertRefused(fn () => $this->Pass(), 'probe_');
		$this->assertFalse($this->TriggerOid('probe_wait'));

		$this->WritePair("NULLIF(current_setting('probe.target', true), '') = NEW.name");
		$this->Pass();
		$this->Pdo->beginTransaction();
		try
		{
			$this->Pdo->exec("SET LOCAL probe.target = ''; SET CONSTRAINTS ALL DEFERRED");
			$this->Pdo->exec("INSERT INTO probe_input (id, name) VALUES (4, '')");
			$this->assertSame([4], $this->Column('SELECT id FROM probe_fired'));
			$this->Pdo->exec("SET LOCAL probe.target = 'Scoop'");
			$this->Pdo->exec("INSERT INTO probe_input (id, name) VALUES (1, 'Scoop'), (2, 'scoop'), (3, NULL)");
			$this->assertSame([2, 3, 4], $this->Column('SELECT id FROM probe_fired ORDER BY id'));
			$this->Pdo->exec('SET CONSTRAINTS probe_wait IMMEDIATE');
			$this->assertSame([1, 2, 3, 4], $this->Column('SELECT id FROM probe_fired ORDER BY id'));
		}
		finally
		{
			$this->Pdo->rollBack();
		}
	}

	public function testAnUnrelatedUpdatePinSurvivesOnTheSameTable(): void
	{
		$this->WritePair();
		$this->Write('functions/probe_update.sql', str_replace('probe_record', 'probe_update', $this->Read('functions/probe_record.sql')));
		$this->Write('triggers/probe_input/probe_update.sql', str_replace(['AFTER INSERT', 'probe_record'], ['AFTER UPDATE', 'probe_update'], $this->Trigger(false, 'probe_update')));
		$this->Pass();
		$this->Pdo->exec('ALTER TABLE probe_input DISABLE TRIGGER probe_update');
		$this->Pin('probe_update');
		$this->assertSame([], $this->Pass());
		$this->assertSame('D', $this->Scalar("SELECT tgenabled FROM pg_trigger WHERE tgname = 'probe_update'"));
		$this->AssertPairFires();
	}

	public function testConstraintTriggersRequireAnOrdinaryTable(): void
	{
		$this->Pdo->exec('DROP TABLE probe_input; CREATE TABLE probe_input (id integer) PARTITION BY RANGE (id)');
		$this->Write(self::LATER, $this->Trigger(true, 'probe_wait'));
		$this->AssertRefused(fn () => $this->Pass(), 'probe_wait');
	}

	public function testAMissingConstraintCannotBeReplacedWithASecondOrdinaryPath(): void
	{
		$this->WritePair();
		$this->Pass();
		$this->Pdo->exec('DROP TRIGGER probe_wait ON probe_input');
		$this->Write(self::LATER, $this->Trigger(false, 'probe_wait'));
		$this->AssertRefused(fn () => $this->Pass(), 'probe_now');
		$this->Write(self::NOW, $this->Trigger(false, 'probe_now'));
		$this->AssertRefused(fn () => $this->Pass(), 'probe_now');
		$this->Write(self::LATER, str_replace('AFTER INSERT', 'AFTER INSERT OR UPDATE', $this->Read(self::LATER)));
		$this->AssertRefused(fn () => $this->Pass(), 'probe_now');
		$this->assertFalse($this->TriggerOid('probe_wait'));
	}

	public function testASingleOrdinaryTriggerCanStillHandleUpdatesWhenRepaired(): void
	{
		$both = str_replace('AFTER INSERT', 'AFTER INSERT OR UPDATE', $this->Trigger(false, 'probe_now'));
		$this->Write(self::NOW, $both);
		$this->Pass();
		$this->Pdo->exec('DROP TRIGGER probe_now ON probe_input');
		$this->Write(self::NOW, $both . "\n-- revised source");
		$this->assertSame(['trigger:probe_input/probe_now'], $this->Pass());
		$this->Pdo->exec('INSERT INTO probe_input VALUES (1, true); UPDATE probe_input SET id = 2');
		$this->assertSame([1, 2], $this->Column('SELECT id FROM probe_fired ORDER BY id'));
	}

	public function testAPinRefusesUnverifiablePeerOrDependencyChangesAndExpiresOnDrift(): void
	{
		$this->WritePair();
		$this->Pass();
		$this->Pin('probe_now');
		$this->Write(self::LATER, 'invalid trigger statement');
		$this->AssertRefused(fn () => $this->Pass(), 'probe_wait');
		$this->Write(self::LATER, $this->Trigger(true, 'probe_wait', '(NOT NEW.marked) IS TRUE'));
		$this->AssertRefused(fn () => $this->Pass(), 'probe_now');
		$this->WritePair();

		$this->Database->AsAdmin()->exec('ALTER FUNCTION probe_record() OWNER TO CURRENT_USER');
		$this->Write('functions/probe_record.sql', $this->Read('functions/probe_record.sql') . "\n-- changed dependency");
		$this->AssertRefused(fn () => $this->Pass(), 'probe_now');
		$this->AssertPairFires();

		$this->Pdo->exec('ALTER TABLE probe_input DISABLE TRIGGER probe_now');
		$this->Pass();
		$this->assertSame([], SchemaState::Pins($this->Pdo));
		$this->AssertPairFires();
	}
}
