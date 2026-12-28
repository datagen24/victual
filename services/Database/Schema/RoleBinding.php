<?php

namespace Victual\Services\Database\Schema;

/**
 * Checks the nine roles against the server, and the names against those the database was migrated
 * with (ADR-0063 decision 7).
 */
class RoleBinding
{
	/** What an operator is told to do about any of these refusals. */
	private const REMEDY = ' Run deploy/postgres/roles.sql against this database as an administrator; docs/manual/operator/updating-migrations.md describes it.';

	/** Every bound role exists and holds nothing it must not. Any role may read pg_roles. */
	public static function AssertProvisioned(\PDO $pdo, RoleNames $roles): void
	{
		$find = $pdo->prepare('SELECT rolname, rolcanlogin, rolsuper, rolbypassrls, rolcreaterole, rolinherit FROM pg_roles WHERE rolname = ANY (CAST(? AS text[]))');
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

			$attributes = array_keys(array_filter([
				'LOGIN' => $found[$name]['rolcanlogin'] && in_array($purpose, RoleNames::OWNER_PURPOSES, true),
				'SUPERUSER' => $found[$name]['rolsuper'],
				'BYPASSRLS' => $found[$name]['rolbypassrls'],
				'CREATEROLE' => $found[$name]['rolcreaterole'],
				'INHERIT' => $found[$name]['rolinherit']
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
	 * The names recorded for the database are the ones configured now. Returns whether they had to
	 * be replaced, which only $rebind allows.
	 */
	public static function Reconcile(\PDO $pdo, RoleNames $roles, bool $rebind): bool
	{
		// No schema yet, or a role that may not look into it. Only the migrating role made it and may,
		// and to_regclass() fails outright for any other, so the privilege is asked first.
		if ($pdo->query("SELECT has_schema_privilege(oid, 'USAGE') FROM pg_namespace WHERE nspname = '" . SchemaState::AUTH_SCHEMA . "'")->fetchColumn() !== true)
		{
			return false;
		}

		if ($pdo->query("SELECT to_regclass('" . SchemaState::AUTH_SCHEMA . ".role_binding') IS NULL")->fetchColumn() === true)
		{
			return false;
		}

		$bound = $pdo->query('SELECT purpose, role_name FROM victual_auth.role_binding')->fetchAll(\PDO::FETCH_KEY_PAIR);
		$different = [];

		foreach ($roles->All() as $purpose => $name)
		{
			if (($bound[$purpose] ?? null) !== $name)
			{
				$different[] = $purpose . ' is "' . $name . '" in the configuration and "' . ($bound[$purpose] ?? '') . '" in the database';
			}
		}

		if ($different === [])
		{
			return false;
		}

		if (!$rebind)
		{
			throw new SchemaReleaseException('The configured database roles are not the ones this database was migrated with: ' . implode('; ', $different) . '. '
				. 'Correct the configuration, or, once the roles have been renamed or created, run bin/victual-migrate --rebind-roles.');
		}

		return true;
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
