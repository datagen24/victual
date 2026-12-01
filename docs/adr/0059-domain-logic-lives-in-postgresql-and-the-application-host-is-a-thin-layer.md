# ADR-0059: Domain logic lives in PostgreSQL, and the application host is a thin layer over it

- **Status:** **Proposed.**
- **Decider:** datagen24 (maintainer). Acceptance is its own pull request; see the
  lifecycle rule in [the index](README.md).
- **Recorded:** 2026-12-01, against `master` at `6a0c588`. This record changes no code and
  reserves no migration number.
- **Supersedes:** [ADR-0009](0009-database-as-the-logic-layer.md), rejected in its own
  lifecycle pull request. ADR-0009 argued for the same location of logic for a different
  reason, and limited it to reads. This record keeps ADR-0009's research and two of its
  findings (F1 and F2), and replaces its justification, its scope and its acceptance gates.
- **Relationship:** depends on accepted [ADR-0008](0008-postgresql-only-runtime-engine.md).
  Keeps accepted [ADR-0005](0005-wire-contract-is-the-invariant.md) unchanged: no unit of
  work under this record moves the wire. Records the redaction mechanism that plan
  [19](../plans/19-rbac.md) piece 2 shipped. Reduces what the dialect seam in the Proposed
  [ADR-0017](0017-doctrine-dbal-is-the-persistence-seam.md) has to carry. Rejected
  [ADR-0016](0016-schedule-expansion-in-the-application.md) no longer reserves any domain
  logic for PHP.
- **Referenced by:** tracking
  [issue 1173](https://github.com/datagen24/victual/issues/1173) and its units
  [1160](https://github.com/datagen24/victual/issues/1160) to
  [1172](https://github.com/datagen24/victual/issues/1172); the implementation gates
  [1157](https://github.com/datagen24/victual/issues/1157),
  [1158](https://github.com/datagen24/victual/issues/1158) and
  [1159](https://github.com/datagen24/victual/issues/1159).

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

## Decision

1. **Domain logic is written in PostgreSQL by default.** Derived read state is a view or a
   SQL function. A domain rule applied on write is a function, trigger or constraint. New
   domain computation in PHP needs a reason from decision 3's list, stated in the pull
   request that adds it.
2. **The write path is in scope.** The reason to move a write rule is that the database
   then enforces it for every caller. Atomicity is not the reason: write paths already run
   in `DatabaseService::InTransaction` since plan
   [13](../plans/landed/13-write-path-transactions.md), as ADR-0009 benefit 3 records.
3. **These stay in the application host:**

   | Stays in the host | Reason |
   |---|---|
   | MQTT publishing and discovery, InfluxDB writes, outbox drain and dead-letter handling | Network side effects. The database decides what to publish and records it in an outbox; the host delivers it. |
   | Label rendering, print delivery, file storage | Binary output and external devices. |
   | External barcode lookups | Outbound HTTP. |
   | Sessions, login throttling, password and API-key hashing, OAuth token validation | Secrets and authentication state. |
   | Field redaction (decision 4) | A response-shaping step at the API boundary. |
   | Localization and display text | Presentation. Text reaches SQL only as a parameter. |
   | The migration runner, demo data, the importer's orchestration | Tooling. |
   | Request validation and wire shaping that the contract requires | The contract is enforced at the edge (ADR-0005). |

4. **Redaction stays at the API boundary.** `FieldPolicy` removes a field the caller may
   not see from the response object, so a redacted field is absent and a recorded NULL
   stays NULL. This is plan 19 piece 2's mechanism, in production since migration 0281.
   A view or function never redacts by returning NULL. PostgreSQL Anonymizer is not
   adopted. This answers ADR-0009 open question 4.
5. **PostgreSQL is the component that stays awake.** Scheduling uses a Kubernetes CronJob,
   not `pg_cron`, so nothing here requires `shared_preload_libraries`. A serverless
   PostgreSQL that scales to zero is not a supported target. This answers ADR-0009 open
   question 3 and keeps its question 6 lean.
6. **The wire does not move.** Each unit of work proves parity with the response contract
   snapshot (`tests/Pgsql/ContractTest.php`) before and after. A unit that would change a
   response shape is out of scope for this record and needs its own decision under
   ADR-0005.
7. **Each unit of work meets three implementation gates.** These are not acceptance
   prerequisites. They gate the work that follows acceptance.

   - Its views, functions and triggers live in one source file each, once
     [issue 1157](https://github.com/datagen24/victual/issues/1157) has landed. Before
     that, a unit may proceed through numbered migrations, but a write unit (the `W`
     units in issue 1173) may not.
   - Every hot view or function it adds or changes has a scaling test, per
     [issue 1159](https://github.com/datagen24/victual/issues/1159).
   - No write unit starts before the trace mode in
     [issue 1158](https://github.com/datagen24/victual/issues/1158) exists, because a
     write rule in a trigger is otherwise untraceable from an API failure.

8. **ADR-0009's findings F1 and F2 carry forward unchanged.** Session advisory locks are
   unsafe under transaction pooling, and `LISTEN` needs a stable session.

## Consequences

**The split across two languages narrows over time, and does not close.** Decision 3's
list stays in the host permanently. Reading what a booking does means reading PL/pgSQL
for the rule and the host for its side effects.

**Failures move further from their causes.** ADR-0003's seed incident is the example: an
empty table surfaced two layers away as a trigger refusal. Issue 1158's trace mode is the
mitigation, which is why decision 7 makes it a gate for write units.

**A release is a schema state.** Rolling back an image no longer rolls back behaviour
once a migration has run, as ADR-0009 recorded. `CREATE OR REPLACE VIEW` can only append
columns, so changing an output column is a drop and recreate of every dependent view.
Issue 1157 keeps those changes reviewable.

**Coverage moves to a different measure.** The coverage floor in the
[constitution](../constitution.md) measures PHP lines. Logic that moves into SQL leaves
that measure and is covered by pgTAP instead. The pgTAP completeness list in
`.devtools/pgtap/README.md` and issue 1159's scaling tests are the measure for SQL logic.
The PHP ratchet is a percentage, so removing tested PHP lines can lower it. A pull request
that does so states the change and its cause.

**The SQLite differential comparison falls behind.** The harness in `.devtools/pgsql/`
compares against a SQLite side frozen at migration 0265. Logic that moves into
PostgreSQL-only SQL has no SQLite counterpart. Each unit states whether it retires or
skips the affected comparison.

**A host replacement gets cheaper.** Once the units in issue 1173 have landed, the host
holds decision 3's list, the API surface and the wire shaping. A replacement host is
then a port of that surface, verified with the contract snapshot. Choosing one needs its
own record.

## Options considered

- **Accept ADR-0009 as written.** Rejected. It would record the scale-to-zero premise as
  the justification and a reads-only scope, neither of which matches the decision taken.
- **Revise ADR-0009 while it is Proposed.** Rejected. Rewriting its justification would
  remove the record of why the sleep argument was not enough. A new record keeps both.
- **Keep domain logic in PHP.** Rejected. Each invariant would hold only for callers that
  go through the PHP service, and a host change would mean rewriting the domain.

## Acceptance prerequisites

1. ADR-0009's rejection has merged, with a forward pointer to this record.
2. The maintainer confirms decisions 1 to 8 as written, or the accepting pull request
   records the change.
3. Decision 3's list is re-checked against the tree at the accepting commit. Any service
   found holding domain logic that the list does not name is either added to the list
   with a reason or filed as a unit under issue 1173.

## Open questions

1. **Whose settings does a caller with no user identity read?** The MQTT facts read
   `uihelper_stock_current_overview`, which depends on the session `victual.user_id`
   through `victual_user_setting()`. Issue 1163 needs this answered before it starts.
2. **Should the stock booking core move at all?** Issue 1172 defers it until the lineage
   (1169) and availability (1166) units have landed and the remaining PHP is measured.
3. **Does the read layer change?** The read layer is LessQL, and ADR-0017 (Proposed)
   covers the persistence seam. This record does not choose a read library. New views and
   functions are reached through explicit SQL where LessQL cannot address them.
