# Deploying Victual

The manifests for the workloads this repository ships, and what they need to run.

The boundary is [ADR-0010](../docs/adr/0010-workload-standard.md)'s: **the fork declares
what its workloads need; the operator decides where they run.** So there is a pod
manifest here with probes, limits and a security context, and there is nothing here
about ingress classes, storage classes, secret management or DNS. PostgreSQL is not
here either — it is infrastructure the fork consumes, not a workload the fork ships.

The two deployments of the chart are the exception that shows the line. [`kind/`](kind/)
is a test harness and [`talos/`](talos/) is one operator's cluster, kept as a worked
example. Each is a values file for the chart plus the in-cluster PostgreSQL the chart does
not ship, and everything cluster-specific lives there.

**The Kubernetes deployment is a Helm chart,** [`helm/victual/`](helm/victual/)
([ADR-0038](../docs/adr/0038-kubernetes-deployments-ship-as-a-helm-chart.md), **Proposed**).
`k3s/` is its rendering with [`ci/k3s-values.yaml`](helm/victual/ci/k3s-values.yaml),
committed so that `kubectl apply -k deploy/k3s` and the parity tests keep reading plain
files. Before a direct apply, use the publication check below. It renders once, checks
all referenced image manifests, and submits that same rendering only if every check
succeeds. It needs `kubectl` and the Docker CLI's `manifest inspect` command; it does not
need a running Docker daemon.

```sh
bash deploy/k3s/apply.sh
```

A release candidate can name image tags that have not been published yet. In that case
the check exits before applying any resource. Use a published release checkout, or wait
for the signed tag's publication workflow to finish. A raw `kubectl apply -k deploy/k3s`
bypasses this check and must only be used after verifying artifact availability.

**Do not edit `k3s/*.yaml` by hand:** edit the chart's templates and run
`python3 .devtools/ci/render_k3s.py`. The `lint` job fails when the two differ.
`k3s/kustomization.yaml` stays hand-written.

**Applied and serving since 2026-09-04.** The first application is what found
[#49](https://github.com/datagen24/victual/issues/49) — two ways this manifest meant
something different under `podman kube play` than it does under Kubernetes. Both are fixed
and commented where they bit. See [plan 20](../docs/plans/20-container-infrastructure.md),
"Verification", for what the run established and what is still outstanding.

## What is here

| File | What it is |
|---|---|
| [`podman/victual.yaml`](podman/victual.yaml) | The pod: a migrate initContainer, php-fpm, nginx |
| [`k3s/victual.yaml`](k3s/victual.yaml) | The same pod as a `Deployment`, with its `Service`, `ConfigMap` and its `Secret`s, one per credential (see ["One Secret per credential"](#one-secret-per-credential)). Applied to kind on 2026-09-19 (see ["What this deployment does not yet do"](#what-this-deployment-does-not-yet-do)). `.devtools/ci/test_deploy_pod_parity.py` keeps it the same pod as the one above |
| [`k3s/victual-mcp.yaml`](k3s/victual-mcp.yaml) | The read-only MCP sidecar ([docs/mcp-interface-spec.md](../docs/mcp-interface-spec.md)): its own `Deployment` (two replicas), `Service` and `ConfigMap`. It holds no database credential and no API key. With `settings.OAUTH_ISSUER` set, the chart adds a `ServiceAccount` whose token it authenticates to Keycloak with |
| [`helm/victual/`](helm/victual/) | The Helm chart the three `k3s/` manifests are rendered from, and the way to deploy your own instance: copy [`values.example.yaml`](helm/victual/values.example.yaml), fill in every `CHANGE-ME` and follow its header. The schema refuses a missing value or a placeholder by field name. Checked in CI, installed on kind and on the Talos cluster |
| [`k3s/kustomization.yaml`](k3s/kustomization.yaml) | The workloads above as one kustomize base — Victual, the MCP sidecar and the label workloads — for an operator's overlay to patch |
| [`kind/`](kind/) | A test harness, not a deployment: the chart with [`kind/values.yaml`](kind/values.yaml) (the working tree's `localhost/` images) plus a throwaway PostgreSQL, driven by `kind/up.sh`, which generates local-only passwords into a gitignored `kind/.secrets/` and creates the Secrets from them |
| [`talos/`](talos/) | One operator's deployment, kept as a worked example: the maintainer's Talos Raspberry Pi cluster, the published chart and images with [`talos/values.yaml`](talos/values.yaml) — a Traefik Ingress, Secrets from 1Password Connect, no label workers — and PostgreSQL on an NFS claim from the small overlay in [`talos/postgres/`](talos/postgres/kustomization.yaml). `talos/seed-1password.sh` seeds the vault once; `talos/up.sh` installs it. Installed through the chart by `up.sh` on 2026-10-10, with `VICTUAL_IMAGE_TAG` for unreleased builds |
| [`postgres/roles.sql`](postgres/roles.sql) | The ten database roles, and what each may do |
| [`keycloak/`](keycloak/README.md) | Keycloak's realm as code, for OAuth mode, and the reconciler that applies it through the admin REST API ([plan 43](../docs/plans/43-keycloak-realm-configuration.md)). The chart runs it as an opt-in hook Job, `keycloakSetup` |
| [`helm/keycloak/`](helm/keycloak/), [`postgres/keycloak.sql`](postgres/keycloak.sql) | Keycloak itself, for an operator who has none: a chart of its own beside Victual's, and its database and role ([ADR-0068](../docs/adr/0068-keycloak-is-a-supporting-service-beside-the-victual-chart.md)). [How to run it](keycloak/README.md#run-keycloak-in-the-cluster) |
| [`k3s/label-workers.yaml`](k3s/label-workers.yaml) | The label renderer and the label worker as `CronJob`s, in the kustomize base above. Neither holds a database credential |
| [`podman/label-workers.yaml`](podman/label-workers.yaml) | The same two workloads as `Job`s, for `podman kube play --replace` on a systemd timer |
| [`compose/label-workers.yml`](compose/label-workers.yml) | The same two workloads as profiled Compose services, for `docker compose run --rm` on a systemd timer |

The pod manifest is a Kubernetes object rather than a compose file on purpose.
`podman kube play` gives the two serving containers a shared network namespace exactly as
Kubernetes does, so `127.0.0.1:9000` means the same thing on a laptop and in the cluster,
and there is one manifest to keep true instead of two.

## The label workloads: one pair, three deployment methods

The renderer and the worker are the same two programs everywhere, and they are **three
files** because the three targets do not offer the same kinds:

| Method | File | Kind | What repeats the run |
|---|---|---|---|
| K3s / Kubernetes | [`k3s/label-workers.yaml`](k3s/label-workers.yaml) | `CronJob`, every minute | the cluster's scheduler |
| Podman Kube | [`podman/label-workers.yaml`](podman/label-workers.yaml) | `Job` | a systemd timer running `podman kube play --replace` |
| Docker Compose | [`compose/label-workers.yml`](compose/label-workers.yml) | a profiled service | a systemd timer running `docker compose run --rm` |

Each file's header carries the timer unit for its own method. Two properties are constant
across all three and are the reason the split is safe:

- The worker is **run to completion** on every target: its claim loop breaks on an empty
  queue and exits 0, never mid-attempt, so it exits exactly when it holds no lease.
- **Exactly one worker serves a printer at a time**, which is `concurrencyPolicy: Forbid`
  on Kubernetes and `Type=oneshot` on the other two.

Losing the second property is the ownership ambiguity
[ADR-0019](../docs/adr/0019-label-printers-are-master-data.md) decision item 3 removes, so
if you drive either timer from cron instead, wrap it in `flock`.

[`.devtools/ci/test_deploy_label_parity.py`](../.devtools/ci/test_deploy_label_parity.py)
is what keeps three files from becoming three workloads. It compares image, arguments, key
path, uid, read-only root, dropped capabilities, memory ceiling and tmpfs size across all
three, and allows exactly two differences: the API base, and `imagePullPolicy: Never`.

**Why podman does not receive the Kubernetes file unchanged.** Podman plays "Pods,
Deployments, DaemonSets, Jobs, and PersistentVolumeClaims" (`podman kube play --help`,
podman 6.0.2) — not CronJob — and it **skips** an unsupported kind in a multi-document
file instead of refusing it.

Measured 2026-09-20 on podman 6.0.2, macOS, against the CronJob version of the file when
it still lived in `podman/`: the Secret was created, both CronJobs were dropped, and the
command **exited 0**, leaving no renderer, no worker and a success code. The renderer had
been a CronJob since it was written, so that file had never worked; it survived because
nothing here had ever run the command.

**Why Compose does not use `restart: always`.** A binary that exits when its queue
drains, under a restart policy, is a tight restart loop with a
`POST /api/labels/register` every cycle — the same defect that made deploying the worker as
a `replicas: 1` Deployment wrong. Both Compose services therefore sit behind a `manual`
profile so `docker compose up` does not start them.

[ADR-0026](../docs/adr/0026-a-wake-signal-may-announce-label-work.md) decision 6 calls this
the "resident" topology and would give the binaries a `--wait` mode that makes the host
timer unnecessary; the maintainer intends to accept that record, but **no part of it is
implemented** and the binaries have no `--wait` today. The timer is the interim answer, and
it stays the floor under the record if it lands.

**Upgrading a deployment that applied the worker as a `Deployment`:** delete that object
first, with `kubectl delete deployment victual-label-worker`. `concurrencyPolicy: Forbid`
scopes to the CronJob's own invocations and cannot see a resident Deployment, so the two
would claim from one printer's queue together — the ownership ambiguity
[ADR-0019](../docs/adr/0019-label-printers-are-master-data.md) decision item 3 removes.
Nothing here has ever applied it, so no tree in this repository needs the step.

## Bootstrapping on a Mac with podman

```sh
# 1. Build and load the images. On macOS this needs a Linux builder — see nix/README.md.
nix run .#load

# 2. A throwaway PostgreSQL. Not a deployment artifact; a database to point at.
podman run -d --name victual-db \
  -e POSTGRES_USER=postgres -e POSTGRES_PASSWORD=admin -e POSTGRES_DB=victual \
  -p 5432:5432 postgres:16

# 2b. The database roles. The pod connects as two of them. The superuser above only bootstraps; nothing in
#     the pod ever holds it. See "Database roles" below. Wait over TCP first: the
#     image's init-time server listens on its socket only, so a socket check passes early.
until podman exec victual-db pg_isready -q -h 127.0.0.1 -U postgres -d victual; do sleep 1; done
#     The passwords go in psql's environment, never on a command line (roles.sql's header).
MIGRATE_PASSWORD=victual-migrate APP_PASSWORD=victual-app \
  podman exec -i -e MIGRATE_PASSWORD -e APP_PASSWORD victual-db \
  psql -q -v ON_ERROR_STOP=1 -U postgres -d victual -v db=victual \
  < deploy/postgres/roles.sql

# 3. The pod, with the ConfigMap and Secrets it references appended to the same stream.
{ cat deploy/podman/victual.yaml; cat <<'YAML'
---
apiVersion: v1
kind: ConfigMap
metadata:
  name: victual-config
data:
  VICTUAL_MODE: production
  VICTUAL_DB_DRIVER: pgsql
  VICTUAL_DB_HOST: host.containers.internal
  VICTUAL_DB_PORT: "5432"
  VICTUAL_DB_NAME: victual
  VICTUAL_FILE_STORAGE: database
  VICTUAL_BASE_URL: http://localhost:8080
---
apiVersion: v1
kind: Secret
metadata:
  name: victual-db-migrate
stringData:
  VICTUAL_DB_USER: victual_migrate
  VICTUAL_DB_PASSWORD: victual-migrate
---
apiVersion: v1
kind: Secret
metadata:
  name: victual-bootstrap-admin
stringData:
  VICTUAL_BOOTSTRAP_ADMIN_PASSWORD: victual-admin
---
apiVersion: v1
kind: Secret
metadata:
  name: victual-db-app
stringData:
  VICTUAL_DB_USER: victual_app
  VICTUAL_DB_PASSWORD: victual-app
YAML
} | podman kube play -

# 4. http://localhost:8080/ — log in as admin / victual-admin (the bootstrap password above).
```

**The passwords in this walkthrough are local-only.** `victual_migrate` owns the schema, and
the Secrets above write both passwords in the clear into objects a `podman kube play` leaves
on the machine. Use them against the throwaway PostgreSQL in step 2 and nothing else; for a
persistent or shared database pick your own and keep them out of anything committed.

**The first administrator's password comes from its own Secret.** A fresh database has
no `admin`/`admin` any more: the migrate container seeds the `admin` account with
`VICTUAL_BOOTSTRAP_ADMIN_PASSWORD`, read once, on the run that creates the database. It sits in
`victual-bootstrap-admin`, which only the migrate container names, because the migrate
container is the only one that seeds; the serving containers never need it. It is not a key
in `victual-db-migrate` because a database Secret holds the database credential and nothing
else (see ["One Secret per credential"](#one-secret-per-credential)).

The pod requires the Secret, so a pod cannot start before it exists and seed a password
nobody chose. Leave the value blank and the first migration generates a password instead, prints it once to
the migrate container's log, and the account has to change it at first login; until it
does, the API answers `403` to everything except the change itself. For a deployment that
is the better default, since nothing then has to hold the password afterwards:

```sh
kubectl logs deploy/victual -c migrate --all-pods=true | grep 'generated password'   # Kubernetes 1.30+
podman logs victual-migrate 2>&1 | grep 'generated password'          # podman kube play
```

Read it before anything replaces that pod. The line is in the log of the migrate container
that created the database and nowhere else; a later pod's migrate run finds the database
already there and prints nothing. If it is gone before anybody logged in, the way back is an
empty database and a first migration with the key set.

Either way the key does nothing after the first run: removing it, or changing it, does not
touch an account that already exists. [The Manual's first-login
section](../docs/manual/getting-started.md#the-first-login) has the rest.

**The ConfigMap and the three Secrets must be in the stream, and each Secret must be a
Kubernetes `Secret`.** The default Podman manifest leaves MQTT disabled.

To enable MQTT, follow [the publisher setup](../docs/manual/operator/home-assistant-mqtt.md#configure-the-publisher-database-login).
In step 2b, export `MQTT_PUBLISHER_PASSWORD` and add `-e MQTT_PUBLISHER_PASSWORD` to
`podman exec`. In step 3, set `VICTUAL_MQTT_ENABLED` to `"true"` in the ConfigMap.
Add the broker settings and `VICTUAL_MQTT_DB_HOST`. Include a separate
`victual-db-mqtt-publisher` Secret with the `VICTUAL_MQTT_DB_PASSWORD` key in the stream.
In your copy of `deploy/podman/victual.yaml`, add this block alongside `envFrom` on the
`app` container only.

```yaml
env:
  - name: VICTUAL_MQTT_DB_PASSWORD
    valueFrom:
      secretKeyRef:
        name: victual-db-mqtt-publisher
        key: VICTUAL_MQTT_DB_PASSWORD
        optional: true
```

The app stays available if the key is missing. Publication fails until you supply the key
and restart the pod. The app also accepts `victual-mqtt` for broker authentication and
`victual-influxdb` for InfluxDB.

Two ways to supply Secrets fail:

- `podman kube play --secret …` takes a *podman* secret (`podman secret create`), which
  is not the same object. Passing one fails with
  `secret victual-db-app is not valid JSON/YAML: cannot unmarshal string into Go value of type v1.Secret`.
- `--configmap /dev/stdin` can only supply the ConfigMap, so the manifest is still
  rejected with `no secret with name or id "victual-db-app"`.

Concatenating the documents, as above, is the form that works. `VICTUAL_FILE_STORAGE`
belongs in the ConfigMap rather than being optional: this pod mounts nothing writable, so
the default `filesystem` backend would fail on the first upload.

## Trying it on kind

`deploy/kind/up.sh` is the Kubernetes counterpart of the podman walkthrough above, through
the Helm chart. It needs a kind cluster (`KIND_CLUSTER`, default `kind-cluster`), Helm, and
the app, web, migrate and MCP images in podman (`nix/build-in-podman.sh images`), tagged
with `version.json`'s version unless `VICTUAL_IMAGE_TAG` names another:

```sh
deploy/kind/up.sh
kubectl --context kind-kind-cluster -n victual port-forward svc/victual 8080:8080
kubectl --context kind-kind-cluster -n victual port-forward svc/victual-mcp 3000:3000
deploy/kind/up.sh down      # the database and the Helm release go with the namespace
```

It applies the namespace, [`kind/postgres.yaml`](kind/postgres.yaml) and the roles Job,
creates the four Secrets from `deploy/kind/.secrets/`, then runs `helm upgrade --install`
with [`kind/values.yaml`](kind/values.yaml) (`secrets.source: existing`, so no password
passes through Helm or its release history). A second run is a `helm upgrade`, so the
chart's pre-upgrade preflight runs too. `VICTUAL_NAMESPACE` picks another namespace, so two
runs can share a cluster. The label workers are off: each needs a key an administrator
issues after the first login. A namespace an earlier, kustomize-based `up.sh` applied is
adopted into the release on the first install (`--take-ownership`); the old overlay's label
CronJobs are left in place, and `kubectl delete cronjob victual-label-renderer
victual-label-worker` removes them.

`deploy/kind/up.sh all-in-one` adds Keycloak and OAuth: the two releases of
[ADR-0068](../docs/adr/0068-keycloak-is-a-supporting-service-beside-the-victual-chart.md), with
[`kind/keycloak.yaml`](kind/keycloak.yaml) and [`kind/oauth.yaml`](kind/oauth.yaml) as their pair of
values files. It also needs `localhost/victual-keycloak-setup` and `localhost/victual-keycloak`,
built with `nix build .#image-keycloak-setup .#image-keycloak`. The second has the version of its chart as
its tag. Running `up.sh` without
the word afterwards turns OAuth off in Victual and leaves Keycloak running.

`up.sh` runs every `kubectl` command against the context `kind-$KIND_CLUSTER` and never the
current one, which on a machine that also manages a real cluster may well be that cluster.
`KUBE_CONTEXT` names another. Pass `--context kind-kind-cluster` to commands you type
yourself for the same reason.

There is no `admin`/`admin`. `up.sh` generates `VICTUAL_BOOTSTRAP_ADMIN_PASSWORD` into
`deploy/kind/.secrets/bootstrap-admin.env`, beside the database passwords, and the migrate container
seeds the `admin` account with it on the run that creates the database — log in as `admin`
with that value, then create a key under *Manage API keys*. That key is what an MCP client
presents as `Authorization: Bearer …`. The value is read once: a `.secrets/` older than the
database it was generated beside, or one edited afterwards, does not change the account. A
`.secrets/` from before the bootstrap password had a file of its own kept it in
`migrate.env`; `up.sh` moves it to `bootstrap-admin.env` with its value.

A database first migrated without the key (before `up.sh` wrote it) has a generated password
instead, printed once in the migrate container's log and forced to change at first login:

```sh
kubectl --context kind-kind-cluster -n victual logs deploy/victual -c migrate --all-pods=true | grep 'generated password'
```

Only the pod that created the database has that line. Until the password is changed the
account can open only the change-password form, and the API answers
`403` to everything but its save — an API key included.

For a real cluster, install the chart with your own values file: start from
[`helm/victual/values.example.yaml`](helm/victual/values.example.yaml), or from
[`talos/values.yaml`](talos/values.yaml) for one that is in use. A kustomize overlay over
`deploy/k3s` (or this repository at a pinned ref) still works for anyone who does not use
Helm, with the ConfigMap's database host and base URL, the Secrets and the image references
patched; it runs neither of the chart's hooks. Keep the Secrets out of anything committed.

## The Talos cluster

`deploy/talos/up.sh` installs the published chart,
`oci://ghcr.io/datagen24/charts/victual` at `version.json`'s version (`CHART_VERSION`
overrides it; 0.3.1 is the first published chart, so no earlier version exists), with
[`talos/values.yaml`](talos/values.yaml); `--local` installs
`deploy/helm/victual/` from the working tree instead, still with the published images. It
needs `KUBE_CONTEXT` and refuses to run without one rather than use the current context:

```sh
KUBE_CONTEXT=<talos context> deploy/talos/up.sh
```

It applies [`talos/postgres/`](talos/postgres/kustomization.yaml) first (deploy/kind's
PostgreSQL and roles Job, patched onto the NFS claim and uid 3000, and the superuser's
`OnePasswordItem`, which the chart does not hold), then the chart, whose
`OnePasswordItem`s make the migrate, app and bootstrap Secrets. The roles Job needs two of
those, so `up.sh` waits for it and for the rollouts after the install rather than with
`--wait`.

The cluster's first deployment, on 2026-10-06, went through a kustomize overlay. That namespace
was torn down, and the chart's first install there on 2026-10-10 was a clean install with
`VICTUAL_IMAGE_TAG` set to a `master-<sha>` build. The first install of the chart over resources a
`kubectl apply` created adopts them (`--take-ownership`), and `up.sh` passes the flag on a first
install only. **Helm runs no `pre-upgrade` hook on an install,** so the preflight does not run
then: run it by hand first
([updating-migrations.md](../docs/manual/operator/updating-migrations.md)), or a refusing
migration shows as a `migrate` initContainer in a restart loop, as under `kubectl apply`.

## What a running instance needs

**Configuration is environment variables.** `config-dist.php`'s `Setting()` resolves in
this order: a file in `$VICTUAL_DATAPATH/settingoverrides`, then a `VICTUAL_`-prefixed
environment variable, then the shipped default. So a container needs no `config.php` at
all, and since 2026-09-04 it does not have one: `app.php` loads the file when it is there
and carries on when it is not.

That is a change from what this file said until then. The images used to seed a near-empty
`config.php` into `$VICTUAL_DATAPATH` from `/etc/victual/config.php`, through an
entrypoint, purely because `PrerequisiteChecker` refused to start without the file
existing. The seed, the entrypoint, the writable data directory they needed and the
`pcntl` extension the entrypoint used are all gone together — see issue #49, which is what
that arrangement cost. A deployment that would rather supply a real `config.php` still
can: mount one at `$VICTUAL_DATAPATH/config.php`, which is an empty read-only directory in
the image.

The minimum for a PostgreSQL deployment:

| Variable | Why |
|---|---|
| `VICTUAL_DB_DRIVER=pgsql` | The only value there is, since ADR-0008's retirement; set explicitly so the pod's configuration says what it runs on rather than relying on a default |
| `VICTUAL_DB_HOST`, `_PORT`, `_NAME` | Connection, from the ConfigMap |
| `VICTUAL_DB_USER`, `VICTUAL_DB_PASSWORD` | From a Secret, **one Secret per workload** — see ["Database roles"](#database-roles). Never in the ConfigMap |
| `VICTUAL_BASE_URL` | What the ingress publishes |
| `VICTUAL_MODE=production` | Any other value disables authentication and generates demo data |

`VICTUAL_DATAPATH` (`/data`) and `VICTUAL_VIEWCACHE_PATH` (the baked, read-only cache in
the image's store path) are set by the image and should be left alone.

### Database roles

`victual-migrate` and `victual-app` do not share a database credential
([ADR-0010](../docs/adr/0010-workload-standard.md) property 3, plan 20 verification 8).
[`postgres/roles.sql`](postgres/roles.sql) creates both logins, a login for MQTT state publication and seven owner roles. Run it as a PostgreSQL superuser. It switches off statement logging for its session first, so the passwords it sets are not recorded by the server:

| Role | Held by | Can |
|---|---|---|
| `victual_migrate` | the `migrate` initContainer, in the Secret `victual-db-migrate` | Everything: it owns the schema, so it is the only role that can `CREATE`, `ALTER` and `DROP` |
| `victual_app` | the `app` container, in the Secret `victual-db-app` | `SELECT`, `INSERT`, `UPDATE`, `DELETE` on tables and `USAGE` on sequences, including on tables a later migration creates. Not `CREATE`, `ALTER`, `DROP`, `TRUNCATE` or `TRIGGER` |
| `victual_mqtt_publisher` | The PHP-FPM app container and the state publication Job when MQTT is enabled | Read the price-free MQTT projections, maintain the publication ledger and run orphan cleanup. [Publisher configuration](../docs/manual/operator/home-assistant-mqtt.md#configure-the-publisher-database-login). |
| `victual_auth_owner`, `victual_access_owner`, `victual_stock_owner`, `victual_household_owner`, `victual_catalog_owner`, `victual_labels_owner`, `victual_events_owner` | nobody: they cannot log in | Own the functions of one area that run with their owner's privileges ([ADR-0063](../docs/adr/0063-a-transactions-principal-is-established-once-through-gated-database-entry-points.md)). `victual_migrate` acts as them to create those functions |
| — | the `web` container | Nothing; it holds no database variable at all |

Run the script before the first migration. Run it again before
[upgrading from nine roles](../docs/manual/operator/updating-migrations.md#before-upgrading-from-nine-database-roles)
even when MQTT is disabled. Migration 322 also needs the seven owner roles. Role names belong to the whole
PostgreSQL server. Where another application uses the prefix `victual_`, choose another with
`-v role_prefix=`, and give the deployment the same one: `database.rolePrefix` in the Helm chart,
or `VICTUAL_DB_ROLE_PREFIX`. Three consequences follow:

- Take backups as `victual_migrate`. `victual_app` cannot read the schema `victual_auth`, so its
  `pg_dump` fails ([Backup and restore](../docs/manual/operator/backup-restore.md)).

- A database already populated by another role has to be handed to `victual_migrate`
  first (`REASSIGN OWNED BY <old> TO victual_migrate`) or its tables stay owned by someone
  the migrations cannot alter.
- `bin/victual-db-import`, which `TRUNCATE`s, belongs with the migrate credential, never
  the app's.

Each side refuses the other's login. A pod whose `victual-db-app` Secret names another role, a
superuser or a role with `BYPASSRLS` never becomes ready: it answers 503, and its log names the role
it used and the one it expected. `bin/victual-migrate` stops the same way.

The script also sets `jit = off` on both logins. PostgreSQL compiles a plan whose estimated cost
exceeds `jit_above_cost`, and it overestimates the larger views, so compiling took far longer than
the query. A deployment whose roles predate this setting keeps working and stays slow until the
script runs again.

Median response times on 2026-12-29, with and without the setting on the application's role:

| Request | Before | After |
|---|---|---|
| `/stockoverview` (5 requests each) | 19,720 ms | 190 ms |
| `/stockentries` (11 requests each) | 1,110 ms | 510 ms |
| `/api/stock` (15 requests each) | 47 ms | 47 ms |

The code was `1f246ff` plus this setting, on PHP 8.4.27's built-in server and PostgreSQL 16.16.
The responses were byte-identical. To reproduce, fill a database with
`php .devtools/pgsql/ledger-generator.php --products=150 --days=365 --start=2025-12-29 --reconcile`,
run `ANALYZE`, set `VICTUAL_MODE=dev`, and alternate `ALTER ROLE <app role> RESET jit` and
`SET jit = off` between requests.

The time before the change depends on the planner's estimate. PostgreSQL starts compiling at a cost
of 100,000 and adds inlining and optimization at 500,000. The query behind the stock overview was
estimated at 909,199. It took 18,968 ms, 1,301 ms with those two passes disabled, and 23 ms with
JIT off.

The setting belongs to the role for two reasons. The server applies it at login, so it holds behind
a transaction-mode pooler, where [ADR-0059](../docs/adr/0059-domain-logic-lives-in-postgresql-and-the-application-host-is-a-thin-layer.md)
decision 8 does not let the application use a session `SET`. It also leaves other roles and
databases on the server unchanged.

A pooler that logs in to PostgreSQL as a role of its own needs the setting on that role:
`ALTER ROLE <role> SET jit = off`.

The application had to change for this to work. `PostgresDialect::OnConnected()` used to run
`CREATE TABLE IF NOT EXISTS` on every connection, and PostgreSQL checks `CREATE` on the schema
before it checks whether the table exists, so a role with no `CREATE` could not connect.

Three security-context settings each have a failure that does not say what it is:

- `runAsNonRoot: true` with `runAsUser: 65532` — the images already declare this in
  their OCI config, but a cluster policy that reads the manifest rather than the image
  wants it said here.
- `fsGroup: 65532` — an `emptyDir` volume is otherwise `root:root 0755` and uid 65532
  cannot write to it, which is the single most common reason a correctly built non-root
  image fails to start. **`podman kube play` does not honour it** (issue #49), so this pod
  is built not to need it: nothing writable is mounted except the two `/tmp` tmpfs
  volumes. It stays in the manifest because a real cluster does honour it and the day
  something writable comes back is not the day to rediscover this.
- `readOnlyRootFilesystem: true` — the images are built to run this way. If it has to be
  turned off to get a green pod, something wrote where it should not have, and that is a
  finding rather than a workaround.

**Signals.** The images set `StopSignal=SIGQUIT`, which is php-fpm's graceful stop and
nginx's graceful shutdown. Kubernetes ignores the image's `StopSignal` and sends
`SIGTERM` unless the container spec sets `lifecycle.stopSignal`, so the manifest says it
again. On a cluster too old for that field the containers get `SIGTERM`, which both
treat as "stop now" — acceptable for stateless request handlers, but not the same thing,
and worth knowing before wondering where a truncated request went.

**Measured, 2026-09-18, on podman rather than a cluster** (plan 20's Executed section has the
method): with a request held inside PostgreSQL, `SIGQUIT` to nginx let the response finish and
`SIGTERM` dropped the connection. php-fpm answered **both** by exiting within about a second and
resetting the request, so nginx returned 502. That contradicts the sentence above for the app
tier — "SIGQUIT is php-fpm's graceful stop" is what the documentation says and not what this
deployment showed for a request blocked on the database. A request not blocked on the database
was not measured.

`lifecycle.stopSignal` is alpha (Kubernetes 1.33, feature gate `ContainerStopSignals`) and
needs `spec.os.name`; on a cluster without the gate the API server drops the field.

**Observed 2026-09-19 on kind v1.37 with default gates:** the applied
Deployment came back with no `lifecycle` on either container, so SIGTERM is what this pod
gets on a stock cluster. To get SIGQUIT, enable the gate on the API server and the kubelet.
The manifest does not assume either way.

**Migrations run before anything serves.** The `migrate` initContainer runs
`bin/victual-migrate`, which is a no-op against an up-to-date database, takes a
`pg_advisory_lock` so concurrent runs are safe, and exits non-zero on failure — so a bad
migration keeps the pod from starting rather than letting it start and answer 503 to
everything. Since plan 10, `SchemaVersionMiddleware` is what makes that 503 rather than an
unpredictable failure, and it is also why the readiness probe below reports the gate.

**`VICTUAL_BASE_PATH` is a build input, not a runtime setting.** The baked route cache is
named after a fingerprint of `routes.php` and the base path, so an image built with one and
deployed under another does not misroute — Slim refuses to start, naming the cache
directory. Serving under a sub-path is a rebuild (`nix/app.nix`'s `basePath`), not an
environment variable.

**The app container's probe is an `exec`, and it must stay one.** php-fpm binds
`127.0.0.1:9000` so that nothing outside the pod's containers can reach it, and the kubelet
resolves a TCP probe's target to the *pod IP* — so a `tcpSocket` probe fails against a
healthy pool and restarts it on every failure threshold. Setting the probe's `host` to
`127.0.0.1` does not help either: that names the node's loopback. The probe runs
`/opt/victual/healthcheck` inside the container instead. What it cannot see — a pool
accepting connections whose workers are all wedged — is covered by the web container's
readiness probe, which renders `/login` through Blade.

### Daily maintenance

`bin/victual-maintenance` removes the rows finished requests leave
in `victual_auth.principal_context`. The chart and `k3s/maintenance.yaml` run it as the CronJob
`victual-maintenance`, with the app container's image and login. podman has no CronJob, so have a
timer or cron on the host run it in the running container:

```
podman exec victual-app /opt/victual/php bin/victual-maintenance --quiet
```

### One Secret per credential

The request and migration database Secrets each contain `VICTUAL_DB_USER` and
`VICTUAL_DB_PASSWORD`. The publisher reads its role name from the database role
configuration and its password from a dedicated Secret.

| Secret (and 1Password item) | Holds | Named by |
|---|---|---|
| `victual-db-migrate` | `VICTUAL_DB_USER`, `VICTUAL_DB_PASSWORD` | the `migrate` initContainer |
| `victual-bootstrap-admin` | `VICTUAL_BOOTSTRAP_ADMIN_PASSWORD` | the `migrate` initContainer |
| `victual-db-app` | `VICTUAL_DB_USER`, `VICTUAL_DB_PASSWORD` | the `app` container and the `victual-maintenance` CronJob |
| `victual-db-mqtt-publisher` | `VICTUAL_MQTT_DB_PASSWORD` | the `app` container and the publish Job with MQTT enabled |
| `victual-mqtt` | `VICTUAL_MQTT_PASSWORD` | the `app` container and, for an authenticated broker, the publish Job |
| `victual-influxdb` | `VICTUAL_INFLUXDB_TOKEN` | the `app` container, optionally |

The reason is password rotation ([plan 36](../docs/plans/36-database-credential-rotation.md#item-layout)).
Rotating a database password rewrites its 1Password item whole, and `op` cannot make that
write conditional on nobody else having changed the item. With nothing else in the item,
nothing else can be lost. The base references `victual-mqtt` and `victual-influxdb` as
optional, so a deployment without MQTT or InfluxDB creates neither; the Helm chart
makes them required when the feature is on, so the pod cannot start without the password and
silently publish nothing.

**Moving an existing deployment to this layout.** Deployments created before 2026-10-08 kept
the bootstrap password in `victual-db-migrate` and, where used, the MQTT password and
InfluxDB token in `victual-db-app`. Move them in this order, which never leaves a container
without a value it reads:

1. **Create the new items, copying the current values.** For 1Password, run
   `talos/seed-1password.sh` for the Talos cluster: it creates `victual-bootstrap-admin` from the
   value in `victual-db-migrate`. Elsewhere, copy each field the same way, on a pipe so the value is on no
   command line:

   ```sh
   VAULT=your-vault; FROM=victual-db-app; TO=victual-mqtt; FIELD=VICTUAL_MQTT_PASSWORD
   op item get "$FROM" --vault "$VAULT" --format json --reveal \
     | python3 -c 'import json, sys; to, field = sys.argv[1:]
   value = {f["label"]: f.get("value") for f in json.load(sys.stdin)["fields"]}[field]
   json.dump({"title": to, "category": "SECURE_NOTE", "fields": [
       {"id": field, "label": field, "type": "CONCEALED", "value": value}]}, sys.stdout)' "$TO" "$FIELD" \
     | op item create --vault "$VAULT" >/dev/null
   ```

   Repeat with `FROM=victual-db-migrate TO=victual-bootstrap-admin
   FIELD=VICTUAL_BOOTSTRAP_ADMIN_PASSWORD`, and `TO=victual-influxdb FIELD=VICTUAL_INFLUXDB_TOKEN`
   if InfluxDB is on. The bootstrap password does nothing to a database that already exists,
   but the pod requires its Secret, and copying it keeps the record of what the first login
   was. With `secrets.source: inline` there is nothing to create: the values stay in
   `values.yaml`.
2. **Update the Secret references.** Apply this release's manifests: `talos/up.sh`, or for
   the Helm chart, `helm upgrade` with this release's chart. Its
   `secrets.onepassword.items` already names `bootstrapAdmin`, `mqtt` and `influxdb`;
   override them only if your items are named differently. (`deploy/production/`, which
   this step used to name, was replaced by the chart; ADR-0038 decision 6.) The pod template changes, so this starts a rollout; the new pod
   waits until every Secret it requires exists.
3. **Wait for the operator to write the new Secrets.** Each must exist and hold the same
   value as the field it was copied from. Compare digests, not values:

   ```sh
   kubectl -n victual get secret victual-bootstrap-admin -o jsonpath='{.data.VICTUAL_BOOTSTRAP_ADMIN_PASSWORD}' | shasum
   kubectl -n victual get secret victual-db-migrate -o jsonpath='{.data.VICTUAL_BOOTSTRAP_ADMIN_PASSWORD}' | shasum
   ```

4. **Roll and verify.** `kubectl -n victual rollout status deployment/victual` reaches Ready;
   an existing account logs in; with MQTT on, `bin/victual-publish-state` in the `app`
   container succeeds and Home Assistant's entities update
   ([Home Assistant and MQTT](../docs/manual/operator/home-assistant-mqtt.md)); with InfluxDB
   on, a booking writes a point to the bucket.
5. **Only then remove the moved fields from the database items:**

   ```sh
   op item edit victual-db-migrate --vault "$VAULT" 'VICTUAL_BOOTSTRAP_ADMIN_PASSWORD[delete]'
   op item edit victual-db-app --vault "$VAULT" 'VICTUAL_MQTT_PASSWORD[delete]' 'VICTUAL_INFLUXDB_TOKEN[delete]'
   ```

   Wait for the operator to rewrite `victual-db-migrate` and `victual-db-app` without them.
   The pod reads the moved values from their own Secrets by then, so no restart is needed.
   An inline deployment's apply leaves the old keys in the database Secrets, because
   `stringData` is write-only and `kubectl apply` cannot see them to remove; delete each with
   `kubectl -n victual patch secret victual-db-migrate --type=json
   -p '[{"op":"remove","path":"/data/VICTUAL_BOOTSTRAP_ADMIN_PASSWORD"}]'`.

`kind/up.sh` makes the same move for `deploy/kind/.secrets/` by itself.

## What this deployment does not yet do

Stated plainly because the gap is the point of tracking it:

- ~~**The label images declare a working directory they do not contain.**~~ **Fixed
  2026-09-20, in the change that found it.** `podman kube play` accepted the new `Job`
  kinds and created both pods, and then both containers failed with
  `starting container …: workdir "/app" does not exist on container`.
  [`nix/images/lib.nix`](../nix/images/lib.nix)'s `commonConfig` set `WorkingDir = "/app"`
  for every image while `scaffold` creates only `/tmp`. `app.nix` and `migrate.nix` set
  their own `appRoot` and `web.nix` overrides it, so the default applied to exactly the
  three images built from a single binary on no base image — the two label images and
  **the MCP sidecar** — none of which contain an `/app`. It was invisible on Kubernetes,
  where the CRI creates a missing working directory, which is why the sidecar had run on
  kind since 2026-09-19 carrying it. `WorkingDir` is now out of `commonConfig` and stated
  by each image; the three that inherited it say `/tmp`, the one directory they contain,
  as `web.nix` already did. Rebuilt and verified: both containers start, and the binaries
  reach `POST /api/labels/register` and `POST /api/labels/render/claim`, failing only on
  connection refused because no Victual was running.

- ~~**The k3s manifest has never been applied to a cluster.**~~ **Applied: kind
  2026-09-19, a real cluster 2026-10-06.** `deploy/kind/up.sh` loaded the four images,
  applied `deploy/k3s` through what was then a kustomize overlay, and waited for every
  rollout (it installs the chart since 2026-10-08). What it
  established: the migrate initContainer, the credential split and all three probes behave
  under a real kubelet as they did under podman; the MCP sidecar serves every tool from two
  replicas; and `lifecycle.stopSignal` is dropped on v1.37 (see "Signals"). The real
  cluster is the maintainer's Talos one (v1.37, arm64 Raspberry Pi, Traefik, NFS CSI),
  through its kustomize overlay of the time,
  [`talos/kustomization.yaml`](https://github.com/datagen24/victual/blob/b930242f/deploy/talos/kustomization.yaml),
  from the published GHCR images. It showed the
  same probes, credential split and dropped `stopSignal`. PostgreSQL's data also survived a
  pod restart on NFS (plan 20, piece 4). An apply that reaches a printer is still plan 25's
  verification 12, and it is what keeps
  [issue 93](https://github.com/datagen24/victual/issues/93) open.

- ~~**One writable mount remains, and it is not the view cache.**~~ **Done, 2026-09-04.**
  It named `PrerequisiteChecker::checkForConfigFile()` as the only thing keeping `/data`,
  and said removing it "deletes the entrypoint and this mount together". That is what
  happened, and issue #49 is why it happened when it did rather than eventually: podman
  does not honour `fsGroup`, so the mount the check required could not be written to on a
  laptop and the pod would not start. The two writable mounts left are `/tmp`, one per
  serving container.
- ~~**File uploads still land on the filesystem.**~~ **Done.** Plan 01 landed, and this
  deployment sets `VICTUAL_FILE_STORAGE=database` rather than treating it as an option —
  with nothing writable mounted, the `filesystem` backend has nowhere to write. A
  deployment that wants files on a volume must mount one and say so.
- ~~**Two production images exist in the tree.**~~ **Resolved, 2026-09-04.**
  [ADR-0013](../docs/adr/0013-nix-built-container-images.md) was accepted and its open
  question 5 answered by removing the `Dockerfile`'s `production` target. These are the
  production images; the `Dockerfile` builds the development and CI image and nothing
  else.
