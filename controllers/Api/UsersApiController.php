<?php

namespace Victual\Controllers\Api;

use Victual\Controllers\Users\PermissionSourcePolicy;
use Victual\Controllers\Users\User;
use Victual\Middleware\Auth\SessionCookie;
use Victual\Services\ApiKeyService;
use Victual\Services\AuthAuditService;
use Victual\Services\OAuth\AccessTokenGrants;
use Victual\Services\ConsumptionException;
use Victual\Services\ConsumptionRefillService;
use Victual\Services\UsersService;
use Victual\Services\RolesService;
use Victual\Services\DatabaseService;
use Victual\Services\SessionService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpForbiddenException;

/**
 * Serves the /api/users endpoints (user management and permission assignment)
 * and the /api/user endpoints (currently authenticated user and its settings).
 */
class UsersApiController extends BaseApiController
{
	protected const NUMERIC_BODY_FIELDS = ['permission_id'];

	private static function RefuseAgentPassword(array $body): void
	{
		if (array_key_exists('password', $body) || array_key_exists('password_base64', $body))
		{
			throw new EInvalidApiQuery('An agent cannot have a password');
		}
	}

	/** GET /api/permission-sources/{kind}/{id} - effective leaves and their contributors. */
	public function PermissionSources(Request $request, Response $response, array $args)
	{
		return $this->HandleApiCall($response, fn () =>
			$this->ApiResponse($response, PermissionSourcePolicy::Explain($request, $args)));
	}

	/**
	 * POST /api/users/{userId}/permissions - assigns the permission given by the body
	 * field permission_id to the user. Requires USER_PERMISSIONS_UPDATE (403 otherwise), that
	 * the caller may administer the target user, and that the caller holds everything the
	 * grant would confer. Returns 204 on success, 400 when permission_id names no
	 * permission, or a 400 error response.
	 */
	public function AddPermission(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_USER_PERMISSIONS_UPDATE);

		return $this->HandleApiCall($response, function () use ($args, $request, $response)
		{
			return RolesService::GetInstance()->Mutate($request, User::PERMISSION_USER_PERMISSIONS_UPDATE, function () use ($args, $request, $response)
			{
				$requestBody = $this->GetParsedAndFilteredRequestBody($request);

				if (!isset($requestBody['permission_id']))
				{
					throw new EInvalidApiQuery('permission_id is required');
				}

				if ($this->DB->users($args['userId']) === null)
				{
					throw new EInvalidApiQuery('User does not exist');
				}
				User::CheckMayAdminister($request, (int)$args['userId']);
				User::CheckMayGrant($request, [$requestBody['permission_id']]);

				$this->DB->user_permissions()->createRow([
					'user_id' => $args['userId'],
					'permission_id' => $requestBody['permission_id']
				])->save();
				return $this->EmptyApiResponse($response);
			});
		});
	}

	/**
	 * POST /api/users - creates a new user from the body fields username, first_name,
	 * last_name, password (alternatively password_base64, which is decoded into
	 * password) and picture_file_name. Requires USER_ACCOUNTS_CREATE (403
	 * otherwise). Returns 204 on success or a 400 error response.
	 */
	public function CreateUser(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_USER_ACCOUNTS_CREATE);

		// DEFAULT_PERMISSIONS is what the new account is given, so creating a user is a
		// grant and is bounded by what the creator holds. It used to be ['ADMIN'], which
		// meant an account holding only USERS_CREATE could create an administrator and log
		// in as it - a direct escalation past the permission model. Sweep finding S5.
		User::CheckMayGrant($request, UsersService::GetInstance()->GetDefaultPermissionIds());
		RolesService::GetInstance()->CheckMayAssign($request, RolesService::GetInstance()->GetDefaultRoleIds());

		$requestBody = $this->GetParsedAndFilteredRequestBody($request);

		return $this->HandleApiCall($response, function () use ($requestBody, $response, $request)
		{
			return RolesService::GetInstance()->Mutate($request, User::PERMISSION_USER_ACCOUNTS_CREATE, function () use ($requestBody, $response, $request)
			{
				User::CheckMayGrant($request, UsersService::GetInstance()->GetDefaultPermissionIds());
				RolesService::GetInstance()->CheckMayAssign($request, RolesService::GetInstance()->GetDefaultRoleIds());
				if ($requestBody === null)
				{
					throw new EInvalidApiQuery('Request body could not be parsed (probably invalid JSON format or missing/wrong Content-Type header)');
				}

				if (array_key_exists('administrator_id', $requestBody))
				{
					throw new EInvalidApiQuery('The creating administrator is responsible for a new agent');
				}
				if (($requestBody['kind'] ?? null) === 'agent')
				{
					$this->RequireHumanAdministrator($request);
					self::RefuseAgentPassword($requestBody);
					self::RequireNullableString($requestBody, 'first_name');
					self::RequireNullableString($requestBody, 'last_name');
					self::RequireNullableString($requestBody, 'picture_file_name');
					UsersService::GetInstance()->CreateAgent(self::RequiredField($requestBody, 'username'),
						$requestBody['first_name'] ?? null, $requestBody['last_name'] ?? null, VICTUAL_USER_ID,
						$requestBody['picture_file_name'] ?? null);
					return $this->EmptyApiResponse($response);
				}
				if (array_key_exists('kind', $requestBody) && $requestBody['kind'] !== 'human')
				{
					throw new EInvalidApiQuery('Unknown user kind');
				}
				$requestBody = self::WithDecodedPassword($requestBody, 'password');

				UsersService::GetInstance()->CreateUser(
					self::RequiredField($requestBody, 'username'),
					$requestBody['first_name'] ?? null,
					$requestBody['last_name'] ?? null,
					self::CreatedUserPassword($requestBody),
					$requestBody['picture_file_name'] ?? null
				);

				return $this->EmptyApiResponse($response);
			});
		});
	}

	/**
	 * DELETE /api/users/{userId} - deletes the given user.
	 * Requires USER_ACCOUNTS_DELETE (403 otherwise).
	 * Returns 204 on success or a 400 error response.
	 */
	public function DeleteUser(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_USER_ACCOUNTS_DELETE);
		User::CheckMayAdminister($request, (int)$args['userId']);

		return $this->HandleApiCall($response, function () use ($args, $response, $request)
		{
			return RolesService::GetInstance()->Mutate($request, User::PERMISSION_USER_ACCOUNTS_DELETE, function () use ($args, $response, $request)
			{
				User::CheckMayAdminister($request, (int)$args['userId']);
				UsersService::GetInstance()->DeleteUser($args['userId']);
				return $this->EmptyApiResponse($response);
			});
		});
	}

	/**
	 * POST /api/users/{userId}/disable - refuses every credential of the user from their next
	 * request on and ends their sessions (ADR-0067 decision 6). Requires the
	 * USER_ACCOUNTS_UPDATE permission, which USERS_EDIT confers, and that the caller may administer the user (403 otherwise). Returns 204,
	 * also for a user who is already disabled, or a 400 error response, in particular for
	 * the last enabled administrator with a usable local password.
	 */
	public function DisableUser(Request $request, Response $response, array $args)
	{
		return $this->ChangeUserState($request, $response, (int)$args['userId'], fn(int $userId) => UsersService::GetInstance()->DisableUser($userId));
	}

	/**
	 * POST /api/users/{userId}/enable - lets a disabled user in again. Requires what
	 * disabling requires. Returns 204, also for a user who is enabled, or a 400 error response.
	 */
	public function EnableUser(Request $request, Response $response, array $args)
	{
		return $this->ChangeUserState($request, $response, (int)$args['userId'], fn(int $userId) => UsersService::GetInstance()->EnableUser($userId));
	}

	private function ChangeUserState(Request $request, Response $response, int $userId, callable $change): Response
	{
		User::CheckPermission($request, User::PERMISSION_USER_ACCOUNTS_UPDATE);

		return $this->HandleApiCall($response, function () use ($request, $response, $userId, $change)
		{
			return RolesService::GetInstance()->Mutate($request, User::PERMISSION_USER_ACCOUNTS_UPDATE, function () use ($request, $response, $userId, $change)
			{
				User::CheckMayAdminister($request, $userId);
				$change($userId);

				return $this->EmptyApiResponse($response);
			});
		});
	}

	/**
	 * PUT /api/users/{userId} - updates the given user with the body fields username,
	 * first_name, last_name, password (alternatively password_base64) and
	 * picture_file_name. Requires USERS_EDIT_SELF when editing the own account,
	 * USER_ACCOUNTS_UPDATE otherwise (403 when missing), and in the second case that the target
	 * holds nothing the caller does not.
	 *
	 * $mustChangePassword is the one exception to the permission gate, and only to it: a
	 * flagged account may lack USERS_EDIT_SELF entirely - that is what the flag can mean -
	 * so this route cannot make the permission a precondition for the one write that
	 * resolves the flag (issue #514). What the flag does NOT do is widen what that write
	 * may touch: RefuseChangesBeyondThePassword() below applies to every flagged self-edit,
	 * whether or not USERS_EDIT_SELF happens to also be held (validator round 2) - ADMIN,
	 * ADULT and CHILD all grant it, so a flagged account holding one of those roles is
	 * restricted exactly like a flagged account holding nothing.
	 *
	 * Changing one's own password additionally requires the current one, in the body field
	 * current_password (or current_password_base64). Sweep finding S6: without it, a
	 * borrowed session or an unlocked browser is enough to take an account over
	 * permanently, and the person it belongs to finds out when they cannot log in.
	 *
	 * Returns 204 on success, a 403 when a flagged account's request touches more than the
	 * password, or a 400 error response.
	 */
	public function EditUser(Request $request, Response $response, array $args)
	{
		$isSelf = $args['userId'] == VICTUAL_USER_ID;
		$targetUserId = (int)$args['userId'];
		$mustChangePassword = $isSelf && UsersService::GetInstance()->MustChangePassword($targetUserId);
		// Only the permission check itself is conditional on lacking USERS_EDIT_SELF - see
		// the docblock above. Also decides which of Mutate()/InTransaction() wraps the
		// write below: Mutate()'s recheck exists to close a race against a permission grant,
		// and an account that never held the permission has none to race.
		$forcedRotationOnly = $mustChangePassword && !User::HasPermissions(User::PERMISSION_USERS_EDIT_SELF);

		if ($isSelf)
		{
			if (!$forcedRotationOnly)
			{
				User::CheckPermission($request, User::PERMISSION_USERS_EDIT_SELF);
			}
		}
		else
		{
			User::CheckPermission($request, User::PERMISSION_USER_ACCOUNTS_UPDATE);
			// USERS_EDIT used to be enough to rewrite an administrator's password - and
			// USERS_CREATE resolves to USERS_EDIT, so creating users was enough too.
			// Sweep finding S6.
			User::CheckMayAdminister($request, $targetUserId);
		}

		$requestBody = $this->GetParsedAndFilteredRequestBody($request);

		// The session, if any, that authenticated this very request. Read off the cookie
		// and re-validated here rather than trusted on its presence alone: a dead session
		// cookie can still ride along on a request DefaultAuthMiddleware actually
		// authenticated by API key (a browser tab that logged out elsewhere, or a client
		// that sends both credential types), and IsValidSession() is what tells a live
		// session apart from a stale value that happens to still be there (validator round
		// 2 - the previous comment here claimed presence alone was enough, which is false in
		// exactly that case). Passed through to UsersService::EditUser() so a password
		// change can keep this one session alive while revoking every other, and so it
		// knows whether there is a browser session at all to mint a replacement for when
		// the account was flagged (issue #513).
		//
		// Round 9 (CodeRabbit): valid alone is not enough - it must also belong to the
		// account this request is authenticated as, $targetUserId when $isSelf. Under
		// DISABLE_AUTH or externally managed (reverse-proxy) authentication, VICTUAL_USER_ID
		// is not derived from this cookie at all, so a live cookie left over from some other
		// account can still ride along; treating it as "the acting session" let a flagged
		// self-edit under DISABLE_AUTH mint a fresh session for the wrong account entirely.
		// Issue #571: the cookie is the acting session only when the actor is editing their
		// own account. Without $isSelf, DISABLE_AUTH and reverse-proxy authentication both
		// make VICTUAL_USER_ID identical for every request regardless of which cookie rode
		// along, so an administrator resetting user X's password from a browser that also
		// carries X's live session cookie had that cookie accepted as "the acting session"
		// merely because it belonged to $targetUserId - sparing X's session from an edit
		// that is the administrator's, not a self-edit.
		$rawSessionCookie = $request->getCookieParams()[SessionService::SESSION_COOKIE_NAME] ?? null;
		$actingSessionKey = ($isSelf
			&& $rawSessionCookie !== null
			&& SessionService::GetInstance()->IsValidSession($rawSessionCookie)
			&& SessionService::GetInstance()->GetUserBySessionKey($rawSessionCookie)?->id == $targetUserId)
			? $rawSessionCookie
			: null;

		return $this->HandleApiCall($response, function () use ($isSelf, $mustChangePassword, $forcedRotationOnly, $requestBody, $response, $request, $targetUserId, $actingSessionKey)
		{
			if ($requestBody === null)
			{
				throw new EInvalidApiQuery('Request body could not be parsed (probably invalid JSON format or missing/wrong Content-Type header)');
			}

			$stored = $this->DB->users($targetUserId);
			if (array_key_exists('kind', $requestBody) && $requestBody['kind'] !== $stored?->kind)
			{
				throw new EInvalidApiQuery('The user kind cannot be changed');
			}
			if ($stored?->kind === 'agent')
			{
				self::RefuseAgentPassword($requestBody);
			}
			$requestBody = self::WithDecodedPassword($requestBody, 'password');
			$requestBody = self::WithDecodedPassword($requestBody, 'current_password');

			// Fetched here for the field-scope check below (when flagged) and for the
			// omitted-field defaulting immediately after. Deliberately not reused for the
			// omitted-picture_file_name write value in $write, below: that read happens as
			// late as possible, immediately before the write itself, so it is not this
			// snapshot going stale that a concurrent picture change would be lost to
			// (non-blocking finding, validator round 4).
			// Round 9: BaseAuthMiddleware's own guidance to a flagged account
			// (BaseAuthMiddleware::PasswordChangeRequired()) is to send "the new password
			// and current_password" - nothing else. Followed literally, that request has no
			// username at all, which used to fail RequiredField() below before it ever
			// reached the field-scope check this account is actually subject to; adding
			// username but not first_name/last_name/picture_file_name used to fail that
			// check instead, since an omitted key there meant "blank this out", not "leave
			// it". On the flagged path only, an omitted username/first_name/last_name/
			// picture_file_name now means "keep the stored value" - a field that IS present
			// and differs from what is stored is untouched by this and still refused below,
			// exactly as before.
			if ($mustChangePassword && $stored !== null)
			{
				$requestBody = self::WithStoredValuesForOmittedFields($requestBody, $stored);
			}

			// Everything below that does not depend on the stored password hash runs ahead
			// of CheckCurrentPassword() - username's presence, every field's type, whether a
			// change is even being attempted, and (for a flagged account) whether anything
			// but the password is being changed - so a malformed or out-of-scope request is
			// refused identically whatever the submitted current password happens to be.
			// Validator round 2 found the previous order let a bundled rename answer
			// differently depending on whether the guessed password was right (issue #514):
			// "must only change the password" for a correct guess, "did not match" for a
			// wrong one - an oracle for the password itself, from a field the password check
			// has nothing to do with.
			$username = self::RequiredField($requestBody, 'username');

			// Round 3: an array (or other non-string, non-null) value for a field
			// UsersService::EditUser()/CheckCurrentPassword() type-hints as ?string reached
			// a TypeError - an \Error, which HandleApiCall() deliberately does not catch -
			// instead of the ordinary 400 every other malformed field gets. Because that
			// crash happened only in $write, after a correct current_password had already
			// cleared the throttle counter inside CheckCurrentPassword(), whether the crash
			// happened at all told an attacker whether their guess was right, and did it for
			// free (the throttle counter was already cleared by the time it happened).
			foreach (['first_name', 'last_name', 'password', 'current_password', 'picture_file_name'] as $stringField)
			{
				self::RequireNullableString($requestBody, $stringField);
			}

			// An account that has to change its password reaches this route through
			// BaseAuthMiddleware's allowlist for that purpose alone. So it must actually change
			// it: otherwise the one route left open is a way to rename the account - "admin"
			// to something the operator does not know - without the change it exists for.
			// And to something else: re-saving the printed or default password would clear
			// the flag and leave that password in place. Found by CodeRabbit on PR #213.
			if ($mustChangePassword)
			{
				if (empty($requestBody['password'] ?? null))
				{
					throw new EInvalidApiQuery('This account must change its password: send the new password and current_password');
				}

				if ($requestBody['password'] === ($requestBody['current_password'] ?? null))
				{
					throw new EInvalidApiQuery('The new password must differ from the current one');
				}

				// Keyed on the flag itself, not on lacking USERS_EDIT_SELF - see this
				// method's docblock. Checked here, ahead of the password, for the oracle
				// reason above, and answered the way a missing permission is (403): this is
				// an authorization refusal, not a data one - the credential is never
				// authorized to touch these fields while flagged, regardless of whether the
				// password offered with the attempt is correct.
				self::RefuseChangesBeyondThePassword($request, $stored, $username, $requestBody);
			}

			$acceptedPasswordHash = null;
			if ($isSelf && !empty($requestBody['password'] ?? null))
			{
				// Throttled on every self password change now, not only the forced-rotation
				// bypass (issue #514's remaining subclaim): the validator found a wrong
				// guess free of cost on the ordinarily-permitted path, the same gap the
				// bypass had before it was throttled at all. A wrong guess here and a wrong
				// login password now share one per-username counter.
				// Before the transaction, which would roll a failed attempt back.
				$acceptedPasswordHash = UsersService::GetInstance()->CheckCurrentPassword($targetUserId, $requestBody['current_password'] ?? null, true);
			}

			// Set only inside $write, and read only after the transaction wrapping it has
			// committed - see the comment where it is read, below.
			$newSessionKey = null;

			$write = function () use ($isSelf, $username, $requestBody, $response, $request, $targetUserId, $actingSessionKey, $acceptedPasswordHash, &$newSessionKey)
			{
				if (!$isSelf) User::CheckMayAdminister($request, $targetUserId);
				if (array_key_exists('administrator_id', $requestBody))
				{
					$this->RequireHumanAdministrator($request);
					// The text purifier stringifies numbers. Validate the original JSON type.
					$id = $request->getParsedBody()['administrator_id'];
					if (!is_int($id) || $id < 1 || !UsersService::GetInstance()->IsAgent($targetUserId))
					{
						throw new EInvalidApiQuery('Only an agent takes an administrator ID');
					}
					UsersService::GetInstance()->AssignAgentAdministrator($targetUserId, $id);
				}

				// An omitted picture_file_name keeps whatever is already stored, rather than
				// silently nulling it out: the field-scope check above already reads an
				// absent key as "no attempted change" (userform.js omits it unless a picture
				// is being uploaded or deleted), but the write itself used to fall back to
				// null the same way an omitted first_name or last_name does, erasing a
				// stored picture on every ordinary form save that did not touch it - not only
				// a flagged one, since this is the same code either way (validator round 3).
				// first_name/last_name are not given the same treatment: unlike the picture,
				// the form always submits both, even blank ("" rather than omitted), so there
				// is no real "omitted" case for them to preserve, and an explicit null still
				// nulls out the picture as before.
				//
				// Read here, immediately before the write, rather than reusing the $stored
				// snapshot taken earlier for the field-scope check: that snapshot can already
				// be stale by the time this runs - CheckCurrentPassword() and, on the
				// ordinarily-permitted path, RolesService::Mutate()'s own lock acquisition
				// both take real time - and writing it back would silently undo a picture a
				// concurrent request changed in between (non-blocking finding, validator
				// round 4).
				$pictureFileName = array_key_exists('picture_file_name', $requestBody)
					? $requestBody['picture_file_name']
					: $this->DB->users($targetUserId)?->picture_file_name;

				$newSessionKey = UsersService::GetInstance()->EditUser(
					$targetUserId,
					$username,
					$requestBody['first_name'] ?? null,
					$requestBody['last_name'] ?? null,
					$requestBody['password'] ?? null,
					$pictureFileName,
					$actingSessionKey,
					$isSelf,
					$acceptedPasswordHash
				);

				return $this->EmptyApiResponse($response);
			};

			$result = $forcedRotationOnly
				// Not RolesService::Mutate(): that serializes a permission check with the
				// grants that could change its answer, and there is no grant to race here -
				// this path is authorized by the must_change_password flag and the current
				// password alone, and never by USERS_EDIT_SELF.
				? DatabaseService::GetInstance()->InTransaction($write)
				: RolesService::GetInstance()->Mutate($request, ($isSelf ? User::PERMISSION_USERS_EDIT_SELF : User::PERMISSION_USER_ACCOUNTS_UPDATE), $write);

			// Only after the transaction has committed - InTransaction()/Mutate() call
			// PDO::commit() after $write returns and before either of them returns to here,
			// so reaching this line at all means the write is durable. Setting the cookie
			// from inside $write, before commit, named a session a later failure could still
			// undo: a deferred constraint or trigger fails only at COMMIT, PostgreSQL then
			// rolls back the whole transaction automatically, and the validator's probe
			// showed exactly that - a 400 with the password, flag and sessions all intact,
			// but a Set-Cookie already sent for a session that was never actually created,
			// logging the browser out of an account whose credential never changed
			// (validator round 3).
			if ($newSessionKey !== null)
			{
				SessionCookie::Set($newSessionKey);
			}

			return $result;
		});
	}

	/**
	 * Refuses (400) when $field is present in the body and is not a string: without this,
	 * an array (or other non-string, non-null) value for a field UsersService::EditUser()
	 * or CheckCurrentPassword() type-hints as ?string reached a TypeError instead of the
	 * ordinary 400 every other malformed field gets - see EditUser()'s call site for why
	 * that crash was also an oracle (validator round 3).
	 *
	 * @throws EInvalidApiQuery
	 */
	private static function RequireNullableString(array $requestBody, string $field): void
	{
		if (isset($requestBody[$field]) && !is_string($requestBody[$field]))
		{
			throw new EInvalidApiQuery($field . ' must be a string');
		}
	}

	/**
	 * Refuses (leaving every stored field untouched) a flagged account's self-edit that
	 * asks to change anything but the password: $username - already validated required and
	 * passed in rather than re-read, since the caller needs it before this to close the
	 * oracle below - must equal what is stored, and so must first_name/last_name once an
	 * empty string is treated as equal to NULL **on both sides of the comparison**: a
	 * stored '' - which the create form, any edit-form save and
	 * ReverseProxyAuthenticator's auto-provisioning can all produce - must match a
	 * submitted "" exactly as a stored NULL does, or an account with '' names could never
	 * resubmit its own unchanged values at all (validator round 3 - the round 2 fix
	 * normalized only the submitted side, so a stored '' matched nothing, including an
	 * identical resubmitted ""). picture_file_name is compared only when the body actually
	 * names it: the form omits the field entirely unless a picture is being uploaded or
	 * deleted, so an absent key means no attempted change, never an attempt to null out an
	 * existing picture (validator round 2).
	 *
	 * $stored is nullable and read once by the caller (also used there to keep an omitted
	 * picture_file_name unchanged) rather than fetched again here; a null $stored means
	 * $userId does not exist, and every comparison below then refuses, which is correct -
	 * EditUser() throws its own "User does not exist" once the caller proceeds regardless.
	 *
	 * Applies whether or not the caller holds USERS_EDIT_SELF - see EditUser()'s docblock -
	 * and is answered as a 403 (HttpForbiddenException) rather than the usual 400: this is
	 * a refusal of what the credential may do while flagged, the same class of answer a
	 * missing permission gets, not a data-validation failure.
	 *
	 * @throws HttpForbiddenException When the body asks to change anything but the password
	 */
	private static function RefuseChangesBeyondThePassword(Request $request, $stored, string $username, array $requestBody): void
	{
		$blankAsNull = fn($value) => $value === '' ? null : $value;

		$pictureFileNameChanged = array_key_exists('picture_file_name', $requestBody)
			&& $requestBody['picture_file_name'] !== $stored?->picture_file_name;

		if ($username !== $stored?->username
			|| $blankAsNull($requestBody['first_name'] ?? null) !== $blankAsNull($stored?->first_name)
			|| $blankAsNull($requestBody['last_name'] ?? null) !== $blankAsNull($stored?->last_name)
			|| $pictureFileNameChanged)
		{
			throw new HttpForbiddenException($request, 'This account may only change its password until the required password change is made');
		}
	}

	/**
	 * On a flagged account's forced-rotation edit only: username, first_name, last_name
	 * and picture_file_name each default to their stored value when the key is entirely
	 * absent from the body - never when it is present, including present-and-null, which
	 * stays exactly what the caller sent for RefuseChangesBeyondThePassword() to judge.
	 *
	 * Round 9. BaseAuthMiddleware's own guidance to a flagged account
	 * (PasswordChangeRequired()'s 403 body) is to send only the new password and
	 * current_password - so a request shaped exactly like that guidance used to fail
	 * RequiredField('username') before ever reaching RefuseChangesBeyondThePassword(),
	 * and adding just a username still failed that check, since an omitted
	 * first_name/last_name/picture_file_name was read as an attempt to blank each one
	 * out rather than as "unchanged". This is what makes following the server's own
	 * advice actually work, without changing what "present and different" refuses.
	 */
	private static function WithStoredValuesForOmittedFields(array $requestBody, $stored): array
	{
		foreach (['username', 'first_name', 'last_name', 'picture_file_name'] as $field)
		{
			if (!array_key_exists($field, $requestBody))
			{
				$requestBody[$field] = $stored->$field;
			}
		}

		return $requestBody;
	}

	/**
	 * The body with a "<field>_base64" variant decoded into "<field>" and removed.
	 *
	 * The base64 form exists because a password may contain characters a client finds
	 * awkward to send; it is not a secret-keeping measure and never was.
	 */
	private static function WithDecodedPassword(array $requestBody, string $field): array
	{
		if (isset($requestBody[$field . '_base64']))
		{
			$requestBody[$field] = base64_decode($requestBody[$field . '_base64']);
		}

		unset($requestBody[$field . '_base64']);

		return $requestBody;
	}

	/**
	 * A body field that has to be there, refused as a client error when it is not.
	 *
	 * These used to be read straight out of the array and passed to a typed service
	 * parameter, so an absent one was a TypeError - which is an \Error rather than an
	 * \Exception, so it escaped HandleApiCall() and every catch before it and answered
	 * 500 with PHP's own message naming the file and line. POST /api/users with an empty
	 * body was exactly that.
	 *
	 * @throws EInvalidApiQuery
	 */
	private static function RequiredField(array $requestBody, string $field): string
	{
		if (!isset($requestBody[$field]) || !is_string($requestBody[$field]) || trim($requestBody[$field]) === '')
		{
			throw new EInvalidApiQuery($field . ' is required');
		}

		return $requestBody[$field];
	}

	/**
	 * The password to store for a newly created user (round 6, extended round 8 -
	 * issue #549's class of defect, twice over). Every mode but the three below still
	 * requires the client to supply a real one via RequiredField(); under externally
	 * managed (reverse-proxy) authentication, or with authentication disabled, or on an
	 * embedded install, a missing or blank submission is accepted instead and answered with
	 * null, for which UsersService::CreateUser() stores a hash of random bytes it discards
	 * and marks the account password_unusable. The predicate is
	 * deliberately the exact negation of userform.blade.php's own outer condition for
	 * rendering a real password field at all
	 * (`!VICTUAL_IS_EMBEDDED_INSTALL && !VICTUAL_DISABLE_AUTH`, further gated by
	 * `!defined(VICTUAL_EXTERNALLY_MANAGED_AUTHENTICATION)`) - narrowing it any further
	 * would let one of those three modes' create page back into RequiredField()'s
	 * refusal with no way to satisfy it; widening it would relax the default mode's own
	 * requirement, which round 6 and this round both leave untouched.
	 *
	 * None of the three reasons this exists ever check a local password to authenticate
	 * a request at all: ReverseProxyAuthMiddleware reads only the proxy-supplied
	 * identity, and DISABLE_AUTH/an embedded install both go through
	 * BaseAuthMiddleware's single-default-user bypass (SessionService::GetDefaultUser())
	 * before any authenticator runs. So nothing stored here is ever meant to work as a
	 * real credential. The view used to send a fixed placeholder ("x") to satisfy
	 * RequiredField() - round 5 for reverse-proxy mode, and, it turned out, round 6 had
	 * left the same placeholder in place for these other two modes too (issue #554) -
	 * which built a real, guessable password that would work the moment the deployment
	 * either switched authentication backend or turned authentication back on. Random
	 * bytes cannot be guessed regardless of what changes later.
	 *
	 * This mirrors, and since issue #556's fix is now the same convention
	 * ReverseProxyAuthenticator itself uses when it auto-provisions a user on first
	 * sight of a username: no password at all, in place of the empty string that method
	 * used to be given there. Random bytes do not depend on any caller remembering to
	 * guard against the value stored, the way an empty string depended on
	 * PasswordLogin::Process() refusing an empty submitted password before ever
	 * calling password_verify() against it.
	 *
	 * @throws EInvalidApiQuery
	 */
	private static function CreatedUserPassword(array $requestBody): ?string
	{
		$submitted = $requestBody['password'] ?? null;
		$hasNoLocalPasswordToCheck = defined('VICTUAL_EXTERNALLY_MANAGED_AUTHENTICATION')
			|| VICTUAL_IS_EMBEDDED_INSTALL
			|| VICTUAL_DISABLE_AUTH;

		if ($hasNoLocalPasswordToCheck && (!is_string($submitted) || trim($submitted) === ''))
		{
			return null;
		}

		return self::RequiredField($requestBody, 'password');
	}

	/**
	 * GET /api/user/settings/{settingKey} - returns { "value": mixed } for the given
	 * setting of the current user (200) or a 400 error response.
	 */
	public function GetUserSetting(Request $request, Response $response, array $args)
	{
		return $this->HandleApiCall($response, function () use ($args, $response)
		{
			$value = UsersService::GetInstance()->GetUserSetting(VICTUAL_USER_ID, $args['settingKey']);
			return $this->ApiResponse($response, ['value' => $value]);
		});
	}

	/**
	 * GET /api/user/settings - returns all settings of the current user as a key/value
	 * map (200) or a 400 error response.
	 */
	public function GetUserSettings(Request $request, Response $response, array $args)
	{
		return $this->HandleApiCall($response, function () use ($response)
		{
			return $this->ApiResponse($response, UsersService::GetInstance()->GetUserSettings(VICTUAL_USER_ID));
		});
	}

	/**
	 * GET /api/users - returns all users as DTOs (without password hashes), filterable
	 * via the generic query/limit/offset/order query parameters.
	 * Requires USER_ACCOUNTS_READ (403 otherwise); 400 error response on failure.
	 */
	public function GetUsers(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_USER_ACCOUNTS_READ);
		return $this->HandleApiCall($response, function () use ($request, $response)
		{
			return $this->FilteredApiResponse($request, $response, UsersService::GetInstance()->GetUsersAsDto(), $request->getQueryParams());
		});
	}

	/**
	 * GET /api/user - returns the currently authenticated user as a single-element
	 * DTO list (200) or a 400 error response.
	 */
	public function CurrentUser(Request $request, Response $response, array $args)
	{
		return $this->HandleApiCall($response, function () use ($response)
		{
			$users = UsersService::GetInstance();
			return $this->ApiResponse($response, $users->WithAgentDetails($users->GetUsersAsDto()->where('id', VICTUAL_USER_ID)->fetchAll()));
		});
	}

	/**
	 * GET /api/user/capabilities - what the acting credential may do, about itself (issue
	 * #208, docs/mcp-interface-spec.md §4.2 item 5): `{ key_type, read_only, scoped, permissions, user_permissions }`.
	 *
	 * `key_type` is the type of the API key that authenticated the request, or null for a
	 * session or any other credential that is not a key. `permissions` lists the resolved
	 * grants available to the credential, sorted. A key with `scoped` set has a fixed
	 * selection of grants. Neither list reveals the owner's grants outside that scope.
	 *
	 * An access token's scopes narrow `permissions`, and `user_permissions` is what the user
	 * holds regardless. The difference is what more scope would reach, which is how the sidecar
	 * knows to list a tool that needs a step-up (plan 47). For any other credential the two
	 * are equal.
	 *
	 * No permission is required, deliberately: the answer is about the caller, and
	 * GET /api/users/{id}/permissions requires grant and role reads, so without this an ordinary key
	 * could not learn its own permission set. It is what lets the MCP sidecar list only the
	 * tools a key can use. A new endpoint rather than new fields on GET /api/user, per the
	 * roadmap's additive-API rule.
	 */
	public function CurrentUserCapabilities(Request $request, Response $response, array $args)
	{
		return $this->HandleApiCall($response, function () use ($response)
		{
			$keys = ApiKeyService::GetInstance();
			$apiKey = $keys->GetActingApiKey();
			$grant = AccessTokenGrants::GetInstance()->GetActing();
			$permissions = User::ResolvedPermissionNames((int)VICTUAL_USER_ID);
			sort($permissions);
			$userPermissions = $permissions;
			if ($grant !== null)
			{
				$userPermissions = User::HeldPermissionNames((int)VICTUAL_USER_ID);
				sort($userPermissions);
			}

			return $this->ApiResponse($response, [
				'key_type' => $apiKey === null ? null : (string)$apiKey->key_type,
				'read_only' => $keys->ActingKeyIsReadOnly() || $grant?->IsReadOnly() === true,
				'scoped' => $keys->ActingKeyIsScoped(),
				'permissions' => $permissions,
				'user_permissions' => $userPermissions
			]);
		});
	}

	/**
	 * GET /api/auth-audit - the authentication audit, newest first (ADR-0067 decision 8). Query
	 * parameters: limit, and before (an id) for the next page. Requires AUTH_AUDIT_VIEW, which no
	 * OAuth scope grants.
	 */
	public function ListAuthAudit(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_AUTH_AUDIT_VIEW);

		return $this->HandleApiCall($response, function () use ($request, $response)
		{
			$query = $request->getQueryParams();

			return $this->ApiResponse($response, AuthAuditService::GetInstance()->GetEvents($query['limit'] ?? null, $query['before'] ?? null));
		});
	}

	/** Returns the hierarchy-joined effective permission model, including role sources. */
	public function ListPermissions(Request $request, Response $response, array $args)
	{
		User::CheckGrantReads($request);

		return $this->HandleApiCall($response, function () use ($args, $request, $response)
		{
			return $this->ApiResponse(
				$response,
				$this->DB->uihelper_user_permissions()->where('user_id', $args['userId'])->orderBy('permission_id')
			);
		});
	}

	/**
	 * PUT /api/users/{userId}/permissions - replaces all permission assignments of the
	 * given user with the body field permissions (array of permission ids).
	 * Requires USER_PERMISSIONS_UPDATE (403 otherwise). Returns 204 on success or a
	 * 400 error response.
	 */
	public function SetPermissions(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_USER_PERMISSIONS_UPDATE);

		return $this->HandleApiCall($response, function () use ($args, $request, $response)
		{
			return RolesService::GetInstance()->Mutate($request, User::PERMISSION_USER_PERMISSIONS_UPDATE, function () use ($args, $request, $response)
			{
				$requested = RolesService::Ids($request->getParsedBody(), 'permissions');
				DatabaseService::GetInstance()->InTransaction(function () use ($request, $args, $requested)
				{
					if ($this->DB->users($args['userId']) === null)
					{
						throw new EInvalidApiQuery('User does not exist');
					}
					User::CheckMayAdminister($request, (int)$args['userId']);
					User::CheckMayGrant($request, $requested);
					$this->DB->user_permissions()->where('user_id', $args['userId'])->delete();
					foreach ($requested as $id)
					{
						$this->DB->user_permissions()->createRow(['user_id' => $args['userId'], 'permission_id' => $id])->save();
					}
				});

				return $this->EmptyApiResponse($response);
			});
		});
	}

	/**
	 * PUT /api/user/settings/{settingKey} - stores the body field "value" as the given
	 * setting of the current user. Returns 204 on success or a 400 error response.
	 */
	public function SetUserSetting(Request $request, Response $response, array $args)
	{
		return $this->HandleApiCall($response, function () use ($args, $request, $response)
		{
			// requestBody.required is true for this route (victual.openapi.json), so an
			// absent body is refused with 400 here rather than reaching $requestBody['value']
			// as null and silently storing NULL as the setting's new value (issue #498/#487
			// H9 round 2).
			$requestBody = $this->RequireRequestBody($this->GetParsedAndFilteredRequestBody($request));

			// The one setting with a documented range is refused outside it (ADR-0042 section 4),
			// so a stored value is always a lead and never silently becomes the default.
			if ($args['settingKey'] === ConsumptionRefillService::SETTING_LEAD_DAYS)
			{
				try
				{
					$requestBody['value'] = ConsumptionRefillService::ValidatedLeadSetting($requestBody['value'] ?? null);
				}
				catch (ConsumptionException $exception)
				{
					return $this->ApiResponse($response->withStatus($exception->status), ['error_message' => $exception->getMessage(), 'error' => $exception->errorCode]);
				}
			}

			$value = UsersService::GetInstance()->SetUserSetting(VICTUAL_USER_ID, $args['settingKey'], $requestBody['value']);
			return $this->EmptyApiResponse($response);
		});
	}

	/**
	 * DELETE /api/user/settings/{settingKey} - deletes the given setting of the current
	 * user. Returns 204 on success or a 400 error response.
	 */
	public function DeleteUserSetting(Request $request, Response $response, array $args)
	{
		return $this->HandleApiCall($response, function () use ($args, $response)
		{
			$value = UsersService::GetInstance()->DeleteUserSetting(VICTUAL_USER_ID, $args['settingKey']);
			return $this->EmptyApiResponse($response);
		});
	}
}
