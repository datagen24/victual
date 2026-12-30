<?php

namespace Victual\Controllers;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpNotFoundException;
use Victual\Controllers\Api\IdentitiesApiController;
use Victual\Services\OAuth\IdentityLinks;
use Victual\Services\OAuth\LinkFlow;
use Victual\Services\OAuth\OAuthSettings;

/**
 * Slim route controller for the page that shows a user's linked Keycloak accounts, and for the
 * address Keycloak sends the browser back to (ADR-0067 decision 2). Both answer 404 while no OAuth
 * issuer is configured.
 */
class IdentitiesController extends BaseController
{
	/**
	 * Serves the linked accounts of a user (route GET /user/{userId}/identities), the own ones or
	 * another user's. IdentitiesApiController::CheckMayManage() says who may see it.
	 */
	public function IdentitiesPage(Request $request, Response $response, array $args)
	{
		if (!ctype_digit($args['userId']))
		{
			throw new HttpNotFoundException($request);
		}

		$userId = (int)$args['userId'];
		IdentitiesApiController::CheckMayManage($request, $userId);
		$isSelf = $userId === (int)VICTUAL_USER_ID;

		return $this->RenderPage($response, 'useridentities', [
			'user' => $this->DB->users($userId),
			'isSelf' => $isSelf,
			// The own account is changed with a local password, which nobody here has otherwise
			'hasPassword' => IdentitiesApiController::OwnSessionKey($request) !== null && !defined('VICTUAL_EXTERNALLY_MANAGED_AUTHENTICATION'),
			'hasClient' => OAuthSettings::HasClient(),
			'identities' => IdentityLinks::GetInstance()->Of($userId),
			'outcome' => $isSelf ? ($request->getQueryParams()['link'] ?? null) : null
		]);
	}

	/**
	 * Receives Keycloak's answer (route GET /oauth/callback) and goes on to the own linked accounts,
	 * which say how it ended. The redirect also takes the code out of the address bar.
	 *
	 * The realm knows this one address, so the answer to a login attempt arrives here as well.
	 */
	public function Callback(Request $request, Response $response, array $args)
	{
		$attempt = LoginController::AttemptOf($request);

		if ($attempt !== null)
		{
			return (new LoginController($this->AppContainer))->FinishProviderLogin($request, $response, $attempt);
		}

		IdentitiesApiController::CheckMayManage($request, (int)VICTUAL_USER_ID);

		$sessionKey = IdentitiesApiController::OwnSessionKey($request);
		$outcome = $sessionKey === null || !OAuthSettings::HasClient()
			? LinkFlow::EXPIRED
			: LinkFlow::GetInstance()->Finish($sessionKey, (int)VICTUAL_USER_ID, $request->getQueryParams(), IdentitiesApiController::RemoteAddress($request));

		return $response->withRedirect($this->AppContainer->get('UrlManager')->ConstructUrl('/user/' . VICTUAL_USER_ID . '/identities?link=' . $outcome));
	}
}
