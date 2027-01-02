<?php

namespace Victual\Tests\Pgsql;

use PDO;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Victual\Helpers\RequestIdentifier;
use Victual\Services\Database\PrincipalReference;
use Victual\Services\DatabaseService;
use Victual\Tests\Support\PgBouncer;

/**
 * The transaction principal behind a transaction-mode PgBouncer (ADR-0063 decisions 8 and 12, issue
 * #1179), where consecutive transactions on one server connection belong to different clients.
 *
 * run-tests.sh makes the database with fixtures/principal.sql in it: session 9011 is user 9001's,
 * who holds ADMIN, and 9012 is user 9002's, who holds STOCK_VIEW.
 */
class PrincipalPgBouncerTest extends TestCase
{
	private static ?PgBouncer $Pooler = null;

	public static function setUpBeforeClass(): void
	{
		PgBouncer::RequireOrSkip();
	}

	protected function tearDown(): void
	{
		self::$Pooler?->Stop();
		self::$Pooler = null;
	}

	private static function Client(): PDO
	{
		return self::$Pooler->Connect((string)getenv('SUITE_PRINCIPAL_DB'));
	}

	private static function Backend(PDO $client): int
	{
		return (int)$client->query('SELECT pg_backend_pid()')->fetchColumn();
	}

	private static function RequestId(PDO $client): string
	{
		[$id, $name] = array_map('strval', $client->query("SELECT current_setting('victual.request_id', true), current_setting('application_name')")->fetch(PDO::FETCH_NUM));
		self::assertSame($id === '' ? '' : 'victual/' . $id, $name);

		return $id;
	}

	private static function Actor(PDO $client): int
	{
		return (int)$client->query('SELECT user_id FROM victual_auth.current_principal()')->fetchColumn();
	}

	/** One server connection, because pgTAP keeps its count in temporary tables, and a new one for each file. */
	public function testThePgTapFilesPassThroughThePooler(): void
	{
		$prefix = (string)getenv('SUITE_ROLE_PREFIX');
		$files = explode("\n", (string)getenv('SUITE_PRINCIPAL_FILES'));
		$this->assertEqualsCanonicalizing([
			'045-principal-context.sql',
			'046-principal-privileges.sql',
			'047-integration-events.sql',
			'049-trace-points.sql',
			'064-delete-location.sql',
			'073-stock-addition.sql',
			'074-stock-transfer-destination.sql',
			'075-stock-edit.sql',
			'076-stock-default-location.sql',
			'079-preferred-stock.sql',
			'067-refill-order.sql',
			'070-refill-date.sql',
			'072-refill-states.sql',
			'077-storage-class-temperatures.sql',
			'078-product-numbers.sql',
			'080-product-creation.sql',
			'081-conversion-factor.sql',
			'082-conversion-create.sql',
			'083-conversion-projection.sql',
			'084-conversion-delete.sql',
			'086-barcode-defaults.sql',
			'domain-error-registry-access.sql',
		], array_map('basename', $files));

		foreach ($files as $file)
		{
			self::$Pooler = new PgBouncer(1);
			$output = [];
			$command = ['pg_prove', '-h', '127.0.0.1', '-p', (string)self::$Pooler->Port, '-U', (string)getenv('PGUSER'), '-d', (string)getenv('SUITE_PRINCIPAL_DB'),
				'--set', 'role_prefix=' . $prefix, '--set', 'second_login=' . $prefix . 'second_login', $file];
			exec(implode(' ', array_map('escapeshellarg', $command)) . ' 2>&1', $output, $status);
			self::$Pooler->Stop();

			$this->assertSame(0, $status, implode("\n", $output));
			$this->assertStringContainsString('All tests successful.', implode("\n", $output));
		}
	}

	#[TestWith(['SELECT victual_auth.establish_session(9011)'])]
	#[TestWith(["SELECT victual_auth.establish_token(9071, '{victual:read.base}')"])]
	public function testTheNextClientOnAServerConnectionStartsWithNoPrincipal(string $establish): void
	{
		self::$Pooler = new PgBouncer(1);
		[$first, $second] = [self::Client(), self::Client()];

		foreach (['COMMIT', 'ROLLBACK'] as $end)
		{
			$first->exec('BEGIN');
			$first->exec($establish);
			$this->assertSame(9001, self::Actor($first));
			$backend = self::Backend($first);
			$first->exec($end);

			$second->exec('BEGIN');
			$this->assertSame($backend, self::Backend($second), 'the clients did not share a server connection, so this proves nothing');

			try
			{
				self::Actor($second);
				$this->fail('the second client was given the first one\'s principal after ' . $end);
			}
			catch (\PDOException $ex)
			{
				$this->assertSame('VC001', $ex->getCode());
			}

			$second->exec('ROLLBACK');
			$second->exec('BEGIN');
			$second->exec('SELECT victual_auth.establish_session(9012)');
			$this->assertSame(9002, self::Actor($second));
			$second->exec('COMMIT');
		}
	}

	/** User 9001 has ADMIN in the session, but not when acting through the token. */
	public function testTheHostsTransactionsEachActForTheirOwnCaller(): void
	{
		self::$Pooler = new PgBouncer(1);
		$service = DatabaseService::GetInstance();
		$raw = new \ReflectionProperty(DatabaseService::class, 'DbConnectionRaw');
		$connection = $raw->getValue();
		$requests = [
			[self::Client(), PrincipalReference::Session(9011), 9001, true],
			[self::Client(), PrincipalReference::Token(9071, ['victual:read.base']), 9001, false],
			[self::Client(), PrincipalReference::Session(9012), 9002, false]
		];
		$backends = [];

		try
		{
			for ($round = 0; $round < 3; $round++)
			{
				foreach ($requests as [$client, $principal, $user, $admin])
				{
					$raw->setValue(null, $client);
					$this->assertSame('', self::RequestId($client), 'the identifier of another request was left on the server connection');
					$service->SetPrincipal($principal);
					RequestIdentifier::StartRequest();
					$service->InTransaction(function () use ($client, $user, $admin, &$backends)
					{
						$this->assertSame($user, self::Actor($client));
						$this->assertSame($admin, $client->query("SELECT victual_auth.holds('ADMIN')")->fetchColumn());
						$this->assertSame(RequestIdentifier::Current(), self::RequestId($client));
						$backends[] = self::Backend($client);
					});
				}
			}
		}
		finally
		{
			$service->SetPrincipal(null);
			$raw->setValue(null, $connection);
		}

		$this->assertCount(9, $backends);
		$this->assertCount(1, array_unique($backends), 'the clients did not share a server connection, so this proves nothing');
	}

	public function testInterleavedTransactionsEachKeepTheirOwnPrincipal(): void
	{
		self::$Pooler = new PgBouncer(2);
		$clients = [[self::Client(), 9011, 9001], [self::Client(), 9012, 9002]];

		// Each round starts the two in the other order, so the server connections change hands.
		for ($round = 0; $round < 4; $round++)
		{
			$clients = array_reverse($clients);
			$backends = [];

			foreach ($clients as [$client, $session])
			{
				$client->exec('BEGIN');
				$client->exec('SELECT victual_auth.establish_session(' . $session . ')');
				$backends[] = self::Backend($client);
			}

			$this->assertCount(2, array_unique($backends));

			foreach ($clients as [$client, , $user])
			{
				$this->assertSame($user, self::Actor($client), 'round ' . $round);
				$this->assertSame($user === 9001, $client->query("SELECT victual_auth.holds('ADMIN')")->fetchColumn());
				$client->exec('COMMIT');
			}
		}
	}
}
