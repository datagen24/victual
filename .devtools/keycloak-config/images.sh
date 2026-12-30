#!/usr/bin/env bash
# Run the harness against the images of a release instead of the source (plan 47 gate A).
#   ./images.sh up       migrate a throwaway database and serve Victual on localhost:8080
#   ./images.sh sidecar  run the sidecar's image; the SIDECAR_COMMAND of sidecar.mjs
#   ./images.sh down     remove the containers and the database
# Needs Docker with the images victual-app, victual-web, victual-migrate and victual-mcp loaded
# (`$(nix build .#image-app --no-link --print-out-paths) | docker load`), and run.sh up. The
# containers share the host's network, because everything here is addressed as localhost, and
# otherwise run as in the chart: the image's own user, a read-only root and /tmp.
set -euo pipefail
cd "$(dirname "$0")"
W=$PWD/.work/images
VERSION=${VICTUAL_IMAGE_TAG:-$(sed -n 's/.*"Version": *"\([^"]*\)".*/\1/p' ../../version.json)}
DB_PORT=55433
NAMES=(victual-harness-web victual-harness-app victual-harness-db)
SEALED=(--network host --read-only --tmpfs "/tmp:rw,mode=1777" --cap-drop ALL --security-opt no-new-privileges)

case "${1:-}" in
  up)
    # shellcheck source=/dev/null
    . ./env.sh
    docker rm -f "${NAMES[@]}" >/dev/null 2>&1 || true
    mkdir -p "$W/assertion"
    # The scripts write the token Victual presents to Keycloak here, and the image's user reads it
    touch "$W/assertion/token"; chmod 755 "$W" "$W/assertion"; chmod 644 "$W/assertion/token"
    export POSTGRES_PASSWORD MIGRATE_PASSWORD APP_PASSWORD VICTUAL_DB_PASSWORD VICTUAL_BOOTSTRAP_ADMIN_PASSWORD
    POSTGRES_PASSWORD=$(openssl rand -hex 16); MIGRATE_PASSWORD=$(openssl rand -hex 16)
    APP_PASSWORD=$(openssl rand -hex 16); VICTUAL_BOOTSTRAP_ADMIN_PASSWORD=$(openssl rand -hex 16)
    docker run -d --name victual-harness-db -e POSTGRES_PASSWORD -e POSTGRES_USER=victual -p "127.0.0.1:$DB_PORT:5432" postgres:16 >/dev/null
    for _ in $(seq 1 60); do docker exec victual-harness-db pg_isready -qh 127.0.0.1 -U victual && break; sleep 1; done
    docker exec -i -e MIGRATE_PASSWORD -e APP_PASSWORD victual-harness-db \
      psql -q -v ON_ERROR_STOP=1 -U victual -d victual -v db=victual < ../../deploy/postgres/roles.sql >/dev/null
    settings=(-e VICTUAL_MODE=production -e VICTUAL_DB_DRIVER=pgsql -e VICTUAL_DB_HOST=127.0.0.1 -e "VICTUAL_DB_PORT=$DB_PORT"
      -e VICTUAL_DB_NAME=victual -e VICTUAL_FILE_STORAGE=database -e VICTUAL_BASE_URL=http://localhost:8080)
    VICTUAL_DB_PASSWORD=$MIGRATE_PASSWORD docker run --rm "${SEALED[@]}" "${settings[@]}" -e VICTUAL_DB_USER=victual_migrate \
      -e VICTUAL_DB_PASSWORD -e VICTUAL_BOOTSTRAP_ADMIN_PASSWORD "victual-migrate:$VERSION" > "$W/migrate.log" 2>&1 || { tail -20 "$W/migrate.log"; exit 1; }
    export VICTUAL_OAUTH_CLIENT_SECRET=$VICTUAL_CLIENT_SECRET VICTUAL_OAUTH_REGISTRATION_KEY
    VICTUAL_OAUTH_REGISTRATION_KEY=$(openssl rand -hex 32)
    VICTUAL_DB_PASSWORD=$APP_PASSWORD docker run -d --name victual-harness-app "${SEALED[@]}" "${settings[@]}" -e VICTUAL_DB_USER=victual_app \
      -e VICTUAL_DB_PASSWORD -e VICTUAL_OAUTH_CLIENT_SECRET -e VICTUAL_OAUTH_REGISTRATION_KEY \
      -e VICTUAL_OAUTH_ISSUER=http://localhost:8180/realms/victual -e "VICTUAL_OAUTH_API_AUDIENCE=$VICTUAL_API_AUDIENCE" \
      -e VICTUAL_OAUTH_ASSERTION_FILE=/assertion/token -v "$W/assertion:/assertion:ro" "victual-app:$VERSION" >/dev/null
    web=()
    if [ ! -e /proc/net/if_inet6 ]; then
      conf=$(docker image inspect -f '{{index .Config.Entrypoint 6}}' "victual-web:$VERSION")
      docker create --name victual-harness-web "victual-web:$VERSION" >/dev/null
      docker cp -L "victual-harness-web:$conf" "$W/nginx.orig" && docker rm victual-harness-web >/dev/null
      grep -v 'listen \[::\]' "$W/nginx.orig" > "$W/nginx.conf"; chmod 644 "$W/nginx.conf"
      web=(-v "$W/nginx.conf:$conf:ro")
      echo "this kernel has no IPv6: nginx runs with its configuration less the line that listens on it"
    fi
    docker run -d --name victual-harness-web "${SEALED[@]}" "${web[@]}" "victual-web:$VERSION" >/dev/null
    for _ in $(seq 1 60); do curl -fsS -o /dev/null http://localhost:8080/login 2>/dev/null && break; sleep 1; done
    curl -fsS -o /dev/null http://localhost:8080/login
    umask 077
    printf 'export %s\n' "PGHOST=127.0.0.1 PGPORT=$DB_PORT PGDATABASE=victual PGUSER=victual PGPASSWORD=$POSTGRES_PASSWORD" \
      "VICTUAL_OAUTH_ASSERTION_FILE=$W/assertion/token" "SIDECAR_COMMAND=$PWD/images.sh\\ sidecar" > "$W/env.sh"
    docker inspect -f '{{.Config.Image}} {{.Image}}' victual-harness-app victual-harness-web
    docker image inspect -f "victual-mcp:$VERSION {{.Id}}" "victual-mcp:$VERSION"
    echo "ready on http://localhost:8080; next: . .work/images/env.sh" ;;
  sidecar)
    d=$(dirname "$OAUTH_ASSERTION_FILE"); chmod 755 "$d"
    exec docker run --rm --name victual-harness-mcp "${SEALED[@]}" -v "$d:$d:ro" -e VICTUAL_BASE_URL -e MCP_PORT -e LOG_LEVEL \
      -e MCP_ENABLED_TOOLS -e OAUTH_ISSUER -e OAUTH_MCP_AUDIENCE -e OAUTH_API_AUDIENCE -e OAUTH_ASSERTION_FILE "victual-mcp:$VERSION" ;;
  down)
    docker rm -fv "${NAMES[@]}" victual-harness-mcp 2>/dev/null || true
    rm -rf "$W" ;;
  *) echo "usage: $0 up|sidecar|down" >&2; exit 2 ;;
esac
