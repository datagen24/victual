-- ADR-0060 acceptance prerequisite 2: throwaway owner roles in ADR-0063's shape, provisioned
-- by the superuser after deploy/postgres/roles.sql. Spike only: nothing in the tree runs this.
--
--   psql -v ON_ERROR_STOP=1 -v prefix=spike_ -v db=<database> -f owner-roles.sql
--
-- ADR-0063 decision 6 names seven owner suffixes. The spike provisions all seven, so the
-- pgTAP draft can check every one, plus two control roles that ADR-0063 does not have:
--
--   <prefix>control_owner  an owner role without the global default-privilege revoke, the
--                          negative control for the drop-and-recreate case
--   <prefix>intruder       a role that is granted nothing, the "role without the grant"
--
-- Every owner role is NOLOGIN NOINHERIT, has no special attribute and is a member of no
-- role (ADR-0063 decision 6). victual_migrate gets SET membership in each, and no INHERIT:
-- on PostgreSQL 16 that is spelled out; on 15 a plain grant to the NOINHERIT victual_migrate
-- has the same effect (ADR-0063 decision 7).

\set ON_ERROR_STOP on
\if :{?prefix}
\else
  \set prefix spike_
\endif
SET search_path = pg_catalog;

SELECT format('CREATE ROLE %I NOLOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOREPLICATION NOBYPASSRLS', :'prefix' || s)
FROM unnest(ARRAY['auth_owner', 'access_owner', 'stock_owner', 'household_owner', 'catalog_owner',
                  'labels_owner', 'events_owner', 'control_owner', 'intruder']) AS s
WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = :'prefix' || s)
\gexec

SELECT format('ALTER ROLE %I NOLOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOREPLICATION NOBYPASSRLS', :'prefix' || s)
FROM unnest(ARRAY['auth_owner', 'access_owner', 'stock_owner', 'household_owner', 'catalog_owner',
                  'labels_owner', 'events_owner', 'control_owner', 'intruder']) AS s
\gexec

-- Membership, so victual_migrate can SET ROLE to an owner. Never to the intruder.
SELECT current_setting('server_version_num')::int >= 160000 AS pg16 \gset
\if :pg16
SELECT format('GRANT %I TO victual_migrate WITH INHERIT FALSE, SET TRUE', :'prefix' || s)
FROM unnest(ARRAY['auth_owner', 'access_owner', 'stock_owner', 'household_owner', 'catalog_owner',
                  'labels_owner', 'events_owner', 'control_owner']) AS s
\gexec
\else
SELECT format('GRANT %I TO victual_migrate', :'prefix' || s)
FROM unnest(ARRAY['auth_owner', 'access_owner', 'stock_owner', 'household_owner', 'catalog_owner',
                  'labels_owner', 'events_owner', 'control_owner']) AS s
\gexec
\endif

-- ADR-0060 decision 6, fourth row of its table: a global (not IN SCHEMA) default that
-- removes PUBLIC EXECUTE from functions each creating role makes, victual_migrate included.
-- The control owner is deliberately left out.
SELECT format('ALTER DEFAULT PRIVILEGES FOR ROLE %I REVOKE EXECUTE ON FUNCTIONS FROM PUBLIC', r)
FROM unnest(ARRAY['victual_migrate'] || ARRAY(SELECT :'prefix' || s FROM unnest(ARRAY['auth_owner', 'access_owner',
            'stock_owner', 'household_owner', 'catalog_owner', 'labels_owner', 'events_owner']) AS s)) AS r
\gexec

RESET search_path;
