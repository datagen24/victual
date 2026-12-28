#!/usr/bin/env bash
#
# Creates the database roles bin/victual-migrate requires, where they are missing.
#
#   PGHOST, PGPORT, PGUSER, PGPASSWORD   a role that may create roles
#   PSQL                                 how to run psql, e.g. "podman exec -i <container> psql -U victual"
#   VICTUAL_DB_ROLE_PREFIX               the same prefix the application is given (default victual_)
#
# For disposable test servers, where everything connects as a superuser. It sets no password and
# never changes a role that is there. A deployment runs deploy/postgres/roles.sql instead, which
# also grants what a migrating role without superuser needs.

set -euo pipefail

prefix="${VICTUAL_DB_ROLE_PREFIX:-victual_}"

# Unquoted: a command with arguments.
${PSQL:-psql} -X -q -v ON_ERROR_STOP=1 -v prefix="$prefix" -d "${PGDATABASE:-postgres}" <<'SQL'
SELECT format('CREATE ROLE %I %s NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOREPLICATION NOBYPASSRLS',
              :'prefix' || purpose, CASE WHEN purpose IN ('migrate', 'app') THEN 'LOGIN' ELSE 'NOLOGIN' END)
FROM unnest(ARRAY['migrate', 'app', 'auth_owner', 'access_owner', 'stock_owner', 'household_owner',
                  'catalog_owner', 'labels_owner', 'events_owner']) AS purpose
WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = :'prefix' || purpose)
\gexec
SQL
