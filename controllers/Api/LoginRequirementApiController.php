<?php

namespace Victual\Controllers\Api;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpNotFoundException;
use Victual\Controllers\Users\User;
use Victual\Services\OAuth\LoginRequirement;
use Victual\Services\OAuth\OAuthSettings;
use Victual\Services\RolesService;

/**
 * Serves the setting that limits password login to administrators (ADR-0067 decision 3). Both routes
 * require ADMIN and answer 404 while no OAuth issuer is configured.
 */
class LoginRequirementApiController extends BaseApiController
{
	/** GET /api/oauth/login-requirement - the setting, and the enabled users without a link. */
	public function GetRequirement(Request $request, Response $response, array $args)
	{
		self::CheckAccess($request);

		return $this->HandleApiCall($response, fn () => $this->ApiResponse($response, LoginRequirement::GetInstance()->State()));
	}

	/**
	 * PUT /api/oauth/login-requirement - turns it on or off, by the body field required. Turning it
	 * on while enabled users would lose access needs confirmed as well. Returns 204, or a 400 error
	 * response.
	 */
	public function SetRequirement(Request $request, Response $response, array $args)
	{
		self::CheckAccess($request);

		return $this->HandleApiCall($response, function () use ($request, $response)
		{
			$body = $this->GetParsedAndFilteredRequestBody($request);
			$required = $body['required'] ?? null;

			if (!is_bool($required))
			{
				throw new EInvalidApiQuery('required must be true or false');
			}

			// The lock keeps who is an administrator as it is until the change is made
			RolesService::GetInstance()->Mutate($request, User::PERMISSION_ADMIN,
				fn () => LoginRequirement::GetInstance()->Set($required, ($body['confirmed'] ?? null) === true, (int)VICTUAL_USER_ID));

			return $this->EmptyApiResponse($response);
		});
	}

	/** Refuses everyone but administrators, and everyone while there is no issuer. */
	public static function CheckAccess(Request $request): void
	{
		if (!OAuthSettings::IsEnabled())
		{
			throw new HttpNotFoundException($request);
		}

		User::CheckPermission($request, User::PERMISSION_ADMIN);
	}
}
