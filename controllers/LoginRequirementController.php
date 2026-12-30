<?php

namespace Victual\Controllers;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Victual\Controllers\Api\LoginRequirementApiController;
use Victual\Services\OAuth\LoginRequirement;

/**
 * Slim route controller for the page where an administrator decides whether everyone has to sign in
 * through Keycloak (ADR-0067 decision 3).
 */
class LoginRequirementController extends BaseController
{
	/** Serves the page (route GET /signinsettings). Requires ADMIN; 404 while no OAuth issuer is configured. */
	public function SettingsPage(Request $request, Response $response, array $args)
	{
		LoginRequirementApiController::CheckAccess($request);

		return $this->RenderPage($response, 'signinsettings', ['state' => LoginRequirement::GetInstance()->State()]);
	}
}
