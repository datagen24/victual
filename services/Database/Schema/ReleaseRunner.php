<?php

namespace Victual\Services\Database\Schema;

use Victual\Services\DatabaseMigrationService;
use Victual\Services\DatabaseService;

/**
 * Runs one release over a database that has its baseline: the pending numbered migrations, then the
 * managed schema files, then whatever runs every time (ADR-0060 decision 4).
 *
 * Everything commits together where the server's lock table has room for it. Where it has not, the
 * release commits in batches behind a row in schema_release, and no instance serves a request until
 * the last batch removes that row.
 */
class ReleaseRunner
{
	private const HEADER_ALTERS = '/^(?:--|\/\/)[ \t]*@alters[ \t]+(.+)$/m';

	/** undefined_column, undefined_table, undefined_function, undefined_object (a type): a file is ahead of the tables so far. */
	private const NOT_YET = ['42703', '42P01', '42883', '42704'];

	private \PDO $Pdo;

	/** @var callable(string): void */
	private $Log;

	/** @var callable(string, bool): void */
	private $Report;

	private ManagedSchemaPass $Pass;

	/**
	 * @param array<int, string> $migrations Every numbered migration of this image, number => file, ascending
	 * @param callable(int, string): void $apply Runs one migration and records its number, in the open transaction
	 * @param callable(string, bool): void $report Receives each line of progress, and whether it is a security event
	 */
	public function __construct(
		private DatabaseService $Database,
		private ManagedSchema $Schema,
		private RoleNames $Roles,
		private ImageKey $Image,
		private ReleaseOptions $Options,
		private array $Migrations,
		private $Apply,
		callable $report,
		private string $PostCommitPath
	)
	{
		$this->Pdo = $Database->GetDbConnectionRaw();
		$this->Log = fn (string $message) => $report($message, false);
		$this->Report = $report;
		$this->Pass = new ManagedSchemaPass($this->Pdo, $Schema, $Roles, $Image, $report);
	}

	/**
	 * @param callable(): void $everyRun What runs on every start, inside the release's transaction
	 * @return bool|null Whether a numbered migration was applied; null when this image may not
	 *                   touch the database, which then stays as it is
	 */
	public function Run(callable $everyRun): ?bool
	{
		$applied = array_map('intval', $this->Pdo->query('SELECT migration FROM migrations WHERE migration > 0')->fetchAll(\PDO::FETCH_COLUMN));
		$unknown = array_diff($applied, array_keys($this->Migrations));

		// The newer image's instances may be serving: this one's files and its every-run steps
		// could undo what they rely on.
		if ($unknown !== [])
		{
			($this->Log)('Nothing was done: the database records migration ' . max($unknown) . ', which this build does not have. A newer version of Victual migrated it.');

			return null;
		}

		$pending = array_diff_key($this->Migrations, array_flip($applied));
		$managed = SchemaState::Exists($this->Pdo);
		$marker = ReleaseMarker::Read($this->Pdo);

		if ($managed && ($refusal = $this->DowngradeRefusal()) !== null)
		{
			($this->Log)('Nothing was done: the database holds the views, functions and triggers of another build, and ' . $refusal . '. '
				. 'To put this build\'s in place, run bin/victual-migrate --allow-object-downgrade.');

			return null;
		}

		RoleBinding::AssertProvisioned($this->Pdo, $this->Roles);

		if ($managed && ($opened = $this->Database->InTransaction(fn () => SchemaState::CloseRecords($this->Pdo, $this->Roles))) !== [])
		{
			($this->Report)('the application role could change the migration runner\'s records, and no longer can: ' . implode(', ', $opened) . '. A restored backup leaves it that way.', true);
		}

		$bindingChange = RoleBinding::Reconcile($this->Pdo, $this->Roles, $this->Options->RebindRoles);
		$objects = $managed && $bindingChange !== RoleBinding::REBIND ? $this->CountPendingObjects() : count($this->Schema->Objects());
		$work = $pending !== [] || $objects > 0 || $marker !== null || $bindingChange !== RoleBinding::UNCHANGED;

		if ($work)
		{
			RoleBinding::AssertCanMigrate($this->Pdo, $this->Roles);
		}

		if ($work && $this->ChooseBatches($pending, $objects, $marker))
		{
			$this->RunBatches($pending, $everyRun, $bindingChange);
		}
		else
		{
			$this->Database->InTransaction(function () use ($pending, $everyRun, $bindingChange, $work)
			{
				[$history, $current] = $this->AtCutover($pending);

				foreach ($history as $number => $file)
				{
					($this->Apply)($number, $file);
				}

				$dropped = $current === [] ? [] : $this->Pass->DropViewsOn($this->TablesAlteredBy($current));

				foreach ($current as $number => $file)
				{
					($this->Apply)($number, $file);
				}

				$this->Finish($dropped, $history !== [], $everyRun, $bindingChange);

				if ($work)
				{
					($this->Log)('locks held at the end of the transaction: ' . LockBudget::Held($this->Pdo));
				}
			});
		}

		// A restored dump can carry the principals of its server's transactions, under ids this server
		// has yet to use. A request only cleans up after its own connection.
		$this->Pdo->exec('SELECT victual_auth.sweep()');
		$this->RunPostCommitSteps();

		return $pending !== [];
	}

	/** Why this image's files may not replace those in the database, or null. */
	private function DowngradeRefusal(): ?string
	{
		$recorded = SchemaState::RecordedImage($this->Pdo);

		if ($recorded === null || $this->Options->AllowObjectDowngrade || SchemaState::Digest($this->Pdo) === $this->Schema->Digest())
		{
			return null;
		}

		return $this->Image->RefusalAgainst($recorded);
	}

	private function CountPendingObjects(): int
	{
		$recorded = SchemaState::Recorded($this->Pdo);
		$catalog = SchemaState::Catalog($this->Pdo);
		$count = count(array_diff_key($recorded, $this->Schema->Objects()));

		foreach ($this->Schema->Objects() as $key => $object)
		{
			$record = $recorded[$key] ?? null;
			$same = $record !== null && $record['source_sha256'] === $object->SourceHash($this->Roles)
				&& ($object->Kind === ManagedObject::RECONCILER || ($catalog[$key][0]['catalog_sha256'] ?? null) === $record['catalog_sha256']);
			$count += $same ? 0 : 1;
		}

		return $count;
	}

	/** @param array<int, string> $pending */
	private function ChooseBatches(array $pending, int $objects, ?array $marker): bool
	{
		$estimate = LockBudget::Estimate($this->Pdo, $pending, $objects);
		$capacity = LockBudget::Capacity($this->Pdo);
		$limit = (int)floor($capacity * LockBudget::MARGIN);
		$figures = sprintf('%d numbered migration(s), %d object(s), an estimated %d locks against a limit of %d (%d%% of the server\'s %d)',
			count($pending), $objects, $estimate, $limit, LockBudget::MARGIN * 100, $capacity);

		[$batched, $reason] = match (true)
		{
			$marker !== null => [true, 'the release started at ' . $marker['started_at'] . ' was interrupted and resumes from its last batch'],
			$this->Options->Batched => [true, 'batches were asked for'],
			$estimate > $limit => [true, 'the estimate is over the limit'],
			default => [false, 'the estimate is within the limit']
		};

		($this->Log)('mode: ' . ($batched ? 'guarded batches' : 'one transaction') . ' - ' . $reason . '; ' . $figures);

		return $batched;
	}

	/**
	 * One numbered migration per batch. Above the cut-over a batch also applies the managed files,
	 * and takes the next migration in as well when a file needs a table that one creates.
	 *
	 * @param array<int, string> $pending
	 */
	private function RunBatches(array $pending, callable $everyRun, string $bindingChange): void
	{
		$this->Database->InTransaction(function ()
		{
			ReleaseMarker::CreateTable($this->Pdo, $this->Roles);
			ReleaseMarker::Set($this->Pdo, $this->Image);
		});

		[$history, $current] = $this->AtCutover($pending);
		$restated = $history !== [];

		foreach ($history as $number => $file)
		{
			$this->Database->InTransaction(fn () => ($this->Apply)($number, $file));
			($this->Log)('batch committed: migration ' . $number);
		}

		while (count($current) > 0)
		{
			$numbers = [];

			$this->Database->InTransaction(function () use (&$current, &$numbers, $restated)
			{
				$dropped = [];

				do
				{
					$number = array_key_first($current);
					$file = $current[$number];
					unset($current[$number]);
					$numbers[] = $number;

					$dropped += $this->Pass->DropViewsOn($this->TablesAlteredBy([$number => $file]));
					($this->Apply)($number, $file);
				}
				while (!$this->TryPass($dropped, $restated, $current !== []));
			});

			($this->Log)('batch committed: migration ' . implode(', ', $numbers) . ' and the managed objects');
			$restated = false;
		}

		$this->Database->InTransaction(function () use ($everyRun, $restated, $bindingChange)
		{
			$this->Finish([], $restated, $everyRun, $bindingChange);
			ReleaseMarker::Clear($this->Pdo);
		});

		($this->Log)('last batch committed; the release is complete');
	}

	/** Runs the pass, or undoes it and returns false when a file has to wait for a later migration. */
	private function TryPass(array $dropped, bool $restated, bool $moreToCome): bool
	{
		$this->Pdo->exec('SAVEPOINT victual_release_pass');

		try
		{
			$this->Pass->Run($dropped, $restated);
		}
		catch (ManagedObjectException $ex)
		{
			if (!$moreToCome || !in_array($ex->SqlState, self::NOT_YET, true))
			{
				throw $ex;
			}

			$this->Pdo->exec('ROLLBACK TO SAVEPOINT victual_release_pass');

			return false;
		}

		$this->Pdo->exec('RELEASE SAVEPOINT victual_release_pass');

		return true;
	}

	/** @param array<string, true> $dropped */
	private function Finish(array $dropped, bool $restated, callable $everyRun, string $bindingChange): void
	{
		if ($bindingChange === RoleBinding::REBIND)
		{
			RoleBinding::MovePrivileges($this->Pdo, $this->Roles);
			RoleBinding::Write($this->Pdo, $this->Roles);
		}
		elseif ($bindingChange === RoleBinding::ADD_PUBLISHER)
		{
			$this->Pdo->prepare("INSERT INTO victual_auth.role_binding (purpose, role_name) VALUES ('mqtt_publisher', ?)")
				->execute([$this->Roles->Get('mqtt_publisher')]);
		}

		$applied = $this->Pass->Run($dropped, $restated, $bindingChange === RoleBinding::REBIND);

		if ($applied !== [])
		{
			($this->Log)('managed objects applied: ' . count($applied));
		}

		$everyRun();
	}

	/**
	 * @param array<int, string> $pending
	 * @return array{0: array<int, string>, 1: array<int, string>} Below the cut-over, and from it on
	 */
	private function AtCutover(array $pending): array
	{
		$history = array_filter($pending, fn ($number) => $number < DatabaseMigrationService::SCHEMA_OBJECTS_CUTOVER_MIGRATION_ID, ARRAY_FILTER_USE_KEY);

		return [$history, array_diff_key($pending, $history)];
	}

	/**
	 * @param array<int, string> $migrations
	 * @return string[]|null Null for "any table"
	 */
	private function TablesAlteredBy(array $migrations): ?array
	{
		$tables = [];

		foreach ($migrations as $number => $file)
		{
			$declared = self::DeclaredTables(file_get_contents($file));

			if ($declared === [])
			{
				throw new SchemaReleaseException('Migration ' . $number . ' has no "@alters" header, so the views on its tables cannot be found.');
			}

			if ($declared === ['*'])
			{
				return null;
			}

			array_push($tables, ...$declared);
		}

		return array_values(array_unique(array_diff($tables, ['none'])));
	}

	/**
	 * The @alters header of a migration: table names, "*" for any table, or "none".
	 *
	 * @return string[] Empty when there is no header
	 */
	public static function DeclaredTables(string $text): array
	{
		if (preg_match_all(self::HEADER_ALTERS, $text, $matches) === 0)
		{
			return [];
		}

		return array_values(array_unique(array_filter(array_map('trim', explode(',', implode(',', $matches[1]))), fn ($name) => $name !== '')));
	}

	/**
	 * Statements PostgreSQL refuses inside a transaction, from migrations/post-commit/NNNN.sql. Each
	 * file runs after the release has committed and is recorded when it has finished, so an
	 * interrupted one runs again.
	 */
	private function RunPostCommitSteps(): void
	{
		$files = glob($this->PostCommitPath . '/*.sql');

		if ($files === [] || $files === false)
		{
			return;
		}

		$done = array_map('intval', $this->Pdo->query('SELECT step FROM schema_post_commit_steps')->fetchAll(\PDO::FETCH_COLUMN));

		foreach ($files as $file)
		{
			$step = (int)basename($file, '.sql');

			if (in_array($step, $done, true))
			{
				continue;
			}

			foreach (SqlText::Statements(file_get_contents($file)) as $statement)
			{
				$this->Pdo->exec($statement);
			}

			$this->Pdo->prepare('INSERT INTO schema_post_commit_steps (step) VALUES (?)')->execute([$step]);
			($this->Log)('post-commit step ' . $step . ' finished');
		}
	}
}
