<?php

namespace Victual\Tests\Pgsql;

use Firebase\JWT\JWT;
use PDO;
use Victual\Controllers\Users\User;
use Victual\Services\ApiKeyService;
use Victual\Services\Database\PostgresDialect;
use Victual\Services\Database\PrincipalNotEstablishedError;
use Victual\Services\Database\PrincipalReference;
use Victual\Services\OAuth\OAuthScopes;
use Victual\Services\OAuth\SigningKeyFetcher;
use Victual\Services\SessionService;
use Victual\Tests\Support\PgsqlSchemaTestCase;
use Victual\Tests\Support\RouteInventory;
use Victual\Tests\Support\Subprocess;

/**
 * OAuth access tokens on /api and the links they are resolved through (plan 47 pieces 2 and 3,
 * ADR-0055 decisions 3, 5 and 6, ADR-0067 decisions 2 and 9), through the whole middleware stack in production mode against a stand-in issuer
 * (oauth-issuer-helper.php). The real Keycloak is gate A's harness.
 *
 * Every request is its own process, as in McpAuthTest, and so is every configuration.
 */
class OAuthTest extends PgsqlSchemaTestCase
{
	use OAuthFixtures;

	public function testObjectRouteInventoryWithoutAnEntityNeverLooksUpANullKey(): void
	{
		// RouteInventory visits the pattern before the request supplies an entity.
		set_error_handler(static function (int $severity, string $message): never
		{
			throw new \ErrorException($message, 0, $severity);
		}, E_DEPRECATED);
		try
		{
			$pattern = '/api/objects/{entity}';
			self::assertNull(OAuthScopes::Requirements('POST', $pattern, null));
			self::assertSame([[OAuthScopes::READ_BASE], []], OAuthScopes::Requirements('GET', $pattern, null));
		}
		finally
		{
			restore_error_handler();
		}
	}

	// ------------------------------------------------------------------ the credential

	/** An RS256 and an ES256 token are accepted, and the first use creates the grant with the client's scopes as its ceiling. */
	public function testAnAcceptedTokenActsAsItsUserAndCreatesItsGrant(): void
	{
		$changed = self::send('GET', '/api/system/db-changed-time', ['VICTUAL-API-KEY' => self::$apiKey])['json'];
		$response = self::withToken(self::token(), path: '/api/user');
		self::assertSame(200, $response['status'], $response['body']);
		self::assertSame(self::USER, $response['json'][0]['id']);

		$grant = self::$db->query('SELECT g.user_id, array_to_json(g.scope_ceiling) AS ceiling, c.first_used_at FROM oauth_grants g JOIN oauth_clients c ON c.id = g.oauth_client_id')->fetchAll(PDO::FETCH_ASSOC);
		self::assertCount(1, $grant);
		self::assertSame(self::USER, $grant[0]['user_id']);
		self::assertSame(self::ALL_SCOPES, json_decode($grant[0]['ceiling'], true));
		self::assertNotNull($grant[0]['first_used_at']);

		self::assertSame(200, self::withToken(self::token(key: 'ec'))['status']);
		self::assertSame(1, self::Number('SELECT count(*) FROM oauth_grants'));
		self::assertSame($changed, self::send('GET', '/api/system/db-changed-time', ['VICTUAL-API-KEY' => self::$apiKey])['json'], 'using a token changes no household data');
	}

	/** Last use is written at most once a minute. */
	public function testTheLastUseIsStampedOnceAMinute(): void
	{
		self::withToken(self::token());
		$stamp = fn () => self::$db->query('SELECT last_used_at::text FROM oauth_grants')->fetchColumn();
		$first = $stamp();
		self::withToken(self::token());
		self::assertSame($first, $stamp());

		self::$db->exec("UPDATE oauth_grants SET last_used_at = now() - interval '2 minutes'");
		self::withToken(self::token());
		self::assertSame(1, self::Number("SELECT count(*) FROM oauth_grants WHERE last_used_at > now() - interval '1 minute'"));
	}

	/** A request without a credential gets a challenge that leads to the metadata and asks for the read scope only. */
	public function testNoCredentialIsChallenged(): void
	{
		$response = self::send('GET', '/api/stock');
		self::assertSame(401, $response['status']);
		self::assertSame('Bearer resource_metadata="' . self::RESOURCE_METADATA . '", scope="victual:read.base"', $response['challenge']);
	}

	/** Behind a reverse proxy the refusal is an exception, and it carries the same challenge. */
	public function testAMissingProxyIdentityIsChallenged(): void
	{
		$proxy = ['VICTUAL_AUTH_CLASS' => 'Victual\\Middleware\\Auth\\ReverseProxyAuthMiddleware', 'VICTUAL_REVERSE_PROXY_AUTH_USE_ENV' => 'true'];

		$response = self::send('GET', '/api/stock', env: $proxy);
		self::assertSame(401, $response['status'], $response['body']);
		self::assertSame('Bearer resource_metadata="' . self::RESOURCE_METADATA . '", scope="victual:read.base"', $response['challenge']);
		self::assertSame(200, self::send('GET', '/api/stock', ['Authorization' => 'Bearer ' . self::token()], env: $proxy)['status']);

		$classic = ['VICTUAL_OAUTH_ISSUER' => null, 'VICTUAL_OAUTH_API_AUDIENCE' => null, 'VICTUAL_OAUTH_DISCOVERY_URL' => null];
		$response = self::send('GET', '/api/stock', env: $proxy + $classic);
		self::assertSame([401, ''], [$response['status'], $response['challenge']]);
	}

	/** A bad token is refused although the request also carries a valid session. */
	public function testABadTokenNeverFallsBackToTheSession(): void
	{
		self::assertSame(200, self::send('GET', '/api/stock', cookie: 'oauth-session')['status']);
		foreach (['Bearer nonsense', 'Bearer', 'bearer a.b.c', 'Bearer ' . self::token(claims: ['exp' => time() - 600])] as $header)
		{
			$response = self::send('GET', '/api/stock', ['Authorization' => $header], cookie: 'oauth-session');
			self::assertSame(401, $response['status'], $header);
			self::assertStringContainsString('error="invalid_token"', $response['challenge'], $header);
		}
	}

	/** A token and a key together are refused, on the label worker routes too. */
	public function testATokenAndAKeyTogetherAreRefused(): void
	{
		$headers = ['Authorization' => 'Bearer ' . self::token(), 'VICTUAL-API-KEY' => self::$apiKey];
		foreach ([['GET', '/api/stock'], ['POST', '/api/labels/jobs/claim']] as [$method, $path])
		{
			$response = self::send($method, $path, $headers);
			self::assertSame(400, $response['status'], $path);
			self::assertStringContainsString('error="invalid_request"', $response['challenge']);
			self::assertSame(['application/json'], $response['headers']['Content-Type']);
			self::assertSame(['error_message'], array_keys($response['json']));
		}

		self::assertSame(401, self::withToken(self::token(self::ALL_SCOPES), 'POST', '/api/labels/jobs/claim')['status'], 'a worker route refuses a delegated token');
	}

	/** Another Authorization scheme is left alone, and a token opens no rendered page. */
	public function testOnlyABearerTokenOnTheApiIsRead(): void
	{
		self::assertSame(200, self::send('GET', '/api/stock', ['Authorization' => 'Basic dXNlcjpwYXNz', 'VICTUAL-API-KEY' => self::$apiKey])['status']);
		self::assertSame(302, self::withToken(self::token(), path: '/stockoverview')['status']);
	}

	// ------------------------------------------------------------------ the token's claims

	public function testATokenWithAWrongClaimIsRefused(): void
	{
		$cases = [
			['another issuer', ['iss' => 'https://evil.example.test/realms/victual']],
			['another issuer', ['iss' => self::ISSUER . '/']],
			['another issuer', ['iss' => null]],
			['another audience', ['aud' => 'https://victual.example.test/mcp']],
			['another audience', ['aud' => null]],
			['another audience', ['aud' => self::AUDIENCE . '/']],
			['has expired', ['exp' => time() - 90]],
			['has no expiry', ['exp' => null]],
			['has no expiry', ['exp' => (string)(time() + 300)]],
			['not valid yet', ['nbf' => time() + 90]],
			['not an access token', ['typ' => 'ID']],
			['not an access token', ['typ' => null]],
			['may not call this API', ['azp' => 'some-client']],
			['may not call this API', ['azp' => null]],
			['does not name its user', ['sub' => null]],
			['does not name its user', ['victual_client' => null]],
			['does not name its user', ['victual_client' => ['slot-01']]],
			['does not name its user', ['scope' => ['victual:read.base']]],
			['not linked', ['sub' => 'subject-2']],
			['not registered', ['victual_client' => 'slot-02']]
		];

		foreach ($cases as [$reason, $claims])
		{
			self::assertInvalid(self::token(claims: $claims), $reason, json_encode($claims) . ' ');
		}

		self::assertSame(0, self::Number('SELECT count(*) FROM oauth_grants'), 'a refused token leaves no grant');
	}

	/** The clock may differ by a minute, an audience list and an RFC 9068 header are accepted. */
	public function testTheToleratedVariantsAreAccepted(): void
	{
		self::assertSame(200, self::withToken(self::token(claims: ['exp' => time() - 30]))['status']);
		self::assertSame(200, self::withToken(self::token(claims: ['nbf' => time() + 30]))['status']);
		self::assertSame(200, self::withToken(self::token(claims: ['aud' => ['account', self::AUDIENCE]]))['status']);
		self::assertSame(200, self::withToken(self::token(claims: ['typ' => null], header: ['typ' => 'at+jwt']))['status']);
	}

	/** The algorithm comes from the issuer's key and never from the token. */
	public function testAForgedSignatureIsRefused(): void
	{
		$rsa = self::$keys['rsa'];
		$signRsa = function (string $input) use ($rsa)
		{
			openssl_sign($input, $signature, $rsa['private'], OPENSSL_ALGO_SHA256);
			return $signature;
		};
		self::assertSame(200, self::withToken(self::forged(['alg' => 'RS256', 'kid' => 'rsa', 'typ' => 'JWT'], $signRsa))['status'], 'the control');

		$notAccepted = 'accepted algorithm';
		self::assertInvalid(self::forged(['alg' => 'none', 'kid' => 'rsa'], fn () => ''), $notAccepted);
		self::assertInvalid(self::forged(['kid' => 'rsa'], $signRsa), $notAccepted);
		self::assertInvalid(self::forged(['alg' => 'RS256'], $signRsa), $notAccepted);
		foreach ([$rsa['pem'], $rsa['jwk']['n']] as $secret)
		{
			self::assertInvalid(self::forged(['alg' => 'HS256', 'kid' => 'rsa'], fn (string $input) => hash_hmac('sha256', $input, $secret, true)), $notAccepted);
		}
		self::assertInvalid(self::forged(['alg' => 'RS256', 'kid' => 'rsa', 'crit' => ['b64']], $signRsa), 'unsupported extension');
		self::assertInvalid(self::forged(['alg' => 'ES256', 'kid' => 'rsa'], $signRsa), 'could not be verified');
		self::assertInvalid(self::forged(['alg' => 'RS256', 'kid' => 'ec'], $signRsa), 'could not be verified');
		self::assertInvalid(self::forged(['alg' => 'RS256', 'kid' => 'rsa', 'jwk' => self::$keys['other']['jwk']], function (string $input)
		{
			openssl_sign($input, $signature, self::$keys['other']['private'], OPENSSL_ALGO_SHA256);
			return $signature;
		}), 'could not be verified', 'a key inside the token is ignored ');
		self::assertInvalid(self::token() . 'A', '', 'a changed signature ');
		self::assertInvalid(str_repeat('a', 17000) . '.b.c', 'malformed');
	}

	// ------------------------------------------------------------------ user, client and grant

	/** Each of the four things behind a token takes effect on the next request. */
	public function testWhatIsBehindTheTokenIsReadOnEveryRequest(): void
	{
		$token = self::token();
		self::assertSame(200, self::withToken($token)['status']);

		self::$db->exec('UPDATE users SET disabled_at = now() WHERE id = ' . self::USER);
		self::assertInvalid($token, 'not linked');
		self::$db->exec('UPDATE users SET disabled_at = NULL WHERE id = ' . self::USER);

		self::$db->exec('UPDATE oauth_grants SET revoked_at = now()');
		self::assertInvalid($token, 'was revoked');
		self::$db->exec('UPDATE oauth_grants SET revoked_at = NULL');

		self::$db->exec("UPDATE user_identities SET issuer = 'https://old.example.test'");
		self::assertInvalid($token, 'not linked', 'a link to another issuer is not a link to this one ');
		self::$db->exec("UPDATE user_identities SET issuer = '" . self::ISSUER . "'");

		self::$db->exec('UPDATE oauth_clients SET freed_at = now(), registration_token = NULL');
		self::assertInvalid($token, 'not registered');

		self::client('slot-01', ['victual:read.base']);
		self::assertSame(200, self::withToken($token)['status']);
		self::assertSame(2, self::Number('SELECT count(*) FROM oauth_grants'), 'the next client in the slot has a grant of its own');
	}

	private static function createStockProduct(): void
	{
		self::$db->exec("INSERT INTO locations (id, name) VALUES (9650, 'token-shelf') ON CONFLICT DO NOTHING");
		self::$db->exec("INSERT INTO quantity_units (id, name, name_plural) VALUES (9650, 'token-piece', 'token-pieces') ON CONFLICT DO NOTHING");
		self::$db->exec("INSERT INTO products (id, name, location_id, qu_id_purchase, qu_id_stock, qu_id_consume, qu_id_price) VALUES (9650, 'token-product', 9650, 9650, 9650, 9650, 9650) ON CONFLICT DO NOTHING");
	}

	public function testBookingTransactionsUseThePresentedTokenGrantAndScopes(): void
	{
		self::createStockProduct();
		self::client('slot-02', self::ALL_SCOPES);
		$path = '/api/stock/products/9650/add';
		$booking = ['amount' => 1, 'transaction_type' => 'purchase'];
		$stock = ['victual:read.base', 'victual:stock'];
		$shopping = [...$stock, 'victual:shopping'];
		$first = self::token($shopping);
		$second = self::token(claims: ['victual_client' => 'slot-02', 'scope' => implode(' ', [...$stock, 'victual-grant:slot-02'])]);
		$migrator = self::MigratorPdo();

		// Each request runs in its own process. Inspect the principal its booking committed.
		foreach ([['slot-01', $first, $shopping], ['slot-02', $second, $stock]] as [$slot, $token, $scopes])
		{
			$migrator->exec('DELETE FROM victual_auth.principal_context');
			$response = self::send('POST', $path, ['Authorization' => 'Bearer ' . $token], $booking, env: ['VICTUAL_DB_TRACE' => 'all']);
			self::assertSame(200, $response['status'], $response['body']);
			self::assertStringContainsString('Traced a request', $response['errors']);
			self::assertStringNotContainsString($token, $response['errors']);
			self::assertStringNotContainsString('victual:stock', $response['errors']);
			$grantId = self::Number("SELECT g.id FROM oauth_grants g JOIN oauth_clients c ON c.id = g.oauth_client_id WHERE c.slot = '$slot'");
			$rows = $migrator->query('SELECT principal_type, user_id, credential_id, ceiling_kind, read_only, array_to_json(ceiling) AS leaves
				FROM victual_auth.principal_context')->fetchAll(PDO::FETCH_ASSOC);
			self::assertCount(1, $rows);
			$row = $rows[0];
			self::assertSame('user_token', $row['principal_type']);
			self::assertSame(self::USER, $row['user_id']);
			self::assertSame($grantId, $row['credential_id']);
			self::assertSame('leaves', $row['ceiling_kind']);
			self::assertFalse($row['read_only']);
			self::assertEqualsCanonicalizing(array_unique(OAuthScopes::PermissionsOf($scopes)),
				json_decode($row['leaves'], true, flags: JSON_THROW_ON_ERROR));
		}

		$migrator->exec('DELETE FROM victual_auth.principal_context');
		self::$db->exec('UPDATE oauth_grants SET revoked_at = now()');
		self::assertSame(401, self::withToken($first, 'POST', $path, $booking)['status']);
		self::assertSame(0, $migrator->query('SELECT count(*) FROM victual_auth.principal_context')->fetchColumn());

		$response = self::send('POST', $path, ['VICTUAL-API-KEY' => self::$apiKey], $booking);
		self::assertSame(200, $response['status'], $response['body']);
		self::assertSame([['user_api_key', self::USER]],
			$migrator->query('SELECT principal_type, user_id FROM victual_auth.principal_context')->fetchAll(PDO::FETCH_NUM));
	}

	public function testTokenPrologueRechecksTheGrantOnAReusedConnection(): void
	{
		self::assertSame(200, self::withToken(self::token())['status']);
		$grantId = self::Number('SELECT id FROM oauth_grants');
		$dialect = new PostgresDialect();
		$read = PrincipalReference::Token($grantId, ['victual:read.base']);
		foreach ([
			[$read, OAuthScopes::PermissionsOf(['victual:read.base'])],
			[PrincipalReference::Token($grantId, ['victual:read.base'], 'system'), []],
			[PrincipalReference::Token($grantId, []), []]
		] as [$reference, $expected])
		{
			$dialect->BeginTransaction(self::$db, $reference);
			$row = self::$db->query('SELECT read_only, array_to_json(ceiling) AS leaves FROM victual_auth.current_principal()')->fetch(PDO::FETCH_ASSOC);
			self::$db->commit();
			self::assertTrue($row['read_only']);
			self::assertEqualsCanonicalizing(array_unique($expected), json_decode($row['leaves'], true, flags: JSON_THROW_ON_ERROR));
		}

		// Reuse the reference that PHP resolved before the grant was narrowed.
		self::$db->exec("UPDATE oauth_grants SET scope_ceiling = '{victual:read.medications}'");
		$dialect->BeginTransaction(self::$db, $read);
		self::assertTrue(self::$db->query('SELECT cardinality(ceiling) = 0 FROM victual_auth.current_principal()')->fetchColumn());
		self::$db->commit();

		self::$db->exec('UPDATE oauth_grants SET revoked_at = now()');
		try
		{
			$dialect->BeginTransaction(self::$db, $read);
			self::fail('A revoked grant established a principal');
		}
		catch (PrincipalNotEstablishedError $error)
		{
			self::assertFalse(self::$db->inTransaction());
			self::assertSame('VC004', $error->getPrevious()->getCode());
		}
	}

	public function testABarcodeReadUsesTheUsersPricePermissionForBothCredentials(): void
	{
		self::createStockProduct();
		$id = self::Number("INSERT INTO product_barcodes (product_id, barcode, last_price)
			VALUES (9650, 'token-price', NULL) RETURNING id");
		$path = '/api/objects/product_barcodes/' . $id;
		$pricedPath = '/api/objects/product_barcodes/' . self::Number("INSERT INTO product_barcodes (product_id, barcode, last_price)
			VALUES (9650, 'token-priced', 3.125) RETURNING id");
		$credentials = [['Authorization' => 'Bearer ' . self::token()], ['VICTUAL-API-KEY' => self::$apiKey]];

		self::$db->exec('DELETE FROM user_permissions WHERE user_id = ' . self::USER);
		self::grant('STOCK_VIEW');
		foreach ($credentials as $headers)
		{
			$response = self::send('GET', $path, $headers);
			self::assertSame(200, $response['status'], $response['body']);
			self::assertSame($id, $response['json']['id']);
			self::assertArrayNotHasKey('last_price', $response['json']);
			$priced = self::send('GET', $pricedPath, $headers);
			self::assertSame(200, $priced['status'], $priced['body']);
			self::assertArrayNotHasKey('last_price', $priced['json']);
		}

		self::grant('STOCK_PRICES_VIEW');
		foreach ($credentials as $headers)
		{
			$response = self::send('GET', $path, $headers);
			self::assertSame(200, $response['status'], $response['body']);
			self::assertArrayHasKey('last_price', $response['json']);
			self::assertNull($response['json']['last_price']);
			$priced = self::send('GET', $pricedPath, $headers);
			self::assertSame(200, $priced['status'], $priced['body']);
			self::assertSame(3.125, $priced['json']['last_price']);
		}
	}

	public function testTwoClientsOfOneUserKeepTheirOwnCeilingsAndRevocations(): void
	{
		self::client('slot-02', self::ALL_SCOPES);
		$scopes = ['victual:read.base', 'victual:shopping'];
		$first = self::token($scopes);
		$second = self::token(claims: ['victual_client' => 'slot-02', 'scope' => implode(' ', [...$scopes, 'victual-grant:slot-02'])]);
		$capabilities = fn (string $token) => self::withToken($token, path: '/api/user/capabilities');

		$before = $capabilities($second);
		self::assertSame(200, $before['status'], $before['body']);
		self::assertFalse($before['json']['read_only']);
		self::$db->exec("UPDATE oauth_grants SET scope_ceiling = ARRAY['victual:read.base']
			WHERE oauth_client_id = (SELECT id FROM oauth_clients WHERE slot = 'slot-02')");

		$write = $capabilities($first);
		self::assertSame(200, $write['status'], $write['body']);
		self::assertFalse($write['json']['read_only']);
		self::assertContains('SHOPPING_LIST_ITEMS_CREATE', $write['json']['permissions']);

		$read = $capabilities($second);
		self::assertSame(200, $read['status'], $read['body']);
		self::assertTrue($read['json']['read_only']);
		self::assertNotContains('SHOPPING_LIST_ITEMS_CREATE', $read['json']['permissions']);
		self::assertSame($write['json']['user_permissions'], $read['json']['user_permissions']);

		self::$db->exec("UPDATE oauth_grants SET revoked_at = now()
			WHERE oauth_client_id = (SELECT id FROM oauth_clients WHERE slot = 'slot-01')");
		$revoked = $capabilities($first);
		self::assertSame(401, $revoked['status']);
		self::assertStringContainsString('error="invalid_token"', $revoked['challenge']);
		self::assertSame($read['json'], $capabilities($second)['json']);
	}

	/**
	 * What counts is what the credential may use (ADR-0062 decision 4). No scope includes ADMIN, so an
	 * administrator's token cannot have a request traced, and a key of the same user can.
	 */
	public function testAnAdministratorsTokenCannotAskForATrace(): void
	{
		self::grant('ADMIN');
		$ask = fn (array $credential) => self::send('GET', '/api/stock', $credential + ['X-Victual-Trace' => 'on'], env: ['VICTUAL_DB_TRACE' => 'request']);

		$token = $ask(['Authorization' => 'Bearer ' . self::token(self::ALL_SCOPES)]);
		self::assertSame(200, $token['status'], $token['body']);
		self::assertStringContainsString('Ignored a request to trace', $token['errors']);
		self::assertStringNotContainsString('Traced a request', $token['errors']);

		$key = $ask(['VICTUAL-API-KEY' => self::$apiKey]);
		self::assertSame($token['body'], $key['body']);
		self::assertStringContainsString('Traced a request', $key['errors']);
	}

	/** ADR-0067 decision 5: a forced password change blocks a key and not a token. */
	public function testAForcedPasswordChangeDoesNotBlockAToken(): void
	{
		self::$db->exec('UPDATE users SET must_change_password = 1 WHERE id = ' . self::USER);
		self::assertSame(403, self::send('GET', '/api/stock', ['VICTUAL-API-KEY' => self::$apiKey])['status']);
		self::assertSame(200, self::withToken(self::token())['status']);
	}

	// ------------------------------------------------------------------ scopes

	public function testSystemInfoNeverExposesTheServerEnvironmentToAnAccessToken(): void
	{
		$path = '/api/system/info';
		$basic = ['stock_booking_idempotency', 'victual_version', 'db_version', 'client'];
		$environment = ['php_version', 'sqlite_version', 'database_engine', 'os'];
		self::grant('ADMIN');
		$key = self::send('GET', $path, ['VICTUAL-API-KEY' => self::$apiKey]);
		self::assertSame(200, $key['status']);
		self::assertEqualsCanonicalizing([...$basic, ...$environment], array_keys($key['json']), 'the owner can read the environment');

		foreach ([[OAuthScopes::READ_BASE], [OAuthScopes::READ_ALL], self::ALL_SCOPES] as $scopes)
		{
			self::assertSame([], OAuthScopes::PermissionsOf($scopes, $path));
			$response = self::withToken(self::token($scopes), path: $path);
			self::assertSame(200, $response['status'], $response['body']);
			self::assertSame($basic, array_keys($response['json']));
			self::assertSame($key['json']['stock_booking_idempotency'], $response['json']['stock_booking_idempotency']);
		}

		foreach ([[OAuthScopes::READ_MEDICATIONS], [OAuthScopes::STOCK, OAuthScopes::SHOPPING, OAuthScopes::CATALOG]] as $scopes)
		{
			$response = self::withToken(self::token($scopes), path: $path);
			self::assertSame(403, $response['status']);
			self::assertStringContainsString('error="insufficient_scope"', $response['challenge']);
			self::assertStringContainsString(OAuthScopes::READ_BASE, $response['challenge']);
		}
	}

	public function testFileScopesUseIndividualReadsAndExcludeAccountPicturesAndWrites(): void
	{
		$pattern = '/api/files/{group}/{fileName}';
		$reads = ['productpictures' => 'PRODUCT_PICTURES_READ', 'recipepictures' => 'RECIPE_PICTURES_READ', 'equipmentmanuals' => 'EQUIPMENT_MANUALS_READ'];
		$path = fn ($group) => '/api/files/' . $group . '/' . base64_encode('unclaimed.png');
		self::$db->exec('DELETE FROM user_permissions WHERE user_id = ' . self::USER);
		self::grant('PRODUCTS_READ', 'RECIPES_READ', 'EQUIPMENT_READ', 'USER_PICTURES_READ');
		$token = self::token();
		foreach ($reads as $group => $read)
		{
			self::assertSame(403, self::withToken($token, 'GET', $path($group))['status'], "$group needs its own read");
		}

		self::grant(...array_values($reads));
		foreach ([OAuthScopes::READ_BASE, OAuthScopes::READ_ALL] as $scope)
		{
			$permissions = OAuthScopes::PermissionsOf([$scope], $pattern);
			self::assertSame([], array_diff($reads, $permissions));
			self::assertContains('PRODUCTS_READ', $permissions, 'Userfiles still check the owning product');
			self::assertSame([], array_intersect(['STOCK_VIEW', 'RECIPES_VIEW', 'EQUIPMENT_VIEW', 'USER_PICTURES_READ'], $permissions));
			$token = self::token([$scope]);
			foreach (array_keys($reads) as $group)
			{
				self::assertSame(404, self::withToken($token, 'GET', $path($group))['status'], "$scope permits lookup of $group");
			}
			self::assertSame(403, self::withToken($token, 'GET', $path('userpictures'))['status']);
			self::assertSame(403, self::withToken($token, 'GET', $path('userfiles'))['status']);
		}

		self::assertSame(403, self::withToken(self::token([OAuthScopes::READ_MEDICATIONS]), 'GET', $path('productpictures'))['status']);
		self::assertSame([], OAuthScopes::PermissionsOf([OAuthScopes::CATALOG, OAuthScopes::STOCK], $pattern));
		self::assertNotContains('PRODUCTS_CREATE', OAuthScopes::PermissionsOf(self::ALL_SCOPES, $pattern));
		self::grant('PRODUCT_PICTURES_CREATE', 'PRODUCT_PICTURES_DELETE');
		foreach (['PUT', 'DELETE'] as $method)
		{
			self::assertNull(OAuthScopes::Requirements($method, $pattern, null));
			self::assertSame(403, self::withToken(self::token(self::ALL_SCOPES), $method, $path('productpictures'))['status']);
		}
	}

	public function testHouseholdScopesUseIndividualReadsAndLeaveWritesClosed(): void
	{
		$reads = ['RECIPES_READ', 'RECIPE_INGREDIENTS_READ', 'RECIPE_NESTINGS_READ', 'MEAL_PLAN_ENTRIES_READ', 'MEAL_PLAN_SECTIONS_READ',
			'CHORES_READ', 'CHORE_LOG_READ', 'TASKS_READ', 'TASK_CATEGORIES_READ', 'BATTERIES_READ', 'BATTERY_CHARGE_CYCLES_READ', 'EQUIPMENT_READ'];
		foreach ([OAuthScopes::READ_BASE, OAuthScopes::READ_ALL] as $scope)
		{
			$permissions = OAuthScopes::PermissionsOf([$scope], '/api/chores');
			self::assertSame([], array_diff($reads, $permissions));
			self::assertSame([], array_intersect(['RECIPES_VIEW', 'MEALPLAN_VIEW', 'CHORES_VIEW', 'TASKS_VIEW', 'BATTERIES_VIEW', 'EQUIPMENT_VIEW', 'CHORES_ASSIGN', 'CHORES_MERGE'], $permissions));

		}

		self::assertNull(OAuthScopes::Requirements('POST', '/api/chores/executions/calculate-next-assignments', null));
		self::assertNull(OAuthScopes::Requirements('POST', '/api/chores/{choreIdToKeep}/merge/{choreIdToRemove}', null));

		self::$db->exec('DELETE FROM user_permissions WHERE user_id = ' . self::USER);
		self::grant('RECIPES_READ', 'RECIPE_INGREDIENTS_READ', 'BATTERIES_READ', 'CHORES_READ', 'TASKS_READ', 'TASK_CATEGORIES_READ');
		$token = self::token();
		foreach (['chores', 'batteries', 'tasks'] as $path)
		{
			self::assertSame(200, self::withToken($token, 'GET', '/api/' . $path)['status'], $path);
		}
		self::assertSame(403, self::withToken($token, 'GET', '/api/recipes/fulfillment')['status']);
		self::grant('RECIPE_NESTINGS_READ');
		self::assertSame(200, self::withToken($token, 'GET', '/api/recipes/fulfillment')['status']);
	}

	public function testAnAccessTokenCanEditOnlyTheDueDate(): void
	{
		self::createStockProduct();
		$key = ['VICTUAL-API-KEY' => self::$apiKey];
		$add = self::send('POST', '/api/stock/products/9650/add', $key, ['amount' => 4.75, 'price' => 2, 'best_before_date' => '2032-05-01']);
		self::assertSame(200, $add['status'], $add['body']);
		$id = self::Number('SELECT max(id) FROM stock WHERE product_id = 9650');
		$path = "/api/stock/entry/$id";
		$token = self::token(self::ALL_SCOPES);
		$date = ['amount' => 4.75, 'best_before_date' => '2032-05-02'];
		$state = fn () => self::$db->query("SELECT amount, best_before_date, price, note, (SELECT count(*) FROM stock_log) AS bookings FROM stock WHERE id = $id")->fetch(PDO::FETCH_ASSOC);
		$before = $state();
		foreach ([
			['amount' => 4.75], ['amount' => 0] + $date, ['amount' => 5] + $date,
			$date + ['price' => null], $date + ['note' => 'hidden'], $date + ['open' => true],
			$date + ['location_id' => 9650], $date + ['shopping_location_id' => null],
			$date + ['purchased_date' => '2026-01-01']
		] as $body)
		{
			$refused = self::withToken($token, 'PUT', $path, $body);
			self::assertSame([403, ''], [$refused['status'], $refused['challenge']], json_encode($body));
			self::assertSame($before, $state(), 'A refusal must leave the entry and journal alone');
		}
		// The sidecar echoes the amount from its preceding GET.
		$changed = self::withToken($token, 'PUT', $path, $date);
		self::assertSame(200, $changed['status'], $changed['body']);
		self::assertSame($date['best_before_date'], $state()['best_before_date']);
		self::assertSame($before['price'], $state()['price']);

		$edit = self::send('PUT', $path, $key, ['amount' => 2, 'price' => 3, 'note' => 'corrected']);
		self::assertSame(200, $edit['status'], $edit['body']);
		$after = $state();
		self::assertSame([2.0, 3.0, 'corrected'], [(float)$after['amount'], (float)$after['price'], $after['note']]);
		self::assertSame(403, self::withToken($token, 'PUT', $path, ['best_before_date' => '2032-05-03'] + $date)['status']);
		self::assertSame($after, $state(), 'A stale sidecar read cannot undo an intervening correction');
	}

	public function testAQueuedOAuthDateEditCannotReverseAStockCorrection(): void
	{
		self::createStockProduct();
		$key = ['VICTUAL-API-KEY' => self::$apiKey];
		$add = self::send('POST', '/api/stock/products/9650/add', $key, ['amount' => 3, 'best_before_date' => '2032-06-01']);
		self::assertSame(200, $add['status'], $add['body']);
		$id = self::Number('SELECT max(id) FROM stock WHERE product_id = 9650');
		$path = "/api/stock/entry/$id";
		$headers = ['Authorization' => 'Bearer ' . self::token(['victual:stock', 'victual:read.base'])];

		// Queue both real requests after their initial reads. Only the key may write the amount.
		$pid = self::Number('SELECT pg_backend_pid()');
		self::$db->beginTransaction();
		try
		{
			self::$db->prepare('SELECT pg_advisory_xact_lock(?, ?)')->execute([PostgresDialect::STOCK_BOOKING_ADVISORY_LOCK_CLASS, 9650]);
			$correction = self::start('PUT', $path, $key, ['amount' => 2]);
			$first = self::waitForBlockedBy($pid);
			$date = self::start('PUT', $path, $headers, ['amount' => 3, 'best_before_date' => '2032-06-02']);
			self::waitForBlockedBy($first);
		}
		finally
		{
			self::$db->rollBack();
		}
		$written = self::finish($correction);
		$refused = self::finish($date);
		self::assertSame(200, $written['status'], $written['body']);
		self::assertSame([403, ''], [$refused['status'], $refused['challenge']]);
		self::assertSame(1, self::Number("SELECT count(*) FROM stock WHERE id = $id AND amount = 2 AND best_before_date = '2032-06-01'"));
	}

	public function testStockAndShoppingScopesSeparateUndoEditsAndListHeaders(): void
	{
		self::assertEqualsCanonicalizing([
			'STOCK_PURCHASE', 'STOCK_CONSUME', 'STOCK_TRANSFER', 'STOCK_INVENTORY', 'STOCK_OPEN',
			'STOCK_ENTRIES_UPDATE', 'STOCK_BOOKINGS_UNDO'
		], OAuthScopes::PermissionsOf([OAuthScopes::STOCK]));
		self::assertEqualsCanonicalizing([
			'SHOPPING_LIST_ITEMS_CREATE', 'SHOPPING_LIST_ITEMS_UPDATE', 'SHOPPING_LIST_ITEMS_DELETE',
			'SHOPPING_LISTS_CREATE', 'SHOPPING_LISTS_UPDATE', 'SHOPPING_LISTS_DELETE'
		], OAuthScopes::PermissionsOf([OAuthScopes::SHOPPING]));
		self::assertSame([[OAuthScopes::STOCK], ['STOCK_BOOKINGS_UNDO']],
			OAuthScopes::Requirements('POST', '/api/stock/transactions/{transactionId}/undo', null));
		self::assertNull(OAuthScopes::Requirements('GET', '/api/print/shoppinglist/thermal', null));
		self::assertNull(OAuthScopes::Requirements('POST', '/api/stock/products/{productIdToKeep}/merge/{productIdToRemove}', null));
	}

	public function testATokenCanBookWithoutJournalAccessButCannotUseUndoOrShoppingAsASideEffect(): void
	{
		self::createStockProduct();
		self::$db->exec('DELETE FROM user_permissions WHERE user_id = ' . self::USER);
		self::grant('STOCK_ENTRIES_READ', 'STOCK_PURCHASE', 'STOCK_CONSUME', 'SHOPPING_LIST_ITEMS_CREATE', 'SHOPPING_LIST_ITEMS_UPDATE');
		$stock = self::token([OAuthScopes::READ_BASE, OAuthScopes::STOCK]);
		$post = fn ($action) => self::withToken($stock, 'POST', '/api/stock/products/9650/' . $action, ['amount' => 1]);
		$receipt = $post('add');
		self::assertSame(200, $receipt['status'], $receipt['body']);
		$path = '/api/stock/transactions/' . $receipt['json'][0]['transaction_id'];
		self::assertSame(403, self::withToken($stock, 'GET', $path)['status']);
		self::assertSame(403, self::withToken($stock, 'POST', "$path/undo")['status']);
		self::$db->exec("UPDATE products SET min_stock_amount = 20 WHERE id = 9650");
		self::$db->exec("INSERT INTO user_settings (user_id, key, value) VALUES (" . self::USER . ", 'shopping_list_auto_add_below_min_stock_amount', '1')");
		try
		{
			self::assertSame(200, $post('consume')['status']);
			self::assertSame(0, self::Number('SELECT count(*) FROM shopping_list WHERE product_id = 9650'));
		}
		finally
		{
			self::$db->exec("DELETE FROM user_settings WHERE user_id = " . self::USER . " AND key = 'shopping_list_auto_add_below_min_stock_amount'");
			self::$db->exec('UPDATE products SET min_stock_amount = 0 WHERE id = 9650');
		}
		$body = ['product_id' => 9650];
		$list = '/api/stock/shoppinglist/add-product';
		self::assertSame(403, self::withToken($stock, 'POST', $list, $body)['status']);
		$shopping = self::token([OAuthScopes::READ_BASE, OAuthScopes::SHOPPING]);
		self::assertSame(204, self::withToken($shopping, 'POST', $list, $body)['status']);
		self::assertSame(403, self::withToken($shopping, 'POST', '/api/objects/shopping_lists', ['name' => 'header'])['status']);
	}

	public function testMedicationScopeCannotSupplyStockReadsForAutomaticShoppingUpdates(): void
	{
		self::createStockProduct();
		self::grant('PRODUCTS_UPDATE');
		self::$db->exec("INSERT INTO products (id, name, location_id, qu_id_purchase, qu_id_stock, qu_id_consume, qu_id_price)
			VALUES (9651, 'token-shortfall', 9650, 9650, 9650, 9650, 9650)");
		self::$db->exec("INSERT INTO user_settings (user_id, key, value) VALUES (" . self::USER . ", 'shopping_list_auto_add_below_min_stock_amount', '1')");
		try
		{
			$save = fn ($read) => self::withToken(self::token([$read, OAuthScopes::CATALOG, OAuthScopes::SHOPPING]),
				'PUT', '/api/objects/products/9651', ['min_stock_amount' => 5]);
			$items = fn () => self::Number('SELECT count(*) FROM shopping_list WHERE product_id = 9651');
			$response = $save(OAuthScopes::READ_MEDICATIONS);
			self::assertSame(204, $response['status'], $response['body']);
			self::assertSame(0, $items(), 'Reading medications does not allow deriving a list from stock');
			self::assertSame(204, $save(OAuthScopes::READ_BASE)['status']);
			self::assertSame(1, $items(), 'The same update with stock read access adds the missing product');
		}
		finally
		{
			self::$db->exec("DELETE FROM user_settings WHERE user_id = " . self::USER . " AND key = 'shopping_list_auto_add_below_min_stock_amount'");
			self::$db->exec('DELETE FROM shopping_list WHERE product_id = 9651');
			self::$db->exec('DELETE FROM products WHERE id = 9651');
		}
	}

	public function testCatalogScopeConfersOnlyTheAllowedCreateAndUpdateLeaves(): void
	{
		$expected = [];
		foreach (OAuthScopes::OBJECT_WRITES as $entity => $methods)
		{
			if ($methods['POST'] === OAuthScopes::CATALOG)
			{
				self::assertSame(['POST', 'PUT'], array_keys($methods));
				foreach (['POST', 'PUT'] as $method)
				{
					$expected[] = OAuthScopes::Requirements($method, '/api/objects/{entity}', $entity)[1][0];
				}
			}
		}
		self::assertCount(24, $expected);
		self::assertEqualsCanonicalizing($expected, OAuthScopes::PermissionsOf([OAuthScopes::CATALOG]));
		self::assertSame([[OAuthScopes::SHOPPING], ['SHOPPING_LIST_ITEMS_DELETE']],
			OAuthScopes::Requirements('DELETE', '/api/objects/{entity}/{objectId}', 'shopping_list'));
	}

	public function testCatalogTokenUsesTheUsersIndividualLeavesAndCannotDelete(): void
	{
		self::$db->exec('DELETE FROM user_permissions WHERE user_id = ' . self::USER);
		self::grant('LOCATIONS_READ', 'LOCATIONS_CREATE', 'LOCATIONS_DELETE');
		$path = '/api/objects/locations';
		$read = self::token();
		$catalog = self::token(['victual:catalog']);
		$body = ['name' => 'Leaf-only location'];
		self::assertSame(200, self::withToken($read, 'GET', $path)['status']);
		self::assertSame(403, self::withToken($catalog, 'GET', $path)['status']);
		self::assertStringContainsString('insufficient_scope', self::withToken($read, 'POST', $path, $body)['challenge']);
		$created = self::withToken($catalog, 'POST', $path, $body);
		self::assertSame(200, $created['status'], $created['body']);
		$row = $path . '/' . $created['json']['created_object_id'];
		$missing = self::withToken($read, 'PUT', $row, ['name' => 'changed']);
		self::assertSame([403, ''], [$missing['status'], $missing['challenge']]);
		self::assertStringContainsString('LOCATIONS_UPDATE', $missing['body']);
		self::assertSame(403, self::withToken($catalog, 'PUT', $row, $body)['status']);
		self::grant('LOCATIONS_UPDATE');
		self::assertSame(204, self::withToken($catalog, 'PUT', $row, ['name' => 'changed'])['status']);
		self::assertSame(403, self::withToken($catalog, 'DELETE', $row)['status']);
		self::assertSame('changed', self::withToken($read, 'GET', $row)['json']['name']);
		$rights = self::withToken($catalog, 'GET', '/api/user/capabilities')['json']['permissions'];
		self::assertEqualsCanonicalizing(['LOCATIONS_CREATE', 'LOCATIONS_UPDATE'], $rights);
	}

	/** The read scope reads and does not write, and the refusal names the scopes to ask for. */
	public function testAMissingScopeAsksForAStepUp(): void
	{
		$list = fn (array $scopes) => self::withToken(self::token($scopes), 'POST', '/api/objects/shopping_lists', ['name' => 'By token']);

		$refused = $list(['victual:read.base']);
		self::assertSame(403, $refused['status']);
		self::assertStringContainsString('error="insufficient_scope"', $refused['challenge']);
		self::assertStringContainsString('scope="victual:read.base victual:shopping"', $refused['challenge']);
		self::assertStringContainsString('resource_metadata="' . self::RESOURCE_METADATA . '"', $refused['challenge']);
		self::assertSame(0, self::Number("SELECT count(*) FROM shopping_lists WHERE name = 'By token'"));

		self::assertSame(200, $list(['victual:read.base', 'victual:shopping'])['status']);
		self::assertSame(1, self::Number("SELECT count(*) FROM shopping_lists WHERE name = 'By token'"));

		$noRead = self::withToken(self::token(['victual:shopping']));
		self::assertSame(403, $noRead['status']);
		self::assertStringContainsString('scope="victual:read.base victual:shopping"', $noRead['challenge']);

		$stock = self::withToken(self::token(['victual:stock']), 'POST', '/api/stock/products/1/consume', ['amount' => 1]);
		self::assertStringContainsString('scope="victual:read.base victual:stock"', $stock['challenge'], 'a booking also needs the read scope');
	}

	/** Medication records have a read scope of their own, and one scope includes both (ADR-0070). */
	public function testMedicationRecordsNeedTheirOwnScope(): void
	{
		$medications = ['/api/consumption/recipes', '/api/consumption/events', '/api/consumption/mappings', '/api/refills', '/api/refills/notices'];
		$status = fn (string $scope, string $path) => self::withToken(self::token([$scope]), path: $path)['status'];

		foreach ($medications as $path)
		{
			$refused = self::withToken(self::token(['victual:read.base']), path: $path);
			self::assertSame(403, $refused['status'], $path);
			self::assertStringContainsString('scope="victual:read.base victual:read.medications"', $refused['challenge'], 'the narrow scope is asked for');
			self::assertSame(200, $status('victual:read.medications', $path), $path);
			self::assertSame(200, $status('victual:read.all', $path), $path);
			self::assertSame(403, $status('victual:read', $path), 'the scope before the split allows nothing');
		}

		self::assertSame(200, $status('victual:read.all', '/api/stock'));
		foreach (['/api/stock', '/api/objects/products', '/api/recipes/fulfillment', '/api/user/settings'] as $path)
		{
			self::assertSame(403, $status('victual:read.medications', $path), $path);
		}

		$write = self::withToken(self::token(['victual:read.all', 'victual:stock']), 'POST', '/api/consumption/recipes', ['name' => 'By token']);
		self::assertSame(403, $write['status']);
		self::assertStringNotContainsString('scope=', $write['challenge'] ?? '', 'no scope writes medication records');

		$more = self::withToken(self::token(['victual:read.all']), 'POST', '/api/stock/products/1/consume', ['amount' => 1]);
		self::assertStringContainsString('scope="victual:read.all victual:stock"', $more['challenge'], 'what a held scope includes is not asked for again');
	}

	/** Every route that serves medication records is under the paths the medications scope covers. */
	public function testNoMedicationRouteIsLeftToTheBaseScope(): void
	{
		$found = 0;
		foreach (RouteInventory::Api() as $operation)
		{
			if ($operation->Method === 'GET')
			{
				$medication = preg_match('/consumption|refill|medication/i', $operation->Path) === 1;
				$found += (int)$medication;
				self::assertSame($medication, (OAuthScopes::Requirements('GET', $operation->Path, null)[0] ?? []) === ['victual:read.medications'], $operation->Path);
			}
		}
		self::assertGreaterThanOrEqual(11, $found);
	}

	/** A token and its grant's ceiling meet at the scopes both allow, whichever of them names the wider one. */
	public function testAScopeThatIncludesOthersIsExpandedOnBothSides(): void
	{
		[$base, $medications, $all] = ['victual:read.base', 'victual:read.medications', 'victual:read.all'];

		foreach ([
			[[$all], [$all], [$all]],
			[[$all], [$base], [$base]],
			[[$base], [$all], [$base]],
			[[$all], [$base, $medications], [$base, $medications]],
			[[$base, $medications], [$all], [$base, $medications]],
			[[$base, $all], [$base, $medications, $all], [$all]],
			[[$medications], [$base], []],
			[[$all, 'victual:stock'], [$base], [$base]],
			[[], [$all], []]
		] as [$token, $ceiling, $expected])
		{
			self::assertSame($expected, OAuthScopes::Within($token, $ceiling), implode(' ', $token) . ' under ' . implode(' ', $ceiling));
		}

		self::assertTrue(OAuthScopes::AreReadOnly([$base, $medications, $all]));
	}

	public function testAChallengeWaitsForTheLastRequiredRead(): void
	{
		self::$db->exec('DELETE FROM user_permissions WHERE user_id = ' . self::USER);
		$token = self::token(['victual:shopping']);
		foreach ([
			'/api/stock' => ['PRODUCTS_READ', 'STOCK_ENTRIES_READ'],
			'/api/tasks' => ['TASKS_READ', 'TASK_CATEGORIES_READ'],
			'/api/recipes/fulfillment' => ['RECIPES_READ', 'RECIPE_INGREDIENTS_READ', 'RECIPE_NESTINGS_READ']
		] as $path => $reads)
		{
			foreach ($reads as $read)
			{
				$denied = self::withToken($token, path: $path);
				self::assertSame([403, ''], [$denied['status'], $denied['challenge']], "$path without $read");
				self::grant($read);
			}
			self::assertStringContainsString('insufficient_scope', self::withToken($token, path: $path)['challenge'], $path);
		}
	}

	/** No step-up is asked for when it could not help: the user lacks the permission, or the grant excludes the scope. */
	public function testAStepUpThatCouldNotHelpIsNotAskedFor(): void
	{
		self::$db->exec('DELETE FROM user_permissions WHERE user_id = ' . self::USER);
		self::grant('STOCK_VIEW');
		$missing = self::withToken(self::token(), 'POST', '/api/objects/shopping_lists', ['name' => 'x']);
		self::assertSame([403, ''], [$missing['status'], $missing['challenge']]);
		self::assertStringContainsString('Permission missing: SHOPPING_LISTS_CREATE', $missing['body']);

		$held = self::withToken(self::token(self::ALL_SCOPES), 'POST', '/api/objects/shopping_lists', ['name' => 'x']);
		self::assertSame([403, ''], [$held['status'], $held['challenge']], 'a scope adds nothing to the user');

		self::grant('SHOPPINGLIST');
		self::$db->exec("UPDATE oauth_grants SET scope_ceiling = ARRAY['victual:read.base']");
		foreach ([self::token(), self::token(self::ALL_SCOPES)] as $token)
		{
			$capped = self::withToken($token, 'POST', '/api/objects/shopping_lists', ['name' => 'x']);
			self::assertSame([403, ''], [$capped['status'], $capped['challenge']]);
			self::assertStringContainsString('granted to this client', $capped['body']);
		}
	}

	public function testPermissionExplanationsRequireTheSourceReadsAndRefuseEveryDelegatedScope(): void
	{
		$headers = ['VICTUAL-API-KEY' => self::$apiKey];
		$path = '/api/permission-sources/';
		$read = fn (string $suffix) => self::send('GET', $path . $suffix, $headers);
		$apiKey = self::Number('SELECT id FROM api_keys WHERE user_id = ' . self::USER . " AND key_type = 'default' LIMIT 1");
		$token = self::token(self::ALL_SCOPES);
		self::assertSame(200, self::withToken($token, path: '/api/user')['status']);
		$grant = self::Number('SELECT id FROM oauth_grants WHERE user_id = ' . self::USER);
		self::$db->exec('DELETE FROM user_permissions WHERE user_id = ' . self::USER);
		self::grant(...User::GRANT_READS);
		$user = 'user/' . self::USER;
		self::assertSame(403, $read($user)['status']);
		self::grant('USER_ACCOUNTS_READ');
		self::assertSame(403, $read($user)['status']);
		self::grant('GROUPS_READ');
		self::assertSame(200, $read($user)['status']);
		self::assertSame(403, $read('key/' . $apiKey)['status']);
		self::assertSame(403, $read('oauth/' . $grant)['status']);
		self::assertSame(403, $read('service/1')['status']);
		self::grant('ADMIN');
		foreach ([$user, 'key/' . $apiKey, 'oauth/' . $grant, 'service/1'] as $suffix)
		{
			self::assertSame(403, self::withToken($token, path: $path . $suffix)['status']);
		}
		foreach (['key/' . $apiKey, 'oauth/' . $grant] as $suffix)
		{
			$result = $read($suffix);
			self::assertSame(200, $result['status'], $result['body']);
			self::assertSame(self::USER, $result['json']['owner_id']);
			self::assertNotEmpty($result['json']['leaves']);
			self::assertStringNotContainsString(self::$apiKey, $result['body']);
			self::assertStringNotContainsString('registration_token', $result['body']);
			$page = self::send('GET', '/permission-sources/' . $suffix, cookie: 'oauth-session');
			self::assertStringContainsString('id="permission-sources"', $page['body']);
		}
		self::assertSame(400, $read('unknown/1')['status']);
		self::assertSame(400, $read('user/0')['status']);
		self::assertSame(400, $read('key/2147483647')['status']);
	}

	public function testOnlyAnAuthorizedUserMayManageServiceCredentials(): void
	{
		$path = '/api/service-accounts';
		$packages = '/packages';
		$key = ['VICTUAL-API-KEY' => self::$apiKey];
		$send = fn ($tail, $body) => self::send('POST', $path . $tail, $key, $body);
		self::assertSame(403, self::send('GET', $path, $key)['status']);
		self::assertSame(403, $send('', ['name' => 'Denied'])['status']);
		self::grant('SERVICE_ACCOUNTS_MANAGE');
		self::assertStringContainsString('id="service-bind"', self::send('GET', '/services', cookie: 'oauth-session')['body']);
		self::assertSame(200, self::send('GET', $path, $key)['status']);
		$package = ['package' => 'named-reader', 'permissions' => ['SYSTEM_INFO_READ']];
		self::assertSame(400, $send($packages, $package)['status']);
		self::assertSame(400, $send($packages, ['package' => 'invalid', 'permissions' => 'LOCATIONS_READ'])['status']);
		self::assertSame(400, $send('', ['name' => 'Test', 'builtin_package' => 'special-key/label-worker'])['status']);
		foreach (['1', true, 0, null] as $invalid)
		{
			self::assertSame(400, $send('/credentials/revoke', ['credential_id' => $invalid])['status']);
		}
		self::grant('ADMIN');
		$token = self::token(self::ALL_SCOPES);
		self::assertNotContains('SERVICE_ACCOUNTS_MANAGE', self::withToken($token, path: '/api/user/capabilities')['json']['permissions']);
		self::assertSame(403, self::withToken($token, path: $path)['status']);
		foreach (['', '/credentials', $packages, '/credentials/move', '/credentials/move/preview',
			$packages . '/narrow', $packages . '/narrow/preview', '/credentials/revoke', '/revoke', $packages . '/retire'] as $tail)
		{
			self::assertSame(403, self::withToken($token, 'POST', $path . $tail, ['name' => 'Denied'])['status'], $tail);
		}
	}

	private static function workloadToken(array $claims = []): string
	{
		return self::token([], $claims + [
			'azp' => 'inventory-reader', 'sub' => 'inventory-workload', 'victual_service' => true,
			'victual_client' => null, 'scope' => 'profile'
		]);
	}

	public function testWorkloadUsesOnlyItsPinAndNeverActsForAUser(): void
	{
		self::grant('ADMIN');
		$account = self::Number("INSERT INTO victual_auth.service_accounts (name) VALUES ('Inventory reader') RETURNING id");
		self::$db->exec("SELECT victual_auth.add_package_version('inventory', 1, ARRAY['LOCATIONS_READ']);
			SELECT victual_auth.add_package_version('inventory', 2, ARRAY['PRODUCTS_READ'])");
		$credential = self::Number("INSERT INTO victual_auth.service_credentials
			(service_account_id, issuer, client_id, subject, package, version)
			VALUES ($account, '" . self::ISSUER . "', 'inventory-reader', 'inventory-workload', 'inventory', 1) RETURNING id");
		$token = self::workloadToken();
		$path = '/api/objects/locations';
		$read = self::withToken($token, path: $path);
		self::assertSame(200, $read['status'], $read['body']);
		self::assertSame(403, self::withToken($token, path: '/api/objects/products')['status']);
		self::assertSame(403, self::withToken($token, 'POST', $path, ['name' => 'Blocked'])['status']);
		self::assertSame(403, self::withToken($token, path: '/api/user')['status']);
		self::assertSame(403, self::withToken($token, path: '/api/groups')['status']);
		$report = '/permission-sources/service/' . $credential;
		self::assertSame(403, self::withToken($token, path: '/api' . $report)['status']);
		$result = self::send('GET', '/api' . $report, ['VICTUAL-API-KEY' => self::$apiKey]);
		self::assertSame(200, $result['status']);
		self::assertSame(['LOCATIONS_READ'], array_column($result['json']['leaves'], 'permission'));
		self::assertStringContainsString('inventory v1', self::send('GET', $report, cookie: 'oauth-session')['body']);
		self::assertSame(0, self::Number('SELECT count(*) FROM oauth_grants'));

		foreach ([
			['azp' => 'other-client'], ['sub' => 'subject-1'], ['victual_service' => 'true'], ['victual_service' => null],
			['act' => ['sub' => 'subject-1']], ['scope' => 'victual:read.all'], ['victual_client' => 'slot-01'],
			['iat' => time() - 10, 'exp' => time() + 300], ['iat' => null], ['jti' => null]
		] as $claims)
		{
			self::assertSame(401, self::withToken(self::workloadToken($claims), path: $path)['status'], json_encode($claims));
		}

		// A delegated token cannot pick up the package by naming the service subject.
		self::assertSame(401, self::withToken(self::token([], ['sub' => 'inventory-workload']), path: $path)['status']);
		$link = self::send('POST', '/api/users/9601/identities', ['VICTUAL-API-KEY' => self::$apiKey], ['subject' => 'inventory-workload']);
		self::assertSame(400, $link['status'], $link['body']);
		self::$db->exec("UPDATE victual_auth.service_credentials SET version = 2 WHERE id = $credential");
		self::assertSame(403, self::withToken($token, path: $path)['status']);
		self::assertSame(200, self::withToken($token, path: '/api/objects/products')['status']);
		self::$db->exec("UPDATE victual_auth.service_accounts SET revoked_at = now() WHERE id = $account");
		self::assertSame(401, self::withToken($token, path: '/api/objects/products')['status']);
	}

	public function testLabelWorkloadIsRestrictedToItsWorkerAndMachinePackage(): void
	{
		$account = self::Number("INSERT INTO victual_auth.service_accounts (name) VALUES ('Worker test') RETURNING id");
		self::$db->exec("INSERT INTO label_workers (id, name, configuration_mode, active) VALUES (9621, 'OAuth worker', 'declared', 1)");
		$credential = self::Number("INSERT INTO victual_auth.service_credentials
			(service_account_id, issuer, client_id, subject, worker_id, maximum_package, package, version)
			VALUES ($account, '" . self::ISSUER . "', 'print-workload', 'print-subject', 9621, 'special-key/label-worker', 'special-key/label-worker', 1) RETURNING id");
		$token = self::workloadToken(['azp' => 'print-workload', 'sub' => 'print-subject']);
		$claim = fn ($jwt) => self::withToken($jwt, 'POST', '/api/labels/jobs/claim', ['worker_id' => 9621]);
		$answer = $claim($token);
		self::assertSame(200, $answer['status'], $answer['body']);
		self::assertSame(401, $claim(self::token(self::ALL_SCOPES))['status']);
		self::assertSame(403, self::withToken($token, path: '/api/objects/products')['status']);
		self::assertSame(401, self::withToken($token, 'POST', '/api/labels/credentials/rotate', [])['status']);
		self::$db->exec("UPDATE victual_auth.service_credentials SET revoked_at = now() WHERE id = $credential");
		self::assertSame(401, $claim($token)['status']);
	}

	public function testMembershipChangesApplyToExistingTokensWithinTheirScopes(): void
	{
		self::$db->exec('DELETE FROM user_permissions WHERE user_id = ' . self::USER);
		$group = self::Number("INSERT INTO user_groups (name) VALUES ('Token membership') RETURNING id");
		$role = self::Number("INSERT INTO roles (code, name) VALUES ('LOCATIONS_TEST', 'Places') RETURNING id");
		try
		{
			self::$db->exec("INSERT INTO role_permissions (role_id, permission_id) SELECT $role, id FROM permission_hierarchy
				WHERE name IN ('LOCATIONS_READ', 'LOCATIONS_CREATE', 'GROUPS_READ');
				INSERT INTO group_roles VALUES ($group, $role)");
			$read = self::token();
			$path = '/api/objects/locations';
			self::assertSame(403, self::withToken($read, path: $path)['status']);
			self::$db->exec("INSERT INTO group_members VALUES ($group, " . self::USER . ')');
			self::assertSame(200, self::withToken($read, path: $path)['status']);
			$permissions = self::withToken($read, path: '/api/user/capabilities')['json']['permissions'];
			self::assertContains('LOCATIONS_READ', $permissions);
			self::assertNotContains('LOCATIONS_CREATE', $permissions);
			self::assertNotContains('GROUPS_READ', $permissions);
			self::assertSame(403, self::withToken($read, path: '/api/groups')['status']);
			self::assertSame(200, self::send('GET', '/api/groups', ['VICTUAL-API-KEY' => self::$apiKey])['status']);
			self::$db->exec("DELETE FROM group_members WHERE group_id = $group");
			self::assertSame(403, self::withToken($read, path: $path)['status']);
		}
		finally
		{
			self::$db->exec("DELETE FROM user_groups WHERE id = $group; DELETE FROM roles WHERE id = $role");
		}
	}

	public function testGroupEndpointsEnforceSeparateActionAndPreviewReads(): void
	{
		self::$db->exec('DELETE FROM user_permissions WHERE user_id = ' . self::USER);
		$call = fn ($method, $path, $body = null) => self::send($method, '/api/groups' . $path, ['VICTUAL-API-KEY' => self::$apiKey], $body);
		$name = ['name' => 'Kitchen'];
		self::assertSame(403, $call('POST', '', $name)['status']);
		self::grant('GROUPS_CREATE');
		foreach ([[], ['name' => 1], ['name' => ' '], $name + ['description' => false], $name + ['provider_mapping' => 'external'], $name + ['members' => [9601]]] as $invalid)
		{
			self::assertSame(400, $call('POST', '', $invalid)['status']);
		}
		$created = $call('POST', '', $name);
		self::assertSame(200, $created['status'], $created['body']);
		$id = $created['json']['created_object_id'];
		try
		{
			self::assertSame(403, $call('GET', '')['status']);
			self::grant('GROUPS_READ');
			$list = $call('GET', '');
			self::assertSame(200, $list['status']);
			self::assertFalse($list['json'][0]['managed']);
			self::assertSame(403, $call('GET', "/$id")['status']);
			self::grant('USER_ACCOUNTS_READ', 'ROLES_READ');
			self::assertSame(400, $call('GET', "/{$id}x")['status']);
			self::assertSame(403, $call('PUT', "/$id", $name)['status']);
			self::assertSame(403, $call('PUT', "/$id/roles", ['roles' => []])['status']);
			$members = ['members' => [9601]];
			self::assertSame(403, $call('PUT', "/$id/members", $members)['status']);
			self::grant('GROUP_MEMBERS_UPDATE');
			self::assertSame(400, $call('PUT', "/$id/members", ['members' => ['9601']])['status']);
			self::assertSame(403, $call('POST', "/$id/members/preview", $members)['status']);
			self::grant('PERMISSIONS_READ');
			self::assertSame(['users' => []], $call('POST', "/$id/members/preview", $members)['json']);
			self::assertSame([], $call('GET', "/$id")['json']['members']);
			self::assertSame(204, $call('PUT', "/$id/members", $members)['status']);
			self::assertSame([9601], $call('GET', "/$id")['json']['members']);
			self::assertSame(403, $call('DELETE', "/$id")['status']);
			self::grant('GROUPS_DELETE');
			self::$db->exec("UPDATE user_groups SET provider_mapping = 'mapping-private' WHERE id = $id");
			foreach (['', "/$id"] as $path)
			{
				$result = $call('GET', $path);
				self::assertSame(200, $result['status']);
				self::assertTrue(($path === '' ? $result['json'][0] : $result['json'])['managed']);
				self::assertStringNotContainsString('mapping-private', $result['body']);
			}
			self::assertSame(400, $call('PUT', "/$id/members", ['members' => []])['status']);
			self::assertSame(400, $call('DELETE', "/$id")['status']);
			self::$db->exec("UPDATE user_groups SET provider_mapping = NULL WHERE id = $id");
			self::assertSame(204, $call('DELETE', "/$id")['status']);
		}
		finally
		{
			self::$db->exec("DELETE FROM user_groups WHERE id = $id");
		}
	}

	/** Operations that check no permission, or only a view permission, are closed to a token with every scope. */
	public function testAnOperationNoScopeCoversIsRefused(): void
	{
		self::grant('ADMIN');
		$token = self::token(self::ALL_SCOPES);
		$keyId = self::Number("SELECT id FROM api_keys WHERE key_hint = 'hint'");

		foreach ([
			['DELETE', "/api/objects/api_keys/$keyId", null],
			['GET', '/api/objects/api_keys/' . $keyId, null],
			['PUT', '/api/user/settings/oauth_test', ['value' => 'x']],
			['GET', '/api/calendar/ical/sharing-link', null],
			['POST', '/api/consumption/recipes/1/shares', ['user_id' => 9601]],
			['POST', '/api/users', ['username' => 'planted', 'password' => 'planted-password']],
			['GET', '/api/groups', null],
			['GET', '/api/groups/1', null],
			['POST', '/api/groups', ['name' => 'Refused']],
			['PUT', '/api/groups/1', ['name' => 'Refused']],
			['DELETE', '/api/groups/1', null],
			['PUT', '/api/groups/1/members', ['members' => []]],
			['PUT', '/api/groups/1/roles', ['roles' => []]],
			['POST', '/api/groups/1/members/preview', ['members' => []]],
			['POST', '/api/groups/1/roles/preview', ['roles' => []]],
			['POST', '/api/groups/1/delete/preview', null],
			['POST', '/api/roles/1/delete/preview', null],
			['POST', '/api/roles/1/permissions/preview', ['permissions' => []]],
			['DELETE', '/api/objects/products/1', null]
		] as [$method, $path, $body])
		{
			$response = self::withToken($token, $method, $path, $body);
			self::assertSame([403, ''], [$response['status'], $response['challenge']], "$method $path " . $response['body']);
			self::assertStringContainsString('not available to an access token', $response['body']);
		}

		self::assertSame(1, self::Number("SELECT count(*) FROM api_keys WHERE key_hint = 'hint'"));
		self::assertSame(0, self::Number("SELECT count(*) FROM api_keys WHERE key_type = 'special-purpose-calendar-ical'"));
		foreach (['/api/users', '/api/roles', '/api/roles/1/permissions', '/api/users/9601/roles', '/api/users/9601/permissions'] as $path)
		{
			foreach ([$token, self::token(['victual:shopping'])] as $credential)
			{
				$refused = self::withToken($credential, path: $path);
				self::assertSame([403, ''], [$refused['status'], $refused['challenge']], "No scope can grant $path");
			}
		}
	}

	/** Capabilities tell a token what it may do and what more scope would reach, and need no scope. */
	public function testCapabilitiesShowTheLimitAndWhatTheUserHolds(): void
	{
		$capabilities = fn (array $scopes) => self::withToken(self::token($scopes), path: '/api/user/capabilities')['json'];

		$read = $capabilities(['victual:read.base']);
		self::assertNull($read['key_type']);
		self::assertFalse($read['scoped']);
		self::assertTrue($read['read_only']);
		self::assertContains('STOCK_ENTRIES_READ', $read['permissions']);
		self::assertNotContains('STOCK_VIEW', $read['permissions']);
		self::assertNotContains('STOCK_CONSUME', $read['permissions']);
		self::assertNotContains('USERS_READ', $read['permissions']);
		self::assertContains('STOCK_CONSUME', $read['user_permissions']);
		self::assertContains('USERS_READ', $read['user_permissions']);
		self::assertSame([], array_diff($read['permissions'], $read['user_permissions']));

		$write = $capabilities(['victual:read.base', 'victual:stock']);
		self::assertFalse($write['read_only']);
		self::assertContains('STOCK_CONSUME', $write['permissions']);

		$medicationReads = ['CONSUMPTION_PRESETS_READ', 'CONSUMPTION_SHARES_READ', 'CONSUMPTION_REFILLS_READ', 'CONSUMPTION_EVENTS_READ', 'CONSUMPTION_MAPPINGS_READ'];
		self::assertEqualsCanonicalizing($medicationReads, $capabilities(['victual:read.medications'])['permissions']);
		self::assertEqualsCanonicalizing([...$read['permissions'], ...$medicationReads], $capabilities(['victual:read.all'])['permissions']);
		self::assertSame([], preg_grep('/^CONSUMPTION_/', $write['permissions']));
		self::assertSame([], $capabilities([])['permissions']);

		$key = self::send('GET', '/api/user/capabilities', ['VICTUAL-API-KEY' => self::$apiKey])['json'];
		self::assertSame($key['user_permissions'], $key['permissions'], 'an unscoped key sees all owner permissions');
	}

	/** Every permission a bundle names exists, and none reaches users, roles, groups, keys, labels administration or ADMIN. */
	public function testTheScopeTableMatchesThePermissionHierarchy(): void
	{
		foreach (OAuthScopes::PERMISSIONS as $scope => $permissions)
		{
			$ids = self::$db->query("SELECT id FROM permission_hierarchy WHERE name IN ('" . implode("','", $permissions) . "')")->fetchAll(PDO::FETCH_COLUMN);
			self::assertCount(count($permissions), $ids, "$scope names only permissions that exist");

			foreach (User::PermissionNamesGrantedBy($ids) as $name)
			{
				self::assertDoesNotMatchRegularExpression('/^(ADMIN|USERS|USERS_.*|USER_.*|ROLES?_.*|GROUPS?_.*|SERVICE_ACCOUNTS_MANAGE|PERMISSIONS_READ|API_KEYS_.*|AUTH_AUDIT_VIEW|LABELS_ADMIN|LABEL_(PRINTER|WORKER|TEMPLATE).*)$/', $name, $scope);
			}
		}

		self::assertSame(['victual:read.base', 'victual:stock'], OAuthScopes::Known(['openid', 'victual:stock', 'victual-grant:slot-01', 'victual:read.base', 'victual:other']));
		self::assertTrue(OAuthScopes::AreReadOnly([]));
	}

	/**
	 * The operations a token may use to change something are routes that exist, each needs a write
	 * scope, and the scopes confer the permissions the table says the operation checks.
	 */
	public function testTheOperationTableMatchesTheRoutes(): void
	{
		$registered = array_map(fn ($operation) => $operation->Key(), RouteInventory::Api());
		foreach (OAuthScopes::HOUSEHOLD_READS as $pattern => $permissions)
		{
			self::assertContains("GET $pattern", $registered);
			self::assertSame([], array_diff($permissions, OAuthScopes::PermissionsOf([OAuthScopes::READ_BASE], $pattern)), $pattern);
			foreach (['GET', 'HEAD'] as $method)
			{
				self::assertSame([[OAuthScopes::READ_BASE], $permissions], OAuthScopes::Requirements($method, $pattern, null));
			}
		}
		$entries = OAuthScopes::OPERATIONS;
		self::assertSame([], array_diff(array_keys($entries), $registered), 'the table names only routes that exist');
		self::assertSame([], array_diff(array_map(fn ($path) => 'GET ' . $path, [...OAuthScopes::READS_WITHOUT_SCOPE, ...OAuthScopes::READS_REFUSED]), $registered));

		$entities = json_decode(file_get_contents(VICTUAL_ROOT_PATH . '/victual.openapi.json'), true)['components']['schemas']['ExposedEntity']['enum'];
		foreach (OAuthScopes::OBJECT_WRITES as $entity => $methods)
		{
			self::assertContains($entity, $entities);
			foreach ($methods as $method => $scope)
			{
				$requirements = OAuthScopes::Requirements($method, '/api/objects/{entity}', $entity);
				self::assertSame([$scope], $requirements[0]);
				$entries["$method $entity"] = $requirements;
			}
		}

		foreach ($entries as $operation => [$scopes, $permissions])
		{
			self::assertFalse(OAuthScopes::AreReadOnly($scopes), "$operation needs a write scope");
			$ids = self::$db->query("SELECT id FROM permission_hierarchy WHERE name IN ('" . implode("','", OAuthScopes::PermissionsOf($scopes)) . "')")->fetchAll(PDO::FETCH_COLUMN);
			self::assertSame([], array_diff($permissions, User::PermissionNamesGrantedBy($ids)), "$operation is covered by its scopes");
		}

		foreach (RouteInventory::Api() as $operation)
		{
			$requirements = OAuthScopes::Requirements($operation->Method, $operation->Path, null);
			if ($operation->Method !== 'GET' && !isset(OAuthScopes::OPERATIONS[$operation->Key()]))
			{
				self::assertNull($requirements, $operation->Key() . ' is closed to tokens until the table lists it');
			}
		}
	}

	// ------------------------------------------------------------------ signing keys

	/** An unknown key causes at most one fetch a minute, and a rotated key is picked up after it. */
	public function testAnUnknownKeyIsFetchedAtMostOnceAMinute(): void
	{
		self::assertSame(200, self::withToken(self::token())['status']);
		self::assertSame(1, self::keyFetches());

		self::issue(['rsa', 'other']);
		for ($i = 0; $i < 3; $i++)
		{
			self::assertInvalid(self::token(key: 'other'), 'unknown key');
		}
		self::assertSame(0, self::keyFetches(), 'the first fetch was less than a minute ago');

		self::$db->exec("UPDATE oauth_signing_keys SET attempted_at = now() - interval '61 seconds'");
		self::assertSame(200, self::withToken(self::token(key: 'other'))['status']);
		self::assertSame(1, self::keyFetches());

		self::$db->exec('DELETE FROM oauth_signing_keys');
		self::assertInvalid(self::token(claims: ['iss' => 'https://evil.example.test']), 'another issuer');
		self::assertSame(1, self::keyFetches(), 'a token of another issuer causes no fetch');
	}

	/** Requests that arrive together share one fetch, and none of them is refused. */
	public function testConcurrentRequestsShareOneFetch(): void
	{
		self::issue(['rsa'], discoveryAnswer: ['delay_ms' => 1500]);
		$requests = array_map(fn () => self::start('GET', '/api/stock', ['Authorization' => 'Bearer ' . self::token()]), range(1, 4));
		self::assertSame([200, 200, 200, 200], array_map(fn ($request) => self::finish($request)['status'], $requests));
		self::assertSame(1, self::keyFetches());
		self::assertSame(1, self::Number('SELECT count(*) FROM oauth_grants'));
	}

	/** While the issuer is down a cached key keeps working. With no key at all the answer is 503 and not 401. */
	public function testAnUnreachableIssuer(): void
	{
		self::serve([]);
		$response = self::withToken(self::token());
		self::assertSame(503, $response['status'], $response['body']);
		self::assertSame(['60'], $response['headers']['Retry-After']);
		self::assertSame(['application/json'], $response['headers']['Content-Type']);
		self::assertSame(['error_message'], array_keys($response['json']));
		self::assertStringContainsString('could not be read', $response['errors'], 'the reason is logged');
		self::assertStringNotContainsString('HTTP 404', $response['body'], 'and not told to the caller');
		self::assertSame(503, self::withToken(self::token())['status']);
		self::assertSame(1, self::keyFetches(), 'a failed fetch counts as well');

		self::issue(['rsa']);
		self::$db->exec("UPDATE oauth_signing_keys SET attempted_at = now() - interval '2 minutes'");
		self::assertSame(200, self::withToken(self::token())['status']);

		self::serve([]);
		self::$db->exec("UPDATE oauth_signing_keys SET attempted_at = now() - interval '1 day', fetched_at = now() - interval '1 day'");
		self::assertSame(200, self::withToken(self::token())['status']);
		self::assertSame(1, self::keyFetches());
	}

	/** A key that is missing from the cached set cannot be judged while the issuer is down: 503, until a fetch succeeds. */
	public function testAnUnknownKeyWhileTheIssuerIsUnreachable(): void
	{
		self::assertSame(200, self::withToken(self::token())['status']);
		self::serve([]);
		self::$db->exec("UPDATE oauth_signing_keys SET attempted_at = now() - interval '2 minutes', fetched_at = now() - interval '2 minutes'");

		for ($i = 0; $i < 2; $i++)
		{
			$response = self::withToken(self::token(key: 'other'));
			self::assertSame(503, $response['status'], $response['body']);
			self::assertSame(['60'], $response['headers']['Retry-After']);
		}
		self::assertSame(1, self::keyFetches(), 'the second request came before the next fetch was allowed');
		self::assertSame(200, self::withToken(self::token())['status'], 'a cached key keeps working');

		self::issue(['rsa']);
		self::$db->exec("UPDATE oauth_signing_keys SET attempted_at = now() - interval '2 minutes', fetched_at = now() - interval '3 minutes'");
		self::assertInvalid(self::token(key: 'other'), 'unknown key', 'the issuer answered and does not have it');
		self::assertInvalid(self::token(key: 'other'), 'unknown key');
	}

	/** A key the issuer withdrew stops working once the cached set is an hour old. */
	public function testAWithdrawnKeyStopsWorking(): void
	{
		self::assertSame(200, self::withToken(self::token())['status']);
		self::issue(['ec']);
		self::$db->exec("UPDATE oauth_signing_keys SET attempted_at = now() - interval '59 minutes', fetched_at = now() - interval '59 minutes'");
		self::assertSame(200, self::withToken(self::token())['status']);
		self::$db->exec("UPDATE oauth_signing_keys SET attempted_at = now() - interval '61 minutes', fetched_at = now() - interval '61 minutes'");
		self::assertInvalid(self::token(), 'unknown key');
	}

	/** A renewal does not wait for another request's: the known key is used meanwhile. */
	public function testARenewalDoesNotWaitForALockedRow(): void
	{
		self::withToken(self::token());
		self::$db->exec("UPDATE oauth_signing_keys SET attempted_at = now() - interval '1 day', fetched_at = now() - interval '1 day'");
		$locker = self::MigratorPdo();
		$locker->beginTransaction();
		$locker->query('SELECT * FROM oauth_signing_keys FOR UPDATE')->fetchAll();
		try
		{
			$started = microtime(true);
			self::assertSame(200, self::withToken(self::token())['status']);
			self::assertLessThan(8, microtime(true) - $started);

			// One that needs a new key waits, and gives up in the end
			self::assertSame(503, self::withToken(self::token(key: 'other'))['status']);
		}
		finally
		{
			$locker->rollBack();
		}
	}

	/** What the fetcher refuses, and what it keeps of a key set. */
	public function testTheFetcherAcceptsOnlyTheIssuersOwnSigningKeys(): void
	{
		$rsa = self::$keys['rsa']['jwk'];
		$ec = self::$keys['ec']['jwk'];
		self::issue([], jwks: ['body' => ['keys' => [
			$rsa + ['x5c' => ['certificate']], $ec,
			['kid' => 'enc', 'use' => 'enc'] + $rsa, ['kid' => 'ps', 'alg' => 'PS256'] + $rsa, ['kid' => 'curve', 'crv' => 'P-384'] + $ec,
			['kid' => 'secret', 'kty' => 'oct', 'k' => 'c2VjcmV0', 'alg' => 'HS256'], ['kid' => ''] + $rsa, ['kid' => 'no-modulus', 'kty' => 'RSA', 'e' => 'AQAB'], 'text'
		]]]);
		$kept = (new SigningKeyFetcher())->Fetch()['keys'];
		self::assertSame(['rsa', 'ec'], array_column($kept, 'kid'));
		self::assertSame(['RS256', 'ES256'], array_column($kept, 'alg'));
		self::assertArrayNotHasKey('x5c', $kept[0]);

		$redirect = ['status' => 302, 'headers' => ['Location' => self::$issuerUrl . self::JWKS_PATH]];
		foreach ([
			'another issuer' => fn () => self::issue(['rsa'], ['issuer' => 'https://evil.example.test']),
			'no jwks_uri' => fn () => self::issue(['rsa'], ['jwks_uri' => 'file:///etc/passwd']),
			'no RS256 or ES256' => fn () => self::issue([]),
			'HTTP 302' => fn () => self::issue(['rsa'], jwks: $redirect),
			'HTTP 500' => fn () => self::issue(['rsa'], jwks: ['status' => 500]),
			'JSON object' => fn () => self::issue(['rsa'], jwks: ['body' => 'text']),
			'262144 bytes' => fn () => self::issue(['rsa'], jwks: ['size' => 300000, 'body' => ['keys' => [$rsa]]])
		] as $reason => $arrange)
		{
			$arrange();
			try
			{
				(new SigningKeyFetcher())->Fetch();
				self::fail("the fetcher accepted: $reason");
			}
			catch (\PHPUnit\Framework\Exception $ex)
			{
				throw $ex;
			}
			catch (\Exception $ex)
			{
				self::assertStringContainsString($reason, $ex->getMessage() . ' ' . $ex->getPrevious()?->getMessage());
			}
		}
	}

	// ------------------------------------------------------------------ metadata, CORS and Classic mode

	/** The metadata is public, names the issuer, and lists the read scope only. */
	public function testTheMetadataIsServedAtBothPaths(): void
	{
		foreach (['/.well-known/oauth-protected-resource', '/.well-known/oauth-protected-resource/api'] as $path)
		{
			$response = self::send('GET', $path);
			self::assertSame(200, $response['status']);
			self::assertSame(['application/json'], $response['headers']['Content-Type']);
			self::assertSame([
				'resource' => self::AUDIENCE,
				'authorization_servers' => [self::ISSUER],
				'scopes_supported' => ['victual:read.base'],
				'bearer_methods_supported' => ['header'],
				'resource_name' => 'Victual API'
			], $response['json']);
		}

		self::assertSame(404, self::send('GET', '/.well-known/oauth-protected-resource/mcp')['status']);
	}

	/** An allowed origin may send a token, read the challenge and read the metadata; another gets no headers. */
	public function testAnAllowedOriginMayUseTokens(): void
	{
		$env = ['VICTUAL_CORS_ALLOWED_ORIGINS' => 'https://app.example.test'];
		$origin = ['Origin' => 'https://app.example.test'];

		$preflight = self::send('OPTIONS', '/api/stock', $origin, env: $env);
		self::assertSame(204, $preflight['status']);
		self::assertStringContainsString('Authorization', $preflight['headers']['Access-Control-Allow-Headers'][0]);
		self::assertStringContainsString('WWW-Authenticate', $preflight['headers']['Access-Control-Expose-Headers'][0]);
		self::assertSame(204, self::send('OPTIONS', '/.well-known/oauth-protected-resource/api', $origin, env: $env)['status']);

		self::assertSame(['https://app.example.test'], self::send('GET', '/.well-known/oauth-protected-resource/api', $origin, env: $env)['headers']['Access-Control-Allow-Origin']);
		self::assertArrayNotHasKey('Access-Control-Allow-Origin', self::send('GET', '/.well-known/oauth-protected-resource/api', ['Origin' => 'https://evil.example.test'], env: $env)['headers']);
	}

	/** Without an issuer nothing changes: no metadata, no challenge, and a bearer token is not read. */
	public function testClassicModeIsUnchanged(): void
	{
		// The empty string cannot travel in the environment, so the variables are left out
		$classic = ['VICTUAL_OAUTH_ISSUER' => null, 'VICTUAL_OAUTH_API_AUDIENCE' => null, 'VICTUAL_OAUTH_DISCOVERY_URL' => null, 'VICTUAL_CORS_ALLOWED_ORIGINS' => 'https://app.example.test'];
		$bearer = ['Authorization' => 'Bearer ' . self::token()];

		self::assertSame(404, self::send('GET', '/.well-known/oauth-protected-resource', env: $classic)['status']);
		self::assertSame(404, self::send('GET', '/.well-known/oauth-protected-resource/api', env: $classic)['status']);

		$refused = self::send('GET', '/api/stock', $bearer, env: $classic);
		self::assertSame([401, '', '{"error_message":"Unauthorized"}'], [$refused['status'], $refused['challenge'], $refused['body']]);
		self::assertSame(200, self::send('GET', '/api/stock', $bearer + ['VICTUAL-API-KEY' => self::$apiKey], env: $classic)['status']);

		$preflight = self::send('OPTIONS', '/api/stock', ['Origin' => 'https://app.example.test'], env: $classic);
		self::assertStringNotContainsString('Authorization', $preflight['headers']['Access-Control-Allow-Headers'][0]);
		self::assertSame(0, self::Number('SELECT count(*) FROM oauth_signing_keys'));
		self::assertSame(self::$auditRows, self::Number('SELECT count(*) FROM victual_auth.auth_audit'));
	}

	// ------------------------------------------------------------------ the audit

	/** The first use of a token is one row, whatever the token does afterwards, and says who used what. */
	public function testTheFirstUseOfATokenIsRecordedOnce(): void
	{
		$changed = self::$db->query('SELECT changed_time FROM system_db_changed_time')->fetchColumn();
		$token = self::token(claims: ['jti' => 'audit-first', 'act' => ['sub' => 'service-account', 'iss' => self::ISSUER]]);

		foreach (['/api/stock', '/api/stock', '/api/user/capabilities'] as $path)
		{
			self::assertSame(200, self::finish(self::start('GET', $path, ['Authorization' => 'Bearer ' . $token], server: ['REMOTE_ADDR' => '2001:db8::7']))['status']);
		}

		$rows = self::audit('audit-first');
		self::assertCount(1, $rows);
		self::assertEqualsWithDelta(time(), strtotime($rows[0]['occurred_at']), 60);
		unset($rows[0]['id'], $rows[0]['occurred_at']);
		self::assertSame([
			'event' => 'token_exchange_used', 'user_id' => self::USER, 'issuer' => self::ISSUER, 'subject' => 'subject-1', 'actor_user_id' => null,
			'client_id' => self::$db->query('SELECT client_id FROM oauth_clients')->fetchColumn(), 'exchanger' => 'victual-mcp',
			'grant_id' => self::Number('SELECT id FROM oauth_grants'), 'attribution_source' => 'azp', 'act_subject' => 'service-account',
			'token_id' => 'audit-first', 'reason' => null, 'remote_address' => '2001:db8::7'
		], $rows[0]);
		self::assertSame($changed, self::$db->query('SELECT changed_time FROM system_db_changed_time')->fetchColumn(), 'a token\'s use is no change of household data');

		self::withToken(self::token(claims: ['jti' => 'audit-second']));
		$second = self::audit('audit-second');
		self::assertSame([null, null], [$second[0]['act_subject'], $second[0]['remote_address']], 'neither is made up from something else');
	}

	/** Requests that bring a new token together write one row between them, and all are answered. */
	public function testConcurrentFirstUsesAreOneRow(): void
	{
		self::withToken(self::token());
		$token = self::token(claims: ['jti' => 'audit-race']);
		$requests = array_map(fn () => self::start('GET', '/api/stock', ['Authorization' => 'Bearer ' . $token]), range(1, 4));
		self::assertSame([200, 200, 200, 200], array_map(fn ($request) => self::finish($request)['status'], $requests));
		self::assertCount(1, self::audit('audit-race'));
	}

	/** A token that was not accepted was not used. One without an identifier could not be recorded, so it is refused. */
	public function testARefusedTokenIsNotRecorded(): void
	{
		self::assertInvalid(self::token(claims: ['jti' => 'audit-refused', 'sub' => 'subject-2']), 'not linked');
		self::assertSame([], self::audit('audit-refused'));

		foreach ([null, '', 7, str_repeat('x', 256)] as $id)
		{
			self::assertInvalid(self::token(claims: ['jti' => $id]), 'no usable identifier', var_export($id, true) . ' ');
		}

		self::assertSame(self::$auditRows, self::Number('SELECT count(*) FROM victual_auth.auth_audit'));
	}

	/** When the use cannot be recorded, the request does not happen. */
	public function testAUseThatCannotBeRecordedFails(): void
	{
		$app = self::$db->query('SELECT quote_ident(current_user)')->fetchColumn();
		self::MigratorPdo()->exec("REVOKE INSERT (token_id) ON victual_auth.auth_audit FROM $app");

		try
		{
			self::assertSame(500, self::withToken(self::token(['victual:read.base', 'victual:shopping'], ['jti' => 'audit-failed']), 'POST', '/api/objects/shopping_lists', ['name' => 'audit-failed'])['status']);
			self::assertSame(0, self::Number("SELECT count(*) FROM shopping_lists WHERE name = 'audit-failed'"));
		}
		finally
		{
			self::MigratorPdo()->exec("GRANT INSERT (token_id) ON victual_auth.auth_audit TO $app");
		}
	}

	/** The audit is read newest first, a page at a time, by whoever holds its permission, and by no token. */
	public function testReadingTheAudit(): void
	{
		foreach (['page-1', 'page-2', 'page-3'] as $id)
		{
			self::withToken(self::token(claims: ['jti' => $id]));
		}

		$read = fn (string $query) => self::send('GET', '/api/auth-audit' . $query, ['VICTUAL-API-KEY' => self::$apiKey]);
		$newest = $read('?limit=2');
		self::assertSame(200, $newest['status'], $newest['body']);
		self::assertSame(['page-3', 'page-2'], array_column($newest['json'], 'token_id'));
		self::assertSame(['page-1'], array_column($read('?limit=1&before=' . $newest['json'][1]['id'])['json'], 'token_id'));
		self::assertSame(200, $read('')['status']);

		foreach (['?limit=0', '?limit=501', '?limit=x', '?limit[]=1', '?before=0', '?before=x'] as $query)
		{
			self::assertSame(400, $read($query)['status'], $query);
		}

		$refused = self::withToken(self::token(self::ALL_SCOPES), path: '/api/auth-audit');
		self::assertSame(403, $refused['status']);
		self::assertStringContainsString('not available to an access token', $refused['body']);

		self::$db->exec('DELETE FROM user_permissions WHERE user_id = ' . self::USER);
		self::assertSame(403, $read('')['status']);
		self::grant('AUTH_AUDIT_VIEW');
		self::assertSame(200, $read('')['status'], 'the leaf is enough');
		self::assertSame(403, self::send('GET', '/api/users', ['VICTUAL-API-KEY' => self::$apiKey])['status'], 'and opens nothing else');
	}

	/** bin/victual-migrate deletes what is past AUTH_AUDIT_RETENTION_DAYS, with nothing to migrate. */
	public function testAMigrationRunDeletesOldRows(): void
	{
		foreach (['kept' => 364, 'purged' => 366] as $id => $days)
		{
			self::MigratorPdo()->exec("INSERT INTO victual_auth.auth_audit (occurred_at, event, user_id, issuer, subject, exchanger, attribution_source, token_id)
				VALUES (now() - interval '$days days', 'token_exchange_used', 1, 'i', 's', 'x', 'azp', '$id')");
		}

		self::MigrateAsMigrator();
		self::assertCount(1, self::audit('kept'));
		self::assertSame([], self::audit('purged'));
	}

	private static function audit(string $tokenId): array
	{
		$rows = self::$db->prepare('SELECT *, host(remote_address) AS remote_address FROM victual_auth.auth_audit WHERE token_id = ?');
		$rows->execute([$tokenId]);

		return $rows->fetchAll(PDO::FETCH_ASSOC);
	}

	// ------------------------------------------------------------------ account links (plan 47 piece 3)

	private const PAGE = '/user/' . self::USER . '/identities';
	private const IDENTITIES = '/api/users/' . self::USER . '/identities';
	private const OTHER_IDENTITIES = '/api/users/9601/identities';
	private const START = '/api/user/identities/start-link';

	/** Gives the user a password, the right to change the own account and no link. */
	private static function linkable(): void
	{
		self::$db->exec('DELETE FROM user_identities');
		self::$db->exec('DELETE FROM oauth_link_requests');
		self::$db->exec('DELETE FROM login_attempts');
		self::$db->prepare('UPDATE users SET password = ? WHERE id = ?')->execute([password_hash(self::PASSWORD, PASSWORD_DEFAULT), self::USER]);
		self::grant('USERS_EDIT_SELF');
		self::provide();
	}

	private static function startLink(?array $body = null, array $env = [], ?string $cookie = 'oauth-session', array $headers = []): array
	{
		return self::send('POST', self::START, $headers, $body ?? ['current_password' => self::PASSWORD], $cookie, $env);
	}

	/** @return array<string, string> The parameters the browser takes to the authorization server */
	private static function started(): array
	{
		$response = self::startLink();
		self::assertSame(200, $response['status'], $response['body'] . $response['errors']);
		[$endpoint, $query] = explode('?', $response['json']['authorization_url'], 2);
		self::assertSame(self::AUTHORIZATION_ENDPOINT, $endpoint);
		parse_str($query, $parameters);

		return $parameters;
	}

	/** The outcome the callback sends the browser to its account page with. */
	private static function answered(array $query, ?string $cookie = 'oauth-session'): string
	{
		$response = self::send('GET', '/oauth/callback?' . http_build_query($query), cookie: $cookie);
		self::assertSame(302, $response['status'], $response['body'] . $response['errors']);
		$page = 'http://localhost' . self::PAGE . '?link=';
		self::assertStringStartsWith($page, $response['headers']['Location'][0]);

		return substr($response['headers']['Location'][0], strlen($page));
	}

	/** @return array<int, array<string, mixed>> */
	private static function links(): array
	{
		return self::$db->query('SELECT issuer, subject, user_id, created_by_user_id FROM user_identities ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
	}

	/** @return array<int, array<string, mixed>> The link events since setUp() */
	private static function linkEvents(): array
	{
		$events = self::$db->query('SELECT event, user_id, issuer, subject, actor_user_id FROM victual_auth.auth_audit ORDER BY id OFFSET ' . self::$auditRows)->fetchAll(PDO::FETCH_ASSOC);

		return array_values(array_filter($events, fn (array $row) => in_array($row['event'], ['link', 'unlink'], true)));
	}

	/** Gate B: the whole flow links the identity and changes nothing else about the account. */
	public function testAUserLinksTheirOwnAccount(): void
	{
		self::linkable();
		$account = fn () => [
			self::$db->query('SELECT to_jsonb(u) FROM users u WHERE id = ' . self::USER)->fetchColumn(),
			self::$db->query('SELECT jsonb_agg(permission_name ORDER BY permission_name) FROM user_permissions_resolved WHERE user_id = ' . self::USER)->fetchColumn(),
			self::$db->query('SELECT jsonb_agg(to_jsonb(k)) FROM api_keys k WHERE user_id = ' . self::USER)->fetchColumn(),
			self::$db->query('SELECT jsonb_agg(session_key ORDER BY id) FROM sessions WHERE user_id = ' . self::USER)->fetchColumn()
		];
		$before = $account();

		$request = self::started();
		self::assertSame(['response_type' => 'code', 'client_id' => 'victual', 'redirect_uri' => self::REDIRECT_URI, 'scope' => 'openid'], array_slice($request, 0, 4));
		self::assertSame('S256', $request['code_challenge_method']);
		self::assertSame('login', $request['prompt'], 'a shared browser may be signed in as somebody else');
		$stored = self::$db->query('SELECT * FROM oauth_link_requests')->fetchAll(PDO::FETCH_ASSOC);
		self::assertCount(1, $stored);
		self::assertStringNotContainsString($request['state'], json_encode($stored), 'only the hash of state is stored');

		self::provide(['body' => ['id_token' => self::idToken($request), 'access_token' => 'unused']]);
		self::assertSame('linked', self::answered(['code' => 'the-code', 'state' => $request['state'], 'iss' => self::ISSUER, 'session_state' => 'x']));

		$post = json_decode(file_get_contents(self::$directory . '/log.post'), true);
		self::assertSame(self::TOKEN_PATH, $post['path']);
		self::assertSame($request['code_challenge'], JWT::urlsafeB64Encode(hash('sha256', $post['fields']['code_verifier'], true)));
		unset($post['fields']['code_verifier']);
		self::assertSame(['grant_type' => 'authorization_code', 'code' => 'the-code', 'redirect_uri' => self::REDIRECT_URI, 'client_id' => 'victual', 'client_secret' => 'the-secret'], $post['fields']);

		self::assertSame([['issuer' => self::ISSUER, 'subject' => 'person-1', 'user_id' => self::USER, 'created_by_user_id' => self::USER]], self::links());
		self::assertSame([['event' => 'link', 'user_id' => self::USER, 'issuer' => self::ISSUER, 'subject' => 'person-1', 'actor_user_id' => self::USER]], self::linkEvents());
		self::assertSame($before, $account(), 'no permission, password, key or session changed');
		self::assertSame(200, self::withToken(self::token(claims: ['sub' => 'person-1']))['status'], 'and a token of that identity acts as the user');

		// The answer counts once, and the same identity can be linked again without effect
		self::assertSame('expired', self::answered(['code' => 'the-code', 'state' => $request['state']]));
		$request = self::started();
		self::provide(['body' => ['id_token' => self::idToken($request)]]);
		self::assertSame('already_linked', self::answered(['code' => 'c', 'state' => $request['state']]));
		self::assertCount(1, self::linkEvents());
	}

	/** An answer counts only in the session that asked, with its state, in time. */
	public function testAnAnswerThatBelongsToNoAttemptLinksNothing(): void
	{
		self::linkable();
		$request = self::started();
		self::provide(['body' => ['id_token' => self::idToken($request)]]);
		$answer = ['code' => 'c', 'state' => $request['state']];

		self::assertSame('expired', self::answered(['code' => 'c', 'state' => 'other']));
		self::assertSame('expired', self::answered(['code' => 'c']));
		self::assertSame('expired', self::answered(['code' => 'c', 'state' => ['x']]));

		// Another session of the same user, then none at all
		self::$db->prepare("INSERT INTO sessions (session_key, user_id, expires) VALUES (?, ?, now() + interval '1 day') ON CONFLICT DO NOTHING")
			->execute([SessionService::HashKey('second-session'), self::USER]);
		self::assertSame('expired', self::answered($answer, 'second-session'));
		$anonymous = self::send('GET', '/oauth/callback?' . http_build_query($answer));
		self::assertSame(302, $anonymous['status']);
		self::assertStringContainsString('/login', $anonymous['headers']['Location'][0]);
		self::assertSame(1, self::Number('SELECT count(*) FROM oauth_link_requests'), 'none of them used the attempt up');

		self::$db->exec("UPDATE oauth_link_requests SET expires_at = now() - interval '1 second'");
		self::assertSame('expired', self::answered($answer));

		// A second start replaces the first
		$first = self::started();
		$second = self::started();
		self::provide(['body' => ['id_token' => self::idToken($second)]]);
		self::assertSame('expired', self::answered(['code' => 'c', 'state' => $first['state']]));
		self::assertSame([], self::links());
		self::assertSame('linked', self::answered(['code' => 'c', 'state' => $second['state']]));

		// Ending the session ends its attempt
		self::startLink(cookie: 'second-session');
		self::$db->prepare('DELETE FROM sessions WHERE session_key = ?')->execute([SessionService::HashKey('second-session')]);
		self::assertSame(0, self::Number('SELECT count(*) FROM oauth_link_requests'));
	}

	/** Whatever is wrong with the answer, nothing is linked and the attempt is over. */
	public function testARefusedAnswerLinksNothing(): void
	{
		self::linkable();
		$claims = [
			'another issuer' => ['iss' => 'https://other.example.test'],
			'another client' => ['aud' => self::AUDIENCE],
			'a further audience' => ['aud' => ['victual', 'other']],
			'another authorized party' => ['azp' => 'victual-mcp'],
			'another attempt' => ['nonce' => 'other'],
			'no nonce' => ['nonce' => null],
			'an access token' => ['typ' => 'Bearer'],
			'expired' => ['exp' => time() - 3600],
			'no expiry' => ['exp' => null],
			'no subject' => ['sub' => null],
			'a subject that is too long' => ['sub' => str_repeat('s', 256)]
		];

		foreach ($claims as $what => $changed)
		{
			$request = self::started();
			self::provide(['body' => ['id_token' => self::idToken($request, $changed)]]);
			self::assertSame('failed', self::answered(['code' => 'c', 'state' => $request['state']]), $what);
		}

		$request = self::started();
		self::provide(['body' => ['id_token' => self::idToken($request, key: 'other')]]);
		self::assertSame('failed', self::answered(['code' => 'c', 'state' => $request['state']]), 'an unknown key');

		foreach ([['body' => ['access_token' => 'x']], ['status' => 400, 'body' => ['error' => 'invalid_grant']]] as $answer)
		{
			$request = self::started();
			self::provide($answer);
			self::assertSame('failed', self::answered(['code' => 'c', 'state' => $request['state']]));
		}

		foreach ([['iss' => 'https://other.example.test', 'code' => 'c'], ['error' => 'server_error'], []] as $answer)
		{
			self::assertSame('failed', self::answered($answer + ['state' => self::started()['state']]));
		}

		self::assertSame('cancelled', self::answered(['error' => 'access_denied', 'state' => self::started()['state']]));
		self::assertSame([], self::links());
		self::assertSame([], self::linkEvents());
		self::assertSame(0, self::Number('SELECT count(*) FROM oauth_link_requests'));
	}

	/** An identity is one user's. */
	public function testAnIdentityOfAnotherUserIsRefused(): void
	{
		self::linkable();
		self::link('person-1', 9601);
		$request = self::started();
		self::provide(['body' => ['id_token' => self::idToken($request)]]);
		self::assertSame('taken', self::answered(['code' => 'c', 'state' => $request['state']]));

		self::grant('USERS_EDIT');
		self::link('person-2', self::USER);
		$response = self::send('POST', self::OTHER_IDENTITIES, body: ['subject' => 'person-2'], cookie: 'oauth-session');
		self::assertSame(400, $response['status']);
		self::assertStringContainsString('already linked to another user', $response['body']);
		self::assertSame([9601, self::USER], array_column(self::links(), 'user_id'));
		self::assertSame([], self::linkEvents());
	}

	/** Starting a link needs the password, the browser session and the right to change the own account. */
	public function testStartingALinkNeedsThePassword(): void
	{
		self::linkable();

		foreach ([[], ['current_password' => 'wrong'], ['current_password' => ['x']], ['current_password_base64' => base64_encode('wrong')]] as $body)
		{
			$response = self::startLink($body);
			self::assertSame(400, $response['status'], json_encode($body));
			self::assertStringContainsString('required to change your account links', $response['json']['error_message']);
		}

		self::assertSame(2, self::Number("SELECT count(*) FROM login_attempts WHERE username = 'token-user'"), 'a wrong password counts as a failed login');
		self::assertSame(200, self::startLink(['current_password_base64' => base64_encode(self::PASSWORD)])['status']);

		self::assertSame(400, self::startLink(cookie: null, headers: ['VICTUAL-API-KEY' => self::$apiKey])['status'], 'an API key has no browser');
		self::assertSame(400, self::startLink(env: ['VICTUAL_OAUTH_CLIENT_SECRET' => ''])['status']);
		self::assertSame(403, self::startLink(headers: ['Origin' => 'https://evil.example.test'])['status']);

		self::$db->exec('DELETE FROM user_permissions WHERE user_id = ' . self::USER);
		self::assertSame(403, self::startLink()['status']);
		self::assertSame(403, self::send('GET', '/oauth/callback', cookie: 'oauth-session')['status']);
	}

	/** Without Keycloak, or with an endpoint a browser may not be sent to, no link is started. */
	public function testStartingALinkWithoutKeycloak(): void
	{
		self::linkable();

		foreach (['http://id.example.test/auth', 'javascript:alert(1)', null] as $endpoint)
		{
			self::provide(discovery: ['authorization_endpoint' => $endpoint]);
			$response = self::startLink();
			self::assertSame(502, $response['status'], $response['body']);
			self::assertStringContainsString('Keycloak could not be reached', $response['body']);
			self::assertStringContainsString('authorization_endpoint', $response['errors']);
		}

		self::provide(discovery: ['issuer' => 'https://other.example.test']);
		self::assertSame(502, self::startLink()['status']);
		self::assertSame(0, self::Number('SELECT count(*) FROM oauth_link_requests'));
	}

	/** Gate B: the link is what a token is resolved through, so removing it counts from the next request on. */
	public function testAUserUnlinksTheirOwnAccount(): void
	{
		self::linkable();
		self::link('subject-1', self::USER);
		$token = self::token();
		self::assertSame(200, self::withToken($token)['status']);

		$list = self::send('GET', self::IDENTITIES, cookie: 'oauth-session');
		self::assertSame(200, $list['status'], $list['body']);
		self::assertSame(['subject-1'], array_column($list['json'], 'subject'));
		$path = self::IDENTITIES . '/' . $list['json'][0]['id'] . '/unlink';

		self::assertSame(400, self::send('POST', $path, cookie: 'oauth-session')['status']);
		self::assertSame(400, self::send('POST', $path, body: ['current_password' => 'wrong'], cookie: 'oauth-session')['status']);
		self::assertSame(200, self::withToken($token)['status']);

		$response = self::send('POST', $path, body: ['current_password' => self::PASSWORD], cookie: 'oauth-session');
		self::assertSame(204, $response['status'], $response['body']);
		self::assertSame(401, self::withToken($token)['status']);
		self::assertSame('unlink', self::$db->query('SELECT event FROM victual_auth.auth_audit ORDER BY id DESC LIMIT 1')->fetchColumn());
		self::assertSame(404, self::send('POST', $path, body: ['current_password' => self::PASSWORD], cookie: 'oauth-session')['status']);
	}

	/** An administrator links and unlinks an account they may administer, by its subject and without a password. */
	public function testAnAdministratorLinksAnotherAccount(): void
	{
		self::linkable();
		$link = fn (mixed $subject, string $path = self::OTHER_IDENTITIES) => self::send('POST', $path, body: ['subject' => $subject], cookie: 'oauth-session')['status'];

		self::assertSame(403, $link('person-9'), 'USERS_READ is not enough');
		self::grant('USERS_EDIT');
		self::assertSame(204, $link('person-9'));
		self::assertSame(204, $link('person-9'), 'again changes nothing');
		self::assertSame([['issuer' => self::ISSUER, 'subject' => 'person-9', 'user_id' => 9601, 'created_by_user_id' => self::USER]], self::links());

		foreach (['', ' ', "a\n", 'a b', str_repeat('s', 256), 'é', ['x'], null] as $subject)
		{
			self::assertSame(400, $link($subject), json_encode($subject));
		}

		self::assertSame(400, $link('person-9', self::IDENTITIES), 'the own account is linked by signing in');
		self::assertSame(404, $link('person-9', '/api/users/987654/identities'));

		$id = self::Number('SELECT id FROM user_identities');
		self::assertSame(404, self::send('POST', self::IDENTITIES . '/' . $id . '/unlink', body: ['current_password' => self::PASSWORD], cookie: 'oauth-session')['status'], 'under another user');

		// ADR-0014: not somebody who holds more
		self::$db->exec("INSERT INTO user_permissions (user_id, permission_id) SELECT 9601, id FROM permission_hierarchy WHERE name = 'ADMIN'");
		self::assertSame(403, $link('person-10'));
		self::assertSame(403, self::send('GET', self::OTHER_IDENTITIES, cookie: 'oauth-session')['status']);
		self::assertSame(403, self::send('POST', self::OTHER_IDENTITIES . '/' . $id . '/unlink', cookie: 'oauth-session')['status']);
		self::$db->exec('DELETE FROM user_permissions WHERE user_id = 9601');

		self::assertSame(204, self::send('POST', self::OTHER_IDENTITIES . '/' . $id . '/unlink', cookie: 'oauth-session')['status']);
		self::assertSame([], self::links());
		self::assertSame([['link', self::USER, 9601], ['unlink', self::USER, 9601]], array_map(fn ($row) => [$row['event'], $row['actor_user_id'], $row['user_id']], self::linkEvents()));
	}

	/** A token manages no links, whatever its scopes. */
	public function testATokenReachesNoLink(): void
	{
		self::grant('USERS_EDIT', 'USERS_EDIT_SELF');

		foreach ([['GET', self::IDENTITIES], ['POST', self::OTHER_IDENTITIES], ['POST', self::IDENTITIES . '/1/unlink'], ['POST', self::START]] as [$method, $path])
		{
			$response = self::withToken(self::token(self::ALL_SCOPES), $method, $path, $method === 'POST' ? ['subject' => 'x'] : null);
			self::assertSame(403, $response['status'], $path);
			self::assertStringContainsString('not available to an access token', $response['body'], $path);
		}
	}

	/** The page offers what the API would accept. */
	public function testTheLinkedAccountsPage(): void
	{
		self::linkable();
		self::link('subject-1', self::USER);
		self::link('old-subject', self::USER, 'https://old.example.test');
		$page = fn (string $path = self::PAGE, array $env = []) => self::send('GET', $path, cookie: 'oauth-session', env: $env);

		$own = $page();
		self::assertSame(200, $own['status'], $own['errors']);
		self::assertStringContainsString('subject-1', $own['body']);
		self::assertStringContainsString('Not in use: from https://old.example.test', $own['body']);
		self::assertStringContainsString('id="current_password"', $own['body']);
		self::assertStringContainsString('id="link-identity-button"', $own['body']);
		self::assertStringNotContainsString('id="subject"', $own['body']);
		self::assertStringNotContainsString('id="link-identity-button"', $page(env: ['VICTUAL_OAUTH_CLIENT_SECRET' => ''])['body']);

		foreach (['linked' => 'was linked.', 'already_linked' => 'linked already', 'taken' => 'linked to another user', 'cancelled' => 'was cancelled', 'expired' => 'no longer valid', 'failed' => 'could not be linked'] as $outcome => $message)
		{
			self::assertStringContainsString($message, $page(self::PAGE . '?link=' . $outcome)['body']);
		}
		self::assertStringNotContainsString('<script>x', $page(self::PAGE . '?link=' . urlencode('<script>x'))['body']);

		self::assertSame(403, $page('/user/9601/identities')['status']);
		self::grant('USERS_EDIT');
		$other = $page('/user/9601/identities');
		self::assertStringContainsString('id="subject"', $other['body']);
		self::assertStringNotContainsString('id="current_password"', $other['body']);
		self::assertStringContainsString('/user/9601/identities', $page('/user/9601')['body']);
		self::assertStringContainsString(self::PAGE, $page('/user/' . self::USER)['body']);
		self::assertSame(404, $page('/user/new/identities')['status']);
		self::assertSame(404, $page('/user/987654/identities')['status']);
	}

	/** Gate B: whoever holds ADMIN logs in with their password while Keycloak is stopped. */
	public function testAdministratorsLogInWithoutKeycloak(): void
	{
		self::$db->exec("INSERT INTO user_permissions (user_id, permission_id) SELECT u.id, p.id FROM users u, permission_hierarchy p WHERE u.id IN (1, " . self::USER . ") AND p.name = 'ADMIN' ON CONFLICT DO NOTHING");
		self::$db->prepare('UPDATE users SET password = ?, must_change_password = 0 WHERE id IN (1, ?)')->execute([password_hash(self::PASSWORD, PASSWORD_DEFAULT), self::USER]);
		$sessions = self::Number('SELECT count(*) FROM sessions');

		foreach (self::$db->query('SELECT username FROM users WHERE id IN (1, ' . self::USER . ')')->fetchAll(PDO::FETCH_COLUMN) as $i => $username)
		{
			$response = self::send('POST', '/login', body: ['username' => $username, 'password' => self::PASSWORD], env: ['VICTUAL_OAUTH_DISCOVERY_URL' => 'http://127.0.0.1:1/']);
			self::assertStringEndsNotWith('invalid=true', $response['headers']['Location'][0], $username);
			self::assertSame($sessions + $i + 1, self::Number('SELECT count(*) FROM sessions'), $username);
		}
		self::assertSame(1, $i);
	}

	/** Without an issuer there are no links to manage. */
	public function testWithoutAnIssuerThereAreNoLinkRoutes(): void
	{
		self::linkable();
		self::grant('USERS_EDIT');
		$classic = array_fill_keys([...array_keys(self::configuration())], '');

		foreach ([['GET', self::PAGE], ['GET', '/oauth/callback'], ['GET', self::IDENTITIES], ['POST', self::OTHER_IDENTITIES], ['POST', self::IDENTITIES . '/1/unlink'], ['POST', self::START]] as [$method, $path])
		{
			self::assertSame(404, self::send($method, $path, body: $method === 'POST' ? ['subject' => 'x'] : null, cookie: 'oauth-session', env: $classic)['status'], $path);
		}

		self::assertStringNotContainsString('/identities', self::send('GET', '/user/' . self::USER, cookie: 'oauth-session', env: $classic)['body']);
	}
	public function testLabelScopesPermitResourceReadsOnly(): void
	{
		$path = '/api/labels/resolve/{code}';
		foreach ([OAuthScopes::READ_BASE, OAuthScopes::READ_ALL] as $scope)
		{
			$permissions = OAuthScopes::PermissionsOf([$scope], $path);
			self::assertSame([], array_diff(['LOCATIONS_READ', 'PRODUCTS_READ', 'STOCK_ENTRIES_READ', 'RECIPES_READ', 'CHORES_READ', 'BATTERIES_READ'], $permissions));
			self::assertCount(6, $permissions);
		}
		self::assertSame([], OAuthScopes::PermissionsOf([OAuthScopes::READ_MEDICATIONS], $path));
		self::createStockProduct();
		self::grant('LABELS_PRINT', 'LABEL_ASSETS_READ');
		$token = self::token(self::ALL_SCOPES);
		self::assertSame(200, self::withToken($token, 'GET', '/api/labels/product/9650/context')['status']);
		self::assertSame(403, self::withToken($token, 'GET', '/api/labels/assets')['status']);
		self::assertSame(403, self::withToken($token, 'POST', '/api/labels/product/9650/print', [])['status']);
		foreach (['add' => ['amount' => 1, 'transaction_type' => 'purchase'], 'inventory' => ['new_amount' => 1]] as $route => $body)
		{
			$response = self::send('POST', "/api/stock/products/9650/$route", ['Authorization' => 'Bearer ' . $token],
				$body + ['stock_label_type' => '2'], env: ['VICTUAL_FEATURE_FLAG_LABELS' => '1', 'VICTUAL_FILE_STORAGE' => 'database']);
			self::assertSame(403, $response['status'], $response['body']);
		}
	}

}
