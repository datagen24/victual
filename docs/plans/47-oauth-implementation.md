# 47. OAuth access tokens from Keycloak: implementation

Build what
[ADR-0055](../adr/0055-api-and-mcp-callers-present-oauth-access-tokens-from-a-swappable-authorization-server.md)
decided: `/api` and the MCP sidecar accept Keycloak access tokens beside today's static keys.
This plan orders the work, ties each piece to the record's gates A to H, and lists what the
source and the accepted records do not yet settle.

The maintainer answered all seven open questions on 2026-12-28. Victual implements
pieces 1 to 8 with realm configuration version 8 ([plan 43](43-keycloak-realm-configuration.md)). The plan accepts and amends no record. It claims migrations 0323, 0325, 0327 to 0329 and 0331. The [plan index](README.md) owns delivery status.

**Tracking:** [issue 770](https://github.com/datagen24/victual/issues/770) (tokens) and
[issue 771](https://github.com/datagen24/victual/issues/771) (sign-in).

**Depends on:** ADR-0055, accepted 2026-12-28;
[ADR-0044](../adr/0044-api-keys-carry-a-subset-of-their-owners-permissions.md) and
[plan 37](landed/37-api-key-scoped-permissions.md) for the shared permission ceiling;
[plan 42](landed/42-permission-catalog.md) for the leaves behind each scope;
[plan 43](43-keycloak-realm-configuration.md) for the realm;
[plan 44](44-keycloak-licence-and-image.md) for the image. Pieces 2, 3 and 8 also need
[ADR-0067](../adr/0067-victual-signs-people-in-through-keycloak-and-links-accounts-explicitly.md),
and piece 6 needs
[ADR-0068](../adr/0068-keycloak-is-a-supporting-service-beside-the-victual-chart.md). Both were
accepted 2026-12-28.

## Problem and outcome

An MCP client or script reaches Victual today with a long-lived static key that somebody
copied by hand. The key has no consent step, no short lifetime and no standard way to ask for more
access.

After the first OAuth release:

- A household member adds Victual to Claude Code by URL, signs in at Keycloak, and approves
  the bundles the client asked for. No key is copied.
- The member sees that client on a page in Victual and can cut it off.
- Every login, session and key that worked before the upgrade still works. An install that
  configures no issuer sees no change.

## Current state

Read from `master` at `f0269b26` on 2026-12-28.

| Fact | Evidence | Consequence |
|---|---|---|
| Authentication is a list of `Authenticator` objects chosen by `VICTUAL_AUTH_CLASS` | `middleware/Auth/BaseAuthMiddleware.php`, `DefaultAuthMiddleware.php` | A token authenticator joins the list for API routes. |
| A refused API request gets a bare `401` | `BaseAuthMiddleware.php` | Clients need the `WWW-Authenticate` challenge. |
| Permissions resolve in `User::GetPermissions()` and `ResolvedPermissionNames()`, with no ceiling for the credential | `controllers/Users/User.php`; plan 37 is not built | The ceiling path is new work, shared with plan 37. |
| PHP keeps nothing between requests: `php-fpm` runs, and the image has no APCu | `nix/php.nix` | ADR-0055 decision 3's in-process key cache cannot work in Victual as worded (question 3). |
| `users` has no disabled flag | `db/pgsql/baseline/01_tables.sql`, migration 0265 | Gate A tests a "disabled user", which Victual cannot represent (question 4). |
| nginx refuses every path that contains `/.` | `nix/runtime/nginx-conf.nix` | `/.well-known/oauth-protected-resource` needs its own location. |
| CORS allows `Content-Type`, `Idempotency-Key` and the API key header | `middleware/CorsMiddleware.php` | A browser client on another origin cannot send `Authorization`. |
| The sidecar removes write tools from `tools/list` when the credential is read-only | `mcp/src/server.ts` (`visibleTools`) | A client with a read token never sees a write tool, so it never asks for more access. |
| The sidecar resolves a credential synchronously, from a header | `mcp/src/auth/resolver.ts` | The resolver becomes asynchronous. Its seam stays where ADR-0052 decision 8 put it. |
| No workload has a ServiceAccount of its own or a projected token | `deploy/helm/victual/templates/` | The realm expects `victual` and `victual-mcp` service accounts, so the chart must create them. |
| Registered clients get the MCP audience only, with consent | `deploy/keycloak/adapter-recipe.json` | No client can obtain an `/api` token for a user directly (question 6). |
| The realm's password form admits every account when no upstream is configured, and only `victual-local-login` accounts when one is | `deploy/keycloak/realm.json` version 5; harness cases N3a, W1, W2 | Done 2026-12-28 for ADR-0067 decision 7. Before version 5, an ordinary member could not sign in to Keycloak without an upstream. |
| No PHP or sidecar dependency validates a JWT | `composer.json`, `mcp/package.json` | Each side needs one library (question 5). |

## Scope

The first OAuth release covers ADR-0055 decision 9's phase 1, tokens beside keys, for MCP
clients. It uses Keycloak's own accounts or an identity a person has linked.

Not in the first release:

- Phase 2 (no new keys) and phase 3 (keys retire). Each needs decision 9's migration
  conditions, and phase 3 also needs question 6's answer.
- Upstream sign-in, SCIM, group mapping and the session poller (gate G, ADR-0058).
- Remote connectors such as claude.ai (gate H, ADR-0052 stage 3).
- Automatic Keycloak device pairing. [Plan 42 piece 12](landed/42-permission-catalog.md#piece-12-implementation)
  covers label service accounts, their existing keys and manually bound Keycloak clients.
- Leaf scopes for interactive clients, which ADR-0055 decision 5 defers.

## Design

### Configuration

Victual and the sidecar each read the issuer URL, their own audience and an optional discovery
URL. An empty issuer means Classic mode, with every new route answering `404`. A
configuration whose discovery metadata names another issuer is refused.

### Tables

Piece 1 adds four tables. Migration numbers are claimed in
[RESERVATIONS.md](../../migrations/RESERVATIONS.md) by the pull request that adds them.

| Table | Holds | Notes |
|---|---|---|
| Identity links | `(issuer, subject)` to `users.id`, unique; who created the link, and when | ADR-0055 decision 4. Email is never read. |
| OAuth clients | Client id, slot, name, redirect URIs, registered scopes, registration token, created, first used, freed | One row per registration. A partial unique index allows one live client per slot. |
| OAuth grants | Client, user, scope ceiling, first and last used, revoked | One row per client and user, because two household members can use one registered client. |
| Signing keys | Issuer, key set, fetched at, attempted at | A cache; question 3. |

The grant row is the one the Proposed
[ADR-0063](../adr/0063-a-transactions-principal-is-established-once-through-gated-database-entry-points.md)
passes to `establish_token(grant_id, scopes)`: it holds a stored ceiling, and scopes only
narrow it. The generic objects API exposes none of the four tables.

A first accepted token creates its grant row. Keycloak holds the consent, so Victual learns of a
grant only from a token. The ceiling starts as the client's registered scopes. The owner can lower
it, and a token's scopes narrow it further on each request.

### Token checks on `/api`

A request with `Authorization: Bearer` is decided by that token alone. A bad token is a `401`,
never a fall back to a cookie or a key. A request carrying both a token and a key is refused.

Delegated tokens follow all six steps. Workload tokens follow steps 1–3 and then
use the [service credential checks](#scopes-and-the-permission-catalog).

1. The algorithm is on a fixed list, and the signature verifies against the issuer's keys.
   The algorithm is never taken from the token.
2. `iss` equals the pinned issuer, and `aud` contains `/api`'s canonical URI.
3. `exp` is present and `exp` and `nbf` hold within 60 seconds. The library this plan
   recommends does not refuse a missing `exp`, so Victual checks for it.
4. `(issuer, subject)` has a link to a user who exists and is not disabled.
5. The client resolves to a grant that is not revoked. For an exchanged token, `azp` is the
   sidecar and the `victual_client` claim names a slot, which names the client. A slot with no
   live client is refused.
6. The scopes expand to permissions, which are intersected with the grant's ceiling and the
   user's own permissions through the shared ceiling path.

Step 5 reads the grant for its ceiling, so refusing a revoked one costs nothing extra. That
delivers the immediate check of ADR-0055 decision 6.
[Issue 1141](https://github.com/datagen24/victual/issues/1141) keeps the housekeeping job that
detects revocations made in Keycloak, and still blocks no release.

A missing or bad token gets the `401` challenge, and a scope failure gets `403` with
`insufficient_scope` and the scopes needed. A permission the user does not hold stays an ordinary
`403`, because asking for more scope would not help. Protected-resource metadata is
served at the RFC 9728 path for the resource (`/.well-known/oauth-protected-resource/api`) and
at the root path ADR-0055 names.

A delegated token with no write scope counts as read-only for `ReadOnlyKeyRefusal`, as decision 5
requires.

### Scopes and the permission catalog

ADR-0057 decision 9 defines a bundle scope as a named set of leaves.
`OAuthScopes` lists the permissions each scope covers. The tests compare
the list with `permission_hierarchy`.

Plan 42 piece 3 limits `victual:catalog` to the create and update permissions of the twelve
resources in the object write table. The token cannot delete master data. The first release
issues delegated `/api` tokens only to the sidecar. Direct clients remain separate work (question 6).

Plan 42 piece 4 gives `victual:shopping` the create, update and delete permissions for
lists and items. `victual:stock` covers the five booking actions, due dates and undo.

For `PUT /api/stock/entry/{entryId}`, a token may supply only `best_before_date` and
the unchanged `amount`. Victual checks the amount after locking the entry. An intervening
booking that changed the amount causes a refusal, so the client must read the entry again.

A booking or correction needs `victual:read.base` to return its rows. Undo needs only
`victual:stock`. Neither scope permits thermal printing or product merges.
`STOCK_PURCHASE` and `STOCK_CONSUME` remain the booking actions even though the hierarchy
also puts other permissions below them. The operation list still excludes medication writes.
A catalog edit can trigger automatic shopping list updates only when the token also
covers stock reads and shopping list writes.

Plan 42 piece 5 maps `victual:read.base` and `victual:read.all` to the individual
recipe, meal plan, chore, task, battery and equipment reads. No scope allows copying
a recipe, assigning chores or merging chores.

On file routes, piece 6 gives both read scopes access to product pictures,
recipe pictures and equipment manuals when the user holds the corresponding
read permission. Userfield files still require access to every owning record.
No scope grants access to other users' pictures or permits uploads or deletions.

On label routes, piece 7 limits both read scopes to the resource permissions
needed to resolve a label or read its context. No scope grants label
administration or printing rights.

Plan 42 piece 8 limits OAuth to the permissions each scope names. The stock booking
actions no longer give a token the medication permissions below them in the hierarchy.

For `GET /api/system/info`, piece 10 limits `victual:read.base` and `victual:read.all`
to the Victual version, migration number, client and stock booking capability. No OAuth
scope grants access to the four environment fields, even if the owner holds
`SYSTEM_INFO_READ` through a direct grant or `ADMIN`.

Plan 42 piece 11 adds group roles to the user's effective permissions. Every request
still intersects those permissions with the token's scopes. No scope allows group
reads, changes or access previews. The preview counts a grant when a changed permission
falls within its used scopes and current ceiling, including file reads that apply only
on file routes.

Plan 42 piece 12 keeps service accounts separate from user grants. No delegated
scope allows service administration or access to the credential inventory.
A signed workload token must carry Boolean `victual_service: true`. After the common
token checks, Victual matches the issuer, `azp` and `sub` to an active credential.
It rejects a workload token with an `act` or `victual_client` claim or a scope
beginning with `victual:` or `victual-grant:`. The assigned package supplies the
permissions.

Label credentials permit only the assigned worker's label operations.
`OAuthScopes::AllowsServiceRead` limits other workloads to `GET` and `HEAD` on the
collection and item routes for [ten object types](../manual/operator/roles-permissions.md#bind-a-keycloak-workload).
The entity's read permission must also be in the package. A change of version
or local revocation takes effect on the next request.

Plan 42 piece 13 excludes `GET /api/permission-sources/{kind}/{id}` from all
OAuth scopes. The administrative report intersects the scopes the app used
with its grant ceiling and compares the resulting permissions to the owner's
current access. It lists file reads that apply only on file routes. A scope alone
cannot grant a permission the owner lacks.

Plan 42 piece 14 checks the owner's permissions on household reads before
returning `insufficient_scope`. A missing permission gives an ordinary `403`.
No scope grants account or role administration.

### The sidecar

The resolver keeps its static-key branch unchanged and adds a token branch:

1. Validate the inbound token against the MCP audience, with the same checks as steps 1 to 3
   above.
2. Exchange it at Keycloak, authenticating with the pod's projected service-account token and
   naming `/api` in `audience`.
3. Check the returned token: audience, subject, `azp`, and no scope beyond the inbound token's
   after expansion.
4. Cache it in memory by a hash of the inbound token until it expires. Never forward or log
   the inbound token.

Two changes make step-up work. `tools/list` for a token lists the tools the user could reach
with more scope, so `GET /api/user/capabilities` gains a field for the permissions the user
holds. The sidecar compares a called tool with the token's scopes before it dispatches the call, and
answers with an HTTP `403` and `insufficient_scope`. Returned as a tool error, the refusal would not
start a step-up. The acceptance spike used a stub server, so it did not show this problem.

`docs/mcp-interface-spec.md` section 4 is amended in the same pull request.

### Registration

Victual serves a public registration endpoint outside `/api`, following RFC 7591.
`deploy/keycloak/adapter.mjs` is the reference for what the PHP adapter does.

- **Requests.** Public clients only, HTTPS or loopback redirect URIs, and known scopes. A refused
  request never reaches Keycloak.
- **Slots.** Claimed by an insert under the partial unique index, so two requests cannot take
  one slot. A freed slot waits out the recipe's 360 seconds.
- **Limits.** Proposed: 10 registrations an hour for the install, and removal of a client not
  used within an hour. The limit is per install because the application sees only the proxy's
  address, as `LoginThrottleService` records. Unused registrations then hold at most 20 of the
  32 slots, counting the quarantine. A stranger can still use up the hourly limit, which delays new
  registrations and affects no existing client.
- **Expiry.** Runs at the start of each registration, so it needs no scheduled job. "Used" means
  Victual accepted a token for the client.
- **Partial failure.** Victual reserves the slot before calling Keycloak. A definite refusal
  starts quarantine. If the outcome is uncertain, the slot stays reserved and cannot authorize
  requests. Cleanup checks that the client is gone before releasing the slot. The realm
  reconciler refuses duplicate slot assignments.
- **Registration token.** A copy can change that client's redirect URI, within the realm's
  policies. It is stored encrypted (question 7).

Keycloak must advertise this endpoint, which takes a server option that applies to every realm on
that server. The operator documentation for an existing Keycloak must say so.

A "Connected apps" page lists the signed-in user's grants, with scopes and last use, and
revokes one. Revoking marks the grant row first, then removes the client in Keycloak when no
other user has a live grant for it. The page shows which other grants end with it (ADR-0055
question 19).

### Linking and sign-in

A signed-in user starts a link from their account page and confirms their password (ADR-0067
question 1). Victual runs the authorization code flow
with PKCE, checks `state`, `nonce` and the ID token, and stores the subject against the user who
started it. The login password, the session and the permissions are untouched. An identity already
linked to another user is refused.

That is enough for phase 1. Browser login through Keycloak and limits on local passwords are piece
8, under ADR-0067.

### Keycloak in the deployment

Keycloak runs as two pods on its own PostgreSQL database and role, from the Nix image plan 44
reviewed. The chart gives the application and the sidecar their own service accounts and a
600-second projected token whose audience is Keycloak. The existing `keycloakSetup` Job applies the
realm. Keycloak has its own chart beside Victual's, under ADR-0068.

An install without Kubernetes has no projected token, so the first release supports OAuth on
Kubernetes only. Podman and compose installs stay in Classic mode.

## Pieces

Each piece is one or more pull requests. Pieces 1 to 5 merge without effect while no issuer is
configured.

| # | Piece | Depends on | Gate |
|---|---|---|---|
| 1 | The four tables, the disabled-user flag, and the credential ceiling in `User` shared with plan 37 | ADR-0067 for the flag | None; plan 37's tests cover the ceiling |
| 2 | Token checks on `/api`, the challenge and metadata routes, the nginx location, CORS, the capabilities field, and the audit row for a token's first use | 1; ADR-0067 for the audit row | A, `/api` half |
| 3 | The linking flow and its account page, and the realm version that opens the password form when there is no upstream | 1, 2; ADR-0067 | B |
| 4 | The sidecar's token branch, metadata and step-up, with its service account in the chart | 2 | A, sidecar half; C |
| 5 | The registration endpoint, slots, limits, expiry and the "Connected apps" page | 1, 2 | D |
| 6 | Keycloak's own chart and the all-in-one pair of values files | ADR-0068 | E |
| 7 | The Keycloak image in the flake and release workflow, with plan 44's licence texts and source for all seven images | Plan 44 | F |
| 8 | Browser login through Keycloak, local-password limits and recovery behaviour | 3; ADR-0067 | B, extended |

ADR-0067 and ADR-0068 were accepted 2026-12-28, so pieces 1, 6 and 7 can start now. The release that first offers OAuth needs 1 to 5 and gates A to D. It can ship before 6 and 7, for an operator who already runs Keycloak. The
all-in-one setup needs both.

Later work, each with its own plan or issue: phases 2 and 3, direct `/api` clients (question 6),
the housekeeping job (issue 1141), and gates G and H.

### Piece 1 progress

Piece 1 is several pull requests.

| Part | State |
|---|---|
| The credential ceiling: `User::LimitCredentialTo()`, which only narrows and which several limits intersect | Built, 2026-12-28. Nothing calls it yet, so no request changes. |
| `users.disabled_at`, enforced for every credential (ADR-0067 decision 6) | Built, 2026-12-28, as migration 0323. `users.password_unusable` was added for the rule about the last administrator, because a hash of random bytes looks like any other. |
| The four tables | Built, 2026-12-28, as migration 0325. No code uses them yet. The signing-key row also records the last fetch attempt, so that the limit of one refetch a minute holds while Keycloak is unreachable. |

### Piece 2 progress

Piece 2 is two pull requests.

| Part | State |
|---|---|
| Token checks, scopes, the challenge and metadata, the nginx location, CORS and the capabilities field | Built, 2026-12-29. Off while `OAUTH_ISSUER` is empty. |
| The audit table of ADR-0067 decision 8, its permission, and the row for a token's first use | Built, 2026-12-29, as migration 0327. `GET /api/auth-audit` reads it. |

Three things were settled while building the first part:

- **Permissions alone do not contain a token.** Some operations that change data check only a view
  permission (sharing a consumption recipe) or none (user settings, deleting one's own API key).
  `OAuthScopes` therefore also lists the operations a token may use to change something, and
  refuses the rest. A new route that changes data is closed to tokens until it is listed. A new
  read route is not: a token with `victual:read` may use it, subject to the permission its
  controller checks, unless `OAuthScopes` lists it as refused. `HEAD` counts as `GET`.
- **`victual:catalog` does not delete.** The list leaves out `DELETE` for master data, so the scope
  matches its consent text without waiting for plan 42 piece 3.
- **Only the sidecar's tokens are accepted.** `azp` must be `victual-mcp`, as question 6 decided.

### Piece 3 progress

| Part | State |
|---|---|
| The realm version that opens the password form without an upstream | Built, 2026-12-28, as configuration version 5. |
| Linking by the user and by an administrator, unlinking, their audit rows and the account page | Built, 2026-12-29. Migration 0328 adds the table for a link attempt in progress. Off while `OAUTH_ISSUER` is empty. |

Settled while building it:

- **Keycloak always asks for a sign-in.** The request sends `prompt=login`. A household browser
  may still be signed in to Keycloak as someone else, and without it that account would be linked
  with no question asked.
- **The attempt is a database row, one for each browser session.** It holds a hash of the `state`,
  the nonce and the PKCE verifier for 10 minutes, and the first answer uses it up. The importer
  does not copy it.
- **Nobody links their own account by typing a subject.** An administrator goes through Keycloak
  for their own account like everyone else, so a link always shows either control of the Keycloak
  account or another person's decision.
- **Unlinking your own account needs the password.** ADR-0067 decision 2 asks for it to link. A
  borrowed session could otherwise cut off the user's apps.
- **Deleting a user writes no `unlink` row.** The links go with the user.
- **The client secret is optional.** Without `OAUTH_CLIENT_SECRET` only administrators can link.

Evidence for gate B, 2026-12-29:

| Check | Result |
|---|---|
| Permissions are equal before and after linking | `OAuthTest`, `oauth` phase |
| The bootstrap administrator and a second `ADMIN` log in with Keycloak unreachable | `OAuthTest`; also by hand in a browser, with the realm harness's Keycloak 26.8.1 stopped |
| `AuthStackTest` with an issuer configured | Passes, with `VICTUAL_OAUTH_ISSUER` and `VICTUAL_OAUTH_API_AUDIENCE` set for the `authstack` phase |
| Linking, linking again and unlinking against a real Keycloak | By hand in a browser, against Keycloak 26.8.1 with configuration version 5 |

The sidecar's half of gate B came with piece 4.

### Piece 4 progress

| Part | State |
|---|---|
| The token branch, the exchange, the metadata and the step-up answer | Built, 2026-12-29. Off while `OAUTH_ISSUER` is empty. |
| The sidecar's service account and projected token in the chart | Built, 2026-12-29. Rendered only with an issuer and a public address for the sidecar. |

Settled while building it:

- **The cache is also keyed by scope.** ADR-0055 decision 7 has the sidecar request only the scope
  names a call needs, so one user's token can have a few exchanged tokens. Each has its own row in
  the authentication audit.
- **The grant's scope is always requested.** `victual-grant:<slot>` is what puts the
  `victual_client` claim into the exchanged token. The returned claim has to equal the user's.
- **The returned token has to be for `/api` alone.** A second audience is refused, because the
  token could then be used somewhere else.
- **Step-up is asked for only when it would help.** If the user does not hold the permission, the
  call goes on to Victual's own refusal. The sidecar cannot see the grant's ceiling, so a client
  that registered fewer scopes can be asked to log in once and then be refused.
- **The application gets its service account in piece 5.** Nothing uses it before the
  registration endpoint.

Evidence, 2026-12-29:

| Gate | Check | Result |
|---|---|---|
| B | `mcp/tests/tools/server.test.mjs` with an issuer configured | Passes (`server-with-issuer.test.mjs`) |
| C | A stand-in issuer returns a wider token, and ones for another user, grant, audience and client; a recording of the requests to Victual | Each is refused, and no user's token is in the recording (`oauth.test.mjs`) |
| A, C | `.devtools/keycloak-config/sidecar.mjs`: Keycloak 26.8.1 with this realm, Victual from source, and the sidecar as `nix build .#mcp` makes it, on its image's Node | 12 of 12 cases pass |

This run left gate A open. It asks for the images themselves, and this run used the application's
source and the sidecar's package. [Gate A](#gate-a) has the later run.

### Piece 5 progress

| Part | State |
|---|---|
| The registration endpoint `/oauth/register`, with the slots, limits, expiry and encrypted registration tokens | Built, 2026-12-29. Off until `OAUTH_ASSERTION_FILE` and `OAUTH_REGISTRATION_KEY` are set. |
| The "Connected apps" page and its two API routes | Built, 2026-12-29. Migration 0329 adds the scopes a grant has used. |
| The application's service account, projected token and key in the chart | Built, 2026-12-29. Rendered only with an issuer. |

Settled while building it:

- **Every client is registered for all four bundles.** Claude Code registers with
  `victual:read` alone and asks for more later. The registered scopes are the ceiling of its grants,
  so registering only what it named would block every step-up. RFC 7591 lets the server answer with
  other values than the client sent. What a client may do is still decided by its user, on the
  consent screen.
- **The page shows the scopes used so far.** The ceiling is the same for every client, so it
  says nothing. Keycloak holds the consent, and the adapter's credential cannot read it.
- **An answer of 401 does not free a slot.** Keycloak gives it both for a client that is gone and
  for a token it no longer accepts. Victual then registers the same client id again: Keycloak refuses
  an id in use, and otherwise the client was gone and the new one is deleted.
- **No other grant ends with a disconnected one.** The page was to show which do (ADR-0055 question
  19). That question is about ending a provider session, and Victual ends none: it revokes its own
  grant and removes the client. The harness signs two apps in within one session and disconnects
  one, and the other still works and refreshes.
- **An app that was disconnected has to clear its login.** Claude Code otherwise registers with
  the scopes of its last token, which include the old client's grant scope. Keycloak would refuse
  the sign-in, so Victual refuses the registration. Hiding that scope from the token is no way out:
  the realm's downscoping policy lets an exchange ask only for scopes the token lists.
- **A disconnected app can see a failed tool before it is asked to sign in.** The sidecar keeps an
  exchanged token until it expires, at most five minutes. Victual refuses each request made with
  it, so no data is returned, and the sidecar passes that on as the tool's error.
- **The number of slots is fixed in the source.** The image does not hold the recipe, so Victual
  repeats it, and a test compares the two.
- **A user cannot lower a grant's ceiling.** The page lists and disconnects, as the row above says.
- **Keycloak 26.8 logs that the registration endpoint's `default` provider is deprecated.** It
  points to the admin REST API, which the adapter's credential is not allowed to use. A Keycloak
  upgrade has to check this first.

Evidence, 2026-12-29:

| Gate | Check | Result |
|---|---|---|
| D | The 33rd client, the hourly limit and its behaviour under concurrency, the expiry of an unused client, refused requests that never reach Keycloak, partial failures | `OAuthRegistrationTest`, `oauth` phase |
| D | `.devtools/keycloak-config/sidecar.mjs`: Claude Code 2.1.358 registers through Victual, reads, steps up and writes, against Keycloak 26.8.1. The consent screen names the bundle each time. Six registrations at once get six slots | 18 of 18 cases pass |
| D | Prerequisite 11's audience tests, with a client Victual's own adapter registered | The same run |

As for gate A, the run used the application's source and the sidecar's package, not the images.

### Piece 6 progress

| Part | State |
|---|---|
| Keycloak's chart, `deploy/helm/keycloak/`, and its database script, `deploy/postgres/keycloak.sql` | Built, 2026-12-29. |
| The all-in-one pair of values files for kind, and `deploy/kind/up.sh all-in-one` | Built, 2026-12-29. |
| Backup, restore and upgrade instructions | Written in [`deploy/keycloak/README.md`](https://github.com/datagen24/victual/blob/master/deploy/keycloak/README.md); the restore was rehearsed. |
| An all-in-one pair for `deploy/talos/` | Not built. It can follow the first release that publishes the arm64 image. |

Settled while building it:

- **The two pods are replaced together.** Two Keycloak versions, or two configurations, must not
  share a cluster. A replacement took 18 seconds on kind. A node drain still takes one pod at a time.
- **The Ingress publishes the realm, and neither the admin console nor the master realm.** An
  operator reaches those through a port-forward.
- **Pods ask Keycloak through its Service.** Keycloak answers them with its internal addresses, and
  the issuer stays the public one. The kind pair depends on this, because no pod can reach a
  port-forward.
- **Keycloak trusts the cluster without configuration.** Its pod mounts a service-account token and
  the cluster's CA, and reads the signing keys with them. This is the first run against a real
  cluster's issuer: until now a stub stood in for it.
- **A pod can be lost in two ways.** When its process dies, the other pod notices at once and no
  login fails. When its network goes first, as with a node that loses power, the other pod waits for
  a heartbeat that JGroups gives 40 seconds. Requests in that time can fail after 15 seconds. No
  grant is lost.
- **Two pods that crash together can start as two clusters.** Each first tries to join the dead ones.
  Keycloak takes one of the two out of service and merges them within two minutes. The merged pair
  has no FD_SOCK2 connection, so it notices every later loss by the heartbeat only. A restart of
  both ends that, and the README says so. The chart does not replace Keycloak's own cache stack to
  shorten the heartbeat.
- **The images did not start on containerd 2.2.0**, which kind 0.31 ships. It refuses an
  `/etc/passwd` that links to an absolute path, as in every image Nix built here. The files are now
  real ones, in Victual's images too.

Evidence, 2026-12-29, kind 0.31 with Kubernetes 1.34.3 on one node:

| Gate | Check | Result |
|---|---|---|
| E | `.devtools/keycloak-config/cluster.mjs`, after `deploy/kind/up.sh all-in-one`: the cases of `ha.mjs` through the chart's Service, with Victual's own registration and the cluster's service-account tokens | 15 of 15 cases pass |
| E | A backup taken while Keycloak runs is restored into an empty database. A refresh token from before it works, and the client keeps its slot | The same run |
| - | The chart's manifests, its refusals and the agreement of the two values files | `.devtools/ci/test_keycloak_chart.py` |

Nix built the images from this piece's source. Their ids: app `4f7629820a1af`, web `dbdfc94554617`,
migrate `5b92a82225068`, mcp `de7729af19997`, keycloak-setup `d54f26bff1c6d`, keycloak
`33b62ff528404`. Two things differ from an installation. The machine has no IPv6, so the web image's
nginx ran without its IPv6 listener. Both pods shared one node, so the loss of a real node was
imitated by cutting a pod's network.

### Piece 8 progress

| Part | State |
|---|---|
| Signing in to the browser through Keycloak, and logging out of both | Built, 2026-12-30. Offered where `OAUTH_ISSUER` and `OAUTH_CLIENT_SECRET` are set. Migration 0331. |
| Requiring Keycloak: the settings page, its API route and the limit on passwords | Built, 2026-12-30. Off until an administrator turns it on. |
| Recovery with Keycloak stopped | Tested, 2026-12-30. |

Settled while building it:

- An attempt is kept in a cookie, not in a row. Anyone can press the button, so a row per attempt
  would let anyone fill a table. The cookie holds a random secret, and the state, nonce and PKCE
  verifier are derived from it. It lasts 10 minutes and goes only to the callback address.
- Signing in and linking share one callback address. The realm registers one. A callback counts
  as a sign-in only if the browser's cookie matches its `state`.
- After a refusal Keycloak asks again. Its session would otherwise return the same refused account
  each time. Keycloak keeps that account's name in its form, with a button beside it to use another.
- Victual keeps the ID token of a session Keycloak opened, because Keycloak's logout asks for it.
  If Keycloak cannot be reached, logging out ends the Victual session and says that the browser may
  still be signed in at Keycloak.
- A password session never signs out of Keycloak. Victual did not open that session.
- Unlinking an account ends the sessions it opened, except the one making the change.
- The requirement is a row, not a setting in the environment. ADR-0067 has an administrator turn it
  on and confirm it. An import turns it off, because it replaces the users the check was made for.
- The page lists every unlinked user and asks again only for those who would lose access.
  Administrators keep their password.
- Turning it on needs an enabled administrator with a usable password. It also ends the password
  sessions of everyone who loses that login.
- It has no effect without a provider. An operator who removes the client secret gets all password
  logins back.
- The bootstrap administrator is the user with the ID 1. The first migration creates it, and an ID
  is never given out again.
- API keys are not limited. ADR-0067 decision 3 is about passwords.
- Nothing is offered behind an authenticating reverse proxy. The proxy decides who is logged in.
- Two routes and a page check `ADMIN` itself. ADR-0057 decision 2 asks for a leaf. The decision
  names the holders of `ADMIN`, and a leaf granted alone would let someone turn the requirement on and
  lose their own login.

Evidence, 2026-12-30:

| Gate | Check | Result |
|---|---|---|
| B, extended | Refused identities, forged and replayed callbacks, disabled and flagged accounts, the requirement, throttling and logout, against a stub issuer | `OAuthLoginTest`, `oauth` phase |
| B, extended | `.devtools/keycloak-config/signin.mjs`: Chromium against Keycloak 26.8.1, with Keycloak stopped for the last cases. The bootstrap administrator and a second `ADMIN` account log in with their passwords | 17 of 17 cases pass |

As for gate A, the run used the application's source, not its image.

### Piece 7 progress

| Part | State |
|---|---|
| Keycloak's image, `nix build .#image-keycloak`, and the chart's default | Built, 2026-12-29 |
| Licence texts in `/share/licenses` of all eight images, and corrected licence labels | Built, 2026-12-29 |
| Their source, as the image `victual-sources` | Built, 2026-12-29 |
| The release workflow publishes the three, and Keycloak's chart | Built, 2026-12-29. No release has run it. |

Settled while building it:

- **One list serves the texts and the source.** `nix/licences.nix` has an entry for every package in
  an image. An image that contains a package without one does not build, so a nixpkgs update cannot
  add a package without its licence and source.
- **The source is an image in the same registry.** GPL-2.0 section 3 asks for access "from the same
  place". The release pushes it first, and pushes nothing else until anyone can pull it.
- **Packages from npm, Composer and crates.io are not in it.** They are permissive, or, for three PHP
  packages under the LGPL, in the image as source. The build refuses a crate that is not permissive.
- **Keycloak's image has its chart's version as its tag.** A release publishes each version once.
  A newer JDK under the same Keycloak is published when the chart's `-r<n>` is raised.
- **The label said MIT for every image.** Victual's own code is under MIT and BSD-3-Clause, and the
  images contain much more. Each label now names the main components' licences.
- **The JDK is not trimmed.** Plan 44's recommendation 6 is still open.

Evidence, 2026-12-29:

| Gate | Check | Result |
|---|---|---|
| F | The core probe against `victual-keycloak:26.8.1-r1` on amd64, with Docker and a read-only root | 123 cases, each with the verdict of the 2026-10-28 run |
| F | The same on arm64, and again on amd64, in CI at `0a7e8281` ([run 52628293247](https://github.com/datagen24/victual/actions/runs/52628293247)) | 123 cases on each, all with the recorded verdicts. The job runs again for a change to the release workflow and for each release |
| F | The sources and patches that Nix records for the 109 store paths of the eight images, compared with the bundle | All of them are in it. Two patches are inside its copy of nixpkgs |
| - | The publishing steps of `release.yml`, run twice against a local registry with stand-in images | The second run left Keycloak's image and chart alone |
| - | The refusals of the licence scripts | `.devtools/ci/test_licences.py` |

### Gate A

Passed, 2026-12-30, with the images Nix built from `100cf324` on amd64 and Keycloak 26.8.1 with the
versioned realm installed by `deploy/keycloak/reconcile.mjs`.

| Check | Result |
|---|---|
| `sidecar.mjs`: `/api` and the sidecar each accept a token for their own audience, also in a list with others | Accepted |
| No audience, an empty one, an empty list, another service's, the other side's, and one that only starts like its own | Both answer 401 |
| An expired token, one without `exp`, one of another issuer, an ID token, `none`, and an HMAC with the public key | Both answer 401 |
| A disabled user, and a person without a link | `/api` answers 401. The sidecar returns no data: listing the tools answers 401, and a tool call fails |
| 30 tokens to each side, each with a new unknown `kid` | All get 401, and each side read the keys once |
| All of `sidecar.mjs`, with the cases of gates C and D | 32 of 32 cases pass |
| All of `signin.mjs`, gate B in the browser | 17 of 17 cases pass |

The tokens with a wrong claim differ from an accepted one in that claim only. The harness signs them
with a second key it adds to the realm, because Keycloak would not issue them. The same key signs an
unchanged token, which both sides accept.

The sidecar does not know who is disabled or unlinked. It asks Victual, which refuses each request.
Listing the tools answers 401. A tool call answers 200 with a failed tool that says
`Victual answered 401`, also for a token the sidecar had not seen before. An assistant that only
calls tools therefore sees an error, and is not asked to sign in again.

To reproduce it, follow "Against the images" in the
[harness's README](https://github.com/datagen24/victual/blob/master/.devtools/keycloak-config/README.md).
The images' ids:

| Image | Id |
|---|---|
| `victual-app:0.5.5` | `sha256:267795f52cf8551c06f15a7126550ec74679c94200667b2805dadf9f8182ee76` |
| `victual-web:0.5.5` | `sha256:7e7f276d650bfe86b5cb91722fbdff5d6d40ab7f197341151cc2db364e76f6eb` |
| `victual-mcp:0.5.5` | `sha256:dbd64e81d854804e6d2ecd67cc3ae9644ba4530fb1e915e37bcb2efa32f1ac70` |
| `victual-migrate:0.5.5` | `sha256:83b4c2524bffbc3f2ed9d7392421a5608447b158b3c00bda5b57648ea20316d6` |

Three things differ from an installation. The machine has no IPv6, so the web image's nginx ran
without its IPv6 listener. The containers shared the host's network. Keycloak ran from its own
distribution, not from `victual-keycloak`, which gate F tests.

### The split read scope

[ADR-0070](../adr/0070-the-read-scope-is-split-and-medication-records-have-their-own.md) replaced `victual:read`
with `victual:read.base`, `victual:read.medications` and `victual:read.all`. Where the pieces above
say `victual:read`, read `victual:read.base`. The realm change is
[configuration version 6](43-keycloak-realm-configuration.md#configuration-version-6-the-split-read-scope-2026-12-30).

Victual selects the medication scope by path. Plan 42 piece 8 gives
`victual:read.medications` the five read permissions for presets, shares, refills,
events and mappings. The base scope has none of them. The user's own permissions
and the rights on each record still apply. A test
goes through every `GET` route and fails when one that names consumption, refills or medication is
left to `victual:read.base`.

Evidence, 2026-12-30, with images Nix built from this change on amd64:

| Gate | Check | Result |
|---|---|---|
| A, C, D | `sidecar.mjs` against the images, with a new case for the three scopes | 33 of 33 cases pass |
| B | `signin.mjs` against the images | 17 of 17 cases pass |
| D | Claude Code 2.1.358 registers, reads with `victual:read.base`, steps up and writes | Passes |
| - | The realm harness, `test.mjs` | 91 cases, none fails |
| E | `deploy/kind/up.sh all-in-one`, then `cluster.mjs`: two replicas on kind, with images Nix built from `ae6ba1a8` | 15 of 15 cases pass |

Gate E ran Keycloak from `victual-keycloak:26.8.1-r1`, the image a release publishes; its first run
used the image of the spike. The realm came from `victual-keycloak-setup` at configuration version
6. The image ids on the node: app `3dcf92092e460`, web `6d8807dbad766`, migrate `6a75a76e96e5d`, mcp
`b8e750cc8f3ac`, keycloak-setup `4c2e332cab51b`, keycloak `cb75bce75bd08`. As before, nginx ran
without its IPv6 listener, both pods shared one node, and a lost node was imitated by cutting a
pod's network.

### Live verification after plan 42

On 2027-01-01, the [baseline run](https://github.com/datagen24/victual/actions/runs/53149606356)
used the application from `5276921e`. The stock entry endpoint accepted edits
beyond the due date. Keycloak's shopping consent omitted whole lists.
[PR 1382](https://github.com/datagen24/victual/pull/1382) restricted entry edits
and updated the text. Existing API keys keep their owner's rights within
each key's limits.

The [repeat run](https://github.com/datagen24/victual/actions/runs/53150402161) built
the images from `77fe9d89` on Linux amd64. To repeat it,
select **Live Keycloak** in GitHub Actions and run it on the revision to verify.
The [harness instructions](../../.devtools/keycloak-config/README.md#release-checks)
include the commands for running each suite separately. The workflow does not start for a change to
the application, the sidecar or the realm, so run it on the commit to be released.

| Gate | Evidence |
|---|---|
| A, C and D | [All 34 sidecar cases passed](https://github.com/datagen24/victual/actions/runs/53150402161/job/164592513516). Claude Code registered, requested more access, wrote and lost access after disconnection. The date tool changed the date and kept the amount. |
| B | The same job passed all 17 Chromium cases, including local administrator recovery while Keycloak was stopped. |
| E | [All 15 cluster cases passed](https://github.com/datagen24/victual/actions/runs/53150402161/job/164592513511). Both replicas ran on one kind node. The test simulated node loss by cutting one pod's network. It also restored a database backup. |
| F | [All 123 core probe outcomes matched the recorded verdicts](https://github.com/datagen24/victual/actions/runs/53150402161/job/164588065636). This run covered amd64. The release workflow repeats the probe on both architectures. |

The realm harness and browser tests used the Keycloak 26.8.1 distribution.
The cluster and core probe used the Nix image. The cluster job also ran the
workload disabler twice. Revocation blocked existing and new worker tokens
in Victual before the first Job ran. Keycloak stopped issuing worker tokens
and continued issuing renderer tokens.

| Local image tag | Docker image ID |
|---|---|
| `victual-app:0.5.5` | `sha256:ea252dbad30db1517595c119e6477feacf903a0b2d106975a79a9389e7202805` |
| `victual-keycloak-setup:0.5.5` | `sha256:b7a4f75d763cf1a10fa73af006d2ca48ead2794bf1e3805ed9373f5f0574df7a` |
| `victual-keycloak:26.8.1-r1` | `sha256:0c18481c171ffd94624debac9d55312e70c3a76202159f68fd70af528ef1940a` |
| `victual-mcp:0.5.5` | `sha256:d2c7be677972b86363a0f66c90ccc6b199e9a3cb897d2a1f9dcc572f51d2eb6a` |
| `victual-migrate:0.5.5` | `sha256:08349ad55b138777c3b2ccc5e643a53890508881b67272d92e363e9a679f01c7` |
| `victual-web:0.5.5` | `sha256:6c4c8959bab7774ad249f30a76378f9485e30b019a5c582855daded289e71e53` |

## Verification

A gate's evidence names the date, the image digests and the command that reproduces it.

- **Gate A.** The realm harness in `.devtools/keycloak-config/` runs against the real
  application and sidecar images. It covers every refusal gate A lists, plus: a token signed
  with `none` or an HMAC algorithm, a missing `exp`, an ID token presented as an access token,
  and an unknown `kid` sent repeatedly with at most one refetch a minute.
- **Gate B.** The existing `AuthStackTest` and sidecar tests pass with an issuer configured. A
  user's effective permissions are equal before and after linking. With Keycloak stopped, the
  bootstrap administrator and a second `ADMIN` account log in.
- **Gate C.** The sidecar is run against a stub that returns a wider token than requested, a
  token for another subject and one for another audience, and refuses each. A capture of its
  requests to Victual contains no inbound token.
- **Gate D.** Claude Code registers through Victual, reads, steps up and writes. Concurrent
  registrations never share a slot. The 33rd client, the hourly limit and the expiry of an
  unused client are tested.
- **Gate E.** The two-replica cases from `.devtools/spikes/oauth-keycloak/ha.mjs` pass on kind
  with pods behind the Service, including the loss of one pod.
- **Permissions.** For every bundle, a test compares the operations a token allows with the
  consent text's claim, and lists each known difference. No scope reaches user, role, key or
  client management.
- **Coverage.** New PHP and sidecar code keeps the constitution's floor and the ratchet.

## Open questions

1. **What authorizes linking, browser login and the audit table?** ADR-0055 depends on linking
   rules and an audit table that only the Proposed ADR-0056 defines and the Proposed
   [ADR-0058](../adr/0058-upstream-identity-providers-federate-into-keycloak-and-provision-through-scim.md)
   restates. ADR-0058 cannot be accepted until an Entra ID tenant has been tested, which would hold
   up installs that have no upstream.

   Recommendation: write a short record holding the parts that need no upstream, and
   accept it first. Those are Victual's sign-in client, linking by the user or an administrator,
   recovery accounts and password limits, tokens for accounts with a forced password change,
   and the audit table. ADR-0058 keeps upstream sign-in, SCIM, groups and the poller. The
   alternative is to hold pieces 2, 3 and 8 until ADR-0058 is accepted.

   > **Response:** datagen24, 2026-12-28: accepted as recommended. The record is the Proposed
   > [ADR-0067](../adr/0067-victual-signs-people-in-through-keycloak-and-links-accounts-explicitly.md).

2. **Is Keycloak inside the Victual chart or beside it?** Two accepted records disagree. ADR-0055
   decision 2 makes it an optional component of the Victual chart.
   [ADR-0066](../adr/0066-supporting-services-are-deployed-beside-the-victual-chart.md)
   decision 2 says third-party software is deployed "beside the Victual chart, never
   inside it". ADR-0055's acceptance pull request did not address this.

   Recommendation: follow ADR-0066, with a package at `deploy/helm/keycloak/` that `up.sh`
   installs before Victual. Keycloak then upgrades separately, and a Victual upgrade
   cannot restart the login service. The all-in-one setup becomes a pair of values files, not one.
   A short record supersedes that part of ADR-0055 decision 2. The alternative is a record that
   exempts Keycloak from ADR-0066.

   > **Response:** datagen24, 2026-12-28: accepted as recommended. The record is the Proposed
   > [ADR-0068](../adr/0068-keycloak-is-a-supporting-service-beside-the-victual-chart.md).

3. **Where does Victual cache Keycloak's signing keys?** ADR-0055 says in process memory, which
   PHP does not keep between requests. Without a cache, every request would fetch the keys from
   Keycloak.

   Recommendation: a database row. All workers share it, the once-a-minute limit holds across
   them, and tokens keep validating through a Keycloak outage and a restart of Victual. It adds
   no new trust, since whoever can write that table can already write sessions. The alternative is
   to add APCu to the image, which loses the keys at each restart. The sidecar keeps its cache in
   memory either way.

   > **Response:** datagen24, 2026-12-28: accepted as recommended: a database row. ADR-0067
   > decision 9 records it, because it changes a sentence of ADR-0055.

4. **What is a disabled user?** ADR-0055, ADR-0063 and gate A all refuse one, but Victual can
   only delete a user.

   Recommendation: add a nullable `disabled_at` to `users` in piece 1, enforced for sessions,
   keys and tokens alike, with a control on the user page. A disabled member then keeps their
   history. The last enabled administrator cannot be disabled. The alternative is to read
   "disabled" as deleted or unlinked, and to reword the gate.

   > **Response:** datagen24, 2026-12-28: accepted as recommended: `disabled_at`. ADR-0067
   > decision 6 records the rule.

5. **Which JWT libraries?** Checking signatures by hand is the wrong place to avoid a
   dependency.

   Recommendation: `firebase/php-jwt` (7.3.1, BSD-3-Clause) for PHP and `jose` (6.3.1, MIT) for the
   sidecar. Neither has a runtime package dependency, and PHP's `openssl` extension is already in the
   image. The alternative `web-token/jwt-library` covers more of the standard, and requires four
   further packages. Versions and licences were read from Packagist and npm on 2026-12-28.

   > **Response:** datagen24, 2026-12-28: accepted as recommended: `firebase/php-jwt` and `jose`.

6. **How does a script or app get an `/api` token directly?** ADR-0055 names the device flow and
   client credentials for these callers. The realm has no client that offers either to a user,
   and the registration recipe makes MCP clients only.

   Recommendation: leave this out of the first release and keep static keys for scripts. Design it
   before phase 2, because an install cannot stop issuing keys until scripts have a replacement.

   > **Response:** datagen24, 2026-12-28: accepted as recommended: not in the first release.

7. **How is a client's registration token stored?** Victual must send it back to Keycloak, so
   it cannot be hashed like an API key.

   Recommendation: encrypt it with a key from the application's Secret, using the `openssl`
   extension. A database backup then does not expose it. If the key is lost, the realm administrator
   can still delete the clients. The alternative is plain text, protected by the database role
   alone.

   > **Response:** datagen24, 2026-12-28: accepted as recommended: encrypted, with a key from the
   > application's Secret.
