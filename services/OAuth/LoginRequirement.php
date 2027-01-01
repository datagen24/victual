<?php

namespace Victual\Services\OAuth;

use Victual\Controllers\Api\EInvalidApiQuery;
use Victual\Controllers\Users\User;
use Victual\Middleware\Auth\ProviderLoginRequiredException;
use Victual\Services\BaseService;
use Victual\Services\DatabaseService;
use Victual\Services\SessionService;
use Victual\Services\UsersService;

/**
 * Whether people have to sign in through the authorization server (ADR-0067 decisions 3 and 4).
 *
 * Off until an administrator turns it on. While it is on, a password opens a session only for the
 * bootstrap administrator and for whoever holds ADMIN, which nothing can turn off: they are who gets
 * in while the authorization server is down. Without a provider to sign in through it has no effect.
 *
 * Raw statements, because the setting is no household data.
 */
class LoginRequirement extends BaseService
{
	/** Whether passwords are limited at the moment. */
	public function IsInForce(): bool
	{
		return OAuthSettings::OffersLogin() && $this->Setting()['required'];
	}

	/**
	 * Opens the session of a user whose password was right, unless passwords are limited for them.
	 *
	 * The lock makes Set() wait until the session is there to be ended, and this wait for Set(), so
	 * that no session slips in while the requirement is being turned on. Logins do not block each other.
	 *
	 * @return string|null The session key, or null if the account or password changed during verification
	 * @throws ProviderLoginRequiredException When the account has to use Keycloak
	 */
	public function OpenPasswordSession(int $userId, #[\SensitiveParameter] string $verifiedHash, bool $stayLoggedIn): ?string
	{
		return DatabaseService::GetInstance()->InTransaction(function () use ($userId, $verifiedHash, $stayLoggedIn)
		{
			if (OAuthSettings::OffersLogin())
			{
				$this->Run('LOCK TABLE oauth_login_settings IN SHARE MODE', []);
			}

			// Verification ran outside the transaction. A disable or password change either
			// wins here, or waits for the insert and removes the session with the others.
			$hash = DatabaseService::GetInstance()->ExecuteCredentialStatement(
				"SELECT password FROM users WHERE id = ? AND kind = 'human' AND disabled_at IS NULL FOR SHARE", [$userId]
			)->fetchColumn();

			if ($hash === false || !hash_equals($verifiedHash, $hash))
			{
				return null;
			}

			if ($this->IsInForce() && !in_array($userId, self::PasswordKeepers(), true))
			{
				throw new ProviderLoginRequiredException();
			}

			return SessionService::GetInstance()->CreateSession($userId, $stayLoggedIn);
		});
	}

	/**
	 * The setting, and the enabled users who have no link to the configured issuer. Those without
	 * keeps_password cannot log in to the browser while it is on.
	 *
	 * @return array{required: bool, available: bool, changed_at: ?string, changed_by_user_id: ?int, unlinked_users: array<int, array{id: int, username: string, keeps_password: bool}>}
	 */
	public function State(): array
	{
		$keepers = self::PasswordKeepers();
		$users = $this->Run("SELECT id, username FROM users u WHERE kind = 'human' AND disabled_at IS NULL
			AND NOT EXISTS (SELECT 1 FROM user_identities i WHERE i.user_id = u.id AND i.issuer = ?) ORDER BY lower(username), id", [VICTUAL_OAUTH_ISSUER])->fetchAll(\PDO::FETCH_ASSOC);

		return $this->Setting() + [
			'available' => OAuthSettings::OffersLogin(),
			'unlinked_users' => array_map(fn (array $user) => $user + ['keeps_password' => in_array($user['id'], $keepers, true)], $users)
		];
	}

	/**
	 * Turns the requirement on or off. Turning it on ends the sessions that a password opened for
	 * anyone who may no longer use one. Called with the permission tables locked, so that the
	 * administrators stay who they are.
	 *
	 * @param bool $confirmed Whether the caller accepts that users without a link lose access
	 * @throws EInvalidApiQuery When it cannot be turned on, or needs the confirmation
	 */
	public function Set(bool $required, bool $confirmed, int $actorUserId): void
	{
		DatabaseService::GetInstance()->InTransaction(function () use ($required, $confirmed, $actorUserId)
		{
			if ($required)
			{
				$this->CheckMayBeTurnedOn($confirmed);
			}

			$this->Run('INSERT INTO oauth_login_settings (required, changed_by_user_id) VALUES (?::BOOLEAN, ?)
				ON CONFLICT (id) DO UPDATE SET required = excluded.required, changed_at = excluded.changed_at, changed_by_user_id = excluded.changed_by_user_id',
				[$required ? 't' : 'f', $actorUserId]);

			if ($required)
			{
				$this->Run("DELETE FROM sessions s WHERE s.origin = 'login' AND s.user_id <> ALL (?::INTEGER[])
					AND NOT EXISTS (SELECT 1 FROM oauth_sessions o WHERE o.session_id = s.id)", ['{' . implode(',', self::PasswordKeepers()) . '}']);
			}
		});
	}

	private function CheckMayBeTurnedOn(bool $confirmed): void
	{
		if (!OAuthSettings::OffersLogin())
		{
			throw new EInvalidApiQuery('Signing in through Keycloak is not set up: it needs OAUTH_CLIENT_SECRET and the default AUTH_CLASS');
		}

		if (UsersService::GetInstance()->GetEnabledPasswordAdministratorIds() === [])
		{
			throw new EInvalidApiQuery('No enabled administrator has a usable local password, so nobody could log in while Keycloak is down');
		}

		$losing = count(array_filter($this->State()['unlinked_users'], fn (array $user) => !$user['keeps_password']));

		if ($losing !== 0 && !$confirmed)
		{
			throw new EInvalidApiQuery("$losing enabled users have no linked Keycloak account and would lose access to the browser. Send confirmed to go on");
		}
	}

	/** @return int[] */
	private static function PasswordKeepers(): array
	{
		return array_values(array_unique([UsersService::BOOTSTRAP_ADMIN_ID, ...User::IdsOfUsersHolding(User::PERMISSION_ADMIN)]));
	}

	/** @return array{required: bool, changed_at: ?string, changed_by_user_id: ?int} */
	private function Setting(): array
	{
		return $this->Run('SELECT required, changed_at, changed_by_user_id FROM oauth_login_settings', [])->fetch(\PDO::FETCH_ASSOC)
			?: ['required' => false, 'changed_at' => null, 'changed_by_user_id' => null];
	}

	private function Run(string $sql, array $parameters): \PDOStatement
	{
		$statement = DatabaseService::GetInstance()->GetDbConnectionRaw()->prepare($sql);
		$statement->execute($parameters);

		return $statement;
	}
}
