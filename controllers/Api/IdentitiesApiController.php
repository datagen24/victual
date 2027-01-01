<?php

namespace Victual\Controllers\Api;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpException;
use Slim\Exception\HttpNotFoundException;
use Victual\Controllers\Users\User;
use Victual\Services\OAuth\IdentityLinks;
use Victual\Services\OAuth\LinkFlow;
use Victual\Services\OAuth\OAuthSettings;
use Victual\Services\RolesService;
use Victual\Services\SessionService;
use Victual\Services\UsersService;

/**
 * Serves the links between users and Keycloak accounts (ADR-0067 decision 2). Every route answers
 * 404 while no OAuth issuer is configured.
 *
 * A user links their own account by signing in to Keycloak, which StartLink() begins and
 * IdentitiesController::Callback() ends, and an administrator links another user's by its subject.
 * Whoever changes their own account enters their current password first, so that a stolen session
 * cannot add a lasting second way in.
 */
class IdentitiesApiController extends BaseApiController
{
	/**
	 * GET /api/users/{userId}/identities - the user's links, oldest first. Requires what
	 * changing them requires; see CheckMayManage().
	 */
	public function ListIdentities(Request $request, Response $response, array $args)
	{
		$userId = (int)$args['userId'];
		self::CheckMayManage($request, $userId);

		return $this->HandleApiCall($response, fn () => $this->ApiResponse($response, IdentityLinks::GetInstance()->Of($userId)));
	}

	/**
	 * POST /api/users/{userId}/identities - links the Keycloak account with the subject in the body
	 * field subject to another user. Returns 204, also when it was linked already, or a 400 error
	 * response, in particular for the caller's own account and for a subject linked to someone else.
	 */
	public function LinkIdentity(Request $request, Response $response, array $args)
	{
		$userId = (int)$args['userId'];
		self::CheckMayManage($request, $userId);

		return $this->HandleApiCall($response, function () use ($request, $response, $userId)
		{
			if ($userId === (int)VICTUAL_USER_ID)
			{
				throw new EInvalidApiQuery('Link your own account by signing in to Keycloak');
			}

			$subject = $this->GetParsedAndFilteredRequestBody($request)['subject'] ?? null;

			if (!is_string($subject))
			{
				throw new EInvalidApiQuery('subject is required');
			}

			$this->AsAdministratorOf($request, $userId, fn () => IdentityLinks::GetInstance()->Link($userId, $subject, (int)VICTUAL_USER_ID, self::RemoteAddress($request)));

			return $this->EmptyApiResponse($response);
		});
	}

	/**
	 * POST /api/users/{userId}/identities/{identityId}/unlink - removes a link. For the caller's own
	 * account the body carries their password in current_password (or current_password_base64).
	 * Returns 204, a 404 when the user has no such link, or a 400 error response.
	 */
	public function UnlinkIdentity(Request $request, Response $response, array $args)
	{
		$userId = (int)$args['userId'];
		self::CheckMayManage($request, $userId);

		return $this->HandleApiCall($response, function () use ($request, $response, $userId, $args)
		{
			$unlink = fn () => IdentityLinks::GetInstance()->Unlink($userId, (int)$args['identityId'], (int)VICTUAL_USER_ID, self::RemoteAddress($request), self::OwnSessionKey($request));

			if ($userId === (int)VICTUAL_USER_ID)
			{
				$this->CheckOwnPassword($request);
				$unlink();
			}
			else
			{
				$this->AsAdministratorOf($request, $userId, $unlink);
			}

			return $this->EmptyApiResponse($response);
		});
	}

	/**
	 * POST /api/user/identities/start-link - begins linking the caller's own account and returns
	 * {"authorization_url": ...} to send the browser to. Needs the browser session that will
	 * receive the answer, and the caller's password as UnlinkIdentity() takes it. Returns 502 when
	 * Keycloak cannot be reached.
	 */
	public function StartLink(Request $request, Response $response, array $args)
	{
		self::CheckMayManage($request, (int)VICTUAL_USER_ID);

		return $this->HandleApiCall($response, function () use ($request, $response)
		{
			$sessionKey = self::OwnSessionKey($request);

			if (!OAuthSettings::HasClient() || $sessionKey === null)
			{
				throw new EInvalidApiQuery('Linking your own account needs OAUTH_CLIENT_SECRET and a browser session');
			}

			$this->CheckOwnPassword($request);

			try
			{
				$url = LinkFlow::GetInstance()->Start($sessionKey);
			}
			catch (\PDOException $ex)
			{
				throw $ex;
			}
			catch (\Exception $ex)
			{
				error_log('Victual: an account link could not be started: ' . $ex->getMessage());

				throw new HttpException($request, 'Keycloak could not be reached', 502);
			}

			return $this->ApiResponse($response, ['authorization_url' => $url]);
		});
	}

	/**
	 * Refuses a caller who may not manage the user's links, and everyone while there is no issuer.
	 * The own account needs USERS_EDIT_SELF, as changing its password does, and another user's
	 * needs USER_ACCOUNTS_UPDATE and everything that user holds (ADR-0014).
	 */
	public static function CheckMayManage(Request $request, int $userId): void
	{
		if (!OAuthSettings::IsEnabled())
		{
			throw new HttpNotFoundException($request);
		}

		if ($userId === (int)VICTUAL_USER_ID)
		{
			User::CheckPermission($request, User::PERMISSION_USERS_EDIT_SELF);
		}
		else
		{
			User::CheckPermission($request, User::PERMISSION_USER_ACCOUNTS_UPDATE);
			User::CheckMayAdminister($request, $userId);
		}

		// Agents have no browser identities, even if they hold USERS_EDIT_SELF.
		if (UsersService::GetInstance()->FindUser($userId)?->kind !== 'human')
		{
			throw new HttpNotFoundException($request);
		}
	}

	/**
	 * The key of the request's session, when it is a valid one of the acting user. An API key or a
	 * proxy may have authenticated the request instead, with somebody else's cookie beside it.
	 */
	public static function OwnSessionKey(Request $request): ?string
	{
		$sessions = SessionService::GetInstance();
		$key = $request->getCookieParams()[SessionService::SESSION_COOKIE_NAME] ?? null;

		return is_string($key) && $sessions->IsValidSession($key) && (int)$sessions->GetUserBySessionKey($key)?->id === (int)VICTUAL_USER_ID ? $key : null;
	}

	/** The client's address, for the audit. */
	public static function RemoteAddress(Request $request): ?string
	{
		return $request->getServerParams()['REMOTE_ADDR'] ?? null;
	}

	/** Runs the change with the caller's rights checked again under the lock that keeps them. */
	private function AsAdministratorOf(Request $request, int $userId, callable $change): void
	{
		RolesService::GetInstance()->Mutate($request, User::PERMISSION_USER_ACCOUNTS_UPDATE, function () use ($request, $userId, $change)
		{
			User::CheckMayAdminister($request, $userId);
			$change();
		});
	}

	private function CheckOwnPassword(Request $request): void
	{
		$body = $this->GetParsedAndFilteredRequestBody($request);
		$encoded = $body['current_password_base64'] ?? null;
		$password = is_string($encoded) ? base64_decode($encoded) : ($body['current_password'] ?? null);

		UsersService::GetInstance()->CheckCurrentPassword((int)VICTUAL_USER_ID, is_string($password) ? $password : null, true, 'to change your account links');
	}
}
