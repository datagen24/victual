<?php

namespace Victual\Middleware\Auth;

use DI\Container;
use Victual\Controllers\Users\User;
use Victual\Services\ApiKeyService;
use Victual\Services\Database\PrincipalReference;
use Victual\Services\UsersService;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Routing\RouteContext;

/**
 * Recognises a request by an API key, against the keys ApiKeyService manages.
 *
 * The key is read from the configured header (default VICTUAL-API-KEY) and matched against
 * the user-issued key types, regular and MCP (issue #208); the key that matched is recorded
 * on ApiKeyService as the acting key. Also - on the
 * calendar iCal route only - from the "secret" query parameter, checked against
 * special-purpose calendar keys. That second path exists because a calendar application
 * subscribing to the feed cannot set a custom header, and it is scoped to one route and
 * one key type for the same reason.
 *
 * A regular key is stored as a SHA-256 hash, so the lookup hashes what arrives rather than
 * comparing it; a calendar key is stored as issued, because the sharing dialog has to be
 * able to hand its URL back. ApiKeyService::StoredValueOf() is where that distinction and
 * its reasoning live.
 *
 * It resolves that route itself rather than being told, which is sweep finding S17's fix:
 * the branch used to read a RouteName field that only BaseAuthMiddleware::__invoke() ever
 * set, and the instance doing the reading was constructed by another middleware and never
 * invoked - so the field was null, the branch was unreachable and every sharing link
 * answered 401.
 */
class ApiKeyAuthenticator extends Authenticator
{
	public const LABEL_ROUTE_KEY_TYPES = \Victual\Services\Labels\LabelWorkerAuthorization::ROUTE_KEY_TYPES;

	public function AuthenticateLabelWorker(Request $request): ?array
	{
		$route = RouteContext::fromRequest($request)->getRoute()?->getName();
		if ($route === null || !isset(self::LABEL_ROUTE_KEY_TYPES[$route]) || $route === 'labels-pair') return null;
		$key = $request->getHeaderLine($this->ApiKeyHeaderName);
		if ($key === '') return null;
		$service = new \Victual\Services\Labels\LabelWorkerCredentialService(
			\Victual\Services\DatabaseService::GetInstance()->GetDbConnectionRaw());
		foreach (self::LABEL_ROUTE_KEY_TYPES[$route] as $type)
		{
			$identity = $service->Authenticate($key, $route === 'labels-rotate', $type);
			if ($identity !== null)
			{
				return $identity;
			}
		}
		return null;
	}

	public function __construct(Container $container)
	{
		parent::__construct($container);
		$this->ApiKeyHeaderName = $this->AppContainer->get('ApiKeyHeaderName');
	}

	/** @var string Name of the header carrying the API key */
	private readonly string $ApiKeyHeaderName;

	/**
	 * @return mixed|null The user owning the key, or null when the request carries no
	 *                    valid one
	 */
	public function Authenticate(Request $request)
	{
		$apiKeyService = ApiKeyService::GetInstance();

		$headerKey = $request->getHeaderLine($this->ApiKeyHeaderName);

		if ($headerKey !== '')
		{
			$apiKeyRow = $apiKeyService->FindValidApiKey($headerKey, $this->AcceptedHeaderKeyTypes($request));

			if ($apiKeyRow !== null)
			{
				$user = UsersService::GetInstance()->FindUser((int)$apiKeyRow->user_id);
				if ($user === null)
				{
					return null;
				}

				$apiKeyService->SetActingApiKey($apiKeyRow);
				if ($apiKeyService->ActingKeyIsScoped())
				{
					// The service already expanded the selected grants. An empty scope allows nothing.
					User::LimitCredentialTo($apiKeyService->ActingKeyPermissions(), false);
				}
				$this->Principal = PrincipalReference::ApiKey((int)$apiKeyRow->id);

				return $user;
			}
		}

		$calendarKey = $this->CalendarSharingSecret($request);

		$calendarKeyRow = $calendarKey === null ? null : $apiKeyService->FindValidApiKey($calendarKey, [ApiKeyService::API_KEY_TYPE_SPECIAL_PURPOSE_CALENDAR_ICAL]);

		if ($calendarKeyRow !== null)
		{
			$this->Principal = PrincipalReference::Service((int)$calendarKeyRow->service_credential_id);

			// Keep the calendar's subject for event visibility and settings. The
			// service has no access to any other permission the subject holds.
			$apiKeyService->SetActingApiKey($calendarKeyRow);
			User::LimitCredentialTo(json_decode($calendarKeyRow->calendar_reads, true, flags: JSON_THROW_ON_ERROR), false);
			return UsersService::GetInstance()->FindUser((int)$calendarKeyRow->user_id);
		}

		return null;
	}

	/**
	 * The key types a header key may have on this request: the user-issued types, narrowed
	 * to one by ApiKeyService::EXPECTED_KEY_TYPE_HEADER when the caller sends it. A value
	 * that is not a user-issued type narrows to nothing, so the request is not recognised -
	 * the header can only ever take authority away.
	 *
	 * @return string[]
	 */
	private function AcceptedHeaderKeyTypes(Request $request): array
	{
		$expected = trim($request->getHeaderLine(ApiKeyService::EXPECTED_KEY_TYPE_HEADER));

		if ($expected === '')
		{
			return ApiKeyService::USER_ISSUED_KEY_TYPES;
		}

		return in_array($expected, ApiKeyService::USER_ISSUED_KEY_TYPES, true) ? [$expected] : [];
	}

	/**
	 * The "secret" query parameter, but only on the calendar iCal route.
	 *
	 * @return string|null
	 */
	private function CalendarSharingSecret(Request $request): ?string
	{
		$route = RouteContext::fromRequest($request)->getRoute();

		if ($route === null || $route->getName() !== 'calendar-ical')
		{
			return null;
		}

		$secret = $request->getQueryParams()['secret'] ?? null;

		return (is_string($secret) && $secret !== '') ? $secret : null;
	}
}
