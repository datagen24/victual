<?php

namespace Victual\Middleware\Auth;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Interfaces\RouteInterface;
use Victual\Controllers\Users\User;
use Victual\Services\DatabaseService;
use Victual\Services\OAuth\AccessTokenGrants;
use Victual\Services\OAuth\AccessTokenValidator;
use Victual\Services\OAuth\ActingGrant;
use Victual\Services\OAuth\ServiceAccessTokens;
use Victual\Services\Database\PrincipalReference;
use Victual\Services\OAuth\InvalidAccessTokenException;
use Victual\Services\OAuth\OAuthScopes;
use Victual\Services\OAuth\OAuthSettings;
use Victual\Services\OAuth\SigningKeyStore;
use Victual\Services\OAuth\SigningKeysUnavailableException;

/**
 * A request to the API that carries an OAuth access token (ADR-0055, plan 47): who it acts as,
 * whether its scopes cover the operation, and the refusal when either fails.
 *
 * Not an Authenticator, because those are tried in turn and one that finds nothing lets the next
 * decide. A token is decided here or refused.
 */
class AccessTokenAuthentication
{
	private ?ActingGrant $Grant = null;
	private ?Response $Refusal = null;

	public function __construct(private readonly ResponseFactoryInterface $ResponseFactory)
	{
	}

	/**
	 * The token of an "Authorization: Bearer" header, or null when there is none or no issuer is
	 * configured. Another scheme is not this application's: a reverse proxy may use Basic.
	 */
	public static function TokenOf(Request $request): ?string
	{
		if (!OAuthSettings::IsEnabled() || !preg_match('/^Bearer(?: +(.*))?$/is', trim($request->getHeaderLine('Authorization')), $matches))
		{
			return null;
		}

		return trim($matches[1] ?? '');
	}

	/** RFC 6750 section 3.1: a request that carries two credentials is malformed, whichever is valid. */
	public static function TwoCredentials(ResponseFactoryInterface $responseFactory): Response
	{
		return self::Refuse($responseFactory, 400, 'Send either an access token or an API key, not both', 'invalid_request');
	}

	/**
	 * @param string|null $remoteAddress The client's address, for the audit
	 * @return mixed|null The user or service the token acts as, or null when it is refused; see Refusal()
	 */
	public function Authenticate(string $token, ?string $remoteAddress)
	{
		try
		{
			$identity = DatabaseService::GetInstance()->RunCredentialWork(function () use ($token, $remoteAddress)
			{
				$verified = (new AccessTokenValidator(SigningKeyStore::GetInstance()))->Validate($token);
				return $verified instanceof ServiceAccessTokens ? $verified : AccessTokenGrants::GetInstance()->Resolve($verified, $remoteAddress);
			});
			if ($identity instanceof ServiceAccessTokens)
			{
				return $identity;
			}
			$this->Grant = $identity;
		}
		catch (InvalidAccessTokenException $ex)
		{
			$this->Refusal = self::Refuse($this->ResponseFactory, 401, $ex->getMessage(), 'invalid_token');

			return null;
		}
		catch (SigningKeysUnavailableException $ex)
		{
			// Not a 401: the client would discard a token that may be good
			$this->Refusal = self::Refuse($this->ResponseFactory, 503, $ex->getMessage())->withHeader('Retry-After', '60');

			return null;
		}

		return DatabaseService::GetInstance()->GetDbConnection()->users($this->Grant->UserId);
	}

	/** A service has no user context. Its package is the entire permission set. */
	public function AuthorizeService(ServiceAccessTokens $token, Request $request, ?RouteInterface $route): ?Response
	{
		if ($token->WorkerId !== null || $route === null || !OAuthScopes::AllowsServiceRead(
			$request->getMethod(), $route->getPattern(), $route->getArgument('entity')))
		{
			return self::Refuse($this->ResponseFactory, 403, 'This operation is not available to a service');
		}

		DatabaseService::GetInstance()->SetPrincipal(PrincipalReference::Service($token->CredentialId));
		User::LimitCredentialTo($token->Leaves, includeChildren: false);
		return null;
	}

	public function Refusal(): Response
	{
		return $this->Refusal;
	}

	/** For the authenticated user only. PostgreSQL rechecks the grant in each transaction. */
	public function Principal(?RouteInterface $route): PrincipalReference
	{
		return PrincipalReference::Token($this->Grant->GrantId, $this->Grant->Scopes,
			OAuthScopes::PermissionProfile($route?->getPattern() ?? ''));
	}

	/**
	 * Limits the request to the token's scopes, once the user is the acting user, and returns the
	 * refusal when they do not cover the operation.
	 *
	 * The challenge names more scopes only when they would help: the grant allows them and the
	 * user holds what the operation checks. Otherwise asking the user again would change nothing.
	 */
	public function Authorize(string $method, ?RouteInterface $route): ?Response
	{
		User::LimitCredentialTo(OAuthScopes::PermissionsOf($this->Grant->Scopes, $route?->getPattern() ?? ''), includeChildren: false);
		AccessTokenGrants::GetInstance()->SetActing($this->Grant);

		if ($route === null)
		{
			return null;
		}

		$requirements = OAuthScopes::Requirements($method, $route->getPattern(), $route->getArgument('entity'));

		if ($requirements === null)
		{
			return self::Refuse($this->ResponseFactory, 403, 'This operation is not available to an access token');
		}

		[$scopes, $permissions] = $requirements;

		$missing = array_diff($scopes, OAuthScopes::Expand($this->Grant->Scopes));

		if ($missing === [])
		{
			return null;
		}

		if (array_diff($permissions, User::HeldPermissionNames($this->Grant->UserId)) !== [])
		{
			return self::Refuse($this->ResponseFactory, 403, 'Permission missing: ' . implode(', ', $permissions));
		}

		if (array_diff($scopes, OAuthScopes::Expand($this->Grant->Ceiling)) !== [])
		{
			return self::Refuse($this->ResponseFactory, 403, 'The access granted to this client does not include this operation');
		}

		// A client asks for exactly the scopes it is told, so the ones it has are named again
		return self::Refuse($this->ResponseFactory, 403, 'The access token does not have the scope this operation needs', 'insufficient_scope',
			OAuthScopes::Known([...$this->Grant->Scopes, ...$missing]));
	}

	/** @param string[]|null $scopes */
	private static function Refuse(ResponseFactoryInterface $responseFactory, int $status, string $message, ?string $error = null, ?array $scopes = null): Response
	{
		$response = $responseFactory->createResponse($status);
		$response->getBody()->write(json_encode(['error_message' => $message]));

		if ($error === null)
		{
			return $response;
		}

		return $response->withHeader('WWW-Authenticate', $scopes === null
			? OAuthSettings::Challenge($error, $message)
			: OAuthSettings::Challenge($error, $message, $scopes));
	}
}
