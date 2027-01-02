<?php

namespace Victual\Tests\Pgsql;

use ReflectionProperty;
use RuntimeException;
use Victual\Helpers\RequestIdentifier;
use Victual\Services\Database\PostgresDialect;
use Victual\Services\Database\PublisherSession;
use Victual\Services\DatabaseService;
use Victual\Tests\Support\ManagedSchemaTestCase;

class PublisherSessionTest extends ManagedSchemaTestCase
{
	private function Session(string $password = 'throwaway-publisher'): PublisherSession
	{
		return new PublisherSession($this->Database->Roles, getenv('PGHOST'), (int)getenv('PGPORT'),
			$this->Database->Name, $password, 'disable');
	}

	private function LockAvailable(): bool
	{
		$key = PostgresDialect::PUBLICATION_ADVISORY_LOCK_KEY;
		$acquired = $this->Pdo->query("SELECT pg_try_advisory_lock($key)")->fetchColumn();
		if ($acquired)
		{
			$this->Pdo->query("SELECT pg_advisory_unlock($key)");
		}
		return $acquired;
	}

	public function testExistingPublisherLockUsesTheApplicationConnection(): void
	{
		$app = $this->Database->AsRole('app');
		(new ReflectionProperty(DatabaseService::class, 'DbConnectionRaw'))->setValue(null, $app);
		(new PostgresDialect())->WithPublicationLock(function () use ($app)
		{
			$this->assertFalse($this->LockAvailable());
			$this->assertTrue($app->query("SELECT EXISTS (SELECT FROM pg_locks WHERE pid = pg_backend_pid()
				AND locktype = 'advisory' AND granted)")->fetchColumn());
		});
		$this->assertTrue($this->LockAvailable());
	}

	public function testLockSpansTwoTransactionsWithoutUsingTheApplicationSession(): void
	{
		$app = $this->Database->AsRole('app');
		(new ReflectionProperty(DatabaseService::class, 'DbConnectionRaw'))->setValue(null, $app);
		$app->beginTransaction();
		$publisher = $this->Database->Roles->Quoted('mqtt_publisher');
		$this->Database->AsAdmin()->exec("ALTER ROLE $publisher IN DATABASE {$this->Database->Name}
			SET default_transaction_isolation = 'repeatable read'");
		$session = $this->Session();
		$pid = $session->WithPublicationLock(function () use ($session, $app)
		{
			$read = fn () => $session->Rows("SELECT session_user AS login, pg_backend_pid() AS pid,
				current_setting('victual.request_id') AS id, current_setting('application_name') AS application,
				current_setting('transaction_isolation') AS isolation, current_setting('TimeZone') AS zone,
				(SELECT count(*) FROM public.mqtt_state_products) AS products")[0];
			$row = $session->Transaction($read);
			$this->assertSame($this->Database->Roles->Get('mqtt_publisher'), $row['login']);
			$this->assertNotSame($app->query('SELECT pg_backend_pid()')->fetchColumn(), $row['pid']);
			$this->assertSame(RequestIdentifier::Current(), $row['id']);
			$this->assertSame('victual/' . RequestIdentifier::Current(), $row['application']);
			$this->assertSame('read committed', $row['isolation']);
			$this->assertSame(date_default_timezone_get(), $row['zone']);
			$this->assertFalse($this->LockAvailable());
			$this->assertSame($row, $session->Transaction($read));
			return $row['pid'];
		});

		$this->assertTrue($app->inTransaction());
		$app->rollBack();
		$this->assertTrue($this->LockAvailable());
		$this->assertFalse($this->Pdo->query("SELECT EXISTS (SELECT FROM pg_locks WHERE pid = $pid AND locktype = 'advisory')")->fetchColumn());
		$this->expectException(\LogicException::class);
		$session->Transaction(fn () => null);
	}

	public function testRollbackAndUnlockWhenPublicationFails(): void
	{
		$session = $this->Session();
		try
		{
			$session->WithPublicationLock(fn () => $session->Transaction(function () use ($session)
			{
				$session->Rows('INSERT INTO public.mqtt_published_entities (object_id, payload_hash) VALUES (?, ?)',
					['pending', str_repeat('a', 64)]);
				throw new RuntimeException('send failed');
			}));
			$this->fail('The exception was swallowed');
		}
		catch (RuntimeException $e)
		{
			$this->assertSame('send failed', $e->getMessage());
		}
		$this->assertTrue($this->LockAvailable());
		$this->assertSame(0, $this->Pdo->query('SELECT count(*) FROM public.mqtt_published_entities')->fetchColumn());
	}

	public function testFalseUnlockIsReportedAndTheNextAttemptGetsANewBackend(): void
	{
		$session = $this->Session();
		$pid = null;
		try
		{
			$session->WithPublicationLock(function () use ($session, &$pid)
			{
				$pid = $session->Transaction(fn () => $session->Rows('SELECT pg_backend_pid() AS pid, pg_advisory_unlock_all()')[0]['pid']);
			});
			$this->fail('An unconfirmed release must fail publication');
		}
		catch (RuntimeException $e)
		{
			$this->assertStringContainsString('release', $e->getMessage());
		}
		$this->assertNotNull($pid);
		$next = $session->WithPublicationLock(fn () => $session->Transaction(fn () => $session->Rows('SELECT pg_backend_pid() AS pid')[0]['pid']));
		$this->assertNotSame($pid, $next);
		$this->assertTrue($this->LockAvailable());
	}

	public function testMissingPublisherPasswordDoesNotFallBackToTheApplication(): void
	{
		$this->expectExceptionMessage('Missing or invalid MQTT publisher database settings');
		$this->Session('')->WithPublicationLock(fn () => $this->fail('Unexpected publication'));
	}

	public function testConnectionFailureDoesNotExposeTheCredentialOrDriverDiagnostics(): void
	{
		// A nonexistent database fails even on installations that trust local connections.
		$name = $this->Database->Name . '_absent';
		$session = new PublisherSession($this->Database->Roles, getenv('PGHOST'), (int)getenv('PGPORT'),
			$name, 'unusable-password', '');
		try
		{
			$session->WithPublicationLock(fn () => $this->fail('Unexpected publication'));
			$this->fail('Missing refusal');
		}
		catch (RuntimeException $e)
		{
			$this->assertSame('Could not open or verify the MQTT publisher database session', $e->getMessage());
			$this->assertStringNotContainsString('unusable-password', (string)$e);
			$this->assertStringNotContainsString($name, (string)$e);
			$this->assertNull($e->getPrevious());
		}
	}

	public function testExcessPrivilegeStopsPublicationBeforeWork(): void
	{
		$publisher = $this->Database->Roles->Quoted('mqtt_publisher');
		$this->Pdo->exec("GRANT SELECT (price) ON public.stock TO $publisher");
		$this->expectExceptionMessage('The MQTT publisher login does not have the required database privileges.');
		$this->Session()->WithPublicationLock(fn () => $this->fail('Unexpected publication'));
	}

	public function testConnectionRejectsAChangedCurrentRoleBeforeThePrivilegeCheck(): void
	{
		$publisher = $this->Database->Roles->Quoted('mqtt_publisher');
		$other = $this->Database->Roles->Quoted('labels_owner');
		$admin = $this->Database->AsAdmin();
		$admin->exec("GRANT $other TO $publisher");
		try
		{
			$admin->exec("ALTER ROLE $publisher IN DATABASE {$this->Database->Name} SET role = $other");
			$this->expectExceptionMessage('Unexpected MQTT publisher database login');
			$this->Session()->WithPublicationLock(fn () => $this->fail('The wrong role was accepted'), true);
		}
		finally
		{
			$admin->exec("REVOKE $other FROM $publisher");
		}
	}

	public function testNoQueryBetweenTransactions(): void
	{
		$session = $this->Session();
		$this->expectException(\LogicException::class);
		$session->WithPublicationLock(fn () => $session->Rows('SELECT 1'));
	}

	public function testReadinessAndRequestShareOnlyOneMinuteOfPrivilegeChecks(): void
	{
		[$exit, $output] = $this->Database->Run(['-d', 'apc.enable_cli=1', __DIR__ . '/publisher-session-probe.php'], 'migrate', [
			'VICTUAL_MQTT_DB_HOST' => getenv('PGHOST'),
			'VICTUAL_MQTT_DB_PORT' => getenv('PGPORT'),
			'VICTUAL_MQTT_DB_PASSWORD' => 'throwaway-publisher',
			'VICTUAL_DB_SSLMODE' => 'disable',
			'VICTUAL_DB_TRACE' => 'all'
		]);
		$this->assertSame(0, $exit, $output);
		$this->assertStringContainsString('publisher readiness failed', $output);
		$this->assertStringNotContainsString('throwaway-', $output);
		$this->assertStringContainsString('published,refused,refused,refused,published,published', $output);
	}

	public function testPublisherDoesNotIgnoreTheInstallationSslMode(): void
	{
		// An invalid mode fails even on a server that accepts both plain and encrypted connections.
		[$exit, $output] = $this->Database->Run([__DIR__ . '/publisher-session-probe.php', 'readiness'], 'app', [
			'VICTUAL_MQTT_DB_HOST' => getenv('PGHOST'),
			'VICTUAL_MQTT_DB_PORT' => getenv('PGPORT'),
			'VICTUAL_MQTT_DB_PASSWORD' => 'throwaway-publisher',
			'VICTUAL_DB_SSLMODE' => 'invalid-ssl-mode'
		]);
		$this->assertSame(0, $exit, $output);
		$this->assertStringContainsString('Could not open or verify the MQTT publisher database session', $output);
		$this->assertStringNotContainsString('invalid-ssl-mode', $output);
		$this->assertStringNotContainsString('throwaway-', $output);
	}

	public function testMalformedPublisherSettingsDoNotFailReadiness(): void
	{
		[$exit, $output] = $this->Database->Run([__DIR__ . '/publisher-session-probe.php', 'readiness'], 'app', [
			'VICTUAL_MQTT_DB_PORT' => 'invalid-port',
			'VICTUAL_MQTT_DB_PASSWORD' => 'never-log-this'
		]);
		$this->assertSame(0, $exit, $output);
		$this->assertStringContainsString('publisher readiness failed', $output);
		$this->assertStringNotContainsString('never-log-this', $output);
	}

	public function testLostBackendReportsUncertainReleaseAndAllowsRetry(): void
	{
		$session = $this->Session();
		try
		{
			$session->WithPublicationLock(function () use ($session)
			{
				$pid = $session->Transaction(fn () => $session->Rows('SELECT pg_backend_pid() AS pid')[0]['pid']);
				$this->assertTrue($this->Database->AsAdmin()->query("SELECT pg_terminate_backend($pid, 5000)")->fetchColumn());
			});
			$this->fail('The connection failed before unlock');
		}
		catch (RuntimeException $error)
		{
			$this->assertStringContainsString('release', $error->getMessage());
		}
		$this->assertTrue($session->WithPublicationLock(fn () => true));
		$this->assertTrue($this->LockAvailable());
	}

	public function testCannotReplaceAnActivePublisherConnection(): void
	{
		$session = $this->Session();
		$this->expectException(\LogicException::class);
		$session->WithPublicationLock(fn () => $session->WithPublicationLock(fn () => $this->fail()));
	}

	#[\PHPUnit\Framework\Attributes\TestWith([false], 'application reader')]
	#[\PHPUnit\Framework\Attributes\TestWith([true], 'publisher without application access')]
	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
	public function testSnapshotRetainedBytesUseInstallationDefaults(bool $dedicated): void
	{
		// Configure the application reader only for the control. A socket directory that
		// does not exist makes any application bootstrap or query fail in the publisher case.
		define('VICTUAL_DATAPATH', getenv('VICTUAL_DATAPATH'));
		define('VICTUAL_DB_HOST', $dedicated ? $this->Tree . '/absent-socket' : getenv('PGHOST'));
		define('VICTUAL_DB_PORT', (int)getenv('PGPORT'));
		define('VICTUAL_DB_NAME', $this->Database->Name);
		define('VICTUAL_DB_USER', $this->Database->Roles->Get('app'));
		define('VICTUAL_DB_PASSWORD', 'throwaway-app');
		require VICTUAL_ROOT_PATH . '/config-dist.php';

		date_default_timezone_set('America/Los_Angeles');
		$today = new \DateTimeImmutable('today');
		$soon = $today->modify('+2 days')->format('Y-m-d');
		$later = $today->modify('+8 days')->format('Y-m-d');
		$this->Pdo->exec("INSERT INTO locations (id, name) VALUES (9650, 'Shelf');
			INSERT INTO quantity_units (id, name) VALUES (9650, 'Bag');
			INSERT INTO products (id, name, location_id, qu_id_purchase, qu_id_stock, qu_id_consume, qu_id_price, hide_on_stock_overview)
				VALUES (9651, 'Lentils', 9650, 9650, 9650, 9650, 9650, 0), (9652, 'Hidden beans', 9650, 9650, 9650, 9650, 9650, 1);
			INSERT INTO mqtt_product_entities (product_id) VALUES (9651), (9653);
			INSERT INTO shopping_lists (id, name) VALUES (9650, 'Market');
			INSERT INTO shopping_list (product_id, shopping_list_id, amount, qu_id, note)
				VALUES (9651, 9650, 2.25, 9650, 'private note');
			INSERT INTO tasks (id, name, due_date) VALUES (9650, 'Buy lentils', '2030-03-10')");
		$this->Pdo->prepare("INSERT INTO stock (product_id, location_id, amount, stock_id, best_before_date, price)
			VALUES (9651, 9650, 3.5, 'soon', ?, 17.75), (9652, 9650, 4, 'later', ?, 23.75)")->execute([$soon, $later]);

		if ($dedicated)
		{
			$this->Pdo->exec("INSERT INTO users (id, username, password) VALUES (1, 'owner-fixture', 'fixture'), (9650, 'writer-fixture', 'fixture')
				ON CONFLICT (id) DO NOTHING;
				INSERT INTO user_settings (user_id, key, value) VALUES (1, 'stock_due_soon_days', '0'), (9650, 'stock_due_soon_days', '30')
				ON CONFLICT (user_id, key) DO UPDATE SET value = EXCLUDED.value");
			DatabaseService::GetInstance()->SetCurrentUserId(9650);
		}

		$read = function (\Victual\Services\Mqtt\StateSnapshotAssembler $assembler)
		{
			$entities = $assembler->Assemble('2026-01-01T12:34:56Z') + $assembler->AssemblePerProductEntities();
			return [array_map([$assembler, 'EncodePayload'], $entities), $assembler->GetOrphanedFlagProductIds()];
		};
		if ($dedicated)
		{
			$session = $this->Session();
			$result = $session->WithPublicationLock(fn () => $session->Transaction(
				fn () => $read(new \Victual\Services\Mqtt\StateSnapshotAssembler($session))));
		}
		else
		{
			$result = $read(new \Victual\Services\Mqtt\StateSnapshotAssembler());
		}

		$this->assertSame([[
			'stock' => '{"state":1,"attributes":{"products":[{"product_id":9651,"product_name":"Lentils","amount":3.5,"unit":"Bag","best_before_date":"' . $soon . '"}]}}',
			'shopping_list' => '{"state":1,"attributes":{"items":[{"shopping_list_id":9650,"product_id":9651,"product_name":"Lentils","amount":2.25,"unit":"Bag"}]}}',
			'next_chore' => '{"state":null,"attributes":{"chores":[]}}',
			'next_battery' => '{"state":null,"attributes":{"batteries":[]}}',
			'next_task' => '{"state":"2030-03-11T06:59:59.000000Z","attributes":{"tasks":[{"task_id":9650,"task_name":"Buy lentils","due_date":"2030-03-11T06:59:59.000000Z"}]}}',
			'products_due_soon' => '{"state":1,"attributes":{"due_soon_days":5}}',
			'products_expired' => '{"state":0,"attributes":{}}',
			'last_published' => '{"state":"2026-01-01T12:34:56.000000Z","attributes":{}}',
			'product_9651' => '{"state":3.5,"attributes":{"product_id":9651,"product_name":"Lentils","unit":"Bag","best_before_date":"' . $soon . '"}}'
		], [9653]], $result);
	}
}
