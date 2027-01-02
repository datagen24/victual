<?php

namespace Victual\Tests\Pgsql;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Victual\Services\Database\PublisherPrivileges;
use Victual\Services\Database\Schema\RoleNames;
use Victual\Tests\Support\ProvisionedDatabase;

class PublisherPrivilegesTest extends TestCase
{
	private static ProvisionedDatabase $Database;

	public static function setUpBeforeClass(): void
	{
		self::$Database = new ProvisionedDatabase();
		[$exit, $output] = self::$Database->Migrate();
		self::assertSame(0, $exit, $output);
	}

	public static function tearDownAfterClass(): void
	{
		self::$Database->Drop();
	}

	public function testProvisionedLoginCanReadAProjectionAndOnlyWriteLedgerHashColumns(): void
	{
		$publisher = self::$Database->AsRole('mqtt_publisher');
		self::assertSame(self::$Database->Roles->Get('mqtt_publisher'), $publisher->query('SELECT session_user')->fetchColumn());
		self::assertSame([], $publisher->query('SELECT * FROM public.mqtt_state_products LIMIT 0')->fetchAll());
		self::assertTrue($publisher->query("SELECT has_column_privilege('public.mqtt_published_entities', 'payload_hash', 'UPDATE')")->fetchColumn());
		self::assertFalse($publisher->query("SELECT has_column_privilege('public.mqtt_published_entities', 'object_id', 'UPDATE')")->fetchColumn());
		self::assertFalse($publisher->query("SELECT has_any_column_privilege('public.stock', 'SELECT')")->fetchColumn());
	}

	public function testCheckAcceptsTheMigratedDatabase(): void
	{
		PublisherPrivileges::Check(self::$Database->AsRole('mqtt_publisher'), self::$Database->Roles);
		$this->addToAssertionCount(1);
	}

	public function testCheckRequiresTheConnectionToUseTheConfiguredPublisher(): void
	{
		$this->expectException(RuntimeException::class);
		PublisherPrivileges::Check(self::$Database->AsRole('app'), self::$Database->Roles);
	}

	public function testCheckRequiresThePublisherToMatchTheConfiguredRole(): void
	{
		$roles = new RoleNames('', ['mqtt_publisher' => 'absent_publisher'] + self::$Database->Roles->All());
		$this->expectException(RuntimeException::class);
		PublisherPrivileges::Check(self::$Database->AsRole('mqtt_publisher'), $roles);
	}

	public static function GrantDrift(): iterable
	{
		$publisher = '{{role:mqtt_publisher}}';
		foreach ([
			'SELECT ON public.mqtt_state_products',
			'SELECT ON public.mqtt_state_shopping_list',
			'SELECT ON public.mqtt_state_earliest',
			'SELECT ON public.mqtt_state_stock_dates',
			'SELECT ON public.mqtt_state_orphaned_flags',
			'EXECUTE ON FUNCTION public.mqtt_state_due_counts(date,date)',
			'EXECUTE ON FUNCTION public.victual_local_to_instant(timestamp,text,boolean)',
			'EXECUTE ON FUNCTION public.mqtt_cleanup_orphaned_flag(integer)',
			'SELECT ON public.mqtt_published_entities',
			'DELETE ON public.mqtt_published_entities',
			'INSERT (object_id) ON public.mqtt_published_entities',
			'INSERT (payload_hash) ON public.mqtt_published_entities',
			'UPDATE (payload_hash) ON public.mqtt_published_entities',
			'USAGE ON SEQUENCE public.mqtt_published_entities_id_seq',
			'USAGE ON SCHEMA public',
			'CONNECT ON DATABASE {{database}}'
		] as $required)
		{
			yield "missing $required" => ["REVOKE $required FROM $publisher", "GRANT $required TO $publisher"];
		}

		foreach ([
			['SELECT ON public.stock', $publisher],
			['SELECT ON information_schema.sql_parts', 'PUBLIC'],
			['SELECT (price) ON public.stock', 'PUBLIC'],
			['UPDATE (object_id) ON public.mqtt_published_entities', $publisher],
			['SELECT ON public.mqtt_state_products', 'PUBLIC'],
			['SELECT ON SEQUENCE public.mqtt_published_entities_id_seq', $publisher],
			['EXECUTE ON FUNCTION public.mqtt_state_due_counts(date,date)', 'PUBLIC'],
			['CREATE ON SCHEMA public', $publisher],
			['USAGE ON SCHEMA victual_auth', $publisher],
			['TEMPORARY ON DATABASE {{database}}', 'PUBLIC'],
			['SET ON PARAMETER log_min_duration_statement', $publisher],
			['{{role:labels_owner}}', $publisher]
		] as [$extra, $recipient])
		{
			yield "extra $extra to $recipient" => ["GRANT $extra TO $recipient", "REVOKE $extra FROM $recipient"];
		}

		// pg_available_extensions is a read-only view. The test changes its ACL without writing it.
		// pg_stat_reset() has restricted EXECUTE at initdb and is never invoked here.
		foreach (['UPDATE ON pg_catalog.pg_available_extensions', 'UPDATE (comment) ON pg_catalog.pg_available_extensions',
			'EXECUTE ON FUNCTION pg_catalog.pg_stat_reset()'] as $privilege)
		{
			foreach ([$publisher, 'PUBLIC'] as $recipient)
			{
				yield "$privilege for $recipient" => ["GRANT $privilege TO $recipient", "REVOKE $privilege FROM $recipient"];
			}
		}

		foreach (['SELECT ON public.mqtt_state_products', 'CONNECT ON DATABASE {{database}}', 'USAGE ON SCHEMA public'] as $privilege)
		{
			yield "grantable $privilege" => ["GRANT $privilege TO $publisher WITH GRANT OPTION",
				"REVOKE GRANT OPTION FOR $privilege FROM $publisher"];
		}
		yield 'role attribute' => ["ALTER ROLE $publisher INHERIT", "ALTER ROLE $publisher NOINHERIT"];
		yield 'ownership outside a reachable schema' => ["CREATE SCHEMA publisher_drift AUTHORIZATION $publisher", 'DROP SCHEMA publisher_drift'];
		yield 'future grants to publisher' => ["ALTER DEFAULT PRIVILEGES FOR ROLE {{role:migrate}} GRANT SELECT ON TABLES TO $publisher",
			"ALTER DEFAULT PRIVILEGES FOR ROLE {{role:migrate}} REVOKE SELECT ON TABLES FROM $publisher"];
		yield 'incorrect projection owner' => ['ALTER VIEW public.mqtt_state_products OWNER TO {{role:catalog_owner}}',
			'ALTER VIEW public.mqtt_state_products OWNER TO {{role:migrate}}'];
		yield 'incorrect cleanup search path' => ['ALTER FUNCTION public.mqtt_cleanup_orphaned_flag(integer) SET search_path TO pg_catalog',
			'ALTER FUNCTION public.mqtt_cleanup_orphaned_flag(integer) SET search_path TO pg_catalog, pg_temp'];
		yield 'unrelated sequence with the expected name' => [
			"ALTER SEQUENCE public.mqtt_published_entities_id_seq RENAME TO publisher_drift_seq;
			 CREATE SEQUENCE public.mqtt_published_entities_id_seq;
			 ALTER SEQUENCE public.mqtt_published_entities_id_seq OWNER TO {{role:migrate}};
			 GRANT USAGE ON SEQUENCE public.mqtt_published_entities_id_seq TO $publisher;
			 REVOKE USAGE ON SEQUENCE public.publisher_drift_seq FROM $publisher",
			"DROP SEQUENCE public.mqtt_published_entities_id_seq;
			 ALTER SEQUENCE public.publisher_drift_seq RENAME TO mqtt_published_entities_id_seq;
			 GRANT USAGE ON SEQUENCE public.mqtt_published_entities_id_seq TO $publisher"
		];
	}

	#[DataProvider('GrantDrift')]
	public function testCheckRejectsDriftOnAnExistingPublisherConnection(string $drift, string $restore): void
	{
		$publisher = self::$Database->AsRole('mqtt_publisher');
		$admin = self::$Database->AsAdmin();
		$expand = static fn (string $sql): string => self::$Database->Roles->Substitute(str_replace('{{database}}', self::$Database->Name, $sql));
		$admin->exec($expand($drift));
		$refusal = null;
		try
		{
			PublisherPrivileges::Check($publisher, self::$Database->Roles);
		}
		catch (RuntimeException $exception)
		{
			$refusal = $exception::class;
		}
		finally
		{
			$admin->exec($expand($restore));
		}
		// A failed catalog query (PDOException) must not satisfy a refusal assertion.
		self::assertSame(RuntimeException::class, $refusal, 'The publisher check must refuse the changed privilege.');
	}
}
