<?php

namespace Victual\Tests\Pgsql;

use PDO;
use Victual\Services\SessionService;
use Victual\Tests\Support\PgsqlSchemaTestCase;
use Victual\Tests\Support\Subprocess;

/**
 * What a login session does, from creation to removal, stated without reference to how the
 * sessions table stores its key.
 *
 * Issue #1209 changes that storage: the table holds a SHA-256 of each key from then on,
 * where it held the key itself. These tests were written first, against the code before
 * that change, as its characterization: login, validation, expiry, logout, and "log out
 * the other sessions" keeping the current one. They pass unchanged on both sides of it.
 * That is why no test here reads session_key or writes it: a session is made by logging
 * in or by SessionService::CreateSession(), identified by its user and row id, and the key
 * a client holds is the one the login's Set-Cookie carried or CreateSession() returned.
 * What the table holds is SessionKeyAtRestTest's subject.
 *
 * HTTP requests go through authstack-subprocess-helper.php, one process each, for the
 * reason AuthStackTest gives. That helper reports the cookies SessionCookie set
 * (session-cookie-recorder.php), which is how a test learns the key a login issued.
 */
class SessionLifecycleTest extends PgsqlSchemaTestCase
{
	private static PDO $db;

	private const USER_ID = 9760;
	private const OTHER_USER_ID = 9761;
	private const USERNAME = 'session-lifecycle';
	private const PASSWORD = 'session lifecycle password 1';
	private const NEW_PASSWORD = 'session lifecycle password 2';

	/** Two accounts with a known password, both ADMIN so every probe route answers 200. */
	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();

		self::$db = self::Pdo();

		// VICTUAL_USER_ID is 9000 for this process; the row has to exist
		self::$db->exec("INSERT INTO users(id, username, password) VALUES (9000, 'session-lifecycle-caller', 'fixture')");

		foreach ([self::USER_ID => self::USERNAME, self::OTHER_USER_ID => 'session-lifecycle-other'] as $id => $username)
		{
			$statement = self::$db->prepare('INSERT INTO users(id, username, password) VALUES (?, ?, ?)');
			$statement->execute([$id, $username, password_hash(self::PASSWORD, PASSWORD_ARGON2ID)]);
			self::$db->exec('INSERT INTO user_permissions (user_id, permission_id) '
				. "SELECT $id, id FROM permission_hierarchy WHERE name = 'ADMIN'");
		}
	}

	/** Every test starts with no sessions, so counts and "the newest row" mean one thing. */
	protected function setUp(): void
	{
		self::$db->exec('DELETE FROM sessions');
	}

	/**
	 * One request through the production middleware stack, in a process of its own.
	 *
	 * @return array{status: int, headers: array<string, string[]>, body: string, cookies: array, stderr: string}
	 */
	private static function send(string $method, string $path, array $options = []): array
	{
		$spec = ['method' => $method, 'path' => $path];

		foreach (['headers', 'cookie', 'body'] as $key)
		{
			if (isset($options[$key]))
			{
				$spec[$key] = $options[$key];
			}
		}

		$inherited = array_filter(array_merge($_SERVER, $_ENV), 'is_scalar');
		$env = array_merge($inherited, [
			'RBAC_TEST_SCHEMA' => self::Schema(),
			'PHPUNIT_DB_NAME' => getenv('PHPUNIT_DB_NAME'),
			'VICTUAL_DATAPATH' => getenv('VICTUAL_DATAPATH'),
			'PGHOST' => getenv('PGHOST'),
			'PGPORT' => getenv('PGPORT'),
			'PGUSER' => getenv('PGUSER'),
			'PGPASSWORD' => getenv('PGPASSWORD'),
			'VICTUAL_ROOT' => VICTUAL_ROOT_PATH
		]);

		$finished = Subprocess::Completed(Subprocess::run([PHP_BINARY, __DIR__ . '/authstack-subprocess-helper.php', base64_encode(json_encode($spec))], $env));

		$result = json_decode((string)$finished['stdout'], true);
		self::assertIsArray($result, "the request helper printed no JSON for $method $path. stdout: {$finished['stdout']}\nstderr: {$finished['stderr']}");
		$result['stderr'] = (string)$finished['stderr'];

		return $result;
	}

	/** Logs in through POST /login and returns the response; the issued key is sessionCookieOf() it. */
	private static function login(string $username, string $password, array $extra = []): array
	{
		return self::send('POST', '/login', ['body' => array_merge(['username' => $username, 'password' => $password], $extra)]);
	}

	/** The value of the victual_session cookie the response set, or null when it set none. */
	private static function sessionCookieOf(array $response): ?string
	{
		$value = null;

		foreach ($response['cookies'] as $cookie)
		{
			if ($cookie['name'] === SessionService::SESSION_COOKIE_NAME)
			{
				$value = $cookie['value'];
			}
		}

		return $value;
	}

	/** The username GET /api/user answers for the key, or null when the key is refused. */
	private static function authenticatedAs(string $sessionKey): ?string
	{
		$response = self::send('GET', '/api/user', ['cookie' => $sessionKey]);

		if ($response['status'] === 401)
		{
			return null;
		}

		self::assertSame(200, $response['status'], $response['body']);

		return json_decode($response['body'], true)[0]['username'] ?? null;
	}

	private static function sessionCountFor(int $userId): int
	{
		$statement = self::$db->prepare('SELECT count(*) FROM sessions WHERE user_id = ?');
		$statement->execute([$userId]);

		return (int)$statement->fetchColumn();
	}

	/** The id of the user's most recently created sessions row. */
	private static function newestSessionIdOf(int $userId): int
	{
		$statement = self::$db->prepare('SELECT max(id) FROM sessions WHERE user_id = ?');
		$statement->execute([$userId]);

		return (int)$statement->fetchColumn();
	}

	// --- Login -------------------------------------------------------------------------

	/**
	 * A correct password creates exactly one sessions row for that account and sets the
	 * session cookie, and the cookie's value authenticates as that account.
	 */
	public function testLoginSetsACookieThatAuthenticatesAsTheAccount(): void
	{
		$response = self::login(self::USERNAME, self::PASSWORD);

		self::assertSame(302, $response['status'], $response['body']);
		self::assertSame(1, self::sessionCountFor(self::USER_ID), 'the login created one session, for this account');

		$key = self::sessionCookieOf($response);
		self::assertNotNull($key, 'the login set the session cookie');
		self::assertSame(50, strlen($key), 'the key is SessionService\'s 50 random characters');
		self::assertSame(self::USERNAME, self::authenticatedAs($key));
	}

	/** A wrong password sets no cookie and creates no session. */
	public function testAWrongPasswordCreatesNoSession(): void
	{
		$response = self::login(self::USERNAME, 'not the password');

		self::assertStringEndsWith('/login?invalid=true', implode('', $response['headers']['Location'] ?? []));
		self::assertNull(self::sessionCookieOf($response));
		self::assertSame(0, self::sessionCountFor(self::USER_ID));
	}

	/** Two logins are two independent sessions; each key authenticates on its own. */
	public function testTwoLoginsAreTwoSessions(): void
	{
		$first = self::sessionCookieOf(self::login(self::USERNAME, self::PASSWORD));
		$second = self::sessionCookieOf(self::login(self::USERNAME, self::PASSWORD));

		self::assertNotSame($first, $second);
		self::assertSame(2, self::sessionCountFor(self::USER_ID));
		self::assertSame(self::USERNAME, self::authenticatedAs($first));
		self::assertSame(self::USERNAME, self::authenticatedAs($second));
	}

	// --- Validation --------------------------------------------------------------------

	/**
	 * SessionService's own answers for a key it issued: valid, owned by its user, and
	 * last_used stamped by the validation.
	 */
	public function testAnIssuedKeyIsValidAndNamesItsUser(): void
	{
		$service = SessionService::GetInstance();
		$key = $service->CreateSession(self::USER_ID);
		$id = self::newestSessionIdOf(self::USER_ID);

		self::assertNull(self::$db->query("SELECT last_used FROM sessions WHERE id = $id")->fetchColumn(), 'not yet used');

		self::assertTrue($service->IsValidSession($key));
		self::assertSame(self::USER_ID, (int)$service->GetUserBySessionKey($key)->id);
		self::assertNotNull(self::$db->query("SELECT last_used FROM sessions WHERE id = $id")->fetchColumn(), 'validation stamps last_used');
	}

	/** Keys nobody issued are refused, and an unknown key names no user. */
	public function testUnknownEmptyAndNullKeysAreRefused(): void
	{
		$service = SessionService::GetInstance();
		$service->CreateSession(self::USER_ID);

		self::assertFalse($service->IsValidSession(null));
		self::assertFalse($service->IsValidSession(''));
		self::assertFalse($service->IsValidSession(RandomString(50)));
		self::assertNull($service->GetUserBySessionKey(RandomString(50)));
		self::assertNull(self::authenticatedAs(RandomString(50)));
	}

	/** A key is not a prefix match: a truncated or extended key is refused. */
	public function testOnlyTheExactKeyIsAccepted(): void
	{
		$service = SessionService::GetInstance();
		$key = $service->CreateSession(self::USER_ID);

		self::assertFalse($service->IsValidSession(substr($key, 0, 49)));
		self::assertFalse($service->IsValidSession($key . 'x'));
		self::assertFalse($service->IsValidSession(strtoupper($key) === $key ? strtolower($key) : strtoupper($key)));
		self::assertTrue($service->IsValidSession($key));
	}

	// --- Expiry ------------------------------------------------------------------------

	/**
	 * An ordinary session expires 30 days out, a "stay logged in" one
	 * SESSION_STAY_LOGGED_IN_DAYS out.
	 */
	public function testSessionLifetimes(): void
	{
		$service = SessionService::GetInstance();

		$service->CreateSession(self::USER_ID);
		$ordinary = strtotime(self::$db->query('SELECT expires FROM sessions WHERE id = ' . self::newestSessionIdOf(self::USER_ID))->fetchColumn());
		$service->CreateSession(self::USER_ID, true);
		$remembered = strtotime(self::$db->query('SELECT expires FROM sessions WHERE id = ' . self::newestSessionIdOf(self::USER_ID))->fetchColumn());

		self::assertEqualsWithDelta(time() + 30 * 86400, $ordinary, 300);
		self::assertEqualsWithDelta(time() + SessionService::GetStayLoggedInLifetimeSeconds(), $remembered, 300);
	}

	/**
	 * A session whose expiry has passed is refused by the service and over HTTP, still
	 * names its user (expiry is IsValidSession()'s question, not GetUserBySessionKey()'s),
	 * and is pruned by the next login.
	 */
	public function testAnExpiredSessionIsRefusedAndPrunedByTheNextLogin(): void
	{
		$service = SessionService::GetInstance();
		$key = $service->CreateSession(self::USER_ID);
		$id = self::newestSessionIdOf(self::USER_ID);
		self::assertTrue($service->IsValidSession($key));

		self::$db->exec("UPDATE sessions SET expires = now() - interval '1 hour', last_used = NULL WHERE id = $id");

		self::assertFalse($service->IsValidSession($key));
		self::assertSame(self::USER_ID, (int)$service->GetUserBySessionKey($key)->id);
		self::assertNull(self::authenticatedAs($key));
		self::assertNull(self::$db->query("SELECT last_used FROM sessions WHERE id = $id")->fetchColumn(), 'a refused session is not stamped');

		self::login(self::USERNAME, self::PASSWORD);
		self::assertSame(0, (int)self::$db->query("SELECT count(*) FROM sessions WHERE id = $id")->fetchColumn(), 'the expired row was pruned');
	}

	// --- Logout ------------------------------------------------------------------------

	/** Logging out deletes that session alone; the account's other session keeps working. */
	public function testLogoutRemovesOnlyThePresentedSession(): void
	{
		$loggedOut = self::sessionCookieOf(self::login(self::USERNAME, self::PASSWORD));
		$kept = self::sessionCookieOf(self::login(self::USERNAME, self::PASSWORD));
		self::assertSame(2, self::sessionCountFor(self::USER_ID));

		$response = self::send('POST', '/logout', ['cookie' => $loggedOut]);

		self::assertSame(302, $response['status'], $response['body']);
		self::assertSame(1, self::sessionCountFor(self::USER_ID), 'one session was removed');
		self::assertNull(self::authenticatedAs($loggedOut), 'the logged-out key no longer authenticates');
		self::assertSame(self::USERNAME, self::authenticatedAs($kept), 'the other session is untouched');
	}

	/** RemoveSession() of a key that matches nothing deletes nothing. */
	public function testRemovingAnUnknownKeyIsANoOp(): void
	{
		$service = SessionService::GetInstance();
		$key = $service->CreateSession(self::USER_ID);

		$service->RemoveSession(RandomString(50));

		self::assertSame(1, self::sessionCountFor(self::USER_ID));
		self::assertTrue($service->IsValidSession($key));
	}

	// --- Log out the other sessions ----------------------------------------------------

	/**
	 * RemoveOtherSessions() keeps the excepted session and removes the account's others,
	 * and leaves every other account's sessions alone.
	 */
	public function testRemoveOtherSessionsKeepsTheCurrentOne(): void
	{
		$service = SessionService::GetInstance();
		$current = $service->CreateSession(self::USER_ID);
		$otherOfMine = $service->CreateSession(self::USER_ID);
		$someoneElses = $service->CreateSession(self::OTHER_USER_ID);

		$service->RemoveOtherSessions(self::USER_ID, $current);

		self::assertTrue($service->IsValidSession($current), 'the current session survives');
		self::assertFalse($service->IsValidSession($otherOfMine), 'the account\'s other session is gone');
		self::assertSame(1, self::sessionCountFor(self::USER_ID));
		self::assertTrue($service->IsValidSession($someoneElses), 'another account is untouched');
	}

	/**
	 * A key that is not one of the account's own excepts nothing, and neither does null:
	 * every session of the account goes (issue #513's administrator reset).
	 */
	public function testRemoveOtherSessionsWithAForeignOrNoKeyRemovesThemAll(): void
	{
		$service = SessionService::GetInstance();
		$service->CreateSession(self::USER_ID);
		$someoneElses = $service->CreateSession(self::OTHER_USER_ID);

		$service->RemoveOtherSessions(self::USER_ID, $someoneElses);
		self::assertSame(0, self::sessionCountFor(self::USER_ID), 'a foreign key spares nothing');
		self::assertTrue($service->IsValidSession($someoneElses), 'and is not itself removed');

		$service->CreateSession(self::USER_ID);
		$service->RemoveOtherSessions(self::USER_ID, null);
		self::assertSame(0, self::sessionCountFor(self::USER_ID), 'no key spares nothing');
	}

	/**
	 * The same through the API: a self-service password change, made from a session of the
	 * account's own, keeps that session and logs out the account's others.
	 */
	public function testASelfServicePasswordChangeKeepsTheSessionThatMadeIt(): void
	{
		$current = self::sessionCookieOf(self::login(self::USERNAME, self::PASSWORD));
		$elsewhere = self::sessionCookieOf(self::login(self::USERNAME, self::PASSWORD));
		$someoneElses = self::sessionCookieOf(self::login('session-lifecycle-other', self::PASSWORD));

		try
		{
			$response = self::send('PUT', '/api/users/' . self::USER_ID, [
				'cookie' => $current,
				'body' => ['username' => self::USERNAME, 'password' => self::NEW_PASSWORD, 'current_password' => self::PASSWORD]
			]);

			self::assertSame(204, $response['status'], $response['body']);
			self::assertNull(self::sessionCookieOf($response), 'an unflagged change mints no replacement session');
			self::assertSame(self::USERNAME, self::authenticatedAs($current), 'the session that made the change survives');
			self::assertNull(self::authenticatedAs($elsewhere), 'the account\'s other session is logged out');
			self::assertSame('session-lifecycle-other', self::authenticatedAs($someoneElses), 'another account is untouched');
		}
		finally
		{
			$statement = self::$db->prepare('UPDATE users SET password = ? WHERE id = ?');
			$statement->execute([password_hash(self::PASSWORD, PASSWORD_ARGON2ID), self::USER_ID]);
		}
	}
}
