<?php

namespace Victual\Services;

use Victual\Services\Time\Instant;

/**
 * Cookie-based login sessions: creation, validation and removal of rows in the
 * sessions table.
 *
 * The session key is the value of the victual_session cookie, and the table stores only
 * its SHA-256 (HashKey()). Every method that takes a key hashes it before it reaches a
 * query, so the key a client presents is never written to the table or bound into a
 * statement. Issue #1209: before that, anyone who could read the table - a backup, a
 * replica, a dump, an operator's psql session, a captured query plan - held every live
 * session. Migration 0321 hashed the rows that existed then; StoredSessionKeyHasher
 * hashes the rows an import brings in.
 */
class SessionService extends BaseService
{
	const SESSION_COOKIE_NAME = 'victual_session';

	/** sessions.origin where nobody logged in; see GetHostSessionId(). */
	const ORIGIN_REVERSE_PROXY = 'reverse_proxy';
	const ORIGIN_DEFAULT_USER = 'default_user';

	/**
	 * How long a session created with "stay logged in" is valid for, in seconds.
	 *
	 * Bounded rather than infinite: a stolen session key is a credential, and one that
	 * never expires is one nothing ever takes away. VICTUAL_SESSION_STAY_LOGGED_IN_DAYS
	 * configures it. Sweep finding S3 / plan 15-B2, question 3.
	 */
	public static function GetStayLoggedInLifetimeSeconds(): int
	{
		return intval(VICTUAL_SESSION_STAY_LOGGED_IN_DAYS) * 86400;
	}

	/**
	 * What the sessions table stores for a session key: its SHA-256, as 64 lowercase hex
	 * characters.
	 *
	 * SHA-256 and not password_hash(), for the reason migration 0264 gives for API keys: a
	 * session is looked up by its key on every request, which a salted hash cannot do
	 * without a scan of the table, and a key is 50 random characters from a 62-character
	 * alphabet (about 297 bits), so guessing keys against a stolen hash is not the threat.
	 * Reading the table is. A key's 50 characters can never be mistaken for a hash's 64,
	 * which is what StoredSessionKeyHasher's already-hashed guard relies on.
	 */
	public static function HashKey(string $sessionKey): string
	{
		return hash('sha256', $sessionKey);
	}

	/**
	 * Creates a session for the user and returns the new session key.
	 *
	 * @param int $userId
	 * @param bool $stayLoggedInPermanently True expires the session
	 * VICTUAL_SESSION_STAY_LOGGED_IN_DAYS from now, false expires it 30 days from now
	 * @return string The 50 character random session key. Only its hash is stored, so this
	 * return value is the one place the key exists; the caller sets it as the cookie.
	 */
	public function CreateSession($userId, $stayLoggedInPermanently = false)
	{
		$newSessionKey = $this->GenerateKey();
		$expires = Instant::FromNow(2592000);

		// Default is that sessions expire in 30 days
		if ($stayLoggedInPermanently === true)
		{
			$expires = Instant::FromNow(self::GetStayLoggedInLifetimeSeconds());
		}

		DatabaseService::GetInstance()->ExecuteCredentialStatement('INSERT INTO sessions (user_id, session_key, expires) VALUES (?, ?, ?)', [$userId, self::HashKey($newSessionKey), $expires]);

		return $newSessionKey;
	}

	/**
	 * Creates a session that takes the place of another of the user's, which the caller removes.
	 * How the person signed in at Keycloak goes with them, so that logging out still ends it there.
	 */
	public function CreateSessionInPlaceOf(int $userId, #[\SensitiveParameter] string $sessionKey): string
	{
		$newSessionKey = $this->CreateSession($userId);
		DatabaseService::GetInstance()->ExecuteCredentialStatement('UPDATE oauth_sessions SET session_id = (SELECT id FROM sessions WHERE session_key = ?)
			WHERE session_id = (SELECT id FROM sessions WHERE session_key = ? AND user_id = ?)', [self::HashKey($newSessionKey), self::HashKey($sessionKey), $userId]);

		return $newSessionKey;
	}

	/**
	 * The human user with the lowest id (normally the initially created admin), used as the
	 * acting user in modes without authentication (dev/demo/prerelease, embedded
	 * installs, VICTUAL_DISABLE_AUTH).
	 */
	public function GetDefaultUser()
	{
		return $this->DB->users()->where('kind', 'human')->orderBy('id')->limit(1)->fetch();
	}

	/**
	 * The id of the session that stands for a user nobody logged in as: the one a reverse
	 * proxy named, or the default user where authentication is off. A transaction's principal
	 * is read from a stored credential (ADR-0063 decision 2), and such a request presents none.
	 *
	 * There is one per user and origin, created on first use. Its key is thrown away, so it
	 * lets nobody in.
	 *
	 * @param string $origin One of the ORIGIN_* constants
	 */
	public function GetHostSessionId(int $userId, string $origin): int
	{
		$find = fn () => $this->DB->sessions()->where('user_id', $userId)->where('origin', $origin)->fetch();
		$session = $find();

		if ($session === null)
		{
			$database = DatabaseService::GetInstance();

			// Two first requests can meet here; the index keeps one row and both find it
			$database->RunAsBookkeeping(fn () => $database->ExecuteCredentialStatement(
				"INSERT INTO sessions (user_id, session_key, expires, origin) VALUES (?, ?, ?, ?) ON CONFLICT (user_id, origin) WHERE origin <> 'login' DO NOTHING",
				[$userId, self::HashKey($this->GenerateKey()), Instant::NEVER, $origin]
			));
			$session = $find();
		}

		return (int)$session->id;
	}

	/**
	 * The user row the session key belongs to, or null for an unknown key
	 * (expiry is NOT checked here - use IsValidSession() for that).
	 */
	public function GetUserBySessionKey($sessionKey)
	{
		if ($sessionKey === null || $sessionKey === '')
		{
			return null;
		}

		$sessionRow = DatabaseService::GetInstance()->FetchCredentialRow('sessions', 'SELECT * FROM sessions WHERE session_key = ?', [self::HashKey((string)$sessionKey)]);
		if ($sessionRow !== null)
		{
			return $this->DB->users($sessionRow->user_id);
		}

		return null;
	}

	/**
	 * True when the key belongs to a session that has not expired. Also stamps the
	 * session's last_used time, while restoring the database changed time afterwards
	 * so this bookkeeping write does not make clients think data changed.
	 *
	 * @param string|null $sessionKey
	 * @return bool
	 */
	public function IsValidSession($sessionKey)
	{
		return $this->FindValidSession($sessionKey) !== null;
	}

	/**
	 * The unexpired session the key belongs to, or null; otherwise as IsValidSession().
	 *
	 * @param string|null $sessionKey
	 * @return mixed|null The sessions row
	 */
	public function FindValidSession($sessionKey)
	{
		if ($sessionKey === null || empty($sessionKey))
		{
			return null;
		}
		else
		{
			$sessionRow = DatabaseService::GetInstance()->FetchCredentialRow('sessions',
				"SELECT s.* FROM sessions s JOIN users u ON u.id = s.user_id
				 WHERE s.session_key = ? AND s.expires > ? AND u.kind = 'human'", [self::HashKey((string)$sessionKey), Instant::Now()]);
			if ($sessionRow !== null)
			{
				// This should not change the database file modification time as this is used
				// to determine if REALLY something has changed
				$dbModTime = DatabaseService::GetInstance()->GetDbChangedTime();
				DatabaseService::GetInstance()->RunAsAuthenticationUpkeep(fn () => $sessionRow->update([
					'last_used' => Instant::Now()
				]));
				DatabaseService::GetInstance()->SetDbChangedTime($dbModTime);

				return $sessionRow;
			}
			else
			{
				return null;
			}
		}
	}

	/**
	 * Deletes every session whose expiry has passed.
	 *
	 * Nothing pruned this table before, so it grew for the life of the installation and
	 * kept a row for every session anybody ever had - which is a needless record of who
	 * was logged in from when, and a needless thing for a database dump to carry (sweep
	 * finding S19). It runs on login: the one moment there is already a reason to be
	 * writing here, and the one that scales with logins rather than with requests.
	 *
	 * Like IsValidSession()'s bookkeeping write, this restores the database changed time
	 * afterwards - housekeeping is not a data change and clients poll on that value.
	 */
	public function RemoveExpiredSessions()
	{
		$dbModTime = DatabaseService::GetInstance()->GetDbChangedTime();
		$this->DB->sessions()->where('expires <= :1', Instant::Now())->delete();
		DatabaseService::GetInstance()->SetDbChangedTime($dbModTime);
	}

	/**
	 * Deletes the session (logout); unknown keys are a no-op.
	 */
	public function RemoveSession($sessionKey)
	{
		if ($sessionKey === null || $sessionKey === '')
		{
			return;
		}

		DatabaseService::GetInstance()->ExecuteCredentialStatement('DELETE FROM sessions WHERE session_key = ?', [self::HashKey((string)$sessionKey)]);
	}

	/**
	 * Deletes every session of $userId except $exceptSessionKey (when given), so that a
	 * password change can drop every session it invalidates while leaving the one that
	 * proved the current password - a self-service change, made from a session of its own
	 * - logged in.
	 *
	 * $exceptSessionKey is hashed and compared against this user's own rows only,
	 * so a key that does not belong to $userId (an administrator's own session while
	 * resetting somebody else's password, or none at all for an API-key-authenticated
	 * request) excepts nothing and every session of $userId is cleared - which is the
	 * intended reading of "an administrator changing another user's password revokes all
	 * of that user's sessions" (issue #513): there is no session of the target's own to
	 * spare.
	 *
	 * Only sessions somebody logged in to: a GetHostSessionId() row is no way in, and the
	 * request making this change may be acting through it.
	 *
	 * Like IsValidSession()'s and RemoveExpiredSessions()'s bookkeeping, this restores the
	 * database changed time afterwards: the write a password change itself makes is the
	 * change a polling client should see, and clearing superseded sessions is a
	 * consequence of it rather than a second one.
	 */
	public function RemoveOtherSessions(int $userId, ?string $exceptSessionKey = null): void
	{
		$dbModTime = DatabaseService::GetInstance()->GetDbChangedTime();

		DatabaseService::GetInstance()->ExecuteCredentialStatement(
			"DELETE FROM sessions WHERE user_id = ? AND origin = 'login'" . ($exceptSessionKey === null ? '' : ' AND session_key <> ?'),
			$exceptSessionKey === null ? [$userId] : [$userId, self::HashKey($exceptSessionKey)]
		);

		DatabaseService::GetInstance()->SetDbChangedTime($dbModTime);
	}

	private function GenerateKey()
	{
		return RandomString(50);
	}
}
