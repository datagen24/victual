-- ADR-0060 spike: what a numbered migration would create, run as victual_migrate after
-- bin/victual-migrate. The tables are prototypes of decision 3's schema_objects and
-- schema_drift. The grants are the standing privileges the stock owner role needs to run
-- spike_stock_on_hand(): USAGE on the schema it names and SELECT on the one table it reads
-- (ADR-0059 decision 3c requirement 5: only the privileges its functions require).
--
--   psql -v ON_ERROR_STOP=1 -v prefix=spike_ -f setup.sql "dbname=... user=victual_migrate"
\set ON_ERROR_STOP on
SELECT :'prefix' || 'stock_owner' AS stock_owner, :'prefix' || 'control_owner' AS control_owner \gset

CREATE TABLE IF NOT EXISTS spike_schema_objects (
	kind TEXT NOT NULL,
	name TEXT NOT NULL,
	source_sha256 TEXT NOT NULL,
	catalog_sha256 TEXT NOT NULL,
	applied_at TIMESTAMPTZ NOT NULL,
	PRIMARY KEY (kind, name)
);
CREATE TABLE IF NOT EXISTS spike_schema_drift (
	id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
	kind TEXT NOT NULL,
	name TEXT NOT NULL,
	recorded_catalog_sha256 TEXT,
	found_catalog_sha256 TEXT,
	reverted TEXT NOT NULL,
	detected_at TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp()
);
GRANT USAGE ON SCHEMA public TO :"stock_owner", :"control_owner";
GRANT SELECT ON public.stock TO :"stock_owner", :"control_owner";
