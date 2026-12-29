<?php

namespace Victual\Middleware\Auth;

use Victual\Services\Database\PrincipalReference;
use Victual\Services\SessionService;
use Victual\Services\UsersService;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Recognises a request by the Victual session cookie, against the sessions
 * SessionService manages. The cookie value is the credential itself, which is why
 * SessionCookie sets it HttpOnly.
 */
class SessionAuthenticator extends Authenticator
{
	/**
	 * @return mixed|null The user owning the valid session, or null when the request
	 *                    carries no session cookie or an expired one
	 */
	public function Authenticate(Request $request)
	{
		$sessionKey = $request->getCookieParams()[SessionService::SESSION_COOKIE_NAME] ?? null;

		if ($sessionKey === null)
		{
			return null;
		}

		$sessionService = SessionService::GetInstance();
		$session = $sessionService->FindValidSession($sessionKey);

		if ($session === null)
		{
			return null;
		}

		$this->Principal = PrincipalReference::Session((int)$session->id);

		return UsersService::GetInstance()->FindUser((int)$session->user_id);
	}
}
