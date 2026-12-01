# ADR-0059: Domain logic lives in PostgreSQL, and the application host is a thin layer over it

- **Status:** **Accepted 2026-12-01.** Accepted as merged at `4e27049`, with all three
  acceptance prerequisites met; the accepting pull request records the evidence. The
  decision 3a inventory was audited at `3592fea`, with no code change before `4e27049`.
  Implementation stays gated per unit by decision 7.
- **Decider:** datagen24 (maintainer). Acceptance is its own pull request; see the
  lifecycle rule in [the index](README.md).
- **Recorded:** 2026-12-01, against `master` at `6a0c588`. This record changes no code and
  reserves no migration number.
- **Supersedes:** [ADR-0009](0009-database-as-the-logic-layer.md), rejected 2026-12-01 in its
  own lifecycle pull request. ADR-0009 argued for the same location of logic for a different
  reason, and limited it to reads. This record keeps ADR-0009's research and two of its
  findings (F1 and F2, generalized in decision 8), and replaces its justification, its scope
  and its acceptance gates.
- **Relationship:** depends on accepted [ADR-0008](0008-postgresql-only-runtime-engine.md).
  Keeps accepted [ADR-0005](0005-wire-contract-is-the-invariant.md) unchanged: no unit of
  work under this record moves the wire (decision 6). Keeps accepted
  [ADR-0010](0010-workload-standard.md)'s placement of PostgreSQL outside Victual's
  deployment (decision 5). Moves the policy decision of the redaction plan
  [19](../plans/19-rbac.md) piece 2 shipped into the database, and keeps its enforcement at
  the interface (decision 4). Keeps accepted
  [ADR-0057](0057-permissions-are-per-resource-leaves-assigned-through-roles-groups-and-service-packages.md)'s
  permission model and changes where it is enforced, not what it grants. Uses the access
  tokens of the Proposed
  [ADR-0055](0055-api-and-mcp-callers-present-oauth-access-tokens-from-a-swappable-authorization-server.md)
  only as a named later step (decision 3c requirement 3). Distinguishes its integration events
  from the consumption events of accepted
  [ADR-0041](0041-consumption-events-have-a-source-identity-and-explicit-reconciliation.md).
  Reduces what the dialect seam in the Proposed
  [ADR-0017](0017-doctrine-dbal-is-the-persistence-seam.md) has to carry. Rejected
  [ADR-0016](0016-schedule-expansion-in-the-application.md) no longer reserves any domain
  logic for PHP.
- **Referenced by:** tracking
  [issue 1173](https://github.com/datagen24/victual/issues/1173) and its units:
  - the read units [1160](https://github.com/datagen24/victual/issues/1160) to
    [1166](https://github.com/datagen24/victual/issues/1166) and
    [1180](https://github.com/datagen24/victual/issues/1180);
  - the write units [1167](https://github.com/datagen24/victual/issues/1167) to
    [1172](https://github.com/datagen24/victual/issues/1172);
  - event versioning, [1178](https://github.com/datagen24/victual/issues/1178);
  - the error registry, [1181](https://github.com/datagen24/victual/issues/1181);
  - the authorization follow-up, [1182](https://github.com/datagen24/victual/issues/1182);
  - the units the decision 3a inventory added at `3592fea`:
    [1186](https://github.com/datagen24/victual/issues/1186) (label identity),
    [1187](https://github.com/datagen24/victual/issues/1187) (user and role administration)
    and [1188](https://github.com/datagen24/victual/issues/1188) (userfields).

  The implementation prerequisites are
  [1157](https://github.com/datagen24/victual/issues/1157),
  [1158](https://github.com/datagen24/victual/issues/1158),
  [1159](https://github.com/datagen24/victual/issues/1159) and
  [1179](https://github.com/datagen24/victual/issues/1179). The related fix for
  session-scoped settings is [1183](https://github.com/datagen24/victual/issues/1183).

## Context

### Why ADR-0009 is rejected

ADR-0009's case was that PostgreSQL is always awake, so logic placed in views lets the
application pod scale to zero while Home Assistant and MCP still get answers. It made a
measured sleeping pod an acceptance gate, and said that if the pod does not sleep for other
reasons the record should be rejected rather than accepted in a smaller form.

That premise cannot be measured today, and the deployment does not depend on it. Checked
2026-12-01 against `6a0c588`:

- The application runs as one always-on replica
  (`deploy/helm/victual/templates/victual.yaml`, `replicas: 1`). No autoscaler in the chart
  scales it to zero.
- The MCP sidecar runs two always-on replicas
  (`deploy/helm/victual/templates/victual-mcp.yaml`, `replicas: 2`), and its tools call the
  application's API.
- Keycloak, which ADR-0055 and ADR-0058 add, is a further always-on component.

ADR-0009 also leaned against moving write logic, beyond two or three operations (its open
question 2). The direction the maintainer has chosen includes write logic, so accepting
ADR-0009 as written would record a narrower decision than the one being made.

### The direction now

Three facts drive this record.

1. **Several paths write to the database without going through the API's services.** The
   API and the web pages do, but so do the commands in `bin/` (`victual-db-import`,
   `victual-compact-stock`, `victual-migrate`) and an operator in `psql`. The label workers
   and the MCP sidecar hold no database credential and write through the API. An invariant
   held in PHP holds only for the paths that call the PHP service that implements it. An
   invariant held in PostgreSQL holds for every path.
2. **The host in front of the database is expected to change.** An API-first web interface
   is planned to replace the Blade pages, and replacing the PHP API host is under
   consideration. The less domain logic the host holds, the less a host change costs, and
   the parity of the old and new host can be checked with the existing contract snapshot.
   This record does not choose a replacement host or language.
3. **Much of the logic is already in the database.** Measured 2026-12-01 against
   `6a0c588` by counting `CREATE [OR REPLACE] VIEW|FUNCTION|TRIGGER` across `migrations/`
   and `db/pgsql/`: 326 view definitions, 136 function definitions and 262 trigger
   definitions. Stock quantities, lineage deltas, unit conversion caches and the
   label-retirement cascade already run there. The domain is split across two languages
   today. This record chooses which side the split moves toward.

### State of the tree the decisions start from

Checked 2026-12-01 against `6a0c588`. The decisions below describe a target, and these facts
describe the starting point, so that no requirement reads as already met:

- `victual_app` holds `SELECT, INSERT, UPDATE, DELETE` on every table
  (`deploy/postgres/roles.sql`). No table is protected from direct writes.
- The tree has no `SECURITY DEFINER` functions.
- The acting user is the custom setting `victual.user_id`. It is set for the whole session
  (`services/Database/PostgresDialect.php:699`, `set_config(..., false)`), and
  `victual_user_setting()` falls back to user 1 when it is unset
  (`db/pgsql/baseline/03_functions.sql:55`). Issue 1183 fixes the session scope.
- Read redaction is resolved and applied in PHP by `FieldPolicy` over the
  `permission_fields` table.
- One database refusal already uses an application SQLSTATE, `VQ952` (migration 0318). Its
  client text is extracted from the driver's message with a regular expression
  (`services/Database/ConversionChainRange.php:20-30`). Native constraint errors get
  specific client messages in two more ways: by matching the constraint name in the
  driver's text (`StockLocationConstraint`, `FiniteNumberConstraint`,
  `ConsumptionRefillService`), and by SQLSTATE plus operation
  (`GenericEntityApiController`'s `DELETE` reference refusal, `ConsumptionEventService`'s
  link refusal). Decision 2 lists them.
- The outbox (migration 0259) has a stable integer `id` and an `event_type`, and no
  version. The stock booking event is built by a PHP hook that runs just before commit.
- PostgreSQL is outside the chart; the operator provides it and creates its roles
  (ADR-0010; `deploy/helm/victual/values.yaml`).

## Decision

### Decision 1: Domain decisions are made in PostgreSQL by default

A domain decision is a rule that determines whether an operation is allowed, or what state
or value it produces. Examples are stock availability, booking eligibility, quantities and
lineage, valuation and other financial results, and permission checks where decision 3 places
them. Derived read state is a view or SQL function. A decision made on write is a function,
trigger or constraint. The host calls these operations and does not re-derive their results.

Formatting and presentation (currency, dates, display text), HTTP response construction and
side effects stay in the host under decision 3. A calculation done only to present a result is
not a domain decision.

Enforcement is by review. A pull request that adds domain-decision logic to PHP names its
decision 3 reason in the PR description. No CI check enforces this, because no heuristic
reliably separates domain logic from plumbing.

### Decision 2: The write path is in scope

The reason to move a write rule is that the database then enforces it on every path: the API,
the commands in `bin/`, an operator in `psql`, and any future host or integration. Each path
would otherwise implement the same stock, booking and financial rules separately, and they
would drift apart. Atomicity is not the reason: write paths already run in
`DatabaseService::InTransaction` since plan
[13](../plans/landed/13-write-path-transactions.md).

- **Form of a rule, in order of preference.**
  1. A constraint, for a simple invariant.
  2. An explicit function, for a domain operation the host calls by name.
  3. A trigger, only where enforcement or maintenance has to be automatic whichever path
     writes the row.

  A trigger is not a substitute for a named operation. A rule a caller is meant to invoke is a
  function.
- **Functions, not procedures.** Domain operations are PostgreSQL functions. Procedures,
  which can commit and roll back, are not used for domain operations.
- **Transaction ownership.** The host opens and ends every transaction. Database code runs
  inside the caller's transaction and never commits or rolls back on its own.
- **Error contract.** Domain errors use two channels. Expected domain refusals are returned as
  structured results; raised database errors enforce integrity and report exceptional
  failures.
  - **Validation refusals.** Domain operations perform validation in the established order
    before mutation. A refusal returns `ok = false`, a registered application error code, and
    structured JSONB context containing the parameters required to reconstruct the existing
    client-visible error. Validation and mutation execute within the same transaction and
    preserve the required concurrency guarantees.
  - **Integrity backstops.** Triggers and functions raise registered application SQLSTATEs
    in class `VQ`. Declarative constraints raise PostgreSQL's native integrity codes (class
    `23`: `23505` unique, `23503` foreign key, `23514` check, `23502` not null, `23P01`
    exclusion), which cannot be renamed. Raised errors map to fixed, parameter-independent
    messages. Constraints remain authoritative regardless of whether explicit validation has
    been performed.
  - **Native integrity codes.** The registry maps each native class-`23` SQLSTATE the schema
    can raise to a registered backstop entry. The mapping key is the SQLSTATE together with
    the operation the host invoked, which the host knows without reading any text. It is
    never the driver's text: the host does not identify the violated constraint from it.
    This applies equally to a violation raised at `COMMIT` by a deferred constraint, and the
    success response is built only after `COMMIT` succeeds. The mapped client response
    preserves today's response for that failure and that operation (decision 6).

    At `6a0c588`, most native class-`23` errors reach clients as one generic
    database-rejection message (`BaseApiController::WithoutDriverText()`). The exceptions
    found by the decision 3a inventory at `3592fea` fall into three groups.

    *Identified by reading the driver's text*, which decision 2 forbids:
    - `VQ952`, handled by `WithoutDriverText()` before its generic fallback;
    - a `23503` on `stock_location_id_fkey`, which `StockLocationConstraint` turns into a
      location message on writes, and into a different message on a location `DELETE`;
    - a `23514` on a `*_finite` check, which `FiniteNumberConstraint` turns into a message
      naming the column;
    - a `23505` on `ux_consumption_refill_orders_open` or `ux_consumption_refill_dates_live`,
      which `ConsumptionRefillService` turns into two different `409` refusals.

    *Identified by SQLSTATE and the operation, without reading text*:
    - any other `23503` on a generic entity `DELETE`, answered with "Object is still
      referenced by other objects; remove those references before deleting it"
      (`GenericEntityApiController::REFERENCE_REFUSAL_MESSAGE`), which differs from the
      response the same SQLSTATE gets on other operations;
    - a `23505` when linking a consumption event, answered with "That transaction cannot be
      linked" (`ConsumptionEventService`).

    *Host-owned file storage, outside the registry*: `DatabaseStorage::Create()` turns a
    `23505` on an existing file name into `FileAlreadyExistsException` ("Error while
    creating file …"). `FilesystemStorage` raises the same exception without SQL. An upload
    to an existing name returns that message as a `400` through the API's generic exception
    handling, with no race needed, and `StockService` catches the typed exception when it
    stores a product picture. File storage stays in the host under decision 3a, so this is
    not a domain refusal and the registry does not cover it. Both the client-visible `400`
    and its message, and callers' handling of the typed exception, are preserved.

    *Used for internal control flow, not as client refusals*: the `23505` that the two
    idempotency services catch to detect a lost race, and the race codes `PostgresDialect`
    tolerates while creating its change-time table. These keep working as they are, and the
    registry does not cover them.

    Issue 1181 moves every client-visible case onto the registry with its exact current
    status and text. The text-reading cases become validation refusals, and their parsing is
    removed. The operation-keyed cases keep the difference between their response and the
    same SQLSTATE's response elsewhere. Until then they all stay as they are.

    A native code alone does not identify a particular domain refusal, so it never acquires a
    new, specific client message. A violation a client can trigger, and for which today's behaviour gives a
    specific response, is caught by validation first, so the backstop's response does not
    change it.
  - **Error registry.** Each registered error defines its stable identity, category, HTTP
    status, message template, context schema and, where applicable, fixed backstop message.
    The host reconstructs the existing wire representation without parsing database
    diagnostics.
  - **Registry availability and compatibility.** The host maps every registered outcome
    after the failed transaction has been rolled back, or from a compatible mapping already
    available to it before the operation. It never depends on querying the registry inside a
    transaction that has failed, which PostgreSQL rejects. The registry and the host's mapping
    are versioned. The host detects a registry whose version is incompatible with its own
    mapping, and treats it as a deployment error: it reports the mismatch and does not render
    client messages from a mismatched registry. Tests cover mapping after rollback and
    detection of an incompatible version. Issue 1181 chooses the mechanism.
  - **Transaction completion.** The host centrally manages transaction completion. Returned
    refusals, malformed results and raised errors require rollback. A successful operation
    result does not constitute a successful request until the transaction commits.
  - **Diagnostic independence.** PostgreSQL MESSAGE, DETAIL, HINT and CONTEXT remain
    diagnostic information only. Neither error classification nor client-visible message
    construction depends on diagnostic text or the server's locale.
  - **Unexpected failures.** Unknown error codes, invalid context and malformed results follow
    the internal-error path. Unexpected backstop activation is recorded through operational
    telemetry. Native PostgreSQL transaction and infrastructure failures retain their
    appropriate handling.

  The two channels must preserve the existing API contract under decision 6. Fixed backstop
  messages do not authorize changes to the messages returned for expected domain refusals.

  The reason for two channels: PDO's `errorInfo` gives the SQLSTATE, a driver code and one
  string into which MESSAGE, DETAIL, HINT and CONTEXT are folded, and the server's
  `lc_messages` translates the labels in that string. Context carried inside a raised error
  therefore cannot reach the host without parsing text. Issue 1181 builds the registry and
  migrates `VQ952` onto it.

### Decision 3: The host keeps side effects and presentation, and authorization is split across three owners

#### 3a. Stays in the host

| Stays in the host | Reason |
|---|---|
| MQTT publishing and discovery, InfluxDB writes, outbox drain and dead-letter handling | Network side effects. The database decides what to publish and records it in an outbox; the host delivers it. |
| Label rendering, print delivery, file storage | Binary output and external devices. |
| External barcode lookups | Outbound HTTP. |
| Sessions, login throttling, password and API-key hashing, OAuth token validation | Secrets and authentication state. |
| Enforcing read authorization and field redaction (decision 4) | Enforced at the API boundary. The decision of what an actor may read is made in PostgreSQL. |
| Localization and display text | Presentation. Text reaches SQL only as a parameter. |
| The migration runner, demo data, the importer's orchestration | Tooling. |
| Request validation and wire shaping that the contract requires | The contract is enforced at the edge (ADR-0005). |

Request validation in the host covers syntactic validity, required fields, types, encoding and
malformed input. Domain validity, invariants, eligibility and state-transition rules belong in
PostgreSQL. The host must not become a second implementation of domain rules.

#### 3b. Authorization

| Responsibility | Owner |
|---|---|
| Authenticate the human or API caller | The host |
| Establish a trusted context for the transaction: the actor, the principal type and the credential's ceiling (3c requirement 10) | The host, through one gated database entry point |
| Enforce domain authorization on writes, using the principal's effective permissions | PostgreSQL write functions |
| Decide read authorization, using the principal's effective permissions | PostgreSQL, through the read-policy function (decision 4) |
| Enforce read authorization and redaction | The host, at the API boundary (decision 4) |

#### 3c. Requirements on the trusted actor context

The mechanism is chosen in its own ADR (issue 1179), accepted before any unit enforces
authorization in the database. In this record, "trusted actor context" means the whole
protected context of requirement 10: the actor, the principal type and the credential's
ceiling. That ADR meets these requirements:

1. **Not a custom setting.** Establishing the actor does not rely only on writing a custom
   setting. Any caller can change a custom setting, so it establishes no identity. A setting
   may carry a value for convenience, but no authorization check trusts it.
2. **The actor cannot be replaced.** Once the actor is established, later SQL run by the same
   application role cannot replace the actor that domain authorization checks read. The
   context:
   - Is set once per transaction.
   - Is set before any savepoint.
   - Fails closed when absent.
   - Is stored and protected through PostgreSQL privilege and execution semantics, not merely
     through schema placement, naming conventions or host application discipline.

   Its integrity must hold across transaction and subtransaction behaviour, including rollback
   to a savepoint. A caller must not be able to substitute the actor by changing a setting,
   shadowing an object or invoking another permitted database operation.
3. **Interim trust is documented.** The ADR records the interim trust placed in the host
   credential, including that a compromised host credential can impersonate any authenticated
   user and claim any credential ceiling. It names the later step that removes that trust, such as database verification of
   the caller's OAuth token (ADR-0055).
4. **No direct writes once migrated.** The host role holds no direct write privilege on a
   domain-managed table once every writer of that table goes through controlled database
   operations.
   - Revocation happens table by table, and each unit states which tables it brings under this
     rule.
   - Until a table's write access is revoked, its functions' checks protect against host bugs,
     not against bypass. Records and pull requests say so.
   - A table's authorization migration is complete only when the host role's direct write
     privileges on it are revoked, or their retention is justified by a separately accepted
     architectural decision. Identifying the remaining writer or the unfinished migration
     work does not satisfy completion.
   - For tables brought under this rule, application roles receive only the read and
     function-execution privileges required for their responsibilities. Direct write
     privileges are revoked as part of the migration of each table to controlled database
     operations.
   - Domain-scoped application login roles (as defined in 3d) must not receive membership in
     function-owner roles, and cannot obtain their privileges through role inheritance or
     membership.
5. **`SECURITY DEFINER` safeguards.** `SECURITY DEFINER` is used only for entry points whose
   callers lack the underlying table privileges. Every such function:
   - Is owned by a dedicated, non-login, least-privilege role.
   - Has an owner role that holds only the privileges required by the function, does not
     inherit privileges, and is not a member of any role with broader privileges.
   - Uses separate owner roles by domain area so that no single function-owner role holds
     write access to every domain table.
   - Resolves objects through an explicit `search_path` or through schema-qualified object
     names. Every schema in that `search_path` other than `pg_temp` is trusted: neither the
     caller nor any application login role can create objects in it. `pg_temp`, the
     session's temporary schema, is normally writable by the caller, so it is listed last
     explicitly, and every object the function relies on resolves in a trusted schema before
     `pg_temp` is reached. Placing `pg_temp` last does not by itself make a `search_path`
     safe. A schema-qualified reference names a trusted schema in the same sense.
   - Has `EXECUTE` revoked from `PUBLIC` in the same transactional migration that creates it,
     before any application connection can see the function.
   - Is covered by default privileges configured for every role that creates functions,
     globally revoking default `PUBLIC` execution privileges. This protection must remain
     effective after a function is dropped and recreated.
   - Has `EXECUTE` granted only to the application and internal roles that need it.

   Function creation and privilege configuration must not expose an interval in which an
   application role can execute a newly created function through the default `PUBLIC` grant.
6. **Security tests.** pgTAP tests verify both kinds of boundary.

   **Privileges:**
   - A role without the required grant is refused.
   - The host role cannot write a table whose direct write privileges have been revoked.
   - `EXECUTE` is not open to `PUBLIC`, including after a function is dropped and recreated.
   - Each function-owner role holds no membership or privilege beyond what its functions
     require.
   - No non-temporary schema in a `SECURITY DEFINER` function's `search_path` allows
     `CREATE` to the caller or to any application login role, and `pg_temp` is listed last.
   - Every schema a `SECURITY DEFINER` function names in a schema-qualified reference is
     trusted in the same sense.
   - A temporary object the caller creates with the same name as an object the function
     relies on does not shadow it: the function still resolves the protected object.
   - Tests must verify that each domain-scoped application login role (as defined in 3d)
     cannot execute or access another domain's protected functions or tables without an
     explicit grant.
   - The actual application login roles are tested, not just synthetic test roles.

   **Context integrity:**
   - A second actor assignment in a transaction is refused.
   - Setting a custom setting does not change the checked actor.
   - A shadowing temporary table is not used.
   - Rolling back to a savepoint does not open a window to replace the actor.
   - A missing actor fails closed.

   **Credential restrictions (requirement 10):**
   - Two credentials of the same user with different restrictions each receive only their
     own effective permissions, on both the write path and the read-policy path.
   - An attempt to replace or widen the credential ceiling or principal type within a
     transaction, after the context is established, is refused.
   - A service credential resolves to its API role package, never to a user's permissions.
7. **Database-level privileges only.** The mechanism, the domain functions and the
   read-policy function must work with privileges granted inside the application database.
   They must not require:
   - superuser;
   - `ALTER SYSTEM`;
   - `shared_preload_libraries` or `session_preload_libraries`;
   - any server-level parameter;
   - an untrusted procedural language;
   - an extension beyond those the supported PostgreSQL versions ship as trusted or that the
     operator documents as installed.
8. **Operator-provisioned roles with configurable names.** Roles are created by the operator
   through `deploy/postgres/roles.sql`, never by a migration: `victual_migrate` is
   `NOCREATEROLE`. Role names are global to a PostgreSQL server, so every role the mechanism
   introduces (login roles, owner roles) must have a configurable name or prefix, and
   migrations and the application must refer to the configured names. The ADR must weigh how
   finely owner roles are split by domain against the number of roles an operator provisions,
   and record the choice.
9. **Safe under connection pooling.** The context and every domain operation must be correct
   under transaction-mode pooling, as decision 8 requires of every application connection.
   Everything they rely on is scoped to the transaction.
10. **The context carries the credential's restrictions, not only the actor.** The protected
    context records the authenticated principal:
    - the principal type: a user acting through a delegated credential (a session, a user
      API key, a user-delegated token), or a service account acting through a service
      credential (ADR-0057 decision 7);
    - the acting user, for a delegated principal;
    - the credential's ceiling: a scoped key's permission subset (ADR-0044), a token's
      scopes (ADR-0055), or a service credential's API role package version (ADR-0057).

    Write authorization (3b) and the read-policy function (decision 4) evaluate that
    principal's effective permissions:
    - for a user-delegated credential, the intersection of the user's effective permissions
      and the credential's ceiling (ADR-0044 decision 2; ADR-0057);
    - for a service credential, the permissions of its pinned API role package version, with
      no acting user and no intersection with any user's permissions.

    Neither path resolves the owner's full permission set for a restricted user-delegated
    credential. Neither applies any user's permissions to a service credential, including
    those of the administrator who provisioned it.

    The principal type and the ceiling are established together with the actor, under
    requirement 2's rules: once per transaction, before any savepoint, failing closed when
    absent. Neither can be replaced or widened later in the transaction.

These requirements are part of this ADR. Under ADR-0006, a breach of any of them is a security
finding.

#### 3d. Domain-scoped application credentials

Application interfaces use independently credentialed, domain-scoped database logins.

Each login receives only the database privileges required by its responsibilities. Separate
credentials must represent actual privilege boundaries; sharing a broadly privileged credential
between interfaces does not provide isolation.

Domain-specific function-owner roles are separate from application login roles. Application
logins cannot assume, inherit or otherwise obtain the privileges of function-owner roles.

This establishes a migration path toward smaller, independently deployable API interfaces
without requiring domain logic to move out of PostgreSQL.

Cross-domain operations must have explicit, controlled interfaces and ownership. Domain
separation must not be used as a reason to grant every application role broad access to every
other domain.

A PostgreSQL transaction runs on one connection under one application login. A cross-domain
operation that must be atomic is exposed as one database operation, executable by the login
that initiates the transaction. Its implementation may coordinate operations owned by multiple
domains, but it must preserve a single transaction boundary; it must not require separate calls
under separate application logins. The initiating login needs execution privilege on the
operation's entry point. It does not thereby receive direct write access to the tables of every
participating domain.

The current host is one application interface and may hold one application login granted
execution privileges on the domains it orchestrates. Domain-scoped credentials are intended to
limit access by interface, not to prevent atomic operations across domains. Future interfaces
must preserve this distinction when assigning credentials and defining cross-domain operations.

The current host may continue to orchestrate multiple domains. Future interfaces can be
separated incrementally without changing the underlying domain authority.

#### 3e. Asynchronous integration

Domain operations may record integration events in a transactional outbox as part of the same
transaction that commits the corresponding domain change.

The database records domain state changes and the intent to publish. The host or dedicated
messaging infrastructure is responsible for delivering those records to external systems and
downstream consumers. An integration event is recorded whenever its domain change commits,
whether or not a consumer is configured. Whether and where it is delivered is decided by the
publisher's configuration.

Domain correctness must not depend on successful delivery to an external system.

The architecture must allow the outbox publisher and eventual message bus or pub/sub
infrastructure to be replaced without requiring domain rules to be rewritten.

Event delivery is expected to be at-least-once. Consumers must tolerate duplicate delivery
through stable event identifiers and appropriate idempotency or deduplication mechanisms.

Event contracts are versioned independently of the database's internal implementation. A
domain operation (command) and an event describing a successfully committed occurrence are
distinct concepts. Events must not describe domain changes that failed to commit.

These event-contract requirements apply to event types introduced or materially changed after
acceptance of this ADR. Existing event types must gain an explicit version through tracked
migration work (issue 1178); acceptance of this ADR does not imply that all existing event
types are already versioned.

The target is that the database operation decides that an event occurs and constructs it. A
host hook that writes the outbox inside the domain transaction satisfies atomicity, but it
leaves the event decision in application code, so another path that makes the same domain
change would record no event or a different one. Issue 1171 moves the stock booking event to
the target shape.

Retries, delivery acknowledgements, dead-letter handling and consumer recovery belong to the
messaging infrastructure, not to domain correctness.

Integration events described in this section are outbound records of committed domain changes
intended for delivery to other systems or consumers. They are distinct from the inbound
consumption events described in ADR-0041, which record externally occurring events such as a
dose being taken.

### Decision 4: Read authorization is decided in PostgreSQL and enforced at the interface

- **The decision.** PostgreSQL determines which objects and fields an actor may read. A
  database function evaluates `permission_fields` and the effective permissions of the
  authenticated principal, using the trusted context defined in decision 3c (requirement 10):
  - for a restricted user-delegated credential, the user's permissions intersected with the
    credential's ceiling;
  - for a service credential, the permissions of its pinned API role package version, with no
    acting user and no intersection with any user's permissions. The function returns an explicit
  object-level access decision and the fields hidden from that actor. It does not construct or
  redact the response.
- **Fail-closed behavior.** The policy function fails closed when trusted actor context is
  absent or invalid. It never defaults to user 1, another user, or a display-preference
  fallback. It does not accept caller-supplied actor identity, permissions or credential
  scopes as a substitute for trusted context.
- **The enforcement.** The interface applies the returned policy when constructing the
  response object, removing hidden fields so a redacted field is absent while a recorded NULL
  remains NULL. This preserves the existing wire contract. The interface must not infer
  redaction from a NULL value.
- **Why enforcement remains at the interface.** The interface constructs the response object
  and can omit individual keys without changing the meaning of NULL. Views and database
  functions do not redact fields by substituting NULL. PostgreSQL views and other database
  mechanisms may serve other authorization purposes, but they are not the chosen mechanism for
  field redaction under this response contract.
- **Readers outside the API.** Direct database readers such as operators using `psql`,
  administrative tools, and `bin/` commands are authorized by their database role, not by an
  implicit human actor. They must not assume that API field redaction has been applied. Any
  tool that presents data to a user must apply the appropriate read policy itself.
- **Integration events.** Outbound integration events are system records intended for defined
  infrastructure consumers. They are not redacted per human actor. Their payloads must contain
  only data appropriate for their intended consumer audience. Any interface that presents event
  data to a user applies the read policy before displaying it. Consumers that publish to
  audiences without an individual identity, including MQTT retained topics, must not publish
  fields that the read policy could hide from those audiences. In particular, MQTT payloads must
  not include prices, consistent with plan 18 Q8.
- **Terminology.** Integration events in this decision are outbound records of committed
  domain changes. They are distinct from the inbound consumption events described in ADR-0041.
- **Scope of the claim.** This decision does not claim that PostgreSQL prevents a compromised
  host from reading data it can already query. It decides where authorization policy is
  defined and how each interface applies it, consistent with the trust model in decision 3.
- PostgreSQL Anonymizer is not adopted.

### Decision 5: PostgreSQL is the component that stays awake

PostgreSQL remains independently available as the authoritative domain database. Application
workloads may scale, restart, or run on schedules without determining whether the database is
available.

- **Scheduled work.** Scheduled work, including draining the integration-event outbox, runs
  outside PostgreSQL as an infrastructure-managed workload. The current deployment uses
  Kubernetes CronJobs or Jobs started by infrastructure. The scheduling mechanism does not
  prescribe where PostgreSQL is hosted. No scheduled domain or integration work runs inside the
  database through `pg_cron`, and database triggers do not perform external delivery.
- **Outbox delivery.** The database records integration events atomically with their domain
  changes. An external worker or workload delivers those records and handles retries and
  delivery failures. `LISTEN`/`NOTIFY` may be used to wake a worker or reduce delivery latency,
  but notifications are best-effort and must not be required for correctness, eventual
  delivery, or retry behavior.
- **Extensions.** No domain logic or domain correctness depends on an extension that requires
  `shared_preload_libraries`. Observability and diagnostic extensions, including
  `pg_stat_statements` for issue 1158, may use it. The application must continue to function
  correctly when those optional extensions are absent; their absence may reduce observability
  but must not change domain behavior.
- **Hosting.** PostgreSQL may run inside the application's Kubernetes cluster or as an
  external self-hosted or managed PostgreSQL service. The hosting arrangement must provide the
  required availability, connectivity, security, and PostgreSQL compatibility. A service whose
  database compute automatically scales to zero or suspends until awakened by application
  activity is not a supported target. Managed PostgreSQL that remains available independently
  of application workload activity remains compatible.

This decision keeps the operational model proposed in ADR-0009 (its open question 3):
application workloads may sleep or scale independently; PostgreSQL remains available to serve
as the domain authority.

### Decision 6: The wire does not move

Moving logic into PostgreSQL is a refactor of where rules execute, not a change to the API
contract. The existing externally observable API behavior remains authoritative.

Each migration unit must demonstrate parity before and after migration using equivalent inputs,
fixtures, application state, and authorization contexts.

Parity includes:

- **Successful responses.** Preserve HTTP status, response structure, field presence,
  nullability, JSON types, and returned values. The response contract snapshot
  (`tests/Pgsql/ContractTest.php`) remains the structural baseline, supplemented by behavioral
  assertions where the snapshot does not establish value parity.
- **Error responses.** Preserve HTTP status, error body, and externally observable error
  semantics for every domain failure moved into PostgreSQL through decision 2's error registry.
  Where multiple domain constraints may be violated, preserve existing error precedence.
- **Row order.** Preserve existing client-visible ordering. Where SQL produces an ordered
  response, ordering must be explicit at the final response-producing query or aggregation
  boundary, including tie-breaking where required by existing behavior. Ordering must not
  depend on the query plan. This decision does not establish new ordering guarantees.
- **Numbers.** Preserve numeric values and their JSON representation, subject only to existing
  approved tolerances and exceptions under ADR-0005. Where accumulation order changes, use
  `stock_amounts_equal` within its established scope. Computational tolerance does not
  authorize changes to JSON types, domain decisions, or externally observable behavior outside
  the approved tolerance.
- **Timestamps and booleans.** Preserve the representations established by ADR-0027,
  including timestamp precision, UTC normalization, JSON boolean types, and null handling.
  Existing conversion layers may be retained or replaced by equivalent database-side
  conversion.
- **Redaction (R7).** Preserve the field-level redaction and whole-object gating currently
  enforced by `FieldPolicy`, including nested structures and the distinction between omitted
  and null fields. Existing price-visibility tests remain the behavioral oracle and must cover
  both permitted and restricted authorization contexts.

The pre-migration implementation establishes the behavioral baseline. Each unit must provide
evidence that the post-migration implementation satisfies that baseline. Where existing tests
do not establish the relevant behavior, the unit must add characterization tests against the
pre-migration implementation before relocating the logic.

These tests become permanent contract regression tests and must remain independent of whether
the underlying rule executes in PHP or PostgreSQL.

Any deviation from the established contract that is not already authorized by ADR-0005
requires a separate, approved decision under ADR-0005 before implementation. Such deviations
are outside the scope of this ADR and must not be introduced as incidental consequences of the
migration.

### Decision 7: Migration sequencing and implementation gates

The migration proceeds in independently reviewable units, each preserving the existing API
contract, security posture and persisted-state invariants.

The following prerequisites govern implementation:

- **Source-file organization (issue 1157)** gates every migration unit. New or modified views,
  functions and triggers follow the accepted source-file model. Numbered migrations remain
  responsible for stateful schema and data changes under that model.
- **Observability (issue 1158)** gates every write unit and any other unit whose acceptance
  criteria require correlated database telemetry.
- **Scaling bounds (issue 1159)** gate every unit that introduces or modifies a hot view or
  function.
- **Error registry (E0, issue 1181)** gates every unit that moves a domain refusal into
  PostgreSQL.
- **Trusted actor context (issue 1179)** gates every unit that moves authorization enforcement
  into PostgreSQL or depends on the database establishing a trusted actor identity.

Units that relocate domain logic without relocating authorization enforcement may proceed
before issue 1179. W3 and W4 are eligible for this transitional approach. Such units must:

- Preserve existing host-side authorization checks, their precedence, and their transactional
  and concurrency guarantees.
- Use `SECURITY INVOKER` and introduce no privilege elevation or additional authorization
  bypass paths.
- Preserve the existing security posture and demonstrate authorization parity through
  regression tests.
- Document the authorization responsibilities remaining in the host and the affected tables
  for which direct-write privileges remain.
- Identify tracked follow-up work responsible for completing authorization migration and
  revoking residual direct-write privileges. That follow-up is issue 1182. It completes only
  under 3c requirement 4's closure rule: residual direct-write privileges are removed, or
  justified by a separately accepted architectural decision.

Completion of a transitional unit establishes domain-logic migration, not completion of the
authorization migration required by decision 3c.

Every unit also meets these implementation requirements:

- Declarative constraints remain the preferred mechanism for enforcing persisted-state
  invariants. Where constraint evaluation would alter existing client-visible error
  precedence, the implementation must perform explicit domain validation in the established
  order before the relevant constraint is reached. Constraints remain the authoritative
  integrity backstop and must not be weakened or removed to accommodate error precedence.
- Explicit validation must not introduce time-of-check/time-of-use vulnerabilities. The
  implementation must preserve the required transactional and concurrency guarantees between
  validation and mutation.

The tracking issue and individual implementation issues must record these prerequisites as
explicit dependencies and mandatory acceptance criteria.

### Decision 8: Connections are transaction-scoped unless declared infrastructure

This applies across the architecture, including operations that need no trusted actor context.
Decision 3c requirement 9 applies it specifically to the actor context.

- **Application connections.** Request handling, domain operations, the read-policy function
  and any other work a host performs for a caller run on application connections. These
  operations must be correct whether or not a transaction-mode pooler sits between the host and
  database.
  - Transaction-dependent context is established after `BEGIN` and before any dependent query,
    including read-only operations.
  - Settings use `SET LOCAL` or `set_config(..., true)`.
  - Locks are transaction-scoped (`pg_advisory_xact_lock`, row locks).
  - Nothing relies on session state carrying over between transactions. Session-scoped
    settings, session-persistent temporary tables, `WITH HOLD` cursors and `LISTEN` are not
    permitted on application connections.
  - Prepared statements require a compatible driver and pooler configuration, or a driver
    execution mode that does not depend on session-persistent prepared statements. Supported
    configurations are documented and tested.
- **Infrastructure connections.** Work that requires session state, such as the migration
  lock, state-publication lock or a `LISTEN` wake-up, runs on explicitly managed
  infrastructure connections. These use a direct connection or a session-mode pool entry, as
  documented by the deployment.
  - Session advisory locks are acquired and released on the same physical database session,
    including exception paths.
  - Infrastructure connections are not returned to ordinary application use while holding
    session-scoped state.
  - Each infrastructure use is documented with its justification.
- **Origin.** This generalizes ADR-0009's findings F1 (session advisory locks under transaction
  pooling) and F2 (`LISTEN` requires a stable session), which apply whether or not a pooler is
  deployed today.

## Consequences

The consequences fall into the transitional state, while units land one at a time, and the
target state, once the units in issue 1173 and the authorization follow-up in issue 1182 are
complete. Where a consequence differs between the two, its paragraph says so.

**Authorization moves incrementally, and the transitional state is not a database boundary.**
Moving domain logic does not by itself establish a database authorization boundary. Until
issue 1179's mechanism exists and the applicable issue 1182 work is complete for a table, the
table stays directly writable by `victual_app`, and authorization stays in the host. A defect
in the host's checks is then not caught by the database. Transitional units must say so in
their pull requests (decision 7).

The target state is reached table by table, and only under 3c requirement 4's closure rule:
direct write privileges are revoked, or retained by a separately accepted decision. Listing a
table's remaining writer does not reach it.

In the target state the database enforces write
authorization for every path, with each credential's restrictions applied (3c requirement
10). A compromised host credential can still act as any authenticated user, under any
credential ceiling, until the later step named in 3c requirement 3. That is the current trust
level, documented rather than reduced.

**Domain-scoped ownership and credentials reduce privilege exposure and add operator work.**
Separate owner roles per domain and separate login roles per interface limit what one flawed
function or one leaked credential can reach. Each role is provisioned by the operator through
`deploy/postgres/roles.sql`, with a configurable name, on a server Victual may not administer
(decision 5; 3c requirements 7 and 8). Deployments carry more credentials, and the chart and
documentation must describe each one. Issue 1179 weighs how finely to split owner roles
against that burden.

**The two-channel error contract centralizes transaction handling in the host.** Every domain
operation returns one shared result type, and the host owns commit and mandatory rollback for
every outcome. The registry table and the host's mapping must stay synchronized. The registry
is the single definition, and the characterization tests required by decision 6 detect drift
in the text clients see.

Tests cannot detect a deployment that runs a host against a registry
of another version, so the versions are checked when the system runs (decision 2), and a
mismatch is a deployment error. During a rolling upgrade, old and new hosts may briefly meet
one registry version, and the registry's compatibility rule must allow for that. Issue 1181
builds this before any unit that moves a refusal.

**Transaction-mode pooling imposes an explicit connection lifecycle.** Application connections
establish their context after `BEGIN` in every transaction, including reads, and hold nothing
across transactions. Session-dependent work runs on separately managed infrastructure
connections. The tree does not meet this today: `victual.user_id` is set for the session, which
issue 1183 fixes, and the fix may bring read paths into explicit transactions or pass values
explicitly. Server-side prepared statements need a pooler that supports them or a driver mode
that avoids them.

**Repeatable object definitions make deployment ordering a design concern.** Under issue 1157,
views, functions and triggers are applied from source files after the numbered migrations.
Their dependency order must be managed, changes to output columns cascade through dependent
views, and a data migration must not read a repeatable object whose definition it does not
control. A release is a schema state: rolling an image back does not roll back behaviour once a
migration has run. `CREATE OR REPLACE VIEW` can only append columns, so changing an output
column is a drop and recreate of every dependent view.

**Database-side observability and scaling tests become part of maintaining the system.**
Failures move further from their causes: ADR-0003's seed incident surfaced two layers away as a
trigger refusal. Without issue 1158's correlated tracing, a write rule in a trigger cannot be
traced from an API failure. Without issue 1159's scaling bounds, a quadratic view is invisible
until the ledger grows, as `stock_edited_entries` was until migration 0302. Both are
prerequisites in decision 7 for this reason. Plan capture and statement statistics remain
optional, because an operator-provided server may not offer them (decision 5).

**Integration events accumulate whether or not they are delivered.** Events are recorded
whenever their domain change commits (3e). Undelivered rows for a consumer that is not
configured need a retention rule, which issue 1171 states for the stock booking event.

**The split across two languages narrows over time, and does not close.** Decision 3a's list
stays in the host permanently. Reading what a booking does means reading PL/pgSQL for the rule
and the host for its side effects.

**Coverage moves to a different measure.** The coverage floor in the
[constitution](../constitution.md) measures PHP lines. Logic that moves into SQL leaves that
measure and is covered by pgTAP instead. The pgTAP completeness list in
`.devtools/pgtap/README.md` and issue 1159's scaling tests are the measure for SQL logic. The
PHP ratchet is a percentage, so removing tested PHP lines can lower it. A pull request that
does so states the change and its cause.

**The SQLite differential comparison falls behind.** The harness in `.devtools/pgsql/`
compares against a SQLite side frozen at migration 0265. Logic that moves into
PostgreSQL-only SQL has no SQLite counterpart. Each unit states whether it retires or skips
the affected comparison.

**Deployment portability is kept.** No decision requires superuser, server-level configuration
or a particular hosting arrangement for PostgreSQL. Only a PostgreSQL service that scales to
zero is excluded (decision 5).

**A host replacement gets cheaper.** Once the units in issue 1173 have landed, the host holds
decision 3a's list, the API surface and the wire shaping. A replacement host is then a port of
that surface, verified with the contract snapshot and the characterization tests. Choosing one
needs its own record.

## Options considered

- **Accept ADR-0009 as written.** Rejected. It would record the scale-to-zero premise as the
  justification and a reads-only scope, neither of which matches the decision taken.
- **Revise ADR-0009 while it is Proposed.** Rejected. Rewriting its justification would remove
  the record of why the sleep argument was not enough. A new record keeps both.
- **Keep domain logic in PHP.** Rejected. Each invariant would hold only for callers that go
  through the PHP service, and a host change would mean rewriting the domain.
- **A host-asserted custom setting as the actor identity.** Rejected (3c requirement 1): any
  role can set one.
- **Raised errors carrying context in DETAIL.** Rejected (decision 2): the host could read the
  context only by parsing locale-dependent driver text.
- **Redaction by NULL in views, or PostgreSQL Anonymizer.** Rejected (decision 4): either
  makes NULL mean both "not recorded" and "hidden".

## Acceptance and implementation gates

Three categories are kept distinct. Only the first concerns this record's status.

| Category | Meaning | Where it is tracked |
|---|---|---|
| ADR acceptance | Agreement on the architectural direction and its constraints | The prerequisites below; the accepting pull request |
| Implementation prerequisites | Enablers that must land before the migration units they affect | Decision 7; GitHub "blocked by" links |
| Unit acceptance criteria | Evidence required before one implementation unit is complete | Decisions 3c, 6 and 7; each unit issue's mandatory criteria |

### Acceptance prerequisites

1. ADR-0009's rejection has merged, with a forward pointer to this record. Met 2026-12-01,
   [PR 1175](https://github.com/datagen24/victual/pull/1175).
2. The maintainer confirms decisions 1 to 8 as written in this reconciled text. Each decision
   was agreed individually on 2026-12-01; confirmation of the reconciled whole is outstanding.
   Any substantive amendment merges in its own pull request before the acceptance pull
   request. The acceptance pull request changes only the status line and index row, confirms
   the resulting text, and records the evidence for each prerequisite.
3. Decision 3a's list is re-checked against the tree at the accepting commit. Any service found
   holding domain logic that the list does not name is either added to the list with a reason,
   or filed as a unit under issue 1173.

Neither issue 1179's mechanism ADR nor its implementation is a prerequisite for accepting this
record. Decision 3c states the requirements that mechanism must satisfy, and decision 7 makes
it a prerequisite only of the units that move authorization enforcement, or that depend on the
database establishing a trusted actor identity. No implementation
prerequisite waits on another in a cycle: issues 1157, 1158 and 1159 depend on nothing in this
list, issue 1181 depends on 1157 and 1158, and issue 1179 depends on none of the units it
gates.

### Implementation prerequisites

| Prerequisite | Gates |
|---|---|
| [1157](https://github.com/datagen24/victual/issues/1157) source files | Every migration unit |
| [1158](https://github.com/datagen24/victual/issues/1158) tracing | Every write unit, and every unit whose criteria need correlated telemetry (including 1181) |
| [1159](https://github.com/datagen24/victual/issues/1159) scaling bounds | Every unit that adds or changes a hot view or function |
| [1181](https://github.com/datagen24/victual/issues/1181) error registry | Every unit that moves a domain refusal into PostgreSQL |
| [1179](https://github.com/datagen24/victual/issues/1179) trusted actor context | Every unit that moves authorization enforcement into PostgreSQL, or depends on the database establishing a trusted actor identity (R7, W6, the follow-up 1182) |

None of these starts a migration unit before this record is accepted. Issues 1157, 1158 and
1159 do not depend on acceptance and may land first.

## Open questions

Both questions are bounded. Neither reopens whether domain logic belongs in PostgreSQL.

1. **Whose settings does a caller with no user identity read?** The MQTT facts read
   `uihelper_stock_current_overview`, which depends on the acting user through
   `victual_user_setting()`. The state publisher has no user. The question is which settings
   the published state uses, and how that choice is expressed without falling back to user 1.
   Issue 1163 needs this answered before it starts.
2. **How is the stock booking core decomposed?** Decision 2 already puts its write rules in
   scope. The open question is which booking operations become database functions, in what
   split and in what order. Issue 1172 decides this after the lineage (1169) and availability
   (1166) units have landed and the remaining PHP is measured.

## Future architectural direction

This section records direction. It is not a decision, an acceptance prerequisite or an
implementation gate. The nine principles guide future decisions, and the decisions above
avoid creating dependencies that would prevent the progression below.

ADR-0059 establishes PostgreSQL as the authoritative owner of Victual's domain rules and
invariants. The host remains responsible for authentication, orchestration, external side
effects, presentation and API contracts.

This separation is intentional and establishes a foundation for a future architecture with
smaller, independently credentialed API interfaces and asynchronous integration.

### Architectural principles

1. **PostgreSQL owns domain truth.** Domain operations, authorization on writes, invariants and
   state transitions are enforced in the database, regardless of which authorized interface
   invokes them.
2. **Application interfaces are replaceable.** PHP is the current host, not a permanent
   architectural dependency. Future API interfaces may be smaller, independently deployable and
   domain-scoped. They must use appropriately restricted database credentials and must not
   reimplement domain rules.
3. **Domain changes and event records are atomic.** Where a domain operation produces an
   integration event, the domain state change and its outbox record are committed in the same
   PostgreSQL transaction. A committed domain change must not depend on a separate application
   action to create its corresponding event record.
4. **The database records; the infrastructure delivers.** PostgreSQL owns the durable record of
   the event and the intent to publish. The host or dedicated messaging infrastructure handles
   publication, retries, acknowledgements, dead-letter handling and delivery to external
   consumers.
5. **Asynchronous consumers are independent.** MQTT, InfluxDB, printing, analytics, external
   integrations and future services may consume events without becoming authoritative owners of
   the originating domain's invariants.
6. **Delivery is not domain correctness.** External delivery failure must not silently reverse
   or invalidate a successfully committed domain operation. Delivery status and recovery are
   operational concerns.
7. **At-least-once delivery is the baseline.** Consumers must tolerate duplicate delivery.
   Events have stable identifiers, and consumers use idempotency or deduplication where
   repeated processing would cause incorrect results.
8. **Event contracts are independent.** Events have explicit types and versions. Their
   contracts are independent of internal database schemas, PHP classes and API response shapes.
   Internal database refactoring must not inadvertently break downstream consumers.
9. **Cross-domain operations remain explicit.** Domain-scoped credentials and interfaces must
   not create uncontrolled cross-domain access. Operations spanning domains use deliberate,
   documented interfaces and transaction or asynchronous coordination appropriate to their
   consistency requirements.

### Evolution path

The intended architectural progression is:

- **Current:** move domain authority into PostgreSQL while retaining PHP as the primary host.
  This is the scope of this record and issue 1173.
- **Next:** introduce domain-scoped credentials, controlled database entry points and reliable
  transactional outbox publishing.
- **Future:** introduce smaller independently deployable API interfaces and a message bus or
  pub/sub infrastructure supporting independent consumers.

This is an architectural direction, not a requirement to introduce a message broker, split the
PHP application or adopt a particular messaging technology as part of ADR-0059. The decisions in
this ADR should avoid creating dependencies that prevent this progression.
