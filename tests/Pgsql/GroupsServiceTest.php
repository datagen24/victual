<?php

namespace Victual\Tests\Pgsql;

use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Victual\Controllers\Api\EInvalidApiQuery;
use Victual\Controllers\Users\PermissionMissingException;
use Victual\Controllers\Users\User;
use Victual\Services\GroupsService;
use Victual\Services\RolesService;
use Victual\Services\ServiceAccountsService;
use Victual\Tests\Support\PgsqlSchemaTestCase;

class GroupsServiceTest extends PgsqlSchemaTestCase
{
	private const PREVIEW_READS = ['GROUPS_READ', 'USER_ACCOUNTS_READ', 'ROLES_READ', 'PERMISSIONS_READ', 'ROLE_PERMISSIONS_READ'];

	private GroupsService $groups;
	private ServerRequestInterface $request;
	private int $id;

	protected function setUp(): void
	{
		User::ResetCredentialCeilingForTest();
		self::Pdo()->beginTransaction();
		self::Pdo()->exec("INSERT INTO users (id, username, password) VALUES
			(9000, 'editor', 'fixture'), (9001, 'first', 'fixture'), (9002, 'second', 'fixture');
			INSERT INTO user_permissions (user_id, permission_id) SELECT 9000, id FROM permission_hierarchy WHERE name = 'ADMIN';
			INSERT INTO roles (id, code, name, builtin) VALUES (9101, 'ITEMS', 'Items', 0), (9102, 'PLACES', 'Places', 0);
			INSERT INTO role_permissions (role_id, permission_id) SELECT 9101, id FROM permission_hierarchy WHERE name = 'PRODUCTS_READ';
			INSERT INTO role_permissions (role_id, permission_id) SELECT 9102, id FROM permission_hierarchy WHERE name = 'LOCATIONS_READ'");
		$this->groups = GroupsService::GetInstance();
		$this->request = (new ServerRequestFactory())->createServerRequest('PUT', 'http://localhost/api/groups');
		$this->id = $this->groups->CreateGroup($this->request, ' Kitchen ', null);
	}

	protected function tearDown(): void
	{
		User::ResetCredentialCeilingForTest();
		self::Pdo()->rollBack();
	}

	private function Refuses(callable $action, string $exception = PermissionMissingException::class): void
	{
		try
		{
			$action();
			self::fail('The service accepted a forbidden change');
		}
		catch (PermissionMissingException | EInvalidApiQuery $error)
		{
			self::assertInstanceOf($exception, $error);
		}
	}

	public function testManualGroupAndInvalidChanges(): void
	{
		$group = ['id' => $this->id, 'name' => 'Kitchen', 'description' => null, 'managed' => false];
		self::assertSame([$group], $this->groups->GetGroups());
		self::assertSame($group + ['members' => [], 'roles' => []], $this->groups->GetGroup($this->id));
		$this->groups->EditGroup($this->request, $this->id, 'Kitchen', 'Cooks');
		self::assertSame('Cooks', $this->groups->GetGroup($this->id)['description']);
		$this->Refuses(fn () => $this->groups->CreateGroup($this->request, ' Kitchen', null), EInvalidApiQuery::class);
		$this->Refuses(fn () => $this->groups->EditGroup($this->request, $this->id, ' ', null), EInvalidApiQuery::class);
		$this->Refuses(fn () => $this->groups->SetMembers($this->request, $this->id, [9001, 99999]), EInvalidApiQuery::class);
		$this->Refuses(fn () => $this->groups->SetRoles($this->request, $this->id, [9101, 99999]), EInvalidApiQuery::class);
		self::assertSame([], $this->groups->GetGroup($this->id)['members']);
		self::assertSame([], $this->groups->GetGroup($this->id)['roles']);
		$this->groups->DeleteGroup($this->request, $this->id);
		$this->Refuses(fn () => $this->groups->GetGroup($this->id), EInvalidApiQuery::class);
	}

	public function testPreviewSubtractsOverlappingSourcesAndNeverChangesMembershipOrGrants(): void
	{
		$request = $this->request;
		$this->groups->SetRoles($request, $this->id, [9101, 9102]);
		self::Pdo()->exec("INSERT INTO user_permissions (user_id, permission_id) SELECT 9001, id FROM permission_hierarchy WHERE name = 'PRODUCTS_READ';
			INSERT INTO user_roles (user_id, role_id) VALUES (9002, 9102)");
		$other = $this->groups->CreateGroup($request, 'Garden', null);
		$this->groups->SetRoles($request, $other, [9101]);
		$this->groups->SetMembers($request, $other, [9002]);
		$preview = $this->groups->SetMembers($request, $this->id, [9002, 9001], true);
		self::assertSame([9001], array_column($preview['users'], 'user_id'));
		self::assertSame(['LOCATIONS_READ'], $preview['users'][0]['added']);
		self::assertSame([], $this->groups->GetGroup($this->id)['members']);
		self::assertSame(['PRODUCTS_READ'], User::HeldPermissionNames(9001));
		$this->groups->SetMembers($request, $this->id, [9002, 9001]);
		self::assertEqualsCanonicalizing(['PRODUCTS_READ', 'LOCATIONS_READ'], User::HeldPermissionNames(9001));
		$remove = $this->groups->SetRoles($request, $this->id, [9101], true);
		self::assertSame([9001], array_column($remove['users'], 'user_id'));
		self::assertSame(['LOCATIONS_READ'], $remove['users'][0]['removed']);
		self::assertSame($remove, $this->groups->SetMembers($request, $this->id, [9002], true));
		self::assertSame($remove, $this->groups->DeleteGroup($request, $this->id, true));
		self::assertSame([9101, 9102], $this->groups->GetGroup($this->id)['roles']);
		$this->groups->DeleteGroup($request, $this->id);
		self::assertSame(['PRODUCTS_READ'], User::HeldPermissionNames(9001));
		self::assertEqualsCanonicalizing(['PRODUCTS_READ', 'LOCATIONS_READ'], User::HeldPermissionNames(9002));
	}

	public function testRoleEditsReachDirectAndIndirectHoldersOnceAndCheckBoth(): void
	{
		$request = $this->request;
		$this->groups->SetRoles($request, $this->id, [9101]);
		$this->groups->SetMembers($request, $this->id, [9001, 9002]);
		self::Pdo()->exec('INSERT INTO user_roles (user_id, role_id) VALUES (9002, 9101)');
		$locations = (int)self::Pdo()->query('SELECT permission_id FROM role_permissions WHERE role_id = 9102')->fetchColumn();
		$preview = $this->groups->PreviewRolePermissions($request, 9101, [$locations]);
		self::assertSame([9001, 9002], array_column($preview['users'], 'user_id'));
		self::assertSame([['LOCATIONS_READ'], ['LOCATIONS_READ']], array_column($preview['users'], 'added'));
		self::assertSame([['PRODUCTS_READ'], ['PRODUCTS_READ']], array_column($preview['users'], 'removed'));
		self::assertSame(['PRODUCTS_READ'], User::HeldPermissionNames(9001));
		RolesService::GetInstance()->SetPermissions($request, 9101, [$locations]);
		self::assertSame(['LOCATIONS_READ'], User::HeldPermissionNames(9001));
		self::Pdo()->exec("INSERT INTO user_permissions (user_id, permission_id) SELECT 9001, id FROM permission_hierarchy WHERE name = 'ADMIN'");
		User::LimitCredentialTo([...self::PREVIEW_READS, 'ROLE_PERMISSIONS_UPDATE', 'LOCATIONS_READ', 'GROUP_MEMBERS_UPDATE', 'GROUPS_DELETE', 'GROUPS_UPDATE']);
		$this->Refuses(fn () => $this->groups->PreviewRolePermissions($request, 9101, []));
		$this->Refuses(fn () => RolesService::GetInstance()->SetPermissions($request, 9101, []));
		$this->Refuses(fn () => $this->groups->SetMembers($request, $this->id, []));
		$this->Refuses(fn () => $this->groups->SetRoles($request, $this->id, []));
		$this->Refuses(fn () => $this->groups->DeleteGroup($request, $this->id));
		self::assertSame([9001, 9002], $this->groups->GetGroup($this->id)['members']);
	}

	public function testCallerMustHoldProposedAndExistingGrantsAndMayNotAddAMorePowerfulMember(): void
	{
		$request = $this->request;
		$this->groups->SetRoles($request, $this->id, [9101]);
		self::Pdo()->exec('INSERT INTO user_roles (user_id, role_id) VALUES (9002, 9102)');
		User::LimitCredentialTo([...self::PREVIEW_READS, 'GROUPS_UPDATE', 'GROUP_MEMBERS_UPDATE', 'PRODUCTS_READ']);
		$this->Refuses(fn () => $this->groups->SetMembers($request, $this->id, [9002], true));
		$this->Refuses(fn () => $this->groups->SetMembers($request, $this->id, [9002]));
		$this->Refuses(fn () => $this->groups->SetRoles($request, $this->id, [9102]));
		$this->groups->SetMembers($request, $this->id, [9001]);
		User::LimitCredentialTo(['GROUP_MEMBERS_UPDATE']);
		$this->Refuses(fn () => $this->groups->SetMembers($request, $this->id, []));
		self::assertSame(['PRODUCTS_READ'], User::HeldPermissionNames(9001));
	}

	public function testPreviewsRecheckReadsUnderTheSameLockAsGrantChanges(): void
	{
		$request = $this->request;
		GroupsService::CheckPreviewReads($request);
		GroupsService::CheckPreviewReads($request, true);
		// Losing a read after the route check must prevent a preview, even if the write is still allowed.
		User::LimitCredentialTo(['GROUP_MEMBERS_UPDATE', 'GROUPS_UPDATE', 'GROUPS_DELETE', 'ROLES_DELETE', 'ROLE_PERMISSIONS_UPDATE', 'PRODUCTS_READ']);
		$this->Refuses(fn () => $this->groups->SetMembers($request, $this->id, [9001], true));
		$this->Refuses(fn () => $this->groups->SetRoles($request, $this->id, [9101], true));
		$this->Refuses(fn () => $this->groups->DeleteGroup($request, $this->id, true));
		$this->Refuses(fn () => $this->groups->PreviewRolePermissions($request, 9101, []));
		$this->Refuses(fn () => $this->groups->PreviewRoleDeletion($request, 9101));
		$this->groups->SetMembers($request, $this->id, [9001]);
		self::assertSame([9001], $this->groups->GetGroup($this->id)['members']);
		$locks = self::Pdo()->query("SELECT relname FROM pg_locks l JOIN pg_class c ON c.oid = l.relation
			WHERE l.pid = pg_backend_pid() AND l.mode = 'ShareRowExclusiveLock' AND l.granted")->fetchAll(\PDO::FETCH_COLUMN);
		foreach (['user_permissions', 'user_roles', 'role_permissions', 'user_groups', 'group_members', 'group_roles'] as $table)
		{
			self::assertContains($table, $locks);
		}
	}

	public function testRolePreviewCountsOnlyKeysThatCouldGainTheNewPermission(): void
	{
		$this->groups->SetMembers($this->request, $this->id, [9001]);
		self::Pdo()->exec("INSERT INTO api_keys (id, user_id, api_key, expires, scoped) VALUES
			(9201, 9001, 'product', now() + interval '1 day', 1),
			(9202, 9001, 'other', now() + interval '1 day', 1),
			(9203, 9001, 'empty', now() + interval '1 day', 1);
			INSERT INTO api_key_permissions SELECT 9201, id FROM permission_hierarchy WHERE name = 'PRODUCTS_READ';
			INSERT INTO api_key_permissions SELECT 9202, id FROM permission_hierarchy WHERE name = 'LOCATIONS_READ'");
		$impact = $this->groups->SetRoles($this->request, $this->id, [9101], true);
		self::assertSame([9201], $impact['users'][0]['api_key_ids']);
	}

	public function testRoleDeletionPreviewRemovesAllAssignmentsButKeepsOverlappingGrants(): void
	{
		$this->groups->SetRoles($this->request, $this->id, [9101]);
		$this->groups->SetMembers($this->request, $this->id, [9001, 9002]);
		self::Pdo()->exec("INSERT INTO user_roles (user_id, role_id) VALUES (9001, 9101);
			INSERT INTO user_permissions (user_id, permission_id) SELECT 9002, id FROM permission_hierarchy WHERE name = 'PRODUCTS_READ';
			INSERT INTO api_keys (id, user_id, api_key, expires) VALUES (9201, 9001, 'fixture-role', now() + interval '1 day')");
		$impact = $this->groups->PreviewRoleDeletion($this->request, 9101);
		self::assertSame([9001], array_column($impact['users'], 'user_id'));
		self::assertSame([], $impact['users'][0]['added']);
		self::assertSame(['PRODUCTS_READ'], $impact['users'][0]['removed']);
		self::assertSame([9201], $impact['users'][0]['api_key_ids']);
		self::assertSame([9101], $this->groups->GetGroup($this->id)['roles']);
		self::assertSame(['PRODUCTS_READ'], User::HeldPermissionNames(9001));
		self::assertSame(['PRODUCTS_READ'], User::HeldPermissionNames(9002));
		$builtin = (int)self::Pdo()->query("SELECT id FROM roles WHERE code = 'GUEST'")->fetchColumn();
		$this->Refuses(fn () => $this->groups->PreviewRoleDeletion($this->request, $builtin), EInvalidApiQuery::class);
	}

	public function testProviderControlsMembershipAndLocalEditorsControlRoles(): void
	{
		self::Pdo()->exec("UPDATE user_groups SET provider_mapping = 'private-mapping'");
		$this->groups->SetRoles($this->request, $this->id, [9101]);
		$group = $this->groups->GetGroup($this->id);
		self::assertTrue($group['managed']);
		self::assertArrayNotHasKey('provider_mapping', $group);
		self::assertSame([9101], $group['roles']);
		$this->Refuses(fn () => $this->groups->SetMembers($this->request, $this->id, [9001]), EInvalidApiQuery::class);
		$this->Refuses(fn () => $this->groups->DeleteGroup($this->request, $this->id), EInvalidApiQuery::class);
	}

	public function testPreviewCountsOnlyCalendarLinksWhosePinnedReadsChange(): void
	{
		self::Pdo()->exec("INSERT INTO api_keys (id, user_id, key_type, api_key, expires)
			VALUES (9201, 9001, 'special-purpose-calendar-ical', 'private-calendar', now() + interval '1 day')");
		$this->groups->SetMembers($this->request, $this->id, [9001]);
		$preview = fn ($roles) => $this->groups->SetRoles($this->request, $this->id, $roles, true)['users'][0];
		// An event read alone cannot open the feed.
		self::assertSame([], $preview([9101])['api_key_ids']);
		self::Pdo()->exec("INSERT INTO user_permissions (user_id, permission_id)
			SELECT 9001, id FROM permission_hierarchy WHERE name = 'CALENDAR_VIEW'");
		self::assertSame([], $preview([9102])['api_key_ids']);
		$impact = $preview([9101]);
		self::assertSame([9201], $impact['api_key_ids']);
		self::assertStringNotContainsString('private-calendar', json_encode($impact));
		User::LimitCredentialTo([...self::PREVIEW_READS, 'GROUPS_UPDATE', 'PRODUCTS_READ', 'CALENDAR_VIEW']);
		$redacted = $preview([9101]);
		self::assertSame(1, $redacted['api_key_count']);
		self::assertSame([], $redacted['api_key_ids']);
		User::ResetCredentialCeilingForTest();
		$this->groups->SetRoles($this->request, $this->id, [9101]);
		self::assertSame([9201], $preview([])['api_key_ids']);
		$service = ServiceAccountsService::GetInstance();
		$id = (int)self::Pdo()->query('SELECT id FROM victual_auth.service_credentials WHERE api_key_id = 9201')->fetchColumn();
		$package = 'special-key/calendar-sharing';
		$version = $service->CreateVersion($this->request, $package, ['CALENDAR_VIEW']);
		$move = $service->MoveCredential($this->request, $id, $package, $version, true);
		$service->MoveCredential($this->request, $id, $package, $version, false, $move['confirmation']);
		self::assertSame([], $preview([])['api_key_ids']);
		self::Pdo()->exec("DELETE FROM user_permissions WHERE user_id = 9001;
			UPDATE role_permissions SET permission_id = (SELECT id FROM permission_hierarchy WHERE name = 'CALENDAR_VIEW') WHERE role_id = 9101");
		self::assertSame([9201], $preview([])['api_key_ids']);
		self::Pdo()->exec("UPDATE api_keys SET expires = now() - interval '1 day' WHERE id = 9201");
		self::assertSame([], $preview([])['api_key_ids']);
		self::Pdo()->exec("UPDATE api_keys SET expires = now() + interval '1 day' WHERE id = 9201");
		$service->RevokeCredential($this->request, $id);
		self::assertSame([], $preview([])['api_key_ids']);
	}

	public function testCredentialPreviewFiltersExpiredKeysAndUnusedOrRevokedScopesAndRedactsIds(): void
	{
		self::Pdo()->exec("UPDATE role_permissions SET permission_id = (SELECT id FROM permission_hierarchy WHERE name = 'PRODUCT_PICTURES_READ')
			WHERE role_id = 9101;
			INSERT INTO api_keys (id, user_id, api_key, expires) VALUES
			(9201, 9001, 'fixture-active', now() + interval '1 day'), (9202, 9001, 'fixture-expired', now() - interval '1 day');
			INSERT INTO oauth_clients (id, client_id, slot, redirect_uris, scopes, registration_token)
			SELECT i, 'client-' || i, 'slot-' || i, '{https://example.invalid/callback}', '{victual:read.all}',
				CASE WHEN i <> 9304 THEN 'registration-' || i END FROM generate_series(9301, 9304) i;
			INSERT INTO oauth_grants (id, oauth_client_id, user_id, scope_ceiling, used_scopes, revoked_at) VALUES
			(9401, 9301, 9001, '{victual:read.all}', '{victual:read.base}', NULL),
			(9402, 9302, 9001, '{victual:read.all}', '{victual:read.medications}', NULL),
			(9403, 9303, 9001, '{victual:read.all}', '{victual:read.base}', now()),
			(9404, 9304, 9001, '{victual:read.all}', '{victual:read.base}', NULL)");
		$this->groups->SetRoles($this->request, $this->id, [9101]);
		$preview = fn () => $this->groups->SetMembers($this->request, $this->id, [9001], true)['users'][0];
		$impact = $preview();
		self::assertSame('first', $impact['username']);
		self::assertSame(['PRODUCT_PICTURES_READ'], $impact['added']);
		self::assertSame([9201], $impact['api_key_ids']);
		self::assertSame([9401], $impact['oauth_grant_ids']);
		self::assertStringNotContainsString('fixture', json_encode($impact));
		User::LimitCredentialTo([...self::PREVIEW_READS, 'GROUP_MEMBERS_UPDATE', 'PRODUCT_PICTURES_READ', 'AUTH_AUDIT_VIEW']);
		$audit = $preview();
		self::assertSame([], $audit['api_key_ids']);
		self::assertSame([9401], $audit['oauth_grant_ids']);
		User::LimitCredentialTo([...self::PREVIEW_READS, 'GROUP_MEMBERS_UPDATE', 'PRODUCT_PICTURES_READ']);
		$redacted = $preview();
		self::assertSame([], $redacted['api_key_ids']);
		self::assertSame([], $redacted['oauth_grant_ids']);
		self::assertSame(1, $redacted['api_key_count']);
		self::assertSame(1, $redacted['oauth_grant_count']);
	}
}
