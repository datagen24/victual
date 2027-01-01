<?php

namespace Victual\Tests\Pgsql;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Victual\Controllers\Users\User;
use Victual\Services\ApiKeyService;
use Victual\Services\Labels\LabelWorkerCredentialService;
use Victual\Services\SessionService;
use Victual\Services\UsersService;
use Victual\Tests\Support\PgsqlSchemaTestCase;
use Victual\Tests\Support\Subprocess;

/**
 * A disabled user (ADR-0067 decision 6, plan 47 piece 1): refused on the next request whatever
 * the credential, with everything they recorded kept, by somebody who may administer them, and
 * never the last enabled administrator who can log in with a password.
 *
 * Every request is a process of its own, through the production middleware stack, for the
 * reason AuthStackTest gives.
 */
class DisabledUserTest extends PgsqlSchemaTestCase
{
	/** An administrator with a password, who does the disabling. */
	private const ADMIN = 9600;

	/** The user who is disabled: holds ADMIN, so that nothing but the flag can refuse them. */
	private const TARGET = 9601;

	/** Holds USERS_EDIT and little else, so may not administer an administrator. */
	private const EDITOR = 9602;

	private const WORKER = 96;
	private const PASSWORD = 'disabled user fixture password';

	private static PDO $db;
	private static string $adminKey;

	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();
		self::$db = self::Pdo();
	}

	protected function setUp(): void
	{
		User::ResetCredentialCeilingForTest();
		self::MigratorPdo()->exec('TRUNCATE label_workers CASCADE');
		self::$db->exec('DELETE FROM sessions; DELETE FROM api_keys; DELETE FROM login_attempts; DELETE FROM user_permissions; DELETE FROM user_roles; DELETE FROM users');

		$insert = self::$db->prepare('INSERT INTO users (id, username, password) VALUES (?, ?, ?)');
		$hash = password_hash(self::PASSWORD, PASSWORD_ARGON2ID);
		$insert->execute([self::ADMIN, 'disable-admin', $hash]);
		$insert->execute([self::TARGET, 'disable-target', $hash]);
		$insert->execute([self::EDITOR, 'disable-editor', $hash]);
		self::Grant(self::ADMIN, 'ADMIN');
		self::Grant(self::TARGET, 'ADMIN');
		self::Grant(self::EDITOR, 'USERS_EDIT');
		self::$adminKey = self::Key(self::ADMIN);
	}

	protected function tearDown(): void
	{
		User::ResetCredentialCeilingForTest();
	}

	private static function Grant(int $userId, string $permission): void
	{
		self::$db->prepare('INSERT INTO user_permissions (user_id, permission_id) SELECT ?, id FROM permission_hierarchy WHERE name = ?')
			->execute([$userId, $permission]);
	}

	private static function Key(int $userId, string $type = ApiKeyService::API_KEY_TYPE_DEFAULT): string
	{
		$key = bin2hex(random_bytes(25));
		self::$db->prepare("INSERT INTO api_keys (api_key, key_hint, user_id, expires, key_type) VALUES (?, ?, ?, now() + interval '30 days', ?)")
			->execute([ApiKeyService::StoredValueOf($key, $type), substr($key, -4), $userId, $type]);

		return $key;
	}

	private static function Session(int $userId): string
	{
		$key = bin2hex(random_bytes(25));
		self::$db->prepare("INSERT INTO sessions (session_key, user_id, expires) VALUES (?, ?, now() + interval '30 days')")
			->execute([SessionService::HashKey($key), $userId]);

		return $key;
	}

	private static function WorkerCredential(int $userId): string
	{
		self::$db->exec("INSERT INTO label_workers (id, name, configuration_mode, active) VALUES (" . self::WORKER . ", 'disable-worker', 'declared', 1)");
		self::$db->beginTransaction();
		$issued = (new LabelWorkerCredentialService(self::$db))->IssueDeclared(self::WORKER, $userId);
		self::$db->commit();

		return $issued['credential'];
	}

	/** Sets the flag directly, for a test about what a disabled user meets. */
	private static function MarkDisabled(int $userId, bool $disabled = true): void
	{
		self::$db->exec('UPDATE users SET disabled_at = ' . ($disabled ? 'now()' : 'NULL') . ' WHERE id = ' . $userId);
	}

	private static function IsMarkedDisabled(int $userId): bool
	{
		return (bool)self::$db->query('SELECT disabled_at IS NOT NULL FROM users WHERE id = ' . $userId)->fetchColumn();
	}

	private static function Send(string $method, string $path, array $options = []): array
	{
		$settings = $options['settings'] ?? [];
		unset($options['settings']);

		$env = array_merge(array_filter(array_merge($_SERVER, $_ENV), 'is_scalar'), [
			'RBAC_TEST_SCHEMA' => self::Schema(),
			'PHPUNIT_DB_NAME' => getenv('PHPUNIT_DB_NAME'),
			'VICTUAL_DATAPATH' => getenv('VICTUAL_DATAPATH'),
			'PGHOST' => getenv('PGHOST'),
			'PGPORT' => getenv('PGPORT'),
			'PGUSER' => getenv('PGUSER'),
			'PGPASSWORD' => getenv('PGPASSWORD'),
			'VICTUAL_ROOT' => VICTUAL_ROOT_PATH
		]);

		foreach ($settings as $name => $value)
		{
			$env['VICTUAL_' . $name] = $value;
		}

		$spec = base64_encode(json_encode(['method' => $method, 'path' => $path] + $options));
		$finished = Subprocess::Completed(Subprocess::run([PHP_BINARY, __DIR__ . '/authstack-subprocess-helper.php', $spec], $env));
		$result = json_decode((string)$finished['stdout'], true);
		self::assertIsArray($result, "no JSON for $method $path: " . $finished['stdout'] . $finished['stderr']);

		return $result;
	}

	private static function WithKey(string $key, array $options = []): array
	{
		return ['headers' => ['VICTUAL-API-KEY' => $key]] + $options;
	}

	private static function Location(array $response): string
	{
		return array_change_key_case($response['headers'])['location'][0] ?? '';
	}

	/** @return array<string, array{\Closure(): array, int}> a request by the target, and its status while enabled */
	public static function credentials(): array
	{
		$proxy = ['AUTH_CLASS' => 'Victual\\Middleware\\Auth\\ReverseProxyAuthMiddleware', 'REVERSE_PROXY_AUTH_USE_ENV' => 'true'];

		return [
			'session' => [fn() => ['GET', '/api/user', ['cookie' => self::Session(self::TARGET)]], 200],
			'API key' => [fn() => ['GET', '/api/user', self::WithKey(self::Key(self::TARGET))], 200],
			'calendar key' => [fn() => ['GET', '/api/calendar/ical?secret=' . self::Key(self::TARGET, ApiKeyService::API_KEY_TYPE_SPECIAL_PURPOSE_CALENDAR_ICAL), []], 200],
			'proxy identity' => [fn() => ['GET', '/api/user', ['server' => ['REMOTE_USER' => 'disable-target'], 'settings' => $proxy]], 200],
			'API key behind the proxy' => [fn() => ['GET', '/api/user', self::WithKey(self::Key(self::TARGET), ['server' => ['REMOTE_USER' => 'disable-target'], 'settings' => $proxy])], 200],
		];
	}

	/** The same credential works, is refused on the next request, and works again once enabled. */
	#[DataProvider('credentials')]
	public function testEveryCredentialOfADisabledUserIsRefused(\Closure $request, int $enabledStatus): void
	{
		$arguments = $request();

		$before = self::Send(...$arguments);
		self::assertSame($enabledStatus, $before['status'], $before['body']);

		self::MarkDisabled(self::TARGET);
		$refused = self::Send(...$arguments);
		self::assertSame(401, $refused['status'], $refused['body']);
		self::assertSame(['error_message' => 'Unauthorized'], json_decode($refused['body'], true), 'the refusal does not say why');

		self::MarkDisabled(self::TARGET, false);
		self::assertSame($enabledStatus, self::Send(...$arguments)['status']);
	}

	public function testAnAgentCanUseItsKeyButCannotSignIn(): void
	{
		self::$db->exec("INSERT INTO users (id, username, password, password_unusable, kind, administrator_id)
			VALUES (9603, 'automation', '', 1, 'agent', " . self::ADMIN . ")");
		$key = self::Key(9603);
		$proxy = [
			'server' => ['REMOTE_USER' => 'automation'],
			'settings' => ['AUTH_CLASS' => 'Victual\\Middleware\\Auth\\ReverseProxyAuthMiddleware', 'REVERSE_PROXY_AUTH_USE_ENV' => 'true']
		];
		$login = self::Send('POST', '/login', ['body' => ['username' => 'automation', 'password' => self::PASSWORD]]);
		self::assertStringEndsWith('/login?invalid=true', self::Location($login));
		self::assertSame(1, (int)self::$db->query("SELECT count(*) FROM login_attempts WHERE username = 'automation'")->fetchColumn());
		self::assertSame(401, self::Send('GET', '/api/user', $proxy)['status']);
		self::assertSame(0, (int)self::$db->query('SELECT count(*) FROM sessions WHERE user_id = 9603')->fetchColumn());

		$stale = ['cookie' => self::Session(9603)];
		self::assertSame(401, self::Send('GET', '/api/user', $stale)['status']);
		self::assertStringEndsWith('/login', self::Location(self::Send('GET', '/users', $stale)));
		foreach ([[], $proxy] as $options)
		{
			$response = self::Send('GET', '/api/user', self::WithKey($key, $options));
			self::assertSame(200, $response['status'], $response['body']);
			self::assertSame('automation', json_decode($response['body'], true)[0]['username']);
		}
		self::MarkDisabled(9603);
		self::assertSame(401, self::Send('GET', '/api/user', self::WithKey($key))['status']);
	}

	public function testOnlyHumanAdministratorsCanCreateAgentsAndTransferResponsibility(): void
	{
		$admin = self::WithKey(self::$adminKey);
		$agent = ['username' => 'household-bot', 'kind' => 'agent'];
		self::Grant(self::EDITOR, 'USER_ACCOUNTS_CREATE');
		$editor = self::WithKey(self::Key(self::EDITOR));
		self::assertSame(403, self::Send('POST', '/api/users', $editor + ['body' => $agent])['status']);
		foreach ([['kind' => 'other'], ['administrator_id' => self::TARGET], ['password' => ''], ['password_base64' => 'YQ=='], ['first_name' => []]] as $invalid)
		{
			self::assertSame(400, self::Send('POST', '/api/users', $admin + ['body' => $invalid + $agent])['status']);
		}
		$created = self::Send('POST', '/api/users', $admin + ['body' => $agent]);
		self::assertSame(204, $created['status'], $created['body']);
		$id = (int)self::$db->query("SELECT id FROM users WHERE username = 'household-bot' AND password = '' AND password_unusable = 1")->fetchColumn();
		self::assertGreaterThan(0, $id);
		self::assertSame(0, (int)self::$db->query("SELECT count(*) FROM user_permissions_resolved WHERE user_id = $id")->fetchColumn());
		$owner = fn () => (int)self::$db->query("SELECT administrator_id FROM users WHERE id = $id")->fetchColumn();
		self::assertSame(self::ADMIN, $owner());
		$second = self::WithKey(self::Key(self::TARGET));
		$path = '/api/users/' . self::ADMIN;
		self::assertSame(400, self::Send('DELETE', $path, $second)['status']);
		self::assertSame(400, self::Send('POST', "$path/disable", $second)['status']);
		self::assertFalse(self::IsMarkedDisabled(self::ADMIN));
		self::assertSame(400, self::Send('PUT', "$path/permissions", $second + ['body' => ['permissions' => []]])['status']);
		self::assertTrue(User::UserHasPermission(self::ADMIN, 'ADMIN'));
		// An inherited ADMIN is sufficient, but removing its last source must roll back.
		$group = (int)self::$db->query("INSERT INTO user_groups (name) VALUES ('agent-administrators') RETURNING id")->fetchColumn();
		self::$db->exec("INSERT INTO group_roles SELECT $group, id FROM roles WHERE code = 'ADMIN';
			INSERT INTO group_members VALUES ($group, " . self::ADMIN . ")");
		self::assertSame(204, self::Send('PUT', "$path/permissions", $second + ['body' => ['permissions' => []]])['status']);
		self::assertSame(400, self::Send('DELETE', "/api/groups/$group", $second)['status']);
		self::assertTrue(User::UserHasPermission(self::ADMIN, 'ADMIN'));
		foreach ([['kind' => 'human'], ['password' => 'x'], ['administrator_id' => 0], ['administrator_id' => $id], ['administrator_id' => self::EDITOR]] as $change)
		{
			self::assertSame(400, self::Send('PUT', "/api/users/$id", $admin + ['body' => $change + $agent])['status']);
			self::assertSame(self::ADMIN, $owner());
		}
		$transfer = self::Send('PUT', "/api/users/$id", $admin + ['body' => $agent + ['administrator_id' => self::TARGET]]);
		self::assertSame(204, $transfer['status'], $transfer['body']);
		self::assertSame(self::TARGET, $owner());
		self::assertSame(204, self::Send('DELETE', "/api/groups/$group", $second)['status']);
		self::Grant($id, 'ADMIN');
		self::assertSame(403, self::Send('POST', '/api/users', self::WithKey(self::Key($id), ['body' => ['username' => 'child-agent'] + $agent]))['status']);
		self::assertSame(204, self::Send('POST', "$path/disable", $second)['status']);
	}

	private static function KeyForm(int $actor, array $fields, string $action = 'new'): array
	{
		return self::Send('POST', '/manageapikeys/' . $action, [
			'cookie' => self::Session($actor),
			'headers' => ['Content-Type' => 'application/x-www-form-urlencoded'],
			'rawBody' => http_build_query($fields)
		]);
	}

	public function testKeyFormsRefuseInvalidSelectionsAndPermissionsMissingFromEitherAccount(): void
	{
		$id = (int)self::$db->query("SELECT id FROM permission_hierarchy WHERE name = 'LOCATIONS_READ'")->fetchColumn();
		foreach (['broken', [], [0], [$id, $id], [-1], ['1.0'], [['id' => $id]], [999999], ['bad' => $id]] as $bad)
		{
			self::assertSame(400, self::KeyForm(self::EDITOR, ['scoped' => 1, 'permissions' => $bad])['status']);
		}
		foreach ([['scoped' => 2], ['permissions' => [$id]], ['scoped' => 0, 'permissions' => [$id]]] as $bad)
		{
			self::assertSame(400, self::KeyForm(self::EDITOR, $bad)['status']);
		}
		$scope = ['scoped' => 1, 'permissions' => [$id]];
		self::assertSame(403, self::KeyForm(self::EDITOR, $scope)['status']);
		self::$db->exec("INSERT INTO users (id, username, password, password_unusable, kind, administrator_id)
			VALUES (9603, 'agent-key', '', 1, 'agent', " . self::ADMIN . ")");
		$agent = ['agent_id' => 9603] + $scope;
		self::assertSame(403, self::KeyForm(self::ADMIN, $agent)['status']);
		self::assertSame(0, (int)self::$db->query('SELECT count(*) FROM api_keys WHERE scoped = 1')->fetchColumn());
		self::Grant(9603, 'LOCATIONS_READ');
		self::assertSame(200, self::KeyForm(self::ADMIN, $agent)['status']);
		self::assertSame(9603, (int)self::$db->query('SELECT user_id FROM api_keys WHERE scoped = 1')->fetchColumn());
	}

	public function testKeyReplacementChecksCurrentRightsAndRevokesOnlyOnSuccess(): void
	{
		self::Grant(self::EDITOR, 'LOCATIONS_READ');
		$id = (int)self::$db->query("SELECT id FROM permission_hierarchy WHERE name = 'LOCATIONS_READ'")->fetchColumn();
		$scope = ['scoped' => 1, 'permissions' => [$id]];
		$issued = self::KeyForm(self::EDITOR, $scope + ['description' => 'locations', 'read_only' => 'on']);
		self::assertSame(200, $issued['status']);
		self::assertSame(1, preg_match('/id="new-api-key-value">([^<]+)/', $issued['body'], $matches));
		$read = fn () => self::Send('GET', '/api/objects/locations', self::WithKey($matches[1]))['status'];
		self::assertSame(200, $read());
		$keyId = (int)self::$db->query('SELECT id FROM api_keys WHERE scoped = 1')->fetchColumn();
		$replace = "$keyId/replace";
		self::assertSame(400, self::KeyForm(self::EDITOR, ['description' => 'oops'], $replace)['status']);
		self::assertSame(404, self::KeyForm(self::EDITOR, $scope, 'bogus/replace')['status']);
		$other = (int)self::$db->query('SELECT id FROM api_keys WHERE user_id = ' . self::ADMIN)->fetchColumn();
		self::assertSame(404, self::KeyForm(self::EDITOR, $scope, "$other/replace")['status']);
		self::$db->exec("DELETE FROM user_permissions WHERE permission_id = $id");
		self::assertSame(403, self::KeyForm(self::EDITOR, $scope, $replace)['status']);
		self::assertSame(403, self::KeyForm(self::ADMIN, $scope, $replace)['status']);
		self::assertSame(403, $read());
		self::assertSame(200, self::KeyForm(self::EDITOR, [], "$keyId/rotate")['status']);
		self::assertSame(2, (int)self::$db->query('SELECT count(*) FROM api_key_permissions')->fetchColumn());
		self::MarkDisabled(self::EDITOR);
		self::assertSame(404, self::KeyForm(self::ADMIN, ['scoped' => 0], $replace)['status']);
		self::MarkDisabled(self::EDITOR, false);
		self::Grant(self::EDITOR, 'LOCATIONS_READ');
		self::assertSame(200, $read());
		self::assertSame(200, self::KeyForm(self::EDITOR, ['scoped' => 0, 'expires_in_days' => 1], $replace)['status']);
		self::assertSame(401, $read());
		self::assertSame(1, (int)self::$db->query("SELECT count(*) FROM api_keys WHERE user_id = 9602 AND scoped = 0
			AND read_only = 1 AND description = 'locations' AND expires < now() + interval '2 days'")->fetchColumn());
		self::assertSame(1, (int)self::$db->query('SELECT count(*) FROM api_key_permissions')->fetchColumn());
	}

	public function testAgentKeyFollowsItsOwnRolesAndGroupsOnly(): void
	{
		$browser = ['cookie' => self::Session(self::ADMIN)];
		self::$db->exec("INSERT INTO users (id, username, password, password_unusable, kind, administrator_id)
			VALUES (9603, 'agent-key', '', 1, 'agent', " . self::ADMIN . ")");
		foreach (['/user/new?kind=agent', '/user/9603', '/users', '/manageapikeys'] as $page)
		{
			self::assertSame(200, self::Send('GET', $page, $browser)['status'], $page);
		}
		$issue = fn ($fields, $session) => self::Send('POST', '/manageapikeys/new', $session + [
			'headers' => ['Content-Type' => 'application/x-www-form-urlencoded'], 'rawBody' => http_build_query($fields)]);
		$form = ['agent_id' => 9603, 'read_only' => 'on'];
		self::assertSame(403, $issue($form, ['cookie' => self::Session(self::EDITOR)])['status']);
		foreach ([['agent_id' => self::TARGET], ['agent_id' => 'invalid'], ['key_type' => 'mcp'] + $form] as $bad)
		{
			self::assertSame(404, $issue($bad, $browser)['status']);
		}
		$issued = $issue($form, $browser);
		self::assertSame(200, $issued['status']);
		self::assertSame(1, preg_match('/id="new-api-key-value">([^<]+)/', $issued['body'], $matches));
		$key = self::WithKey($matches[1]);
		$read = fn () => self::Send('GET', '/api/objects/locations', $key)['status'];
		self::assertSame(403, $read());
		$role = (int)self::$db->query("SELECT id FROM roles WHERE code = 'ADULT'")->fetchColumn();
		$assign = fn ($roles) => self::Send('PUT', '/api/users/9603/roles', $browser + ['body' => ['roles' => $roles]])['status'];
		self::assertSame(204, $assign([$role]));
		self::assertSame(200, $read());
		$group = (int)self::$db->query("INSERT INTO user_groups (name) VALUES ('agent-readers') RETURNING id")->fetchColumn();
		self::$db->exec("INSERT INTO group_roles VALUES ($group, $role); INSERT INTO group_members VALUES ($group, 9603)");
		self::assertSame(204, $assign([]));
		self::assertSame(200, $read());
		self::assertSame(403, self::Send('POST', '/api/objects/tasks', $key + ['body' => ['name' => 'refused']])['status']);
		self::$db->exec("DELETE FROM user_groups WHERE id = $group");
		self::assertSame(403, $read());
		self::MarkDisabled(9603);
		self::assertSame(401, $read());
		self::assertSame(404, $issue($form, $browser)['status']);
	}

	public function testAWorkerSurvivesDisablingAndDeletingItsProvisionerUntilTheCredentialIsRevoked(): void
	{
		$key = self::WorkerCredential(self::TARGET);
		$call = fn () => self::Send('POST', '/api/labels/jobs/claim', self::WithKey($key, ['body' => ['limit' => 1]]))['status'];
		self::assertSame(200, $call());
		self::MarkDisabled(self::TARGET);
		self::assertSame(200, $call());
		self::$db->exec('DELETE FROM users WHERE id = ' . self::TARGET);
		self::assertSame(200, $call());
		// A new person with the same id cannot even list or delete the service key.
		self::$db->exec("INSERT INTO users (id, username, password) VALUES (" . self::TARGET . ", 'new-user', 'fixture')");
		$id = self::$db->query("SELECT id FROM api_keys WHERE key_type = 'label-worker'")->fetchColumn();
		$page = self::Send('GET', '/manageapikeys', ['cookie' => self::Session(self::TARGET)]);
		self::assertSame(200, $page['status']);
		self::assertStringNotContainsString('data-apikey-id="' . $id . '"', $page['body']);
		self::assertSame(404, self::Send('DELETE', '/api/objects/api_keys/' . $id, self::WithKey(self::Key(self::TARGET)))['status']);
		self::assertSame(200, $call());

		self::$db->prepare('UPDATE victual_auth.service_credentials SET revoked_at = now() WHERE api_key_id = ?')->execute([$id]);
		self::assertSame(401, $call());
	}

	public function testReusingADeletedCalendarSubjectIdCannotReviveTheFeed(): void
	{
		$path = '/api/calendar/ical?secret=' . self::Key(self::TARGET, ApiKeyService::API_KEY_TYPE_SPECIAL_PURPOSE_CALENDAR_ICAL);
		self::assertSame(200, self::Send('GET', $path)['status']);
		self::$db->exec('DELETE FROM users WHERE id = ' . self::TARGET);
		self::$db->exec("INSERT INTO users (id, username, password) VALUES (" . self::TARGET . ", 'new-user', 'fixture')");
		self::assertSame(401, self::Send('GET', $path)['status']);
		self::assertSame(0, (int)self::$db->query('SELECT count(*) FROM api_keys WHERE user_id = ' . self::TARGET)->fetchColumn());
	}

	/** A right password is answered and counted exactly as a wrong one, and opens no session. */
	public function testADisabledUserCannotLogInWithTheirPassword(): void
	{
		$login = fn(string $password) => self::Send('POST', '/login', [
			'body' => ['username' => 'disable-target', 'password' => $password]
		]);
		$attempts = fn() => (int)self::$db->query("SELECT count(*) FROM login_attempts WHERE username = 'disable-target'")->fetchColumn();
		$sessions = fn() => (int)self::$db->query('SELECT count(*) FROM sessions')->fetchColumn();

		self::assertStringEndsNotWith('/login?invalid=true', self::Location($login(self::PASSWORD)));
		self::assertSame(1, $sessions());

		self::MarkDisabled(self::TARGET);
		$right = $login(self::PASSWORD);
		self::assertSame(1, $attempts());
		$wrong = $login('not the password');
		self::assertSame(2, $attempts());

		self::assertStringEndsWith('/login?invalid=true', self::Location($right));
		self::assertSame([$wrong['status'], $wrong['body'], self::Location($wrong)], [$right['status'], $right['body'], self::Location($right)]);
		self::assertSame(1, $sessions());
	}

	/** A page sends a disabled user to the login form, except behind a proxy, where that form is no way in. */
	public function testAPageRefusesADisabledUser(): void
	{
		$cookie = ['cookie' => self::Session(self::TARGET)];
		self::MarkDisabled(self::TARGET);

		foreach (['/users', '/'] as $path)
		{
			$page = self::Send('GET', $path, $cookie);
			self::assertSame(302, $page['status'], $path);
			// The root route serves anyone, and sends an unknown caller on to a page that asks
			self::assertStringEndsWith($path === '/' ? '/stockoverview' : '/login', self::Location($page), $path);

			$behindProxy = self::Send('GET', $path, ['server' => ['REMOTE_USER' => 'disable-target'], 'settings' => [
				'AUTH_CLASS' => 'Victual\\Middleware\\Auth\\ReverseProxyAuthMiddleware', 'REVERSE_PROXY_AUTH_USE_ENV' => 'true']]);
			self::assertSame(403, $behindProxy['status'], $path);
		}
	}

	/** Disabling ends the sessions and keeps the rest; enabling gives the keys back and not the sessions. */
	public function testDisablingEndsSessionsAndKeepsKeysAndPermissions(): void
	{
		$key = self::Key(self::TARGET);
		$session = self::Session(self::TARGET);
		$adminSession = self::Session(self::ADMIN);

		$disabled = self::Send('POST', '/api/users/' . self::TARGET . '/disable', self::WithKey(self::$adminKey));
		self::assertSame(204, $disabled['status'], $disabled['body']);
		self::assertSame(401, self::Send('GET', '/api/user', self::WithKey($key))['status']);
		self::assertSame([self::ADMIN], self::$db->query('SELECT user_id FROM sessions')->fetchAll(PDO::FETCH_COLUMN));
		self::assertSame(200, self::Send('GET', '/api/user', ['cookie' => $adminSession])['status']);
		self::assertContains(User::PERMISSION_ADMIN, User::ResolvedPermissionNames(self::TARGET));

		// Again changes nothing, the time included
		$since = self::$db->query('SELECT disabled_at FROM users WHERE id = ' . self::TARGET)->fetchColumn();
		self::assertSame(204, self::Send('POST', '/api/users/' . self::TARGET . '/disable', self::WithKey(self::$adminKey))['status']);
		self::assertSame($since, self::$db->query('SELECT disabled_at FROM users WHERE id = ' . self::TARGET)->fetchColumn());

		foreach ([1, 2] as $time)
		{
			self::assertSame(204, self::Send('POST', '/api/users/' . self::TARGET . '/enable', self::WithKey(self::$adminKey))['status']);
		}
		self::assertSame(200, self::Send('GET', '/api/user', self::WithKey($key))['status']);
		self::assertSame(401, self::Send('GET', '/api/user', ['cookie' => $session])['status']);
	}

	/** Both changes need USER_ACCOUNTS_UPDATE and everything the target holds (ADR-0014). */
	public function testDisablingAndEnablingNeedTheRightToAdministerTheUser(): void
	{
		$editor = self::WithKey(self::Key(self::EDITOR));

		foreach (['disable' => false, 'enable' => true] as $action => $disabledBefore)
		{
			self::MarkDisabled(self::TARGET, $disabledBefore);
			$refused = self::Send('POST', '/api/users/' . self::TARGET . "/$action", $editor);
			self::assertSame(403, $refused['status'], $refused['body']);
			self::assertSame($disabledBefore, self::IsMarkedDisabled(self::TARGET), $action);
		}

		self::$db->exec('DELETE FROM user_permissions WHERE user_id IN (' . self::EDITOR . ', ' . self::TARGET . ')');
		self::Grant(self::EDITOR, 'USERS_READ');
		self::MarkDisabled(self::TARGET, false);
		self::assertSame(403, self::Send('POST', '/api/users/' . self::TARGET . '/disable', $editor)['status']);

		self::Grant(self::EDITOR, 'USER_ACCOUNTS_UPDATE');
		self::assertSame(204, self::Send('POST', '/api/users/' . self::TARGET . '/disable', $editor)['status']);
	}

	/** A user that does not exist is a 400, as on the other user routes. */
	public function testAnUnknownUserIsRefused(): void
	{
		foreach (['disable', 'enable'] as $action)
		{
			$response = self::Send('POST', "/api/users/987654/$action", self::WithKey(self::$adminKey));
			self::assertSame(400, $response['status'], $response['body']);
			self::assertStringContainsString('User does not exist', $response['body']);
		}
	}

	/** @return array<string, array{string}> what leaves ADMIN as the only one who can log in with a password */
	public static function otherAdministrators(): array
	{
		return [
			'is disabled' => ['UPDATE users SET disabled_at = now() WHERE id = ' . self::TARGET],
			'has a password nobody knows' => ['UPDATE users SET password_unusable = 1 WHERE id = ' . self::TARGET],
			'has no password hash' => ["UPDATE users SET password = '' WHERE id = " . self::TARGET],
			'is no administrator' => ['DELETE FROM user_permissions WHERE user_id = ' . self::TARGET],
		];
	}

	/** The last enabled administrator with a usable password stays, and stays signed in. */
	#[DataProvider('otherAdministrators')]
	public function testTheLastUsableAdministratorCannotBeDisabled(string $otherAdministrator): void
	{
		self::$db->exec($otherAdministrator);
		self::Session(self::ADMIN);

		$refused = self::Send('POST', '/api/users/' . self::ADMIN . '/disable', self::WithKey(self::$adminKey));

		self::assertSame(400, $refused['status'], $refused['body']);
		self::assertStringContainsString('last enabled administrator', $refused['body']);
		self::assertFalse(self::IsMarkedDisabled(self::ADMIN));
		self::assertSame(1, (int)self::$db->query('SELECT count(*) FROM sessions')->fetchColumn());
	}

	/** Another usable administrator is enough, also for an administrator's own account. */
	public function testAnAdministratorCanBeDisabledWhileAnotherIsLeft(): void
	{
		self::assertSame(204, self::Send('POST', '/api/users/' . self::ADMIN . '/disable', self::WithKey(self::$adminKey))['status']);
		self::assertTrue(self::IsMarkedDisabled(self::ADMIN));
	}

	/** The rule counts who holds ADMIN, not what a narrow credential of theirs may use. */
	public function testANarrowCredentialDoesNotHideTheLastAdministrator(): void
	{
		$acting = (int)VICTUAL_USER_ID;
		self::$db->exec('DELETE FROM user_permissions');
		self::$db->prepare('INSERT INTO users (id, username, password) VALUES (?, ?, ?)')
			->execute([$acting, 'disable-acting', password_hash(self::PASSWORD, PASSWORD_ARGON2ID)]);
		self::Grant($acting, 'ADMIN');
		User::LimitCredentialTo([User::PERMISSION_USERS_EDIT]);
		self::assertNotContains(User::PERMISSION_ADMIN, User::ResolvedPermissionNames($acting));

		$this->expectExceptionMessage('last enabled administrator');
		UsersService::GetInstance()->DisableUser($acting);
	}

	/** An account created without a password is marked, and setting one clears the mark. */
	public function testAnAccountWithoutAPasswordIsMarkedUntilOneIsSet(): void
	{
		$users = UsersService::GetInstance();
		$mark = fn(int $id) => (int)self::$db->query("SELECT password_unusable FROM users WHERE id = $id")->fetchColumn();

		$without = (int)$users->CreateUser('disable-no-password', null, null, null)->id;
		$with = (int)$users->CreateUser('disable-password', null, null, self::PASSWORD)->id;
		self::assertSame([1, 0], [$mark($without), $mark($with)]);

		$users->EditUser($without, 'disable-no-password', 'Renamed', null, null);
		self::assertSame(1, $mark($without), 'an edit without a password leaves the mark');
		$users->EditUser($without, 'disable-no-password', 'Renamed', null, self::PASSWORD);
		self::assertSame(0, $mark($without));

		$provisioned = self::Send('GET', '/api/user', ['server' => ['REMOTE_USER' => 'disable-from-proxy'], 'settings' => [
			'AUTH_CLASS' => 'Victual\\Middleware\\Auth\\ReverseProxyAuthMiddleware', 'REVERSE_PROXY_AUTH_USE_ENV' => 'true']]);
		self::assertSame(200, $provisioned['status'], $provisioned['body']);
		self::assertSame(1, (int)self::$db->query("SELECT password_unusable FROM users WHERE username = 'disable-from-proxy'")->fetchColumn());
	}

	/** The user page offers the change for somebody else the caller may administer, and the list shows the state. */
	public function testTheUserPagesShowAndOfferTheState(): void
	{
		$page = fn(int $caller, string $path) => self::Send('GET', $path, ['cookie' => self::Session($caller)]);

		$workerNotice = 'Label workers keep running when you disable or enable this user. To stop a worker, revoke its credential or deactivate it.';
		$enabled = $page(self::ADMIN, '/user/' . self::TARGET);
		self::assertSame(200, $enabled['status']);
		self::assertStringContainsString('data-action="disable"', $enabled['body']);
		self::assertStringContainsString('blocks sign-in, API keys, delegated OAuth tokens and calendar links', $enabled['body']);
		self::assertStringContainsString($workerNotice, $enabled['body']);
		self::assertStringNotContainsString('change-user-state-button', $page(self::ADMIN, '/user/' . self::ADMIN)['body']);
		self::assertStringNotContainsString('change-user-state-button', $page(self::ADMIN, '/user/new')['body']);
		self::assertStringNotContainsString('change-user-state-button', $page(self::EDITOR, '/user/' . self::TARGET)['body']);
		self::assertStringNotContainsString('>Disabled</span>', $page(self::ADMIN, '/users')['body']);

		self::MarkDisabled(self::TARGET);
		$disabled = $page(self::ADMIN, '/user/' . self::TARGET);
		self::assertSame(200, $disabled['status']);
		self::assertStringContainsString('data-action="enable"', $disabled['body']);
		self::assertStringContainsString('restores access through their valid API keys and calendar links', $disabled['body']);
		self::assertStringContainsString($workerNotice, $disabled['body']);
		self::assertSame(1, substr_count($page(self::ADMIN, '/users')['body'], '>Disabled</span>'));
	}
}
