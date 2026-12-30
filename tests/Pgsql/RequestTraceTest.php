<?php

namespace Victual\Tests\Pgsql;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Victual\Helpers\RequestTrace;
use Victual\Services\ApiKeyService;
use Victual\Services\DatabaseService;
use Victual\Services\SessionService;
use Victual\Tests\Support\PgsqlSchemaTestCase;
use Victual\Tests\Support\ServerLog;
use Victual\Tests\Support\Subprocess;
use Victual\Tests\Support\SuiteConnection;

/**
 * Who can have a request traced, what the host logs about it, and what a traced transaction sets
 * (ADR-0062 decisions 4, 5 and 7, issue #1158). TracedCredentialsTest reads what reaches the server's log.
 */
class RequestTraceTest extends PgsqlSchemaTestCase
{
	private const ADMIN = 9800;
	private const READER = 9801;
	private const PARAMETERS = ['auto_explain.log_min_duration', 'auto_explain.log_nested_statements', 'auto_explain.log_format', 'auto_explain.log_parameter_max_length'];

	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();
		$pdo = self::Pdo();
		$pdo->exec('INSERT INTO users (id, username, password) VALUES (' . self::ADMIN . ", 'trace-admin', 'x'), (" . self::READER . ", 'trace-reader', 'x')");
		$pdo->exec('INSERT INTO user_permissions (user_id, permission_id) SELECT ' . self::ADMIN . ", id FROM permission_hierarchy WHERE name = 'ADMIN' UNION ALL SELECT " . self::READER . ", id FROM permission_hierarchy WHERE name = 'STOCK_VIEW'");
		$key = $pdo->prepare("INSERT INTO api_keys (user_id, api_key, expires, key_type) VALUES (?, ?, now() + interval '1 day', ?)");
		$key->execute([self::ADMIN, ApiKeyService::HashKey('trace-admin-key'), 'default']);
		$key->execute([self::READER, ApiKeyService::HashKey('trace-reader-key'), 'default']);
		$key->execute([self::ADMIN, 'trace-calendar-key', ApiKeyService::API_KEY_TYPE_SPECIAL_PURPOSE_CALENDAR_ICAL]);
		$pdo->prepare("INSERT INTO sessions (user_id, session_key, expires) VALUES (?, ?, now() + interval '1 day')")->execute([self::ADMIN, SessionService::HashKey('trace-session')]);
	}

	protected function tearDown(): void
	{
		RequestTrace::StartRequest();

		if (self::Pdo()->inTransaction())
		{
			self::Pdo()->rollBack();
		}
	}

	/** @return array{0: array<string, mixed>, 1: array<string, array<string, mixed>>} The response, and the host's log lines about tracing by their message */
	private static function Send(string $mode, string $method, string $path, array $spec): array
	{
		$finished = Subprocess::Completed(Subprocess::run(
			[PHP_BINARY, __DIR__ . '/authstack-subprocess-helper.php', base64_encode(json_encode(['method' => $method, 'path' => $path] + $spec))],
			['VICTUAL_ROOT' => VICTUAL_ROOT_PATH, 'RBAC_TEST_SCHEMA' => self::Schema(), 'VICTUAL_DB_TRACE' => $mode] + getenv()
		));
		$response = json_decode($finished['stdout'], true);
		self::assertIsArray($response, $finished['stdout'] . $finished['stderr']);
		preg_match_all('/^\[[^]]+\] \w+: ([^{]+?) (\{.*\})$/m', $finished['stderr'], $lines);

		return [$response, array_combine($lines[1], array_map(fn (string $json) => json_decode($json, true, flags: JSON_THROW_ON_ERROR), $lines[2]))];
	}

	// Who ------------------------------------------------------------------------------------------

	public static function Callers(): array
	{
		return [
			'an administrator\'s session' => [['cookie' => 'trace-session'], '/api/stock', self::ADMIN, true],
			'an administrator\'s key' => [['headers' => ['VICTUAL-API-KEY' => 'trace-admin-key']], '/api/stock', self::ADMIN, true],
			'a page' => [['cookie' => 'trace-session'], '/stockoverview', self::ADMIN, true],
			'another user\'s key' => [['headers' => ['VICTUAL-API-KEY' => 'trace-reader-key']], '/api/stock', self::READER, false],
			'an administrator\'s calendar key' => [[], '/api/calendar/ical?secret=trace-calendar-key', self::ADMIN, false],
			'nobody' => [[], '/api/stock', null, false],
			'the login form' => [[], '/login', null, false]
		];
	}

	#[DataProvider('Callers')]
	public function testOnlyACredentialThatHoldsAdminIsHeard(array $spec, string $path, ?int $userId, bool $isHeard): void
	{
		$asked = $spec;
		$asked['headers']['X-Victual-Trace'] = 'on';

		[$plain, $plainLines] = self::Send('request', 'GET', $path, $spec);
		[$answer, $lines] = self::Send('request', 'GET', $path, $asked);
		[$switchedOff, $offLines] = self::Send('off', 'GET', $path, $asked);

		$this->assertSame([], $plainLines);
		$who = ['request_id' => $answer['headers']['X-Request-Id'][0], 'user_id' => $userId];
		$ignored = 'Ignored a request to trace, which needs DB_TRACE and an administrator';

		if ($isHeard)
		{
			$this->assertSame(['Traced a request' => ['request_id' => $who['request_id'], 'method' => 'GET', 'path' => $path, 'status' => 200, 'user_id' => $userId, 'plan_capture' => false]], $lines);
		}
		else
		{
			$this->assertSame([$ignored => $who], $lines);
		}

		$this->assertSame([$ignored => ['request_id' => $switchedOff['headers']['X-Request-Id'][0], 'user_id' => $userId]], $offLines);

		// The answer is the same in every case. The generated times in a page and a calendar are not compared.
		foreach ([$answer, $switchedOff] as $other)
		{
			$this->assertSame($plain['status'], $other['status']);
			$this->assertSame(array_keys($plain['headers']), array_keys($other['headers']));

			if (str_starts_with($path, '/api/stock'))
			{
				$this->assertSame($plain['body'], $other['body']);
			}
		}
	}

	/** auto_explain is not loaded in this database, and a write has a transaction to miss it in. */
	public function testAPlanThatCouldNotBeCapturedIsReportedOnce(): void
	{
		[$response, $lines] = self::Send('request', 'PUT', '/api/user/settings/trace_probe', ['headers' => ['VICTUAL-API-KEY' => 'trace-admin-key', 'X-Victual-Trace' => 'on'], 'body' => ['value' => '1']]);

		$this->assertSame(204, $response['status'], $response['body']);
		$this->assertSame(['Plan capture was unavailable: auto_explain is not loaded, or not every parameter it needs is granted', 'Traced a request'], array_keys($lines));
	}

	public function testOnlyTheValueOnIsARequest(): void
	{
		$this->assertSame([], self::Send('request', 'GET', '/api/stock', ['headers' => ['VICTUAL-API-KEY' => 'trace-admin-key', 'X-Victual-Trace' => 'true']])[1]);
	}

	public function testLocationDeleteTracesSuccessAndStockRefusalWithTheRequestId(): void
	{
		if (!ServerLog::IsReadable())
		{
			self::markTestSkipped('SUITE_SERVER_LOG is required to read the SQL trace');
		}

		$pdo = self::Pdo();
		$pdo->exec("INSERT INTO locations (id, name) VALUES (9821, 'Traced location'), (9822, 'Traced stock location');
			INSERT INTO products (id, name, location_id, qu_id_purchase, qu_id_stock) VALUES (9821, 'Trace stock', 9822, 2, 2);
			INSERT INTO stock (product_id, amount, stock_id, location_id) VALUES (9821, 0, 'trace-delete', 9822)");
		foreach ([['request', 9821, 204], ['all', 9822, 400], ['off', 9822, 400]] as [$mode, $id, $status])
		{
			$headers = ['VICTUAL-API-KEY' => 'trace-admin-key'];
			if ($mode === 'request')
			{
				$headers['X-Victual-Trace'] = 'on';
			}
			[[$response], $log] = ServerLog::During(fn () => self::Send($mode, 'DELETE', "/api/objects/locations/$id", ['headers' => $headers]));
			self::assertSame($status, $response['status'], $response['body']);
			$requestId = $response['headers']['X-Request-Id'][0];
			$events = self::OperationEvents($log, $requestId, 'delete_location');
			self::assertSame($mode === 'off' ? [] : [['enter', ['id' => $id]], ['exit', ['id' => $id, 'ok' => $status === 204]]], $events);
		}
	}

	public function testRefillOrderTracesOnlyTheRequestedOperationWithItsRequestId(): void
	{
		if (!ServerLog::IsReadable())
		{
			self::markTestSkipped('SUITE_SERVER_LOG is required to read the SQL trace');
		}

		$id = (int)self::Pdo()->query('INSERT INTO consumption_recipes (owner_user_id, name) VALUES ('
			. self::ADMIN . ", 'Private trace fixture') RETURNING id")->fetchColumn();
		foreach ([['request', 201], ['all', 409], ['off', 409]] as [$mode, $status])
		{
			$headers = ['VICTUAL-API-KEY' => 'trace-admin-key'];
			if ($mode === 'request')
			{
				$headers['X-Victual-Trace'] = 'on';
			}
			[[$response], $log] = ServerLog::During(fn () => self::Send($mode, 'POST', "/api/consumption/recipes/$id/refill/orders",
				['headers' => $headers, 'body' => ['ordered_on' => '2026-03-13']]));
			self::assertSame($status, $response['status'], $response['body']);
			$events = self::OperationEvents($log, $response['headers']['X-Request-Id'][0], 'record_refill_order');
			self::assertSame($mode === 'off' ? [] : [['enter', ['id' => $id]], ['exit', ['id' => $id, 'ok' => $status === 201]]], $events);
		}
	}

	public function testRefillDateTracesDoNotIncludeDatesOrRecipeNames(): void
	{
		if (!ServerLog::IsReadable())
		{
			self::markTestSkipped('SUITE_SERVER_LOG is required to read the SQL trace');
		}

		$pdo = self::Pdo();
		$id = (int)$pdo->query('INSERT INTO consumption_recipes (owner_user_id, name) VALUES ('
			. self::ADMIN . ", 'Private schedule') RETURNING id")->fetchColumn();
		$pdo->exec("INSERT INTO consumption_refill_fills (recipe_id, filled_on) VALUES ($id, '2026-03-01')");
		foreach (['request' => '2026-03-13', 'all' => null, 'off' => '2026-03-14'] as $mode => $date)
		{
			$headers = ['VICTUAL-API-KEY' => 'trace-admin-key'];
			if ($mode === 'request')
			{
				$headers['X-Victual-Trace'] = 'on';
			}
			[[$response], $log] = ServerLog::During(fn () => self::Send($mode, 'PUT', "/api/consumption/recipes/$id/refill",
				['headers' => $headers, 'body' => ['explicit_reorder_date' => $date]]));
			self::assertSame(200, $response['status'], $response['body']);
			$events = self::OperationEvents($log, $response['headers']['X-Request-Id'][0], 'replace_refill_date');
			self::assertSame($mode === 'off' ? [] : [['enter', ['id' => $id]], ['exit', ['id' => $id, 'ok' => true]]], $events);
		}
	}

	private static function OperationEvents(string $log, string $requestId, string $object): array
	{
		preg_match_all('/victual_trace (\{.*\})$/m', $log, $matches);
		$events = [];
		foreach ($matches[1] as $json)
		{
			$line = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
			if ($line['request_id'] === $requestId && $line['object'] === $object)
			{
				$events[] = [$line['event'], $line['detail']];
			}
		}
		return $events;
	}

	public function testAllTracesEverybodyAndCapturesNoPlans(): void
	{
		foreach ([['trace-reader-key', 200, self::READER], ['unknown', 401, null]] as [$key, $status, $userId])
		{
			[$response, $lines] = self::Send('all', 'GET', '/api/stock?note=kept-out', ['headers' => ['VICTUAL-API-KEY' => $key, 'X-Request-Id' => 'upstream-1']]);
			$this->assertSame(['Traced a request' => [
				'request_id' => $response['headers']['X-Request-Id'][0], 'upstream_request_id' => 'upstream-1',
				'method' => 'GET', 'path' => '/api/stock', 'status' => $status, 'user_id' => $userId, 'plan_capture' => false
			]], $lines);
		}
	}

	public function testABrowserOfAnotherOriginCannotSendTheHeaderAndTheSettingIsNotPublished(): void
	{
		[$response] = self::Send('request', 'OPTIONS', '/api/stock', ['headers' => ['Origin' => 'https://other.test']]);
		$this->assertStringNotContainsStringIgnoringCase(RequestTrace::HEADER, json_encode($response['headers']));

		[$response] = self::Send('request', 'GET', '/api/system/config', ['headers' => ['VICTUAL-API-KEY' => 'trace-admin-key']]);
		$this->assertSame(200, $response['status']);
		$this->assertStringNotContainsString('DB_TRACE', $response['body']);
	}

	// What a traced transaction sets -----------------------------------------------------------------

	/** Turns tracing on for this process, whose DB_TRACE is off. */
	private static function Trace(): void
	{
		(new \ReflectionProperty(RequestTrace::class, 'Requested'))->setValue(null, true);
	}

	/** @return array{0: string, 1: ?string} The trace switch and auto_explain's threshold, now */
	private static function Settings(): array
	{
		return DatabaseService::GetInstance()->GetDbConnectionRaw()
			->query("SELECT coalesce(current_setting('victual.trace', true), ''), (SELECT setting FROM pg_settings WHERE name = 'auto_explain.log_min_duration')")->fetch(PDO::FETCH_NUM);
	}

	public function testTracingLastsAsLongAsTheTransaction(): void
	{
		$service = DatabaseService::GetInstance();
		$service->InTransaction(fn () => $this->assertNotSame('on', self::Settings()[0]));

		self::Trace();
		$service->InTransaction(fn () => $this->assertSame('on', self::Settings()[0]));
		$this->assertNotSame('on', self::Settings()[0]);
	}

	public function testCredentialWorkIsNotTracedAndWhatFollowsItIs(): void
	{
		$service = DatabaseService::GetInstance();
		$off = fn () => $this->assertSame('off', self::Settings()[0]);
		self::Trace();

		$service->InTransaction(function () use ($service, $off)
		{
			$this->assertSame('done', $service->RunCredentialWork(function () use ($service, $off)
			{
				$service->RunCredentialWork($off);
				$off();

				return 'done';
			}));
			$this->assertSame('on', self::Settings()[0]);

			try
			{
				$service->RunCredentialWork(fn () => throw new \DomainException('refused'));
				$this->fail('the failure was swallowed');
			}
			catch (\DomainException)
			{
				$this->assertSame('on', self::Settings()[0]);
			}
		});

		// One that credential work opens itself is not traced, and the next one is again
		$service->RunCredentialWork(fn () => $service->InTransaction(fn () => $this->assertNotSame('on', self::Settings()[0])));
		$service->InTransaction(fn () => $this->assertSame('on', self::Settings()[0]));
	}

	public function testAFailedStatementOfCredentialWorkIsTheErrorReportedAndASavepointBringsTracingBack(): void
	{
		$service = DatabaseService::GetInstance();
		self::Trace();

		$service->InTransaction(function () use ($service)
		{
			self::Pdo()->exec('SAVEPOINT s');

			try
			{
				$service->ExecuteCredentialStatement('INSERT INTO api_keys (user_id, api_key) VALUES (?, ?)', [self::ADMIN, 'trace-calendar-key']);
				$this->fail('the insert was accepted');
			}
			catch (\PDOException $ex)
			{
				$this->assertSame('23505', $ex->getCode());
			}

			self::Pdo()->exec('ROLLBACK TO SAVEPOINT s');
			$this->assertSame('on', self::Settings()[0]);
		});
	}

	/** Every parameter has to be there and granted, and one that is missing does not fail the transaction. */
	public function testPlansAreCapturedOnlyWithEveryGrant(): void
	{
		$service = DatabaseService::GetInstance();
		$admin = SuiteConnection::AsAdmin();
		$role = '"' . getenv('PGUSER') . '"';
		$parameters = array_slice(self::PARAMETERS, 0, (int)$admin->query('SHOW server_version_num')->fetchColumn() >= 160000 ? 4 : 3);
		$raw = new \ReflectionProperty(DatabaseService::class, 'DbConnectionRaw');
		$original = $raw->getValue();

		$admin->exec('ALTER DATABASE "' . getenv('PHPUNIT_DB_NAME') . "\" SET session_preload_libraries = 'auto_explain'");

		try
		{
			$raw->setValue(null, SuiteConnection::AsApplication());
			$captures = function () use ($service): bool
			{
				RequestTrace::StartRequest();
				self::Trace();
				[$trace, $threshold] = $service->InTransaction(fn () => self::Settings());
				$this->assertSame('on', $trace);
				$this->assertSame(RequestTrace::CapturedPlans() ? '0' : '-1', $threshold);
				$this->assertCount(RequestTrace::CapturedPlans() ? 0 : 1, RequestTrace::Problems());

				return RequestTrace::CapturedPlans();
			};

			$this->assertFalse($captures(), 'nothing is granted');
			$admin->exec('GRANT SET ON PARAMETER ' . implode(', ', $parameters) . " TO $role");
			$this->assertTrue($captures(), 'everything is');

			foreach ($parameters as $parameter)
			{
				$admin->exec("REVOKE SET ON PARAMETER $parameter FROM $role");
				$this->assertFalse($captures(), "all but $parameter");
				$admin->exec("GRANT SET ON PARAMETER $parameter TO $role");
			}

			// Suspended for credential work, and put back
			self::Trace();
			$service->InTransaction(function () use ($service)
			{
				$service->RunCredentialWork(fn () => $this->assertSame(['off', '-1'], self::Settings()));
				$this->assertSame(['on', '0'], self::Settings());
			});
			$this->assertSame('-1', self::Settings()[1]);

			// In "all" mode without the header nothing captures, and an operator's own threshold is suspended too
			$admin->exec('ALTER DATABASE "' . getenv('PHPUNIT_DB_NAME') . "\" SET auto_explain.log_min_duration = '750ms'");
			$raw->setValue(null, SuiteConnection::AsApplication());
			$service->GetDbConnectionRaw()->beginTransaction();
			$dialect = $service->GetDialect();
			$this->assertSame('750', self::Settings()[1]);
			$before = $dialect->SuspendTracing($service->GetDbConnectionRaw());
			$this->assertSame(['off', '-1'], self::Settings());
			$dialect->ResumeTracing($service->GetDbConnectionRaw(), $before);
			$this->assertSame('750', self::Settings()[1]);
			$service->GetDbConnectionRaw()->rollBack();
		}
		finally
		{
			$raw->setValue(null, $original);
			$admin->exec('REVOKE SET ON PARAMETER ' . implode(', ', $parameters) . " FROM $role");
		}
	}

	public function testAServerThatDropsTheLinesIsReported(): void
	{
		foreach (['warning' => 0, 'error' => 0, 'log' => 0, 'fatal' => 1, 'panic' => 1] as $level => $problems)
		{
			RequestTrace::StartRequest();
			RequestTrace::TransactionStarted($level, null);
			$this->assertCount($problems, RequestTrace::Problems(), $level);
		}
	}

	/** Decision 7: the lines go to the server's log only. */
	public function testTheHostNeverAsksToBeSentThem(): void
	{
		$found = [];

		foreach (['bin', 'controllers', 'helpers', 'middleware', 'migrations', 'services', 'app.php', 'db/pgsql', 'public/index.php'] as $path)
		{
			$path = VICTUAL_ROOT_PATH . '/' . $path;

			foreach (is_file($path) ? [$path] : new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS)) as $file)
			{
				if (preg_match('/client_min_messages|setNoticeCallback/i', file_get_contents((string)$file)) === 1)
				{
					$found[] = (string)$file;
				}
			}
		}

		$this->assertSame([], $found);
	}
}
