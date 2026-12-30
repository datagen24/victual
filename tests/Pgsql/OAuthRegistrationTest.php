<?php

namespace Victual\Tests\Pgsql;

use PDO;
use Victual\Services\OAuth\ClientRegistrations;
use Victual\Services\OAuth\KeycloakClients;
use Victual\Services\OAuth\RegistrationTokenCipher;
use Victual\Services\SessionService;
use Victual\Tests\Support\PgsqlSchemaTestCase;

/**
 * Client registration and the "Connected apps" page (plan 47 piece 5, ADR-0055 decisions 6 and 8),
 * against the stand-in issuer. What Keycloak itself does with these requests is tested by
 * .devtools/keycloak-config/registration.mjs.
 */
class OAuthRegistrationTest extends PgsqlSchemaTestCase
{
	use OAuthFixtures {
		setUp as private prepare;
	}

	private const REGISTER = '/oauth/register';
	private const APPS = '/api/user/connected-apps';
	private const TOKEN = '/realms/victual/token';
	private const CLIENTS = '/realms/victual/clients-registrations/default';
	/** What Claude Code sends. */
	private const REQUEST = [
		'client_name' => 'Claude Code (victual)', 'redirect_uris' => ['http://localhost:49152/callback'], 'grant_types' => ['authorization_code', 'refresh_token'],
		'response_types' => ['code'], 'token_endpoint_auth_method' => 'none', 'scope' => 'victual:read.base'
	];

	protected function setUp(): void
	{
		$this->prepare();
		self::$db->exec('DELETE FROM oauth_clients');
		self::keycloak();
	}

	/** Makes the issuer act as Keycloak does, with some of its answers replaced. */
	private static function keycloak(array $answers = []): void
	{
		self::serve($answers + [
			self::DISCOVERY_PATH => ['body' => ['issuer' => self::ISSUER, 'jwks_uri' => self::$issuerUrl . self::JWKS_PATH, 'token_endpoint' => self::$issuerUrl . self::TOKEN]],
			self::JWKS_PATH => ['body' => ['keys' => [self::$keys['rsa']['jwk']]]],
			'POST ' . self::TOKEN => ['body' => ['access_token' => 'adapter-token']],
			'POST ' . self::CLIENTS => ['status' => 201, 'body' => ['registrationAccessToken' => 'registration-token']],
			'DELETE ' . self::CLIENTS . '/*' => ['status' => 204, 'body' => '']
		]);
		file_put_contents(self::$directory . '/log.requests', '');
	}

	/** @return array<int, array<string, mixed>> The requests the issuer got since keycloak(), without the discovery ones */
	private static function requests(): array
	{
		$requests = array_map(fn (string $line) => json_decode($line, true), file(self::$directory . '/log.requests', FILE_IGNORE_NEW_LINES));

		return array_values(array_filter($requests, fn (array $request) => $request['method'] !== 'GET'));
	}

	/** @return string[] "METHOD path" of each */
	private static function calls(): array
	{
		return array_map(fn (array $request) => $request['method'] . ' ' . $request['path'], self::requests());
	}

	private static function register(array $changes = [], array $env = []): array
	{
		return self::send('POST', self::REGISTER, body: array_filter($changes + self::REQUEST, fn ($value) => $value !== null), env: $env);
	}

	private static function assertRefused(array $response, int $status, string $error, string $message = ''): void
	{
		self::assertSame([$status, $error], [$response['status'], $response['json']['error'] ?? null], $message . $response['body'] . $response['errors']);
		self::assertNotEmpty($response['json']['error_description']);
		self::assertSame(['no-store'], $response['headers']['Cache-Control']);
	}

	/** Inserts a client that was registered at the given time, with a token Victual can read. */
	private static function registered(string $clientId, string $slot, string $created = "now() - interval '2 hours'", ?string $token = 'registration-token'): int
	{
		$insert = self::$db->prepare("INSERT INTO oauth_clients (client_id, slot, name, redirect_uris, scopes, registration_token, created_at) VALUES (?, ?, 'App', '{http://localhost/cb}', ?, ?, $created) RETURNING id");
		$insert->execute([$clientId, $slot, '{' . implode(',', self::ALL_SCOPES) . '}', $token === null ? null : RegistrationTokenCipher::Encrypt($token, $clientId)]);

		return (int)$insert->fetchColumn();
	}

	private static function granted(int $clientId, int $userId): int
	{
		self::$db->exec("UPDATE oauth_clients SET first_used_at = now() WHERE id = $clientId");

		return self::Number("INSERT INTO oauth_grants (oauth_client_id, user_id, scope_ceiling, used_scopes) VALUES ($clientId, $userId, '{victual:read.base}', '{victual:read.base}') RETURNING id");
	}

	/** @return string[] */
	private static function live(): array
	{
		return self::$db->query('SELECT client_id FROM oauth_clients WHERE freed_at IS NULL ORDER BY client_id')->fetchAll(PDO::FETCH_COLUMN);
	}

	// ------------------------------------------------------------------ registering

	public function testAClientRegisters(): void
	{
		$response = self::register();
		self::assertSame(201, $response['status'], $response['body'] . $response['errors']);
		self::assertSame(['no-store'], $response['headers']['Cache-Control']);

		$client = $response['json'];
		self::assertMatchesRegularExpression('/^mcp-[0-9a-f]{24}$/', $client['client_id']);
		self::assertEqualsWithDelta(time(), $client['client_id_issued_at'], 30);
		// Every bundle, although it asked for one: it could not step up otherwise
		self::assertSame(implode(' ', self::ALL_SCOPES), $client['scope']);
		self::assertSame(['Claude Code (victual)', self::REQUEST['redirect_uris'], 'none'], [$client['client_name'], $client['redirect_uris'], $client['token_endpoint_auth_method']]);

		[$token, $creation] = self::requests();
		self::assertSame([self::TOKEN, ['grant_type' => 'client_credentials', 'client_id' => 'victual-registration-adapter',
			'client_assertion_type' => 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer', 'client_assertion' => 'the-assertion']], [$token['path'], $token['fields']]);
		self::assertSame(['POST', self::CLIENTS, 'Bearer adapter-token', KeycloakClients::Representation($client['client_id'], self::REQUEST['redirect_uris'], 'slot-01')],
			[$creation['method'], $creation['path'], $creation['authorization'], $creation['body']]);

		$row = self::$db->query('SELECT client_id, slot, name, registration_token, array_to_json(scopes) AS scopes FROM oauth_clients')->fetch(PDO::FETCH_ASSOC);
		self::assertSame([$client['client_id'], 'slot-01', self::ALL_SCOPES], [$row['client_id'], $row['slot'], json_decode($row['scopes'], true)]);
		self::assertStringNotContainsString('registration-token', $row['registration_token'] . $response['body']);
		self::assertSame('registration-token', RegistrationTokenCipher::Decrypt($row['registration_token'], $row['client_id']));
	}

	/** A registration that says little is completed, and a name cannot hide anything. */
	/** ADR-0062 decision 5. The trigger notes whether tracing is on in each statement that writes a client. */
	public function testARegistrationTokenIsNotWrittenWhileTracing(): void
	{
		self::MigratorPdo()->exec('CREATE TABLE traced_writes (id INT GENERATED ALWAYS AS IDENTITY, operation TEXT, has_token BOOLEAN, traced BOOLEAN);
			CREATE FUNCTION note_traced_write() RETURNS trigger LANGUAGE plpgsql SECURITY DEFINER AS $$ BEGIN
				INSERT INTO ' . self::Schema() . '.traced_writes (operation, has_token, traced) VALUES (TG_OP, NEW.registration_token IS NOT NULL, public.victual_tracing());
				RETURN NULL;
			END $$;
			GRANT EXECUTE ON FUNCTION note_traced_write() TO PUBLIC;
			CREATE TRIGGER note_traced_write AFTER INSERT OR UPDATE ON oauth_clients FOR EACH ROW EXECUTE FUNCTION note_traced_write()');

		try
		{
			$response = self::register(env: ['VICTUAL_DB_TRACE' => 'all']);
			self::assertSame(201, $response['status'], $response['body'] . $response['errors']);
			self::assertSame([['INSERT', false, true], ['UPDATE', true, false]],
				self::MigratorPdo()->query('SELECT operation, has_token, traced FROM traced_writes ORDER BY id')->fetchAll(PDO::FETCH_NUM));
		}
		finally
		{
			self::MigratorPdo()->exec('DROP TRIGGER note_traced_write ON oauth_clients; DROP FUNCTION note_traced_write(); DROP TABLE traced_writes');
		}
	}

	public function testWhatAClientMayLeaveOut(): void
	{
		$bare = self::register(['client_name' => null, 'grant_types' => null, 'response_types' => null, 'token_endpoint_auth_method' => null, 'scope' => null, 'redirect_uris' => ['https://App.example.test/callback?x=1']]);
		self::assertSame(201, $bare['status'], $bare['body']);
		self::assertArrayNotHasKey('client_name', $bare['json']);

		self::assertSame('App evil', self::register(['client_name' => "  App\u{202E}\n\u{200B}evil "])['json']['client_name']);
		self::assertSame(200, mb_strlen(self::register(['client_name' => str_repeat('ä', 300)])['json']['client_name']));
	}

	public function testARefusedRequestNeverReachesKeycloak(): void
	{
		foreach ([
			'http://app.example.test/cb', 'https://*/cb', 'https://app.example.test/*', 'https://app.example.test/cb#x', 'https://user@app.example.test/cb', 'http://localhost.example.test/cb',
			'http://localhost:1@evil.example.test/', 'javascript:alert(1)', 'com.example.app:/cb', 'https://app.example.test', "https://app.example.test/cb\n", 'https://app.example.test/{x}',
			'https://app.example.test\\@evil.test/', 'https://app.example.test/' . str_repeat('a', 500), 7
		] as $uri)
		{
			self::assertRefused(self::register(['redirect_uris' => [$uri]]), 400, 'invalid_redirect_uri', json_encode($uri));
		}
		foreach ([[], 'https://app.example.test/cb', ['a' => 'https://app.example.test/cb'], array_fill(0, 6, 'https://app.example.test/cb')] as $uris)
		{
			self::assertRefused(self::register(['redirect_uris' => $uris]), 400, 'invalid_redirect_uri');
		}

		foreach ([
			['token_endpoint_auth_method' => 'client_secret_basic'], ['grant_types' => ['client_credentials']], ['grant_types' => ['refresh_token']], ['grant_types' => 'authorization_code'],
			['response_types' => ['token']], ['scope' => 'victual:read.base victual:admin'], ['scope' => 'offline_access'], ['scope' => 'victual:read.base victual-grant:slot-02'], ['scope' => ['victual:read.base']], ['client_name' => ['x']]
		] as $change)
		{
			self::assertRefused(self::register($change), 400, 'invalid_client_metadata', json_encode($change));
		}

		self::assertRefused(self::send('POST', self::REGISTER, ['Content-Type' => 'text/plain'], self::REQUEST), 400, 'invalid_client_metadata');
		self::assertRefused(self::register(['client_uri' => str_repeat('x', 20000)]), 413, 'invalid_client_metadata');

		self::assertSame([], self::calls());
		self::assertSame(0, self::Number('SELECT count(*) FROM oauth_clients'));
	}

	public function testRegistrationIsOffUntilItIsConfigured(): void
	{
		foreach (['VICTUAL_OAUTH_ASSERTION_FILE', 'VICTUAL_OAUTH_REGISTRATION_KEY'] as $setting)
		{
			$env = [$setting => '', 'VICTUAL_OAUTH_REGISTRATION_KEY' => ''];
			self::assertSame(404, self::register(env: $env)['status'], $setting);
		}
		self::assertSame(404, self::register(env: array_fill_keys(array_keys(self::configuration()), ''))['status']);
		self::assertSame([], self::calls());
	}

	/** The recipe is written down twice, because the application's image does not hold deploy/. */
	public function testTheRecipeIsTheDeploymentsOwn(): void
	{
		$recipe = json_decode(file_get_contents(VICTUAL_ROOT_PATH . '/deploy/keycloak/adapter-recipe.json'), true);
		$version = $recipe['versions'][$recipe['version']] + $recipe;
		self::assertSame(KeycloakClients::RECIPE_VERSION, $recipe['version']);

		self::assertSame([KeycloakClients::SLOTS, KeycloakClients::SLOT_QUARANTINE_SECONDS, KeycloakClients::DEFAULT_SCOPES, KeycloakClients::OPTIONAL_SCOPES],
			[$version['slots'], $version['slotQuarantineSeconds'], $version['defaultScopes'], $version['optionalScopes']]);
	}

	// ------------------------------------------------------------------ slots and limits

	public function testConcurrentRegistrationsNeverShareASlot(): void
	{
		$processes = [];
		for ($i = 0; $i < 6; $i++)
		{
			$processes[] = self::start('POST', self::REGISTER, body: self::REQUEST);
		}
		foreach ($processes as $process)
		{
			$response = self::finish($process);
			self::assertSame(201, $response['status'], $response['body'] . $response['errors']);
		}

		self::assertSame(6, self::Number('SELECT count(DISTINCT slot) FROM oauth_clients WHERE freed_at IS NULL'));
		$slots = array_filter(array_map(fn (array $request) => $request['body']['attributes']['victual.grant-slot'] ?? null, self::requests()));
		self::assertCount(6, array_unique($slots));
	}

	public function testTheHourlyLimitHoldsUnderConcurrency(): void
	{
		for ($i = 1; $i <= ClientRegistrations::MAX_PER_HOUR - 2; $i++)
		{
			self::registered("recent-$i", sprintf('slot-%02d', $i), "now() - interval '50 minutes'");
		}
		$processes = array_map(fn () => self::start('POST', self::REGISTER, body: self::REQUEST), range(1, 5));
		$statuses = array_map(fn ($process) => self::finish($process)['status'], $processes);
		sort($statuses);
		self::assertSame([201, 201, 429, 429, 429], $statuses);

		$refused = self::register();
		self::assertRefused($refused, 429, 'temporarily_unavailable');
		self::assertEqualsWithDelta(600, (int)$refused['headers']['Retry-After'][0], 60);

		// The hour passes for the oldest
		self::$db->exec("UPDATE oauth_clients SET created_at = now() - interval '61 minutes', first_used_at = now() WHERE client_id = 'recent-1'");
		self::granted(self::Number("SELECT id FROM oauth_clients WHERE client_id = 'recent-1'"), self::USER);
		self::assertSame(201, self::register()['status']);
	}

	public function testThe33rdClientIsRefused(): void
	{
		foreach (KeycloakClients::Slots() as $i => $slot)
		{
			$id = self::registered('used-' . $i, $slot);
			$grants[] = self::granted($id, self::USER);
		}
		self::assertCount(32, self::live());
		self::assertRefused(self::register(), 503, 'temporarily_unavailable');
		self::assertSame([], self::calls());

		// Its slot is not given away while a token that names it may still be valid
		self::$db->exec("UPDATE oauth_clients SET freed_at = now() - interval '355 seconds', registration_token = NULL WHERE client_id = 'used-6'");
		self::assertRefused(self::register(), 503, 'temporarily_unavailable');
		self::$db->exec("UPDATE oauth_clients SET freed_at = now() - interval '361 seconds' WHERE client_id = 'used-6'");
		$response = self::register();
		self::assertSame(201, $response['status'], $response['body']);
		self::assertSame('slot-07', self::$db->query("SELECT slot FROM oauth_clients WHERE client_id = '{$response['json']['client_id']}'")->fetchColumn());
	}

	// ------------------------------------------------------------------ removal

	public function testAnUnusedClientExpires(): void
	{
		self::registered('unused', 'slot-01', "now() - interval '61 minutes'");
		self::registered('young', 'slot-02', "now() - interval '59 minutes'");
		self::granted(self::registered('used', 'slot-03'), self::USER);
		$left = self::granted(self::registered('left', 'slot-04'), self::USER);
		self::$db->exec("UPDATE oauth_grants SET revoked_at = now() WHERE id = $left");
		self::registered('old', 'slot-06');
		self::$db->exec("UPDATE oauth_clients SET freed_at = now() - interval '2 days', registration_token = NULL WHERE client_id = 'old'");

		$new = self::register()['json']['client_id'];
		self::assertSame([$new, 'used', 'young'], self::live());
		self::assertSame(0, self::Number("SELECT count(*) FROM oauth_clients WHERE client_id = 'old'"));
		self::assertSame(0, self::Number('SELECT count(registration_token) FROM oauth_clients WHERE freed_at IS NOT NULL'));

		$deleted = array_values(array_filter(self::requests(), fn (array $request) => $request['method'] === 'DELETE'));
		self::assertEqualsCanonicalizing([self::CLIENTS . '/unused', self::CLIENTS . '/left'], array_column($deleted, 'path'));
		self::assertSame(['Bearer registration-token'], array_values(array_unique(array_column($deleted, 'authorization'))));
	}

	/** A client that may still exist keeps its slot. */
	public function testAClientThatCannotBeDeletedKeepsItsSlot(): void
	{
		$sweep = function (array $answers): array
		{
			self::$db->exec('DELETE FROM oauth_clients');
			self::registered('stuck', 'slot-01');
			self::keycloak($answers);
			$response = self::register();

			return [$response['status'], in_array('stuck', self::live(), true), self::calls()];
		};
		$delete = 'DELETE ' . self::CLIENTS . '/*';
		$gone = 'DELETE ' . self::CLIENTS . '/stuck';

		self::assertSame([201, true], array_slice($sweep([$delete => ['status' => 500, 'body' => null]]), 0, 2));

		// 401 says "gone" and "wrong token" alike, and an id in use says which
		[$status, $kept, $calls] = $sweep([$delete => ['status' => 401, 'body' => null], 'POST ' . self::CLIENTS => ['status' => 400, 'body' => ['error_description' => 'Client Identifier in use']]]);
		self::assertSame([502, true], [$status, $kept]);
		self::assertSame([$gone, 'POST ' . self::TOKEN, 'POST ' . self::CLIENTS], array_slice($calls, 0, 3));

		// With a token from another key the client is known to be gone only once its id is free
		self::$db->exec('DELETE FROM oauth_clients');
		self::registered('stuck', 'slot-01');
		self::$db->exec("UPDATE oauth_clients SET registration_token = 'v1:AAAA'");
		self::keycloak();
		self::assertSame(201, self::register()['status']);
		self::assertNotContains('stuck', self::live());
		self::assertSame(['POST ' . self::TOKEN, 'POST ' . self::CLIENTS, $gone], array_slice(self::calls(), 0, 3));
		self::assertSame('stuck', self::requests()[1]['body']['clientId']);
	}

	/** Two registrations at once ask Keycloak for one removal, and the second does not wait for it. */
	public function testAClientIsRemovedOnce(): void
	{
		self::registered('unused', 'slot-01');
		self::keycloak(['DELETE ' . self::CLIENTS . '/*' => ['status' => 204, 'body' => '', 'delay_ms' => 2500]]);

		$processes = array_map(fn () => self::start('POST', self::REGISTER, body: self::REQUEST), range(1, 3));
		foreach ($processes as $process)
		{
			self::assertSame(201, self::finish($process)['status']);
		}

		self::assertSame(['DELETE ' . self::CLIENTS . '/unused'], array_values(array_filter(self::calls(), fn (string $call) => str_starts_with($call, 'DELETE'))));
		self::assertNotContains('unused', self::live());
	}

	/** Model the row lock and release in ClientRegistrations::Remove() while the first request arrives. */
	public function testFirstUseWaitsForClientRemovalAndRefusesTheFreedSlot(): void
	{
		$id = self::registered('review-client', 'slot-01');
		$pid = self::Number('SELECT pg_backend_pid()');
		self::$db->beginTransaction();
		self::$db->exec("SELECT id FROM oauth_clients WHERE id = $id FOR UPDATE");
		$first = self::start('GET', '/api/user', ['Authorization' => 'Bearer ' . self::token()]);
		$wait = self::$db->prepare('SELECT max(pid) FROM pg_locks WHERE NOT granted AND ? = ANY(pg_blocking_pids(pid))');
		for ($i = 0; $i < 500; $i++)
		{
			$wait->execute([$pid]);
			if ((int)$wait->fetchColumn() > 0)
			{
				break;
			}
			usleep(20000);
		}
		self::assertLessThan(500, $i);
		self::$db->exec("UPDATE oauth_clients SET freed_at = clock_timestamp(), registration_token = NULL WHERE id = $id");
		self::$db->commit();

		$response = self::finish($first);
		$grants = self::Number("SELECT count(*) FROM oauth_grants WHERE oauth_client_id = $id");
		self::assertSame([401, 0], [$response['status'], $grants], 'first use after concurrent expiry committed');
	}

	/** The registration may have succeeded even though Victual received no usable token. */
	public function testAnUncertainRegistrationReservesTheSlotUntilKeycloakConfirmsRemoval(): void
	{
		foreach ([
			['status' => 201, 'body' => ['clientId' => 'x']],
			['status' => 502, 'body' => null]
		] as $answer)
		{
			self::$db->exec('DELETE FROM oauth_clients');
			self::keycloak(['POST ' . self::CLIENTS => $answer]);
			self::assertRefused(self::register(), 502, 'server_error');
			self::assertCount(1, self::live());
			[$pending] = self::live();
			self::assertInvalid(self::token(), 'not registered');
			self::assertSame(0, self::Number('SELECT count(*) FROM oauth_grants'));

			// Even after expiry, an id still in use prevents release.
			self::$db->exec("UPDATE oauth_clients SET created_at = now() - interval '2 hours'");
			self::keycloak(['POST ' . self::CLIENTS => ['status' => 400, 'body' => ['error_description' => 'Client Identifier in use']]]);
			self::assertRefused(self::register(), 502, 'server_error');
			self::assertSame([$pending], self::live());
			self::assertSame($pending, self::requests()[1]['body']['clientId']);

			// Once the operator removes the orphan the probe can create and delete it.
			self::keycloak();
			self::assertSame(201, self::register()['status']);
			self::assertContains('DELETE ' . self::CLIENTS . '/' . $pending, self::calls());
			// The failed retry also quarantined slot-02.
			self::assertSame(['slot-03'], self::$db->query('SELECT slot FROM oauth_clients WHERE freed_at IS NULL')->fetchAll(PDO::FETCH_COLUMN));
		}
	}

	public function testFailureToStoreTheRegistrationTokenLeavesTheSlotReserved(): void
	{
		self::MigratorPdo()->exec('ALTER TABLE oauth_clients ADD CONSTRAINT refuse_token CHECK (registration_token IS NULL)');
		try
		{
			self::assertRefused(self::register(), 502, 'server_error');
			self::assertSame(['POST ' . self::TOKEN, 'POST ' . self::CLIENTS], self::calls());
			self::assertSame([self::requests()[1]['body']['clientId']], self::live());
			self::assertInvalid(self::token(), 'not registered');
		}
		finally
		{
			self::MigratorPdo()->exec('ALTER TABLE oauth_clients DROP CONSTRAINT refuse_token');
		}
	}

	public function testADefinitiveRefusalReleasesItsSlotIntoQuarantine(): void
	{
		foreach ([
			'refused' => ['POST ' . self::CLIENTS => ['status' => 403, 'body' => null]],
			'the credential is refused' => ['POST ' . self::TOKEN => ['status' => 401, 'body' => null]],
		] as $case => $answers)
		{
			self::$db->exec('DELETE FROM oauth_clients');
			self::keycloak($answers);
			$response = self::register();
			self::assertRefused($response, 502, 'server_error', $case);
			self::assertStringNotContainsString('the-assertion', $response['errors'] . $response['body']);
			self::assertStringNotContainsString('adapter-token', $response['errors']);
			self::assertSame([], self::live(), $case);

			self::keycloak();
			self::register();
			self::assertSame(['slot-02'], self::$db->query('SELECT slot FROM oauth_clients WHERE freed_at IS NULL')->fetchAll(PDO::FETCH_COLUMN), $case);
		}

		unlink(self::$directory . '/assertion');
		self::keycloak();
		$response = self::register();
		file_put_contents(self::$directory . '/assertion', "the-assertion\n");
		self::assertRefused($response, 502, 'server_error');
		self::assertSame([], self::calls());
	}

	public function testATokenIsBoundToItsClientAndKey(): void
	{
		$stored = RegistrationTokenCipher::Encrypt('secret', 'a');
		self::assertNotSame($stored, RegistrationTokenCipher::Encrypt('secret', 'a'));
		self::assertSame('secret', RegistrationTokenCipher::Decrypt($stored, 'a'));
		foreach ([[$stored, 'b'], [substr($stored, 0, -6) . 'AAAAAA', 'a'], ['secret', 'a'], ['', 'a'], ['v1:%', 'a']] as [$value, $client])
		{
			self::assertNull(RegistrationTokenCipher::Decrypt($value, $client));
		}
	}

	// ------------------------------------------------------------------ connected apps

	private static function apps(string $cookie = 'oauth-session'): array
	{
		return self::send('GET', self::APPS, cookie: $cookie)['json'];
	}

	public function testAUserSeesAndDisconnectsTheirApps(): void
	{
		self::$db->prepare("INSERT INTO sessions (session_key, user_id, expires) VALUES (?, 9601, now() + interval '1 day')")->execute([SessionService::HashKey('other-session')]);
		self::registered('shared', 'slot-01', 'now()');
		self::$db->exec("UPDATE oauth_clients SET name = '<b>Claude</b>'");
		self::link('subject-2', 9601);

		$first = self::token();
		self::assertSame(200, self::withToken($first)['status']);
		self::assertSame(['victual:read.base'], self::apps()[0]['used_scopes']);
		self::assertSame(200, self::withToken(self::token(['victual:read.base', 'victual:shopping']))['status']);
		self::assertSame(200, self::withToken(self::token(claims: ['sub' => 'subject-2']), path: '/api/user')['status']);

		[$app] = self::apps();
		self::assertSame(['shared', '<b>Claude</b>', ['http://localhost/cb']], [$app['client_id'], $app['name'], $app['redirect_uris']]);
		self::assertSame(['victual:read.base', 'victual:shopping'], $app['used_scopes']);

		$page = self::send('GET', '/connectedapps', cookie: 'oauth-session');
		self::assertSame(200, $page['status'], $page['errors']);
		self::assertStringContainsString('&lt;b&gt;Claude&lt;/b&gt;', $page['body']);
		self::assertStringNotContainsString('<b>Claude</b>', $page['body']);
		self::assertStringContainsString('data-grant-id="' . $app['id'] . '"', $page['body']);
		self::assertStringContainsString('View household data, Change shopping lists', $page['body']);

		// Another user's grant is not there to be revoked
		self::assertSame(404, self::send('POST', self::APPS . "/{$app['id']}/revoke", cookie: 'other-session')['status']);
		self::assertSame(200, self::withToken($first)['status']);

		// The client stays while the other user has it, and this user's token is refused at once
		$revoked = self::send('POST', self::APPS . "/{$app['id']}/revoke", cookie: 'oauth-session');
		self::assertSame(204, $revoked['status'], $revoked['body'] . $revoked['errors']);
		self::assertInvalid($first, 'was revoked');
		self::assertSame([], self::apps());
		self::assertSame([], self::calls());
		self::assertSame(404, self::send('POST', self::APPS . "/{$app['id']}/revoke", cookie: 'oauth-session')['status']);
		self::assertStringContainsString('No app is connected.', self::send('GET', '/connectedapps', cookie: 'oauth-session')['body']);

		// With the last grant the client goes too
		[$other] = self::apps('other-session');
		self::assertSame(204, self::send('POST', self::APPS . "/{$other['id']}/revoke", cookie: 'other-session')['status']);
		self::assertSame(['DELETE ' . self::CLIENTS . '/shared'], self::calls());
		self::assertSame([], self::live());
		self::$db->prepare('DELETE FROM sessions WHERE session_key = ?')->execute([SessionService::HashKey('other-session')]);
	}

	/** Keycloak is not needed to cut an app off. */
	public function testDisconnectingWorksWhileKeycloakDoesNot(): void
	{
		$grant = self::granted(self::registered('app', 'slot-01'), self::USER);
		self::keycloak(['DELETE ' . self::CLIENTS . '/*' => ['status' => 500, 'body' => null]]);
		self::assertSame(204, self::send('POST', self::APPS . "/$grant/revoke", cookie: 'oauth-session')['status']);
		self::assertInvalid(self::token(), 'was revoked');
		self::assertSame(['app'], self::live());

		self::keycloak();
		self::assertSame(201, self::register()['status']);
		self::assertNotContains('app', self::live());
	}

	public function testATokenReachesNoConnectedApp(): void
	{
		$grant = self::granted(self::registered('app', 'slot-01'), self::USER);
		self::assertSame(403, self::withToken(self::token(self::ALL_SCOPES), path: self::APPS)['status']);
		self::assertSame(403, self::withToken(self::token(self::ALL_SCOPES), 'POST', self::APPS . "/$grant/revoke")['status']);
		self::assertSame(401, self::send('GET', self::APPS)['status']);

		$classic = array_fill_keys(array_keys(self::configuration()), '');
		foreach ([['GET', self::APPS], ['POST', self::APPS . "/$grant/revoke"], ['GET', '/connectedapps']] as [$method, $path])
		{
			self::assertSame(404, self::send($method, $path, cookie: 'oauth-session', env: $classic)['status'], $path);
		}
		self::assertStringNotContainsString('/connectedapps', self::send('GET', '/user/' . self::USER, cookie: 'oauth-session', env: $classic)['body']);
	}
}
