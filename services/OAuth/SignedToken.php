<?php

namespace Victual\Services\OAuth;

use Firebase\JWT\BeforeValidException;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;

/**
 * Checks what an access token and an ID token have in common: the pinned issuer signed it, and it
 * is within its lifetime. Whom it is for and what it says is the caller's question.
 */
class SignedToken
{
	/** The accepted algorithms. The key decides which one applies, never the token. */
	public const ALGORITHM_OF_KEY_TYPE = ['RSA' => 'RS256', 'EC' => 'ES256'];

	private const LEEWAY_SECONDS = 60;
	private const MAX_LENGTH = 16384;

	/** @param string $Name What the messages call the token */
	public function __construct(private readonly SigningKeyStore $Keys, private readonly string $Name)
	{
	}

	/**
	 * @return array{0: \stdClass, 1: \stdClass} The header and the claims
	 * @throws InvalidAccessTokenException When the token is not acceptable
	 * @throws SigningKeysUnavailableException When there are no keys to check it with
	 */
	public function Verify(#[\SensitiveParameter] string $jwt): array
	{
		$segments = explode('.', $jwt);

		if (strlen($jwt) > self::MAX_LENGTH || count($segments) !== 3)
		{
			throw $this->Refusal('is malformed');
		}

		$header = $this->Segment($segments[0]);

		// The issuer is compared before the signature so that a token of some other issuer
		// cannot cause a fetch of this one's keys. The claims that count are read again from
		// the verified token.
		$this->CheckIssuer($this->Segment($segments[1]));
		$claims = $this->Claims($jwt, $header);
		$this->CheckIssuer($claims);

		// The library checks exp only when it is there
		if (!is_int($claims->exp ?? null) && !is_float($claims->exp ?? null))
		{
			throw $this->Refusal('has no expiry');
		}

		return [$header, $claims];
	}

	/** The claims, once the signature, exp and nbf hold. */
	private function Claims(#[\SensitiveParameter] string $jwt, \stdClass $header): \stdClass
	{
		$keyId = $header->kid ?? null;

		if (!in_array($header->alg ?? null, self::ALGORITHM_OF_KEY_TYPE, true) || !is_string($keyId) || $keyId === '')
		{
			throw $this->Refusal('is not signed with an accepted algorithm and a named key');
		}

		// RFC 7515 section 4.1.11: a critical extension that is not understood refuses the token
		if (property_exists($header, 'crit'))
		{
			throw $this->Refusal('uses an unsupported extension');
		}

		$key = $this->Keys->FindKey($keyId);

		if ($key === null)
		{
			throw $this->Refusal('is signed with an unknown key');
		}

		JWT::$leeway = self::LEEWAY_SECONDS;

		try
		{
			return JWT::decode($jwt, JWK::parseKey($key));
		}
		catch (ExpiredException)
		{
			throw $this->Refusal('has expired');
		}
		catch (BeforeValidException)
		{
			throw $this->Refusal('is not valid yet');
		}
		catch (\Throwable)
		{
			throw $this->Refusal('could not be verified');
		}
	}

	private function CheckIssuer(\stdClass $claims): void
	{
		if (($claims->iss ?? null) !== VICTUAL_OAUTH_ISSUER)
		{
			throw $this->Refusal('is from another issuer');
		}
	}

	private function Segment(#[\SensitiveParameter] string $segment): \stdClass
	{
		try
		{
			$decoded = JWT::jsonDecode(JWT::urlsafeB64Decode($segment));
		}
		catch (\Throwable)
		{
			$decoded = null;
		}

		return $decoded instanceof \stdClass ? $decoded : throw $this->Refusal('is malformed');
	}

	private function Refusal(string $reason): InvalidAccessTokenException
	{
		return new InvalidAccessTokenException('The ' . $this->Name . ' ' . $reason);
	}
}
