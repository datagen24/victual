<?php

namespace Victual\Tests\Pgsql;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Victual\Helpers\RequestIdentifier;
use Victual\Services\ApiKeyService;
use Victual\Services\Database\PrincipalNotEstablishedError;
use Victual\Services\Database\PrincipalReference;
use Victual\Services\DatabaseService;
use Victual\Services\Labels\LabelValidationException;
use Victual\Services\Labels\LabelWorkerAuthorization;
use Victual\Services\Labels\LabelWorkerCredentialService;
use Victual\Services\SessionService;
use Victual\Tests\Support\PgsqlSchemaTestCase;
use Victual\Tests\Support\ProvisionedDatabase;
use Victual\Tests\Support\RecordingPdo;
use Victual\Tests\Support\Subprocess;

/**
 * Who the host has its transactions act for (ADR-0063 decisions 2, 3 and 7, issue #1179): which stored
 * credential each way of authenticating names, when the statement is sent, and what a refusal does.
 *
 * A request's transaction leaves its row in victual_auth.principal_context, so a request is run in a
 * process of its own and the row read afterwards, by the migrating role: the application's may not.
 */
class RequestPrincipalTest extends PgsqlSchemaTestCase
{
	private const ADMIN = 9800;
	private const SESSION = 9810;
	private const KEY = 9820;
	private const WORKER = 9830;

	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();
		self::Pdo()->exec("INSERT INTO users (id, username, password) VALUES (9000, 'caller', 'x'), (" . self::ADMIN . ", 'request-principal', 'x')");
		self::Pdo()->exec('INSERT INTO user_permissions (user_id, permission_id) SELECT u.id, h.id FROM users u, permission_hierarchy h WHERE u.id = ' . self::ADMIN . " AND h.name = 'ADMIN'");
		self::Pdo()->prepare("INSERT INTO sessions (id, user_id, session_key, expires) VALUES (?, ?, ?, now() + interval '1 day')")
			->execute([self::SESSION, self::ADMIN, SessionService::HashKey('request-session')]);
		self::Pdo()->prepare("INSERT INTO api_keys (id, user_id, api_key, expires, key_type) VALUES (?, ?, ?, now() + interval '1 day', 'default')")
			->execute([self::KEY, self::ADMIN, ApiKeyService::HashKey('request-key')]);
	}

	protected function tearDown(): void
	{
		if (self::Pdo()->inTransaction())
		{
			self::Pdo()->rollBack();
		}

		DatabaseService::GetInstance()->SetPrincipal(null);
		self::MigratorPdo()->exec('DELETE FROM victual_auth.principal_context');
	}

	/** @return array<int, array<string, mixed>> Everybody a transaction has acted for since the last tearDown() */
	private static function Principals(): array
	{
		return self::MigratorPdo()->query('SELECT principal_type, user_id, subject_user_id, credential_id FROM victual_auth.principal_context ORDER BY xact_id')->fetchAll(PDO::FETCH_ASSOC);
	}

	/** One request through the whole middleware stack. */
	private static function Send(string $method, string $path, array $spec = [], array $settings = []): array
	{
		$environment = ['VICTUAL_ROOT' => VICTUAL_ROOT_PATH, 'RBAC_TEST_SCHEMA' => self::Schema()] + getenv();

		foreach ($settings as $name => $value)
		{
			$environment['VICTUAL_' . $name] = $value;
		}

		$finished = Subprocess::Completed(Subprocess::run([PHP_BINARY, __DIR__ . '/authstack-subprocess-helper.php', base64_encode(json_encode(['method' => $method, 'path' => $path] + $spec))], $environment));
		$response = json_decode($finished['stdout'], true);
		self::assertIsArray($response, $finished['stdout'] . $finished['stderr']);

		return $response;
	}

	/** A write that opens one transaction, which any administrator may do. */
	private static function CreateUser(string $username, array $spec = [], array $settings = []): array
	{
		return self::Send('POST', '/api/users', $spec + ['body' => ['username' => $username, 'password' => 'long enough for this', 'first_name' => 'A', 'last_name' => 'B']], $settings);
	}

	// Which credential ------------------------------------------------------------------------------

	public function testASessionAndAnApiKeyAreNamedByTheirRows(): void
	{
		$this->assertSame(204, self::CreateUser('by-session', ['cookie' => 'request-session', 'headers' => ['Origin' => 'http://localhost']])['status']);
		$this->assertSame([['principal_type' => 'user_session', 'user_id' => self::ADMIN, 'subject_user_id' => null, 'credential_id' => self::SESSION]], self::Principals());
		$this->tearDown();

		$this->assertSame(204, self::CreateUser('by-key', ['headers' => ['VICTUAL-API-KEY' => 'request-key']])['status']);
		$this->assertSame([['principal_type' => 'user_api_key', 'user_id' => self::ADMIN, 'subject_user_id' => null, 'credential_id' => self::KEY]], self::Principals());
	}

	/** Rotation accepts an expired key, so it never establishes a service principal. */
	public function testALabelWorkersKeyActsForTheServiceExceptWhereItIsRotated(): void
	{
		self::Pdo()->exec('INSERT INTO label_workers (id, name, configuration_mode, active) VALUES (' . self::WORKER . ", 'request-worker', 'declared', 1)");
		self::Pdo()->beginTransaction();
		$issued = (new LabelWorkerCredentialService(self::Pdo()))->IssueDeclared(self::WORKER, self::ADMIN);
		self::Pdo()->commit();
		$headers = ['headers' => ['VICTUAL-API-KEY' => $issued['credential']]];

		$response = self::Send('POST', '/api/labels/jobs/claim', $headers + ['body' => ['worker_id' => self::WORKER]]);
		$this->assertSame(200, $response['status'], $response['body']);
		[$principal] = self::Principals();
		$binding = self::Pdo()->query('SELECT id, service_account_id FROM victual_auth.service_credentials WHERE api_key_id = ' . (int)$issued['credential_id'])->fetch(PDO::FETCH_ASSOC);
		$this->assertSame(['principal_type' => 'service', 'user_id' => null, 'subject_user_id' => null, 'credential_id' => $binding['id']], $principal);
		$this->assertSame($binding['service_account_id'], self::MigratorPdo()->query('SELECT service_account_id FROM victual_auth.principal_context')->fetchColumn());
		$this->tearDown();

		$response = self::Send('POST', '/api/labels/credentials/rotate', $headers + ['body' => (object)[]]);
		$this->assertLessThan(500, $response['status'], $response['body']);
		$this->assertNotSame(401, $response['status'], $response['body']);
		$this->assertSame([], self::Principals());
	}

	public function testAWorkerLosesAPermissionBetweenAuthenticationAndItsTransaction(): void
	{
		$pdo = self::Pdo();
		$worker = (int)$pdo->query("INSERT INTO label_workers (name, configuration_mode) VALUES ('race-worker', 'declared') RETURNING id")->fetchColumn();
		$keys = new LabelWorkerCredentialService($pdo);
		$pdo->beginTransaction();
		$issued = $keys->IssueDeclared($worker, self::ADMIN);
		$pdo->commit();
		$identity = $keys->Authenticate($issued['credential']);
		$this->assertTrue(LabelWorkerAuthorization::Allows('labels-claim', $identity['leaves']));

		$database = DatabaseService::GetInstance();
		$database->SetPrincipal(PrincipalReference::Service((int)$identity['service_credential_id']));
		$pdo->exec("SELECT victual_auth.add_package_version('special-key/label-worker', 2, ARRAY['LABEL_WORKER_REGISTER'])");
		$pdo->prepare('UPDATE victual_auth.service_credentials SET version = 2 WHERE id = ?')->execute([$identity['service_credential_id']]);
		$this->expectException(LabelValidationException::class);
		$this->expectExceptionMessage('The service package does not allow this operation');
		$database->InTransaction(fn () => (new LabelWorkerAuthorization($pdo))->Authorize('labels-claim', $worker));
	}

	/** Neither presents a credential of its own, so the host keeps a session for the user, one of each kind. */
	public function testAProxyUserAndTheDefaultUserActThroughAHostKeptSession(): void
	{
		$proxy = ['AUTH_CLASS' => 'Victual\\Middleware\\Auth\\ReverseProxyAuthMiddleware', 'REVERSE_PROXY_AUTH_USE_ENV' => 'true'];

		foreach (['by-proxy-1', 'by-proxy-2'] as $username)
		{
			$response = self::CreateUser($username, ['server' => ['REMOTE_USER' => 'request-principal']], $proxy);
			$this->assertSame(204, $response['status'], $response['body']);
			$this->assertSame([], $response['cookies']);
		}

		$first = (int)self::Pdo()->query('SELECT min(id) FROM users')->fetchColumn();

		foreach (['by-default-1', 'by-default-2'] as $username)
		{
			$response = self::CreateUser($username, [], ['DISABLE_AUTH' => 'true']);
			$this->assertSame(204, $response['status'], $response['body']);
		}

		$kept = self::Pdo()->query("SELECT origin, user_id, id FROM sessions WHERE origin <> 'login' ORDER BY origin")->fetchAll(PDO::FETCH_NUM);
		$this->assertSame([['default_user', $first], ['reverse_proxy', self::ADMIN]], array_map(fn ($row) => [$row[0], $row[1]], $kept));

		$expected = fn (array $row) => ['principal_type' => 'user_session', 'user_id' => $row[1], 'subject_user_id' => null, 'credential_id' => $row[2]];
		$this->assertSame([$expected($kept[1]), $expected($kept[1]), $expected($kept[0]), $expected($kept[0])], self::Principals());
	}

	/** Changing a password ends the user's logins. The row the host keeps is none, and the request may be acting through it. */
	public function testEndingAUsersSessionsLeavesTheOneTheHostKeeps(): void
	{
		self::Pdo()->exec("INSERT INTO users (id, username, password) VALUES (9801, 'request-ended', 'x')");
		self::Pdo()->exec("INSERT INTO sessions (user_id, session_key, expires) VALUES (9801, 'ended-1', now() + interval '1 day')");
		$kept = SessionService::GetInstance()->GetHostSessionId(9801, SessionService::ORIGIN_REVERSE_PROXY);

		SessionService::GetInstance()->RemoveOtherSessions(9801);

		$this->assertSame([$kept], self::Pdo()->query('SELECT id FROM sessions WHERE user_id = 9801')->fetchAll(PDO::FETCH_COLUMN));
		$this->assertSame($kept, SessionService::GetInstance()->GetHostSessionId(9801, SessionService::ORIGIN_REVERSE_PROXY));
	}

	/**
	 * ADR-0062 decision 2: writes that no handler puts in a transaction, and those that make one for
	 * a whole list. Each is one transaction acting for the caller.
	 */
	public function testEveryKindOfWriteIsOneTransactionOfTheCaller(): void
	{
		self::MigratorPdo()->exec("INSERT INTO locations (id, name) VALUES (9801, 'write-shelf'), (9802, 'write-box')");
		self::MigratorPdo()->exec("INSERT INTO quantity_units (id, name, name_plural) VALUES (9801, 'write-unit', 'write-units')");
		self::MigratorPdo()->exec("INSERT INTO products (id, name, location_id, qu_id_purchase, qu_id_stock, qu_id_consume, qu_id_price, min_stock_amount) SELECT 9800 + n, 'write-' || n, 9801, 9801, 9801, 9801, 9801, n FROM generate_series(1, 2) n");
		self::MigratorPdo()->exec("INSERT INTO recipes (id, name) VALUES (9801, 'write-recipe')");
		self::MigratorPdo()->exec('INSERT INTO recipes_pos (recipe_id, product_id, amount, qu_id) VALUES (9801, 9801, 3, 9801), (9801, 9802, 3, 9801)');
		self::MigratorPdo()->exec("INSERT INTO tasks (id, name) VALUES (9801, 'write-task')");
		self::MigratorPdo()->exec("INSERT INTO chores (id, name, period_type, assignment_type, assignment_config) VALUES (9801, 'write-chore-1', 'daily', 'in-alphabetical-order', '" . self::ADMIN . "'), (9802, 'write-chore-2', 'daily', 'in-alphabetical-order', '" . self::ADMIN . "')");
		self::Pdo()->prepare("INSERT INTO sessions (id, user_id, session_key, expires) VALUES (9811, ?, ?, now() + interval '1 day')")->execute([self::ADMIN, SessionService::HashKey('request-logout')]);

		$writes = [
			['DELETE', '/api/objects/locations/9802', null, "SELECT count(*) = 0 FROM locations WHERE id = 9802"],
			['POST', '/api/tasks/9801/complete', (object)[], 'SELECT done = 1 FROM tasks WHERE id = 9801'],
			['POST', '/api/tasks/9801/undo', null, 'SELECT done = 0 FROM tasks WHERE id = 9801'],
			['PUT', '/api/user/settings/write_probe', ['value' => '1'], "SELECT count(*) = 1 FROM user_settings WHERE key = 'write_probe'"],
			['DELETE', '/api/user/settings/write_probe', null, "SELECT count(*) = 0 FROM user_settings WHERE key = 'write_probe'"],
			['POST', '/api/stock/shoppinglist/add-missing-products', null, 'SELECT count(*) = 2 FROM shopping_list'],
			['POST', '/api/stock/shoppinglist/clear', null, 'SELECT count(*) = 0 FROM shopping_list'],
			['POST', '/api/recipes/9801/add-not-fulfilled-products-to-shoppinglist', null, 'SELECT count(*) = 2 FROM shopping_list'],
			['POST', '/api/chores/executions/calculate-next-assignments', null, 'SELECT count(*) = 2 FROM chores WHERE next_execution_assigned_to_user_id = ' . self::ADMIN],
			['POST', '/logout', null, 'SELECT count(*) = 0 FROM sessions WHERE id = 9811']
		];

		foreach ($writes as [$method, $path, $body, $done])
		{
			$isLogout = $path === '/logout';
			$response = self::Send($method, $path, ['cookie' => $isLogout ? 'request-logout' : 'request-session', 'headers' => ['Origin' => 'http://localhost']] + ($body === null ? [] : ['body' => $body]));

			$this->assertLessThan(400, $response['status'], $path . ': ' . $response['body']);
			$this->assertTrue(self::Pdo()->query($done)->fetchColumn(), $path . ' did not write');
			$this->assertSame([['principal_type' => 'user_session', 'user_id' => self::ADMIN, 'subject_user_id' => null, 'credential_id' => $isLogout ? 9811 : self::SESSION]], self::Principals(), $path);
			self::MigratorPdo()->exec('DELETE FROM victual_auth.principal_context');
		}
	}

	/** Nobody is authenticated while they log in, and a login writes. */
	public function testARequestNobodyIsAuthenticatedForEstablishesNothing(): void
	{
		$this->assertSame(401, self::CreateUser('by-nobody')['status']);
		$this->assertSame(302, self::Send('POST', '/login', ['body' => ['username' => 'request-principal', 'password' => 'wrong']])['status']);
		$this->assertSame([], self::Principals());
	}

	// When ------------------------------------------------------------------------------------------

	public function testItIsTheFirstStatementAfterBeginAndIsSentOncePerTransaction(): void
	{
		$service = DatabaseService::GetInstance();
		$raw = new \ReflectionProperty(DatabaseService::class, 'DbConnectionRaw');
		$connection = $raw->getValue();
		$recording = new RecordingPdo('pgsql:host=' . getenv('PGHOST') . ';port=' . getenv('PGPORT') . ';dbname=' . getenv('PHPUNIT_DB_NAME'), getenv('PGUSER'), getenv('PGPASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
		$raw->setValue(null, $recording);

		try
		{
			$work = fn () => $service->InTransaction(fn () => $service->ExecuteDbQuery('SELECT 1 AS inner_work'));
			$identifier = "SELECT set_config('victual.request_id', ?, true), set_config('application_name', ?, true)";

			$service->InTransaction($work);
			$this->assertSame(['BEGIN', $identifier], array_slice($recording->Statements, 0, 2));
			$this->assertStringNotContainsString('establish_', implode("\n", $recording->Statements));

			$service->SetPrincipal(PrincipalReference::Session(self::SESSION));

			for ($transaction = 0; $transaction < 2; $transaction++)
			{
				$recording->Statements = [];
				$service->InTransaction($work);
				$this->assertSame(['BEGIN', $identifier . ', victual_auth.establish_session(?)'], array_slice($recording->Statements, 0, 2));
				$this->assertCount(1, preg_grep('/establish_|set_config/', $recording->Statements));
				$this->assertNotEmpty(preg_grep('/inner_work/', $recording->Statements));
			}
		}
		finally
		{
			$raw->setValue(null, $connection);
		}
	}

	/** ADR-0062 decision 2: nobody has to be known for it, and a savepoint does not remove it. */
	public function testEveryTransactionNamesTheRequestAndNothingOutsideOneDoes(): void
	{
		$service = DatabaseService::GetInstance();
		$read = fn (): array => array_map('strval', self::Pdo()->query("SELECT current_setting('victual.request_id', true), current_setting('application_name')")->fetch(PDO::FETCH_NUM));
		$before = $read();

		foreach ([null, PrincipalReference::Session(self::SESSION)] as $principal)
		{
			$service->SetPrincipal($principal);
			RequestIdentifier::StartRequest();
			$id = RequestIdentifier::Current();

			$service->InTransaction(function () use ($read, $id)
			{
				$this->assertSame([$id, 'victual/' . $id], $read());
				self::Pdo()->exec("SAVEPOINT s; SELECT set_config('victual.request_id', 'other', true); ROLLBACK TO SAVEPOINT s");
				$this->assertSame([$id, 'victual/' . $id], $read());
			});

			$this->assertSame(['', $before[1]], $read());
		}
	}

	public function testAPrologueThatFailsLeavesNoTransactionOpen(): void
	{
		$pdo = new class('pgsql:host=' . getenv('PGHOST') . ';port=' . getenv('PGPORT') . ';dbname=' . getenv('PHPUNIT_DB_NAME'), getenv('PGUSER'), getenv('PGPASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]) extends PDO
		{
			public function prepare(string $query, array $options = []): \PDOStatement|false
			{
				return parent::prepare('SELECT 1/0', $options);
			}
		};

		foreach ([[null, \PDOException::class], [PrincipalReference::Session(self::SESSION), PrincipalNotEstablishedError::class]] as [$principal, $expected])
		{
			try
			{
				DatabaseService::GetInstance()->GetDialect()->BeginTransaction($pdo, $principal);
				$this->fail('the prologue did not fail');
			}
			catch (\PDOException | PrincipalNotEstablishedError $ex)
			{
				$this->assertInstanceOf($expected, $ex);
			}

			$this->assertFalse($pdo->inTransaction());
		}
	}

	/** A transaction opened any other way would be missing from a trace. */
	public function testNothingElseOpensATransaction(): void
	{
		$found = [];

		foreach (['bin', 'controllers', 'helpers', 'middleware', 'plugins', 'services'] as $directory)
		{
			foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(__DIR__ . '/../../' . $directory, \FilesystemIterator::SKIP_DOTS)) as $file)
			{
				foreach (preg_grep('/->beginTransaction\(|[\'"](BEGIN|START TRANSACTION)\b/', file($file->getPathname()) ?: []) as $line)
				{
					if (!preg_match('#^\s*(\*|//)#', $line))
					{
						$found[] = $directory . '/' . $file->getFilename() . ': ' . trim($line);
					}
				}
			}
		}

		sort($found);
		$this->assertSame(['services/DatabaseDialect.php: $pdo->beginTransaction();', 'services/DatabaseImporter.php: $this->Source->beginTransaction();'], $found);
	}

	/** What is published after the answer is the application's doing, and the caller may have logged out. */
	public function testThePublishesAtTheEndOfARequestActForNobody(): void
	{
		$service = DatabaseService::GetInstance();
		$service->SetPrincipal(PrincipalReference::Session(self::SESSION));
		(new \ReflectionMethod($service, 'RunRequestEndPublishes'))->invoke($service);
		$service->InTransaction(fn () => $service->ExecuteDbQuery('SELECT 1'));

		$this->assertSame([], self::Principals());
	}

	// A refusal --------------------------------------------------------------------------------------

	public function testPrincipalErrorsClassifyTheFiveDatabaseCodesWithoutUsingTheirDiagnostic(): void
	{
		foreach (['VC001' => 500, 'VC002' => 500, 'VC003' => 500, 'VC004' => 401, 'VC005' => 500] as $code => $status)
		{
			try
			{
				self::Pdo()->exec("DO \$\$ BEGIN RAISE EXCEPTION 'fixture diagnostic' USING ERRCODE = '$code'; END \$\$");
				$this->fail("expected $code");
			}
			catch (\PDOException $cause)
			{
				$error = new PrincipalNotEstablishedError($cause);
				$this->assertSame($status, $error->HttpStatus(), $code);
				$this->assertSame($status === 401 ? 'Unauthorized' : 'The database did not accept who this request acts for', $error->getMessage());
			}
		}
	}

	public static function RefusedCredentials(): array
	{
		return [
			'a session that is gone' => [PrincipalReference::Session(999999), 401],
			'a service credential that is gone' => [PrincipalReference::Service(999999), 401],
			'an API key that is gone' => [PrincipalReference::ApiKey(999999), 401]
		];
	}

	#[DataProvider('RefusedCredentials')]
	public function testNothingRunsAfterARefusalAndTheNextTransactionIsRefusedToo(PrincipalReference $credential, int $status): void
	{
		$service = DatabaseService::GetInstance();
		$service->SetPrincipal($credential);

		for ($attempt = 0; $attempt < 2; $attempt++)
		{
			try
			{
				$service->InTransaction(fn () => $this->fail('the work ran'));
			}
			catch (PrincipalNotEstablishedError $ex)
			{
				$this->assertSame($status, $ex->HttpStatus());
			}

			$this->assertFalse(self::Pdo()->inTransaction());
		}

		$this->assertSame([], self::Principals());
	}

	/** Any other reason is the deployment's fault. Here the login may not call the function at all. */
	public function testARefusalOfTheLoginIsAServerError(): void
	{
		$service = DatabaseService::GetInstance();
		$raw = new \ReflectionProperty(DatabaseService::class, 'DbConnectionRaw');
		$connection = $raw->getValue();
		$raw->setValue(null, self::MigratorPdo());
		$service->SetPrincipal(PrincipalReference::Session(self::SESSION));

		try
		{
			$service->InTransaction(fn () => $this->fail('the work ran'));
		}
		catch (PrincipalNotEstablishedError $ex)
		{
			$this->assertSame(500, $ex->HttpStatus());
			$this->assertSame('42501', $ex->getPrevious()->getCode());
			$this->assertStringNotContainsString((string)getenv('SUITE_MIGRATE_USER'), $ex->getMessage());
		}
		finally
		{
			$raw->setValue(null, $connection);
		}
	}

	/**
	 * Through a controller, which answers 400 to every \Exception. Authentication lets the default user
	 * through when it is disabled and the database does not, which stands for a credential that ends
	 * between the two.
	 */
	public function testARefusalEndsTheRequestWith401(): void
	{
		self::Pdo()->exec('UPDATE users SET disabled_at = now() WHERE id = (SELECT min(id) FROM users)');

		try
		{
			$response = self::CreateUser('by-disabled', [], ['DISABLE_AUTH' => 'true']);
		}
		finally
		{
			self::Pdo()->exec('UPDATE users SET disabled_at = NULL WHERE id = (SELECT min(id) FROM users)');
		}

		$this->assertSame(401, $response['status'], $response['body']);
		$this->assertSame(['error_message' => 'Unauthorized'], json_decode($response['body'], true, flags: JSON_THROW_ON_ERROR));
		$this->assertSame(0, self::Pdo()->query("SELECT count(*) FROM users WHERE username = 'by-disabled'")->fetchColumn());
	}

	public function testEstablishingTheSessionTwiceEndsTheRequestWith500(): void
	{
		$migrator = self::MigratorPdo();
		$session = self::SESSION;
		try
		{
			// The first principal row is visible to the second establishment in the same transaction.
			$migrator->exec("CREATE FUNCTION victual_auth.test_establish_session_again() RETURNS trigger
				LANGUAGE plpgsql AS \$\$ BEGIN
					PERFORM victual_auth.establish_session(NEW.credential_id);
					RETURN NEW;
				END \$\$;
				CREATE TRIGGER test_establish_session_again AFTER INSERT ON victual_auth.principal_context
				FOR EACH ROW WHEN (NEW.principal_type = 'user_session' AND NEW.credential_id = $session)
				EXECUTE FUNCTION victual_auth.test_establish_session_again()");
			try
			{
				self::Pdo()->query("SELECT victual_auth.establish_session($session)");
				$this->fail('A second establishment of the session succeeded');
			}
			catch (\PDOException $exception)
			{
				$this->assertSame('VC002', $exception->errorInfo[0]);
			}

			$response = self::CreateUser('by-repeated-session', ['cookie' => 'request-session', 'headers' => ['Origin' => 'http://localhost']]);
			$this->assertSame(500, $response['status'], $response['body']);
			$this->assertSame(['error_message' => 'The database did not accept who this request acts for'], json_decode($response['body'], true, flags: JSON_THROW_ON_ERROR));
			$this->assertSame(0, self::Pdo()->query("SELECT count(*) FROM users WHERE username = 'by-repeated-session'")->fetchColumn());
			$this->assertSame([], self::Principals());
		}
		finally
		{
			$migrator->exec('DROP TRIGGER IF EXISTS test_establish_session_again ON victual_auth.principal_context;
				DROP FUNCTION IF EXISTS victual_auth.test_establish_session_again()');
		}
	}

	// The login the application connects as ---------------------------------------------------------

	public function testOnlyTheApplicationsOwnLoginIsServedAndMaintenanceRemovesWhatRequestsLeft(): void
	{
		$database = new ProvisionedDatabase();

		try
		{
			[$exit, $output] = $database->Migrate();
			$this->assertSame(0, $exit, $output);
			[$app, $migrate] = [$database->Roles->Get('app'), $database->Roles->Get('migrate')];

			$ask = function (string $purpose, array $settings = [], array $connection = [], string $path = '/login') use ($database): array
			{
				$role = $database->Roles->Get($purpose);
				[$exit, $output] = $database->Run([__DIR__ . '/authstack-subprocess-helper.php', base64_encode(json_encode(['method' => 'GET', 'path' => $path]))], $purpose, $settings + $connection
					+ ['PGUSER' => $role, 'PGPASSWORD' => 'throwaway-' . $purpose, 'PHPUNIT_DB_NAME' => $database->Name, 'RBAC_TEST_SCHEMA' => 'public', 'VICTUAL_DATAPATH' => (string)getenv('VICTUAL_DATAPATH')]);
				$this->assertSame(0, $exit, $output);
				$this->assertSame(1, preg_match('/\{"status".*"cookies":\[.*?\]\}/s', $output, $answer), $output);
				$response = json_decode($answer[0], true);

				return [$response['status'], $response['body'], $output];
			};
			$refused = function (array $answer, string $cause, string $login, string $expected)
			{
				[$status, $body, $output] = $answer;
				$this->assertSame(503, $status, $body);
				$this->assertStringContainsString($cause, $body);
				$this->assertStringNotContainsString($login, $body, 'the names are for the log, not for whoever asked');
				$this->assertStringContainsString('It connected as "' . $login . '" and the application\'s login is "' . $expected . '"', $output);
			};

			$this->assertSame(200, $ask('app')[0]);
			$refused($ask('migrate'), 'can write the table that says who a request acts for', $migrate, $app);

			$superuser = (string)getenv('SUITE_ADMIN_USER');
			$refused($ask('app', [], ['PGUSER' => $superuser, 'PGPASSWORD' => (string)getenv('SUITE_ADMIN_PASSWORD')]), 'has SUPERUSER', $superuser, $app);

			// Every other page asks less about the login, and still knows these two.
			$refused($ask('migrate', [], [], '/stockoverview'), 'is not the one configured for the application', $migrate, $app);
			$refused($ask('app', [], ['PGUSER' => $superuser, 'PGPASSWORD' => (string)getenv('SUITE_ADMIN_PASSWORD')], '/stockoverview'), 'has SUPERUSER', $superuser, $app);

			$database->AsAdmin()->exec('ALTER ROLE "' . $app . '" BYPASSRLS');
			$refused($ask('app'), 'has BYPASSRLS', $app, $app);
			$database->AsAdmin()->exec('ALTER ROLE "' . $app . '" NOBYPASSRLS');

			// A name given for the one role, right and wrong.
			$this->assertSame(200, $ask('app', ['VICTUAL_DB_ROLE_APP' => $app, 'VICTUAL_DB_ROLE_PREFIX' => 'elsewhere_'])[0]);
			$refused($ask('app', ['VICTUAL_DB_ROLE_APP' => 'somebody_else']), 'is not the one configured for the application', $app, 'somebody_else');

			// Maintenance, as the application. The transaction that still runs keeps its row.
			$database->AsAdmin()->exec("INSERT INTO sessions (id, user_id, session_key, expires) SELECT 9900, min(id), 'maintenance', now() + interval '1 day' FROM users");
			$finished = $database->AsRole('app');
			$finished->beginTransaction();
			$finished->query('SELECT victual_auth.establish_session(9900)');
			$finished->commit();
			$running = $database->AsRole('app');
			$running->beginTransaction();
			$running->query('SELECT victual_auth.establish_session(9900)');

			$removed = 0;

			// It keeps what is newer than any transaction still running on the server, and other databases on it can have some.
			for ($deadline = microtime(true) + 60; $removed === 0 && microtime(true) < $deadline; usleep(100000))
			{
				[$exit, $output] = $database->Run([VICTUAL_ROOT_PATH . '/bin/victual-maintenance'], 'app');
				$this->assertSame(0, $exit, $output);
				$this->assertSame(1, preg_match('/^Removed (\d+) row/m', $output, $matches), $output);
				$removed = (int)$matches[1];
			}

			$this->assertSame(1, $removed);
			$this->assertIsInt($running->query('SELECT user_id FROM victual_auth.current_principal()')->fetchColumn());
			$running->commit();

			[$exit, $output] = $database->Run([VICTUAL_ROOT_PATH . '/bin/victual-maintenance'], 'app', ['VICTUAL_DB_PASSWORD' => 'wrong', 'VICTUAL_DB_NAME' => 'victual_no_such_database']);
			$this->assertSame(1, $exit);
			$this->assertStringContainsString('Maintenance failed: ', $output);
			unset($finished, $running);
		}
		finally
		{
			$database->Drop();
		}
	}
}
