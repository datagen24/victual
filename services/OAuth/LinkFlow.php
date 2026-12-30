<?php

namespace Victual\Services\OAuth;

use Firebase\JWT\JWT;
use Victual\Services\DatabaseService;
use Victual\Services\SessionService;

/**
 * Links the signed-in user's account by sending the browser to the authorization server and back
 * (ADR-0067 decision 2).
 *
 * What has to be compared on the way back is kept in oauth_link_requests under the browser's
 * session, so an answer counts only in the session that asked for it, once, and for ten minutes.
 */
class LinkFlow extends CodeFlow
{
	/** How an attempt ended. The account page shows a message for each. */
	public const LINKED = 'linked';
	public const ALREADY_LINKED = 'already_linked';
	public const TAKEN = 'taken';
	public const CANCELLED = 'cancelled';
	public const EXPIRED = 'expired';
	public const FAILED = 'failed';

	private const LIFETIME = '10 minutes';

	/**
	 * Starts an attempt for the session, in place of any earlier one, and returns the address to send
	 * the browser to.
	 *
	 * @throws \Exception When the authorization server cannot be asked where that is
	 */
	public function Start(#[\SensitiveParameter] string $sessionKey): string
	{
		[$state, $nonce, $verifier] = [self::Random(), self::Random(), self::Random()];
		// A browser shared by a household may still be signed in there as somebody else, and would
		// otherwise come back as them without asking
		$url = $this->AuthorizationUrl($state, $nonce, $verifier, true);

		DatabaseService::GetInstance()->InTransaction(fn () => $this->Run("INSERT INTO oauth_link_requests (session_id, state_hash, nonce, code_verifier, expires_at)
			SELECT id, ?, ?, ?, now() + interval '" . self::LIFETIME . "' FROM sessions WHERE session_key = ?
			ON CONFLICT (session_id) DO UPDATE SET state_hash = excluded.state_hash, nonce = excluded.nonce,
				code_verifier = excluded.code_verifier, expires_at = excluded.expires_at", [
			hash('sha256', $state), $nonce, $verifier, SessionService::HashKey($sessionKey)
		]));

		return $url;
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
			$identity = $this->IdentityOf($answer, $attempt['nonce'], $attempt['code_verifier']);

			if ($identity === null)
			{
				return self::CANCELLED;
			}

			return IdentityLinks::GetInstance()->Link($userId, $identity['subject'], $userId, $remoteAddress) ? self::LINKED : self::ALREADY_LINKED;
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

	/** 256 bits, in the 43 characters RFC 7636 section 4.1 recommends for a verifier. */
	private static function Random(): string
	{
		return JWT::urlsafeB64Encode(random_bytes(32));
	}
}
