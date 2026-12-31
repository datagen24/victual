<?php

namespace Victual\Services;

use PDO;
use Victual\Controllers\Api\EInvalidApiQuery;
use Victual\Controllers\Users\PermissionMissingException;
use Victual\Controllers\Users\User;
use Victual\Services\OAuth\AccessTokenValidator;
use Victual\Services\OAuth\OAuthSettings;

/** Versioned workload grants. Neither the issuer nor the service's operator is the acting user. */
class ServiceAccountsService extends BaseService
{
	private const MANAGE = User::PERMISSION_SERVICE_ACCOUNTS_MANAGE;
	private const CALENDAR = 'special-key/calendar-sharing';

	private function Query(string $sql, array $args = []): \PDOStatement
	{
		return DatabaseService::GetInstance()->ExecuteCredentialStatement($sql, $args);
	}

	/** Check the actor under the grant lock and serialize pin changes with static key issuance. */
	private function Mutate($request, callable $work)
	{
		return RolesService::GetInstance()->Mutate($request, self::MANAGE, function () use ($work)
		{
			$this->Query('SELECT pg_advisory_xact_lock(334, 42)');
			return $work();
		});
	}

	public function GetInventory($request): array
	{
		User::CheckPermission($request, self::MANAGE);
		$accounts = $this->Query('SELECT id, name, builtin_package, revoked_at IS NOT NULL AS revoked
			FROM victual_auth.service_accounts ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
		$credentials = $this->Query('SELECT id, service_account_id, api_key_id, client_id, issuer, subject, worker_id,
			maximum_package, package, version, revoked_at IS NOT NULL AS revoked
			FROM victual_auth.service_credentials ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
		$versions = $this->Query('SELECT v.package, v.version, array_to_json(v.leaves) AS leaves, r.package IS NOT NULL AS retired
			FROM victual_auth.package_versions v LEFT JOIN victual_auth.retired_package_versions r USING (package, version)
			WHERE v.version > 0 ORDER BY v.package, v.version')->fetchAll(PDO::FETCH_ASSOC);
		foreach ($versions as &$version)
		{
			$version['leaves'] = json_decode($version['leaves'], true, flags: JSON_THROW_ON_ERROR);
		}
		return compact('accounts', 'credentials', 'versions');
	}

	public function CreateAccount($request, string $name): int
	{
		return $this->Mutate($request, function () use ($name)
		{
			$name = trim($name);
			if ($name === '' || $this->Query('SELECT 1 FROM victual_auth.service_accounts WHERE name = ?', [$name])->fetchColumn())
			{
				throw new EInvalidApiQuery('Supply a nonempty, unique service account name');
			}
			return (int)$this->Query('INSERT INTO victual_auth.service_accounts (name) VALUES (?) RETURNING id', [$name])->fetchColumn();
		});
	}

	/** Resolve once. STOCK_PURCHASE and STOCK_CONSUME still name actions as well as having children. */
	private function Expand(array $permissions): array
	{
		$rows = $this->Query(<<<'SQL'
			SELECT DISTINCT root.name AS requested, leaf.name
			FROM permission_hierarchy root
			JOIN permission_tree tree ON tree.id = root.id
			JOIN permission_hierarchy leaf ON leaf.name = tree.name
			WHERE root.name IN (SELECT jsonb_array_elements_text(?::jsonb))
			  AND (leaf.name IN ('STOCK_PURCHASE', 'STOCK_CONSUME')
			    OR NOT EXISTS (SELECT FROM permission_hierarchy child WHERE child.parent = leaf.id))
			ORDER BY leaf.name
			SQL, [json_encode($permissions, JSON_THROW_ON_ERROR)])->fetchAll(PDO::FETCH_ASSOC);
		if (array_diff($permissions, array_column($rows, 'requested')))
		{
			throw new EInvalidApiQuery('Unknown package permission');
		}
		$leaves = array_values(array_unique(array_column($rows, 'name')));
		// Refuse an entire bundle if even one descendant administers the installation or its principals.
		foreach ($leaves as $leaf)
		{
			if (preg_match('/^(?:USERS?_|ROLES?_|GROUPS?_|API_KEYS_|OAUTH_|SERVICE_|CLIENTS?_|PERMISSIONS_|AUTH_AUDIT_|SYSTEM_INFO_)/', $leaf))
			{
				throw new EInvalidApiQuery('Administrative permissions cannot be packaged');
			}
		}
		if ($this->Query("SELECT 1 FROM permission_hierarchy p JOIN permission_tree t ON t.id = p.id
			WHERE p.name = 'LABELS_ADMIN' AND t.name IN (SELECT jsonb_array_elements_text(?::jsonb))",
			[json_encode($leaves, JSON_THROW_ON_ERROR)])->fetchColumn())
		{
			throw new EInvalidApiQuery('Label administration cannot be packaged');
		}
		return $leaves;
	}

	private function Leaves(string $package, int $version): array
	{
		$json = $this->Query('SELECT array_to_json(v.leaves) FROM victual_auth.package_versions v
			LEFT JOIN victual_auth.retired_package_versions r USING (package, version)
			WHERE v.package = ? AND v.version = ? AND v.version > 0 AND r.package IS NULL', [$package, $version])->fetchColumn();
		if ($json === false)
		{
			throw new EInvalidApiQuery('No active package version');
		}
		return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
	}

	/** Machine actions have their own route vocabulary and the existing worker provisioning gate. */
	private function CheckGrant($request, string $package, array $leaves): void
	{
		if (str_starts_with($package, 'special-key/'))
		{
			if (array_diff($leaves, $this->Leaves($package, 1)))
			{
				throw new EInvalidApiQuery('Permissions exceed the key type');
			}
			if ($package !== self::CALENDAR)
			{
				User::CheckPermission($request, User::PERMISSION_LABEL_WORKERS_UPDATE);
				return;
			}
			if (!in_array(User::PERMISSION_CALENDAR_VIEW, $leaves, true))
			{
				throw new EInvalidApiQuery('Calendar packages require calendar access');
			}
		}
		// Comparing stored names directly avoids adding descendants introduced after publication.
		$missing = array_diff($leaves, User::ResolvedPermissionNames((int)VICTUAL_USER_ID));
		if ($missing)
		{
			throw new PermissionMissingException($request, implode(', ', $missing));
		}
	}

	public function CreateVersion($request, string $package, array $permissions): int
	{
		return $this->Mutate($request, function () use ($request, $package, $permissions)
		{
			if (trim($package) === '' || $package !== trim($package) || !$permissions || !array_is_list($permissions)
				|| count(array_filter($permissions, 'is_string')) !== count($permissions))
			{
				throw new EInvalidApiQuery('Supply a package name and a nonempty list of permission names');
			}
			$leaves = str_starts_with($package, 'special-key/') ? array_values(array_unique($permissions)) : $this->Expand($permissions);
			sort($leaves, SORT_STRING);
			$this->CheckGrant($request, $package, $leaves);
			$version = (int)$this->Query('SELECT COALESCE(max(version), 0) + 1 FROM victual_auth.package_versions WHERE package = ?', [$package])->fetchColumn();
			$this->Query('SELECT victual_auth.add_package_version(?, ?, ARRAY(SELECT jsonb_array_elements_text(?::jsonb)))',
				[$package, $version, json_encode($leaves, JSON_THROW_ON_ERROR)]);
			return $version;
		});
	}

	private function RequireAccount(int $id, bool $allowBuiltin = false): void
	{
		$row = $this->Query('SELECT builtin_package FROM victual_auth.service_accounts WHERE id = ? AND revoked_at IS NULL', [$id])->fetch(PDO::FETCH_ASSOC);
		if (!$row || (!$allowBuiltin && $row['builtin_package'] !== null))
		{
			throw new EInvalidApiQuery('Supply an active account. Built-in accounts are reserved for classic credentials.');
		}
	}

	/** Bind a preconfigured Keycloak workload. No user client or linked subject can become a service. */
	public function IssueCredential($request, int $accountId, string $clientId, string $package, int $version, string $subject, ?int $workerId = null): int
	{
		return $this->Mutate($request, function () use ($request, $accountId, $clientId, $package, $version, $subject, $workerId)
		{
			$this->RequireAccount($accountId);
			$this->Query('LOCK TABLE user_identities, oauth_clients IN SHARE MODE');
			$this->CheckGrant($request, $package, $this->Leaves($package, $version));
			$machine = str_starts_with($package, 'special-key/');
			if ($package === self::CALENDAR || $machine !== ($workerId !== null)
				|| ($machine && !$this->Query('SELECT 1 FROM label_workers WHERE id = ? AND active = 1', [$workerId])->fetchColumn()))
			{
				throw new EInvalidApiQuery('Only label packages take a worker, and it must be active. Calendar links use static credentials.');
			}
			if (!OAuthSettings::IsEnabled() || !preg_match('/^[\x21-\x7e]{1,255}$/D', $clientId)
				|| !preg_match('/^[\x21-\x7e]{1,255}$/D', $subject)
				|| in_array($clientId, [OAuthSettings::CLIENT_ID, AccessTokenValidator::EXCHANGER, 'victual-registration-adapter', 'victual-workload-disabler', 'victual-session-poller', 'victual-scim'], true)
				|| $this->Query('SELECT 1 FROM oauth_clients WHERE client_id = ?
					UNION ALL SELECT 1 FROM user_identities WHERE issuer = ? AND subject = ?
					UNION ALL SELECT 1 FROM victual_auth.service_credentials WHERE issuer = ? AND (client_id = ? OR subject = ?)',
					[$clientId, VICTUAL_OAUTH_ISSUER, $subject, VICTUAL_OAUTH_ISSUER, $clientId, $subject])->fetchColumn())
			{
				throw new EInvalidApiQuery('Supply a distinct workload client and subject for the configured issuer');
			}
			return (int)$this->Query('INSERT INTO victual_auth.service_credentials
				(service_account_id, issuer, client_id, subject, package, version, worker_id, maximum_package)
				VALUES (?, ?, ?, ?, ?, ?, ?, ?) RETURNING id',
				[$accountId, VICTUAL_OAUTH_ISSUER, $clientId, $subject, $package, $version, $workerId, $machine ? $package : null])->fetchColumn();
		});
	}

	/** Disabled workers and expired keys can still be revoked. No request can authenticate with them. */
	private function RequireCredential(int $id): array
	{
		$row = $this->Query('SELECT package, version, maximum_package, service_account_id FROM victual_auth.service_credentials
			WHERE id = ? AND revoked_at IS NULL FOR UPDATE', [$id])->fetch(PDO::FETCH_ASSOC);
		if (!$row)
		{
			throw new EInvalidApiQuery('No active credential');
		}
		$this->RequireAccount((int)$row['service_account_id'], true);
		return $row;
	}

	public function MoveCredential($request, int $credentialId, string $package, int $version, bool $preview = false, ?string $confirmation = null): array
	{
		return $this->Mutate($request, function () use ($request, $credentialId, $package, $version, $preview, $confirmation)
		{
			$row = $this->RequireCredential($credentialId);
			$maximum = str_starts_with($package, 'special-key/') ? $package : null;
			if ($row['maximum_package'] !== $maximum)
			{
				throw new EInvalidApiQuery('A credential cannot change its workload type');
			}
			return $this->Move($request, [$credentialId], $row['package'], (int)$row['version'], $package, $version, false, $preview, $confirmation);
		});
	}

	public function NarrowVersion($request, string $package, int $fromVersion, int $toVersion, bool $preview = false, ?string $confirmation = null): array
	{
		return $this->Mutate($request, function () use ($request, $package, $fromVersion, $toVersion, $preview, $confirmation)
		{
			$ids = $this->Query('SELECT id FROM victual_auth.service_credentials
				WHERE package = ? AND version = ? AND revoked_at IS NULL ORDER BY id FOR UPDATE',
				[$package, $fromVersion])->fetchAll(PDO::FETCH_COLUMN);
			if (!$ids)
			{
				throw new EInvalidApiQuery('No active credentials on this version');
			}
			return $this->Move($request, $ids, $package, $fromVersion, $package, $toVersion, true, $preview, $confirmation);
		});
	}

	/** Recompute the exact set being moved before accepting a preview. Authorization runs on both requests. */
	private function Move($request, array $ids, string $source, int $from, string $package, int $version, bool $bulk, bool $preview, ?string $confirmation): array
	{
		$previous = $this->Leaves($source, $from);
		$next = $this->Leaves($package, $version);
		$this->CheckGrant($request, $source, $previous);
		$this->CheckGrant($request, $package, $next);
		$added = array_values(array_diff($next, $previous));
		$removed = array_values(array_diff($previous, $next));
		if (($source === $package && $from === $version) || ($bulk && ($added || !$removed)))
		{
			throw new EInvalidApiQuery('Select a different version. A bulk move must only remove permissions.');
		}
		$digest = hash('sha256', json_encode([$bulk, $ids, $source, $from, $package, $version], JSON_THROW_ON_ERROR));
		if (!$preview)
		{
			if ($confirmation !== $digest)
			{
				throw new EInvalidApiQuery('Preview the current credential changes before confirming');
			}
			$this->Query('UPDATE victual_auth.service_credentials SET package = ?, version = ?
				WHERE id IN (SELECT jsonb_array_elements_text(?::jsonb)::integer)',
				[$package, $version, json_encode($ids, JSON_THROW_ON_ERROR)]);
		}
		return ['credential_ids' => $ids, 'added' => $added, 'removed' => $removed, 'confirmation' => $digest];
	}

	public function RevokeCredential($request, int $id): void
	{
		$this->Mutate($request, function () use ($request, $id)
		{
			$row = $this->RequireCredential($id);
			$this->CheckGrant($request, $row['package'], $this->Leaves($row['package'], (int)$row['version']));
			$this->Query('UPDATE victual_auth.service_credentials SET revoked_at = clock_timestamp() WHERE id = ?', [$id]);
		});
	}

	public function RevokeAccount($request, int $id): void
	{
		$this->Mutate($request, function () use ($request, $id)
		{
			$this->RequireAccount($id);
			$pins = $this->Query('SELECT DISTINCT package, version FROM victual_auth.service_credentials
				WHERE service_account_id = ? AND revoked_at IS NULL', [$id])->fetchAll(PDO::FETCH_ASSOC);
			foreach ($pins as $pin)
			{
				$this->CheckGrant($request, $pin['package'], $this->Leaves($pin['package'], (int)$pin['version']));
			}
			$this->Query('UPDATE victual_auth.service_accounts SET revoked_at = clock_timestamp() WHERE id = ?', [$id]);
			$this->Query('UPDATE victual_auth.service_credentials SET revoked_at = clock_timestamp()
				WHERE service_account_id = ? AND revoked_at IS NULL', [$id]);
		});
	}

	public function RetireVersion($request, string $package, int $version): void
	{
		$this->Mutate($request, function () use ($request, $package, $version)
		{
			$this->CheckGrant($request, $package, $this->Leaves($package, $version));
			if ($version === 1 && str_starts_with($package, 'special-key/'))
			{
				throw new EInvalidApiQuery('Classic keys require their initial package version');
			}
			if ($this->Query('SELECT 1 FROM victual_auth.service_credentials
				WHERE package = ? AND version = ? AND revoked_at IS NULL', [$package, $version])->fetchColumn())
			{
				throw new EInvalidApiQuery('Reassign or revoke all active credentials before retiring a version');
			}
			$this->Query('INSERT INTO victual_auth.retired_package_versions (package, version) VALUES (?, ?)', [$package, $version]);
		});
	}
}
