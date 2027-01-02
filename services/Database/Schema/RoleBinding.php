<?php

namespace Victual\Services\Database\Schema;

/**
 * Checks deployment roles and the names recorded for this database (ADR-0063 and ADR-0071).
 */
class RoleBinding
{
	public const UNCHANGED = 'unchanged';
	public const REBIND = 'rebind';
	public const PUBLISHER_LEDGER_MIGRATION = 337;

	/** What an operator is told to do about any of these refusals. */
	private const REMEDY = ' Run deploy/postgres/roles.sql against this database as an administrator; docs/manual/operator/updating-migrations.md describes it.';

	/** What every request asks about its login. It reads no table, and so costs next to nothing. */
	public const LOGIN_SQL = "session_user AS login, CASE current_setting('is_superuser') WHEN 'on' THEN 'SUPERUSER' END AS bypasses, false AS may_forge";

	/**
	 * What victual_auth.record() refuses a login for (ADR-0063 decision 3), as columns of a SELECT.
	 * On a new connection, which is what PHP has, this takes most of a millisecond. So only the
	 * request that decides whether the application is ready asks it. The table is found by the catalog, because naming one in a schema the login may not use fails.
	 */
	public const START_SQL = <<<'SQL'
		session_user AS login,
		(SELECT CASE WHEN rolsuper THEN 'SUPERUSER' WHEN rolbypassrls THEN 'BYPASSRLS' END FROM pg_roles WHERE rolname = session_user) AS bypasses,
		coalesce((SELECT has_table_privilege(session_user, c.oid, 'INSERT, UPDATE, DELETE, TRUNCATE') FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
			WHERE n.nspname = 'victual_auth' AND c.relname = 'principal_context'), false) AS may_forge
		SQL;

	/**
	 * Why the application may not serve as the login it connected with, or null when it may. No
	 * setting turns this off: the database would refuse every authenticated request.
	 *
	 * @param array{login: string, bypasses: ?string, may_forge: bool} $login The columns of LOGIN_SQL or START_SQL
	 * @return array{0: string, 1: string}|null The cause, and the same with the roles' names
	 */
	public static function LoginProblem(array $login, RoleNames $roles): ?array
	{
		$cause = match (true)
		{
			$login['bypasses'] !== null => 'the database login has ' . $login['bypasses'] . ', so no permission would hold for it',
			$login['may_forge'] => 'the database login can write the table that says who a request acts for',
			$login['login'] !== $roles->Get('app') => 'the database login is not the one configured for the application',
			default => null
		};

		return $cause === null ? null : [$cause, $cause . '. It connected as "' . $login['login'] . '" and the application\'s login is "' . $roles->Get('app') . '"'];
	}

	/** The connected login is the one configured for migrating (ADR-0063 decision 7). */
	public static function AssertMigrator(\PDO $pdo, RoleNames $roles): void
	{
		$login = $pdo->query('SELECT session_user')->fetchColumn();

		if ($login !== $roles->Get('migrate'))
		{
			throw new SchemaReleaseException('This command migrates the database. It connected as "' . $login . '", and the configured migrating role is "' . $roles->Get('migrate') . '". '
				. 'Connect as that role, or set DB_ROLE_PREFIX or DB_ROLE_MIGRATE to the names this deployment uses.');
		}
	}

	/** Every bound role exists and holds nothing it must not. Any role may read pg_roles. */
	public static function AssertProvisioned(\PDO $pdo, RoleNames $roles): void
	{
		$find = $pdo->prepare('SELECT rolname, rolcanlogin, rolsuper, rolbypassrls, rolcreaterole, rolinherit, rolcreatedb, rolreplication,
			EXISTS (SELECT FROM pg_catalog.pg_auth_members m WHERE m.member = r.oid) AS has_membership
			FROM pg_catalog.pg_roles r WHERE rolname = ANY (CAST(? AS text[]))');
		$find->execute(['{' . implode(',', array_map(fn ($name) => '"' . $name . '"', $roles->All())) . '}']);
		$found = array_column($find->fetchAll(\PDO::FETCH_ASSOC), null, 'rolname');
		$problems = [];

		foreach ($roles->All() as $purpose => $name)
		{
			if (!isset($found[$name]))
			{
				$problems[] = '"' . $name . '" (' . $purpose . ') does not exist';
				continue;
			}

			$publisher = $purpose === 'mqtt_publisher';
			$attributes = array_keys(array_filter([
				'LOGIN' => $found[$name]['rolcanlogin'] && in_array($purpose, RoleNames::OWNER_PURPOSES, true),
				'SUPERUSER' => $found[$name]['rolsuper'],
				'BYPASSRLS' => $found[$name]['rolbypassrls'],
				'CREATEROLE' => $found[$name]['rolcreaterole'],
				'INHERIT' => $found[$name]['rolinherit'],
				'NOLOGIN' => $publisher && !$found[$name]['rolcanlogin'],
				'CREATEDB' => $publisher && $found[$name]['rolcreatedb'],
				'REPLICATION' => $publisher && $found[$name]['rolreplication'],
				'role membership' => $publisher && $found[$name]['has_membership']
			]));

			if ($attributes !== [])
			{
				$problems[] = '"' . $name . '" (' . $purpose . ') has ' . implode(', ', $attributes) . ', which it must not';
			}
		}

		if ($problems !== [])
		{
			throw new SchemaReleaseException('The database roles are not ready: ' . implode('; ', $problems) . '.' . self::REMEDY);
		}
	}

	/** The connected role can do a release's work: act as each owner role, and create victual_auth. */
	public static function AssertCanMigrate(\PDO $pdo, RoleNames $roles): void
	{
		// PostgreSQL 16 split membership into INHERIT and SET. Before that, membership was both.
		$privilege = (int)$pdo->query('SHOW server_version_num')->fetchColumn() >= 160000 ? 'SET' : 'MEMBER';
		$can = $pdo->prepare('SELECT pg_has_role(current_user, ?, ?)');
		$problems = [];

		foreach (RoleNames::OWNER_PURPOSES as $purpose)
		{
			$can->execute([$roles->Get($purpose), $privilege]);

			if ($can->fetchColumn() !== true)
			{
				$problems[] = 'it cannot act as "' . $roles->Get($purpose) . '"';
			}
		}

		if ($pdo->query("SELECT to_regnamespace('" . SchemaState::AUTH_SCHEMA . "') IS NULL AND NOT has_database_privilege(current_database(), 'CREATE')")->fetchColumn() === true)
		{
			$problems[] = 'it cannot create a schema in this database';
		}

		if ($problems !== [])
		{
			throw new SchemaReleaseException('The connected role "' . $pdo->query('SELECT current_user')->fetchColumn() . '" cannot migrate this database: ' . implode('; ', $problems) . '.' . self::REMEDY);
		}
	}

	/**
	 * Migration 0337 adds the publisher to the nine matching bindings of older databases.
	 * After it commits, the recorded name identifies the login whose grants must be retired.
	 */
	public static function Reconcile(\PDO $pdo, RoleNames $roles, bool $rebind, bool $publisherLedgerInstalled): string
	{
		// No table yet, or a role that may not read it. Only the migrating role made it and may. The
		// catalog is asked because to_regclass() fails for a role that may not look into the schema.
		$readable = $pdo->query("SELECT has_table_privilege(c.oid, 'SELECT') FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
			WHERE n.nspname = '" . SchemaState::AUTH_SCHEMA . "' AND c.relname = 'role_binding'")->fetchColumn();

		if ($readable !== true && !$publisherLedgerInstalled)
		{
			return self::UNCHANGED;
		}

		$bound = $pdo->query('SELECT purpose, role_name FROM victual_auth.role_binding')->fetchAll(\PDO::FETCH_KEY_PAIR);
		if ($publisherLedgerInstalled && !isset($bound['mqtt_publisher']))
		{
			throw new SchemaReleaseException('The mqtt_publisher binding is missing after migration 0337. Restore the recorded publisher name in victual_auth.role_binding before migrating so its ledger grants can be retired on rebind.');
		}

		$configured = $roles->All();
		if ($publisherLedgerInstalled && $bound['mqtt_publisher'] === $configured['mqtt_publisher'])
		{
			// A newly created login can reuse the name of a publisher that was renamed.
			if (self::PublisherWriter($pdo, $configured['mqtt_publisher']) === null)
			{
				if (!$rebind)
				{
					throw new SchemaReleaseException('The bound mqtt_publisher lacks its ledger grants. Check the configured login and run bin/victual-migrate --rebind-roles.');
				}
				return self::REBIND;
			}
		}

		$different = [];

		foreach ($configured as $purpose => $name)
		{
			if (($bound[$purpose] ?? null) !== $name)
			{
				$different[$purpose] = $purpose . ' is "' . $name . '" in the configuration and "' . ($bound[$purpose] ?? '') . '" in the database';
			}
		}

		if ($different === [])
		{
			return self::UNCHANGED;
		}

		if (array_keys($different) === ['mqtt_publisher'] && !isset($bound['mqtt_publisher']) && count($bound) === count($configured) - 1)
		{
			return self::UNCHANGED;
		}

		if (!$rebind)
		{
			throw new SchemaReleaseException('The configured database roles are not the ones this database was migrated with: ' . implode('; ', $different) . '. '
				. 'Correct the configuration, or, once the roles have been renamed or created, run bin/victual-migrate --rebind-roles.');
		}

		return self::REBIND;
	}

	/**
	 * A rename carries the grants with the role. A recycled name alone does not identify
	 * the old publisher. Application logins keep table-wide INSERT and UPDATE, while the
	 * publisher has column writes and DELETE. Refuse an ambiguous transfer.
	 */
	private static function PublisherWriter(\PDO $pdo, string $publisher, ?string $previous = null): ?string
	{
		$writers = $pdo->query(<<<'SQL'
			WITH rights AS (
				SELECT a.grantee, a.privilege_type AS privilege
				FROM pg_class c, aclexplode(c.relacl) a
				WHERE c.oid = 'public.mqtt_published_entities'::regclass
				UNION ALL
				SELECT a.grantee, a.privilege_type || ':' || c.attname
				FROM pg_attribute c, aclexplode(c.attacl) a
				WHERE c.attrelid = 'public.mqtt_published_entities'::regclass AND NOT c.attisdropped
				UNION ALL
				SELECT a.grantee, a.privilege_type
				FROM pg_class c, aclexplode(c.relacl) a
				WHERE c.oid = 'public.mqtt_published_entities_id_seq'::regclass AND a.privilege_type = 'USAGE'
			)
			SELECT r.rolname, array_agg(privilege) @> ARRAY[
				'SELECT', 'DELETE', 'INSERT:object_id', 'INSERT:payload_hash', 'UPDATE:payload_hash', 'USAGE'
			] AS complete
			FROM rights JOIN pg_roles r ON r.oid = grantee GROUP BY r.rolname
			HAVING bool_or(privilege IN ('INSERT:object_id', 'INSERT:payload_hash', 'UPDATE:payload_hash'))
				OR (bool_or(privilege = 'DELETE') AND NOT bool_or(privilege IN ('INSERT', 'UPDATE')))
			SQL)->fetchAll(\PDO::FETCH_KEY_PAIR);
		foreach ($writers as $name => $complete)
		{
			if (!$complete || count($writers) > 1 || ($name !== $publisher && $name !== $previous))
			{
				throw new SchemaReleaseException('Unexpected or incomplete MQTT ledger grants for ' . RoleNames::Quote($name)
					. '. Check for a renamed publisher and reconcile its ledger grants before migrating.');
			}
		}

		return array_key_first($writers);
	}

	/** Run inside the transaction that installs or transfers the ledger grants (ADR-0071). */
	public static function BindPublisherLedger(\PDO $pdo, RoleNames $roles): void
	{
		$identity = $pdo->query(<<<'SQL'
			SELECT EXISTS (
				SELECT FROM pg_class l JOIN pg_attribute id ON id.attrelid = l.oid
				JOIN pg_depend d ON d.refclassid = 'pg_class'::regclass AND d.refobjid = l.oid AND d.refobjsubid = id.attnum
				JOIN pg_class s ON d.classid = 'pg_class'::regclass AND d.objid = s.oid AND d.objsubid = 0 AND d.deptype = 'i'
				WHERE l.oid = 'public.mqtt_published_entities'::regclass AND l.relkind = 'r'
					AND pg_get_userbyid(l.relowner) = current_user AND id.attname = 'id' AND id.attidentity IN ('a', 'd')
					AND s.oid = to_regclass('public.mqtt_published_entities_id_seq') AND s.relkind = 'S' AND s.relowner = l.relowner)
			SQL)->fetchColumn();
		if (!$identity)
		{
			throw new SchemaReleaseException('Expected public.mqtt_published_entities_id_seq to generate ledger IDs. Check the table and sequence before migrating.');
		}

		$publisher = $roles->Get('mqtt_publisher');
		$previous = $pdo->query("SELECT role_name FROM victual_auth.role_binding WHERE purpose = 'mqtt_publisher'")->fetchColumn();
		$writer = self::PublisherWriter($pdo, $publisher, $previous === false ? null : $previous);

		foreach ([
			'SELECT, DELETE, INSERT (object_id, payload_hash), UPDATE (payload_hash) ON TABLE public.mqtt_published_entities',
			'USAGE ON SEQUENCE public.mqtt_published_entities_id_seq'
		] as $privilege)
		{
			if ($writer !== null && $writer !== $publisher)
			{
				$pdo->exec('REVOKE ' . $privilege . ' FROM ' . RoleNames::Quote($writer));
			}
			$pdo->exec('GRANT ' . $privilege . ' TO ' . $roles->Quoted('mqtt_publisher'));
		}
		$pdo->prepare("INSERT INTO victual_auth.role_binding AS b (purpose, role_name) VALUES ('mqtt_publisher', ?)
			ON CONFLICT (purpose) DO UPDATE SET role_name = EXCLUDED.role_name, bound_at = CURRENT_TIMESTAMP
			WHERE b.role_name <> EXCLUDED.role_name")->execute([$publisher]);
	}

	/**
	 * Gives each configured role what the role bound before it was granted. For the functions and
	 * views the managed files say who may use them, but the grants on tables, schemas and types were made by
	 * migrations, which do not run again. A renamed role still has its own.
	 *
	 * A replaced owner loses its grants. The previous application login keeps its grants.
	 * The publisher moves only the ledger rights specified by ADR-0071.
	 */
	public static function MovePrivileges(\PDO $pdo, RoleNames $roles, ?string $onlyPurpose = null): void
	{
		$find = $pdo->prepare(<<<'SQL'
			WITH schemas AS (
				SELECT oid, nspname, nspacl FROM pg_namespace WHERE nspname IN (current_schema(), 'victual_auth')
			), granted AS (
				SELECT a.grantee, a.privilege_type AS privilege, format('SCHEMA %I', s.nspname) AS target FROM schemas s, aclexplode(s.nspacl) AS a
				UNION ALL
				SELECT a.grantee, a.privilege_type, format('%s %I.%I', CASE c.relkind WHEN 'S' THEN 'SEQUENCE' ELSE 'TABLE' END, s.nspname, c.relname)
				FROM pg_class c JOIN schemas s ON s.oid = c.relnamespace, aclexplode(c.relacl) AS a WHERE c.relkind IN ('r', 'p', 'S')
				UNION ALL
				SELECT a.grantee, format('%s (%I)', a.privilege_type, t.attname), format('TABLE %I.%I', s.nspname, c.relname)
				FROM pg_attribute t JOIN pg_class c ON c.oid = t.attrelid JOIN schemas s ON s.oid = c.relnamespace, aclexplode(t.attacl) AS a WHERE c.relkind IN ('r', 'p')
			)
			SELECT privilege || ' ON ' || target FROM granted WHERE grantee = (SELECT oid FROM pg_roles WHERE rolname = ?) ORDER BY 1
			SQL);

		foreach ($pdo->query('SELECT purpose, role_name FROM victual_auth.role_binding')->fetchAll(\PDO::FETCH_KEY_PAIR) as $purpose => $before)
		{
			if ($onlyPurpose !== null && $purpose !== $onlyPurpose)
			{
				continue;
			}
			if ($purpose === 'mqtt_publisher')
			{
				self::BindPublisherLedger($pdo, $roles);
				continue;
			}
			if ($purpose === 'migrate' || $before === $roles->Get($purpose))
			{
				continue;
			}

			$retire = in_array($purpose, RoleNames::OWNER_PURPOSES, true);
			$find->execute([$before]);

			foreach ($find->fetchAll(\PDO::FETCH_COLUMN) as $privilege)
			{
				$pdo->exec('GRANT ' . $privilege . ' TO ' . $roles->Quoted($purpose));

				if ($retire)
				{
					$pdo->exec('REVOKE ' . $privilege . ' FROM ' . RoleNames::Quote($before));
				}
			}

			self::MoveTypePrivileges($pdo, $before, $roles->Get($purpose), $retire);
		}
	}

	private static function MoveTypePrivileges(\PDO $pdo, string $before, string $after, bool $retire): void
	{
		$types = $pdo->prepare(<<<'SQL'
			SELECT t.oid, format('%s %I.%I', CASE t.typtype WHEN 'd' THEN 'DOMAIN' ELSE 'TYPE' END, s.nspname, t.typname) AS target,
				pg_get_userbyid(t.typowner) AS owner, has_type_privilege(t.oid, 'USAGE WITH GRANT OPTION') AS can_grant,
				EXISTS (SELECT FROM aclexplode(t.typacl) a WHERE a.grantee = (SELECT oid FROM pg_roles WHERE rolname = :after)) AS already_granted
			FROM pg_type t JOIN pg_namespace s ON s.oid = t.typnamespace
			WHERE s.nspname IN (current_schema(), 'victual_auth')
				AND (t.typrelid = 0 OR EXISTS (SELECT FROM pg_class c WHERE c.oid = t.typrelid AND c.relkind = 'c'))
				AND NOT EXISTS (SELECT FROM pg_type element WHERE element.typarray = t.oid)
				AND EXISTS (SELECT FROM aclexplode(t.typacl) a WHERE a.grantee = (SELECT oid FROM pg_roles WHERE rolname = :before))
			ORDER BY target
			SQL);
		$types->execute(['before' => $before, 'after' => $after]);
		$check = $pdo->prepare(<<<'SQL'
			SELECT COALESCE(bool_or(r.rolname = ?), false) AS granted,
				string_agg(quote_ident(pg_get_userbyid(a.grantor)), ', ' ORDER BY a.grantor) FILTER (WHERE r.rolname = ?) AS old_grantors
			FROM pg_type t CROSS JOIN LATERAL aclexplode(t.typacl) a JOIN pg_roles r ON r.oid = a.grantee
			WHERE t.oid = ?
			SQL);

		foreach ($types->fetchAll(\PDO::FETCH_ASSOC) as $type)
		{
			$grant = 'GRANT USAGE ON ' . $type['target'] . ' TO ' . RoleNames::Quote($after);
			$revoke = 'REVOKE USAGE ON ' . $type['target'] . ' FROM ' . RoleNames::Quote($before);
			if ($type['can_grant'])
			{
				if (!$type['already_granted'])
				{
					$pdo->exec($grant);
				}
				if ($retire)
				{
					$pdo->exec($revoke);
				}
			}

			// GRANT and REVOKE can issue only a warning, and REVOKE affects one grantor's ACL.
			$check->execute([$after, $before, $type['oid']]);
			$acl = $check->fetch(\PDO::FETCH_ASSOC);
			if (!$acl['granted'] || ($retire && $acl['old_grantors'] !== null))
			{
				$owner = RoleNames::Quote($type['owner']);
				$remedy = $type['already_granted'] && $acl['granted'] ? '' : ' Have the type owner run ' . $grant . '.';
				if ($retire && $acl['old_grantors'] !== null)
				{
					$remedy .= ' Have the remaining grantors (' . $acl['old_grantors'] . ') run ' . $revoke . '.';
				}
				throw new SchemaReleaseException('Cannot rebind ' . $type['target'] . ' owned by ' . $owner . '.' . $remedy . ' Retry --rebind-roles.');
			}
		}
	}

	public static function Write(\PDO $pdo, RoleNames $roles): void
	{
		$pdo->exec('DELETE FROM victual_auth.role_binding');
		$write = $pdo->prepare('INSERT INTO victual_auth.role_binding (purpose, role_name) VALUES (?, ?)');

		foreach ($roles->All() as $purpose => $name)
		{
			$write->execute([$purpose, $name]);
		}
	}
}
