#!/usr/bin/env bash
#
# Runs a command the way run-tests.sh runs a test: as the application's login, with the migrating
# role's and the superuser's connection settings beside it (see suite-roles.sh).
#
#   PGHOST, PGPORT, PGUSER, PGPASSWORD   the server, as a superuser
#
#   .devtools/pgsql/with-suite-roles.sh <database> <command> [arguments]
#
# The database is dropped and made first, empty.

set -euo pipefail

. "$(dirname "${BASH_SOURCE[0]}")/suite-roles.sh"

suite_roles_use
suite_roles_provision
fresh_database "$1"
shift
exec "$@"
