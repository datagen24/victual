<?php

namespace Victual\Services\OAuth;

use Firebase\JWT\JWT;
use Victual\Services\BaseService;
use Victual\Services\DatabaseService;
use Victual\Services\SessionService;

/**
 * Links the signed-in user's account by sending the browser to the authorization server and back:
 * the authorization code flow with PKCE, as the realm's confidential client (ADR-0067 decisions 1
 * and 2).
 *
 * What has to be compared on the way back is kept in oauth_link_requests under the browser's
 * session, so an answer counts only in the session that asked for it, once, and for ten minutes.
 */
class LinkFlow extends BaseService
{
	/** How an attempt ended. The account page shows a message for each. */
	public const LINKED = 'linked';
	public const ALREADY_LINKED = 'already_linked';
	public const TAKEN = 'taken';
	public const CANCELLED = 'cancelled';
	public const EXPIRED = 'expired';
	public const FAILED = 'failed';

	private const LIFETIME = '10 minutes';

	/** Replaced by a test. */
	public ProviderHttp $Http;

	public function __construct()
	{
		parent::__construct();
		$this->Http = new ProviderHttp();
	}

	/**
	 * Starts an attempt for the session, in place of any earlier one, and returns the address to send
	 * the browser to.
	 *
	 * @throws \Exception When the authorization server cannot be asked where that is
	 */
	public function Start(#[\SensitiveParameter] string $sessionKey): string
	{
		$endpoint = $this->Http->Discover()['authorization_endpoint'] ?? null;

		// This one is for the browser, so its scheme is held to the issuer's public address
		if (!is_string($endpoint) || !in_array(strtolower((string)parse_url($endpoint, PHP_URL_SCHEME)), ['https', strtolower((string)parse_url(VICTUAL_OAUTH_ISSUER, PHP_URL_SCHEME))], true))
		{
			throw new \RuntimeException('the discovery document has no authorization_endpoint that may be used');
		}

		[$state, $nonce, $verifier] = [self::Random(), self::Random(), self::Random()];

		DatabaseService::GetInstance()->InTransaction(fn () => $this->Run("INSERT INTO oauth_link_requests (session_id, state_hash, nonce, code_verifier, expires_at)
			SELECT id, ?, ?, ?, now() + interval '" . self::LIFETIME . "' FROM sessions WHERE session_key = ?
			ON CONFLICT (session_id) DO UPDATE SET state_hash = excluded.state_hash, nonce = excluded.nonce,
				code_verifier = excluded.code_verifier, expires_at = excluded.expires_at", [
			hash('sha256', $state), $nonce, $verifier, SessionService::HashKey($sessionKey)
		]));

		return $endpoint . (str_contains($endpoint, '?') ? '&' : '?') . http_build_query([
			'response_type' => 'code',
			'client_id' => OAuthSettings::CLIENT_ID,
			'redirect_uri' => OAuthSettings::RedirectUri(),
			'scope' => 'openid',
			'state' => $state,
			'nonce' => $nonce,
			'code_challenge' => JWT::urlsafeB64Encode(hash('sha256', $verifier, true)),
			'code_challenge_method' => 'S256',
			// A browser shared by a household may still be signed in there as somebody else, and
			// without this it would come back as them without asking
			'prompt' => 'login'
		], '', '&', PHP_QUERY_RFC3986);
	}

	/**
	 * Finishes the attempt the authorization server's answer belongs to, and links the identity it
	 * proves to the user.
	 *
	 * @param array<mixed> $answer The query parameters of the callback
	 * @return string One of the constants above
	 */
	public function Finish(#[\SensitiveParameter] string $sessionKey, int $userId, #[\SensitiveParameter] array $answer, ?string $remoteAddress): string
	{
		$attempt = $this->TakeAttempt($sessionKey, $userId, $answer['state'] ?? null);

		if ($attempt === null)
		{
			return self::EXPIRED;
		}

		try
		{
			// RFC 9207: an answer that names its issuer has to name this one
			if (($answer['iss'] ?? VICTUAL_OAUTH_ISSUER) !== VICTUAL_OAUTH_ISSUER)
			{
				throw new \RuntimeException('the answer is from another issuer');
			}

			if (($answer['error'] ?? null) === 'access_denied')
			{
				return self::CANCELLED;
			}

			$code = $answer['code'] ?? null;

			if (isset($answer['error']) || !is_string($code) || $code === '')
			{
				throw new \RuntimeException('the authorization server answered with an error or without a code');
			}

			$subject = $this->SubjectOf($this->Redeem($code, $attempt['code_verifier']), $attempt['nonce']);

			return IdentityLinks::GetInstance()->Link($userId, $subject, $userId, $remoteAddress) ? self::LINKED : self::ALREADY_LINKED;
		}
		catch (IdentityTakenException)
		{
			return self::TAKEN;
		}
		catch (\PDOException $ex)
		{
			throw $ex;
		}
		catch (\Exception $ex)
		{
			// The message names no code, token or secret
			error_log('Victual: an account link could not be finished: ' . $ex->getMessage());

			return self::FAILED;
		}
	}

	/** @return array{nonce: string, code_verifier: string}|null The attempt, which is over from here on, or null when there is none that is still valid */
	private function TakeAttempt(#[\SensitiveParameter] string $sessionKey, int $userId, mixed $state): ?array
	{
		if (!is_string($state))
		{
			return null;
		}

		// In a transaction of its own, so the attempt is over however the rest of the link goes
		$attempt = DatabaseService::GetInstance()->InTransaction(fn () => $this->Run('DELETE FROM oauth_link_requests r USING sessions s
			WHERE s.id = r.session_id AND s.session_key = ? AND s.user_id = ? AND r.state_hash = ?
			RETURNING r.nonce, r.code_verifier, r.expires_at > now() AS live', [SessionService::HashKey($sessionKey), $userId, hash('sha256', $state)])->fetch(\PDO::FETCH_ASSOC));

		return $attempt !== false && $attempt['live'] ? $attempt : null;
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

		return is_string($claims->sub ?? null) ? $claims->sub : throw new InvalidAccessTokenException('The ID token names no subject');
	}

	/** 256 bits, in the 43 characters RFC 7636 section 4.1 recommends for a verifier. */
	private static function Random(): string
	{
		return JWT::urlsafeB64Encode(random_bytes(32));
	}

	private function Run(string $sql, #[\SensitiveParameter] array $parameters): \PDOStatement
	{
		return DatabaseService::GetInstance()->RunCredentialWork(function () use ($sql, $parameters)
		{
			$statement = DatabaseService::GetInstance()->GetDbConnectionRaw()->prepare($sql);
			$statement->execute($parameters);

			return $statement;
		});
	}
}
