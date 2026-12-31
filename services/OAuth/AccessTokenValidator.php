<?php

namespace Victual\Services\OAuth;

/**
 * Decides whether a bearer token is one the pinned issuer signed for this API (ADR-0055 decision
 * 3; plan 47, "Token checks on /api", steps 1 to 3 and the claims of step 5). What the token's
 * user and client may do is AccessTokenGrants' question.
 */
class AccessTokenValidator
{
	/**
	 * The one client that may present a delegated token here. The API takes the
	 * tokens the MCP sidecar gets by exchange (plan 47 question 6), and the realm recipe in
	 * deploy/keycloak gives the sidecar this client id.
	 */
	public const EXCHANGER = 'victual-mcp';

	/** The claim that names the grant slot of the client the user approved. */
	private const SLOT_CLAIM = 'victual_client';

	private const MAX_ID_LENGTH = 255;

	private readonly SignedToken $Signed;

	public function __construct(SigningKeyStore $keys)
	{
		$this->Signed = new SignedToken($keys, 'access token');
	}

	/**
	 * @throws InvalidAccessTokenException When the token is not acceptable
	 * @throws SigningKeysUnavailableException When there are no keys to check it with
	 */
	public function Validate(string $jwt): AccessToken|ServiceAccessTokens
	{
		[$header, $claims] = $this->Signed->Verify($jwt);

		return self::Accept($header, $claims);
	}

	private static function Accept(\stdClass $header, \stdClass $claims): AccessToken|ServiceAccessTokens
	{
		if (!in_array(VICTUAL_OAUTH_API_AUDIENCE, (array)($claims->aud ?? []), true))
		{
			throw new InvalidAccessTokenException('The access token is for another audience');
		}

		// An ID token is signed with the same key. Keycloak marks an access token with the typ
		// claim "Bearer"; RFC 9068 marks one in the header.
		if (($claims->typ ?? null) !== 'Bearer' && !in_array(strtolower(is_string($header->typ ?? null) ? $header->typ : ''), ['at+jwt', 'application/at+jwt'], true))
		{
			throw new InvalidAccessTokenException('The token is not an access token');
		}

		if (property_exists($claims, 'victual_service'))
		{
			return ServiceAccessTokens::Resolve($claims);
		}

		if (($claims->azp ?? null) !== self::EXCHANGER)
		{
			throw new InvalidAccessTokenException('The access token was issued to a client that may not call this API');
		}

		$subject = $claims->sub ?? null;
		$slot = $claims->{self::SLOT_CLAIM} ?? null;
		$scope = $claims->scope ?? '';

		if (!is_string($subject) || $subject === '' || !is_string($slot) || $slot === '' || !is_string($scope))
		{
			throw new InvalidAccessTokenException('The access token does not name its user and client');
		}

		// Without an identifier the token's first use could not be recorded once (ADR-0067 decision 8)
		$id = $claims->jti ?? null;

		if (!is_string($id) || $id === '' || strlen($id) > self::MAX_ID_LENGTH)
		{
			throw new InvalidAccessTokenException('The access token has no usable identifier');
		}

		$actSubject = is_object($claims->act ?? null) ? ($claims->act->sub ?? null) : null;

		return new AccessToken($id, $claims->azp, is_string($actSubject) ? $actSubject : null, $subject, $slot, preg_split('/ +/', $scope, -1, PREG_SPLIT_NO_EMPTY));
	}
}
