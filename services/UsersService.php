<?php

namespace Victual\Services;

use Victual\Controllers\Api\EInvalidApiQuery;
use Victual\Controllers\Users\User;
use Victual\Services\Time\Instant;

use LessQL\Result;

/**
 * User account management and per-user settings. Settings are cached per request; the
 * cache is shared with the SQL-side victual_user_setting() helper on SQLite, which resolves
 * settings through GetUserSetting().
 */
class UsersService extends BaseService
{
	/**
	 * The permission ids VICTUAL_DEFAULT_PERMISSIONS names.
	 *
	 * Read as ids rather than names because that is what a grant is checked against - see
	 * User::CheckMayGrant(), which resolves them through the hierarchy. A configured name
	 * that matches no permission simply contributes nothing, which is the same thing it
	 * did before this method existed.
	 *
	 * @return int[]
	 */
	public function GetDefaultPermissionIds(): array
	{
		$ids = [];

		foreach ($this->DB->permission_hierarchy()->where('name', VICTUAL_DEFAULT_PERMISSIONS)->fetchAll() as $perm)
		{
			$ids[] = (int)$perm->id;
		}

		return $ids;
	}

	/**
	 * The permissions every account holds by being an account: plan 42's self-service reads
	 * (answer 4). Today's code checks nothing on reading a userfield or custom entity
	 * definition, and from ADR-0057 piece 3 it checks these leaves, so an account without them
	 * would lose a read it has always had.
	 *
	 * Migration 0320 granted them to every user that existed then, and permission_catalog_seed()
	 * grants them again after a legacy import. CreateUser() grants them to every user created
	 * since. All three write the same thing, a direct user_permissions row, so a user created
	 * today is indistinguishable from one the migration found, and an administrator can revoke
	 * either the same way.
	 */
	const SELF_SERVICE_PERMISSIONS = [
		User::PERMISSION_USERFIELDS_READ,
		User::PERMISSION_USERENTITIES_READ,
	];

	/**
	 * The permission ids SELF_SERVICE_PERMISSIONS names. A name the tree does not hold
	 * contributes nothing, as in GetDefaultPermissionIds().
	 *
	 * @return int[]
	 */
	public function GetSelfServicePermissionIds(): array
	{
		$ids = [];

		foreach ($this->DB->permission_hierarchy()->where('name', self::SELF_SERVICE_PERMISSIONS)->fetchAll() as $perm)
		{
			$ids[] = (int)$perm->id;
		}

		return $ids;
	}

	/**
	 * Grants SELF_SERVICE_PERMISSIONS to the given user, skipping any the user already holds
	 * directly. For a user created outside CreateUser() - the demo data generator writes its
	 * users in SQL.
	 */
	public function GrantSelfServicePermissions(int $userId): void
	{
		$held = [];
		foreach ($this->DB->user_permissions()->where('user_id', $userId)->fetchAll() as $row)
		{
			$held[(int)$row->permission_id] = true;
		}

		foreach ($this->GetSelfServicePermissionIds() as $permissionId)
		{
			if (!isset($held[$permissionId]))
			{
				$this->DB->user_permissions()->insert(['user_id' => $userId, 'permission_id' => $permissionId]);
			}
		}
	}

	/**
	 * Verifies the given plaintext password against the user's stored hash.
	 *
	 * $throttle mirrors PasswordLogin::Process() against LoginThrottleService, keyed by
	 * this user's username - the same counter a wrong login password feeds. It is opt-in
	 * because most callers reach this only from behind an already-granted USERS_EDIT_SELF,
	 * where guessing costs a valid credential to attempt at all; the forced-rotation bypass
	 * in UsersApiController::EditUser() has no such barrier (issue #514's throttling
	 * subclaim) and passes true. An empty submission is refused for free, exactly as
	 * PasswordLogin treats an empty login password: it is not a guess and should not cost
	 * one.
	 *
	 * The returned hash is for EditUser(), which runs in a transaction this check cannot be
	 * part of: a rollback there would undo the failed attempt recorded here. EditUser()
	 * compares it with the stored one once it holds the row (issue #1296).
	 *
	 * @param string $purpose What the password is asked for, for the message
	 * @return string The stored hash the password matched
	 * @throws \Victual\Controllers\Users\PermissionMissingException Never - see below
	 * @throws \Exception When the password does not match, so that the answer is the same
	 *                    400 as any other refused edit rather than a 403, which would say
	 *                    "you are allowed, but" about a credential check
	 */
	public function CheckCurrentPassword(int $userId, ?string $currentPassword, bool $throttle = false, string $purpose = 'to change the password'): string
	{
		$user = $this->DB->users($userId);

		if ($user === null)
		{
			throw new \Exception('User does not exist');
		}

		if ($currentPassword === null || $currentPassword === '')
		{
			throw new \Exception('The current password is required ' . $purpose . ', and did not match');
		}

		if ($throttle && !LoginThrottleService::GetInstance()->IsAttemptAllowed($user->username))
		{
			// Answered exactly like a wrong password - see PasswordLogin's own comment on
			// DUMMY_PASSWORD_HASH: telling a guesser they hit the limit tells them the
			// limit exists and roughly where it is.
			throw new \Exception('The current password is required ' . $purpose . ', and did not match');
		}

		if (!password_verify($currentPassword, $user->password))
		{
			if ($throttle)
			{
				LoginThrottleService::GetInstance()->RecordFailedAttempt($user->username);
			}

			throw new \Exception('The current password is required ' . $purpose . ', and did not match');
		}

		if ($throttle)
		{
			LoginThrottleService::GetInstance()->ClearAttempts($user->username);
		}

		return $user->password;
	}

	/**
	 * Creates a user (password hashed with Argon2id) and grants the permission set
	 * configured as VICTUAL_DEFAULT_PERMISSIONS, plus SELF_SERVICE_PERMISSIONS.
	 *
	 * VICTUAL_DEFAULT_PERMISSIONS is empty by default. It used to be ['ADMIN'], which made
	 * every user this method creates an administrator - including the ones the reverse proxy
	 * backend creates on first sight of a username, where there is no creator to bound the
	 * grant against at all. Sweep finding S5. Callers who do have a creator check the grant
	 * against them first (User::CheckMayGrant).
	 *
	 * Every path that creates an account in the application reaches this method: POST
	 * /api/users and the reverse proxy backend's creation on first sight of a username.
	 * SELF_SERVICE_PERMISSIONS is not bounded by the creator the way VICTUAL_DEFAULT_PERMISSIONS
	 * is (User::CheckMayGrant() in UsersApiController::CreateUser()): the creator does not choose
	 * it, every account receives it, and it confers reads every account has always had.
	 *
	 * @param string|null $password Null for an account that is not to have a local password.
	 *                              Random bytes are hashed in its place and discarded, so
	 *                              nothing can ever match, and the account is marked
	 *                              password_unusable
	 * @return \LessQL\Row The new users row
	 */
	public function CreateUser(string $username, ?string $firstName, ?string $lastName, ?string $password, ?string $pictureFileName = null)
	{
		return DatabaseService::GetInstance()->InTransaction(function () use ($username, $firstName, $lastName, $password, $pictureFileName)
		{
			$newUserRow = DatabaseService::GetInstance()->FetchCredentialRow(
				'users',
				'INSERT INTO users (username, first_name, last_name, password, password_unusable, picture_file_name) VALUES (?, ?, ?, ?, ?, ?) RETURNING *',
				[$username, $firstName, $lastName, password_hash($password ?? random_bytes(32), PASSWORD_ARGON2ID), $password === null ? 1 : 0, $pictureFileName]
			);
			$permList = [];

			foreach (array_unique(array_merge($this->GetDefaultPermissionIds(), $this->GetSelfServicePermissionIds())) as $permissionId)
			{
				$permList[] = [
					'user_id' => $newUserRow->id,
					'permission_id' => $permissionId
				];
			}

			if (!empty($permList))
			{
				$this->DB->user_permissions()->insert($permList);
			}

			foreach (RolesService::GetInstance()->GetDefaultRoleIds() as $roleId)
			{
				$this->DB->user_roles()->insert(['user_id' => $newUserRow->id, 'role_id' => $roleId]);
			}

			return $newUserRow;
		});
	}

	/**
	 * The password migration 0027 gives the account it creates, and the one every
	 * installation seeded before InitialDataSeeder stopped using it still has.
	 */
	const SEEDED_DEFAULT_PASSWORD = 'admin';

	/**
	 * The administrator the first migration creates. It is the first row of users, in the baseline
	 * and in migration 0027 alike, and ids are not given out twice.
	 */
	const BOOTSTRAP_ADMIN_ID = 1;

	/**
	 * Raises the must-change flag when the password just used to log in is the publicly
	 * known default, so that MustChangePassword() can answer without hashing anything.
	 *
	 * A stored flag rather than a check, because checking means running password_verify()
	 * against the seeded password on every request - an Argon2id verification, which is
	 * expensive by design. Only the login path ever sees a plaintext password, so that is
	 * where the question is answered.
	 *
	 * It is a column on `users` (migration 0265) and not a user setting. It was a setting
	 * until review of PR #68 pointed out what that means: a setting is a bag its owner can
	 * empty, and `DELETE /api/user/settings/must_change_password` lifted the restriction
	 * without changing any password. Authentication state does not go somewhere its subject
	 * can reach.
	 *
	 * **Raises only; never clears.** Changing the password (EditUser()) is what clears it.
	 * It used to be cleared here too, whenever the password used was not "admin", which was
	 * the same thing while "admin" was the only reason the flag was ever set. It is not the
	 * only reason now: a first migration that generates the administrator's password sets
	 * the flag as well (DatabaseMigrationService::FlagGeneratedAdminPasswordForChange()),
	 * because that password has been printed to a log - and logging in with it is exactly
	 * what must not lift the requirement to change it.
	 *
	 * Written only when the answer changes, so an ordinary login is still a read.
	 */
	public function RecordPasswordUsedAtLogin(int $userId, string $plaintextPassword): void
	{
		if ($plaintextPassword !== self::SEEDED_DEFAULT_PASSWORD)
		{
			return;
		}

		$user = $this->DB->users($userId);

		if ($user !== null && (int)$user->must_change_password !== 1)
		{
			$user->update(['must_change_password' => 1]);
		}
	}

	/**
	 * Whether this account has to change its password before it may do anything else:
	 * it logged in with the publicly known default, or it is the first administrator and
	 * its password was generated and printed to the migrate log.
	 */
	public function MustChangePassword($userId): bool
	{
		$user = $this->DB->users($userId);

		return $user !== null && (int)$user->must_change_password === 1;
	}

	/** The user's row, or null when there is none. */
	public function FindUser(int $userId)
	{
		return $this->DB->users($userId);
	}

	public function IsAgent(int $userId): bool
	{
		return $this->FindUser($userId)?->kind === 'agent';
	}

	/** An independent agent starts with no human defaults, password or delegated authority. */
	public function CreateAgent(string $username, ?string $firstName, ?string $lastName, int $administratorId, ?string $pictureFileName): void
	{
		DatabaseService::GetInstance()->ExecuteCredentialStatement(
			"INSERT INTO users (username, first_name, last_name, kind, administrator_id, password, password_unusable, picture_file_name)
			 VALUES (?, ?, ?, 'agent', ?, '', 1, ?)",
			[$username, $firstName, $lastName, $administratorId, $pictureFileName]
		);
	}

	/** The same enabled human administrators appear in the form and qualify under the grant lock. */
	public function GetAgentAdministrators(): array
	{
		$ids = User::IdsOfUsersHolding(User::PERMISSION_ADMIN);
		if (empty($ids)) return [];

		$admins = [];
		foreach ($this->DB->users()->select('id, username')->where('id', $ids)
			->where('kind', 'human')->where('disabled_at IS NULL')->orderBy('username') as $person)
		{
			$admins[$person->id] = $person;
		}
		return $admins;
	}

	public function AssignAgentAdministrator(int $agentId, int $administratorId): void
	{
		if (!isset($this->GetAgentAdministrators()[$administratorId]))
		{
			throw new EInvalidApiQuery('Choose an enabled human administrator');
		}
		$this->DB->users()->where('id', $agentId)->where('kind', 'agent')->update(['administrator_id' => $administratorId]);
	}

	/** Run under the grant lock, including after a group or role edit that can remove ADMIN. */
	public function CheckAgentAdministrators(): void
	{
		$agents = $this->DB->users()->select('id, administrator_id')->where('kind', 'agent')->fetchAll();
		if (empty($agents)) return;

		$active = $this->GetAgentAdministrators();
		foreach ($agents as $agent)
		{
			if (!isset($active[$agent->administrator_id]))
			{
				throw new EInvalidApiQuery('Each agent needs an enabled human administrator. Reassign the agent first.');
			}
		}
	}

	/** Keep human responses unchanged and identify agents on both user endpoints. */
	public function WithAgentDetails(array $rows): array
	{
		$admins = [];
		foreach ($this->DB->users()->select('id, administrator_id')->where('kind', 'agent') as $agent)
		{
			$admins[$agent->id] = (int)$agent->administrator_id;
		}
		foreach ($rows as $row)
		{
			if (isset($admins[$row->id]))
			{
				$row->kind = 'agent';
				$row->administrator_id = $admins[$row->id];
			}
		}
		return $rows;
	}

	/**
	 * Whether the user is disabled (ADR-0067 decision 6). Read from the database for every
	 * request, so that disabling somebody takes effect on their next one. A user that does
	 * not exist is not disabled: no credential resolves to one.
	 */
	public function IsDisabled(int $userId): bool
	{
		return $this->DB->users($userId)?->disabled_at !== null;
	}

	/**
	 * Disables the user, which refuses every credential they have from the next request on,
	 * and ends their sessions, so that enabling them again does not bring an old browser
	 * session back. Everything else stays, API keys included: those work again once the
	 * user is enabled. A user who is already disabled keeps the original time.
	 *
	 * Call it inside RolesService::Mutate(), whose lock serialises it with other changes to
	 * who is an administrator. Without the lock two administrators could disable each other.
	 *
	 * @throws EInvalidApiQuery When the user does not exist, or is the last enabled
	 *                          administrator who can log in with a password
	 */
	public function DisableUser(int $userId): void
	{
		$user = $this->DB->users($userId);

		if ($user === null)
		{
			throw new EInvalidApiQuery('User does not exist');
		}

		if ($user->disabled_at !== null)
		{
			return;
		}

		if ($this->GetEnabledPasswordAdministratorIds() === [$userId])
		{
			throw new EInvalidApiQuery('The last enabled administrator with a usable local password cannot be disabled');
		}

		$user->update(['disabled_at' => Instant::Now()]);
		SessionService::GetInstance()->RemoveOtherSessions($userId);
	}

	/**
	 * Enables a disabled user again. Does nothing for a user who is enabled.
	 *
	 * @throws EInvalidApiQuery When the user does not exist
	 */
	public function EnableUser(int $userId): void
	{
		$user = $this->DB->users($userId);

		if ($user === null)
		{
			throw new EInvalidApiQuery('User does not exist');
		}

		if ($user->disabled_at !== null)
		{
			$user->update(['disabled_at' => null]);
		}
	}

	/**
	 * The enabled users who hold ADMIN and whose stored password is one somebody can log in
	 * with: a password hash, and not one made from random bytes (password_unusable).
	 *
	 * @return int[]
	 */
	public function GetEnabledPasswordAdministratorIds(): array
	{
		$ids = [];

		foreach (User::IdsOfUsersHolding(User::PERMISSION_ADMIN) as $id)
		{
			$user = $this->DB->users($id);

			if ($user !== null && $user->disabled_at === null && (int)$user->password_unusable === 0
				&& password_get_info((string)$user->password)['algo'] !== null)
			{
				$ids[] = $id;
			}
		}

		return $ids;
	}

	/**
	 * Deletes the users row (only that row - related rows like sessions or
	 * permissions are not cleaned up here).
	 */
	public function DeleteUser($userId)
	{
		if ($this->DB->users()->where('administrator_id', $userId)->fetch() !== null)
		{
			throw new EInvalidApiQuery('Reassign this user’s agents before deleting the administrator');
		}
		$row = $this->DB->users($userId);
		$row->delete();
	}

	/**
	 * Updates a user's profile; the password is only changed (re-hashed with Argon2id)
	 * when a non-empty one is given.
	 *
	 * A changed password revokes every other session of this account
	 * (SessionService::RemoveOtherSessions()) - issue #513: without it, a session opened
	 * with a compromised or bootstrap credential outlived the rotation meant to end its
	 * access, and `must_change_password` cleared under it regardless. $actingSessionKey is
	 * the session, if any, that authenticated the request making this change; $isSelf is
	 * whether that request's caller is $userId itself. An administrator resetting somebody
	 * else's password passes $isSelf = false, and their own session - a different user's
	 * row - is never excepted regardless of what $actingSessionKey names, so every one of
	 * $userId's sessions clears.
	 *
	 * When $isSelf and the account was flagged before this call, the acting session is not
	 * spared either (validator round 2 on issue #513): every session on a flagged account,
	 * that one included, was opened under the very credential this rotation exists to get
	 * away from, and none of them is the proof that the change is legitimate - the current
	 * password submitted with this request is. So all of them are revoked, and when there
	 * was a browser session to begin with ($actingSessionKey not null) a fresh one replaces
	 * it, exactly as a new login would issue - the return value, non-null exactly then, for
	 * the caller to set as the response's session cookie. An API-key-authenticated forced
	 * change ($actingSessionKey null) revokes without minting a replacement: there was no
	 * browser session to keep alive in the first place.
	 *
	 * An ordinary (unflagged) self password change keeps behaving as it always has: every
	 * other session is revoked and the acting one - proven by the very request making the
	 * change - is spared, so changing one's own password does not log that browser out.
	 * API keys are a separate credential and are deliberately left alone throughout.
	 *
	 * A password change locks the users row before it reads the flag and the hash, so that
	 * two changes of one account run one after the other. The caller holds the transaction
	 * that keeps the lock. $acceptedPasswordHash is what CheckCurrentPassword() returned, or
	 * null when no current password was asked for (an administrator's reset). When the
	 * stored hash is another one by now, the current password that was checked is no longer
	 * the current one, and the change is refused. That is not a wrong guess, so no failed
	 * attempt is recorded (issue #1296).
	 *
	 * @return string|null The new session key to set as the response's cookie in place of
	 *                      the one just revoked, or null when no replacement was minted
	 * @throws \Exception When the user does not exist
	 * @throws EInvalidApiQuery When the password was changed after it was checked
	 */
	public function EditUser(int $userId, string $username, ?string $firstName, ?string $lastName, ?string $password, ?string $pictureFileName = null, ?string $actingSessionKey = null, bool $isSelf = false, #[\SensitiveParameter] ?string $acceptedPasswordHash = null): ?string
	{
		if (!$this->UserExists($userId))
		{
			throw new \Exception('User does not exist');
		}

		$user = $this->DB->users($userId);

		if ($password == null || empty($password))
		{
			$user->update([
				'username' => $username,
				'first_name' => $firstName,
				'last_name' => $lastName,
				'picture_file_name' => $pictureFileName
			]);

			return null;
		}

		$locked = DatabaseService::GetInstance()->ExecuteCredentialStatement('SELECT password, must_change_password FROM users WHERE id = ? FOR UPDATE', [$userId])->fetch(\PDO::FETCH_ASSOC);

		if ($locked === false)
		{
			throw new \Exception('User does not exist');
		}

		if ($acceptedPasswordHash !== null && !hash_equals($acceptedPasswordHash, $locked['password']))
		{
			throw new EInvalidApiQuery('The password was changed by another request in the meantime');
		}

		$wasFlagged = (int)$locked['must_change_password'] === 1;

		// Whatever the password is now, it is not the seeded default any more - unless somebody
		// deliberately set it back to that, which the next login will notice. Written in the same
		// update as the password so the two cannot come apart.
		DatabaseService::GetInstance()->ExecuteCredentialStatement(
			'UPDATE users SET username = ?, first_name = ?, last_name = ?, password = ?, picture_file_name = ?, must_change_password = 0, password_unusable = 0 WHERE id = ?',
			[$username, $firstName, $lastName, password_hash($password, PASSWORD_ARGON2ID), $pictureFileName, $userId]
		);

		$sessionService = SessionService::GetInstance();

		if ($isSelf && $wasFlagged)
		{
			$newSessionKey = $actingSessionKey === null ? null : $sessionService->CreateSessionInPlaceOf($userId, $actingSessionKey);
			$sessionService->RemoveOtherSessions($userId, $newSessionKey);

			return $newSessionKey;
		}

		$sessionService->RemoveOtherSessions($userId, $actingSessionKey);

		return null;
	}

	/** @var array<int|string, array<string, mixed>> Per-request settings cache: [user id => [key => value]] */
	private static $UserSettingsCache = [];

	/**
	 * One setting value for the user, falling back to the $VICTUAL_DEFAULT_USER_SETTINGS
	 * default and finally null. Cached per request.
	 *
	 * @param int $userId
	 * @param string $settingKey
	 * @return mixed
	 */
	public function GetUserSetting($userId, $settingKey)
	{
		if (!array_key_exists($userId, self::$UserSettingsCache))
		{
			self::$UserSettingsCache[$userId] = [];
		}

		if (array_key_exists($settingKey, self::$UserSettingsCache[$userId]))
		{
			return self::$UserSettingsCache[$userId][$settingKey];
		}

		$value = $this->GetUncachedUserSetting($userId, $settingKey);
		self::$UserSettingsCache[$userId][$settingKey] = $value;
		return $value;
	}

	/** Reads the current override and falls back to the live, typed configuration. */
	public function GetUncachedUserSetting($userId, $settingKey)
	{
		$statement = DatabaseService::GetInstance()->ExecuteDbQuery($this->UserSettingOverridesSql() . ' AND key = ?', [$userId, $settingKey]);
		$settingRow = $statement->fetch(\PDO::FETCH_ASSOC);
		if ($settingRow !== false)
		{
			return $settingRow['value'];
		}

		global $VICTUAL_DEFAULT_USER_SETTINGS;
		return $VICTUAL_DEFAULT_USER_SETTINGS[$settingKey] ?? null;
	}

	private function UserSettingOverridesSql(): string
	{
		if (DatabaseService::GetInstance()->GetDialect()->GetName() === 'sqlite')
		{
			return 'SELECT key, value FROM user_settings WHERE user_id = ?';
		}

		// The database defaults are synced as text at migration time.
		return 'SELECT key, value FROM public.user_settings_resolved WHERE user_id = ? AND is_override IS TRUE';
	}

	/**
	 * All settings of the user as [key => value], with $VICTUAL_DEFAULT_USER_SETTINGS
	 * filling in every key the user has not overridden.
	 *
	 * @param int $userId
	 * @return array<string, mixed>
	 */
	public function GetUserSettings($userId)
	{
		$settings = [];
		$statement = DatabaseService::GetInstance()->ExecuteDbQuery($this->UserSettingOverridesSql(), [$userId]);
		foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $settingRow)
		{
			$settings[$settingRow['key']] = $settingRow['value'];
		}

		// Use the configured default values for all missing settings
		global $VICTUAL_DEFAULT_USER_SETTINGS;
		return array_merge($VICTUAL_DEFAULT_USER_SETTINGS, $settings);
	}

	/**
	 * All users via the users_dto view, i.e. without password hashes and with
	 * display_name precomputed.
	 */
	public function GetUsersAsDto(): Result
	{
		return $this->DB->users_dto();
	}

	/**
	 * Inserts or updates one setting for the user and refreshes the request cache.
	 */
	public function SetUserSetting($userId, $settingKey, $settingValue)
	{
		if (!array_key_exists($userId, self::$UserSettingsCache))
		{
			self::$UserSettingsCache[$userId] = [];
		}
		self::$UserSettingsCache[$userId][$settingKey] = $settingValue;

		$settingRow = $this->DB->user_settings()->where('user_id = :1 AND key = :2', $userId, $settingKey)->fetch();
		if ($settingRow !== null)
		{
			$settingRow->update([
				'value' => $settingValue,
				'row_updated_timestamp' => Instant::Now()
			]);
		}
		else
		{
			$settingRow = $this->DB->user_settings()->createRow([
				'user_id' => $userId,
				'key' => $settingKey,
				'value' => $settingValue
			]);
			$settingRow->save();
		}
	}

	/**
	 * Removes one stored setting for the user (reverting it to the configured default)
	 * and evicts it from the request cache.
	 */
	public function DeleteUserSetting($userId, $settingKey)
	{
		if (!array_key_exists($userId, self::$UserSettingsCache))
		{
			self::$UserSettingsCache[$userId] = [];
		}
		unset(self::$UserSettingsCache[$userId][$settingKey]);

		$this->DB->user_settings()->where('user_id = :1 AND key = :2', $userId, $settingKey)->delete();
	}

	private function UserExists($userId)
	{
		$userRow = $this->DB->users()->where('id = :1', $userId)->fetch();
		return $userRow !== null;
	}

	/**
	 * Test-only: clears the per-request user settings cache.
	 *
	 * Named for what it clears rather than "ResetInstancesForTest", which would read as an
	 * override of BaseService::ResetInstancesForTest() - it is not one: $UserSettingsCache
	 * is declared directly on this class, not on any cached BaseService instance, so
	 * clearing $Instances does not touch it and a fresh UsersService instance would still
	 * read this stale, schema-bound array. Called from
	 * PgsqlSchemaTestCase::setUpBeforeClass() only.
	 *
	 * @internal Test support only
	 */
	public static function ResetCachesForTest()
	{
		self::$UserSettingsCache = [];
	}
}
