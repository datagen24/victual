<?php

namespace Victual\Services;

use Victual\Controllers\Api\EInvalidApiQuery;
use Victual\Controllers\Users\User;
use Victual\Services\OAuth\OAuthScopes;
use Victual\Services\Time\Instant;

/** Local groups contribute roles. Membership belongs to either a provider mapping or a local editor. */
class GroupsService extends BaseService
{
	private function Summary($row): array
	{
		return [
			'id' => (int)$row->id,
			'name' => $row->name,
			'description' => $row->description,
			'managed' => $row->provider_mapping !== null
		];
	}

	public function GetGroups(): array
	{
		$groups = [];
		foreach ($this->DB->user_groups()->orderBy('name') as $row)
		{
			$groups[] = $this->Summary($row);
		}
		return $groups;
	}

	private function RequireGroup(int $id)
	{
		$row = $this->DB->user_groups($id);
		if ($row === null)
		{
			throw new EInvalidApiQuery('Group does not exist');
		}
		return $row;
	}

	public function GetGroup(int $id): array
	{
		$group = $this->Summary($this->RequireGroup($id));
		$group['members'] = [];
		$group['roles'] = [];
		foreach ($this->DB->group_members()->where('group_id', $id)->orderBy('user_id') as $row)
		{
			$group['members'][] = (int)$row->user_id;
		}
		foreach ($this->DB->group_roles()->where('group_id', $id)->orderBy('role_id') as $row)
		{
			$group['roles'][] = (int)$row->role_id;
		}
		return $group;
	}

	private function Fields(string $name, ?string $description, ?int $id = null): array
	{
		$name = trim($name);
		if ($name === '')
		{
			throw new EInvalidApiQuery('Group name is required');
		}
		$existing = $this->DB->user_groups()->where('name', $name)->fetch();
		if ($existing !== null && (int)$existing->id !== $id)
		{
			throw new EInvalidApiQuery('Group name is already in use');
		}
		return ['name' => $name, 'description' => $description];
	}

	public function CreateGroup($request, string $name, ?string $description): int
	{
		return RolesService::GetInstance()->Mutate($request, User::PERMISSION_GROUPS_CREATE, function () use ($name, $description)
		{
			return (int)$this->DB->user_groups()->createRow($this->Fields($name, $description))->save()->id;
		});
	}

	/** Called before parsing a preview request and again after acquiring the grant lock. */
	public static function CheckPreviewReads($request, bool $role = false): void
	{
		User::CheckPermission($request, $role ? User::PERMISSION_ROLE_PERMISSIONS_READ : User::PERMISSION_GROUPS_READ);
		User::CheckPermission($request, User::PERMISSION_USER_ACCOUNTS_READ);
		User::CheckPermission($request, User::PERMISSION_ROLES_READ);
		User::CheckPermission($request, User::PERMISSION_PERMISSIONS_READ);
	}

	/** Check old holders and grants even on removal. Each operation also checks its proposed additions. */
	private function CheckMayManage($request, int $id, bool $preview = false, bool $changesMembership = false): array
	{
		if ($preview)
		{
			self::CheckPreviewReads($request);
		}
		$group = $this->GetGroup($id);
		if ($changesMembership && $group['managed'])
		{
			throw new EInvalidApiQuery('A provider controls membership of this group');
		}
		RolesService::GetInstance()->CheckMayAssign($request, $group['roles']);
		foreach ($group['members'] as $userId)
		{
			User::CheckMayAdminister($request, $userId);
		}
		return $group;
	}

	public function EditGroup($request, int $id, string $name, ?string $description): void
	{
		RolesService::GetInstance()->Mutate($request, User::PERMISSION_GROUPS_UPDATE, function () use ($request, $id, $name, $description)
		{
			$this->CheckMayManage($request, $id);
			$this->RequireGroup($id)->update($this->Fields($name, $description, $id));
		});
	}

	public function DeleteGroup($request, int $id, bool $preview = false): ?array
	{
		return RolesService::GetInstance()->Mutate($request, User::PERMISSION_GROUPS_DELETE, function () use ($request, $id, $preview)
		{
			$group = $this->CheckMayManage($request, $id, $preview, changesMembership: true);
			if ($preview)
			{
				return $this->Impact($group['members'], [], [], $id);
			}
			$this->RequireGroup($id)->delete();
			return null;
		});
	}

	public function SetMembers($request, int $id, array $userIds, bool $preview = false): ?array
	{
		return RolesService::GetInstance()->Mutate($request, User::PERMISSION_GROUP_MEMBERS_UPDATE, function () use ($request, $id, $userIds, $preview)
		{
			$group = $this->CheckMayManage($request, $id, $preview, changesMembership: true);
			foreach (array_diff($userIds, $group['members']) as $userId)
			{
				if ($this->DB->users($userId) === null)
				{
					throw new EInvalidApiQuery('User does not exist');
				}
				User::CheckMayAdminister($request, $userId);
			}
			if ($preview)
			{
				return $this->GroupImpact($group, $userIds, $group['roles']);
			}
			$this->DB->group_members()->where('group_id', $id)->delete();
			foreach ($userIds as $userId)
			{
				$this->DB->group_members()->insert(['group_id' => $id, 'user_id' => $userId]);
			}
			return null;
		});
	}

	public function SetRoles($request, int $id, array $roleIds, bool $preview = false): ?array
	{
		return RolesService::GetInstance()->Mutate($request, User::PERMISSION_GROUPS_UPDATE, function () use ($request, $id, $roleIds, $preview)
		{
			$group = $this->CheckMayManage($request, $id, $preview);
			RolesService::GetInstance()->CheckMayAssign($request, $roleIds);
			if ($preview)
			{
				return $this->GroupImpact($group, $group['members'], $roleIds);
			}
			$this->DB->group_roles()->where('group_id', $id)->delete();
			foreach ($roleIds as $roleId)
			{
				$this->DB->group_roles()->insert(['group_id' => $id, 'role_id' => $roleId]);
			}
			return null;
		});
	}

	/** Deleting a role removes it from direct assignments and every group at once. */
	public function PreviewRoleDeletion($request, int $id): array
	{
		$roles = RolesService::GetInstance();
		return $roles->Mutate($request, User::PERMISSION_ROLES_DELETE, function () use ($request, $id, $roles)
		{
			self::CheckPreviewReads($request, true);
			$holders = $roles->CheckMayManage($request, $id);
			if ($roles->RequireRole($id)->builtin)
			{
				throw new EInvalidApiQuery('Built-in roles cannot be deleted');
			}
			return $this->Impact($holders, [], [], null, $id);
		});
	}

	public function PreviewRolePermissions($request, int $id, array $permissionIds): array
	{
		$roles = RolesService::GetInstance();
		return $roles->Mutate($request, User::PERMISSION_ROLE_PERMISSIONS_UPDATE, function () use ($request, $id, $permissionIds, $roles)
		{
			self::CheckPreviewReads($request, true);
			$holders = $roles->CheckMayManage($request, $id);
			User::CheckMayGrant($request, $permissionIds);
			return $this->Impact($holders, $holders, $permissionIds, null, $id);
		});
	}

	private function GroupImpact(array $group, array $members, array $roles): array
	{
		$permissions = [];
		foreach ($roles as $id)
		{
			array_push($permissions, ...RolesService::GetInstance()->GetPermissionIds($id));
		}
		return $this->Impact($group['members'], $members, $permissions, $group['id']);
	}

	/**
	 * Omit exactly the source being edited, then add back its proposed grants. The same
	 * role on another group or a direct grant can leave the effective set unchanged.
	 * All queries are reads so a preview never records a change or triggers an audit write.
	 */
	private function Impact(array $before, array $after, array $permissions, ?int $groupId, ?int $roleId = null): array
	{
		$users = [];
		$ids = array_unique(array_merge($before, $after));
		sort($ids);
		$replacement = User::PermissionNamesGrantedBy($permissions);
		foreach ($ids as $userId)
		{
			$current = User::HeldPermissionNames($userId);
			$retained = DatabaseService::GetInstance()->ExecuteDbQuery(
				'SELECT DISTINCT name FROM permission_tree WHERE id IN (
					SELECT permission_id FROM user_permissions WHERE user_id = ?
					UNION SELECT permission_id FROM role_permissions WHERE role_id IS DISTINCT FROM ? AND role_id IN (
						SELECT role_id FROM user_roles WHERE user_id = ?
						UNION SELECT gr.role_id FROM group_roles gr JOIN group_members gm USING (group_id)
						WHERE gm.user_id = ? AND gm.group_id IS DISTINCT FROM ?))',
				[$userId, $roleId, $userId, $userId, $groupId])->fetchAll(\PDO::FETCH_COLUMN);
			$next = in_array($userId, $after, true) ? array_unique(array_merge($retained, $replacement)) : $retained;
			$added = array_diff($next, $current);
			$removed = array_diff($current, $next);
			if ($added === [] && $removed === [])
			{
				continue;
			}
			sort($added);
			sort($removed);
			$users[] = [
				'user_id' => $userId, 'username' => $this->DB->users($userId)->username,
				'added' => $added, 'removed' => $removed
			] + $this->Credentials($userId, array_merge($added, $removed),
				in_array(User::PERMISSION_CALENDAR_VIEW, $current, true) || in_array(User::PERMISSION_CALENDAR_VIEW, $next, true));
		}
		return ['users' => $users];
	}

	/**
	 * As in CurrentUserCapabilities, a key can use only the grants it shares with the owner.
	 * Its HTTP method restriction is separate. OAuth also limits the set to the scopes used.
	 */
	private function Credentials(int $userId, array $changed, bool $calendarAccess): array
	{
		$db = DatabaseService::GetInstance();
		$now = Instant::Now();
		$keys = $db->ExecuteDbQuery(
			'SELECT id FROM api_keys k WHERE user_id = ? AND key_type IN (?, ?) AND expires > ?
				AND (k.scoped = 0 OR EXISTS (SELECT FROM api_key_permissions_resolved p
					WHERE p.api_key_id = k.id AND p.permission_name IN (SELECT jsonb_array_elements_text(?::jsonb))))
				ORDER BY id',
			[$userId, ...ApiKeyService::USER_ISSUED_KEY_TYPES, $now, json_encode(array_values($changed))])->fetchAll(\PDO::FETCH_COLUMN);
		// The link needs CALENDAR_VIEW before or after the change. Its pinned version
		// controls which event reads the owner can exercise through this link.
		if ($calendarAccess)
		{
			$feeds = $db->ExecuteDbQuery(
				"SELECT k.id FROM api_keys k " . ApiKeyService::ACTIVE_SERVICE_PIN . "
				 WHERE k.user_id = ? AND k.key_type = ? AND k.expires > ? AND 'CALENDAR_VIEW' = ANY(p.leaves)
				 AND EXISTS (SELECT FROM " . ApiKeyService::CALENDAR_EVENT_READS . " AS calendar(operation, event_read)
					WHERE operation = ANY(p.leaves) AND event_read IN (SELECT jsonb_array_elements_text(?::jsonb)))",
				[$userId, ApiKeyService::API_KEY_TYPE_SPECIAL_PURPOSE_CALENDAR_ICAL, $now, json_encode($changed)]);
			$keys = array_merge($keys, $feeds->fetchAll(\PDO::FETCH_COLUMN));
			sort($keys, SORT_NUMERIC);
		}
		$keys = array_map('intval', $keys);

		$grants = [];
		$rows = $db->ExecuteDbQuery(
			'SELECT g.id, array_to_json(g.used_scopes) AS scopes, array_to_json(g.scope_ceiling) AS ceiling
			 FROM oauth_grants g JOIN oauth_clients c ON c.id = g.oauth_client_id
			 WHERE g.user_id = ? AND g.revoked_at IS NULL AND c.freed_at IS NULL
				AND c.registration_token IS NOT NULL ORDER BY g.id', [$userId]);
		foreach ($rows->fetchAll(\PDO::FETCH_ASSOC) as $row)
		{
			$scopes = OAuthScopes::Within(json_decode($row['scopes'], true), json_decode($row['ceiling'], true));
			if (array_intersect($changed, OAuthScopes::PermissionsAcrossRoutes($scopes)))
			{
				$grants[] = (int)$row['id'];
			}
		}
		$self = $userId === (int)VICTUAL_USER_ID;
		return [
			'api_key_count' => count($keys),
			'api_key_ids' => $self || User::HasPermissions(User::PERMISSION_API_KEYS_READ) ? $keys : [],
			'oauth_grant_count' => count($grants),
			'oauth_grant_ids' => $self || User::HasPermissions(User::PERMISSION_AUTH_AUDIT_VIEW) ? $grants : []
		];
	}
}
