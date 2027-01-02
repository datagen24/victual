#!/usr/bin/env bash
#
# The differential test suite: does this fork behave identically on SQLite and
# PostgreSQL?
#
# That question outlives the engine, deliberately. ADR-0008 retired SQLite as a runtime
# engine and its option C keeps this harness through the transition, as the check that the
# retirement itself changed nothing - until plan 14 piece 2's response snapshot replaces it.
# So the suite still builds a SQLite side, through an escape hatch no installation has (see
# DIFFTEST_SQLITE_RUNTIME below), and everything here goes when that snapshot lands.
#
#   .devtools/pgsql/run-tests.sh [migrate|views|triggers|rollback|filter|schema|richtext|files|mqtt|import|rbac|pricevisibility|chores|errors|average|groupminstock|locations|productgroups|substitutions|openmeasure|workingcontainer|apikeys|pgtap|contract|shopliststores|credentialsplit|mealplan|rootentry|mcpauth|oauth|bootstrapadmin|uploadclamp|labeltracking|serverversion|openapisecurity|wirecontract|bookingidempotency|stockpages|householdpages|labelapi|labelservices|authstack|tracing|helperunits|barcodelookup|storagefiles|stockcoverage|stockconcurrency|demodata|dialectpolicy|httpboot|mqttcoverage|genericquery|recipeoperations|openapidocument|stocklocations|stockmaintenance|consumption|usercontext|canonicaljson|pathparameters|labelidentity|labelartifacts|labelprintjobs|labelkinds|labelworkerapi|labelregistry|rendereragreement]
#
# Many kinds of check. Views are compared by what they return, because
# that is all a view is. Triggers cannot be compared that way — what a trigger does is
# change other rows — so those scripts are applied to both engines and every table is
# compared afterwards.
#
# Before either of those means anything, though, the two engines have to start from the
# same place. The migration check compares two databases that have been migrated and
# nothing else, which is precisely what the other three cannot see: every one of them
# populates PostgreSQL by copying an already-migrated SQLite database, so all of them
# start from a state that was constructed rather than migrated. That blind spot hid a
# real defect — the PostgreSQL baseline being schema only, so a fresh database had no
# admin user and no quantity units — so this phase runs first.
#
# The fourth asks something none of the others can. The first three drive SQL straight at
# each engine and never enter the application, so none would notice if a write path
# stopped being transactional. The rollback tests go through StockService, fail an
# operation halfway, and check the ledger is where it started — on each engine in turn
# rather than against the other.
#
# The fifth closes the gap the other four leave between them: application code that
# builds SQL differently per engine. The rollback phase enters the application but asks
# one engine at a time; the first three compare engines but never enter the application.
# Hazard 16 lived in exactly that hole — the "~" filter operator meant "case insensitive"
# on SQLite and "case sensitive" on PostgreSQL for as long as the controller spelled LIKE
# itself, with an identical response shape either way. The filter phase asks both engines
# the same question through the dialects and compares the rows.
#
# The sixth asks what the application believes about the schema it is sitting on. The boot
# check refuses to serve when the migrations the code ships and the migrations the database
# recorded are not the same set, and it has to tell a database that has never been migrated
# apart from a database it cannot reach — a distinction the two engines spell completely
# differently, since SQLite reports nearly every failure as HY000. Nothing else here ever
# asks the application that question.
#
# The seventh is not a comparison at all, and is here because there is nowhere better. The
# files table exists on PostgreSQL only — the configuration that reads it cannot exist on
# SQLite — so the one command that writes to it, bin/victual-files-import, has no engine
# to be compared against and had no coverage anywhere. What it needs asserting is that it
# can tell an imported file from a stale one, since an operator deletes the source volume
# on its say-so. Like the rollback phase it asks one engine a question.
#
# The eighth is about rows rather than schema, and it is a differential check because the
# routine it exercises quotes identifiers through the dialect and writes through PDO - the
# two things that differ per engine. Five columns are rendered as HTML rather than escaped,
# so their boundary is the purifier every API write goes through; a row that arrived any
# other way never met it. An in-place upgrade from a database predating the purifier is one
# such way, and DatabaseImporter - which copies verbatim, as it should - is the other. The
# rich text phase plants payloads with a direct write, the way the gap does, and asserts
# that migration 0260 and the importer both clean them up. Two of its cases are controls
# rather than assertions about danger: real summernote formatting has to survive, and a
# column that is *not* HTML-rendered has to be left exactly as typed.
#
# The ninth is not a differential check at all, and it is here because the alternative
# was worse. Plan 18's published-state and outbox probes guard eight defects that produce
# no error of any kind - a stale retained topic, an event lost after a commit, a
# redelivered point that duplicates instead of overwriting, an MQTT client id that lost its
# randomness, a malformed payload written out as zeros and acknowledged, a rewound
# db-changed-time that hides a committed change from every polling client, an event marked
# delivered on a redirect to a login page, and a boot publish that skips the per-product
# topics the broker no longer has. Probes that nothing runs are documentation, so they run
# here, where the fixes are protected by the same green light everything else is held to.
# Two of them run against stand-ins rather than the real thing - a PHP built-in server for
# InfluxDB, a PHP stream socket for the broker - which is what keeps the phase dependency
# free, and is also the limit of what it proves.
#
# The tenth is what ADR-0008's retirement left behind. SQLite is an import format now, so
# bin/victual-db-import reads something no engine here produces and nothing else in this
# suite would notice it drifting. The import phase drives that command against committed
# fixtures at both ends of the supported migration span and asserts what the target holds
# afterwards - including the two row transformations the target's own migration run cannot
# see, because it migrates an empty database and the rows arrive after it. It is the only
# phase whose input is a file in the repository rather than a database this script built,
# and that is the point of it.
#
# The eleventh asks one engine at a time, like the rollback and schema phases, and it is
# here because the alternative was nowhere. ChoresService::CalculateNextExecutionAssignment()
# picks the next user for a chore, and two of its four strategies pick from an array PHP
# built out of assignment_config - so a group that resolves to nobody is a pure-PHP hazard
# no view comparison could see. "random" picked with array_rand() in the branch an empty
# group fell into, which is a ValueError and reached a client as a 500;
# "in-alphabetical-order" read ->id off the null array_shift() returns, which is a warning
# and reached one as the null it should have answered with in the first place. A third
# strategy, "who-least-did-first", reads chores_execution_users_statistics instead, which is
# why the phase runs on both engines rather than one: what an empty group means to that view
# is a per-engine answer. Each empty case is paired with a populated control, so a guard that
# answered null to everything fails here rather than passing.
#
# The twelfth is the only phase that wants the database to be *missing*, which is why it
# could live nowhere else. ExceptionController renders the page that reports a failure, and
# it used to need a working database to do it - so a request that failed because the
# database was unreachable produced an uncaught PDOException in the handler for it, with
# nothing above to catch it: a fatal, no status, no body, a lost worker. The phase points a
# configuration at a port nothing listens on and asserts the handler still answers, then
# runs the same script against the migrated database and asserts the real Blade pages came
# back. The second run is the load-bearing one - without it a fallback used for everything
# would pass just as well as a fallback used for nothing.
#
# The thirteenth enters the application like the rollback, chores and error phases, and
# asks PostgreSQL alone like the rbac one, because its subject is above the SQLite freeze.
# products_average_price responded to an edit of a stock entry only where that entry carried
# an origin booking with its own stock_id, and OpenProduct() splits an entry into a remainder
# that has none - so the same correction counted or did not depending on whether an unrelated
# open had happened. The view phase structurally cannot see this: it compares the two engines
# rather than an expected value, so both agreeing on a wrong average passes, and its fixtures
# contain no stock-edit rows at all, which leaves stock_edited_entries exercised only in its
# empty state. Every split case here is paired with an unsplit control that has to produce the
# same number, because a split case alone would be satisfied by any change that moved the
# average rather than by the right one.
#
# The fourteenth is PostgreSQL-only for the same reason the thirteenth is - its subject is
# migrations/0268.pgsql.sql, above the freeze - but it is worth saying why the view phase
# cannot cover it even in principle, because on the face of it a new view is exactly what that
# phase is for. The view phase seeds SQLite and copies the tables into PostgreSQL through the
# importer, which copies the columns the two sides share; product_groups.min_stock_amount
# exists on one side only, so it arrives at its DEFAULT 0 for every row and every group is
# trivially not short. A seed there would pass while asserting nothing. This phase also drives
# StockController::Overview() and reads the rendered page, because the feature's UI names short
# groups as things to act on and the page's default filter excludes precisely the out-of-stock
# members that acting on them means buying.
#
# The fifteenth is above the freeze like the thirteenth and fourteenth - its subject is
# migrations/0273.pgsql.sql - and it is here rather than in the view or trigger phases because
# neither could see what it asks. The view phase seeds SQLite and copies the tables across
# through the importer's common-column logic, so locations.parent_location_id would arrive
# NULL for every row and every assertion about a tree would be an assertion about a flat list.
# The trigger phase applies the same script to both engines and diffs the tables afterwards,
# which cannot express "this write was refused, and refused for this reason" - and three
# different rules refuse a write to locations, so a phase that only asked whether one was
# refused would pass when the wrong one fired. It also runs past the database: the delete
# refusal has to arrive at a client as a sentence rather than as a driver message, since
# BaseApiController::GenericErrorResponse() replaces anything beginning `SQLSTATE[`, and that
# is only visible through the controller. Every refusal here is paired with a control that has
# to still be accepted, because a guard that refused everything would satisfy refusals alone.
#
# The sixteenth is above the freeze for the same reason the thirteenth through fifteenth are
# - its subject is migrations/0275.pgsql.sql - and the view phase cannot stand in for it for
# the fifteenth's own reason: the importer's common-column copy would leave opened_amount NULL
# on every row, so every assertion about a measured entry would be an assertion about an
# unmeasured one. Its cases follow docs/plans/landed/28-open-container-measurement.md's own
# Verification list: coexistence against the negative control the old tare mechanism gets
# wrong, two opened containers with one measured, the open=1/amount>1 refusal-or-split, an
# undo round trip through a full consume, undoing an opening on a measured entry, a split
# carrying the measurement once, an unconvertible unit refused at entry, a conversion deleted
# out from under a stored measurement, a volume measured by weight, and a measured entry left
# untouched by compaction while an unmeasured split entry beside it merges.
#
# The seventeenth is above the freeze like the thirteenth through sixteenth - its subject is
# migrations/0276.pgsql.sql - and it is here rather than in the view or trigger phases for the
# locations phase's own reason: the view phase seeds SQLite and copies the tables across
# through the importer's common-column logic, so product_location_min_stock would exist on one
# side only and every pair would be trivially not short. It also enters the application to
# call TransferProduct() and WeighLocation() directly, which no comparison between two SQL
# scripts could exercise, and it holds the one negative control this plan's own verification
# section asks for by name: the retired product-scoped tare formula misreading the exact
# scenario the location-scoped correction gets right, reproduced as arithmetic since ADR-0022
# decision 7 removes the mechanism itself from this codebase entirely.
#
# The eighteenth is above the freeze like the thirteenth through seventeenth - its subject is
# migrations/0278.pgsql.sql - and it is here for the fifteenth's own reason, one table over:
# the view phase seeds SQLite and copies the tables across through the importer's
# common-column logic, so product_groups.parent_product_group_id would arrive NULL for every
# row and every assertion about a tree would be an assertion about a flat list, and the
# trigger phase cannot express "this write was refused, and refused for this reason" when two
# different rules refuse a write to the same table. Its cases follow plan 30's own Verification
# list, including the mixed node ADR-0023 decision 6 claims needs no special case - a group
# holding a product and a subgroup at once - and the concurrent re-parenting case built the
# same way the fifteenth's own is, because the hazard it guards against is the same hazard on
# a different table.
#
# Four phases have no numbered paragraph above: rbac, pricevisibility, substitutions and
# apikeys. Each is PostgreSQL-only for the thirteenth's reason - its subject is a migration
# above the freeze - and each states its own why in its own script's header, which is where
# a reader of that phase looks anyway. The count in the first line is of phases the case
# statement at the bottom dispatches, not of paragraphs here; it was nineteen when four of
# the twenty-two had not been written, and issue #176 is where the drift was noticed. It
# had drifted again by 2026-09-21 - twenty-five written against thirty-three dispatched -
# and the wirecontract phase's own pull request is where it was recounted.
#
# The twenty-third, pgtap, is not a differential phase at all: it is ADR-0025's tier 2,
# SQL logic tested by pgTAP and run by pg_prove rather than compared between engines. See
# .devtools/pgtap/README.md for what "the check passes" means there - completeness, not a
# comparison - and rbac for tier 1, PHPUnit against a real PostgreSQL, which run-tests.sh
# reaches the same way (a phase's line here calling out to another runner) rather than by
# reimplementing either one.
#
# The twenty-fourth, contract, is plan 14 piece 2 (issue #83): the response-contract
# snapshot ADR-0025 decision 4 said would be written in tier 1 from the start, not as a
# twenty-fifth bespoke script ported later. It is not a differential phase either - there
# is only one engine left to boot the application on (ADR-0008), so the "engine vs engine"
# leg the plan describes is moot and is not attempted here. What it compares instead: the
# live Slim route table against victual.openapi.json (both directions, so a route removed
# from one side is as loud as one added to the other); the recorded JSON key set and
# scalar type of every GET operation's response, for an Admin caller and for the CHILD
# role, against committed golden files (tests/Pgsql/snapshots/); the CHILD response at
# every entity permission_fields gates against the Admin one, asserted equal minus exactly
# the redacted keys; and a completeness sweep of the OpenAPI schemas and the recorded
# bodies for the price/cost/value vocabulary, failing on any field carrying neither an
# x-visibility annotation nor a permission_fields row. See tests/Pgsql/ContractTest.php's
# own docblock for what is and is not invoked - the label pairing/worker/renderer
# endpoints need real device credentials this harness does not have, and are covered by
# the route-table/spec parity leg only, the same way plan 25/27's physical print
# verification stayed outside every other phase here.
#
# This script is deliberately thin: it builds the databases, loops, and collects exit
# codes. Everything that has to decide whether two result sets are the same is PHP, in
# difftest.php, trigdifftest.php and migratedifftest.php, which share their normalisation
# rules with the application through Victual\Services\Database\ValueComparison.
#
# Connection settings come from the environment. The two PHP tools were written with
# disjoint variable namespaces (DIFFTEST_* and TRIGTEST_*) and this is where they are
# reconciled onto one set, so that running the suite is a command rather than a recipe.
#
#   PGHOST, PGPORT, PGUSER, PGPASSWORD   PostgreSQL connection (libpq's own names). The user is a
#                                        superuser, which makes the databases and roles; every
#                                        test runs as a role deploy/postgres/roles.sql makes
#   SUITE_ROLE_PREFIX                    what those roles' names start with (default victual_)
#   SUITE_PGSQL_VIEW_DB                  database for the view tests    (default victual_full)
#   SUITE_PGSQL_TRIGGER_DB               database for the trigger tests (default victual_trig)
#   SUITE_PGSQL_MIGRATE_DB               database for the migration test (default victual_migrate)
#   SUITE_PGSQL_ROLLBACK_DB              database for the rollback tests (default victual_rollback)
#   SUITE_PGSQL_FILTER_DB                database for the filter tests  (default victual_filter)
#   SUITE_PGSQL_SCHEMA_DB                database for the schema gate   (default victual_schema)
#   SUITE_PGSQL_RICHTEXT_DB              database for the rich text phase (default victual_richtext)
#   SUITE_PGSQL_FILES_DB                 database for the file import tests (default victual_files)
#   SUITE_PGSQL_MQTT_DB                  database for the mqtt tests    (default victual_mqtt)
#   SUITE_PGSQL_IMPORT_DB                database for the import tests  (default victual_import)
#   SUITE_PGSQL_CHORES_DB                database for the chore assignment tests (default victual_chores)
#   SUITE_PGSQL_ERRORS_DB                database for the error path tests (default victual_errors)
#   SUITE_ERRORS_DEAD_PORT               port nothing listens on, for the unreachable half
#                                        of the error path tests (default 8392)
#   SUITE_MQTT_STANDIN_PORT              port for the stand-in InfluxDB (default 8390)
#   SUITE_MQTT_BROKER_PORT               port for the recording MQTT stand-in (default 8391)
#   SUITE_SCRATCH                        where the throwaway databases go
#   SUITE_JOBS                           how many phases `all` runs at once (default: the
#                                        number of processors, and at most 4)
#   SUITE_ALLOW_RESERVED_HOLES           set to 1 to waive a migration number that
#                                        migrations/RESERVATIONS.md says an unmerged branch
#                                        owns; never set in CI
#   SUITE_COVERAGE                       set to 1 to measure line coverage of the run
#   SUITE_COVERAGE_DIR                   where the coverage data goes (default under SUITE_SCRATCH)
#   SUITE_COVERAGE_CLOVER                also write a Clover XML report to this path
#
# The coverage variables are documented in full in .devtools/coverage/README.md.
#
# Under docker compose all of these are already set; see docker-compose.yml.

set -euo pipefail

VICTUAL_ROOT="${VICTUAL_ROOT:-$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)}"
export VICTUAL_ROOT

SUITE_DIR="$VICTUAL_ROOT/.devtools/pgsql"
SUITE_SCRATCH="${SUITE_SCRATCH:-${TMPDIR:-/tmp}/victual-suite}"

PGHOST="${PGHOST:-127.0.0.1}"
PGPORT="${PGPORT:-5432}"
PGUSER="${PGUSER:-victual}"
PGPASSWORD="${PGPASSWORD:-victual}"
export PGHOST PGPORT PGUSER PGPASSWORD

# JIT compilation is off for every connection the suite opens. The planner overestimates the
# cost of statements over the larger views and compiles them for longer than they run: on
# 2026-12-28 one INSERT in the migrations took 2,124 ms with JIT and 58 ms without. JIT changes
# how a plan is executed, not the plan or its result. A test that sets PGOPTIONS for a child
# process keeps what is already in it.
export PGOPTIONS="${PGOPTIONS:+$PGOPTIONS }-c jit=off"

# From here on PGUSER is the application's login, and as_admin and as_migrate are the other two.
. "$SUITE_DIR/suite-roles.sh"
suite_roles_use

# The first administrator's password on every database this suite migrates. Without it
# each fresh database would get a generated one, reported through error_log() - a line of
# stderr per migrated schema, for passwords nothing here uses. BootstrapAdminTest unsets it
# for the one case that tests the generated path, and asserts this value for the other.
VICTUAL_BOOTSTRAP_ADMIN_PASSWORD="${VICTUAL_BOOTSTRAP_ADMIN_PASSWORD:-suite-bootstrap-password}"
export VICTUAL_BOOTSTRAP_ADMIN_PASSWORD

VIEW_DB="${SUITE_PGSQL_VIEW_DB:-victual_full}"
TRIGGER_DB="${SUITE_PGSQL_TRIGGER_DB:-victual_trig}"
MIGRATE_DB="${SUITE_PGSQL_MIGRATE_DB:-victual_migrate}"
ROLLBACK_DB="${SUITE_PGSQL_ROLLBACK_DB:-victual_rollback}"
FILTER_DB="${SUITE_PGSQL_FILTER_DB:-victual_filter}"
SCHEMA_DB="${SUITE_PGSQL_SCHEMA_DB:-victual_schema}"
RICHTEXT_DB="${SUITE_PGSQL_RICHTEXT_DB:-victual_richtext}"
FILES_DB="${SUITE_PGSQL_FILES_DB:-victual_files}"
MQTT_DB="${SUITE_PGSQL_MQTT_DB:-victual_mqtt}"
IMPORT_DB="${SUITE_PGSQL_IMPORT_DB:-victual_import}"
CHORES_DB="${SUITE_PGSQL_CHORES_DB:-victual_chores}"
ERRORS_DB="${SUITE_PGSQL_ERRORS_DB:-victual_errors}"
ERRORS_DEAD_PORT="${SUITE_ERRORS_DEAD_PORT:-8392}"
MQTT_STANDIN_PORT="${SUITE_MQTT_STANDIN_PORT:-8390}"
MQTT_BROKER_PORT="${SUITE_MQTT_BROKER_PORT:-8391}"

# ADR-0008 retired SQLite as a runtime engine: DB_DRIVER no longer accepts it and
# DatabaseDialect::Create() refuses to construct the dialect. This suite is the one caller
# that still has to, because what it measures is that the retirement changed nothing - see
# DatabaseDialect::SQLITE_TOOLING_ENV, and ADR-0008's option C for why the harness outlives
# the engine it compares against. Exported once, here, so that every phase and every child
# process the phases start inherits it and no phase has to remember.
export DIFFTEST_SQLITE_RUNTIME=1

WHICH="${1:-all}"

# Every phase there is; `all` runs each of them, and CI starts their jobs, in this order. The
# slowest come first, by how long their CI jobs take, so that a long phase does not start last
# and leave the other processors idle. rendereragreement is long only in CI, which compiles the
# renderer for it. A phase that is missing from this
# list does not run by name either, so it cannot be left out of `all` unnoticed.
PHASES=(
	wirecontract consumption stockcoverage pgtap labelapi authstack rbac stocklocations
	rendereragreement labelservices managedschema bootstrapadmin oauth usercontext
	stockpages httpboot householdpages mqtt dialectpolicy contract bookingidempotency
	tracing mqttcoverage helperunits stockmaintenance storagefiles import stockconcurrency chores
	demodata recipeoperations credentialsplit genericquery mealplan migrate views triggers
	rollback filter schema richtext files pricevisibility errors average groupminstock
	locations productgroups substitutions openmeasure workingcontainer apikeys
	shopliststores rootentry mcpauth uploadclamp labeltracking serverversion openapisecurity
	barcodelookup openapidocument canonicaljson pathparameters labelidentity labelartifacts
	labelprintjobs labelkinds labelworkerapi labelregistry
)

say() { printf '%s\n' "$*"; }

fail() { printf '%s\n' "$*" >&2; exit 1; }

command -v php >/dev/null || fail 'php not found on PATH'
[ -f "$VICTUAL_ROOT/packages/autoload.php" ] || fail 'packages/ is missing — run composer install first'

mkdir -p "$SUITE_SCRATCH"

# `all` starts this script once per phase, with this set. What the phases share - the roles,
# the migrated template, the coverage directory, the pristine SQLite database - is built by the
# first process, before any phase starts, and the phases only read or copy it.
SUITE_CHILD="${SUITE_CHILD:-0}"

if [ "$WHICH" != all ]; then
	known=0
	for phase in "${PHASES[@]}"; do
		if [ "$phase" = "$WHICH" ]; then known=1; fi
	done
	[ "$known" = 1 ] || fail "unknown target: $WHICH (expected all, or one of: ${PHASES[*]})"
fi

if [ "$SUITE_CHILD" = 0 ]; then
	suite_roles_provision || fail 'could not create the database roles'
fi

# --- Coverage ---------------------------------------------------------------------
#
# The suite is a dozen short-lived PHP processes, so it is hooked at the interpreter
# rather than at each call site: an extra ini directory sets auto_prepend_file, and
# .devtools/coverage/prepend.php starts a driver in every process that then runs. Nothing
# below this point knows coverage exists, which is the point — a phase added later is
# measured without being told to be.
#
# The leading colon in PHP_INI_SCAN_DIR means "the usual directory, and then this one", so
# the platform's own extension ini files still load.

COVERAGE_DIR=""

if [ "${SUITE_COVERAGE:-0}" = "1" ] && [ "$SUITE_CHILD" = 0 ]; then
	COVERAGE_DIR="${SUITE_COVERAGE_DIR:-$SUITE_SCRATCH/coverage}"

	php -r 'exit(extension_loaded("pcov") || extension_loaded("xdebug") ? 0 : 1);' \
		|| fail 'SUITE_COVERAGE=1 but neither pcov nor xdebug is loaded'

	# Cleared, not appended to: merging this run's data with the last one would report
	# lines as covered that this run never reached.
	rm -rf "$COVERAGE_DIR"
	mkdir -p "$COVERAGE_DIR"

	COVERAGE_INI_DIR="$SUITE_SCRATCH/coverage-ini"
	rm -rf "$COVERAGE_INI_DIR"
	mkdir -p "$COVERAGE_INI_DIR"

	cat > "$COVERAGE_INI_DIR/99-victual-coverage.ini" <<-INI
		auto_prepend_file=$VICTUAL_ROOT/.devtools/coverage/prepend.php
		pcov.directory=$VICTUAL_ROOT
		pcov.enabled=1
	INI

	# Every measured process parses the files it ran to find their executable lines;
	# analysing them once here lets each one read the result instead. prepend.php uses
	# this directory only if it exists, which is why it is warmed before anything runs.
	# Before the export below, so this process is not itself measured.
	rm -rf "$COVERAGE_DIR-analysis"
	php "$VICTUAL_ROOT/.devtools/coverage/warm-analysis-cache.php" "$COVERAGE_DIR-analysis" \
		|| fail 'could not warm the coverage analysis cache'

	export PHP_INI_SCAN_DIR=":$COVERAGE_INI_DIR"
	export VICTUAL_COVERAGE_DIR="$COVERAGE_DIR"

	say "measuring coverage into $COVERAGE_DIR"
fi

# After coverage is on: this is the run's one ordinary migration of an empty database.
# prepend.php puts the label in the name of what it writes, which is how report.php knows that a
# phase was measured and collect.php which files it loaded. What the phases share is
# labelled "shared".
export VICTUAL_COVERAGE_LABEL=shared
if [ "$SUITE_CHILD" = 0 ]; then
	build_migrated_template || fail 'could not migrate the database the others are copied from'
fi
if [ "$WHICH" != all ]; then
	export VICTUAL_COVERAGE_LABEL="$WHICH"
fi

# --- The pristine SQLite database -------------------------------------------------
#
# Built here rather than expected at an operator-known path, so that the suite has no
# prerequisite a clean checkout cannot satisfy. bin/victual-migrate creates the schema;
# fixtures/00_base.sql adds the rows the tests refer to.

PRISTINE="$SUITE_SCRATCH/pristine.db"

# The same database one step earlier: migrated, and nothing else. That is what the
# migration phase compares against, and it has to be taken before the fixture goes in.
MIGRATED_ONLY="$SUITE_SCRATCH/migrated-only.db"

build_pristine() {
	local datapath="$SUITE_SCRATCH/pristine-data"

	rm -rf "$datapath"
	write_sqlite_config "$datapath"

	VICTUAL_DATAPATH="$datapath" php "$VICTUAL_ROOT/bin/victual-migrate" --quiet \
		|| fail 'could not migrate the pristine SQLite database'

	cp "$datapath/victual.db" "$MIGRATED_ONLY"

	php "$SUITE_DIR/apply-sql.php" "sqlite:$datapath/victual.db" "$SUITE_DIR/fixtures/00_base.sql" \
		|| fail 'could not apply the base fixture to the pristine database'

	mv "$datapath/victual.db" "$PRISTINE"
	rm -rf "$datapath"
}

# --- The PostgreSQL side ----------------------------------------------------------
#
# Each target database is dropped and copied from one that this run's bin/victual-migrate built,
# so a run never inherits state from the last one. A suite that can pass because of what a previous
# run left behind is not measuring anything.

build_pgsql() {
	migrated_database "$1"
}

failures=0

# PostgreSQL-only role and read model, alongside the frozen differential contract.
#
# ADR-0025 spike 2: ported to PHPUnit (tests/Pgsql/RbacTest.php). Unlike the differential
# phases above, the database this creates is never migrated: each PHPUnit test class makes its
# own, a copy of the migrated template (ADR-0069, Victual\Tests\Support\PgsqlSchemaTestCase).
# This one only gives the process something to connect to before its first class starts.
run_rbac_tests() {
	local dbname="victual_rbac"
	fresh_database "$dbname"

	local datapath="$SUITE_SCRATCH/rbac-data"
	rm -rf "$datapath"
	mkdir -p "$datapath"
	cat > "$datapath/config.php" <<-'PHPCONFIG'
		<?php
		Setting('DB_DRIVER', 'pgsql');
		Setting('DB_HOST', getenv('PGHOST'));
		Setting('DB_PORT', intval(getenv('PGPORT')));
		Setting('DB_NAME', getenv('PHPUNIT_DB_NAME'));
		Setting('DB_USER', getenv('PGUSER'));
		Setting('DB_PASSWORD', getenv('PGPASSWORD'));
	PHPCONFIG

	say ""
	if ! VICTUAL_DATAPATH="$datapath" PHPUNIT_DB_NAME="$dbname" \
		php "$VICTUAL_ROOT/packages/bin/phpunit" --configuration "$VICTUAL_ROOT/phpunit.xml" --testsuite rbac; then
		failures=$((failures + 1))
	fi

	rm -rf "$datapath"
}

# --- Response-contract snapshot (plan 14 piece 2, issue #83) -----------------------
#
# Same shape as run_rbac_tests(): an empty phase database, and a
# migrated one for each class (PgsqlSchemaTestCase).

run_contract_tests() {
	local dbname="victual_contract"
	fresh_database "$dbname"

	local datapath="$SUITE_SCRATCH/contract-data"
	rm -rf "$datapath"
	mkdir -p "$datapath"
	# HTMLPurifier serialises its definition cache under VIEWCACHE_PATH, which config-dist.php
	# puts inside the data path. The fixture graph writes through GenericEntityApiController
	# repeatedly, so the purifier runs on every one of those; without the directory it warns,
	# and phpunit.xml's failOnWarning=true turns that into a failure. Same reason every other
	# write-capable phase below creates this directory.
	mkdir -p "$datapath/viewcache"
	cat > "$datapath/config.php" <<-PHPCONFIG
		<?php
		Setting('DB_DRIVER', 'pgsql');
		Setting('DB_HOST', getenv('PGHOST'));
		Setting('DB_PORT', intval(getenv('PGPORT')));
		Setting('DB_NAME', getenv('PHPUNIT_DB_NAME'));
		Setting('DB_USER', getenv('PGUSER'));
		Setting('DB_PASSWORD', getenv('PGPASSWORD'));
		// The thermal-print route is in this phase's fixture graph (it is a real /api
		// operation the snapshot has to cover), and the default TPRINTER_CONNECTOR is a
		// real device path (/dev/usb/lp0) - pointed at a scratch file instead so the
		// suite never touches hardware.
		Setting('TPRINTER_CONNECTOR', '$datapath/printer-out');
		// The account link routes answer 404 without an issuer. The test never asks this one.
		Setting('OAUTH_ISSUER', 'https://id.example.test/realms/victual');
		Setting('OAUTH_API_AUDIENCE', 'https://victual.example.test/api');
		Setting('OAUTH_CLIENT_SECRET', 'contract');
	PHPCONFIG

	say ""
	if ! VICTUAL_DATAPATH="$datapath" PHPUNIT_DB_NAME="$dbname" \
		php "$VICTUAL_ROOT/packages/bin/phpunit" --configuration "$VICTUAL_ROOT/phpunit.xml" --testsuite contract; then
		failures=$((failures + 1))
	fi

	rm -rf "$datapath"
}

# --- Shopping list store link tests -------------------------------------------------
#
# Plan 05 parts A and C (issue #85), migrations/0286.pgsql.sql. Written directly in tier 1
# (ADR-0025 decision 7 - new code arrives with its own tests) rather than as a 25th bespoke
# script: same shape as run_contract_tests()/run_rbac_tests(), an empty database
# PgsqlSchemaTestCase migrates itself, per class, into its own schema.

run_shopliststores_tests() {
	local dbname="victual_shopliststores"
	fresh_database "$dbname"

	local datapath="$SUITE_SCRATCH/shopliststores-data"
	rm -rf "$datapath"
	mkdir -p "$datapath"
	mkdir -p "$datapath/viewcache"
	cat > "$datapath/config.php" <<-PHPCONFIG
		<?php
		Setting('DB_DRIVER', 'pgsql');
		Setting('DB_HOST', getenv('PGHOST'));
		Setting('DB_PORT', intval(getenv('PGPORT')));
		Setting('DB_NAME', getenv('PHPUNIT_DB_NAME'));
		Setting('DB_USER', getenv('PGUSER'));
		Setting('DB_PASSWORD', getenv('PGPASSWORD'));
	PHPCONFIG

	say ""
	if ! VICTUAL_DATAPATH="$datapath" PHPUNIT_DB_NAME="$dbname" \
		php "$VICTUAL_ROOT/packages/bin/phpunit" --configuration "$VICTUAL_ROOT/phpunit.xml" --testsuite shopliststores; then
		failures=$((failures + 1))
	fi

	rm -rf "$datapath"
}

# --- Credential split ---------------------------------------------------------------
#
# Plan 20 verification 8, issue #133: deploy/postgres/roles.sql gives the serving image a
# database role with no DDL rights and the migrate image the only one that can migrate, and
# the application still connects and works on the restricted one. Tier 1 like rbac, but the
# test makes a database of its own rather than a schema inside this one - the script grants
# on `public` - so this phase only has to supply the empty database the test connects to
# for CREATE DATABASE, and a data directory for the bootstrap. It needs a role that can
# create roles, which the suite's PGUSER is everywhere the suite runs.
run_credentialsplit_tests() {
	local dbname="victual_credentialsplit"
	fresh_database "$dbname"

	local datapath="$SUITE_SCRATCH/credentialsplit-data"
	rm -rf "$datapath"
	mkdir -p "$datapath"
	mkdir -p "$datapath/viewcache"
	cat > "$datapath/config.php" <<-PHPCONFIG
		<?php
		Setting('DB_DRIVER', 'pgsql');
		Setting('DB_HOST', getenv('PGHOST'));
		Setting('DB_PORT', intval(getenv('PGPORT')));
		Setting('DB_NAME', getenv('PHPUNIT_DB_NAME'));
		Setting('DB_USER', getenv('PGUSER'));
		Setting('DB_PASSWORD', getenv('PGPASSWORD'));
	PHPCONFIG

	say ""
	if ! VICTUAL_DATAPATH="$datapath" PHPUNIT_DB_NAME="$dbname" \
		php "$VICTUAL_ROOT/packages/bin/phpunit" --configuration "$VICTUAL_ROOT/phpunit.xml" --testsuite credentialsplit; then
		failures=$((failures + 1))
	fi

	rm -rf "$datapath"
}

# GET /mealplan rendered for a role that may and a role that may not see the price-bearing
# recipes_resolved fields (plan 19 piece 2's redaction, issue #176 item 4). Tier 1 like
# shopliststores: an empty phase database, and a
# migrated one for each class (PgsqlSchemaTestCase).

run_mealplan_tests() {
	local dbname="victual_mealplan"
	fresh_database "$dbname"

	local datapath="$SUITE_SCRATCH/mealplan-data"
	rm -rf "$datapath"
	mkdir -p "$datapath"
	mkdir -p "$datapath/viewcache"
	cat > "$datapath/config.php" <<-PHPCONFIG
		<?php
		Setting('DB_DRIVER', 'pgsql');
		Setting('DB_HOST', getenv('PGHOST'));
		Setting('DB_PORT', intval(getenv('PGPORT')));
		Setting('DB_NAME', getenv('PHPUNIT_DB_NAME'));
		Setting('DB_USER', getenv('PGUSER'));
		Setting('DB_PASSWORD', getenv('PGPASSWORD'));
	PHPCONFIG

	say ""
	if ! VICTUAL_DATAPATH="$datapath" PHPUNIT_DB_NAME="$dbname" \
		php "$VICTUAL_ROOT/packages/bin/phpunit" --configuration "$VICTUAL_ROOT/phpunit.xml" --testsuite mealplan; then
		failures=$((failures + 1))
	fi

	rm -rf "$datapath"
}

# --- Root entry page tests ---------------------------------------------------------
#
# GET / in production mode through the whole middleware stack, anonymous and logged in
# (tests/Pgsql/RootEntryTest.php). It answered HTTP 500 for both until root learned to
# identify the caller: the route is public, so VICTUAL_USER_ID did not exist, and
# Root() asked per-user permissions to pick the entry page. Same shape as
# run_shopliststores_tests(): an empty phase database, and a
# migrated one for each class (PgsqlSchemaTestCase). Its subprocess helper is a production-mode app, so the
# data path needs the view cache directory and nothing else.

run_rootentry_tests() {
	local dbname="victual_rootentry"
	fresh_database "$dbname"

	local datapath="$SUITE_SCRATCH/rootentry-data"
	rm -rf "$datapath"
	mkdir -p "$datapath"
	mkdir -p "$datapath/viewcache"
	cat > "$datapath/config.php" <<-PHPCONFIG
		<?php
		Setting('DB_DRIVER', 'pgsql');
		Setting('DB_HOST', getenv('PGHOST'));
		Setting('DB_PORT', intval(getenv('PGPORT')));
		Setting('DB_NAME', getenv('PHPUNIT_DB_NAME'));
		Setting('DB_USER', getenv('PGUSER'));
		Setting('DB_PASSWORD', getenv('PGPASSWORD'));
	PHPCONFIG

	say ""
	if ! VICTUAL_DATAPATH="$datapath" PHPUNIT_DB_NAME="$dbname" \
		php "$VICTUAL_ROOT/packages/bin/phpunit" --configuration "$VICTUAL_ROOT/phpunit.xml" --testsuite rootentry; then
		failures=$((failures + 1))
	fi

	rm -rf "$datapath"
}

# --- MCP key type, read-only keys and the capabilities endpoint ----------------------
#
# Issue #208, through the whole middleware stack in production mode
# (tests/Pgsql/McpAuthTest.php): MCP keys in the header, the read-only 403, the
# VICTUAL-API-KEY-TYPE narrowing and GET /api/user/capabilities. Same shape as
# run_rootentry_tests(), whose subprocess helper tests/Pgsql/request-subprocess-helper.php
# generalises to any request.
run_mcpauth_tests() {
	local dbname="victual_mcpauth"
	fresh_database "$dbname"

	local datapath="$SUITE_SCRATCH/mcpauth-data"
	rm -rf "$datapath"
	mkdir -p "$datapath"
	mkdir -p "$datapath/viewcache"
	cat > "$datapath/config.php" <<-PHPCONFIG
		<?php
		Setting('DB_DRIVER', 'pgsql');
		Setting('DB_HOST', getenv('PGHOST'));
		Setting('DB_PORT', intval(getenv('PGPORT')));
		Setting('DB_NAME', getenv('PHPUNIT_DB_NAME'));
		Setting('DB_USER', getenv('PGUSER'));
		Setting('DB_PASSWORD', getenv('PGPASSWORD'));
	PHPCONFIG

	say ""
	if ! VICTUAL_DATAPATH="$datapath" PHPUNIT_DB_NAME="$dbname" \
		php "$VICTUAL_ROOT/packages/bin/phpunit" --configuration "$VICTUAL_ROOT/phpunit.xml" --testsuite mcpauth; then
		failures=$((failures + 1))
	fi

	rm -rf "$datapath"
}

# OAuth access tokens on /api, client registration and sign-in to the browser (OAuthTest.php,
# OAuthRegistrationTest.php and OAuthLoginTest.php in tests/Pgsql/, plan 47), against a stand-in
# issuer that the test starts. A phase of its own because the test sets the OAuth settings
# before the configuration is read, which can happen once in a process. Same shape as
# run_mcpauth_tests().
run_oauth_tests() {
	local dbname="victual_oauth"
	fresh_database "$dbname"

	local datapath="$SUITE_SCRATCH/oauth-data"
	rm -rf "$datapath"
	mkdir -p "$datapath"
	mkdir -p "$datapath/viewcache"
	cat > "$datapath/config.php" <<-PHPCONFIG
		<?php
		Setting('DB_DRIVER', 'pgsql');
		Setting('DB_HOST', getenv('PGHOST'));
		Setting('DB_PORT', intval(getenv('PGPORT')));
		Setting('DB_NAME', getenv('PHPUNIT_DB_NAME'));
		Setting('DB_USER', getenv('PGUSER'));
		Setting('DB_PASSWORD', getenv('PGPASSWORD'));
	PHPCONFIG

	say ""
	if ! VICTUAL_DATAPATH="$datapath" PHPUNIT_DB_NAME="$dbname" \
		php "$VICTUAL_ROOT/packages/bin/phpunit" --configuration "$VICTUAL_ROOT/phpunit.xml" --testsuite oauth; then
		failures=$((failures + 1))
	fi

	rm -rf "$datapath"
}

# --- Bootstrap administrator tests -------------------------------------------------
#
# The first administrator on a fresh database and the forced password change, through the
# whole middleware stack (tests/Pgsql/BootstrapAdminTest.php): no fixed admin/admin, a
# generated password flagged for change, and a flagged account refused by the API except
# for the routes the change-password page needs. Same shape as run_rootentry_tests().

run_bootstrapadmin_tests() {
	local dbname="victual_bootstrapadmin"
	fresh_database "$dbname"

	local datapath="$SUITE_SCRATCH/bootstrapadmin-data"
	rm -rf "$datapath"
	mkdir -p "$datapath"
	mkdir -p "$datapath/viewcache"
	cat > "$datapath/config.php" <<-PHPCONFIG
		<?php
		Setting('DB_DRIVER', 'pgsql');
		Setting('DB_HOST', getenv('PGHOST'));
		Setting('DB_PORT', intval(getenv('PGPORT')));
		Setting('DB_NAME', getenv('PHPUNIT_DB_NAME'));
		Setting('DB_USER', getenv('PGUSER'));
		Setting('DB_PASSWORD', getenv('PGPASSWORD'));
	PHPCONFIG

	say ""
	if ! VICTUAL_DATAPATH="$datapath" PHPUNIT_DB_NAME="$dbname" \
		php "$VICTUAL_ROOT/packages/bin/phpunit" --configuration "$VICTUAL_ROOT/phpunit.xml" --testsuite bootstrapadmin; then
		failures=$((failures + 1))
	fi

	rm -rf "$datapath"
}

# --- Upload clamp announcement ---------------------------------------------------
#
# Issue #217. FileSizeLimit kept the effective upload limit in a static property and
# logged the clamp when it first filled it, calling that "once per process" - but a static
# property does not outlive a php-fpm request (ADR-0007), so the line went out on every
# request. ConfigurationValidator now announces it only under the CLI SAPI, which every
# deployment shape runs exactly once before serving (bin/victual-migrate). The test boots
# the configuration and the validator under php and under php-cgi with different php.ini
# values and reads what reached error_log. No database.

run_uploadclamp_tests() {
	say ""
	if ! php "$VICTUAL_ROOT/packages/bin/phpunit" --configuration "$VICTUAL_ROOT/phpunit.xml" --testsuite uploadclamp; then
		failures=$((failures + 1))
	fi
}

# --- Label writes and change tracking -----------------------------------------------
#
# The label endpoints write through DatabaseService::InTransaction() and advance the
# changed time (tests/Pgsql/LabelWriteTrackingTest.php): a committed write does, a read and
# a rolled-back write do not. Same shape as run_mcpauth_tests().
run_labeltracking_tests() {
	local dbname="victual_labeltracking"
	fresh_database "$dbname"

	local datapath="$SUITE_SCRATCH/labeltracking-data"
	rm -rf "$datapath"
	mkdir -p "$datapath"
	mkdir -p "$datapath/viewcache"
	cat > "$datapath/config.php" <<-PHPCONFIG
		<?php
		Setting('DB_DRIVER', 'pgsql');
		Setting('DB_HOST', getenv('PGHOST'));
		Setting('DB_PORT', intval(getenv('PGPORT')));
		Setting('DB_NAME', getenv('PHPUNIT_DB_NAME'));
		Setting('DB_USER', getenv('PGUSER'));
		Setting('DB_PASSWORD', getenv('PGPASSWORD'));
	PHPCONFIG

	say ""
	if ! VICTUAL_DATAPATH="$datapath" PHPUNIT_DB_NAME="$dbname" \
		php "$VICTUAL_ROOT/packages/bin/phpunit" --configuration "$VICTUAL_ROOT/phpunit.xml" --testsuite labeltracking; then
		failures=$((failures + 1))
	fi

	rm -rf "$datapath"
}

# --- Wire contract: the five defects the Swift client found --------------------------
#
# Issues #229 to #233 (tests/Pgsql/WireContractTest.php), through the whole middleware
# stack in production mode plus assertions on victual.openapi.json itself: a Content-Type
# carrying a charset is accepted on every write, the eleven documented-boolean properties
# are true/false on the wire while the integers beside them are not, nothing is typed
# format: date-time but the one field that really is RFC 3339, the GET /objects/{entity}
# union members are mutually exclusive, and GET /user is documented as the array it
# returns. Same shape as run_mcpauth_tests().
run_bookingidempotency_tests() {
	local dbname="victual_bookingidempotency"
	fresh_database "$dbname"

	local datapath="$SUITE_SCRATCH/bookingidempotency-data"
	rm -rf "$datapath"
	mkdir -p "$datapath"
	mkdir -p "$datapath/viewcache"
	cat > "$datapath/config.php" <<-PHPCONFIG
		<?php
		Setting('DB_DRIVER', 'pgsql');
		Setting('DB_HOST', getenv('PGHOST'));
		Setting('DB_PORT', intval(getenv('PGPORT')));
		Setting('DB_NAME', getenv('PHPUNIT_DB_NAME'));
		Setting('DB_USER', getenv('PGUSER'));
		Setting('DB_PASSWORD', getenv('PGPASSWORD'));
	PHPCONFIG

	say ""
	if ! VICTUAL_DATAPATH="$datapath" PHPUNIT_DB_NAME="$dbname" \
		php "$VICTUAL_ROOT/packages/bin/phpunit" --configuration "$VICTUAL_ROOT/phpunit.xml" --testsuite bookingidempotency; then
		failures=$((failures + 1))
	fi

	rm -rf "$datapath"
}

run_wirecontract_tests() {
	local dbname="victual_wirecontract"
	fresh_database "$dbname"

	local datapath="$SUITE_SCRATCH/wirecontract-data"
	rm -rf "$datapath"
	mkdir -p "$datapath"
	mkdir -p "$datapath/viewcache"
	cat > "$datapath/config.php" <<-PHPCONFIG
		<?php
		Setting('DB_DRIVER', 'pgsql');
		Setting('DB_HOST', getenv('PGHOST'));
		Setting('DB_PORT', intval(getenv('PGPORT')));
		Setting('DB_NAME', getenv('PHPUNIT_DB_NAME'));
		Setting('DB_USER', getenv('PGUSER'));
		Setting('DB_PASSWORD', getenv('PGPASSWORD'));
	PHPCONFIG

	say ""
	if ! VICTUAL_DATAPATH="$datapath" PHPUNIT_DB_NAME="$dbname" \
		php "$VICTUAL_ROOT/packages/bin/phpunit" --configuration "$VICTUAL_ROOT/phpunit.xml" --testsuite wirecontract; then
		failures=$((failures + 1))
	fi

	rm -rf "$datapath"
}

# --- Server version -----------------------------------------------------------------
#
# PostgresDialect::MINIMUM_MAJOR_VERSION is the oldest server the application starts on.
# The phase fails when the server the suite is running against is below it, so the number
# cannot rise above what is actually tested. No database of its own.

run_serverversion_tests() {
	say ""
	if ! php "$VICTUAL_ROOT/packages/bin/phpunit" --configuration "$VICTUAL_ROOT/phpunit.xml" --testsuite serverversion; then
		failures=$((failures + 1))
	fi
}

# --- OpenAPI security contract ---------------------------------------------------------
#
# Issue #803: the securitySchemes and security requirements victual.openapi.json declares
# match what the authentication middleware accepts - the session cookie name, the header,
# the one query-string credential (the calendar secret) and the label worker routes. No
# database of its own; it reads the route table and the document.

run_openapisecurity_tests() {
	say ""
	if ! php "$VICTUAL_ROOT/packages/bin/phpunit" --configuration "$VICTUAL_ROOT/phpunit.xml" --testsuite openapisecurity; then
		failures=$((failures + 1))
	fi
}

# --- Price visibility tests --------------------------------------------------------
#
# Plan 19 piece 2, issue #84. PostgreSQL only, for the same reason the rbac phase is:
# migrations/0280.pgsql.sql (STOCK_PRICES_VIEW, permission_fields) is above the SQLite
# freeze. A migrated database and nothing else - the phase makes its own product, stock
# entry, recipe and shopping list row, real bookings through StockService, and moves one
# fixture caller between the seeded Child, Guest, Adult and Admin roles (plus a bare
# STOCK_VIEW direct grant, the plan's own named pre-upgrade residue) asserting which price
# and cost fields each one gets back from the actual controllers.

run_price_visibility_tests() {
	local dbname="victual_price_visibility"
	build_pgsql "$dbname"

	local datapath="$SUITE_SCRATCH/price-visibility-data"
	rm -rf "$datapath"
	write_pgsql_config "$datapath"

	say ""
	if ! VICTUAL_DATAPATH="$datapath" DIFFTEST_DB_NAME="$dbname" php "$SUITE_DIR/price-visibility-tests.php"; then
		failures=$((failures + 1))
	fi

	rm -rf "$datapath"
}

# --- Average price tests ----------------------------------------------------------
#
# PostgreSQL only, and for the same reason the rbac phase is: the view under test is
# replaced by migrations/0267.pgsql.sql, which is above the SQLite freeze, so there is no
# second engine to ask. A migrated database and nothing else - the phase makes its own
# products, and the base fixture's rows would only be noise in a weighted average.

run_average_price_tests() {
	local dbname="victual_average_price"
	build_pgsql "$dbname"

	local datapath="$SUITE_SCRATCH/average-price-data"
	rm -rf "$datapath"
	write_pgsql_config "$datapath"

	say ""
	if ! VICTUAL_DATAPATH="$datapath" DIFFTEST_DB_NAME="$dbname" php "$SUITE_DIR/average-price-tests.php"; then
		failures=$((failures + 1))
	fi

	rm -rf "$datapath"
}

# --- Product group minimum stock tests ---------------------------------------------
#
# PostgreSQL only: migrations/0268.pgsql.sql is above the SQLite freeze, so there is no second
# engine holding either the column or the view. A migrated database and nothing else - the
# phase makes its own groups and products, because what it asserts are exact shortfalls and
# the base fixture's rows would only be terms in somebody else's sum.

run_group_min_stock_tests() {
	local dbname="victual_group_min_stock"
	build_pgsql "$dbname"

	local datapath="$SUITE_SCRATCH/group-min-stock-data"
	rm -rf "$datapath"
	write_pgsql_config "$datapath"

	# HTMLPurifier serialises its definition cache under VIEWCACHE_PATH, which config-dist.php
	# puts inside the data path. The phase writes a product group through the API, so the
	# purifier runs; without the directory it warns on every write and the warnings are the
	# loudest thing in a passing run.
	mkdir -p "$datapath/viewcache"

	say ""
	if ! VICTUAL_DATAPATH="$datapath" DIFFTEST_DB_NAME="$dbname" php "$SUITE_DIR/group-min-stock-tests.php"; then
		failures=$((failures + 1))
	fi

	rm -rf "$datapath"
}

# --- Nested locations tests --------------------------------------------------------
#
# PostgreSQL only: migrations/0273.pgsql.sql is above the SQLite freeze, so there is no second
# engine holding the column, the view or the three guards. A migrated database and nothing
# else - the phase builds its own tree, because the base fixture's four locations are flat and
# the file it lives in is loaded by the SQLite side too.

run_nested_locations_tests() {
	local dbname="victual_nested_locations"
	build_pgsql "$dbname"

	local datapath="$SUITE_SCRATCH/nested-locations-data"
	rm -rf "$datapath"
	write_pgsql_config "$datapath"

	# The same reason the group minimum phase makes this directory: the phase writes through
	# the API, so HTMLPurifier runs and wants somewhere to serialise its definition cache.
	mkdir -p "$datapath/viewcache"

	say ""
	if ! VICTUAL_DATAPATH="$datapath" DIFFTEST_DB_NAME="$dbname" php "$SUITE_DIR/nested-locations-tests.php"; then
		failures=$((failures + 1))
	fi

	rm -rf "$datapath"
}

# --- Nested product groups tests ----------------------------------------------------
#
# PostgreSQL only: migrations/0278.pgsql.sql is above the SQLite freeze, so there is no second
# engine holding the column, the view or the two guards. A migrated database and nothing else -
# the phase builds its own tree, because product_groups starts empty after a fresh migrate
# (InitialDataSeeder seeds quantity units and locations, not product groups).

run_nested_product_groups_tests() {
	local dbname="victual_nested_product_groups"
	build_pgsql "$dbname"

	local datapath="$SUITE_SCRATCH/nested-product-groups-data"
	rm -rf "$datapath"
	write_pgsql_config "$datapath"

	# The same reason the nested locations phase makes this directory: the phase writes
	# through the API, so HTMLPurifier runs and wants somewhere to serialise its definition
	# cache.
	mkdir -p "$datapath/viewcache"

	say ""
	if ! VICTUAL_DATAPATH="$datapath" DIFFTEST_DB_NAME="$dbname" php "$SUITE_DIR/nested-product-groups-tests.php"; then
		failures=$((failures + 1))
	fi

	rm -rf "$datapath"
}

# --- Directed product substitution tests --------------------------------------------
#
# PostgreSQL only, for the reason the nested product groups phase gives: migrations/0279.pgsql.sql
# is above the SQLite freeze, so product_substitutions and product_substitutions_resolved have
# no second engine to compare against. The view phase's own products_current_substitutions case
# already covers the existing dual-engine mechanism this migration deliberately leaves alone.

run_product_substitutions_tests() {
	local dbname="victual_product_substitutions"
	build_pgsql "$dbname"

	local datapath="$SUITE_SCRATCH/product-substitutions-data"
	rm -rf "$datapath"
	write_pgsql_config "$datapath"

	# The phase writes through GenericEntityApiController, so HTMLPurifier runs and wants
	# somewhere to serialise its definition cache, the same reason the nested product groups
	# phase makes this directory.
	mkdir -p "$datapath/viewcache"

	say ""
	if ! VICTUAL_DATAPATH="$datapath" DIFFTEST_DB_NAME="$dbname" php "$SUITE_DIR/product-substitutions-tests.php"; then
		failures=$((failures + 1))
	fi

	rm -rf "$datapath"
}

# --- Open container measurement tests ----------------------------------------------
#
# PostgreSQL only, for the reason the nested locations phase gives: migrations/0275.pgsql.sql
# is above the SQLite freeze, so there is no second engine holding the four columns, the
# coherence CHECK or the rewritten stock_current/stock_splits views. The view phase cannot
# stand in for it either - it seeds SQLite and copies rows into PostgreSQL through the
# importer's common-column logic, so opened_amount would arrive NULL on every row and every
# assertion about a measured entry would be an assertion about an unmeasured one.

run_open_container_measurement_tests() {
	local dbname="victual_open_container_measurement"
	build_pgsql "$dbname"

	local datapath="$SUITE_SCRATCH/open-container-measurement-data"
	rm -rf "$datapath"
	write_pgsql_config "$datapath"

	# The phase writes through StockService, whose booking paths insert BookingEventPublisher's
	# outbox row (and, with labels enabled, label print jobs) in the database; neither needs
	# this directory, but the phase also exercises the product write path (RefuseTareEnable),
	# which goes through GenericEntityApiController and, like the other API-driven phases,
	# wants somewhere to serialise HTMLPurifier's definition cache.
	mkdir -p "$datapath/viewcache"

	say ""
	if ! VICTUAL_DATAPATH="$datapath" DIFFTEST_DB_NAME="$dbname" php "$SUITE_DIR/open-container-measurement-tests.php"; then
		failures=$((failures + 1))
	fi

	rm -rf "$datapath"
}

# --- Working container replenishment tests -----------------------------------------
#
# PostgreSQL only: migrations/0276.pgsql.sql is above the SQLite freeze, so there is no second
# engine holding product_location_min_stock, product_location_missing, or the two new columns
# on locations. A migrated database and nothing else - the phase makes its own products and
# locations, because what it asserts are exact shortfalls and exact weighed amounts, and the
# base fixture's rows would only be noise in either sum.

run_working_container_tests() {
	local dbname="victual_working_container"
	build_pgsql "$dbname"

	local datapath="$SUITE_SCRATCH/working-container-data"
	rm -rf "$datapath"
	write_pgsql_config "$datapath"

	# The same reason the group minimum and nested locations phases make this directory: the
	# phase writes through the API, so HTMLPurifier runs and wants somewhere to serialise its
	# definition cache.
	mkdir -p "$datapath/viewcache"

	say ""
	if ! VICTUAL_DATAPATH="$datapath" DIFFTEST_DB_NAME="$dbname" php "$SUITE_DIR/working-container-tests.php"; then
		failures=$((failures + 1))
	fi

	rm -rf "$datapath"
}

# --- API key expiry and rotation tests ----------------------------------------------
#
# PostgreSQL only: migrations/0280.pgsql.sql (api_keys.rotated_from_id) is above the
# SQLite freeze, so there is no second engine to compare against - and the subject is
# dates and rows rather than anything a view comparison could see even if there were. A
# migrated database and nothing else; the phase makes its own user and keys, since the
# fixture's own admin account already holds keys that would be noise in these assertions.

run_apikey_tests() {
	local dbname="victual_apikey"
	build_pgsql "$dbname"

	local datapath="$SUITE_SCRATCH/apikey-data"
	rm -rf "$datapath"
	write_pgsql_config "$datapath"

	say ""
	if ! VICTUAL_DATAPATH="$datapath" DIFFTEST_DB_NAME="$dbname" php "$SUITE_DIR/apikey-tests.php"; then
		failures=$((failures + 1))
	fi

	rm -rf "$datapath"
}

# --- pgTAP (ADR-0025 tier 2) --------------------------------------------------------
#
# A fully migrated database, the way build_pgsql gives every differential phase one -
# the trigger family under test (migrations/0269.pgsql.sql, 0273.pgsql.sql) is real
# schema, not a reduced fixture. pgtap is a PostgreSQL extension, installed into this
# one database and nowhere else per decision 6: the production images never run tests
# and get no surface for it, and CI installs it into the postgres:16 service before
# this phase runs (see .github/workflows/tests.yml).
#
# pg_prove is a Perl script, not a PHP one - .devtools/pgtap/README.md is the measure
# here (completeness, not coverage). check-pgtap-coverage.php runs right after it, in
# the same phase: the sixteen names that README's "What is not covered yet" once listed
# now all have rows and test files, so there is nothing left that would fail every build
# on functions predating pgTAP entirely - the "threshold nobody chose" the coverage
# floor's own README warns against no longer applies once the list is complete, and it
# is a real gate from here on, the way check-migrations.php already is for migration
# numbering. It accumulates into the same $failures counter pg_prove does rather than
# calling fail() outright, so a single run of `all` reports every phase's problems
# together instead of stopping at the first one.

#
# Autovacuum is off on this database's tables. Its files insert fixtures and roll them
# back, and autovacuum, when it gets to a table between two files, records statistics for
# rows that no longer exist. The plan-work bounds in 028 measured a different plan in that
# state; see .devtools/pgtap/README.md, "How a bound is measured". With autovacuum off,
# every file sees the statistics a freshly migrated schema has, on every run.

# Turns autovacuum off on every table in a database, so nothing analyzes a table while
# pgTAP files are measuring plans in it.
disable_autovacuum() {
	as_admin psql -h "$PGHOST" -p "$PGPORT" -d "$1" -v ON_ERROR_STOP=1 -q <<-'SQL' || fail "could not turn autovacuum off in $1"
		SELECT format('ALTER TABLE %I.%I SET (autovacuum_enabled = false)', schemaname, relname)
		FROM pg_stat_user_tables
		\gexec
	SQL
}

# The database is migrated the way a deployment is: by the migrating role that
# deploy/postgres/roles.sql made, without superuser. 043-managed-schema-privileges.sql reads what
# that leaves. pg_prove itself connects as the superuser, because the files create extensions,
# roles and fixtures.
run_pgtap_tests() {
	local dbname="victual_pgtap"
	migrated_database "$dbname"

	say ""
	if ! as_migrate php "$SUITE_DIR/check-schema-files.php" --database="$dbname"; then
		failures=$((failures + 1))
	fi

	command -v pg_prove >/dev/null || fail 'pg_prove not found on PATH (postgresql extension "pgtap" and its pg_prove client)'

	as_admin psql -h "$PGHOST" -p "$PGPORT" -d "$dbname" -v ON_ERROR_STOP=1 -c 'CREATE EXTENSION IF NOT EXISTS pgtap;' \
		|| fail "could not install the pgtap extension into $dbname"
	disable_autovacuum "$dbname"

	say ""
	# shellcheck disable=SC2046 # one argument per file; none of the names holds a space
	if ! as_admin pg_prove -h "$PGHOST" -p "$PGPORT" -d "$dbname" --set app_login="$PGUSER" \
		$(grep -L '^-- @runs-as: application$' "$SUITE_DIR/../pgtap/"*.sql); then
		failures=$((failures + 1))
	fi

	run_pgtap_principal_tests
	run_pgtap_scaling_tests

	# The hot list's closure is read from the schema the migrations built, so the check
	# gets the database pg_prove just ran against.
	say ""
	if ! as_migrate php "$SUITE_DIR/../pgtap/check-pgtap-coverage.php" --database="$dbname"; then
		failures=$((failures + 1))
	fi

}

# The transaction principal (ADR-0063 decision 12, issue #1179), as the application's own login: a
# superuser passes every privilege check these files make, and may not have a principal at all. They
# commit, so they have a database of their own. The usercontext phase runs them through PgBouncer.
run_pgtap_principal_tests() {
	local dbname="victual_pgtap_principal"
	principal_database "$dbname"

	say ""
	# shellcheck disable=SC2046
	if ! pg_prove -h "$PGHOST" -p "$PGPORT" -U "$PGUSER" -d "$dbname" --set role_prefix="$SUITE_ROLE_PREFIX" \
		--set second_login="${SUITE_ROLE_PREFIX}second_login" $(principal_files); then
		failures=$((failures + 1))
	fi
}

# The scaling bounds for hot views and functions (issue #1159; .devtools/pgtap/README.md,
# "Scaling bounds"). They need a stock ledger with the shapes a household writes, so they
# run against a second database that ledger-generator.php fills through StockService, not
# against victual_pgtap, whose files each build a small fixture and roll it back.
#
# Each file measures a statement, grows the data inside its transaction, measures again,
# and rolls the growth back. Rolled-back rows stay in the table files as dead tuples, and
# the planner sizes a table from its file, so the database is vacuumed before every file
# and each file starts from the same table sizes. Autovacuum is off on this database's
# tables for the same reason: an ANALYZE that lands between a file's two measurements
# would change the plan between them. The ledger is analyzed once, after it is generated,
# as an established household's would be.
#
# SUITE_PGTAP_LEDGER_PRODUCTS and SUITE_PGTAP_LEDGER_DAYS size the ledger. The defaults
# give about 2,500 stock_log rows in about a minute; the generator books one call at a
# time, so a larger ledger costs proportionally more time.
run_pgtap_scaling_tests() {
	local dbname="victual_pgtap_ledger"
	local datapath="$SUITE_SCRATCH/pg-data-$dbname"
	local products="${SUITE_PGTAP_LEDGER_PRODUCTS:-30}"
	local days="${SUITE_PGTAP_LEDGER_DAYS:-365}"

	build_pgsql "$dbname"

	rm -rf "$datapath"
	mkdir -p "$datapath"
	cat > "$datapath/config.php" <<-'PHPCONFIG'
		<?php
		Setting('DB_DRIVER', 'pgsql');
		Setting('DB_HOST', getenv('PGHOST'));
		Setting('DB_PORT', intval(getenv('PGPORT')));
		Setting('DB_NAME', getenv('DIFFTEST_DB_NAME'));
		Setting('DB_USER', getenv('PGUSER'));
		Setting('DB_PASSWORD', getenv('PGPASSWORD'));
	PHPCONFIG

	say ""
	say "generating a stock ledger in $dbname ($products products, $days days)"
	# Every booking commits on its own; nothing here needs it to be durable.
	PGOPTIONS="$PGOPTIONS -c synchronous_commit=off" VICTUAL_DATAPATH="$datapath" DIFFTEST_DB_NAME="$dbname" \
		as_migrate php "$SUITE_DIR/ledger-generator.php" --products="$products" --days="$days" --reconcile \
		|| fail "could not generate the stock ledger in $dbname"
	rm -rf "$datapath"

	disable_autovacuum "$dbname"
	as_admin psql -h "$PGHOST" -p "$PGPORT" -d "$dbname" -v ON_ERROR_STOP=1 -q -c 'CREATE EXTENSION IF NOT EXISTS pgtap;' -c 'ANALYZE;' \
		|| fail "could not prepare $dbname"

	local file
	for file in "$SUITE_DIR/../pgtap/scaling/"*.sql; do
		as_admin psql -h "$PGHOST" -p "$PGPORT" -d "$dbname" -v ON_ERROR_STOP=1 -q -c 'VACUUM;' || fail "could not vacuum $dbname"
		say ""
		if ! as_admin pg_prove -h "$PGHOST" -p "$PGPORT" -d "$dbname" "$file"; then
			failures=$((failures + 1))
		fi
	done
}

# --- Migration tests --------------------------------------------------------------
#
# Both databases are built by bin/victual-migrate and then left alone. Nothing is seeded
# into either side, because the question is what migrating alone produces — the state
# every other phase, and every real installation, starts from.

run_migration_tests() {
	build_pgsql "$MIGRATE_DB"

	export MIGRATEDIFF_SQLITE_PATH="$MIGRATED_ONLY"
	export MIGRATEDIFF_PGSQL_DSN="pgsql:host=$PGHOST;port=$PGPORT;dbname=$MIGRATE_DB"
	export MIGRATEDIFF_PGSQL_USER="$PGUSER"
	export MIGRATEDIFF_PGSQL_PASSWORD="$PGPASSWORD"

	say ""
	if ! php "$SUITE_DIR/migratedifftest.php"; then
		failures=$((failures + 1))
	fi
}

# --- View tests -------------------------------------------------------------------
#
# Each seed declares the views it exercises in a leading "-- @views" comment, parsed in
# PHP rather than with grep so that the header is read the same way every time.

run_view_tests() {
	local seeds=("$SUITE_DIR"/view-tests/*.sql)

	if [ ! -e "${seeds[0]}" ]; then
		say 'no view seeds found'
		return 0
	fi

	build_pgsql "$VIEW_DB"

	export DIFFTEST_PGSQL_DSN="pgsql:host=$PGHOST;port=$PGPORT;dbname=$VIEW_DB"
	# The migrating role, because each seed reaches PostgreSQL through the importer, which truncates
	# and turns triggers off.
	export DIFFTEST_PGSQL_USER="$SUITE_MIGRATE_USER"
	export DIFFTEST_PGSQL_PASSWORD="$SUITE_MIGRATE_PASSWORD"

	for seed in "${seeds[@]}"; do
		local views
		views="$(php "$SUITE_DIR/seed-header.php" "$seed")" \
			|| fail "$(basename "$seed") has no @views header"

		# Every seed starts from the same pristine state, so a seed cannot pass
		# because of what the seed before it inserted.
		local sqlite_db="$SUITE_SCRATCH/difftest.db"
		cp "$PRISTINE" "$sqlite_db"
		export DIFFTEST_SQLITE_DSN="sqlite:$sqlite_db"

		say ""
		say "== $(basename "$seed")"

		# shellcheck disable=SC2086 -- the view list is deliberately word-split
		if ! php "$SUITE_DIR/difftest.php" "$seed" $views; then
			failures=$((failures + 1))
		fi
	done
}

# --- Rollback tests ---------------------------------------------------------------
#
# Unlike the three phases above, this one runs against one engine at a time: the question
# is whether a failed operation leaves that engine's ledger intact, which has no
# cross-engine comparison in it.

run_rollback_tests() {
	local datapath="$SUITE_SCRATCH/rollback-sqlite"
	local sqlite_db="$SUITE_SCRATCH/rollback-source.db"

	# SQLite first, from a fresh database with the base fixture, exactly as the pristine
	# database is built.
	rm -rf "$datapath"
	write_sqlite_config "$datapath"

	VICTUAL_DATAPATH="$datapath" php "$VICTUAL_ROOT/bin/victual-migrate" --quiet \
		|| fail 'could not migrate the rollback test database'
	php "$SUITE_DIR/apply-sql.php" "sqlite:$datapath/victual.db" "$SUITE_DIR/fixtures/00_base.sql" \
		|| fail 'could not apply the base fixture for the rollback tests'

	# Kept aside before the tests run, so PostgreSQL starts from the same rows rather
	# than from whatever the SQLite cases left behind.
	cp "$datapath/victual.db" "$sqlite_db"

	say ""
	if ! VICTUAL_DATAPATH="$datapath" php "$SUITE_DIR/rollback-tests.php"; then
		failures=$((failures + 1))
	fi

	rm -rf "$datapath"

	# Then PostgreSQL, which is the half that was never covered before: the injector has
	# to be written twice because RAISE(ABORT) has no PostgreSQL equivalent outside a
	# function, and a rollback is exactly the sort of thing two engines can differ on.
	build_pgsql "$ROLLBACK_DB"

	local pgdatapath="$SUITE_SCRATCH/rollback-pgsql"
	rm -rf "$pgdatapath"
	mkdir -p "$pgdatapath"

	cat > "$pgdatapath/config.php" <<-'PHPCONFIG'
		<?php
		Setting('DB_DRIVER', 'pgsql');
		Setting('DB_HOST', getenv('PGHOST'));
		Setting('DB_PORT', intval(getenv('PGPORT')));
		Setting('DB_NAME', getenv('DIFFTEST_DB_NAME'));
		Setting('DB_USER', getenv('PGUSER'));
		Setting('DB_PASSWORD', getenv('PGPASSWORD'));
	PHPCONFIG

	# The PostgreSQL side is populated by importing the SQLite database just used, rather
	# than by applying the fixture again. That is the supported way an existing
	# installation's data reaches PostgreSQL, so it is the state worth testing against —
	# and it keeps this phase's subject to rollback alone rather than also to whether
	# inserts behave identically on both engines, which the other three phases answer.
	#
	# An earlier version of this comment said applying the fixture straight to PostgreSQL
	# fails, and blamed products_ins for leaving cache__quantity_unit_conversions_resolved
	# empty. Both halves were wrong. The trigger was a faithful port; what was missing was
	# the seed data the PostgreSQL baseline never inserted, so quantity_units was empty and
	# the view the trigger copies from had nothing in it for any product. With that fixed
	# the fixture does apply directly. The import stays because it is the more
	# representative state, not because the alternative is broken.
	#
	# --force because build_pgsql above ran bin/victual-migrate, which seeds a fresh database
	# with the initial data of a new installation, and the import refuses a target that
	# holds rows unless told. Those particular rows are exactly what this import replaces —
	# it truncates before it copies — so overwriting them is the intent, not a risk.
	DIFFTEST_DB_NAME="$ROLLBACK_DB" VICTUAL_DATAPATH="$pgdatapath" \
		as_migrate php "$VICTUAL_ROOT/bin/victual-db-import" "$sqlite_db" --force > /dev/null \
		|| fail 'could not import the rollback fixture into PostgreSQL'

	say ""
	if ! VICTUAL_DATAPATH="$pgdatapath" DIFFTEST_DB_NAME="$ROLLBACK_DB" php "$SUITE_DIR/rollback-tests.php"; then
		failures=$((failures + 1))
	fi

	rm -rf "$pgdatapath"
	rm -f "$sqlite_db"
}

# --- Filter operator tests --------------------------------------------------------
#
# The one phase that compares application behaviour rather than SQL. It asks each dialect
# for the condition it would emit for the API's "~" and "!~" operators, runs both against
# their own engine, and compares the rows - so it fails if the two ever stop meaning the
# same thing again, which is what hazard 16 was.
#
# Both databases are migrated ones rather than bare scratch databases, deliberately:
# PostgreSQL's ILIKE folds case according to the database's collation, so the answer
# depends on how the database was created, and the database this suite creates the way
# bin/victual-migrate creates one is the honest thing to measure.

run_filter_tests() {
	build_pgsql "$FILTER_DB"

	# A copy, not the pristine database itself: this phase creates and drops a scratch
	# table, and the pristine database is the template every other phase starts from.
	local sqlite_db="$SUITE_SCRATCH/filter-source.db"
	cp "$PRISTINE" "$sqlite_db" || fail 'could not copy the pristine database for the filter tests'

	export FILTERDIFF_SQLITE_PATH="$sqlite_db"
	export FILTERDIFF_PGSQL_DSN="pgsql:host=$PGHOST;port=$PGPORT;dbname=$FILTER_DB"
	# The migrating role, for the table the script makes for itself.
	export FILTERDIFF_PGSQL_USER="$SUITE_MIGRATE_USER"
	export FILTERDIFF_PGSQL_PASSWORD="$SUITE_MIGRATE_PASSWORD"

	if ! php "$SUITE_DIR/filterdifftest.php"; then
		failures=$((failures + 1))
	fi

	rm -f "$sqlite_db"
}

# --- Schema gate tests ------------------------------------------------------------
#
# One engine at a time, like the rollback phase: the question is what the application
# believes about the database in front of it, which has no cross-engine comparison in it.
# The database is built by bin/victual-migrate and nothing else — the gate is about
# migration bookkeeping, so a fixture would only add rows it does not read.
#
# The script mutates the migrations table and puts it back; the databases here are
# throwaway either way, but SQLite's is a copy rather than the pristine database itself,
# because the pristine one is the template every other phase starts from.

run_schema_tests() {
	local datapath="$SUITE_SCRATCH/schema-sqlite"

	rm -rf "$datapath"
	write_sqlite_config "$datapath"

	VICTUAL_DATAPATH="$datapath" php "$VICTUAL_ROOT/bin/victual-migrate" --quiet \
		|| fail 'could not migrate the schema gate test database'

	say ""
	if ! VICTUAL_DATAPATH="$datapath" php "$SUITE_DIR/schemagatetest.php"; then
		failures=$((failures + 1))
	fi

	rm -rf "$datapath"

	build_pgsql "$SCHEMA_DB"

	local pgdatapath="$SUITE_SCRATCH/schema-pgsql"
	rm -rf "$pgdatapath"
	mkdir -p "$pgdatapath"

	cat > "$pgdatapath/config.php" <<-'PHPCONFIG'
		<?php
		Setting('DB_DRIVER', 'pgsql');
		Setting('DB_HOST', getenv('PGHOST'));
		Setting('DB_PORT', intval(getenv('PGPORT')));
		Setting('DB_NAME', getenv('DIFFTEST_DB_NAME'));
		Setting('DB_USER', getenv('PGUSER'));
		Setting('DB_PASSWORD', getenv('PGPASSWORD'));
	PHPCONFIG

	# As the migrating role: the script breaks the migrations table and then runs the migrator to
	# repair what it did. What it asks the request-time check, it asks as the application's login.
	say ""
	if ! VICTUAL_DATAPATH="$pgdatapath" DIFFTEST_DB_NAME="$SCHEMA_DB" SUITE_APP_USER="$PGUSER" SUITE_APP_PASSWORD="$PGPASSWORD" as_migrate php "$SUITE_DIR/schemagatetest.php"; then
		failures=$((failures + 1))
	fi

	rm -rf "$pgdatapath"
}

# --- Stored rich text -------------------------------------------------------------
#
# The five columns rendered as HTML are guarded by the API's purifier, which covers every
# row the API wrote and nothing that arrived another way - an in-place upgrade from a
# database that predates the purifier, or an import, which copies rows verbatim. Migration
# 0260 and DatabaseImporter both run StoredHtmlPurifier for that; this asserts they work,
# by planting payloads with a direct write the way the gap does.
#
# Both engines, because the routine quotes identifiers through the dialect and issues its
# UPDATEs through PDO - the two things that differ. The PostgreSQL half also gets --source,
# which adds the import case: PostgreSQL is the only target bin/victual-db-import has.

run_richtext_tests() {
	local datapath="$SUITE_SCRATCH/richtext-sqlite"

	rm -rf "$datapath"
	write_sqlite_config "$datapath"

	VICTUAL_DATAPATH="$datapath" php "$VICTUAL_ROOT/bin/victual-migrate" --quiet \
		|| fail 'could not migrate the rich text test database'

	# The base fixture, for the same reason the trigger and view phases apply it: the
	# script fails loudly when one of the five tables is empty, and a freshly migrated
	# database only has shopping_lists.
	php "$SUITE_DIR/apply-sql.php" "sqlite:$datapath/victual.db" "$SUITE_DIR/fixtures/00_base.sql" \
		|| fail 'could not apply the base fixture to the rich text test database'

	say ""
	if ! VICTUAL_DATAPATH="$datapath" php "$SUITE_DIR/richtext-tests.php"; then
		failures=$((failures + 1))
	fi

	local sourcedb="$datapath/victual.db"

	build_pgsql "$RICHTEXT_DB"

	local pgdatapath="$SUITE_SCRATCH/richtext-pgsql"
	rm -rf "$pgdatapath"
	mkdir -p "$pgdatapath"

	cat > "$pgdatapath/config.php" <<-'PHPCONFIG'
		<?php
		Setting('DB_DRIVER', 'pgsql');
		Setting('DB_HOST', getenv('PGHOST'));
		Setting('DB_PORT', intval(getenv('PGPORT')));
		Setting('DB_NAME', getenv('DIFFTEST_DB_NAME'));
		Setting('DB_USER', getenv('PGUSER'));
		Setting('DB_PASSWORD', getenv('PGPASSWORD'));
	PHPCONFIG

	say ""
	# As the migrating role, which is the one that imports.
	if ! VICTUAL_DATAPATH="$pgdatapath" DIFFTEST_DB_NAME="$RICHTEXT_DB" \
		as_migrate php "$SUITE_DIR/richtext-tests.php" --source "$sourcedb"; then
		failures=$((failures + 1))
	fi

	rm -rf "$pgdatapath" "$datapath"
}

# --- Trigger tests ----------------------------------------------------------------

run_trigger_tests() {
	local scripts=("$SUITE_DIR"/trigger-tests/*.sql)

	if [ ! -e "${scripts[0]}" ]; then
		say 'no trigger scripts found'
		return 0
	fi

	build_pgsql "$TRIGGER_DB"

	export TRIGTEST_SQLITE_PATH="$SUITE_SCRATCH/trigtest.db"
	export TRIGTEST_PRISTINE_PATH="$PRISTINE"
	export TRIGTEST_PGSQL_DSN="pgsql:host=$PGHOST;port=$PGPORT;dbname=$TRIGGER_DB"
	# The migrating role, because the starting rows reach PostgreSQL through the importer.
	export TRIGTEST_PGSQL_USER="$SUITE_MIGRATE_USER"
	export TRIGTEST_PGSQL_PASSWORD="$SUITE_MIGRATE_PASSWORD"

	if ! php "$SUITE_DIR/trigdifftest.php" "${scripts[@]}"; then
		failures=$((failures + 1))
	fi
}

# --- MQTT and outbox probes -------------------------------------------------------
#
# The one phase that is not a comparison between engines. Everything it runs guards a
# defect that fails silently, which is exactly the kind a suite has to hold rather than a
# reviewer:
#
#   client-id-check   a client id that lost its random suffix as the configured prefix
#                     grew, so two overlapping requests knock each other off the broker
#   price-guard       a price, cost or value field reaching a retained topic anything on
#                     the broker can read without authenticating to Victual
#   lock-check        two requests interleaving a read of the published state with a write
#                     of it, leaving the older snapshot retained until the next write
#   outbox-check      an event lost after its booking committed, or surviving a booking
#                     that rolled back
#   idempotency-check a redelivered event writing a second point instead of overwriting the
#                     first, or a drained backlog giving every queued transaction the same
#                     latest stock snapshot
#   write-ack-check   an event marked delivered on something that was not an acknowledgement
#                     from the write endpoint - a redirect to a login page, a proxy's own
#                     200 - which sets delivered_at with no attempt and no retry, ever
#   full-refresh-check a boot or CLI publish skipping the per-product topics because the
#                     ledger says they were sent, so entities stay missing from Home
#                     Assistant after the broker loses its retained messages
#   engine-diff       the assembled payload differing between SQLite and PostgreSQL, which
#                     is the one differential question this feature raises
#
# No real broker and no node: the lock needs only PostgreSQL, InfluxDB is stood in for by
# PHP's own built-in server (influx-standin.php), and the broker by a PHP stream socket that
# speaks the little of MQTT 3.1.1 MqttPublisher uses and records what was published
# (broker-standin.php). A probe that only runs where somebody installed extra software is a
# probe CI skips. What is *not* covered by either stand-in is stated plainly: no real Mosquitto
# or Home Assistant, and no real InfluxDB, so protocol-level acceptance by those two is still
# only verified by hand.

run_mqtt_tests() {
	local mqtt_scratch="$SUITE_SCRATCH/mqtt"
	rm -rf "$mqtt_scratch"
	mkdir -p "$mqtt_scratch"

	MQTT_STANDIN_LOG="$mqtt_scratch/standin.log"
	MQTT_STANDIN_CONTROL="$mqtt_scratch/standin-control.txt"
	MQTT_BROKER_LOG="$mqtt_scratch/broker.log"
	export MQTT_STANDIN_LOG MQTT_STANDIN_CONTROL MQTT_BROKER_LOG

	# Rejecting to start with: most of the probes exercise the failure path, and an address
	# that times out would spend the configured timeout doing it on every run. The control
	# file lets backlog-check.php flip a running server to accepting without restarting it,
	# which it has to do because restarting would lose the request log it counts.
	echo reject > "$MQTT_STANDIN_CONTROL"

	local standin_pid=""

	VICTUAL_STANDIN_LOG="$MQTT_STANDIN_LOG" VICTUAL_STANDIN_CONTROL="$MQTT_STANDIN_CONTROL" \
		php -S "127.0.0.1:$MQTT_STANDIN_PORT" "$VICTUAL_ROOT/.devtools/mqtt/influx-standin.php" \
		> "$mqtt_scratch/standin-server.log" 2>&1 &
	standin_pid=$!

	# The recording broker stand-in, which is how full-refresh-check.php can see which topics
	# a publish actually put on the wire. It has no control file and no failure modes: the
	# question it answers is what was sent, not what happens when sending fails.
	: > "$MQTT_BROKER_LOG"

	local broker_pid=""

	php "$VICTUAL_ROOT/.devtools/mqtt/broker-standin.php" "$MQTT_BROKER_PORT" "$MQTT_BROKER_LOG" \
		> "$mqtt_scratch/broker-server.log" 2>&1 &
	broker_pid=$!

	# Both killed however this function ends, including a probe exiting non-zero
	trap '[ -n "$standin_pid" ] && kill "$standin_pid" 2>/dev/null; [ -n "$broker_pid" ] && kill "$broker_pid" 2>/dev/null; true' RETURN

	# Both take a moment to bind, and a probe that raced one would report a connection
	# failure as an outbox or publication defect
	local waited=0
	while [ "$waited" -lt 50 ] && ! php -r 'exit(@fsockopen("127.0.0.1", (int)$argv[1], $e, $m, 0.2) ? 0 : 1);' "$MQTT_STANDIN_PORT"; do
		sleep 0.1
		waited=$((waited + 1))
	done

	waited=0
	while [ "$waited" -lt 50 ] && ! php -r 'exit(@fsockopen("127.0.0.1", (int)$argv[1], $e, $m, 0.2) ? 0 : 1);' "$MQTT_BROKER_PORT"; do
		sleep 0.1
		waited=$((waited + 1))
	done

	say ""
	say "MQTT and outbox probes"
	say ""

	# --- No database at all -------------------------------------------------------
	if ! php "$VICTUAL_ROOT/.devtools/mqtt/client-id-check.php"; then
		failures=$((failures + 1))
	fi

	if ! php "$VICTUAL_ROOT/.devtools/mqtt/price-guard.php"; then
		failures=$((failures + 1))
	fi

	# --- PostgreSQL: the publication lock -----------------------------------------
	build_pgsql "$MQTT_DB"

	local lock_data="$mqtt_scratch/lock"
	write_pgsql_config "$lock_data"

	say ""
	if ! VICTUAL_DATAPATH="$lock_data" DIFFTEST_DB_NAME="$MQTT_DB" \
		php "$VICTUAL_ROOT/.devtools/mqtt/lock-check.php"; then
		failures=$((failures + 1))
	fi

	# --- The outbox, on both engines ----------------------------------------------
	#
	# Run twice rather than once, because the outbox is the one part of this feature whose
	# behaviour could plausibly differ between engines: it turns on transaction semantics,
	# on what a rolled back INSERT leaves behind, and on how each driver reports a failure
	# mid-transaction. Asserting it only on SQLite - which ADR-0008 makes a development
	# engine - would leave the deployment engine untested for exactly the properties this
	# whole mechanism exists to provide.
	#
	# Each probe gets its own database on each engine. They book stock, rename tables out
	# from under bookings and queue hundreds of rows, so sharing one would make a failure in
	# the first indistinguishable from contamination of the second.
	run_mqtt_probe_on_both_engines outbox-check "$mqtt_scratch"
	# Ahead of backlog-check, which flips the stand-in to accepting and leaves it there:
	# both of these need the rejecting stand-in, since what they assert is what a row that
	# was *not* delivered looks like.
	run_mqtt_probe_on_both_engines payload-validation-check "$mqtt_scratch"
	run_mqtt_probe_on_both_engines changed-time-check "$mqtt_scratch"
	run_mqtt_probe_on_both_engines write-ack-check "$mqtt_scratch"
	run_mqtt_probe_on_both_engines full-refresh-check "$mqtt_scratch"
	run_mqtt_probe_on_both_engines idempotency-check "$mqtt_scratch"
	run_mqtt_probe_on_both_engines event-identity-check "$mqtt_scratch"
	run_mqtt_probe_on_both_engines backlog-check "$mqtt_scratch"

	# --- Both engines: the assembled payload --------------------------------------
	say ""
	if ! SUITE_SCRATCH="$mqtt_scratch" MQTTDIFF_PGSQL_DB="${MQTT_DB}_diff" \
		bash "$VICTUAL_ROOT/.devtools/mqtt/engine-diff.sh"; then
		failures=$((failures + 1))
	fi
}

# Runs one probe against a fresh SQLite database and a fresh PostgreSQL one.
#
# The SQLite side is a copy of the pristine database, which already has the fixture rows the
# probes book against. The PostgreSQL side is built from that same copy through
# bin/victual-db-import - the real migration command - so both engines start from identical
# data rather than from two independently seeded databases that might not be.
run_mqtt_probe_on_both_engines() {
	local probe="$1"
	local scratch="$2/$1"

	rm -rf "$scratch"
	mkdir -p "$scratch/sqlite"

	cp "$PRISTINE" "$scratch/sqlite/victual.db" || fail "could not copy the pristine database for $probe"
	write_sqlite_config "$scratch/sqlite"
	write_influx_config "$scratch/sqlite" append

	say ""
	if ! VICTUAL_DATAPATH="$scratch/sqlite" \
		VICTUAL_STANDIN_LOG="$MQTT_STANDIN_LOG" VICTUAL_STANDIN_CONTROL="$MQTT_STANDIN_CONTROL" \
		VICTUAL_BROKER_STANDIN_PORT="$MQTT_BROKER_PORT" VICTUAL_BROKER_STANDIN_LOG="$MQTT_BROKER_LOG" \
		php "$VICTUAL_ROOT/.devtools/mqtt/$probe.php"; then
		failures=$((failures + 1))
	fi

	local dbname="${MQTT_DB}_$(printf '%s' "$probe" | tr -c 'a-z0-9' '_')"

	migrated_database "$dbname"

	write_pgsql_config "$scratch/pgsql"

	VICTUAL_DATAPATH="$scratch/pgsql" DIFFTEST_DB_NAME="$dbname" \
		as_migrate php "$VICTUAL_ROOT/bin/victual-db-import" "$scratch/sqlite/victual.db" --force > /dev/null \
		|| fail "could not import into $dbname"

	# The InfluxDB settings on top of the connection ones, appended so the file keeps both
	write_influx_config "$scratch/pgsql" append

	say ""
	if ! VICTUAL_MQTT_DB_HOST="$PGHOST" VICTUAL_MQTT_DB_PORT="$PGPORT" VICTUAL_MQTT_DB_PASSWORD="$PGPASSWORD" \
		VICTUAL_DATAPATH="$scratch/pgsql" DIFFTEST_DB_NAME="$dbname" \
		VICTUAL_STANDIN_LOG="$MQTT_STANDIN_LOG" VICTUAL_STANDIN_CONTROL="$MQTT_STANDIN_CONTROL" \
		VICTUAL_BROKER_STANDIN_PORT="$MQTT_BROKER_PORT" VICTUAL_BROKER_STANDIN_LOG="$MQTT_BROKER_LOG" \
		php "$VICTUAL_ROOT/.devtools/mqtt/$probe.php"; then
		failures=$((failures + 1))
	fi
}

# The SQLite side needs a config.php of its own now. It used to need none: "sqlite" was
# config-dist.php's default, so a data directory with nothing in it produced a SQLite
# database. ADR-0008's retirement made "pgsql" the default and DB_DRIVER stopped accepting
# "sqlite" at all, so each SQLite data directory has to say so explicitly - and is only
# accepted because DIFFTEST_SQLITE_RUNTIME is exported at the top of this file.
write_sqlite_config() {
	mkdir -p "$1"

	cat > "$1/config.php" <<-'PHPCONFIG'
		<?php
		Setting('DB_DRIVER', 'sqlite');
	PHPCONFIG
}

# The PostgreSQL connection settings, read from the environment rather than interpolated for
# the reason build_pgsql() gives: a password with a quote in it would otherwise produce a
# config.php that is either broken or executing something it should not be.
write_pgsql_config() {
	mkdir -p "$1"

	cat > "$1/config.php" <<-'PHPCONFIG'
		<?php
		Setting('DB_DRIVER', 'pgsql');
		Setting('DB_HOST', getenv('PGHOST'));
		Setting('DB_PORT', intval(getenv('PGPORT')));
		Setting('DB_NAME', getenv('DIFFTEST_DB_NAME'));
		Setting('DB_USER', getenv('PGUSER'));
		Setting('DB_PASSWORD', getenv('PGPASSWORD'));
	PHPCONFIG
}

# The probes need InfluxDB switched on to do anything at all - RecordTransaction() writes
# nothing when it is off, which is deliberate (an outbox nobody drains is a leak). The
# endpoint is the stand-in, which rejects, so the failure path is what gets exercised.
write_influx_config() {
	mkdir -p "$1"

	# Appended when asked, so a PostgreSQL data directory keeps its connection settings and
	# gains these; the opening tag comes from the file it is appended to.
	if [ "${2:-}" = "append" ]; then
		cat >> "$1/config.php" <<-PHPCONFIG
			Setting('INFLUXDB_ENABLED', true);
			Setting('INFLUXDB_URL', 'http://127.0.0.1:$MQTT_STANDIN_PORT');
			Setting('INFLUXDB_TOKEN', 'suite');
			Setting('INFLUXDB_ORG', 'suite');
			Setting('INFLUXDB_BUCKET', 'suite');
			Setting('INFLUXDB_TIMEOUT_SECONDS', 2);
		PHPCONFIG

		return 0
	fi

	cat > "$1/config.php" <<-PHPCONFIG
		<?php
		Setting('INFLUXDB_ENABLED', true);
		Setting('INFLUXDB_URL', 'http://127.0.0.1:$MQTT_STANDIN_PORT');
		Setting('INFLUXDB_TOKEN', 'suite');
		Setting('INFLUXDB_ORG', 'suite');
		Setting('INFLUXDB_BUCKET', 'suite');
		Setting('INFLUXDB_TIMEOUT_SECONDS', 2);
	PHPCONFIG
}

# --- File import tests ------------------------------------------------------------
#
# PostgreSQL only, because the files table is: ConfigurationValidator refuses
# FILE_STORAGE = "database" on any other driver, so there is no SQLite side to compare
# with and nothing for the other phases to have caught. The phase needs a data directory
# of its own rather than a bare database, because the command under test reads
# <data path>/storage and the FILE_STORAGE setting lives in the same config.php — which
# is also why this is the one config.php in this file that sets more than the connection.

run_files_import_tests() {
	build_pgsql "$FILES_DB"

	local datapath="$SUITE_SCRATCH/files-import"
	rm -rf "$datapath"
	mkdir -p "$datapath"

	cat > "$datapath/config.php" <<-'PHPCONFIG'
		<?php
		Setting('DB_DRIVER', 'pgsql');
		Setting('DB_HOST', getenv('PGHOST'));
		Setting('DB_PORT', intval(getenv('PGPORT')));
		Setting('DB_NAME', getenv('DIFFTEST_DB_NAME'));
		Setting('DB_USER', getenv('PGUSER'));
		Setting('DB_PASSWORD', getenv('PGPASSWORD'));
		Setting('FILE_STORAGE', 'database');
	PHPCONFIG

	say ""

	# Both variables are exported into the child rather than set here, because the test
	# starts bin/victual-files-import as a further process and that one reads the same
	# config.php: an unexported value would reach the test and not the command it drives.
	if ! VICTUAL_DATAPATH="$datapath" DIFFTEST_DB_NAME="$FILES_DB" php "$SUITE_DIR/files-import-tests.php"; then
		failures=$((failures + 1))
	fi

	rm -rf "$datapath"
}

# --- SQLite import tests ----------------------------------------------------------
#
# The one phase whose source is a file in the repository. bin/victual-db-import reads a
# format nothing here produces any more, so the fixtures under fixtures/import/ are what
# stands in for the engine that used to be the check - one at each end of the supported
# span, plus the refusals outside it.
#
# The target is migrated by bin/victual-migrate first, which is what an operator's target
# is: a freshly created database with a fresh installation's seed rows in it. That is why
# the phase imports with --force.

run_import_tests() {
	build_pgsql "$IMPORT_DB"

	say ""
	if ! IMPORTTEST_DB_NAME="$IMPORT_DB" as_migrate php "$SUITE_DIR/import-tests.php"; then
		failures=$((failures + 1))
	fi
}

# --- Error path tests -------------------------------------------------------------
#
# Two runs of one script. The first configures a PostgreSQL host that refuses the
# connection immediately - localhost on a port nothing listens on, rather than an
# unroutable address, so the failure is a refusal and not a wait for a timeout; the driver
# raises the same 08006 either way and the handler cannot tell them apart. The second runs
# against a migrated database, where the answer has to be the rendered page.
#
# No fixture and no seed on either side: what the handler renders is a template, the
# sidebar userentities, and the localizations, all of which a migration alone provides.

run_error_path_tests() {
	local datapath="$SUITE_SCRATCH/errors-unreachable"

	rm -rf "$datapath"
	mkdir -p "$datapath"

	# Written with the port interpolated because this one value is the point of the file;
	# everything else is a literal, as in write_pgsql_config().
	cat > "$datapath/config.php" <<-PHPCONFIG
		<?php
		Setting('DB_DRIVER', 'pgsql');
		Setting('DB_HOST', '127.0.0.1');
		Setting('DB_PORT', $ERRORS_DEAD_PORT);
		Setting('DB_NAME', 'victual_nothing_here');
		Setting('DB_USER', 'victual');
		Setting('DB_PASSWORD', 'victual');
	PHPCONFIG

	say ""
	if ! VICTUAL_DATAPATH="$datapath" php "$SUITE_DIR/error-path-tests.php" unreachable; then
		failures=$((failures + 1))
	fi

	rm -rf "$datapath"

	build_pgsql "$ERRORS_DB"

	local pgdatapath="$SUITE_SCRATCH/errors-pgsql"
	rm -rf "$pgdatapath"
	write_pgsql_config "$pgdatapath"

	say ""
	if ! VICTUAL_DATAPATH="$pgdatapath" DIFFTEST_DB_NAME="$ERRORS_DB" \
		php "$SUITE_DIR/error-path-tests.php" reachable; then
		failures=$((failures + 1))
	fi

	rm -rf "$pgdatapath"
}

# --- Chore assignment tests -------------------------------------------------------
#
# One engine at a time, like the rollback and schema phases: the question is what the
# service does with an assignment group that resolves to nobody, and only one of the four
# strategies asks the database anything at all.
#
# No fixture on either side. The phase creates the users and chores it needs, because the
# rows it wants - a chore assigned to a user that has since been deleted, among others -
# are not rows any shared fixture should carry.

run_chores_assignment_tests() {
	local datapath="$SUITE_SCRATCH/chores-sqlite"

	rm -rf "$datapath"
	write_sqlite_config "$datapath"

	VICTUAL_DATAPATH="$datapath" php "$VICTUAL_ROOT/bin/victual-migrate" --quiet \
		|| fail 'could not migrate the chore assignment test database'

	say ""
	if ! VICTUAL_DATAPATH="$datapath" php "$SUITE_DIR/chores-assignment-tests.php"; then
		failures=$((failures + 1))
	fi

	rm -rf "$datapath"

	build_pgsql "$CHORES_DB"

	local pgdatapath="$SUITE_SCRATCH/chores-pgsql"
	rm -rf "$pgdatapath"
	write_pgsql_config "$pgdatapath"

	say ""
	if ! VICTUAL_DATAPATH="$pgdatapath" DIFFTEST_DB_NAME="$CHORES_DB" \
		php "$SUITE_DIR/chores-assignment-tests.php"; then
		failures=$((failures + 1))
	fi

	rm -rf "$pgdatapath"

	# Issue #506 (#487 remediation): ChoresService::UndoChoreExecution()'s regression
	# coverage for undoing the stock consumption an execution booked. Same shape as
	# run_stockcoverage_tests() - an empty phase database, and a
	# migrated one for each class (PgsqlSchemaTestCase) - kept in this phase (rather than a new one) because it is
	# ChoresService coverage, matching the "chores" testsuite name to this target.
	local phpunit_dbname="victual_chores_phpunit"
	fresh_database "$phpunit_dbname"

	local phpunit_datapath="$SUITE_SCRATCH/chores-phpunit-data"
	rm -rf "$phpunit_datapath"
	mkdir -p "$phpunit_datapath"
	mkdir -p "$phpunit_datapath/viewcache"
	cat > "$phpunit_datapath/config.php" <<-'PHPCONFIG'
		<?php
		Setting('DB_DRIVER', 'pgsql');
		Setting('DB_HOST', getenv('PGHOST'));
		Setting('DB_PORT', intval(getenv('PGPORT')));
		Setting('DB_NAME', getenv('PHPUNIT_DB_NAME'));
		Setting('DB_USER', getenv('PGUSER'));
		Setting('DB_PASSWORD', getenv('PGPASSWORD'));
	PHPCONFIG

	say ""
	if ! VICTUAL_DATAPATH="$phpunit_datapath" PHPUNIT_DB_NAME="$phpunit_dbname" \
		php "$VICTUAL_ROOT/packages/bin/phpunit" --configuration "$VICTUAL_ROOT/phpunit.xml" --testsuite chores; then
		failures=$((failures + 1))
	fi

	rm -rf "$phpunit_datapath"
}

# Before anything is built: a migration numbering mistake means the two engines are not
# running the same set of changes, which would make every comparison below meaningless
# rather than merely wrong. The same script also refuses a hole in the sequence above the
# baseline — a tree carrying 0259 while 0258 sits in an unmerged branch migrates a database
# that records 259 and never ran 258 — so this is where the merge order recorded in
# migrations/RESERVATIONS.md is enforced.
#
# SUITE_ALLOW_RESERVED_HOLES=1 passes the script's --allow-reserved-holes waiver, which
# downgrades exactly one failure - a missing number that RESERVATIONS.md says belongs to a
# branch that has not merged - to a printed warning. It exists because otherwise a branch
# holding the higher of two in-flight numbers cannot run its own suite at all, which trades
# one unverifiable claim for another. CI does not set it, and a branch that needs it is
# saying out loud that it is not yet mergeable.
if [ "$SUITE_CHILD" = 0 ]; then
	say "checking migration numbering"

	migration_check_args=()
	if [ "${SUITE_ALLOW_RESERVED_HOLES:-0}" = "1" ]; then
		migration_check_args+=(--allow-reserved-holes)
	fi

	php "$SUITE_DIR/check-migrations.php" "${migration_check_args[@]+"${migration_check_args[@]}"}" \
		|| fail 'migration numbering check failed'

	php "$SUITE_DIR/check-schema-files.php" || fail 'the check of db/pgsql/schema/ failed'

	say ""
	say "building the pristine SQLite database"
	build_pristine
fi

# --- stockpages -----------------------------------------------------------------------
#
# The stock and recipe Blade pages: what a page controller puts in front of a person,
# and what it refuses to. Called directly, the way MealPlanRedactionTest calls one, so the
# subject is the controller's own page data rather than Slim's routing.
#
# Same shape as run_wirecontract_tests(): an empty phase database, and a
# migrated one for each class (PgsqlSchemaTestCase).

run_stockpages_tests() {
	local dbname="victual_stockpages"
	fresh_database "$dbname"

	local datapath="$SUITE_SCRATCH/stockpages-data"
	rm -rf "$datapath"
	mkdir -p "$datapath"
	mkdir -p "$datapath/viewcache"
	cat > "$datapath/config.php" <<-'PHPCONFIG'
		<?php
		Setting('DB_DRIVER', 'pgsql');
		Setting('DB_HOST', getenv('PGHOST'));
		Setting('DB_PORT', intval(getenv('PGPORT')));
		Setting('DB_NAME', getenv('PHPUNIT_DB_NAME'));
		Setting('DB_USER', getenv('PGUSER'));
		Setting('DB_PASSWORD', getenv('PGPASSWORD'));
	PHPCONFIG

	say ""
	if ! VICTUAL_DATAPATH="$datapath" PHPUNIT_DB_NAME="$dbname" \
		php "$VICTUAL_ROOT/packages/bin/phpunit" --configuration "$VICTUAL_ROOT/phpunit.xml" --testsuite stockpages; then
		failures=$((failures + 1))
	fi

	rm -rf "$datapath"
}

# --- householdpages -----------------------------------------------------------------------
#
# The rest of the Blade page controllers - chores, tasks, batteries, equipment, calendar,
# the generic entity pages, and the system and user pages.
#
# Same shape as run_wirecontract_tests(): an empty phase database, and a
# migrated one for each class (PgsqlSchemaTestCase).

run_householdpages_tests() {
	local dbname="victual_householdpages"
	fresh_database "$dbname"

	local datapath="$SUITE_SCRATCH/householdpages-data"
	rm -rf "$datapath"
	mkdir -p "$datapath"
	mkdir -p "$datapath/viewcache"
	cat > "$datapath/config.php" <<-'PHPCONFIG'
		<?php
		Setting('DB_DRIVER', 'pgsql');
		Setting('DB_HOST', getenv('PGHOST'));
		Setting('DB_PORT', intval(getenv('PGPORT')));
		Setting('DB_NAME', getenv('PHPUNIT_DB_NAME'));
		Setting('DB_USER', getenv('PGUSER'));
		Setting('DB_PASSWORD', getenv('PGPASSWORD'));
	PHPCONFIG

	say ""
	if ! VICTUAL_DATAPATH="$datapath" PHPUNIT_DB_NAME="$dbname" \
		php "$VICTUAL_ROOT/packages/bin/phpunit" --configuration "$VICTUAL_ROOT/phpunit.xml" --testsuite householdpages; then
		failures=$((failures + 1))
	fi

	rm -rf "$datapath"
}

# --- labelapi -----------------------------------------------------------------------
#
# The label subsystem's HTTP surface. The label phases under .devtools/labels/ drive the
# services directly; these five controllers are what a client actually reaches, and with them
# the permission checks and the request validation that live above the services.
#
# Same shape as run_wirecontract_tests(): an empty phase database, and a
# migrated one for each class (PgsqlSchemaTestCase).

run_labelapi_tests() {
	local dbname="victual_labelapi"
	fresh_database "$dbname"

	local datapath="$SUITE_SCRATCH/labelapi-data"
	rm -rf "$datapath"
	mkdir -p "$datapath"
	mkdir -p "$datapath/viewcache"
	cat > "$datapath/config.php" <<-'PHPCONFIG'
		<?php
		Setting('DB_DRIVER', 'pgsql');
		Setting('DB_HOST', getenv('PGHOST'));
		Setting('DB_PORT', intval(getenv('PGPORT')));
		Setting('DB_NAME', getenv('PHPUNIT_DB_NAME'));
		Setting('DB_USER', getenv('PGUSER'));
		Setting('DB_PASSWORD', getenv('PGPASSWORD'));
	PHPCONFIG

	say ""
	if ! VICTUAL_DATAPATH="$datapath" PHPUNIT_DB_NAME="$dbname" \
		php "$VICTUAL_ROOT/packages/bin/phpunit" --configuration "$VICTUAL_ROOT/phpunit.xml" --testsuite labelapi; then
		failures=$((failures + 1))
	fi

	rm -rf "$datapath"
}

# --- labelservices -----------------------------------------------------------------------
#
# Label services the artifact and identity phases do not reach: assets, render requests,
# printer status, worker authorization, template documents and print evidence.
#
# Same shape as run_wirecontract_tests(): an empty phase database, and a
# migrated one for each class (PgsqlSchemaTestCase).

run_labelservices_tests() {
	local dbname="victual_labelservices"
	fresh_database "$dbname"

	local datapath="$SUITE_SCRATCH/labelservices-data"
	rm -rf "$datapath"
	mkdir -p "$datapath"
	mkdir -p "$datapath/viewcache"
	cat > "$datapath/config.php" <<-'PHPCONFIG'
		<?php
		Setting('DB_DRIVER', 'pgsql');
		Setting('DB_HOST', getenv('PGHOST'));
		Setting('DB_PORT', intval(getenv('PGPORT')));
		Setting('DB_NAME', getenv('PHPUNIT_DB_NAME'));
		Setting('DB_USER', getenv('PGUSER'));
		Setting('DB_PASSWORD', getenv('PGPASSWORD'));
	PHPCONFIG

	say ""
	if ! VICTUAL_DATAPATH="$datapath" PHPUNIT_DB_NAME="$dbname" \
		php "$VICTUAL_ROOT/packages/bin/phpunit" --configuration "$VICTUAL_ROOT/phpunit.xml" --testsuite labelservices; then
		failures=$((failures + 1))
	fi

	rm -rf "$datapath"
}

# --- authstack -----------------------------------------------------------------------
#
# Authentication and the middleware above it: the schema-version refusal, the reverse-proxy
# authenticator, the session cookie, the API key authenticator, password login and CORS.
#
# Same shape as run_wirecontract_tests(): an empty phase database, and a
# migrated one for each class (PgsqlSchemaTestCase).

run_authstack_tests() {
	local dbname="victual_authstack"
	fresh_database "$dbname"

	local datapath="$SUITE_SCRATCH/authstack-data"
	rm -rf "$datapath"
	mkdir -p "$datapath"
	mkdir -p "$datapath/viewcache"
	cat > "$datapath/config.php" <<-'PHPCONFIG'
		<?php
		Setting('DB_DRIVER', 'pgsql');
		Setting('DB_HOST', getenv('PGHOST'));
		Setting('DB_PORT', intval(getenv('PGPORT')));
		Setting('DB_NAME', getenv('PHPUNIT_DB_NAME'));
		Setting('DB_USER', getenv('PGUSER'));
		Setting('DB_PASSWORD', getenv('PGPASSWORD'));
	PHPCONFIG

	say ""
	if ! VICTUAL_DATAPATH="$datapath" PHPUNIT_DB_NAME="$dbname" \
		php "$VICTUAL_ROOT/packages/bin/phpunit" --configuration "$VICTUAL_ROOT/phpunit.xml" --testsuite authstack; then
		failures=$((failures + 1))
	fi

	rm -rf "$datapath"
}

# --- tracing -------------------------------------------------------------------------
#
# Request tracing (ADR-0062, issue #1158): who can turn it on, what a booking writes, and that no
# credential reaches the server's log. The last needs that log, which no client can read, so
# SUITE_SERVER_LOG names a command that prints it, such as "docker logs <container> 2>&1". Without one
# those cases skip with a reason, unless VICTUAL_REQUIRE_SERVER_LOG is set, as CI sets it.
#
# This is the only phase that grants the application server settings, and it takes them back.

run_tracing_tests() {
	local dbname="victual_tracing"
	fresh_database "$dbname"

	local datapath="$SUITE_SCRATCH/tracing-data"
	rm -rf "$datapath"
	mkdir -p "$datapath"
	mkdir -p "$datapath/viewcache"
	cat > "$datapath/config.php" <<-'PHPCONFIG'
		<?php
		Setting('DB_DRIVER', 'pgsql');
		Setting('DB_HOST', getenv('PGHOST'));
		Setting('DB_PORT', intval(getenv('PGPORT')));
		Setting('DB_NAME', getenv('PHPUNIT_DB_NAME'));
		Setting('DB_USER', getenv('PGUSER'));
		Setting('DB_PASSWORD', getenv('PGPASSWORD'));
	PHPCONFIG

	say ""
	if ! VICTUAL_DATAPATH="$datapath" PHPUNIT_DB_NAME="$dbname" \
		php "$VICTUAL_ROOT/packages/bin/phpunit" --configuration "$VICTUAL_ROOT/phpunit.xml" --testsuite tracing; then
		failures=$((failures + 1))
	fi

	rm -rf "$datapath"
}

# --- helperunits -----------------------------------------------------------------------
#
# The helpers and small services nothing else enters: the date and string helpers in
# extensions.php, the prerequisite checker, Grocycode parsing, the configuration validator,
# the logger, the cache paths, the URL manager, calendar rendering and localization.
#
# Same shape as run_wirecontract_tests(): an empty phase database, and a
# migrated one for each class (PgsqlSchemaTestCase).

run_helperunits_tests() {
	local dbname="victual_helperunits"
	fresh_database "$dbname"

	local datapath="$SUITE_SCRATCH/helperunits-data"
	rm -rf "$datapath"
	mkdir -p "$datapath"
	mkdir -p "$datapath/viewcache"
	cat > "$datapath/config.php" <<-'PHPCONFIG'
		<?php
		Setting('DB_DRIVER', 'pgsql');
		Setting('DB_HOST', getenv('PGHOST'));
		Setting('DB_PORT', intval(getenv('PGPORT')));
		Setting('DB_NAME', getenv('PHPUNIT_DB_NAME'));
		Setting('DB_USER', getenv('PGUSER'));
		Setting('DB_PASSWORD', getenv('PGPASSWORD'));
	PHPCONFIG

	say ""
	if ! VICTUAL_DATAPATH="$datapath" PHPUNIT_DB_NAME="$dbname" \
		php "$VICTUAL_ROOT/packages/bin/phpunit" --configuration "$VICTUAL_ROOT/phpunit.xml" --testsuite helperunits; then
		failures=$((failures + 1))
	fi

	rm -rf "$datapath"
}

# --- barcodelookup -----------------------------------------------------------------------
#
# The barcode lookup plugin base and the two plugins that extend it. No outbound request is
# made: the base class's fetch seam is the boundary, and the plugins are asked what they do
# with a payload rather than whether they can reach a third party.
#
# Same shape as run_wirecontract_tests(): an empty phase database, and a
# migrated one for each class (PgsqlSchemaTestCase).

run_barcodelookup_tests() {
	local dbname="victual_barcodelookup"
	fresh_database "$dbname"

	local datapath="$SUITE_SCRATCH/barcodelookup-data"
	rm -rf "$datapath"
	mkdir -p "$datapath"
	mkdir -p "$datapath/viewcache"
	cat > "$datapath/config.php" <<-'PHPCONFIG'
		<?php
		Setting('DB_DRIVER', 'pgsql');
		Setting('DB_HOST', getenv('PGHOST'));
		Setting('DB_PORT', intval(getenv('PGPORT')));
		Setting('DB_NAME', getenv('PHPUNIT_DB_NAME'));
		Setting('DB_USER', getenv('PGUSER'));
		Setting('DB_PASSWORD', getenv('PGPASSWORD'));
	PHPCONFIG

	say ""
	if ! VICTUAL_DATAPATH="$datapath" PHPUNIT_DB_NAME="$dbname" \
		php "$VICTUAL_ROOT/packages/bin/phpunit" --configuration "$VICTUAL_ROOT/phpunit.xml" --testsuite barcodelookup; then
		failures=$((failures + 1))
	fi

	rm -rf "$datapath"
}

# --- storagefiles -----------------------------------------------------------------------
#
# Files and the three storage backends. A round trip through each backend, the authorization
# the file API applies above them, and the refusals - missing data, a name that escapes its
# directory, a size over the clamp.
#
# Same shape as run_wirecontract_tests(): an empty phase database, and a
# migrated one for each class (PgsqlSchemaTestCase).

run_storagefiles_tests() {
	local dbname="victual_storagefiles"
	fresh_database "$dbname"

	local datapath="$SUITE_SCRATCH/storagefiles-data"
	rm -rf "$datapath"
	mkdir -p "$datapath"
	mkdir -p "$datapath/viewcache"
	cat > "$datapath/config.php" <<-'PHPCONFIG'
		<?php
		Setting('DB_DRIVER', 'pgsql');
		Setting('DB_HOST', getenv('PGHOST'));
		Setting('DB_PORT', intval(getenv('PGPORT')));
		Setting('DB_NAME', getenv('PHPUNIT_DB_NAME'));
		Setting('DB_USER', getenv('PGUSER'));
		Setting('DB_PASSWORD', getenv('PGPASSWORD'));
	PHPCONFIG

	say ""
	if ! VICTUAL_DATAPATH="$datapath" PHPUNIT_DB_NAME="$dbname" \
		php "$VICTUAL_ROOT/packages/bin/phpunit" --configuration "$VICTUAL_ROOT/phpunit.xml" --testsuite storagefiles; then
		failures=$((failures + 1))
	fi

	rm -rf "$datapath"
}

# --- stockcoverage -----------------------------------------------------------------------
#
# The stock write and read paths the differential suite's rollback and contract phases do not
# reach: the booking variants, the corrections, the reports, and the refusals each one owes.
#
# Same shape as run_wirecontract_tests(): an empty phase database, and a
# migrated one for each class (PgsqlSchemaTestCase).

run_stockcoverage_tests() {
	local dbname="victual_stockcoverage"
	fresh_database "$dbname"

	local datapath="$SUITE_SCRATCH/stockcoverage-data"
	rm -rf "$datapath"
	mkdir -p "$datapath"
	mkdir -p "$datapath/viewcache"
	cat > "$datapath/config.php" <<-'PHPCONFIG'
		<?php
		Setting('DB_DRIVER', 'pgsql');
		Setting('DB_HOST', getenv('PGHOST'));
		Setting('DB_PORT', intval(getenv('PGPORT')));
		Setting('DB_NAME', getenv('PHPUNIT_DB_NAME'));
		Setting('DB_USER', getenv('PGUSER'));
		Setting('DB_PASSWORD', getenv('PGPASSWORD'));
	PHPCONFIG

	say ""
	if ! VICTUAL_DATAPATH="$datapath" PHPUNIT_DB_NAME="$dbname" \
		php "$VICTUAL_ROOT/packages/bin/phpunit" --configuration "$VICTUAL_ROOT/phpunit.xml" --testsuite stockcoverage; then
		failures=$((failures + 1))
	fi

	rm -rf "$datapath"
}

run_stocklocations_tests() {
	local dbname="victual_stocklocations"
	fresh_database "$dbname"

	local datapath="$SUITE_SCRATCH/stocklocations-data"
	rm -rf "$datapath"
	mkdir -p "$datapath"
	mkdir -p "$datapath/viewcache"
	cat > "$datapath/config.php" <<-'PHPCONFIG'
		<?php
		Setting('DB_DRIVER', 'pgsql');
		Setting('DB_HOST', getenv('PGHOST'));
		Setting('DB_PORT', intval(getenv('PGPORT')));
		Setting('DB_NAME', getenv('PHPUNIT_DB_NAME'));
		Setting('DB_USER', getenv('PGUSER'));
		Setting('DB_PASSWORD', getenv('PGPASSWORD'));
	PHPCONFIG

	say ""
	if ! VICTUAL_DATAPATH="$datapath" PHPUNIT_DB_NAME="$dbname" \
		php "$VICTUAL_ROOT/packages/bin/phpunit" --configuration "$VICTUAL_ROOT/phpunit.xml" --testsuite stocklocations; then
		failures=$((failures + 1))
	fi

	rm -rf "$datapath"
}

# --- stockmaintenance ----------------------------------------------------------------------
#
# ADR-0033: stock-row compaction moved out of the AddProduct()/EditStockEntry()/
# WeighLocation() booking paths into an explicit maintenance command
# (bin/victual-compact-stock), restricted to rows with no real due date and no live label,
# and WeighLocation() corrects a location's stock TOTAL rather than requiring one merged row.
# Same shape as run_stockcoverage_tests(): an empty phase database, and a
# migrated one for each class (PgsqlSchemaTestCase).

run_stockmaintenance_tests() {
	local dbname="victual_stockmaintenance"
	fresh_database "$dbname"

	local datapath="$SUITE_SCRATCH/stockmaintenance-data"
	rm -rf "$datapath"
	mkdir -p "$datapath"
	mkdir -p "$datapath/viewcache"
	cat > "$datapath/config.php" <<-'PHPCONFIG'
		<?php
		Setting('DB_DRIVER', 'pgsql');
		Setting('DB_HOST', getenv('PGHOST'));
		Setting('DB_PORT', intval(getenv('PGPORT')));
		Setting('DB_NAME', getenv('PHPUNIT_DB_NAME'));
		Setting('DB_USER', getenv('PGUSER'));
		Setting('DB_PASSWORD', getenv('PGPASSWORD'));
	PHPCONFIG

	say ""
	if ! VICTUAL_DATAPATH="$datapath" PHPUNIT_DB_NAME="$dbname" \
		php "$VICTUAL_ROOT/packages/bin/phpunit" --configuration "$VICTUAL_ROOT/phpunit.xml" --testsuite stockmaintenance; then
		failures=$((failures + 1))
	fi

	rm -rf "$datapath"
}

# --- consumption ----------------------------------------------------------------------
#
# ADR-0040 and ADR-0041 (plan 22, issue #698): private consumption recipes, their shares and
# the consumption events. Migration 0305's constraints, the generic-API exclusion and the
# importer lists, then the service, its rights and the routes as they land. Same shape as
# run_stockmaintenance_tests(): an empty phase database, and a migrated one for each
# class (PgsqlSchemaTestCase).

run_consumption_tests() {
	local dbname="victual_consumption"
	fresh_database "$dbname"

	local datapath="$SUITE_SCRATCH/consumption-data"
	rm -rf "$datapath"
	mkdir -p "$datapath"
	mkdir -p "$datapath/viewcache"
	cat > "$datapath/config.php" <<-'PHPCONFIG'
		<?php
		Setting('DB_DRIVER', 'pgsql');
		Setting('DB_HOST', getenv('PGHOST'));
		Setting('DB_PORT', intval(getenv('PGPORT')));
		Setting('DB_NAME', getenv('PHPUNIT_DB_NAME'));
		Setting('DB_USER', getenv('PGUSER'));
		Setting('DB_PASSWORD', getenv('PGPASSWORD'));
	PHPCONFIG

	say ""
	if ! VICTUAL_DATAPATH="$datapath" PHPUNIT_DB_NAME="$dbname" \
		php "$VICTUAL_ROOT/packages/bin/phpunit" --configuration "$VICTUAL_ROOT/phpunit.xml" --testsuite consumption; then
		failures=$((failures + 1))
	fi

	rm -rf "$datapath"
}

# --- stockconcurrency --------------------------------------------------------------------
#
# Issue #458: every stock booking path locks the product it books, closing the
# read-then-write window between deciding a booking is allowed and writing it. Nothing
# else in the suite drives two live database connections against the same booking at
# once - the differential and stockcoverage phases each ask one connection a question at
# a time - so this is a harness of its own: a second raw PDO takes the same advisory lock
# a booking would, a subprocess drives the booking under test through the real HTTP stack
# so it blocks on that lock, the phase polls pg_stat_activity until it is actually
# waiting, and only then does the second connection commit its competing write.
#
# Same shape as run_stockcoverage_tests(): an empty phase database, and a
# migrated one for each class (PgsqlSchemaTestCase).

run_stockconcurrency_tests() {
	local dbname="victual_stockconcurrency"
	fresh_database "$dbname"

	local datapath="$SUITE_SCRATCH/stockconcurrency-data"
	rm -rf "$datapath"
	mkdir -p "$datapath"
	mkdir -p "$datapath/viewcache"
	cat > "$datapath/config.php" <<-'PHPCONFIG'
		<?php
		Setting('DB_DRIVER', 'pgsql');
		Setting('DB_HOST', getenv('PGHOST'));
		Setting('DB_PORT', intval(getenv('PGPORT')));
		Setting('DB_NAME', getenv('PHPUNIT_DB_NAME'));
		Setting('DB_USER', getenv('PGUSER'));
		Setting('DB_PASSWORD', getenv('PGPASSWORD'));
	PHPCONFIG

	say ""
	if ! VICTUAL_DATAPATH="$datapath" PHPUNIT_DB_NAME="$dbname" \
		php "$VICTUAL_ROOT/packages/bin/phpunit" --configuration "$VICTUAL_ROOT/phpunit.xml" --testsuite stockconcurrency; then
		failures=$((failures + 1))
	fi

	rm -rf "$datapath"
}

# --- demodata ---------------------------------------------------------------------
#
# The demo database, built by the code that builds it. DemoDataGeneratorService is 360
# executable lines and the suite reached none of them: it is the one thing in this tree
# that constructs a whole coherent household from nothing, and what it produces is what a
# person sees the first time they open a demo or dev instance. It went unmeasured because
# it used to be SQLite-only and the demo ran on SQLite alone - ADR-0008's retirement made
# it portable (defect 13 in docs/architecture-review.md) and left the generator with no
# test on either engine.
#
# No network: the twelve demo resources are fetched only when the destination file does
# not already exist, so the phase puts sentinel files there first. That is also the
# assertion - a run that reached out anyway would overwrite them.

run_demodata_tests() {
	local dbname="victual_demodata"
	fresh_database "$dbname"

	local datapath="$SUITE_SCRATCH/demodata-data"
	rm -rf "$datapath"
	mkdir -p "$datapath"
	mkdir -p "$datapath/viewcache"
	cat > "$datapath/config.php" <<-'PHPCONFIG'
		<?php
		Setting('DB_DRIVER', 'pgsql');
		Setting('DB_HOST', getenv('PGHOST'));
		Setting('DB_PORT', intval(getenv('PGPORT')));
		Setting('DB_NAME', getenv('PHPUNIT_DB_NAME'));
		Setting('DB_USER', getenv('PGUSER'));
		Setting('DB_PASSWORD', getenv('PGPASSWORD'));
	PHPCONFIG

	say ""
	if ! VICTUAL_DATAPATH="$datapath" PHPUNIT_DB_NAME="$dbname" \
		php "$VICTUAL_ROOT/packages/bin/phpunit" --configuration "$VICTUAL_ROOT/phpunit.xml" --testsuite demodata; then
		failures=$((failures + 1))
	fi

	rm -rf "$datapath"
}

# --- dialectpolicy ----------------------------------------------------------------
#
# Two refusals nothing else asks for. EntityReadPolicy's table is fail-closed - an entity
# absent from it throws rather than reading - and ADR-0008's retirement is only real if a
# configuration naming SQLite is refused with the command that moves the database across.
# Both were a line or two below the floor, and in both cases the uncovered lines were the
# refusal. The driver cases run in their own processes: Create() reads a constant.

run_dialectpolicy_tests() {
	local dbname="victual_dialectpolicy"
	fresh_database "$dbname"

	local datapath="$SUITE_SCRATCH/dialectpolicy-data"
	rm -rf "$datapath"
	mkdir -p "$datapath"
	mkdir -p "$datapath/viewcache"
	cat > "$datapath/config.php" <<-'PHPCONFIG'
		<?php
		Setting('DB_DRIVER', 'pgsql');
		Setting('DB_HOST', getenv('PGHOST'));
		Setting('DB_PORT', intval(getenv('PGPORT')));
		Setting('DB_NAME', getenv('PHPUNIT_DB_NAME'));
		Setting('DB_USER', getenv('PGUSER'));
		Setting('DB_PASSWORD', getenv('PGPASSWORD'));
	PHPCONFIG

	say ""
	if ! VICTUAL_DATAPATH="$datapath" PHPUNIT_DB_NAME="$dbname" \
		php "$VICTUAL_ROOT/packages/bin/phpunit" --configuration "$VICTUAL_ROOT/phpunit.xml" --testsuite dialectpolicy; then
		failures=$((failures + 1))
	fi

	rm -rf "$datapath"
}

# --- usercontext -------------------------------------------------------------------
#
# Which user's settings SQL resolves (issue #1183). victual_user_setting() reads the acting
# user from victual.user_id, and ADR-0059 decision 8 requires that context to be
# transaction-local on application connections. The phase asks it two ways: on one direct
# connection reused by sequential callers, and through a transaction-mode PgBouncer whose
# single server connection every client shares. The PgBouncer half needs the pgbouncer
# binary; without it those cases skip with a reason, unless VICTUAL_REQUIRE_PGBOUNCER is
# set, as CI sets it, which turns the absence into a failure.
#
# The transaction principal's two pgTAP files run through the same pooler here (ADR-0063 decisions 8
# and 12), against a database of their own.

run_usercontext_tests() {
	local dbname="victual_usercontext"
	fresh_database "$dbname"
	principal_database "victual_principal_pooled"

	local datapath="$SUITE_SCRATCH/usercontext-data"
	rm -rf "$datapath"
	mkdir -p "$datapath"
	mkdir -p "$datapath/viewcache"
	cat > "$datapath/config.php" <<-'PHPCONFIG'
		<?php
		Setting('DB_DRIVER', 'pgsql');
		Setting('DB_HOST', getenv('PGHOST'));
		Setting('DB_PORT', intval(getenv('PGPORT')));
		Setting('DB_NAME', getenv('PHPUNIT_DB_NAME'));
		Setting('DB_USER', getenv('PGUSER'));
		Setting('DB_PASSWORD', getenv('PGPASSWORD'));
	PHPCONFIG

	say ""
	if ! VICTUAL_DATAPATH="$datapath" PHPUNIT_DB_NAME="$dbname" SUITE_PRINCIPAL_DB="victual_principal_pooled" SUITE_PRINCIPAL_FILES="$(principal_files)" \
		php "$VICTUAL_ROOT/packages/bin/phpunit" --configuration "$VICTUAL_ROOT/phpunit.xml" --testsuite usercontext; then
		failures=$((failures + 1))
	fi

	rm -rf "$datapath"
}

# --- httpboot ---------------------------------------------------------------------
#
# The one phase that serves real HTTP. app.php ends in $app->run(), so nothing can include
# it, and the suite's request helper reproduces its middleware stack instead
# (tests/Pgsql/request-subprocess-helper.php:66-112) - which means the file that decides
# what this application actually is had never been executed under test, and a drift between
# it and the helper imitating it would have been invisible. This phase runs the file itself,
# behind `php -S public/index.php`.
#
# Not the frontend probes' situation: that job runs its server on a separate runner, which
# is why .devtools/coverage/README.md excludes it. A server started and stopped inside this
# job is an ordinary PHP process and loads prepend.php through the same auto_prepend_file
# wiring, so no cross-job merge is involved. The test class starts and stops the server
# itself and reaches this class's migrated schema through PGOPTIONS, which libpq applies to
# every connection the application opens - rather than a router script that would have had
# to re-do app.php's wiring, which is the duplication the phase exists to remove.

run_httpboot_tests() {
	local dbname="victual_httpboot"
	fresh_database "$dbname"

	local datapath="$SUITE_SCRATCH/httpboot-data"
	rm -rf "$datapath"
	mkdir -p "$datapath"
	mkdir -p "$datapath/viewcache"
	cat > "$datapath/config.php" <<-'PHPCONFIG'
		<?php
		Setting('DB_DRIVER', 'pgsql');
		Setting('DB_HOST', getenv('PGHOST'));
		Setting('DB_PORT', intval(getenv('PGPORT')));
		Setting('DB_NAME', getenv('PHPUNIT_DB_NAME'));
		Setting('DB_USER', getenv('PGUSER'));
		Setting('DB_PASSWORD', getenv('PGPASSWORD'));
	PHPCONFIG

	say ""
	if ! VICTUAL_DATAPATH="$datapath" PHPUNIT_DB_NAME="$dbname" \
		php "$VICTUAL_ROOT/packages/bin/phpunit" --configuration "$VICTUAL_ROOT/phpunit.xml" --testsuite httpboot; then
		failures=$((failures + 1))
	fi

	rm -rf "$datapath"
}

# --- mqttcoverage -----------------------------------------------------------------
#
# The failure half of plan 18's publication, which .devtools/mqtt/'s probes do not reach:
# publication switched off, a broker that refuses the connection, one that hangs up after
# CONNACK, a snapshot that cannot be assembled, and what --retract actually clears. The
# load-bearing assertion in most of them is the one about the ledger - a publish the broker
# never received must not be recorded as delivered, because the ledger is what decides
# whether the next run bothers to send it again.
#
# Against a stand-in broker the test starts itself on a port the OS assigns, so the phase
# needs no broker, no network and no configuration of its own.

run_mqttcoverage_tests() {
	local dbname="victual_mqttcoverage"
	fresh_database "$dbname"

	local datapath="$SUITE_SCRATCH/mqttcoverage-data"
	rm -rf "$datapath"
	mkdir -p "$datapath"
	mkdir -p "$datapath/viewcache"
	cat > "$datapath/config.php" <<-'PHPCONFIG'
		<?php
		Setting('DB_DRIVER', 'pgsql');
		Setting('DB_HOST', getenv('PGHOST'));
		Setting('DB_PORT', intval(getenv('PGPORT')));
		Setting('DB_NAME', getenv('PHPUNIT_DB_NAME'));
		Setting('DB_USER', getenv('PGUSER'));
		Setting('DB_PASSWORD', getenv('PGPASSWORD'));
	PHPCONFIG

	say ""
	if ! VICTUAL_DATAPATH="$datapath" PHPUNIT_DB_NAME="$dbname" \
		php "$VICTUAL_ROOT/packages/bin/phpunit" --configuration "$VICTUAL_ROOT/phpunit.xml" --testsuite mqttcoverage; then
		failures=$((failures + 1))
	fi

	rm -rf "$datapath"
}

# --- genericquery ----------------------------------------------------------------------
#
# The generic list query layer - query[], limit, offset and order on
# GET /api/objects/{entity}. It is most of what BaseApiController still had uncovered, and
# what it refuses is the interesting half: a field that does not exist and a field the
# caller may not see are both 400, deliberately indistinguishable, and the substring and
# regex operators are refused on a non-text field on both engines rather than left to
# disagree (hazard 16).
#
# Same shape as run_wirecontract_tests(): an empty phase database, and a
# migrated one for each class (PgsqlSchemaTestCase).

run_genericquery_tests() {
	local dbname="victual_genericquery"
	fresh_database "$dbname"

	local datapath="$SUITE_SCRATCH/genericquery-data"
	rm -rf "$datapath"
	mkdir -p "$datapath"
	mkdir -p "$datapath/viewcache"
	cat > "$datapath/config.php" <<-'PHPCONFIG'
		<?php
		Setting('DB_DRIVER', 'pgsql');
		Setting('DB_HOST', getenv('PGHOST'));
		Setting('DB_PORT', intval(getenv('PGPORT')));
		Setting('DB_NAME', getenv('PHPUNIT_DB_NAME'));
		Setting('DB_USER', getenv('PGUSER'));
		Setting('DB_PASSWORD', getenv('PGPASSWORD'));
	PHPCONFIG

	say ""
	if ! VICTUAL_DATAPATH="$datapath" PHPUNIT_DB_NAME="$dbname" \
		php "$VICTUAL_ROOT/packages/bin/phpunit" --configuration "$VICTUAL_ROOT/phpunit.xml" --testsuite genericquery; then
		failures=$((failures + 1))
	fi

	rm -rf "$datapath"
}

# --- recipeoperations ----------------------------------------------------------------------
#
# The two recipe operations nothing entered: adding a recipe's
# unfulfilled ingredients to the shopping list, and consuming a recipe in one transaction.
# Both go through StockService, so what they owe is an exact ledger.
#
# Same shape as run_wirecontract_tests(): an empty phase database, and a
# migrated one for each class (PgsqlSchemaTestCase).

run_recipeoperations_tests() {
	local dbname="victual_recipeoperations"
	fresh_database "$dbname"

	local datapath="$SUITE_SCRATCH/recipeoperations-data"
	rm -rf "$datapath"
	mkdir -p "$datapath"
	mkdir -p "$datapath/viewcache"
	cat > "$datapath/config.php" <<-'PHPCONFIG'
		<?php
		Setting('DB_DRIVER', 'pgsql');
		Setting('DB_HOST', getenv('PGHOST'));
		Setting('DB_PORT', intval(getenv('PGPORT')));
		Setting('DB_NAME', getenv('PHPUNIT_DB_NAME'));
		Setting('DB_USER', getenv('PGUSER'));
		Setting('DB_PASSWORD', getenv('PGPASSWORD'));
	PHPCONFIG

	say ""
	if ! VICTUAL_DATAPATH="$datapath" PHPUNIT_DB_NAME="$dbname" \
		php "$VICTUAL_ROOT/packages/bin/phpunit" --configuration "$VICTUAL_ROOT/phpunit.xml" --testsuite recipeoperations; then
		failures=$((failures + 1))
	fi

	rm -rf "$datapath"
}

# --- openapidocument --------------------------------------------------------------------
#
# The document GET /api/openapi/specification serves, as opposed to the committed
# victual.openapi.json it is built from: the entity enums DocumentationSpec() derives, and
# the installation metadata it stamps (issue #799).
#
# Same shape as run_wirecontract_tests(): an empty phase database, and a
# migrated one for each class (PgsqlSchemaTestCase).

run_openapidocument_tests() {
	local dbname="victual_openapidocument"
	fresh_database "$dbname"

	local datapath="$SUITE_SCRATCH/openapidocument-data"
	rm -rf "$datapath"
	mkdir -p "$datapath"
	mkdir -p "$datapath/viewcache"
	cat > "$datapath/config.php" <<-'PHPCONFIG'
		<?php
		Setting('DB_DRIVER', 'pgsql');
		Setting('DB_HOST', getenv('PGHOST'));
		Setting('DB_PORT', intval(getenv('PGPORT')));
		Setting('DB_NAME', getenv('PHPUNIT_DB_NAME'));
		Setting('DB_USER', getenv('PGUSER'));
		Setting('DB_PASSWORD', getenv('PGPASSWORD'));
	PHPCONFIG

	say ""
	if ! VICTUAL_DATAPATH="$datapath" PHPUNIT_DB_NAME="$dbname" OPENAPI_SERVED_DUMP="$SUITE_SCRATCH/served-openapi.json" \
		php "$VICTUAL_ROOT/packages/bin/phpunit" --configuration "$VICTUAL_ROOT/phpunit.xml" --testsuite openapidocument; then
		failures=$((failures + 1))
	fi

	rm -rf "$datapath"
}

# --- The managed schema (ADR-0060) ------------------------------------------------------
#
# The migration runner's pass over db/pgsql/schema/, how a release commits, and the checkers.
# Like credentialsplit, the tests make their own databases and roles with
# deploy/postgres/roles.sql, and connect as the migrating role rather than as a superuser.
run_managedschema_tests() {
	local dbname="victual_managedschema"
	fresh_database "$dbname"

	local datapath="$SUITE_SCRATCH/managedschema-data"
	rm -rf "$datapath"
	mkdir -p "$datapath"

	say ""
	if ! VICTUAL_DATAPATH="$datapath" PHPUNIT_DB_NAME="$dbname" \
		php "$VICTUAL_ROOT/packages/bin/phpunit" --configuration "$VICTUAL_ROOT/phpunit.xml" --testsuite managedschema; then
		failures=$((failures + 1))
	fi

	rm -rf "$datapath"
}

# --- Every phase ------------------------------------------------------------------------
#
# SUITE_JOBS phases at a time, each in a process of its own. A phase creates its own database
# and data directory, so phases share the server and nothing in it. Two things follow for a
# new phase: its database name and scratch paths are its own, and a query on pg_locks or
# pg_stat_activity names current_database(), because both views list the whole server.
#
# Each phase's output goes to a file and is printed whole, in the order of PHASES, once every
# phase has finished. While they run there is one line per finished phase.

# --- Tests that are plain scripts -----------------------------------------------------

run_script_test() {
	say ""
	if ! php "$VICTUAL_ROOT/$1"; then
		failures=$((failures + 1))
	fi
}

# Every path parameter the route table has is typed in victual.openapi.json, and the middleware
# that reads those types refuses a value of the wrong one (issue #48).
run_pathparameters_tests() {
	run_script_test .devtools/check-path-id-validation.php
	run_script_test .devtools/middleware/path-parameter-tests.php
}

# The label scripts make their own schemas, in a database that starts empty.
run_label_test() {
	local dbname="victual_$WHICH"
	fresh_database "$dbname"
	export LABEL_TEST_DSN="pgsql:host=$PGHOST;port=$PGPORT;dbname=$dbname"
	run_script_test "$1"
}

# The real renderer's output, given to the verifier that accepts or refuses it in production. The
# renderer is another repository's program: without VICTUAL_RENDERER_BIN there is nothing to check,
# which is a failure where VICTUAL_REQUIRE_RENDERER is set, as CI sets it.
run_rendereragreement_tests() {
	if [ -z "${VICTUAL_RENDERER_BIN:-}" ]; then
		[ -z "${VICTUAL_REQUIRE_RENDERER:-}" ] || fail 'VICTUAL_REQUIRE_RENDERER is set and VICTUAL_RENDERER_BIN is not'
		say 'skipped: VICTUAL_RENDERER_BIN names no renderer'
		return
	fi
	run_label_test .devtools/labels/renderer-agreement-tests.php
}

run_all_phases() {
	# At most four unless asked: a PHPUnit phase keeps the connections of the classes it has
	# finished, and four phases together held 39 of PostgreSQL's default 100 on 2026-12-28.
	local jobs="${SUITE_JOBS:-$(getconf _NPROCESSORS_ONLN)}"
	if [ -z "${SUITE_JOBS:-}" ] && [ "$jobs" -gt 4 ]; then
		jobs=4
	fi
	export PHASE_LOGS="$SUITE_SCRATCH/phases"
	rm -rf "$PHASE_LOGS"
	mkdir -p "$PHASE_LOGS"

	say ""
	say "running ${#PHASES[@]} phases, $jobs at a time"

	# A phase that fails prints its log when it ends; the others leave theirs in $PHASE_LOGS. The lock
	# keeps two phases that end together from mixing their output.
	#
	# xargs returns non-zero when a phase does. The .ok files decide the result, so that a phase
	# that never ran counts as failed too.
	printf '%s\n' "${PHASES[@]}" | SUITE_CHILD=1 xargs -P "$jobs" -I '{}' bash -c '
		SECONDS=0
		if bash "$0" "$1" > "$PHASE_LOGS/$1.log" 2>&1 < /dev/null; then
			: > "$PHASE_LOGS/$1.ok"
			printf "%s passed in %ds\n" "$1" "$SECONDS"
		else
			took=$SECONDS
			(
				flock 9
				printf "\n===== %s FAILED in %ds\n" "$1" "$took"
				cat "$PHASE_LOGS/$1.log"
				printf "===== end of %s\n\n" "$1"
			) 9> "$PHASE_LOGS/lock"
		fi
	' "$SUITE_DIR/run-tests.sh" '{}' || true

	local phase failed=()
	for phase in "${PHASES[@]}"; do
		if [ ! -e "$PHASE_LOGS/$phase.ok" ]; then
			failed+=("$phase")
		fi
	done

	say ""
	say "the log of every phase is in $PHASE_LOGS"
	failures=${#failed[@]}
	if [ "$failures" -gt 0 ]; then
		say ""
		say "failed phases: ${failed[*]}"
	fi
}

case "$WHICH" in
	all) run_all_phases ;;
	managedschema) run_managedschema_tests ;;
	rbac) run_rbac_tests ;;
	pricevisibility) run_price_visibility_tests ;;
	average) run_average_price_tests ;;
	migrate) run_migration_tests ;;
	views) run_view_tests ;;
	triggers) run_trigger_tests ;;
	rollback) run_rollback_tests ;;
	filter) run_filter_tests ;;
	schema) run_schema_tests ;;
	richtext) run_richtext_tests ;;
	files) run_files_import_tests ;;
	mqtt) run_mqtt_tests ;;
	import) run_import_tests ;;
	chores) run_chores_assignment_tests ;;
	errors) run_error_path_tests ;;
	groupminstock) run_group_min_stock_tests ;;
	locations) run_nested_locations_tests ;;
	productgroups) run_nested_product_groups_tests ;;
	substitutions) run_product_substitutions_tests ;;
	openmeasure) run_open_container_measurement_tests ;;
	workingcontainer) run_working_container_tests ;;
	apikeys) run_apikey_tests ;;
	pgtap) run_pgtap_tests ;;
	contract) run_contract_tests ;;
	shopliststores) run_shopliststores_tests ;;
	credentialsplit) run_credentialsplit_tests ;;
	mealplan) run_mealplan_tests ;;
	rootentry) run_rootentry_tests ;;
	mcpauth) run_mcpauth_tests ;;
	oauth) run_oauth_tests ;;
	bootstrapadmin) run_bootstrapadmin_tests ;;
	uploadclamp) run_uploadclamp_tests ;;
	labeltracking) run_labeltracking_tests ;;
	serverversion) run_serverversion_tests ;;
	openapisecurity) run_openapisecurity_tests ;;
	bookingidempotency) run_bookingidempotency_tests ;;
	wirecontract) run_wirecontract_tests ;;
	stockpages) run_stockpages_tests ;;
	householdpages) run_householdpages_tests ;;
	labelapi) run_labelapi_tests ;;
	labelservices) run_labelservices_tests ;;
	authstack) run_authstack_tests ;;
	tracing) run_tracing_tests ;;
	helperunits) run_helperunits_tests ;;
	barcodelookup) run_barcodelookup_tests ;;
	storagefiles) run_storagefiles_tests ;;
	stockcoverage) run_stockcoverage_tests ;;
	stocklocations) run_stocklocations_tests ;;
	stockmaintenance) run_stockmaintenance_tests ;;
	consumption) run_consumption_tests ;;
	stockconcurrency) run_stockconcurrency_tests ;;
	demodata) run_demodata_tests ;;
	dialectpolicy) run_dialectpolicy_tests ;;
	usercontext) run_usercontext_tests ;;
	httpboot) run_httpboot_tests ;;
	mqttcoverage) run_mqttcoverage_tests ;;
	genericquery) run_genericquery_tests ;;
	recipeoperations) run_recipeoperations_tests ;;
	openapidocument) run_openapidocument_tests ;;
	canonicaljson) run_script_test .devtools/labels/canonical-json-tests.php ;;
	pathparameters) run_pathparameters_tests ;;
	labelidentity) run_label_test .devtools/labels/identity-tests.php ;;
	labelartifacts) run_label_test .devtools/labels/artifact-tests.php ;;
	labelprintjobs) run_label_test .devtools/labels/print-job-tests.php ;;
	labelkinds) run_label_test .devtools/labels/kinds-tests.php ;;
	labelworkerapi) run_label_test .devtools/labels/worker-api-tests.php ;;
	labelregistry) run_label_test .devtools/labels/registry-tests.php ;;
	rendereragreement) run_rendereragreement_tests ;;
	*) fail "phase $WHICH is listed in PHASES and has no function" ;;
esac

if [ "$SUITE_CHILD" = 1 ]; then
	[ "$failures" -eq 0 ] || exit 1
	exit 0
fi

# A CI job runs one phase and leaves its measurements for the job that merges them all.
if [ -n "$COVERAGE_DIR" ] && [ "${SUITE_COVERAGE_REPORT:-1}" = 1 ]; then
	say ""
	say "== coverage"

	# Reported whether or not the suite passed: when a phase fails, what it did and did
	# not reach is part of reading the failure.
	report_args=("$COVERAGE_DIR")

	if [ -n "${SUITE_COVERAGE_CLOVER:-}" ]; then
		report_args+=("--clover=$SUITE_COVERAGE_CLOVER")
	fi

	# The report is itself a PHP process, and hooking it would have it measure its own
	# run and write a further .cov into the directory it is reading. Unsetting the
	# variable is enough — prepend.php returns immediately without it — and is what has
	# to be done rather than clearing PHP_INI_SCAN_DIR, which would also drop the
	# platform's own ini directory and with it every extension the report needs.
	env -u VICTUAL_COVERAGE_DIR php "$VICTUAL_ROOT/.devtools/coverage/report.php" "${report_args[@]}" \
		|| failures=$((failures + 1))
fi

say ""
if [ "$failures" -eq 0 ]; then
	say "SUITE PASSED"
	exit 0
fi

say "SUITE FAILED — $failures failure(s)"
exit 1
