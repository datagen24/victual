<?php

namespace Victual\Tests\Support;

use PDO;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Victual\Services\Database\Schema\ImageKey;
use Victual\Services\Database\Schema\ManagedSchema;
use Victual\Services\Database\Schema\ManagedSchemaPass;
use Victual\Services\Database\Schema\ReleaseOptions;
use Victual\Services\Database\Schema\ReleaseRunner;
use Victual\Services\DatabaseService;

/**
 * For tests of the migration runner's managed schema (ADR-0060): a migrated database per test,
 * copied from one that bin/victual-migrate built as the migrating role, and a copy of
 * db/pgsql/schema/ that the test may edit.
 *
 * Everything under test runs as the migrating role, never as a superuser, because what that role
 * may and may not do is half of what is being tested.
 */
abstract class ManagedSchemaTestCase extends TestCase
{
	private static ?ProvisionedDatabase $Template = null;

	protected ProvisionedDatabase $Database;
	protected PDO $Pdo;

	/** The test's own copy of db/pgsql/schema/ */
	protected string $Tree;

	/** The test's own numbered and post-commit migrations */
	protected string $Migrations;

	/** The last real migration. The test's own are numbered from the one after it. */
	protected int $Last;

	/** @var int[] The real migrations, which the database has */
	private array $Applied;

	/** @var array<int, array{0: string, 1: bool}> Each reported line, and whether it is a security event */
	protected array $Reported = [];

	public static function setUpBeforeClass(): void
	{
		self::$Template = new ProvisionedDatabase();
		[$exit, $output] = self::$Template->Migrate();
		self::assertSame(0, $exit, $output);
	}

	public static function tearDownAfterClass(): void
	{
		self::$Template->Drop();
		self::$Template = null;
	}

	protected function setUp(): void
	{
		$this->Database = new ProvisionedDatabase(self::$Template);
		$this->Pdo = $this->Database->AsRole('migrate');
		$this->Applied = $this->Column('SELECT migration FROM migrations WHERE migration > 255 ORDER BY migration');
		$this->Last = max($this->Applied);
		$this->Reported = [];
		$this->Tree = sys_get_temp_dir() . '/' . $this->Database->Name . '_tree';
		$this->Migrations = sys_get_temp_dir() . '/' . $this->Database->Name . '_migrations';
		mkdir($this->Migrations . '/post-commit', 0700, true);
		self::CopyDirectory(ManagedSchema::DefaultPath(), $this->Tree);
	}

	protected function tearDown(): void
	{
		(new ReflectionProperty(DatabaseService::class, 'DbConnectionRaw'))->setValue(null, null);
		unset($this->Pdo);
		$this->Database->Drop();
		self::RemoveDirectory($this->Tree);
		self::RemoveDirectory($this->Migrations);
	}

	/** Writes a managed file, e.g. Write('views/x.sql', ...). */
	protected function Write(string $file, string $sql): void
	{
		@mkdir(dirname($this->Tree . '/' . $file), 0700, true);
		file_put_contents($this->Tree . '/' . $file, $sql);
	}

	protected function Read(string $file): string
	{
		return file_get_contents($this->Tree . '/' . $file);
	}

	protected function Remove(string $file, ?string $tombstone = null): void
	{
		unlink($this->Tree . '/' . $file);

		if ($tombstone !== null)
		{
			file_put_contents($this->Tree . '/removed.list', $tombstone . "\n", FILE_APPEND);
		}
	}

	protected function Migration(int $number, string $sql): void
	{
		file_put_contents($this->Migrations . '/' . str_pad((string)$number, 4, '0', STR_PAD_LEFT) . '.pgsql.sql', $sql);
	}

	/**
	 * Applies the test's tree in one transaction.
	 *
	 * @return string[] keys of the objects applied
	 */
	protected function Pass(string $version = '99.0.0'): array
	{
		$this->Pdo->beginTransaction();

		try
		{
			$pass = new ManagedSchemaPass($this->Pdo, new ManagedSchema($this->Tree), $this->Database->Roles, new ImageKey($version), $this->Reporter());
			$applied = $pass->Run();
			$this->Pdo->commit();

			return $applied;
		}
		catch (\Throwable $ex)
		{
			$this->Pdo->rollBack();

			throw $ex;
		}
	}

	/** Runs a release: the test's own migrations on top of those the database has, then its tree. */
	protected function Release(?ReleaseOptions $options = null, ?ImageKey $image = null, ?callable $everyRun = null): ?bool
	{
		(new ReflectionProperty(DatabaseService::class, 'DbConnectionRaw'))->setValue(null, $this->Pdo);
		$service = DatabaseService::GetInstance();
		$files = array_fill_keys($this->Applied, '');

		foreach (glob($this->Migrations . '/*.sql') as $file)
		{
			$files[(int)basename($file)] = $file;
		}

		ksort($files);

		// Migrations 1 to 255 are the baseline, which GetMigrationFiles() never lists.
		$files += array_fill_keys(range(1, 255), '');

		$runner = new ReleaseRunner(
			$service,
			new ManagedSchema($this->Tree),
			$this->Database->Roles,
			$image ?? new ImageKey('99.0.0'),
			$options ?? new ReleaseOptions(),
			$files,
			function (int $number, string $file)
			{
				$this->Pdo->exec(file_get_contents($file));
				$this->Pdo->exec('INSERT INTO migrations (migration) VALUES (' . $number . ')');
			},
			$this->Reporter(),
			$this->Migrations . '/post-commit'
		);

		return $runner->Run($everyRun ?? fn () => null);
	}

	/** @return string[] every reported line, or only the security events */
	protected function Reports(bool $securityOnly = false): array
	{
		return array_column(array_filter($this->Reported, fn ($line) => !$securityOnly || $line[1]), 0);
	}

	protected function AssertReported(string $text, bool $securityOnly = false): void
	{
		$this->assertStringContainsString($text, implode("\n", $this->Reports($securityOnly)));
	}

	protected function Scalar(string $sql): mixed
	{
		return $this->Pdo->query($sql)->fetchColumn();
	}

	/** @return string[] */
	protected function Column(string $sql): array
	{
		return $this->Pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN);
	}

	/** Whether a role may execute a function, given as "name(argument types)"; "public" is everybody. */
	protected function MayExecute(string $role, string $function): bool
	{
		$name = $role === 'public' ? 'public' : $this->Database->Roles->Get($role);

		return $this->Scalar('SELECT has_function_privilege(' . $this->Pdo->quote($name) . ', ' . $this->Pdo->quote($function) . ", 'EXECUTE')");
	}

	private function Reporter(): callable
	{
		return function (string $message, bool $security)
		{
			$this->Reported[] = [$message, $security];
		};
	}

	private static function CopyDirectory(string $from, string $to): void
	{
		mkdir($to, 0700, true);

		foreach (new \FilesystemIterator($from) as $entry)
		{
			$entry->isDir() ? self::CopyDirectory($entry->getPathname(), $to . '/' . $entry->getBasename()) : copy($entry->getPathname(), $to . '/' . $entry->getBasename());
		}
	}

	private static function RemoveDirectory(string $path): void
	{
		foreach (new \FilesystemIterator($path) as $entry)
		{
			$entry->isDir() ? self::RemoveDirectory($entry->getPathname()) : unlink($entry->getPathname());
		}

		rmdir($path);
	}
}
