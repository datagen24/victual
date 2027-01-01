<?php

namespace Victual\Services;

use PDO;
use Victual\Controllers\Api\EInvalidApiQuery;
use Victual\Controllers\Users\EntityReadPolicy;
use Victual\Controllers\Users\User;
use Victual\Services\OAuth\OAuthScopes;

/**
 * Administrative explanations of a principal's grants (ADR-0057 decision 6).
 * Never use the report to authorize a request. In particular, it describes a
 * grant's observed scopes, while each request carries one token's scopes.
 */
class PermissionSourcesService extends BaseService
{
	private function Query(string $sql, array $args): \PDOStatement
	{
		return DatabaseService::GetInstance()->ExecuteCredentialStatement($sql, $args);
	}

	/** The editor passes the result of the separate key and audit read checks. */
	public function CredentialIds(int $userId, bool $keys, bool $oauth): array
	{
		return [
			'key' => $keys ? array_map('intval', $this->Query(
				'SELECT id FROM api_keys WHERE user_id = ? AND key_type IN (?, ?) ORDER BY id',
				[$userId, ...ApiKeyService::USER_ISSUED_KEY_TYPES])->fetchAll(PDO::FETCH_COLUMN)) : [],
			'oauth' => $oauth ? array_map('intval', $this->Query(
				'SELECT id FROM oauth_grants WHERE user_id = ? ORDER BY id', [$userId])->fetchAll(PDO::FETCH_COLUMN)) : []
		];
	}

	public function Explain(string $kind, int $id): array
	{
		[$owner, $readOnly, $leaves] = match ($kind)
		{
			'user', 'key', 'oauth' => $this->UserAccess($kind, $id),
			'service' => $this->ServiceAccess($id),
			default => throw new EInvalidApiQuery('Unknown principal type')
		};
		ksort($leaves, SORT_STRING);
		return ['kind' => $kind, 'id' => $id, 'owner_id' => $owner, 'read_only' => $readOnly, 'leaves' => array_values($leaves)];
	}

	private static function Source(string $type, string $name, string $grant, ?string $group = null): array
	{
		return compact('type', 'name', 'grant', 'group');
	}

	private static function Leaf(string $permission, ?string $reason, array $sources): array
	{
		return ['permission' => $permission, 'effective' => $reason === null, 'reason' => $reason, 'sources' => $sources];
	}

	/** Retain every path, including the same role assigned directly and through several groups. */
	private function Paths(int $userId): array
	{
		$rows = $this->Query(<<<'SQL'
			WITH assignments AS (
				SELECT permission_id, 'direct' AS kind, 'Direct' AS source, NULL AS group_name
				FROM user_permissions WHERE user_id = ?
				UNION ALL
				SELECT rp.permission_id, 'role', r.code, NULL
				FROM user_roles ur JOIN roles r ON r.id = ur.role_id JOIN role_permissions rp ON rp.role_id = r.id
				WHERE ur.user_id = ?
				UNION ALL
				SELECT rp.permission_id, 'group', r.code, g.name
				FROM group_members gm JOIN user_groups g ON g.id = gm.group_id
				JOIN group_roles gr USING (group_id) JOIN roles r ON r.id = gr.role_id
				JOIN role_permissions rp ON rp.role_id = r.id WHERE gm.user_id = ?
			)
			SELECT a.kind, a.source, a.group_name, root.name AS granted, leaf.name
			FROM assignments a JOIN permission_hierarchy root ON root.id = a.permission_id
			JOIN permission_tree tree ON tree.id = root.id
			JOIN permission_hierarchy leaf ON leaf.name = tree.name
			WHERE leaf.name IN ('STOCK_PURCHASE', 'STOCK_CONSUME')
				OR NOT EXISTS (SELECT FROM permission_hierarchy child WHERE child.parent = leaf.id)
			ORDER BY leaf.name, a.kind, a.group_name, a.source, root.name
			SQL, [$userId, $userId, $userId]);
		$paths = [];
		foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row)
		{
			$paths[$row['name']][] = self::Source($row['kind'], $row['source'], $row['granted'], $row['group_name']);
		}
		return $paths;
	}

	private function UserAccess(string $kind, int $id): array
	{
		$row = match ($kind)
		{
			'user' => $this->Query('SELECT id AS user_id, disabled_at IS NOT NULL AS disabled FROM users WHERE id = ?', [$id]),
			'key' => $this->Query('SELECT k.user_id, u.disabled_at IS NOT NULL AS disabled, k.key_type, k.read_only, k.scoped,
				k.expires <= clock_timestamp() AS expired
				FROM api_keys k JOIN users u ON u.id = k.user_id WHERE k.id = ? AND k.key_type IN (?, ?)',
				[$id, ...ApiKeyService::USER_ISSUED_KEY_TYPES]),
			'oauth' => $this->Query('SELECT g.user_id, u.disabled_at IS NOT NULL AS disabled,
				g.revoked_at IS NOT NULL AS revoked, c.freed_at IS NOT NULL OR c.registration_token IS NULL AS unregistered,
				array_to_json(g.used_scopes) AS scopes, array_to_json(g.scope_ceiling) AS ceiling
				FROM oauth_grants g JOIN users u ON u.id = g.user_id JOIN oauth_clients c ON c.id = g.oauth_client_id
				WHERE g.id = ?', [$id])
		};
		$principal = $row->fetch(PDO::FETCH_ASSOC);
		if (!$principal)
		{
			throw new EInvalidApiQuery('No such principal');
		}
		$owner = (int)$principal['user_id'];
		$paths = $this->Paths($owner);
		$reason = match (true)
		{
			$principal['disabled'] => 'The user is disabled',
			$principal['expired'] ?? false => 'The key expired',
			$principal['revoked'] ?? false => 'The grant was revoked',
			$principal['unregistered'] ?? false => 'The client is no longer registered',
			default => null
		};
		$leaves = [];
		if ($kind === 'oauth')
		{
			// Registration can permit more scopes than the user ever consented to.
			$scopes = OAuthScopes::Within(json_decode($principal['scopes'], true), json_decode($principal['ceiling'], true));
			foreach ($scopes as $scope)
			{
				foreach (OAuthScopes::PermissionsAcrossRoutes([$scope]) as $name)
				{
					$missing = isset($paths[$name]) ? null : 'The owner does not hold this permission';
					$leaves[$name] ??= self::Leaf($name, $reason ?? $missing, $paths[$name] ?? []);
					$leaves[$name]['sources'][] = self::Source('scope', $scope, $name);
				}
			}
			return [$owner, OAuthScopes::AreReadOnly($scopes), $leaves];
		}

		if ($principal['scoped'] ?? false)
		{
			$selected = $this->Query(<<<'SQL'
				SELECT root.name AS granted, leaf.name
				FROM api_key_permissions kp JOIN permission_hierarchy root ON root.id = kp.permission_id
				JOIN permission_tree tree ON tree.id = root.id
				JOIN permission_hierarchy leaf ON leaf.name = tree.name
				WHERE kp.api_key_id = ? AND (leaf.name IN ('STOCK_PURCHASE', 'STOCK_CONSUME')
					OR NOT EXISTS (SELECT FROM permission_hierarchy child WHERE child.parent = leaf.id))
				ORDER BY leaf.name, root.name
				SQL, [$id]);
			foreach ($selected->fetchAll(PDO::FETCH_ASSOC) as $grant)
			{
				$name = $grant['name'];
				$missing = isset($paths[$name]) ? null : 'The owner does not hold this permission';
				$leaves[$name] ??= self::Leaf($name, $reason ?? $missing, $paths[$name] ?? []);
				$leaves[$name]['sources'][] = self::Source('key', $principal['key_type'], $grant['granted']);
			}
			return [$owner, (bool)$principal['read_only'], $leaves];
		}

		// A read-only key refuses HTTP methods. It still carries the owner's grants.
		foreach ($paths as $name => $sources)
		{
			if ($kind === 'key')
			{
				$sources[] = self::Source('key', $principal['key_type'], $name);
			}
			$leaves[$name] = self::Leaf($name, $reason, $sources);
		}
		return [$owner, (bool)($principal['read_only'] ?? false), $leaves];
	}

	private function ServiceAccess(int $id): array
	{
		// A label key survives its provisioner. Only calendar access is also
		// bounded by a user's grants, and the report omits that user's identity.
		$row = $this->Query("SELECT c.package, c.version, array_to_json(p.leaves) AS leaves,
			c.maximum_package IS NULL AS catalog, k.user_id,
			CASE
				WHEN c.revoked_at IS NOT NULL OR a.revoked_at IS NOT NULL THEN 'The service credential was revoked'
				WHEN r.package IS NOT NULL THEN 'The package version was retired'
				WHEN k.expires <= clock_timestamp() THEN 'The key expired'
				WHEN k.key_type = 'special-purpose-calendar-ical' AND u.disabled_at IS NOT NULL THEN 'The user is disabled'
				WHEN c.api_key_id IS NULL AND (c.issuer <> ? OR EXISTS (
					SELECT FROM user_identities i WHERE i.issuer = c.issuer AND i.subject = c.subject
				) OR EXISTS (SELECT FROM oauth_clients o WHERE o.client_id = c.client_id)) THEN 'The workload binding is unavailable'
				WHEN w.consumed_at IS NOT NULL OR s.revoked_at IS NOT NULL OR s.expires_at <= clock_timestamp()
					OR worker.active = 0 OR (k.key_type LIKE 'label-%' AND w.api_key_id IS NULL)
					THEN 'The worker or its credential is inactive'
			END AS reason
			FROM victual_auth.service_credentials c
			JOIN victual_auth.service_accounts a ON a.id = c.service_account_id
			JOIN victual_auth.package_versions p USING (package, version)
			LEFT JOIN victual_auth.retired_package_versions r USING (package, version)
			LEFT JOIN api_keys k ON k.id = c.api_key_id
			LEFT JOIN users u ON u.id = k.user_id
			LEFT JOIN label_worker_credentials w ON w.api_key_id = k.id
			LEFT JOIN label_workers worker ON worker.id = coalesce(w.worker_id, c.worker_id)
			LEFT JOIN label_worker_sessions s ON s.id = w.session_id
			WHERE c.id = ?", [VICTUAL_OAUTH_ISSUER, $id])->fetch(PDO::FETCH_ASSOC);
		if (!$row)
		{
			throw new EInvalidApiQuery('No such principal');
		}
		$package = $row['package'] . ' v' . $row['version'];
		$operations = json_decode($row['leaves'], true);
		$grants = array_combine($operations, $operations);
		$calendar = $row['package'] === 'special-key/calendar-sharing';
		$blocked = [];
		if ($calendar)
		{
			$grants = $this->Query('SELECT event_read, operation FROM ' . ApiKeyService::CALENDAR_EVENT_READS . '
				AS calendar(operation, event_read) WHERE operation IN (SELECT jsonb_array_elements_text(?::jsonb))',
				[$row['leaves']])->fetchAll(PDO::FETCH_KEY_PAIR);
			$blocked = array_fill_keys(array_diff(array_keys($grants), User::HeldPermissionNames((int)$row['user_id'])),
				'The owner does not hold this permission');
		}
		elseif ($row['catalog'])
		{
			$available = array_filter(EntityReadPolicy::PERMISSIONS, static fn ($entity) =>
				OAuthScopes::AllowsServiceRead('GET', '/api/objects/{entity}', $entity), ARRAY_FILTER_USE_KEY);
			$blocked = array_fill_keys(array_diff($operations, $available), 'No workload route allows this permission');
		}
		$leaves = [];
		foreach ($grants as $name => $grant)
		{
			$leaves[$name] = self::Leaf($name, $row['reason'] ?? $blocked[$name] ?? null,
				[self::Source('package', $package, $grant)]);
		}
		return [null, $calendar || $row['catalog'], $leaves];
	}
}
