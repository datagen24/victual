<?php

namespace Victual\Middleware\Auth;

use Victual\Controllers\LoginController;
use Victual\Helpers\JsonBody;
use Victual\Middleware\BaseMiddleware;
use Victual\Services\ApiKeyService;
use Victual\Services\Database\PrincipalReference;
use Victual\Services\DatabaseService;
use Victual\Services\Labels\LabelWorkerAuthorization;
use Victual\Services\OAuth\LoginFlow;
use Victual\Services\OAuth\ServiceAccessTokens;
use Victual\Services\OAuth\SigningKeysUnavailableException;
use Victual\Services\OAuth\OAuthSettings;
use Victual\Services\SessionService;
use Victual\Services\UsersService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;
use Slim\Exception\HttpForbiddenException;
use Slim\Routing\RouteContext;

/**
 * Base class for all authentication middlewares (the concrete class is selected
 * via the VICTUAL_AUTH_CLASS setting). Handles the common flow: public routes
 * (root/login/pairing/client registration - root still identifies the caller when it can), authentication-less modes
 * (dev/demo/prerelease, embedded install, DISABLE_AUTH) and, otherwise, delegating to
 * AuthenticateRequest().
 * On success the VICTUAL_AUTHENTICATED / VICTUAL_USER_* constants are defined;
 * on failure API routes get a 401 response and other routes a redirect to /login.
 *
 * An OAuth access token is handled here for every subclass (AccessTokenAuthentication), because
 * a request that carries one is decided by it alone.
 *
 * What a subclass supplies is which Authenticator objects recognise a request, and in
 * what order. It does not supply another middleware: the middlewares used to construct
 * each other and call AuthenticateRequest() across instances, which left half the
 * constructed object's state unset and made one branch of the API key path unreachable
 * (sweep finding S17). Plan 15-C1 is why that is gone.
 */
abstract class BaseAuthMiddleware extends BaseMiddleware
{
	/** @var bool True when the request addresses the JSON API rather than a rendered page */
	protected bool $IsApiRoute = false;

	/**
	 * @var bool True when the request was recognised by a credential the browser attaches
	 * on its own - a session cookie, or a header a reverse proxy adds - rather than by an
	 * API key the caller had to put there. Set by the subclass that did the recognising;
	 * read by the Origin check below.
	 */
	protected bool $AuthenticatedByCookie = false;

	/** The stored credential the request was recognised by; see RecogniseBy(). */
	private ?PrincipalReference $Principal = null;

	/**
	 * Authenticates the request as described in the class docblock and
	 * either passes it on to the next handler or short-circuits with a
	 * 401 / login redirect response.
	 */
	public function __invoke(Request $request, RequestHandler $handler): Response
	{
		$routeContext = RouteContext::fromRequest($request);
		$route = $routeContext->getRoute();
		$routeName = $route === null ? null : $route->getName();
		$this->IsApiRoute = IsApiRoutePath($request->getUri()->getPath());
		$accessToken = $this->IsApiRoute ? AccessTokenAuthentication::TokenOf($request) : null;

		$calendarSecret = $routeName === 'calendar-ical' && isset($request->getQueryParams()['secret']);
		if ($accessToken !== null && ($calendarSecret || $request->hasHeader($this->AppContainer->get('ApiKeyHeaderName'))))
		{
			return AccessTokenAuthentication::TwoCredentials($this->ResponseFactory);
		}

		// Worker routes never inherit browser/admin authentication or development bypasses.
		if ($routeName !== null && isset(ApiKeyAuthenticator::LABEL_ROUTE_KEY_TYPES[$routeName]) && $routeName !== 'labels-pair')
		{
			$rotation = $routeName === 'labels-rotate';
			try
			{
				$worker = $accessToken === null
					? (new ApiKeyAuthenticator($this->AppContainer))->AuthenticateLabelWorker($request)
					: ($rotation ? null : ServiceAccessTokens::LabelWorker($accessToken));
			}
			catch (SigningKeysUnavailableException $ex)
			{
				return JsonBody::WriteRefusal($this->ResponseFactory->createResponse(503), ['error_message' => $ex->getMessage()])
					->withHeader('Retry-After', '60');
			}

			if ($worker === null || (!$rotation && !LabelWorkerAuthorization::Allows($routeName, $worker['leaves'])))
			{
				$response = JsonBody::WriteRefusal($this->ResponseFactory->createResponse(401), ['error_message' => 'Unauthorized']);
				return $accessToken === null ? $response : $response->withHeader('WWW-Authenticate', OAuthSettings::Challenge());
			}

			// Rotation can recover an expired static key. It grants no authority to perform work.
			define('VICTUAL_AUTHENTICATED', true);
			DatabaseService::GetInstance()->SetPrincipal($rotation ? null : PrincipalReference::Service((int)$worker['service_credential_id']));
			return $handler->handle($request->withAttribute('label_worker_id', (int)$worker['worker_id']));
		}

		if ($routeName === 'root')
		{
			// Public, but not anonymous-only: a login lands here (LoginController redirects
			// to /), and Root() chooses the entry page by what the caller may view, which
			// needs to know who that is. So the caller is identified when they can be, and
			// an unidentified one simply is not - Root() then redirects by feature flag
			// alone, as upstream does, and the page it names sends them to /login.
			//
			// The modes that fix a user up front (dev, demo, prerelease, embedded,
			// DISABLE_AUTH) have already defined VICTUAL_USER_ID, and Root() may generate the
			// demo data as that user.
			$user = null;

			if (self::HasDefaultUser())
			{
				$this->ActAsDefaultUser();
			}
			elseif (!defined('VICTUAL_USER_ID'))
			{
				$user = $this->AuthenticateEnabledUser($request);
			}

			if ($user === null)
			{
				define('VICTUAL_AUTHENTICATED', false);
			}
			else
			{
				$this->DefineUserContext($user, $this->RecognisedPrincipal());
			}

			return $handler->handle($request);
		}

		// Keycloak sends the browser back to one address, and only the answer to a login attempt of
		// this browser is for somebody who is not logged in yet. Any other belongs to an account link.
		$isLoginAnswer = $routeName === 'oauth-callback' && LoginController::AttemptOf($request) !== null;

		if (in_array($routeName, ['login', 'oauth-login', 'labels-pair', 'oauth-register'], true) || $isLoginAnswer)
		{
			// Login, label pairing and client registration are public/unauthenticated

			define('VICTUAL_AUTHENTICATED', false);
			return $handler->handle($request);
		}

		if (self::HasDefaultUser())
		{
			// These modes use default user context (without authentication) only

			$user = $this->ActAsDefaultUser();

			define('VICTUAL_AUTHENTICATED', true);
			define('VICTUAL_USER_USERNAME', $user->username);
			define('VICTUAL_USER_PICTURE_FILE_NAME', $user->picture_file_name);
			self::SyncDatabaseUserContext();

			return $handler->handle($request);
		}
		else
		{
			// Normal authentication flow (up to specific middleware implementation)

			if ($accessToken !== null)
			{
				// Never a fall back to a cookie or a key: a caller that sent a token meant it.
				// The Origin check, the read-only key and the forced password change below are
				// about other credentials. The last is ADR-0067 decision 5.
				$authentication = new AccessTokenAuthentication($this->ResponseFactory);
				$user = $authentication->Authenticate($accessToken, $request->getServerParams()['REMOTE_ADDR'] ?? null);

				if ($user === null)
				{
					define('VICTUAL_AUTHENTICATED', false);

					return $authentication->Refusal();
				}

				if ($user instanceof ServiceAccessTokens)
				{
					define('VICTUAL_AUTHENTICATED', true);
					return $authentication->AuthorizeService($user, $request, $route) ?? $handler->handle($request);
				}

				// Nobody, not the user: no entry point takes a token yet (ADR-0063 decision 2,
				// establish_token), and naming the user without the token's scopes would claim
				// more than the token may do. The database grants nothing to nobody.
				$this->DefineUserContext($user, null);

				return $authentication->Authorize($request->getMethod(), $route) ?? $handler->handle($request);
			}

			$user = $this->AuthenticateEnabledUser($request);

			if ($user === null)
			{
				define('VICTUAL_AUTHENTICATED', false);
				$response = $this->ResponseFactory->createResponse();

				if ($this->IsApiRoute)
				{
					// The body is written here rather than left to the caller because
					// nothing downstream of this point runs: this is a short circuit, and
					// a bodyless 401 was what a client had to guess at. JsonMiddleware,
					// which now wraps this middleware, supplies the Content-Type.
					$response->getBody()->write(json_encode(['error_message' => 'Unauthorized']));

					if (OAuthSettings::IsEnabled())
					{
						$response = $response->withHeader('WWW-Authenticate', OAuthSettings::Challenge());
					}

					return $response->withStatus(401);
				}
				else
				{
					return $response->withStatus(302)->withHeader('Location', $this->AppContainer->get('UrlManager')->ConstructUrl('/login' . ($routeName === 'oauth-callback' && OAuthSettings::OffersLogin() ? '?signin=' . LoginFlow::EXPIRED : '')));
				}
			}
			else
			{
				$this->DefineUserContext($user, $this->RecognisedPrincipal());

				$crossOrigin = $this->CrossOriginRefusal($request);

				if ($crossOrigin !== null)
				{
					return $crossOrigin;
				}

				$readOnly = $this->ReadOnlyKeyRefusal($request);

				if ($readOnly !== null)
				{
					return $readOnly;
				}

				$forcedChange = $this->PasswordChangeRequired($request, (int)$user->id);

				if ($forcedChange !== null)
				{
					return $forcedChange;
				}

				return $handler->handle($request);
			}
		}
	}

	/**
	 * The user the request authenticates as, or null when no credential is accepted or the
	 * user it belongs to is disabled (ADR-0067 decision 6).
	 *
	 * Here rather than in each authenticator, so that a backend or a credential type added
	 * later cannot leave the check out. A disabled user is answered like a caller without a
	 * credential. The one exception is a page behind an authenticating proxy: the login form
	 * is no way in there, so the page answers 403 instead of redirecting to it.
	 *
	 * @throws HttpForbiddenException For a page requested by a disabled user behind a proxy
	 */
	private function AuthenticateEnabledUser(Request $request)
	{
		$user = $this->AuthenticateRequest($request);

		if ($user === null || !UsersService::GetInstance()->IsDisabled((int)$user->id))
		{
			return $user;
		}

		if (!$this->IsApiRoute && defined('VICTUAL_EXTERNALLY_MANAGED_AUTHENTICATION'))
		{
			throw new HttpForbiddenException($request, 'This account is disabled');
		}

		return null;
	}

	/** Whether this installation runs without authentication, as its default user. */
	private static function HasDefaultUser(): bool
	{
		return VICTUAL_MODE === 'dev' || VICTUAL_MODE === 'demo' || VICTUAL_MODE === 'prerelease' || VICTUAL_IS_EMBEDDED_INSTALL || VICTUAL_DISABLE_AUTH;
	}

	/** Has the request's transactions act for the default user, and returns the user's row. */
	private function ActAsDefaultUser()
	{
		$sessionService = SessionService::GetInstance();
		$user = $sessionService->GetDefaultUser();
		DatabaseService::GetInstance()->SetPrincipal(PrincipalReference::Session($sessionService->GetHostSessionId((int)$user->id, SessionService::ORIGIN_DEFAULT_USER)));

		return $user;
	}

	/**
	 * Asks one Authenticator, and keeps the credential it recognised the request by. A subclass's
	 * AuthenticateRequest() goes through here.
	 *
	 * @return mixed|null The user row, or null when it did not recognise the request
	 */
	protected function RecogniseBy(Authenticator $authenticator, Request $request)
	{
		$user = $authenticator->Authenticate($request);
		$this->Principal = $user === null ? null : $authenticator->GetPrincipal();

		return $user;
	}

	/** The credential the user was recognised by. A subclass that does not say which is a defect. */
	private function RecognisedPrincipal(): PrincipalReference
	{
		return $this->Principal
			?? throw new \LogicException(static::class . ' authenticated a user and did not say by which stored credential; see RecogniseBy()');
	}

	/**
	 * Makes the authenticated user the acting user for the rest of the request, for this process
	 * and for the database.
	 *
	 * @param PrincipalReference|null $principal Null: the request's transactions act for nobody
	 */
	private function DefineUserContext($user, ?PrincipalReference $principal): void
	{
		DatabaseService::GetInstance()->SetPrincipal($principal);
		define('VICTUAL_AUTHENTICATED', true);
		define('VICTUAL_USER_ID', $user->id);
		define('VICTUAL_USER_USERNAME', $user->username);
		define('VICTUAL_USER_PICTURE_FILE_NAME', $user->picture_file_name);
		self::SyncDatabaseUserContext();
	}

	/**
	 * A 403 when a state-changing API call was authenticated by a credential the browser
	 * attached on its own and came from another origin, and null otherwise.
	 *
	 * Sweep finding S8. Most API writes are incidentally protected by the
	 * `Content-Type: application/json` check, because a browser cannot send that
	 * cross-origin from a plain form without a preflight - but the routes that act on path
	 * parameters alone parse no body and so were never protected by it:
	 * `POST /stock/bookings/{id}/undo`, the two merge endpoints, `POST /recipes/{id}/copy`
	 * and their neighbours. `SameSite=Lax` closes most of the rest; this is the check that
	 * does not depend on the browser having that default.
	 *
	 * An API key request is exempt, and that is the point of the distinction rather than an
	 * exception to it: a key has to be put in a header deliberately, so a page on another
	 * origin cannot cause one to be sent. The forgery being refused is of the ambient kind.
	 *
	 * **An absent Origin is allowed; a present one that is not ours is not**, and the
	 * distinction is the whole of the rule. Browsers send `Origin` on every cross-origin
	 * request and on same-origin non-GET requests too, so refusing every header that does
	 * not resolve to this origin closes the browser case; refusing an *absent* one would
	 * also refuse a script or a command-line client driving the API with a session cookie,
	 * which is a legitimate if unusual thing to do. `Referer` is consulted only when
	 * `Origin` is missing, so a browser that sends only the older header is still covered.
	 *
	 * **`Origin: null` is a refusal, not an absence.** It is what a sandboxed iframe, a
	 * `data:` document and some redirect chains send, and it is precisely not this origin -
	 * treating it as "no header" was a bypass, and one a page can produce deliberately.
	 * Found in review of PR #68. A header that is present and does not parse into an origin
	 * is refused for the same reason: something sent it, and it is not us.
	 */
	private function CrossOriginRefusal(Request $request): ?Response
	{
		if (!$this->IsApiRoute || !$this->AuthenticatedByCookie)
		{
			return null;
		}

		if (in_array($request->getMethod(), ['GET', 'HEAD', 'OPTIONS'], true))
		{
			return null;
		}

		// Origin first and alone when it is there: a request that carries one has said what
		// it is, and falling through to Referer would let a weaker header overrule it
		$header = trim($request->getHeaderLine('Origin'));

		if ($header === '')
		{
			$header = trim($request->getHeaderLine('Referer'));
		}

		if ($header === '')
		{
			return null;
		}

		if (self::OriginOf($header) === self::OwnOrigin($request))
		{
			return null;
		}

		$response = $this->ResponseFactory->createResponse();
		$response->getBody()->write(json_encode(['error_message' => 'Cross-origin request refused for a session-authenticated write - send an API key instead']));

		return $response->withStatus(403);
	}

	/**
	 * A 403 when the request was authenticated by a read-only API key and is not a GET,
	 * HEAD or OPTIONS, and null otherwise (issue #208, docs/mcp-interface-spec.md §4.2
	 * item 3).
	 *
	 * Here, where the key is validated, and before any controller runs, so that it holds
	 * whatever the caller is: the MCP sidecar hides write tools from a read-only key, but a
	 * compromised or buggy sidecar - or anyone holding the key and a copy of curl - must
	 * still not be able to write with it. It is the method that decides, not the route,
	 * because "a read-only key may not change anything" has to hold for routes that do not
	 * exist yet too - with the exception of WRITING_GET_ROUTES, below.
	 */
	private function ReadOnlyKeyRefusal(Request $request): ?Response
	{
		if (!ApiKeyService::GetInstance()->ActingKeyIsReadOnly())
		{
			return null;
		}

		if (in_array($request->getMethod(), ['GET', 'HEAD', 'OPTIONS'], true) && !$this->IsWritingGetRoute($request))
		{
			return null;
		}

		$response = $this->ResponseFactory->createResponse();
		$response->getBody()->write(json_encode(['error_message' => 'This API key is read-only']));

		return $response->withStatus(403);
	}

	/**
	 * GET routes, inherited from upstream, that change something - so "a read-only key may
	 * GET" is not enough on its own (issue #208):
	 *
	 *   - the calendar sharing link creates the caller's calendar key the first time it is
	 *     asked for (ApiKeyService::GetOrCreateApiKey);
	 *   - the external barcode lookup creates a product when called with `add=true`, and
	 *     reaches out to a configured external service either way;
	 *   - the thermal shopping list print drives a printer.
	 *
	 * Matched on the route pattern's end, so a VICTUAL_BASE_PATH prefix does not matter. A
	 * new GET that writes belongs here, and not being here is the failure mode worth
	 * checking for in review of any route that does.
	 */
	private const WRITING_GET_ROUTES = [
		'/api/calendar/ical/sharing-link',
		'/api/stock/barcodes/external-lookup/{barcode}',
		'/api/print/shoppinglist/thermal'
	];

	private function IsWritingGetRoute(Request $request): bool
	{
		$route = RouteContext::fromRequest($request)->getRoute();

		if ($route === null)
		{
			return false;
		}

		foreach (self::WRITING_GET_ROUTES as $pattern)
		{
			if (str_ends_with($route->getPattern(), $pattern))
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * The scheme://host[:port] of a URL, or null when there is not one to read.
	 *
	 * Null is "this is not an origin", which the caller treats as a refusal rather than as
	 * an absence - the opaque literal `null` and anything unparseable both land here, and
	 * neither is this origin. Whether the header was sent at all is the caller's question
	 * and is asked before this is called.
	 */
	private static function OriginOf(string $url): ?string
	{
		$url = trim($url);

		if ($url === '')
		{
			return null;
		}

		$parts = parse_url($url);

		if ($parts === false || empty($parts['scheme']) || empty($parts['host']))
		{
			return null;
		}

		return strtolower($parts['scheme']) . '://' . strtolower($parts['host']) . (isset($parts['port']) ? ':' . $parts['port'] : '');
	}

	/**
	 * The origin this request was addressed to, as the client sees it.
	 *
	 * X-Forwarded-Proto is honoured because the scheme the PHP process sees behind a
	 * reverse proxy is http while the browser used https, and comparing those would refuse
	 * every write on a correctly deployed instance. The host is the request's own, which is
	 * the same value the browser put in Origin, so nothing here has to be configured.
	 */
	private static function OwnOrigin(Request $request): string
	{
		$uri = $request->getUri();
		$scheme = SessionCookie::IsHttpsRequest() ? 'https' : strtolower($uri->getScheme());

		// The Host the client sent is what the browser put in Origin. Slim's URI falls back to
		// SERVER_PORT when Host carries no port, which behind a reverse proxy is the port the
		// container listens on (8080), not the one the client used, and the PSR-7 Host header
		// is rebuilt from the URI without any port - so the raw server variable is the only
		// faithful source, and comparing against $uri->getPort() refused every write on a
		// correctly deployed instance.
		$hostHeader = trim((string)($request->getServerParams()['HTTP_HOST'] ?? $_SERVER['HTTP_HOST'] ?? ''));
		$parts = $hostHeader === '' ? false : parse_url('//' . $hostHeader);

		if ($parts !== false && !empty($parts['host']))
		{
			$host = strtolower($parts['host']);
			$port = $parts['port'] ?? null;
		}
		else
		{
			$host = strtolower($uri->getHost());
			$port = $uri->getPort();
		}

		$origin = $scheme . '://' . $host;

		if ($port !== null && !(($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80)))
		{
			$origin .= ':' . $port;
		}

		return $origin;
	}

	/**
	 * API routes an account that must change its password may still call: what the
	 * change-password page itself needs, and nothing that reads or writes household data.
	 * Method, then the route pattern as routes.php declares it (group prefix included).
	 *
	 * - `PUT /api/users/{userId}` is the save; OwnAccountOnly below restricts it to the
	 *   caller's own id, because the flag is about this account's credential and editing
	 *   somebody else's account is not how it gets resolved.
	 * - `GET /api/user` answers "who am I", which is how a script learns the id to PUT to.
	 * - `GET /api/system/db-changed-time` is polled by every rendered page, the forced
	 *   one included (victual_dbchangedhandling.js); refusing it only fills the console.
	 */
	const PASSWORD_CHANGE_API_ALLOWLIST = [
		['PUT', '/api/users/{userId}'],
		['GET', '/api/user'],
		['GET', '/api/system/db-changed-time'],
	];

	/**
	 * The refusal for an account that has to change its password first, or null when it
	 * does not have to or this request is one it may make anyway. Sweep finding S12's
	 * second half, and the bootstrap issue CodeRabbit raised on PR #211.
	 *
	 * The account is flagged when it logged in with the publicly known "admin" password,
	 * or when it is the first administrator and its password was generated and printed to
	 * the migrate log (see UsersService::RecordPasswordUsedAtLogin()).
	 *
	 * **Rendered pages** redirect to the account's own edit form with the password fields
	 * already open - the `changepw` parameter userform.js already understands. Logging out
	 * is left reachable, because trapping somebody on one page with no way off it is a
	 * worse answer than the problem.
	 *
	 * **API routes** answer 403, except the short list in PASSWORD_CHANGE_API_ALLOWLIST.
	 * Until this they were exempt altogether, because the form saves through the API - and
	 * that exemption meant anybody who logged into a new deployment with admin/admin before
	 * its operator did had the whole API, `POST /api/users` included: a second
	 * administrator account nobody would notice, which survives the password change the
	 * redirect then forced. The allowlist keeps the form working; nothing else gets
	 * through. What it cannot do is stop the first arrival from changing the password
	 * themselves - on an installation still on admin/admin whoever logs in first owns the
	 * account, and only seeding without a known password (InitialDataSeeder) prevents
	 * that. What it does do is make the takeover visible: the operator's password stops
	 * working, rather than the operator carrying on unaware beside a planted account.
	 *
	 * An API key belonging to a flagged account is refused the same way. A key is a
	 * credential of its own, but a flagged account is by definition one whose password
	 * somebody else may know, and a key minted in that state is no more the operator's
	 * than the session that minted it. Changing the password lifts the flag and the key
	 * works again.
	 *
	 * Not applied when authentication is managed outside the application (a reverse
	 * proxy): there is no password here to change.
	 *
	 * It costs one row read rather than a password hash - see
	 * UsersService::RecordPasswordUsedAtLogin() for why that distinction is the whole
	 * design, and why the flag is a column on `users` rather than a setting the account
	 * could delete.
	 */
	private function PasswordChangeRequired(Request $request, int $userId): ?Response
	{
		if (defined('VICTUAL_EXTERNALLY_MANAGED_AUTHENTICATION'))
		{
			return null;
		}

		if (!UsersService::GetInstance()->MustChangePassword($userId))
		{
			return null;
		}

		if ($this->IsApiRoute)
		{
			if ($this->IsAllowedWhilePasswordChangeIsPending($request, $userId))
			{
				return null;
			}

			return JsonBody::WriteRefusal($this->ResponseFactory->createResponse(403), [
				'error_message' => 'This account must change its password before it can use the API: PUT /api/users/' . $userId . ' with the new password and current_password'
			]);
		}

		$path = $request->getUri()->getPath();

		if (string_ends_with($path, '/logout') || string_ends_with($path, '/user/' . $userId))
		{
			return null;
		}

		return $this->ResponseFactory->createResponse()
			->withStatus(302)
			->withHeader('Location', $this->AppContainer->get('UrlManager')->ConstructUrl('/user/' . $userId . '?changepw=true'));
	}

	/**
	 * Whether an API request is on PASSWORD_CHANGE_API_ALLOWLIST - matched on the route
	 * Slim resolved, not on the raw path, so a base path, a trailing slash or an encoded
	 * character cannot make one route look like another.
	 */
	private function IsAllowedWhilePasswordChangeIsPending(Request $request, int $userId): bool
	{
		$route = RouteContext::fromRequest($request)->getRoute();

		if ($route === null)
		{
			return false;
		}

		$method = strtoupper($request->getMethod());
		$pattern = $route->getPattern();

		foreach (self::PASSWORD_CHANGE_API_ALLOWLIST as [$allowedMethod, $allowedPattern])
		{
			if ($method !== $allowedMethod || $pattern !== $allowedPattern)
			{
				continue;
			}

			// OwnAccountOnly: the one parameterised entry must name the caller
			if ($route->getArgument('userId') !== null && (string)$route->getArgument('userId') !== (string)$userId)
			{
				return false;
			}

			return true;
		}

		return false;
	}

	/**
	 * Records the acting user for this request's database work. Engines which resolve user
	 * settings in SQL rather than via a PHP callback (PostgreSQL) need this to make
	 * victual_user_setting() work: DatabaseService establishes it transaction-locally before
	 * any statement that reads a setting (issue #1183). On SQLite it has no effect. It
	 * selects display settings only and is not a trusted actor identity (#1179).
	 */
	protected static function SyncDatabaseUserContext()
	{
		if (defined('VICTUAL_USER_ID'))
		{
			DatabaseService::GetInstance()->SetCurrentUserId(VICTUAL_USER_ID);
		}
	}

	/**
	 * Processes a login form submission and, on success, creates a session and sets the
	 * session cookie.
	 *
	 * The default is that there is nothing to process: an authentication backend that
	 * delegates to a reverse proxy has no credentials of its own to check, and a login
	 * form submitted to it is answered "invalid" rather than with an exception. It used
	 * to be an abstract static that three of five subclasses satisfied by throwing, so a
	 * login form posted on such an installation was a 500 (plan 15-C1).
	 *
	 * @param array $postParams The POST parameters of the login form (username, password, stay_logged_in)
	 * @return bool True/False if the provided credentials were valid
	 */
	public static function ProcessLogin(array $postParams)
	{
		return false;
	}

	/**
	 * Authenticates the given request (implementation-specific).
	 *
	 * @param Request $request
	 * @return mixed|null the user row or null if the request is not authenticated
	 * @throws \Exception Throws an \Exception if authentaction config is invalid
	 */
	abstract protected function AuthenticateRequest(Request $request);
}
