# Keycloak realm configuration

Victual's Keycloak realm, as code, and the reconciler that applies it. Keycloak is the only
token issuer in OAuth mode
([ADR-0055](../../docs/adr/0055-api-and-mcp-callers-present-oauth-access-tokens-from-a-swappable-authorization-server.md),
accepted; [ADR-0058](../../docs/adr/0058-upstream-identity-providers-federate-into-keycloak-and-provision-through-scim.md),
Proposed). [Plan 43](../../docs/plans/43-keycloak-realm-configuration.md) records why the
configuration is applied this way, the alternatives, and the test results.

Pinned to **Keycloak 26.8.4**. The reconciler refuses another server version unless it is run
with `--allow-version-mismatch`.

## What is here

| File | What it is |
|---|---|
| [`realm.json`](realm.json) | The realm: settings, roles, client scopes, flows, identity providers, clients, client policies, registration policies and the user-profile attribute. Holds no secret: every `${NAME}` comes from the environment |
| [`identity-providers/entra-id.json`](identity-providers/entra-id.json) | The Entra ID identity provider as a template. Included only when `ENTRA_TENANT_ID` is set. No tenant has been tested |
| [`adapter-recipe.json`](adapter-recipe.json) | The registration adapter's pinned recipe (ADR-0055 decision 8, questions 18 and 32), version 5 |
| [`adapter.mjs`](adapter.mjs) | The recipe's reference implementation: pick a slot, register and delete a client with the adapter's credential, and reconcile slots and clients with the administrator's |
| [`reconcile.mjs`](reconcile.mjs) | The reconciler, with `lib/` (admin REST client, configuration loader, flow builder) |
| [`example.env`](example.env) | Every variable the configuration and the reconciler read, set to `CHANGE-ME` |

The tests are in [`.devtools/keycloak-config/`](../../.devtools/keycloak-config/README.md).

## Run

Node.js 22 and network access to Keycloak's admin API are needed. Nothing is installed: the
reconciler uses Node's standard library only.

```sh
set -a; . ./my-keycloak.env; set +a     # a filled-in copy of example.env, kept out of Git
node deploy/keycloak/reconcile.mjs --check   # report what an apply would change; writes nothing
node deploy/keycloak/reconcile.mjs           # apply, then read back and check again
```

The output is one JSON report on stdout. Progress lines go to stderr, with secrets replaced by
`***`.

| Exit | Meaning |
|---|---|
| 0 | The realm matches the configuration (after an apply, the read-back pass found nothing) |
| 1 | The configuration was refused before any write (unset variable, `CHANGE-ME`, unknown key), or Keycloak refused a write; the report names the call |
| 2 | `--check` found drift |
| 3 | An apply finished but the read-back still differs; the report lists what was not applied |
| 4 | Refused before any write: an unowned object holds a declared name, the Keycloak version differs from the pin, or the adapter recipe lists a scope the realm forbids or drops a slot that a client holds |

Every run starts with a check pass, so a refusal with code 4 writes nothing. `--adopt` takes
over an unowned object that holds a declared name, which is how a realm configured by hand is
brought under the configuration.

## What the reconciler changes, and what it never touches

It manages the objects `realm.json` declares and stamps each one as its own:
`victual.owner = victual-realm-config` and `victual.config-version` in the attributes of
clients, client scopes and roles; `victual.owner` in an identity provider's config and in a
user-profile attribute's annotations; a ` [managed: victual-realm-config]` suffix on a flow's
description. It deletes an owned object the configuration no longer declares. It never deletes
an object it does not own.

It never creates, changes or deletes users, credentials, sessions, groups or group membership.
Reapplying the configuration therefore keeps every user and credential created after
installation (issue 1139). Plan 43's cases U5, D4 and P1 test this.

Some rules apply to objects nobody owns, because the configuration states them realm-wide:

- `forbiddenClientScopes`: no client holds `offline_access`, built-in clients included
  (ADR-0058 decision 6). Keycloak answers 403 to any change of `realm-management` and
  `security-admin-console`, so those two are listed in `forbiddenClientScopesExempt` with the
  reason. Offline tokens stay refused at the admin console because no user holds the
  `offline_access` role (case N2c).
- `defaultRoles.absent` and `realmDefaultClientScopes.absent`: `offline_access` is removed
  from the default roles and the realm's default client scopes.
- `flowBindings` and `clientRegistrationPolicies`: the realm's flow bindings and the two
  anonymous registration policies Keycloak creates are set to the declared values.

The grant-scope slots and the clients the registration adapter registers are stamped
`victual.owner = victual-registration-adapter` and reconciled to the pinned recipe by
`adapter.mjs`. The realm reconciler leaves the slots out of the sidecar's scope list when it
compares it. The next section describes both.

A secret Keycloak masks on read (an identity provider's client secret) is compared through a
SHA-256 digest stored beside it. Client secrets are compared through the admin API's
client-secret endpoint.

## Registration adapter

Victual registers MCP clients with the credential `victual-registration-adapter`. The credential
holds Keycloak's `create-client` role and nothing else (ADR-0055 question 32). It cannot read or
change any client, scope, user or realm setting, its own registrations included (case G4). It
calls Keycloak's registration endpoint, where three controls apply:

- **Scopes and mappers.** The registration policy "Allowed Client Scopes" admits only the scopes
  in `adapter-recipe.json`, which the reconciler writes there. No protocol mapper is allowed, so a
  client cannot carry a forged claim (case G5).
- **Client settings.** The client policy `victual-registration-adapter` forces consent and PKCE,
  turns off full scope and the password and implicit grants, and refuses a redirect that is not
  HTTPS or loopback. It applies to the service account through the realm role `victual-registrar`,
  which grants nothing. `victual-registration-token` applies the same limits to later changes made
  with a registration token (cases G6, G7).
- **Slots.** The reconciler creates the grant scopes `victual-grant:slot-01` to
  `victual-grant:slot-32` and links them to the sidecar. A client holds one slot, and the
  `victual_client` claim in an exchanged token names it.

Victual's own adapter is `services/OAuth/KeycloakClients.php` and `ClientRegistrations.php`
(plan 47 piece 5). `adapter.mjs` is the reference for it. Both:

- store each client's id, slot and registration token. Keycloak returns the token once, and only
  the token can delete the client (case G10);
- allow one client per slot. Keycloak does not enforce this;
- leave a freed slot unused for the recipe's `slotQuarantineSeconds`, and refuse a registration
  when no slot is free (cases G12, G13).

If Keycloak may have created a client but Victual could not save its registration token,
Victual holds the slot and refuses tokens for it. After one hour, registration requests
can check whether the client still exists. If it does, find the client ID in the failure
log and delete that client in Keycloak. A later registration verifies removal before
starting the slot's quarantine.

The reconciler refuses duplicate slot assignments and lists the client IDs. Compare those
IDs with the live registration in `oauth_clients` before removing an orphan in Keycloak.

To allow more registrations, raise `slots` in the recipe and in `KeycloakClients.php`, which a test
compares, and apply. An installation cannot change it by itself. Lowering it is refused while a
client holds a slot that would go (case G9).

Clients find Victual's endpoint through Keycloak's discovery document. That needs a server option,
which `realm.json` cannot set and which applies to every realm on the server. The manual's
[configuration page](../../docs/manual/configuration.md#oauth-registration) describes it.

## Disable revoked workloads

Victual checks the local credential on every request. Revoking the credential or
its service account stops access immediately. To stop token issuance as well,
configure the optional worker below. It handles Kubernetes workloads with a
dedicated client, a projected assertion and no interactive grants.

1. Apply `realm.json` with the correct `VICTUAL_NAMESPACE`. The label worker
   and renderer receive a Boolean `victual_service` access token claim. The
   reconciler preserves their disabled state. The separate client
   `victual-workload-disabler` accepts only its own service account assertion.
   It has no realm management roles and no Victual API audience.
   Configuration version 9 assigns the built-in `kc-admin-api` scope to the
   disabler and the session poller. Keycloak checks this scope and the Admin
   REST audience before checking the client's permissions.
2. In the Victual realm, enable
   [fine-grained admin permissions](https://www.keycloak.org/docs/latest/server_admin/index.html#_fine_grain_permissions).
   Create a user policy that selects only the service account user of
   `victual-workload-disabler`. Attach it to a Clients permission for **view**
   and **manage** on the specific workload clients. Do not select all clients
   or grant `manage-clients`. Keep the web, registration and login clients
   outside the permission. Keycloak permits other changes to those selected
   clients under **manage**, so keep the projected token in the worker pod.
3. Bind each workload on the Services page. Copy its client ID, internal client
   UUID and service account user ID into the
   [Helm target list](../helm/victual/README.md#disable-revoked-workloads-in-keycloak).
   The configured discovery address must reach the same realm's token and admin
   endpoints. Use TLS or a protected internal network. Enable the job.
4. Test with a disposable workload. Revoke it in Victual. Verify that its current
   token loses access, the next job succeeds, and Keycloak shows the client
   disabled. Verify that an unrelated client remains enabled. A new client with
   the same name has a different UUID and needs a new binding and target.

The job checks the deployment list once a minute. It matches the issuer, client
and subject to a local revocation before contacting Keycloak. It checks the
client UUID, authentication settings and service account subject, sends only
`{"enabled":false}` and reads the client back. A failed job leaves revocation
in force. Later runs retry from the same database rows, including after an
outage. Monitor failed Jobs. For a client outside the list, disable it manually.

## Consent screen

Every MCP client requires consent, so Keycloak asks the user before it grants a client a scope
that is shown on the consent screen. ADR-0055 decision 5 and question 31 use Keycloak's own
screen, where the user accepts or refuses the request as a whole. Two keys of a `clientScopes`
entry in `realm.json` control it:

| Key | Keycloak attribute | Default |
|---|---|---|
| `displayOnConsentScreen` | `display.on.consent.screen` | `false`: the scope is hidden |
| `consentScreenText` | `consent.screen.text` | None; required when the scope is shown, refused when it is hidden |

The bundles are shown:

| Scope | Text |
|---|---|
| `victual:read.base` | View the household data you can see in Victual, such as stock, lists and recipes, but not your medication records |
| `victual:read.medications` | View the medication records you can see in Victual, such as presets and refill dates |
| `victual:read.all` | View all the household data you can see in Victual, including your medication records |
| `victual:shopping` | Add, change and remove shopping lists and their items |
| `victual:stock` | Record stock purchases, consumption, openings, transfers and counts, undo them, and change due dates |
| `victual:catalog` | Create and edit master data, such as products and locations |

The audience scopes and `victual-groups` are hidden, and `adapter.mjs` hides every
`victual-grant:*` scope. Keycloak grants a hidden scope without asking. A new scope that gives a
client access to anything must therefore be shown.

Keycloak lists only what the user has not yet approved for that client. The first consent also
lists "Email address" and "User profile", which are Keycloak's own scopes. A later request for a
write bundle shows a screen that names the bundle, even when the user is already logged in.

Applying configuration version 3 or later to a realm at version 2 updates the scopes in place. A user who
connected a client before the upgrade is asked to approve its bundles at the client's next
authorization. Texts and flags changed by hand are reported as drift and repaired.

## Password login

Who may use Keycloak's password form depends on `ENTRA_TENANT_ID`, the variable that configures
the upstream identity provider (ADR-0067 decision 7):

| `ENTRA_TENANT_ID` | Password form (`victual-browser`) | Password grant (`victual-direct-grant`) |
|---|---|---|
| Unset or empty | Every enabled account that has a password | Accounts with the realm role `victual-local-login` |
| Set | Accounts with the realm role `victual-local-login` | The same |

A conditional subflow denies an account without the role after its password is checked. In the
browser flow that subflow carries `"$when": "ENTRA_TENANT_ID"`. The password grant stays limited
in both settings, because Keycloak's built-in `admin-cli` client has the grant on in every realm.
Every Victual client has the grant off.

Points for the operator:

- **Set the variable on every run.** Without it, the reconciler deletes the Entra ID provider and
  opens the form. `--check` names both changes and writes nothing (case W5).
- **Only this variable counts.** An identity provider added by hand does not limit the form.
- **Sessions outlive the switch.** A Keycloak session that a password opened before the upstream
  was configured keeps working (case W3), for at most the 8-hour session maximum. End those
  sessions in Keycloak's admin console if that is too long.

### Lockout and password policy

These protect every account that can use the form, and the realm states each value:

| Setting | Value |
|---|---|
| Failures before lockout (`failureFactor`) | 10 |
| Lockout time (`waitIncrementSeconds`, `maxFailureWaitSeconds`, strategy `MULTIPLE`) | Starts at 60 seconds and grows with further failures, up to 15 minutes. Never permanent |
| Failure count reset (`maxDeltaTimeSeconds`) | 12 hours after the last failure |
| Two failures within one second (`quickLoginCheckMilliSeconds`, `minimumQuickLoginWaitSeconds`) | 60-second lockout |
| Password policy (`passwordPolicy`) | At least 15 characters; not the username or the email address |

The lockout values are Keycloak's defaults except `failureFactor`, whose default is 30. Anyone who knows a username can
keep that account locked out by sending wrong passwords.

The 15-character minimum follows NIST SP 800-63B-4 for a password used without a second factor.
The policy applies when a password is set. An older, shorter password keeps working (case N3a).

Keycloak cannot enforce the rest by configuration:

- Which account is a recovery account is the role assignment, made by hand. Any principal
  holding `manage-users` can grant the role or set a password. The SCIM sender and the session
  poller hold `manage-users`, so their credentials can create a break-glass account.
  Keycloak's fine-grained admin permissions might narrow this; that is untested.
- With an upstream configured, the password of an ordinary account is still verified, and failures
  still count towards lockout, before the account is denied (case N3f).
- Victual's own rule is Victual code, and Keycloak has no part in it. Once an administrator requires
  Keycloak, a Victual password logs in only the bootstrap administrator and `ADMIN` accounts
  ([manual](../../docs/manual/operator/roles-permissions.md#keycloak-required)).

## Decisions the configuration does not make

- **Back-channel logout** (ADR-0058 open question 4) is not configured: Victual's client
  declares an empty `backchannel.logout.url`, so a URL set by hand is reported as drift and
  removed. Victual has no endpoint for it. Logging out of a Victual session that
  Keycloak opened does end the Keycloak session, through the browser.
- **The upstream claim that keys the federated identity** (ADR-0058 open question 1): the Entra
  ID template keeps Keycloak's default, the OIDC `sub` claim.
- **Offline tokens for a device-flow client** (ADR-0058 open question 3): refused for every
  client.
- **Leaf scopes** (ADR-0055 decision 5): only the bundles are declared. The leaf list
  depends on ADR-0057's catalog ([plan 42](../../docs/plans/landed/42-permission-catalog.md)).

## Run it from the Helm chart

The chart runs the reconciler as an opt-in hook Job, `victual-keycloak-setup`, from the
`victual-keycloak-setup` image. The image holds this directory's reconciler, realm configuration
and recipe, on the MCP sidecar's Node. The Job is off by default. Turn it on for the one
`helm install` or `helm upgrade` that should apply the realm:

1. Create the two Secrets in the release's namespace. The chart renders neither:

   ```sh
   kubectl -n victual create secret generic victual-keycloak-admin \
     --from-literal=KEYCLOAK_ADMIN_CLIENT_ID=... --from-literal=KEYCLOAK_ADMIN_CLIENT_SECRET=...
   kubectl -n victual create secret generic victual-keycloak-realm \
     --from-literal=VICTUAL_CLIENT_SECRET=... --from-literal=SCIM_CLIENT_SECRET=... \
     --from-literal=VICTUAL_REGISTRATION_KEY="$(openssl rand -hex 32)"
   ```

   If you supply `KEYCLOAK_ADMIN_CLIENT_ID`, assign the built-in `kc-admin-api`
   scope as a default on that client in its authentication realm before running
   the Job. Without it, [Keycloak refuses Admin REST requests](https://www.keycloak.org/docs/latest/upgrading/index.html)
   with HTTP 401 even when the client has the required roles.

   The admin Secret may hold `KEYCLOAK_ADMIN_USERNAME` and `KEYCLOAK_ADMIN_PASSWORD` instead.
   `VICTUAL_REGISTRATION_KEY` is for Victual itself, which lets apps register when it is there.
   Add `ENTRA_CLIENT_SECRET` to the realm Secret when `keycloakSetup.entra.tenantId` is set.
2. Set `keycloakSetup.enabled: true`, with `url`, `redirectUri` (Victual's address and
   `/oauth/callback`) and `kubernetesIssuer`, and `mcpAudience` unless the sidecar's Ingress is on. `values.yaml` documents each field and its
   default. Run `helm upgrade --install`.
3. The Job runs after the release's resources are applied. A refusal or a failed apply fails the
   helm command; `kubectl logs job/victual-keycloak-setup` is the report.
4. Set `keycloakSetup.enabled: false` again and delete `victual-keycloak-admin`, so that no
   admin credential stays in the namespace (ADR-0058 decision 8).

`keycloakSetup.checkOnly: true` runs `--check` instead: it writes nothing, and fails the helm
command when the realm has drifted.

The Job applies the realm to whatever Keycloak `url` names: one you already run, or the one the
next section installs. Plan 43's
[Executed](../../docs/plans/43-keycloak-realm-configuration.md#executed) section records what
was verified and what remains.

## Run Keycloak in the cluster

If you have no Keycloak, the chart in [`deploy/helm/keycloak/`](../helm/keycloak/) runs one beside
Victual ([ADR-0068](../../docs/adr/0068-keycloak-is-a-supporting-service-beside-the-victual-chart.md)):
two pods that share a PostgreSQL database and hold no volume. It is a Helm release of its own, so
upgrading Victual does not touch it. If you already run Keycloak, skip this section.

The chart runs `ghcr.io/datagen24/victual-keycloak`, which is Keycloak built for PostgreSQL
([`nix/keycloak.nix`](../../nix/keycloak.nix)), for amd64 and arm64. Its tag is the chart's version. The
first Victual release after 0.5.5 publishes both. Until then, build the image with
`nix build .#image-keycloak` and push it to a registry of your own. `deploy/kind/up.sh all-in-one` runs
everything below on a local kind cluster.

1. **Create the database**, with a role that can use nothing else. The header of
   [`keycloak.sql`](../postgres/keycloak.sql) shows how to give it the password. Put the same
   password in a Secret:

   ```sh
   kubectl -n victual create secret generic keycloak-db \
     --from-literal=KC_DB_USERNAME=keycloak --from-literal=KC_DB_PASSWORD=...
   ```

2. **Create the two Secrets of the previous section**, with `KEYCLOAK_ADMIN_USERNAME` and
   `KEYCLOAK_ADMIN_PASSWORD` in `victual-keycloak-admin`. Keycloak creates its first administrator
   from them.
3. **Install Keycloak** with your copy of
   [`values.example.yaml`](../helm/keycloak/values.example.yaml), and wait until it is ready:

   ```sh
   helm upgrade --install keycloak deploy/helm/keycloak -f my-keycloak.yaml -n victual --wait --timeout 10m
   ```

4. **Install or upgrade Victual** with these values added to its own. Use Victual's public
   address for `baseUrl` and the sidecar's public MCP endpoint for `mcpAudience`. If the chart
   manages the sidecar's Ingress, you can omit `mcpAudience` and let the chart derive it from
   the Ingress host.

   ```yaml
   baseUrl: https://victual.example.com
   settings:
     OAUTH_ISSUER: https://auth.example.com/realms/victual
     OAUTH_API_AUDIENCE: https://victual.example.com/api
     # Optional: keeps Victual's own requests to Keycloak inside the cluster
     OAUTH_DISCOVERY_URL: http://keycloak:8080/realms/victual/.well-known/openid-configuration
   keycloakSetup:
     enabled: true
     url: https://auth.example.com
     adminUrl: http://keycloak:8080
     redirectUri: https://victual.example.com/oauth/callback
     mcpAudience: https://mcp.example.com/mcp
     kubernetesIssuer: https://kubernetes.default.svc.cluster.local
   ```

5. **Turn `keycloakSetup.enabled` off again and delete `victual-keycloak-admin`.** The pods start
   without it. Keep the password somewhere safe: it is Keycloak's administrator.

People need an account in the realm. The Ingress does not publish the admin console, so reach it
through a port-forward. Set `adminUrl: http://localhost:8180` in the Keycloak values, run
`kubectl -n victual port-forward svc/keycloak 8180:8080` and open `http://localhost:8180/admin`.

### Upgrade Keycloak

Keycloak 26.8.4 includes [authentication and consent fixes](https://github.com/keycloak/keycloak/releases/tag/26.8.4).
Its OpenTelemetry library still has a [trace header parsing issue](https://github.com/advisories/GHSA-ccrj-gw8r-854m).
The Victual image disables the OpenTelemetry feature at build time. If you run your own Keycloak,
keep tracing off until its OpenTelemetry Java API is at least 1.67.0.

The realm configuration is pinned to one Keycloak version, and the reconciler refuses another. A
release that raises it raises the chart's version too. Back up the database, upgrade the `keycloak`
release, and run the realm setup from the Victual release that names the new version. The two pods
stop together before the new ones start, because two versions must not share a cluster. Signing in
and refreshing fail meanwhile, for about 20 seconds when only the configuration changed. Tokens that
were already issued go on working.

### Back up and restore Keycloak's database

Accounts, passwords, sessions, consents, registered apps and Keycloak's signing keys are in its
database and nowhere else. The realm configuration in this directory restores none of them. A dump
therefore holds everything needed to impersonate any user, so protect it like a password.

Take the dump while Keycloak runs:

```sh
pg_dump -Fc -d "postgresql://<superuser>@<host>/keycloak" -f keycloak.dump
```

Take one of Victual's database at about the same time. Victual keeps the list of registered apps and
linked accounts, and Keycloak keeps the clients and accounts themselves. After restoring only one of
the two, apps that registered in between have to be connected again.

To restore:

```sh
kubectl -n victual scale deployment/keycloak --replicas=0
kubectl -n victual wait --for=delete pod -l app.kubernetes.io/name=keycloak --timeout=90s
# FORCE ends connections that a lost pod left open
psql "postgresql://<superuser>@<host>/postgres" -c 'DROP DATABASE keycloak WITH (FORCE)'
# keycloak.sql creates it again; see its header for the password
psql -v ON_ERROR_STOP=1 -f deploy/postgres/keycloak.sql "postgresql://<superuser>@<host>/postgres"
pg_restore --exit-on-error -d "postgresql://<superuser>@<host>/keycloak" keycloak.dump
kubectl -n victual scale deployment/keycloak --replicas=2
```

**Rehearse this before you rely on it**, against a second database and with the dump you really
take.

### When a pod is lost

| What happens | What users see |
|---|---|
| One pod crashes or is replaced | Nothing. The other finishes logins that were under way |
| One pod's node loses power or network | Up to about 50 seconds in which signing in and refreshing can fail. No app has to be connected again |
| Both pods crash at once, as after a power cut | No sign-in for about a minute. Apps stay connected. A login that was under way starts again |

After both crashed at once, the pods can start as two separate clusters. Keycloak notices, takes one
of them out of service and joins them within about two minutes. From then on, they notice a crash as
late as a lost node. Restart them once to end that:

```sh
kubectl -n victual rollout restart deployment/keycloak
```
