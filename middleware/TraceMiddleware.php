<?php

namespace Victual\Middleware;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;
use Victual\Controllers\Users\User;
use Victual\Helpers\RequestTrace;
use Victual\Services\DatabaseService;
use Victual\Services\OAuth\AccessTokenGrants;

/**
 * Traces the request in the database when an administrator asks for it with "X-Victual-Trace: on"
 * (ADR-0062 decision 4). Anybody else's header changes nothing about the answer; RequestIdMiddleware
 * writes it to the log.
 *
 * It has to be registered inside the authentication middleware, which has to have finished: nothing
 * authentication does is traced on request.
 */
class TraceMiddleware extends BaseMiddleware
{
	public function __invoke(Request $request, RequestHandler $handler): Response
	{
		if (VICTUAL_DB_TRACE !== 'off' && self::IsAskedFor($request) && self::MayTrace())
		{
			RequestTrace::Request();
		}

		return $handler->handle($request);
	}

	public static function IsAskedFor(Request $request): bool
	{
		return $request->getHeaderLine(RequestTrace::HEADER) === 'on';
	}

	/** Whether the credential, and not only its user, holds ADMIN. A special-purpose key acts for nobody. */
	private static function MayTrace(): bool
	{
		$principal = DatabaseService::GetInstance()->GetPrincipal();
		$actsForItsUser = $principal === null ? AccessTokenGrants::GetInstance()->GetActing() !== null : $principal->ActsForAUser();

		return $actsForItsUser && User::UserHasPermission((int)VICTUAL_USER_ID, User::PERMISSION_ADMIN);
	}
}
