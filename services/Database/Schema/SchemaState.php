<?php

namespace Victual\Services\Database\Schema;

/**
 * What the catalog holds and what the runner recorded about it, for the application's own schema
 * and for victual_auth.
 */
class SchemaState
{
	public const AUTH_SCHEMA = 'victual_auth';

	/** The migration runner's own tables. The application reads them and may change none. */
	public const RECORD_TABLES = ['schema_objects', 'schema_image', 'schema_release', 'schema_drift', 'schema_pins', 'schema_post_commit_steps'];

	/** The digest of the applied files; ManagedSchema::Digest() computes the same from an image's own. */
	public const DIGEST_SQL = <<<'SQL'
		SELECT encode(sha256(convert_to(coalesce(string_agg(kind || ' ' || name || ' ' || file_sha256, E'\n'
			ORDER BY (kind || ' ' || name || ' ' || file_sha256) COLLATE "C"), ''), 'UTF8')), 'hex')
		FROM schema_objects
		SQL;

	/**
	 * Every view, function and trigger no extension owns, with a hash of all that defines its
	 * behaviour and access (ADR-0060 decision 3).
	 *
	 * The catalog's renderings leave out the owner, the privileges, a view's options and whether a
	 * trigger is enabled, so each is added. A NULL access list means PostgreSQL's default, which for
	 * a function lets PUBLIC execute it, so it is expanded rather than read as empty.
	 */
	private const CATALOG_SQL = <<<'SQL'
		WITH schemas AS (
			SELECT oid, CASE WHEN nspname = current_schema() THEN '' ELSE nspname || '.' END AS prefix
			FROM pg_namespace WHERE nspname IN (current_schema(), 'victual_auth')
		), found AS (
			SELECT 'function' AS kind, s.prefix || p.proname AS name, p.oid, pg_get_userbyid(p.proowner) AS owner,
				p.prosecdef AS definer, pg_get_functiondef(p.oid) AS definition,
				(SELECT string_agg(entry, ',' ORDER BY entry COLLATE "C") FROM (
					SELECT format('%s:%s:%s', CASE WHEN a.grantee = 0 THEN 'PUBLIC' ELSE quote_ident(pg_get_userbyid(a.grantee)) END, a.privilege_type, a.is_grantable) AS entry
					FROM aclexplode(coalesce(p.proacl, acldefault('f', p.proowner))) AS a) AS entries) AS access
			FROM pg_proc p JOIN schemas s ON s.oid = p.pronamespace
			WHERE p.prokind IN ('f', 'p', 'w')
				AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid = 'pg_proc'::regclass AND d.objid = p.oid AND d.deptype = 'e')
			UNION ALL
			SELECT 'view', s.prefix || c.relname, c.oid, pg_get_userbyid(c.relowner),
				false, pg_get_viewdef(c.oid) || coalesce(E'\noptions=' || array_to_string(c.reloptions, ','), ''),
				(SELECT string_agg(entry, ',' ORDER BY entry COLLATE "C") FROM (
					SELECT format('%s:%s:%s', CASE WHEN a.grantee = 0 THEN 'PUBLIC' ELSE quote_ident(pg_get_userbyid(a.grantee)) END, a.privilege_type, a.is_grantable) AS entry
					FROM aclexplode(coalesce(c.relacl, acldefault('r', c.relowner))) AS a
					UNION ALL
					SELECT format('%s.%s:%s:%s', quote_ident(t.attname), CASE WHEN a.grantee = 0 THEN 'PUBLIC' ELSE quote_ident(pg_get_userbyid(a.grantee)) END, a.privilege_type, a.is_grantable)
					FROM pg_attribute t, aclexplode(t.attacl) AS a WHERE t.attrelid = c.oid AND t.attacl IS NOT NULL) AS entries)
			FROM pg_class c JOIN schemas s ON s.oid = c.relnamespace
			WHERE c.relkind = 'v'
				AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid = 'pg_class'::regclass AND d.objid = c.oid AND d.deptype = 'e')
			UNION ALL
			SELECT 'trigger', s.prefix || c.relname || '/' || t.tgname, t.oid, NULL,
				false, pg_get_triggerdef(t.oid) || E'\nenabled=' || t.tgenabled::text, ''
			FROM pg_trigger t JOIN pg_class c ON c.oid = t.tgrelid JOIN schemas s ON s.oid = c.relnamespace
			WHERE NOT t.tgisinternal
				AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid = 'pg_trigger'::regclass AND d.objid = t.oid AND d.deptype = 'e')
		)
		SELECT kind, name, oid::bigint AS oid, owner, definer::int AS definer, access,
			encode(sha256(convert_to('owner=' || coalesce(owner, '') || E'\naccess=' || coalesce(access, ''), 'UTF8')), 'hex') AS access_sha256,
			encode(sha256(convert_to(definition || E'\nowner=' || coalesce(owner, '') || E'\naccess=' || coalesce(access, ''), 'UTF8')), 'hex') AS catalog_sha256
		FROM found
		ORDER BY kind, name, oid
		SQL;

	/** @return array<string, array<int, array<string, mixed>>> key => one entry per object of that name; a function can have several */
	public static function Catalog(\PDO $pdo): array
	{
		$catalog = [];

		foreach ($pdo->query(self::CATALOG_SQL)->fetchAll(\PDO::FETCH_ASSOC) as $row)
		{
			$row['definer'] = (int)$row['definer'] === 1;
			$catalog[$row['kind'] . ':' . $row['name']][] = $row;
		}

		return $catalog;
	}

	/** Whether migration 0322 has run here. */
	public static function Exists(\PDO $pdo): bool
	{
		return $pdo->query("SELECT to_regclass(quote_ident(current_schema()) || '.schema_objects') IS NOT NULL AND to_regclass(quote_ident(current_schema()) || '.schema_image') IS NOT NULL")->fetchColumn() === true;
	}

	/**
	 * The major version of the server. PostgreSQL renders a definition differently from one to the
	 * next, so a recorded hash compares only with one the same version made.
	 */
	public static function ServerMajor(\PDO $pdo): int
	{
		return intdiv((int)$pdo->query('SHOW server_version_num')->fetchColumn(), 10000);
	}

	/** @return array<string, array<string, mixed>> */
	public static function Recorded(\PDO $pdo): array
	{
		return self::Keyed($pdo->query('SELECT * FROM schema_objects')->fetchAll(\PDO::FETCH_ASSOC));
	}

	/** @return array<string, array<string, mixed>> */
	public static function Pins(\PDO $pdo): array
	{
		return self::Keyed($pdo->query('SELECT * FROM schema_pins ORDER BY kind, name')->fetchAll(\PDO::FETCH_ASSOC));
	}

	/**
	 * Takes back what the application role may do to the runner's tables beyond reading them, and
	 * returns their names. A restore leaves it such privileges: pg_restore creates each table under
	 * the default privileges roles.sql set, and the dump's own grants only add to those.
	 *
	 * @return string[]
	 */
	public static function CloseRecords(\PDO $pdo, RoleNames $roles): array
	{
		$open = $pdo->prepare(<<<'SQL'
			SELECT DISTINCT c.relname
			FROM pg_class c, aclexplode(c.relacl) AS a
			WHERE c.relnamespace = current_schema()::regnamespace
				AND c.relname = ANY (string_to_array(?, ','))
				AND a.grantee = (SELECT oid FROM pg_roles WHERE rolname = ?)
				AND a.grantee <> c.relowner
				AND a.privilege_type <> 'SELECT'
				AND pg_has_role(c.relowner, 'USAGE')
			ORDER BY 1
			SQL);
		$open->execute([implode(',', self::RECORD_TABLES), $roles->Get('app')]);
		$tables = $open->fetchAll(\PDO::FETCH_COLUMN);

		foreach ($tables as $table)
		{
			$pdo->exec('REVOKE ALL ON ' . $table . ' FROM ' . $roles->Quoted('app') . '; GRANT SELECT ON ' . $table . ' TO ' . $roles->Quoted('app'));
		}

		return $tables;
	}

	/** The latest image that applied its files here, or null before the first pass. */
	public static function RecordedImage(\PDO $pdo): ?ImageKey
	{
		$row = $pdo->query('SELECT version, revision, EXTRACT(epoch FROM commit_time)::bigint AS commit_time FROM schema_image')->fetch(\PDO::FETCH_ASSOC);

		return $row === false ? null : new ImageKey($row['version'], $row['revision'], $row['commit_time'] === null ? null : (int)$row['commit_time']);
	}

	public static function Digest(\PDO $pdo): string
	{
		return $pdo->query(self::DIGEST_SQL)->fetchColumn();
	}

	/**
	 * What the request-time check asks, in one round trip: the release in progress, if there is one,
	 * the digest of the applied files, and what RoleBinding::LoginProblem() reads about the login.
	 * It fails when migration 0322 has not run.
	 *
	 * @param bool $starting Whether to ask everything about the login; see RoleBinding::START_SQL
	 * @return array{release: ?string, digest: string, login: string, bypasses: ?string, may_forge: bool}
	 */
	public static function ForRequest(\PDO $pdo, bool $starting): array
	{
		return $pdo->query('SELECT (SELECT version FROM schema_release) AS release, (' . self::DIGEST_SQL . ') AS digest, ' . ($starting ? RoleBinding::START_SQL : RoleBinding::LOGIN_SQL))->fetch(\PDO::FETCH_ASSOC);
	}

	private static function Keyed(array $rows): array
	{
		$keyed = [];

		foreach ($rows as $row)
		{
			$keyed[$row['kind'] . ':' . $row['name']] = $row;
		}

		return $keyed;
	}
}
