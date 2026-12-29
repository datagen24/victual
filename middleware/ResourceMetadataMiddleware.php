<?php

namespace Victual\Middleware;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;
use Victual\Services\OAuth\OAuthSettings;

/**
 * Serves the API's protected-resource metadata (RFC 9728), which tells a client that got a 401
 * which authorization server to ask.
 *
 * A middleware and not a route: the paths are relative to the host, so they do not move with
 * VICTUAL_BASE_PATH, and one of them comes from a setting while the route table is cached when
 * the image is built. It is public and reads no database. In Classic mode the request falls
 * through to routing, which answers 404.
 */
class ResourceMetadataMiddleware extends BaseMiddleware
{
	public function __invoke(Request $request, RequestHandler $handler): Response
	{
		if (!in_array($request->getMethod(), ['GET', 'HEAD'], true) || !OAuthSettings::IsMetadataPath($request->getUri()->getPath()))
		{
			return $handler->handle($request);
		}

		$response = $this->ResponseFactory->createResponse()->withHeader('Content-Type', 'application/json');
		$response->getBody()->write(json_encode(OAuthSettings::ResourceMetadata(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

		return $response;
	}
}
