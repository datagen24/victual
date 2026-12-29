-- Keycloak's own database and role (ADR-0055 decision 2), for the chart in deploy/helm/keycloak/.
--
--   read -rs KEYCLOAK_PASSWORD; export KEYCLOAK_PASSWORD
--   psql -v ON_ERROR_STOP=1 -f deploy/postgres/keycloak.sql "postgresql://<superuser>@<host>/postgres"
--
-- The password comes from psql's environment and never from an argument, for the reason
-- roles.sql gives. Needs psql 15 or later and a superuser, because it switches off statement logging
-- before it sends the password. Safe to run again: it then only sets the password.
\set ON_ERROR_STOP on
\unset keycloak_password
\getenv keycloak_password KEYCLOAK_PASSWORD
\if :{?keycloak_password}
\else
  DO $$ BEGIN RAISE EXCEPTION 'keycloak.sql: put the password in psql''s environment as KEYCLOAK_PASSWORD'; END $$;
\endif
SELECT :'keycloak_password' = '' AS blank \gset
\if :blank
  DO $$ BEGIN RAISE EXCEPTION 'keycloak.sql: KEYCLOAK_PASSWORD is empty'; END $$;
\endif

-- Keeps the password out of the server's logs and statistics; roles.sql explains each one.
SET log_statement = 'none';
SET log_min_duration_statement = -1;
SET log_min_duration_sample = -1;
SET log_transaction_sample_rate = 0;
SET log_min_error_statement = 'panic';
SET track_activities = off;
SET pg_stat_statements.track_utility = off;
SET pgaudit.log = 'none';

SELECT 'CREATE ROLE keycloak' WHERE NOT EXISTS (SELECT FROM pg_roles WHERE rolname = 'keycloak') \gexec
ALTER ROLE keycloak LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS PASSWORD :'keycloak_password';
SELECT 'CREATE DATABASE keycloak OWNER keycloak' WHERE NOT EXISTS (SELECT FROM pg_database WHERE datname = 'keycloak') \gexec
-- No other role on the server may connect to it.
REVOKE ALL ON DATABASE keycloak FROM PUBLIC;
