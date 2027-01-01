<?php

namespace Victual\Services\OAuth;

use Victual\Services\AuthAuditService;
use Victual\Services\DatabaseService;
use Victual\Services\SessionService;

/**
 * Signs a browser in through the authorization server, and out again (ADR-0067 decision 1).
 *
 * The identity has to be linked to a user already. The session it opens is the one a password login
 * opens, so everything after it is the same.
 */
class LoginFlow extends CodeFlow
{
	/** Why no session was opened. The login page shows a message for each. */
	public const NOT_LINKED = 'not_linked';
	public const DISABLED = 'disabled';
	public const CANCELLED = 'cancelled';
	public const EXPIRED = 'expired';
	public const FAILED = 'failed';
	public const UNREACHABLE = 'unreachable';

	/** What the login page also says: the password was right and may not be used, or only Victual was logged out of. */
	public const REQUIRED = 'required';
	public const STILL_SIGNED_IN = 'still_signed_in';

	/**
	 * After one of these, the next attempt asks for an account. Otherwise a browser that is signed in
	 * there would come back with the refused one, without asking.
	 */
	public const ASK_AGAIN_AFTER = [self::NOT_LINKED, self::DISABLED, self::FAILED, self::STILL_SIGNED_IN];

	/**
	 * The address to send the browser to.
	 *
	 * @throws \Exception When the authorization server cannot be asked where that is
	 */
	public function Start(LoginAttempt $attempt, bool $askAgain): string
	{
		return $this->AuthorizationUrl($attempt->State(), $attempt->Nonce(), $attempt->Verifier(), $askAgain);
	}

	/**
	 * Opens a session for the user whom the proven identity is linked to.
	 *
	 * @param array<mixed> $answer The query parameters of the callback
	 * @return string The session key
	 * @throws LoginRefusedException When there is none to open
	 */
	public function Finish(LoginAttempt $attempt, #[\SensitiveParameter] array $answer, ?string $remoteAddress): string
	{
		try
		{
			$identity = $this->IdentityOf($answer, $attempt->Nonce(), $attempt->Verifier()) ?? throw new LoginRefusedException(self::CANCELLED);
		}
		catch (LoginRefusedException | \PDOException $ex)
		{
			throw $ex;
		}
		catch (\Exception $ex)
		{
			error_log('Victual: a sign-in through Keycloak could not be finished: ' . $ex->getMessage());

			throw new LoginRefusedException(self::FAILED);
		}

		SessionService::GetInstance()->RemoveExpiredSessions();

		// The refusal is thrown after the commit, which keeps its audit row
		[$sessionKey, $refusal] = DatabaseService::GetInstance()->InTransaction(fn () => $this->OpenSession($identity, $attempt->StayLoggedIn, $remoteAddress));

		return $sessionKey ?? throw new LoginRefusedException($refusal);
	}

	/**
	 * Where to send the browser to end its sign-in at the authorization server.
	 *
	 * @param string $idToken What IdTokenOfSession() returned before the session was removed
	 *
	 * @throws \Exception When the authorization server cannot be asked where that is
	 */
	public function LogoutUrl(#[\SensitiveParameter] string $idToken): string
	{
		return self::WithQuery(self::BrowserEndpoint($this->Http->Discover(), 'end_session_endpoint'), [
			'id_token_hint' => $idToken,
			'client_id' => OAuthSettings::CLIENT_ID,
			'post_logout_redirect_uri' => OAuthSettings::PostLogoutRedirectUri()
		]);
	}

	/** The ID token the session was opened with, or null when the configured issuer opened no such session. */
	public function IdTokenOfSession(#[\SensitiveParameter] string $sessionKey): ?string
	{
		if (!OAuthSettings::OffersLogin())
		{
			return null;
		}

		return $this->Run('SELECT o.id_token FROM oauth_sessions o JOIN sessions s ON s.id = o.session_id WHERE s.session_key = ? AND o.issuer = ?',
			[SessionService::HashKey($sessionKey), VICTUAL_OAUTH_ISSUER])->fetchColumn() ?: null;
	}

	/**
	 * @param array{subject: string, id_token: string} $identity
	 * @return array{0: ?string, 1: ?string} The session key, or why there is none
	 */
	private function OpenSession(#[\SensitiveParameter] array $identity, bool $stayLoggedIn, ?string $remoteAddress): array
	{
		// The lock makes an unlink or a disable at the same moment wait, and it then ends this session
		$user = $this->Run("SELECT u.id, u.disabled_at FROM user_identities i JOIN users u ON u.id = i.user_id
			WHERE i.issuer = ? AND i.subject = ? AND u.kind = 'human' FOR SHARE", [VICTUAL_OAUTH_ISSUER, $identity['subject']])->fetch(\PDO::FETCH_ASSOC);
		$userId = $user === false ? null : (int)$user['id'];
		$refusal = match (true)
		{
			$userId === null => self::NOT_LINKED,
			$user['disabled_at'] !== null => self::DISABLED,
			default => null
		};

		AuthAuditService::GetInstance()->RecordProviderLogin($userId, VICTUAL_OAUTH_ISSUER, $identity['subject'], $refusal, $remoteAddress);

		if ($refusal !== null)
		{
			return [null, $refusal];
		}

		$sessionKey = SessionService::GetInstance()->CreateSession($userId, $stayLoggedIn);
		$this->Run('INSERT INTO oauth_sessions (session_id, issuer, subject, id_token) SELECT id, ?, ?, ? FROM sessions WHERE session_key = ?',
			[VICTUAL_OAUTH_ISSUER, $identity['subject'], $identity['id_token'], SessionService::HashKey($sessionKey)]);

		return [$sessionKey, null];
	}
}
