-- Stand-in for the migration runner's role binding (ADR-0063 decision 7). Run as the migrating
-- role before any migration, in one transaction:
--
--   psql -v ON_ERROR_STOP=1 -v pfx=victual_ [-v DB_ROLE_…=…] [-v rebind=1] -f bind.sql
--
-- It resolves the nine names (names.sql), then stops, changing nothing, when:
--   - a name is not a valid identifier (lower-case letters, digits and _, not starting with a
--     digit, at most 63 bytes), or two purposes resolve to the same role;
--   - the connected role is not the configured migrating role;
--   - a configured name differs from the name recorded in victual_auth.role_binding, unless
--     rebind=1 is given (the explicit runner flag);
--   - a bound role is missing, or has SUPERUSER, BYPASSRLS, CREATEROLE or INHERIT, or is an
--     owner role that can log in, or is a login role that cannot.
-- Otherwise it records the names. The configuration reaches the check through a custom
-- setting of this session only; it carries no authority, and nothing else reads it.
\set ON_ERROR_STOP on
SET client_min_messages = warning;
\ir names.sql
\if :{?rebind}
\else
  \set rebind 0
\endif

BEGIN;
SELECT set_config('spike.bind', json_build_object(
	'migrate', :'r_migrate', 'app', :'r_app', 'auth_owner', :'r_auth', 'access_owner', :'r_access',
	'stock_owner', :'r_stock', 'household_owner', :'r_household', 'catalog_owner', :'r_catalog',
	'labels_owner', :'r_labels', 'events_owner', :'r_events')::TEXT, true) IS NULL AS unused,
	set_config('spike.rebind', :'rebind', true) IS NULL AS unused2 \gset

CREATE SCHEMA IF NOT EXISTS victual_auth;
CREATE TABLE IF NOT EXISTS victual_auth.role_binding (purpose TEXT PRIMARY KEY, role_name NAME NOT NULL UNIQUE);

DO $$
DECLARE
	cfg    JSON := pg_catalog.current_setting('spike.bind')::JSON;
	rebind BOOLEAN := pg_catalog.current_setting('spike.rebind') = '1';
	b      RECORD;
	dup    RECORD;
BEGIN
	FOR b IN SELECT key AS purpose, value AS name FROM pg_catalog.json_each_text(cfg) LOOP
		IF b.name !~ '^[a-z_][a-z0-9_]*$' OR pg_catalog.octet_length(b.name) > 63 THEN
			RAISE EXCEPTION 'runner: the name % for % is not a valid identifier', pg_catalog.quote_literal(b.name), b.purpose;
		END IF;
	END LOOP;
	SELECT value AS name, pg_catalog.string_agg(key, ' and ' ORDER BY key) AS purposes INTO dup
	FROM pg_catalog.json_each_text(cfg) GROUP BY value HAVING pg_catalog.count(*) > 1 LIMIT 1;
	IF FOUND THEN
		RAISE EXCEPTION 'runner: % resolve to the same role %', dup.purposes, dup.name;
	END IF;
	IF session_user <> cfg->>'migrate' THEN
		RAISE EXCEPTION 'runner: connected as %, but the configured migrating role is %', session_user, cfg->>'migrate';
	END IF;

	FOR b IN SELECT c.key AS purpose, c.value AS name, rb.role_name AS bound
	         FROM pg_catalog.json_each_text(cfg) c LEFT JOIN victual_auth.role_binding rb ON rb.purpose = c.key LOOP
		IF b.bound IS NOT NULL AND b.bound <> b.name AND NOT rebind THEN
			RAISE EXCEPTION 'runner: % is configured as %, but the binding records %; rename or create the role, then run with the rebind flag',
				b.purpose, b.name, b.bound;
		END IF;
	END LOOP;

	FOR b IN SELECT c.key AS purpose, c.value AS name, r.* FROM pg_catalog.json_each_text(cfg) c
	         LEFT JOIN pg_catalog.pg_roles r ON r.rolname = c.value LOOP
		IF b.rolname IS NULL THEN
			RAISE EXCEPTION 'runner: role % for % is not provisioned', b.name, b.purpose;
		END IF;
		IF b.rolsuper OR b.rolbypassrls OR b.rolcreaterole OR b.rolinherit THEN
			RAISE EXCEPTION 'runner: role % for % has SUPERUSER, BYPASSRLS, CREATEROLE or INHERIT', b.rolname, b.purpose;
		END IF;
		IF b.purpose LIKE '%\_owner' AND b.rolcanlogin THEN
			RAISE EXCEPTION 'runner: owner role % for % can log in', b.rolname, b.purpose;
		END IF;
		IF b.purpose NOT LIKE '%\_owner' AND NOT b.rolcanlogin THEN
			RAISE EXCEPTION 'runner: login role % for % cannot log in', b.rolname, b.purpose;
		END IF;
	END LOOP;

	INSERT INTO victual_auth.role_binding (purpose, role_name)
	SELECT key, value FROM pg_catalog.json_each_text(cfg)
	ON CONFLICT (purpose) DO UPDATE SET role_name = EXCLUDED.role_name;
END $$;
COMMIT;
