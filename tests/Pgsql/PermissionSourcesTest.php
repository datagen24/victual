<?php

namespace Victual\Tests\Pgsql;

use Victual\Controllers\Api\EInvalidApiQuery;
use Victual\Services\Labels\LabelWorkerCredentialService;
use Victual\Services\OAuth\OAuthScopes;
use Victual\Services\PermissionSourcesService;
use Victual\Tests\Support\PgsqlSchemaTestCase;

class PermissionSourcesTest extends PgsqlSchemaTestCase
{
	use OAuthFixtures;

	private PermissionSourcesService $service;

	protected function setUp(): void
	{
		self::Pdo()->beginTransaction();
		self::Pdo()->exec("INSERT INTO users (id, username, password) VALUES (9001, 'sources', 'secret-password');
			INSERT INTO user_permissions (user_id, permission_id) SELECT 9001, id FROM permission_hierarchy WHERE name = 'PRODUCTS_READ'");
		$this->service = PermissionSourcesService::GetInstance();
	}

	protected function tearDown(): void
	{
		self::Pdo()->rollBack();
	}

	private function Leaves(string $kind, int $id): array
	{
		$report = $this->service->Explain($kind, $id);
		self::assertSame($kind, $report['kind']);
		self::assertSame($id, $report['id']);
		self::assertStringNotContainsString('secret-', json_encode($report));
		$names = array_column($report['leaves'], 'permission');
		$sorted = array_unique($names);
		sort($sorted, SORT_STRING);
		self::assertSame($sorted, $names);
		return array_column($report['leaves'], null, 'permission');
	}

	public function testEveryPathSurvivesOverlappingGrantsAndGroupRemoval(): void
	{
		self::Pdo()->exec("INSERT INTO roles (id, code, name, builtin) VALUES (9101, 'FOOD', 'Food', 0);
			INSERT INTO role_permissions (role_id, permission_id) SELECT 9101, id FROM permission_hierarchy
				WHERE name IN ('STOCK_VIEW', 'STOCK_PURCHASE', 'STOCK_CONSUME');
			INSERT INTO user_roles (user_id, role_id) VALUES (9001, 9101);
			INSERT INTO user_groups (id, name) VALUES (9201, 'Kitchen'), (9202, 'Shared');
			INSERT INTO group_members (group_id, user_id) VALUES (9201, 9001), (9202, 9001);
			INSERT INTO group_roles (group_id, role_id) VALUES (9201, 9101), (9202, 9101)");
		$leaves = $this->Leaves('user', 9001);
		self::assertArrayNotHasKey('STOCK_VIEW', $leaves);
		self::assertTrue($leaves['STOCK_PURCHASE']['effective']);
		self::assertTrue($leaves['STOCK_CONSUME']['effective']);
		$sources = $leaves['PRODUCTS_READ']['sources'];
		self::assertSame(['direct', 'group', 'group', 'role'], array_column($sources, 'type'));
		self::assertSame([null, 'Kitchen', 'Shared', null], array_column($sources, 'group'));
		self::assertSame(['Direct', 'FOOD', 'FOOD', 'FOOD'], array_column($sources, 'name'));
		self::assertSame(['PRODUCTS_READ', 'STOCK_VIEW', 'STOCK_VIEW', 'STOCK_VIEW'], array_column($sources, 'grant'));
		self::Pdo()->exec('DELETE FROM group_members WHERE user_id = 9001; DELETE FROM user_roles WHERE user_id = 9001');
		self::assertSame(['PRODUCTS_READ'], array_keys($this->Leaves('user', 9001)));
		self::Pdo()->exec('DELETE FROM user_permissions WHERE user_id = 9001');
		self::assertSame([], $this->Leaves('user', 9001));
	}

	public function testUserKeysFollowOwnerAndReportTheSeparateMethodRestriction(): void
	{
		self::Pdo()->exec("INSERT INTO api_keys (id, user_id, api_key, expires, key_type, read_only) VALUES
			(9201, 9001, 'secret-default', now() + interval '1 hour', 'default', 0),
			(9202, 9001, 'secret-assistant', now() + interval '1 hour', 'mcp', 1),
			(9203, 9001, 'secret-expired', now() - interval '1 hour', 'default', 0),
			(9204, 9001, 'secret-feed', now() + interval '1 hour', 'special-purpose-calendar-ical', 0);
			INSERT INTO user_permissions (user_id, permission_id) SELECT 9001, id FROM permission_hierarchy WHERE name = 'PRODUCTS_CREATE'");
		self::assertSame(['key' => [9201, 9202, 9203], 'oauth' => []], $this->service->CredentialIds(9001, true, false));
		self::assertSame(['key' => [], 'oauth' => []], $this->service->CredentialIds(9001, false, false));
		self::assertFalse($this->service->Explain('key', 9201)['read_only']);
		self::assertTrue($this->service->Explain('key', 9202)['read_only']);
		$leaves = $this->Leaves('key', 9202);
		self::assertTrue($leaves['PRODUCTS_CREATE']['effective']);
		self::assertSame(['direct', 'key'], array_column($leaves['PRODUCTS_READ']['sources'], 'type'));
		self::assertSame('The key expired', $this->Leaves('key', 9203)['PRODUCTS_READ']['reason']);
		self::Pdo()->exec("UPDATE users SET disabled_at = now() WHERE id = 9001");
		self::assertFalse($this->Leaves('key', 9201)['PRODUCTS_READ']['effective']);
		$this->expectException(EInvalidApiQuery::class);
		$this->service->Explain('key', 9204);
	}

	public function testKeySelectionExplainsIneffectiveGrantsAndExcludesUnselectedOwnerRights(): void
	{
		self::Pdo()->exec("INSERT INTO api_keys (id, user_id, api_key, expires, scoped) VALUES
			(9201, 9001, 'secret-key', now() + interval '1 hour', 1);
			INSERT INTO api_key_permissions SELECT 9201, id FROM permission_hierarchy WHERE name IN ('PRODUCTS_READ', 'LOCATIONS_READ');
			INSERT INTO user_permissions (user_id, permission_id) SELECT 9001, id FROM permission_hierarchy WHERE name = 'PRODUCTS_CREATE'");
		$leaves = $this->Leaves('key', 9201);
		self::assertSame(['LOCATIONS_READ', 'PRODUCTS_READ'], array_keys($leaves));
		self::assertTrue($leaves['PRODUCTS_READ']['effective']);
		self::assertSame(['direct', 'key'], array_column($leaves['PRODUCTS_READ']['sources'], 'type'));
		self::assertSame('The owner does not hold this permission', $leaves['LOCATIONS_READ']['reason']);
		self::assertFalse($leaves['LOCATIONS_READ']['effective']);
		self::Pdo()->exec("UPDATE api_keys SET expires = now() WHERE id = 9201");
		self::assertSame('The key expired', $this->Leaves('key', 9201)['LOCATIONS_READ']['reason']);
	}

	public function testDeletingAUserKeyAlsoRemovesItsExplanation(): void
	{
		self::Pdo()->exec("INSERT INTO api_keys (id, user_id, api_key, expires)
			VALUES (9201, 9001, 'secret-issued', now() + interval '1 hour')");
		self::assertTrue($this->Leaves('key', 9201)['PRODUCTS_READ']['effective']);
		self::Pdo()->exec('DELETE FROM api_keys WHERE id = 9201');
		self::assertSame([], $this->service->CredentialIds(9001, true, false)['key']);
		$this->expectException(EInvalidApiQuery::class);
		$this->service->Explain('key', 9201);
	}

	public function testScopesIncludeFileReadsAndExposeTheOwnersLossWithoutBroadeningConsent(): void
	{
		self::Pdo()->exec("INSERT INTO oauth_clients (id, client_id, slot, redirect_uris, scopes, registration_token)
			VALUES (9301, 'sources', 'slot-01', '{https://example.invalid/callback}', '{victual:read.all,victual:stock}', 'secret-registration');
			INSERT INTO oauth_grants (id, oauth_client_id, user_id, scope_ceiling, used_scopes)
			VALUES (9401, 9301, 9001, '{victual:read.all,victual:stock}', '{victual:read.base,unknown}')");
		self::assertSame(['key' => [], 'oauth' => [9401]], $this->service->CredentialIds(9001, false, true));
		self::assertTrue($this->service->Explain('oauth', 9401)['read_only']);
		$leaves = $this->Leaves('oauth', 9401);
		self::assertEqualsCanonicalizing(OAuthScopes::PermissionsAcrossRoutes([OAuthScopes::READ_BASE]), array_keys($leaves));
		self::assertArrayHasKey('PRODUCT_PICTURES_READ', $leaves);
		self::assertArrayNotHasKey('SYSTEM_INFO_READ', $leaves);
		self::assertTrue($leaves['PRODUCTS_READ']['effective']);
		self::assertSame(['Direct', 'victual:read.base'], array_column($leaves['PRODUCTS_READ']['sources'], 'name'));
		self::Pdo()->exec("UPDATE oauth_grants SET used_scopes = '{victual:read.all,victual:read.base,victual:read.medications}'");
		$all = $this->Leaves('oauth', 9401);
		self::assertSame(['Direct', 'victual:read.all'], array_column($all['PRODUCTS_READ']['sources'], 'name'));
		self::assertSame(['victual:read.all'], array_column($all['CONSUMPTION_EVENTS_READ']['sources'], 'name'));
		self::assertSame(['victual:read.all'], array_column($all['PRODUCT_PICTURES_READ']['sources'], 'name'));
		self::Pdo()->exec("DELETE FROM user_permissions WHERE user_id = 9001;
			UPDATE oauth_grants SET scope_ceiling = '{victual:read.base,victual:stock}', used_scopes = '{victual:read.all,victual:stock}'");
		$leaves = $this->Leaves('oauth', 9401);
		self::assertFalse($this->service->Explain('oauth', 9401)['read_only']);
		self::assertArrayHasKey('STOCK_CONSUME', $leaves);
		self::assertArrayNotHasKey('CONSUMPTION_EVENTS_READ', $leaves);
		self::assertFalse($leaves['PRODUCTS_READ']['effective']);
		self::assertSame('The owner does not hold this permission', $leaves['PRODUCTS_READ']['reason']);
		self::assertSame(['scope'], array_column($leaves['PRODUCTS_READ']['sources'], 'type'));
		self::Pdo()->exec("UPDATE oauth_clients SET freed_at = now(), registration_token = NULL");
		self::assertSame('The client is no longer registered', $this->Leaves('oauth', 9401)['PRODUCTS_READ']['reason']);
		self::Pdo()->exec('UPDATE oauth_grants SET revoked_at = now()');
		self::assertSame('The grant was revoked', $this->Leaves('oauth', 9401)['PRODUCTS_READ']['reason']);
	}

	public function testWorkloadNamesItsExactVersionAndUnsupportedActions(): void
	{
		self::Pdo()->exec("SELECT victual_auth.add_package_version('sync', 1, ARRAY['PRODUCTS_READ', 'TASKS_READ']);
			SELECT victual_auth.add_package_version('sync', 2, ARRAY['LOCATIONS_READ']);
			INSERT INTO victual_auth.service_accounts (name) VALUES ('service')");
		$id = (int)self::Pdo()->query("INSERT INTO victual_auth.service_credentials
			(service_account_id, issuer, client_id, subject, package, version)
			SELECT id, '" . self::ISSUER . "', 'secret-client', 'secret-subject', 'sync', 1
			FROM victual_auth.service_accounts WHERE name = 'service' RETURNING id")->fetchColumn();
		$leaves = $this->Leaves('service', $id);
		self::assertSame(['PRODUCTS_READ', 'TASKS_READ'], array_keys($leaves));
		self::assertTrue($leaves['PRODUCTS_READ']['effective']);
		self::assertSame('sync v1', $leaves['PRODUCTS_READ']['sources'][0]['name']);
		self::assertSame('No workload route allows this permission', $leaves['TASKS_READ']['reason']);
		self::Pdo()->exec("UPDATE victual_auth.service_accounts SET revoked_at = now() WHERE name = 'service'");
		self::assertFalse($this->Leaves('service', $id)['PRODUCTS_READ']['effective']);
	}

	public function testCalendarExplainsFrozenEventReadsWithoutExposingTheOwnerOrSecret(): void
	{
		self::Pdo()->exec("INSERT INTO api_keys (id, user_id, key_type, api_key, expires)
			VALUES (9201, 9001, 'special-purpose-calendar-ical', 'secret-calendar', now() + interval '1 day');
			INSERT INTO user_permissions (user_id, permission_id) SELECT 9001, id FROM permission_hierarchy WHERE name = 'CALENDAR_VIEW'");
		$id = (int)self::Pdo()->query('SELECT id FROM victual_auth.service_credentials WHERE api_key_id = 9201')->fetchColumn();
		self::assertNull($this->service->Explain('service', $id)['owner_id']);
		$leaves = $this->Leaves('service', $id);
		self::assertCount(9, $leaves);
		self::assertTrue($leaves['PRODUCTS_READ']['effective']);
		self::assertFalse($leaves['STOCK_ENTRIES_READ']['effective']);
		self::assertSame('STOCK_VIEW', $leaves['PRODUCTS_READ']['sources'][0]['grant']);
		self::assertSame(['package'], array_column($leaves['PRODUCTS_READ']['sources'], 'type'));
		self::Pdo()->exec("UPDATE users SET disabled_at = now() WHERE id = 9001");
		self::assertSame('The user is disabled', $this->Leaves('service', $id)['CALENDAR_VIEW']['reason']);
		self::Pdo()->exec('UPDATE users SET disabled_at = NULL WHERE id = 9001;
			UPDATE victual_auth.service_credentials SET revoked_at = now() WHERE api_key_id = 9201');
		self::assertSame('The service credential was revoked', $this->Leaves('service', $id)['CALENDAR_VIEW']['reason']);
	}

	public function testRendererSurvivesDisabledProvisionerButNotDisabledWorker(): void
	{
		$worker = (int)self::Pdo()->query("INSERT INTO label_workers (name, configuration_mode) VALUES ('renderer', 'declared') RETURNING id")->fetchColumn();
		$issued = (new LabelWorkerCredentialService(self::Pdo()))->IssueRenderer($worker, 9001);
		$credential = self::Pdo()->prepare('SELECT id FROM victual_auth.service_credentials WHERE api_key_id = ?');
		$credential->execute([$issued['credential_id']]);
		$id = (int)$credential->fetchColumn();
		self::Pdo()->exec('UPDATE users SET disabled_at = now() WHERE id = 9001');
		self::assertTrue($this->Leaves('service', $id)['LABEL_ASSET_BYTES_READ']['effective']);
		self::Pdo()->exec('UPDATE label_workers SET active = 0');
		self::assertFalse($this->Leaves('service', $id)['LABEL_ASSET_BYTES_READ']['effective']);
	}

	public function testUnknownPrincipalDoesNotReturnAnEmptyGrantSet(): void
	{
		foreach (['user', 'key', 'service', 'oauth', 'invalid'] as $kind)
		{
			try
			{
				$this->service->Explain($kind, 999999);
				self::fail('The service returned a nonexistent principal');
			}
			catch (EInvalidApiQuery $error)
			{
				self::assertNotSame('', $error->getMessage());
			}
		}
	}
}
