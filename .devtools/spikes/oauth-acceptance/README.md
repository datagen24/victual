# Spike: the ADR-0055 acceptance tests on Keycloak

Throwaway. This spike runs the tests that
[ADR-0055](../../../docs/adr/0055-api-and-mcp-callers-present-oauth-access-tokens-from-a-swappable-authorization-server.md)
lists under acceptance prerequisites 5, 9 and 12. It writes no Victual code and accepts no
record. A FAIL is a result: no expectation was weakened to make a case pass.

Run on 2026-12-28 on x86-64 Linux with Keycloak 26.8.1 on PostgreSQL 16, Node.js 22 and Claude
Code 2.1.358. The realm came from [`deploy/keycloak/`](../../../deploy/keycloak/) at `d0591f4`.
The raw rows are in [`results/`](results/).

The configuration has since changed to meet the findings. `credential.mjs`, `concurrent.mjs` and
the first two variants of `claude.mjs` need `deploy/keycloak/` as it was at `a7e86c9`. The
`recipe4` variant runs against the current files.

## Reproduce

The instance is a local throwaway: every script deletes and rebuilds its `victual` realm.

```bash
.devtools/keycloak-config/run.sh up
```

```bash
node .devtools/spikes/oauth-acceptance/credential.mjs
```

```bash
node .devtools/spikes/oauth-acceptance/concurrent.mjs single 300
```

The next two need the discovery override. `run.sh override` restarts Keycloak with it.

```bash
.devtools/spikes/oauth-acceptance/run.sh override && node .devtools/spikes/oauth-acceptance/claude.mjs committed
```

```bash
node .devtools/spikes/oauth-acceptance/claude.mjs proposed
```

```bash
node .devtools/spikes/oauth-acceptance/claude.mjs recipe4
```

The two-replica run needs port 8180 for its stand-in Service, so stop the single instance first.

```bash
.devtools/keycloak-config/run.sh stop && .devtools/spikes/oauth-acceptance/run.sh ha-up && node .devtools/spikes/oauth-acceptance/concurrent.mjs ha 300
```

```bash
.devtools/spikes/oauth-acceptance/run.sh ha-down && .devtools/keycloak-config/run.sh down
```

## Prerequisite 5: Claude Code

`claude.mjs` runs the real client against Keycloak, a stub registration endpoint and a stub
resource server. A stub of the model API asks for one tool call, so the run uses no model and no
account. A script fills in the login and consent forms, and pastes the callback URL.

| Case | `committed` | `proposed` |
|---|---|---|
| Both discovery documents name the stub's `registration_endpoint`; the issuer is unchanged | pass | pass |
| Claude Code registers there with no other hint | pass | pass |
| The first authorization requests only `victual:read`, with PKCE and `resource` | pass | pass |
| A read tool call completes | pass | pass |
| The write tool gets `403 insufficient_scope` | pass | pass |
| Authenticating again requests `victual:stock` as well, with the same client | pass | pass |
| The write tool call completes | pass | pass |
| The consent screen names the read permission (C3c) | **FAIL** | pass |
| The person is asked before the write scope is granted (C6c) | **FAIL** | pass |

`committed` is the realm as it stands, with the stub using an administrator's credential.
`proposed` shows the four bundles on the consent screen, and the stub uses the `dcr` credential
described below.

1. The metadata override is Keycloak's `openid-configuration-override` option on both well-known
   providers. It is a server option, not a realm setting, so it applied to the `master` realm too.
2. Claude Code did not step up unaided. It reported the missing scope to the model and told the
   user to run `/mcp`. The second login then asked for the wider scope.
3. The committed realm sets `display.on.consent.screen` to `false` on every scope. The first
   consent screen listed only "Email address" and "User profile". The step-up granted
   `victual:stock` with no screen at all, because the person already had a Keycloak session. This
   does not meet decision 5.

Configuration version 4 fixes both failures. The `recipe4` variant uses the committed realm and
adapter unchanged, and passed every case above on 2026-12-28.

Not tested: the loopback browser callback, a claude.ai connector, and tool search, which was off
because the stub model does not implement it.

## Prerequisite 9: concurrent refresh

Each race is a new login session. Its refresh token is sent 2 or 8 times at once, and every
refresh token issued in reply is then tried. A second live family would be a second success.

| Topology | Parallel requests | Races | Requests that won, per race | Races leaving a live token |
|---|---:|---:|---:|---:|
| One instance | 2 | 300 | 1 | 0 |
| One instance | 8 | 300 | 1 | 0 |
| Two replicas, requests alternating | 2 | 300 | 1 | 0 |
| Two replicas, requests alternating | 8 | 300 | 1 | 0 |

No race left a second live family. None left a first one either: the losing request revokes the
winner's token. A client that retries a refresh with its old token, for example after losing the
response, therefore loses its session and must log in again. The retry case confirmed this on both
topologies.

The replicas were two production-mode processes on one machine, clustered through JDBC_PING. Real
network delay between replicas was not tested.

## Prerequisite 12: the adapter's credential

`credential.mjs` tries four ways to grant the credential, each on a rebuilt realm.

- `today`: the committed realm, with `manage-clients` and `view-clients`.
- `deny`: fine-grained admin permissions over every client except a deny list.
- `pool`: fine-grained admin permissions over clients that an administrator created beforehand.
- `dcr`: the `create-client` role alone. The adapter calls Keycloak's own registration endpoint,
  where registration policies limit the scopes and mappers, and a client policy forces consent,
  PKCE and safe redirect URIs. An administrator creates the grant scopes beforehand and links them
  to the sidecar.

| The credential must not | `today` | `deny` | `pool` | `dcr` |
|---|---|---|---|---|
| R1 change Victual's client | **FAIL** | pass | pass | pass |
| R2 change the sidecar's client | **FAIL** | pass | pass | pass |
| R3 read another client's secret | **FAIL** | pass | pass | pass |
| R4 to R6 create a user, grant a role or change the realm directly | pass | pass | pass | pass |
| R7, R8 change a shared client scope | **FAIL** | **FAIL** | pass | pass |
| R9 replace the client policies | pass | pass | pass | pass |
| R10 forge an `/api` token naming another user | **FAIL** | **FAIL** | **FAIL** | pass |
| Run the committed recipe | pass | **FAIL** | not applicable | not applicable |

1. **`today` reaches user management.** The credential read the SCIM sender's secret. A token
   obtained with that secret created a user (R3x), although creating one directly was refused.
2. **Fine-grained permissions cannot express the limit question 30 accepted.** The permission to
   manage client scopes is the permission to manage all clients. A credential that creates clients
   and grant scopes can therefore edit every client scope. The deny list also refuses the recipe's
   link to the sidecar.
3. **`pool` needs one more policy.** With an `allowed-protocol-mappers` executor applied to the
   adapter's role, the mapper that R10 used was refused (R12). Assigning a pool client still
   worked (R13).
4. **`dcr` passed every case.** Login, token exchange and the grant claim worked (P4, P11). The
   `/api` audience scope and a plain-HTTP remote redirect were refused (P5, P8).

What `dcr` costs:

- The committed recipe changes. The adapter no longer creates scopes, edits the sidecar or
  reconciles through the admin API.
- The number of live registrations is capped by the number of grant scopes. The claim
  `victual_client` names the slot, so Victual maps slots to registrations. A freed slot must stay
  unused until tokens issued under it have expired.
- The credential cannot read or delete a client it registered (O3, O4). Victual must store each
  client's registration access token to expire unused clients.
- It must use Keycloak's `default` registration provider. The OpenID Connect provider made every
  requested scope optional, including the audience and grant scopes (O2, P10).

Not tested: reusing a slot, the rate limit, expiry of unused clients, and upgrading registered
clients to a later recipe version.
