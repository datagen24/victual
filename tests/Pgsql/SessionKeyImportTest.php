<?php

namespace Victual\Tests\Pgsql;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Victual\Services\Database\DatabaseImporter;
use Victual\Services\DatabaseService;
use Victual\Services\SessionService;
use Victual\Tests\Support\PgsqlSchemaTestCase;

/**
 * Issue #1209: an import that brings sessions in plaintext stores them hashed, and they keep
 * working.
 *
 * DatabaseImporter copies `sessions` (it is not in NOT_COPIED_TABLES) and every source in
 * the supported span, 0255 to 0265, predates migration 0321, so an imported session key is
 * always plaintext. The target's own migration run happened before the copy and saw an
 * empty table. StoredSessionKeyHasher is what hashes the rows afterwards, the way
 * StoredApiKeyHasher does for API keys.
 *
 * The committed fixtures hold no sessions, so each test adds some to a scratch copy, the
 * way StockLocationImportTest edits its copies. Both ends of the span are imported.
 */
class SessionKeyImportTest extends PgsqlSchemaTestCase
{
	protected const RUNS_AS_MIGRATOR = true;

	/** @var string[] scratch copies of the fixtures, removed in tearDown() */
	private array $files = [];

	protected function tearDown(): void
	{
		foreach ($this->files as $file)
		{
			foreach ([$file, $file . '-wal', $file . '-shm'] as $path)
			{
				if (file_exists($path))
				{
					unlink($path);
				}
			}
		}
	}

	public static function versions(): array
	{
		return [[255], [265]];
	}

	/** A writable copy of the committed fixture at $version. */
	private function source(int $version): PDO
	{
		$file = tempnam(sys_get_temp_dir(), 'session-key-import-');
		$this->files[] = $file;
		copy(VICTUAL_ROOT_PATH . '/.devtools/pgsql/fixtures/import/victual-' . $version . '.db', $file);

		return new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
	}

	/** Imports $source into this test's schema and returns the progress lines. */
	private function import(PDO $source): array
	{
		$lines = [];
		(new DatabaseImporter($source, self::Pdo(), DatabaseService::GetInstance()->GetDialect(), function ($line) use (&$lines) { $lines[] = $line; }))
			->Import(true);

		return $lines;
	}

	/** @return array<int, string> the target's session_key column, by id */
	private static function storedKeys(): array
	{
		return self::Pdo()->query('SELECT id, session_key FROM sessions ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);
	}

	/**
	 * The acceptance criterion: imported plaintext sessions work and are stored hashed. The
	 * fixture's admin (id 1) gets a live session, a "stay logged in" one and an expired one;
	 * after the import each row holds its key's SHA-256 under the same id, the live ones
	 * authenticate as the admin, and the expired one is still refused.
	 */
	#[DataProvider('versions')]
	public function testImportedPlaintextSessionsWorkAndAreStoredHashed(int $version): void
	{
		$live = RandomString(50);
		$remembered = RandomString(50);
		$expired = RandomString(50);

		$source = $this->source($version);
		$insert = $source->prepare('INSERT INTO sessions (id, session_key, user_id, expires) VALUES (?, ?, 1, ?)');
		$insert->execute([11, $live, '2099-01-01 00:00:00']);
		$insert->execute([12, $remembered, '2099-06-01 00:00:00']);
		$insert->execute([13, $expired, '2000-01-01 00:00:00']);

		$lines = $this->import($source);

		self::assertContains('  hashed 3 session key(s) that were stored in plaintext', $lines, 'the import reports the hashing: ' . implode("\n", $lines));
		self::assertSame(
			[11 => SessionService::HashKey($live), 12 => SessionService::HashKey($remembered), 13 => SessionService::HashKey($expired)],
			self::storedKeys(),
			'every imported key is stored as its hash, under its own id'
		);

		$service = SessionService::GetInstance();
		self::assertTrue($service->IsValidSession($live), 'an imported session authenticates');
		self::assertTrue($service->IsValidSession($remembered));
		self::assertFalse($service->IsValidSession($expired), 'an imported expired session stays refused');
		self::assertSame('admin', $service->GetUserBySessionKey($live)->username);
		self::assertFalse($service->IsValidSession(SessionService::HashKey($live)), 'the stored value is not itself a credential');
	}

	/**
	 * An operator who imports the same source twice with --force gets the same hashes, not a
	 * hash of a hash: the second import copies the plaintext again and hashes it once.
	 */
	#[DataProvider('versions')]
	public function testImportingTwiceHashesOnce(int $version): void
	{
		$key = RandomString(50);
		$source = $this->source($version);
		$source->prepare("INSERT INTO sessions (session_key, user_id, expires) VALUES (?, 1, '2099-01-01 00:00:00')")->execute([$key]);

		$this->import($source);
		$first = self::storedKeys();
		$this->import($source);

		self::assertSame($first, self::storedKeys());
		self::assertSame([SessionService::HashKey($key)], array_values($first));
		self::assertTrue(SessionService::GetInstance()->IsValidSession($key));
	}

	/** A source without sessions imports without a hashing line. */
	public function testASourceWithoutSessionsReportsNoHashing(): void
	{
		$lines = $this->import($this->source(265));

		self::assertSame([], self::storedKeys());
		self::assertSame([], array_values(array_filter($lines, fn ($line) => str_contains($line, 'session key'))));
	}
}
