#!/usr/bin/env bash
# Runs the household asset spike against a throwaway local PostgreSQL cluster.
# PG_BIN points at the server binaries (default /usr/lib/postgresql/16/bin).
set -euo pipefail
here=$(cd "$(dirname "$0")" && pwd)
PG_BIN=${PG_BIN:-/usr/lib/postgresql/16/bin}
work=$(mktemp -d)
trap '"$PG_BIN/pg_ctl" -D "$work/data" -m immediate stop >/dev/null 2>&1 || true; rm -rf "$work"' EXIT
"$PG_BIN/initdb" -D "$work/data" -U spike --auth=trust >/dev/null
"$PG_BIN/pg_ctl" -D "$work/data" -o "-k $work -c listen_addresses=''" -l "$work/log" start >/dev/null
export PGHOST=$work PGUSER=spike PGDATABASE=postgres
psql -X -tA -c "SELECT version()"
psql -X -q -v ON_ERROR_STOP=1 -f "$here/schema.sql"
psql -X -q -v ON_ERROR_STOP=1 -f "$here/probes.sql" 2>&1 | sed -n 's/^.*WARNING:  //p'
bash "$here/concurrent.sh"
