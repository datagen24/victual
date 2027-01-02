# Keycloak realm-configuration harness

Tests [`deploy/keycloak/`](../../deploy/keycloak/README.md) against a live Keycloak: the
reconciler's idempotency, drift repair, preservation of users and sessions, upgrade between
configuration versions and refusals. It also tests the positive and negative cases of the policies
the realm configures, including what the consent screen names and who may use the password form
with and without an upstream. [Plan 43](../../docs/plans/43-keycloak-realm-configuration.md) states what
the results establish.

The harness deletes and rebuilds the realms `victual` and `upstream` on the instance it runs
against. It must not point at a Keycloak that holds real data.

## Release checks

The [Live Keycloak workflow](../../.github/workflows/keycloak-live.yml) runs on
changes to this harness. You can also run it from GitHub Actions for the branch
you want to verify. It builds the Nix images from that revision. It uses the
Keycloak image for the core probe and the kind deployment. The other jobs
run the pinned Keycloak distribution.

Each test gets disposable data. The realm job runs the upgrade, drift and
import cases. The application job checks the MCP sidecar and Chromium sign-in
against a fresh realm. The cluster job creates its own kubeconfig, exercises
failover and restore, then tests workload revocation before deleting the cluster.
The jobs use generated credentials. They do not publish images.

## Run

Needs Java 21, Node.js 22, PostgreSQL 16's server binaries (`PGBIN`, default
`/usr/lib/postgresql/16/bin`) and `curl`. No container runtime is used.

```sh
cd .devtools/keycloak-config
./run.sh up                  # Keycloak 26.8.1 (tarball, checksum pinned) on PostgreSQL 16, 127.0.0.1:8180
node test.mjs                # every phase, about 4 minutes; prints the table, writes results/
node test.mjs --no-import    # without phase I, which stops and restarts Keycloak; about 1 minute
./run.sh down                # stops both and deletes .work/ except the downloaded tarball
node --test config.test.mjs  # the offline checks CI runs; no Keycloak needed
```

`run.sh` keeps everything in the gitignored `.work/` directory. It generates the Keycloak admin
and PostgreSQL passwords and the two client secrets the realm configuration reads into
`.work/secrets.env` on first use. `test.mjs` generates its account and fixture credentials at
the start of each run. No credential is in the repository or in `results/`.

## The sidecar end to end

The application job in [Live Keycloak](../../.github/workflows/keycloak-live.yml)
sets `INSPECTOR_CLI` to the MCP Inspector executable. To include those checks
locally, install `@modelcontextprotocol/inspector@2.22.0`, set the variable to
the absolute path of `mcp-inspector` and build the [sidecar](../../mcp/README.md#working-on-it).
The probe uses temporary keys to compare two users before and after a grant
change. The Claude Code probe checks that a product and a recipe reach the
model by name. The model stub cannot measure token costs.

`sidecar.mjs` starts the MCP sidecar between this Keycloak and a Victual, signs a person in, and
runs the cases of [plan 47](../../docs/plans/47-oauth-implementation.md)'s gates A, C and D that need
all three. The clients register at Victual, and one of them is the real Claude Code, with a stub in
place of its model. It takes about two minutes, one of them waiting until the sides may read the
realm's keys again. For the tokens Keycloak would not issue, it adds a signing key to the realm and
removes it at the end. It needs:

- Keycloak up, with the realm and browser redirects from
  [Signing in with a browser](#signing-in-with-a-browser). The script uses
  `run.sh`'s access log to count how often clients read the keys.
- A throwaway Victual on `localhost:8080` with `OAUTH_ISSUER` set to
  `http://localhost:8180/realms/victual`, `OAUTH_API_AUDIENCE` to `http://localhost:8080/api`,
  `OAUTH_REGISTRATION_KEY` to any 32 characters and `OAUTH_ASSERTION_FILE` to a file the script
  writes. Give the script that path in `VICTUAL_OAUTH_ASSERTION_FILE`. The registrations at the
  same time need `PHP_CLI_SERVER_WORKERS=4` when Victual runs on PHP's own server.
- `psql` able to write that Victual's database through the usual `PG*` variables. The script adds
  a linked account and two API keys there, disconnects every app and makes registrations look older.
- `claude` (Claude Code) on the `PATH`, and `script` from util-linux.
- Playwright with Chromium and the Victual sign-in settings below. The browser
  approves a read in Keycloak and disconnects the app in Victual. Its next tool
  list request must fail while another app can still list tools.
- The sidecar built (`npm run build` in `mcp/`), or `SIDECAR_COMMAND` set to another way to start it.

```sh
node sidecar.mjs             # one line per case; exit 1 when one fails
```

## Signing in with a browser

`signin.mjs` signs people in to Victual through this Keycloak with Chromium, for the last piece of
[plan 47](../../docs/plans/47-oauth-implementation.md): linked and unlinked accounts, logging out,
requiring Keycloak, and administrators' passwords while Keycloak is stopped. It takes under a minute.
It needs:

- Keycloak up, and the realm applied with the addresses of the Victual under test:

  ```sh
  . ./env.sh
  export VICTUAL_REDIRECT_URI=http://localhost:8080/oauth/callback
  export VICTUAL_POST_LOGOUT_REDIRECT_URI=http://localhost:8080/
  node ../../deploy/keycloak/reconcile.mjs
  ```

- A throwaway Victual on `localhost:8080`, with `OAUTH_ISSUER` and `OAUTH_API_AUDIENCE` as above,
  `OAUTH_CLIENT_SECRET` set to `VICTUAL_CLIENT_SECRET` from `.work/secrets.env`, and the packages from
  `yarn install`. PHP's own server must run without a router script, or it serves no assets.
- `psql` able to write that Victual's database through the usual `PG*` variables. The script replaces
  the password of the first user and adds three users, which it deletes again.
- `php`, and Playwright with its Chromium.

```sh
node signin.mjs                       # one line per case; exit 1 when one fails
SCREENSHOTS=/tmp/signin node signin.mjs   # the same, with pictures of the pages
```

## Against the images

`images.sh` serves Victual from its images on `localhost:8080`, with a read-only root and the image's
own user, and starts the sidecar's image for `sidecar.mjs`. This is gate A of
[plan 47](../../docs/plans/47-oauth-implementation.md). It needs Docker, and Linux, because the
containers share the host's network.

```sh
cd ../..
for image in app web migrate mcp; do
  "$(nix build ".#image-$image" --no-link --print-out-paths)" | docker load
done
cd .devtools/keycloak-config
./run.sh up
. ./env.sh
export VICTUAL_REDIRECT_URI=http://localhost:8080/oauth/callback
export VICTUAL_POST_LOGOUT_REDIRECT_URI=http://localhost:8080/
node ../../deploy/keycloak/reconcile.mjs
./images.sh up               # prints the images' digests
. .work/images/env.sh        # the database, the assertion file and SIDECAR_COMMAND
node sidecar.mjs
node signin.mjs              # after the other: it stops Keycloak
./images.sh down
```

On a machine without IPv6, `images.sh` takes the IPv6 listener out of the web image's nginx
configuration and says so.

## Two replicas on kind

Before the failover tests, the cluster job runs [the MCP soak](mcp-soak.mjs)
on its disposable kind cluster. Each request opens a new connection through
the Service. The probe compares the same administrator's full and restricted
keys over both protocol revisions. It checks the distribution of denied calls
in both pods' logs without printing the logs.

`cluster.mjs` is ADR-0055's gate E: two Keycloak pods behind the chart's Service, with one or both
killed at the worst moments, and a backup restored. It needs a kind cluster on Linux with
`deploy/kind/up.sh all-in-one` run on it, and `kubectl`. It takes about four minutes.

```sh
KIND_CLUSTER=<name> node cluster.mjs   # one line per case; exit 1 when one fails
```

`KIND_EXPERIMENTAL_PROVIDER` is `podman` unless set, as for `up.sh`. Ports 3000, 8080 and 8180 must
be free. The script kills pods, drops and restores Keycloak's database, and makes the Service a
NodePort while it runs. Requests go through that Service, except where a case names the pod.

A pod is lost in two ways. In the H cases its process is killed and its connections close. In N1
its network goes first, as when a node loses power, and the other pod has to notice the silence.

## Workload revocation on kind

Run this once after `cluster.mjs` on the same disposable cluster. It permanently
revokes the test label worker. Keep the generated files in `deploy/kind/.secrets`
until the test finishes. Ports 8080 and 8180 must be free.

```sh
KIND_CLUSTER=<name> node workload.mjs
```

The test gives the disabler access to one client and checks that it cannot
change the renderer. It binds the worker to a package that can read locations,
revokes it in Victual and checks both existing and newly issued tokens. It runs
the chart's Job twice and checks that only the renderer can still obtain a token.

## What stands in for what

| Real component | Stand-in |
|---|---|
| The cluster's service-account issuer | None in `cluster.mjs`, which uses the cluster's own. Elsewhere, a stub in `lib.mjs` on 127.0.0.1:8199: OIDC discovery, a JWKS, and RS256 tokens shaped like projected service-account tokens |
| An upstream identity provider (Entra ID in production) | A second realm, `upstream`, on the same Keycloak, brokered over OIDC |
| The upstream's SCIM provisioning service | `fetch` calls with the `victual-scim` client's token |
| Victual's registration adapter | In `test.mjs`, `deploy/keycloak/adapter.mjs`. `sidecar.mjs` and `cluster.mjs` use the real one |
| Victual, the sidecar and the label workloads | In `test.mjs`, token requests made by the harness. `sidecar.mjs` and `cluster.mjs` run the first two |

## Files

| File | What it is |
|---|---|
| `run.sh` | Starts and stops Keycloak and its PostgreSQL cluster, and runs `kc.sh import` for phase I |
| `env.sh` | The reconciler's environment for this instance |
| `lib.mjs` | Admin calls, the reconciler CLI, the scripted browser, SCIM calls, the service-account issuer stub |
| `test.mjs` | The cases, in phases U, M, D, N, G, W, F and I |
| `images.sh` | Victual and the sidecar from their images, for `sidecar.mjs` and `signin.mjs` |
| `sidecar.mjs`, `claude.mjs` | The MCP sidecar end to end, and Claude Code for it |
| `cluster.mjs` | Two replicas on kind, and the restore of a backup |
| `workload.mjs` | Local revocation and targeted client disablement using the chart's Job |
| `kind-ci.sh` | Creates the disposable Actions cluster and runs both kind suites |
| `discovery.json` | What `run.sh` has Keycloak's discovery documents say, so that clients find Victual's registration endpoint |
| `config.test.mjs` | Offline checks of the committed configuration, run by CI's `lint` job |
| `fixtures/realm-v1.json`, `fixtures/adapter-recipe-v2.json` | A synthetic configuration version 1, which hides every scope from the consent screen, and the adapter recipe it pinned, for the upgrade cases |
| `results/` | The last recorded run: `results.md` (the table), `results.json`, and the reconciler's change lists for the upgrade and the drift repair |
