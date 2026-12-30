<?php

namespace Victual\Services\OAuth;

use Firebase\JWT\JWT;
use Victual\Services\BaseService;
use Victual\Services\DatabaseService;

/**
 * The authorization code flow with PKCE, as the realm's confidential client (ADR-0067 decision 1):
 * where the browser is sent, and what the answer proves. What is done with the identity, and where
 * the attempt is kept meanwhile, is the subclass's.
 */
abstract class CodeFlow extends BaseService
{
	/** Replaced by a test. */
	public ProviderHttp $Http;

	public function __construct()
	{
		parent::__construct();
		$this->Http = new ProviderHttp();
	}

	/**
	 * The address to send the browser to.
	 *
	 * @param bool $askAgain Whether a browser that is signed in there has to sign in again
	 * @throws \Exception When the authorization server cannot be asked where that is
	 */
	protected function AuthorizationUrl(string $state, string $nonce, #[\SensitiveParameter] string $verifier, bool $askAgain): string
	{
		return self::WithQuery(self::BrowserEndpoint($this->Http->Discover(), 'authorization_endpoint'), [
			'response_type' => 'code',
			'client_id' => OAuthSettings::CLIENT_ID,
			'redirect_uri' => OAuthSettings::RedirectUri(),
			'scope' => 'openid',
			'state' => $state,
			'nonce' => $nonce,
			'code_challenge' => JWT::urlsafeB64Encode(hash('sha256', $verifier, true)),
			'code_challenge_method' => 'S256'
		] + ($askAgain ? ['prompt' => 'login'] : []));
	}

	/**
	 * What the authorization server's answer proves.
	 *
	 * @param array<mixed> $answer The query parameters of the callback
	 * @return array{subject: string, id_token: string}|null Null when the person cancelled
	 * @throws \Exception When the answer proves nothing. The message names no code, token or secret.
	 */
	protected function IdentityOf(#[\SensitiveParameter] array $answer, string $nonce, #[\SensitiveParameter] string $verifier): ?array
	{
		// RFC 9207: an answer that names its issuer has to name this one
		if (($answer['iss'] ?? VICTUAL_OAUTH_ISSUER) !== VICTUAL_OAUTH_ISSUER)
		{
			throw new \RuntimeException('the answer is from another issuer');
		}

		if (($answer['error'] ?? null) === 'access_denied')
		{
			return null;
		}

		$code = $answer['code'] ?? null;

		if (isset($answer['error']) || !is_string($code) || $code === '')
		{
			throw new \RuntimeException('the authorization server answered with an error or without a code');
		}

		$idToken = $this->Redeem($code, $verifier);

		return ['subject' => $this->SubjectOf($idToken, $nonce), 'id_token' => $idToken];
	}

	/**
	 * An address from the discovery document that the browser is sent to, so its scheme is held to
	 * the issuer's public address.
	 */
	protected static function BrowserEndpoint(array $discovery, string $name): string
	{
		$endpoint = $discovery[$name] ?? null;

		if (!is_string($endpoint) || !in_array(strtolower((string)parse_url($endpoint, PHP_URL_SCHEME)), ['https', strtolower((string)parse_url(VICTUAL_OAUTH_ISSUER, PHP_URL_SCHEME))], true))
		{
			throw new \RuntimeException('the discovery document has no ' . $name . ' that may be used');
		}

		return $endpoint;
	}

	protected static function WithQuery(string $url, #[\SensitiveParameter] array $parameters): string
	{
		return $url . (str_contains($url, '?') ? '&' : '?') . http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
	}

	/** A raw statement: none of this is household data, so the changed time clients poll stays. */
	protected function Run(string $sql, #[\SensitiveParameter] array $parameters): \PDOStatement
	{
		return DatabaseService::GetInstance()->RunCredentialWork(function () use ($sql, $parameters)
		{
			$statement = DatabaseService::GetInstance()->GetDbConnectionRaw()->prepare($sql);
			$statement->execute($parameters);

			return $statement;
		});
	}

	/** Exchanges the code for an ID token. */
	private function Redeem(#[\SensitiveParameter] string $code, #[\SensitiveParameter] string $verifier): string
	{
		$answer = $this->Http->Post(ProviderHttp::Endpoint($this->Http->Discover(), 'token_endpoint'), [
			'grant_type' => 'authorization_code',
			'code' => $code,
			'redirect_uri' => OAuthSettings::RedirectUri(),
			'code_verifier' => $verifier,
			'client_id' => OAuthSettings::CLIENT_ID,
			'client_secret' => VICTUAL_OAUTH_CLIENT_SECRET
		]);
		$idToken = $answer['id_token'] ?? null;

		return is_string($idToken) ? $idToken : throw new \RuntimeException('the token endpoint answered without an ID token');
	}

	/** The ID token's subject, once OpenID Connect Core section 3.1.3.7 holds. */
	private function SubjectOf(#[\SensitiveParameter] string $idToken, string $nonce): string
	{
		[, $claims] = (new SignedToken(SigningKeyStore::GetInstance(), 'ID token'))->Verify($idToken);
		$audience = (array)($claims->aud ?? []);

		// Keycloak marks its ID tokens. An access token or a logout token is signed with the same key.
		if (($claims->typ ?? 'ID') !== 'ID')
		{
			throw new InvalidAccessTokenException('The token is not an ID token');
		}

		if ($audience !== [OAuthSettings::CLIENT_ID] || ($claims->azp ?? OAuthSettings::CLIENT_ID) !== OAuthSettings::CLIENT_ID)
		{
			throw new InvalidAccessTokenException('The ID token is for another client');
		}

		if (!is_string($claims->nonce ?? null) || !hash_equals($nonce, $claims->nonce))
		{
			throw new InvalidAccessTokenException('The ID token does not belong to this attempt');
		}

		$subject = $claims->sub ?? null;

		// OpenID Connect Core section 2: at most 255 characters
		return is_string($subject) && $subject !== '' && strlen($subject) <= 255 ? $subject : throw new InvalidAccessTokenException('The ID token names no subject');
	}
}
