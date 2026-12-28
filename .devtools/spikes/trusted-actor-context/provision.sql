-- Spike provisioning: what the operator's deploy/postgres/roles.sql would do for the trusted
-- actor context. Run once per database as a role that can create roles.
--
--   psql -v ON_ERROR_STOP=1 -v pfx=victual_ -v db=spike [-v DB_ROLE_STOCK_OWNER=…] -f provision.sql
--
-- Nine roles (ADR-0063 decision 7): two login roles and seven owner roles. Every name is the
-- configured prefix plus a fixed suffix, or the per-role name given for it (names.sql), so two
-- Victual installs can share one server. Nothing here sets a server-level parameter, loads a
-- library or creates an extension. The passwords are throwaway values for a local container.
\set ON_ERROR_STOP on
SET search_path = pg_catalog;
\ir names.sql

-- Two login roles and seven owner roles. Owner roles cannot log in and inherit nothing.
SELECT format('CREATE ROLE %I %s NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOREPLICATION NOBYPASSRLS', r, a)
FROM (VALUES (:'r_migrate', 'LOGIN'), (:'r_app', 'LOGIN'),
             (:'r_auth', 'NOLOGIN'), (:'r_access', 'NOLOGIN'), (:'r_stock', 'NOLOGIN'), (:'r_household', 'NOLOGIN'),
             (:'r_catalog', 'NOLOGIN'), (:'r_labels', 'NOLOGIN'), (:'r_events', 'NOLOGIN')) AS wanted(r, a)
WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = wanted.r)
\gexec
ALTER ROLE :"r_migrate" PASSWORD 'spike';
ALTER ROLE :"r_app" PASSWORD 'spike';

REVOKE ALL ON DATABASE :"db" FROM PUBLIC;
GRANT CONNECT ON DATABASE :"db" TO :"r_migrate", :"r_app";
-- Worst case for the shadowing probes: the application role may create temporary objects.
-- deploy/postgres/roles.sql grants CONNECT alone today, so production has no TEMP; the
-- mechanism must not depend on that.
GRANT TEMPORARY ON DATABASE :"db" TO :"r_app";
-- The migrating role creates the schemas the mechanism lives in.
GRANT CREATE ON DATABASE :"db" TO :"r_migrate";
ALTER SCHEMA public OWNER TO :"r_migrate";
REVOKE ALL ON SCHEMA public FROM PUBLIC;
GRANT USAGE ON SCHEMA public TO :"r_app";

-- The migrating role may become each owner role, so that it can hand a function it created to
-- that owner (ALTER FUNCTION ... OWNER TO). It is NOINHERIT, so membership confers SET ROLE
-- and nothing else. No application login role is a member of anything.
SELECT format('GRANT %I TO %I', o, :'r_migrate')
FROM unnest(ARRAY[:'r_auth', :'r_access', :'r_stock', :'r_household', :'r_catalog', :'r_labels', :'r_events']) AS o
\gexec

-- No function any of these roles creates is executable by PUBLIC, from creation on. The
-- global form (no IN SCHEMA) is the one that can remove the built-in PUBLIC default.
SELECT format('ALTER DEFAULT PRIVILEGES FOR ROLE %I REVOKE EXECUTE ON FUNCTIONS FROM PUBLIC', r)
FROM unnest(ARRAY[:'r_migrate', :'r_auth', :'r_access', :'r_stock', :'r_household', :'r_catalog', :'r_labels', :'r_events']) AS r
\gexec
