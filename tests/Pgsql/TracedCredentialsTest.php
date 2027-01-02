<?php

namespace Victual\Tests\Pgsql;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Victual\Helpers\RequestTrace;
use Victual\Services\ApiKeyService;
use Victual\Services\Database\PrincipalReference;
use Victual\Services\DatabaseService;
use Victual\Services\SessionService;
use Victual\Tests\Support\PgsqlSchemaTestCase;
use Victual\Tests\Support\ProvisionedDatabase;
use Victual\Tests\Support\ServerLog;
use Victual\Tests\Support\Subprocess;
use Victual\Tests\Support\SuiteConnection;
use Victual\Tests\Support\TracedTransactionsPdo;

/**
 * No credential reaches the PostgreSQL server log from a traced request, with and without plan capture
 * (ADR-0062 decision 5), and a traced booking can be followed there through every trigger that fired
 * (issue #1158). DB_TRACE may be something other than "off" because this passes.
 *
 * Each case is one request through the whole application. It reads the server's log for as long as the
 * request ran. What the log may not hold is every credential the case began with or made, in each form
 * it exists in. That the modes were on is not assumed: see TracedTransactionsPdo.
 */
class TracedCredentialsTest extends PgsqlSchemaTestCase
{
	private const ADMIN = 9810;
	private const OTHER = 9811;
	private const PASSWORD = 'synthetic-Password-1';
	private const NEW_PASSWORD = 'synthetic-Password-2';
	private const PARAMETERS = ['auto_explain.log_min_duration', 'auto_explain.log_nested_statements', 'auto_explain.log_format', 'auto_explain.log_parameter_max_length'];

	private static string $grant;
	private static PDO $admin;
	/** The connections made since then are the requests' */
	private static string $connectedAt;

	/** @var array<string, string> The credentials of the case that runs, by what they are */
	private array $secrets = [];

	public static function setUpBeforeClass(): void
	{
		if (!ServerLog::IsReadable())
		{
			if (getenv('VICTUAL_REQUIRE_SERVER_LOG') === '1')
			{
				self::fail('VICTUAL_REQUIRE_SERVER_LOG is set and SUITE_SERVER_LOG names no command that prints the server log');
			}

			self::markTestSkipped('SUITE_SERVER_LOG names no command that prints the server log');
		}

		parent::setUpBeforeClass();
		self::$admin = SuiteConnection::AsAdmin();
		$database = '"' . getenv('PHPUNIT_DB_NAME') . '"';
		self::$admin->exec("ALTER DATABASE $database SET session_preload_libraries = 'auto_explain'");
		// Counts the calls of each trigger function, which is what the trace of the booking is compared with
		self::$admin->exec("ALTER DATABASE $database SET track_functions = 'all'");
		$known = (int)self::$admin->query('SHOW server_version_num')->fetchColumn() >= 160000 ? self::PARAMETERS : array_slice(self::PARAMETERS, 0, 3);
		self::$grant = 'SET ON PARAMETER ' . implode(', ', $known) . ' %s "' . getenv('PGUSER') . '"';
		self::$admin->exec('GRANT ' . sprintf(self::$grant, 'TO'));

		self::AddCarelessTracePoints();
		$pdo = self::Pdo();
		$pdo->exec('INSERT INTO users (id, username, password) VALUES (' . self::ADMIN . ", 'traced-admin', 'x'), (" . self::OTHER . ", 'traced-other', 'x')");
		$pdo->exec('INSERT INTO user_permissions (user_id, permission_id) SELECT ' . self::ADMIN . ", id FROM permission_hierarchy WHERE name = 'ADMIN'");
		$pdo->exec("INSERT INTO locations (id, name) VALUES (9811, 'traced-shelf')");
		$pdo->exec("INSERT INTO quantity_units (id, name, name_plural) VALUES (9811, 'traced-unit', 'traced-units')");
		$pdo->exec("INSERT INTO products (id, name, location_id, qu_id_purchase, qu_id_stock, qu_id_consume, qu_id_price) VALUES (9811, 'traced', 9811, 9811, 9811, 9811, 9811)");
	}

	/**
	 * A trace point on a table with credentials may log keys only (ADR-0062 decision 3). These log the
	 * whole row, so they show whether tracing is off while a credential is written, and not only that
	 * nothing is there to be traced yet.
	 */
	private static function AddCarelessTracePoints(): void
	{
		$schema = self::Schema();
		$admin = SuiteConnection::AsAdmin(getenv('PHPUNIT_DB_NAME'));
		$admin->exec("CREATE FUNCTION $schema.careless_trace_point() RETURNS trigger LANGUAGE plpgsql AS \$\$
			BEGIN
				IF victual_tracing() THEN
					PERFORM victual_trace(TG_NAME, 'enter', jsonb_build_array(to_jsonb(OLD), to_jsonb(NEW)));
				END IF;
				RETURN NULL;
			END; \$\$");

		foreach (['sessions' => 'INSERT OR UPDATE OR DELETE', 'api_keys' => 'INSERT OR UPDATE OR DELETE', 'users' => 'INSERT OR UPDATE OF password OR DELETE'] as $table => $events)
		{
			$admin->exec("CREATE TRIGGER careless_$table AFTER $events ON $schema.$table FOR EACH ROW EXECUTE FUNCTION $schema.careless_trace_point()");
		}
	}

	public static function tearDownAfterClass(): void
	{
		if (isset(self::$admin))
		{
			self::$admin->exec('REVOKE ' . sprintf(self::$grant, 'FROM'));
		}

		parent::tearDownAfterClass();
	}

	protected function setUp(): void
	{
		$pdo = self::Pdo();
		$pdo->exec('DELETE FROM sessions; DELETE FROM api_keys');

		foreach ([self::ADMIN, self::OTHER] as $user)
		{
			$hash = password_hash(self::PASSWORD, PASSWORD_ARGON2ID);
			$pdo->prepare('UPDATE users SET password = ?, disabled_at = NULL WHERE id = ?')->execute([$hash, $user]);
			$this->secrets["password hash of $user"] = $hash;

			foreach (['first', 'second'] as $name)
			{
				$key = bin2hex(random_bytes(25));
				$pdo->prepare("INSERT INTO sessions (user_id, session_key, expires) VALUES (?, ?, now() + interval '1 day')")->execute([$user, SessionService::HashKey($key)]);
				$this->Add("$name session of $user", $key);
			}
		}

		$key = bin2hex(random_bytes(25));
		$pdo->prepare("INSERT INTO api_keys (id, user_id, api_key, expires) VALUES (9810, ?, ?, now() + interval '1 day')")->execute([self::ADMIN, ApiKeyService::HashKey($key)]);
		$this->Add('stored API key', $key);
		$this->secrets += ['password' => self::PASSWORD, 'new password' => self::NEW_PASSWORD];
	}

	private function Add(string $name, string $key): void
	{
		$this->secrets += [$name => $key, "digest of the $name" => hash('sha256', $key)];
	}

	private static function Send(string $mode, bool $withHeader, string $method, string $path, array $spec, bool $control = true, array $settings = []): array
	{
		$spec['headers'] = ($spec['headers'] ?? []) + ['Origin' => 'http://localhost'] + ($withHeader ? ['X-Victual-Trace' => 'on'] : []);
		$finished = Subprocess::Completed(Subprocess::run(
			[PHP_BINARY, __DIR__ . '/authstack-subprocess-helper.php', base64_encode(json_encode(['method' => $method, 'path' => $path, 'control' => $control] + $spec))],
			['VICTUAL_ROOT' => VICTUAL_ROOT_PATH, 'RBAC_TEST_SCHEMA' => self::Schema(), 'VICTUAL_DB_TRACE' => $mode] + $settings + getenv()
		));
		$response = json_decode($finished['stdout'], true);
		self::assertIsArray($response, $finished['stdout'] . $finished['stderr']);

		return $response + ['stderr' => $finished['stderr']];
	}

	/** @return string[] The names of the secrets a text holds. JSON may write a slash with a backslash before it. */
	private static function Found(string $text, array $secrets): array
	{
		$text = str_replace('\/', '/', $text);

		return array_keys(array_filter($secrets, fn (string $secret) => str_contains($text, $secret)));
	}

	private function AssertHoldsNoCredential(string $log): void
	{
		// By name: a failure may not print a credential
		$this->assertSame([], self::Found($log, $this->secrets), 'the server log holds a credential');
		$this->assertFalse(str_contains($log, '$argon2'), 'the server log holds a password hash');
	}

	/** Whether the control's line, and its plan, are in the log */
	private static function ControlOf(string $log, string $marker, int $transaction, string $when): array
	{
		$control = "$marker $transaction $when";

		return [
			preg_match('/victual_trace \{.*"object" ?: ?"control".*' . preg_quote($control) . '/', $log) === 1,
			preg_match('/"Query Text": .*' . preg_quote($control) . '/', $log) === 1
		];
	}

	// The credential cases -------------------------------------------------------------------------

	public static function Cases(): array
	{
		$operations = [
			'a password change' => ['PUT', '/api/users/' . self::ADMIN, 204, ['body' => ['username' => 'traced-admin', 'password' => self::NEW_PASSWORD, 'current_password' => self::PASSWORD]]],
			'a refused password change' => ['PUT', '/api/users/' . self::ADMIN, 400, ['body' => ['username' => 'traced-other', 'password' => self::NEW_PASSWORD, 'current_password' => self::PASSWORD]]],
			'the sessions of a user who is disabled' => ['POST', '/api/users/' . self::OTHER . '/disable', 204, []],
			'a new API key' => ['POST', '/manageapikeys/new', 200, ['headers' => ['Content-Type' => 'application/x-www-form-urlencoded'], 'rawBody' => 'description=traced']],
			'a rotated API key' => ['POST', '/manageapikeys/9810/rotate', 200, []],
			'a deleted API key' => ['DELETE', '/api/objects/api_keys/9810', 204, []],
			'a logout' => ['POST', '/logout', 302, []]
		];
		$cases = [];

		foreach ($operations as $name => $operation)
		{
			$cases["$name, traced"] = [false, ...$operation];
			$cases["$name, traced with plans"] = [true, ...$operation];
		}

		// Nobody is authenticated before it, so no plan is captured
		$cases['a login, traced'] = [false, 'POST', '/login', 302, ['headers' => ['Content-Type' => 'application/x-www-form-urlencoded'], 'rawBody' => 'username=traced-admin&password=' . self::PASSWORD], false];

		return $cases;
	}

	#[DataProvider('Cases')]
	public function testTheServerLogHoldsNoCredentialOf(bool $withPlans, string $method, string $path, int $status, array $spec, bool $withSession = true): void
	{
		if ($withSession)
		{
			$spec['cookie'] = $this->secrets['first session of ' . self::ADMIN];
		}

		$before = self::Stored();
		// "all" also traces what authentication does. The parameters are granted without the header too.
		[$response, $log] = ServerLog::During(fn () => self::Send('all', $withPlans, $method, $path, $spec));
		$this->assertSame($status, $response['status'], $response['body']);

		// Everything the case left behind, and the plaintexts it answered with
		$after = self::Stored();
		$this->assertSame($status === 400, $before === $after, 'the operation did what it answered');
		$this->secrets += array_combine(array_map(fn (string $value) => 'stored value ' . substr(hash('sha256', $value), 0, 8), $after), $after);
		preg_match_all('/\b[A-Za-z0-9]{50}\b/', $response['body'] . json_encode($response['cookies']), $answered);

		foreach ($answered[0] as $i => $value)
		{
			$this->Add("answered value $i", $value);
		}

		$this->AssertHoldsNoCredential($log);
		$this->AssertHoldsNoCredential($response['stderr']);

		// The modes were on, in the very transactions that wrote a credential, before and after they did
		$marker = $response['control']['marker'];
		$wrote = array_keys(array_filter($response['control']['transactions']));
		$this->assertNotSame([], $wrote);

		foreach ($wrote as $transaction)
		{
			$this->assertSame([true, $withPlans], self::ControlOf($log, $marker, $transaction, 'before'));

			if ($status !== 400)
			{
				$this->assertSame([true, $withPlans], self::ControlOf($log, $marker, $transaction, 'after'));
			}
		}

		if ($status === 400)
		{
			$this->assertMatchesRegularExpression('/ERROR:  duplicate key value violates unique constraint "users_username_key"/', $log);
		}
	}

	/** @return string[] Every value stored for a session, a key or a password */
	private static function Stored(): array
	{
		return self::Pdo()->query("SELECT session_key FROM sessions UNION ALL SELECT api_key FROM api_keys UNION ALL SELECT password FROM users WHERE password LIKE '$%' ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN);
	}

	/** No route ends a user's other sessions and nothing else, so the service is called. */
	#[DataProvider('Modes')]
	public function testTheServerLogHoldsNoCredentialWhenTheOtherSessionsEnd(bool $withPlans): void
	{
		$kept = $this->secrets['first session of ' . self::ADMIN];
		$raw = new \ReflectionProperty(DatabaseService::class, 'DbConnectionRaw');
		$original = $raw->getValue();
		$service = DatabaseService::GetInstance();
		$connection = new TracedTransactionsPdo('pgsql:host=' . getenv('PGHOST') . ';port=' . getenv('PGPORT') . ';dbname=' . getenv('PHPUNIT_DB_NAME'), getenv('PGUSER'), getenv('PGPASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

		if (!$withPlans)
		{
			self::$admin->exec('REVOKE ' . sprintf(self::$grant, 'FROM'));
		}

		try
		{
			$raw->setValue(null, $connection);
			$service->SetPrincipal(PrincipalReference::Session((int)self::Pdo()->query("SELECT id FROM sessions WHERE session_key = '" . SessionService::HashKey($kept) . "'")->fetchColumn()));
			(new \ReflectionProperty(RequestTrace::class, 'Requested'))->setValue(null, true);
			[, $log] = ServerLog::During(fn () => SessionService::GetInstance()->RemoveOtherSessions(self::ADMIN, $kept));
		}
		finally
		{
			$raw->setValue(null, $original);
			$service->SetPrincipal(null);
			RequestTrace::StartRequest();
			self::$admin->exec('GRANT ' . sprintf(self::$grant, 'TO'));
		}

		$this->assertSame([SessionService::HashKey($kept)], self::Pdo()->query('SELECT session_key FROM sessions WHERE user_id = ' . self::ADMIN)->fetchAll(PDO::FETCH_COLUMN));
		$this->AssertHoldsNoCredential($log);
		$this->assertSame([1 => true], $connection->Transactions);
		$this->assertSame([true, $withPlans], self::ControlOf($log, $connection->Marker, 1, 'before'));
		$this->assertSame([true, $withPlans], self::ControlOf($log, $connection->Marker, 1, 'after'));
	}

	public static function Modes(): array
	{
		return ['traced' => [false], 'traced with plans' => [true]];
	}

	/** Sampling is decided when the transaction starts, before its first password change. */
	public function testProvisioningDisablesSamplingBeforeThePasswordTransaction(): void
	{
		$database = new ProvisionedDatabase();
		try
		{
			[, $log] = ServerLog::During(fn () => $database->Provision(sampleTransactions: true));
			$this->assertTrue(str_contains($log, 'SET log_transaction_sample_rate'), 'the server sampled provisioning');
			$this->assertFalse(str_contains($log, 'throwaway-'), 'the server logged a fixture credential');
			$this->assertFalse(str_contains($log, ' PASSWORD '), 'the server logged a password change');
		}
		finally
		{
			$database->Drop();
		}
	}

	/** The search is worth something only if it finds a credential that is there. */
	public function testTheSearchFindsACredentialThatIsLogged(): void
	{
		$digest = $this->secrets['digest of the stored API key'];
		[, $log] = ServerLog::During(function () use ($digest)
		{
			$pdo = SuiteConnection::AsApplication();
			$pdo->exec("BEGIN; SELECT set_config('auto_explain.log_min_duration', '0', true), set_config('auto_explain.log_format', 'json', true)");
			$lookup = $pdo->prepare('SELECT id FROM api_keys WHERE api_key = ?', [PDO::ATTR_EMULATE_PREPARES => false]);
			$lookup->execute([$digest]);
			$pdo->exec('ROLLBACK');
		});

		$this->assertSame(['digest of the stored API key'], self::Found($log, $this->secrets));
	}

	/** "all" covers the commands too, and never captures a plan for one. */
	public function testACommandIsTracedInAllModeWithoutPlans(): void
	{
		self::Pdo()->exec("INSERT INTO stock (product_id, amount, stock_id, best_before_date, purchased_date, price, open, location_id)
			SELECT 9811, 1, 'traced-' || n, DATE '2999-12-31', DATE '2026-01-01', 1.5, 0, 9811 FROM generate_series(1, 2) AS n");

		[$finished, $log] = ServerLog::During(fn () => Subprocess::Completed(Subprocess::run([PHP_BINARY, VICTUAL_ROOT_PATH . '/bin/victual-compact-stock'], ['VICTUAL_DB_TRACE' => 'all'] + getenv())));
		$this->assertSame(0, $finished['exit'], $finished['stdout'] . $finished['stderr']);
		$this->assertMatchesRegularExpression('/victual_trace \\{"request_id" : "[0-9a-f]{32}", "object" : "retire_stock_entry_labels"/', $log);
		$this->assertStringNotContainsString('"Query Text"', $log);
		self::Pdo()->exec('DELETE FROM stock WHERE product_id = 9811');
	}

	// A booking, followed through the database ------------------------------------------------------

	/**
	 * How often PostgreSQL has called each of the application's trigger functions. This class's own is
	 * left out: it fires when authentication stamps the session, which is not traced on request, and
	 * only when the second has changed since the stamp before.
	 *
	 * @return array<string, int>
	 */
	private static function TriggerCalls(): array
	{
		$admin = SuiteConnection::AsAdmin(getenv('PHPUNIT_DB_NAME'));
		// The connection of a request writes its counts when it closes, which can be after the request's end
		$requests = $admin->prepare("SELECT count(*) FROM pg_stat_activity WHERE datname = current_database() AND backend_start > ? AND pid <> pg_backend_pid()");

		for ($attempt = 0; $attempt < 100; $attempt++)
		{
			$requests->execute([self::$connectedAt]);

			if ((int)$requests->fetchColumn() === 0)
			{
				return array_map('intval', $admin->query("SELECT f.funcname, f.calls FROM pg_stat_user_functions f JOIN pg_proc p ON p.oid = f.funcid
					WHERE p.prorettype = 'trigger'::regtype AND p.proname <> 'careless_trace_point'")->fetchAll(PDO::FETCH_KEY_PAIR));
			}

			usleep(50_000);
		}

		self::fail('the connection of a request is still open');
	}

	public function testADeferredReferenceFailureRollsBackAndCarriesTheResponseRequestId(): void
	{
		$location = (int)self::Pdo()->query("INSERT INTO locations (name) VALUES ('Original shelf') RETURNING id")->fetchColumn();
		$db = self::MigratorPdo();
		$db->exec(<<<'SQL'
			CREATE FUNCTION deferred_reference_failure() RETURNS trigger LANGUAGE plpgsql AS $$
			BEGIN
				RAISE LOG 'deferred_reference_failure request_id=%', current_setting('victual.request_id');
				RAISE EXCEPTION 'fixture diagnostic' USING ERRCODE = '23503';
			END $$;
			CREATE CONSTRAINT TRIGGER deferred_reference_failure AFTER UPDATE ON locations
			DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION deferred_reference_failure();
			SQL);
		try
		{
			[$response, $log] = ServerLog::During(fn () => self::Send('off', false, 'PUT', "/api/objects/locations/$location", [
				'cookie' => $this->secrets['first session of ' . self::ADMIN],
				'headers' => ['X-Request-Id' => 'upstream-refusal'],
				'body' => ['name' => 'Renamed shelf'],
			], false));
			$this->assertSame(400, $response['status']);
			$this->assertSame(['error_message' => 'The database rejected this request - check that every value it carries suits the field it is for'], json_decode($response['body'], true, flags: JSON_THROW_ON_ERROR));
			$requestId = $response['headers']['X-Request-Id'][0];
			$this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/D', $requestId);
			$this->assertStringContainsString('deferred_reference_failure request_id=' . $requestId, $log);
			$this->assertSame('Original shelf', self::Pdo()->query("SELECT name FROM locations WHERE id = $location")->fetchColumn());
		}
		finally
		{
			$db->exec('DROP TRIGGER deferred_reference_failure ON locations; DROP FUNCTION deferred_reference_failure()');
		}
	}

	public function testProductCreationTracesTheInsertOnlyForAnAcceptedCandidate(): void
	{
		foreach (['3.5' => 200, 'NaN' => 400] as $value => $status)
		{
			$spec = ['cookie' => $this->secrets['first session of ' . self::ADMIN], 'body' => [
				'name' => 'Traced product creation', 'location_id' => 9811, 'qu_id_purchase' => 9811, 'qu_id_stock' => 9811, 'calories' => $value
			]];
			[$response, $log] = ServerLog::During(fn () => self::Send('request', true, 'POST', '/api/objects/products', $spec, false));
			$this->assertSame($status, $response['status'], $response['body']);
			$this->AssertHoldsNoCredential($log);
			$requestId = $response['headers']['X-Request-Id'][0];
			$product = (int)self::Pdo()->query('SELECT last_value FROM products_id_seq')->fetchColumn();
			preg_match_all('/victual_trace (\{.*\})$/m', $log, $found);
			$events = [];
			foreach ($found[1] as $line)
			{
				$trace = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
				if ($trace['request_id'] === $requestId && in_array($trace['object'], ['create_product_with_numbers', 'enfore_product_nesting_level'], true))
				{
					$events[] = [$trace['object'], $trace['event'], $trace['detail']];
				}
			}
			$expected = [['create_product_with_numbers', 'enter', []]];
			if ($status === 200)
			{
				$expected[] = ['enfore_product_nesting_level', 'enter', ['id' => $product, 'op' => 'INSERT', 'table' => 'products']];
			}
			$expected[] = ['create_product_with_numbers', 'exit', ['id' => $product, 'ok' => $status === 200]];
			$this->assertSame($expected, $events);
		}
	}

	private static function ConversionEvents(array $response, string $log, string ...$objects): array
	{
		$requestId = $response['headers']['X-Request-Id'][0];
		preg_match_all('/victual_trace (\{.*\})$/m', $log, $found);
		$events = [];
		foreach ($found[1] as $line)
		{
			$trace = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
			if ($trace['request_id'] === $requestId && in_array($trace['object'], $objects, true))
			{
				$events[] = [$trace['object'], $trace['event'], $trace['detail']];
			}
		}

		return $events;
	}

	public function testConversionCreationTracesBothInsertsOnlyOnSuccess(): void
	{
		$pdo = self::Pdo();
		$unit = (int)$pdo->query("INSERT INTO quantity_units (name, name_plural) VALUES ('trace pack', 'trace packs') RETURNING id")->fetchColumn();
		$operation = 'create_quantity_unit_conversion';
		$trigger = 'qu_conversions_custom_constraint_ins';

		foreach ([
			[self::OTHER, '1e308', 403],
			[self::ADMIN, '1e308', 400],
			[self::ADMIN, 2.5, 200],
		] as [$user, $factor, $status])
		{
			$spec = ['cookie' => $this->secrets["first session of $user"], 'body' => [
				'from_qu_id' => $unit, 'to_qu_id' => 9811, 'factor' => $factor
			]];
			[$response, $log] = ServerLog::During(fn () => self::Send('all', false, 'POST', '/api/objects/quantity_unit_conversions', $spec, false));
			$this->assertSame($status, $response['status'], $response['body']);
			$this->AssertHoldsNoCredential($log);
			$expected = [];
			if ($status !== 403)
			{
				$expected[] = [$operation, 'enter', []];
				$id = (int)$pdo->query('SELECT last_value FROM quantity_unit_conversions_id_seq')->fetchColumn();
				if ($status === 200)
				{
					$id = json_decode($response['body'], true, flags: JSON_THROW_ON_ERROR)['created_object_id'];
					$inverse = (int)$pdo->query("SELECT id FROM quantity_unit_conversions WHERE from_qu_id = 9811 AND to_qu_id = $unit")->fetchColumn();
					foreach ([$id, $inverse] as $rowId)
					{
						$expected[] = [$trigger, 'enter', ['id' => $rowId, 'op' => 'INSERT', 'table' => 'quantity_unit_conversions']];
					}
				}
				$expected[] = [$operation, 'exit', ['id' => $id, 'ok' => $status === 200]];
			}
			$this->assertSame($expected, self::ConversionEvents($response, $log, $operation, $trigger));
		}
	}

	public function testRefusedConversionCreateTracesNoMutationOrUnitNames(): void
	{
		$pdo = self::Pdo();
		$ids = [];
		foreach (['first', 'second', 'third'] as $name)
		{
			$ids[] = (int)$pdo->query("INSERT INTO quantity_units (name) VALUES ('private measure $name') RETURNING id")->fetchColumn();
		}
		[$a, $b, $c] = $ids;
		$pdo->exec("INSERT INTO quantity_unit_conversions (from_qu_id, to_qu_id, factor) VALUES ($b, $c, power(2::float8, 511))");
		$spec = ['cookie' => $this->secrets['first session of ' . self::ADMIN], 'body' => [
			'from_qu_id' => $a, 'to_qu_id' => $b, 'factor' => 2.0 ** 512,
		]];
		[$response, $log] = ServerLog::During(fn () => self::Send('all', false, 'POST', '/api/objects/quantity_unit_conversions', $spec, false));
		$this->assertSame(400, $response['status'], $response['body']);
		$this->AssertHoldsNoCredential($log);
		$this->assertStringNotContainsString('private measure', $log);
		$operation = 'create_quantity_unit_conversion';
		$forward = (int)$pdo->query('SELECT last_value - 1 FROM quantity_unit_conversions_id_seq')->fetchColumn();
		$this->assertSame([
			[$operation, 'enter', []],
			[$operation, 'exit', ['id' => $forward, 'ok' => false]],
		], self::ConversionEvents($response, $log, $operation, 'qu_conversions_custom_constraint_ins'));
	}

	public function testRefusedConversionDeleteTracesNoMutationOrUnitNames(): void
	{
		$pdo = self::Pdo();
		$ids = [];
		foreach (['first', 'second', 'third'] as $name)
		{
			$ids[] = (int)$pdo->query("INSERT INTO quantity_units (name) VALUES ('unlogged tray $name') RETURNING id")->fetchColumn();
		}
		[$a, $b, $c] = $ids;
		$id = (int)$pdo->query("INSERT INTO quantity_unit_conversions (from_qu_id, to_qu_id, factor) VALUES ($a, $c, 1) RETURNING id")->fetchColumn();
		$pdo->exec("INSERT INTO quantity_unit_conversions (from_qu_id, to_qu_id, factor)
			VALUES ($b, $c, power(2::float8, 511)), ($a, $b, power(2::float8, 512))");
		$spec = ['cookie' => $this->secrets['first session of ' . self::ADMIN]];
		[$response, $log] = ServerLog::During(fn () => self::Send('all', false, 'DELETE', "/api/objects/quantity_unit_conversions/$id", $spec, false));
		$this->assertSame(400, $response['status'], $response['body']);
		$this->AssertHoldsNoCredential($log);
		$this->assertStringNotContainsString('unlogged tray', $log);
		$operation = 'delete_quantity_unit_conversion';
		$this->assertSame([
			[$operation, 'enter', ['id' => $id]],
			[$operation, 'exit', ['id' => $id, 'ok' => false]],
		], self::ConversionEvents($response, $log, $operation, 'quantity_unit_conversions_del'));
	}

	public function testConversionDeleteTracesThePairOnlyAfterAuthorization(): void
	{
		$pdo = self::Pdo();
		$unit = (int)$pdo->query("INSERT INTO quantity_units (name, name_plural) VALUES ('trace tray', 'trace trays') RETURNING id")->fetchColumn();
		$id = (int)$pdo->query("INSERT INTO quantity_unit_conversions (from_qu_id, to_qu_id, factor) VALUES ($unit, 9811, 2) RETURNING id")->fetchColumn();
		$inverse = (int)$pdo->query("SELECT id FROM quantity_unit_conversions WHERE from_qu_id = 9811 AND to_qu_id = $unit")->fetchColumn();
		$operation = 'delete_quantity_unit_conversion';
		$trigger = 'quantity_unit_conversions_del';

		foreach ([[self::OTHER, 403, []], [self::ADMIN, 204, [$id, $inverse]]] as [$user, $status, $ids])
		{
			$spec = ['cookie' => $this->secrets["first session of $user"]];
			[$response, $log] = ServerLog::During(fn () => self::Send('all', false, 'DELETE', "/api/objects/quantity_unit_conversions/$id", $spec, false));
			$this->assertSame($status, $response['status'], $response['body']);
			$this->AssertHoldsNoCredential($log);
			$expected = $ids ? [[$operation, 'enter', ['id' => $id]]] : [];
			foreach ($ids as $rowId)
			{
				$expected[] = [$trigger, 'enter', ['id' => $rowId, 'op' => 'DELETE', 'table' => 'quantity_unit_conversions']];
			}
			if ($ids)
			{
				$expected[] = [$operation, 'exit', ['id' => $id, 'ok' => true]];
			}
			$this->assertSame($expected, self::ConversionEvents($response, $log, $operation, $trigger));
		}
	}

	public function testPutChainRefusalsTraceNoMutationOrNames(): void
	{
		$pdo = self::Pdo();
		foreach (['update_conversion_factor', 'update_conversion_fields', 'move_quantity_unit_conversion'] as $operation)
		{
			$units = [];
			foreach (['a', 'b', 'c', 'd'] as $letter)
			{
				$units[] = (int)$pdo->query("INSERT INTO quantity_units (name) VALUES ('private edit $operation $letter') RETURNING id")->fetchColumn();
			}
			[$a, $b, $c, $d] = $units;
			$to = $operation === 'update_conversion_factor' ? $b : $d;
			$power = $operation === 'move_quantity_unit_conversion' ? 512 : 0;
			$pdo->exec("INSERT INTO quantity_unit_conversions (from_qu_id, to_qu_id, factor) VALUES ($b, $c, power(2::float8, 511))");
			$id = (int)$pdo->query("INSERT INTO quantity_unit_conversions (from_qu_id, to_qu_id, factor)
				VALUES ($a, $to, power(2::float8, $power)) RETURNING id")->fetchColumn();
			$fields = ['notesList' => []] + ($power === 0 ? ['factor' => 2.0 ** 512] : []) + ($to === $d ? ['to_qu_id' => $b] : []);
			$spec = ['cookie' => $this->secrets['first session of ' . self::ADMIN], 'body' => $fields];
			[$response, $log] = ServerLog::During(fn () => self::Send('all', false, 'PUT', "/api/objects/quantity_unit_conversions/$id", $spec, false));
			$this->assertSame(400, $response['status'], $response['body']);
			$this->AssertHoldsNoCredential($log);
			$this->assertStringNotContainsString('private edit', $log);
			$this->assertSame([
				[$operation, 'enter', ['id' => $id]],
				[$operation, 'exit', ['id' => $id, 'ok' => false]],
			], self::ConversionEvents($response, $log, $operation, 'qu_conversions_custom_constraint_upd', 'quantity_unit_conversions_upd'));
		}
	}

	#[TestWith(['update_conversion_factor'])]
	#[TestWith(['create_quantity_unit_conversion'])]
	#[TestWith(['apply_barcode_conversion_defaults'])]
	#[TestWith(['create_product_with_numbers'])]
	public function testRefusedBarcodeWriteTracesOnlyTheOperationsItReaches(string $operation): void
	{
		$pdo = self::Pdo();
		$units = [];
		foreach (['purchase', 'stock', 'consume', 'far'] as $name)
		{
			$units[] = (int)$pdo->query("INSERT INTO quantity_units (name) VALUES ('private barcode unit $operation $name') RETURNING id")->fetchColumn();
		}
		[$purchase, $stock, $consume, $far] = $units;
		// The product's default consume-to-stock pair connects the plugin's factor to this global edge.
		$pdo->exec("INSERT INTO quantity_unit_conversions (from_qu_id, to_qu_id, factor) VALUES ($consume, $far, 1e10)");
		$updatesDefault = $operation === 'update_conversion_factor';
		if (!$updatesDefault)
		{
			// With a large global factor, the consumption default itself overflows before the barcode.
			$global = $operation === 'apply_barcode_conversion_defaults' ? '1e300' : '1';
			$pdo->exec("INSERT INTO quantity_unit_conversions (from_qu_id, to_qu_id, factor) VALUES ($purchase, $stock, $global)");
		}
		$first = 1 + (int)$pdo->query('SELECT last_value FROM quantity_unit_conversions_id_seq')->fetchColumn();
		$invalidNumber = $operation === 'create_product_with_numbers';
		$numericField = $invalidNumber ? "'calories' => 'NaN'," : '';
		$class = 'TracedBarcodePlugin' . bin2hex(random_bytes(8));
		$directory = getenv('VICTUAL_DATAPATH') . '/plugins';
		@mkdir($directory, 0777, true);
		$file = "$directory/$class.php";
		file_put_contents($file, <<<PLUGIN
<?php
class {$class} extends \\Victual\\Helpers\\BaseBarcodeLookupPlugin
{
	public const PLUGIN_NAME = 'TracedBarcode';
	protected function ExecuteLookup(\$barcode)
	{
		return [
			'name' => 'Traced lookup product ' . \$barcode, 'location_id' => 9811,
			'qu_id_purchase' => {$purchase}, 'qu_id_stock' => {$stock}, 'qu_id_consume' => {$consume},
			{$numericField}
			'__qu_factor_purchase_to_stock' => 1e300, '__barcode' => \$barcode
		];
	}
}
PLUGIN);
		try
		{
			$spec = ['cookie' => $this->secrets['first session of ' . self::ADMIN]];
			$settings = ['VICTUAL_STOCK_BARCODE_LOOKUP_PLUGIN' => $class];
			$path = "/api/stock/barcodes/external-lookup/952952$purchase?add=true";
			[$response, $log] = ServerLog::During(fn () => self::Send('all', false, 'GET', $path, $spec, false, $settings));
		}
		finally
		{
			unlink($file);
		}
		$this->assertSame(400, $response['status'], $response['body']);
		$this->assertStringContainsString($invalidNumber ? 'The calories must be a finite number' : 'a conversion it is chained with', $response['body']);
		$this->AssertHoldsNoCredential($log);
		$this->assertFalse(str_contains($log, 'private barcode unit'), 'the server log holds a quantity unit name');

		// The product generates the purchase pair first (when needed), then the consume pair.
		$insertTrigger = 'qu_conversions_custom_constraint_ins';
		$product = (int)$pdo->query('SELECT last_value FROM products_id_seq')->fetchColumn();
		$defaults = 'apply_barcode_conversion_defaults';
		$create = 'create_quantity_unit_conversion';
		if ($invalidNumber)
		{
			$this->assertSame([
				[$operation, 'enter', []],
				[$operation, 'exit', ['id' => $product, 'ok' => false]],
			], self::ConversionEvents($response, $log, $operation, 'enfore_product_nesting_level', $defaults, $create, $insertTrigger));
			return;
		}

		$accepted = $operation !== $defaults;
		$expected = [[$defaults, 'enter', ['id' => $product]]];
		foreach ($updatesDefault ? [$first, $first + 2] : [$first] as $id)
		{
			$expected[] = [$create, 'enter', []];
			if ($accepted)
			{
				foreach ([$id, $id + 1] as $row)
				{
					$expected[] = [$insertTrigger, 'enter', ['id' => $row, 'op' => 'INSERT', 'table' => 'quantity_unit_conversions']];
				}
			}
			$expected[] = [$create, 'exit', ['id' => $id, 'ok' => $accepted]];
		}
		$expected[] = [$defaults, 'exit', ['id' => $product, 'ok' => $accepted]];
		if ($accepted)
		{
			$expected[] = ['products_default_qu_conversions_deferred', 'enter', ['id' => $product, 'op' => 'INSERT', 'table' => 'products']];
			$id = $updatesDefault ? $first : $first + 2;
			$expected[] = [$operation, 'enter', $updatesDefault ? ['id' => $id] : []];
			$expected[] = [$operation, 'exit', ['id' => $id, 'ok' => false]];
		}
		$this->assertSame($expected, self::ConversionEvents($response, $log, $defaults, $create, 'update_conversion_factor',
			'products_default_qu_conversions_ins', 'products_default_qu_conversions_deferred', $insertTrigger,
			'qu_conversions_custom_constraint_upd', 'quantity_unit_conversions_upd'));
	}

	public static function ConversionEdits(): iterable
	{
		yield 'factor alone' => ['update_conversion_factor'];
		yield 'factor and both units' => ['update_conversion_fields'];
	}

	#[DataProvider('ConversionEdits')]
	public function testConversionFactorEditTracesBothDirectionsOnlyOnSuccess(string $operation): void
	{
		$pdo = self::Pdo();
		$unit = (int)$pdo->query("INSERT INTO quantity_units (name, name_plural) VALUES ('trace box $operation', 'trace boxes $operation') RETURNING id")->fetchColumn();
		$id = (int)$pdo->query("INSERT INTO quantity_unit_conversions (from_qu_id, to_qu_id, factor) VALUES ($unit, 9811, 2) RETURNING id")->fetchColumn();
		$inverse = (int)$pdo->query("SELECT id FROM quantity_unit_conversions WHERE from_qu_id = 9811 AND to_qu_id = $unit")->fetchColumn();
		$trigger = 'qu_conversions_custom_constraint_upd';
		$after = 'quantity_unit_conversions_upd';
		$fields = $operation === 'update_conversion_fields' ? ['from_qu_id' => (string)$unit, 'to_qu_id' => '9811'] : [];
		$path = "/api/objects/quantity_unit_conversions/$id";

		foreach ([
			[self::OTHER, '1e308', 403, null],
			// The generic API filters numbers as strings, so LessQL also writes the repeated factor.
			[self::ADMIN, 2.5, 204, true],
			[self::ADMIN, 2.5, 204, true],
			[self::ADMIN, '1e308', 400, false],
		] as [$user, $factor, $status, $result])
		{
			$spec = ['cookie' => $this->secrets["first session of $user"], 'body' => $fields + ['factor' => $factor]];
			[$response, $log] = ServerLog::During(fn () => self::Send('all', false, 'PUT', $path, $spec, false));
			$this->assertSame($status, $response['status'], $response['body']);
			$this->AssertHoldsNoCredential($log);
			$events = self::ConversionEvents($response, $log, $operation, $trigger, $after);
			$expected = [];
			if ($result !== null)
			{
				$expected[] = [$operation, 'enter', ['id' => $id]];
				if ($result)
				{
					foreach ([$id, $inverse] as $rowId)
					{
						$detail = ['id' => $rowId, 'op' => 'UPDATE', 'table' => 'quantity_unit_conversions'];
						$expected[] = [$trigger, 'enter', $detail];
						$expected[] = [$after, 'enter', $detail];
					}
				}
				$expected[] = [$operation, 'exit', ['id' => $id, 'ok' => $result]];
			}
			$this->assertSame($expected, $events);
		}
	}

	public function testProductNumberEditTracesTheNestingTriggerOnlyForTheWrite(): void
	{
		foreach ([
			[['calories' => '12.5'], 204],
			[['calories' => 'NaN'], 400],
			[['description' => 'Traced product description', 'tare_weight' => '1.25'], 204],
			[['name' => 'Refused rename', 'quick_open_amount' => 'Infinity'], 400]
		] as [$fields, $status])
		{
			$spec = ['cookie' => $this->secrets['first session of ' . self::ADMIN], 'body' => $fields];
			[$response, $log] = ServerLog::During(fn () => self::Send('request', true, 'PUT', '/api/objects/products/9811', $spec, false));
			$this->assertSame($status, $response['status'], $response['body']);
			$this->AssertHoldsNoCredential($log);
			$id = $response['headers']['X-Request-Id'][0];
			preg_match_all('/victual_trace (\{.*\})$/m', $log, $found);
			$events = [];
			foreach ($found[1] as $line)
			{
				$trace = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
				if ($trace['request_id'] === $id && in_array($trace['object'], ['update_product_numbers', 'enfore_product_nesting_level'], true))
				{
					$events[] = [$trace['object'], $trace['event'], $trace['detail']];
				}
			}
			$expected = [['update_product_numbers', 'enter', ['id' => 9811]]];
			if ($status === 204)
			{
				$expected[] = ['enfore_product_nesting_level', 'enter', ['id' => 9811, 'op' => 'UPDATE', 'table' => 'products']];
			}
			$expected[] = ['update_product_numbers', 'exit', ['id' => 9811, 'ok' => $status === 204]];
			$this->assertSame($expected, $events);
		}
	}

	public function testABookingIsFollowedThroughEveryTriggerThatFired(): void
	{
		self::$connectedAt = self::Pdo()->query('SELECT clock_timestamp()::text')->fetchColumn();
		$cookie = ['cookie' => $this->secrets['first session of ' . self::ADMIN]];
		$added = self::Send('off', false, 'POST', '/api/stock/products/9811/add', $cookie + ['body' => ['amount' => 5, 'best_before_date' => '2030-01-01', 'price' => 1.5, 'transaction_type' => 'purchase']], false);
		$this->assertSame(200, $added['status'], $added['body']);
		self::Pdo()->exec("INSERT INTO labels (uid, kind, target_id) SELECT '9TRACED000000', 'stock_entry', id FROM stock WHERE product_id = 9811");
		// This connection's own counts are written only when it is asked to
		self::Pdo()->query('SELECT pg_stat_force_next_flush()');
		$before = self::TriggerCalls();

		[$response, $log] = ServerLog::During(fn () => self::Send('request', true, 'POST', '/api/stock/products/9811/consume', $cookie + ['body' => ['amount' => 5, 'transaction_type' => 'consume']], false));
		$this->assertSame(200, $response['status'], $response['body']);
		$id = $response['headers']['X-Request-Id'][0];

		preg_match_all('/victual_trace (\{.*\})$/m', $log, $found);
		$lines = array_values(array_filter(array_map(fn (string $line) => json_decode($line, true, flags: JSON_THROW_ON_ERROR), $found[1]), fn (array $line) => $line['request_id'] === $id));

		$this->assertSame([
			[1, 'set_products_default_location_if_empty_stock_log', 'INSERT', 'stock_log'],
			[1, 'stock_log_ins', 'INSERT', 'stock_log'],
			[1, 'stock_next_use_del', 'DELETE', 'stock_next_use'],
			[2, 'retire_stock_entry_labels', 'DELETE', 'stock'],
			[3, 'record_stock_label_retirement', 'UPDATE', 'labels']
		], array_map(fn (array $line) => [$line['depth'], $line['object'], $line['detail']['op'], $line['detail']['table']], $lines));
		$this->assertCount(1, array_unique(array_column($lines, 'txid')));

		// PostgreSQL's own count of the trigger functions that ran, so that one without a trace point shows
		$ran = [];

		foreach (self::TriggerCalls() as $name => $count)
		{
			if ($count > ($before[$name] ?? 0))
			{
				$ran[preg_replace('/^trg_/', '', $name)] = $count - ($before[$name] ?? 0);
			}
		}

		$traced = array_count_values(array_column($lines, 'object'));
		ksort($ran);
		ksort($traced);
		$this->assertSame($traced, $ran);

		// The host's line has the same identifier, and the plans of the booking are in the log
		$this->assertStringContainsString('INFO: Traced a request {"request_id":"' . $id . '","method":"POST"', $response['stderr']);
		$this->assertStringContainsString('"status":200,"user_id":' . self::ADMIN . ',"plan_capture":true}', $response['stderr']);
		$this->assertMatchesRegularExpression('/"Query Text": "INSERT INTO .*stock_log/', $log);
	}
}
