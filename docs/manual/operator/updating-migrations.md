# Updating and migrations

This fork tracks no release schedule; there is no `update.sh`-style release updater like
upstream grocy's. Pull the code, check `config-dist.php` for settings you have not yet set
(anything unset falls back to the default shown there), and run the migration command.
Migrations are meant to work between releases, not between arbitrary commits, so pulling a
tag rather than a mid-development commit is the safer habit — see
[Getting started](../getting-started.md#updating). A tag is placed only on a commit that
was verified working (`v0.1.0-MVP`, 2026-09-19, is the first); the images built from it
carry the same string as their tag and as `GET /api/system/info` reports.

## Running a migration

```
php bin/victual-migrate
```

Brings the schema up to date and exits. On PostgreSQL it serializes concurrent runs on a
session-level advisory lock, so two pods starting together are safe — the second waits
for the first to finish rather than racing it. An application that finds the schema
out of date refuses to serve rather than guessing at what to do.

The advisory lock lives on the connection that took it, so this command needs a direct
connection to PostgreSQL or a session-mode pool slot. Behind a transaction-mode pooler
(the kind many managed Postgres providers default to), the unlock can land on a different
backend than the one that took it and leak permanently. Point `bin/victual-migrate`
specifically at a connection that does not multiplex transactions across backends if your
database sits behind one.

The command needs the migrating login (`victual_migrate`), and the application its own
(`victual_app`). Each stops when it is given another
([Configuration](../configuration.md#database)). A deployment normally runs the command as its own
init step, a Job or an initContainer ahead of the serving pods.

## Rolling back a Helm release

`helm rollback` is a recovery only for a release that added no migration and, from migration 322
on, changed no [view, function or trigger](#views-functions-and-triggers). After an
upgrade that migrated the database, rolling back does not return the instance to the
older version. Migrations only move forward, and the Helm chart has no step that undoes
one.

On kind on 2026-10-08, a rollback from a release at migration 304 to one at migration 288
behaved as follows ([ADR-0038, "Prerequisite 4 on
kind"](../../adr/0038-kubernetes-deployments-ship-as-a-helm-chart.md#prerequisite-4-on-kind)):

- The older `migrate` initContainer exited 0 and logged `Schema is up to date at migration
  304`. Its own migrations stop at 288, so it neither ran nor refused anything. Expect no
  error from it.
- The older pod never became ready. Its code does not match the schema, so it answers
  every request, including the readiness probe's `GET /login`, with 503 and `Victual cannot
  serve requests: the database schema does not match this code.`
- Under the default rolling update, the newer pod kept running and serving: clients got
  200 throughout. `helm rollback --wait` timed out with `context deadline exceeded`, and
  Helm recorded the rollback revision as `failed`.
- The rollback restored the older revision's ConfigMap under the newer pod. The newer pod
  keeps the configuration it started with, but if it restarts it starts with the older
  values. On kind, that would have turned MQTT off.
- A rollback runs no `post-upgrade` hook, so the chart does not run
  `bin/victual-publish-state` ([Home Assistant and
  MQTT](home-assistant-mqtt.md#keeping-the-broker-in-sync)).

To recover, roll forward to the upgraded revision. On kind, `helm rollback victual 3
--wait`, where revision 3 was the upgrade, exited 0. List the revisions with
`helm history victual`.

If the newer pod is already gone, for example because it was evicted or the Deployment
does not use a rolling update, the instance answers 503 until you do one of the
following:

- Deploy the newer version again, with `helm rollback` to the upgraded revision or
  `helm upgrade` with its chart.
- Restore the `pg_dump` backup taken before the upgrade into an empty database and run
  the older version against it ([Backup and restore](backup-restore.md)). Bookings made
  after the upgrade are not in that backup.

## Views, functions and triggers {: #views-functions-and-triggers }

From migration 322 on, a release brings its views, functions and triggers as files, and
`bin/victual-migrate` puts those that differ in place after the numbered migrations
([ADR-0060](../../adr/0060-views-functions-and-triggers-have-one-source-file-each-applied-after-the-numbered-migrations.md)).
The application compares the files with the ones it was built with, as well as the migration
number, and answers 503 while either differs.

`php bin/victual-migrate --status` reports the state and changes nothing: whether the files match,
a release in progress, pinned objects and the last 20 changes that were put back. Run it as the
migrating role.

### Before upgrading from nine database roles

Run [`deploy/postgres/roles.sql`](../../../deploy/postgres/roles.sql) as a PostgreSQL superuser
before you run `bin/victual-migrate`. Supply the existing migration and application passwords
as described in the script. Keep the same role prefix and overrides. This step adds the login
reserved for MQTT state publication. Every installation needs the login, even with MQTT disabled.
The migration command stops if it cannot find the login.

The default name is `victual_mqtt_publisher`. To choose another name, set
`-v role_mqtt_publisher=<name>` in psql and `DB_ROLE_MQTT_PUBLISHER` in Victual
(`database.roles.mqtt_publisher` in Helm). Choose a dedicated name. The publisher cannot
share the application login, own objects or belong to another role.

Leave `MQTT_PUBLISHER_PASSWORD` unset when you create the role with MQTT disabled.
The new login then has no password. On a later run, omitting the variable preserves the
existing password. To set or rotate it, supply the variable in psql's environment.

If your database predates migration 322, run `roles.sql` again after the upgrade.
The publisher gets access to the `public` schema only after the migration command
has removed older function grants to `PUBLIC`.

Migration 0337 records the publisher login and grants access to the publication ledger
in the same transaction. It keeps the nine existing bindings when their names match.
Use this release's `roles.sql` for subsequent runs. Earlier scripts reject the ledger grants.

If the publisher binding is missing after migration 0337, the runner stops even with
`--rebind-roles`. Check the grants on `mqtt_published_entities` and its identity sequence
against your backup. Restore the missing binding for the original login before retrying.

### Before upgrading to migration 322

1. **Run [`deploy/postgres/roles.sql`](../../../deploy/postgres/roles.sql) again**, as a PostgreSQL
   superuser. The upgrade needs seven more roles, which nobody can log in as. Without them
   `bin/victual-migrate` stops before it changes anything and names what is missing. If something
   else on the server uses names that start with `victual_`, choose another prefix
   ([Configuration](../configuration.md#database)).
2. **Take backups as `victual_migrate`**, not as `victual_app`
   ([Backup and restore](backup-restore.md)). A backup job that uses `victual_app` fails after
   the upgrade.
3. **Look for grants and objects of your own**, such as a reporting role or a view for a dashboard.
   The next two sections say what happens to them.

### Your own roles and grants

- A grant on a **table** stays.
- A grant on one of Victual's **views or functions** is removed by the next run, and logged as a
  security event. Make the role a member of the application role instead, or repeat the grant after
  each release.
- **No role may execute a function by default** any more, except the application role. A role of
  your own that runs a maintenance command needs `EXECUTE` on the functions that command uses. The
  header of `bin/victual-compact-stock` lists them for that command. A role that writes stock also
  needs it on `victual_tracing()`, which the triggers of a booking call.

### Your own views, functions and triggers

Keep them in a schema of their own. A view, function or trigger that is not Victual's, in Victual's
schema (`public`) or on one of its tables, stops the run. The message names each one, and nothing
is changed. Move or drop it and run the migration again. Objects that an extension
created are not counted.

A view in your own schema still stops a release that has to drop or replace something it reads.
Drop your view, run the migration, and create the view again.

### A change made by hand

A view, function or trigger that was changed outside `bin/victual-migrate`, in `psql` for example,
is put back at the next run. That includes its owner and grants. The change is recorded, and
`--status` lists it.

To keep an emergency fix, pin the object:

```
php bin/victual-migrate --pin function:stock_amounts_equal --reason "wrong rounding, issue 1234"
```

The pin holds the object as it is now, and ends when a release changes that object's file.
`--unpin function:stock_amounts_equal` ends it earlier. A trigger's name is
`trigger:<table>/<trigger>`.

A migration can drop a pinned view temporarily. If another configured role such as the
MQTT publisher can read the view, the runner checks the definition, owner and grants
against the last managed version before it restores that access. If it cannot verify
the match, the batch rolls back. Review the named view and its grants. When you no
longer need the local change, unpin the view and retry the release.

### One transaction or several

A release normally commits as one transaction. If any step fails, the database is as it was, and
the previous version can go on serving it.

A release that would need more than half of the server's lock table
(`max_locks_per_transaction` × `max_connections`) commits in batches instead. The log line that
starts with `mode:` says which was chosen and why. From the first batch to the last, the
application answers every request with 503. **An interrupted release in batches cannot go back.**
Correct the cause and run `bin/victual-migrate` again: it continues after the last batch that was
committed. To return to the previous version instead, restore the backup.

### Going back to an earlier build

- **The later build added a migration:** the earlier one does nothing to the database and does not
  serve it. Restore a backup, as [Rolling back a Helm release](#rolling-back-a-helm-release) says.
- **The later build changed only views, functions or triggers:** the earlier build's
  `bin/victual-migrate` leaves them alone and exits 0, and its application answers 503. To put the
  earlier ones back, run the earlier build once with `--allow-object-downgrade`. Stop the later
  build first, because it answers 503 from then on.

### Renamed roles

`bin/victual-migrate` records the role names and stops if the configured ones differ. After
renaming a role, or creating it under another name, run it once with `--rebind-roles`.

A replacement owner or application role gets the privileges its predecessor held. An old
owner role loses them, and an old application login keeps them until you drop it.

After migration 0339, if you replace the catalog owner with a different role,
pause MQTT publication and wait for any publication in progress to finish.
The provisioning check refuses access to a cleanup function that still belongs
to the previous role. A rename of the same role needs no extra steps.

1. Connect to the installation database as the migrating role. Use the current
   owner and publisher names in place of the defaults below.

   ```sql
   BEGIN;
   SET LOCAL ROLE victual_catalog_owner;
   REVOKE EXECUTE ON FUNCTION public.mqtt_cleanup_orphaned_flag(integer)
     FROM victual_mqtt_publisher;
   COMMIT;
   ```

2. Run this release's `deploy/postgres/roles.sql` with the replacement
   `role_catalog_owner`. Set `DB_ROLE_CATALOG_OWNER` to the same name.
3. Run `bin/victual-migrate --rebind-roles`. It transfers the table grants and
   restores the publisher's access to the function.
4. Run `roles.sql` again with the new name to check the privileges before you
   resume publication.

Before replacing the MQTT publisher login, let any publication in progress finish.
The replacement gets only the declared publisher grants. The runner revokes the ledger
grants from the previous login. Review any privileges you granted separately.

If you rename the publisher, configure that name before you run `--rebind-roles`.
If the runner reports unexpected or incomplete ledger grants, check which role
still holds them. Compare the table, column and sequence privileges with
[ADR-0071](../../adr/0071-the-mqtt-state-publisher-uses-a-dedicated-database-login.md#database-access).
Reconcile the grants before retrying. If you recreated the login under the same
name, use `--rebind-roles` to restore its ledger grants after retiring the old ones.

## Who a transaction acts for {: #transaction-principal }

The release after 0.5.x records in the database, at the start of every transaction, whose request
it is ([ADR-0063](../../adr/0063-a-transactions-principal-is-established-once-through-gated-database-entry-points.md)).
Do these before upgrading to it:

1. **Give each side its own login.** Run
   [`deploy/postgres/roles.sql`](../../../deploy/postgres/roles.sql), set the application's `DB_USER`
   to `victual_app`, and run `bin/victual-migrate` as `victual_migrate`. An application that uses a
   superuser or the migrating login answers 503 after the upgrade, and the server log names both
   roles. The default of `DB_USER` changed from `victual` to `victual_app`, so set it if you relied
   on the default.
2. **Stop relying on `MIGRATE_ON_ROOT_REQUEST`.** It was removed. Run `bin/victual-migrate` instead.
3. **With `DISABLE_AUTH` or an embedded, demo or development mode, check that the default user is
   enabled.** Requests that change something are refused when that user is disabled.

### Daily maintenance

Each request that changes something leaves one small row, which nothing needs once the request is
over. Remove them once a day, as the application's login:

```
php bin/victual-maintenance
```

It is safe while Victual serves, and a missed day costs disk space only. `bin/victual-migrate` does
the same. The Helm chart and `deploy/k3s` run it as the CronJob `victual-maintenance`. On a source
install add it to cron. For podman, see the
[deployment notes](../../../deploy/README.md#daily-maintenance).

## Moving from SQLite

See [Getting started](../getting-started.md#moving-an-existing-sqlite-installation-across)
for `bin/victual-db-import` — this only applies once, when bringing an existing grocy or
pre-retirement Victual SQLite database onto PostgreSQL for the first time. There is no
ongoing SQLite runtime mode to migrate between; PostgreSQL is the only engine going forward.

## Turning JIT compilation off for an existing deployment

Run [`deploy/postgres/roles.sql`](../../../deploy/postgres/roles.sql) again, or run these two
statements as a PostgreSQL superuser. Use your own role names if you changed the prefix:

```sql
ALTER ROLE victual_app SET jit = off;
ALTER ROLE victual_migrate SET jit = off;
```

Without this, PostgreSQL's just-in-time compilation makes the stock overview and stock entries
pages several times slower ([measurements](../../../deploy/README.md#database-roles)). The setting
applies to connections opened afterwards. No migration makes this change, because the migrating
role may not alter the application's role. Behind a pooler, reconnect its server connections, for
example with PgBouncer's `RECONNECT`.

To check it, connect as `victual_app` and run `SHOW jit`.

## Warming the view cache

`bin/victual-warm-cache` precompiles Blade templates, the route cache and the HTML
sanitizer's definition cache into `VIEWCACHE_PATH`
([Configuration](../configuration.md#view-cache)). A container image runs this at build
time and mounts the result read-only; a checkout install does not need to run it at all —
the cache builds itself lazily on first use if you do not.

## Repairing stock location references

Migration 0288 refuses stock whose non-null `location_id` does not exist. Its error
reports the count and up to ten stock, product, and location identifiers. It does not
delete stock or assign a replacement location. List every affected row before choosing
an explicit repair:

```sql
SELECT s.id, s.product_id, s.location_id
FROM stock s LEFT JOIN locations l ON l.id = s.location_id
WHERE s.location_id IS NOT NULL AND l.id IS NULL
ORDER BY s.id;
```

Back up the database and stop application writes before repairing records. Determine the
physical location of each affected stock entry, then explicitly correct its reference
or restore the missing location from reliable records. Keep quantities unchanged.
Run the query again and rerun `php bin/victual-migrate` after resolving every result.
Null stock locations are permitted; historical `stock_log` references are not constrained.

The migration blocks writes while it validates references and creates the index and
constraint. Schedule a quiet maintenance window. Its lock timeout is five seconds and
its statement timeout is sixty seconds; these limits apply per lock and statement, not
to the entire migration. A timeout rolls back the migration and its version record.
Inspect active transactions before retrying; do not assume `NOT VALID` would release a
lock before the migration transaction commits.

After migration, deleting a location with stock returns a readable refusal. Move or
consume the stock before deleting the location. Undo refuses any restoration to a deleted
non-null historical location and rolls back the complete undo, including correlated
bookings. It does not substitute the product's current default location.

## Migration 0301: timestamps become instants

Migration 0301 converts every stored timestamp from a wall clock in the server's configured
time zone to an instant (`TIMESTAMPTZ`), and from then on the API sends every instant as
RFC 3339 in UTC, `2026-10-04T18:30:00.000000Z`
([ADR-0027](../../adr/0027-timestamps-are-local-strings-documented-booleans-are-booleans.md)
decision 2). Calendar dates such as best-before dates are not converted. Clients, Home
Assistant templates and scripts that read a timestamp as text see UTC after the upgrade.

The configured time zone is PHP's `date.timezone`, which the container images set to `UTC`.
Every stored wall clock is read in the zone in force when the migration runs. A server whose
zone was changed after rows were written converts the older rows at the new zone's offset,
and nothing in the data can detect that. On a server that has always run in UTC the
conversion changes no instant.

### Before upgrading

1. Take a backup with `pg_dump` ([Backup and restore](backup-restore.md)) and test that it
   restores. The conversion cannot be undone in place: turning a `TIMESTAMPTZ` back into a
   wall clock loses the instant it names.
2. Run the preflight with the configuration the migration will use:

   ```
   php bin/victual-timestamp-preflight
   ```

   It changes nothing. It prints the zone, how many values each column holds, how many fall
   in an hour that repeats when daylight saving ends, and anything the migration would
   refuse. It exits `0` when the migration would convert everything and `2` when it would
   refuse; `--json` prints the same report as JSON.

The migration refuses, and changes nothing, when a stored value is a wall clock the zone
skipped when daylight saving began, an infinity, or a year outside 1 to 9999. Correct those
rows from your own records (a skipped wall clock cannot be guessed at), then run the
preflight again. A value in a repeated hour becomes the earlier of its two instants, the
same rule a new write without an offset follows.

A refusal undoes migration 0301 only. Each migration commits on its own, so the migrations
before 0301 in the same run stay applied. The 2026-10-06 upgrade rehearsal measured this
([evidence](../../../.devtools/pgsql/upgrade-rehearsal/EVIDENCE.md)): an upgrade from
0.2.0-MVP that 0301 refused left the database at migration 300, with every timestamp
unconverted. The 0.2.0-MVP application does not serve that schema, because its migrations
do not match. Correct the rows and run `bin/victual-migrate` again to continue from 0301,
or restore the backup to go back.

### Running it

Stop the application and the label workers, run `php bin/victual-migrate`, then start the
new version. The application refuses to serve a schema its code does not match, so an old
application cannot run against the converted schema and a new one cannot run against the
old schema. Run `bin/victual-publish-state` afterwards so Home Assistant's retained states
carry the new rendering.

The migration rewrites every table with a timestamp column under an exclusive lock, one
table at a time inside one transaction, and recreates every view. A refusal or a failure
rolls the whole migration back. Its lock timeout is thirty seconds.

### Recovery

Do not try to reverse the migration by altering the columns back to `TIMESTAMP`. To return
to the previous version, stop the application, restore the backup taken before the upgrade
into an empty database, and run the previous version against it. Bookings made after the
upgrade are not in that backup, so prefer correcting forward when the problem is a single
row.

## Migration 0303: stock-entry label retirement events

Migration 0303 adds the table that lets an undo bring back a stock-entry label
([ADR-0037](../../adr/0037-an-undo-of-a-whole-row-consumption-revives-the-stock-entry-label-it-retired.md)).
From then on every retirement of a stock-entry label writes one row to
`stock_label_retirements`. The migration also writes one closed `legacy` row for each
stock-entry label that is already retired. Those labels are never restored by an undo; a
person prints a new label for them, as before. The migration checks that every retired
stock-entry label has exactly one row and rolls back if not. It needs no preflight and adds
an index to `print_jobs`.

Run it the usual way: the migration first, then the new version of the application and the
label workers. An older application refuses to serve the migrated schema ("the database is
ahead of the code"). No old and new version therefore serve together. An old version cannot
claim a print job that the new version keeps from printing after its label comes back. For the same reason, returning to the previous
version means restoring the backup taken before the upgrade; there is no down migration.

A consumption booked before the upgrade retired its label without naming its booking, so an
undo after the upgrade leaves that label retired. Only consumptions booked by the new version
can bring their label back.

## Migration 0304: booking lineage

Migration 0304 records which booking each unit of stock came from
([ADR-0036](../../adr/0036-stock-quantities-are-attributed-to-the-bookings-that-added-them.md)).
It adds two tables and fills them from the existing ledger. It does not change `stock`,
`stock_log`, `stock_entry_origins` or `labels`, and no API response changes.

### What the migration does with existing history

The migration groups stock rows and bookings into families: a `stock_id` plus the split
entries `stock_entry_origins` links to it. It then classifies each family by arithmetic.

| Family | Shape | Result |
|---|---|---|
| Exact | One live purchase, and the ledger and the rows agree. | Every row and booking is attributed to that purchase. |
| Exact by arithmetic | Two or more live purchases merged into one row, nothing else. | The row holds each purchase's amount. |
| Unknown | Anything else, such as a merged row that was later consumed or edited. | The row's quantity is unattributed. |
| Nothing | Nothing live and no rows. | Nothing is written. |

Nothing is guessed. In an unknown family, consuming, opening, transferring, editing and
weighing work as before, and so does undoing those new bookings. The purchases of an
unknown family can no longer be undone, and the refusal says so. Older consumptions and
edits in such a family keep the undo rules they had.

The migration refuses an amount that is not a finite number (`NaN` or infinity) in `stock`
or `stock_log`, naming the row or booking, and checks the result before it commits. Either
failure rolls the whole migration back, tables included; correct the named row and run the
migration again. A second run writes nothing. ADR-0036's feasibility spike measured about
4 seconds per 100,000 bookings on a laptop.

Run it the usual way: the migration first, then the new version of the application. An older
application refuses to serve the migrated schema, so the two versions never book together.
There is no down migration; to return to the previous version, restore the backup taken
before the upgrade.

### What changes after the upgrade

- An undo finds a booking's units by what it booked, not by which row they are on. It now
  accepts undos it used to refuse, for example the earlier of two merged purchases, or an
  opening or edit of a row that was merged since. It still refuses an undo when a later
  booking took units from the same purchase.
- `bin/victual-compact-stock` no longer rewrites `stock_id` values in `stock`, `stock_log`
  or `stock_entry_origins`. The kept row keeps its own `stock_id`. Rows split off by a
  transfer or an opening are merged by the same rules as any other row.
- The database role that runs `bin/victual-compact-stock` needs a different grant list;
  the command's header lists it. The application role in
  [`deploy/postgres/roles.sql`](../../../deploy/postgres/roles.sql) already has it.
- `bin/victual-db-import` rebuilds the lineage from the imported ledger with the same rules,
  and refuses the import if the result does not check out.

### Merging is not scheduled

The deployment in [`deploy/`](../../../deploy/README.md) does not run
`bin/victual-compact-stock` on a schedule, and this release does not add one. Stock rows are
merged only when you run the command yourself. Nothing depends on merging: unmerged rows are
the normal state, and the research behind ADR-0033 and ADR-0036 found no measurement that
shows merging is needed.


## Migrations 0305 to 0307: medication presets, external events and refills

Release 0.4.0 adds three migrations for [plan 22](../../plans/landed/22-medication-tracking.md). They
create new tables and one set of columns on a table the first of them creates. None rewrites
`stock`, `stock_log` or any other table that existed before, and none refuses an upgrade over
existing data, so the upgrade preflight has nothing to refuse and there is nothing to repair first.

| Migration | What it adds |
|---|---|
| 0305 | Private medication presets, their lines and shares, and consumption events with their lines, plus two triggers that stop a share from naming the recipe's owner. |
| 0306 | Source mappings, and the columns on `consumption_events` that record an event reported by an external client. |
| 0307 | Refill history, reorder rules, orders and notice acknowledgements for a medication preset, with the triggers that keep a fill immutable and a closed order final. |

On current installations, `/consumptionrecipes` requires `CONSUMPTION_PRESETS_READ`,
`/consumptioninbox` requires `CONSUMPTION_EVENTS_READ` and `/consumptionrefills` needs
`CONSUMPTION_PRESETS_READ` and `CONSUMPTION_REFILLS_READ`. The `STOCK_VIEW` bundle
includes these reads. See [Medication presets](roles-permissions.md#medication-presets).

A `helm rollback` to a release before 0.4.0 is not a recovery once these migrations have run;
see [Rolling back a Helm release](#rolling-back-a-helm-release). Restore from a backup taken
before the upgrade instead ([backup and restore](backup-restore.md)).
