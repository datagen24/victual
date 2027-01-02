<?php

namespace Victual\Tests\Pgsql;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Victual\Controllers\Users\User;
use Victual\Services\ApiKeyService;
use Victual\Services\BatteriesService;
use Victual\Services\CalendarService;
use Victual\Services\Labels\LabelWorkerAuthorization;
use Victual\Services\OAuth\OAuthScopes;
use Victual\Tests\Support\PgsqlSchemaTestCase;
use Victual\Tests\Support\SuiteConnection;

/**
 * The transaction principal (ADR-0063, issue #1179), where it has to agree with the host's own rules
 * or be asked by more than one login. .devtools/pgtap/045 and 046 cover what one login can ask.
 */
class PrincipalTest extends PgsqlSchemaTestCase
{
	private const USER = 9000;
	private const SESSION = 9700;

	/**
	 * What each route of a label key stands for. A route added to
	 * LabelWorkerAuthorization::ROUTE_KEY_TYPES has to be given a leaf here, and the leaf has to be in
	 * the package of every key type the route accepts.
	 */
	private const LABEL_ROUTE_LEAVES = [
		'labels-register' => 'LABEL_WORKER_REGISTER',
		'labels-claim' => 'LABEL_ATTEMPTS_CLAIM',
		'labels-heartbeat' => 'LABEL_ATTEMPTS_HEARTBEAT',
		'labels-sent' => 'LABEL_ATTEMPTS_REPORT',
		'labels-result' => 'LABEL_ATTEMPTS_REPORT',
		'labels-evidence' => 'LABEL_ATTEMPT_EVIDENCE_REPORT',
		'labels-status' => 'LABEL_PRINTER_STATUS_REPORT',
		'labels-artifact-bytes' => 'LABEL_ARTIFACT_BYTES_READ',
		'labels-render-claim' => 'LABEL_RENDER_REQUESTS_CLAIM',
		'labels-render-result' => 'LABEL_RENDER_RESULTS_ATTACH',
		'labels-render-invalid' => 'LABEL_RENDER_FAILURES_REPORT',
		'labels-render-failed' => 'LABEL_RENDER_FAILURES_REPORT',
		'labels-asset-bytes' => 'LABEL_ASSET_BYTES_READ'
	];

	/** Pairing has no key yet, and rotation accepts one that has expired, so neither can have a principal. */
	private const LABEL_ROUTES_WITHOUT_A_PRINCIPAL = ['labels-pair', 'labels-rotate'];

	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();
		self::Pdo()->exec("INSERT INTO users (id, username, password) VALUES (9000, 'principal', 'x')");
		self::Pdo()->exec("INSERT INTO sessions (id, session_key, user_id, expires) VALUES (9700, 'principal', 9000, now() + interval '1 day')");
		// Two clients of the same administrator. Only the first grant permits stock writes.
		self::Pdo()->exec(<<<'SQL'
			INSERT INTO users (id, username, password) VALUES (9901, 'token-principal', 'x');
			INSERT INTO user_permissions (user_id, permission_id) SELECT 9901, id FROM permission_hierarchy WHERE name = 'ADMIN';
			INSERT INTO user_identities (issuer, subject, user_id) VALUES ('https://issuer.invalid', 'token-principal-9901', 9901);
			INSERT INTO oauth_clients (id, client_id, slot, redirect_uris, scopes, registration_token)
				SELECT id, 'client-' || id, 'slot-' || id, '{https://client.invalid/cb}',
					'{victual:read.all,victual:stock,victual:shopping,victual:catalog}', 'registered'
				FROM (VALUES (9911), (9912)) AS clients(id);
			INSERT INTO oauth_grants (id, oauth_client_id, user_id, scope_ceiling)
				SELECT 9921, id, 9901, scopes FROM oauth_clients WHERE id = 9911;
			INSERT INTO oauth_grants (id, oauth_client_id, user_id, scope_ceiling)
				VALUES (9922, 9912, 9901, '{victual:read.medications}');
			SQL);
	}

	protected function tearDown(): void
	{
		if (self::Pdo()->inTransaction())
		{
			self::Pdo()->rollBack();
		}

		self::MigratorPdo()->exec('DELETE FROM victual_auth.principal_context');
	}

	private static function Leaves(string $keyType): array
	{
		$read = self::MigratorPdo()->prepare('SELECT unnest(p.leaves) FROM victual_auth.api_key_types t JOIN victual_auth.package_versions p ON p.package = t.package AND p.version = 1 WHERE t.key_type = ? ORDER BY 1');
		$read->execute([$keyType]);

		return $read->fetchAll(PDO::FETCH_COLUMN);
	}

	private function AssertRefused(string $sqlState, callable $work): void
	{
		try
		{
			$work();
		}
		catch (\PDOException $ex)
		{
			$this->assertSame($sqlState, $ex->getCode(), $ex->getMessage());

			return;
		}

		$this->fail('nothing refused it');
	}

	// The registry and the packages against the host -------------------------------------------------

	public function testTheRegistryListsTheHostsKeyTypes(): void
	{
		$types = self::MigratorPdo()->query('SELECT key_type, class FROM victual_auth.api_key_types')->fetchAll(PDO::FETCH_KEY_PAIR);
		$known = array_values(array_filter((new \ReflectionClass(ApiKeyService::class))->getConstants(), fn ($name) => str_starts_with($name, 'API_KEY_TYPE_'), ARRAY_FILTER_USE_KEY));

		$this->assertEqualsCanonicalizing($known, array_keys($types), 'every ApiKeyService::API_KEY_TYPE_* constant has a row in victual_auth.api_key_types, and nothing else has');
		$this->assertEqualsCanonicalizing(ApiKeyService::USER_ISSUED_KEY_TYPES, array_keys($types, 'user_issued'));
	}

	public function testALabelKeysPackageIsWhatItsRoutesAllow(): void
	{
		$this->assertSame(self::LABEL_ROUTE_LEAVES, LabelWorkerAuthorization::ROUTE_LEAVES);
		$expected = [];

		foreach (LabelWorkerAuthorization::ROUTE_KEY_TYPES as $route => $keyTypes)
		{
			if (in_array($route, self::LABEL_ROUTES_WITHOUT_A_PRINCIPAL, true))
			{
				continue;
			}

			$this->assertArrayHasKey($route, self::LABEL_ROUTE_LEAVES, 'the route has no leaf');

			foreach ($keyTypes as $keyType)
			{
				$expected[$keyType][self::LABEL_ROUTE_LEAVES[$route]] = true;
			}
		}

		$this->assertEqualsCanonicalizing([ApiKeyService::API_KEY_TYPE_LABEL_WORKER, ApiKeyService::API_KEY_TYPE_LABEL_VERIFIER, ApiKeyService::API_KEY_TYPE_LABEL_RENDERER], array_keys($expected));

		foreach ($expected as $keyType => $leaves)
		{
			$keys = ApiKeyService::GetInstance();
			$key = $keys->CreateApiKey($keyType);
			$this->assertFalse($keys->IsValidApiKey($key, $keyType), 'Worker keys are accepted only with their worker binding');
			$this->assertEqualsCanonicalizing(array_keys($leaves), self::Leaves($keyType), $keyType);
		}
	}

	public function testNoUserCanBeGivenALabelKeysLeaf(): void
	{
		$leaves = array_values(array_unique(self::LABEL_ROUTE_LEAVES));
		$grantable = self::Pdo()->query('SELECT name FROM permission_hierarchy')->fetchAll(PDO::FETCH_COLUMN);

		$this->assertSame([], array_intersect($leaves, $grantable));
		$this->assertSame([], array_diff(self::Leaves(ApiKeyService::API_KEY_TYPE_SPECIAL_PURPOSE_CALENDAR_ICAL), $grantable), 'the calendar package names permissions of the catalog');
	}

	/**
	 * The feed is what its owner may see. An owner with the package's leaves sees all an administrator
	 * does, and each leaf but the page's own adds something, so the package is neither short nor wide.
	 */
	public function testTheCalendarPackageIsWhatTheFeedReads(): void
	{
		self::SeedCalendar();
		$package = self::Leaves(ApiKeyService::API_KEY_TYPE_SPECIAL_PURPOSE_CALENDAR_ICAL);

		$everything = self::EventTypesFor(['ADMIN']);
		$this->assertSame(['battery', 'chore', 'meal_plan_note', 'stock', 'task'], $everything, 'the fixture has one event of each kind');
		$this->assertSame($everything, self::EventTypesFor($package));

		foreach (array_diff($package, ['CALENDAR_VIEW']) as $leaf)
		{
			$this->assertCount(count($everything) - 1, self::EventTypesFor(array_diff($package, [$leaf])), $leaf . ' shows nothing of its own');
		}

		$this->assertContains('CALENDAR_VIEW', $package, 'what the feed\'s route itself asks for');

		$keyType = ApiKeyService::API_KEY_TYPE_SPECIAL_PURPOSE_CALENDAR_ICAL;
		$keys = ApiKeyService::GetInstance();
		$key = $keys->FindValidApiKey($keys->GetOrCreateApiKey($keyType), [$keyType]);
		$reads = json_decode($key->calendar_reads, true, flags: JSON_THROW_ON_ERROR);
		$this->assertEqualsCanonicalizing([
			'CALENDAR_VIEW', 'STOCK_ENTRIES_READ', 'PRODUCTS_READ', 'TASKS_READ', 'BATTERIES_READ',
			'CHORES_READ', 'MEAL_PLAN_ENTRIES_READ', 'MEAL_PLAN_SECTIONS_READ', 'RECIPES_READ'
		], $reads);
		try
		{
			$this->assertSame($everything, self::EventTypesFor(['ADMIN'], $reads));
			$this->assertSame(['task'], self::EventTypesFor(['TASKS_READ'], $reads), 'A feed cannot expose more than its subject can read');
			$this->assertSame([], self::EventTypesFor(['ADMIN'], ['CALENDAR_VIEW']), 'An administrator cannot widen the package');
		}
		finally
		{
			User::ResetCredentialCeilingForTest();
		}
	}

	private static function SeedCalendar(): void
	{
		$pdo = self::Pdo();
		$pdo->exec("INSERT INTO tasks (id, name, due_date) VALUES (9700, 'principal task', CURRENT_DATE)");
		$pdo->exec("INSERT INTO chores (id, name, period_type, period_interval, start_date) VALUES (9700, 'principal chore', 'daily', 1, now())");
		$pdo->exec("INSERT INTO batteries (id, name, charge_interval_days) VALUES (9700, 'principal battery', 1)");
		$pdo->exec("INSERT INTO meal_plan (id, day, type, note) VALUES (9700, CURRENT_DATE, 'note', 'principal note')");
		BatteriesService::GetInstance()->TrackChargeCycle(9700, date('Y-m-d H:i:s'));

		$unit = $pdo->query('SELECT min(id) FROM quantity_units')->fetchColumn();
		$location = $pdo->query('SELECT min(id) FROM locations')->fetchColumn();
		$pdo->exec("INSERT INTO products (id, name, location_id, qu_id_purchase, qu_id_stock, qu_id_consume, qu_id_price) VALUES (9700, 'principal product', $location, $unit, $unit, $unit, $unit)");
		$pdo->exec("INSERT INTO stock (product_id, amount, best_before_date, purchased_date, stock_id, price, location_id) VALUES (9700, 1, CURRENT_DATE, CURRENT_DATE, 'principal', 1, $location)");
	}

	/** @return string[] The kinds of event user 9000 is shown while holding exactly $permissions */
	private static function EventTypesFor(array $permissions, ?array $reads = null): array
	{
		self::Pdo()->exec('DELETE FROM user_permissions WHERE user_id = 9000');
		$grant = self::Pdo()->prepare('INSERT INTO user_permissions (user_id, permission_id) SELECT 9000, id FROM permission_hierarchy WHERE name = ?');
		array_walk($permissions, fn ($permission) => $grant->execute([$permission]));
		self::ResetSchemaBoundState();
		if ($reads !== null)
		{
			User::LimitCredentialTo($reads, false);
		}

		$types = array_values(array_unique(array_column(CalendarService::GetInstance()->GetEvents(), 'event_type')));
		sort($types);

		return $types;
	}

	// Who may establish --------------------------------------------------------------------------------

	/** Each scope on its own catches a misplaced permission even when the union is unchanged. */
	public function testTokenCeilingsMatchTheHostsRoutePolicies(): void
	{
		$pdo = self::Pdo();
		$all = array_keys(OAuthScopes::PERMISSIONS);
		$cases = [[], $all, ...array_map(fn ($scope) => [$scope], $all)];
		foreach (['/api/stock', '/api/consumption/events', '/api/files/{group}/{fileName}', '/api/labels/resolve/{code}', '/api/system/info'] as $route)
		{
			foreach ($cases as $scopes)
			{
				$pdo->beginTransaction();
				$statement = $pdo->prepare('SELECT victual_auth.establish_token(9921, ?::text[], ?)');
				$statement->execute(['{' . implode(',', $scopes) . '}', OAuthScopes::PermissionProfile($route)]);
				$row = $pdo->query('SELECT principal_type, user_id, credential_id, ceiling_kind, read_only, array_to_json(ceiling) AS leaves
					FROM victual_auth.current_principal()')->fetch(PDO::FETCH_ASSOC);
				$context = $route . ' ' . implode(' ', $scopes);
				$this->assertSame('user_token', $row['principal_type']);
				$this->assertSame(9901, $row['user_id']);
				$this->assertSame(9921, $row['credential_id']);
				$this->assertSame('leaves', $row['ceiling_kind']);
				$this->assertSame(OAuthScopes::AreReadOnly($scopes), $row['read_only'], $context);
				$this->assertEqualsCanonicalizing(array_unique(OAuthScopes::PermissionsOf($scopes, $route)),
					json_decode($row['leaves'], true, flags: JSON_THROW_ON_ERROR), $context);
				$pdo->rollBack();
			}
		}
	}

	public function testTheGrantAndTheTokenBothRestrictAnAdministrator(): void
	{
		$pdo = self::Pdo();
		foreach ([9921 => ['victual:read.all', 'victual:stock'], 9922 => ['victual:read.medications']] as $grant => $ceiling)
		{
			$pdo->beginTransaction();
			$pdo->exec("SELECT victual_auth.establish_token($grant, '{victual:read.all,victual:stock}')");
			$leaves = $pdo->query('SELECT * FROM victual_auth.effective_leaves()')->fetchAll(PDO::FETCH_COLUMN);
			$this->assertEqualsCanonicalizing(OAuthScopes::PermissionsOf($ceiling), $leaves);
			$this->assertSame(OAuthScopes::AreReadOnly($ceiling), $pdo->query('SELECT read_only FROM victual_auth.current_principal()')->fetchColumn());
			$this->assertFalse($pdo->query("SELECT victual_auth.holds('ADMIN')")->fetchColumn());
			$this->AssertRefused('VC002', fn () => $pdo->exec('SELECT victual_auth.establish_session(9700)'));
			$pdo->rollBack();
		}
	}

	public function testATokenCannotKeepALeafItsOwnerLost(): void
	{
		$pdo = self::Pdo();
		$pdo->beginTransaction();
		$pdo->exec("SELECT victual_auth.establish_token(9921, '{victual:stock}')");
		$this->assertTrue($pdo->query("SELECT victual_auth.holds('STOCK_CONSUME')")->fetchColumn());
		$pdo->exec('DELETE FROM user_permissions WHERE user_id = 9901');
		$this->assertFalse($pdo->query("SELECT victual_auth.holds('STOCK_CONSUME')")->fetchColumn());
		$this->assertSame([], $pdo->query('SELECT * FROM victual_auth.effective_leaves()')->fetchAll());
	}

	public static function UnusableTokenGrants(): array
	{
		return [
			'revoked grant' => ['UPDATE oauth_grants SET revoked_at = now() WHERE id = 9921'],
			'disabled user' => ['UPDATE users SET disabled_at = now() WHERE id = 9901'],
			'identity unlinked' => ['DELETE FROM user_identities WHERE user_id = 9901'],
			'unregistered client' => ['UPDATE oauth_clients SET registration_token = NULL WHERE id = 9911'],
			'freed client' => ['UPDATE oauth_clients SET registration_token = NULL, freed_at = now() WHERE id = 9911']
		];
	}

	#[DataProvider('UnusableTokenGrants')]
	public function testEstablishmentChecksTheLiveGrant(string $change): void
	{
		$pdo = self::Pdo();
		$pdo->beginTransaction();
		$this->assertSame(1, $pdo->exec($change));
		$this->AssertRefused('VC004', fn () => $pdo->exec("SELECT victual_auth.establish_token(9921, '{victual:stock}')"));
	}

	public function testALoginThatPassesEveryCheckIsRefused(): void
	{
		$admin = SuiteConnection::AsAdmin();
		$this->AssertRefused('VC005', fn () => $admin->exec('SELECT victual_auth.establish_session(' . self::SESSION . ')'));

		// The migrating role owns the context table. It is not given the entry points, and gets no
		// further by becoming the role that owns them.
		$migrator = SuiteConnection::AsMigrator();
		$this->AssertRefused('42501', fn () => $migrator->exec('SELECT victual_auth.establish_session(' . self::SESSION . ')'));
		$migrator->exec('SET ROLE "' . getenv('SUITE_ROLE_PREFIX') . 'auth_owner"');
		$this->AssertRefused('VC005', fn () => $migrator->exec('SELECT victual_auth.establish_session(' . self::SESSION . ')'));
	}

	// The context table --------------------------------------------------------------------------------

	/** @return array<string, array{0: string}> */
	public static function RowsTheTableRefuses(): array
	{
		$row = fn (array $with) => [array_replace(['principal_type' => "'user_session'", 'user_id' => '1', 'subject_user_id' => 'NULL', 'service_account_id' => 'NULL', 'ceiling_kind' => "'none'", 'ceiling' => 'NULL'], $with)];
		$special = ['principal_type' => "'special_key'", 'user_id' => 'NULL', 'subject_user_id' => '1', 'ceiling_kind' => "'leaves'", 'ceiling' => "'{X}'"];
		$service = ['principal_type' => "'service'", 'user_id' => 'NULL', 'service_account_id' => '1', 'ceiling_kind' => "'leaves'", 'ceiling' => "'{X}'"];

		return [
			'a special key with an acting user' => $row(['user_id' => '1'] + $special),
			'a special key without a subject' => $row(['subject_user_id' => 'NULL'] + $special),
			'a special key without a ceiling' => $row(['ceiling_kind' => "'none'", 'ceiling' => 'NULL'] + $special),
			'a service with a user' => $row(['user_id' => '1'] + $service),
			'a service with a subject' => $row(['subject_user_id' => '1'] + $service),
			'a service without a ceiling' => $row(['ceiling_kind' => "'none'", 'ceiling' => 'NULL'] + $service),
			'a session without a user' => $row(['user_id' => 'NULL']),
			'a session with a subject' => $row(['subject_user_id' => '1']),
			'a session with a service account' => $row(['service_account_id' => '1']),
			'a token without a ceiling' => $row(['principal_type' => "'user_token'"]),
			'a ceiling the kind denies' => $row(['ceiling' => "'{X}'"]),
			'a kind with no ceiling' => $row(['ceiling_kind' => "'leaves'"]),
			'a type nobody defined' => $row(['principal_type' => "'other'"])
		];
	}

	#[DataProvider('RowsTheTableRefuses')]
	public function testTheTableRefusesARowThatContradictsItself(array $row): void
	{
		$this->AssertRefused('23514', fn () => self::MigratorPdo()->exec('INSERT INTO victual_auth.principal_context (xact_id, backend_pid, credential_id, read_only, '
			. implode(', ', array_keys($row)) . ") VALUES (pg_current_xact_id(), 1, 1, false, " . implode(', ', $row) . ')'));
	}

	private static function Rows(): int
	{
		return (int)self::MigratorPdo()->query('SELECT count(*) FROM victual_auth.principal_context')->fetchColumn();
	}

	private static function Establish(PDO $pdo): void
	{
		$pdo->beginTransaction();
		$pdo->exec('SELECT victual_auth.establish_session(' . self::SESSION . ')');
	}

	public function testAConnectionLeavesOneRowAndSweepTakesItOnceTheTransactionIsOver(): void
	{
		$gone = SuiteConnection::AsApplication();

		foreach (range(1, 3) as $ignored)
		{
			self::Establish($gone);
			$gone->commit();
		}

		$this->assertSame(1, self::Rows(), 'a connection removes its own earlier rows');
		unset($gone);

		self::Establish(self::Pdo());
		$other = SuiteConnection::AsApplication();
		self::Establish($other);
		$other->commit();

		self::SweepUntil(2);
		$this->assertSame(self::USER, (int)self::Pdo()->query('SELECT user_id FROM victual_auth.current_principal()')->fetchColumn(), 'a running transaction keeps its principal');

		self::Pdo()->commit();
		self::SweepUntil(0);
	}

	/**
	 * What sweep() may remove is older than every transaction running on the server, and other
	 * databases on it can have some.
	 */
	private static function SweepUntil(int $rows): void
	{
		for ($deadline = microtime(true) + 60; self::Rows() > $rows && microtime(true) < $deadline; usleep(100000))
		{
			SuiteConnection::AsApplication()->exec('SELECT victual_auth.sweep()');
		}

		self::assertSame($rows, self::Rows());
	}

	public function testSweepingInsideATransactionKeepsItsOwnPrincipal(): void
	{
		self::Establish(self::Pdo());
		self::Pdo()->exec('SELECT victual_auth.sweep()');

		$this->assertSame(self::USER, (int)self::Pdo()->query('SELECT user_id FROM victual_auth.current_principal()')->fetchColumn());
	}

	/** Another server's transaction ids can be ahead of this one's. */
	public function testAMigrationRunRemovesWhatARestoredDumpBrought(): void
	{
		self::MigratorPdo()->exec("INSERT INTO victual_auth.principal_context (xact_id, backend_pid, principal_type, user_id, credential_id, ceiling_kind, read_only)
			VALUES ((pg_current_xact_id()::text::bigint + 1000000)::text::xid8, 1, 'user_session', 9000, 1, 'none', false)");
		$this->assertSame(1, self::Rows());

		self::MigrateAsMigrator();

		$this->assertSame(0, self::Rows());
	}

	/** Requests, logins and keys add up. What establishing reads must not. */
	public function testEstablishingReadsNoMoreWhenThereAreManySessionsAndRows(): void
	{
		$reads = function (): int
		{
			$pdo = SuiteConnection::AsApplication();
			self::Establish($pdo);
			$read = (int)$pdo->query('SELECT sum(seq_tup_read + coalesce(idx_tup_fetch, 0)) FROM pg_stat_xact_all_tables WHERE schemaname IN (\'public\', \'victual_auth\')')->fetchColumn();
			$pdo->rollBack();

			return $read;
		};

		$before = $reads();
		$this->assertGreaterThan(0, $before);
		self::Pdo()->exec("INSERT INTO sessions (session_key, user_id, expires) SELECT 'many-' || n, 9000, now() + interval '1 day' FROM generate_series(1, 5000) n");
		// Ids no transaction reaches: a new server's own are still below 5000.
		self::MigratorPdo()->exec("INSERT INTO victual_auth.principal_context (xact_id, backend_pid, principal_type, user_id, credential_id, ceiling_kind, read_only)
			SELECT (1000000000000 + n)::text::xid8, -n, 'user_session', 9000, 1, 'none', false FROM generate_series(1, 5000) n");
		self::MigratorPdo()->exec('ANALYZE sessions; ANALYZE victual_auth.principal_context');

		$this->assertLessThanOrEqual($before + 10, $reads());
	}

	// Sessions nobody logged in to ----------------------------------------------------------------------

	public function testAUserHasOneHostKeptSessionOfEachOriginAndAnyNumberOfLogins(): void
	{
		$insert = self::Pdo()->prepare("INSERT INTO sessions (session_key, user_id, expires, origin) VALUES (?, 9000, now() + interval '1 day', ?)");
		$this->assertSame('login', self::Pdo()->query('SELECT origin FROM sessions WHERE id = ' . self::SESSION)->fetchColumn());

		foreach (['login', 'login', 'reverse_proxy', 'default_user'] as $i => $origin)
		{
			$insert->execute(['origin-' . $i, $origin]);
		}

		$this->AssertRefused('23505', fn () => $insert->execute(['origin-twice', 'reverse_proxy']));
		$this->AssertRefused('23514', fn () => $insert->execute(['origin-unknown', 'other']));
	}
}
