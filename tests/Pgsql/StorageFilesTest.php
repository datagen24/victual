<?php

namespace Victual\Tests\Pgsql;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use Slim\Exception\HttpException;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\Response;
use Victual\Controllers\Api\FilesApiController;
use Victual\Services\FilesService;
use Victual\Services\Storage\DatabaseStorage;
use Victual\Services\Storage\FileAlreadyExistsException;
use Victual\Services\Storage\FileSizeLimit;
use Victual\Services\Storage\FileStorage;
use Victual\Services\Storage\FilesystemStorage;
use Victual\Services\Storage\FileTooLargeException;
use Victual\Services\Storage\InvalidFileNameException;
use Victual\Tests\Support\PgsqlSchemaTestCase;
use Victual\Tests\Support\Subprocess;

/**
 * Files and the two storage backends (docs/plans/landed/01-file-storage.md).
 *
 * FilesystemStorage and DatabaseStorage are two implementations of one contract -
 * FileStorage's seven abstract methods - so every scenario that is about the contract is
 * written once and run against both through a #[DataProvider], and the durable state is
 * then inspected in the medium each one actually writes to (a directory, or the files
 * table) rather than through the backend's own Exists(). A backend that answered its own
 * questions consistently while storing nothing would pass a test that only asked it.
 *
 * What this deliberately does not repeat: tests/Pgsql/FileSizeLimitTest.php (the clamp's
 * own arithmetic and where it is announced) and the files phase
 * (.devtools/pgsql/files-import-tests.php, bin/victual-files-import). What is covered
 * here instead is what the storage layer and the API do with a file over the limit.
 * tests/Pgsql/RbacTest.php:270-324 covers the own-picture exception's refusals - a caller
 * who claims somebody else's picture name - so what is covered here is the case it stops
 * short of: the exception actually serving the caller's own bytes.
 */
class StorageFilesTest extends PgsqlSchemaTestCase
{
	/** The caller every test acts as; PgsqlSchemaTestCase fixes VICTUAL_USER_ID at this. */
	private const CALLER_ID = 9000;

	private static PDO $db;
	private static \DI\Container $container;
	private static FilesApiController $files;

	/** Real image bytes, so that content sniffing and downscaling have something to work on. */
	private static string $png;

	/** A minimal but genuine PDF, the one non-image type that is still served inline. */
	private static string $pdf;

	/** Where FilesystemStorage puts its group folders. */
	private static string $storageRoot;

	/**
	 * Builds the DI container and FilesApiController, creates the caller user, and prepares the PNG
	 * and PDF fixtures and the storage root path.
	 */
	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();

		self::$db = self::Pdo();
		self::$container = new \DI\Container();
		self::$container->set('view', new \Victual\Helpers\SlimBladeView(VICTUAL_ROOT_PATH . '/views', VICTUAL_DATAPATH));
		self::$container->set('UrlManager', new \Victual\Helpers\UrlManager(''));
		self::$files = new FilesApiController(self::$container);

		self::$db->exec("INSERT INTO users(id, username, password) VALUES (" . self::CALLER_ID . ", 'storagefiles-caller', 'fixture')");

		self::$png = self::MakePng(120, 80);
		self::$pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF";
		self::$storageRoot = VICTUAL_DATAPATH . '/storage';
	}

	/**
	 * The two backends, by the name the FILE_STORAGE setting uses for them.
	 */
	public static function backends(): array
	{
		return [
			'filesystem backend' => ['filesystem'],
			'database backend' => ['database']
		];
	}

	// -------------------------------------------------------------------------------
	// The contract both backends implement
	// -------------------------------------------------------------------------------

	/**
	 * Store, read back, list, delete - and the bytes are gone from the medium afterwards,
	 * which is the half a backend cannot be trusted to answer about itself.
	 */
	#[DataProvider('backends')]
	public function testStoreReadListAndDeleteRoundTrip(string $backend): void
	{
		$group = 'storagefiles-roundtrip';
		$storage = self::Storage($backend, [$group]);

		self::assertFalse($storage->Exists($group, 'trip.png'), 'Nothing is stored under this name yet');

		$storage->Create($group, 'trip.png', self::$png);
		// A second name sharing no prefix with the first: a listing that returned
		// everything would otherwise look like a correct prefix scan.
		$storage->Create($group, 'decoy.png', self::MakePng(10, 10));

		self::assertTrue($storage->Exists($group, 'trip.png'));
		self::assertSame(self::$png, self::ReadAll($storage, $group, 'trip.png'), 'What was stored reads back byte identical');
		self::assertSame(self::$png, self::DurableBytes($backend, $group, 'trip.png'), 'The medium itself holds those bytes');
		self::assertSame('image/png', $storage->GetMimeType($group, 'trip.png'), 'The type is sniffed from the content');

		$listed = $storage->ListNames($group, 'trip');
		self::assertSame(['trip.png'], $listed, 'The prefix scan lists the matching name and nothing else');

		$storage->Delete($group, 'trip.png');

		self::assertFalse($storage->Exists($group, 'trip.png'), 'Deleted');
		self::assertNull($storage->Read($group, 'trip.png'), 'Reading a deleted name is an absence, not an error');
		self::assertNotContains('trip.png', self::DurableNames($backend, $group), 'The bytes are gone from the medium, not merely hidden');
		self::assertContains('decoy.png', self::DurableNames($backend, $group), 'Deleting one file leaves every other name alone');
	}

	/**
	 * Create is exclusive (it mirrors fopen($path, 'xb')), so a second caller cannot
	 * replace a file by guessing its name - and the refusal leaves the first caller's
	 * bytes exactly as they were.
	 */
	#[DataProvider('backends')]
	public function testCreateRefusesATakenNameAndLeavesTheStoredBytesAlone(string $backend): void
	{
		$group = 'storagefiles-exclusive';
		$storage = self::Storage($backend, [$group]);

		$storage->Create($group, 'taken.png', self::$png);

		$refused = null;
		try
		{
			$storage->Create($group, 'taken.png', 'replacement bytes');
		}
		catch (\Exception $ex)
		{
			$refused = $ex;
		}

		self::assertNotNull($refused, 'A name that is already taken is refused');
		self::assertSame(self::$png, self::DurableBytes($backend, $group, 'taken.png'), 'The refused create did not overwrite anything');
		self::assertSame(['taken.png'], self::DurableNames($backend, $group), 'And it did not leave a second entry behind');
	}

	/**
	 * A taken name is reported as its own exception class on both backends, so a caller
	 * that must treat "already there" differently from "the write failed" (the external
	 * barcode lookup's picture step, issue 742 / ADR-0043) can tell them apart - and the
	 * class is still a plain \Exception with the message Create() always had, which is all
	 * the files API relies on. A refusal that is not a collision stays a different class.
	 */
	#[DataProvider('backends')]
	public function testCreateReportsATakenNameAsFileAlreadyExistsException(string $backend): void
	{
		$group = 'storagefiles-collision';
		$storage = self::Storage($backend, [$group]);

		$storage->Create($group, 'taken.png', self::$png);

		try
		{
			$storage->Create($group, 'taken.png', 'replacement bytes');
			self::fail('A taken name must be refused');
		}
		catch (FileAlreadyExistsException $ex)
		{
			self::assertInstanceOf(\Exception::class, $ex);
			self::assertSame('Error while creating file taken.png', $ex->getMessage(), 'The message is the one Create() has always thrown');
		}

		self::assertSame(self::$png, self::DurableBytes($backend, $group, 'taken.png'), 'and the first file is untouched');

		try
		{
			$storage->Create($group, '../escape.png', 'x');
			self::fail('A hostile name must be refused');
		}
		catch (InvalidFileNameException $ex)
		{
			self::assertNotInstanceOf(FileAlreadyExistsException::class, $ex, 'A name refused for being invalid is not a collision');
		}
	}

	/**
	 * Write is the overwriting counterpart, and overwriting is a replacement rather than
	 * an addition - the file must not end up stored twice.
	 */
	#[DataProvider('backends')]
	public function testWriteReplacesTheStoredBytesWithoutDuplicatingTheEntry(string $backend): void
	{
		$group = 'storagefiles-write';
		$storage = self::Storage($backend, [$group]);
		$replacement = self::MakePng(40, 30);

		$storage->Write($group, 'replaceable.png', self::$png);
		$storage->Write($group, 'replaceable.png', $replacement);

		self::assertSame($replacement, self::DurableBytes($backend, $group, 'replaceable.png'), 'The second write won');
		self::assertSame(['replaceable.png'], self::DurableNames($backend, $group), 'One name, one entry');
	}

	/**
	 * Missing data has to be answered, not stumbled over: every one of these is an
	 * ordinary return value rather than a PHP warning (phpunit.xml sets
	 * failOnWarning="true", so a warning here fails the run) or an exception.
	 */
	#[DataProvider('backends')]
	public function testMissingDataIsAnsweredRatherThanWarnedAbout(string $backend): void
	{
		$group = 'storagefiles-missing';
		$storage = self::Storage($backend, [$group]);

		self::assertFalse($storage->Exists($group, 'never-stored.png'), 'A name that was never stored does not exist');
		self::assertNull($storage->Read($group, 'never-stored.png'), 'Reading it is null');
		self::assertNull($storage->GetMimeType($group, 'never-stored.png'), 'It has no content type');
		self::assertSame([], $storage->ListNames($group, 'never-stored'), 'An empty group lists nothing under a prefix');

		// Deleting something that is not there is documented as not an error.
		$storage->Delete($group, 'never-stored.png');
		self::assertSame([], self::DurableNames($backend, $group), 'And it created nothing on the way');
	}

	/**
	 * ListNames is documented as "the names of the files in this group whose name starts
	 * with $prefix", and the empty prefix is the case that shows the two backends do not
	 * agree on it.
	 *
	 * DEFECT (services/Storage/FilesystemStorage.php:132-145): ListNames hands back
	 * scandir()'s "." and "..", so the filesystem backend reports two names that are not
	 * files and were never stored. DatabaseStorage returns the empty list the contract
	 * describes. Nothing is exploitable today because the one caller
	 * (FilesService::DeleteFile) always passes a non-empty prefix, and the entries would
	 * then be filtered out by string_starts_with - which is why the current behaviour is
	 * pinned here with an assertion rather than skipped: a future caller passing "" would
	 * ask the filesystem backend to delete "." and "..". The correct behaviour is for both
	 * backends to return [] for a group holding no files.
	 */
	#[DataProvider('backends')]
	public function testListingAnEmptyGroupWithTheEmptyPrefix(string $backend): void
	{
		$group = 'storagefiles-emptylist';
		$storage = self::Storage($backend, [$group]);

		// Make the group exist without putting a file in it, so "empty" is not "absent".
		$storage->Create($group, 'present.txt', 'present');
		$storage->Delete($group, 'present.txt');

		$listed = $storage->ListNames($group, '');

		if ($backend === 'filesystem')
		{
			self::assertSame(['.', '..'], $listed, 'Current behaviour, and a defect: the directory entries are reported as file names');
		}
		else
		{
			self::assertSame([], $listed, 'A group holding no files lists no names');
		}
	}

	/**
	 * A stored name must not reach outside the group it was stored in, and the backend
	 * itself refuses one that could rather than leaving that to whichever caller happens
	 * to check first. The API refuses every one of these before a backend sees it
	 * (IsValidFileName), which is asserted separately (testTheApiRefusesANameThatCouldEscapeItsGroup);
	 * this is the backends' own answer, now that both give one.
	 *
	 * Before this fix the two backends disagreed: FilesystemStorage concatenated the name
	 * onto the group folder with no normalisation (services/Storage/FilesystemStorage.php:165-168),
	 * so ".." traversed out of the storage root while DatabaseStorage - where a name is a
	 * column value - stored the same string literally, and a leading slash or an
	 * unrepresentable subdirectory each behaved differently again. That mattered because
	 * the escape is reachable from a caller that is not the files API
	 * (services/StockService.php:1036-1037 builds a product picture name from the
	 * caller-supplied barcode, with no IsValidFileName() call in between). Issue #243:
	 * FileStorage::AssertValidName() now refuses any name that is not a valid single file
	 * name - one with a directory separator anywhere in it - in Create() and Write() on
	 * both backends, so a caller that reaches the backend directly gets the same refusal
	 * the files API already gave.
	 */
	#[DataProvider('backends')]
	public function testAStoredNameWithADirectorySeparatorIsRefusedByBothBackends(string $backend): void
	{
		$group = 'storagefiles-escape';
		$storage = self::Storage($backend, [$group]);
		$escaped = VICTUAL_DATAPATH . '/storagefiles-escape-marker.txt';

		foreach (['../../storagefiles-escape-marker.txt', '/storagefiles-absolute.txt', 'sub/nested.txt'] as $hostileName)
		{
			$refused = null;

			try
			{
				$storage->Create($group, $hostileName, 'escaped');
			}
			catch (\Throwable $ex)
			{
				$refused = $ex;
			}

			// The name check, not some later failure: for sub/nested.txt on the filesystem
			// backend, fopen() on the missing sub/ directory would throw too, and would pass
			// an assertion that only asked for any throwable.
			self::assertInstanceOf(InvalidFileNameException::class, $refused, "$hostileName must be refused by the name check on the $backend backend rather than stored");
		}

		self::assertFileDoesNotExist($escaped, 'The traversal never reached the storage root');
		self::assertFileDoesNotExist('/storagefiles-absolute.txt', 'The leading slash never reached the filesystem root either');
		self::assertDirectoryDoesNotExist(self::$storageRoot . '/' . $group . '/sub', 'The refusal created no directory on its way to failing');
		self::assertSame([], self::DurableNames($backend, $group), 'Nothing landed under any of the hostile names, on either backend');
	}

	/**
	 * The upload cap (FILE_STORAGE_MAX_SIZE_MB, reconciled with php.ini by FileSizeLimit)
	 * bounds what can be written, so a source over it is refused while it streams and
	 * nothing partial is left behind. Both source shapes are checked because the two
	 * writers genuinely have one each: an upload is a stream, a downscaled image a string.
	 */
	#[DataProvider('backends')]
	public function testASourceOverTheEffectiveLimitIsRefusedAndNothingPartialSurvives(string $backend): void
	{
		$group = 'storagefiles-toolarge';
		$storage = self::Storage($backend, [$group]);
		$maximum = FileSizeLimit::EffectiveMaxBytes();

		$refused = null;
		try
		{
			$storage->Create($group, 'too-large-string.txt', str_repeat('a', $maximum + 1));
		}
		catch (FileTooLargeException $ex)
		{
			$refused = $ex;
		}

		self::assertNotNull($refused, 'One byte over the limit is refused');
		self::assertStringContainsString('FILE_STORAGE_MAX_SIZE_MB', $refused->getMessage(), 'The refusal names the limit that was hit');
		self::assertSame([], self::DurableNames($backend, $group), 'Nothing partial survives the refused string write');

		$refused = null;
		try
		{
			$storage->Create($group, 'too-large-stream.txt', self::StreamOf(str_repeat('b', $maximum + FileStorage::COPY_CHUNK_SIZE)));
		}
		catch (FileTooLargeException $ex)
		{
			$refused = $ex;
		}

		self::assertNotNull($refused, 'A stream over the limit is refused too');
		self::assertSame([], self::DurableNames($backend, $group), 'And the chunks already written are discarded, not left as a truncated file');

		// The boundary itself: exactly the limit is accepted and stored whole.
		$storage->Create($group, 'exactly-at-the-limit.txt', self::StreamOf(str_repeat('c', $maximum)));
		self::assertSame($maximum, strlen((string)self::DurableBytes($backend, $group, 'exactly-at-the-limit.txt')), 'The largest allowed source is stored in full');

		// An empty source is the other boundary, and is a file rather than an absence.
		$storage->Create($group, 'empty.txt', '');
		self::assertTrue($storage->Exists($group, 'empty.txt'), 'A zero byte file exists');
		self::assertSame('', self::DurableBytes($backend, $group, 'empty.txt'), 'And holds nothing');
		self::assertSame('', self::ReadAll($storage, $group, 'empty.txt'), 'and reads back as a stream of no bytes rather than as null');

		// An overwrite that runs into the limit must not leave a truncated file behind
		// either. The two backends differ in what survives, and both are deliberate: the
		// filesystem one has already truncated the file by opening it "wb", so it removes
		// the name rather than leaving half a file that still answers Exists(); the
		// database one buffers before it writes, so the row it was replacing is untouched.
		$storage->Write($group, 'overwritten.txt', 'the bytes that were there first');

		$refused = null;
		try
		{
			$storage->Write($group, 'overwritten.txt', str_repeat('d', $maximum + 1));
		}
		catch (FileTooLargeException $ex)
		{
			$refused = $ex;
		}

		self::assertNotNull($refused, 'An oversized overwrite is refused');

		if ($backend === 'filesystem')
		{
			self::assertFalse($storage->Exists($group, 'overwritten.txt'), 'Nothing truncated is left under the name');
			self::assertNotContains('overwritten.txt', self::DurableNames($backend, $group), 'and the medium holds nothing under it');
		}
		else
		{
			self::assertSame('the bytes that were there first', self::DurableBytes($backend, $group, 'overwritten.txt'), 'The row being replaced is untouched');
		}
	}

	/**
	 * The database backend's two importer-facing questions, asked of what is actually in
	 * the column rather than of what was handed to Write().
	 */
	public function testTheDatabaseBackendReportsTheStoredSizeAndDigest(): void
	{
		$group = 'storagefiles-digest';
		$storage = self::Storage('database', [$group]);
		self::assertInstanceOf(DatabaseStorage::class, $storage);

		$storage->Write($group, 'digested.png', self::$png);

		self::assertSame(strlen(self::$png), $storage->GetSizeBytes($group, 'digested.png'));
		self::assertSame(hash('sha256', self::$png), $storage->GetContentDigest($group, 'digested.png'), 'The digest is of the bytes that were stored');
		self::assertNull($storage->GetSizeBytes($group, 'never-stored.png'), 'A row that is not there has no size');
		self::assertNull($storage->GetContentDigest($group, 'never-stored.png'), 'and no digest');
	}

	/**
	 * A cached downscaled copy is a derivative row, so that every thumbnail can be dropped
	 * with one statement (plan 01) - and an original is not.
	 */
	public function testTheDatabaseBackendMarksDerivativesAsSuch(): void
	{
		$group = 'storagefiles-derivative';
		$storage = self::Storage('database', [$group]);

		$storage->Write($group, 'original.png', self::$png);
		$storage->Write($group, 'original' . FilesService::DOWNSCALED_INFIX . '32xauto.png', self::MakePng(32, 21));

		$statement = self::$db->prepare('SELECT name, is_derivative FROM files WHERE file_group = ?');
		$statement->execute([$group]);

		$flags = [];
		foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row)
		{
			$flags[$row['name']] = (int)$row['is_derivative'];
		}
		ksort($flags);

		self::assertSame([
			'original.png' => 0,
			'original' . FilesService::DOWNSCALED_INFIX . '32xauto.png' => 1
		], $flags, 'A cached downscaled copy is a derivative row; the original is not');
	}

	// -------------------------------------------------------------------------------
	// FilesService, above the backends
	// -------------------------------------------------------------------------------

	/**
	 * Which backend the service works through is the FILE_STORAGE setting's answer, and it
	 * is one instance for the whole request.
	 */
	public function testTheConfiguredBackendIsSelectedOncePerRequest(): void
	{
		self::ResetBackendSelection();

		$storage = FileStorage::GetInstance();

		self::assertSame('filesystem', VICTUAL_FILE_STORAGE, 'This phase runs on the default setting');
		self::assertInstanceOf(FilesystemStorage::class, $storage, 'The setting selects the backend');
		self::assertSame($storage, FileStorage::GetInstance(), 'One backend instance per request, not one per call');
	}

	/**
	 * In demo and prerelease mode the filesystem backend puts its group folders under a per
	 * demo instance suffix, so that several demo instances can share one filesystem. That
	 * suffix is the reason FILE_STORAGE=database is refused in those modes (plan 01 Q4):
	 * UNIQUE(file_group, name) has no column for it.
	 *
	 * VICTUAL_MODE is fixed for a process, so each case is its own. The suffix defaults to
	 * the configured locale and is overridden by VICTUAL_DEMO_DB_SUFFIX, which a demo
	 * deployment sets in its own config.php.
	 */
	public function testDemoModeKeepsEachInstancesFilesUnderItsOwnSuffix(): void
	{
		self::Storage('filesystem', ['storagefiles-demo']);

		foreach (['' => VICTUAL_DEFAULT_LOCALE, 'demo-seven' => 'demo-seven'] as $configured => $expectedSuffix)
		{
			$name = 'demo-' . ($configured === '' ? 'default' : $configured) . '.txt';
			$expectedPath = self::$storageRoot . '/' . $expectedSuffix . '/storagefiles-demo/' . $name;

			// The suffixed folders are outside every group this class empties, and the
			// create below is exclusive, so a previous run's file has to go first.
			if (is_file($expectedPath))
			{
				unlink($expectedPath);
			}

			// VICTUAL_MODE is a setting, so the environment is how a demo instance's mode
			// reaches the child, exactly as it reaches a demo container.
			$result = self::runSubprocess('filesystem', ['DEMOSTORAGE', (string)$configured, 'storagefiles-demo', $name], ['VICTUAL_MODE' => 'demo']);

			self::assertSame('FilesystemStorage', $result['backend'], 'Demo mode runs on the filesystem backend');
			self::assertFileExists($expectedPath, 'The file is under this instance\'s suffix');
			self::assertFileDoesNotExist(self::$storageRoot . '/storagefiles-demo/' . $name, 'and not in the unsuffixed location a production install would use');
		}
	}

	/**
	 * A downscaled copy is created on first use, cached under the documented name, and the
	 * second request reuses it rather than decoding the image again.
	 */
	#[DataProvider('backends')]
	public function testDownscaleImageCachesACopyAndThenReusesIt(string $backend): void
	{
		$group = 'storagefiles-downscale';
		$storage = self::Storage($backend, [$group]);
		$service = FilesService::GetInstance();

		$storage->Create($group, 'big.png', self::MakePng(400, 300));

		$downscaled = $service->DownscaleImage($group, 'big.png', 64, null);

		self::assertSame('big' . FilesService::DOWNSCALED_INFIX . '64xauto.png', $downscaled, 'The cached copy is named for the size it was cut to');
		self::assertContains($downscaled, self::DurableNames($backend, $group), 'and was actually stored');

		$cached = self::DurableBytes($backend, $group, $downscaled);
		$size = getimagesizefromstring((string)$cached);
		self::assertSame(64, $size[1], 'The cached copy really is 64 pixels high');
		self::assertNotSame(self::$png, $cached, 'and is not simply a copy of the original');

		// The second call must not re-encode: the stored bytes staying identical is what
		// says the cache was used rather than silently rewritten.
		self::assertSame($downscaled, $service->DownscaleImage($group, 'big.png', 64, null));
		self::assertSame($cached, self::DurableBytes($backend, $group, $downscaled), 'The second request served the cached copy');

		// Both dimensions given is the best-fit path, and gets its own cache entry.
		$bestFit = $service->DownscaleImage($group, 'big.png', 32, 32);
		self::assertSame('big' . FilesService::DOWNSCALED_INFIX . '32x32.png', $bestFit);
		$bestFitSize = getimagesizefromstring((string)self::DurableBytes($backend, $group, $bestFit));
		self::assertLessThanOrEqual(32, max($bestFitSize[0], $bestFitSize[1]), 'Best fit bounds both dimensions');

		// Width only is the third branch.
		$byWidth = $service->DownscaleImage($group, 'big.png', null, 50);
		self::assertSame('big' . FilesService::DOWNSCALED_INFIX . 'autox50.png', $byWidth);
		self::assertSame(50, getimagesizefromstring((string)self::DurableBytes($backend, $group, $byWidth))[0], 'Width only resizes by width');
	}

	/**
	 * Downscaling something that cannot be resized falls back to the original name and
	 * caches nothing, so the caller is left to answer for the original file.
	 */
	#[DataProvider('backends')]
	public function testDownscaleImageFallsBackToTheOriginalName(string $backend): void
	{
		$group = 'storagefiles-downscale-fallback';
		$storage = self::Storage($backend, [$group]);
		$service = FilesService::GetInstance();

		self::assertSame('missing.png', $service->DownscaleImage($group, 'missing.png', 64, null), 'Nothing to resize gives the original name back');
		self::assertSame([], self::DurableNames($backend, $group), 'and stores nothing');

		$storage->Create($group, 'not-an-image.png', 'this is not a picture');
		self::assertSame('not-an-image.png', $service->DownscaleImage($group, 'not-an-image.png', 64, null), 'Content that is not an image gives the original name back');
		self::assertSame(['not-an-image.png'], self::DurableNames($backend, $group), 'and stores no cached copy');
	}

	/**
	 * Deleting an image takes its cached copies with it - and nothing else. The decoys
	 * matter: the database backend finds the copies with a LIKE over a user supplied file
	 * name, so a name containing "_" must not match its own wildcard.
	 */
	#[DataProvider('backends')]
	public function testDeleteFileRemovesTheCachedCopiesOfThatImageOnly(string $backend): void
	{
		$group = 'storagefiles-delete';
		$storage = self::Storage($backend, [$group]);
		$service = FilesService::GetInstance();

		$storage->Create($group, 'a_b.png', self::$png);
		$storage->Create($group, 'a_b' . FilesService::DOWNSCALED_INFIX . '32xauto.png', self::MakePng(32, 21));
		$storage->Create($group, 'a_b' . FilesService::DOWNSCALED_INFIX . '64xauto.png', self::MakePng(64, 43));
		// "axb" matches "a_b" if the underscore reaches LIKE unescaped.
		$storage->Create($group, 'axb' . FilesService::DOWNSCALED_INFIX . '32xauto.png', self::MakePng(32, 21));
		$storage->Create($group, 'unrelated.png', self::$png);

		$service->DeleteFile($group, 'a_b.png');

		$remaining = self::DurableNames($backend, $group);
		sort($remaining);
		self::assertSame(['axb' . FilesService::DOWNSCALED_INFIX . '32xauto.png', 'unrelated.png'], $remaining, 'Only that image and its own cached copies went');
	}

	/**
	 * A file whose content is not an image has no cached copies to find, so the prefix
	 * scan is not run for it - a name that merely looks like one of its thumbnails stays.
	 */
	#[DataProvider('backends')]
	public function testDeleteFileOfANonImageLeavesLookalikeNamesAlone(string $backend): void
	{
		$group = 'storagefiles-delete-nonimage';
		$storage = self::Storage($backend, [$group]);
		$service = FilesService::GetInstance();

		$storage->Create($group, 'manual.pdf', self::$pdf);
		$storage->Create($group, 'manual' . FilesService::DOWNSCALED_INFIX . '32xauto.pdf', self::$pdf);

		$service->DeleteFile($group, 'manual.pdf');

		self::assertSame(['manual' . FilesService::DOWNSCALED_INFIX . '32xauto.pdf'], self::DurableNames($backend, $group));

		// And deleting a name that is not there changes nothing at all.
		$service->DeleteFile($group, 'manual.pdf');
		self::assertSame(['manual' . FilesService::DOWNSCALED_INFIX . '32xauto.pdf'], self::DurableNames($backend, $group), 'Deleting an absent file is a no-op');
	}

	/**
	 * A backend that cannot reach what it stores has to fail, not report an absence.
	 *
	 * This is the pattern plan 01's own review named: a failure that returns a falsy value
	 * takes on the meaning of a legitimate answer. The files table going missing under the
	 * database backend is the version of it the request path can meet, and the API has to
	 * answer "something went wrong" rather than the 404 that means "there is no such file".
	 */
	public function testAnUnreachableBackendFailsRatherThanReportingAnAbsence(): void
	{
		$group = 'storagefiles-unreachable';
		$storage = self::Storage('database', [$group]);
		$storage->Write($group, 'present.png', self::$png);

		self::grant(['STOCK_VIEW']);

		self::MigratorPdo()->exec('ALTER TABLE files RENAME TO files_out_of_reach');
		try
		{
			$this->AssertAnUnreachableStoreSaysSo($storage, $group);
		}
		finally
		{
			self::MigratorPdo()->exec('ALTER TABLE files_out_of_reach RENAME TO files');
		}

		self::assertTrue($storage->Exists($group, 'present.png'), 'The store is reachable again once its table is back');
	}

	private function AssertAnUnreachableStoreSaysSo(FileStorage $storage, string $group): void
	{
		$failed = null;
		try
		{
			$storage->Exists($group, 'present.png');
		}
		catch (\PDOException $ex)
		{
			$failed = $ex;
		}

		self::assertNotNull($failed, 'A backend that cannot read its store says so');

		// The same distinction on the write path: Create() turns the unique constraint into
		// "this name is taken", and a store it cannot reach must not be reported as that -
		// a caller acting on it would go looking for a file that is not there.
		$failedCreate = null;
		try
		{
			$storage->Create($group, 'new-arrival.png', self::$png);
		}
		catch (\PDOException $ex)
		{
			$failedCreate = $ex;
		}

		self::assertNotNull($failedCreate, 'An exclusive create that cannot reach the store fails as itself');
		self::assertStringNotContainsString('Error while creating file', $failedCreate->getMessage(), 'and not as the message a taken name produces');

		$response = $this->expectStatus(
			fn () => self::$files->ServeFile(self::request(), new Response(), ['group' => 'productpictures', 'fileName' => base64_encode('present.png')]),
			400,
			'An unreachable store is an error, not a 404'
		);
		self::assertStringNotContainsString('files', (string)$response->getBody(), 'and the driver message does not reach the caller');
	}

	// -------------------------------------------------------------------------------
	// The API above the service
	// -------------------------------------------------------------------------------

	/**
	 * Upload, serve, delete through the API, against both backends, with the durable state
	 * checked after each write.
	 */
	#[DataProvider('backends')]
	public function testUploadServeAndDeleteThroughTheApi(string $backend): void
	{
		self::Storage($backend, ['productpictures']);
		self::grant(['MASTER_DATA_EDIT', 'STOCK_VIEW']);

		$fileName = base64_encode('api-trip.png');

		$this->expectStatus(fn () => self::$files->UploadFile(self::requestWithRawBody('PUT', self::$png), new Response(), ['group' => 'productpictures', 'fileName' => $fileName]), 204, 'Upload accepted');
		self::assertSame(self::$png, self::DurableBytes($backend, 'productpictures', 'api-trip.png'), 'The uploaded bytes are what was stored');

		$response = $this->expectStatus(fn () => self::$files->ServeFile(self::request(), new Response(), ['group' => 'productpictures', 'fileName' => $fileName]), 200, 'Served');
		self::assertSame(self::$png, (string)$response->getBody(), 'Served byte identical to what was uploaded');
		self::assertSame('image/png', $response->getHeaderLine('Content-Type'), 'An image is served as the image it is');
		self::assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'), 'A sniffing browser cannot turn it into something else');
		self::assertSame('private, no-store', $response->getHeaderLine('Cache-Control'));
		self::assertStringStartsWith('inline;', $response->getHeaderLine('Content-Disposition'), 'An image type on the inline list renders rather than downloads');

		$this->expectStatus(fn () => self::$files->DeleteFile(self::request('DELETE'), new Response(), ['group' => 'productpictures', 'fileName' => $fileName]), 204, 'Deleted');
		self::assertNull(self::DurableBytes($backend, 'productpictures', 'api-trip.png'), 'and the bytes are gone');
		$this->expectStatus(fn () => self::$files->ServeFile(self::request(), new Response(), ['group' => 'productpictures', 'fileName' => $fileName]), 404, 'Serving what is no longer there is a 404');
	}

	/**
	 * Anything that is not on the inline list is handed over as bytes to save, under a
	 * type that names nothing in particular - the file is never a document this origin
	 * renders. A PDF is the documented exception, because an equipment manual is embedded.
	 */
	#[DataProvider('backends')]
	public function testWhatIsServedInlineAndWhatIsHandedOverAsADownload(string $backend): void
	{
		self::Storage($backend, ['equipmentmanuals', 'userfiles']);
		self::grant(['ADMIN']); // ADMIN: an unreferenced userfile is ADMIN only (#905); the assertions below are about types and names

		$this->expectStatus(fn () => self::$files->UploadFile(self::requestWithRawBody('PUT', self::$pdf), new Response(), ['group' => 'equipmentmanuals', 'fileName' => base64_encode('manual.pdf')]), 204, 'PDF accepted');
		$pdfResponse = $this->expectStatus(fn () => self::$files->ServeFile(self::request(), new Response(), ['group' => 'equipmentmanuals', 'fileName' => base64_encode('manual.pdf')]), 200, 'PDF served');
		self::assertSame('application/pdf', $pdfResponse->getHeaderLine('Content-Type'));
		self::assertStringStartsWith('inline;', $pdfResponse->getHeaderLine('Content-Disposition'), 'A PDF is the one non-image served inline');

		$this->expectStatus(fn () => self::$files->UploadFile(self::requestWithRawBody('PUT', 'plain text, not a picture'), new Response(), ['group' => 'userfiles', 'fileName' => base64_encode('notes.txt')]), 204, 'Text file accepted');
		$textResponse = $this->expectStatus(fn () => self::$files->ServeFile(self::request(), new Response(), ['group' => 'userfiles', 'fileName' => base64_encode('notes.txt')]), 200, 'Text file served');
		self::assertSame('application/octet-stream', $textResponse->getHeaderLine('Content-Type'), 'Whatever it turned out to be, it is bytes');
		self::assertStringStartsWith('attachment;', $textResponse->getHeaderLine('Content-Disposition'), 'and a download rather than a document');
		self::assertSame('nosniff', $textResponse->getHeaderLine('X-Content-Type-Options'));
	}

	/** The documented 200 response of GET /files/{group}/{fileName}. */
	private static function DocumentedServeResponse(): array
	{
		$spec = json_decode(file_get_contents(VICTUAL_ROOT_PATH . '/victual.openapi.json'), true);

		return $spec['paths']['/files/{group}/{fileName}']['get']['responses']['200'];
	}

	/**
	 * The document names every media type the controller can answer with, and no other:
	 * the inline list plus the application/octet-stream every other file becomes. A client
	 * picks its decoder from this map, so a type missing here has no documented branch.
	 */
	public function testTheDocumentedFileMediaTypesAreTheOnesTheControllerServes(): void
	{
		$inline = (new \ReflectionClassConstant(FilesApiController::class, 'INLINE_SERVED_TYPES'))->getValue();
		$expected = array_merge($inline, ['application/octet-stream']);
		$documented = self::DocumentedServeResponse();

		$actual = array_keys($documented['content']);
		sort($expected);
		sort($actual);
		self::assertSame($expected, $actual, 'The 200 content map is INLINE_SERVED_TYPES plus application/octet-stream, exactly');

		foreach (['Content-Disposition', 'Cache-Control', 'X-Content-Type-Options'] as $header)
		{
			self::assertArrayHasKey($header, $documented['headers'] ?? [], "$header is documented on the 200 response");
			self::assertSame('string', $documented['headers'][$header]['schema']['type']);
		}

		self::assertSame('private, no-store', $documented['headers']['Cache-Control']['schema']['examples'][0]);
		self::assertSame('nosniff', $documented['headers']['X-Content-Type-Options']['schema']['examples'][0]);
		self::assertArrayNotHasKey('Content-Type', $documented['headers'], 'Content-Type is described by the content map, not as a header object');
	}

	/**
	 * What the controller sends for a PNG, a PDF and an ordinary file is what the document
	 * says: the media type is a key of the content map, and the three headers match their
	 * documented values, with the disposition following the inline/attachment rule.
	 */
	#[DataProvider('backends')]
	public function testServedFilesMatchTheirDocumentedResponse(string $backend): void
	{
		self::Storage($backend, ['productpictures', 'equipmentmanuals', 'userfiles']);
		self::grant(['ADMIN']); // ADMIN: an unreferenced userfile is ADMIN only (#905); the assertions below are about types and names
		$documented = self::DocumentedServeResponse();

		$cases = [
			['productpictures', 'doc.png', self::$png, 'image/png', 'inline'],
			['equipmentmanuals', 'doc.pdf', self::$pdf, 'application/pdf', 'inline'],
			['userfiles', 'doc.txt', 'plain text, not a picture', 'application/octet-stream', 'attachment']
		];

		foreach ($cases as [$group, $name, $bytes, $type, $disposition])
		{
			$this->expectStatus(fn () => self::$files->UploadFile(self::requestWithRawBody('PUT', $bytes), new Response(), ['group' => $group, 'fileName' => base64_encode($name)]), 204, "$name accepted");
			$response = $this->expectStatus(fn () => self::$files->ServeFile(self::request(), new Response(), ['group' => $group, 'fileName' => base64_encode($name)]), 200, "$name served");

			self::assertSame($type, $response->getHeaderLine('Content-Type'), "$name is served as $type");
			self::assertArrayHasKey($response->getHeaderLine('Content-Type'), $documented['content'], "$type is a documented media type");
			self::assertSame($documented['headers']['Cache-Control']['schema']['examples'][0], $response->getHeaderLine('Cache-Control'));
			self::assertSame($documented['headers']['X-Content-Type-Options']['schema']['examples'][0], $response->getHeaderLine('X-Content-Type-Options'));
			self::assertSame($disposition . "; filename*=UTF-8''" . rawurlencode($name), $response->getHeaderLine('Content-Disposition'), "$name is $disposition");
			self::assertStringContainsString($disposition, $documented['headers']['Content-Disposition']['description'], "The documentation names the $disposition case");
		}
	}

	/**
	 * A downscaled picture (force_serve_as=picture) is the same media type as its source,
	 * served inline, and that type is one the document lists.
	 */
	#[DataProvider('backends')]
	public function testAResizedPictureKeepsItsFormatAndIsDocumented(string $backend): void
	{
		self::Storage($backend, ['productpictures']);
		self::grant(['MASTER_DATA_EDIT', 'STOCK_VIEW']);
		$documented = self::DocumentedServeResponse();

		$image = imagecreatetruecolor(400, 300);
		imagefilledrectangle($image, 0, 0, 199, 149, imagecolorallocate($image, 230, 40, 40));
		ob_start();
		imagejpeg($image);
		$jpeg = (string)ob_get_clean();

		foreach ([['resize.png', self::MakePng(400, 300), 'image/png'], ['resize.jpg', $jpeg, 'image/jpeg']] as [$name, $bytes, $type])
		{
			$this->expectStatus(fn () => self::$files->UploadFile(self::requestWithRawBody('PUT', $bytes), new Response(), ['group' => 'productpictures', 'fileName' => base64_encode($name)]), 204, "$name accepted");
			$response = $this->expectStatus(fn () => self::$files->ServeFile(self::request('GET', ['force_serve_as' => 'picture', 'best_fit_width' => '32']), new Response(), ['group' => 'productpictures', 'fileName' => base64_encode($name)]), 200, "$name resized");

			self::assertSame(32, getimagesizefromstring((string)$response->getBody())[0], "$name was downscaled");
			self::assertSame($type, $response->getHeaderLine('Content-Type'), "The resized $name keeps its source format");
			self::assertArrayHasKey($response->getHeaderLine('Content-Type'), $documented['content']);
			self::assertStringStartsWith('inline;', $response->getHeaderLine('Content-Disposition'));
		}
	}

	/**
	 * Raw bytes are documented without a JSON Schema type (OAS 3.2 "Working with Binary
	 * Data"): every image, application/pdf and application/octet-stream media type entry
	 * has the empty schema, with neither type nor format. (A format: binary elsewhere, such
	 * as a multipart/form-data part, would be legitimate and is not forbidden.)
	 */
	public function testRawBinaryPayloadsAreDocumentedWithAnEmptySchema(): void
	{
		$spec = json_decode(file_get_contents(VICTUAL_ROOT_PATH . '/victual.openapi.json'), true);
		$rawEntries = [];
		$walk = function ($node, string $path) use (&$walk, &$rawEntries): void
		{
			if (!is_array($node))
			{
				return;
			}

			if (isset($node['content']) && is_array($node['content']))
			{
				foreach ($node['content'] as $mediaType => $entry)
				{
					$isRaw = str_starts_with($mediaType, 'image/') || $mediaType === 'application/pdf' || $mediaType === 'application/octet-stream';

					if ($isRaw)
					{
						$rawEntries[] = [$path . '/content/' . $mediaType, $entry['schema'] ?? null];
					}
				}
			}

			foreach ($node as $key => $child)
			{
				$walk($child, $path . '/' . $key);
			}
		};
		$walk($spec, '');

		self::assertGreaterThanOrEqual(10, count($rawEntries), 'the files and label byte endpoints are all seen');

		foreach ($rawEntries as [$where, $schema])
		{
			self::assertSame([], $schema, "$where is raw bytes and has the empty schema");
			self::assertArrayNotHasKey('type', (array)$schema, "$where carries no type");
			self::assertArrayNotHasKey('format', (array)$schema, "$where carries no format");
		}
	}

	/**
	 * What goes in comes out unchanged: the bytes of a PNG, a PDF whose second line is
	 * non-UTF-8, and a zip-like payload, through PUT then GET, with no JSON string or base64
	 * transformation, compared exactly and by digest.
	 */
	#[DataProvider('backends')]
	public function testNonTextBytesRoundTripByteForByte(string $backend): void
	{
		self::Storage($backend, ['productpictures', 'equipmentmanuals', 'userfiles']);
		self::grant(['ADMIN']); // ADMIN: an unreferenced userfile is ADMIN only (#905); the assertions below are about types and names

		$zipLike = "PK\x03\x04\xFF\x00\xFE\x80";
		self::assertFalse(mb_check_encoding(self::$pdf, 'UTF-8'), 'the PDF fixture is not valid UTF-8');
		self::assertFalse(mb_check_encoding($zipLike, 'UTF-8'), 'neither is the zip-like payload');

		foreach ([['productpictures', 'raw.png', self::$png], ['equipmentmanuals', 'raw.pdf', self::$pdf], ['userfiles', 'raw.zip', $zipLike]] as [$group, $name, $bytes])
		{
			$this->expectStatus(fn () => self::$files->UploadFile(self::requestWithRawBody('PUT', $bytes), new Response(), ['group' => $group, 'fileName' => base64_encode($name)]), 204, "$name accepted");
			$response = $this->expectStatus(fn () => self::$files->ServeFile(self::request(), new Response(), ['group' => $group, 'fileName' => base64_encode($name)]), 200, "$name served");
			$body = (string)$response->getBody();

			self::assertSame($bytes, $body, "$name comes back byte for byte");
			self::assertSame(hash('sha256', $bytes), hash('sha256', $body), "$name comes back with the same digest");
			self::assertNull(json_decode($body, true), "$name is not a JSON rendering of itself");
			self::assertNotSame(base64_encode($bytes), $body, "$name is not base64 text");
		}
	}

	/**
	 * The second BASE64 name in the route argument is the name the download is offered
	 * under; the stored file is still the first one.
	 */
	public function testTheDownloadNameIsTheSecondEncodedName(): void
	{
		$storage = self::Storage('filesystem', ['userfiles']);
		self::grant(['ADMIN']); // ADMIN: an unreferenced userfile is ADMIN only (#905); the assertions below are about types and names

		$storage->Write('userfiles', 'stored-name.txt', 'contents');

		$args = ['group' => 'userfiles', 'fileName' => base64_encode('stored-name.txt') . '_' . base64_encode('what the user asked for.txt')];
		$response = $this->expectStatus(fn () => self::$files->ServeFile(self::request(), new Response(), $args), 200, 'Served under two names');

		self::assertSame('contents', (string)$response->getBody(), 'The first name is the file that was read');
		// RFC 5987, so that a quote or a space in the name cannot end the parameter.
		self::assertSame("attachment; filename*=UTF-8''what%20the%20user%20asked%20for.txt", $response->getHeaderLine('Content-Disposition'), 'The second name is what it is offered as');
	}

	/**
	 * An upload is refused when the extension is not one the group takes, when the content
	 * is not what the extension claims, and when the name is already taken - and in every
	 * case the store is left exactly as it was.
	 */
	#[DataProvider('backends')]
	public function testUploadRefusalsLeaveTheStoreAsItWas(string $backend): void
	{
		self::Storage($backend, ['productpictures']);
		self::grant(['MASTER_DATA_EDIT', 'STOCK_VIEW']);

		// An extension the group does not accept. svg is deliberately absent from every
		// image list, being a script document.
		$this->expectStatus(fn () => self::$files->UploadFile(self::requestWithRawBody('PUT', '<svg xmlns="http://www.w3.org/2000/svg"/>'), new Response(), ['group' => 'productpictures', 'fileName' => base64_encode('drawing.svg')]), 400, 'Extension the group does not accept');
		self::assertNull(self::DurableBytes($backend, 'productpictures', 'drawing.svg'), 'and nothing was stored');

		// An image extension over content that is not an image: stored, checked, removed.
		$this->expectStatus(fn () => self::$files->UploadFile(self::requestWithRawBody('PUT', '<html><script>alert(1)</script></html>'), new Response(), ['group' => 'productpictures', 'fileName' => base64_encode('script.png')]), 400, 'Content that is not the image the name claims');
		self::assertNull(self::DurableBytes($backend, 'productpictures', 'script.png'), 'and what was written while checking is taken back out');

		// A name that is already taken: the exclusive create is what stops one caller
		// replacing another's picture by guessing its name.
		$this->expectStatus(fn () => self::$files->UploadFile(self::requestWithRawBody('PUT', self::$png), new Response(), ['group' => 'productpictures', 'fileName' => base64_encode('taken.png')]), 204, 'First upload accepted');
		$refused = $this->expectStatus(fn () => self::$files->UploadFile(self::requestWithRawBody('PUT', 'replacement'), new Response(), ['group' => 'productpictures', 'fileName' => base64_encode('taken.png')]), 400, 'Second upload of the same name refused');
		self::assertSame(['error_message' => 'Error while creating file taken.png'], json_decode((string)$refused->getBody(), true), 'with the message the files API has always answered');
		self::assertSame(self::$png, self::DurableBytes($backend, 'productpictures', 'taken.png'), 'and the first caller\'s bytes are untouched');

		// A file name that is not one.
		$this->expectStatus(fn () => self::$files->UploadFile(self::requestWithRawBody('PUT', self::$png), new Response(), ['group' => 'productpictures', 'fileName' => base64_encode('no-extension')]), 400, 'A name with no extension is refused');
	}

	/**
	 * A body over the effective limit is a 413 rather than the 400 every other upload
	 * failure gets, because it is the one refusal a client can act on by sending less -
	 * and nothing partial is left in the store.
	 */
	#[DataProvider('backends')]
	public function testAnUploadOverTheLimitAnswers413AndStoresNothing(string $backend): void
	{
		self::Storage($backend, ['userfiles']);
		self::grant(['MASTER_DATA_EDIT']);

		$body = str_repeat('a', FileSizeLimit::EffectiveMaxBytes() + 1);
		$response = $this->expectStatus(
			fn () => self::$files->UploadFile(self::requestWithRawBody('PUT', $body), new Response(), ['group' => 'userfiles', 'fileName' => base64_encode('oversized.txt')]),
			413,
			'A body over the limit'
		);

		self::assertStringContainsString('FILE_STORAGE_MAX_SIZE_MB', (string)$response->getBody(), 'The refusal names the limit');
		self::assertNull(self::DurableBytes($backend, 'userfiles', 'oversized.txt'), 'and nothing, partial or whole, was kept');
		self::assertNotContains('oversized.txt', self::DurableNames($backend, 'userfiles'), 'not even an empty file under the name');
	}

	/**
	 * A Content-Type the body parser or PHP consumes before the upload can read it (JSON and
	 * +json, form encoded, XML and +xml, multipart) is a 415 with the standard error body,
	 * and nothing is stored: not a file, and not an empty one under the name. Such an upload
	 * used to answer 204 and keep 0 bytes (issue #1035). Every other type, a file's own
	 * type included, and a request that names no type at all, still store their full bytes.
	 */
	#[DataProvider('backends')]
	public function testAnUploadWithAnotherContentTypeAnswers415AndStoresNothing(string $backend): void
	{
		self::Storage($backend, ['userfiles']);
		self::grant(['MASTER_DATA_EDIT']);

		$refused = [
			'application/x-www-form-urlencoded', 'application/json', 'application/json; charset=utf-8', 'Application/JSON',
			'application/vnd.api+json', 'application/xml', 'text/xml', 'application/atom+xml', 'text/foo+xml',
			'multipart/form-data; boundary=x',
		];
		foreach ($refused as $i => $type)
		{
			$name = "wrong-type-$i.txt";
			$request = self::requestWithRawBody('PUT', 'a=b', $type);
			// What Slim's body parsing middleware leaves behind: parsed, and the stream at EOF
			$request->getBody()->getContents();
			$request = $request->withParsedBody(['a' => 'b']);

			$response = $this->expectStatus(fn () => self::$files->UploadFile($request, new Response(), ['group' => 'userfiles', 'fileName' => base64_encode($name)]), 415, "$type refused");
			self::assertSame(['error_message' => 'Send the file as application/octet-stream; this content type is parsed as form or structured data.'], json_decode((string)$response->getBody(), true), 'with the standard error body');
			self::assertNull(self::DurableBytes($backend, 'userfiles', $name), "$type stored nothing");
			self::assertNotContains($name, self::DurableNames($backend, 'userfiles'), "and no empty file under the name for $type");
		}

		$stored = ['application/octet-stream', 'Application/Octet-Stream; charset=binary', 'application/pdf', 'image/png', 'text/plain; charset=utf-8', 'application/vnd.api', null];
		foreach ($stored as $i => $type)
		{
			$name = "right-type-$i.txt";
			$this->expectStatus(fn () => self::$files->UploadFile(self::requestWithRawBody('PUT', 'the bytes', $type), new Response(), ['group' => 'userfiles', 'fileName' => base64_encode($name)]), 204, ($type ?? 'no Content-Type') . ' accepted');
			self::assertSame('the bytes', self::DurableBytes($backend, 'userfiles', $name), 'and the bytes arrive whole');
		}
	}

	/**
	 * The 415 is documented on the operation, with the same error schema as its 413.
	 */
	public function testTheDocumentCarriesThe415OnTheUpload(): void
	{
		$document = json_decode((string)file_get_contents(VICTUAL_ROOT_PATH . '/victual.openapi.json'), true);
		$put = $document['paths']['/files/{group}/{fileName}']['put'];

		self::assertArrayHasKey('415', $put['responses']);
		self::assertSame($put['responses']['413']['content'], $put['responses']['415']['content'], 'in the error body the 413 uses');
		self::assertSame(['application/octet-stream'], array_keys($put['requestBody']['content']), 'and the one request type is the one that is accepted');
	}

	/**
	 * Every route refuses a file name that is not one before a backend sees it, which is
	 * what keeps the traversal the filesystem backend would otherwise perform out of reach
	 * of the files API.
	 */
	#[DataProvider('backends')]
	public function testTheApiRefusesANameThatCouldEscapeItsGroup(string $backend): void
	{
		self::Storage($backend, ['productpictures']);
		self::grant(['MASTER_DATA_EDIT', 'STOCK_VIEW']);

		$escaped = VICTUAL_DATAPATH . '/storagefiles-api-escape.txt';

		foreach (['../../storagefiles-api-escape.txt', '/storagefiles-api-escape.txt', 'sub/storagefiles-api-escape.txt'] as $hostileName)
		{
			$args = ['group' => 'productpictures', 'fileName' => base64_encode($hostileName)];

			$this->expectStatus(fn () => self::$files->UploadFile(self::requestWithRawBody('PUT', 'escaped'), new Response(), $args), 400, "Upload refuses " . urlencode($hostileName));
			$this->expectStatus(fn () => self::$files->ServeFile(self::request(), new Response(), $args), 400, "Serve refuses " . urlencode($hostileName));
			$this->expectStatus(fn () => self::$files->DeleteFile(self::request('DELETE'), new Response(), $args), 400, "Delete refuses " . urlencode($hostileName));
		}

		self::assertFileDoesNotExist($escaped, 'No refused name reached the filesystem');
		self::assertSame([], self::DurableNames($backend, 'sub'), 'and none of them created a group of its own');
	}

	/**
	 * IsValidFileName refuses a name containing a null byte, so every route answers 400
	 * on both backends. Without this check, the database driver would truncate at the
	 * null byte (storing "bypass.svg" instead of "bypass.svg\0.txt", bypassing the
	 * extension allow-list), and the filesystem backend would raise an uncaught ValueError.
	 */
	#[DataProvider('backends')]
	public function testANullByteInAFileNameIsRefused(string $backend): void
	{
		self::Storage($backend, ['productpictures', 'userfiles']);
		self::grant(['MASTER_DATA_EDIT', 'STOCK_VIEW']);

		self::assertFalse(IsValidFileName("null\0byte.png"), 'A null byte is not part of a valid file name');

		// On both backends, an upload with a null byte in the filename is refused
		$this->expectStatus(fn () => self::$files->UploadFile(self::requestWithRawBody('PUT', self::$png), new Response(), ['group' => 'productpictures', 'fileName' => base64_encode("null\0byte.png")]), 400, 'Uploading with a null byte in the filename is refused');
		self::assertSame([], self::DurableNames($backend, 'productpictures'), 'Nothing was stored');

		// Specifically, the defect in the database backend: a filename with a null byte
		// that has a deceptive extension (e.g., "bypass.svg\0.txt") is refused, and nothing
		// is stored, even though before the fix the extension check would have seen "txt"
		// (the truncated name).
		$this->expectStatus(fn () => self::$files->UploadFile(self::requestWithRawBody('PUT', '<svg xmlns="http://www.w3.org/2000/svg"/>'), new Response(), ['group' => 'userfiles', 'fileName' => base64_encode("bypass.svg\0.txt")]), 400, 'Even with a deceptive extension, a null byte in the filename is refused');
		self::assertSame([], self::DurableNames($backend, 'userfiles'), 'Nothing was stored');

		// Negative control: the same SVG under its own name is still refused by the
		// userfiles allow list.
		$this->expectStatus(fn () => self::$files->UploadFile(self::requestWithRawBody('PUT', '<svg xmlns="http://www.w3.org/2000/svg"/>'), new Response(), ['group' => 'userfiles', 'fileName' => base64_encode('honest.svg')]), 400, 'SVG is still refused in userfiles');
		self::assertSame([], self::DurableNames($backend, 'userfiles'), 'Nothing was stored');
	}

	private static function fileCases(): array
	{
		return [
			'productpictures' => ['PRODUCT_PICTURES', 'picture.png', self::$png],
			'recipepictures' => ['RECIPE_PICTURES', 'recipe.png', self::$png],
			'equipmentmanuals' => ['EQUIPMENT_MANUALS', 'manual.pdf', self::$pdf],
			'userfiles' => ['USERFILES', 'attachment.txt', 'an attached note, in plain text and nothing else'],
			'userpictures' => ['USER_PICTURES', 'avatar.png', self::$png]
		];
	}

	public function testFilePermissionsSeparateUploadReadAndDelete(): void
	{
		$cases = self::fileCases();
		self::assertEqualsCanonicalizing(array_keys($cases), array_keys(FilesApiController::GROUP_WRITE_PERMISSIONS));
		$storage = self::Storage('filesystem', array_keys($cases));
		foreach ($cases as $group => [$resource, $name, $body])
		{
			$args = ['group' => $group, 'fileName' => base64_encode($name)];
			$upload = fn () => self::$files->UploadFile(self::requestWithRawBody('PUT', $body), new Response(), $args);
			$read = fn () => self::$files->ServeFile(self::request(), new Response(), $args);
			$delete = fn () => self::$files->DeleteFile(self::request('DELETE'), new Response(), $args);

			self::grant([$resource . '_DELETE']);
			$this->expectStatus($upload, 403, "$group delete cannot upload");
			self::assertFalse($storage->Exists($group, $name));

			self::grant([$resource . '_CREATE']);
			$this->expectStatus($upload, 204, "$group upload");
			$this->expectStatus($read, 403, "$group upload cannot read");
			$this->expectStatus($delete, 403, "$group upload cannot delete");
			self::assertTrue($storage->Exists($group, $name));

			if ($group !== 'userfiles')
			{
				self::grant([$resource . '_READ']);
				$served = $this->expectStatus($read, 200, "$group direct read");
				self::assertSame($body, (string)$served->getBody());
				$this->expectStatus($delete, 403, "$group read cannot delete");
			}

			self::grant([$resource . '_DELETE']);
			$this->expectStatus($read, 403, "$group delete cannot read");
			$this->expectStatus($delete, 204, "$group delete");
			self::assertFalse($storage->Exists($group, $name));
		}
	}

	public function testHouseholdRolesReadUploadAndDeleteFiles(): void
	{
		$cases = self::fileCases();
		// An avatar owned by someone else excludes the self-editor exception.
		self::$db->prepare("INSERT INTO users(id, username, password, picture_file_name) VALUES (9121, 'role-avatar-owner', 'fixture', ?)")
			->execute([$cases['userpictures'][1]]);
		$all = array_keys($cases);
		$pictures = ['productpictures', 'recipepictures'];
		$household = [...$pictures, 'equipmentmanuals', 'userpictures'];
		// An unattached userfile can be uploaded and deleted by the manager. Only ADMIN can read it.
		$roles = [
			'ADMIN' => [$all, $all],
			'HOUSEHOLD_MANAGER' => [$household, [...$pictures, 'equipmentmanuals', 'userfiles']],
			'ADULT' => [$household, ['recipepictures', 'equipmentmanuals']],
			'CHILD' => [$pictures, []],
			'GUEST' => [$pictures, []],
		];
		foreach ($roles as $role => [$reads, $writes])
		{
			self::grant([]);
			$assign = self::$db->prepare('INSERT INTO user_roles (user_id, role_id) SELECT ?, id FROM roles WHERE code = ? AND builtin = 1');
			$assign->execute([self::CALLER_ID, $role]);
			self::assertSame(1, $assign->rowCount(), $role);
			$storage = self::Storage('database', $all);
			foreach ($cases as $group => [, $name, $body])
			{
				$args = ['group' => $group, 'fileName' => base64_encode($name)];
				$write = in_array($group, $writes, true);
				$read = in_array($group, $reads, true);
				$this->expectStatus(fn () => self::$files->UploadFile(self::requestWithRawBody('PUT', $body), new Response(), $args),
					$write ? 204 : 403, "$role uploads $group");
				self::assertSame($write ? $body : null, self::DurableBytes('database', $group, $name), "$role uploads $group");
				if (!$write)
				{
					// Exercise both remaining operations on a file that exists.
					$storage->Write($group, $name, $body);
				}
				$served = $this->expectStatus(fn () => self::$files->ServeFile(self::request(), new Response(), $args),
					$read ? 200 : 403, "$role reads $group");
				if ($read)
				{
					self::assertSame($body, (string)$served->getBody(), "$role reads $group");
				}
				$this->expectStatus(fn () => self::$files->DeleteFile(self::request('DELETE'), new Response(), $args),
					$write ? 204 : 403, "$role deletes $group");
				self::assertSame($write ? null : $body, self::DurableBytes('database', $group, $name), "$role deletes $group");
			}
		}
	}

	public function testSelfEditorCanUploadAFreshAvatarButCannotWriteAnotherUsersName(): void
	{
		$storage = self::Storage('filesystem', ['userpictures']);
		self::$db->exec("INSERT INTO users(id, username, password, picture_file_name) VALUES (9120, 'avatar-owner', 'fixture', 'claimed.png')");
		self::grant(['USERS_EDIT_SELF']);
		$upload = fn ($name) => self::$files->UploadFile(self::requestWithRawBody('PUT', self::$png), new Response(), [
			'group' => 'userpictures', 'fileName' => base64_encode($name)
		]);
		$this->expectStatus(fn () => $upload('claimed.png'), 403, 'A missing file may already have another owner');
		self::grant(['USER_PICTURES_CREATE', 'USER_PICTURES_DELETE']);
		$this->expectStatus(fn () => $upload('claimed.png'), 204, 'Can upload for an owner the caller can administer');
		$this->expectStatus(fn () => self::$files->DeleteFile(self::request('DELETE'), new Response(), [
			'group' => 'userpictures', 'fileName' => base64_encode('claimed.png')
		]), 204, 'Can delete for that owner');
		self::$db->exec("INSERT INTO user_permissions(user_id, permission_id) SELECT 9120, id FROM permission_hierarchy WHERE name = 'ADMIN'");
		$this->expectStatus(fn () => $upload('claimed.png'), 403, 'A direct create grant cannot administer a stronger owner');
		$this->expectStatus(fn () => self::$files->DeleteFile(self::request('DELETE'), new Response(), [
			'group' => 'userpictures', 'fileName' => base64_encode('claimed__downscaledto32x32.png')
		]), 403, 'A derivative follows the owner of the original');
		self::grant(['USERS_EDIT_SELF']);
		self::assertFalse($storage->Exists('userpictures', 'claimed.png'));
		$this->expectStatus(fn () => $upload('fresh.png'), 204, 'A new avatar can be uploaded before attachment');
		$this->expectStatus(fn () => self::$files->DeleteFile(self::request('DELETE'), new Response(), [
			'group' => 'userpictures', 'fileName' => base64_encode('fresh.png')
		]), 403, 'An unattached file is not the current avatar');
		self::assertTrue($storage->Exists('userpictures', 'fresh.png'));
	}

	/**
	 * Reading a group the caller has no permission for is refused before the file is
	 * looked up. The refusals themselves are RbacTest's (testFileGroupReadPolicies); what is
	 * asserted here is that a permitted read serves the actual bytes and a refused one serves
	 * none. userfiles has no leaf of its own: an unreferenced file is ADMIN only (#905), and
	 * the owner rule is UserfileOwnerReadTest's.
	 */
	public function testReadingAGroupWithoutItsPermissionServesNothing(): void
	{
		$storage = self::Storage('filesystem', ['recipepictures', 'userfiles']);
		$storage->Write('recipepictures', 'secret-recipe.png', self::$png);
		$storage->Write('userfiles', 'open-attachment.txt', 'open');

		self::grant([]);
		$this->expectStatus(fn () => self::$files->ServeFile(self::request(), new Response(), ['group' => 'recipepictures', 'fileName' => base64_encode('secret-recipe.png')]), 403, 'A stored file is still refused without RECIPES_VIEW');

		// Was a 200 until #905: this group used to be open to any authenticated caller.
		$this->expectStatus(fn () => self::$files->ServeFile(self::request(), new Response(), ['group' => 'userfiles', 'fileName' => base64_encode('open-attachment.txt')]), 403, 'An unreferenced userfile is refused to a caller holding nothing');

		self::grant(['RECIPES_VIEW']);
		$served = $this->expectStatus(fn () => self::$files->ServeFile(self::request(), new Response(), ['group' => 'recipepictures', 'fileName' => base64_encode('secret-recipe.png')]), 200, 'and is served with it');
		self::assertSame(self::$png, (string)$served->getBody(), 'The permitted read is of the real bytes');

		self::grant(['ADMIN']);
		$open = $this->expectStatus(fn () => self::$files->ServeFile(self::request(), new Response(), ['group' => 'userfiles', 'fileName' => base64_encode('open-attachment.txt')]), 200, 'ADMIN reads the unreferenced userfile');
		self::assertSame('open', (string)$open->getBody());
	}

	/**
	 * A requested best-fit size snaps to the nearest size the cache is allowed to hold, so
	 * that a client asking for a size nobody listed still gets a picture while the number
	 * of distinct copies of one image stays bounded (sweep S10).
	 */
	public function testABestFitSizeSnapsToAnAllowedCacheSize(): void
	{
		$backend = 'filesystem';
		$storage = self::Storage($backend, ['productpictures']);
		self::grant(['MASTER_DATA_EDIT', 'STOCK_VIEW']);

		// 1200x900, so that every allowed size below is a genuine reduction: ImageResize
		// does not enlarge, and a source smaller than the requested size would come back
		// at its own height and make the snapping unobservable.
		$storage->Write('productpictures', 'snap.png', self::MakePng(1200, 900));

		foreach ([[401, 400], [33, 32], [48, 32], [1000000, 800], [1, 32]] as [$requested, $expected])
		{
			$response = $this->expectStatus(
				fn () => self::$files->ServeFile(self::request('GET', ['force_serve_as' => 'picture', 'best_fit_height' => (string)$requested]), new Response(), ['group' => 'productpictures', 'fileName' => base64_encode('snap.png')]),
				200,
				"best_fit_height=$requested"
			);

			self::assertSame($expected, getimagesizefromstring((string)$response->getBody())[1], "best_fit_height=$requested is served at $expected");
		}

		$cached = array_values(array_filter(self::DurableNames($backend, 'productpictures'), fn ($name) => str_starts_with($name, 'snap' . FilesService::DOWNSCALED_INFIX)));
		sort($cached);
		self::assertSame([
			'snap' . FilesService::DOWNSCALED_INFIX . '32xauto.png',
			'snap' . FilesService::DOWNSCALED_INFIX . '400xauto.png',
			'snap' . FilesService::DOWNSCALED_INFIX . '800xauto.png'
		], $cached, 'Five requested heights produced three cache entries, one per allowed size');

		// Width is snapped by the same rule, and is what a userfield picture asks for.
		$byWidth = $this->expectStatus(
			fn () => self::$files->ServeFile(self::request('GET', ['force_serve_as' => 'picture', 'best_fit_width' => '249']), new Response(), ['group' => 'productpictures', 'fileName' => base64_encode('snap.png')]),
			200,
			'best_fit_width=249'
		);
		self::assertSame(250, getimagesizefromstring((string)$byWidth->getBody())[0], 'best_fit_width=249 is served at 250');

		// A non-numeric or empty size is not a size at all, and is ignored rather than
		// snapped - the original is served.
		$original = $this->expectStatus(
			fn () => self::$files->ServeFile(self::request('GET', ['force_serve_as' => 'picture', 'best_fit_height' => 'huge']), new Response(), ['group' => 'productpictures', 'fileName' => base64_encode('snap.png')]),
			200,
			'best_fit_height=huge'
		);
		self::assertSame(900, getimagesizefromstring((string)$original->getBody())[1], 'A size that is not a number leaves the picture alone');
	}

	/**
	 * The own-picture read exception: every authenticated user's avatar renders in the nav
	 * bar, so reading their own picture needs nothing beyond being logged in.
	 *
	 * RbacTest covers what the exception refuses (a caller claiming somebody else's
	 * picture name, and a name two rows claim); it cannot cover what it permits, because
	 * no file exists there and every permitted read ends in a 404. This one stores the
	 * picture first, so the exception is measured by the bytes it hands back. Each case is
	 * its own process because VICTUAL_USER_PICTURE_FILE_NAME cannot be redefined, and the
	 * same subprocess is run against both backends because which one FileStorage selects
	 * is the FILE_STORAGE setting's answer, read at boot.
	 */
	public function testAnOwnPictureIsServedWithoutUsersRead(): void
	{
		$own = self::MakePng(64, 64);
		$other = self::MakePng(48, 48);

		// Written through both backends, so that whichever the subprocess is configured
		// for finds them.
		foreach (['filesystem', 'database'] as $backend)
		{
			$storage = self::Storage($backend, ['userpictures']);
			$storage->Write('userpictures', 'storagefiles-own.png', $own);
			$storage->Write('userpictures', 'storagefiles-other.png', $other);
		}

		self::$db->exec("INSERT INTO users(id, username, password, picture_file_name) VALUES (9100, 'storagefiles-picture-owner', 'fixture', 'storagefiles-own.png')");
		self::$db->exec("INSERT INTO users(id, username, password, picture_file_name) VALUES (9101, 'storagefiles-picture-other', 'fixture', 'storagefiles-other.png')");

		foreach (['filesystem' => 'FilesystemStorage', 'database' => 'DatabaseStorage'] as $setting => $expectedClass)
		{
			// The caller (9100) holds no permission at all, so a 200 here is the
			// own-picture exception and nothing else.
			$result = self::runSubprocess($setting, ['SERVE', '9100', 'storagefiles-own.png', 'storagefiles-own.png']);
			self::assertSame($expectedClass, $result['backend'], "FILE_STORAGE=$setting selects $expectedClass");
			self::assertSame(200, $result['status'], "Own picture served on the $setting backend");
			self::assertSame(hash('sha256', $own), $result['sha256'], 'and it is the caller\'s own picture, byte identical');

			// The negative control: the same caller, the same group, somebody else's
			// picture. Without USERS_READ the exception is all they had.
			$refused = self::runSubprocess($setting, ['SERVE', '9100', 'storagefiles-own.png', 'storagefiles-other.png']);
			self::assertSame(403, $refused['status'], "Another user's picture is refused on the $setting backend");
			self::assertNull($refused['sha256'], 'and no bytes were served');
		}
	}

	/**
	 * The own-picture exception is for the caller's own avatar and never for a derivative
	 * name: users.picture_file_name is caller-writable (USERS_EDIT_SELF), so a name that is
	 * "<victim>__downscaledto32x32.png" must not be a way to a thumbnail of the victim's
	 * picture, neither one cached already (#941) nor one created for the request.
	 */
	public function testTheOwnPictureExceptionNeverCreatesADerivativeForADerivativeName(): void
	{
		$force = json_encode(['force_serve_as' => 'picture', 'best_fit_height' => '32', 'best_fit_width' => '32']);
		$derivative = 'ownpic-victim__downscaledto32x32.png';

		self::$db->exec("INSERT INTO users(id, username, password, picture_file_name) VALUES (9110, 'ownpic-victim', 'fixture', 'ownpic-victim.png')");
		self::$db->exec("INSERT INTO users(id, username, password, picture_file_name) VALUES (9111, 'ownpic-attacker', 'fixture', '$derivative')");

		foreach (['filesystem', 'database'] as $setting)
		{
			self::Storage($setting, ['userpictures'])->Write('userpictures', 'ownpic-victim.png', self::MakePng(64, 64));

			// (a) The victim has no derivative yet: the attacker's request creates nothing
			$refused = self::runSubprocess($setting, ['SERVE', '9111', $derivative, $derivative, $force]);
			self::assertSame(403, $refused['status'], "$setting: a derivative name is not an own picture, and nothing is created for it");
			self::assertSame(['ownpic-victim.png'], self::DurableNames($setting, 'userpictures'), "$setting: nothing was stored under the victim's prefix");
		}
	}

	/**
	 * A user's own avatar thumbnail is served without USERS_READ, but another user who names the
	 * cached derivative of that avatar, with or without the force option, gets 403 and no bytes, on
	 * both backends.
	 */
	public function testTheOwnPictureExceptionNeverServesACachedDerivativeOfSomeoneElsesPicture(): void
	{
		$force = json_encode(['force_serve_as' => 'picture', 'best_fit_height' => '32', 'best_fit_width' => '32']);
		$derivative = 'ownpic2-victim__downscaledto32x32.png';

		self::$db->exec("INSERT INTO users(id, username, password, picture_file_name) VALUES (9112, 'ownpic2-victim2', 'fixture', 'ownpic2-victim.png')");
		self::$db->exec("INSERT INTO users(id, username, password, picture_file_name) VALUES (9113, 'ownpic-attacker2', 'fixture', '$derivative')");

		foreach (['filesystem', 'database'] as $setting)
		{
			self::Storage($setting, ['userpictures'])->Write('userpictures', 'ownpic2-victim.png', self::MakePng(64, 64));

			// (c) The caller's own avatar, with the same force option, is still served without USERS_READ
			$own = self::runSubprocess($setting, ['SERVE', '9112', 'ownpic2-victim.png', 'ownpic2-victim.png', $force]);
			self::assertSame(200, $own['status'], "$setting: the real avatar thumbnail is served");
			self::assertContains($derivative, self::DurableNames($setting, 'userpictures'), "$setting: and that is what cached the derivative");

			// (b) With the derivative cached by the victim's own request, it is still refused,
			// with or without the force option (#941)
			foreach ([$force, null] as $query)
			{
				$arguments = ['SERVE', '9113', $derivative, $derivative];
				if ($query !== null)
				{
					$arguments[] = $query;
				}
				$cached = self::runSubprocess($setting, $arguments);
				self::assertSame(403, $cached['status'], "$setting: the cached derivative is refused" . ($query === null ? ' without the option' : ' with it'));
				self::assertNull($cached['sha256'], "$setting: and no bytes were served");
			}
		}
	}

	/**
	 * A picture request that names a derivative is derived from the name as asked in every
	 * group but userfiles, which reduces it to its root (UserfileOwnerPolicy). Master's
	 * behaviour for the picture groups is kept.
	 */
	#[DataProvider('backends')]
	public function testOnlyUserfilesDerivesFromTheRootOfADerivativeName(string $backend): void
	{
		self::Storage($backend, ['productpictures']);
		self::grant(['ADMIN']);
		$this->expectStatus(fn () => self::$files->UploadFile(self::requestWithRawBody('PUT', self::$png), new Response(), ['group' => 'productpictures', 'fileName' => base64_encode('pp.png')]), 204, 'upload');
		$query = ['force_serve_as' => 'picture', 'best_fit_width' => '32'];
		$this->expectStatus(fn () => self::$files->ServeFile(self::request('GET', $query), new Response(), ['group' => 'productpictures', 'fileName' => base64_encode('pp.png')]), 200, 'first thumbnail');
		$d1 = 'pp__downscaledtoautox32.png';
		self::assertContains($d1, self::DurableNames($backend, 'productpictures'));

		self::grant([]);
		$this->expectStatus(fn () => self::$files->ServeFile(self::request('GET', ['force_serve_as' => 'picture', 'best_fit_width' => '64']), new Response(), ['group' => 'productpictures', 'fileName' => base64_encode($d1)]), 403, 'refused without STOCK_VIEW');
		self::grant(['STOCK_VIEW']);
		$this->expectStatus(fn () => self::$files->ServeFile(self::request('GET', ['force_serve_as' => 'picture', 'best_fit_width' => '64']), new Response(), ['group' => 'productpictures', 'fileName' => base64_encode($d1)]), 200, 'served under STOCK_VIEW');
		self::assertContains('pp__downscaledtoautox32__downscaledtoautox64.png', self::DurableNames($backend, 'productpictures'), 'derived from the name as asked, as before');
	}

	// -------------------------------------------------------------------------------
	// Fixtures and plumbing
	// -------------------------------------------------------------------------------

	/**
	 * Installs and returns the named backend as the one FileStorage::GetInstance() hands
	 * out, so that FilesService and FilesApiController - which both resolve the backend
	 * through it - run against the backend this case is about. The setting itself is fixed
	 * for the process (a constant), so the selection it drives is checked separately, in a
	 * subprocess.
	 */
	private static function Storage(string $backend, array $groupsToEmpty = []): FileStorage
	{
		$instance = $backend === 'database' ? new DatabaseStorage() : new FilesystemStorage();
		(new ReflectionProperty(FileStorage::class, 'Instance'))->setValue(null, $instance);

		// Every case states what it expects the whole of a group to hold, so it starts from
		// a group holding nothing - the datapath and the schema outlive a single method,
		// and an exclusive Create() against a leftover file would fail for the wrong reason.
		foreach ($groupsToEmpty as $group)
		{
			foreach (self::DurableNames($backend, $group) as $name)
			{
				$instance->Delete($group, $name);
			}
		}

		return $instance;
	}

	/**
	 * Drops the installed backend so that the next GetInstance() resolves the setting the
	 * way a request would.
	 */
	private static function ResetBackendSelection(): void
	{
		(new ReflectionProperty(FileStorage::class, 'Instance'))->setValue(null, null);
	}

	/**
	 * Every name the medium itself holds for this group - a directory listing, or the
	 * rows in the files table - never the backend's own answer about them.
	 *
	 * @return string[]
	 */
	private static function DurableNames(string $backend, string $group): array
	{
		if ($backend === 'database')
		{
			$statement = self::$db->prepare('SELECT name FROM files WHERE file_group = ? ORDER BY name');
			$statement->execute([$group]);

			return $statement->fetchAll(PDO::FETCH_COLUMN);
		}

		$folder = self::$storageRoot . '/' . $group;
		if (!is_dir($folder))
		{
			return [];
		}

		$names = array_values(array_diff(scandir($folder), ['.', '..']));
		sort($names);

		return $names;
	}

	/**
	 * The bytes the medium itself holds under this name, or null when it holds none.
	 */
	private static function DurableBytes(string $backend, string $group, string $name): ?string
	{
		if ($backend === 'database')
		{
			$statement = self::$db->prepare('SELECT content FROM files WHERE file_group = ? AND name = ?');
			$statement->execute([$group, $name]);
			$statement->bindColumn(1, $content, PDO::PARAM_LOB);

			if ($statement->fetch(PDO::FETCH_BOUND) === false)
			{
				return null;
			}

			return is_resource($content) ? stream_get_contents($content) : (string)$content;
		}

		$path = self::$storageRoot . '/' . $group . '/' . $name;

		return is_file($path) ? file_get_contents($path) : null;
	}

	/**
	 * Everything a backend's Read() hands back, as bytes.
	 */
	private static function ReadAll(FileStorage $storage, string $group, string $name): ?string
	{
		$stream = $storage->Read($group, $name);
		if ($stream === null)
		{
			return null;
		}

		$content = stream_get_contents($stream);
		fclose($stream);

		return (string)$content;
	}

	/**
	 * A readable stream over the given bytes, which is the shape an upload arrives in.
	 *
	 * @return resource
	 */
	private static function StreamOf(string $bytes)
	{
		$stream = fopen('php://temp', 'w+b');
		fwrite($stream, $bytes);
		rewind($stream);

		return $stream;
	}

	/**
	 * A PNG of the given size, generated rather than committed so that the round trip
	 * compares real image bytes without a fixture file to keep in step.
	 */
	private static function MakePng(int $width, int $height): string
	{
		$image = imagecreatetruecolor($width, $height);
		imagefilledrectangle($image, 0, 0, $width - 1, $height - 1, imagecolorallocate($image, 10, 120, 200));
		// A second block, so that a downscaled copy is not a flat colour and a comparison
		// between two sizes has something to be different about.
		imagefilledrectangle($image, 0, 0, max(1, intdiv($width, 2)), max(1, intdiv($height, 2)), imagecolorallocate($image, 230, 40, 40));

		ob_start();
		imagepng($image);
		$bytes = (string)ob_get_clean();

		// No imagedestroy(): it has had no effect since PHP 8.0, where a GdImage became an
		// object the collector frees, and PHP 8.5 deprecates saying it.

		return $bytes;
	}

	/** A GET (or the given method) PSR-7 request to the API with the given query parameters. */
	private static function request(string $method = 'GET', array $queryParams = [])
	{
		return (new ServerRequestFactory())->createServerRequest($method, 'http://localhost/api')->withQueryParams($queryParams);
	}

	/** A PSR-7 request whose body is the given raw bytes. */
	private static function requestWithRawBody(string $method, string $bytes, ?string $contentType = null)
	{
		$request = (new ServerRequestFactory())->createServerRequest($method, 'http://localhost/api')
			->withBody((new StreamFactory())->createStream($bytes));

		return $contentType === null ? $request : $request->withHeader('Content-Type', $contentType);
	}

	/** Replaces the caller's permissions and roles with the named permissions. */
	private static function grant(array $names): void
	{
		self::$db->exec('DELETE FROM user_permissions WHERE user_id = ' . self::CALLER_ID . '; DELETE FROM user_roles WHERE user_id = ' . self::CALLER_ID);
		$statement = self::$db->prepare('INSERT INTO user_permissions (user_id, permission_id) SELECT ' . self::CALLER_ID . ', id FROM permission_hierarchy WHERE name = ?');
		foreach ($names as $name)
		{
			$statement->execute([$name]);
		}
	}

	/**
	 * A permission refusal thrown above HandleApiCall arrives as an exception rather than
	 * a response, because calling a controller directly skips Slim's error middleware.
	 */
	private function expectStatus(callable $work, int $expected, string $message)
	{
		try
		{
			$response = $work();
			$actual = $response->getStatusCode();
		}
		catch (HttpException $ex)
		{
			$actual = $ex->getCode();
			$response = null;
		}

		self::assertSame($expected, $actual, "$message: expected $expected, got $actual " . ($response === null ? '' : (string)$response->getBody()));

		return $response;
	}

	/**
	 * @param string[] $arguments The helper's own argument list, starting with its mode
	 * @return array{backend: string, status: int|null, sha256: string|null}
	 */
	private static function runSubprocess(string $fileStorageSetting, array $arguments, array $extraEnvironment = []): array
	{
		$inherited = array_filter(array_merge($_SERVER, $_ENV), 'is_scalar');
		$environment = array_merge($inherited, [
			'STORAGEFILES_TEST_SCHEMA' => self::Schema(),
			'PHPUNIT_DB_NAME' => getenv('PHPUNIT_DB_NAME'),
			'VICTUAL_DATAPATH' => getenv('VICTUAL_DATAPATH'),
			'VICTUAL_ROOT' => VICTUAL_ROOT_PATH,
			'VICTUAL_FILE_STORAGE' => $fileStorageSetting,
			'PGHOST' => getenv('PGHOST'),
			'PGPORT' => getenv('PGPORT'),
			'PGUSER' => getenv('PGUSER'),
			'PGPASSWORD' => getenv('PGPASSWORD')
		], $extraEnvironment);

		$finished = Subprocess::Completed(Subprocess::run(array_merge([PHP_BINARY, __DIR__ . '/storagefiles-subprocess-helper.php'], $arguments), $environment));
		$output = $finished['stdout'];
		$errors = $finished['stderr'];

		$result = json_decode((string)$output, true);
		self::assertIsArray($result, 'The storage files helper printed no JSON for ' . implode(' ', $arguments) . ". stdout: $output\nstderr: $errors");

		return $result;
	}
}
