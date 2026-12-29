<?php

namespace Victual\Controllers;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpNotFoundException;
use Victual\Services\OAuth\ClientRegistrations;
use Victual\Services\OAuth\ConnectedApps;
use Victual\Services\OAuth\OAuthSettings;
use Victual\Services\OAuth\RegistrationRefusedException;

/**
 * Slim route controller for the page that lists the apps a user has connected, and for the public
 * endpoint where an app registers before its user signs in (ADR-0055 decisions 6 and 8).
 */
class ConnectedAppsController extends BaseController
{
	/** More than any registration within the policy needs. */
	private const MAX_BODY_BYTES = 16384;

	/** Serves the caller's own connected apps (route GET /connectedapps), or 404 while no OAuth issuer is configured. */
	public function ConnectedAppsPage(Request $request, Response $response, array $args)
	{
		if (!OAuthSettings::IsEnabled())
		{
			throw new HttpNotFoundException($request);
		}

		return $this->RenderPage($response, 'connectedapps', ['apps' => ConnectedApps::GetInstance()->Of((int)VICTUAL_USER_ID)]);
	}

	/**
	 * Registers a client (route POST /oauth/register, RFC 7591). Public: a client has no credential
	 * before it is registered. Answers 404 while registration is not configured.
	 */
	public function Register(Request $request, Response $response, array $args)
	{
		if (!OAuthSettings::HasRegistration())
		{
			throw new HttpNotFoundException($request);
		}

		try
		{
			if ($request->getBody()->getSize() > self::MAX_BODY_BYTES)
			{
				throw new RegistrationRefusedException('invalid_client_metadata', 'The request body is too large', 413);
			}

			$json = strtolower(trim(explode(';', $request->getHeaderLine('Content-Type'))[0])) === 'application/json';

			return self::Answer($response->withStatus(201), ClientRegistrations::GetInstance()->Register($json ? $request->getParsedBody() : null));
		}
		catch (RegistrationRefusedException $ex)
		{
			$response = $ex->RetryAfter === null ? $response : $response->withHeader('Retry-After', (string)$ex->RetryAfter);

			return self::Answer($response->withStatus($ex->Status), ['error' => $ex->Error, 'error_description' => $ex->getMessage()]);
		}
	}

	private static function Answer(Response $response, array $body): Response
	{
		$response->getBody()->write(json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

		return $response->withHeader('Content-Type', 'application/json')->withHeader('Cache-Control', 'no-store');
	}
}
