#!/usr/bin/env bash
# Keycloak for the ADR-0055 acceptance spike, on top of ../../keycloak-config/run.sh's download,
# PostgreSQL cluster and generated credentials. Run `../../keycloak-config/run.sh up` first.
#   ./run.sh override   restart the single instance on :8180 with override.json in its discovery documents
#   ./run.sh ha-up      two production-mode replicas on :8183 and :8184, one database, JDBC_PING
#   ./run.sh ha-down    stop the replicas and drop their database
set -euo pipefail
cd "$(dirname "$0")"
CFG=$PWD/../../keycloak-config; W=$(cd "$CFG/.work" && pwd); HA=$W/ha
DIST=$W/keycloak-$(node -p 'require("../../../deploy/keycloak/realm.json").keycloakVersion')
# shellcheck source=/dev/null
. "$W/secrets.env"
export KC_DB=postgres KC_DB_USERNAME=keycloak KC_DB_PASSWORD=$PG_PASS \
  KC_BOOTSTRAP_ADMIN_USERNAME=admin KC_BOOTSTRAP_ADMIN_PASSWORD=$ADMIN_PASS
sql() { PGPASSWORD=$PG_PASS psql -h 127.0.0.1 -p 55432 -U keycloak -d postgres -qc "$1"; }
ready() { for _ in $(seq 1 90); do curl -fsS "http://127.0.0.1:$1/realms/master" >/dev/null 2>&1 && return 0; sleep 1; done; echo "port $1 not ready" >&2; return 1; }
replica() { # name, http port, cluster port
  KC_DB_URL=jdbc:postgresql://127.0.0.1:55432/keycloak_ha nohup "$HA/$1/bin/kc.sh" start --optimized \
    --http-enabled=true --http-host=127.0.0.1 --http-port="$2" --hostname=http://localhost:8180 \
    --cache-embedded-network-bind-address=127.0.0.1 --cache-embedded-network-bind-port="$3" \
    > "$HA/$1.log" 2>&1 &
  ready "$2"
}
case "${1:-}" in
  override)
    "$CFG/run.sh" stop
    KC_DB_URL=jdbc:postgresql://127.0.0.1:55432/keycloak nohup "$DIST/bin/kc.sh" start-dev --http-host 127.0.0.1 \
      --http-port 8180 --hostname http://localhost:8180 \
      --spi-well-known--openid-configuration--openid-configuration-override="$PWD/override.json" \
      --spi-well-known--oauth-authorization-server--openid-configuration-override="$PWD/override.json" \
      > "$W/kc.log" 2>&1 &
    ready 8180 ;;
  ha-up)
    mkdir -p "$HA"
    if [ ! -d "$HA/a" ]; then
      cp -r "$DIST" "$HA/a"
      "$HA/a/bin/kc.sh" build --db=postgres --cache=ispn --cache-stack=jdbc-ping > "$HA/build.log" 2>&1
      cp -r "$HA/a" "$HA/b"
    fi
    sql 'CREATE DATABASE keycloak_ha'
    replica a 8183 7810; replica b 8184 7820
    grep -ho 'Finished rebalance with members .*' "$HA/a.log" | tail -1 ;;
  ha-down)
    # Matches only the two copies of Keycloak this script made.
    pkill -f "$HA/[ab]/bin/../lib/quarkus-run.jar" || true
    while pgrep -f "$HA/[ab]/bin/../lib/quarkus-run.jar" >/dev/null; do sleep 1; done
    sql 'DROP DATABASE IF EXISTS keycloak_ha' ;;
  *) echo "usage: $0 override|ha-up|ha-down" >&2; exit 2 ;;
esac
