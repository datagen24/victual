<?php

namespace Victual\Services\OAuth;

use Firebase\JWT\BeforeValidException;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;

/**
 * Decides whether a bearer token is one the pinned issuer signed for this API (ADR-0055 decision
 * 3; plan 47, "Token checks on /api", steps 1 to 3 and the claims of step 5). What the token's
 * user and client may do is AccessTokenGrants' question.
 */
class AccessTokenValidator
{
	/** The accepted algorithms. The key decides which one applies, never the token. */
	public const ALGORITHM_OF_KEY_TYPE = ['RSA' => 'RS256', 'EC' => 'ES256'];

	/**
	 * The one client that may present a token here. In the first release /api takes only the
	 * tokens the MCP sidecar gets by exchange (plan 47 question 6), and the realm recipe in
	 * deploy/keycloak gives the sidecar this client id.
	 */
	public const EXCHANGER = 'victual-mcp';

	/** The claim that names the grant slot of the client the user approved. */
	private const SLOT_CLAIM = 'victual_client';

	private const LEEWAY_SECONDS = 60;
	private const MAX_LENGTH = 16384;
	private const MAX_ID_LENGTH = 255;

	public function __construct(private readonly SigningKeyStore $Keys)
	{
	}

	/**
	 * @throws InvalidAccessTokenException When the token is not acceptable
	 * @throws SigningKeysUnavailableException When there are no keys to check it with
	 */
	public function Validate(string $jwt): AccessToken
	{
		$segments = explode('.', $jwt);

		if (strlen($jwt) > self::MAX_LENGTH || count($segments) !== 3)
		{
			throw new InvalidAccessTokenException('The access token is malformed');
		}

		$header = self::Segment($segments[0]);

		// The issuer is compared before the signature so that a token of some other issuer
		// cannot cause a fetch of this one's keys. It decides nothing else: the claims that
		// count are read again from the verified token.
		if ((self::Segment($segments[1])->iss ?? null) !== VICTUAL_OAUTH_ISSUER)
		{
			throw new InvalidAccessTokenException('The access token is from another issuer');
		}

		return self::Accept($header, $this->Verified($jwt, $header));
	}

	/** The claims, once the signature, exp and nbf hold. */
	private function Verified(string $jwt, \stdClass $header): \stdClass
	{
		$keyId = $header->kid ?? null;

		if (!in_array($header->alg ?? null, self::ALGORITHM_OF_KEY_TYPE, true) || !is_string($keyId) || $keyId === '')
		{
			throw new InvalidAccessTokenException('The access token is not signed with an accepted algorithm and a named key');
		}

		// RFC 7515 section 4.1.11: a critical extension that is not understood refuses the token
		if (property_exists($header, 'crit'))
		{
			throw new InvalidAccessTokenException('The access token uses an unsupported extension');
		}

		$key = $this->Keys->FindKey($keyId);

		if ($key === null)
		{
			throw new InvalidAccessTokenException('The access token is signed with an unknown key');
		}

		JWT::$leeway = self::LEEWAY_SECONDS;

		try
		{
			return JWT::decode($jwt, JWK::parseKey($key));
		}
		catch (ExpiredException)
		{
			throw new InvalidAccessTokenException('The access token has expired');
		}
		catch (BeforeValidException)
		{
			throw new InvalidAccessTokenException('The access token is not valid yet');
		}
		catch (\Throwable)
		{
			throw new InvalidAccessTokenException('The access token could not be verified');
		}
	}

	private static function Accept(\stdClass $header, \stdClass $claims): AccessToken
	{
		if (($claims->iss ?? null) !== VICTUAL_OAUTH_ISSUER)
		{
			throw new InvalidAccessTokenException('The access token is from another issuer');
		}

		if (!in_array(VICTUAL_OAUTH_API_AUDIENCE, (array)($claims->aud ?? []), true))
		{
			throw new InvalidAccessTokenException('The access token is for another audience');
		}

		// The library checks exp only when it is there
		if (!is_int($claims->exp ?? null) && !is_float($claims->exp ?? null))
		{
			throw new InvalidAccessTokenException('The access token has no expiry');
		}

		// An ID token is signed with the same key. Keycloak marks an access token with the typ
		// claim "Bearer"; RFC 9068 marks one in the header.
		if (($claims->typ ?? null) !== 'Bearer' && !in_array(strtolower(is_string($header->typ ?? null) ? $header->typ : ''), ['at+jwt', 'application/at+jwt'], true))
		{
			throw new InvalidAccessTokenException('The token is not an access token');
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

	private static function Segment(string $segment): \stdClass
	{
		try
		{
			$decoded = JWT::jsonDecode(JWT::urlsafeB64Decode($segment));
		}
		catch (\Throwable)
		{
			$decoded = null;
		}

		return $decoded instanceof \stdClass ? $decoded : throw new InvalidAccessTokenException('The access token is malformed');
	}
}
