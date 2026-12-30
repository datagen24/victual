#!/usr/bin/env bash
# Start/stop Keycloak for the compatibility spike (ADR-0055 decision 2, prerequisites 3 and 4).
# PostgreSQL 16 and Keycloak on one podman network, each memory-capped because the podman VM is
# shared (4 CPU / 8 GiB). Binds 127.0.0.1:8180 only. Throwaway credentials only.
#   ./run.sh up [preview]   start; "preview" adds the delegation preview features
#   ./run.sh down           remove the containers and the network
#   ./run.sh restart        restart the Keycloak server container (same PostgreSQL database)
#   ./run.sh stats          memory use of both containers
#   ./run.sh readonly       start a second instance on a read-only root filesystem (port 8181)
#   ./run.sh logs [server|pg] [podman logs flags]
#   ./run.sh ha-up          two production-mode replicas (ha-a :8183, ha-b :8184) on one database,
#                           clustered by Infinispan with JDBC_PING; frontend hostname :8180 (ha.mjs proxy)
#   ./run.sh ha-kill a|b    SIGKILL one replica;  ./run.sh ha-start a|b  start it again
#   ./run.sh ha-down        remove both replicas and drop their database (keeps the PostgreSQL container)
#   ./run.sh nix-up         the Nix-built image (nix/image.nix, or $KEYCLOAK_IMAGE, loaded by hand) as the server on :8180:
#                           read-only root, its own uid 65532, tmpfs for /tmp and the data directory
#   ./run.sh nix-down       remove that server and drop its database
# CONTAINER_ENGINE=docker uses Docker in place of podman.
set -euo pipefail
cd "$(dirname "$0")"
NAME=victual-spike-keycloak
ENGINE=${CONTAINER_ENGINE:-podman} # or docker
# Podman mounts tmpfs over a read-only root's /run and /tmp unless told not to. Docker does not.
NO_TMPFS=(); [ "$ENGINE" = podman ] && NO_TMPFS=(--read-only-tmpfs=false)
# The name the probe's stand-in identity provider has from a container. Podman always resolves it.
HOST=(); [ "$ENGINE" = podman ] || HOST=(--add-host host.containers.internal:host-gateway)
TAG=${KEYCLOAK_TAG:-26.8.1}
IMAGE=quay.io/keycloak/keycloak:$TAG
PORT=8180
# Spike-only secrets, generated on first use into .secrets.env (gitignored; lib.mjs reads it).
# This instance holds no real data and listens on 127.0.0.1 only.
[ -f .secrets.env ] || printf 'PG_PASS=%s\nADMIN_PASS=%s\n' "$(openssl rand -hex 16)" "$(openssl rand -hex 16)" > .secrets.env
# shellcheck source=/dev/null
. ./.secrets.env
KC_ENV=(-e KC_DB=postgres -e KC_DB_URL=jdbc:postgresql://$NAME-pg:5432/keycloak
        -e KC_DB_USERNAME=keycloak -e "KC_DB_PASSWORD=$PG_PASS"
        -e KC_BOOTSTRAP_ADMIN_USERNAME=admin -e "KC_BOOTSTRAP_ADMIN_PASSWORD=$ADMIN_PASS"
        -e KC_HTTP_ENABLED=true -e KC_HEALTH_ENABLED=true)

ensure_pg() { # start the spike's single PostgreSQL container if it is not already running
  "$ENGINE" network inspect "$NAME" >/dev/null 2>&1 || "$ENGINE" network create "$NAME" >/dev/null
  if ! "$ENGINE" container inspect "$NAME-pg" >/dev/null 2>&1; then
    "$ENGINE" run -d --network "$NAME" --name "$NAME-pg" --memory 384m \
      -e POSTGRES_DB=keycloak -e POSTGRES_USER=keycloak -e "POSTGRES_PASSWORD=$PG_PASS" \
      docker.io/library/postgres:16-alpine >/dev/null
  fi
  "$ENGINE" start "$NAME-pg" >/dev/null
  for _ in $(seq 1 30); do
    "$ENGINE" exec "$NAME-pg" pg_isready -h 127.0.0.1 -U keycloak >/dev/null 2>&1 && return 0; sleep 1
  done
  return 1
}
ha_run() { # $1 = a|b; production mode from the optimized image, same database and hostname for both
  local port; [ "$1" = a ] && port=8183 || port=8184
  "$ENGINE" rm -f "$NAME-ha-$1" >/dev/null 2>&1 || true
  "$ENGINE" run -d --network "$NAME" --name "$NAME-ha-$1" --hostname "$NAME-ha-$1" --memory 1200m \
    -p 127.0.0.1:$port:8080 \
    -e KC_DB=postgres -e KC_DB_URL=jdbc:postgresql://$NAME-pg:5432/keycloak_ha \
    -e KC_DB_USERNAME=keycloak -e "KC_DB_PASSWORD=$PG_PASS" \
    -e KC_BOOTSTRAP_ADMIN_USERNAME=admin -e "KC_BOOTSTRAP_ADMIN_PASSWORD=$ADMIN_PASS" \
    -e KC_HTTP_ENABLED=true -e KC_HEALTH_ENABLED=true -e KC_HOSTNAME=http://localhost:$PORT \
    -e KC_CACHE=ispn -e KC_CACHE_STACK=jdbc-ping -e KC_LOG_LEVEL=info,org.infinispan.CLUSTER:info \
    localhost/$NAME-ha:$TAG start --optimized >/dev/null
}
wait_ready() { # $1 = port, $2 = container
  for _ in $(seq 1 120); do
    curl -fsS "http://127.0.0.1:$1/realms/master/.well-known/openid-configuration" >/dev/null 2>&1 \
      && { echo "ready ($TAG, :$1)"; return 0; }
    sleep 2
  done
  "$ENGINE" logs --tail 40 "$2"; return 1
}

case "${1:-up}" in
  up)
    "$0" down >/dev/null 2>&1 || true
    FEATURES=()
    if [ "${2:-}" = preview ]; then
      FEATURES=(--features=token-exchange-delegation,parameterized-scopes,admin-fine-grained-authz:v2)
    fi
    "$ENGINE" network create "$NAME" >/dev/null
    "$ENGINE" run -d --network "$NAME" --name "$NAME-pg" --memory 384m \
      -e POSTGRES_DB=keycloak -e POSTGRES_USER=keycloak -e "POSTGRES_PASSWORD=$PG_PASS" \
      docker.io/library/postgres:16-alpine >/dev/null
    for _ in $(seq 1 30); do
      "$ENGINE" exec "$NAME-pg" pg_isready -h 127.0.0.1 -U keycloak >/dev/null 2>&1 && break; sleep 1
    done
    "$ENGINE" run -d --network "$NAME" --name "$NAME-server" ${HOST[@]+"${HOST[@]}"} --memory 1200m -p 127.0.0.1:$PORT:8080 \
      "${KC_ENV[@]}" -e KC_HOSTNAME=http://localhost:$PORT \
      "$IMAGE" start-dev ${FEATURES[@]+"${FEATURES[@]}"} >/dev/null
    wait_ready $PORT "$NAME-server" ;;
  readonly)
    # Build step baked into a throwaway image, then run with a read-only root filesystem.
    "$ENGINE" rm -f "$NAME-ro-build" "$NAME-ro" >/dev/null 2>&1 || true
    "$ENGINE" run --name "$NAME-ro-build" --memory 1200m "$IMAGE" build --db=postgres --health-enabled=true >/dev/null 2>&1
    "$ENGINE" commit "$NAME-ro-build" localhost/$NAME-ro:$TAG >/dev/null
    "$ENGINE" rm -f "$NAME-ro-build" >/dev/null
    "$ENGINE" exec "$NAME-pg" psql -U keycloak -c 'CREATE DATABASE keycloak_ro' >/dev/null 2>&1 || true
    "$ENGINE" run -d --network "$NAME" --name "$NAME-ro" --memory 1200m --read-only \
      --tmpfs /tmp --tmpfs /opt/keycloak/data:rw,mode=1777 -p 127.0.0.1:8181:8080 \
      -e KC_DB=postgres -e KC_DB_URL=jdbc:postgresql://$NAME-pg:5432/keycloak_ro \
      -e KC_DB_USERNAME=keycloak -e "KC_DB_PASSWORD=$PG_PASS" \
      -e KC_BOOTSTRAP_ADMIN_USERNAME=admin -e "KC_BOOTSTRAP_ADMIN_PASSWORD=$ADMIN_PASS" \
      -e KC_HTTP_ENABLED=true -e KC_HEALTH_ENABLED=true -e KC_HOSTNAME=http://localhost:8181 \
      localhost/$NAME-ro:$TAG start --optimized >/dev/null
    wait_ready 8181 "$NAME-ro" ;;
  restart)
    "$ENGINE" restart "$NAME-server" >/dev/null
    wait_ready $PORT "$NAME-server" ;;
  ha-up)
    ensure_pg
    "$ENGINE" rm -f "$NAME-ha-a" "$NAME-ha-b" "$NAME-ha-build" >/dev/null 2>&1 || true
    "$ENGINE" run --name "$NAME-ha-build" --memory 1200m "$IMAGE" build --db=postgres --health-enabled=true --cache=ispn >/dev/null 2>&1
    "$ENGINE" commit "$NAME-ha-build" localhost/$NAME-ha:$TAG >/dev/null
    "$ENGINE" rm -f "$NAME-ha-build" >/dev/null
    "$ENGINE" exec "$NAME-pg" psql -U keycloak -c 'DROP DATABASE IF EXISTS keycloak_ha' >/dev/null
    "$ENGINE" exec "$NAME-pg" psql -U keycloak -c 'CREATE DATABASE keycloak_ha' >/dev/null
    ha_run a; wait_ready 8183 "$NAME-ha-a"   # a first, so it creates the schema alone
    ha_run b; wait_ready 8184 "$NAME-ha-b" ;;
  nix-up)
    ensure_pg
    "$ENGINE" rm -f "$NAME-server" >/dev/null 2>&1 || true
    "$ENGINE" exec "$NAME-pg" psql -U keycloak -c 'DROP DATABASE IF EXISTS keycloak_nix' >/dev/null
    "$ENGINE" exec "$NAME-pg" psql -U keycloak -c 'CREATE DATABASE keycloak_nix' >/dev/null
    "$ENGINE" run -d --network "$NAME" --name "$NAME-server" ${HOST[@]+"${HOST[@]}"} --memory 1200m --read-only ${NO_TMPFS[@]+"${NO_TMPFS[@]}"} \
      --tmpfs /tmp:rw,mode=1777 --tmpfs /var/lib/keycloak/data:rw,mode=1777 -p 127.0.0.1:$PORT:8080 \
      -e KC_DB_URL=jdbc:postgresql://$NAME-pg:5432/keycloak_nix \
      -e KC_DB_USERNAME=keycloak -e "KC_DB_PASSWORD=$PG_PASS" \
      -e KC_BOOTSTRAP_ADMIN_USERNAME=admin -e "KC_BOOTSTRAP_ADMIN_PASSWORD=$ADMIN_PASS" \
      -e KC_HTTP_ENABLED=true -e KC_HOSTNAME=http://localhost:$PORT \
      "${KEYCLOAK_IMAGE:-localhost/$NAME-nix:$TAG}" >/dev/null
    wait_ready $PORT "$NAME-server" ;;
  nix-down)
    "$ENGINE" rm -f "$NAME-server" >/dev/null 2>&1 || true
    "$ENGINE" exec "$NAME-pg" psql -U keycloak -c 'DROP DATABASE IF EXISTS keycloak_nix' >/dev/null 2>&1 || true ;;
  ha-kill) "$ENGINE" kill -s KILL "$NAME-ha-$2" >/dev/null ;;
  ha-start)
    ha_run "$2"; [ "$2" = a ] && wait_ready 8183 "$NAME-ha-a" || wait_ready 8184 "$NAME-ha-b" ;;
  ha-down)
    "$ENGINE" rm -f "$NAME-ha-a" "$NAME-ha-b" "$NAME-ha-build" >/dev/null 2>&1 || true
    "$ENGINE" rmi -f localhost/$NAME-ha:$TAG >/dev/null 2>&1 || true
    "$ENGINE" exec "$NAME-pg" psql -U keycloak -c 'DROP DATABASE IF EXISTS keycloak_ha' >/dev/null 2>&1 || true ;;
  down)
    "$ENGINE" rm -f "$NAME-ha-a" "$NAME-ha-b" "$NAME-ha-build" >/dev/null 2>&1 || true
    "$ENGINE" rmi -f localhost/$NAME-ha:$TAG >/dev/null 2>&1 || true
    "$ENGINE" rm -f "$NAME-ro" "$NAME-ro-build" "$NAME-server" "$NAME-pg" >/dev/null 2>&1 || true
    "$ENGINE" rmi -f localhost/$NAME-ro:$TAG >/dev/null 2>&1 || true
    "$ENGINE" network rm "$NAME" >/dev/null 2>&1 || true ;;
  stats)
    "$ENGINE" stats --no-stream --format '{{.Name}} {{.MemUsage}} {{.CPUPerc}}' "$NAME-server" "$NAME-pg" ;;
  logs) "$ENGINE" logs "${@:3}" "$NAME-${2:-server}" ;;
esac
