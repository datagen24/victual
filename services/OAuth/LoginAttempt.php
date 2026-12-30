<?php

namespace Victual\Services\OAuth;

use Firebase\JWT\JWT;

/**
 * One attempt to sign in through the authorization server, kept in a cookie of the browser that
 * started it.
 *
 * In a cookie and not in the database, because anyone may start one: a page nobody has to log in for
 * must not write rows. The cookie holds one random secret, and state, nonce and the PKCE verifier are
 * derived from it, so an answer counts only in the browser that asked. It counts once because the
 * authorization server redeems its code once.
 */
final class LoginAttempt
{
	public const COOKIE_NAME = 'victual_login_attempt';
	public const LIFETIME_SECONDS = 600;

	private function __construct(#[\SensitiveParameter] private readonly string $Secret, public readonly bool $StayLoggedIn)
	{
	}

	public static function Begin(bool $stayLoggedIn): self
	{
		return new self(random_bytes(32), $stayLoggedIn);
	}

	/** The attempt a cookie holds, when the answer with this state belongs to it. */
	public static function Answered(#[\SensitiveParameter] mixed $cookie, mixed $state): ?self
	{
		if (!is_string($cookie) || !is_string($state) || !preg_match('/^([01])([0-9a-f]{64})$/D', $cookie, $parts))
		{
			return null;
		}

		$attempt = new self(hex2bin($parts[2]), $parts[1] === '1');

		return hash_equals($attempt->State(), $state) ? $attempt : null;
	}

	/** The value for the cookie. */
	public function Cookie(): string
	{
		return ($this->StayLoggedIn ? '1' : '0') . bin2hex($this->Secret);
	}

	public function State(): string
	{
		return $this->Derive('state');
	}

	public function Nonce(): string
	{
		return $this->Derive('nonce');
	}

	public function Verifier(): string
	{
		return $this->Derive('code_verifier');
	}

	/** 256 bits, in the 43 characters RFC 7636 section 4.1 recommends for a verifier. */
	private function Derive(string $purpose): string
	{
		return JWT::urlsafeB64Encode(hash_hmac('sha256', $purpose, $this->Secret, true));
	}
}
