<?php

namespace Victual\Tests\Pgsql;

use PDO;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Victual\Controllers\Api\GenericEntityApiController;
use Victual\Controllers\Users\EntityReadPolicy;
use Victual\Services\Database\DatabaseImporter;
use Victual\Services\DatabaseService;
use Victual\Tests\Support\PgsqlSchemaTestCase;
use Victual\Tests\Support\SuiteConnection;

/**
 * Migrations 0325 and 0328 (plan 47 pieces 1 and 3): the tables OAuth access tokens and account
 * links need.
 *
 * The constraints are pinned by .devtools/pgtap/044-oauth-tables.sql. This file pins what that one
 * cannot: that no generic route reaches the tables, that two connections cannot claim one slot, and
 * what an import does to them.
 */
class OAuthTablesTest extends PgsqlSchemaTestCase
{
	private const CLEARED_BY_IMPORT = ['user_identities', 'oauth_grants', 'oauth_link_requests', 'oauth_sessions', 'oauth_login_settings'];
	private const KEPT_BY_IMPORT = ['oauth_clients', 'oauth_signing_keys'];
	private const ISSUER = 'https://keycloak.test/realms/victual';

	private static function Tables(): array
	{
		return array_merge(self::CLEARED_BY_IMPORT, self::KEPT_BY_IMPORT);
	}

	private static function InsertClient(PDO $db, string $clientId, string $slot): void
	{
		$db->prepare("INSERT INTO oauth_clients (client_id, slot, redirect_uris, scopes) VALUES (?, ?, '{http://127.0.0.1/callback}', '{victual:read.base}')")
			->execute([$clientId, $slot]);
	}

	public function testNoGenericRouteReachesATableEvenForAnAdministrator(): void
	{
		$db = self::Pdo();
		$db->exec("INSERT INTO users (id, username, password) VALUES (9000, 'oauth-tables-caller', 'fixture')");
		$db->exec("INSERT INTO user_permissions (user_id, permission_id) SELECT 9000, id FROM permission_hierarchy WHERE name = 'ADMIN'");

		$container = new \DI\Container();
		$container->set('view', new \Victual\Helpers\SlimBladeView(VICTUAL_ROOT_PATH . '/views', VICTUAL_DATAPATH));
		$container->set('UrlManager', new \Victual\Helpers\UrlManager(''));
		$generic = new GenericEntityApiController($container);
		$spec = json_decode(file_get_contents(VICTUAL_ROOT_PATH . '/victual.openapi.json'), true, 512, JSON_THROW_ON_ERROR);
		$request = fn(string $method) => (new ServerRequestFactory())->createServerRequest($method, 'http://localhost/api')
			->withHeader('Content-Type', 'application/json')->withParsedBody(['issuer' => self::ISSUER]);

		foreach (self::Tables() as $table)
		{
			self::assertNotContains($table, $spec['components']['schemas']['ExposedEntity']['enum'], $table);
			self::assertFalse(EntityReadPolicy::Covers($table), $table);

			$one = ['entity' => $table, 'objectId' => '1'];
			self::assertSame(400, $generic->GetObjects($request('GET'), new Response(), ['entity' => $table])->getStatusCode(), "list $table");
			self::assertSame(400, $generic->GetObject($request('GET'), new Response(), $one)->getStatusCode(), "read $table");
			self::assertSame(400, $generic->AddObject($request('POST'), new Response(), ['entity' => $table])->getStatusCode(), "add to $table");
			self::assertSame(400, $generic->EditObject($request('PUT'), new Response(), $one)->getStatusCode(), "edit $table");
			self::assertSame(400, $generic->DeleteObject($request('DELETE'), new Response(), $one)->getStatusCode(), "delete from $table");
			self::assertSame(400, $generic->GetUserfields($request('GET'), new Response(), $one)->getStatusCode(), "userfields of $table");
		}
	}

	public function testASecondConnectionWaitsForASlotAndIsThenRefused(): void
	{
		$first = self::Pdo();
		$second = SuiteConnection::AsApplication();
		$first->beginTransaction();

		try
		{
			self::InsertClient($first, 'race-first', 'slot-31');

			$second->exec("SET lock_timeout = '200ms'");
			self::assertSame('55P03', self::SqlStateOf(fn() => self::InsertClient($second, 'race-second', 'slot-31')),
				'the second claim waits for the first transaction to end');
			$first->commit();
		}
		finally
		{
			if ($first->inTransaction())
			{
				$first->rollBack();
			}
		}

		self::assertSame('23505', self::SqlStateOf(fn() => self::InsertClient($second, 'race-second', 'slot-31')), 'and is refused once it has');
		$first->exec("UPDATE oauth_clients SET freed_at = CURRENT_TIMESTAMP WHERE client_id = 'race-first'");
		self::InsertClient($second, 'race-second', 'slot-31');
		self::assertSame(2, (int)$first->query("SELECT count(*) FROM oauth_clients WHERE slot = 'slot-31'")->fetchColumn(), 'a freed row stays beside the live one');
	}

	public function testAnImportClearsLinksAndGrantsAndKeepsClientsAndSigningKeys(): void
	{
		$db = self::Pdo();
		$db->exec("INSERT INTO users (id, username, password) VALUES (9001, 'oauth-linked', 'fixture')");
		self::InsertClient($db, 'import-client', 'slot-30');
		$db->exec("INSERT INTO user_identities (issuer, subject, user_id) VALUES ('" . self::ISSUER . "', 'import-subject', 9001)");
		$db->exec("INSERT INTO sessions (id, session_key, user_id) VALUES (9001, 'import-session', 9001)");
		$db->exec("INSERT INTO oauth_link_requests VALUES (9001, repeat('a', 64), 'nonce', repeat('v', 43), now())");
		$db->exec("INSERT INTO oauth_sessions VALUES (9001, '" . self::ISSUER . "', 'import-subject', 'token')");
		$db->exec('INSERT INTO oauth_login_settings (required, changed_by_user_id) VALUES (true, 9001)');
		$db->exec("INSERT INTO oauth_grants (oauth_client_id, user_id, scope_ceiling) SELECT id, 9001, scopes FROM oauth_clients WHERE client_id = 'import-client'");
		$db->exec("INSERT INTO oauth_signing_keys (issuer, key_set, fetched_at, attempted_at) VALUES ('" . self::ISSUER . "', '{\"keys\": []}', now(), now())");

		$file = tempnam(sys_get_temp_dir(), 'oauth-tables-import-');
		$messages = [];

		try
		{
			copy(VICTUAL_ROOT_PATH . '/.devtools/pgsql/fixtures/import/victual-' . DatabaseImporter::SUPPORTED_SOURCE_MIGRATION_MAX . '.db', $file);
			$source = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
			// An import runs as the migrating role: it truncates tables.
			(new DatabaseImporter($source, self::MigratorPdo(), DatabaseService::GetInstance()->GetDialect(), function ($message) use (&$messages)
			{
				$messages[] = $message;
			}))->Import(true);
		}
		finally
		{
			unlink($file);
		}

		foreach (self::CLEARED_BY_IMPORT as $table)
		{
			self::assertSame(0, (int)$db->query("SELECT count(*) FROM $table")->fetchColumn(), "$table names users the import replaced");
			self::assertNotEmpty(preg_grep("#$table\\s+cleared#", $messages), "clearing $table is reported");
		}

		self::assertSame(1, (int)$db->query("SELECT count(*) FROM oauth_clients WHERE client_id = 'import-client'")->fetchColumn(), 'the client still exists in Keycloak');
		self::assertSame(1, (int)$db->query('SELECT count(*) FROM oauth_signing_keys')->fetchColumn());
	}

	private static function SqlStateOf(callable $statement): ?string
	{
		try
		{
			$statement();
		}
		catch (\PDOException $ex)
		{
			return $ex->errorInfo[0];
		}

		return null;
	}
}
