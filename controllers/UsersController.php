<?php

namespace Victual\Controllers;

use Slim\Exception\HttpNotFoundException;
use Victual\Controllers\Api\EInvalidApiQuery;
use Victual\Controllers\Users\PermissionSourcePolicy;
use Victual\Controllers\Users\EntityReadPolicy;
use Victual\Controllers\Users\User;
use Victual\Services\GroupsService;
use Victual\Services\OAuth\OAuthScopes;
use Victual\Services\OAuth\OAuthSettings;
use Victual\Services\PermissionCatalog;
use Victual\Services\PermissionSourcesService;
use Victual\Services\UserfieldsService;
use Victual\Services\RolesService;
use Victual\Services\ServiceAccountsService;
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
	public function PermissionSources(Request $request, Response $response, array $args)
	{
		try
		{
			$report = PermissionSourcePolicy::Explain($request, $args);
		}
		catch (EInvalidApiQuery $ex)
		{
			throw new HttpNotFoundException($request);
		}

		return $this->RenderPage($response, 'permissionsources', [
			'report' => $report,
			'catalog' => PermissionCatalog::Entries()
		]);
	}

	/** Group the catalog without changing the parent links used to resolve grants. */
	private static function PermissionEditor(): array
	{
		$catalog = PermissionCatalog::Entries();
		$groups = [];
		foreach ($catalog as $name => $entry)
		{
			$groups[$entry['feature']][$entry['resource']][] = $name;
		}
		return ['catalog' => $catalog, 'permissionGroups' => $groups];
	}

	/**
	 * Serves the permission list view for one user (route GET /user/{userId}/permissions).
	 * Requires the user account and grant reads.
	 */
	public function PermissionList(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_USER_ACCOUNTS_READ);
		User::CheckGrantReads($request);
		$mayAdminister = User::MayAdminister((int)$args['userId']);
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
		$viaRoles = [];
		foreach ($this->DB->uihelper_user_permissions()->where('user_id', $args['userId']) as $row)
		{
			$viaRoles[$row->permission_name] = $row->via_roles;
		}
		return $this->RenderPage($response, 'userpermissions', self::PermissionEditor() + [
			'user' => $this->DB->users($args['userId']),
			'viaRoles' => $viaRoles,
			'sourceIds' => User::HasPermissions(...PermissionSourcePolicy::READS)
				? PermissionSourcesService::GetInstance()->CredentialIds((int)$args['userId'],
					User::HasPermissions(User::PERMISSION_API_KEYS_READ), User::HasPermissions(User::PERMISSION_AUTH_AUDIT_VIEW))
				: null,
			'directIds' => $direct,
			'roles' => RolesService::GetInstance()->GetRoles()->fetchAll(),
			'assignedIds' => $assigned,
			'canEdit' => $mayAdminister && User::HasPermissions(User::PERMISSION_USER_PERMISSIONS_UPDATE),
			'canSetRoles' => $mayAdminister && User::HasPermissions(User::PERMISSION_USER_ROLES_UPDATE)
		]);
	}

	/**
	 * Serves the user create/edit form (route GET /user/{userId}).
	 * Requires USER_ACCOUNTS_CREATE for creating, USERS_EDIT_SELF when editing the own
	 * user and USER_ACCOUNTS_READ and USER_ACCOUNTS_UPDATE when editing others - except a flagged account viewing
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
			User::CheckPermission($request, User::PERMISSION_USER_ACCOUNTS_CREATE);
			$isAgent = ($request->getQueryParams()['kind'] ?? null) === 'agent';
			if ($isAgent)
			{
				User::CheckPermission($request, User::PERMISSION_ADMIN);
			}
			// Creation returns 204. The picker needs GET /users to look up the new id
			// before replacing the default roles with PUT /users/{id}/roles.
			$canSetRoles = User::HasPermissions(User::PERMISSION_USER_ACCOUNTS_READ, User::PERMISSION_USER_ROLES_UPDATE, User::PERMISSION_ROLES_READ);
			return $this->RenderPage($response, 'userform', [
				'mode' => 'create',
				'isAgent' => $isAgent,
				'userfields' => UserfieldsService::GetInstance()->GetFields('users'),
				'canSetRoles' => $canSetRoles,
				'roles' => $canSetRoles ? RolesService::GetInstance()->GetAssignableRoles($request) : [],
				'defaultRoleIds' => $canSetRoles && !$isAgent ? RolesService::GetInstance()->GetDefaultRoleIds() : []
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
				User::CheckPermission($request, User::PERMISSION_USER_ACCOUNTS_UPDATE);
				User::CheckPermission($request, User::PERMISSION_USER_ACCOUNTS_READ);
			}

			$user = $this->DB->users($args['userId']);
			$isAgent = $user?->kind === 'agent';
			return $this->RenderPage($response, 'userform', [
				'user' => $user,
				'mode' => 'edit',
				'isAgent' => $isAgent,
				'administrator' => $isAgent ? $this->DB->users($user->administrator_id) : null,
				'administrators' => $isAgent && User::HasPermissions(User::PERMISSION_ADMIN)
					? UsersService::GetInstance()->GetAgentAdministrators()
					: null,
				// Offered only where the API would accept it, and never for the own account
				'canChangeState' => $args['userId'] != VICTUAL_USER_ID && User::MayAdminister((int)$args['userId']),
				'canManageIdentities' => !$isAgent && OAuthSettings::IsEnabled() && ($args['userId'] == VICTUAL_USER_ID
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
	 * Requires USER_ACCOUNTS_READ.
	 */
	public function UsersList(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_USER_ACCOUNTS_READ);
		$users = $this->DB->users()->orderBy('username');
		$usernames = [];
		foreach ($users as $user)
		{
			$usernames[$user->id] = $user->username;
		}
		return $this->RenderPage($response, 'users', [
			'users' => $users,
			'usernames' => $usernames,
			'canCreateAgent' => User::HasPermissions(User::PERMISSION_ADMIN),
			'rolesService' => User::HasPermissions(User::PERMISSION_USER_ROLES_READ, User::PERMISSION_ROLES_READ) ? RolesService::GetInstance() : null,
			'canReadGrants' => User::HasPermissions(...User::GRANT_READS),
			'canCreate' => User::HasPermissions(User::PERMISSION_USER_ACCOUNTS_CREATE),
			'canEdit' => User::HasPermissions(User::PERMISSION_USER_ACCOUNTS_UPDATE),
			'canDelete' => User::HasPermissions(User::PERMISSION_USER_ACCOUNTS_DELETE),
			'canEditSelf' => User::HasPermissions(User::PERMISSION_USERS_EDIT_SELF),
			'userfields' => UserfieldsService::GetInstance()->GetFields('users'),
			'userfieldValues' => UserfieldsService::GetInstance()->GetAllValues('users')
		]);
	}

	/**
	 * Serves the roles list view (route GET /roles). Requires ROLES_READ.
	 */
	public function RolesList(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_ROLES_READ);
		return $this->RenderPage($response, 'roles', [
			'roles' => RolesService::GetInstance()->GetRoles(),
			'canCreate' => User::HasPermissions(User::PERMISSION_ROLES_CREATE),
			'canDelete' => User::HasPermissions(User::PERMISSION_ROLES_DELETE, User::PERMISSION_ROLE_PERMISSIONS_READ,
				User::PERMISSION_USER_ACCOUNTS_READ, User::PERMISSION_PERMISSIONS_READ),
			'canReadUsers' => User::HasPermissions(User::PERMISSION_USER_ACCOUNTS_READ)
		]);
	}

	/**
	 * Serves the role create/edit form (route GET /role/{roleId}); roleId is a role id or the literal 'new'.
	 * Role details and role grants have separate read and write permissions.
	 */
	public function RoleEditForm(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_ROLES_READ);
		$id = $args['roleId'];
		$role = $id === 'new' ? null : RolesService::GetInstance()->RequireRole((int)$id);
		$canEditRole = User::HasPermissions($role === null ? User::PERMISSION_ROLES_CREATE : User::PERMISSION_ROLES_UPDATE);
		$showGrants = User::HasPermissions(User::PERMISSION_PERMISSIONS_READ)
			&& ($role === null || User::HasPermissions(User::PERMISSION_ROLE_PERMISSIONS_READ));
		$canEdit = $showGrants && ($role !== null || $canEditRole) && User::HasPermissions(User::PERMISSION_ROLE_PERMISSIONS_UPDATE);
		return $this->RenderPage($response, 'roleform', ($showGrants ? self::PermissionEditor() : []) + [
			'role' => $role,
			'directIds' => !$showGrants || $role === null ? [] : RolesService::GetInstance()->GetPermissionIds((int)$id),
			'showGrants' => $showGrants,
			'canEditRole' => $canEditRole,
			'canEdit' => $canEdit,
			'canPreviewPermissions' => $canEdit && $role !== null && User::HasPermissions(User::PERMISSION_USER_ACCOUNTS_READ)
		]);
	}

	public function Services(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_SERVICE_ACCOUNTS_MANAGE);
		$inventory = ServiceAccountsService::GetInstance()->GetInventory($request);
		$accounts = array_column($inventory['accounts'], null, 'id');
		$catalog = [];
		$workloadReads = [];
		if (User::HasPermissions(User::PERMISSION_PERMISSIONS_READ))
		{
			$catalog = PermissionCatalog::Entries();
			foreach (EntityReadPolicy::PERMISSIONS as $entity => $name)
			{
				if (OAuthScopes::AllowsServiceRead('GET', '/api/objects/{entity}', $entity))
				{
					$workloadReads[$name] = $catalog[$name]['label'];
				}
			}
		}
		return $this->RenderPage($response, 'services', [
			'catalog' => $catalog,
			'workloadReads' => $workloadReads,
			'canExplain' => User::HasPermissions(...PermissionSourcePolicy::READS),
			'accounts' => $accounts,
			'credentials' => $inventory['credentials'],
			'versions' => $inventory['versions'],
			'canBind' => OAuthSettings::IsEnabled()
		]);
	}

	/** Serves the household groups list. */
	public function GroupsList(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_GROUPS_READ);
		return $this->RenderPage($response, 'groups', [
			'groups' => GroupsService::GetInstance()->GetGroups(),
			'canCreate' => User::HasPermissions(User::PERMISSION_GROUPS_CREATE),
			'canOpen' => User::HasPermissions(User::PERMISSION_USER_ACCOUNTS_READ, User::PERMISSION_ROLES_READ)
		]);
	}

	/** Serves group creation, or a group's details with its members and roles. */
	public function GroupEditForm(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_GROUPS_READ);
		if ($args['groupId'] === 'new')
		{
			User::CheckPermission($request, User::PERMISSION_GROUPS_CREATE);
			return $this->RenderPage($response, 'groupform', ['group' => null, 'canEdit' => true]);
		}

		User::CheckPermission($request, User::PERMISSION_USER_ACCOUNTS_READ);
		User::CheckPermission($request, User::PERMISSION_ROLES_READ);
		$group = GroupsService::GetInstance()->GetGroup((int)$args['groupId']);
		$canEdit = User::HasPermissions(User::PERMISSION_GROUPS_UPDATE);
		$canPreview = User::HasPermissions(User::PERMISSION_PERMISSIONS_READ);
		$canEditMembers = !$group['managed'] && $canPreview && User::HasPermissions(User::PERMISSION_GROUP_MEMBERS_UPDATE);
		$canEditRoles = $canEdit && $canPreview;

		$users = [];
		foreach (UsersService::GetInstance()->GetUsersAsDto()->orderBy('username') as $user)
		{
			if (in_array((int)$user->id, $group['members'], true) || ($canEditMembers && User::MayAdminister((int)$user->id)))
			{
				$users[] = $user;
			}
		}

		$rolesService = RolesService::GetInstance();
		$roles = [];
		if ($canEditRoles)
		{
			foreach ($rolesService->GetAssignableRoles($request) as $role)
			{
				$roles[(int)$role->id] = $role;
			}
		}
		foreach ($rolesService->GetRoles() as $role)
		{
			if (in_array((int)$role->id, $group['roles'], true))
			{
				$roles[(int)$role->id] = $role;
			}
		}

		return $this->RenderPage($response, 'groupform', [
			'group' => $group,
			'users' => $users,
			'roles' => $roles,
			'canEdit' => $canEdit,
			'canEditMembers' => $canEditMembers,
			'canEditRoles' => $canEditRoles,
			'canDelete' => !$group['managed'] && $canPreview && User::HasPermissions(User::PERMISSION_GROUPS_DELETE)
		]);
	}
}
