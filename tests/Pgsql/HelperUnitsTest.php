<?php

namespace Victual\Tests\Pgsql;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Slim\Psr7\Factory\ServerRequestFactory;
use Victual\Helpers\CachePaths;
use Victual\Helpers\CanonicalJson;
use Victual\Helpers\ECanonicalizationFailed;
use Victual\Helpers\ERequirementNotMet;
use Victual\Helpers\Grocycode;
use Victual\Helpers\InstallationCountry;
use Victual\Helpers\PrerequisiteChecker;
use Victual\Services\ApiKeyService;
use Victual\Services\ApplicationService;
use Victual\Services\CalendarService;
use Victual\Services\DatabaseService;
use Victual\Services\LocalizationService;
use Victual\Services\Time\Instant;
use Victual\Services\UserfieldsService;
use Victual\Tests\Support\PgsqlSchemaTestCase;
use Victual\Tests\Support\Subprocess;

/**
 * The helpers and services nothing else in the suite reaches: the global functions in
 * helpers/extensions.php, the two startup validators, the Grocycode parser, the label
 * subsystem's canonicalizer, the stderr logger, the route cache naming, and the calendar,
 * userfield, localization and application services.
 *
 * Plan 33 (docs/plans/33-coverage-floor.md) is why they are together: each is small, and
 * several need no database at all. The class extends PgsqlSchemaTestCase anyway, because
 * one phase is one class (harness brief section 2) and the services in it do need the
 * migrated schema; the database-free cases simply never touch self::Pdo().
 *
 * ParseApiDateTime() and API_DATE_TIME_PATTERN are deliberately absent. They are the
 * subject of tests/Pgsql/WireContractTest.php:940-1288 under ADR-0028, and a second set of
 * assertions over the same contract would be two documents of one rule.
 */
class HelperUnitsTest extends PgsqlSchemaTestCase
{
	private static PDO $db;

	/** Scratch directory for the cases that need real files (EmptyFolder, Setting overrides). */
	private static string $scratch;

	/** canStartWithout()'s answers, keyed by extension name: one probe per name per run. */
	private static array $startableWithout = [];

	/**
	 * Boots the migrated schema, inserts the caller user (id 9000) the permission cases act as,
	 * creates the scratch directory, and seeds the userfield and calendar fixtures.
	 */
	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();

		self::$db = self::Pdo();

		self::$db->exec("INSERT INTO users(id, username, password) VALUES (9000, 'helperunits-caller', 'fixture')");

		self::$scratch = sys_get_temp_dir() . '/victual-helperunits-' . getmypid();
		mkdir(self::$scratch, 0700, true);

		self::seedUserfieldFixtures();
		self::seedCalendarFixtures();
	}

	/**
	 * Deletes the scratch directory before the schema is torn down.
	 */
	public static function tearDownAfterClass(): void
	{
		self::RemoveRecursively(self::$scratch);

		parent::tearDownAfterClass();
	}

	/**
	 * Deletes a directory and everything under it; a path that is not a directory is ignored.
	 *
	 * @param string $path The directory to remove
	 */
	private static function RemoveRecursively(string $path): void
	{
		if (!is_dir($path))
		{
			return;
		}

		foreach (glob($path . '/*') as $entry)
		{
			is_dir($entry) ? self::RemoveRecursively($entry) : @unlink($entry);
		}

		@rmdir($path);
	}

	/**
	 * Replaces the caller's direct permissions with exactly the named ones. Copied from
	 * tests/Pgsql/RbacTest.php:73-78 - the permission tables are the only place the acting
	 * identity's rights live, so rewriting them is how a test changes who it is.
	 */
	private static function grant(array $names): void
	{
		self::$db->exec('DELETE FROM user_permissions WHERE user_id = 9000; DELETE FROM user_roles WHERE user_id = 9000');

		$statement = self::$db->prepare('INSERT INTO user_permissions (user_id, permission_id) SELECT 9000, id FROM permission_hierarchy WHERE name = ?');

		foreach ($names as $name)
		{
			$statement->execute([$name]);
		}
	}

	// ----------------------------------------------------------- the subprocess half

	/**
	 * Runs one task of tests/Pgsql/helperunits-subprocess-helper.php and returns the JSON
	 * it printed.
	 *
	 * @param array $spec The task spec
	 * @param array $settings VICTUAL_* environment overrides, without the prefix
	 * @param array $arguments Extra interpreter arguments, e.g. -n to start without php.ini
	 * @param array $raw Environment entries passed through under their own names
	 * @return array{ok: bool, class?: string, message?: string, result?: array}
	 */
	private static function runHelper(array $spec, array $settings = [], array $arguments = [], array $raw = []): array
	{
		// -n drops the ini scan directory, so the two extensions the measurement itself needs
		// have to be asked for by name: pcov, or the prepend below finds no driver and
		// everything these subprocesses reach is silently unmeasured, and tokenizer, which
		// php-code-coverage's static analysis uses when it writes the file out at shutdown.
		// Neither is a requirement of the subject, and tokenizer is not the extension any of
		// these cases is about missing.
		if (in_array('-n', $arguments, true))
		{
			$arguments = array_merge($arguments, ['-d', 'extension=pcov', '-d', 'extension=tokenizer']);
		}

		$arguments = self::withoutUnloadableExtensionRequests($arguments);

		$command = array_merge(
			[PHP_BINARY],
			$arguments,
			// -n drops the ini scan directory, and with it the coverage prepend the suite
			// hooks at the interpreter - so the two lines it needs are passed back by hand,
			// and the prepend itself does nothing when VICTUAL_COVERAGE_DIR is unset.
			[
				'-d', 'auto_prepend_file=' . VICTUAL_ROOT_PATH . '/.devtools/coverage/prepend.php',
				'-d', 'pcov.directory=' . VICTUAL_ROOT_PATH,
				'-d', 'pcov.enabled=1'
			],
			// Stdout is the JSON answer and nothing else, the same protocol
			// bootstrap-subprocess-helper.php:40-43 states: a diagnostic goes to stderr, where
			// the decode below reports it, rather than arriving in front of the answer and
			// reducing json_decode() to null. It has to be set here rather than with ini_set()
			// in the helper, because a startup warning is printed before the helper's first
			// statement runs.
			//
			// The logger task is the exception: logLines() asserts on the exact set of lines
			// its subject wrote to stderr, so that task's stderr is not a channel anything
			// else may write to. Nothing it runs emits a diagnostic; if something starts to,
			// the assertion says so instead of a decode failing somewhere else.
			$spec['task'] === 'logger' ? [] : ['-d', 'display_errors=stderr'],
			[
				__DIR__ . '/helperunits-subprocess-helper.php',
				base64_encode(json_encode($spec))
			]
		);

		$environment = array_filter(array_merge($_SERVER, $_ENV), 'is_scalar');
		$environment['VICTUAL_ROOT'] = VICTUAL_ROOT_PATH;
		$environment['VICTUAL_DATAPATH'] = self::$scratch;

		// run-tests.sh exports DIFFTEST_SQLITE_RUNTIME for the whole suite, which would make
		// every one of these boots the differential harness. The one case that wants it asks
		// for it by name instead, so that this phase answers the same question whether it is
		// started by the suite or on its own.
		unset($environment[\Victual\Services\Database\DatabaseDialect::SQLITE_TOOLING_ENV]);

		foreach ($settings as $name => $value)
		{
			$environment['VICTUAL_' . $name] = $value;
		}

		foreach ($raw as $name => $value)
		{
			$environment[$name] = $value;
		}

		$finished = Subprocess::Completed(Subprocess::run($command, $environment));
		$output = $finished['stdout'];
		$errors = $finished['stderr'];

		$decoded = json_decode((string)$output, true);
		self::assertIsArray($decoded, "the helper printed no JSON for task {$spec['task']}. stdout: $output\nstderr: $errors");

		$decoded['stderr'] = $errors;

		return $decoded;
	}

	/**
	 * Drops an "-d extension=NAME" request this build cannot honour, and leaves every other
	 * argument alone.
	 *
	 * A request for a name with no shared object (see isLoadableModule()) is a startup warning
	 * for something that is either compiled in, and needs no request, or absent, and cannot be
	 * conjured by one - and under -n there is no php.ini to send that warning anywhere but
	 * stdout, in front of the JSON answer. Asking only for what exists is right on both builds.
	 *
	 * @param string[] $arguments
	 * @return string[]
	 */
	private static function withoutUnloadableExtensionRequests(array $arguments): array
	{
		$kept = [];

		for ($index = 0; $index < count($arguments); $index++)
		{
			$name = ($arguments[$index] === '-d' && isset($arguments[$index + 1]))
				? (preg_match('/^extension=(\w+)$/', $arguments[$index + 1], $match) ? $match[1] : null)
				: null;

			if ($name !== null && !self::isLoadableModule($name))
			{
				$index++;

				continue;
			}

			$kept[] = $arguments[$index];
		}

		return $kept;
	}

	/**
	 * Whether "-d extension=$extension" can do anything on this build: a shared object has to
	 * exist for the request to be honoured.
	 *
	 * This is the one fact the two helpers around it turn on, and the two builds this suite runs
	 * on disagree about it. The official php:*-cli image the Dockerfile's dev target is built
	 * from compiles PDO, pdo_sqlite, sqlite3 and tokenizer into the interpreter, ships no
	 * php.ini, and has no pgsql extension at all; Debian's packaging - what
	 * shivammathur/setup-php installs for the CI suite job - ships every one of them as a
	 * loadable module. Nothing in any subject below changes between them; what changes is what
	 * an argument to the interpreter can still do.
	 */
	private static function isLoadableModule(string $extension): bool
	{
		return is_file(((string)ini_get('extension_dir')) . '/' . $extension . '.so');
	}

	/**
	 * Whether a subprocess of this interpreter can be started *without* $extension, which is
	 * the precondition of every case below that is about a deployment missing a driver.
	 *
	 * -n drops the ini scan directory, and with it every module loaded from there - and only
	 * those. An extension compiled into the interpreter is present in every process it starts
	 * and no argument takes it away again, so those cases can run on the CI runner and cannot
	 * run in this repository's own image. They say which it is rather than asserting something
	 * the interpreter they got is unable to express.
	 *
	 * Measured rather than inferred, because the obvious inferences are both wrong here: a
	 * shared object in extension_dir proves nothing (the dev image compiles pdo_sqlite in and
	 * *also* leaves behind the pdo_sqlite.so docker-php-ext-install built for it), and
	 * extension_loaded() in this process cannot tell a compiled-in extension from one an ini
	 * enabled. The one thing that answers the question is an interpreter started the way the
	 * case will start it.
	 */
	private static function canStartWithout(string $extension): bool
	{
		if (!preg_match('/^\w+$/', $extension))
		{
			self::fail("not an extension name: $extension");
		}

		if (!array_key_exists($extension, self::$startableWithout))
		{
			$finished = Subprocess::Completed(Subprocess::run([PHP_BINARY, '-n', '-r', "echo extension_loaded('$extension') ? 'loaded' : 'absent';"]));
			$answer = trim($finished['stdout']);
			$errors = $finished['stderr'];

			self::assertContains($answer, ['loaded', 'absent'], "the probe for $extension answered \"$answer\". stderr: $errors");

			self::$startableWithout[$extension] = $answer === 'absent';
		}

		return self::$startableWithout[$extension];
	}

	/**
	 * Skips the case when an interpreter started with -n cannot have $extensions: each has to be
	 * compiled in, or be a shared object in extension_dir that "-d extension=NAME" can load. A PHP
	 * from Nix has neither, because every extension is in a store path of its own that only its ini
	 * files name.
	 */
	private static function requireUnderDashN(string ...$extensions): void
	{
		foreach ($extensions as $extension)
		{
			if (!self::isLoadableModule($extension) && self::canStartWithout($extension))
			{
				self::markTestSkipped("this PHP build has no $extension under -n: it is not compiled in, and extension_dir has no $extension.so");
			}
		}
	}

	/**
	 * The configuration validator's verdict on one set of VICTUAL_* values.
	 *
	 * Every case is its own process because the values under test are constants, and PHP
	 * cannot redefine one (harness brief gotcha 5).
	 */
	private static function validateConfiguration(array $settings, array $userSettings = [], array $defines = []): array
	{
		$spec = ['task' => 'configuration'];

		if ($userSettings !== [])
		{
			$spec['user_settings'] = $userSettings;
		}

		if ($defines !== [])
		{
			$spec['defines'] = $defines;
		}

		return self::runHelper($spec, $settings);
	}

	/**
	 * Asserts that the configuration validator accepts the given VICTUAL_* values.
	 *
	 * @param array $settings VICTUAL_* overrides, without the prefix
	 * @param string $why What makes the configuration valid, used as the failure message
	 */
	private static function assertConfigurationAccepted(array $settings, string $why): void
	{
		$verdict = self::validateConfiguration($settings);

		self::assertTrue($verdict['ok'], "$why, but the validator refused it: " . ($verdict['message'] ?? ''));
	}

	/**
	 * Asserts that the configuration validator throws EInvalidConfig for the given values and that
	 * the message contains the expected text.
	 *
	 * @param array $settings VICTUAL_* overrides, without the prefix
	 * @param string $expectedInMessage Text the refusal message has to contain
	 * @param string $why Why the configuration is invalid, used as the failure message
	 * @param array $userSettings Default user settings planted before config-dist.php runs
	 * @param array $defines Constants defined in the subprocess after the settings are read
	 */
	private static function assertConfigurationRefused(array $settings, string $expectedInMessage, string $why, array $userSettings = [], array $defines = []): void
	{
		$verdict = self::validateConfiguration($settings, $userSettings, $defines);

		self::assertFalse($verdict['ok'], "$why, but the validator accepted it");
		self::assertSame('Victual\\Helpers\\EInvalidConfig', $verdict['class'], 'the refusal is the configuration exception');
		self::assertStringContainsString($expectedInMessage, $verdict['message'], 'the refusal names what is wrong');
	}

	// ================================================================ helpers/extensions.php

	/**
	 * The array search helpers back every "look this up in a result set I already have"
	 * call in the services, so "no match" has to be a value and not a crash.
	 */
	public function testFindObjectInArrayByPropertyValueReturnsTheFirstMatchOrNull()
	{
		$rows = [
			(object)['id' => 1, 'name' => 'first'],
			(object)['id' => 2, 'name' => 'second'],
			(object)['id' => 2, 'name' => 'shadowed']
		];

		self::assertSame('first', FindObjectInArrayByPropertyValue($rows, 'id', 1)->name);
		self::assertSame('second', FindObjectInArrayByPropertyValue($rows, 'id', 2)->name, 'the first of two matches wins');
		self::assertNull(FindObjectInArrayByPropertyValue($rows, 'id', 99), 'no match is null, not an error');
		self::assertNull(FindObjectInArrayByPropertyValue([], 'id', 1), 'an empty collection matches nothing');
	}

	/**
	 * Proves that FindAllObjectsInArrayByPropertyValue() filters by equality, '>' or '<', and
	 * that an operator it does not name matches nothing.
	 */
	public function testFindAllObjectsInArrayByPropertyValueAppliesTheNamedComparison()
	{
		$rows = [
			(object)['amount' => 1],
			(object)['amount' => 5],
			(object)['amount' => 9]
		];

		self::assertSame([5], array_column(FindAllObjectsInArrayByPropertyValue($rows, 'amount', 5), 'amount'));
		self::assertSame([9], array_column(FindAllObjectsInArrayByPropertyValue($rows, 'amount', 5, '>'), 'amount'));
		self::assertSame([1], array_column(FindAllObjectsInArrayByPropertyValue($rows, 'amount', 5, '<'), 'amount'));

		// Documented: an operator the switch does not name matches nothing, rather than
		// falling back to equality
		self::assertSame([], FindAllObjectsInArrayByPropertyValue($rows, 'amount', 5, '>='));
		self::assertSame([], FindAllObjectsInArrayByPropertyValue([], 'amount', 5));
	}

	/**
	 * Proves that FindAllItemsInArrayByValue() filters plain values by equality, '>' or '<', and
	 * that an operator it does not name matches nothing.
	 */
	public function testFindAllItemsInArrayByValueAppliesTheNamedComparison()
	{
		$items = [1, 5, 9];

		self::assertSame([5], FindAllItemsInArrayByValue($items, 5));
		self::assertSame([9], FindAllItemsInArrayByValue($items, 5, '>'));
		self::assertSame([1], FindAllItemsInArrayByValue($items, 5, '<'));
		self::assertSame([], FindAllItemsInArrayByValue($items, 5, '<>'), 'an unknown operator matches nothing');
		self::assertSame([], FindAllItemsInArrayByValue([], 5));
	}

	/**
	 * Proves that SumArrayValue() adds a property across objects, converting strings and null,
	 * and returns zero for an empty collection.
	 */
	public function testSumArrayValueAddsThePropertyAsAFloat()
	{
		$rows = [
			(object)['price' => '1.50'],
			(object)['price' => 2],
			(object)['price' => null]
		];

		self::assertSame(3.5, SumArrayValue($rows, 'price'), 'a string amount and a null both convert');
		self::assertSame(0, SumArrayValue([], 'price'), 'an empty collection sums to zero');
	}

	/**
	 * Proves that GetClassConstants() returns all constants of a class, or only those whose name
	 * starts with the given prefix.
	 */
	public function testGetClassConstantsReturnsEverythingOrOnlyThePrefixedOnes()
	{
		$all = GetClassConstants(UserfieldsService::class);
		$prefixed = GetClassConstants(UserfieldsService::class, 'USERFIELD_TYPE_');

		self::assertArrayHasKey('USERFIELD_TYPE_CHECKBOX', $all);
		self::assertSame('checkbox', $all['USERFIELD_TYPE_CHECKBOX']);
		self::assertSame($all, $prefixed, 'this class has nothing but USERFIELD_TYPE_ constants');

		// A negative control, so that "the prefix filtered something" is not vacuous
		self::assertArrayHasKey('MAGIC', GetClassConstants(Grocycode::class));
		self::assertSame([], GetClassConstants(Grocycode::class, 'USERFIELD_TYPE_'));
	}

	/**
	 * Proves that RandomString() returns the requested length from the given or default
	 * alphanumeric alphabet, and that two draws differ.
	 */
	public function testRandomStringHasTheRequestedLengthAndUsesOnlyTheAllowedCharacters()
	{
		self::assertSame('', RandomString(0), 'zero characters is the empty string');
		self::assertSame(40, strlen(RandomString(40)));
		self::assertSame('aaaaa', RandomString(5, 'a'), 'a one character alphabet has one answer');
		self::assertSame(1, preg_match('/^[0-9a-zA-Z]{64}$/', RandomString(64)), 'the default alphabet is alphanumeric');

		// Session keys and API keys are drawn from this, so two draws must not agree
		self::assertNotSame(RandomString(32), RandomString(32));
	}

	/**
	 * Proves that IsAssociativeArray() is false for empty arrays and lists keyed from zero in
	 * order, and true for any other key layout.
	 */
	public function testIsAssociativeArrayDistinguishesAMapFromAList()
	{
		self::assertFalse(IsAssociativeArray([]), 'the empty array is a list');
		self::assertFalse(IsAssociativeArray(['a', 'b']));
		self::assertTrue(IsAssociativeArray(['key' => 'value']));
		self::assertTrue(IsAssociativeArray([1 => 'a', 0 => 'b']), 'out of order integer keys are a map');
		self::assertTrue(IsAssociativeArray([5 => 'a']), 'a list that does not start at zero is a map');
	}

	/**
	 * best_before_date and purchased_date are written through this, so a date the calendar
	 * does not have has to be refused rather than rolled over into the next month.
	 */
	public function testIsIsoDateAcceptsOnlyRealDatesInYmdForm()
	{
		self::assertTrue(IsIsoDate('2026-09-21'));
		self::assertTrue(IsIsoDate('2024-02-29'), 'a leap day of a leap year is a date');
		self::assertTrue(IsIsoDate('2000-02-29'), 'a century divisible by 400 is a leap year');

		self::assertFalse(IsIsoDate('2026-02-29'), 'the 29th of February 2026 does not exist');
		self::assertFalse(IsIsoDate('1900-02-29'), 'a century not divisible by 400 is not a leap year');
		self::assertFalse(IsIsoDate('2026-04-31'), 'April has thirty days');
		self::assertFalse(IsIsoDate('2026-13-01'), 'there is no thirteenth month');
		self::assertFalse(IsIsoDate(''), 'the empty string is not a date');
		self::assertFalse(IsIsoDate('2026-9-1'), 'the form is zero padded');
		self::assertFalse(IsIsoDate('2026-09-21 14:30:00'), 'a date and time is not a date');
		self::assertFalse(IsIsoDate('tomorrow'), 'a relative expression is not a date');
	}

	/**
	 * Proves that BoolToString() renders 'true' and 'false' and BoolToInt() renders 1 and 0.
	 */
	public function testBoolToStringAndBoolToIntRenderBothValues()
	{
		self::assertSame('true', BoolToString(true));
		self::assertSame('false', BoolToString(false));
		self::assertSame(1, BoolToInt(true));
		self::assertSame(0, BoolToInt(false));
	}

	/**
	 * Proves that ExternalSettingValue() trims line breaks, turns 'true' and 'false' into booleans
	 * regardless of case, and leaves any other text as a string.
	 */
	public function testExternalSettingValueTrimsLineBreaksAndReadsTheBooleanWords()
	{
		self::assertTrue(ExternalSettingValue('true'));
		self::assertTrue(ExternalSettingValue("TRUE\n"), 'case and a trailing newline are both tolerated');
		self::assertFalse(ExternalSettingValue('False'));
		self::assertSame('pgsql', ExternalSettingValue("pgsql\r\n"));
		self::assertSame('', ExternalSettingValue(''), 'an empty override stays an empty string');
		self::assertSame(' true ', ExternalSettingValue(' true '), 'only line breaks are trimmed, so a padded word stays a string');
	}

	/**
	 * Setting()'s precedence is the whole of how an installation is configured without a
	 * writable config.php (helpers/extensions.php:389-410), so all four of its outcomes
	 * are asserted: an already-defined constant, an override file, an environment
	 * variable, and the default.
	 *
	 * The names are unique to this test because a constant cannot be undefined again.
	 */
	public function testSettingPrefersAnAlreadyDefinedValueThenAFileThenTheEnvironmentThenTheDefault()
	{
		$overrides = VICTUAL_DATAPATH . '/settingoverrides';
		@mkdir($overrides, 0700, true);

		// Both variables and the override file are process wide: a failure at any assertion
		// below would otherwise leave them set for every later test in the run, so the undo
		// runs in a finally rather than as trailing statements.
		$originalFromFile = getenv('VICTUAL_HELPERUNITS_FROM_FILE');
		$originalFromEnv = getenv('VICTUAL_HELPERUNITS_FROM_ENV');

		try
		{
			define('VICTUAL_HELPERUNITS_PREDEFINED', 'already set');
			Setting('HELPERUNITS_PREDEFINED', 'default that must not win');
			self::assertSame('already set', VICTUAL_HELPERUNITS_PREDEFINED, 'an existing constant is never overwritten');

			file_put_contents($overrides . '/HELPERUNITS_FROM_FILE.txt', "from the file\n");
			putenv('VICTUAL_HELPERUNITS_FROM_FILE=from the environment');
			Setting('HELPERUNITS_FROM_FILE', 'from the default');
			self::assertSame('from the file', VICTUAL_HELPERUNITS_FROM_FILE, 'the override file outranks the environment');

			putenv('VICTUAL_HELPERUNITS_FROM_ENV=false');
			Setting('HELPERUNITS_FROM_ENV', 'from the default');
			self::assertFalse(VICTUAL_HELPERUNITS_FROM_ENV, 'the environment outranks the default and "false" arrives as a boolean');

			Setting('HELPERUNITS_FROM_DEFAULT', 42);
			self::assertSame(42, VICTUAL_HELPERUNITS_FROM_DEFAULT, 'with neither, the default is taken unchanged');
		}
		finally
		{
			if ($originalFromFile === false)
			{
				putenv('VICTUAL_HELPERUNITS_FROM_FILE');
			}
			else
			{
				putenv('VICTUAL_HELPERUNITS_FROM_FILE=' . $originalFromFile);
			}

			if ($originalFromEnv === false)
			{
				putenv('VICTUAL_HELPERUNITS_FROM_ENV');
			}
			else
			{
				putenv('VICTUAL_HELPERUNITS_FROM_ENV=' . $originalFromEnv);
			}

			@unlink($overrides . '/HELPERUNITS_FROM_FILE.txt');
		}
	}

	/**
	 * Proves that registering a default user setting twice keeps the first value, and that a
	 * name nobody registered is absent from the registry.
	 */
	public function testDefaultUserSettingKeepsTheFirstRegistrationOfAName()
	{
		global $VICTUAL_DEFAULT_USER_SETTINGS;

		DefaultUserSetting('helperunits_probe', 'first');
		DefaultUserSetting('helperunits_probe', 'second');

		self::assertSame('first', $VICTUAL_DEFAULT_USER_SETTINGS['helperunits_probe']);

		// A negative control: the array is the registry the validator and UsersService read,
		// so a name nobody registered must be absent rather than null
		self::assertArrayNotHasKey('helperunits_never_registered', $VICTUAL_DEFAULT_USER_SETTINGS);

		unset($VICTUAL_DEFAULT_USER_SETTINGS['helperunits_probe']);
	}

	public function testExplicitUserSettingsPreserveDefaultTypesAndStoredNulls(): void
	{
		$userWithOverrides = 9060;
		$userWithoutOverrides = 9061;
		self::$db->exec("INSERT INTO users (id, username, password) VALUES
			(9060, 'helperunits-settings-overrides', 'fixture'),
			(9061, 'helperunits-settings-defaults', 'fixture')");
		$insert = self::$db->prepare('INSERT INTO user_settings (user_id, key, value) VALUES (?, ?, ?)');
		$insert->execute([$userWithOverrides, 'stock_due_soon_days', '0']);
		$insert->execute([$userWithOverrides, 'show_clock_in_header', null]);
		$insert->execute([$userWithOverrides, 'helperunits_custom_setting', '']);
		$insert->execute([$userWithOverrides, 'helperunits_null_setting', null]);

		$users = \Victual\Services\UsersService::GetInstance();
		foreach ([
			$userWithOverrides => ['stock_due_soon_days' => '0', 'show_clock_in_header' => null],
			$userWithoutOverrides => ['stock_due_soon_days' => 5, 'show_clock_in_header' => false]
		] as $user => $expected)
		{
			$settings = $users->GetUserSettings($user);
			foreach ($expected as $key => $value)
			{
				self::assertSame($value, $users->GetUserSetting($user, $key));
				self::assertArrayHasKey($key, $settings);
				self::assertSame($value, $settings[$key]);
			}
		}

		$settings = $users->GetUserSettings($userWithOverrides);
		self::assertSame('', $users->GetUserSetting($userWithOverrides, 'helperunits_custom_setting'));
		self::assertSame('', $settings['helperunits_custom_setting']);
		self::assertNull($users->GetUserSetting($userWithOverrides, 'helperunits_null_setting'));
		self::assertArrayHasKey('helperunits_null_setting', $settings);
		self::assertNull($settings['helperunits_null_setting']);
		self::assertNull($users->GetUserSetting($userWithOverrides, 'helperunits_unknown_setting'));
		self::assertArrayNotHasKey('helperunits_unknown_setting', $settings);
	}

	public function testExplicitUserSettingsUseLiveDefaultsEvenForAMissingUser(): void
	{
		global $VICTUAL_DEFAULT_USER_SETTINGS;
		$missingUser = 9062;
		$stale = 'helperunits_stale_default';
		$removed = 'helperunits_removed_default';
		$added = 'helperunits_added_default';
		self::$db->prepare('INSERT INTO user_settings_defaults (key, value) VALUES (?, ?), (?, ?)')
			->execute([$stale, '99', $removed, 'old']);
		self::$db->prepare('INSERT INTO user_settings (user_id, key, value) VALUES (?, ?, ?)')
			->execute([$missingUser, 'helperunits_orphan_override', 'retained']);

		$VICTUAL_DEFAULT_USER_SETTINGS[$stale] = 17;
		$VICTUAL_DEFAULT_USER_SETTINGS[$added] = false;
		try
		{
			$users = \Victual\Services\UsersService::GetInstance();
			$settings = $users->GetUserSettings($missingUser);
			self::assertSame(17, $users->GetUserSetting($missingUser, $stale));
			self::assertSame(17, $settings[$stale]);
			self::assertSame(false, $users->GetUserSetting($missingUser, $added));
			self::assertSame(false, $settings[$added]);
			self::assertNull($users->GetUserSetting($missingUser, $removed));
			self::assertArrayNotHasKey($removed, $settings);
			self::assertSame('retained', $users->GetUserSetting($missingUser, 'helperunits_orphan_override'));
			self::assertSame('retained', $settings['helperunits_orphan_override']);
		}
		finally
		{
			unset($VICTUAL_DEFAULT_USER_SETTINGS[$stale], $VICTUAL_DEFAULT_USER_SETTINGS[$added]);
		}
	}

	public function testExplicitUserSettingsAndRawFactorsReadFrozenSQLiteTablesInToolingMode(): void
	{
		$code = <<<'PHP'
			<?php
			define('VICTUAL_ROOT_PATH', getenv('VICTUAL_ROOT'));
			define('VICTUAL_DATAPATH', getenv('VICTUAL_DATAPATH'));
			define('VICTUAL_IS_EMBEDDED_INSTALL', false);
			define('VICTUAL_USER_ID', 9000);
			require VICTUAL_ROOT_PATH . '/packages/autoload.php';
			require VICTUAL_ROOT_PATH . '/config-dist.php';
			$pdo = \Victual\Services\DatabaseService::GetInstance()->GetDbConnectionRaw();
			$pdo->exec('CREATE TABLE user_settings (id INTEGER PRIMARY KEY, user_id INTEGER, key TEXT, value TEXT)');
			$pdo->exec("INSERT INTO user_settings (user_id, key, value) VALUES (9000, 'tooling_override', 'stored')");
			$pdo->exec('CREATE TABLE cache__quantity_unit_conversions_resolved (product_id INTEGER, from_qu_id INTEGER, to_qu_id INTEGER, factor TEXT)');
			$pdo->exec("INSERT INTO cache__quantity_unit_conversions_resolved VALUES (1, 2, 3, ' 5e-1 '), (2, 2, 3, NULL), (3, 2, 3, '0'), (4, 2, 3, 'unknown')");
			$users = \Victual\Services\UsersService::GetInstance();
			echo json_encode([
				'settings' => [
					$pdo->query("SELECT victual_user_setting('tooling_override')")->fetchColumn(),
					$users->GetUserSettings(9000)['tooling_override'],
					$users->GetUserSetting(9000, 'stock_due_soon_days')
				],
				'factors' => array_map(fn(int $productId) => \Victual\Services\Database\ProductQuFactor::ReadRaw($productId, 2, 3), [1, 2, 3, 4, 5]),
			], JSON_THROW_ON_ERROR);
			PHP;
		$data = self::$scratch . '/sqlite-explicit-settings';
		mkdir($data, 0700);
		$probe = $data . '/read-settings.php';
		file_put_contents($probe, $code);
		$environment = array_merge(array_filter(array_merge($_SERVER, $_ENV), 'is_scalar'), [
			'VICTUAL_ROOT' => VICTUAL_ROOT_PATH,
			'VICTUAL_DATAPATH' => $data,
			'VICTUAL_DB_DRIVER' => 'sqlite',
			\Victual\Services\Database\DatabaseDialect::SQLITE_TOOLING_ENV => '1'
		]);
		$result = Subprocess::Completed(Subprocess::run([PHP_BINARY, $probe], $environment));
		$decoded = json_decode($result['stdout'], true);
		self::assertSame(['stored', 'stored', 5], $decoded['settings'] ?? null, $result['stderr']);
		self::assertSame([' 5e-1 ', null, '0', 'unknown', false], $decoded['factors'] ?? null, $result['stderr']);
	}

	/**
	 * Proves that GetUserDisplayName() uses first and last name, then whichever one is set,
	 * then the username.
	 */
	public function testGetUserDisplayNameFallsBackThroughTheNameFieldsToTheUsername()
	{
		self::assertSame('Ada Lovelace', GetUserDisplayName((object)['first_name' => 'Ada', 'last_name' => 'Lovelace', 'username' => 'ada']));
		self::assertSame('Ada', GetUserDisplayName((object)['first_name' => 'Ada', 'last_name' => '', 'username' => 'ada']));
		self::assertSame('Lovelace', GetUserDisplayName((object)['first_name' => null, 'last_name' => 'Lovelace', 'username' => 'ada']));
		self::assertSame('ada', GetUserDisplayName((object)['first_name' => null, 'last_name' => null, 'username' => 'ada']));
	}

	/**
	 * Proves that IsValidFileName() accepts names with an extension and refuses path separators,
	 * a missing extension, a semicolon, a null byte and the empty string.
	 */
	public function testIsValidFileNameRefusesPathSeparatorsAndNamesWithoutAnExtension()
	{
		self::assertTrue(IsValidFileName('picture.png'));
		self::assertTrue(IsValidFileName('two.dots.png'));

		self::assertFalse(IsValidFileName('folder/picture.png'), 'a path separator is not part of a file name');
		self::assertFalse(IsValidFileName('..\\windows\\system32.dll'), 'a backslash is refused too');
		self::assertFalse(IsValidFileName('noextension'));
		self::assertFalse(IsValidFileName('semi;colon.png'));
		self::assertFalse(IsValidFileName("null\0byte.png"), 'a null byte is refused');
		self::assertFalse(IsValidFileName(''));
	}

	/**
	 * Proves that IsJsonString() accepts a complete JSON document, including a bare literal,
	 * and refuses malformed or empty input.
	 */
	public function testIsJsonStringAnswersForTheWholeDocument()
	{
		self::assertTrue(IsJsonString('{"a":1}'));
		self::assertTrue(IsJsonString('[]'));
		self::assertTrue(IsJsonString('null'), 'a bare literal is a JSON document');
		self::assertFalse(IsJsonString('{a:1}'));
		self::assertFalse(IsJsonString(''));
	}

	/**
	 * The CIDR test decides whether a reverse proxy is trusted
	 * (REVERSE_PROXY_AUTH_TRUSTED_PROXIES), so "not understood" has to read as "not
	 * trusted" and a v4 address must never fall inside a v6 range.
	 */
	public function testIsIpInCidrComparesPackedAddressesAndRefusesWhatItCannotRead()
	{
		self::assertTrue(IsIpInCidr('10.1.2.3', '10.0.0.0/8'));
		self::assertFalse(IsIpInCidr('11.1.2.3', '10.0.0.0/8'), 'a differing whole byte is outside');

		self::assertTrue(IsIpInCidr('10.128.0.1', '10.128.0.0/9'), 'a prefix that ends inside a byte still matches');
		self::assertFalse(IsIpInCidr('10.0.0.1', '10.128.0.0/9'), 'and still separates');

		self::assertTrue(IsIpInCidr('10.0.0.5', '10.0.0.5'), 'a bare address is an exact comparison');
		self::assertFalse(IsIpInCidr('10.0.0.6', '10.0.0.5'));

		self::assertTrue(IsIpInCidr('203.0.113.9', '0.0.0.0/0'), 'a zero length prefix matches every v4 address');
		self::assertTrue(IsIpInCidr('10.0.0.5', '10.0.0.5/32'), 'a full length prefix is an exact comparison');
		self::assertFalse(IsIpInCidr('10.0.0.6', '10.0.0.5/32'));

		self::assertTrue(IsIpInCidr('fd00::1', 'fd00::/8'), 'IPv6 is compared the same way');
		self::assertFalse(IsIpInCidr('10.0.0.5', 'fd00::/8'), 'a v4 address is never inside a v6 range');
		self::assertFalse(IsIpInCidr('fd00::1', '10.0.0.0/8'), 'nor the reverse');

		self::assertFalse(IsIpInCidr('not an address', '10.0.0.0/8'), 'an unreadable address is not trusted');
		self::assertFalse(IsIpInCidr('10.0.0.5', 'not a range'), 'nor an unreadable bare range');
		self::assertFalse(IsIpInCidr('10.0.0.5', 'not a range/8'), 'nor an unreadable subnet');
		self::assertFalse(IsIpInCidr('10.0.0.5', '10.0.0.0/eight'), 'nor a prefix length that is not a number');
		self::assertFalse(IsIpInCidr('10.0.0.5', '10.0.0.0/33'), 'a prefix longer than the address is refused');
		self::assertFalse(IsIpInCidr('10.0.0.5', '10.0.0.0/-1'), 'and so is a negative one');
	}

	/**
	 * Proves that IsIpInCidrList() matches an address against any entry of a comma separated list,
	 * CIDR ranges and bare addresses alike, and that an empty list matches nothing.
	 */
	public function testIsIpInCidrListMatchesAnyEntryAndAnEmptyListMatchesNothing()
	{
		$list = '10.0.0.0/8, 192.168.1.5 , fd00::/8';

		self::assertTrue(IsIpInCidrList('10.1.2.3', $list));
		self::assertTrue(IsIpInCidrList('192.168.1.5', $list), 'a bare address entry counts');
		self::assertTrue(IsIpInCidrList('fd00::99', $list));
		self::assertFalse(IsIpInCidrList('172.16.0.1', $list), 'an address in no entry is not trusted');

		self::assertFalse(IsIpInCidrList('10.1.2.3', ''), 'an empty list trusts nothing');
		self::assertFalse(IsIpInCidrList('10.1.2.3', ' , , '), 'and neither does a list of nothing but separators');
	}

	/**
	 * Sweep finding S28: escaping a stored URL protects the attribute, not the navigation,
	 * so the scheme is what decides.
	 */
	public function testIsSafeExternalUrlAllowsOnlyTheThreeNavigableSchemesAndRelativeUrls()
	{
		self::assertTrue(IsSafeExternalUrl('https://example.test/page'));
		self::assertTrue(IsSafeExternalUrl('HTTP://example.test'), 'the scheme comparison is case insensitive');
		self::assertTrue(IsSafeExternalUrl('mailto:someone@example.test'));
		self::assertTrue(IsSafeExternalUrl('/products/1'), 'a relative URL cannot leave this origin');
		self::assertTrue(IsSafeExternalUrl(null), 'a missing URL is not a dangerous one');
		self::assertTrue(IsSafeExternalUrl(''));

		self::assertFalse(IsSafeExternalUrl('javascript:alert(1)'));
		self::assertFalse(IsSafeExternalUrl("java\nscript:alert(1)"), 'a control character inside the scheme is ignored by browsers and so here');
		self::assertFalse(IsSafeExternalUrl('  javascript:alert(1)'), 'leading whitespace does not make it relative');
		self::assertFalse(IsSafeExternalUrl('data:text/html;base64,PHNjcmlwdD4='));
		self::assertFalse(IsSafeExternalUrl('ftp://example.test/file'));
	}

	/**
	 * Proves that SafeExternalUrl() returns a safe URL unchanged, replaces an unsafe one with '#',
	 * and returns an empty string for null.
	 */
	public function testSafeExternalUrlKeepsASafeUrlAndReplacesAnUnsafeOneWithAHash()
	{
		self::assertSame('https://example.test/page', SafeExternalUrl('https://example.test/page'));
		self::assertSame('/products/1', SafeExternalUrl('/products/1'));
		self::assertSame('#', SafeExternalUrl('javascript:alert(1)'));
		self::assertSame('', SafeExternalUrl(null), 'a null URL renders as an empty href, not as a hash');
	}

	/**
	 * Proves that IsApiRoutePath() recognises paths under /api/ when the installation is at the
	 * web root, and not other pages or the bare /api.
	 */
	public function testIsApiRoutePathAnswersForTheDefaultInstallationRoot()
	{
		self::assertSame('', VICTUAL_BASE_PATH, 'this process is booted at the installation root');

		self::assertTrue(IsApiRoutePath('/api/stock'));
		self::assertFalse(IsApiRoutePath('/stockoverview'), 'a rendered page is not the API');
		self::assertFalse(IsApiRoutePath('/api'), 'the prefix is /api/, so the bare word is not a route');
	}

	/**
	 * The same question on an installation mounted in a subdirectory, which is the case the
	 * function exists for: Slim's setBasePath() only affects routing, so the request path
	 * still carries the prefix and a bare comparison would answer "not the API" for every
	 * API request - an HTML error page instead of a JSON one.
	 *
	 * A subprocess because VICTUAL_BASE_PATH is a constant.
	 */
	public function testIsApiRoutePathStripsTheBasePathBeforeComparing()
	{
		$paths = ['/victual/api/stock', '/victual/stockoverview', '/api/stock'];
		$verdict = self::runHelper(['task' => 'api-route-path', 'paths' => $paths], ['BASE_PATH' => '/victual']);

		self::assertTrue($verdict['ok'], 'the helper answered: ' . ($verdict['message'] ?? ''));
		self::assertSame('/victual', $verdict['result']['base_path']);

		$answers = $verdict['result']['answers'];
		self::assertTrue($answers['/victual/api/stock'], 'an API request on a mounted installation is an API request');
		self::assertFalse($answers['/victual/stockoverview'], 'and a page on the same installation is not');
	}

	/**
	 * Proves that only the calendar iCal key is readable and shown in full, while user issued
	 * and MCP keys are shown as a masked hint.
	 */
	public function testApiKeyIsReadableOnlyForKeysTheApplicationHasToBeAbleToHandBack()
	{
		$calendarKey = (object)['key_type' => ApiKeyService::API_KEY_TYPE_SPECIAL_PURPOSE_CALENDAR_ICAL, 'api_key' => 'plain-calendar-key', 'key_hint' => 'ykey'];
		$regularKey = (object)['key_type' => ApiKeyService::API_KEY_TYPE_DEFAULT, 'api_key' => str_repeat('a', 64), 'key_hint' => 'wxyz'];
		$mcpKey = (object)['key_type' => ApiKeyService::API_KEY_TYPE_MCP, 'api_key' => str_repeat('b', 64), 'key_hint' => ''];

		self::assertTrue(ApiKeyIsReadable($calendarKey), 'the calendar link cannot be rebuilt from a hash');
		self::assertFalse(ApiKeyIsReadable($regularKey), 'a user issued key is stored hashed');
		self::assertFalse(ApiKeyIsReadable($mcpKey), 'issue #208: an MCP key is user issued too');

		self::assertSame('plain-calendar-key', ApiKeyDisplayValue($calendarKey));
		self::assertSame('••••wxyz', ApiKeyDisplayValue($regularKey), 'a hashed key shows its hint, never the stored value');
		self::assertStringNotContainsString('aaaa', ApiKeyDisplayValue($regularKey));
		self::assertSame('••••', ApiKeyDisplayValue($mcpKey), 'a key created before hints existed shows nothing');
	}

	/**
	 * Proves string_starts_with() and string_ends_with() on matching, non-matching and empty
	 * needles, and on a needle longer than the haystack.
	 */
	public function testStringStartsWithAndStringEndsWith()
	{
		self::assertTrue(string_starts_with('/api/stock', '/api/'));
		self::assertFalse(string_starts_with('/api/stock', 'stock'));
		self::assertTrue(string_starts_with('anything', ''), 'the empty prefix always matches');

		self::assertTrue(string_ends_with('picture.png', '.png'));
		self::assertFalse(string_ends_with('picture.png', '.jpg'));
		self::assertTrue(string_ends_with('anything', ''), 'the empty suffix always matches');
		self::assertFalse(string_ends_with('png', 'picture.png'), 'a needle longer than the haystack does not match');
	}

	/**
	 * Proves that require_frontend_packages() adds each package name to the global list once, even
	 * when two calls name it, and restores the list afterwards.
	 */
	public function testRequireFrontendPackagesCollectsEachPackageOnce()
	{
		global $VICTUAL_REQUIRED_FRONTEND_PACKAGES;

		$before = $VICTUAL_REQUIRED_FRONTEND_PACKAGES;

		require_frontend_packages(['helperunits-a', 'helperunits-b']);
		require_frontend_packages(['helperunits-b', 'helperunits-c']);

		$collected = array_values(array_diff($VICTUAL_REQUIRED_FRONTEND_PACKAGES, $before));
		sort($collected);

		self::assertSame(['helperunits-a', 'helperunits-b', 'helperunits-c'], $collected, 'a package asked for twice is included once');

		$VICTUAL_REQUIRED_FRONTEND_PACKAGES = $before;
	}

	/**
	 * Proves that EmptyFolder() deletes nested files and directories, keeps the folder itself, and
	 * is a no-op on an already empty folder.
	 */
	public function testEmptyFolderRemovesEverythingBelowItAndKeepsTheFolderItself()
	{
		$root = self::$scratch . '/emptyfolder';
		mkdir($root . '/nested/deeper', 0700, true);
		file_put_contents($root . '/top.txt', 'x');
		file_put_contents($root . '/nested/middle.txt', 'x');
		file_put_contents($root . '/nested/deeper/bottom.txt', 'x');

		EmptyFolder($root);

		self::assertDirectoryExists($root, 'the folder itself survives');
		self::assertSame([], glob($root . '/*'), 'and nothing inside it does');
		self::assertFileDoesNotExist($root . '/nested/deeper/bottom.txt');

		// A second call on the now empty folder must be a no-op rather than an error
		EmptyFolder($root);
		self::assertDirectoryExists($root);

		rmdir($root);
	}

	// =============================================================== helpers/CachePaths.php

	/**
	 * The route cache file is named after the two things the compiled route table depends
	 * on, so that changing either produces a different file rather than dispatching the
	 * wrong URLs from a stale one.
	 */
	public function testTheRouteCacheFileIsNamedAfterItsInputsAndTheGlobMatchesIt()
	{
		$file = CachePaths::RouteCacheFile();
		$glob = CachePaths::RouteCacheGlob();

		self::assertStringStartsWith(VICTUAL_VIEWCACHE_PATH . '/route_cache-', $file, 'the file lives in the cache directory');
		self::assertStringEndsWith('.php', $file);
		self::assertSame(VICTUAL_VIEWCACHE_PATH . '/route_cache*.php', $glob);
		self::assertTrue(fnmatch($glob, $file), 'the warmer has to be able to find the file it wrote');

		self::assertSame($file, CachePaths::RouteCacheFile(), 'the same inputs name the same file');
	}

	/**
	 * The other half of that contract: a different VICTUAL_BASE_PATH is a different routing
	 * table, so it has to be a different file name. A subprocess, because the base path is
	 * a constant.
	 */
	public function testADifferentBasePathNamesADifferentRouteCacheFile()
	{
		$mounted = self::runHelper(['task' => 'route-cache-file'], ['BASE_PATH' => '/victual', 'VIEWCACHE_PATH' => self::$scratch]);
		$root = self::runHelper(['task' => 'route-cache-file'], ['BASE_PATH' => '', 'VIEWCACHE_PATH' => self::$scratch]);

		self::assertTrue($mounted['ok'] && $root['ok'], 'both boots answered');
		self::assertNotSame($mounted['result']['file'], $root['result']['file'], 'a cache built for /victual must not be reused at the root');
		self::assertSame($mounted['result']['glob'], $root['result']['glob'], 'the cleanup glob covers both');
		self::assertTrue(fnmatch($mounted['result']['glob'], $mounted['result']['file']));
	}

	// ================================================================ helpers/Grocycode.php

	/**
	 * docs/grocycode.md: the four entity identifiers are the whole set, and a code is the
	 * magic, a type, an id and any number of extra fields.
	 */
	public function testGrocycodeParsesEveryTypeItAccepts()
	{
		foreach ([Grocycode::PRODUCT => 'p', Grocycode::BATTERY => 'b', Grocycode::CHORE => 'c', Grocycode::RECIPE => 'r'] as $constant => $letter)
		{
			self::assertSame($letter, $constant, 'the constant is the letter that appears on the label');

			$parsed = new Grocycode('grcy:' . $letter . ':13');

			self::assertSame($letter, $parsed->GetType());
			self::assertSame('13', $parsed->GetId());
			self::assertSame([], $parsed->GetExtraData(), 'a three part code carries no extra data');
		}

		self::assertSame(['p', 'b', 'c', 'r'], Grocycode::$Items, 'ADR-0011: there is no fifth type');
	}

	/**
	 * Proves that a Grocycode string with fields after the id exposes them through GetExtraData()
	 * in their original order.
	 */
	public function testGrocycodeParsesTheExtraDataFieldsInOrder()
	{
		$stockEntry = new Grocycode('grcy:p:13:60bf8b5244b04');

		self::assertSame('p', $stockEntry->GetType());
		self::assertSame('13', $stockEntry->GetId());
		self::assertSame(['60bf8b5244b04'], $stockEntry->GetExtraData(), 'the documented product/stock entry example');

		$several = new Grocycode('grcy:p:13:first:second:third');
		self::assertSame(['first', 'second', 'third'], $several->GetExtraData(), 'extra fields keep their order');
	}

	/**
	 * Proves that Grocycode::Validate() and the constructor refuse strings without the grcy magic
	 * or with an unknown type, each with the matching exception message.
	 */
	public function testGrocycodeRefusesWhatIsNotAGrocycode()
	{
		$refusals = [
			'vctl:0123456789ABC' => 'Not a Grocycode',
			'' => 'Not a Grocycode',
			'13' => 'Not a Grocycode',
			'GRCY:p:13' => 'Not a Grocycode',
			'grcy:l:13' => 'Unknown Grocycode type',
			'grcy:P:13' => 'Unknown Grocycode type',
			'grcy:product:13' => 'Unknown Grocycode type',
			'grcy' => 'Unknown Grocycode type'
		];

		foreach ($refusals as $code => $expected)
		{
			self::assertFalse(Grocycode::Validate($code), "\"$code\" is not a grocycode");

			try
			{
				new Grocycode($code);
				self::fail("\"$code\" was accepted");
			}
			catch (\Exception $exception)
			{
				self::assertSame($expected, $exception->getMessage(), "the refusal of \"$code\" says which rule it broke");
			}
		}

		self::assertTrue(Grocycode::Validate('grcy:p:13'), 'the negative control: a real code still validates');
	}

	/**
	 * Grocycode refuses codes with no id part or an empty id part, as docs/grocycode.md
	 * specifies three mandatory parts: grcy:type:id. A scanned "grcy:p" with no id or
	 * "grcy:p:" with an empty id is rejected rather than reaching a product query with
	 * a null id.
	 */
	public function testGrocycodeRefusesACodeWithNoId()
	{
		self::assertFalse(Grocycode::Validate('grcy:p'), 'a code with no id part is refused');
		self::assertFalse(Grocycode::Validate('grcy:p:'), 'a code with an empty id part is refused');

		$this->expectException(\Exception::class);
		$this->expectExceptionMessage('Not a Grocycode');

		new Grocycode('grcy:p');
	}

	/**
	 * Proves that the Grocycode constructor throws for an empty or oversized argument list, for
	 * extra data that is not an array, and for an unknown type.
	 */
	public function testGrocycodeRefusesArgumentListsItHasNoOverloadFor()
	{
		$cases = [
			[[], 'No suitable overload found.'],
			[['p', 13, [], 'extra'], 'No suitable overload found.'],
			[['p', 13, 'not an array'], 'Extra data must be array of string'],
			[['l', 13], 'Unknown Grocycode type']
		];

		foreach ($cases as [$arguments, $expected])
		{
			try
			{
				new Grocycode(...$arguments);
				self::fail('accepted ' . json_encode($arguments));
			}
			catch (\Exception $exception)
			{
				self::assertSame($expected, $exception->getMessage());
			}
		}
	}

	/**
	 * FINDING, not a defect in this class: Grocycode still serializes, and five routes
	 * still call it. ADR-0011 (accepted 2026-09-04) says the fork "parses grcy:* indefinitely
	 * and emits it never", and docs/grocycode.md repeats it, but
	 * controllers/StockController.php:447, :866, controllers/ChoresController.php:195,
	 * controllers/RecipesController.php:335 and controllers/BatteriesController.php:173 each
	 * build a Grocycode from data and render __toString() into a barcode image.
	 *
	 * The behaviour is asserted as it stands, because that is what those routes serve today.
	 */
	public function testGrocycodeStillSerializesTheWayTheBarcodeRoutesEmitIt()
	{
		self::assertSame('grcy:p:13', (string)(new Grocycode(Grocycode::PRODUCT, 13)));
		self::assertSame('grcy:b:7', (string)(new Grocycode(Grocycode::BATTERY, 7)));
		self::assertSame('grcy:c:9', (string)(new Grocycode(Grocycode::CHORE, 9)));
		self::assertSame('grcy:r:4', (string)(new Grocycode(Grocycode::RECIPE, 4)));
		self::assertSame('grcy:p:13:60bf8b5244b04', (string)(new Grocycode(Grocycode::PRODUCT, 13, ['60bf8b5244b04'])));

		// What is emitted parses back to what it was built from
		$round = new Grocycode((string)(new Grocycode(Grocycode::PRODUCT, 13, ['abc'])));
		self::assertSame('p', $round->GetType());
		self::assertSame('13', $round->GetId());
		self::assertSame(['abc'], $round->GetExtraData());
	}

	// =============================================================== helpers/CanonicalJson.php

	/**
	 * The two refusals .devtools/labels/canonical-json-tests.php does not reach. That script
	 * runs a 2068 document differential against an ECMAScript oracle, so every rule about
	 * what canonical output looks like is already covered there; what a differential cannot
	 * produce is a document the canonicalizer must not encode at all.
	 */
	public function testCanonicalJsonRefusesADocumentDeeperThanItWillRecurseInto()
	{
		$shallow = 'leaf';

		for ($level = 0; $level < 60; $level++)
		{
			$shallow = [$shallow];
		}

		self::assertStringEndsWith('"leaf"' . str_repeat(']', 60), CanonicalJson::Encode($shallow), 'sixty levels is inside the bound');

		$deep = 'leaf';

		for ($level = 0; $level < 70; $level++)
		{
			$deep = [$deep];
		}

		$this->expectException(ECanonicalizationFailed::class);
		$this->expectExceptionMessage('Document nests deeper than 64 levels');

		CanonicalJson::Encode($deep);
	}

	/**
	 * Proves that CanonicalJson::Encode() throws ECanonicalizationFailed naming the type for a
	 * resource, while an encodable value in the same document is accepted.
	 */
	public function testCanonicalJsonRefusesAValueWithNoCanonicalForm()
	{
		$handle = fopen('php://memory', 'r');

		try
		{
			CanonicalJson::Encode(['stream' => $handle]);
			self::fail('a resource was encoded');
		}
		catch (ECanonicalizationFailed $exception)
		{
			self::assertStringContainsString('has no canonical form', $exception->getMessage());
			self::assertStringContainsString('resource', $exception->getMessage(), 'the refusal names the type it could not encode');
		}
		finally
		{
			fclose($handle);
		}

		// The negative control: the same document with an encodable value goes through, so
		// the refusal above is about the resource and not about the shape
		self::assertSame('{"stream":"a name"}', CanonicalJson::Encode(['stream' => 'a name']));
	}

	/**
	 * Calls a private static method of the class under test and returns what it returns.
	 *
	 * The fallbacks #1026 removed sat inside private methods, so the cases that prove they
	 * were dead have to reach those methods directly.
	 */
	private static function callPrivateStatic(string $class, string $method, array $arguments): mixed
	{
		return (new \ReflectionMethod($class, $method))->invokeArgs(null, $arguments);
	}

	/**
	 * Proves the premise the removed ToUtf16Be() fallback rested on: mb_convert_encoding() with
	 * a string subject and the single source encoding 'UTF-8' returns a string for every input
	 * - well-formed, malformed, empty and large - and never false. Malformed UTF-8 is
	 * substituted rather than refused, so the refusal for it still comes from EncodeString().
	 * Runs on both supported interpreters (php-src PHP-8.4 and PHP-8.5 share the code path).
	 */
	public function testCanonicalJsonUtf16ConversionNeverFailsForAMemberName()
	{
		$inputs = [
			'empty' => '',
			'ascii' => 'name',
			'bmp' => "K\u{E4}se",
			'astral' => "\u{1F600}",
			'noncharacter' => "\u{FFFE}\u{FFFF}",
			'stray continuation byte' => "\x80",
			'invalid lead byte' => "\xFF\xFE",
			'overlong nul' => "\xC0\x80",
			'encoded surrogate' => "\xED\xA0\x80",
			'above U+10FFFF' => "\xF4\x90\x80\x80",
			'truncated sequence' => "\xE2\x82",
			'embedded nul' => "a\0b",
			'large' => str_repeat("\u{1F600}x\xFF", 20000)
		];

		foreach ($inputs as $label => $input)
		{
			$converted = self::callPrivateStatic(CanonicalJson::class, 'ToUtf16Be', [$input]);

			self::assertIsString($converted, $label . ': the conversion returned a string');
		}

		// A well-formed name converts to the expected UTF-16BE bytes
		self::assertSame("\xD8\x3D\xDE\x00", self::callPrivateStatic(CanonicalJson::class, 'ToUtf16Be', ["\u{1F600}"]), 'an astral character is a surrogate pair');

		// The malformed names above sort without failing in the converter and are then
		// refused by the string check, so the document-level behaviour is unchanged
		try
		{
			CanonicalJson::Encode(["\xFF" => 1, "\xFE" => 2]);
			self::fail('a member name that is not UTF-8 was encoded');
		}
		catch (ECanonicalizationFailed $exception)
		{
			self::assertSame('String is not valid UTF-8', $exception->getMessage());
		}
	}

	/**
	 * Proves the premise the two removed EncodeDouble()/ShortestDigits() fallbacks rested on:
	 * for every finite nonzero double, json_encode() under serialize_precision -1 returns a
	 * string with no recorded error, ShortestDigits() returns a non-empty digit string whose
	 * first digit is not zero, and the layout round-trips to the same double. The set is the
	 * boundary doubles plus deterministic random bit patterns. Runs on both supported
	 * interpreters.
	 */
	public function testCanonicalJsonEncodesEveryFiniteDoubleToANonEmptyDigitString()
	{
		$doubles = [
			PHP_FLOAT_MAX, PHP_FLOAT_MIN, PHP_FLOAT_EPSILON, 5e-324, 2.2250738585072009e-308,
			1e21, 1e-7, 123456789012345680000.0, 0.1, 1.0, 9007199254740993.0, 4.35
		];

		// An xorshift generator with a fixed seed: the same bit patterns on every interpreter
		$state = 0x2545F4914F6CDD1D;

		for ($index = 0; $index < 4000; $index++)
		{
			$state ^= ($state << 13);
			$state ^= ($state >> 7) & 0x01FFFFFFFFFFFFFF;
			$state ^= ($state << 17);

			$candidate = unpack('d', pack('q', $state))[1];

			if (is_finite($candidate) && $candidate !== 0.0)
			{
				$doubles[] = $candidate;
			}
		}

		self::assertGreaterThan(3500, count($doubles), 'the generator produced a usable corpus');

		$previous = ini_get('serialize_precision');
		ini_set('serialize_precision', '-1');

		try
		{
			foreach ($doubles as $double)
			{
				$positive = abs($double);

				self::assertIsString(json_encode($positive), 'json_encode returned a string for ' . $positive);
				self::assertSame(JSON_ERROR_NONE, json_last_error(), 'json_encode recorded no error for ' . $positive);

				[$digits, $exponent] = self::callPrivateStatic(CanonicalJson::class, 'ShortestDigits', [$positive]);

				self::assertMatchesRegularExpression('/^[1-9][0-9]*$/', $digits, 'a non-empty digit string with no leading zero for ' . $positive);
				self::assertIsInt($exponent);
				self::assertSame($positive, (float)CanonicalJson::Encode($positive), 'the canonical form round-trips for ' . $positive);
			}
		}
		finally
		{
			ini_set('serialize_precision', (string)$previous);
		}

		// ShortestDigits() must not depend on the serialize_precision the process happens to
		// run with: it forces -1 itself. Compare a subset (the boundary doubles and every
		// twentieth random one) under 17 and 0, the settings that change json_encode(), with
		// the answer at -1 taken first.
		$subset = [];

		foreach ($doubles as $position => $double)
		{
			if ($position < 12 || $position % 20 === 0)
			{
				$subset[] = abs($double);
			}
		}

		$expected = [];

		foreach ($subset as $position => $positive)
		{
			$expected[$position] = [self::callPrivateStatic(CanonicalJson::class, 'ShortestDigits', [$positive]), CanonicalJson::Encode($positive)];
		}

		$original = ini_get('serialize_precision');

		try
		{
			foreach (['17', '0'] as $setting)
			{
				ini_set('serialize_precision', $setting);

				foreach ($subset as $position => $positive)
				{
					self::assertSame($expected[$position][0], self::callPrivateStatic(CanonicalJson::class, 'ShortestDigits', [$positive]), 'ShortestDigits for ' . $positive . ' under serialize_precision ' . $setting);
					self::assertSame($expected[$position][1], CanonicalJson::Encode($positive), 'Encode for ' . $positive . ' under serialize_precision ' . $setting);
					self::assertSame($setting, ini_get('serialize_precision'), 'the caller\'s setting is restored after each call');
				}
			}
		}
		finally
		{
			ini_set('serialize_precision', (string)$original);
		}

		self::assertGreaterThan(200, count($subset), 'the subset is large enough to mean something');

		// Zero never reaches the decomposition, and NaN and the infinities are refused before it
		self::assertSame('0', CanonicalJson::Encode(0.0));
		self::assertSame('0', CanonicalJson::Encode(-0.0));

		foreach ([NAN, INF, -INF] as $refused)
		{
			try
			{
				CanonicalJson::Encode($refused);
				self::fail('a non-finite double was encoded');
			}
			catch (ECanonicalizationFailed $exception)
			{
				self::assertSame('NaN and Infinity have no canonical form', $exception->getMessage());
			}
		}
	}

	// ========================================================= helpers/PrerequisiteChecker.php

	/**
	 * The interpreter the suite itself runs on meets every requirement, which is the
	 * control the unmet cases below are read against.
	 */
	public function testEveryStartupPrerequisiteIsMetOnASupportedInterpreter()
	{
		$verdict = self::runHelper(['task' => 'requirements']);

		self::assertTrue($verdict['ok'], 'the checker refused a supported interpreter: ' . ($verdict['message'] ?? ''));
		self::assertTrue(version_compare($verdict['result']['php_version'], '8.4.27', '>='), 'composer.json puts the floor at 8.4.27');
	}

	/**
	 * The per-branch PHP floor (PHP2Shell, issue 1043): 8.4 from 8.4.27, 8.5 from 8.5.12,
	 * anything newer accepted, anything older refused. Each boundary is probed on both sides.
	 *
	 */
	#[DataProvider('phpVersionBoundaries')]
	public function testThePhpVersionFloorIsPerBranch(string $version, bool $accepted)
	{
		try
		{
			PrerequisiteChecker::checkPhpVersion($version);
			self::assertTrue($accepted, "PHP $version was accepted but is below its branch floor");
		}
		catch (ERequirementNotMet $e)
		{
			self::assertFalse($accepted, "PHP $version was refused but meets its branch floor: " . $e->getMessage());
		}
	}

	/**
	 * @return array<string, array{string, bool}> Version string and whether the checker accepts it
	 */
	public static function phpVersionBoundaries(): array
	{
		return [
			'8.3.99 refused' => ['8.3.99', false],
			'8.4.0 refused' => ['8.4.0', false],
			'8.4.26 refused' => ['8.4.26', false],
			'8.4.27 accepted' => ['8.4.27', true],
			'8.4.28 accepted' => ['8.4.28', true],
			'8.5.0 refused' => ['8.5.0', false],
			'8.5.11 refused' => ['8.5.11', false],
			'8.5.12 accepted' => ['8.5.12', true],
			'8.6.0 accepted' => ['8.6.0', true],
			'9.0.0 accepted' => ['9.0.0', true],
		];
	}

	/**
	 * A refusal names the minimum for the branch that is running, so an operator on 8.5.11
	 * is told 8.5.12 rather than a figure that is only the floor of a different branch.
	 */
	public function testThePhpVersionRefusalNamesTheMinimumForTheRunningBranch()
	{
		try
		{
			PrerequisiteChecker::checkPhpVersion('8.5.11');
			self::fail('PHP 8.5.11 was accepted');
		}
		catch (ERequirementNotMet $e)
		{
			self::assertStringContainsString('8.5.12', $e->getMessage());
			self::assertStringContainsString('8.5.11', $e->getMessage());
		}

		try
		{
			PrerequisiteChecker::checkPhpVersion('8.4.26');
			self::fail('PHP 8.4.26 was accepted');
		}
		catch (ERequirementNotMet $e)
		{
			self::assertStringContainsString('8.4.27', $e->getMessage());
		}
	}

	/**
	 * The unmet branch of the extension check. Started with -n, so the interpreter loads no
	 * ini file and therefore none of the shared extensions - which is exactly the situation
	 * the check exists for (the comment in helpers/PrerequisiteChecker.php:14-16 names
	 * FreeBSD builds missing core extensions).
	 */
	public function testAMissingPhpExtensionIsRefusedByNameAtStartup()
	{
		$verdict = self::runHelper(['task' => 'requirements'], [], ['-n']);

		self::assertFalse($verdict['ok'], 'an interpreter without the required extensions was accepted');
		self::assertSame('Victual\\Helpers\\ERequirementNotMet', $verdict['class']);
		self::assertMatchesRegularExpression(
			"/PHP module '[a-z]+' not installed, but required\\./",
			$verdict['message'],
			'the message names the missing module, so an operator can install it'
		);
	}

	/**
	 * The engine dependent half, which runs later than the other because it needs the
	 * configuration: the configured driver's PDO extension, and nothing else's.
	 */
	public function testTheConfiguredDatabaseDriversExtensionIsWhatIsChecked()
	{
		$pgsql = self::runHelper(['task' => 'database-requirements', 'driver' => 'pgsql']);
		self::assertTrue($pgsql['ok'], 'pdo_pgsql is present in this environment: ' . ($pgsql['message'] ?? ''));

		$uppercase = self::runHelper(['task' => 'database-requirements', 'driver' => 'PGSQL']);
		self::assertTrue($uppercase['ok'], 'the driver name is compared case insensitively');

		// A driver the table does not name is not the application's business to check
		$unknown = self::runHelper(['task' => 'database-requirements', 'driver' => 'informix']);
		self::assertTrue($unknown['ok'], 'a driver with no entry asks for no extension');

		$missing = self::runHelper(['task' => 'database-requirements', 'driver' => 'pgsql'], [], ['-n']);
		self::assertFalse($missing['ok'], 'an interpreter without pdo_pgsql was accepted for a pgsql installation');
		self::assertSame(
			"PHP module 'pdo_pgsql' not installed, but required for the 'pgsql' database driver.",
			$missing['message'],
			'the message names the extension and the driver that wants it'
		);
	}

	/**
	 * "sqlite" still has an entry, and deliberately so (helpers/PrerequisiteChecker.php:20-32):
	 * the differential harness builds a SQLite side, and a run on a PHP without pdo_sqlite
	 * should fail here rather than inside a migration. It also carries the library version
	 * floor, which the PostgreSQL path never reaches.
	 */
	public function testTheSqliteEntrySurvivesForTheDifferentialHarness()
	{
		$present = self::runHelper(['task' => 'database-requirements', 'driver' => 'sqlite']);
		self::assertTrue($present['ok'], 'pdo_sqlite and a recent enough library are present: ' . ($present['message'] ?? ''));

		if (!self::canStartWithout('pdo_sqlite'))
		{
			self::markTestSkipped(
				'this PHP build has pdo_sqlite compiled in, so no subprocess of it can be the '
					. 'interpreter the second half of this case is about'
			);
		}

		$missing = self::runHelper(['task' => 'database-requirements', 'driver' => 'sqlite'], [], ['-n']);
		self::assertFalse($missing['ok']);
		self::assertSame(
			"PHP module 'pdo_sqlite' not installed, but required for the 'sqlite' database driver.",
			$missing['message']
		);
	}

	// ======================================================= helpers/ConfigurationValidator.php

	/**
	 * The control every refusal below is read against: config-dist.php's own defaults are a
	 * valid configuration.
	 */
	public function testTheShippedDefaultConfigurationIsValid()
	{
		self::assertConfigurationAccepted([], 'config-dist.php ships a usable configuration');
	}

	/**
	 * Proves that the validator accepts production, dev, demo and prerelease as MODE and refuses
	 * any other value.
	 */
	public function testModeHasToBeOneOfTheFourTheApplicationKnows()
	{
		foreach (['production', 'dev', 'demo', 'prerelease'] as $mode)
		{
			self::assertConfigurationAccepted(['MODE' => $mode], "\"$mode\" is a documented mode");
		}

		self::assertConfigurationRefused(['MODE' => 'staging'], 'Invalid mode "staging"', 'a mode nothing branches on is refused');
	}

	/**
	 * Sweep finding S18 (plan 15-B1): app.php does new $authMiddlewareClass(...) on this
	 * value, so a name that is not an authentication middleware used to be a fatal on the
	 * first request.
	 */
	public function testAuthClassHasToNameAnAuthenticationMiddleware()
	{
		self::assertConfigurationAccepted(['AUTH_CLASS' => 'Victual\\Middleware\\Auth\\ReverseProxyAuthMiddleware'], 'the reverse proxy backend is a middleware');

		self::assertConfigurationRefused(
			['AUTH_CLASS' => 'Victual\\Middleware\\Auth\\LdapAuthMiddleware'],
			'does not exist',
			'a backend this fork removed is named rather than fatal'
		);

		self::assertConfigurationRefused(
			['AUTH_CLASS' => 'Victual\\Helpers\\CachePaths'],
			'is not an authentication middleware',
			'a class that exists but is not a middleware is refused too'
		);
	}

	/**
	 * ADR-0008: DB_DRIVER accepts pgsql alone, and "sqlite" is answered by name because it
	 * was this fork's default until the retirement, so an upgrading operator meets this
	 * check with a config.php that was correct yesterday.
	 */
	public function testDatabaseDriverAcceptsPostgresqlAndAnswersSqliteWithTheWayOut()
	{
		self::assertConfigurationAccepted(['DB_DRIVER' => 'pgsql'], 'PostgreSQL is the runtime engine');
		self::assertConfigurationAccepted(['DB_DRIVER' => 'PgSQL'], 'the driver name is compared case insensitively');

		$verdict = self::validateConfiguration(['DB_DRIVER' => 'sqlite']);
		self::assertFalse($verdict['ok'], 'SQLite is not a runtime engine');
		self::assertStringContainsString('ADR-0008', $verdict['message']);
		self::assertStringContainsString('bin/victual-db-import', $verdict['message'], 'the message says what to do, not only that the value is wrong');

		self::assertConfigurationRefused(['DB_DRIVER' => 'mysql'], 'Invalid database driver "mysql"', 'any other driver gets the generic refusal');
	}

	/**
	 * The driver named has to be one this interpreter can actually open. Started with -n so
	 * that PDO is loaded and no driver is: an installation whose PHP was built or packaged
	 * without pdo_pgsql is told at startup instead of at the first query.
	 */
	public function testAConfiguredDriverThePhpBuildDoesNotHaveIsRefused()
	{
		self::requireUnderDashN('pdo');

		$verdict = self::runHelper(['task' => 'configuration'], ['DB_DRIVER' => 'pgsql'], ['-n', '-d', 'extension=pdo']);

		self::assertFalse($verdict['ok'], 'an interpreter with no PDO drivers at all was accepted');
		self::assertSame('Victual\\Helpers\\EInvalidConfig', $verdict['class']);
		self::assertSame('The PDO driver for "pgsql" is not installed in this PHP environment', $verdict['message']);
	}

	/**
	 * The one process that may still ask for the SQLite dialect is the differential suite,
	 * through an environment variable rather than a setting - precisely so that it is not a
	 * way to run this fork (AGENTS.md:16-32).
	 */
	public function testTheDifferentialHarnessMayStillSelectSqlite()
	{
		$environment = ['DB_DRIVER' => 'sqlite'];
		$spec = ['task' => 'configuration'];

		$verdict = self::runHelperWithRawEnvironment($spec, $environment, ['DIFFTEST_SQLITE_RUNTIME' => '1']);

		self::assertTrue($verdict['ok'], 'the harness dialect was refused: ' . ($verdict['message'] ?? ''));
	}

	/**
	 * Proves that an empty DB_HOST, DB_NAME or DB_USER is refused, and that DB_SSLMODE accepts
	 * empty or a valid libpq mode and refuses a truncated one.
	 */
	public function testPostgresqlNeedsItsConnectionSettingsAndAKnownSslMode()
	{
		self::assertConfigurationRefused([], 'DB_HOST, DB_NAME and DB_USER need to be set', 'an empty database name is refused', [], ['DB_NAME' => '']);
		self::assertConfigurationRefused([], 'DB_HOST, DB_NAME and DB_USER need to be set', 'an empty host is refused', [], ['DB_HOST' => '']);
		self::assertConfigurationRefused([], 'DB_HOST, DB_NAME and DB_USER need to be set', 'an empty user is refused', [], ['DB_USER' => '']);

		self::assertConfigurationAccepted([], 'an empty sslmode means the libpq default');
		self::assertConfigurationAccepted(['DB_SSLMODE' => 'verify-full'], 'the strictest mode is allowed');
		self::assertConfigurationRefused(['DB_SSLMODE' => 'verify'], 'Invalid DB_SSLMODE "verify"', 'a truncated mode name would silently weaken the connection');
	}

	/**
	 * Plan 01: both combinations are refused at startup rather than at the first upload, so
	 * a household that flips the setting finds out while it can still change its mind.
	 */
	public function testFileStorageRefusesTheTwoCombinationsItCannotServe()
	{
		self::assertConfigurationAccepted(['FILE_STORAGE' => 'filesystem'], 'the default backend');
		self::assertConfigurationAccepted(['FILE_STORAGE' => 'database', 'MODE' => 'production'], 'BYTEA storage on PostgreSQL in production');

		self::assertConfigurationRefused(['FILE_STORAGE' => 's3'], 'Invalid file storage "s3"', 'there are two backends');

		// The backend is BYTEA bound as a LOB through raw PDO, and there is deliberately no
		// SQLite counterpart (plan 01). Reaching this needs a driver that is not pgsql, which
		// only the differential suite's environment variable can still select.
		$onSqlite = self::runHelperWithRawEnvironment(
			['task' => 'configuration'],
			['DB_DRIVER' => 'sqlite', 'FILE_STORAGE' => 'database'],
			['DIFFTEST_SQLITE_RUNTIME' => '1']
		);
		self::assertFalse($onSqlite['ok'], 'database file storage on a non-PostgreSQL driver was accepted');
		self::assertStringContainsString('requires DB_DRIVER "pgsql"', $onSqlite['message']);

		self::assertConfigurationRefused(
			['FILE_STORAGE' => 'database', 'MODE' => 'demo'],
			'not supported in "demo" mode',
			'demo instances share a storage location by file name suffix'
		);
		self::assertConfigurationRefused(
			['FILE_STORAGE' => 'database', 'MODE' => 'prerelease'],
			'not supported in "prerelease" mode',
			'and so do prerelease instances'
		);
	}

	/**
	 * Proves that FILE_STORAGE_MAX_SIZE_MB accepts positive numbers, including fractions, and
	 * refuses zero, negative values and non-numeric text.
	 */
	public function testTheUploadSizeLimitHasToBeAPositiveNumberOfMegabytes()
	{
		self::assertConfigurationAccepted(['FILE_STORAGE_MAX_SIZE_MB' => '1'], 'one megabyte is a positive limit');
		self::assertConfigurationAccepted(['FILE_STORAGE_MAX_SIZE_MB' => '0.5'], 'a fractional limit is a number of megabytes');

		self::assertConfigurationRefused(['FILE_STORAGE_MAX_SIZE_MB' => '0'], 'must be a positive number', 'zero would refuse every upload');
		self::assertConfigurationRefused(['FILE_STORAGE_MAX_SIZE_MB' => '-8'], 'must be a positive number', 'and a negative limit is meaningless');
		self::assertConfigurationRefused(['FILE_STORAGE_MAX_SIZE_MB' => 'lots'], 'must be a positive number', 'and so is a word');
	}

	/**
	 * Plan 27 question 7: label artifacts and assets carry captured household data and
	 * every printed label, so the subsystem stores them in the database or it does not run.
	 */
	public function testTheLabelSubsystemRequiresDatabaseBackedStorage()
	{
		self::assertConfigurationAccepted(['FEATURE_FLAG_LABELS' => 'false'], 'a deployment that does not print labels is not asked to change its storage');
		self::assertConfigurationAccepted(['FEATURE_FLAG_LABELS' => 'true', 'FILE_STORAGE' => 'database', 'MODE' => 'production'], 'labels on database storage in production');

		self::assertConfigurationRefused(
			['FEATURE_FLAG_LABELS' => 'true', 'FILE_STORAGE' => 'filesystem'],
			'requires FILE_STORAGE "database"',
			'putting label artifacts on disk would reintroduce the persistent volume'
		);
		// checkLabelSubsystem() once had its own demo/prerelease refusal, which could not be
		// reached: checkFileStorage() runs first and refuses FILE_STORAGE "database" in those
		// modes, and the label check refuses every other storage. Issue 252 removed it. These
		// two cases show a demo instance enabling labels is still refused, by those two checks.
		self::assertConfigurationRefused(
			['FEATURE_FLAG_LABELS' => 'true', 'FILE_STORAGE' => 'database', 'MODE' => 'demo'],
			'not supported in "demo" mode',
			'a demo instance enabling labels is refused - by the storage check, which runs first'
		);
		self::assertConfigurationRefused(
			['FEATURE_FLAG_LABELS' => 'true', 'FILE_STORAGE' => 'filesystem', 'MODE' => 'demo'],
			'requires FILE_STORAGE "database"',
			'and with filesystem storage by the label check, still not by its mode branch'
		);
	}

	/**
	 * Proves that DEFAULT_LOCALE is accepted when a localization folder exists for it and refused
	 * when it does not.
	 */
	public function testTheDefaultLocaleHasToExistInTheLocalizationFolder()
	{
		self::assertConfigurationAccepted(['DEFAULT_LOCALE' => 'de'], 'de ships with the application');
		self::assertConfigurationRefused(['DEFAULT_LOCALE' => 'xx_XX'], 'Invalid locale "xx_XX"', 'a locale with no folder would leave the UI untranslated');
	}

	/**
	 * Proves that CURRENCY accepts a three letter code and refuses codes of other lengths and the
	 * numeric code.
	 */
	public function testCurrencyHasToBeAThreeLetterCode()
	{
		self::assertConfigurationAccepted(['CURRENCY' => 'EUR'], 'ISO 4217');
		self::assertConfigurationRefused(['CURRENCY' => 'EURO'], 'ISO 4217', 'four letters is not a code');
		self::assertConfigurationRefused(['CURRENCY' => 'US'], 'ISO 4217', 'and neither is two');
		self::assertConfigurationRefused(['CURRENCY' => '840'], 'ISO 4217', 'the numeric code is not the letter code');
	}

	/**
	 * Proves that COUNTRY (issue #486) accepts empty and any assigned ISO 3166-1 alpha-2 code in
	 * either letter case, and refuses other lengths, the numeric code and well-shaped codes that
	 * are not assigned to a country.
	 */
	public function testCountryHasToBeAnAssignedAlpha2Code()
	{
		self::assertConfigurationAccepted(['COUNTRY' => ''], 'empty means no country is configured');
		self::assertConfigurationAccepted(['COUNTRY' => 'US'], 'an assigned code');
		self::assertConfigurationAccepted(['COUNTRY' => 'de'], 'the letter case does not matter');
		self::assertConfigurationRefused(['COUNTRY' => 'USA'], 'ISO 3166-1 alpha-2', 'the alpha-3 code is not the alpha-2 code');
		self::assertConfigurationRefused(['COUNTRY' => 'U'], 'ISO 3166-1 alpha-2', 'one letter is not a code');
		self::assertConfigurationRefused(['COUNTRY' => '840'], 'ISO 3166-1 alpha-2', 'the numeric code is not the letter code');
		self::assertConfigurationRefused(['COUNTRY' => 'UK'], 'ISO 3166-1 alpha-2', 'UK is reserved; the United Kingdom is GB');
		self::assertConfigurationRefused(['COUNTRY' => 'EU'], 'ISO 3166-1 alpha-2', 'EU is reserved and is not a country');
	}

	/**
	 * Proves that the read path reports an upper-case code or null, and that its code list is the
	 * 249 officially assigned codes with no duplicates and none in lower case.
	 */
	public function testInstallationCountryNormalizesToAnUpperCaseCodeOrNull()
	{
		self::assertSame('US', InstallationCountry::Normalize('US'));
		self::assertSame('US', InstallationCountry::Normalize('us'), 'the operator may write lower case');
		self::assertSame('GB', InstallationCountry::Normalize(" gb\n"), 'surrounding whitespace is not part of the code');
		self::assertNull(InstallationCountry::Normalize(''), 'unset is null, so consumers keep their default');
		self::assertNull(InstallationCountry::Normalize('UK'), 'a reserved code is not a country');
		self::assertTrue(InstallationCountry::IsAssigned('ch'));
		self::assertFalse(InstallationCountry::IsAssigned('XX'));

		self::assertCount(249, InstallationCountry::CODES, 'ISO 3166-1 assigns 249 alpha-2 codes');
		self::assertSame(InstallationCountry::CODES, array_values(array_unique(InstallationCountry::CODES)), 'no code is listed twice');
		self::assertSame([], preg_grep('/^[A-Z]{2}$/', InstallationCountry::CODES, PREG_GREP_INVERT), 'every code is two upper-case letters');

		// The suite runs with the config-dist.php default, which is no country.
		self::assertNull(InstallationCountry::Get());
	}

	/**
	 * Proves that CALENDAR_FIRST_DAY_OF_WEEK accepts empty or 0 to 6, while
	 * MEAL_PLAN_FIRST_DAY_OF_WEEK also accepts -1, and that values outside each range are refused.
	 */
	public function testTheTwoFirstDayOfWeekSettingsHaveDifferentRanges()
	{
		self::assertConfigurationAccepted(['CALENDAR_FIRST_DAY_OF_WEEK' => ''], 'empty means the locale decides');
		self::assertConfigurationAccepted(['CALENDAR_FIRST_DAY_OF_WEEK' => '0'], 'Sunday');
		self::assertConfigurationAccepted(['CALENDAR_FIRST_DAY_OF_WEEK' => '6'], 'Saturday is the last allowed value');
		self::assertConfigurationRefused(['CALENDAR_FIRST_DAY_OF_WEEK' => '7'], 'CALENDAR_FIRST_DAY_OF_WEEK', 'a week has seven days, numbered to six');
		self::assertConfigurationRefused(['CALENDAR_FIRST_DAY_OF_WEEK' => '-1'], 'CALENDAR_FIRST_DAY_OF_WEEK', 'the calendar has no "follow the calendar" value');

		self::assertConfigurationAccepted(['MEAL_PLAN_FIRST_DAY_OF_WEEK' => '-1'], 'the meal plan does take -1, which means follow the calendar setting');
		self::assertConfigurationAccepted(['MEAL_PLAN_FIRST_DAY_OF_WEEK' => '6'], 'Saturday');
		self::assertConfigurationRefused(['MEAL_PLAN_FIRST_DAY_OF_WEEK' => '-2'], 'MEAL_PLAN_FIRST_DAY_OF_WEEK', 'and nothing below it');
		self::assertConfigurationRefused(['MEAL_PLAN_FIRST_DAY_OF_WEEK' => '7'], 'MEAL_PLAN_FIRST_DAY_OF_WEEK', 'nor above six');
	}

	/**
	 * Proves that ENTRY_PAGE accepts a page on the allowed list and refuses one that is not on it.
	 */
	public function testTheEntryPageHasToBeAPageTheApplicationServes()
	{
		self::assertConfigurationAccepted(['ENTRY_PAGE' => 'mealplan'], 'the meal plan is an entry page');
		self::assertConfigurationRefused(['ENTRY_PAGE' => 'about'], 'Invalid entry page "about"', 'a page not on the list would redirect nowhere');
	}

	/**
	 * A prefix or substring match on an origin is how a rule meant for
	 * "https://home.example.com" comes to admit "https://home.example.com.evil.test", so
	 * CorsMiddleware compares exactly - which makes an entry with a path silently dead.
	 */
	public function testEveryCorsAllowedOriginsEntryHasToBeABareOrigin()
	{
		self::assertConfigurationAccepted([], 'the default is no cross origin access at all, and an empty list has no entry to check');
		self::assertConfigurationAccepted(['CORS_ALLOWED_ORIGINS' => 'https://home.example.test'], 'a bare origin');
		self::assertConfigurationAccepted(['CORS_ALLOWED_ORIGINS' => 'http://localhost:8080, https://home.example.test'], 'a port and a list are both fine');

		self::assertConfigurationRefused(
			['CORS_ALLOWED_ORIGINS' => 'https://home.example.test/'],
			'no path and no trailing slash',
			'a trailing slash never matches an Origin header, so the setting would look configured and do nothing'
		);
		self::assertConfigurationRefused(
			['CORS_ALLOWED_ORIGINS' => 'https://home.example.test/app'],
			'no path and no trailing slash',
			'and neither does a path'
		);
		self::assertConfigurationRefused(
			['CORS_ALLOWED_ORIGINS' => 'home.example.test'],
			'no path and no trailing slash',
			'an origin carries its scheme'
		);
	}

	/** ADR-0062 decision 4. */
	public function testTracingHasThreeModes()
	{
		foreach (['off', 'request', 'all'] as $mode)
		{
			self::assertConfigurationAccepted(['DB_TRACE' => $mode], $mode);
		}

		foreach (['on', 'OFF', 'true'] as $mode)
		{
			self::assertConfigurationRefused(['DB_TRACE' => $mode], 'Invalid DB_TRACE', $mode);
		}
	}

	/** The migration run deletes audit rows by this number, so a wrong one must not get that far. */
	public function testTheAuditRetentionIsAWholeNumberOfDays()
	{
		self::assertConfigurationAccepted([], 'the default');
		self::assertConfigurationAccepted(['AUTH_AUDIT_RETENTION_DAYS' => '30'], 'a number from the environment is text');

		foreach (['0', '-1', '1.5', '30 days', '36501'] as $days)
		{
			self::assertConfigurationRefused(['AUTH_AUDIT_RETENTION_DAYS' => $days], 'Invalid AUTH_AUDIT_RETENTION_DAYS', $days);
		}
	}

	/**
	 * A wrong OAuth setting would show only as every token being refused, or would read the
	 * signing keys over a connection anyone can change.
	 */
	public function testTheOAuthSettingsHaveToNameAnIssuerAndThisApi()
	{
		$valid = ['OAUTH_ISSUER' => 'https://id.example.test/realms/victual', 'OAUTH_API_AUDIENCE' => 'https://home.example.test/api'];
		self::assertConfigurationAccepted($valid, 'an issuer and the address of this API');
		self::assertConfigurationAccepted(['OAUTH_API_AUDIENCE' => 'https://home.example.test:8443/victual/api', 'OAUTH_DISCOVERY_URL' => 'http://keycloak:8080/realms/victual/.well-known/openid-configuration'] + $valid,
			'an API below a path, and an issuer read inside the cluster');
		self::assertConfigurationAccepted(['OAUTH_ISSUER' => 'http://localhost:8080/realms/victual', 'OAUTH_API_AUDIENCE' => 'http://127.0.0.1:8000/api'], 'http on this computer');

		self::assertConfigurationRefused(['OAUTH_API_AUDIENCE' => $valid['OAUTH_API_AUDIENCE']], 'without OAUTH_ISSUER', 'half a configuration');
		self::assertConfigurationRefused(['OAUTH_CLIENT_SECRET' => 'x'], 'without OAUTH_ISSUER', 'a secret for nothing');
		self::assertConfigurationAccepted(['OAUTH_ASSERTION_FILE' => '/x', 'OAUTH_REGISTRATION_KEY' => str_repeat('k', 32)] + $valid, 'registration');
		self::assertConfigurationAccepted(['OAUTH_ASSERTION_FILE' => '/x'] + $valid, 'the chart without a registration key');
		self::assertConfigurationRefused(['OAUTH_REGISTRATION_KEY' => str_repeat('k', 32)] + $valid, 'Invalid OAUTH_REGISTRATION_KEY', 'a key without the credential');
		self::assertConfigurationRefused(['OAUTH_ASSERTION_FILE' => '/x', 'OAUTH_REGISTRATION_KEY' => 'short'] + $valid, 'Invalid OAUTH_REGISTRATION_KEY', 'a short key');
		self::assertConfigurationRefused(['OAUTH_ASSERTION_FILE' => '/x'], 'without OAUTH_ISSUER', 'a credential for nothing');
		self::assertConfigurationRefused(['OAUTH_ISSUER' => $valid['OAUTH_ISSUER']], 'Invalid OAUTH_API_AUDIENCE', 'without an audience any token of the issuer would do');

		foreach (['http://id.example.test/realms/victual', 'id.example.test', 'https://id.example.test/?realm=victual', 'https://user@id.example.test/', 'http://localhost.example.test/', 'https://id.example.test/"x'] as $issuer)
		{
			self::assertConfigurationRefused(['OAUTH_ISSUER' => $issuer] + $valid, 'Invalid OAUTH_ISSUER', $issuer);
		}

		foreach (['http://home.example.test/api', 'https://home.example.test/api/', 'https://home.example.test', 'https://home.example.test/api#x'] as $audience)
		{
			self::assertConfigurationRefused(['OAUTH_API_AUDIENCE' => $audience] + $valid, 'Invalid OAUTH_API_AUDIENCE', $audience);
		}

		self::assertConfigurationRefused(['OAUTH_DISCOVERY_URL' => 'file:///etc/passwd'] + $valid, 'Invalid OAUTH_DISCOVERY_URL', 'only http and https are fetched');
	}

	/**
	 * The publish path swallows every failure by design, so a misconfigured broker would
	 * otherwise show up as nothing being published and no error anywhere.
	 */
	public function testMqttIsOnlyValidatedWhenItIsTurnedOn()
	{
		self::assertConfigurationAccepted(['MQTT_ENABLED' => 'false'], 'an unused broker setting is not checked');

		self::assertConfigurationRefused(['MQTT_ENABLED' => 'true'], 'MQTT_HOST needs to be set', 'an enabled broker needs a host');
		self::assertConfigurationRefused(['MQTT_ENABLED' => 'true', 'MQTT_HOST' => '   '], 'MQTT_HOST needs to be set', 'and whitespace is not a host');

		self::assertConfigurationAccepted(['MQTT_ENABLED' => 'true', 'MQTT_HOST' => 'broker.example.test'], 'a host is all it needs');

		self::assertConfigurationAccepted(['MQTT_ENABLED' => 'true', 'MQTT_HOST' => 'broker.example.test', 'MQTT_DISCOVERY_MODE' => 'entity'], 'one config topic per sensor');
		self::assertConfigurationRefused(
			['MQTT_ENABLED' => 'true', 'MQTT_HOST' => 'broker.example.test', 'MQTT_DISCOVERY_MODE' => 'both'],
			'Invalid MQTT_DISCOVERY_MODE "both"',
			'there are two discovery modes'
		);

		self::assertConfigurationAccepted(['MQTT_ENABLED' => 'true', 'MQTT_HOST' => 'broker.example.test', 'MQTT_CONNECT_TIMEOUT_SECONDS' => '1'], 'one second is the library floor');
		self::assertConfigurationRefused(
			['MQTT_ENABLED' => 'true', 'MQTT_HOST' => 'broker.example.test', 'MQTT_CONNECT_TIMEOUT_SECONDS' => '0'],
			'at least 1',
			'the timeout bounds how long an unreachable broker delays a committed write'
		);
		self::assertConfigurationRefused(
			['MQTT_ENABLED' => 'true', 'MQTT_HOST' => 'broker.example.test', 'MQTT_CONNECT_TIMEOUT_SECONDS' => 'soon'],
			'whole number of seconds',
			'and it has to be a number'
		);
	}

	/**
	 * Proves that INFLUXDB_* settings are ignored while disabled, and when enabled require a URL,
	 * an organisation (except for versions 1 and 3) and a bucket, a version of 1, 2 or 3, and a
	 * timeout of at least 1.
	 */
	public function testInfluxDbIsOnlyValidatedWhenItIsTurnedOn()
	{
		self::assertConfigurationAccepted(['INFLUXDB_ENABLED' => 'false'], 'an unused metrics setting is not checked');

		self::assertConfigurationRefused(['INFLUXDB_ENABLED' => 'true'], 'INFLUXDB_URL needs to be set', 'an enabled writer needs a URL');
		self::assertConfigurationRefused(
			['INFLUXDB_ENABLED' => 'true', 'INFLUXDB_URL' => 'http://influxdb.example.test:8086'],
			'INFLUXDB_ORG and INFLUXDB_BUCKET need to be set',
			'a point has to be written somewhere',
			[],
			['INFLUXDB_ORG' => '']
		);
		self::assertConfigurationRefused(
			['INFLUXDB_ENABLED' => 'true', 'INFLUXDB_URL' => 'http://influxdb.example.test:8086'],
			'INFLUXDB_ORG and INFLUXDB_BUCKET need to be set',
			'and the bucket is half of where',
			[],
			['INFLUXDB_BUCKET' => '']
		);
		self::assertConfigurationRefused(
			['INFLUXDB_ENABLED' => 'true', 'INFLUXDB_URL' => 'http://influxdb.example.test:8086', 'INFLUXDB_VERSION' => '4'],
			'INFLUXDB_VERSION needs to be 1, 2 or 3',
			'only the three releases that exist are spoken'
		);
		foreach (['1', '3'] as $version)
		{
			$verdict = self::validateConfiguration(
				['INFLUXDB_ENABLED' => 'true', 'INFLUXDB_URL' => 'http://influxdb.example.test:8086', 'INFLUXDB_VERSION' => $version],
				[],
				['INFLUXDB_ORG' => '']
			);
			self::assertTrue($verdict['ok'], "InfluxDB $version has no organisation, but the validator refused it: " . ($verdict['message'] ?? ''));
		}
		self::assertConfigurationRefused(
			['INFLUXDB_ENABLED' => 'true', 'INFLUXDB_URL' => 'http://influxdb.example.test:8086', 'INFLUXDB_TIMEOUT_SECONDS' => '0'],
			'at least 1',
			'the timeout bounds how long an unreachable metrics server delays a booking'
		);

		self::assertConfigurationAccepted(
			['INFLUXDB_ENABLED' => 'true', 'INFLUXDB_URL' => 'http://influxdb.example.test:8086'],
			'a URL with the shipped org and bucket defaults is enough'
		);
	}

	/**
	 * The night mode range is not a VICTUAL_ constant but a default user setting, so the
	 * helper plants the value in $VICTUAL_DEFAULT_USER_SETTINGS before config-dist.php runs
	 * (DefaultUserSetting() keeps the first registration of a name).
	 */
	public function testTheAutoNightModeRangeHasToBeTwoWallClockTimes()
	{
		self::assertConfigurationRefused(
			[],
			'auto_night_mode_time_range_from is not in HH:mm format',
			'24:00 is not a clock time',
			['auto_night_mode_time_range_from' => '24:00']
		);
		self::assertConfigurationRefused(
			[],
			'auto_night_mode_time_range_from is not in HH:mm format',
			'nor is a time with a seconds field',
			['auto_night_mode_time_range_from' => '22:00:00']
		);
		self::assertConfigurationRefused(
			[],
			'auto_night_mode_time_range_to is not in HH:mm format',
			'the end of the range is checked too',
			['auto_night_mode_time_range_to' => '6:00']
		);

		$verdict = self::validateConfiguration([], ['auto_night_mode_time_range_from' => '00:00', 'auto_night_mode_time_range_to' => '23:59']);
		self::assertTrue($verdict['ok'], 'midnight to one minute to midnight is a valid range: ' . ($verdict['message'] ?? ''));
	}

	/**
	 * Like runHelper(), but the extra environment entries are passed through under their
	 * own names rather than prefixed with VICTUAL_ - for DatabaseDialect::SQLITE_TOOLING_ENV,
	 * which is an environment variable exactly so that it is not a setting.
	 */
	private static function runHelperWithRawEnvironment(array $spec, array $settings, array $raw): array
	{
		return self::runHelper($spec, $settings, [], $raw);
	}

	// ============================================================== helpers/StderrLogger.php

	/**
	 * Runs the logger in a subprocess and returns the lines it wrote to stderr. stderr is
	 * the whole of this logger's retention story (plan 11 question 7), so reading it is the
	 * only way to assert on what it recorded - and it has to belong to a process whose
	 * stderr the test owns.
	 *
	 * @return string[]
	 */
	private static function logLines(array $records, ?string $minimumLevel = null): array
	{
		$spec = ['task' => 'logger', 'records' => $records];

		if ($minimumLevel !== null)
		{
			$spec['minimum_level'] = $minimumLevel;
		}

		$verdict = self::runHelper($spec);

		self::assertTrue($verdict['ok'], 'the logger threw: ' . ($verdict['message'] ?? ''));

		return array_values(array_filter(explode("\n", trim($verdict['stderr'])), fn ($line) => $line !== ''));
	}

	/**
	 * Proves that the stderr logger writes one line per record in the form
	 * [ISO 8601 timestamp] LEVEL: message.
	 */
	public function testAStderrRecordCarriesItsTimestampLevelAndMessage()
	{
		$lines = self::logLines([['level' => 'error', 'message' => 'the thing broke']]);

		self::assertCount(1, $lines, 'one record is one line, so a collector keeps one event as one record');
		self::assertMatchesRegularExpression(
			'/^\[\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+\-]\d{2}:\d{2}\] ERROR: the thing broke$/',
			$lines[0],
			'the record is [timestamp] LEVEL: message'
		);
	}

	/**
	 * Proves that a non-empty context is appended to the line as JSON with slashes and non-ASCII
	 * left unescaped, and that a missing or empty context appends nothing.
	 */
	public function testContextIsAppendedAsJsonOnTheSameLine()
	{
		$lines = self::logLines([
			['level' => 'warning', 'message' => 'with context', 'context' => ['route' => '/api/stock', 'status' => 500, 'name' => 'Käse']],
			['level' => 'warning', 'message' => 'without context'],
			['level' => 'warning', 'message' => 'with empty context', 'context' => []]
		]);

		self::assertCount(3, $lines);
		self::assertStringContainsString('{"route":"/api/stock","status":500,"name":"Käse"}', $lines[0], 'slashes and non-ASCII are left alone so the line stays readable');
		self::assertStringEndsWith('WARNING: without context', $lines[1], 'no context means nothing is appended');
		self::assertStringEndsWith('WARNING: with empty context', $lines[2], 'an empty context is the same as none');
	}

	/**
	 * Proves the premise the removed '{"context":"unencodable"}' fallback rested on:
	 * json_encode() with JSON_PARTIAL_OUTPUT_ON_ERROR returns a string for every context,
	 * substituting the offending value and keeping the rest. Each hostile value below is one
	 * that makes a plain json_encode() return false. Runs on both supported interpreters.
	 */
	public function testAnUnencodableContextValueIsSubstitutedNotDropped()
	{
		$recursive = ['name' => 'loop'];
		$recursive['self'] = &$recursive;

		$tooDeep = 'leaf';

		for ($level = 0; $level < 600; $level++)
		{
			$tooDeep = [$tooDeep];
		}

		$handle = fopen('php://memory', 'r');

		$hostile = [
			'resource' => ['kept' => 'yes', 'stream' => $handle],
			'invalid utf-8' => ['kept' => 'yes', 'text' => "bad \xFF byte"],
			'nan' => ['kept' => 'yes', 'number' => NAN],
			'infinity' => ['kept' => 'yes', 'number' => INF],
			'recursion' => ['kept' => 'yes', 'loop' => $recursive],
			'depth' => ['kept' => 'yes', 'deep' => $tooDeep]
		];

		try
		{
			foreach ($hostile as $label => $context)
			{
				self::assertFalse(json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $label . ': a plain json_encode() fails, so the case is a real one');

				$encoded = self::callPrivateStatic(\Victual\Helpers\StderrLogger::class, 'EncodeContext', [$context]);

				self::assertIsString($encoded, $label . ': the partial encoding is a string');
				self::assertStringStartsWith('{"kept":"yes"', $encoded, $label . ': the members before the bad value survive');
				self::assertStringNotContainsString('unencodable', $encoded, $label . ': there is no whole-context fallback marker');
			}

			// A depth overrun is recorded but substitutes nothing: the whole structure is emitted
			$deep = self::callPrivateStatic(\Victual\Helpers\StderrLogger::class, 'EncodeContext', [$hostile['depth']]);
			$decoded = json_decode($deep, true, 1000);

			self::assertIsArray($decoded, 'the deep context still decodes');
			self::assertSame('yes', $decoded['kept']);

			$node = $decoded['deep'];

			for ($level = 0; $level < 600; $level++)
			{
				self::assertIsArray($node, 'level ' . $level . ' of the deep structure is kept');
				$node = $node[0];
			}

			self::assertSame('leaf', $node, 'the leaf at the bottom of 600 levels is kept');

			self::assertSame('{"kept":"yes","stream":null}', self::callPrivateStatic(\Victual\Helpers\StderrLogger::class, 'EncodeContext', [$hostile['resource']]), 'a resource is substituted with null');
			self::assertSame('{"kept":"yes","number":0}', self::callPrivateStatic(\Victual\Helpers\StderrLogger::class, 'EncodeContext', [$hostile['nan']]), 'NaN is substituted with 0');
		}
		finally
		{
			fclose($handle);
		}
	}

	/**
	 * Proves that the logger drops records below its minimum level, keeps the rest, and logs
	 * everything when the default minimum is used.
	 */
	public function testRecordsBelowTheMinimumLevelAreDiscardedAndTheRestAreKept()
	{
		$records = [
			['level' => 'debug', 'message' => 'debug record'],
			['level' => 'info', 'message' => 'info record'],
			['level' => 'warning', 'message' => 'warning record'],
			['level' => 'emergency', 'message' => 'emergency record']
		];

		$all = self::logLines($records);
		self::assertCount(4, $all, 'the default minimum is debug, which discards nothing');

		$fromWarning = self::logLines($records, 'warning');
		self::assertCount(2, $fromWarning, 'debug and info are below warning');
		self::assertStringContainsString('warning record', $fromWarning[0]);
		self::assertStringContainsString('emergency record', $fromWarning[1]);

		$fromEmergency = self::logLines($records, 'emergency');
		self::assertCount(1, $fromEmergency, 'the most severe level is the last thing still logged');
		self::assertStringContainsString('emergency record', $fromEmergency[0]);
	}

	/**
	 * The alternative to logging an unrecognised level is losing records because somebody
	 * spelled a constant wrong, which is the trade the class documents.
	 */
	public function testALevelNobodyRecognisesIsLoggedRatherThanSwallowed()
	{
		$unknownRecord = self::logLines([['level' => 'shout', 'message' => 'misspelled level']], 'emergency');
		self::assertCount(1, $unknownRecord, 'a record whose level is not a PSR-3 name survives even the strictest minimum');
		self::assertStringContainsString('SHOUT: misspelled level', $unknownRecord[0]);

		$unknownMinimum = self::logLines([['level' => 'debug', 'message' => 'kept anyway']], 'loud');
		self::assertCount(1, $unknownMinimum, 'and a minimum that is not a PSR-3 name filters nothing');
		self::assertStringContainsString('DEBUG: kept anyway', $unknownMinimum[0]);
	}

	/**
	 * A context value it cannot encode is rendered as null rather than dropping the whole
	 * line - losing the record would lose the event the context was attached to.
	 */
	public function testAContextValueThatCannotBeEncodedStillLeavesARecord()
	{
		$resource = self::logLines([['level' => 'error', 'message' => 'unencodable value', 'context_kind' => 'resource']]);
		self::assertCount(1, $resource);
		self::assertStringContainsString('ERROR: unencodable value', $resource[0]);
		self::assertStringContainsString('{"handle":null}', $resource[0], 'the stream becomes null and the record survives');

		$deep = self::logLines([['level' => 'error', 'message' => 'very deep context', 'context_kind' => 'too-deep']]);
		self::assertCount(1, $deep, 'a context nested past json_encode\'s depth limit still leaves one line');
		self::assertStringContainsString('ERROR: very deep context', $deep[0]);
	}

	/**
	 * A logger that cannot open its stream drops the record rather than failing the request
	 * it was logging. The subject is a 500 page's last line of defence, so it must not be
	 * able to become the thing that breaks.
	 */
	public function testARecordIsDroppedRatherThanThrownWhenStderrCannotBeOpened()
	{
		$verdict = self::runHelper([
			'task' => 'logger',
			'close_stderr' => true,
			'records' => [['level' => 'error', 'message' => 'nowhere to write this', 'context' => ['route' => '/api/stock']]]
		]);

		self::assertTrue($verdict['ok'], 'writing to a closed stderr threw: ' . ($verdict['message'] ?? ''));
		self::assertSame(1, $verdict['result']['records'], 'the call returned normally');
		self::assertSame('', $verdict['stderr'], 'and nothing reached stderr, since there was no stderr');
	}

	// ========================================================= services/ApplicationService.php

	/**
	 * Builds a PSR-7 server request to http://localhost/api with the given method and headers.
	 *
	 * @param string $method The HTTP method
	 * @param array $headers Header values keyed by header name
	 * @return \Psr\Http\Message\ServerRequestInterface
	 */
	private static function request(string $method = 'GET', array $headers = [])
	{
		$request = (new ServerRequestFactory())->createServerRequest($method, 'http://localhost/api');

		foreach ($headers as $name => $value)
		{
			$request = $request->withHeader($name, $value);
		}

		return $request;
	}

	/**
	 * Proves that GetChangelog() builds one item per changelog file except the template, takes
	 * version and date from the file name, and orders items newest release first.
	 */
	public function testTheChangelogIsParsedFromItsFileNamesNewestReleaseFirst()
	{
		$changelog = ApplicationService::GetInstance()->GetChangelog();

		self::assertNotEmpty($changelog['changelog_items']);

		$releaseNumbers = array_column($changelog['changelog_items'], 'release_number');
		$descending = $releaseNumbers;
		rsort($descending);

		self::assertSame($descending, $releaseNumbers, 'the newest release is first');
		self::assertSame($releaseNumbers[0], $changelog['newest_release_number'], 'the reported newest number is the first item');
		self::assertSame(max($releaseNumbers), $changelog['newest_release_number'], 'and it is the largest one');

		$first = $changelog['changelog_items'][0];
		self::assertIsInt($first['release_number']);
		self::assertNotSame('', $first['version'], 'the version comes out of the middle of the file name');
		self::assertContains('1.4.0', array_column($changelog['changelog_items'], 'version'), 'a released version is carried as it is written in the file name');
		self::assertStringNotContainsString('.md', $first['release_date'], 'and the release date out of the end, without the extension');
		self::assertContains('2017-06-04', array_column($changelog['changelog_items'], 'release_date'), 'a dated release keeps its date');
		self::assertNotSame('', trim($first['body']), 'the body is the file contents');

		// The template is not a release; a negative control for a filter that could have
		// been vacuous
		self::assertNotContains('TEMPLATE.md', array_column($changelog['changelog_items'], 'version'));
		self::assertCount(count(glob(VICTUAL_ROOT_PATH . '/changelog/*.md')) - 1, $changelog['changelog_items'], 'every changelog file but the template is an item');
	}

	/**
	 * Proves that GetInstalledVersion() returns the contents of version.json and returns the same
	 * object on a second call.
	 */
	public function testTheInstalledVersionIsReadFromVersionJsonAndCachedPerInstance()
	{
		$service = ApplicationService::GetInstance();
		$version = $service->GetInstalledVersion();

		$onDisk = json_decode(file_get_contents(VICTUAL_ROOT_PATH . '/version.json'));

		self::assertSame($onDisk->Version, $version->Version);
		self::assertSame($onDisk->ReleaseDate, $version->ReleaseDate);
		self::assertSame($version, $service->GetInstalledVersion(), 'the file is read once per instance');
	}

	/**
	 * Proves that GetAssetVersion() appends the build's asset token to the version, so a
	 * redeploy of the same version still changes every `?v=` (assets are served immutable),
	 * and falls back to the version alone without a token or with a malformed one.
	 */
	public function testTheAssetVersionCarriesTheBuildsTokenWhenThereIsOne()
	{
		$path = VICTUAL_ROOT_PATH . '/asset-token';
		$before = is_file($path) ? file_get_contents($path) : null;
		$fresh = static fn () => (new \ReflectionClass(ApplicationService::class))->newInstanceWithoutConstructor();
		$version = ApplicationService::GetInstance()->GetInstalledVersion()->Version;

		try
		{
			@unlink($path);
			self::assertSame($version, $fresh()->GetAssetVersion(), 'without a token, the version alone');

			file_put_contents($path, "0123456789ab\n");
			self::assertSame($version . '.0123456789ab', $fresh()->GetAssetVersion(), 'with one, version and token');

			file_put_contents($path, 'not a token');
			self::assertSame($version, $fresh()->GetAssetVersion(), 'a malformed token is ignored rather than put in a URL');
		}
		finally
		{
			$before === null ? @unlink($path) : file_put_contents($path, $before);
		}
	}

	/**
	 * Proves that GetSystemInfo() reports the PHP version, the client from the User-Agent header,
	 * the PostgreSQL version, the highest applied migration and the operating system.
	 */
	public function testSystemInfoReportsTheEngineActuallyServingTheInstallation()
	{
		self::grant(['ADMIN']);

		try
		{
			$info = ApplicationService::GetInstance()->GetSystemInfo(self::request('GET', ['User-Agent' => 'HelperUnits/1.0']));
		}
		finally
		{
			self::grant([]);
		}

		self::assertSame(phpversion(), $info['php_version']);
		self::assertSame('HelperUnits/1.0', $info['client'], 'plan 15-C8: the client is read through PSR-7');
		self::assertMatchesRegularExpression('/^PostgreSQL \d+(\.\d+)*$/', $info['database_engine'], 'the engine name and the bare version, without libpq\'s packaging suffix');
		self::assertSame($info['victual_version']->Version, ApplicationService::GetInstance()->GetInstalledVersion()->Version);

		$maximumMigration = (int)self::$db->query('SELECT max(migration) FROM migrations')->fetchColumn();
		self::assertSame($maximumMigration, (int)$info['db_version'], 'the schema version is the highest migration this schema has run');

		self::assertArrayHasKey('sqlite_version', $info, 'ADR-0005: the key stays in the response whatever the driver situation is');
		self::assertArrayHasKey('os', $info);
		self::assertStringContainsString(php_uname('s'), $info['os']);
	}

	/**
	 * Plan 42 piece 10: SYSTEM_INFO_READ controls the environment fields. A
	 * caller without it gets none of the four keys - absent, not null - and keeps the
	 * Victual version, the migration number, the booking capability and the client.
	 */
	public function testSystemInfoChecksTheEnvironmentReadPermission()
	{
		$request = self::request('GET', ['User-Agent' => 'HelperUnits/1.0']);

		self::grant(['STOCK_VIEW', 'USERS_READ', 'MASTER_DATA_EDIT']);
		$restricted = ApplicationService::GetInstance()->GetSystemInfo($request);

		self::grant(['SYSTEM_INFO_READ']);
		$direct = ApplicationService::GetInstance()->GetSystemInfo($request);

		self::grant(['ADMIN']);
		$admin = ApplicationService::GetInstance()->GetSystemInfo($request);

		self::grant([]);
		self::assertEquals($admin, $direct, 'the leaf alone gives the same system information as ADMIN');

		self::assertSame(
			['stock_booking_idempotency', 'victual_version', 'db_version', 'client'],
			array_keys($restricted),
			'only the four fields every authenticated caller keeps'
		);
		foreach (ApplicationService::ENVIRONMENT_FIELDS as $field)
		{
			self::assertArrayNotHasKey($field, $restricted, "$field is absent rather than null");
			self::assertArrayHasKey($field, $admin, "an administrator still receives $field");
		}

		self::assertSame(
			['stock_booking_idempotency', 'victual_version', 'php_version', 'sqlite_version', 'database_engine', 'db_version', 'os', 'client'],
			array_keys($admin),
			'the administrator\'s response keeps its keys in the order it always had'
		);
		self::assertSame($admin['db_version'], $restricted['db_version']);
		self::assertSame('HelperUnits/1.0', $restricted['client']);
		self::assertSame($admin['victual_version']->Version, $restricted['victual_version']->Version);
		self::assertSame($admin['stock_booking_idempotency'], $restricted['stock_booking_idempotency']);
	}

	/**
	 * Fails closed: a process with no authenticated user gets no environment fields, which
	 * is what the 500 page sees on a route that throws before authentication.
	 */
	public function testSystemInfoLeavesTheEnvironmentFieldsOutWhenNoUserIsAuthenticated()
	{
		$verdict = self::runHelper(
			['task' => 'system-info-unauthenticated', 'schema' => self::Schema()],
			[
				'DB_DRIVER' => 'pgsql',
				'DB_HOST' => (string)getenv('PGHOST'),
				'DB_PORT' => (string)getenv('PGPORT'),
				'DB_NAME' => (string)getenv('PHPUNIT_DB_NAME'),
				'DB_USER' => (string)getenv('PGUSER'),
				'DB_PASSWORD' => (string)getenv('PGPASSWORD')
			]
		);

		self::assertTrue($verdict['ok'], 'the unauthenticated call failed: ' . ($verdict['message'] ?? ''));
		self::assertFalse($verdict['result']['user_defined'], 'the helper really has no VICTUAL_USER_ID');
		self::assertSame(['stock_booking_idempotency', 'victual_version', 'db_version', 'client'], $verdict['result']['keys']);
	}

	/**
	 * Fails closed when the permission read itself throws, as it does when the database
	 * connection is the thing that broke: no environment fields and no exception.
	 */
	public function testSystemInfoLeavesTheEnvironmentFieldsOutWhenThePermissionReadThrows()
	{
		self::grant(['ADMIN']);

		$connection = new \ReflectionProperty(DatabaseService::class, 'DbConnection');
		$real = $connection->getValue();

		$failing = new class
		{
			/** Every table read throws, which is how the permission lookup sees a lost connection. */
			public function __call($name, $arguments)
			{
				throw new \RuntimeException('the connection is gone');
			}
		};

		try
		{
			$connection->setValue(null, $failing);
			$method = new \ReflectionMethod(ApplicationService::class, 'CallerMaySeeEnvironment');

			self::assertFalse($method->invoke(null), 'a permission read that throws is answered as "not an administrator"');
		}
		finally
		{
			$connection->setValue(null, $real);
		}

		self::assertTrue($method->invoke(null), 'and an administrator is recognised again once the connection is back');

		self::grant([]);
	}

	/**
	 * Proves that GetSystemInfo() reports the client as 'unknown' when called without a request or
	 * with a request that has no User-Agent header.
	 */
	public function testSystemInfoAnswersUnknownForACallerThatNamedNoClient()
	{
		$withoutRequest = ApplicationService::GetInstance()->GetSystemInfo();
		self::assertSame('unknown', $withoutRequest['client'], 'a service method does not require a request to run');

		$withoutHeader = ApplicationService::GetInstance()->GetSystemInfo(self::request());
		self::assertSame('unknown', $withoutHeader['client'], 'and a request carrying no User-Agent is answered the same way');
	}

	/**
	 * The About page and the 500 page both read this, and the 500 page is reached precisely
	 * when things are broken - including, sometimes, the database. A diagnostic that throws
	 * while reporting a diagnostic is how one 500 becomes a fatal error.
	 */
	public function testTheEngineVersionIsUnavailableRatherThanFatalWhenTheConnectionIsNot()
	{
		$property = new \ReflectionProperty(DatabaseService::class, 'DbConnectionRaw');
		$real = $property->getValue();

		try
		{
			// Something that is not a connection, which is what a broken one behaves like
			// from here: the attribute read throws rather than answering.
			$property->setValue(null, new \stdClass());

			// GetEnvironmentInfo(): GetSystemInfo() would also fail to read the caller's
			// permissions through the broken connection and leave the field out entirely.
			$info = ApplicationService::GetInstance()->GetEnvironmentInfo();

			self::assertSame('unavailable', $info['database_engine'], 'the diagnostic degrades instead of throwing');
		}
		finally
		{
			$property->setValue(null, $real);
		}

		self::assertStringStartsWith('PostgreSQL', ApplicationService::GetInstance()->GetEnvironmentInfo()['database_engine'], 'and recovers once the connection is back');
	}

	/**
	 * Found by plan 20's verification: the Nix app and web images drop pdo_sqlite, and both
	 * of these used to open new PDO('sqlite::memory:') unconditionally - so /about,
	 * GET /api/system/info and GET /api/system/time answered a fatal "could not find driver",
	 * including from inside ExceptionController's 500 page.
	 *
	 * The keys stay in the response either way (ADR-0005); what changes is that a deployment
	 * without the driver reports "" rather than dying. A subprocess started with -n and only
	 * the PostgreSQL driver is that deployment.
	 */
	public function testSystemInfoAndSystemTimeSurviveAnInterpreterWithoutPdoSqlite()
	{
		self::requireUnderDashN('pdo', 'pdo_pgsql');

		$verdict = self::runHelper(
			['task' => 'application-info', 'schema' => self::Schema(), 'offset' => 0],
			[
				'DB_DRIVER' => 'pgsql',
				'DB_HOST' => (string)getenv('PGHOST'),
				'DB_PORT' => (string)getenv('PGPORT'),
				'DB_NAME' => (string)getenv('PHPUNIT_DB_NAME'),
				'DB_USER' => (string)getenv('PGUSER'),
				'DB_PASSWORD' => (string)getenv('PGPASSWORD')
			],
			// pdo_pgsql is the driver the boot needs, and pdo is what carries it. ext/pgsql -
			// libpq's own function set, not PDO's - was asked for here too and is not used
			// anywhere in this application; the dev image does not ship it, so the request
			// only ever produced a startup warning.
			['-n', '-d', 'extension=pdo', '-d', 'extension=pdo_pgsql']
		);

		self::assertTrue($verdict['ok'], 'the pdo_sqlite-less boot failed: ' . ($verdict['message'] ?? ''));

		if (!self::canStartWithout('pdo_sqlite'))
		{
			self::markTestSkipped(
				'this PHP build has pdo_sqlite compiled in, so no subprocess of it can be the '
					. 'driverless deployment this case is about'
			);
		}

		self::assertSame(['pgsql'], $verdict['result']['drivers'], 'the driver really is absent in that process');

		self::assertSame('', $verdict['result']['sqlite_version'], 'the vestigial field is empty rather than fatal');
		self::assertSame('', $verdict['result']['time_local_sqlite3'], 'and so is the vestigial time');
		self::assertStringStartsWith('PostgreSQL', $verdict['result']['database_engine'], 'the engine that is actually serving still answers');
		self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}[+-]\d{2}:\d{2}$/', $verdict['result']['time_local'], 'and so does the real local time, with the server\'s offset');

		// The negative control: in this process, which does have the driver, both fields
		// carry a value
		self::assertNotSame('', ApplicationService::GetInstance()->GetEnvironmentInfo()['sqlite_version']);
		self::assertNotSame('', ApplicationService::GetInstance()->GetSystemTime()['time_local_sqlite3']);
	}

	/**
	 * Proves that GetSystemTime() with no offset returns the current timestamp, the configured
	 * timezone, and local and UTC renderings of the same instant.
	 */
	public function testSystemTimeReportsTheSameInstantFromEveryPerspective()
	{
		$now = ApplicationService::GetInstance()->GetSystemTime();

		self::assertSame(0, $now['offset'], 'no offset is the default');
		self::assertSame(date_default_timezone_get(), $now['timezone']);
		self::assertEqualsWithDelta(time(), $now['timestamp'], 2, 'the timestamp is now');
		// ADR-0027 open question 1: time_local carries the configured zone's offset, time_utc
		// is the wire rendering; both name the same instant.
		self::assertSame((new \DateTimeImmutable('@' . $now['timestamp']))->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d\\TH:i:s.uP'), $now['time_local']);
		self::assertSame(gmdate('Y-m-d\\TH:i:s', $now['timestamp']) . '.000000Z', $now['time_utc'], 'the UTC rendering is the same instant');
		self::assertArrayHasKey('time_local_sqlite3', $now, 'ADR-0005: the key stays in the response');
	}

	/**
	 * Proves that GetSystemTime() moves the reported time forward for a positive offset and back
	 * for a negative one, in the timestamp and in both renderings.
	 */
	public function testSystemTimeShiftsByTheOffsetInBothDirections()
	{
		$base = ApplicationService::GetInstance()->GetSystemTime();
		$ahead = ApplicationService::GetInstance()->GetSystemTime(3600);
		$behind = ApplicationService::GetInstance()->GetSystemTime(-3600);

		self::assertSame(3600, $ahead['offset']);
		self::assertSame(-3600, $behind['offset']);

		self::assertEqualsWithDelta(3600, $ahead['timestamp'] - $base['timestamp'], 2, 'a positive offset moves the clock forward');
		self::assertEqualsWithDelta(-3600, $behind['timestamp'] - $base['timestamp'], 2, 'and a negative one back');
		self::assertSame((new \DateTimeImmutable('@' . $ahead['timestamp']))->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d\\TH:i:s.uP'), $ahead['time_local']);
		self::assertSame(gmdate('Y-m-d\\TH:i:s', $behind['timestamp']) . '.000000Z', $behind['time_utc']);
	}

	// ========================================================== services/UserfieldsService.php

	/**
	 * Returns the UserfieldsService instance under test.
	 *
	 * @return UserfieldsService
	 */
	private static function userfields(): UserfieldsService
	{
		return UserfieldsService::GetInstance();
	}

	/**
	 * The userfield definitions and the objects they hang off. Seeded for the class rather
	 * than by whichever case runs first: four of the cases below read them, and under
	 * --order-by=random a reader can precede the writer. Each case owns its own product so
	 * that no case can be made to pass or fail by another one's write.
	 */
	private static function seedUserfieldFixtures(): void
	{
		self::$db->exec('INSERT INTO userfields (id, entity, name, caption, type, sort_number) VALUES '
			. "(9601, 'products', 'helperunits_zeta', 'Zeta', 'text-single-line', 2), "
			. "(9602, 'products', 'helperunits_alpha', 'Alpha', 'number-integral', 1), "
			. "(9603, 'chores', 'helperunits_chore_field', 'Chore field', 'checkbox', 1)");

		self::$db->exec('INSERT INTO products (id, name, location_id, qu_id_purchase, qu_id_stock) VALUES '
			. "(9600, 'HelperUnitsProduct', 2, 2, 2), "
			. "(9601, 'HelperUnitsOtherProduct', 2, 2, 2), "
			. "(9602, 'HelperUnitsListedProduct', 2, 2, 2), "
			. "(9603, 'HelperUnitsHalfWrittenProduct', 2, 2, 2)");
	}

	/**
	 * Proves that GetEntities() lists exposed entities and users, adds a user entity under its
	 * userentity- name once it is defined, and returns the list sorted.
	 */
	public function testTheEntityListIsTheExposedEntitiesPlusUserEntitiesPlusUsers()
	{
		$before = self::userfields()->GetEntities();

		self::assertContains('products', $before, 'an exposed API entity');
		self::assertContains('users', $before, 'the one special entity');
		self::assertNotContains('userentity-helperunits_gadgets', $before, 'the negative control: nothing has defined this one yet');

		self::$db->exec("INSERT INTO userentities (id, name, caption, description) VALUES (9600, 'helperunits_gadgets', 'Gadgets', 'for the userfield entity list')");

		$after = UserfieldsService::GetInstance()->GetEntities();

		self::assertContains('userentity-helperunits_gadgets', $after, 'a user defined entity joins the list under its userentity- name');

		$sorted = $after;
		sort($sorted);
		self::assertSame($sorted, $after, 'the list is sorted');
	}

	/**
	 * Proves that GetFields() returns an entity's fields ordered by sort number, GetAllFields() and
	 * GetField() read definitions, and an unknown entity throws.
	 */
	public function testFieldsAreReadPerEntityAndAnUnknownEntityIsRefused()
	{
		self::assertSame([], self::userfields()->GetFields('batteries'), 'an entity the fixture defines no userfield for has none');

		$productFields = self::userfields()->GetFields('products');

		self::assertSame(['helperunits_alpha', 'helperunits_zeta'], array_map(fn ($field) => $field->name, $productFields), 'ordered by sort number');
		self::assertCount(1, self::userfields()->GetFields('chores'), 'a field of another entity is not listed here');

		$all = self::userfields()->GetAllFields();
		self::assertCount(3, $all, 'across all entities, every definition');

		$single = self::userfields()->GetField(9602);
		self::assertSame('helperunits_alpha', $single->name);
		self::assertSame('number-integral', $single->type);

		$this->expectException(\Exception::class);
		$this->expectExceptionMessage('Entity does not exist or is not exposed');
		self::userfields()->GetFields('userentity-there_is_no_such_entity');
	}

	/**
	 * Proves that GetFieldTypes() returns exactly the fourteen USERFIELD_TYPE_ constants.
	 */
	public function testTheFieldTypeListIsTheSetTheUserInterfaceOffers()
	{
		$types = self::userfields()->GetFieldTypes();

		self::assertSame('checkbox', $types['USERFIELD_TYPE_CHECKBOX']);
		self::assertSame('text-multi-line', $types['USERFIELD_TYPE_SINGLE_MULTILINE_TEXT']);
		self::assertContains('preset-list', $types);
		self::assertCount(14, $types, 'the fourteen USERFIELD_TYPE_ constants and nothing else');
	}

	/**
	 * Proves that GetValues() returns null for unset fields, SetValues() stores one row per field
	 * and object, a repeat write updates that row, and other objects are unaffected.
	 */
	public function testValuesAreNullUntilSomethingStoresThemAndThenReadBack()
	{
		$empty = self::userfields()->GetValues('products', 9600);

		self::assertSame(['helperunits_alpha' => null, 'helperunits_zeta' => null], $empty, 'every field of the entity is a key, with null where nothing is stored');

		self::userfields()->SetValues('products', 9600, ['helperunits_alpha' => '7']);

		$stored = (int)self::$db->query("SELECT count(*) FROM userfield_values WHERE field_id = 9602 AND object_id = '9600'")->fetchColumn();
		self::assertSame(1, $stored, 'the durable state: one row for the field and object');
		self::assertSame('7', self::$db->query("SELECT value FROM userfield_values WHERE field_id = 9602 AND object_id = '9600'")->fetchColumn());

		self::assertSame(['helperunits_alpha' => '7', 'helperunits_zeta' => null], self::userfields()->GetValues('products', 9600));
		self::assertSame(['helperunits_alpha' => null, 'helperunits_zeta' => null], self::userfields()->GetValues('products', 9601), 'the negative control: another object is untouched');

		// The same call again is an update, not a second row
		self::userfields()->SetValues('products', 9600, ['helperunits_alpha' => '9']);

		self::assertSame(1, (int)self::$db->query("SELECT count(*) FROM userfield_values WHERE field_id = 9602 AND object_id = '9600'")->fetchColumn(), 'a second write updates rather than inserting');
		self::assertSame('9', self::userfields()->GetValues('products', 9600)['helperunits_alpha']);
	}

	/**
	 * Proves that GetValues() throws for an entity that does not exist or is not exposed.
	 */
	public function testReadingTheValuesOfAnUnknownEntityIsRefused()
	{
		$this->expectException(\Exception::class);
		$this->expectExceptionMessage('Entity does not exist or is not exposed');

		self::userfields()->GetValues('userentity-there_is_no_such_entity', 1);
	}

	/**
	 * Proves that GetAllValues() lists stored values for an entity, returns none for an entity
	 * nobody has filled in, and throws for an unknown entity.
	 */
	public function testAllValuesOfAnEntityAreListedAndAnUnknownEntityIsRefused()
	{
		self::userfields()->SetValues('products', 9602, ['helperunits_alpha' => '11']);

		$values = self::userfields()->GetAllValues('products');

		self::assertNotEmpty($values, 'the value this case stored is listed');
		self::assertContains('helperunits_alpha', array_map(fn ($row) => $row->name, $values));
		self::assertSame([], self::userfields()->GetAllValues('chores'), 'an entity whose fields nobody has filled in has no values');

		$this->expectException(\Exception::class);
		$this->expectExceptionMessage('Entity does not exist or is not exposed');
		self::userfields()->GetAllValues('not-an-entity');
	}

	/**
	 * Proves that SetValues() on an unknown entity throws and leaves the userfield_values row
	 * count unchanged.
	 */
	public function testSettingValuesForAnUnknownEntityWritesNothing()
	{
		$before = (int)self::$db->query('SELECT count(*) FROM userfield_values')->fetchColumn();

		try
		{
			self::userfields()->SetValues('not-an-entity', 9600, ['helperunits_alpha' => 'x']);
			self::fail('an unknown entity was accepted');
		}
		catch (\Exception $exception)
		{
			self::assertSame('Entity does not exist or is not exposed', $exception->getMessage());
		}

		self::assertSame($before, (int)self::$db->query('SELECT count(*) FROM userfield_values')->fetchColumn(), 'the refusal left the state exactly as it was');
	}

	/**
	 * DEFECT: a refusal half-writes.
	 *
	 * SetValues() (services/UserfieldsService.php:157-184) loops over the submitted keys and
	 * throws on the first that is not a userfield of the entity, after having already
	 * written the keys before it. Nothing above it opens a transaction -
	 * GenericEntityApiController::SetUserfields (controllers/Api/GenericEntityApiController.php:446-462)
	 * calls it straight inside HandleApiCall(), which only turns the exception into a 400 -
	 * so PUT /api/userfields/{entity}/{objectId} answers "Field ... is not a valid
	 * userfield" having already changed the object.
	 *
	 * Correct behaviour: either validate every key before writing any, or run the loop in a
	 * transaction. Pinned rather than skipped, because the current answer is what callers
	 * see today.
	 */
	public function testAnInvalidFieldNameRefusesAndWritesNothing()
	{
		self::$db->exec("DELETE FROM userfield_values WHERE object_id = '9603'");

		try
		{
			self::userfields()->SetValues('products', 9603, ['helperunits_alpha' => '3', 'helperunits_not_a_field' => 'x']);
			self::fail('an unknown field name was accepted');
		}
		catch (\Exception $exception)
		{
			self::assertSame('Field helperunits_not_a_field is not a valid userfield of the given entity', $exception->getMessage());
		}

		self::assertSame(
			false,
			self::$db->query("SELECT value FROM userfield_values WHERE field_id = 9602 AND object_id = '9603'")->fetchColumn(),
			'the invalid key refused the whole call, leaving the valid key before it unwritten too'
		);

		self::$db->exec("DELETE FROM userfield_values WHERE object_id = '9603'");
	}

	// ======================================================== services/LocalizationService.php

	/**
	 * Proves that LocalizationService::GetInstance() returns one instance per locale and uses
	 * VICTUAL_LOCALE when no locale is given.
	 */
	public function testTheLocaleInstanceIsSharedPerLocaleAndDefaultsToTheConfiguredOne()
	{
		$configured = LocalizationService::GetInstance();
		$explicit = LocalizationService::GetInstance(VICTUAL_LOCALE);
		$german = LocalizationService::GetInstance('de');

		self::assertSame($configured, $explicit, 'an empty locale means VICTUAL_LOCALE');
		self::assertSame($german, LocalizationService::GetInstance('de'), 'one instance per locale');
		self::assertNotSame($configured, $german, 'and a different locale is a different instance');
	}

	/**
	 * Proves that __t() returns the source string for an untranslated locale, fills %s placeholders
	 * from a single value or an array, and returns the translation for a translated locale.
	 */
	public function testTranslationFallsBackToTheSourceStringAndFillsPlaceholders()
	{
		$english = LocalizationService::GetInstance('en');

		self::assertSame('Stock overview', $english->__t('Stock overview'), 'an untranslated locale answers the source string');
		self::assertSame('assigned to Ada', $english->__t('assigned to %s', 'Ada'), 'a single placeholder value is filled in');
		self::assertSame(
			'Stock overview',
			$english->__t('Stock overview', []),
			'an array argument is spread over the placeholders, and a string with none is unchanged'
		);

		$german = LocalizationService::GetInstance('de');
		self::assertSame('Bestandsübersicht', $german->__t('Stock overview'), 'a translated locale answers the translation');
		self::assertNotSame($german->__t('Stock overview'), $english->__t('Stock overview'), 'the negative control: the two locales do not agree');
	}

	/**
	 * Proves that __n() picks the singular or plural form from the absolute value of the number,
	 * and falls back to the singular when the plural form is empty.
	 */
	public function testPluralTranslationChoosesTheFormForTheNumber()
	{
		$english = LocalizationService::GetInstance('en');

		self::assertSame('1 day', $english->__n(1, '%s day', '%s days'));
		self::assertSame('3 days', $english->__n(3, '%s day', '%s days'));
		self::assertSame('0 days', $english->__n(0, '%s day', '%s days'), 'zero takes the plural form in English');
		self::assertSame('-3 days', $english->__n(-3, '%s day', '%s days'), 'the absolute value decides the form, and the number is printed as given');

		self::assertSame('2 day', $english->__n(2, '%s day', ''), 'an empty plural form falls back to the singular');
	}

	/**
	 * Proves that GetPluralCount() and GetPluralDefinition() read the locale's Plural-Forms header,
	 * and use two forms with '(n != 1)' when the header is absent.
	 */
	public function testThePluralHeaderIsReadFromTheLocaleAndDefaultsWhenItIsAbsent()
	{
		$english = LocalizationService::GetInstance('en');

		self::assertSame(2, $english->GetPluralCount(), 'en carries no Plural-Forms header, so the default applies');
		self::assertSame('(n != 1)', $english->GetPluralDefinition());

		$german = LocalizationService::GetInstance('de');
		self::assertSame(2, $german->GetPluralCount(), 'de declares two forms');
		self::assertSame('(n != 1)', $german->GetPluralDefinition());

		$japanese = LocalizationService::GetInstance('ja');
		self::assertSame(1, $japanese->GetPluralCount(), 'ja declares one, which is what makes the header read rather than assumed');
		self::assertSame('0', $japanese->GetPluralDefinition());
	}

	/**
	 * Proves that __n() with the quantity unit flag takes the plural form from the quantity_units
	 * row's plural_forms, and that without the flag it returns the source strings.
	 */
	public function testQuantityUnitNamesAreTranslatedFromTheDatabaseRatherThanFromPoFiles()
	{
		// The translated forms live in the row, one per line, which is what makes this a
		// differential rather than two spellings of the same fallback
		self::$db->exec("INSERT INTO quantity_units (id, name, name_plural, plural_forms) VALUES (9700, 'HelperUnitsJar', 'HelperUnitsJars', E'Glas\\nGlaeser')");

		// A locale nothing has instantiated yet, because the quantity unit translator is
		// built in the constructor and the instances above predate this row
		$service = LocalizationService::GetInstance('en_GB');

		self::assertSame('HelperUnitsJar', $service->__n(1, 'HelperUnitsJar', 'HelperUnitsJars', true), 'the singular is the unit name as stored');
		self::assertSame('Glas', $service->__n(4, 'HelperUnitsJar', 'HelperUnitsJars', true), 'and the plural comes from the row\'s plural_forms, not from a .po file');

		// The negative control: the UI translator knows nothing about quantity units, so
		// the same call without the flag answers the source strings
		self::assertSame('HelperUnitsJars', $service->__n(4, 'HelperUnitsJar', 'HelperUnitsJars', false));
	}

	/**
	 * Proves that GetPoAsJsonString() and GetPoAsJsonStringQu() return valid JSON and are two
	 * different translation sets.
	 */
	public function testTheTranslationsAreAlsoServedAsJsonForTheClientSide()
	{
		$service = LocalizationService::GetInstance('de');

		$ui = json_decode($service->GetPoAsJsonString(), true);
		$quantityUnits = json_decode($service->GetPoAsJsonStringQu(), true);

		self::assertIsArray($ui, 'the UI translations are valid JSON');
		self::assertIsArray($quantityUnits, 'and so are the quantity unit ones');
		self::assertNotSame($ui, $quantityUnits, 'they are two separate translation sets');
	}

	/**
	 * Dev mode collects new source strings into localization/strings.pot. The collection is
	 * conditional on the string being unknown, which is what this asserts - a string the
	 * .pot files already carry leaves the file byte for byte as it was.
	 *
	 * A subprocess because VICTUAL_MODE is a constant, and because loading the .pot files at
	 * all only happens in that mode.
	 */
	public function testDevModeDoesNotRewriteThePotFileForAStringItAlreadyKnows()
	{
		$verdict = self::runHelper(
			['task' => 'localization-dev', 'locale' => 'de', 'texts' => ['Stock overview', 'Candy cupboard']],
			[
				'MODE' => 'dev',
				'DB_DRIVER' => 'pgsql',
				'DB_HOST' => (string)getenv('PGHOST'),
				'DB_PORT' => (string)getenv('PGPORT'),
				'DB_NAME' => (string)getenv('PHPUNIT_DB_NAME'),
				'DB_USER' => (string)getenv('PGUSER'),
				'DB_PASSWORD' => (string)getenv('PGPASSWORD')
			]
		);

		self::assertTrue($verdict['ok'], 'the dev boot failed: ' . ($verdict['message'] ?? ''));
		self::assertSame('dev', $verdict['result']['mode']);
		self::assertSame('Bestandsübersicht', $verdict['result']['translated']['Stock overview'], 'the ordinary strings are loaded');
		self::assertTrue($verdict['result']['pot_unchanged'], 'a string the .pot files already carry is not appended again');

		// The demo strings live in their own .po and are merged only outside production,
		// which is what makes this a differential rather than one more translated string
		self::assertSame('Süßigkeitenschrank', $verdict['result']['translated']['Candy cupboard'], 'outside production the locale\'s demo_data.po is merged in');

		$production = LocalizationService::GetInstance('de');
		self::assertSame('Bestandsübersicht', $production->__t('Stock overview'), 'this process is in production mode and still translates the ordinary strings');
		self::assertSame('Candy cupboard', $production->__t('Candy cupboard'), 'and does not carry the demo ones');
	}

	// =========================================================== services/CalendarService.php

	/**
	 * Everything the calendar can show, dated in 2030 so that the fixtures do not move with
	 * the calendar day (the unpinned best_before_date that flipped a golden file's JSON type
	 * is why the rule exists).
	 *
	 * Seeded for the class, like the userfield fixtures: every calendar case below reads it,
	 * so seeding it from the first of them would make the rest depend on running after it.
	 */
	private static function seedCalendarFixtures(): void
	{
		self::$db->exec("INSERT INTO products (id, name, location_id, qu_id_purchase, qu_id_stock) VALUES (9800, 'CalendarCheese', 2, 2, 2)");
		self::$db->exec("INSERT INTO products (id, name, location_id, qu_id_purchase, qu_id_stock) VALUES (9801, 'CalendarNeverStocked', 2, 2, 2)");
		self::$db->exec("INSERT INTO stock (id, product_id, amount, best_before_date, stock_id) VALUES (9800, 9800, 3, DATE '2030-04-05', 'calendar-stock-1')");

		self::$db->exec("INSERT INTO tasks (id, name, due_date) VALUES (9800, 'CalendarTask', DATE '2030-05-06')");
		self::$db->exec("INSERT INTO tasks (id, name, due_date, done) VALUES (9801, 'CalendarDoneTask', DATE '2030-05-07', 1)");

		self::$db->exec('INSERT INTO chores (id, name, period_type, period_days, start_date, track_date_only) '
			. "VALUES (9800, 'CalendarChore', 'daily', 1, TIMESTAMP '2030-06-07 09:00:00', 1)");
		self::$db->exec('INSERT INTO chores (id, name, period_type, period_days, start_date, track_date_only) '
			. "VALUES (9801, 'CalendarTimedChore', 'daily', 1, TIMESTAMP '2030-06-08 09:00:00', 0)");
		self::$db->exec('INSERT INTO chores (id, name, period_type, period_days, start_date, active) '
			. "VALUES (9802, 'CalendarInactiveChore', 'daily', 1, TIMESTAMP '2030-06-09 09:00:00', 0)");

		self::$db->exec("INSERT INTO batteries (id, name, charge_interval_days) VALUES (9800, 'CalendarBattery', 30)");

		self::$db->exec("INSERT INTO recipes (id, name, base_servings, desired_servings, type) VALUES (9800, 'CalendarRecipe', 1, 1, 'normal')");
		self::$db->exec("INSERT INTO meal_plan_sections (id, name, sort_number, time_info) VALUES (9800, 'CalendarBreakfast', 1, '07:30')");

		self::$db->exec("INSERT INTO meal_plan (id, day, type, recipe_id, section_id) VALUES (9800, DATE '2030-07-08', 'recipe', 9800, 9800)");
		self::$db->exec("INSERT INTO meal_plan (id, day, type, recipe_id, section_id) VALUES (9801, DATE '2030-07-09', 'recipe', 9800, -1)");
		self::$db->exec("INSERT INTO meal_plan (id, day, type, note, section_id) VALUES (9802, DATE '2030-07-10', 'note', 'CalendarNote', 9800)");
		self::$db->exec("INSERT INTO meal_plan (id, day, type, product_id, product_amount, section_id) VALUES (9803, DATE '2030-07-11', 'product', 9800, 1, -1)");
		self::$db->exec("INSERT INTO meal_plan (id, day, type, product_id, product_amount, section_id) VALUES (9804, DATE '2030-07-12', 'product', 9800, 1, 9800)");
	}

	/**
	 * A meal plan section's time on a day is a wall clock in the configured zone, and the
	 * calendar sends the instant it names (ADR-0027 decision 2).
	 */
	private static function ServerInstant(string $wallClock): string
	{
		return Instant::ToWire(Instant::FromWallClock($wallClock, Instant::ServerZone(), false));
	}

	/** The one event starting at the given moment, asserted to be unique. */
	private static function eventStarting(array $events, string $start): array
	{
		$matches = array_values(array_filter($events, fn ($event) => $event['start'] === $start));

		self::assertCount(1, $matches, "expected exactly one calendar event starting at \"$start\", found " . count($matches));

		return $matches[0];
	}

	/** The one event whose title contains the given text, asserted to be unique. */
	private static function eventTitled(array $events, string $needle): array
	{
		$matches = array_values(array_filter($events, fn ($event) => str_contains($event['title'], $needle)));

		self::assertCount(1, $matches, "expected exactly one calendar event mentioning \"$needle\", found " . count($matches));

		return $matches[0];
	}

	/**
	 * A caller holding nothing sees nothing. The feature flags are all on in this process,
	 * so the permission is the only thing deciding - which is the point: the calendar is
	 * assembled from other people's data.
	 */
	public function testTheCalendarShowsOnlyTheUngatedAreasToACallerHoldingNoPermissions()
	{
		self::grant([]);

		$events = CalendarService::GetInstance()->GetEvents();

		foreach ($events as $event)
		{
			self::assertStringContainsString('Battery charge cycle due', $event['title'], 'the only events without a permission gate are the battery ones');
		}

		$titles = array_column($events, 'title');
		self::assertNotContains('Product due: CalendarCheese', $titles);
		self::assertNotContains('Task due: CalendarTask', $titles);
	}

	/**
	 * Proves that with STOCK_VIEW the calendar lists a stocked product's best before date as an all
	 * day event linking to the stock overview, omits a product with no stock, and shows no tasks.
	 */
	public function testStockDueDatesBecomeAllDayEventsLinkedToTheStockOverview()
	{
		self::grant(['STOCK_VIEW']);

		$events = CalendarService::GetInstance()->GetEvents();
		$cheese = self::eventTitled($events, 'CalendarCheese');

		self::assertSame('Product due: CalendarCheese', $cheese['title']);
		self::assertSame('2030-04-05', $cheese['start'], 'the pinned best before date');
		self::assertSame('date', $cheese['date_format'], 'a due date is an all day event');
		self::assertStringEndsWith('/stockoverview', $cheese['link']);
		self::assertNotSame('', $cheese['color'], 'the event carries the user\'s configured colour');

		$titles = array_column($events, 'title');
		self::assertNotContains('Product due: CalendarNeverStocked', $titles, 'a product with no stock has no due date to show');
		self::assertNotContains('Task due: CalendarTask', $titles, 'and STOCK_VIEW alone does not reveal tasks');
	}

	/**
	 * Proves that with TASKS_VIEW the calendar lists an open task's due date as an all day event
	 * linking to the tasks page, and omits a completed task.
	 */
	public function testTaskDueDatesAppearForACallerWhoMaySeeTasks()
	{
		self::grant(['TASKS_VIEW']);

		$events = CalendarService::GetInstance()->GetEvents();
		$task = self::eventTitled($events, 'CalendarTask');

		self::assertSame('Task due: CalendarTask', $task['title']);
		self::assertSame('2030-05-06', $task['start']);
		self::assertSame('date', $task['date_format']);
		self::assertStringEndsWith('/tasks', $task['link']);

		self::assertNotContains('Task due: CalendarDoneTask', array_column($events, 'title'), 'a completed task is not still due');
	}

	/**
	 * Proves that with CHORES_VIEW the calendar shows date-only chores as all day events, timed
	 * chores as not all day, omits inactive chores, and names the assigned user in the title.
	 */
	public function testChoreEventsCarryTheirTrackingGranularityAndAssignment()
	{
		self::grant(['CHORES_VIEW']);

		$events = CalendarService::GetInstance()->GetEvents();

		$dateOnly = self::eventTitled($events, 'CalendarChore');
		self::assertSame('Chore due: CalendarChore', $dateOnly['title']);
		self::assertSame('datetime', $dateOnly['date_format']);
		self::assertTrue($dateOnly['allDay'], 'a chore tracked by date only is an all day event');
		self::assertStringEndsWith('/choresoverview', $dateOnly['link']);

		$timed = self::eventTitled($events, 'CalendarTimedChore');
		self::assertFalse($timed['allDay'], 'a chore that keeps a time of day is not');

		self::assertNotContains('Chore due: CalendarInactiveChore', array_column($events, 'title'), 'an inactive chore is not due');

		// The assignment suffix, which only appears once somebody is assigned
		self::assertStringNotContainsString('assigned to', $dateOnly['title']);

		self::$db->exec('UPDATE chores SET next_execution_assigned_to_user_id = 9000 WHERE id = 9800');
		self::$db->exec("UPDATE users SET first_name = 'Calendar', last_name = 'Caller' WHERE id = 9000");

		$assigned = self::eventTitled(CalendarService::GetInstance()->GetEvents(), 'CalendarChore');
		self::assertStringContainsString('(assigned to Calendar Caller)', $assigned['title'], 'the assignee is named in the title');
	}

	/**
	 * Proves that with BATTERIES_VIEW the calendar lists a battery's charge cycle as a timed event
	 * linking to the battery overview, including a battery that was never charged.
	 */
	public function testBatteryChargeCyclesAreTimedEventsLinkedToTheBatteryOverview()
	{
		self::grant(['BATTERIES_VIEW']);

		$battery = self::eventTitled(CalendarService::GetInstance()->GetEvents(), 'CalendarBattery');

		self::assertSame('Battery charge cycle due: CalendarBattery', $battery['title']);
		self::assertSame('datetime', $battery['date_format']);
		self::assertStringEndsWith('/batteriesoverview', $battery['link']);
		self::assertNotSame('', $battery['start'], 'a battery that has never been charged is still due');
	}

	public function testCalendarMealPlanNamesNeedTheirOwnReads(): void
	{
		$reads = ['MEAL_PLAN_ENTRIES_READ', 'MEAL_PLAN_SECTIONS_READ'];
		$note = 'Meal plan note: CalendarBreakfast: CalendarNote';
		$recipe = 'Meal plan recipe: CalendarRecipe';
		$product = 'Meal plan product: CalendarCheese';

		foreach ([
			[[], false, false],
			[['RECIPES_READ'], true, false],
			[['PRODUCTS_READ'], false, true]
		] as [$extra, $showRecipe, $showProduct])
		{
			self::grant([...$reads, ...$extra]);
			$titles = array_column(CalendarService::GetInstance()->GetEvents(), 'title');
			self::assertContains($note, $titles);
			self::assertSame($showRecipe, in_array($recipe, $titles, true));
			self::assertSame($showProduct, in_array($product, $titles, true));
		}
	}

	/**
	 * The meal plan's three row types, and the rule the class documents: an entry in a
	 * section with no time is an all day event, and one in a section with a time is a timed
	 * event at that time.
	 */
	public function testMealPlanEntriesBecomeAllDayOrTimedEventsAccordingToTheirSection()
	{
		self::grant(['MEAL_PLAN_ENTRIES_READ', 'MEAL_PLAN_SECTIONS_READ', 'RECIPES_READ', 'PRODUCTS_READ']);

		$events = CalendarService::GetInstance()->GetEvents();

		$sectioned = self::eventStarting($events, self::ServerInstant('2030-07-08 07:30:00'));
		self::assertSame('Meal plan recipe: CalendarBreakfast: CalendarRecipe', $sectioned['title'], 'the section name prefixes the entry');
		self::assertSame(self::ServerInstant('2030-07-08 07:30:00'), $sectioned['start'], 'the section time makes it a timed event');
		self::assertSame('datetime', $sectioned['date_format']);
		self::assertStringContainsString('recipe=9800', $sectioned['link'], 'a recipe entry links to the recipe');
		self::assertStringContainsString('/mealplan', $sectioned['description'], 'and describes the week it belongs to');

		$unsectioned = self::eventStarting($events, '2030-07-09');
		self::assertSame('Meal plan recipe: CalendarRecipe', $unsectioned['title'], 'the internal section contributes no prefix');
		self::assertSame('date', $unsectioned['date_format'], 'and no time, so the entry is all day');

		$note = self::eventTitled($events, 'CalendarNote');
		self::assertSame('Meal plan note: CalendarBreakfast: CalendarNote', $note['title']);
		self::assertSame(self::ServerInstant('2030-07-10 07:30:00'), $note['start']);
		self::assertStringContainsString('/mealplan', $note['link']);

		$product = self::eventStarting($events, '2030-07-11');
		self::assertSame('Meal plan product: CalendarCheese', $product['title']);
		self::assertSame('date', $product['date_format'], 'a product entry outside a named section is all day too');

		$sectionedProduct = self::eventStarting($events, self::ServerInstant('2030-07-12 07:30:00'));
		self::assertSame('Meal plan product: CalendarBreakfast: CalendarCheese', $sectionedProduct['title'], 'and carries the section name when it has one');
		self::assertSame('datetime', $sectionedProduct['date_format'], 'and the section time makes it timed');
		self::assertStringContainsString('/mealplan', $sectionedProduct['link']);
	}

	/**
	 * The whole list, assembled for a caller holding everything - the shape the calendar
	 * page and the iCal export consume.
	 */
	public function testTheEventListIsEveryAreaTheCallerMaySeeAtOnce()
	{
		self::grant(['STOCK_VIEW', 'TASKS_VIEW', 'CHORES_VIEW', 'MEALPLAN_VIEW', 'BATTERIES_VIEW']);

		$events = CalendarService::GetInstance()->GetEvents();
		$titles = array_column($events, 'title');

		foreach (['Product due: CalendarCheese', 'Task due: CalendarTask', 'Battery charge cycle due: CalendarBattery', 'Meal plan note: CalendarBreakfast: CalendarNote'] as $expected)
		{
			self::assertContains($expected, $titles, "the combined list carries \"$expected\"");
		}

		foreach ($events as $event)
		{
			self::assertArrayHasKey('start', $event);
			self::assertArrayHasKey('link', $event);
			self::assertArrayHasKey('color', $event);
			self::assertContains($event['date_format'], ['date', 'datetime'], 'every event declares which of the two renderings it is');
		}
	}

	/**
	 * Builds a BaseApiController that exposes ApiResponse() and HandleApiCall() and records
	 * what the encoding failure logs, so the cases below drive the real code paths.
	 */
	private static function responseProbe(\Psr\Log\AbstractLogger $logger): \Victual\Controllers\Api\BaseApiController
	{
		$container = new \DI\Container();
		$container->set('view', new \Victual\Helpers\SlimBladeView(VICTUAL_ROOT_PATH . '/views', VICTUAL_VIEWCACHE_PATH));

		return new class($container, $logger) extends \Victual\Controllers\Api\BaseApiController
		{
			/** Builds the probe without opening a database connection. */
			public function __construct(\DI\Container $container, private \Psr\Log\AbstractLogger $Recorder)
			{
				parent::__construct($container, false);
			}

			/** Public door to ApiResponse(). */
			public function Respond($response, $data, $cache = false)
			{
				return $this->ApiResponse($response, $data, $cache);
			}

			/** Public door to HandleApiCall(), the way a route handler reaches ApiResponse(). */
			public function Handle($response, callable $work)
			{
				return $this->HandleApiCall($response, $work);
			}

			/**
			 * A test-only route body: inserts a row inside InRequestTransaction() and then
			 * answers with $data, the way the label, generic-entity and consumption routes do.
			 */
			public function WriteThenRespond($request, $response, $data)
			{
				return $this->HandleApiCall($response, function () use ($request, $response, $data)
				{
					return $this->InRequestTransaction($request, function () use ($response, $data)
					{
						\Victual\Services\DatabaseService::GetInstance()->GetDbConnectionRaw()->exec('INSERT INTO helperunits_rollback_probe(id) VALUES (1)');

						return $this->ApiResponse($response, $data);
					});
				});
			}

			/** The recording logger in place of StderrLogger. */
			protected function ResponseEncodingLogger(): \Psr\Log\LoggerInterface
			{
				return $this->Recorder;
			}
		};
	}

	/** A PSR-3 logger that keeps its records. */
	private static function recordingLogger(): \Psr\Log\AbstractLogger
	{
		return new class extends \Psr\Log\AbstractLogger
		{
			public array $Records = [];

			/** Keeps the record. */
			public function log($level, $message, array $context = []): void
			{
				$this->Records[] = ['level' => (string)$level, 'message' => (string)$message, 'context' => $context];
			}
		};
	}

	/**
	 * Issue #912, decision D2: a body with no JSON form is the standard JSON 500 with the
	 * cause logged, answered through HandleApiCall() the way a route reaches it, and not an
	 * empty 200 or a 400.
	 */
	public function testAnUnencodableApiBodyIsTheStandard500WithTheCauseLogged()
	{
		$handle = fopen('php://memory', 'r');

		$cases = [
			'INF' => ['value' => INF],
			'NAN' => ['value' => NAN],
			'invalid UTF-8' => ['value' => "bad \xFF byte"],
			'resource' => ['value' => $handle]
		];

		try
		{
			foreach ($cases as $label => $body)
			{
				$logger = self::recordingLogger();
				$probe = self::responseProbe($logger);
				$base = (new \Slim\Psr7\Factory\ResponseFactory())->createResponse(200);

				$response = $probe->Handle($base, function () use ($probe, $base, $body)
				{
					return $probe->Respond($base, $body);
				});

				self::assertSame(500, $response->getStatusCode(), $label . ': a server fault');
				self::assertSame(['error_message' => 'The response could not be encoded as JSON'], json_decode((string)$response->getBody(), true), $label . ': the standard error body');
				self::assertCount(1, $logger->Records, $label . ': the cause is logged once');
				self::assertSame('error', $logger->Records[0]['level']);
				self::assertStringContainsString('could not be encoded', $logger->Records[0]['message']);
				self::assertNotSame(0, $logger->Records[0]['context']['json_error_code'], $label . ': the JSON error code is recorded');
			}
		}
		finally
		{
			fclose($handle);
		}
	}

	/**
	 * Outside HandleApiCall() the exception reaches ExceptionController, which answers it as
	 * a 500 with the same standard body; nothing was written to the response before it threw.
	 */
	public function testAnUnencodableBodyWritesNothingAndReachesTheErrorHandlerAs500()
	{
		$logger = self::recordingLogger();
		$probe = self::responseProbe($logger);
		$base = (new \Slim\Psr7\Factory\ResponseFactory())->createResponse(200);

		try
		{
			$probe->Respond($base, ['value' => NAN]);
			self::fail('an unencodable body must throw');
		}
		catch (\Victual\Controllers\Api\EResponseNotEncodable $ex)
		{
			self::assertSame('', (string)$base->getBody(), 'nothing was written before the throw');
		}

		try
		{
			$probe->Respond($base, ['value' => NAN], true);
			self::fail('an unencodable cached body must throw');
		}
		catch (\Victual\Controllers\Api\EResponseNotEncodable $cachedEx)
		{
			self::assertSame([], $base->getHeaders(), 'no header was set on the response before the throw');
		}

		$container = new \DI\Container();
		$container->set('view', new \Victual\Helpers\SlimBladeView(VICTUAL_ROOT_PATH . '/views', VICTUAL_VIEWCACHE_PATH));
		$handler = new \Victual\Controllers\ExceptionController($container, new \Slim\Psr7\Factory\ResponseFactory(), $logger);
		$response = $handler((new ServerRequestFactory())->createServerRequest('GET', 'http://localhost/api/stock'), $ex, false, true, true);

		self::assertSame(500, $response->getStatusCode());
		self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
		self::assertSame(['error_message' => 'The response could not be encoded as JSON'], json_decode((string)$response->getBody(), true));
	}

	/**
	 * When the error body itself cannot be encoded, ExceptionController writes the fixed
	 * literal rather than recursing or sending an empty body.
	 */
	public function testAnUnencodableErrorBodyGetsTheFixedLiteral()
	{
		$logger = self::recordingLogger();
		$container = new \DI\Container();
		$container->set('view', new \Victual\Helpers\SlimBladeView(VICTUAL_ROOT_PATH . '/views', VICTUAL_VIEWCACHE_PATH));
		$handler = new \Victual\Controllers\ExceptionController($container, new \Slim\Psr7\Factory\ResponseFactory(), $logger);

		$response = $handler(
			(new ServerRequestFactory())->createServerRequest('GET', 'http://localhost/api/stock'),
			new \RuntimeException("message with \xFF invalid UTF-8"),
			false,
			true,
			true
		);

		self::assertSame(500, $response->getStatusCode());
		self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
		self::assertSame('{"error_message":"The error response could not be encoded as JSON"}', (string)$response->getBody());

		$fallbacks = array_filter($logger->Records, fn($record) => str_contains($record['message'], 'The API error body could not be encoded'));
		self::assertCount(1, $fallbacks, 'the fallback is logged');
	}

	/**
	 * Success bodies are byte for byte what json_encode() always produced, and the
	 * Cache-Control header is unchanged.
	 */
	public function testSuccessBodiesAreByteIdentical()
	{
		$probe = self::responseProbe(self::recordingLogger());

		$bodies = [
			[],
			[['id' => 1, 'name' => 'Milk / "2%"', 'amount' => 1.5, 'done' => true, 'note' => null]],
			['unicode' => "caf\u{E9} \u{1F600}", 'slash' => 'a/b', 'float' => 0.1 + 0.2, 'nested' => ['a' => [1, 2, 3]]],
			'a string',
			null
		];

		foreach ($bodies as $index => $body)
		{
			$base = (new \Slim\Psr7\Factory\ResponseFactory())->createResponse(200);
			$response = $probe->Respond($base, $body);

			self::assertSame(json_encode($body), (string)$response->getBody(), "body $index");
		}

		$base = (new \Slim\Psr7\Factory\ResponseFactory())->createResponse(200);
		$response = $probe->Respond($base, ['id' => 1, 'name' => 'Milk / "2%"', 'amount' => 1.5], true);

		self::assertSame('{"id":1,"name":"Milk \/ \"2%\"","amount":1.5}', (string)$response->getBody(), 'the literal bytes, slash escaped as before');
		self::assertSame('max-age=2592000', $response->getHeaderLine('Cache-Control'));
	}

	/**
	 * Issue #912, decision D2 as amended: an unencodable response inside
	 * InRequestTransaction() rolls the write back and answers the standard 500, so the
	 * database and the client agree. The control run with an encodable body commits.
	 */
	public function testAnUnencodableResponseInsideARequestTransactionRollsTheWriteBack()
	{
		$pdo = self::Pdo();
		self::MigratorPdo()->exec('CREATE TABLE helperunits_rollback_probe (id integer PRIMARY KEY)');

		try
		{
			$probe = self::responseProbe(self::recordingLogger());
			$request = (new ServerRequestFactory())->createServerRequest('POST', 'http://localhost/api/probe');
			$base = (new \Slim\Psr7\Factory\ResponseFactory())->createResponse(200);

			$response = $probe->WriteThenRespond($request, $base, ['value' => NAN]);

			self::assertSame(500, $response->getStatusCode());
			self::assertSame(['error_message' => 'The response could not be encoded as JSON'], json_decode((string)$response->getBody(), true));
			self::assertSame(0, (int)$pdo->query('SELECT COUNT(*) FROM helperunits_rollback_probe')->fetchColumn(), 'the insert was rolled back');
			self::assertFalse($pdo->inTransaction(), 'no transaction is left open');

			$base = (new \Slim\Psr7\Factory\ResponseFactory())->createResponse(200);
			$response = $probe->WriteThenRespond($request, $base, ['value' => 1]);

			self::assertSame(200, $response->getStatusCode());
			self::assertSame('{"value":1}', (string)$response->getBody());
			self::assertSame(1, (int)$pdo->query('SELECT COUNT(*) FROM helperunits_rollback_probe')->fetchColumn(), 'with an encodable body the insert commits');
		}
		finally
		{
			self::MigratorPdo()->exec('DROP TABLE helperunits_rollback_probe');
		}
	}

	/**
	 * An error whose own message is not valid UTF-8 (an EInvalidApiQuery echoing a bad query
	 * value) keeps its status: 400 with a fixed, valid JSON body, not a 500.
	 */
	public function testAnErrorWithAnUnencodableMessageKeepsItsStatus()
	{
		$logger = self::recordingLogger();
		$probe = self::responseProbe($logger);

		foreach ([
			[new \Victual\Controllers\Api\EInvalidApiQuery("bad \xFF value"), 400],
			[new \Victual\Controllers\Api\EObjectNotFound("missing \xFF"), 404],
			[new \RuntimeException("plain \xFF"), 400]
		] as [$exception, $status])
		{
			$base = (new \Slim\Psr7\Factory\ResponseFactory())->createResponse(200);
			$response = $probe->Handle($base, function () use ($exception)
			{
				throw $exception;
			});

			self::assertSame($status, $response->getStatusCode(), get_class($exception));
			self::assertSame(['error_message' => 'The error message could not be encoded as JSON'], json_decode((string)$response->getBody(), true), get_class($exception) . ': valid JSON');
		}

		self::assertNotEmpty($logger->Records, 'the cause is logged');
	}

	/**
	 * Issue #1047: JsonBody::Encode() is ApiResponse()'s checked encode for the writes that
	 * do not go through it. A value with no JSON form throws EResponseNotEncodable, which
	 * ExceptionController answers as a 500, with the cause logged once; an encodable value
	 * gives the bytes json_encode() always gave.
	 */
	public function testJsonBodyEncodeThrowsTheStandard500WithTheCauseLogged()
	{
		foreach (['INF' => ['value' => INF], 'NAN' => ['value' => NAN], 'invalid UTF-8' => ['value' => "bad \xFF byte"]] as $label => $value)
		{
			$logger = self::recordingLogger();

			try
			{
				\Victual\Helpers\JsonBody::Encode($value, $logger);
				self::fail($label . ': an unencodable value must throw');
			}
			catch (\Victual\Controllers\Api\EResponseNotEncodable $ex)
			{
				self::assertSame('The response could not be encoded as JSON', $ex->getMessage(), $label);
				self::assertInstanceOf(\JsonException::class, $ex->getPrevious(), $label . ': the cause is kept');
			}

			self::assertCount(1, $logger->Records, $label . ': the cause is logged once');
			self::assertSame('error', $logger->Records[0]['level']);
			self::assertStringContainsString('could not be encoded', $logger->Records[0]['message']);
			self::assertNotSame(0, $logger->Records[0]['context']['json_error_code'], $label);
			self::assertSame('array', $logger->Records[0]['context']['body_type'], $label . ': the type is logged, not the value');
		}

		$logger = self::recordingLogger();
		$body = ['name' => 'Milk / "2%"', 'unicode' => "caf\u{E9}", 'amount' => 1.5];
		self::assertSame(json_encode($body), \Victual\Helpers\JsonBody::Encode($body, $logger), 'success bytes are unchanged');
		self::assertSame([], $logger->Records, 'nothing is logged on success');
	}

	/**
	 * Issue #1047: a middleware refusal whose message has no JSON form keeps its own status
	 * (400 and 403 are the two middleware refusals that build their message from data) and
	 * sends the fixed literal, as GenericErrorResponse() does, instead of an empty body.
	 */
	public function testJsonBodyWriteRefusalKeepsTheStatusAndSendsTheFixedLiteral()
	{
		foreach ([400, 403] as $status)
		{
			$logger = self::recordingLogger();
			$base = (new \Slim\Psr7\Factory\ResponseFactory())->createResponse($status)->withHeader('Content-Type', 'application/json');

			$response = \Victual\Helpers\JsonBody::WriteRefusal($base, ['error_message' => "bad \xFF byte"], $logger);

			self::assertSame($status, $response->getStatusCode(), "$status: the status is kept");
			self::assertSame('application/json', $response->getHeaderLine('Content-Type'), "$status: headers are kept");
			self::assertSame('{"error_message":"The error message could not be encoded as JSON"}', (string)$response->getBody(), "$status: the fixed literal");
			self::assertCount(1, $logger->Records, "$status: the cause is logged once");
			self::assertStringContainsString('fixed literal', $logger->Records[0]['message']);
		}

		$logger = self::recordingLogger();
		$response = \Victual\Helpers\JsonBody::WriteRefusal((new \Slim\Psr7\Factory\ResponseFactory())->createResponse(403), ['error_message' => 'This API key is read-only'], $logger);
		self::assertSame('{"error_message":"This API key is read-only"}', (string)$response->getBody(), 'an encodable refusal is written as json_encode() wrote it');
		self::assertSame([], $logger->Records);
	}

	/**
	 * Issue #1047: PathParameterMiddleware's 400 goes through the checked write. Its
	 * parameter name comes from the OpenAPI document, so no request can make it invalid
	 * UTF-8; the private builder is called directly to show what an unencodable name would
	 * give, and that a real name's bytes are unchanged.
	 */
	public function testThePathParameterRefusalIsWrittenThroughTheCheckedEncode()
	{
		$middleware = new \Victual\Middleware\PathParameterMiddleware(new \DI\Container(), new \Slim\Psr7\Factory\ResponseFactory());
		$build = new \ReflectionMethod($middleware, 'InvalidPathParameterResponse');

		$response = $build->invoke($middleware, 'objectId');
		self::assertSame(400, $response->getStatusCode());
		self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
		self::assertSame('{"error_message":"Invalid path parameter: {objectId} has to be an integer"}', (string)$response->getBody());

		$response = $build->invoke($middleware, "bad\xFF");
		self::assertSame(400, $response->getStatusCode(), 'the refusal stays a 400');
		self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
		self::assertSame('{"error_message":"The error message could not be encoded as JSON"}', (string)$response->getBody(), 'not an empty body');
	}
}
