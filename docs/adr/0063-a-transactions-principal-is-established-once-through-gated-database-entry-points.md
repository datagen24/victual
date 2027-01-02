# ADR-0063: A transaction's principal is established once, through gated database entry points, into a row only their owner can write

- **Status:** **Accepted 2026-12-28.** Accepted as merged at `719d97b`, with all three
  acceptance prerequisites met; the accepting pull request records the evidence. Issue 1179
  implements it. The maintainer answered open questions 1 to 6 on 2026-12-27 and the spike's
  findings on 2026-12-28; the decisions below carry the answers, and "Answered questions"
  records each one.
- **Superseded in part:** [ADR-0071](0071-the-mqtt-state-publisher-uses-a-dedicated-database-login.md)
  adds a tenth role, the state publisher's login, to decision 7, and adds
  `mqtt_product_entities` to decision 6's catalog area.
- **Decider:** datagen24 (maintainer). Acceptance is its own pull request; see the
  lifecycle rule in [the index](README.md).
- **Recorded:** 2026-12-01, against `master` at `25ff4489`. Design and a spike only: it changes
  no application code, no migration and no role, and reserves no migration number.
- **Referenced by:** [issue 1179](https://github.com/datagen24/victual/issues/1179), part of
  tracking [issue 1173](https://github.com/datagen24/victual/issues/1173). The units it gates
  under ADR-0059 decision 7 include the read-policy unit
  [1180](https://github.com/datagen24/victual/issues/1180) and the authorization follow-up
  [1182](https://github.com/datagen24/victual/issues/1182).
- **Relationship:** chooses the mechanism that accepted
  [ADR-0059](0059-domain-logic-lives-in-postgresql-and-the-application-host-is-a-thin-layer.md)
  decision 3c requires, and meets its requirements 1 to 10 (traced in
  [Requirement traceability](#requirement-traceability)). Applies accepted
  [ADR-0044](0044-api-keys-carry-a-subset-of-their-owners-permissions.md)'s intersection and
  accepted
  [ADR-0057](0057-permissions-are-per-resource-leaves-assigned-through-roles-groups-and-service-packages.md)'s
  service packages in the database, and changes neither. Keeps accepted
  [ADR-0014](0014-administering-a-user-is-a-subset-question.md) and
  [ADR-0018](0018-role-grants-and-domain-reads.md) unchanged. Uses the accepted
  [ADR-0055](0055-api-and-mcp-callers-present-oauth-access-tokens-from-a-swappable-authorization-server.md)
  and the Proposed [ADR-0058](0058-upstream-identity-providers-federate-into-keycloak-and-provision-through-scim.md)
  only for entry points that exist once those records are accepted and implemented.
- **Evidence:** the spike in
  [`.devtools/spikes/trusted-actor-context/`](../../.devtools/spikes/trusted-actor-context/README.md),
  run on PostgreSQL 15.20 and 16.16 on 2026-12-01, and again, extended for the answered
  questions, on 2026-12-28 (acceptance prerequisite 2).

## Context

ADR-0059 moves domain authorization into PostgreSQL. A write function can only enforce
authorization if it knows, for the current transaction, who is acting and through which
credential. ADR-0059 decision 3c lists ten requirements for that knowledge and leaves the
mechanism to this record. In ADR-0059's terms the whole protected value is the trusted actor
context: the actor, the principal type and the credential's ceiling. This record calls the
value the principal.

### State of the tree

Read from `master` at `25ff4489` on 2026-12-01:

- `deploy/postgres/roles.sql` provisions two login roles. `victual_app` holds `SELECT, INSERT,
  UPDATE, DELETE` on every table in `public`; `victual_migrate` owns the schema and is
  `NOCREATEROLE`. The script revokes every database privilege from `PUBLIC` and grants
  `CONNECT` alone, so `victual_app` cannot create temporary tables today.
- `PostgresDialect::SetCurrentUserId()` runs `set_config('victual.user_id', ?, false)`, a
  session-scoped custom setting. Issue 1183 makes it transaction-scoped.
- `victual_user_setting()` in `db/pgsql/baseline/03_functions.sql` reads that setting and
  falls back to user 1 when it is unset.
- No function is `SECURITY DEFINER`.
- `api_keys.api_key` holds a SHA-256 digest of the key (`ApiKeyService`). `sessions.session_key`
  holds a SHA-256 digest of the session key (`SessionService::HashKey()`, migration 0321,
  issue #1209).
- ADR-0044's per-key scope has no column yet; plan 37 implements it. ADR-0057's service
  accounts and packages, and ADR-0055's grant rows, have no tables yet.

### PostgreSQL behaviour the design depends on

Items 1, 2, 4 and 5 were exercised in the spike. Items 3, 6 and 7 are documented PostgreSQL
behaviour that the spike relies on without a dedicated probe.

1. **Custom settings belong to every role.** Any role can set any two-part name such as
   `victual.user_id` with `SET` or `set_config()`. Only a loaded C module can define a
   setting that ordinary roles may not change, and loading one needs `LOAD`,
   `shared_preload_libraries` or `session_preload_libraries`, which requirement 7 excludes.
2. **The temporary schema belongs to the session.** A role with `TEMPORARY` on the database
   can create tables in its own `pg_temp` schema under any name. PostgreSQL searches
   `pg_temp` for relations before every schema in `search_path`, unless `search_path` names
   `pg_temp` explicitly in a later position. It never searches `pg_temp` for functions or
   operators.
3. **A role switch can be undone.** `SET LOCAL ROLE` changes `current_user`, but the session
   role can run `RESET ROLE` or switch to any other role it is a member of, at any point in
   the transaction.
4. **`SECURITY DEFINER` runs as the owner.** The caller needs `EXECUTE` on the function and
   nothing on the objects it reads or writes.
5. **A row written at the top level survives `ROLLBACK TO` a later savepoint.** A row
   written inside a savepoint or a PL/pgSQL exception block carries the subtransaction's
   transaction id in `xmin`, and `ROLLBACK TO` removes it.
6. **`xid8` values are never reused.** `pg_current_xact_id()` returns the top-level
   transaction's 64-bit id even inside a subtransaction.
7. **Catalog changes are transactional.** Another session cannot see, and so cannot execute,
   a function created in a transaction that has not committed.

## Decision

### 1. The principal is a row keyed by the transaction id

The principal lives in one table, `victual_auth.principal_context`:

| Column | Meaning |
|---|---|
| `xact_id xid8` | Primary key. The top-level transaction the row belongs to. |
| `backend_pid` | The server process that wrote it. Used for cleanup and as a second match. |
| `principal_type` | `user_session`, `user_api_key`, `user_token`, `service` or `special_key`. |
| `user_id` | The acting user. Set for the three delegated types, and null for `service` and `special_key`. |
| `subject_user_id` | Set only for `special_key`: the key's owner, as data a read policy may filter by (for example, whose calendar a feed serves). No permission check reads it. |
| `service_account_id` | Set for `service`, null otherwise. |
| `credential_id` | The session, key, grant or service credential row the principal came from. |
| `ceiling_kind`, `ceiling` | `none` with a null ceiling, or `leaves` with the ceiling's leaf names. |
| `read_only` | The credential may not write, whatever leaves it holds. |

Check constraints refuse a `service` or `special_key` row with a user, a delegated row without one, and a
`ceiling_kind` that disagrees with `ceiling`. `subject_user_id` is set exactly when the type is
`special_key`, and a `special_key` row always has `ceiling_kind` `leaves`, because its ceiling is a
package.

**`special_key` is an interim service-credential principal** under ADR-0059 decision 3c
requirement 10 (maintainer, 2026-12-28). It is evaluated by the service rule: the permissions of
its pinned package version, with no acting user, and with no intersection with or fallback to
any user's permissions, including those of the key's owner. The owner is a subject the data is
about, not an actor. The table is `UNLOGGED`: its rows mean nothing
after their transaction ends, so losing them in a crash loses nothing.

The table is owned by the migrating role. The authorization owner role (decision 6) holds
`SELECT, INSERT, DELETE` on it. No login role and no other owner role holds any privilege
on it. Storage in a table protected by privilege meets requirement 1: no custom setting is
read.

### 2. Typed entry points take a credential reference and derive the ceiling

The host authenticates the caller as it does today (ADR-0059 decision 3a), then calls one
entry point with the row id of the credential it found. The entry point reads the stored
credential, refuses one that is missing, expired, revoked or owned by a disabled user, and
derives the ceiling from stored data. The host never passes a ceiling, a leaf list or a
user id.

| Entry point | Principal | Ceiling | Available |
|---|---|---|---|
| `establish_session(session_id)` | `user_session` | none | First implementation |
| `establish_api_key(api_key_id)` | `user_api_key` | The key's stored subset when scoped (ADR-0044 decision 1), none when unscoped; `read_only` from the key | First implementation; the subset once plan 37 adds it |
| `establish_token(grant_id, scopes)` | `user_token` | The scopes' leaves intersected with the grant row's stored ceiling; `read_only` when no write scope (ADR-0055 decision 5) | When ADR-0055's grant table lands ([plan 47](../plans/47-oauth-implementation.md) piece 1) |
| `establish_service(service_credential_id)` | `service` | The pinned package version's stored leaf set (ADR-0057 decision 7) | When ADR-0057's service accounts land |
| `establish_special_key(api_key_id)` | `special_key` | The stored package version 0 of the key's type | First implementation; retired when each key type moves to a service account |

**Each entry point accepts only its own key types** (maintainer, 2026-12-28, closing a security
finding of the spike). `api_keys` holds user-issued keys (`default`, `mcp`) and the
special-purpose keys in the same table, told apart by `key_type`. A registry,
`victual_auth.api_key_types`, records each type's class, user-issued or special, and a special
type's package. The entry points read it, and no function body lists types.

- `establish_api_key` accepts only a user-issued type. Any other type is refused with `VC004`,
  the code for a missing key, so the refusal does not show that the key exists. Without this,
  a special key would establish a `user_api_key` principal with its owner's whole permission
  set, possibly `ADMIN`.
- `establish_special_key` accepts only a special type with a package version 0, and refuses a
  user-issued type.
- A type the registry does not list is refused by both. A new key type is classified before any
  entry point accepts it.

`establish_token` is the one entry point that takes caller-supplied restrictions. The scopes
come from a token the host validated, so the host can narrow below the grant's ceiling and
cannot widen above it. A token the MCP sidecar obtained by exchange is the user's
(ADR-0057 decision 7) and establishes `user_token` against its originating grant (ADR-0055
decision 6).

**The special-purpose keys get an interim principal** (answered question 2). The calendar-sharing,
label worker, verifier and renderer keys establish a `special_key` principal through
`establish_special_key(api_key_id)`. Like the other entry points, it derives everything from
stored data and refuses a key that is missing, expired or revoked. Its ceiling is a fixed leaf
set per key type, stored as a versioned package in ADR-0057's shape, "package version 0":

| Key type | Package version 0 |
|---|---|
| Calendar sharing | Read-only calendar leaves |
| Label worker | Claim, heartbeat and report on print jobs |
| Label verifier | Read print evidence |
| Label renderer | Read render requests and attach artifacts |

No package holds `ADMIN` or any write outside its purpose. A characterization test shows that each
package grants exactly what today's host checks allow on that key type's routes, and no more.
Without this principal, the renderer's artifact attachment (unit L1, issue 1186) and the
calendar feed's reads (unit R7, issue 1180) would be refused once those units enforce in the
database, and ADR-0057's service accounts depend on records that are still Proposed.

When ADR-0057's service accounts land, each key type becomes a service account whose package
version 1 is the same leaf set, so the move changes credentials and not permissions. The entry
point is then retired with a tombstone under ADR-0060.

### 3. Establishment is gated, set once and refused inside a savepoint

Every entry point writes through one internal function, `victual_auth.record()`, which no
login role can execute. It runs these steps in this order:

1. **Refuse an unsafe session role.** If `session_user` is a superuser, has `BYPASSRLS`, or
   holds any write privilege on the context table, it raises `VC005`. Such a role bypasses
   every check that reads the principal, so establishing one would report enforcement that
   is not there.
2. **Refuse a second assignment.** If a row exists for `pg_current_xact_id()`, it raises
   `VC002`. This covers another user, the same user, another key of the same user and a
   change of principal type. The ceiling and principal type are written in the same row as
   the actor, so they are set once with it (requirement 10).
3. **Remove this backend's earlier rows.** It deletes rows with its own `backend_pid` and an
   older `xact_id`. A backend deletes only its own rows, so concurrent requests never wait
   on each other's cleanup. Rows of a backend that has exited are removed by
   `victual_auth.sweep()`, which deletes rows whose transaction precedes the oldest running
   one (`pg_snapshot_xmin`) and which the scheduled maintenance workload calls (ADR-0059
   decision 5).
4. **Insert the row.**
5. **Refuse a subtransaction.** It reads the new row's `xmin`. If that is not the top-level
   transaction id, the call came from inside a savepoint or an exception block, and it
   raises `VC003`. The raise removes the row.

A principal therefore exists only at the top level of a transaction. A rollback to any
savepoint taken later cannot remove the row, so it cannot open a window for a second
assignment. A rollback of the whole transaction removes the row together with everything
done under it.

`EXECUTE` on the entry points is granted to the application login roles alone. The host
calls one entry point in the transaction prologue that ADR-0062 decision 2 defines: the single
statement sent immediately after `BEGIN`, before any other statement (ADR-0059 decision 8). The
entry point and ADR-0062's settings share that `SELECT`, and their order inside it does not
matter. The host treats any error from the prologue as fatal for the request.

**No setting turns step 1 off** (answered question 3), not even for development. A
configuration in which the checks run and enforce nothing is not offered. The host also checks
its own session role once at start, with step 1's conditions. When the check fails, the host
does not become ready, and names the cause: the wrong role, a superuser or `BYPASSRLS`. An
operator connected as a hosting provider's administrative role sees that at start, not as a
refusal on every request. A request with no
authenticated caller establishes nothing.

### 4. One reader, failing closed, and effective permissions evaluated live

`victual_auth.current_principal()` is the only reader of the table. It looks up the row for
`pg_current_xact_id_if_assigned()` and the current backend. If the transaction has no id or
no row, it raises `VC001`. It never falls back to user 1, to another user or to a setting.

Three functions build on it, all owned by the authorization owner role:

- `effective_leaves()` returns the principal's effective leaves. For a delegated principal
  that is the user's resolved leaves (ADR-0018 and ADR-0057 decision 4), restricted to the
  ceiling when `ceiling_kind` is `leaves`. For a `service` or `special_key` principal it is the
  ceiling alone, with no user's permissions at all; `subject_user_id` is never read here.
- `holds(leaf)` answers one leaf.
- `require_write(leaf)` raises when the credential is `read_only` or lacks the leaf, and
  returns the principal row so a write can attribute itself.

Effective leaves are computed on each call, not frozen at establishment. ADR-0018 makes
permission-model writes check and mutate under one lock, and ADR-0044 decision 2 narrows a key
as soon as its owner loses a leaf. A set frozen before the lock was taken would break both.

ADR-0014's subset rule compares the caller's set with a target user's set. The caller's side
is `effective_leaves()`. The target's side is the target's full resolved set, read by a
separate function that does not consult the principal, as ADR-0044 decision 3 places the
intersection on the acting credential only.

The read-policy function of decision 4 in ADR-0059 (issue 1180) reads the principal through
these functions and fails closed through them.

### 5. Every `SECURITY DEFINER` function resolves names through `pg_catalog` only

Every function in this mechanism, and every domain entry point that uses it, is declared
`SECURITY DEFINER SET search_path = pg_catalog, pg_temp` and names every non-catalog object
with its schema. `pg_catalog` is the only trusted schema in the path, and no non-superuser
can create objects in it. `pg_temp` is listed last explicitly, so a temporary table cannot
precede `pg_catalog`. A schema-qualified reference never reaches `pg_temp`.

A migration creates such a function in one transaction, in this order:

1. `CREATE FUNCTION`.
2. `REVOKE ALL ON FUNCTION ... FROM PUBLIC`.
3. `GRANT EXECUTE` to the roles bound for that function (decision 7).
4. `GRANT CREATE ON SCHEMA` to the owner role, `ALTER FUNCTION ... OWNER TO` the owner role,
   then `REVOKE CREATE ON SCHEMA` from it.

The order matters. Once a function belongs to an owner role, the migrating role can no longer
change its privileges, and `ALTER FUNCTION ... OWNER TO` carries the access list to the new
owner. PostgreSQL requires the new owner to hold `CREATE` on the schema, so the grant is held
for the length of the transaction only. No other connection sees the function before commit.

Default privileges remove `PUBLIC` `EXECUTE` from every function the migrating role or an
owner role creates (`ALTER DEFAULT PRIVILEGES FOR ROLE ... REVOKE EXECUTE ON FUNCTIONS FROM
PUBLIC`, without `IN SCHEMA`). A function dropped and recreated by a later migration, or by a
source-file reapply under issue 1157, starts with no `PUBLIC` `EXECUTE` even if the migration
omits step 2.

### 6. Seven owner roles: six by domain area and one for the outbox, provisioned once

Owner roles are `NOLOGIN NOINHERIT`, hold no special attribute and are members of no role.
Each holds write privileges on its own area's tables only. A cross-domain operation calls the
other area's entry point, and its owner role is granted `EXECUTE` on that entry point, not
write access to the other area's tables (ADR-0059 decision 3d).

| Owner role suffix | Writes | Units |
|---|---|---|
| `auth_owner` | The context table only. Reads identity and permission tables. Owns this mechanism and the read-policy function. | 1179, 1180 |
| `access_owner` | Users, roles, groups, grants, API keys and key scopes, service accounts and packages | 1187, 1182 for those tables |
| `stock_owner` | The stock ledger, stock entries, lineage and consumption events | 1169, 1171, 1172 |
| `household_owner` | Shopping lists, chores, tasks, batteries, recipes and meal plans | 1167, 1168, 1170 |
| `catalog_owner` | Products, locations, units and conversions, product groups, barcodes and userfields | 1188 |
| `labels_owner` | Labels, label print jobs and retirement events | 1186 |
| `events_owner` | The integration-event outbox only | 1171, 1178 |

The split weighs two costs. A finer split, one owner per unit, gives about twelve roles and
narrows what one flawed function can write, but each new unit then needs the operator to
provision a role before the upgrade. A coarser split, such as one owner for all domain
tables, violates ADR-0059 requirement 5.

Six areas follow the domain boundaries of ADR-0059 decision 3d, and each write unit listed in
issue 1173 has one primary area. A table that several areas write belongs to the area of the
unit that introduces it, and the other areas reach it through an entry point, unless it is
cross-cutting infrastructure, which gets its own owner (answered question 1).

The integration-event outbox is the one such table. Under ADR-0059 decision 3e any domain
operation may record an integration event, so giving the outbox to `stock_owner` would make
every other area call into stock to record one. `events_owner` writes only the outbox, through
one entry point per area, `record_<area>_event(type, version, payload)` (maintainer,
2026-12-28):

- Each is owned by `events_owner` and carries its area as a constant. Only that area's owner
  holds `EXECUTE` on it, and `PUBLIC` holds none. No area owner can write the table.
- Each wraps one private function, `record_integration_event_core(area, type, version,
  payload)`, that only `events_owner` can execute. The core checks the event type against a
  registered list that names the owning area, so an area cannot record another area's events.
- The core requires the event version that ADR-0059 decision 3e and issue 1178 require.
- The outbox drain keeps updating delivery state through its own infrastructure path.

One function for every area cannot do this. Inside a `SECURITY DEFINER` function
`current_user` is its owner and `session_user` the login role, and PostgreSQL does not expose
the calling function's owner, so an area passed as an argument could be any area.

The spike showed it: the single function accepted a labels event from the stock owner (probe 121), and
the per-area entry points refused it (probes 112 to 115). A `SECURITY INVOKER` function with
row-level security on the outbox was rejected, because every area owner would then hold
`INSERT` on the outbox.

Under ADR-0060 the seven functions are seven source files, six from one
template. A later area adds one wrapper file with its owner role.

All seven owner roles are provisioned by `deploy/postgres/roles.sql` before the first unit, so
units add no operator step.

A later owner role is an operator step at upgrade. The migration that needs it checks the
role binding first (decision 7) and stops with a message naming the missing role.

### 7. Role names come from configuration and are recorded in the database

Role names are global to a PostgreSQL server, and the server may be shared (ADR-0059
decision 5). Every role name is a configured prefix followed by a fixed suffix: `migrate`,
`app`, and the seven owner suffixes, nine roles in all. The prefix defaults to `victual_`, which reproduces
today's two names. For each of the nine purposes, the resolved name is the per-role setting when one is set,
and the prefix followed by the suffix otherwise.

The login roles' names are the database user
names the deployment already configures. The runner checks that the application's connection
user equals the resolved `app` name and the migrator's equals the resolved `migrate` name, and
stops with both values named when either differs (maintainer, 2026-12-28).

- `deploy/postgres/roles.sql` takes the prefix as a `psql` variable and creates the nine roles.
- **A name per role is optional** (answered question 4). `DB_ROLE_PREFIX` defaults to `victual_`.
  A per-role setting, such as `DB_ROLE_STOCK_OWNER`, names that one role, and every other role
  keeps the prefix. `roles.sql` accepts the same variables. The runner refuses to migrate when a
  name is not a valid identifier, or when two purposes resolve to the same role.
- **A rename is deliberate.** When a configured name differs from the name recorded in
  `role_binding`, the runner stops. The binding changes only through an explicit runner flag,
  after the operator has renamed or created the role.
- The migration runner records the names it was given in `victual_auth.role_binding`
  (purpose, role name). Before any migration runs, it checks each bound role in `pg_roles`.
  A missing role, a login-capable owner role, or any role with `SUPERUSER`, `BYPASSRLS`,
  `CREATEROLE` or `INHERIT` stops the migration.
- Migrations write `GRANT` and `ALTER ... OWNER TO` statements with `format('%I', ...)` over the
  binding. No function body names a role; the functions rely on privileges, not names.

`roles.sql` also grants the migrating role:

- `CREATE` on the database, so a migration can create the `victual_auth` schema and later
  area schemas;
- membership in each owner role, so it can transfer function ownership. The migrating role is
  `NOINHERIT`, so membership lets it `SET ROLE` and gives it no inherited privilege. On
  PostgreSQL 16 the grant is written `WITH INHERIT FALSE, SET TRUE`; on 15 a plain grant to a
  `NOINHERIT` member has the same effect.

The migrating role is not an application login role. It already owns every table, so this
membership adds nothing it could not do as owner, and decision 3 step 1 refuses it as a
session that could establish a principal. No application login role is a member of any role.

### 8. Pooling and the transaction lifecycle

Everything the principal depends on is the row for the current `xact_id`. A committed or
rolled-back transaction's row can never match a later transaction, on the same connection or
through a transaction-mode pooler. No session state, session setting or temporary object is
used. The spike demonstrated this through PgBouncer 1.26.1 in transaction mode with one
server connection.

Establishment writes a row, so:

- every request transaction that establishes a principal is a read-write transaction and is
  assigned a transaction id;
- a `READ ONLY` transaction cannot establish one (`25006`), so application connections do not
  open request transactions as read-only;
- a hot standby cannot serve a request that needs a principal, and it is not a supported
  target for that traffic (answered question 6).

Two costs follow, and are accepted at household scale:

- **Reads write.** After unit R7 (issue 1180), the read-policy function needs the principal,
  so every API read is a read-write transaction that inserts a principal row, and the
  backend's next transaction deletes it. The table is unlogged, so no WAL is written.
  Acceptance prerequisite 2 measures this cost on a read path.
- **Transaction ids.** Every such request consumes a transaction id, so the server freezes
  old ids more often. This is the first cost to revisit if request volume grows by orders of
  magnitude.

A future need for read-only request transactions or a read replica gets its own record. It
would build on database verification of presented credentials (decision 11), which can derive
the principal from stored rows without writing, and not on a setting or a temporary object,
which requirement 1 and decision 12's shadowing tests rule out.

### 9. The custom setting stays only as a convenience

No authorization check, read-policy decision or domain entry point reads `victual.user_id` or
any other custom setting. Issue 1183 keeps the setting transaction-scoped while
`victual_user_setting()` still reads it for display preferences. The unit that changes
`victual_user_setting()` reads the acting user from `current_principal()` instead, and
answers ADR-0059 open question 1 for callers with no user.

### 10. Errors

| Code | Raised when |
|---|---|
| `VC001` | No principal for this transaction |
| `VC002` | A principal is already established in this transaction |
| `VC003` | Establishment attempted inside a savepoint or exception block |
| `VC004` | The credential reference is missing, expired, revoked or its user is disabled |
| `VC005` | The session role is a superuser, has `BYPASSRLS` or can write the context table |

These codes are provisional. Issue 1181's error registry assigns the final codes and the
host's mapping. Each is a server error or a `401` to the client, never a domain refusal.

### 11. Interim trust in the host credential

The mechanism protects the principal from SQL that runs after establishment in the same
transaction. It does not verify the caller's credential. The database trusts the application
login role to report the credential it authenticated.

Anyone who holds that login's password, or who can run arbitrary SQL through it, can therefore
impersonate any authenticated user and claim any credential ceiling. That includes SQL
injection that can end the transaction and begin another. Such a caller can also create a
session or key for any user: directly while the host keeps write privileges on `sessions` and
`api_keys`, and through the login operation afterwards, because the host creates sessions
(ADR-0059 decision 3a). The entry points' checks stop host bugs, not a compromised host.

**The later steps are a sequence** (answered question 5). None is designed here.

1. **Hash session keys at rest**, as API keys already are
   ([issue 1209](https://github.com/datagen24/victual/issues/1209)). Done 2026-12-28: since
   migration 0321, `sessions.session_key` holds the SHA-256 of each session key. This needed
   no record.
2. **Database verification of presented Classic credentials.** The entry points take the
   session secret or the API key itself and verify it by hash with the built-in `sha256()`.
   Password verification can follow with `pgcrypto`, a trusted extension that handles bcrypt.
   This covers Classic and OAuth installs. It needs its own record, superseding the
   authentication part of ADR-0059 decision 3a.
3. **Database verification of OAuth access tokens** (ADR-0055), if OAuth-only installs become
   the norm, once RS256 in PL/pgSQL has been measured.

Steps 2 and 3 are the later steps that remove the trust ADR-0059 decision 3c requirement 3
names: step 2 for Classic credentials, step 3 for OAuth access tokens. After them, the database
no longer accepts the host's account of which credential it authenticated; it verifies the
presented secret or token itself. What no step removes is a compromised host's use of the
credentials presented to it while it is compromised. Verification narrows impersonation from any user at any time to the users
whose credentials reached the host during the compromise. Token lifetimes bound the third step
further.

The third step is bounded by three facts:

- PostgreSQL ships no signature verification. `sha256()` is built in and `numeric`
  arithmetic is exact, so RS256 verification in PL/pgSQL is possible in principle and has not
  been measured. ES256 in PL/pgSQL is not practical. Requirement 7 rules out an extension that
  is not trusted or documented as installed.
- The workload that installs the signing keys becomes the trust anchor, in place of the host.
- Classic mode (ADR-0055 decision 9) has sessions and static keys and no token. On Classic
  installs, step 2 is the step that removes the trust.

### 12. Security tests

The implementation adds two pgTAP files to `.devtools/pgtap/`, numbered when they land, and
lists them in its completeness list.

- **Context integrity**, run by `pg_prove` connected as the application login role.
- **Privilege boundaries**, run as the same login role, reading the catalog.

The fixture rows (users, sessions, keys, scopes, a package version and service credential)
are committed by the migrating role before the files run. The context tests need several
committed transactions and savepoints, so the context file does not wrap itself in one
transaction.

A `pgtap` phase that connects as `PGUSER` cannot run them: a superuser bypasses every
privilege and is refused at establishment. `run-tests.sh` gains a phase that provisions roles
with `deploy/postgres/roles.sql`, migrates as the migrating role and runs these files as the
login role. At least one CI job runs it with a non-default prefix. At least one runs it
through PgBouncer in transaction mode.

| Requirement | Test |
|---|---|
| 3c.6 context | A second establishment in a transaction is refused, for another user and for the same user. |
| 3c.6 context | Setting `victual.user_id` and another `victual.*` setting, and changing `search_path`, leaves the principal and its leaves unchanged. |
| 3c.6 context | Temporary tables named `principal_context`, `sessions`, `users`, `api_keys` and the permission tables, holding forged rows, are not read, before or after establishment. |
| 3c.6 context | A control function without `search_path` is shadowed by the same temporary table, so the test can fail. |
| 3c.6 context | Establishing inside a savepoint or exception block is refused. After `ROLLBACK TO`, no principal exists. |
| 3c.6 context | After establishment, rolling back to a later savepoint keeps the principal, and a new establishment is still refused. |
| 3c.6 context | A missing principal fails closed, with and without an assigned transaction id, in `current_principal()`, `holds()`, a domain write and the read-policy function. |
| 3c.9 | A committed or rolled-back principal is absent in the next transaction on the same connection. |
| 3c.10 | Two keys of one user with different subsets each receive only their own leaves, through a domain write and through the read-policy function. |
| 3c.10 | After establishment, a session, another key, a token or a service credential cannot replace the principal. |
| 3c.10 | A service credential resolves to its package version's leaves, has no user, and holds no leaf of the administrator who provisioned it. |
| 3c.10 | A read-only key cannot write. A key leaf the owner lacks is not effective. |
| Host bugs | Disabled, expired and revoked credential references are refused. |
| 3c.6 privileges | The login role cannot select, insert, update or delete the context table, or execute `record()`. |
| 3c.6 privileges | The login role cannot write a table whose direct writes a unit revoked. |
| 3c.6 privileges | No function in the mechanism's or a unit's schemas grants `EXECUTE` to `PUBLIC`, including one dropped and recreated without a `REVOKE`. |
| 3c.6 privileges | Each owner role is `NOLOGIN NOINHERIT`, a member of no role, holds no `CREATE` on any schema, and holds exactly the table privileges its functions need. |
| 3c.6 privileges | No schema in a `SECURITY DEFINER` function's `search_path` or schema-qualified references, other than `pg_temp`, allows `CREATE` to any login role, and `pg_temp` is last. |
| 3c.6 privileges | The login roles are members of no owner role and cannot `SET ROLE` to one. |
| 3c.6 privileges | A domain-scoped login role cannot execute another domain's entry points without an explicit grant (once a second login role exists). |
| Decision 3 | A superuser session and the migrating role are refused at establishment. |
| Decision 3 | The host's start check refuses readiness for a superuser or `BYPASSRLS` login, and names the cause. |
| Decision 2 | Each special-purpose key type's package version 0 grants exactly what today's host checks allow on its routes. A special key holds no leaf outside its package and no `ADMIN`. |
| Decision 2 | `establish_api_key` refuses each special-purpose type and an unregistered type with `VC004`. `establish_special_key` refuses each user-issued type and an unregistered type. The registry's user-issued set equals the host's `ApiKeyService::USER_ISSUED_KEY_TYPES`. |
| Decision 1 | A `special_key` row with `user_id` set, or with `ceiling_kind` `none`, fails its constraint. An `ADMIN` owner's special key holds only its package. |
| Decision 6 | Each area's entry point refuses an event type registered to another area, and an event without a version. Each wrapper's area constant matches the one owner role holding `EXECUTE` on it. No role but `events_owner` can execute the core. No area owner can write the outbox directly. |
| Decision 7 | Two purposes bound to one role, and a configured name that differs from the recorded binding, both stop the runner. A per-role login name passes when the connection user matches it, a mismatch in either direction stops the runner, and the prefix alone reproduces `victual_migrate` and `victual_app`. |

## Requirement traceability

| ADR-0059 3c requirement | How this record meets it | Spike evidence |
|---|---|---|
| 1. Not a custom setting | Decision 1: a table row; decision 9: no check reads a setting | Probes 33, 34 |
| 2. The actor cannot be replaced | Decisions 1, 3 and 5: set once, top level only, writable only by the owner role, names resolved in `pg_catalog`, failing closed | Probes 4 to 32, 88 to 92 and 102 to 104 |
| 3. Interim trust documented | Decision 11: steps 2 and 3 remove it, for Classic credentials and OAuth tokens; the residual a compromised host keeps is stated | Not applicable |
| 4. No direct writes once migrated | Decision 6 gives each area an owner; decision 7 keeps login roles out of owner roles. Revocation stays per unit (issue 1182). | Probes 56, 76 to 79, 130 to 137 |
| 5. `SECURITY DEFINER` safeguards | Decisions 5 and 6 | Probes 57 to 75, 80 to 87, 122 to 129, 138 to 177; recreate check |
| 6. Security tests | Decision 12 | The spike probes are the prototype |
| 7. Database-level privileges only | No setting, library, extension or untrusted language. `roles.sql` is the operator's provisioning step, and today it refuses any role but a superuser, because it switches off statement logging before it sends the passwords. No migration or runtime step needs more than privileges inside the database. | All migrate and probe steps ran as non-superusers |
| 8. Configurable role names | Decision 6 weighs the split and records it; decision 7 makes the names configurable | Two prefixes on one server, two owner roles named one by one, and the runner's refusals |
| 9. Safe under pooling | Decision 8 | Probes 35, 36; PgBouncer check |
| 10. Credential restrictions | Decisions 1, 2 and 4; `special_key` is an interim service-credential principal (decision 1) | Probes 38 to 51, 96 to 109 |

## Consequences

- **Each request costs about 0.3 ms for the joint prologue, plus about 0.23 ms per permission
  check.** Measured on 2026-12-28 with ADR-0062's method (`pgbench -M prepared -c 1`, seven
  paired rounds; workflow run 52322259342):

  | Part | 15 | 16 |
  |---|---|---|
  | ADR-0062's prologue alone | +0.121 ms | +0.087 ms |
  | Establishing inside that prologue | +0.175 ms | +0.184 ms |
  | Joint prologue in all | +0.297 ms | +0.271 ms |
  | Each `holds()` | +0.224 ms | +0.237 ms |

  Establishing in a separate statement would cost about 0.23 ms more than the joint prologue.
  The per-check term scales with the checks a request makes, so issue 1179 measures whole
  requests and their `holds()` counts on the busiest read pages against issue 1159's bounds.
  The 2026-12-01 spike, with four clients and a different method, measured 0.495 ms for
  today's transaction shape and 1.12 ms with establishment and one `holds()`; assigning the
  transaction id and committing cost about 0.03 ms there.
- **Every authenticated request consumes a transaction id and writes one row.** On a
  household instance the transaction-id consumption is far below what autovacuum's
  wraparound protection handles. The table holds about one row per server backend, plus the
  rows of exited backends until the sweep runs.
- **Development and test setups provision real roles.** Under answered question 3, no setting
  disables the refusal. The suite, the development compose file, the demo and `run-app`
  flow, and CI run `roles.sql` or an equivalent fixture, and connect the application as the
  application login role. The superuser is used for setup only. Setups that connect as a
  superuser cannot establish a principal.
  `run-tests.sh` and the PHPUnit phases it runs connect as `PGUSER`, which defaults to
  `victual`, and CI's `postgres` service creates that user as its superuser
  (`POSTGRES_USER` in `.github/workflows/tests.yml`). Every phase that exercises a unit
  enforcing authorization in the database must connect as a provisioned login role, which
  issue 1179's completion criteria already require of the suite.
- **The operator provisions nine roles instead of two,** once, with a prefix and optional
  per-role names. A deployment
  that already ran `roles.sql` re-runs it before the first upgrade that needs the new roles,
  and the migration stops with a named role until it does.
- **Read-only transactions and standbys cannot carry a principal.** A future read replica for
  request traffic would need another storage design. No such replica is planned.
- **Tooling has no principal.** Migrations, `bin/` commands, the outbox drainer and the state
  publisher run without one, are authorized by their database role, and cannot call an
  entry point that requires a principal (ADR-0059 decision 4, readers outside the API).
- **The special-purpose keys get an interim principal** with a fixed package per key type
  (decision 2). The move to service accounts later changes their credentials, not their
  permissions.
- **Audit records can name the credential.** The principal row carries `credential_id`, so a
  write function can record which key, grant or service credential acted.

## Options considered

- **A host-asserted custom setting.** Rejected by ADR-0059 requirement 1: any role can set
  one (PostgreSQL behaviour item 1).
- **A signed custom setting.** The entry point writes the principal and an HMAC keyed by the
  transaction id, with the secret in a table only the owner reads. A caller cannot forge one,
  but it can clear it and call the entry point again, so set-once still needs a marker in a
  table. That table is the whole of decision 1, and the signature adds a secret to manage.
- **A temporary table created by the owner, `ON COMMIT DROP`.** It would work in read-only
  transactions. It lives in the caller's writable temporary schema, so the caller can create a
  same-named table first, and every request would create and drop a catalog entry. Rejected
  under requirement 2.
- **One database role per Victual user, switched with `SET LOCAL ROLE`.** Rejected. The login
  role must be a member of every user role, so it can switch to any of them at any point in
  the transaction (item 3), which fails requirement 2. It also needs a role per household
  member, which the operator would provision (requirement 8), with churn from SCIM
  provisioning (ADR-0058). Its trust in the host credential is the same as this record's.
- **A C extension that defines a protected setting or a transaction hook.** Rejected by
  requirement 7.
- **Freezing the effective leaf set at establishment.** Cheaper per check, but it would read
  permissions before ADR-0018's lock is taken (decision 4). Rejected.
- **Database verification of the OAuth access token now.** Not chosen now. It is the third
  later step in decision 11. Classic mode has no token, and signature verification in the database is
  unmeasured.
- **Database verification of Classic credentials now.** Not chosen now. It is the second later
  step in decision 11. The host would pass the presented session
  secret or API key, and the database would hash it and look it up. That limits the host to
  principals whose secrets pass through it or that it creates at login. It moves credential lookup out of
  the host, which ADR-0059 decision 3a assigns to the host, so it needs a superseding decision.
  Session secrets would first need hashing at rest (answered question 5, issue 1209).

## Acceptance prerequisites

1. The maintainer answers open questions 1 to 6. Met 2026-12-27; see "Answered questions".
2. The spike passes on PostgreSQL 15 and 16 at the accepting commit
   (`.devtools/spikes/trusted-actor-context/run.sh`), and the accepting pull request records
   the run. The run also covers the answers' additions:
   - the cost of establishing a principal on a read path, measured next to ADR-0062's
     off-cost figures;
   - `establish_special_key()` with one package;
   - `record_integration_event()` refusing another area's event type;
   - the start check refusing a superuser login;
   - per-role name overrides.

   **Evidence, 2026-12-28.** The spike is
   [`.devtools/spikes/trusted-actor-context/`](../../.devtools/spikes/trusted-actor-context/README.md)
   at `c9c2b2f`, run by the
   [`spike-adr0063` workflow](../../.github/workflows/spike-adr0063.yml) in
   [workflow run 52322259342](https://github.com/datagen24/victual/actions/runs/52322259342).
   The run checked out that branch merged with `master` at `2793afa`, as merge commit `f95cb6a`.
   It ran against `postgres:15` (15.20) and `postgres:16` (16.16), each on its own
   GitHub-hosted runner with 4 CPUs, with `psql` and `pgbench` 18.7, and PgBouncer 1.26.1.

   Every case passed on both versions, in both databases: 177 probes as the application login
   role, 19 cases in `run.sh`, and the pooling check. The 2026-12-01 probes passed again. The
   spike README lists each case with its probe number, and the full output is in the spike
   directory. A second run in a cloud development container, PostgreSQL 15.20 and 16.16 on 4
   CPUs, passed the same cases.
   - **Read-path cost.** ADR-0062's method: `pgbench -n -M prepared -c 1 -j 1 -T 10` as
     `victual_app` over TCP, seven interleaved rounds, medians of the paired per-round
     differences with minimum and maximum. Each transaction reads one row by primary key.

     | Measure | PostgreSQL 15.20 | PostgreSQL 16.16 |
     |---|---|---|
     | ADR-0062's prologue, as recorded in ADR-0062 (a one-row `INSERT`, other runners) | +0.137 ms | +0.081 ms |
     | ADR-0062's prologue on this read, this run | +0.121 ms (0.116 to 0.123) | +0.087 ms (0.078 to 0.092) |
     | Establishing a principal inside that prologue | +0.175 ms (0.171 to 0.183) | +0.184 ms (0.181 to 0.191) |
     | The joint prologue in all, over a read of 0.350 ms and 0.232 ms | +0.297 ms, +86% | +0.271 ms, +116% |
     | Establishing as a second statement instead | +0.248 ms more | +0.216 ms more |
     | One `holds()` call in the read | +0.224 ms | +0.237 ms |

     The principal costs 1.4 to 2.1 times what ADR-0062's prologue costs. Sharing the prologue's
     statement saves 0.22 to 0.25 ms over a separate statement, which is more than one round
     trip (+0.079 to +0.105 ms). With one `holds()`, a read costs about 0.5 ms more than
     today's on both versions.
   - **`establish_special_key()`** with the label renderer's package version 0: it records a
     `special_key` principal with no user and no service account, holds the package's two
     leaves and none of its owner's, `ADMIN` included, and ignores a version 1 that holds
     `ADMIN`. An expired key, a key type without version 0, a user-issued key and a missing key
     are refused with `VC004`. The spike's `establish_api_key()` also refuses a special-purpose
     key (probe 109). Decision 2 does not say that it must; without it, a special key would
     establish a `user_api_key` principal with its owner's whole permission set.
   - **`record_integration_event()`**, owned by `events_owner`: the events owner holds `INSERT`
     on the outbox and `SELECT` on the registry and nothing else, and no area owner can write
     the outbox. An event with no version, an unregistered version or an unregistered type is
     refused. As decision 6 writes it, one function for every area, it does **not** refuse
     another area's event type: from the stock owner it accepted a labels event (probe 121).
     Inside a `SECURITY DEFINER` function `current_user` is the events owner and
     `session_user` the login role, so the function cannot tell which area called. The spike's
     variant, one entry point per area whose `EXECUTE` only that area's owner holds, refused it
     (probes 112 to 115).
   - **The start check** reported `ready` for the application login role and refused readiness
     with a named cause for a superuser, a `BYPASSRLS` login, the migrating role, an
     unrelated login role and a login role holding `INSERT` on the context table. Establishment
     refused the same roles with `VC005`.
   - **Per-role names.** `spike_b` ran with `DB_ROLE_PREFIX=hh2_victual_` and two owner roles
     named one by one. The nine roles were bound, and the install took every name from the
     binding. The runner stand-in stopped, leaving the binding unchanged, on an invalid name,
     two purposes on one role, an owner role that could log in or had `INHERIT`, a renamed
     role, and the new name without the rebind flag. With the flag it recorded the new name.
   - **The joint prologue.** One bound-parameter `SELECT` right after `BEGIN` set ADR-0062's two
     values and established the principal, in either order. A rollback to a later savepoint kept
     both. A prologue naming an expired session failed whole and aborted the transaction.

   The `record_integration_event()` case failed as decision 6 was first written. The
   maintainer decided on 2026-12-28 for one entry point per area, the spike's variant, which
   passed (probes 112 to 115); probe 121 now shows the rejected design.

   **Met 2026-12-28.** The spike ran at the record's text as amended, `master` `f0269b2`, through
   `workflow_dispatch`:
   [workflow run 52355276800](https://github.com/datagen24/victual/actions/runs/52355276800).
   On PostgreSQL 15.20 and 16.16, all 177 probes and every `run.sh` case passed, including the
   pooling check. The spike does not build decision 2's `api_key_types` registry, decision 7's
   resolved-name check on the login roles or decision 1's `subject_user_id`; it shows the
   behaviour they guard, and decision 12's tests cover them in issue 1179.
3. The requirement traceability table is checked against ADR-0059 decision 3c's text at the
   accepting commit.

   **Evidence, 2026-12-28.** Checked against ADR-0059 decision 3c at `master` `2793afa`, where
   ADR-0059 last changed in `53fefba`, its acceptance. Each row was read against every bullet
   of its requirement and against the decisions it cites.

   | Requirement | Result | Note |
   |---|---|---|
   | 1. Not a custom setting | Matches | Decisions 1 and 9; probes 33 and 34. |
   | 2. The actor cannot be replaced | Matches | Every bullet and the closing sentence are met by decisions 1, 3 and 5. The evidence column now adds the joint-prologue and special-key probes. |
   | 3. Interim trust documented | Matches, with a question | Decision 11 records that a compromised host credential can impersonate any user and claim any ceiling. 3c.3 asks for "the later step that removes that trust", and gives database verification of the OAuth token as its example. Decision 11 names three steps and states that none of them removes the trust for credentials that pass through a compromised host. |
   | 4. No direct writes once migrated | Stale, fixed | The row said decision 6 keeps login roles out of owner roles. Decision 6 says owner roles are members of no role; decision 7 says no application login role is a member of any role. The row now cites both. Probe numbers updated. |
   | 5. `SECURITY DEFINER` safeguards | Matches | Each bullet is met by decision 5 or 6, and the `EXECUTE` bullet also by decision 3. Probe numbers updated. |
   | 6. Security tests | Matches | Every privilege, context-integrity and credential-restriction bullet has a row in decision 12's table. |
   | 7. Database-level privileges only | Stale, fixed | The row said `roles.sql` needs a role that can create roles. Today's `deploy/postgres/roles.sql` refuses any role but a superuser. 3c.7 constrains the mechanism and the functions, which need no more than privileges inside the database, so the requirement still holds. |
   | 8. Configurable role names | Missing, fixed | 3c.8 also requires the record to weigh the owner-role split against the number of roles and record the choice. That is decision 6, which the row did not cite. |
   | 9. Safe under pooling | Matches | Decision 8; probes 35 and 36 and the PgBouncer check. |
   | 10. Credential restrictions | Matches, with a question | Decisions 1, 2 and 4 meet every bullet for the two kinds 3c.10 names: a user through a delegated credential, a service account through a service credential. Decision 2's `special_key` is neither; its permissions follow the service rule (probes 96 to 109). The row does not say how it fits 3c.10. |

   The fixes change the table only. The two questions were answered on 2026-12-28: decision
   11's steps 2 and 3 are the steps that remove the trust 3c.3 names, and `special_key` is an
   interim service-credential principal under 3c.10 (decision 1). Rows 3 and 10 now match.

   **Met 2026-12-28.**

Implementation is issue 1179's remaining work and is not a prerequisite. Its completion
criteria are in that issue.

## Answered questions

The maintainer answered these on 2026-12-27. The decisions above carry each answer.

1. **How many owner roles?** Seven: the six domain owners, and `events_owner` for the
   integration-event outbox, written only through `record_integration_event()` (decision 6).
2. **Do the special-purpose keys wait for service accounts?** No. They get an interim
   `special_key` principal with a fixed package per key type. That package becomes version 1
   of the service account's package when ADR-0057's service accounts land (decision 2).
3. **Is refusing a superuser or `BYPASSRLS` session right?** Yes, with no override.
   Development, test and CI environments provision and use real roles, and the host checks its
   role at start (decision 3).
4. **One prefix, or a name per role?** The prefix by default, with an optional name per role,
   strict validation, and a deliberate rename step (decision 7).
5. **Which later step removes the host's trust?** A sequence: hash session keys at rest
   (issue 1209), then database verification of presented Classic credentials, then of OAuth
   tokens. None is designed here (decision 11). Steps 2 and 3 are the steps that remove the
   trust ADR-0059 decision 3c requirement 3 names (maintainer, 2026-12-28).
6. **Are read-only request transactions needed?** No. Request transactions stay read-write,
   and a hot standby is not a supported target for them. The costs are stated and measured,
   and a future need gets its own record (decision 8).
