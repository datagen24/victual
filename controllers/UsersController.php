<?php

namespace Victual\Controllers;

use Victual\Controllers\Users\User;
use Victual\Services\OAuth\OAuthSettings;
use Victual\Services\UserfieldsService;
use Victual\Services\RolesService;
use Victual\Services\UsersService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Slim route controller for user management views (user list, user edit form,
 * per-user permission list) and the current user's settings page; guards the
 * management views with the USERS_* permissions.
 */
class UsersController extends BaseController
{
	/**
	 * Serves the permission list view for one user (route GET /user/{userId}/permissions).
	 * Requires the USERS_READ permission.
	 */
	public function PermissionList(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_USERS_READ);
		$direct = [];
		foreach ($this->DB->user_permissions()->where('user_id', $args['userId']) as $grant)
		{
			$direct[] = (int)$grant->permission_id;
		}
		$assigned = [];
		foreach (RolesService::GetInstance()->GetUserRoles((int)$args['userId']) as $role)
		{
			$assigned[] = (int)$role->id;
		}
		return $this->RenderPage($response, 'userpermissions', [
			'user' => $this->DB->users($args['userId']),
			'permissionRows' => $this->DB->uihelper_user_permissions()->where('user_id', $args['userId'])->fetchAll(),
			'directIds' => $direct,
			'roles' => RolesService::GetInstance()->GetRoles()->fetchAll(),
			'assignedIds' => $assigned,
			'canEdit' => User::HasPermissions(User::PERMISSION_USERS_EDIT) && User::MayAdminister((int)$args['userId'])
		]);
	}

	/**
	 * Serves the user create/edit form (route GET /user/{userId}).
	 * Requires USERS_CREATE for creating, USERS_EDIT_SELF when editing the own
	 * user and USERS_EDIT when editing others - except a flagged account viewing
	 * its own id, which needs neither: BaseAuthMiddleware redirects exactly such an
	 * account here (?changepw=true) to resolve must_change_password, and a flagged
	 * account can hold no permissions at all, by definition of why the flag exists.
	 * Refusing the page itself would trap it behind a redirect with no route off it
	 * (issue #514, validator round 2) - the API side of the same bypass
	 * (UsersApiController::EditUser()) still restricts the save to the password alone.
	 *
	 * @param array $args Route arguments; userId is either a user id or the literal 'new' for create mode
	 */
	public function UserEditForm(Request $request, Response $response, array $args)
	{
		if ($args['userId'] == 'new')
		{
			User::CheckPermission($request, User::PERMISSION_USERS_CREATE);
			// The Roles picker is offered only to a caller that may set roles at all
			// (PUT /users/{id}/roles needs USERS_EDIT), so a denied caller never sees a
			// control whose save would fail. The defaults are pre-selected because the
			// chosen roles replace what CreateUser assigns.
			$canSetRoles = User::HasPermissions(User::PERMISSION_USERS_EDIT);
			return $this->RenderPage($response, 'userform', [
				'mode' => 'create',
				'userfields' => UserfieldsService::GetInstance()->GetFields('users'),
				'canSetRoles' => $canSetRoles,
				'roles' => $canSetRoles ? RolesService::GetInstance()->GetAssignableRoles($request) : [],
				'defaultRoleIds' => $canSetRoles ? RolesService::GetInstance()->GetDefaultRoleIds() : []
			]);
		}
		else
		{
			if ($args['userId'] == VICTUAL_USER_ID)
			{
				if (!UsersService::GetInstance()->MustChangePassword((int)$args['userId']))
				{
					User::CheckPermission($request, User::PERMISSION_USERS_EDIT_SELF);
				}
			}
			else
			{
				User::CheckPermission($request, User::PERMISSION_USERS_EDIT);
			}

			return $this->RenderPage($response, 'userform', [
				'user' => $this->DB->users($args['userId']),
				'mode' => 'edit',
				// Offered only where the API would accept it, and never for the own account
				'canChangeState' => $args['userId'] != VICTUAL_USER_ID && User::MayAdminister((int)$args['userId']),
				'canManageIdentities' => OAuthSettings::IsEnabled() && ($args['userId'] == VICTUAL_USER_ID
					? User::HasPermissions(User::PERMISSION_USERS_EDIT_SELF)
					: User::HasPermissions(User::PERMISSION_USER_ACCOUNTS_UPDATE) && User::MayAdminister((int)$args['userId'])),
				'userfields' => UserfieldsService::GetInstance()->GetFields('users'),
				'userfieldValues' => UserfieldsService::GetInstance()->GetAllValues('users')
			]);
		}
	}

	/**
	 * Serves the current user's settings view (route GET /usersettings);
	 * available languages are derived from the localization folder.
	 */
	public function UserSettings(Request $request, Response $response, array $args)
	{
		return $this->RenderPage($response, 'usersettings', [
			'languages' => array_filter(scandir(__DIR__ . '/../localization'), function ($item)
			{
				if ($item == '.' || $item == '..')
				{
					return false;
				}

				return is_dir(__DIR__ . '/../localization/' . $item);
			})
		]);
	}

	/**
	 * Serves the user management list view (route GET /users).
	 * Requires the USERS_READ permission.
	 */
	public function UsersList(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_USERS_READ);
		return $this->RenderPage($response, 'users', [
			'users' => $this->DB->users()->orderBy('username'),
			'rolesService' => RolesService::GetInstance(),
			'userfields' => UserfieldsService::GetInstance()->GetFields('users'),
			'userfieldValues' => UserfieldsService::GetInstance()->GetAllValues('users')
		]);
	}

	/**
	 * Serves the roles list view (route GET /roles). Requires the USERS_READ permission.
	 */
	public function RolesList(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_USERS_READ);
		return $this->RenderPage($response, 'roles', [
			'roles' => RolesService::GetInstance()->GetRoles(),
			'canEdit' => User::HasPermissions(User::PERMISSION_USERS_EDIT)
		]);
	}

	/**
	 * Serves the role create/edit form (route GET /role/{roleId}); roleId is a role id or the literal 'new'.
	 * Requires the USERS_READ permission; the controls are editable only with USERS_EDIT.
	 */
	public function RoleEditForm(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_USERS_READ);
		$id = $args['roleId'];
		$role = $id === 'new' ? null : RolesService::GetInstance()->RequireRole((int)$id);
		$rows = [];
		foreach ($this->DB->permission_hierarchy() as $permission)
		{
			$rows[] = (object)['permission_id' => $permission->id, 'permission_name' => $permission->name,
				'parent' => $permission->parent, 'via_roles' => null];
		}
		return $this->RenderPage($response, 'roleform', [
			'role' => $role,
			'permissionRows' => $rows,
			'directIds' => $role === null ? [] : RolesService::GetInstance()->GetPermissionIds((int)$id),
			'canEdit' => User::HasPermissions(User::PERMISSION_USERS_EDIT)
		]);
	}
}
