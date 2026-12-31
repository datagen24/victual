<?php

namespace Victual\Tests\Pgsql;

use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Victual\Controllers\Api\EInvalidApiQuery;
use Victual\Controllers\Users\PermissionMissingException;
use Victual\Controllers\Users\User;
use Victual\Services\ServiceAccountsService;
use Victual\Tests\Support\PgsqlSchemaTestCase;

class ServiceAccountsServiceTest extends PgsqlSchemaTestCase
{
	use OAuthFixtures;

	private ServiceAccountsService $service;
	private ServerRequestInterface $request;
	private int $account;

	protected function setUp(): void
	{
		User::ResetCredentialCeilingForTest();
		self::Pdo()->beginTransaction();
		self::Pdo()->exec("INSERT INTO users (id, username, password) VALUES (9000, 'editor', 'fixture');
			INSERT INTO user_permissions (user_id, permission_id) SELECT 9000, id FROM permission_hierarchy WHERE name = 'ADMIN'");
		$this->request = (new ServerRequestFactory())->createServerRequest('POST', 'http://localhost/api/service-accounts');
		$this->service = ServiceAccountsService::GetInstance();
		$this->account = $this->service->CreateAccount($this->request, ' Inventory sync ');
	}

	protected function tearDown(): void
	{
		User::ResetCredentialCeilingForTest();
		self::Pdo()->rollBack();
	}

	private function Refuses(callable $action, string $exception = EInvalidApiQuery::class): void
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

	private function Inventory(string $kind): array
	{
		$rows = $this->service->GetInventory($this->request)[$kind];
		return $kind === 'versions' ? $rows : array_column($rows, null, 'id');
	}

	private function Version(string $package, int $number): array
	{
		foreach ($this->Inventory('versions') as $row)
		{
			if ($row['package'] === $package && $row['version'] === $number)
			{
				return $row;
			}
		}
		self::fail("No version $number of $package");
	}

	private function Bind(string $client, string $package = 'sync', int $version = 1, ?int $worker = null): int
	{
		return $this->service->IssueCredential($this->request, $this->account, $client, $package, $version, 'subject-' . $client, $worker);
	}

	public function testExpansionIsFrozenAndPublishingDoesNotRepinCredentials(): void
	{
		$service = $this->service;
		$request = $this->request;
		self::assertSame('Inventory sync', $this->Inventory('accounts')[$this->account]['name']);
		self::assertSame(1, $service->CreateVersion($request, 'sync', ['TASKS_VIEW', 'TASKS_READ', 'STOCK_PURCHASE']));
		$id = $this->Bind('worker');
		$initial = ['STOCK_PRICES_VIEW', 'STOCK_PURCHASE', 'TASKS_READ', 'TASK_CATEGORIES_READ'];
		self::assertSame($initial, $this->Version('sync', 1)['leaves']);
		self::Pdo()->exec("INSERT INTO permission_hierarchy (name, parent) SELECT 'TASKS_FUTURE_READ', id FROM permission_hierarchy WHERE name = 'TASKS_VIEW'");
		self::assertSame(2, $service->CreateVersion($request, 'sync', ['TASKS_VIEW', 'STOCK_CONSUME']));
		self::assertSame($initial, $this->Version('sync', 1)['leaves']);
		self::assertContains('TASKS_FUTURE_READ', $this->Version('sync', 2)['leaves']);
		self::assertContains('STOCK_CONSUME', $this->Version('sync', 2)['leaves']);
		self::assertSame(1, $this->Inventory('credentials')[$id]['version']);
		self::assertSame(self::ISSUER, $this->Inventory('credentials')[$id]['issuer']);
		self::assertSame(1, self::Number("SELECT count(*) FROM pg_locks WHERE pid = pg_backend_pid() AND locktype = 'advisory' AND classid = 334 AND objid = 42 AND granted"));
		self::assertSame(6, self::Number("SELECT count(*) FROM pg_locks WHERE pid = pg_backend_pid() AND mode = 'ShareRowExclusiveLock' AND granted
			AND relation IN ('user_permissions'::regclass, 'user_roles'::regclass, 'role_permissions'::regclass,
				'user_groups'::regclass, 'group_members'::regclass, 'group_roles'::regclass)"));
	}

	public function testAdministrationCannotBePackagedEvenByAnAdministrator(): void
	{
		foreach ([[], [1], ['bad' => 'LOCATIONS_READ'], ['UNKNOWN'], ['ADMIN'], ['USERS'], ['ROLES_READ'], ['GROUP_MEMBERS_UPDATE'],
			['API_KEYS_DELETE'], ['LABELS_ADMIN'], ['LABEL_WORKERS_UPDATE'], ['SERVICE_ACCOUNTS_MANAGE'], ['AUTH_AUDIT_VIEW'],
			['SYSTEM_INFO_READ'], ['LOCATIONS_READ', 'USER_ACCOUNTS_UPDATE'], ['LABEL_WORKER_REGISTER']] as $names)
		{
			$this->Refuses(fn () => $this->service->CreateVersion($this->request, 'sync', $names));
		}
		$this->Refuses(fn () => $this->service->CreateVersion($this->request, '  ', ['LOCATIONS_READ']));
		$this->Refuses(fn () => $this->service->CreateAccount($this->request, 'Inventory sync'));
		$this->Refuses(fn () => $this->service->CreateAccount($this->request, ' '));
		self::assertNotContains('sync', array_column($this->Inventory('versions'), 'package'));
	}

	public function testGrantsAreRecheckedAtPublishIssuePreviewAndCommit(): void
	{
		$service = $this->service;
		$request = $this->request;
		$service->CreateVersion($request, 'sync', ['LOCATIONS_READ']);
		$service->CreateVersion($request, 'sync', ['PRODUCTS_READ']);
		$id = $this->Bind('worker');
		$preview = $service->MoveCredential($request, $id, 'sync', 2, true);
		self::assertSame([$id], $preview['credential_ids']);
		self::assertSame(['LOCATIONS_READ'], $preview['removed']);
		self::assertSame(['PRODUCTS_READ'], $preview['added']);
		self::assertSame(1, $this->Inventory('credentials')[$id]['version']);
		$this->Refuses(fn () => $service->MoveCredential($request, $id, 'sync', 2));
		User::LimitCredentialTo(['SERVICE_ACCOUNTS_MANAGE', 'LOCATIONS_READ'], false);
		$this->Refuses(fn () => $service->CreateVersion($request, 'other', ['PRODUCTS_READ']), PermissionMissingException::class);
		$this->Refuses(fn () => $this->Bind('second', 'sync', 2), PermissionMissingException::class);
		$this->Refuses(fn () => $service->MoveCredential($request, $id, 'sync', 2, true), PermissionMissingException::class);
		$this->Refuses(fn () => $service->MoveCredential($request, $id, 'sync', 2, false, $preview['confirmation']), PermissionMissingException::class);
		self::assertSame(1, $this->Inventory('credentials')[$id]['version']);
		User::LimitCredentialTo([], false);
		$this->Refuses(fn () => $service->GetInventory($request), PermissionMissingException::class);
		$this->Refuses(fn () => $service->RevokeAccount($request, $this->account), PermissionMissingException::class);
		User::ResetCredentialCeilingForTest();
		self::assertSame($preview, $service->MoveCredential($request, $id, 'sync', 2, false, $preview['confirmation']));
		self::assertSame(2, $this->Inventory('credentials')[$id]['version']);
		$this->Refuses(fn () => $service->MoveCredential($request, $id, 'sync', 2, true));
	}

	public function testYouMustHoldTheExistingGrantBeforeChangingOrRevokingIt(): void
	{
		$service = $this->service;
		$request = $this->request;
		$service->CreateVersion($request, 'sync', ['PRODUCTS_READ', 'LOCATIONS_READ']);
		$service->CreateVersion($request, 'sync', ['LOCATIONS_READ']);
		$id = $this->Bind('first');
		$this->Bind('second', 'sync', 2);
		$move = $service->MoveCredential($request, $id, 'sync', 2, true);
		$bulk = $service->NarrowVersion($request, 'sync', 1, 2, true);
		User::LimitCredentialTo(['SERVICE_ACCOUNTS_MANAGE', 'LOCATIONS_READ'], false);
		$this->Refuses(fn () => $service->MoveCredential($request, $id, 'sync', 2, false, $move['confirmation']), PermissionMissingException::class);
		$this->Refuses(fn () => $service->NarrowVersion($request, 'sync', 1, 2, false, $bulk['confirmation']), PermissionMissingException::class);
		$this->Refuses(fn () => $service->RevokeAccount($request, $this->account), PermissionMissingException::class);
		$this->Refuses(fn () => $service->RevokeCredential($request, $id), PermissionMissingException::class);
		self::assertSame([false, false], array_column($this->Inventory('credentials'), 'revoked'));
		User::ResetCredentialCeilingForTest();
		$service->RevokeCredential($request, $id);
		User::LimitCredentialTo(['SERVICE_ACCOUNTS_MANAGE', 'LOCATIONS_READ'], false);
		$this->Refuses(fn () => $service->RetireVersion($request, 'sync', 1), PermissionMissingException::class);
		$service->RevokeAccount($request, $this->account);
		self::assertTrue($this->Inventory('accounts')[$this->account]['revoked']);
	}

	public function testBulkReductionRequiresCurrentPreviewAndAStrictSubset(): void
	{
		$service = $this->service;
		$request = $this->request;
		$service->CreateVersion($request, 'sync', ['PRODUCTS_READ', 'LOCATIONS_READ']);
		$service->CreateVersion($request, 'sync', ['LOCATIONS_READ']);
		$service->CreateVersion($request, 'sync', ['LOCATIONS_READ', 'STORES_READ']);
		$a = $this->Bind('one');
		$b = $this->Bind('two');
		$revoked = $this->Bind('revoked');
		$service->RevokeCredential($request, $revoked);
		$this->Refuses(fn () => $service->NarrowVersion($request, 'sync', 1, 3, true));
		$this->Refuses(fn () => $service->RetireVersion($request, 'sync', 1));
		$preview = $service->NarrowVersion($request, 'sync', 1, 2, true);
		self::assertSame([$a, $b], $preview['credential_ids']);
		self::assertSame([], $preview['added']);
		self::assertSame(['PRODUCTS_READ'], $preview['removed']);
		$c = $this->Bind('three');
		$this->Refuses(fn () => $service->NarrowVersion($request, 'sync', 1, 2, false, $preview['confirmation']));
		self::assertSame([1, 1, 1, 1], array_column($this->Inventory('credentials'), 'version'));
		$latest = $service->NarrowVersion($request, 'sync', 1, 2, true);
		self::assertSame([$a, $b, $c], $latest['credential_ids']);
		$service->NarrowVersion($request, 'sync', 1, 2, false, $latest['confirmation']);
		self::assertSame([2, 2, 1, 2], array_column($this->Inventory('credentials'), 'version'));
		$this->Refuses(fn () => $service->NarrowVersion($request, 'sync', 1, 2, true));
		$service->RetireVersion($request, 'sync', 1);
		self::assertTrue($this->Version('sync', 1)['retired']);
		$this->Refuses(fn () => $this->Bind('late'));
		$this->Refuses(fn () => $service->MoveCredential($request, $a, 'sync', 1, true));
	}

	public function testBindingsAreExclusiveAndAccountRevocationDisablesAllCredentials(): void
	{
		$service = $this->service;
		$request = $this->request;
		$service->CreateVersion($request, 'sync', ['LOCATIONS_READ']);
		self::link('already-linked', self::USER);
		self::client('slot-01', self::ALL_SCOPES);
		$delegated = self::Pdo()->query('SELECT client_id FROM oauth_clients')->fetchColumn();
		foreach (['', 'with spaces', 'victual', 'victual-mcp', 'victual-registration-adapter', 'victual-workload-disabler', 'victual-session-poller', 'victual-scim', $delegated] as $client)
		{
			$this->Refuses(fn () => $this->Bind($client));
		}
		foreach (['', 'already-linked', str_repeat('a', 256)] as $subject)
		{
			$this->Refuses(fn () => $service->IssueCredential($request, $this->account, 'worker', 'sync', 1, $subject));
		}
		$a = $this->Bind('one');
		$b = $this->Bind('two');
		$this->Refuses(fn () => $service->IssueCredential($request, $this->account, 'one', 'sync', 1, 'other'));
		$this->Refuses(fn () => $service->IssueCredential($request, $this->account, 'other', 'sync', 1, 'subject-one'));
		$service->RevokeAccount($request, $this->account);
		self::assertTrue($this->Inventory('accounts')[$this->account]['revoked']);
		self::assertTrue($this->Inventory('credentials')[$a]['revoked']);
		self::assertTrue($this->Inventory('credentials')[$b]['revoked']);
		$this->Refuses(fn () => $this->Bind('after'));
		$this->Refuses(fn () => $service->MoveCredential($request, $a, 'sync', 1, true));
		$this->Refuses(fn () => $service->RevokeCredential($request, $b));
		$service->RetireVersion($request, 'sync', 1);
	}

	public function testMachineRightsStayWithinTheirTypeAndWorker(): void
	{
		$service = $this->service;
		$request = $this->request;
		$type = 'special-key/label-worker';
		$worker = self::Number("INSERT INTO label_workers (name, configuration_mode) VALUES ('printer', 'declared') RETURNING id");
		$service->CreateVersion($request, 'sync', ['LOCATIONS_READ']);
		$this->Refuses(fn () => $service->CreateVersion($request, $type, ['LABEL_ASSET_BYTES_READ']));
		$this->Refuses(fn () => $this->Bind('printer', $type, 1));
		$this->Refuses(fn () => $this->Bind('printer', 'sync', 1, $worker));
		$this->Refuses(fn () => $this->Bind('printer', $type, 1, 99999));
		$id = $this->Bind('printer', $type, 1, $worker);
		self::assertSame($worker, $this->Inventory('credentials')[$id]['worker_id']);
		self::assertSame($type, $this->Inventory('credentials')[$id]['maximum_package']);
		$this->Refuses(fn () => $service->MoveCredential($request, $id, 'sync', 1, true));
		$this->Refuses(fn () => $service->MoveCredential($request, $id, 'special-key/label-verifier', 1, true));
		User::LimitCredentialTo(['SERVICE_ACCOUNTS_MANAGE'], false);
		$this->Refuses(fn () => $service->CreateVersion($request, $type, ['LABEL_WORKER_REGISTER']), PermissionMissingException::class);
		$this->Refuses(fn () => $this->Bind('other', $type, 1, $worker), PermissionMissingException::class);
		User::ResetCredentialCeilingForTest();
		self::assertSame(2, $service->CreateVersion($request, $type, ['LABEL_WORKER_REGISTER']));
		$change = $service->MoveCredential($request, $id, $type, 2, true);
		self::assertContains('LABEL_ATTEMPTS_CLAIM', $change['removed']);
		$service->MoveCredential($request, $id, $type, 2, false, $change['confirmation']);
		self::assertSame(2, $this->Inventory('credentials')[$id]['version']);
	}

	public function testClassicPinsAreNarrowedByCredentialAndSecretsStayPrivate(): void
	{
		$service = $this->service;
		$request = $this->request;
		$type = 'special-key/calendar-sharing';
		$key = self::Number("INSERT INTO api_keys (user_id, key_type, api_key, expires)
			VALUES (9000, 'special-purpose-calendar-ical', 'private-url-secret', now() + interval '1 day') RETURNING id");
		$row = array_values($this->Inventory('credentials'))[0];
		$id = $row['id'];
		self::assertSame($key, $row['api_key_id']);
		self::assertSame($type, $row['maximum_package']);
		self::assertSame($type, $this->Inventory('accounts')[$row['service_account_id']]['builtin_package']);
		self::assertStringNotContainsString('private-url-secret', json_encode($service->GetInventory($request)));
		$this->Refuses(fn () => $service->RevokeAccount($request, $row['service_account_id']));
		$this->Refuses(fn () => $service->RetireVersion($request, $type, 1));
		$this->Refuses(fn () => $service->CreateVersion($request, $type, ['TASKS_VIEW']));
		$this->Refuses(fn () => $service->CreateVersion($request, $type, ['CALENDAR_VIEW', 'LOCATIONS_READ']));
		$this->Refuses(fn () => $this->Bind('calendar', $type, 1));
		$service->CreateVersion($request, 'sync', ['LOCATIONS_READ']);
		$this->Refuses(fn () => $service->IssueCredential($request, $row['service_account_id'], 'worker', 'sync', 1, 'subject'));
		$this->Refuses(fn () => $service->MoveCredential($request, $id, 'sync', 1, true));
		$service->CreateVersion($request, $type, ['CALENDAR_VIEW']);
		$preview = $service->MoveCredential($request, $id, $type, 2, true);
		self::assertContains('TASKS_VIEW', $preview['removed']);
		$service->MoveCredential($request, $id, $type, 2, false, $preview['confirmation']);
		self::Pdo()->exec("UPDATE api_keys SET expires = now() - interval '1 hour' WHERE id = $key");
		$service->RevokeCredential($request, $id);
		self::assertTrue($this->Inventory('credentials')[$id]['revoked']);
	}
}
