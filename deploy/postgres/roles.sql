-- The nine database roles a Victual deployment needs, and what each may do.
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
-- Upgrading a deployment to the release that added the seven owner roles: run this again before
-- the upgrade. bin/victual-migrate stops and names the missing role otherwise.
--
-- The two passwords come from psql's environment, MIGRATE_PASSWORD and APP_PASSWORD, and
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
-- and passwords are reset to what is written here and given, and every grant is repeatable. Run it *after* the first migration as
-- well as before — `GRANT ... ON ALL TABLES` covers what exists, and the default
-- privileges below cover what the migrating role creates from then on.
--
-- ADR-0010 property 3 asks that a workload holding a database connection hold its own
-- role, least privilege for the one job it does. There are two jobs:
--
--   migrate           Owns the schema and everything in it. Held by the `migrate`
--                     initContainer alone (bin/victual-migrate, bin/victual-db-import).
--                     This is the only login in the deployment that can run DDL.
--   app               Reads and writes rows. Held by the php-fpm container alone. It
--                     cannot create, alter or drop anything, and it cannot TRUNCATE.
--
-- The web tier holds no database credential at all.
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
\getenv migrate_password MIGRATE_PASSWORD
\getenv app_password APP_PASSWORD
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

-- Roles. CREATE ROLE has no IF NOT EXISTS, and psql variables are not interpolated inside
-- a DO block's dollar quotes, so the existence test is a query whose result \gexec runs.
-- NOSUPERUSER, NOCREATEDB, NOCREATEROLE, NOINHERIT and NOREPLICATION are spelled out
-- rather than relied on: they are the defaults, and a script whose whole point is what a
-- role cannot do should say so where a reader looks.
-- Names resolve from the system catalogs only, so a schema an earlier role left on the
-- search path cannot shadow format() or pg_roles while this runs as a role that can create roles.
SET search_path = pg_catalog;

SELECT format('CREATE ROLE %I LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOREPLICATION', r)
FROM (VALUES (:'role_migrate'), (:'role_app')) AS wanted(r)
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

-- JIT compilation off for both logins. PostgreSQL compiles a plan whose estimated cost is above
-- jit_above_cost, and it overestimates the larger views: uihelper_user_permissions is estimated at
-- 1,073,065 for 231 rows, so each read of it spent hundreds of milliseconds compiling and 8 ms running.
-- It is a setting of the role because the server applies it when a connection logs in, through a
-- pooler too. The application may not SET it for its session (ADR-0059 decision 8). To try JIT again,
-- `SET jit = on` in a session of your own; a later run of this script puts it back to off here.
ALTER ROLE :"role_migrate" SET jit = off;
ALTER ROLE :"role_app" SET jit = off;

-- The migrating role acts as an owner role (SET ROLE) to create that role's functions, and
-- inherits nothing from it. PostgreSQL 16 states the two separately. On 15 a plain grant to a
-- NOINHERIT role means the same.
SELECT format('GRANT %I TO %I', r, :'role_migrate')
       || CASE WHEN current_setting('server_version_num')::int >= 160000 THEN ' WITH INHERIT FALSE, SET TRUE' ELSE '' END
FROM (VALUES (:'role_auth_owner'), (:'role_access_owner'), (:'role_stock_owner'), (:'role_household_owner'), (:'role_catalog_owner'), (:'role_labels_owner'), (:'role_events_owner')) AS owners(r)
\gexec

RESET search_path;

-- Nobody but the two logins connects. The public schema stops being world-creatable on
-- PostgreSQL 15; on 14 and earlier it still is, and this line is what makes the app
-- role's inability to CREATE a fact about this script rather than about the server's
-- version. CREATE on the database lets the migrating role make the schemas a release adds.
REVOKE ALL ON DATABASE :"db" FROM PUBLIC;
GRANT CONNECT ON DATABASE :"db" TO :"role_migrate", :"role_app";
GRANT CREATE ON DATABASE :"db" TO :"role_migrate";

-- The migrating role owns the schema. Ownership is what lets it CREATE in it and run
-- DDL against objects it made (victual-db-import also TRUNCATEs and disables triggers,
-- which are owner operations), and it is what makes ALTER DEFAULT PRIVILEGES below apply:
-- default privileges attach to the role that creates an object.
ALTER SCHEMA public OWNER TO :"role_migrate";
REVOKE ALL ON SCHEMA public FROM PUBLIC;
GRANT USAGE ON SCHEMA public TO :"role_app";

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
