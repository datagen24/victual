<?php

namespace Victual\Tests\Pgsql;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Victual\Services\Database\Schema\ImageKey;
use Victual\Services\Database\Schema\ManagedSchema;
use Victual\Services\Database\Schema\ReleaseRunner;
use Victual\Services\Database\Schema\RoleNames;
use Victual\Services\Database\Schema\SchemaReleaseException;
use Victual\Services\Database\Schema\SqlText;
use Victual\Services\DatabaseMigrationService;
use Victual\Tests\Support\Subprocess;

/**
 * Reading db/pgsql/schema/, and what the two checkers refuse in it and in the numbered migrations
 * (ADR-0060 decisions 1, 2 and 8). Needs no database.
 */
class ManagedSchemaFilesTest extends TestCase
{
	private string $Root;

	private const CONSTRAINT_TRIGGER = 'CREATE CONSTRAINT TRIGGER x AFTER INSERT ON t DEFERRABLE INITIALLY IMMEDIATE FOR EACH ROW EXECUTE FUNCTION probe();';

	/** The number after the last real migration, for the test's own */
	private int $Next;

	protected function setUp(): void
	{
		$this->Root = sys_get_temp_dir() . '/victual_files_' . bin2hex(random_bytes(6));
		mkdir($this->Root . '/db/pgsql/schema/functions', 0700, true);
		mkdir($this->Root . '/migrations', 0700, true);
		symlink(VICTUAL_ROOT_PATH . '/packages', $this->Root . '/packages');

		foreach (glob(VICTUAL_ROOT_PATH . '/migrations/*') as $file)
		{
			symlink($file, $this->Root . '/migrations/' . basename($file));
		}

		$numbers = array_map(fn ($file) => (int)basename($file), glob(VICTUAL_ROOT_PATH . '/migrations/[0-9]*'));
		$this->Next = 1 + max(array_diff($numbers, [DatabaseMigrationService::EMERGENCY_MIGRATION_ID, DatabaseMigrationService::DOALWAYS_MIGRATION_ID]));

		$this->Write('db/pgsql/schema/functions/probe.sql', 'CREATE OR REPLACE FUNCTION probe() RETURNS integer LANGUAGE sql AS $$ SELECT 1 $$;');
	}

	protected function tearDown(): void
	{
		exec('rm -rf ' . escapeshellarg($this->Root));
	}

	private function Write(string $file, string $text): void
	{
		$path = $this->Root . '/' . $file;
		@mkdir(dirname($path), 0700, true);

		// The real migrations are linked here. Writing through a link would change the real file.
		if (is_link($path))
		{
			unlink($path);
		}

		file_put_contents($path, $text);
	}

	/** @return array{0: int, 1: string} */
	private function Check(string $script, string ...$arguments): array
	{
		$finished = Subprocess::Completed(Subprocess::run([PHP_BINARY, VICTUAL_ROOT_PATH . '/.devtools/pgsql/' . $script, ...$arguments], ['VICTUAL_ROOT' => $this->Root] + getenv()));

		return [$finished['exit'], $finished['stdout'] . $finished['stderr']];
	}

	/** @return array<string, array{0: string, 1: string, 2: string}> path below schema/, text, what the checker says */
	public static function BadFiles(): array
	{
		$definer = "-- @owner: {{role:stock_owner}}\nCREATE OR REPLACE FUNCTION f() RETURNS integer LANGUAGE sql SECURITY DEFINER %s AS \$\$ SELECT 1 \$\$;";

		return [
			'another name' => ['views/a.sql', 'CREATE OR REPLACE VIEW b AS SELECT 1 AS one;', 'views/a.sql defines "b" and is named for "a"'],
			'another table' => ['triggers/t/x.sql', 'CREATE OR REPLACE TRIGGER x AFTER INSERT ON u FOR EACH ROW EXECUTE FUNCTION probe();', 'defines "u/x" and is named for "t/x"'],
			'not replaceable' => ['views/a.sql', 'CREATE VIEW a AS SELECT 1 AS one;', 'does not start with "CREATE OR REPLACE VIEW"'],
			'a second definition' => ['functions/f.sql', "CREATE OR REPLACE FUNCTION f() RETURNS integer LANGUAGE sql AS 'SELECT 1'; CREATE OR REPLACE FUNCTION f(a integer) RETURNS integer LANGUAGE sql AS 'SELECT 1';", 'holds a second statement that is not a GRANT'],
			'nothing' => ['views/a.sql', '-- only a comment', 'holds no statement'],
			'a cycle' => ['views/a.sql', "-- @depends: a\nCREATE OR REPLACE VIEW a AS SELECT 1 AS one;", 'The @depends headers form a cycle: a -> a'],
			'an unknown dependency' => ['views/a.sql', "-- @depends: ghost\nCREATE OR REPLACE VIEW a AS SELECT 1 AS one;", 'names ghost in its "@depends" header, which has no file'],
			'a reconciler that never runs' => ['reconcilers/r.sql', 'SELECT 1;', 'reconcilers/r.sql has no "-- @depends:" header'],
			'a definer without a search_path' => ['functions/f.sql', sprintf($definer, ''), 'does not set a search_path of trusted schemas'],
			'a definer whose path does not end in pg_temp' => ['functions/f.sql', sprintf($definer, 'SET search_path = pg_temp, pg_catalog'), 'does not set a search_path of trusted schemas'],
			'a definer with an untrusted schema' => ['functions/f.sql', sprintf($definer, 'SET search_path = pg_catalog, elsewhere, pg_temp'), 'does not set a search_path of trusted schemas'],
			'a definer without an owner' => ['functions/f.sql', "CREATE OR REPLACE FUNCTION f() RETURNS integer LANGUAGE sql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS 'SELECT 1';", 'is SECURITY DEFINER and has no "-- @owner:'],
			'an owner that is no owner role' => ['functions/f.sql', str_replace('stock_owner', 'migrate', sprintf($definer, 'SET search_path = pg_catalog, pg_temp')), 'names "migrate" as its owner'],
			'a spelled role' => ['views/a.sql', 'CREATE OR REPLACE VIEW a AS SELECT 1 AS one; GRANT SELECT ON a TO reporting;', 'names the role "reporting" in a GRANT'],
			'a spelled default role' => ['functions/f.sql', "CREATE OR REPLACE FUNCTION f() RETURNS boolean LANGUAGE sql AS \$\$ SELECT current_user = 'victual_app' \$\$;", 'spells the role name "victual_app"; write {{role:app}}'],
			'an unknown placeholder' => ['views/a.sql', 'CREATE OR REPLACE VIEW a AS SELECT 1 AS one; GRANT SELECT ON a TO {{role:nobody}};', 'has the placeholder {{role:nobody}}, which names no role'],
			'a grant to everybody' => ['functions/f.sql', "CREATE OR REPLACE FUNCTION f() RETURNS integer LANGUAGE sql AS 'SELECT 1'; GRANT EXECUTE ON FUNCTION f() TO PUBLIC;", 'grants to PUBLIC'],
			'a file nothing reads' => ['views/old/a.sql', 'CREATE OR REPLACE VIEW a AS SELECT 1 AS one;', 'views/old/a.sql is not where the runner looks'],
			'a tombstone with a file' => ['removed.list', "function:probe 1.0.0\n", 'function:probe has a line in'],
			'a tombstone without a release' => ['removed.list', "view:gone\n", 'is not "<kind>:<name> <release>"']
		];
	}

	#[DataProvider('BadFiles')]
	public function testTheFileCheckerRefuses(string $file, string $text, string $message): void
	{
		$this->Write('db/pgsql/schema/' . $file, $text);
		[$exit, $output] = $this->Check('check-schema-files.php');
		$this->assertSame(1, $exit, $output);
		$this->assertStringContainsString($message, $output);
	}

	/** @return array<string, array{string, string}> */
	public static function InvalidConstraintTriggers(): array
	{
		$trigger = self::CONSTRAINT_TRIGGER;
		$comment = " COMMENT ON TRIGGER x ON t IS 'one; comment';";

		return [
			'ordinary trigger without OR REPLACE' => [str_replace('CONSTRAINT ', '', $trigger), 'CREATE OR REPLACE TRIGGER'],
			'replace constraint trigger' => [str_replace('CREATE ', 'CREATE OR REPLACE ', $trigger), 'CREATE OR REPLACE TRIGGER'],
			'wrong trigger' => [str_replace('TRIGGER x', 'TRIGGER y', $trigger), 'defines "t/y" and is named for "t/x"'],
			'wrong table' => [str_replace('ON t', 'ON u', $trigger), 'defines "u/x" and is named for "t/x"'],
			'before insert' => [str_replace('AFTER', 'BEFORE', $trigger), 'AFTER INSERT'],
			'update only' => [str_replace('AFTER INSERT', 'AFTER UPDATE', $trigger), 'AFTER INSERT'],
			'another event' => [str_replace('INSERT', 'INSERT OR DELETE', $trigger), 'AFTER INSERT'],
			'not deferrable' => [str_replace('DEFERRABLE', 'NOT DEFERRABLE', $trigger), 'DEFERRABLE INITIALLY IMMEDIATE'],
			'initially deferred' => [str_replace('IMMEDIATE', 'DEFERRED', $trigger), 'DEFERRABLE INITIALLY IMMEDIATE'],
			'implicit timing' => [str_replace('INITIALLY IMMEDIATE ', '', $trigger), 'DEFERRABLE INITIALLY IMMEDIATE'],
			'deferrability only in a comment' => [str_replace('DEFERRABLE INITIALLY IMMEDIATE', '/* DEFERRABLE INITIALLY IMMEDIATE */', $trigger), 'DEFERRABLE INITIALLY IMMEDIATE'],
			'per statement' => [str_replace('FOR EACH ROW', 'FOR EACH STATEMENT', $trigger), 'FOR EACH ROW'],
			'per row only in a literal' => [str_replace('FOR EACH ROW EXECUTE FUNCTION probe()', "EXECUTE FUNCTION probe('FOR EACH ROW')", $trigger), 'FOR EACH ROW'],
			'comment on another trigger' => [$trigger . str_replace('TRIGGER x', 'TRIGGER y', $comment), 'COMMENT ON TRIGGER'],
			'comment on another table' => [$trigger . str_replace('ON t IS', 'ON u IS', $comment), 'COMMENT ON TRIGGER'],
			'comment on another kind' => [$trigger . " COMMENT ON TABLE t IS 'other';", 'COMMENT ON TRIGGER'],
			'two comments' => [$trigger . $comment . $comment, 'COMMENT ON TRIGGER'],
			'grant' => [$trigger . ' GRANT SELECT ON t TO {{role:app}};', 'COMMENT ON TRIGGER'],
			'revoke' => [$trigger . ' REVOKE ALL ON t FROM PUBLIC;', 'COMMENT ON TRIGGER'],
			'extra definition' => [$trigger . $trigger, 'COMMENT ON TRIGGER'],
			'unknown dependency' => ["-- @depends: missing\n" . $trigger, 'names missing in its "@depends" header']
		];
	}

	#[DataProvider('InvalidConstraintTriggers')]
	public function testTheFileCheckerRefusesInvalidTriggerDefinitions(string $sql, string $message): void
	{
		$this->Write('db/pgsql/schema/triggers/t/x.sql', $sql);
		[$exit, $output] = $this->Check('check-schema-files.php');
		$this->assertSame(1, $exit, $output);
		$this->assertStringContainsString($message, $output);
	}

	public function testManagedConstraintNamesAreDistinctAcrossTablesInOneSchema(): void
	{
		$this->Write('db/pgsql/schema/triggers/t/x.sql', self::CONSTRAINT_TRIGGER);
		$this->Write('db/pgsql/schema/triggers/u/x.sql', str_replace('ON t', 'ON u', self::CONSTRAINT_TRIGGER));
		[$exit, $output] = $this->Check('check-schema-files.php');
		$this->assertSame(1, $exit, $output);
		$this->assertStringContainsString('Duplicate constraint trigger name', $output);
		$this->assertStringContainsString('t/x', $output);
		$this->assertStringContainsString('u/x', $output);
	}

	/** What the rules allow, in one tree: a definer, a grant, a comment, a quoted name and a tombstone. */
	public function testTheFileCheckerAcceptsAWellFormedTree(): void
	{
		$this->Write('db/pgsql/schema/functions/f.sql', "-- @owner: {{role:stock_owner}}\n/* no; statement */ CREATE OR REPLACE FUNCTION f(a text DEFAULT ';') RETURNS integer LANGUAGE sql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS \$x\$ SELECT 1; \$x\$;\nREVOKE ALL ON FUNCTION f(text) FROM PUBLIC;\nGRANT EXECUTE ON FUNCTION f(text) TO {{role:app}}, {{role:events_owner}};");
		$this->Write('db/pgsql/schema/views/a.sql', "-- @depends: probe\nCREATE OR REPLACE VIEW a AS SELECT probe() AS one; COMMENT ON VIEW a IS 'x';");
		$this->Write('db/pgsql/schema/triggers/t/T_Ins.sql', 'CREATE OR REPLACE TRIGGER "T_Ins" AFTER INSERT ON t FOR EACH ROW EXECUTE FUNCTION probe();');
		$this->Write('db/pgsql/schema/triggers/t/x.sql', self::CONSTRAINT_TRIGGER);
		$this->Write('db/pgsql/schema/triggers/test.T/Case_Ins.sql', <<<'SQL'
-- @depends: probe
CREATE CONSTRAINT TRIGGER "Case_Ins" AFTER INSERT ON test."T"
    DEFERRABLE INITIALLY IMMEDIATE FOR EACH ROW
    WHEN ((NEW.note <> 'quoted; text') IS TRUE) EXECUTE FUNCTION probe();
COMMENT ON TRIGGER "Case_Ins" ON test."T" IS 'a comment; with punctuation';
SQL);
		$this->Write('db/pgsql/schema/removed.list', "# a comment\n\nview:gone 1.0.0\n");
		[$exit, $output] = $this->Check('check-schema-files.php');
		$this->assertSame(0, $exit, $output);
	}

	/** A deleted file needs a line in removed.list, or the next release would refuse to run. */
	public function testTheFileCheckerFindsADeletionWithoutATombstone(): void
	{
		$git = 'git -C ' . escapeshellarg($this->Root) . ' -c user.name=test -c user.email=test@example.invalid -c core.hooksPath=/dev/null -c commit.gpgsign=false ';
		$this->Write('db/pgsql/schema/views/a.sql', 'CREATE OR REPLACE VIEW a AS SELECT 1 AS one;');
		exec($git . 'init -q && ' . $git . 'add db && ' . $git . 'commit -qm base', $output, $status);
		$this->assertSame(0, $status);
		unlink($this->Root . '/db/pgsql/schema/views/a.sql');

		[$exit, $output] = $this->Check('check-schema-files.php', '--base=HEAD');
		$this->assertSame(1, $exit);
		$this->assertStringContainsString('db/pgsql/schema/views/a.sql is gone since HEAD', $output);

		$this->Write('db/pgsql/schema/removed.list', "view:a 1.0.0\n");
		$this->assertSame(0, $this->Check('check-schema-files.php', '--base=HEAD')[0]);
	}

	/** @return array<string, array{0: string, 1: string|null}> the migration, what the checker says */
	public static function Migrations(): array
	{
		return [
			'allowed' => ["-- @alters t\n-- probe() is named in a comment only\nALTER TABLE t ADD COLUMN probe integer; UPDATE t SET note = 'probe()'; ALTER TABLE t DISABLE TRIGGER x; DROP FUNCTION probe();", null],
			'no header' => ['ALTER TABLE t ADD COLUMN a integer;', 'has no "@alters" header'],
			'a call' => ["-- @alters t\nUPDATE t SET a = probe();", 'names the function probe'],
			'a call in a block' => ["-- @alters t\nDO \$\$ BEGIN PERFORM probe(); END \$\$;", 'names the function probe'],
			'a definition' => ["-- @alters none\nCREATE OR REPLACE FUNCTION probe() RETURNS integer LANGUAGE sql AS 'SELECT 2';", 'names the function probe'],
			'a view' => ["-- @alters t\nINSERT INTO t SELECT * FROM probe_view;", 'names the view probe_view'],
			'a trigger' => ["-- @alters t\nCREATE TRIGGER x AFTER INSERT ON t FOR EACH ROW EXECUTE FUNCTION other();", 'creates the trigger x on t'],
			'a managed constraint trigger' => ["-- @alters t\nCREATE CONSTRAINT TRIGGER x AFTER INSERT ON t DEFERRABLE INITIALLY IMMEDIATE FOR EACH ROW EXECUTE FUNCTION other();", 'creates the trigger x on t'],
			'a public-qualified managed constraint trigger' => ['-- @alters t' . "\n" . 'CREATE CONSTRAINT TRIGGER "x" AFTER INSERT ON "public"."t" DEFERRABLE INITIALLY IMMEDIATE FOR EACH ROW EXECUTE FUNCTION other();', 'creates the trigger x on t'],
			'a managed constraint trigger in another schema' => ['-- @alters none' . "\n" . 'CREATE CONSTRAINT TRIGGER "X$1" AFTER INSERT ON "area"."T$2" DEFERRABLE INITIALLY IMMEDIATE FOR EACH ROW EXECUTE FUNCTION other();', 'creates the trigger X$1 on area.T$2'],
			'a managed trigger inside a migration block' => ['-- @alters t' . "\n" . 'DO $$ BEGIN CREATE CONSTRAINT TRIGGER x AFTER INSERT ON t DEFERRABLE INITIALLY IMMEDIATE FOR EACH ROW EXECUTE FUNCTION other(); END $$;', 'creates the trigger x on t'],
			'a managed trigger inside a single-quoted block' => ["-- @alters t\nDO 'BEGIN CREATE CONSTRAINT TRIGGER x AFTER INSERT ON t DEFERRABLE INITIALLY IMMEDIATE FOR EACH ROW EXECUTE FUNCTION other(); END';", 'creates the trigger x on t'],
			'quoted data inside a single-quoted block' => ["-- @alters none\nDO LANGUAGE plpgsql 'BEGIN PERFORM ''CREATE CONSTRAINT TRIGGER x AFTER INSERT ON t''; END';", null],
			'quoted data inside a dollar-quoted block' => ['-- @alters none' . "\n" . 'DO $body$ BEGIN PERFORM $text$CREATE CONSTRAINT TRIGGER x AFTER INSERT ON t$text$; END $body$ LANGUAGE plpgsql;', null],
			'executed trigger definition' => ['-- @alters t' . "\n" . 'DO $$ BEGIN EXECUTE $q$CREATE CONSTRAINT TRIGGER x AFTER INSERT ON t DEFERRABLE INITIALLY IMMEDIATE FOR EACH ROW EXECUTE FUNCTION other()$q$; END $$;', 'creates the trigger x on t'],
			'executed view query' => ['-- @alters none' . "\n" . 'DO $$ BEGIN EXECUTE $q$SELECT * FROM probe_view$q$; END $$;', 'names the view probe_view'],
			'an escaped command in a block' => ["-- @alters t\nDO \$\$ BEGIN EXECUTE E'CREATE CONSTRAINT TRIGGER x AFTER INSERT ON t DEFERRABLE INITIALLY IMMEDIATE FOR EACH ROW EXECUTE FUNCTION other()'; END \$\$;", 'use a dollar-quoted or standard single-quoted DO body'],
			'a block using escape-string syntax' => ["-- @alters none\nDO E'BEGIN PERFORM 1; END';", 'use a dollar-quoted or standard single-quoted DO body'],
			'trigger definition in quoted data' => ['-- @alters t' . "\n" . 'INSERT INTO t (note) VALUES ($$CREATE CONSTRAINT TRIGGER x AFTER INSERT ON t$$);', null],
			'an index built concurrently' => ["-- @alters t\nCREATE INDEX CONCURRENTLY i ON t (a);", 'uses CONCURRENTLY, which cannot run in the release\'s transaction'],
			'a vacuum' => ["-- @alters none\nVACUUM t;", 'uses VACUUM'],
			'a commit' => ["-- @alters none\nCOMMIT;", 'uses a transaction command']
		];
	}

	#[DataProvider('Migrations')]
	public function testTheMigrationCheckerAboveTheCutover(string $sql, ?string $message): void
	{
		$this->Write('db/pgsql/schema/views/probe_view.sql', 'CREATE OR REPLACE VIEW probe_view AS SELECT 1 AS one;');
		$this->Write('db/pgsql/schema/triggers/t/x.sql', 'CREATE OR REPLACE TRIGGER x AFTER INSERT ON t FOR EACH ROW EXECUTE FUNCTION probe();');
		$this->Write('db/pgsql/schema/triggers/area.T$2/X$1.sql', 'CREATE CONSTRAINT TRIGGER "X$1" AFTER INSERT ON area."T$2" DEFERRABLE INITIALLY IMMEDIATE FOR EACH ROW EXECUTE FUNCTION probe();');
		$this->Write('migrations/0' . $this->Next . '.pgsql.sql', "-- @engine-exclusive\n" . $sql);
		$reservations = file_get_contents($this->Root . '/migrations/RESERVATIONS.md');
		$this->Write('migrations/RESERVATIONS.md', $reservations . "\n| 0{$this->Next} | a test | in this tree |\n");

		[$exit, $output] = $this->Check('check-migrations.php');
		$this->assertSame($message === null ? 0 : 1, $exit, $output);
		$this->assertStringContainsString($message ?? 'MIGRATION NUMBERING OK', $output);
	}

	/** A migration on a table whose trigger reads a view that makes way is told so. */
	public function testTheMigrationCheckerNamesTriggersThatWouldFail(): void
	{
		$this->Write('db/pgsql/schema/views/probe_view.sql', 'CREATE OR REPLACE VIEW probe_view AS SELECT * FROM t;');
		$this->Write('db/pgsql/schema/functions/reader.sql', 'CREATE OR REPLACE FUNCTION reader() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN PERFORM 1 FROM probe_view; RETURN NEW; END $$;');
		$this->Write('db/pgsql/schema/triggers/t/reads.sql', 'CREATE OR REPLACE TRIGGER reads AFTER INSERT ON t FOR EACH ROW EXECUTE FUNCTION reader();');
		$this->Write('db/pgsql/schema/triggers/t/guards.sql', 'CREATE OR REPLACE TRIGGER guards AFTER INSERT ON t FOR EACH ROW EXECUTE FUNCTION probe();');
		$this->Write('migrations/0' . $this->Next . '.pgsql.sql', "-- @alters t\nALTER TABLE t ADD COLUMN a integer;");
		$this->Write('migrations/post-commit/0400.sql', 'VACUUM t;');

		$output = $this->Check('check-migrations.php')[1];
		$this->assertStringContainsString("NOTE {$this->Next}: these triggers read a view this migration's \"@alters\" drops: t/reads. ", $output);
		$this->assertStringContainsString('migrations/post-commit/0400.sql does not carry the number of a migration', $output);
	}

	public function testStatementsAreSplitWhereSqlEndsThem(): void
	{
		$sql = "SELECT ';' ; -- ; \n SELECT \$a\$ ; \$b\$ ; \$a\$; /* ; /* ; */ */ SELECT E'\\'; ' ; SELECT \"a;b\" ; -- end";
		$this->assertCount(4, SqlText::Statements($sql));
		$this->assertSame([], SqlText::Statements("-- nothing\n/* here */ ;"));

		$this->expectExceptionMessage('Unterminated quote');
		SqlText::Statements("SELECT 'open");
	}

	public function testCodeKeepsBodiesAndDropsLiteralsAndComments(): void
	{
		$code = SqlText::Code("SELECT 'a_literal' -- a_comment\n, \$\$ in_a_body /* another */ \$\$, \"Quoted\"");
		$this->assertStringContainsString('in_a_body', $code);
		$this->assertStringContainsString('"Quoted"', $code);
		$this->assertStringNotContainsString('a_literal', $code);
		$this->assertStringNotContainsString('a_comment', $code);
		$this->assertStringNotContainsString('another', $code);
		$this->assertStringContainsString("'a''b'", SqlText::WithoutComments("SELECT 'a''b' -- c"));
	}

	public function testAlterHeaders(): void
	{
		$this->assertSame(['stock', 'stock_log', 'x'], ReleaseRunner::DeclaredTables("-- @alters stock, stock_log\n-- text\n-- @alters x\n"));
		$this->assertSame(['*'], ReleaseRunner::DeclaredTables("<?php\n// @alters *\n"));
		$this->assertSame([], ReleaseRunner::DeclaredTables("-- see the @alters header\n"));
	}

	public function testRoleNamesFollowThePrefixAndSingleOverrides(): void
	{
		$roles = new RoleNames('home_', ['app' => 'web', 'mqtt_publisher' => 'publish']);
		$this->assertCount(10, $roles->All());
		$this->assertSame('home_mqtt_publisher', (new RoleNames('home_'))->Get('mqtt_publisher'));
		$this->assertSame('GRANT x TO "publish"', $roles->Substitute('GRANT x TO {{role:mqtt_publisher}}'));
		$this->assertSame('home_stock_owner', $roles->Get('stock_owner'));
		$this->assertSame('web', $roles->Get('app'));
		$this->assertSame('GRANT x TO "web"', $roles->Substitute('GRANT x TO {{role:app}}'));
	}

	/** @return array<string, array{0: string, 1: array<string, string>, 2: string}> */
	public static function BadRoleNames(): array
	{
		return [
			'two purposes' => ['victual_', ['app' => 'same', 'migrate' => 'same'], 'configured for more than one purpose: migrate, app'],
			'publisher and app share a login' => ['home_', ['mqtt_publisher' => 'home_app'], 'configured for more than one purpose'],
			'reserved' => ['pg_', [], 'is not reserved by PostgreSQL'],
			'a quote' => ['victual_', ['app' => 'a"b'], 'cannot be the database role for "app"'],
			'too long' => [str_repeat('x', 60), [], 'at most 63 characters']
		];
	}

	/** @param array<string, string> $overrides */
	#[DataProvider('BadRoleNames')]
	public function testRoleNamesThatWouldNameAnotherRoleAreRefused(string $prefix, array $overrides, string $message): void
	{
		$this->expectException(SchemaReleaseException::class);
		$this->expectExceptionMessage($message);
		new RoleNames($prefix, $overrides);
	}

	/** The image build writes what the runner and the request-time check read. */
	public function testBuildInfoIsWrittenAndRead(): void
	{
		foreach (['bin', 'services/Database/Schema'] as $directory)
		{
			mkdir($this->Root . '/' . $directory, 0700, true);
		}

		copy(VICTUAL_ROOT_PATH . '/bin/victual-build-info', $this->Root . '/bin/victual-build-info');
		$this->Write('version.json', '{"Version": "1.2.3"}');
		$run = fn (string ...$arguments) => Subprocess::Completed(Subprocess::run([PHP_BINARY, $this->Root . '/bin/victual-build-info', ...$arguments], getenv()));

		$this->assertSame(2, $run('--revision', 'abc')['exit']);
		$this->assertNull(ImageKey::OfThisImage($this->Root)->CommitTime);
		$this->assertSame(0, $run('--revision', 'abc', '--commit-time', '1766900000')['exit']);

		$info = ImageKey::BuildInfo($this->Root);
		$this->assertSame(ManagedSchema::Load()->Digest(), $info['schema_digest']);
		$this->assertSame($info['schema_digest'], ManagedSchema::DigestOfFiles(ManagedSchema::DefaultPath()), 'what a request compares in a source checkout');
		$this->assertSame('1.2.3, committed 2025-12-28T05:33:20Z, revision abc', (string)ImageKey::OfThisImage($this->Root));
	}

	public function testVersionsAreOrdered(): void
	{
		$this->assertSame([0, 5, 5, 0], ImageKey::ParseVersion('v0.5.5-MVP'));
		$this->assertSame([0, 5, 5, 2], ImageKey::ParseVersion('0.5.5-hotfix2'));
		$this->assertNull(ImageKey::ParseVersion('0.5'));
	}

	public function testAnEmptyTreeIsRefused(): void
	{
		$this->expectExceptionMessage('No managed schema files were found');
		new ManagedSchema($this->Root . '/migrations');
	}
}
