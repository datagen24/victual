<?php

namespace Victual\Middleware;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;
use Victual\Helpers\RequestIdentifier;
use Victual\Helpers\RequestTrace;
use Victual\Helpers\StderrLogger;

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
		RequestTrace::StartRequest();

		$response = $handler->handle($request)->withHeader(RequestIdentifier::HEADER, RequestIdentifier::Current());
		$this->ReportTrace($request, $response);

		return $response;
	}

	/**
	 * Tells the operator which request a trace belongs to, and what kept it from being complete
	 * (ADR-0062 decisions 4 and 7). The path and nothing else of the address: a query string can hold
	 * a calendar feed's key.
	 */
	private function ReportTrace(Request $request, Response $response): void
	{
		$logger = new StderrLogger();
		$context = RequestIdentifier::LogContext();
		$user = ['user_id' => defined('VICTUAL_USER_ID') ? (int)VICTUAL_USER_ID : null];

		if (TraceMiddleware::IsAskedFor($request) && !RequestTrace::WantsPlans())
		{
			$logger->warning('Ignored a request to trace, which needs DB_TRACE and an administrator', $context + $user);
		}

		if (!RequestTrace::IsActive())
		{
			return;
		}

		foreach (RequestTrace::Problems() as $problem)
		{
			$logger->warning($problem, $context);
		}

		$logger->info('Traced a request', $context + [
			'method' => $request->getMethod(),
			'path' => $request->getUri()->getPath(),
			'status' => $response->getStatusCode()
		] + $user + ['plan_capture' => RequestTrace::CapturedPlans()]);
	}
}
