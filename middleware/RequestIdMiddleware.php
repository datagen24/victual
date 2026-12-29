<?php

namespace Victual\Middleware;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;
use Victual\Helpers\RequestIdentifier;

/**
 * Gives the request its identifier and every response the X-Request-Id header (ADR-0062 decision 1).
 *
 * It has to be the outermost middleware: the identifier exists before any database work, and a CORS
 * preflight, a refusal and a rendered error all pass back through here.
 */
class RequestIdMiddleware extends BaseMiddleware
{
	public function __invoke(Request $request, RequestHandler $handler): Response
	{
		RequestIdentifier::StartRequest($request->getHeaderLine(RequestIdentifier::HEADER));

		return $handler->handle($request)->withHeader(RequestIdentifier::HEADER, RequestIdentifier::Current());
	}
}
