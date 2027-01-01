<?php

namespace Victual\Tests\Pgsql;

use Firebase\JWT\JWT;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Victual\Services\ApiKeyService;
use Victual\Services\OAuth\LoginAttempt;
use Victual\Services\SessionService;
use Victual\Tests\Support\PgsqlSchemaTestCase;

/**
 * Signing in to the browser through the authorization server, and what that does to password login
 * (plan 47 piece 8, ADR-0067 decisions 1 and 3 to 6), against the stand-in issuer.
 */
class OAuthLoginTest extends PgsqlSchemaTestCase
{
	use OAuthFixtures {
		setUp as private prepare;
	}

	private const OTHER = 9601;
	private const REQUIREMENT = '/api/oauth/login-requirement';
	private const END_SESSION_ENDPOINT = 'https://id.example.test/realms/victual/protocol/openid-connect/logout';
	private const KEYCLOAK_DOWN = ['VICTUAL_OAUTH_DISCOVERY_URL' => 'http://127.0.0.1:1/'];

	protected function setUp(): void
	{
		$this->prepare();
		self::$db->exec('DELETE FROM oauth_login_settings');
		self::$db->exec('DELETE FROM login_attempts');
		self::$db->exec("DELETE FROM sessions WHERE origin = 'login'");
		self::$db->exec('UPDATE users SET disabled_at = NULL, must_change_password = 0, password_unusable = 0');
		self::$db->exec('DELETE FROM user_roles WHERE user_id = 1');
		self::$db->exec('DELETE FROM user_permissions WHERE user_id = 1');
		self::$db->prepare('UPDATE users SET password = ?')->execute([password_hash(self::PASSWORD, PASSWORD_ARGON2ID)]);
		self::session('oauth-session', self::USER);
		self::provide(discovery: ['end_session_endpoint' => self::END_SESSION_ENDPOINT]);
	}

	// ------------------------------------------------------------------ fixtures

	private static function session(string $key, int $userId): void
	{
		self::$db->prepare("INSERT INTO sessions (session_key, user_id, expires) VALUES (?, ?, now() + interval '1 day')")->execute([SessionService::HashKey($key), $userId]);
	}

	private static function location(array $response, int $status = 302): string
	{
		self::assertSame($status, $response['status'], $response['body'] . $response['errors']);

		return $response['headers']['Location'][0];
	}

	/** @return array{0: array<string, string>, 1: string} What the browser takes to the authorization server, and the attempt's cookie */
	private static function started(array $fields = []): array
	{
		$response = self::send('POST', '/oauth/login', body: $fields);
		[$endpoint, $query] = explode('?', self::location($response, 303), 2);
		self::assertSame(self::AUTHORIZATION_ENDPOINT, $endpoint);
		parse_str($query, $request);
		self::assertCount(1, $response['headers']['Set-Cookie']);
		self::assertMatchesRegularExpression('#^victual_login_attempt=[01][0-9a-f]{64}; Max-Age=600; Path=/oauth/callback; HttpOnly; SameSite=Lax$#D', $response['headers']['Set-Cookie'][0]);

		return [$request, substr($response['headers']['Set-Cookie'][0], strlen('victual_login_attempt='), 65)];
	}

	private static function provideToken(array $request, array $claims = [], string $key = 'rsa'): string
	{
		$token = self::idToken($request, $claims, $key);
		self::provide(['body' => ['id_token' => $token]], ['end_session_endpoint' => self::END_SESSION_ENDPOINT]);

		return $token;
	}

	/** Answers the callback, and returns the path the browser goes on to. */
	private static function answered(array $query, ?string $attempt, array $cookies = [], array $env = []): string
	{
		$response = self::send('GET', '/oauth/callback?' . http_build_query($query), cookie: $cookies + ($attempt === null ? [] : [LoginAttempt::COOKIE_NAME => $attempt]), env: $env);

		return substr(self::location($response), strlen('http://localhost'));
	}

	/** Signs in with the subject and returns where that ended. The session opened gets the key 'provider-session'. */
	private static function signIn(string $subject = 'subject-1', array $fields = []): string
	{
		[$request, $attempt] = self::started($fields);
		self::provideToken($request, ['sub' => $subject]);
		$path = self::answered(['code' => 'c', 'state' => $request['state']], $attempt);
		self::$db->prepare('UPDATE sessions SET session_key = ? WHERE id = (SELECT max(session_id) FROM oauth_sessions)')->execute([SessionService::HashKey('provider-session')]);

		return $path;
	}

	private static function logIn(string $username, string $password = self::PASSWORD, array $env = []): string
	{
		return substr(self::location(self::send('POST', '/login', body: ['username' => $username, 'password' => $password], env: $env)), strlen('http://localhost'));
	}

	private static function sessions(): int
	{
		return self::Number("SELECT count(*) FROM sessions WHERE origin = 'login'");
	}

	/** @return array<int, array<string, mixed>> */
	private static function events(): array
	{
		return self::$db->query('SELECT event, user_id, issuer, subject, reason, host(remote_address) AS remote_address FROM victual_auth.auth_audit ORDER BY id OFFSET ' . self::$auditRows)->fetchAll(PDO::FETCH_ASSOC);
	}

	private static function makeAdministrator(int $userId = self::USER): void
	{
		self::$db->exec("INSERT INTO user_permissions (user_id, permission_id) SELECT $userId, id FROM permission_hierarchy WHERE name = 'ADMIN'");
	}

	private static function requireProvider(): void
	{
		self::$db->exec('INSERT INTO oauth_login_settings (required) VALUES (true)');
	}

	private static function change(array $body, string $cookie = 'oauth-session', array $env = []): array
	{
		return self::send('PUT', self::REQUIREMENT, body: $body, cookie: $cookie, env: $env);
	}

	private static function username(int $id): string
	{
		return self::$db->query("SELECT username FROM users WHERE id = $id")->fetchColumn();
	}

	// ------------------------------------------------------------------ signing in

	public function testAPersonSignsIn(): void
	{
		$permissions = fn () => self::$db->query('SELECT jsonb_agg(permission_name ORDER BY permission_name) FROM user_permissions_resolved WHERE user_id = ' . self::USER)->fetchColumn();
		$user = fn () => self::$db->query('SELECT to_jsonb(u) FROM users u WHERE id = ' . self::USER)->fetchColumn();
		$before = [$permissions(), $user()];

		[$request, $attempt] = self::started();
		self::assertSame(['response_type' => 'code', 'client_id' => 'victual', 'redirect_uri' => self::REDIRECT_URI, 'scope' => 'openid'], array_slice($request, 0, 4));
		self::assertSame('S256', $request['code_challenge_method']);
		self::assertArrayNotHasKey('prompt', $request, 'who is signed in there already is not asked again');
		self::assertSame(3, count(array_unique([$request['state'], $request['nonce'], $request['code_challenge']])));
		self::assertSame(1, self::sessions(), 'starting writes nothing');

		$token = self::provideToken($request, ['sub' => 'subject-1']);
		$response = self::send('GET', '/oauth/callback?' . http_build_query(['code' => 'the-code', 'state' => $request['state'], 'iss' => self::ISSUER]),
			cookie: [LoginAttempt::COOKIE_NAME => $attempt]);
		self::assertSame('http://localhost/', self::location($response));
		self::assertStringStartsWith('victual_login_attempt=; Max-Age=0; Path=/oauth/callback;', $response['headers']['Set-Cookie'][0]);

		$fields = json_decode(file_get_contents(self::$directory . '/log.post'), true)['fields'];
		self::assertSame($request['code_challenge'], JWT::urlsafeB64Encode(hash('sha256', $fields['code_verifier'], true)));
		self::assertSame(['the-code', 'the-secret'], [$fields['code'], $fields['client_secret']]);

		$opened = self::$db->query('SELECT s.user_id, s.origin, s.expires < now() + interval \'31 days\' AS bounded, o.issuer, o.subject, o.id_token FROM oauth_sessions o JOIN sessions s ON s.id = o.session_id')->fetchAll(PDO::FETCH_ASSOC);
		self::assertSame([['user_id' => self::USER, 'origin' => 'login', 'bounded' => true, 'issuer' => self::ISSUER, 'subject' => 'subject-1', 'id_token' => $token]], $opened);
		self::assertSame([['event' => 'provider_login', 'user_id' => self::USER, 'issuer' => self::ISSUER, 'subject' => 'subject-1', 'reason' => null, 'remote_address' => null]], self::events());
		self::assertSame($before, [$permissions(), $user()], 'the account is what it was');

		// The session is one like any other
		self::$db->prepare('UPDATE sessions SET session_key = ? WHERE id = (SELECT session_id FROM oauth_sessions)')->execute([SessionService::HashKey('provider-session')]);
		self::assertSame(200, self::send('GET', '/api/stock', cookie: 'provider-session')['status']);
	}

	public function testStayingLoggedIn(): void
	{
		self::assertSame('/', self::signIn(fields: ['stay_logged_in' => 'on']));
		self::assertSame(1, self::Number("SELECT count(*) FROM oauth_sessions o JOIN sessions s ON s.id = o.session_id WHERE s.expires > now() + interval '40 days'"));
	}

	/** Nobody is created, and a refusal opens nothing. */
	public function testAnAccountWithoutALinkIsRefused(): void
	{
		$users = self::Number('SELECT count(*) FROM users');
		self::link('old-subject', self::USER, 'https://old.example.test');

		foreach (['stranger', 'old-subject'] as $subject)
		{
			self::assertSame('/login?signin=not_linked', self::signIn($subject));
		}

		self::assertSame([$users, 1], [self::Number('SELECT count(*) FROM users'), self::sessions()]);
		self::assertSame([['provider_login_refused', null, 'stranger', 'not_linked'], ['provider_login_refused', null, 'old-subject', 'not_linked']],
			array_map(fn (array $row) => [$row['event'], $row['user_id'], $row['subject'], $row['reason']], self::events()));
	}

	public function testAgentsDoNotParticipateInHumanSignInOrDelegation(): void
	{
		self::makeAdministrator();
		self::$db->exec("INSERT INTO users (id, username, password, password_unusable, kind, administrator_id)
			VALUES (9602, 'automation', '', 1, 'agent', " . self::USER . ")");
		try
		{
			$state = self::send('GET', self::REQUIREMENT, cookie: 'oauth-session');
			self::assertSame(200, $state['status'], $state['body']);
			self::assertNotContains(9602, array_column($state['json']['unlinked_users'], 'id'));
			self::assertSame(404, self::send('GET', '/user/9602/identities', cookie: 'oauth-session')['status']);
			self::assertSame(404, self::send('POST', '/api/users/9602/identities', body: ['subject' => 'agent-subject'], cookie: 'oauth-session')['status']);
			self::$db->exec("INSERT INTO user_permissions (user_id, permission_id) SELECT 9602, id FROM permission_hierarchy WHERE name = 'USERS_EDIT_SELF'");
			$key = bin2hex(random_bytes(25));
			self::$db->prepare("INSERT INTO api_keys (api_key, key_hint, user_id, expires, key_type) VALUES (?, 'hint', 9602, now() + interval '1 day', 'default')")
				->execute([ApiKeyService::HashKey($key)]);
			self::assertSame(404, self::send('POST', '/api/user/identities/start-link', ['VICTUAL-API-KEY' => $key])['status']);
			self::assertSame(0, self::Number('SELECT count(*) FROM user_identities WHERE user_id = 9602'));

			// Even a stale link cannot turn an independent agent into a delegated user.
			self::link('agent-subject', 9602);
			self::assertSame('/login?signin=not_linked', self::signIn('agent-subject'));
			self::assertSame(0, self::Number('SELECT count(*) FROM sessions WHERE user_id = 9602'));
			self::assertSame(401, self::withToken(self::token(claims: ['sub' => 'agent-subject']))['status']);
			self::assertSame(0, self::Number('SELECT count(*) FROM oauth_grants WHERE user_id = 9602'));
			self::assertSame(200, self::withToken(self::token())['status']);
		}
		finally
		{
			self::$db->exec('DELETE FROM api_keys WHERE user_id = 9602; DELETE FROM user_permissions WHERE user_id = 9602;
				DELETE FROM user_identities WHERE user_id = 9602; DELETE FROM users WHERE id = 9602');
		}
	}

	/** Gate B: a disabled user is refused whatever the credential (decision 6). */
	public function testADisabledUserIsRefused(): void
	{
		self::$db->exec('UPDATE users SET disabled_at = now() WHERE id = ' . self::USER);
		self::assertSame('/login?signin=disabled', self::signIn());
		self::assertSame(0, self::Number('SELECT count(*) FROM oauth_sessions'));
		self::assertSame(['provider_login_refused', self::USER, 'disabled'], [self::events()[0]['event'], self::events()[0]['user_id'], self::events()[0]['reason']]);
	}

	/** An answer counts only in the browser that asked, and only when everything in it holds. */
	public function testAnAnswerThatProvesNothing(): void
	{
		[$request, $attempt] = self::started();
		self::provideToken($request);
		$answer = ['code' => 'c', 'state' => $request['state']];
		[, $another] = self::started();

		foreach ([[$answer, null], [$answer, $another], [$answer, 'x'], [$answer, $attempt . "\n"], [['code' => 'c'], $attempt], [['code' => 'c', 'state' => ['x']], $attempt]] as [$query, $cookie])
		{
			self::assertSame('/login?signin=expired', self::answered($query, $cookie));
		}

		self::assertSame('/login?signin=cancelled', self::answered(['error' => 'access_denied', 'state' => $request['state']], $attempt));

		foreach ([['error' => 'server_error'], [], ['code' => 'c', 'iss' => 'https://other.example.test']] as $query)
		{
			self::assertSame('/login?signin=failed', self::answered($query + ['state' => $request['state']], $attempt));
		}

		foreach ([['nonce' => 'other'], ['aud' => self::AUDIENCE], ['iss' => 'https://other.example.test'], ['exp' => time() - 3600], ['typ' => 'Bearer'], ['sub' => ''], ['sub' => str_repeat('s', 256)]] as $claims)
		{
			self::provideToken($request, $claims);
			self::assertSame('/login?signin=failed', self::answered($answer, $attempt), json_encode($claims));
		}

		self::provideToken($request, key: 'other');
		self::assertSame('/login?signin=failed', self::answered($answer, $attempt), 'an unknown key');
		self::provide();
		self::assertSame('/login?signin=failed', self::answered($answer, $attempt), 'the code is refused');
		self::assertSame([1, []], [self::sessions(), self::events()]);
	}

	/** The one callback address serves both, and an attempt left behind in the browser changes no link. */
	public function testTheAnswerToAnAccountLinkIsNoLogin(): void
	{
		self::grant('USERS_EDIT_SELF');
		[, $attempt] = self::started();
		$cookies = [SessionService::SESSION_COOKIE_NAME => 'oauth-session'];
		$link = self::send('POST', '/api/user/identities/start-link', body: ['current_password' => self::PASSWORD], cookie: 'oauth-session');
		parse_str(explode('?', $link['json']['authorization_url'], 2)[1], $request);
		self::provideToken($request, ['sub' => 'person-2']);

		self::assertSame('/user/' . self::USER . '/identities?link=linked', self::answered(['code' => 'c', 'state' => $request['state']], $attempt, $cookies));
		self::assertSame(0, self::Number('SELECT count(*) FROM oauth_sessions'));

		// And the other way round: a login while somebody is logged in opens a session of its own
		[$request, $attempt] = self::started();
		self::provideToken($request, ['sub' => 'person-2']);
		self::assertSame('/', self::answered(['code' => 'c', 'state' => $request['state']], $attempt, $cookies));
		self::assertSame(1, self::Number('SELECT count(*) FROM oauth_sessions'));
	}

	public function testWithoutKeycloakThePasswordStillWorks(): void
	{
		$response = self::send('POST', '/oauth/login', body: [], env: self::KEYCLOAK_DOWN);
		self::assertSame('http://localhost/login?signin=unreachable', self::location($response));
		self::assertArrayNotHasKey('Set-Cookie', $response['headers']);
		self::assertStringContainsString('could not be started', $response['errors']);

		self::provide(discovery: ['authorization_endpoint' => 'http://id.example.test/auth']);
		self::assertStringEndsWith('?signin=unreachable', self::location(self::send('POST', '/oauth/login', body: [])));
		self::assertSame('/', self::logIn('token-user', env: self::KEYCLOAK_DOWN));
	}

	/** Decision 5: the flag is about the password, so the sign-in counts and the browser goes to the password form. */
	public function testAForcedPasswordChange(): void
	{
		self::grant('USERS_EDIT_SELF');
		self::$db->exec('UPDATE users SET must_change_password = 1 WHERE id = ' . self::USER);
		self::assertSame('/', self::signIn());
		self::assertStringEndsWith('/user/' . self::USER . '?changepw=true', self::location(self::send('GET', '/stockoverview', cookie: 'provider-session')));

		$response = self::send('PUT', '/api/users/' . self::USER, body: ['username' => 'token-user', 'password' => 'another long password', 'current_password' => self::PASSWORD], cookie: 'provider-session');
		self::assertSame(204, $response['status'], $response['body']);
		self::assertSame(1, self::sessions(), 'the new session replaced every other one');
		self::assertSame(1, self::Number('SELECT count(*) FROM oauth_sessions'), 'and is still one that Keycloak opened');
		self::assertSame(401, self::send('GET', '/api/user', cookie: 'provider-session')['status']);
	}

	/**
	 * Of two password changes sent at once, both with the right current password, only the first
	 * counts (issue #1296). Without USERS_EDIT_SELF the users row is all they wait for; with it
	 * they already wait for each other in RolesService::Mutate(), after the password was checked.
	 */
	#[DataProvider('withAndWithoutEditSelf')]
	public function testTwoForcedPasswordChangesAtOnce(bool $editSelf): void
	{
		if ($editSelf)
		{
			self::grant('USERS_EDIT_SELF');
		}
		self::$db->exec('UPDATE users SET must_change_password = 1 WHERE id = ' . self::USER);
		self::signIn();

		// Holding the row lets both requests pass the password check before either one writes
		$pid = self::Number('SELECT pg_backend_pid()');
		self::$db->beginTransaction();
		self::$db->exec('SELECT 1 FROM users WHERE id = ' . self::USER . ' FOR UPDATE');
		$change = fn (string $password) => self::start('PUT', '/api/users/' . self::USER, body: ['password' => $password, 'current_password' => self::PASSWORD], cookie: 'provider-session');
		$first = $change('the first new password');
		$firstPid = self::waitForBlockedBy($pid);
		$second = $change('the second new password');
		self::waitForBlockedBy($firstPid);
		self::$db->commit();
		$first = self::finish($first);
		$second = self::finish($second);

		self::assertSame(204, $first['status'], $first['body']);
		self::assertSame(400, $second['status'], $second['body']);
		self::assertStringContainsString('changed by another request', $second['json']['error_message']);
		self::assertSame(0, self::Number('SELECT count(*) FROM login_attempts'), 'the refusal is not a failed attempt');

		$hash = self::$db->query('SELECT password FROM users WHERE id = ' . self::USER)->fetchColumn();
		self::assertTrue(password_verify('the first new password', $hash));
		self::assertSame(1, self::sessions(), 'the session that the first change opened');
		self::assertSame(1, self::Number('SELECT count(*) FROM oauth_sessions JOIN sessions ON sessions.id = session_id'), 'is still one that Keycloak opened');
	}

	/** @return array<string, array{bool}> */
	public static function withAndWithoutEditSelf(): array
	{
		return ['without USERS_EDIT_SELF' => [false], 'with USERS_EDIT_SELF' => [true]];
	}

	// ------------------------------------------------------------------ logging out

	public function testLoggingOutEndsTheSignInToo(): void
	{
		self::signIn();
		$token = self::$db->query('SELECT id_token FROM oauth_sessions')->fetchColumn();
		[$endpoint, $query] = explode('?', self::location(self::send('POST', '/logout', cookie: 'provider-session'), 303), 2);
		parse_str($query, $parameters);

		self::assertSame(self::END_SESSION_ENDPOINT, $endpoint);
		self::assertSame(['id_token_hint' => $token, 'client_id' => 'victual', 'post_logout_redirect_uri' => 'https://victual.example.test/'], $parameters);
		self::assertSame(0, self::Number('SELECT count(*) FROM oauth_sessions'));

		// A session that a password opened never goes there
		self::assertSame('http://localhost/', self::location(self::send('POST', '/logout', cookie: 'oauth-session', env: self::KEYCLOAK_DOWN)));
		self::assertSame(0, self::sessions());
	}

	public function testLoggingOutWithoutKeycloak(): void
	{
		foreach ([[null, self::KEYCLOAK_DOWN], ['javascript:alert(1)', []], [null, []]] as [$endpoint, $env])
		{
			self::signIn();
			self::provide(discovery: ['end_session_endpoint' => $endpoint]);
			$response = self::send('POST', '/logout', cookie: 'provider-session', env: $env);
			self::assertSame('http://localhost/login?signin=still_signed_in', self::location($response));
			self::assertStringContainsString('could not be ended', $response['errors']);
			self::assertSame(0, self::Number('SELECT count(*) FROM oauth_sessions'), 'the session here is over all the same');
		}

		// Signing in through Keycloak was turned off meanwhile
		self::signIn();
		self::assertSame('http://localhost/', self::location(self::send('POST', '/logout', cookie: 'provider-session', env: ['VICTUAL_OAUTH_CLIENT_SECRET' => ''])));
	}

	public function testUnlinkingEndsTheSessionsOpenedWithTheAccount(): void
	{
		self::grant('USERS_EDIT_SELF', 'USERS_EDIT');
		$unlink = fn (int $userId, string $cookie) => self::send('POST', "/api/users/$userId/identities/" . self::Number("SELECT id FROM user_identities WHERE user_id = $userId") . '/unlink',
			body: ['current_password' => self::PASSWORD], cookie: $cookie)['status'];

		self::signIn();
		self::$db->prepare('UPDATE sessions SET session_key = ? WHERE session_key = ?')->execute([SessionService::HashKey('first'), SessionService::HashKey('provider-session')]);
		self::signIn();
		self::assertSame(204, $unlink(self::USER, 'provider-session'));
		self::assertSame(401, self::send('GET', '/api/user', cookie: 'first')['status']);
		self::assertSame(200, self::send('GET', '/api/user', cookie: 'provider-session')['status'], 'not the session that made the change');
		self::assertSame(200, self::send('GET', '/api/user', cookie: 'oauth-session')['status'], 'nor one that a password opened');

		self::$db->prepare('DELETE FROM sessions WHERE session_key = ?')->execute([SessionService::HashKey('provider-session')]);
		self::link('other-person', self::OTHER);
		self::signIn('other-person');
		self::assertSame(1, self::Number('SELECT count(*) FROM sessions WHERE user_id = ' . self::OTHER));
		self::assertSame(204, $unlink(self::OTHER, 'oauth-session'));
		self::assertSame(0, self::Number('SELECT count(*) FROM sessions WHERE user_id = ' . self::OTHER));
	}

	// ------------------------------------------------------------------ requiring it

	/** Decision 3's first setting: with an issuer, every password works until somebody requires Keycloak. */
	public function testPasswordsWorkWhileItIsOptional(): void
	{
		self::assertSame('/', self::logIn('token-user'));
		self::assertSame('/login?invalid=true', self::logIn('token-user', 'wrong'));
	}

	/** Gate B: Keycloak is stopped, and the bootstrap administrator and a second administrator log in. */
	public function testOnlyAdministratorsUseAPasswordWhenItIsRequired(): void
	{
		self::requireProvider();
		$sessions = self::sessions();

		self::assertSame('/login?signin=required', self::logIn('token-user'));
		self::assertSame(0, self::Number('SELECT count(*) FROM login_attempts'), 'the password was right');
		self::assertSame('/login?invalid=true', self::logIn('token-user', 'wrong'), 'a wrong password does not say who is an administrator');
		self::assertSame(1, self::Number('SELECT count(*) FROM login_attempts'));
		self::assertSame('/login?invalid=true', self::logIn('nobody'));
		self::$db->exec('UPDATE users SET disabled_at = now() WHERE id = ' . self::USER);
		self::assertSame('/login?invalid=true', self::logIn('token-user'));
		self::$db->exec('UPDATE users SET disabled_at = NULL');
		self::assertSame($sessions, self::sessions());

		self::makeAdministrator();
		foreach ([self::username(1), 'token-user'] as $username)
		{
			self::assertSame('/', self::logIn($username, env: self::KEYCLOAK_DOWN), $username);
		}
		self::assertSame($sessions + 2, self::sessions());

		// ADR-0007's throttle holds for them too
		self::$db->exec('DELETE FROM login_attempts');
		for ($i = 0; $i < (int)VICTUAL_LOGIN_THROTTLE_MAX_ATTEMPTS; $i++)
		{
			self::logIn('token-user', 'wrong');
		}
		self::assertSame('/login?invalid=true', self::logIn('token-user'));
	}

	/** A login and turning the requirement on wait for each other, whichever comes first. */
	public function testNoPasswordSessionSlipsInWhileItIsTurnedOn(): void
	{
		$pid = self::Number('SELECT pg_backend_pid()');
		self::$db->beginTransaction();
		self::$db->exec('INSERT INTO oauth_login_settings (required) VALUES (true)');
		$login = self::start('POST', '/login', body: ['username' => 'token-user', 'password' => self::PASSWORD]);
		self::waitForBlockedBy($pid);
		self::$db->commit();
		self::assertStringEndsWith('/login?signin=required', self::location(self::finish($login)));

		self::$db->exec('DELETE FROM oauth_login_settings');
		self::makeAdministrator(1);
		self::session('admin-session', 1);
		self::$db->beginTransaction();
		self::$db->exec('LOCK TABLE oauth_login_settings IN SHARE MODE');
		self::session('late-session', self::OTHER);
		$setting = self::start('PUT', self::REQUIREMENT, body: ['required' => true, 'confirmed' => true], cookie: 'admin-session');
		self::waitForBlockedBy($pid);
		self::$db->commit();
		$response = self::finish($setting);
		self::assertSame(204, $response['status'], $response['body']);
		self::assertSame(401, self::send('GET', '/api/user', cookie: 'late-session')['status']);
	}

	/** The setting has no effect without a provider to sign in through, or nobody could log in. */
	public function testItHasNoEffectWithoutAProvider(): void
	{
		self::requireProvider();

		foreach ([['VICTUAL_OAUTH_CLIENT_SECRET' => ''], array_fill_keys(array_keys(self::configuration()), '')] as $env)
		{
			self::assertSame('/', self::logIn('token-user', env: $env));
		}
	}

	public function testAnAdministratorRequiresIt(): void
	{
		self::makeAdministrator();
		self::session('other-session', self::OTHER);
		self::session('admin-session', 1);
		self::link('other-person', self::OTHER);
		self::signIn('other-person');
		self::$db->exec("INSERT INTO sessions (session_key, user_id, expires, origin) VALUES ('proxy', " . self::OTHER . ", now() + interval '1 day', 'reverse_proxy')");
		$state = fn () => self::send('GET', self::REQUIREMENT, cookie: 'oauth-session')['json'];

		$before = $state();
		self::assertSame([false, true, null, null], [$before['required'], $before['available'], $before['changed_at'], $before['changed_by_user_id']]);
		$unlinked = array_column($before['unlinked_users'], 'keeps_password', 'id');
		self::assertTrue($unlinked[1]);
		self::assertArrayNotHasKey(self::USER, $unlinked);
		self::assertArrayNotHasKey(self::OTHER, $unlinked);

		// Everyone linked but the bootstrap administrator, who keeps the password: nothing to confirm
		self::$db->exec('UPDATE users SET disabled_at = now() WHERE id NOT IN (1, ' . self::USER . ', ' . self::OTHER . ')');
		self::assertSame([1], array_column($state()['unlinked_users'], 'id'));
		self::assertSame(204, self::change(['required' => true])['status']);
		$after = $state();
		self::assertSame([true, self::USER], [$after['required'], $after['changed_by_user_id']]);

		$status = fn (string $key) => self::send('GET', '/api/user', cookie: $key)['status'];
		self::assertSame([200, 200, 200, 401], [$status('oauth-session'), $status('admin-session'), $status('provider-session'), $status('other-session')],
			'only a session that a password opened for somebody who may not use one any more ends');
		self::assertSame(1, self::Number("SELECT count(*) FROM sessions WHERE session_key = 'proxy'"));

		// Turned off and on again, now with somebody who would lose access
		self::assertSame(204, self::change(['required' => false])['status']);
		self::assertFalse($state()['required']);
		self::$db->exec('DELETE FROM user_identities WHERE user_id = ' . self::OTHER);
		$refused = self::change(['required' => true]);
		self::assertSame(400, $refused['status']);
		self::assertStringContainsString('1 enabled users have no linked Keycloak account', $refused['json']['error_message']);
		self::assertSame(400, self::change(['required' => true, 'confirmed' => 'yes'])['status']);
		self::assertFalse($state()['required']);
		self::assertSame(204, self::change(['required' => true, 'confirmed' => true])['status']);
		self::assertTrue($state()['required']);
	}

	public function testWhatRequiringItNeeds(): void
	{
		foreach ([['required' => true, 'confirmed' => true], ['required' => false]] as $body)
		{
			self::assertSame(403, self::change($body)['status']);
		}
		self::assertSame(403, self::send('GET', self::REQUIREMENT, cookie: 'oauth-session')['status']);
		self::assertSame(403, self::send('GET', '/signinsettings', cookie: 'oauth-session')['status']);

		self::makeAdministrator();
		foreach ([[], ['required' => 'true'], ['required' => 1]] as $body)
		{
			self::assertSame(400, self::change($body)['status'], json_encode($body));
		}

		$refused = self::change(['required' => true, 'confirmed' => true], env: ['VICTUAL_OAUTH_CLIENT_SECRET' => '']);
		self::assertSame(400, $refused['status']);
		self::assertStringContainsString('is not set up', $refused['json']['error_message']);

		self::$db->exec('UPDATE users SET password_unusable = 1');
		$refused = self::change(['required' => true, 'confirmed' => true]);
		self::assertSame(400, $refused['status']);
		self::assertStringContainsString('nobody could log in while Keycloak is down', $refused['json']['error_message']);

		foreach (['GET', 'PUT'] as $method)
		{
			self::assertSame(403, self::withToken(self::token(self::ALL_SCOPES), $method, self::REQUIREMENT, $method === 'PUT' ? ['required' => false] : null)['status']);
		}
		self::assertSame(0, self::Number('SELECT count(*) FROM oauth_login_settings'));
	}

	// ------------------------------------------------------------------ pages

	public function testTheLoginPage(): void
	{
		$page = fn (string $outcome = '') => self::send('GET', '/login' . ($outcome === '' ? '' : '?signin=' . urlencode($outcome)))['body'];
		$messages = [
			'not_linked' => 'link it under Linked Keycloak accounts', 'disabled' => 'is disabled', 'cancelled' => 'was cancelled', 'expired' => 'no longer valid', 'failed' => 'sign-in failed',
			'unreachable' => 'You can log in with your Victual password', 'required' => 'cannot log in with a password', 'still_signed_in' => 'may still be signed in there'
		];

		self::assertStringContainsString('formaction="http://localhost/oauth/login"', $page());
		self::assertStringNotContainsString('Only administrators can log in with a password', $page());

		foreach ($messages as $outcome => $message)
		{
			$body = $page($outcome);
			self::assertStringContainsString($message, $body);
			self::assertSame(in_array($outcome, ['not_linked', 'disabled', 'failed', 'still_signed_in'], true), str_contains($body, 'name="ask_again"'), $outcome);
		}
		self::assertStringNotContainsString('<script>x', $page('<script>x'));
		self::assertSame(200, self::send('GET', '/login?signin[]=x')['status']);
		self::assertSame('login', self::started(['ask_again' => '1'])[0]['prompt']);

		self::requireProvider();
		self::assertStringContainsString('Only administrators can log in with a password', $page());
		self::assertStringContainsString('Ask an administrator to link it', $page('not_linked'));
		self::assertStringContainsString('Administrators can log in with their password', $page('unreachable'));
	}

	public function testTheSettingsPage(): void
	{
		$page = fn (array $env = []) => self::send('GET', '/signinsettings', cookie: 'oauth-session', env: $env)['body'];
		self::assertStringNotContainsString('/signinsettings', self::send('GET', '/user/' . self::USER, cookie: 'oauth-session')['body']);

		self::makeAdministrator();
		$losing = self::Number('SELECT count(*) FROM users WHERE id NOT IN (1, ' . self::USER . ')');
		$body = $page();
		self::assertStringContainsString('data-required="true"', $body);
		self::assertStringContainsString('data-losing-access="' . $losing . '"', $body);
		self::assertStringContainsString('Keeps the password login', $body);
		self::assertStringContainsString('/user/' . self::OTHER . '/identities', $body);
		self::assertStringContainsString('/signinsettings', self::send('GET', '/connectedapps', cookie: 'oauth-session')['body']);
		self::assertStringNotContainsString('login-requirement-button', $page(['VICTUAL_OAUTH_CLIENT_SECRET' => '']));

		self::requireProvider();
		self::assertStringContainsString('data-required="false"', $page());
		self::assertStringContainsString('All passwords work', $page(['VICTUAL_OAUTH_CLIENT_SECRET' => '']));

		self::$db->exec("INSERT INTO user_identities (issuer, subject, user_id) SELECT '" . self::ISSUER . "', 'p' || id, id FROM users");
		self::assertStringContainsString('Every enabled user has a linked', $page());
	}

	/** Classic mode, and an installation that a reverse proxy logs people in to, know none of this. */
	public function testWhereItIsNotOffered(): void
	{
		self::makeAdministrator();
		$classic = array_fill_keys(array_keys(self::configuration()), '');

		foreach ([['POST', '/oauth/login'], ['GET', '/signinsettings'], ['GET', self::REQUIREMENT], ['PUT', self::REQUIREMENT]] as [$method, $path])
		{
			self::assertSame(404, self::send($method, $path, body: $method === 'GET' ? null : ['required' => true], cookie: 'oauth-session', env: $classic)['status'], $path);
		}

		[$request, $attempt] = self::started();
		self::provideToken($request);

		foreach ([$classic, ['VICTUAL_OAUTH_CLIENT_SECRET' => ''], ['VICTUAL_AUTH_CLASS' => 'Victual\\Middleware\\Auth\\ReverseProxyAuthMiddleware', 'VICTUAL_REVERSE_PROXY_AUTH_HEADER' => 'X-User', 'VICTUAL_REVERSE_PROXY_AUTH_TRUSTED_PROXIES' => '127.0.0.1']] as $env)
		{
			self::assertSame(404, self::send('POST', '/oauth/login', body: [], env: $env)['status']);
			self::assertStringNotContainsString('provider-login-button', self::send('GET', '/login', env: $env)['body']);
			self::send('GET', '/oauth/callback?' . http_build_query(['code' => 'c', 'state' => $request['state']]), cookie: [LoginAttempt::COOKIE_NAME => $attempt], env: $env);
			self::assertSame(0, self::Number('SELECT count(*) FROM oauth_sessions'));
		}
	}

	/** Pause a password login after verification while the administrator disables the account. */
	public function testDisableDuringPasswordLoginLeavesNoSession(): void
	{
		self::makeAdministrator(1);
		self::session('review-admin', 1);
		$pid = self::Number('SELECT pg_backend_pid()');
		self::$db->beginTransaction();
		self::$db->exec('LOCK TABLE oauth_login_settings IN ROW EXCLUSIVE MODE');
		$login = self::start('POST', '/login', body: ['username' => 'token-user', 'password' => self::PASSWORD]);
		self::waitForBlockedBy($pid);
		$disable = self::send('POST', '/api/users/9600/disable', cookie: 'review-admin');
		self::$db->commit();
		$result = self::finish($login);

		self::assertSame(204, $disable['status']);
		self::assertSame(1, self::Number('SELECT count(*) FROM users WHERE id = 9600 AND disabled_at IS NOT NULL'));
		self::assertStringEndsWith('/login?invalid=true', self::location($result));
		self::assertSame(0, self::Number("SELECT count(*) FROM sessions WHERE user_id = 9600 AND origin = 'login'"));
	}

	public function testPasswordChangedDuringVerificationCannotOpenASession(): void
	{
		$pid = self::Number('SELECT pg_backend_pid()');
		self::$db->beginTransaction();
		self::$db->exec('LOCK TABLE oauth_login_settings IN ROW EXCLUSIVE MODE');
		$login = self::start('POST', '/login', body: ['username' => 'token-user', 'password' => self::PASSWORD]);
		self::waitForBlockedBy($pid);
		self::$db->prepare('UPDATE users SET password = ? WHERE id = 9600')->execute([password_hash('replacement', PASSWORD_ARGON2ID)]);
		self::$db->commit();

		self::assertStringEndsWith('/login?invalid=true', self::location(self::finish($login)));
		self::assertSame('/', self::logIn('token-user', 'replacement'));
	}
}
