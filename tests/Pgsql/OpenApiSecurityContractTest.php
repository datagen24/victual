<?php

namespace Victual\Tests\Pgsql;

use Opis\JsonSchema\Validator;
use PHPUnit\Framework\TestCase;
use ReflectionClassConstant;
use Victual\Middleware\Auth\BaseAuthMiddleware;
use Victual\Middleware\PathParameterMiddleware;
use Victual\Services\ApiKeyService;
use Victual\Services\Labels\LabelWorkerAuthorization;
use Victual\Services\OAuth\OAuthScopes;
use Victual\Services\SessionService;
use Victual\Tests\Support\RouteInventory;

/**
 * Issue #803: the authentication the document advertises is the authentication the
 * middleware enforces. The document used to offer a general query-string API key that no
 * middleware reads, and it declared one scheme where the application accepts a session
 * cookie, a calendar secret and three label credential classes.
 *
 * The runtime is the invariant (ADR-0005), so every assertion reads the runtime side from
 * the code - the session cookie constant, the label route table, the route inventory, the
 * header name app.php defines - and compares the document to it. No database is needed.
 */
class OpenApiSecurityContractTest extends TestCase
{
	/** Label route names that are not worker/renderer operations are not in ROUTE_KEY_TYPES. */
	private const LABEL_SCHEMES = [
		ApiKeyService::API_KEY_TYPE_LABEL_WORKER => 'LabelWorkerKeyAuth',
		ApiKeyService::API_KEY_TYPE_LABEL_VERIFIER => 'LabelVerifierKeyAuth',
		ApiKeyService::API_KEY_TYPE_LABEL_RENDERER => 'LabelRendererKeyAuth',
	];

	private static array $document;

	public static function setUpBeforeClass(): void
	{
		self::$document = json_decode(file_get_contents(VICTUAL_ROOT_PATH . '/victual.openapi.json'), true, flags: JSON_THROW_ON_ERROR);
	}

	private static function schemes(): array
	{
		return self::$document['components']['securitySchemes'];
	}

	/** @return array<string,array> "METHOD /path" => operation object */
	private static function operations(): array
	{
		$operations = [];
		foreach (self::$document['paths'] as $path => $item)
		{
			foreach ($item as $method => $operation)
			{
				if (in_array($method, ['get', 'put', 'post', 'delete', 'options', 'head', 'patch', 'trace'], true))
				{
					$operations[strtoupper($method) . ' ' . $path] = $operation;
				}
			}
		}
		return $operations;
	}

	/** @return string[] scheme names an operation's own security alternatives reference */
	private static function referencedBy(array $operation): array
	{
		$names = [];
		foreach ($operation['security'] ?? [] as $requirement)
		{
			array_push($names, ...array_keys($requirement));
		}
		return $names;
	}

	/**
	 * app.php defines the header name inside a closure, so the only way to read it without
	 * booting the application is to read the definition itself.
	 */
	private static function apiKeyHeaderName(): string
	{
		$source = file_get_contents(VICTUAL_ROOT_PATH . '/app.php');
		self::assertSame(1, preg_match("/set\\('ApiKeyHeaderName',\\s*function\\s*\\([^)]*\\)\\s*\\{\\s*return '([^']+)';/", $source, $m),
			'app.php no longer defines ApiKeyHeaderName as a literal; update this test to read it');
		return $m[1];
	}

	public function testTheSessionCookieSchemeNamesTheCookieTheApplicationSets(): void
	{
		$scheme = self::schemes()['SessionCookieAuth'] ?? null;
		self::assertNotNull($scheme, 'SessionCookieAuth is not declared');
		self::assertSame('apiKey', $scheme['type']);
		self::assertSame('cookie', $scheme['in']);
		self::assertSame(SessionService::SESSION_COOKIE_NAME, $scheme['name']);
	}

	public function testTheApiKeySchemeNamesTheHeaderTheApplicationReads(): void
	{
		$scheme = self::schemes()['ApiKeyAuth'];
		self::assertSame('header', $scheme['in']);
		self::assertSame(self::apiKeyHeaderName(), $scheme['name']);
		foreach (['LabelWorkerKeyAuth', 'LabelVerifierKeyAuth', 'LabelRendererKeyAuth'] as $name)
		{
			self::assertSame('header', self::schemes()[$name]['in'] ?? null, $name);
			self::assertSame(self::apiKeyHeaderName(), self::schemes()[$name]['name'] ?? null, $name);
		}
	}

	public function testTheOnlyQuerySchemeIsTheCalendarSecretOnTheCalendarFeed(): void
	{
		$query = array_keys(array_filter(self::schemes(), fn (array $s) => ($s['in'] ?? null) === 'query'));
		self::assertSame(['CalendarSecretAuth'], $query, 'no credential but the calendar secret is read from the query string');
		self::assertSame('secret', self::schemes()['CalendarSecretAuth']['name']);

		$users = [];
		foreach (self::operations() as $key => $operation)
		{
			if (in_array('CalendarSecretAuth', self::referencedBy($operation), true))
			{
				$users[] = $key;
			}
		}
		self::assertSame(['GET /calendar/ical'], $users);
		self::assertNotContains('CalendarSecretAuth', array_merge(...array_map(array_keys(...), self::$document['security'])), 'the secret is not a document-wide alternative');
	}

	public function testTheDescriptionDoesNotAdvertiseAQueryParameterApiKey(): void
	{
		$description = self::$document['info']['description'];
		self::assertStringNotContainsString('same named query parameter', $description);
		self::assertDoesNotMatchRegularExpression('/VICTUAL-API-KEY\*?\s+(or|as|in)\s+(a|the|same)[^.]*query/i', $description);
		self::assertStringContainsString('never accepted in the query string', $description);
		self::assertStringContainsString(SessionService::SESSION_COOKIE_NAME, $description);
		self::assertStringContainsString('PlaceHolderManageApiKeysUrl', $description, 'OpenApiController substitutes this placeholder');
	}

	public function testTheDocumentWideSecurityOffersTheHeaderKeyTheSessionAndTheAccessToken(): void
	{
		self::assertSame([['ApiKeyAuth' => []], ['SessionCookieAuth' => []], ['AccessTokenAuth' => []]], self::$document['security']);
		foreach (['AccessTokenAuth', 'ServiceAccessTokenAuth'] as $scheme)
		{
			self::assertSame(['http', 'bearer'], [self::schemes()[$scheme]['type'], self::schemes()[$scheme]['scheme']]);
		}
	}

	public function testUserCredentialsMatchTheScopeTableAndSessionRequirement(): void
	{
		$operations = self::operations();
		foreach (RouteInventory::Api() as $route)
		{
			if ($route->RouteName !== null && isset(LabelWorkerAuthorization::ROUTE_KEY_TYPES[$route->RouteName]))
			{
				// The dedicated worker branch runs before user authentication.
				continue;
			}

			$key = $route->Method . ' ' . PathParameterMiddleware::StripFastRouteConstraints($route->SpecPath());
			$expected = $key === 'GET /calendar/ical' ? [['CalendarSecretAuth' => []]] : [];
			if ($key !== 'POST /user/identities/start-link')
			{
				$expected[] = ['ApiKeyAuth' => []];
			}
			$expected[] = ['SessionCookieAuth' => []];

			// One OpenAPI operation covers every entity. A token is an alternative if
			// any entity admits it, including the allow-listed generic writes.
			$entities = str_contains($route->Path, '{entity}')
				? self::$document['components']['schemas']['ExposedEntity']['enum']
				: [null];
			$delegated = $service = false;
			foreach ($entities as $entity)
			{
				$delegated = $delegated || OAuthScopes::Requirements($route->Method, $route->Path, $entity) !== null;
				$service = $service || OAuthScopes::AllowsServiceRead($route->Method, $route->Path, $entity);
			}
			if ($delegated)
			{
				$expected[] = ['AccessTokenAuth' => []];
			}
			if ($service)
			{
				$expected[] = ['ServiceAccessTokenAuth' => []];
			}

			self::assertArrayHasKey($key, $operations);
			self::assertSame($expected, $operations[$key]['security'] ?? self::$document['security'], $key);
		}
	}

	public function testStartingAnIdentityLinkRequiresEitherPasswordForm(): void
	{
		$body = self::operations()['POST /user/identities/start-link']['requestBody'];
		self::assertTrue($body['required']);
		$schema = json_decode(json_encode($body['content']['application/json']['schema']));
		// Swift's generator drops a required field absent from its own branch.
		foreach ($schema->anyOf as $variant)
		{
			foreach ($variant->required as $field)
			{
				self::assertSame('string', $variant->properties->$field->type ?? null, $field);
			}
		}
		$validator = new Validator();
		$plain = ['current_password' => 'password'];
		$encoded = ['current_password_base64' => base64_encode('password')];
		foreach ([$plain, $encoded, $plain + $encoded, ['current_password' => ''] + $encoded] as $valid)
		{
			self::assertTrue($validator->validate((object)$valid, $schema)->isValid(), json_encode($valid));
		}
		foreach ([[], ['current_password' => ''], ['current_password' => ['password']], ['current_password_base64' => ''] + $plain] as $invalid)
		{
			self::assertFalse($validator->validate((object)$invalid, $schema)->isValid(), json_encode($invalid));
		}
	}

	public function testAuthenticationChallengesAndSigningKeyOutagesAreDocumented(): void
	{
		$components = self::$document['components'];
		self::assertSame('string', $components['headers']['BearerChallenge']['schema']['type']);
		foreach (self::operations() as $key => $operation)
		{
			// Mixed credentials are rejected before the public pairing and worker branches.
			$statuses = $key === 'POST /labels/pair' ? [400] : [400, 401];
			$security = $operation['security'] ?? self::$document['security'];
			if (in_array(['AccessTokenAuth' => []], $security, true) && !in_array('/api' . explode(' ', $key, 2)[1], OAuthScopes::READS_WITHOUT_SCOPE, true))
			{
				$statuses[] = 403;
			}
			foreach ($statuses as $status)
			{
				$response = $operation['responses'][$status];
				if (isset($response['$ref']))
				{
					$response = $components['responses'][basename($response['$ref'])];
				}
				self::assertSame('#/components/headers/BearerChallenge', $response['headers']['WWW-Authenticate']['$ref'] ?? null, "$key $status");
				self::assertArrayHasKey('application/json', $response['content'], "$key $status");
			}
		}

		$unavailable = $components['responses']['SchemaUnavailable'];
		self::assertSame(60, $unavailable['headers']['Retry-After']['schema']['const']);
		self::assertSame('#/components/schemas/ApiError', $unavailable['content']['application/json']['schema']['$ref']);
		self::assertSame('string', $unavailable['content']['text/plain']['schema']['type']);
	}

	public function testEveryReferencedSchemeIsDeclared(): void
	{
		$referenced = [];
		foreach (self::$document['security'] as $requirement)
		{
			array_push($referenced, ...array_keys($requirement));
		}
		foreach (self::operations() as $operation)
		{
			array_push($referenced, ...self::referencedBy($operation));
		}
		foreach (array_unique($referenced) as $name)
		{
			self::assertArrayHasKey($name, self::schemes(), "$name is referenced but not declared");
		}
	}

	public function testTheCalendarFeedOffersTheSecretAndTheDocumentWideCredentials(): void
	{
		self::assertSame(
			[['CalendarSecretAuth' => []], ['ApiKeyAuth' => []], ['SessionCookieAuth' => []], ['AccessTokenAuth' => []]],
			self::operations()['GET /calendar/ical']['security'] ?? null
		);
		self::assertSame([['ApiKeyAuth' => []], ['SessionCookieAuth' => []]], self::operations()['GET /calendar/ical/sharing-link']['security']);
	}

	public function testLabelSchemesAreOnExactlyTheOperationsTheMiddlewareGuardsWithThem(): void
	{
		$spec = [];
		foreach (RouteInventory::Api() as $operation)
		{
			$spec[$operation->RouteName ?? ''] = strtoupper($operation->Method) . ' ' . $operation->SpecPath();
		}

		$expected = [];
		foreach (LabelWorkerAuthorization::ROUTE_KEY_TYPES as $route => $types)
		{
			if ($route === 'labels-pair')
			{
				continue;
			}
			self::assertArrayHasKey($route, $spec, "route $route is not registered");
			$expected[$spec[$route]] = array_map(fn (string $t) => self::LABEL_SCHEMES[$t], $types);
			if (isset(LabelWorkerAuthorization::ROUTE_LEAVES[$route]))
			{
				$expected[$spec[$route]][] = 'ServiceAccessTokenAuth';
			}
		}
		self::assertNotEmpty($expected);

		$actual = [];
		foreach (self::operations() as $key => $operation)
		{
			$labelSchemes = array_values(array_filter(self::referencedBy($operation), fn (string $n) => str_starts_with($n, 'Label')));
			if ($labelSchemes !== [])
			{
				$actual[$key] = self::referencedBy($operation);
			}
		}

		ksort($expected);
		ksort($actual);
		self::assertSame($expected, $actual);

		foreach ($expected as $key => $schemes)
		{
			$requirements = self::operations()[$key]['security'];
			self::assertCount(count($schemes), $requirements, "$key: one alternative per accepted key type");
			self::assertSame([], array_diff(self::referencedBy(self::operations()[$key]), $schemes), "$key offers only its worker credentials");
		}
	}

	public function testTheApiKeyDescriptionNamesEveryGetOperationAReadOnlyKeyIsRefusedOn(): void
	{
		$routes = (new ReflectionClassConstant(BaseAuthMiddleware::class, 'WRITING_GET_ROUTES'))->getValue();
		self::assertNotEmpty($routes);
		$description = self::schemes()['ApiKeyAuth']['description'];
		foreach ($routes as $route)
		{
			self::assertStringContainsString('GET ' . substr($route, strlen('/api')), $description, "$route refuses read-only keys but ApiKeyAuth does not say so");
		}
	}

	public function testPairingStaysPublic(): void
	{
		self::assertSame([], self::operations()['POST /labels/pair']['security'] ?? null);
	}

	public function testTheArtifactImagePreviewIsAnOrdinaryUserOperation(): void
	{
		$image = null;
		foreach (RouteInventory::Api() as $operation)
		{
			if ($operation->RouteName === 'label-artifact-image')
			{
				$image = $operation;
			}
		}
		self::assertNotNull($image);
		self::assertArrayNotHasKey($image->RouteName, LabelWorkerAuthorization::ROUTE_KEY_TYPES);
		self::assertArrayNotHasKey('security', self::operations()['GET ' . $image->SpecPath()]);
	}
}
