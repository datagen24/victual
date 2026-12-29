# Label identity regressions

Run from the repository with Composer dependencies installed, PHP with `pdo_pgsql` and
`pdo_sqlite`, and PostgreSQL 16:

```sh
export PGHOST=127.0.0.1 PGPORT=5432 PGUSER=victual PGPASSWORD=victual
export LABEL_TEST_DSN='pgsql:host=127.0.0.1;port=5432;dbname=victual_label_tests'
.devtools/pgsql/with-suite-roles.sh victual_label_tests php .devtools/labels/identity-tests.php
```

`PGUSER` is a superuser. `with-suite-roles.sh` uses it to make the database and the two logins
the tests connect as: the application's and the migrating role's. Each run creates a randomly named
schema and drops it afterwards; it does not use the application's configured database
tables. Child processes use separate connections, and the test observes PostgreSQL lock
waits before releasing the competing transaction. Timeouts fail the test.

The first assertion sequence reproduces the unsafe precheck window: issue a label after
the empty-label check, replace its location, and observe the label resolve to the replacement.
The subsequent checks exercise the implemented guard through `DatabaseImporter`, including
an import holding the lock when an issuance request arrives with the previous epoch.
Deletion races, rollback, collision recovery, canonicalization, authorization, and the
existing location response shapes are also covered. The suite runs this script as the
`labelidentity` phase.

The existing `.devtools/pgsql/import-tests.php` additionally exercises both committed
SQLite fixtures through `bin/victual-db-import`, including refusal with and without
`--force` and survival of retired label history. Run it through the PostgreSQL suite's
`import` phase; it requires a disposable target database.


## Group B

With the same variables set as above:

```sh
.devtools/pgsql/with-suite-roles.sh victual_label_tests php .devtools/labels/registry-tests.php
.devtools/pgsql/with-suite-roles.sh victual_label_tests php .devtools/labels/print-job-tests.php
.devtools/pgsql/with-suite-roles.sh victual_label_tests php .devtools/labels/worker-api-tests.php
.devtools/pgsql/with-suite-roles.sh victual_label_tests php .devtools/labels/kinds-tests.php
```

`kinds-tests.php` is plan 32: for each of the five kinds that joined the label subsystem
alongside `location` - `product`, `stock_entry`, `recipe`, `chore`, `battery` - it captures
every field `FieldCatalogue::For()` declares, issues a label, resolves it live, deletes the
target and asserts migration 0283's per-kind retirement trigger fires and the snapshot names
the deleted row. It also exercises `LabelOperationsService::IssueLocation()` for a
non-location kind with `printerId = null`, the default-printer resolution question 3
answers.

Each program creates a random schema and drops it in `finally`. Claim concurrency uses
child processes and observes PostgreSQL lock waits. The `ReadyAttempts` test subclass
bypasses the production artifact gate only inside tests; there is no API or environment
switch for it. Production claims stay empty until plan 27.

`LABEL_HTTP_URL` and `LABEL_HTTP_ADMIN_KEY` let
`python3 .devtools/labels/http-tests.py` drive a **disposable authenticated** application
through its real routes. It creates workers, printers and locations and leaves its fixtures
for inspection. Do not use a real household database. This checks public pairing, rotation,
revocation and worker-key scoping in addition to enqueue/configuration/monitoring. It sends
no bytes to a printer. The synthetic Brother contract is in `fixtures/brother-ql.json`.

The frontend probe is `node .devtools/frontend/label-printers.js --url <demo-app-url>`;
it verifies the generated form's 422 refusal, successful save and visible artifact gate.

## Printable width in the fixture: 58420 µm, not 62000 or 58928

`fixtures/brother-ql.json` declared `printable_width_um: 62000` — the width of the *tape* —
where the capability contract asks for the **printable area**. The two differ by thirty-six dots
on a QL-820NWBc: 62 mm of tape carries 732 device dots and 696 of them print.

That is issue [#90](https://github.com/datagen24/victual/issues/90)'s defect written into a
fixture. The prototype authored an image against `dots_total` while its library compared
against `dots_printable`, so every endless print was silently resampled. A profile derived
from 62000 µm fixes the raster at 732 px, and the worker checks a grid against the device's
printable dot count and refuses rather than resizing, so it would refuse every artifact
rendered from that profile. The number became 58928, which is 696 dots at 300 dpi.

Found on 2026-09-08 by the worker's grid check.

696 dots is Brother's figure for 62 mm DK-22205 tape. The fixture's only combination is
`62red`, DK-22251, which the maintainer measured on 2026-10-24 at a fixed 1.78 mm margin on
each side: 58.42 mm, so the fixture now says 58420, which `MediaProfileService::Pixels()`
rounds to 690 dots. The worker (`victual-label-worker`, driver schema 1.2) carries the same
correction.
