<?php

namespace Victual\Controllers;

use Victual\Controllers\Api\IdentitiesApiController;
use Victual\Middleware\Auth\ProviderLoginRequiredException;
use Victual\Middleware\Auth\SessionCookie;
use Victual\Services\DatabaseService;
use Victual\Services\OAuth\LoginAttempt;
use Victual\Services\OAuth\LoginFlow;
use Victual\Services\OAuth\LoginRefusedException;
use Victual\Services\OAuth\LoginRequirement;
use Victual\Services\OAuth\OAuthSettings;
use Victual\Services\SessionService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpNotFoundException;

/**
 * Slim route controller for session handling: login form display,
 * credential processing (via the configured auth middleware class), sign-in through Keycloak
 * (ADR-0067 decision 1) and logout.
 */
class LoginController extends BaseController
{
	/**
	 * Serves the login form view (route GET /login).
	 */
	public function LoginPage(Request $request, Response $response, array $args)
	{
		DatabaseService::GetInstance()->SchedulePublisherReadinessCheck();
		$outcome = $request->getQueryParams()['signin'] ?? null;

		return $this->RenderPage($response, 'login', [
			'offersProvider' => OAuthSettings::OffersLogin(),
			'providerRequired' => LoginRequirement::GetInstance()->IsInForce(),
			'outcome' => $outcome,
			'askAgain' => in_array($outcome, LoginFlow::ASK_AGAIN_AFTER, true)
		]);
	}

	/**
	 * Sends the browser to Keycloak to sign in (route POST /oauth/login), and back to the login page
	 * when Keycloak cannot be reached. Answers 404 while signing in through it is not set up.
	 */
	public function StartProviderLogin(Request $request, Response $response, array $args)
	{
		if (!OAuthSettings::OffersLogin())
		{
			throw new HttpNotFoundException($request);
		}

		$fields = $request->getParsedBody();
		$fields = is_array($fields) ? $fields : [];
		$attempt = LoginAttempt::Begin(($fields['stay_logged_in'] ?? null) === 'on');

		try
		{
			$url = LoginFlow::GetInstance()->Start($attempt, ($fields['ask_again'] ?? null) === '1');
		}
		catch (\Exception $ex)
		{
			error_log('Victual: a sign-in through Keycloak could not be started: ' . $ex->getMessage());

			return $this->ToLoginPage($response, LoginFlow::UNREACHABLE);
		}

		// 303, so that the browser does not send the form on to Keycloak
		return self::WithAttemptCookie($response, $attempt->Cookie(), LoginAttempt::LIFETIME_SECONDS)->withRedirect($url, 303);
	}

	/**
	 * Receives Keycloak's answer to a login attempt, for IdentitiesController::Callback(), and opens
	 * the session. The redirect also takes the code out of the address bar.
	 */
	public function FinishProviderLogin(Request $request, Response $response, LoginAttempt $attempt): Response
	{
		$response = self::WithAttemptCookie($response, '', 0);

		try
		{
			$sessionKey = LoginFlow::GetInstance()->Finish($attempt, $request->getQueryParams(), IdentitiesApiController::RemoteAddress($request));
		}
		catch (LoginRefusedException $ex)
		{
			return $this->ToLoginPage($response, $ex->Outcome);
		}

		SessionCookie::Set($sessionKey, $attempt->StayLoggedIn);

		return $response->withRedirect($this->AppContainer->get('UrlManager')->ConstructUrl('/'));
	}

	/** The login attempt of this browser that a request to the callback address answers, or null. */
	public static function AttemptOf(Request $request): ?LoginAttempt
	{
		return OAuthSettings::OffersLogin()
			? LoginAttempt::Answered($request->getCookieParams()[LoginAttempt::COOKIE_NAME] ?? null, $request->getQueryParams()['state'] ?? null)
			: null;
	}

	/**
	 * Destroys the current session and redirects to the root page (route POST /logout). A session
	 * that Keycloak opened goes there first, so that the sign-in ends there too (ADR-0067 decision 1).
	 *
	 * The cookie is expired as well as the session row deleted. Deleting only the row
	 * left the browser holding a string that looks like a credential and is refused -
	 * harmless to the server, and a confusing thing to leave behind on a shared machine
	 * (sweep finding S19). The cookie parameter is read from the request rather than from
	 * $_COOKIE, and its absence is no longer a warning: logging out twice is a thing
	 * people do.
	 */
	public function Logout(Request $request, Response $response, array $args)
	{
		$sessionKey = $request->getCookieParams()[SessionService::SESSION_COOKIE_NAME] ?? null;

		$idToken = is_string($sessionKey) ? LoginFlow::GetInstance()->IdTokenOfSession($sessionKey) : null;

		if ($sessionKey !== null)
		{
			SessionService::GetInstance()->RemoveSession($sessionKey);
		}

		SessionCookie::Clear();

		if ($idToken !== null)
		{
			try
			{
				return $response->withRedirect(LoginFlow::GetInstance()->LogoutUrl($idToken), 303);
			}
			catch (\Exception $ex)
			{
				error_log('Victual: the sign-in at Keycloak could not be ended: ' . $ex->getMessage());

				return $this->ToLoginPage($response, LoginFlow::STILL_SIGNED_IN);
			}
		}

		return $response->withRedirect($this->AppContainer->get('UrlManager')->ConstructUrl('/'));
	}

	/**
	 * Processes a submitted login form (route POST /login) through the configured
	 * VICTUAL_AUTH_CLASS; a base64 encoded password (password_base64) is decoded first.
	 * Redirects to the root page on success, back to /login?invalid=true on failure, and to
	 * /login?signin=required when the password was right and the account has to use Keycloak.
	 *
	 * A body that did not parse to fields is a failure like any other: the parsed body is
	 * null for an empty or unparseable body and an object for an XML one.
	 */
	public function ProcessLogin(Request $request, Response $response, array $args)
	{
		$authMiddlewareClass = VICTUAL_AUTH_CLASS;

		$postParams = $request->getParsedBody();
		if (!is_array($postParams))
		{
			return $response->withRedirect($this->AppContainer->get('UrlManager')->ConstructUrl('/login?invalid=true'));
		}

		if (isset($postParams['password_base64']))
		{
			// Anything but a string is passed on undecoded, for the backend to refuse
			$encodedPassword = $postParams['password_base64'];
			$postParams['password'] = is_string($encodedPassword) ? base64_decode($encodedPassword) : $encodedPassword;
		}
		unset($postParams['password_base64']);

		try
		{
			$valid = $authMiddlewareClass::ProcessLogin($postParams);
		}
		catch (ProviderLoginRequiredException)
		{
			return $this->ToLoginPage($response, LoginFlow::REQUIRED);
		}

		return $response->withRedirect($this->AppContainer->get('UrlManager')->ConstructUrl($valid ? '/' : '/login?invalid=true'));
	}

	private function ToLoginPage(Response $response, string $outcome): Response
	{
		return $response->withRedirect($this->AppContainer->get('UrlManager')->ConstructUrl('/login?signin=' . $outcome));
	}

	/**
	 * Lax, because the answer arrives by a navigation from Keycloak's site, and sent to the callback
	 * address only.
	 */
	private static function WithAttemptCookie(Response $response, #[\SensitiveParameter] string $value, int $lifetime): Response
	{
		return $response->withAddedHeader('Set-Cookie', LoginAttempt::COOKIE_NAME . '=' . $value . '; Max-Age=' . $lifetime
			. '; Path=' . rtrim(VICTUAL_BASE_PATH, '/') . OAuthSettings::CALLBACK_PATH
			. '; HttpOnly; SameSite=Lax' . (SessionCookie::IsHttpsRequest() ? '; Secure' : ''));
	}
}
