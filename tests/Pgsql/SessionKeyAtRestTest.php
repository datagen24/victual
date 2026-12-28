<?php

namespace Victual\Tests\Pgsql;

use PDO;
use Victual\Services\Database\StoredSessionKeyHasher;
use Victual\Services\DatabaseMigrationService;
use Victual\Services\SessionService;
use Victual\Tests\Support\PgsqlSchemaTestCase;
use Victual\Tests\Support\Subprocess;

/**
 * Issue #1209: the sessions table stores the SHA-256 of each session key, never the key.
 *
 * SessionLifecycleTest shows sessions behave as they did before the change. This class
 * shows what changed: what the table holds, that nothing else the server writes or answers
 * carries the key except the Set-Cookie that delivers it, and that sessions which existed
 * before migration 0321 still authenticate after it. SessionKeyImportTest covers the
 * importer.
 *
 * Requests go through authstack-subprocess-helper.php, which reports the cookies
 * SessionCookie set (session-cookie-recorder.php) and whose stderr carries the
 * application's log lines (StderrLogger).
 */
class SessionKeyAtRestTest extends PgsqlSchemaTestCase
{
	private static PDO $db;

	private const USER_ID = 9770;
	private const USERNAME = 'session-at-rest';
	private const PASSWORD = 'session at rest password 1';

	/** An ADMIN account with a known password. */
	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();

		self::$db = self::Pdo();

		// VICTUAL_USER_ID is 9000 for this process; the row has to exist
		self::$db->exec("INSERT INTO users(id, username, password) VALUES (9000, 'session-at-rest-caller', 'fixture')");

		$statement = self::$db->prepare('INSERT INTO users(id, username, password) VALUES (?, ?, ?)');
		$statement->execute([self::USER_ID, self::USERNAME, password_hash(self::PASSWORD, PASSWORD_ARGON2ID)]);
		self::$db->exec('INSERT INTO user_permissions (user_id, permission_id) '
			. 'SELECT ' . self::USER_ID . ", id FROM permission_hierarchy WHERE name = 'ADMIN'");
	}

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

		foreach (['cookie', 'body'] as $key)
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

	/** Logs in and returns [the response, the session key its cookie carried]. */
	private static function login(): array
	{
		$response = self::send('POST', '/login', ['body' => ['username' => self::USERNAME, 'password' => self::PASSWORD]]);
		self::assertSame(302, $response['status'], $response['body']);

		$key = null;
		foreach ($response['cookies'] as $cookie)
		{
			if ($cookie['name'] === SessionService::SESSION_COOKIE_NAME)
			{
				$key = $cookie['value'];
			}
		}
		self::assertNotNull($key, 'the login set the session cookie');

		return [$response, $key];
	}

	/** The status GET /api/user answers for the key. */
	private static function statusFor(string $sessionKey): int
	{
		return self::send('GET', '/api/user', ['cookie' => $sessionKey])['status'];
	}

	/** @return string[] the session_key column, by id */
	private static function storedKeys(): array
	{
		return self::$db->query('SELECT session_key FROM sessions ORDER BY id')->fetchAll(PDO::FETCH_COLUMN, 0);
	}

	/**
	 * Every text-like column of every table in this test's schema that holds $needle,
	 * whole or as a substring, as "table.column".
	 *
	 * @return string[]
	 */
	private static function columnsContaining(string $needle): array
	{
		$columns = self::$db->prepare("SELECT c.table_name, c.column_name FROM information_schema.columns c
			JOIN information_schema.tables t ON t.table_schema = c.table_schema AND t.table_name = c.table_name
			WHERE c.table_schema = ? AND t.table_type = 'BASE TABLE'
			AND c.data_type IN ('text', 'character varying', 'character', 'json', 'jsonb', 'bytea')");
		$columns->execute([self::Schema()]);

		$found = [];
		foreach ($columns->fetchAll(PDO::FETCH_NUM) as [$table, $column])
		{
			$statement = self::$db->prepare('SELECT count(*) FROM ' . self::Schema() . '."' . $table . '" WHERE strpos("' . $column . '"::text, ?) > 0');
			$statement->execute([$needle]);
			if ((int)$statement->fetchColumn() > 0)
			{
				$found[] = $table . '.' . $column;
			}
		}

		return $found;
	}

	// --- What the table holds ----------------------------------------------------------

	/**
	 * The acceptance criterion: after a login, the stored value is not the cookie value. It
	 * is the cookie value's SHA-256, and the stored value presented as a cookie is refused,
	 * so reading the table yields nothing that logs anybody in.
	 */
	public function testTheStoredValueIsNotTheCookieValue(): void
	{
		[, $key] = self::login();
		$stored = self::storedKeys();

		self::assertCount(1, $stored);
		self::assertNotSame($key, $stored[0], 'the table does not hold the cookie value');
		self::assertSame(hash('sha256', $key), $stored[0], 'it holds the cookie value\'s SHA-256');
		self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $stored[0]);

		self::assertSame(200, self::statusFor($key), 'the cookie authenticates');
		self::assertSame(401, self::statusFor($stored[0]), 'the stored value does not');
	}

	/** CreateSession() returns the key and stores its hash, for every caller and not only the login. */
	public function testCreateSessionStoresOnlyTheHash(): void
	{
		$service = SessionService::GetInstance();
		$key = $service->CreateSession(self::USER_ID);
		$remembered = $service->CreateSession(self::USER_ID, true);

		self::assertSame([SessionService::HashKey($key), SessionService::HashKey($remembered)], self::storedKeys());
		self::assertSame(hash('sha256', $key), SessionService::HashKey($key), 'HashKey() is SHA-256 in lowercase hex');
	}

	/**
	 * A missing or empty key never reaches a query: it names no user and removes nothing,
	 * even when a row stores the hash of the empty string.
	 */
	public function testAMissingOrEmptyKeyNamesNobodyAndRemovesNothing(): void
	{
		$service = SessionService::GetInstance();
		$key = $service->CreateSession(self::USER_ID);
		self::$db->prepare("INSERT INTO sessions (session_key, user_id, expires) VALUES (?, ?, now() + interval '1 day')")
			->execute([SessionService::HashKey(''), self::USER_ID]);

		self::assertNull($service->GetUserBySessionKey(null));
		self::assertNull($service->GetUserBySessionKey(''));
		self::assertFalse($service->IsValidSession(''));

		$service->RemoveSession(null);
		$service->RemoveSession('');

		self::assertCount(2, self::storedKeys(), 'neither removal deleted a row');
		self::assertTrue($service->IsValidSession($key));
	}

	/**
	 * No table holds the raw key anywhere, in any text column, after a login, a use and a
	 * self-service password change made with it (which keeps the session and so passes the
	 * key through RemoveOtherSessions()).
	 */
	public function testNoTableHoldsTheRawKey(): void
	{
		[, $key] = self::login();
		self::assertSame(200, self::statusFor($key));

		try
		{
			$change = self::send('PUT', '/api/users/' . self::USER_ID, [
				'cookie' => $key,
				'body' => ['username' => self::USERNAME, 'password' => 'session at rest password 2', 'current_password' => self::PASSWORD]
			]);
			self::assertSame(204, $change['status'], $change['body']);
			self::assertSame(200, self::statusFor($key), 'the session that changed the password survives');

			self::assertSame([], self::columnsContaining($key), 'no column of any table contains the session key');
			self::assertSame(['sessions.session_key'], self::columnsContaining(SessionService::HashKey($key)), 'its hash is in the sessions table and nowhere else');
		}
		finally
		{
			$statement = self::$db->prepare('UPDATE users SET password = ? WHERE id = ?');
			$statement->execute([password_hash(self::PASSWORD, PASSWORD_ARGON2ID), self::USER_ID]);
		}
	}

	/**
	 * The key appears in the Set-Cookie that delivers it and nowhere else the server writes:
	 * not in the login response's headers or body, not in a log line, and not in any later
	 * response made with it - an authenticated read, a refused one, and the logout.
	 */
	public function testOnlyTheSetCookieCarriesTheKey(): void
	{
		[$login, $key] = self::login();

		$responses = [
			'login' => $login,
			'an authenticated request' => self::send('GET', '/api/user', ['cookie' => $key]),
			'a page request' => self::send('GET', '/stockoverview', ['cookie' => $key]),
			'a refused request' => self::send('GET', '/api/users', ['cookie' => $key . 'x']),
			'the logout' => self::send('POST', '/logout', ['cookie' => $key])
		];

		foreach ($responses as $what => $response)
		{
			self::assertStringNotContainsString($key, json_encode($response['headers']), "$what: no response header carries the key");
			self::assertStringNotContainsString($key, $response['body'], "$what: the body does not carry the key");
			self::assertStringNotContainsString($key, $response['stderr'], "$what: no log line carries the key");
			self::assertStringNotContainsString(SessionService::HashKey($key), $response['body'] . $response['stderr'], "$what: nor its hash");

			foreach ($response['cookies'] as $cookie)
			{
				if ($what !== 'login')
				{
					self::assertNotSame($key, $cookie['value'], "$what: no cookie but the login's carries the key");
				}
			}
		}

		self::assertSame(401, self::statusFor($key), 'and the logout ended the session');
	}

	// --- The upgrade -------------------------------------------------------------------

	/**
	 * The acceptance criterion: sessions created before the migration still authenticate
	 * after it. The table is put in its state before 0321 - keys in plaintext, as the code
	 * before #1209 wrote them, and no record of 0321 - and the migration runs through
	 * MigrateDatabase(), the call bin/victual-migrate makes.
	 *
	 * Before the migration those rows do not match a lookup by the new code, which hashes
	 * what a client presents, and the schema gate refuses every request until the migration
	 * has run. That is the precondition showing it is the migration that keeps them
	 * working. A row already hashed (written by the new code before the
	 * migration was recorded) is left as it is, by the guard 0264 also has.
	 */
	public function testSessionsCreatedBeforeTheMigrationAuthenticateAfterIt(): void
	{
		$plaintextLive = RandomString(50);
		$plaintextRemembered = RandomString(50);
		$plaintextExpired = RandomString(50);
		$insert = self::$db->prepare('INSERT INTO sessions (session_key, user_id, expires) VALUES (?, ?, ?)');
		$insert->execute([$plaintextLive, self::USER_ID, date('Y-m-d H:i:s', strtotime('+30 days'))]);
		$insert->execute([$plaintextRemembered, self::USER_ID, date('Y-m-d H:i:s', strtotime('+90 days'))]);
		$insert->execute([$plaintextExpired, self::USER_ID, date('Y-m-d H:i:s', strtotime('-1 day'))]);

		$alreadyHashed = SessionService::GetInstance()->CreateSession(self::USER_ID);
		$hashedBefore = SessionService::HashKey($alreadyHashed);

		self::$db->exec('DELETE FROM migrations WHERE migration = 321');

		self::assertFalse(SessionService::GetInstance()->IsValidSession($plaintextLive), 'precondition: a plaintext row does not match a hashed lookup');
		// Over HTTP the question does not arise: the boot check refuses to serve a database
		// that has not run every migration the code ships, so new code never meets these rows
		self::assertSame(503, self::statusFor($plaintextLive), 'the schema gate refuses to serve before 0321 has run');

		DatabaseMigrationService::GetInstance()->MigrateDatabase();

		self::assertSame(1, (int)self::$db->query('SELECT count(*) FROM migrations WHERE migration = 321')->fetchColumn(), '0321 is recorded as applied');
		self::assertSame(
			[
				SessionService::HashKey($plaintextLive),
				SessionService::HashKey($plaintextRemembered),
				SessionService::HashKey($plaintextExpired),
				$hashedBefore
			],
			self::storedKeys(),
			'every plaintext key is replaced by its hash, in place, and the hashed row is not hashed again'
		);

		$service = SessionService::GetInstance();
		self::assertTrue($service->IsValidSession($plaintextLive), 'the live session survives the upgrade');
		self::assertTrue($service->IsValidSession($plaintextRemembered), 'and so does a "stay logged in" one');
		self::assertFalse($service->IsValidSession($plaintextExpired), 'an expired one stays expired');
		self::assertTrue($service->IsValidSession($alreadyHashed), 'the session the new code wrote is unaffected');
		self::assertSame(self::USER_ID, (int)$service->GetUserBySessionKey($plaintextLive)->id);
		self::assertSame(200, self::statusFor($plaintextLive), 'the pre-upgrade cookie authenticates over HTTP');
		self::assertSame(401, self::statusFor($plaintextExpired));
	}

	/**
	 * The importer's half of the same rule, called on rows already in a table: plaintext
	 * keys are hashed once, a hash is never hashed again, and a second call changes nothing.
	 */
	public function testTheHasherHashesPlaintextOnceAndLeavesHashesAlone(): void
	{
		$plaintext = RandomString(50);
		self::$db->prepare("INSERT INTO sessions (session_key, user_id, expires) VALUES (?, ?, now() + interval '1 day')")
			->execute([$plaintext, self::USER_ID]);
		$created = SessionService::GetInstance()->CreateSession(self::USER_ID);

		$lines = [];
		self::assertSame(1, StoredSessionKeyHasher::HashPlaintextKeys(self::$db, function ($line) use (&$lines) { $lines[] = $line; }));
		self::assertSame(['  hashed 1 session key(s) that were stored in plaintext'], $lines);
		$afterFirst = self::storedKeys();
		self::assertSame([SessionService::HashKey($plaintext), SessionService::HashKey($created)], $afterFirst);

		$lines = [];
		self::assertSame(0, StoredSessionKeyHasher::HashPlaintextKeys(self::$db, function ($line) use (&$lines) { $lines[] = $line; }));
		self::assertSame([], $lines, 'nothing to report the second time');
		self::assertSame($afterFirst, self::storedKeys(), 'a second pass changes nothing');

		self::assertTrue(SessionService::GetInstance()->IsValidSession($plaintext));
		self::assertTrue(SessionService::GetInstance()->IsValidSession($created));
	}
}
