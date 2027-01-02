<?php

namespace Victual\Services\Database;

use PDO;
use RuntimeException;
use Victual\Services\Database\Schema\RoleNames;

/** The runtime half of ADR-0071's publisher privilege check, after migration has supplied every grant. */
class PublisherPrivileges
{
	public static function Check(PDO $pdo, RoleNames $roles): void
	{
		// Compare ACLs on both sides. An extra grant (including PUBLIC or a grant option), a missing
		// grant, and a named object of the wrong kind or owner must each fail. Provisioning checks
		// the same upper bound in deploy/postgres/roles.sql before the release objects exist.
		$check = $pdo->prepare(<<<'SQL'
			WITH bindings AS (
				SELECT purpose, r.oid FROM jsonb_each_text(CAST(? AS jsonb)) AS binding(purpose, role_name)
				JOIN pg_roles r ON r.rolname = binding.role_name
			), publisher AS (
				SELECT r.* FROM bindings b JOIN pg_roles r ON r.oid = b.oid
				WHERE b.purpose = 'mqtt_publisher' AND r.rolname = session_user AND r.rolname = current_user
			), system_schemas AS (
				SELECT n.oid FROM pg_namespace n, publisher r
				WHERE (n.nspname = 'information_schema' OR starts_with(n.nspname, 'pg_'))
					AND has_schema_privilege(r.oid, n.oid, 'USAGE')
			), system_relations AS (
				SELECT c.oid, c.relowner, c.relkind, c.relacl FROM pg_class c JOIN system_schemas s ON s.oid = c.relnamespace
				WHERE c.relkind IN ('r', 'p', 'v', 'm', 'f', 'S')
			), system_acls(classoid, objoid, objsubid, acl, acltype, owner_oid, invoker) AS (
				SELECT 'pg_class'::regclass, c.oid, 0, c.relacl, (CASE WHEN c.relkind = 'S' THEN 's' ELSE 'r' END)::"char",
					c.relowner, false FROM system_relations c
				UNION ALL
				SELECT 'pg_class'::regclass, c.oid, t.attnum, t.attacl, 'c', c.relowner, false
				FROM system_relations c JOIN pg_attribute t ON t.attrelid = c.oid WHERE t.attacl IS NOT NULL AND NOT t.attisdropped
				UNION ALL
				SELECT 'pg_proc'::regclass, p.oid, 0, p.proacl, 'f', p.proowner, NOT p.prosecdef
				FROM pg_proc p JOIN system_schemas s ON s.oid = p.pronamespace
			), public_metadata AS (
				-- PostgreSQL 15 and 16 install information_schema after recording pg_init_privs.
				-- Its public views and three SQL reference tables start with PUBLIC SELECT.
				SELECT oid FROM pg_class WHERE relnamespace = 'information_schema'::regnamespace AND oid < 16384
					AND ((relkind = 'v' AND NOT starts_with(relname, '_') AND relname <> 'transforms')
						OR (relkind = 'r' AND relname IN ('sql_features', 'sql_implementation_info', 'sql_sizing')))
			), catalog_privilege_drift AS (
				SELECT 1 FROM system_acls o
				LEFT JOIN pg_init_privs i USING (classoid, objoid, objsubid)
				CROSS JOIN LATERAL aclexplode(coalesce(o.acl, acldefault(o.acltype, o.owner_oid))) a, publisher r
				-- initdb assigns OIDs below FirstNormalObjectId (16384). pg_init_privs records only
				-- non-default initial ACLs. An object installed later needs its own extension check.
				WHERE (o.objoid >= 16384 OR o.acl IS DISTINCT FROM i.initprivs)
					AND NOT (a.grantee = 0 AND a.privilege_type = 'SELECT' AND NOT a.is_grantable
						AND o.classoid = 'pg_class'::regclass AND o.objsubid = 0 AND o.objoid IN (SELECT oid FROM public_metadata))
					AND (a.grantee = r.oid OR (a.grantee = 0 AND (
						(o.objoid >= 16384 AND NOT (o.invoker AND EXISTS (
							SELECT FROM pg_depend d WHERE d.classid = o.classoid AND d.objid = o.objoid AND d.deptype = 'e')))
						OR NOT EXISTS (
							SELECT FROM aclexplode(coalesce(i.initprivs, acldefault(o.acltype, o.owner_oid))) baseline
							WHERE baseline.grantee = 0 AND baseline.privilege_type = a.privilege_type
								AND (baseline.is_grantable OR NOT a.is_grantable))
					)))
			), reachable AS (
				SELECT n.oid, n.nspname FROM pg_namespace n, publisher r
				WHERE n.nspname NOT IN ('pg_catalog', 'information_schema') AND NOT starts_with(n.nspname, 'pg_')
					AND has_schema_privilege(r.oid, n.oid, 'USAGE')
			), relations AS (
				SELECT c.* FROM pg_class c JOIN reachable n ON n.oid = c.relnamespace
				WHERE c.relkind IN ('r', 'p', 'v', 'm', 'f', 'S')
			), managed_relations AS (
				SELECT * FROM relations WHERE relnamespace = (SELECT oid FROM reachable WHERE nspname = 'public')
					AND relowner = (SELECT oid FROM bindings WHERE purpose = 'migrate')
			), ledger AS (
				SELECT oid FROM managed_relations WHERE relname = 'mqtt_published_entities' AND relkind = 'r'
			), ledger_sequence AS (
				SELECT s.oid FROM ledger l
				JOIN pg_attribute id ON id.attrelid = l.oid AND id.attname = 'id' AND NOT id.attisdropped AND id.attidentity IN ('a', 'd')
				JOIN pg_depend d ON d.refclassid = 'pg_class'::regclass AND d.refobjid = l.oid AND d.refobjsubid = id.attnum
					AND d.classid = 'pg_class'::regclass AND d.objsubid = 0 AND d.deptype = 'i'
				JOIN managed_relations s ON s.oid = d.objid AND s.relkind = 'S' AND s.relname = 'mqtt_published_entities_id_seq'
			), signatures(name, arguments, owner, definer) AS (
				VALUES ('mqtt_state_due_counts', ARRAY['date'::regtype, 'date'::regtype]::oid[], 'migrate', false),
					('victual_local_to_instant', ARRAY['timestamp'::regtype, 'text'::regtype, 'boolean'::regtype]::oid[], 'migrate', false),
					('mqtt_cleanup_orphaned_flag', ARRAY['integer'::regtype]::oid[], 'catalog_owner', true)
			), expected(kind, object_id, column_name, privilege) AS (
				SELECT 'database', (SELECT oid FROM pg_database WHERE datname = current_database()), '', 'CONNECT'
				UNION ALL
				SELECT 'schema', (SELECT oid FROM reachable WHERE nspname = 'public'), '', 'USAGE'
				UNION ALL
				SELECT 'relation', (SELECT oid FROM managed_relations WHERE relkind = 'v' AND relname = v.name), '', 'SELECT'
				FROM (VALUES ('mqtt_state_products'), ('mqtt_state_shopping_list'), ('mqtt_state_earliest'),
					('mqtt_state_stock_dates'), ('mqtt_state_orphaned_flags')) AS v(name)
				UNION ALL
				SELECT 'relation', (SELECT oid FROM ledger), g.column_name, g.privilege
				FROM (VALUES ('', 'SELECT'), ('', 'DELETE'), ('object_id', 'INSERT'), ('payload_hash', 'INSERT'),
					('payload_hash', 'UPDATE')) AS g(column_name, privilege)
				UNION ALL
				SELECT 'relation', (SELECT oid FROM ledger_sequence), '', 'USAGE'
				UNION ALL
				SELECT 'routine', (SELECT p.oid FROM pg_proc p
					WHERE p.pronamespace = (SELECT oid FROM reachable WHERE nspname = 'public')
						AND p.prokind = 'f' AND p.proname = s.name AND ARRAY(SELECT unnest(p.proargtypes)) = s.arguments
						AND p.proowner = (SELECT oid FROM bindings WHERE purpose = s.owner) AND p.prosecdef = s.definer
						AND (NOT s.definer OR (p.prorettype = 'void'::regtype AND NOT p.proretset AND p.pronargdefaults = 0
							AND p.proconfig = ARRAY['search_path=pg_catalog, pg_temp']))), '', 'EXECUTE'
				FROM signatures s
			), object_acls(kind, object_id, column_name, acl) AS (
				SELECT 'database', oid, '', coalesce(datacl, acldefault('d', datdba)) FROM pg_database WHERE datname = current_database()
				UNION ALL
				SELECT 'schema', oid, '', nspacl FROM pg_namespace WHERE nspname = 'public'
				UNION ALL
				SELECT 'relation', oid, '', relacl FROM relations
				UNION ALL
				SELECT 'relation', t.attrelid, t.attname::text, t.attacl
				FROM pg_attribute t JOIN relations c ON c.oid = t.attrelid WHERE t.attacl IS NOT NULL AND NOT t.attisdropped
			), actual(kind, object_id, column_name, privilege, direct_only) AS (
				SELECT o.kind, o.object_id, o.column_name, a.privilege_type, a.grantee = r.oid AND NOT a.is_grantable
				FROM object_acls o CROSS JOIN LATERAL aclexplode(o.acl) a, publisher r WHERE a.grantee IN (r.oid, 0)
				UNION ALL
				SELECT 'routine', p.oid, '', a.privilege_type, a.grantee = r.oid AND NOT a.is_grantable
				FROM pg_proc p JOIN reachable n ON n.oid = p.pronamespace
				CROSS JOIN LATERAL aclexplode(coalesce(p.proacl, acldefault('f', p.proowner))) a, publisher r
				WHERE a.grantee IN (r.oid, 0)
					-- Only extension invokers may keep their default PUBLIC execution grant.
					AND (a.grantee <> 0 OR p.prosecdef OR NOT EXISTS (
						SELECT FROM pg_depend d WHERE d.classid = 'pg_proc'::regclass AND d.objid = p.oid AND d.deptype = 'e'))
			)
			SELECT 1 FROM publisher r
			WHERE r.rolcanlogin AND NOT (r.rolsuper OR r.rolinherit OR r.rolcreatedb OR r.rolcreaterole OR r.rolreplication OR r.rolbypassrls)
				AND NOT EXISTS (SELECT FROM catalog_privilege_drift)
				AND NOT EXISTS (SELECT FROM pg_auth_members m WHERE m.member = r.oid)
				AND NOT EXISTS (SELECT FROM pg_shdepend d WHERE d.refclassid = 'pg_authid'::regclass AND d.refobjid = r.oid AND d.deptype = 'o')
				AND NOT EXISTS (SELECT FROM pg_namespace n WHERE has_schema_privilege(r.oid, n.oid, 'CREATE, USAGE WITH GRANT OPTION'))
				AND NOT EXISTS (SELECT FROM reachable WHERE nspname = 'victual_auth')
				AND NOT EXISTS (SELECT FROM pg_parameter_acl p, aclexplode(p.paracl) a WHERE a.grantee IN (r.oid, 0))
				AND NOT EXISTS (
					SELECT FROM pg_default_acl d, aclexplode(d.defaclacl) a
					WHERE d.defaclobjtype IN ('r', 'S', 'f', 'n')
						AND (a.grantee = r.oid OR (a.grantee = 0 AND d.defaclrole IN (
							SELECT oid FROM bindings WHERE purpose NOT IN ('app', 'mqtt_publisher'))))
				)
				AND NOT EXISTS (
					SELECT FROM expected e FULL JOIN actual a USING (kind, object_id, column_name, privilege)
					WHERE a.object_id IS NULL OR e.object_id IS NULL OR NOT a.direct_only
				)
			SQL);
		$check->execute([json_encode($roles->All(), JSON_THROW_ON_ERROR)]);
		if ($check->fetchColumn() === false)
		{
			throw new RuntimeException('The MQTT publisher login does not have the required database privileges.');
		}
	}
}
