<?php

namespace Victual\Tests\Pgsql;

use Firebase\JWT\JWT;
use PDO;
use Victual\Services\ApiKeyService;
use Victual\Services\SessionService;
use Victual\Tests\Support\Subprocess;

/**
 * The stand-in issuer (oauth-issuer-helper.php), a user, a client and tokens, for the tests that
 * run requests through the whole middleware stack in production mode. Each request is its own
 * process, and so is every configuration.
 */
trait OAuthFixtures
{
	private const PASSWORD = 'correct horse battery';
	private const REDIRECT_URI = 'https://victual.example.test/oauth/callback';
	private const AUTHORIZATION_ENDPOINT = 'https://id.example.test/realms/victual/protocol/openid-connect/auth';
	private const TOKEN_PATH = '/realms/victual/token';
	private const ISSUER = 'https://id.example.test/realms/victual';
	private const AUDIENCE = 'https://victual.example.test/api';
	private const RESOURCE_METADATA = 'https://victual.example.test/.well-known/oauth-protected-resource/api';
	private const DISCOVERY_PATH = '/realms/victual/.well-known/openid-configuration';
	private const JWKS_PATH = '/realms/victual/certs';
	private const USER = 9600;
	private const ALL_SCOPES = ['victual:read.base', 'victual:read.medications', 'victual:read.all', 'victual:shopping', 'victual:stock', 'victual:catalog'];

	private static PDO $db;
	/** @var resource|null */
	private static $issuerProcess = null;
	private static string $issuerUrl;
	private static string $directory;
	private static string $apiKey;
	/** The audit cannot be emptied between tests, so this is what it held before the current one. */
	private static int $auditRows;

	/** @var array<string, array{private: string, jwk: array<string, string>}> */
	private static array $keys = [];

	public static function setUpBeforeClass(): void
	{
		self::$directory = sys_get_temp_dir() . '/victual-oauth-' . bin2hex(random_bytes(6));
		mkdir(self::$directory);
		file_put_contents(self::$directory . '/assertion', "the-assertion\n");
		self::startIssuer();

		// Before Boot() reads the configuration, so that the services can also be called here
		foreach (self::configuration() as $name => $value)
		{
			putenv($name . '=' . $value);
		}

		parent::setUpBeforeClass();
		self::assertSame(self::ISSUER, VICTUAL_OAUTH_ISSUER, 'this class needs a process of its own');

		self::$db = self::Pdo();
		self::$keys = ['rsa' => self::rsaKey('rsa'), 'other' => self::rsaKey('other'), 'ec' => self::ecKey('ec')];

		self::$db->exec("INSERT INTO users (id, username, password) VALUES (" . self::USER . ", 'token-user', 'fixture'), (9601, 'token-other', 'fixture')");
		self::$apiKey = bin2hex(random_bytes(25));
		self::$db->prepare("INSERT INTO api_keys (api_key, key_hint, user_id, expires, key_type) VALUES (?, 'hint', ?, now() + interval '1 day', 'default')")
			->execute([ApiKeyService::HashKey(self::$apiKey), self::USER]);
		self::$db->prepare("INSERT INTO sessions (session_key, user_id, expires) VALUES (?, ?, now() + interval '1 day')")
			->execute([SessionService::HashKey('oauth-session'), self::USER]);
	}

	public static function tearDownAfterClass(): void
	{
		if (self::$issuerProcess !== null)
		{
			proc_terminate(self::$issuerProcess);
			proc_close(self::$issuerProcess);
			self::$issuerProcess = null;
		}

		array_map(unlink(...), glob(self::$directory . '/*'));
		rmdir(self::$directory);
		parent::tearDownAfterClass();
	}

	protected function setUp(): void
	{
		self::$db->exec('DELETE FROM oauth_grants');
		self::$db->exec('DELETE FROM oauth_clients');
		self::$db->exec('DELETE FROM user_identities');
		self::$db->exec('DELETE FROM oauth_signing_keys');
		self::$db->exec('DELETE FROM user_permissions WHERE user_id IN (' . self::USER . ', 9601)');
		self::$db->exec('UPDATE users SET disabled_at = NULL, must_change_password = 0 WHERE id = ' . self::USER);

		self::grant('STOCK', 'SHOPPINGLIST', 'MASTER_DATA_EDIT', 'RECIPES_VIEW', 'CALENDAR_VIEW', 'USERS_READ');
		self::link('subject-1', self::USER);
		self::client('slot-01', self::ALL_SCOPES);
		self::issue(['rsa', 'ec']);
		self::$auditRows = self::Number('SELECT count(*) FROM victual_auth.auth_audit');
	}

	// ------------------------------------------------------------------ fixtures

	/** @return array<string, string> */
	private static function configuration(): array
	{
		return [
			'VICTUAL_OAUTH_ISSUER' => self::ISSUER,
			'VICTUAL_OAUTH_API_AUDIENCE' => self::AUDIENCE,
			'VICTUAL_OAUTH_DISCOVERY_URL' => self::$issuerUrl . self::DISCOVERY_PATH,
			'VICTUAL_OAUTH_CLIENT_SECRET' => 'the-secret',
			'VICTUAL_OAUTH_ASSERTION_FILE' => self::$directory . '/assertion',
			'VICTUAL_OAUTH_REGISTRATION_KEY' => 'a-registration-key-of-32-characters'
		];
	}

	private static function startIssuer(): void
	{
		file_put_contents(self::$directory . '/state.json', '{}');
		file_put_contents(self::$directory . '/log', '');

		$socket = stream_socket_server('tcp://127.0.0.1:0');
		$address = stream_socket_get_name($socket, false);
		fclose($socket);

		self::$issuerProcess = proc_open([PHP_BINARY, '-S', $address, __DIR__ . '/oauth-issuer-helper.php'],
			[['file', '/dev/null', 'r'], ['file', self::$directory . '/server.log', 'a'], ['file', self::$directory . '/server.log', 'a']], $pipes, null, [
				'OAUTH_TEST_STATE' => self::$directory . '/state.json',
				'OAUTH_TEST_LOG' => self::$directory . '/log',
				'PHP_CLI_SERVER_WORKERS' => '4',
				'PATH' => getenv('PATH')
			]);

		for ($i = 0; $i < 100; $i++)
		{
			$connection = @stream_socket_client('tcp://' . $address, timeout: 1);
			if ($connection !== false)
			{
				fclose($connection);
				self::$issuerUrl = 'http://' . $address;

				return;
			}
			usleep(50000);
		}

		self::fail('the stand-in issuer did not start: ' . file_get_contents(self::$directory . '/server.log'));
	}

	/** Makes the issuer publish the named keys, with parts of its answers replaced. */
	private static function issue(array $keyNames, array $discovery = [], array $jwks = [], array $discoveryAnswer = []): void
	{
		$keys = array_map(fn (string $name) => self::$keys[$name]['jwk'], $keyNames);
		self::serve([
			self::DISCOVERY_PATH => ['body' => $discovery + ['issuer' => self::ISSUER, 'jwks_uri' => self::$issuerUrl . self::JWKS_PATH]] + $discoveryAnswer,
			self::JWKS_PATH => $jwks + ['body' => ['keys' => $keys]]
		]);
	}

	/** Makes the issuer offer the code flow, and answer a code with the given body. */
	private static function provide(?array $token = null, array $discovery = []): void
	{
		self::serve([
			self::DISCOVERY_PATH => ['body' => $discovery + ['issuer' => self::ISSUER, 'jwks_uri' => self::$issuerUrl . self::JWKS_PATH,
				'authorization_endpoint' => self::AUTHORIZATION_ENDPOINT, 'token_endpoint' => self::$issuerUrl . self::TOKEN_PATH]],
			self::JWKS_PATH => ['body' => ['keys' => [self::$keys['rsa']['jwk']]]],
			self::TOKEN_PATH => $token ?? ['status' => 400, 'body' => ['error' => 'invalid_grant']]
		]);
	}

	private static function idToken(array $request, array $claims = [], string $key = 'rsa'): string
	{
		return self::token(claims: $claims + ['aud' => 'victual', 'azp' => 'victual', 'typ' => 'ID', 'nonce' => $request['nonce'], 'sub' => 'person-1',
			'scope' => null, 'victual_client' => null], key: $key);
	}

	private static function serve(array $state): void
	{
		// Renamed into place, so that a request never reads half of it
		file_put_contents(self::$directory . '/state.new', json_encode($state));
		rename(self::$directory . '/state.new', self::$directory . '/state.json');
		file_put_contents(self::$directory . '/log', '');
	}

	private static function keyFetches(): int
	{
		return substr_count(file_get_contents(self::$directory . '/log'), self::DISCOVERY_PATH . "\n");
	}

	private static function rsaKey(string $id): array
	{
		$key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
		openssl_pkey_export($key, $private);
		$details = openssl_pkey_get_details($key);

		return ['private' => $private, 'pem' => $details['key'], 'jwk' => ['kid' => $id, 'kty' => 'RSA', 'alg' => 'RS256', 'use' => 'sig',
			'n' => JWT::urlsafeB64Encode($details['rsa']['n']), 'e' => JWT::urlsafeB64Encode($details['rsa']['e'])]];
	}

	private static function ecKey(string $id): array
	{
		$key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
		openssl_pkey_export($key, $private);
		$details = openssl_pkey_get_details($key);

		return ['private' => $private, 'jwk' => ['kid' => $id, 'kty' => 'EC', 'crv' => 'P-256',
			'x' => JWT::urlsafeB64Encode(str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT)), 'y' => JWT::urlsafeB64Encode(str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT))]];
	}

	/** A token as Keycloak's exchange issues one. A null claim is left out. */
	private static function token(array $scopes = ['victual:read.base'], array $claims = [], string $key = 'rsa', array $header = []): string
	{
		$claims = array_filter($claims + [
			'iss' => self::ISSUER, 'aud' => self::AUDIENCE, 'sub' => 'subject-1', 'typ' => 'Bearer', 'azp' => 'victual-mcp',
			'victual_client' => 'slot-01', 'scope' => implode(' ', ['profile', ...$scopes, 'victual-grant:slot-01']),
			'iat' => time(), 'exp' => time() + 300, 'jti' => bin2hex(random_bytes(8))
		], fn ($value) => $value !== null);

		return JWT::encode($claims, self::$keys[$key]['private'], $key === 'ec' ? 'ES256' : 'RS256', $key, $header);
	}

	/** A token whose header and signature are made here, for what the library refuses to encode. */
	private static function forged(array $header, callable $sign): string
	{
		[, $payload] = explode('.', self::token());
		$input = JWT::urlsafeB64Encode(json_encode($header)) . '.' . $payload;

		return $input . '.' . JWT::urlsafeB64Encode($sign($input));
	}

	private static function link(string $subject, int $userId, string $issuer = self::ISSUER): void
	{
		self::$db->prepare('INSERT INTO user_identities (issuer, subject, user_id) VALUES (?, ?, ?)')->execute([$issuer, $subject, $userId]);
	}

	private static function client(string $slot, array $scopes): void
	{
		self::$db->prepare("INSERT INTO oauth_clients (client_id, slot, name, redirect_uris, scopes, registration_token) VALUES (?, ?, 'Test', ARRAY['http://127.0.0.1/cb'], ?, 'registered')")
			->execute(['client-' . bin2hex(random_bytes(4)), $slot, '{' . implode(',', array_map(fn ($s) => '"' . $s . '"', $scopes)) . '}']);
	}

	private static function grant(string ...$permissions): void
	{
		$statement = self::$db->prepare('INSERT INTO user_permissions (user_id, permission_id) SELECT ?, id FROM permission_hierarchy WHERE name = ?');
		foreach ($permissions as $permission)
		{
			$statement->execute([self::USER, $permission]);
		}
	}

	/** @param string|array<string, string>|null $cookie The session key, or the cookies by name */
	private static function start(string $method, string $path, array $headers = [], ?array $body = null, string|array|null $cookie = null, array $env = [], array $server = []): Subprocess
	{
		$spec = array_filter(['method' => $method, 'path' => $path, 'headers' => $headers, 'body' => $body, is_array($cookie) ? 'cookies' : 'cookie' => $cookie, 'server' => $server], fn ($v) => $v !== null);
		$inherited = array_filter(array_merge($_SERVER, $_ENV), 'is_scalar');

		return Subprocess::start([PHP_BINARY, __DIR__ . '/request-subprocess-helper.php', base64_encode(json_encode($spec))], array_filter($env + self::configuration() + [
			'RBAC_TEST_SCHEMA' => self::Schema(),
			'PHPUNIT_DB_NAME' => getenv('PHPUNIT_DB_NAME'),
			'VICTUAL_DATAPATH' => getenv('VICTUAL_DATAPATH'),
			'PGHOST' => getenv('PGHOST'),
			'PGPORT' => getenv('PGPORT'),
			'PGUSER' => getenv('PGUSER'),
			'PGPASSWORD' => getenv('PGPASSWORD'),
			'VICTUAL_ROOT' => VICTUAL_ROOT_PATH,
		] + $inherited, fn ($value) => $value !== null));
	}

	/** @return array{status: int, body: string, json: mixed, challenge: string, headers: array<string, string[]>} */
	private static function finish(Subprocess $process): array
	{
		$finished = Subprocess::Completed($process->finish(60));
		$result = json_decode($finished['stdout'], true);
		self::assertIsArray($result, 'the request helper printed no JSON: ' . $finished['stdout'] . $finished['stderr']);

		return $result + ['json' => json_decode($result['body'], true), 'challenge' => $result['headers']['WWW-Authenticate'][0] ?? '', 'errors' => $finished['stderr']];
	}

	private static function send(string $method, string $path, array $headers = [], ?array $body = null, string|array|null $cookie = null, array $env = []): array
	{
		return self::finish(self::start($method, $path, $headers, $body, $cookie, $env));
	}

	private static function withToken(string $token, string $method = 'GET', string $path = '/api/stock', ?array $body = null): array
	{
		return self::send($method, $path, ['Authorization' => 'Bearer ' . $token], $body);
	}

	private static function assertInvalid(string $token, string $reason, string $message = ''): void
	{
		$response = self::withToken($token);
		self::assertSame(401, $response['status'], $message . $response['body']);
		self::assertStringContainsString('error="invalid_token"', $response['challenge'], $message);
		self::assertStringContainsString($reason, $response['json']['error_message'], $message);
	}

	/** @return int The backend that waits for $pid */
	private static function waitForBlockedBy(int $pid): int
	{
		$waiting = self::$db->prepare('SELECT max(pid) FROM pg_locks WHERE NOT granted AND ? = ANY(pg_blocking_pids(pid))');
		for ($i = 0; $i < 500; $i++)
		{
			$waiting->execute([$pid]);
			$blocked = (int)$waiting->fetchColumn();
			if ($blocked > 0)
			{
				return $blocked;
			}
			usleep(20000);
		}
		self::fail('the request did not wait for the open transaction');
	}

	private static function Number(string $sql): int
	{
		return (int)self::$db->query($sql)->fetchColumn();
	}
}
