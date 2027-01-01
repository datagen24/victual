# ADR-0071: The MQTT state publisher uses a dedicated database login

- **Status:** Proposed
- **Decider:** datagen24
- **Recorded:** 2026-12-30 against `master` at `1cbef403`; revised 2027-01-01 against `b5f08cfe`
- **Referenced by:** [issue 1163](https://github.com/datagen24/victual/issues/1163), [plan 18](../plans/18-mqtt-state-publication.md)
- **Relationship:** Would supersede in part, for state publication only: [ADR-0010](0010-workload-standard.md) property 3,
  [ADR-0038](0038-kubernetes-deployments-ship-as-a-helm-chart.md) decisions 7 and 9, [ADR-0060](0060-views-functions-and-triggers-have-one-source-file-each-applied-after-the-numbered-migrations.md) decision 6 and
  [ADR-0063](0063-a-transactions-principal-is-established-once-through-gated-database-entry-points.md) decisions 6 and 7. Consequences states each change.

## Context

The [Helm Job](../../deploy/helm/victual/templates/publish-state.yaml) publishes discovery
and state after installation and upgrade. The PHP host publishes retained state after a
request commits a change. The payload guard rejects price fields, but both paths use
the application login, which can query prices. The Job also imports the InfluxDB Secret.

The [CLI](../../bin/victual-publish-state) sets user 1 for publication. The request-end
publisher takes the [publication lock](../../services/Database/PostgresDialect.php)
on the application connection. A transaction-mode pool can send the unlock to a different
backend.

## Decision

Give state publication one PostgreSQL login and one database Secret. Only the state Job
and the PHP-FPM app container receive that Secret. Use publisher-specific connection
settings so the Secret cannot override the request login. Keep it out of nginx. The Job
receives the publisher login and any required broker credential. Remove the app and
InfluxDB Secrets from the Job. The app container retains its request login and opens a
separate publisher connection after the request transaction closes. Code in that container
can access both credentials. The restriction applies to the publisher connection and to
the standalone Job.

Both paths use installation defaults without establishing a transaction principal or reading
a user's settings. The due-soon horizon uses the configured `stock_due_soon_days` default,
or five days if absent. Preserve the installation time zone, topic names, payloads, order
and price guard. This answers [ADR-0059](0059-domain-logic-lives-in-postgresql-and-the-application-host-is-a-thin-layer.md)
open question 1 and applies its decisions 3d, 4 and 8.

### Database access

Use the configured role prefix and an optional per-role name for the `mqtt_publisher`
purpose. Grant database `CONNECT` and `USAGE` on schema `public`. The publisher needs the following object privileges.

| Object | Privilege and use |
|---|---|
| `mqtt_state_products`, `mqtt_state_shopping_list`, `mqtt_state_earliest`, `mqtt_state_stock_dates`, `mqtt_state_orphaned_flags` | `SELECT` the price-free projections. |
| `mqtt_state_due_counts(date,date)`, `victual_local_to_instant(timestamp,text,boolean)` | `EXECUTE` the count function and the time conversion the earliest view calls. |
| `mqtt_published_entities` | Read the ledger, insert object IDs and hashes, update only `payload_hash`, and delete retracted entries. |
| `mqtt_published_entities_id_seq` | `USAGE` for generated ledger IDs. |
| Orphan cleanup | `EXECUTE` one operation that removes flags after retraction. |

The ledger records the publisher's own sends. Allow the listed direct writes only for
that bookkeeping table under ADR-0059 decision 3c, requirement 4. The publisher gets no
direct write access to opt-in flags or the changed-time table.

A managed `SECURITY DEFINER` operation owned by `catalog_owner` locks the product if
present, locks its flag and rechecks that the product is absent or inactive before deleting
the flag. A concurrent reactivation that wins the product lock preserves the flag. Advance
the installation's changed time only on removal, in the same transaction.

`mqtt_product_entities` belongs to the catalog area of ADR-0063 decision 6. The cleanup
operation needs the following owner grants. A migration creates them.

| Table | Grants to `catalog_owner` for cleanup |
|---|---|
| `products` | `SELECT (id, active)`, and `UPDATE (row_created_timestamp)` for the row lock. |
| `mqtt_product_entities` | `SELECT (product_id)`, `DELETE`, and `UPDATE (row_created_timestamp)` for the row lock. |
| `system_db_changed_time` | `SELECT (id)` and `UPDATE (changed_time)`. |

PostgreSQL requires `UPDATE` on at least one column before a role can lock a row with
`FOR SHARE` or `FOR UPDATE`. The operation never writes `row_created_timestamp`. Lock the
product with at least `FOR SHARE`, which conflicts with an update of `active`.
`FOR KEY SHARE` does not.

Restrict execution to the publisher and use ADR-0063 decision 5's fixed search path.
Grant the owner execution on the trace helpers. Qualify both helpers with `public` in
the cleanup operation and qualify the call to `public.victual_tracing()` inside
`victual_trace` so it resolves under the same restricted path.

Use a publisher connection initializer that checks the configured login against
`session_user` before any publication query. Skip the application bootstrap that creates
and seeds `system_db_changed_time`. Provision that table and row during migration.
The login owns no objects, holds no role memberships and cannot create persistent objects,
establish a principal, query price-bearing tables or access the outbox. Check effective
privileges, including public grants, during provisioning and connection setup. Refuse an
overprivileged login even when its name matches.

Select the CLI mode before validating credentials. Publish and retract suppress both
shutdown callbacks and update the [ledger](../../services/Mqtt/PublicationLedger.php)
only after the QoS 0 batch send succeeds. The CLI keeps the existing outbox connection
for `--drain` and `--requeue-dead` without opening a publisher session. The request-end
InfluxDB drain keeps its own execution path.

Use an explicitly managed infrastructure session, direct or through a session-mode pool,
for the existing publication advisory lock. Hold it from snapshot assembly through the
batch send and ledger updates, including retraction. Acquire and release it on the same
physical backend.

Each transaction sets the request or CLI identifier, application name
and applicable tracing settings in the [ADR-0062](0062-database-logic-is-traced-per-request-behind-an-operator-switch.md)
decision 2 prologue, without a principal.

Check the unlock result in cleanup. Discard the backend if unlock fails or its result is unknown.
Log failures without credentials. A request-end failure leaves the committed write intact and allows the independent outbox drain to run. An enabled
CLI publish or retract reports failure with exit 1. A later full publish repairs retained state.

### Deployment and rotation

Operators provision the role through `roles.sql` on every installation before upgrading.
When MQTT is disabled, the role needs no password and the chart omits both the Job and
publisher Secret references. The state CLI exits 0 without connecting.

The release runner checks role attributes and configured names before migration.
On the first upgrade from nine bindings, accept only the new `mqtt_publisher` purpose
as missing and record it transactionally. A changed name still requires
`--rebind-roles`. Migrations grant table and sequence access. The managed objects
declare their grants. Install the credentials before enabling MQTT. Roll out the app
and run the hook after the grants exist. Missing credentials must fail publication
without falling back to the request login. Keep administration credentials outside the chart.

Support `placeholder`, `inline`, `existing` and `onepassword` for the named database
Secret, independently of broker authentication. Rotate its password in PostgreSQL and its
Secret, wait for external Secret synchronization where applicable, and restart web consumers.
New Jobs read the new Secret. Retry a full publish after rotation. Request and migration
passwords are independent.

## Consequences

Acceptance would supersede parts of these records for state publication.

- [ADR-0010](0010-workload-standard.md) property 3 gives each database workload its own credential. The Job and PHP-FPM app container share the one credential for the same publishing work.
- [ADR-0038](0038-kubernetes-deployments-ship-as-a-helm-chart.md) decision 9 assigns the app Secret to the Job. The publisher Secret replaces it. Decisions 7 and 10 would cover a third database credential. Their Secret modes and operator-run provisioning and rotation through `roles.sql` still apply.
- [ADR-0060](0060-views-functions-and-triggers-have-one-source-file-each-applied-after-the-numbered-migrations.md) decision 6 grants future view readers default execution on plain functions. This login receives named grants.
- [ADR-0063](0063-a-transactions-principal-is-established-once-through-gated-database-entry-points.md) decision 7 provisions nine named roles.
  The publisher adds a tenth purpose, a login with no principal. As a narrow exception to
  decision 6, the catalog owner also advances the shared changed-time row during flag cleanup.
  Decision 6's catalog area gains `mqtt_product_entities`.

With MQTT enabled, each request that changes data opens a second PostgreSQL connection at
request end. Today it reuses the request connection. The costs are:

- **Connections.** PHP-FPM can hold up to two connections per worker, because the request
  connection stays open until the process finishes the request. Requests waiting for the
  publication lock hold both. Operators must size `max_connections` and any session-mode pool
  for the peak. Requests that change nothing, and installations without MQTT, open no
  publisher connection.
- **Latency.** Each publish adds a connection, authentication, the login check and the
  effective-privilege check. The existing [role check](../../services/Database/Schema/RoleBinding.php)
  runs only at readiness because it takes most of a millisecond on a new connection. The
  publisher check runs on every connection. Publication is already serialized by the lock,
  so time spent inside the lock also delays waiting requests. Run the connection checks
  before taking the lock.

## Implementation verification

Exercise a real publisher login on a fresh install and an upgrade. Reapply the managed
objects after dropping them and check the grants again. Execute every projection,
ledger operation and orphan cleanup. Race cleanup against reactivation and test cleanup
with tracing enabled. Verify denied access to stock prices, products, stock history, direct
flag deletion, principal entry points and outbox operations. Change user 1's and the
request user's settings and compare retained bytes with the system-default snapshot.

Render all four Secret modes with MQTT enabled and disabled. Check each container's references.
Exercise publish, full refresh, retraction and the separate outbox modes. With requests behind
a transaction pool, race two publishers and inject connection, broker, ledger and unlock
failures. Verify backend identity, lock release, retry behavior, request success and CLI exit
codes. Measure the added request-end time and peak connection count with concurrent writes,
and record both in the operator guide. Exercise PostgreSQL 15 and 16. Give each PHPUnit class its own database under
[ADR-0069](0069-each-test-class-has-its-own-database.md).
