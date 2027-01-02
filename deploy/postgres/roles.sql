-- The ten database roles a Victual deployment needs, and what each may do.
--
--   read -rs MIGRATE_PASSWORD; read -rs APP_PASSWORD     # or $(op read …): never typed inline
--   export MIGRATE_PASSWORD APP_PASSWORD
--   psql -v ON_ERROR_STOP=1 -v db=victual \
--        -f deploy/postgres/roles.sql "postgresql://<superuser>@<host>/victual"
--
-- Role names belong to the whole server. On one that something else uses too, choose another
-- prefix with `-v role_prefix=<prefix>` (the default is victual_), or another name for any one role
-- with `-v role_<purpose>=<name>`, e.g. `-v role_app=grocery_web`. Give the deployment the same
-- values as DB_ROLE_PREFIX and DB_ROLE_<PURPOSE>.
--
-- Run this before upgrading a deployment that has nine roles, including when MQTT is disabled.
-- The release runner checks the publisher login before migration. To set or rotate its password,
-- export MQTT_PUBLISHER_PASSWORD. Without it a new login has no password, and an existing login
-- keeps its password.
--
-- The required passwords come from psql's environment, MIGRATE_PASSWORD and APP_PASSWORD, and
-- from nowhere else. A `-v migrate_password=…` argument is discarded, and without the
-- environment variable the run is refused. A process's arguments are visible to every user
-- of the machine (`ps`), and on a Kubernetes node to anything that can list its processes;
-- its environment is readable only by the same user and root. Reading the environment
-- needs psql 15 or later (`\getenv`); the server's version does not matter.
--
-- Run it once, against the database Victual will use, as a superuser. A lesser role is
-- refused: the script switches off statement logging before it sends the passwords, and
-- those settings are superuser-only. (Without that, a lesser role would also need
-- CREATEROLE, ownership of the database, and membership in the migrating role, for ALTER
-- SCHEMA ... OWNER TO and ALTER DEFAULT PRIVILEGES FOR ROLE.)
-- It is safe to run again: roles are created only when missing, their restricted attributes
-- and the supplied passwords are reset. The script refuses an overprivileged publisher.
-- Every grant is repeatable. Run it after the first migration as well as before.
-- `GRANT ... ON ALL TABLES` covers what exists, and the default
-- privileges below cover what the migrating role creates from then on.
--
-- ADR-0010 property 3 asks that a workload holding a database connection hold its own
-- role, with the privileges its work requires. ADR-0071 adds the publisher login:
--
--   migrate           Owns the schema and everything in it. Held by the `migrate`
--                     initContainer alone (bin/victual-migrate, bin/victual-db-import).
--                     This is the only login in the deployment that can run DDL.
--   app               Reads and writes rows. Held by the php-fpm container alone. It
--                     cannot create, alter or drop anything, and it cannot TRUNCATE.
--
--   mqtt_publisher    Connects to the database and uses schema public. The release supplies
--                     its named object grants. The login owns no objects and belongs to no roles.
--
-- nginx holds no database credential.
--
-- The other seven are owner roles: auth_owner, access_owner, stock_owner, household_owner,
-- catalog_owner, labels_owner and events_owner (ADR-0063 decision 6). Nobody can log in as one.
-- Each will own the database functions of one area that run with their owner's privileges, so
-- that a flaw in one of them reaches that area's tables and no others. The migrating role may act
-- as each of them, to create their functions. The application's role may not.
--
-- What this deliberately does not do: it does not grant the app role anything on tables
-- it does not need to write (a tighter split — `migrations` read-only, say — would have to
-- be re-applied after every migration, since the default privileges below are the only
-- thing that reaches a table created later). If a deployment wants that, it belongs in a
-- follow-up that names the tables.

-- A refusal is a failed statement, so psql exits non-zero. `\quit` cannot do that: it
-- takes no exit status and leaves with 0, which a calling script reads as success.
-- ON_ERROR_STOP is set here as well as on the command line, so a caller that forgets it
-- still stops at the first refusal or error.
\set ON_ERROR_STOP on
\set ECHO none
SET search_path = pg_catalog, pg_temp;
\if :{?db}
\else
  DO $$ BEGIN RAISE EXCEPTION 'roles.sql: set -v db=<database name>'; END $$;
\endif
-- psql sets VERSION_NUM to its own version. \getenv is psql 15's; an older client would
-- stop at it with "invalid command", which names the symptom rather than the cause.
SELECT :VERSION_NUM >= 150000 AS psql_has_getenv \gset
\if :psql_has_getenv
\else
  DO $$ BEGIN RAISE EXCEPTION 'roles.sql needs psql 15 or later, to read the passwords from the environment'; END $$;
\endif
-- Unset first: \getenv leaves a variable alone when the environment lacks it, so a value
-- given with -v would otherwise survive and the argument form would keep working.
\unset migrate_password
\unset app_password
\unset mqtt_publisher_password
\getenv migrate_password MIGRATE_PASSWORD
\getenv app_password APP_PASSWORD
\getenv mqtt_publisher_password MQTT_PUBLISHER_PASSWORD
\if :{?migrate_password}
\else
  DO $$ BEGIN RAISE EXCEPTION 'roles.sql: put the migrating role''s password in psql''s environment as MIGRATE_PASSWORD, not -v'; END $$;
\endif
\if :{?app_password}
\else
  DO $$ BEGIN RAISE EXCEPTION 'roles.sql: put the application role''s password in psql''s environment as APP_PASSWORD, not -v'; END $$;
\endif

-- Role names. psql has no string operators, so the server joins the prefix to each purpose.
\if :{?role_prefix}
\else
  \set role_prefix victual_
\endif
\if :{?role_migrate}
\else
  SELECT :'role_prefix' || 'migrate' AS role_migrate \gset
\endif
\if :{?role_app}
\else
  SELECT :'role_prefix' || 'app' AS role_app \gset
\endif
\if :{?role_mqtt_publisher}
\else
  SELECT :'role_prefix' || 'mqtt_publisher' AS role_mqtt_publisher \gset
\endif
\if :{?role_auth_owner}
\else
  SELECT :'role_prefix' || 'auth_owner' AS role_auth_owner \gset
\endif
\if :{?role_access_owner}
\else
  SELECT :'role_prefix' || 'access_owner' AS role_access_owner \gset
\endif
\if :{?role_stock_owner}
\else
  SELECT :'role_prefix' || 'stock_owner' AS role_stock_owner \gset
\endif
\if :{?role_household_owner}
\else
  SELECT :'role_prefix' || 'household_owner' AS role_household_owner \gset
\endif
\if :{?role_catalog_owner}
\else
  SELECT :'role_prefix' || 'catalog_owner' AS role_catalog_owner \gset
\endif
\if :{?role_labels_owner}
\else
  SELECT :'role_prefix' || 'labels_owner' AS role_labels_owner \gset
\endif
\if :{?role_events_owner}
\else
  SELECT :'role_prefix' || 'events_owner' AS role_events_owner \gset
\endif

-- Validate the same names as the release runner before changing any shared role. PostgreSQL
-- silently truncates identifiers longer than 63 bytes. That could give a password to the
-- wrong login, as could using the same name for two purposes.
WITH wanted(name) AS (
  VALUES (:'role_migrate'), (:'role_app'), (:'role_mqtt_publisher'), (:'role_auth_owner'), (:'role_access_owner'),
         (:'role_stock_owner'), (:'role_household_owner'), (:'role_catalog_owner'), (:'role_labels_owner'), (:'role_events_owner')
)
SELECT count(DISTINCT name COLLATE "C") = count(*)
   AND bool_and(octet_length(name) <= 63 AND (name COLLATE "C") ~ '^[A-Za-z_][A-Za-z0-9_.@-]*$'
                AND NOT starts_with(lower(name COLLATE "C"), 'pg_') AND lower(name COLLATE "C") NOT IN ('public','none'))
   AS valid_role_names FROM wanted \gset
\if :valid_role_names
\else
  DO $$ BEGIN RAISE EXCEPTION 'roles.sql: all ten purposes, including mqtt_publisher, require distinct valid PostgreSQL role names'; END $$;
\endif

SELECT current_database()::text = :'db' AS connected_to_target \gset
\if :connected_to_target
\else
  DO $$ BEGIN RAISE EXCEPTION 'roles.sql: connect to the database named by -v db'; END $$;
\endif

-- The ALTER ROLE ... PASSWORD statements below reach the server as text, with the password
-- in a literal. Every server setting that would record a statement's text is switched off
-- for this session first, so the passwords do not land in the server log, in
-- pg_stat_statements or in pg_stat_activity:
--
--   log_statement, log_min_duration_statement   the statement log and slow-query log
--   log_min_duration_sample, log_transaction_sample_rate
--                                                sampled statement logging (PostgreSQL 13+),
--                                                which logs independently of the two above
--   log_min_error_statement                      the statement text attached to an error
--   track_activities                             pg_stat_activity.query, while it runs
--   pg_stat_statements.track_utility             pg_stat_statements keeps utility statements
--                                                with their literals
--   pgaudit.log                                  pgaudit's session log
--
-- All are superuser-settable, which this script already needs; a role without superuser
-- fails here, before any password is sent. The two extension settings are accepted as
-- placeholders when the extension is not loaded. Another library that logs statement text
-- on its own is not covered; check shared_preload_libraries before running this on a
-- server you do not know.
SET log_statement = 'none';
SET log_min_duration_statement = -1;
SET log_min_duration_sample = -1;
SET log_transaction_sample_rate = 0;
SET log_min_error_statement = 'panic';
SET track_activities = off;
SET pg_stat_statements.track_utility = off;
SET pgaudit.log = 'none';

-- PostgreSQL chooses whether to log a transaction when it starts. Disable sampling
-- before opening the transaction that will contain the password statements.
BEGIN;

-- Roles. CREATE ROLE has no IF NOT EXISTS, and psql variables are not interpolated inside
-- a DO block's dollar quotes, so the existence test is a query whose result \gexec runs.
-- NOSUPERUSER, NOCREATEDB, NOCREATEROLE, NOINHERIT and NOREPLICATION are spelled out
-- rather than relied on: they are the defaults, and a script whose whole point is what a
-- role cannot do should say so where a reader looks.
-- Names resolve from the system catalogs only, so a schema an earlier role left on the
-- search path cannot shadow format() or pg_roles while this runs as a role that can create roles.

SELECT format('CREATE ROLE %I LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOREPLICATION NOBYPASSRLS', r)
FROM (VALUES (:'role_migrate'), (:'role_app'), (:'role_mqtt_publisher')) AS wanted(r)
WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = wanted.r)
\gexec

SELECT format('CREATE ROLE %I NOLOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOREPLICATION NOBYPASSRLS', r)
FROM (VALUES (:'role_auth_owner'), (:'role_access_owner'), (:'role_stock_owner'), (:'role_household_owner'), (:'role_catalog_owner'), (:'role_labels_owner'), (:'role_events_owner')) AS wanted(r)
WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = wanted.r)
\gexec

-- Every run, not only when the role is created: a role that already existed with SUPERUSER,
-- CREATEDB, CREATEROLE, REPLICATION or BYPASSRLS would otherwise keep it while this script
-- claimed "repeatable".
ALTER ROLE :"role_migrate" NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOREPLICATION NOBYPASSRLS;
ALTER ROLE :"role_app" NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOREPLICATION NOBYPASSRLS;
SELECT format('ALTER ROLE %I NOLOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOREPLICATION NOBYPASSRLS', r)
FROM (VALUES (:'role_auth_owner'), (:'role_access_owner'), (:'role_stock_owner'), (:'role_household_owner'), (:'role_catalog_owner'), (:'role_labels_owner'), (:'role_events_owner')) AS owners(r)
\gexec
ALTER ROLE :"role_migrate" PASSWORD :'migrate_password';
ALTER ROLE :"role_app" PASSWORD :'app_password';

-- JIT compilation off for the database logins. PostgreSQL compiles a plan whose estimated cost is above
-- jit_above_cost, and it overestimates the larger views: uihelper_user_permissions is estimated at
-- 1,073,065 for 231 rows, so each read of it spent hundreds of milliseconds compiling and 8 ms running.
-- It is a setting of the role because the server applies it when a connection logs in, through a
-- pooler too. The application may not SET it for its session (ADR-0059 decision 8). To try JIT again,
-- `SET jit = on` in a session of your own; a later run of this script puts it back to off here.
ALTER ROLE :"role_migrate" SET jit = off;
ALTER ROLE :"role_app" SET jit = off;
ALTER ROLE :"role_mqtt_publisher" SET jit = off;

-- The migrating role acts as an owner role (SET ROLE) to create that role's functions, and
-- inherits nothing from it. PostgreSQL 16 states the two separately. On 15 a plain grant to a
-- NOINHERIT role means the same.
SELECT format('GRANT %I TO %I', r, :'role_migrate')
       || CASE WHEN current_setting('server_version_num')::int >= 160000 THEN ' WITH INHERIT FALSE, SET TRUE' ELSE '' END
FROM (VALUES (:'role_auth_owner'), (:'role_access_owner'), (:'role_stock_owner'), (:'role_household_owner'), (:'role_catalog_owner'), (:'role_labels_owner'), (:'role_events_owner')) AS owners(r)
\gexec

-- Only the three deployment logins receive CONNECT. The public schema stops being world-creatable on
-- PostgreSQL 15; on 14 and earlier it still is, and this line is what makes the app
-- role's inability to CREATE a fact about this script rather than about the server's
-- version. CREATE on the database lets the migrating role make the schemas a release adds.
REVOKE ALL ON DATABASE :"db" FROM PUBLIC;
GRANT CONNECT ON DATABASE :"db" TO :"role_migrate", :"role_app", :"role_mqtt_publisher";
GRANT CREATE ON DATABASE :"db" TO :"role_migrate";

-- The migrating role owns the schema. Ownership is what lets it CREATE in it and run
-- DDL against objects it made (victual-db-import also TRUNCATEs and disables triggers,
-- which are owner operations), and it is what makes ALTER DEFAULT PRIVILEGES below apply:
-- default privileges attach to the role that creates an object.
ALTER SCHEMA public OWNER TO :"role_migrate";
REVOKE ALL ON SCHEMA public FROM PUBLIC;
GRANT USAGE ON SCHEMA public TO :"role_app";

-- Before migration 322, PUBLIC could execute existing application functions. Keep
-- the publisher out of that schema until the operator reruns this script after the
-- managed schema pass has replaced those grants. Never change unrelated routines.
SELECT to_regclass('public.migrations') IS NOT NULL AND to_regclass('public.schema_objects') IS NULL
  AND EXISTS (
    SELECT 1 FROM pg_proc p WHERE p.pronamespace = 'public'::regnamespace
      AND has_function_privilege('public', p.oid, 'EXECUTE')
      AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid = 'pg_proc'::regclass AND d.objid = p.oid AND d.deptype = 'e'))
  AS legacy_schema \gset
\if :legacy_schema
  REVOKE USAGE ON SCHEMA public FROM :"role_mqtt_publisher";
  \echo Run roles.sql again after upgrading to grant the MQTT publisher schema access.
\else
  GRANT USAGE ON SCHEMA public TO :"role_mqtt_publisher";
\endif

-- Rows, not structure. No TRUNCATE (only the importer truncates), no REFERENCES, no
-- TRIGGER — the last would let the role attach code that runs as somebody else.
GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO :"role_app";
GRANT USAGE, SELECT, UPDATE ON ALL SEQUENCES IN SCHEMA public TO :"role_app";

-- Except the migration runner's own records, which the grant above has just opened again. The
-- application reads them to decide whether it may serve, and must not be able to change them.
SELECT format('REVOKE INSERT, UPDATE, DELETE ON %s FROM %I', oid::regclass, :'role_app')
FROM pg_class
WHERE relnamespace = 'public'::regnamespace
  AND relname IN ('schema_objects', 'schema_image', 'schema_release', 'schema_drift', 'schema_pins', 'schema_post_commit_steps')
\gexec

-- The same two grants for everything the migrating role creates from now on. Without these a
-- migration that adds a table leaves the app role unable to read it, and the failure is a
-- 500 on whichever page first touches the table.
ALTER DEFAULT PRIVILEGES FOR ROLE :"role_migrate" IN SCHEMA public
  GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO :"role_app";
ALTER DEFAULT PRIVILEGES FOR ROLE :"role_migrate" IN SCHEMA public
  GRANT USAGE, SELECT, UPDATE ON SEQUENCES TO :"role_app";

-- PostgreSQL lets PUBLIC execute every new function. Not here (ADR-0060 decision 6). These have no
-- IN SCHEMA, because a default for one schema cannot take away what the server-wide one gives.
SELECT format('ALTER DEFAULT PRIVILEGES FOR ROLE %I REVOKE EXECUTE ON FUNCTIONS FROM PUBLIC', r)
FROM (VALUES (:'role_migrate'), (:'role_auth_owner'), (:'role_access_owner'), (:'role_stock_owner'), (:'role_household_owner'), (:'role_catalog_owner'), (:'role_labels_owner'), (:'role_events_owner')) AS creators(r)
\gexec

-- The application may execute what the migrating role creates. Those functions run with the
-- caller's own privileges, and the views that call them fail for a reader who may not. A function
-- that runs with its owner's privileges belongs to an owner role, whose functions are granted one
-- by one.
ALTER DEFAULT PRIVILEGES FOR ROLE :"role_migrate"
  GRANT EXECUTE ON FUNCTIONS TO :"role_app";

-- The release grants access to the publication views, their two functions, the
-- orphan cleanup function and the publisher's ledger (ADR-0071). They may not exist yet.
-- Refuse extra access before setting the password or committing. Membership and
-- ownership are checked separately, so check both the publisher and PUBLIC in the ACLs.
WITH publisher AS (
  SELECT * FROM pg_roles WHERE rolname = :'role_mqtt_publisher'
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
  SELECT n.oid FROM pg_namespace n, publisher r
  WHERE n.nspname NOT IN ('pg_catalog', 'information_schema') AND NOT starts_with(n.nspname, 'pg_')
    AND has_schema_privilege(r.oid, n.oid, 'USAGE')
), relations AS (
  SELECT c.oid, c.relacl, c.relkind, c.relnamespace, c.relowner, c.relname
  FROM pg_class c JOIN reachable s ON s.oid = c.relnamespace
  WHERE c.relkind IN ('r', 'p', 'v', 'm', 'f', 'S')
), ledger AS (
  SELECT c.oid, c.relowner, c.relnamespace FROM relations c
  WHERE c.relname = 'mqtt_published_entities' AND c.relkind = 'r'
    AND c.relnamespace = 'public'::regnamespace AND c.relowner = to_regrole(quote_ident(:'role_migrate'))
), ledger_sequence AS (
  SELECT s.oid FROM ledger l
  JOIN pg_attribute id ON id.attrelid = l.oid AND id.attname = 'id' AND NOT id.attisdropped AND id.attidentity IN ('a', 'd')
  JOIN pg_depend d ON d.refclassid = 'pg_class'::regclass AND d.refobjid = l.oid AND d.refobjsubid = id.attnum
    AND d.classid = 'pg_class'::regclass AND d.objsubid = 0 AND d.deptype = 'i'
  JOIN relations s ON s.oid = d.objid AND s.relkind = 'S' AND s.relname = 'mqtt_published_entities_id_seq'
    AND s.relnamespace = l.relnamespace AND s.relowner = l.relowner
), publication_functions AS (
  SELECT p.oid FROM pg_proc p
  WHERE p.prokind = 'f' AND (
    (NOT p.prosecdef AND p.proowner = to_regrole(quote_ident(:'role_migrate'))
      AND p.oid IN (to_regprocedure('public.mqtt_state_due_counts(date,date)'),
                    to_regprocedure('public.victual_local_to_instant(timestamp,text,boolean)')))
    OR (p.oid = to_regprocedure('public.mqtt_cleanup_orphaned_flag(integer)')
      AND p.prosecdef AND p.proowner = to_regrole(quote_ident(:'role_catalog_owner'))
      AND p.prorettype = 'void'::regtype AND NOT p.proretset AND p.pronargdefaults = 0
      AND p.proconfig = ARRAY['search_path=pg_catalog, pg_temp']))
), problems(reason) AS (
  SELECT 'login attributes' FROM publisher
  WHERE NOT rolcanlogin OR rolsuper OR rolinherit OR rolcreatedb OR rolcreaterole OR rolreplication OR rolbypassrls
  UNION ALL
  SELECT 'role membership' FROM publisher r WHERE EXISTS (SELECT 1 FROM pg_auth_members m WHERE m.member = r.oid)
  UNION ALL
  SELECT 'object ownership' FROM publisher r WHERE EXISTS (
    SELECT 1 FROM pg_shdepend d WHERE d.refclassid = 'pg_authid'::regclass AND d.refobjid = r.oid AND d.deptype = 'o')
  UNION ALL
  SELECT 'database or schema creation rights' FROM publisher r
  WHERE has_database_privilege(r.oid, current_database(), 'CREATE,TEMPORARY')
     OR EXISTS (SELECT 1 FROM pg_namespace n WHERE has_schema_privilege(r.oid, n.oid, 'CREATE'))
  UNION ALL
  SELECT 'server parameter privileges' FROM publisher r WHERE EXISTS (
    SELECT 1 FROM pg_parameter_acl p, aclexplode(p.paracl) a WHERE a.grantee IN (r.oid, 0))
  UNION ALL
  SELECT 'an unexpected system catalog privilege' WHERE EXISTS (SELECT FROM catalog_privilege_drift)
  UNION ALL
  SELECT 'a default privilege' FROM publisher r WHERE EXISTS (
    SELECT 1 FROM pg_default_acl d JOIN pg_roles creator ON creator.oid = d.defaclrole,
         aclexplode(d.defaclacl) a
    WHERE d.defaclobjtype IN ('r', 'S', 'f', 'n')
      AND (a.grantee = r.oid OR (a.grantee = 0 AND creator.rolname IN (
        :'role_migrate', :'role_auth_owner', :'role_access_owner', :'role_stock_owner', :'role_household_owner',
        :'role_catalog_owner', :'role_labels_owner', :'role_events_owner'))))
  UNION ALL
  SELECT 'a table, view or sequence privilege' FROM publisher r WHERE EXISTS (
    SELECT 1 FROM relations c, aclexplode(c.relacl) a WHERE a.grantee IN (r.oid, 0)
      AND NOT (a.grantee = r.oid AND NOT a.is_grantable AND (
        (a.privilege_type = 'SELECT' AND c.relkind = 'v' AND c.relnamespace = 'public'::regnamespace
          AND c.relowner = to_regrole(quote_ident(:'role_migrate'))
          AND c.relname IN ('mqtt_state_products', 'mqtt_state_shopping_list', 'mqtt_state_earliest',
                            'mqtt_state_stock_dates', 'mqtt_state_orphaned_flags'))
        OR (a.privilege_type IN ('SELECT', 'DELETE') AND c.oid IN (SELECT oid FROM ledger))
        OR (a.privilege_type = 'USAGE' AND c.oid IN (SELECT oid FROM ledger_sequence)))))
  UNION ALL
  SELECT 'a column privilege' FROM publisher r WHERE EXISTS (
    SELECT 1 FROM pg_attribute t JOIN relations c ON c.oid = t.attrelid, aclexplode(t.attacl) a
    WHERE a.grantee IN (r.oid, 0)
      AND NOT (a.grantee = r.oid AND NOT a.is_grantable AND c.oid IN (SELECT oid FROM ledger)
        AND NOT t.attisdropped AND ((a.privilege_type = 'INSERT' AND t.attname IN ('object_id', 'payload_hash'))
          OR (a.privilege_type = 'UPDATE' AND t.attname = 'payload_hash'))))
  UNION ALL
  SELECT 'an executable routine' FROM publisher r WHERE EXISTS (
    SELECT 1 FROM pg_proc p JOIN reachable s ON s.oid = p.pronamespace,
         aclexplode(coalesce(p.proacl, acldefault('f', p.proowner))) a
    WHERE a.grantee IN (r.oid, 0)
      -- Extensions can retain their default PUBLIC access to invoker functions.
      -- A grant to the publisher itself still has to match one of its named functions.
      AND (a.grantee <> 0 OR p.prosecdef OR NOT EXISTS (
        SELECT 1 FROM pg_depend d WHERE d.classid = 'pg_proc'::regclass AND d.objid = p.oid AND d.deptype = 'e'))
      AND NOT (a.grantee = r.oid AND a.privilege_type = 'EXECUTE' AND NOT a.is_grantable
        AND p.oid IN (SELECT oid FROM publication_functions)))
)
SELECT count(*) > 0 AS publisher_refused, coalesce(string_agg(reason, ', '), '') AS publisher_problems FROM problems \gset
\if :publisher_refused
  \echo mqtt_publisher has forbidden access: :publisher_problems
  DO $$ BEGIN RAISE EXCEPTION 'roles.sql: remove forbidden mqtt_publisher access before provisioning'; END $$;
\endif
\if :{?mqtt_publisher_password}
  ALTER ROLE :"role_mqtt_publisher" PASSWORD :'mqtt_publisher_password';
\endif
COMMIT;
