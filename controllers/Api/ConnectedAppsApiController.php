<?php

namespace Victual\Controllers\Api;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpNotFoundException;
use Victual\Services\OAuth\ConnectedApps;
use Victual\Services\OAuth\OAuthSettings;

/**
 * Serves the apps the caller has let act for them (ADR-0055 decision 6). Only ever the caller's own,
 * so no permission is checked. Every route answers 404 while no OAuth issuer is configured.
 */
class ConnectedAppsApiController extends BaseApiController
{
	/** GET /api/user/connected-apps - the caller's connected apps, the last used first. */
	public function ListConnectedApps(Request $request, Response $response, array $args)
	{
		self::CheckEnabled($request);

		return $this->HandleApiCall($response, fn () => $this->ApiResponse($response, ConnectedApps::GetInstance()->Of((int)VICTUAL_USER_ID)));
	}

	/** POST /api/user/connected-apps/{grantId}/revoke - ends one. Returns 204, or 404 when the caller has no such app. */
	public function RevokeConnectedApp(Request $request, Response $response, array $args)
	{
		self::CheckEnabled($request);

		return $this->HandleApiCall($response, function () use ($response, $args)
		{
			ConnectedApps::GetInstance()->Revoke((int)VICTUAL_USER_ID, (int)$args['grantId']);

			return $this->EmptyApiResponse($response);
		});
	}

	private static function CheckEnabled(Request $request): void
	{
		if (!OAuthSettings::IsEnabled())
		{
			throw new HttpNotFoundException($request);
		}
	}
}
