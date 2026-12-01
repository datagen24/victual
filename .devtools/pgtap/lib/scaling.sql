-- Scaling bounds for hot views and functions (issue #1159, ADR-0059 decision 7).
--
-- A test file includes this with psql's \ir after BEGIN, so every function below is
-- created in pg_temp inside that file's transaction and disappears with its ROLLBACK:
--
--   \ir lib/scaling.sql        (a file in .devtools/pgtap/)
--   \ir ../lib/scaling.sql     (a file in .devtools/pgtap/scaling/)
--
-- The question each bound asks is how fast the work of one statement grows with the data
-- it reads. The statement is measured at the data the file starts with, the data is grown
-- (by default the stock ledger is doubled), and the statement is measured again. The
-- work counts rows, not time, so the answer does not depend on how fast the machine is.
--
-- Growth is reported as an exponent k in  work ~ size^k:
--
--   k = ln(work_large / work_small) / ln(size_large / size_small)
--
-- A linear plan gives k close to 1, an index lookup close to 0, and a plan that rescans
-- the data once per row close to 2. The default bound is 1.5.
--
-- Two measures:
--
--   plan   Every node of the executed plan (EXPLAIN (ANALYZE, FORMAT JSON)): rows produced
--          plus rows removed by a filter or join filter, times loops. This counts a nested
--          loop that rescans a tuplestore and returns nothing, which a plain sum of
--          Actual Rows does not (stock_edited_entries before migration 0302). It does not
--          see inside a PL/pgSQL function or a trigger: the plan shows one Result row.
--
--   reads  Tuples read from tables, sequentially or through an index, by everything the
--          statement runs, triggers and functions included (pg_stat_xact_user_tables).
--          Use it for functions and triggers. It does not count rescans of a CTE or a
--          tuplestore, so a view such a function reads carries its own plan bound.
--
-- A file registers its cases and then asks for the results:
--
--   SELECT plan(<other assertions> + <cases>);
--   SELECT pg_temp.scales_linearly('stock_current', 'SELECT * FROM stock_current');
--   SELECT pg_temp.exceeds_bound('Negative control: ...', '<a quadratic query>');
--   SELECT * FROM pg_temp.scaling_results();
--
-- scaling_results() measures every case at the starting size first, then runs each
-- distinct growth step once and measures the cases that use it, then emits one pgTAP
-- assertion per case in the order they were registered. The order matters. A growth step
-- is rolled back, but the rows it inserted stay in the table files as dead tuples until a
-- vacuum, which cannot run inside the test's transaction. The planner sizes a table from
-- its file, so a statement measured after a rolled-back growth step is planned for a
-- larger table than the one it reads, and on a fixture without statistics that can choose
-- a different plan. Measuring every case before any growth keeps the starting size the
-- size the planner sees. Two growth steps over the same table in one file would bring the
-- problem back for the second; use a second file.
--
-- Every measurement runs in a subtransaction that is rolled back, so a measured INSERT or
-- UPDATE leaves no row behind for the next case.

CREATE TEMP TABLE scaling_cases (
	n SERIAL PRIMARY KEY,
	object_name TEXT,
	description TEXT,
	statement TEXT NOT NULL,
	grow TEXT NOT NULL,
	measure TEXT NOT NULL CHECK (measure IN ('plan', 'reads')),
	size_query TEXT NOT NULL,
	max_exponent NUMERIC,
	min_exponent NUMERIC
);

-- Rows produced plus rows discarded, times loops, over every node of the executed plan.
CREATE FUNCTION pg_temp.plan_work(query TEXT) RETURNS NUMERIC AS $$
DECLARE
	plan JSONB;
BEGIN
	EXECUTE 'EXPLAIN (ANALYZE, FORMAT JSON) ' || query INTO plan;

	RETURN (
		SELECT COALESCE(SUM(
			(COALESCE((node->>'Actual Rows')::NUMERIC, 0)
				+ COALESCE((node->>'Rows Removed by Filter')::NUMERIC, 0)
				+ COALESCE((node->>'Rows Removed by Join Filter')::NUMERIC, 0))
			* COALESCE((node->>'Actual Loops')::NUMERIC, 1)), 0)
		FROM jsonb_path_query(plan, 'strict $.**') node
		WHERE jsonb_typeof(node) = 'object'
			AND node ? 'Node Type'
	);
END;
$$ LANGUAGE plpgsql;

-- Tuples read from user tables by everything the statement runs, triggers included.
-- pg_stat_xact_user_tables reads this backend's own counters for the current transaction,
-- which are current as soon as a statement ends.
CREATE FUNCTION pg_temp.read_work(statement TEXT) RETURNS NUMERIC AS $$
DECLARE
	before NUMERIC;
	after NUMERIC;
BEGIN
	SELECT COALESCE(SUM(seq_tup_read + COALESCE(idx_tup_fetch, 0)), 0) INTO before FROM pg_stat_xact_user_tables;
	EXECUTE statement;
	SELECT COALESCE(SUM(seq_tup_read + COALESCE(idx_tup_fetch, 0)), 0) INTO after FROM pg_stat_xact_user_tables;

	RETURN after - before;
END;
$$ LANGUAGE plpgsql;

-- One measurement, rolled back afterwards. SQLSTATE VS001 is raised only by this file's
-- functions; any other error propagates and fails the test file.
CREATE FUNCTION pg_temp.measured_work(statement TEXT, measure TEXT) RETURNS NUMERIC AS $$
DECLARE
	work NUMERIC;
BEGIN
	BEGIN
		IF measure = 'plan' THEN
			work := pg_temp.plan_work(statement);
		ELSE
			work := pg_temp.read_work(statement);
		END IF;

		RAISE EXCEPTION USING ERRCODE = 'VS001', MESSAGE = 'roll back the measured statement';
	EXCEPTION WHEN SQLSTATE 'VS001' THEN
		RETURN work;
	END;
END;
$$ LANGUAGE plpgsql;

-- Registers a bound on a hot object. object_name is the name the README's hot list
-- gives; the completeness check (check-pgtap-coverage.php) looks for this call with that
-- name as its first argument, so a hot object without one fails the check.
CREATE FUNCTION pg_temp.scales_linearly(
	object_name TEXT,
	statement TEXT,
	grow TEXT DEFAULT 'SELECT pg_temp.double_stock_ledger()',
	measure TEXT DEFAULT 'plan',
	size_query TEXT DEFAULT 'SELECT COUNT(*) FROM stock_log',
	max_exponent NUMERIC DEFAULT 1.5
) RETURNS VOID AS $$
	INSERT INTO pg_temp.scaling_cases (object_name, description, statement, grow, measure, size_query, max_exponent)
	VALUES (object_name, object_name, statement, grow, measure, size_query, max_exponent);
$$ LANGUAGE sql;

-- Registers a negative control: a statement whose growth must exceed the bound, which
-- shows the fixture is large enough for the bound to catch what it is meant to catch.
CREATE FUNCTION pg_temp.exceeds_bound(
	description TEXT,
	statement TEXT,
	grow TEXT DEFAULT 'SELECT pg_temp.double_stock_ledger()',
	measure TEXT DEFAULT 'plan',
	size_query TEXT DEFAULT 'SELECT COUNT(*) FROM stock_log',
	min_exponent NUMERIC DEFAULT 1.5
) RETURNS VOID AS $$
	INSERT INTO pg_temp.scaling_cases (description, statement, grow, measure, size_query, min_exponent)
	VALUES (description, statement, grow, measure, size_query, min_exponent);
$$ LANGUAGE sql;

-- Measures every registered case and returns one pgTAP assertion per case. A case also
-- fails when its growth step did not grow the data to at least 1.5 times its size, or
-- when its statement did no measurable work at the starting size: either would make the
-- exponent meaningless.
CREATE FUNCTION pg_temp.scaling_results() RETURNS SETOF TEXT AS $$
DECLARE
	c RECORD;
	step TEXT;
	value NUMERIC;
	size_small NUMERIC[] := '{}';
	size_large NUMERIC[] := '{}';
	work_small NUMERIC[] := '{}';
	work_large NUMERIC[] := '{}';
	exponent NUMERIC;
	description TEXT;
BEGIN
	FOR c IN SELECT * FROM pg_temp.scaling_cases ORDER BY n LOOP
		EXECUTE c.size_query INTO value;
		size_small[c.n] := value;
		work_small[c.n] := pg_temp.measured_work(c.statement, c.measure);
	END LOOP;

	FOR step IN SELECT grow FROM pg_temp.scaling_cases GROUP BY grow ORDER BY MIN(n) LOOP
		BEGIN
			EXECUTE step;

			FOR c IN SELECT * FROM pg_temp.scaling_cases WHERE grow = step ORDER BY n LOOP
				EXECUTE c.size_query INTO value;
				size_large[c.n] := value;
				work_large[c.n] := pg_temp.measured_work(c.statement, c.measure);
			END LOOP;

			RAISE EXCEPTION USING ERRCODE = 'VS001', MESSAGE = 'roll back the growth step';
		EXCEPTION WHEN SQLSTATE 'VS001' THEN
			NULL;
		END;
	END LOOP;

	FOR c IN SELECT * FROM pg_temp.scaling_cases ORDER BY n LOOP
		exponent := CASE
			WHEN size_small[c.n] <= 0 OR size_large[c.n] <= size_small[c.n] OR work_small[c.n] <= 0 THEN NULL
			WHEN work_large[c.n] <= work_small[c.n] THEN 0
			ELSE ROUND((ln(work_large[c.n] / work_small[c.n]) / ln(size_large[c.n] / size_small[c.n]))::NUMERIC, 2)
		END;

		description := format('%s: %s work %s -> %s while the data grows %s -> %s (exponent %s, %s %s)',
			c.description, c.measure, work_small[c.n], work_large[c.n], size_small[c.n], size_large[c.n],
			COALESCE(exponent::TEXT, 'undefined'),
			CASE WHEN c.min_exponent IS NULL THEN 'bound' ELSE 'must exceed' END,
			COALESCE(c.max_exponent, c.min_exponent));

		IF size_small[c.n] IS NULL OR size_large[c.n] IS NULL OR size_large[c.n] < 1.5 * size_small[c.n] THEN
			RETURN NEXT ok(false, description);
			RETURN NEXT diag('The growth step must grow the data to at least 1.5 times its size; it did not.');
		ELSIF work_small[c.n] IS NULL OR work_small[c.n] <= 0 THEN
			RETURN NEXT ok(false, description);
			RETURN NEXT diag('The statement did no measurable work at the starting size, so its growth means nothing. Give the fixture rows the statement reads.');
		ELSIF c.min_exponent IS NULL THEN
			RETURN NEXT ok(exponent <= c.max_exponent, description);
		ELSE
			RETURN NEXT ok(exponent > c.min_exponent, description);
		END IF;
	END LOOP;
END;
$$ LANGUAGE plpgsql;

-- Copies every row of a table once, after the rows already there. Identity and serial
-- columns take new values; text columns named in suffix_columns get suffix appended, so
-- keys stay unique and the copies pair only with each other; date and timestamp columns
-- move forward by the span the table already covers, so the copy is a later stretch of
-- the same history rather than a duplicate of it. overrides maps a column name to the SQL
-- expression its copy takes instead, over the source row aliased t. Rows are copied in id
-- order, so "newer" still means a larger id.
CREATE FUNCTION pg_temp.copy_rows_forward(target REGCLASS, suffix_columns TEXT[], suffix TEXT, overrides JSONB DEFAULT '{}')
RETURNS VOID AS $$
DECLARE
	dated TEXT;
	span_days INTEGER;
	columns TEXT;
	expressions TEXT;
BEGIN
	SELECT string_agg(format(
		CASE WHEN data_type = 'date'
			THEN '(SELECT MAX(%1$I) - MIN(%1$I) FROM %2$s)'
			ELSE '(SELECT CEIL(EXTRACT(EPOCH FROM MAX(%1$I) - MIN(%1$I)) / 86400)::INTEGER FROM %2$s)'
		END, column_name, target), ', ')
	INTO dated
	FROM information_schema.columns
	WHERE table_schema = 'public' AND table_name = target::TEXT
		AND (data_type = 'date' OR data_type LIKE 'timestamp%');

	IF dated IS NULL THEN
		span_days := 0;
	ELSE
		EXECUTE 'SELECT COALESCE(GREATEST(' || dated || '), 0) + 1' INTO span_days;
	END IF;

	SELECT
		string_agg(quote_ident(column_name), ', ' ORDER BY ordinal_position),
		string_agg(CASE
			WHEN column_name = ANY (suffix_columns) THEN format('%I || %L', column_name, suffix)
			WHEN overrides ? column_name THEN overrides->>column_name
			WHEN data_type = 'date' THEN format('%I + %s', column_name, span_days)
			WHEN data_type LIKE 'timestamp%' THEN format('%I + make_interval(days => %s)', column_name, span_days)
			ELSE quote_ident(column_name)
		END, ', ' ORDER BY ordinal_position)
	INTO columns, expressions
	FROM information_schema.columns
	WHERE table_schema = 'public' AND table_name = target::TEXT
		AND is_identity = 'NO'
		AND is_generated = 'NEVER'
		AND COALESCE(column_default, '') NOT LIKE 'nextval(%';

	EXECUTE format('INSERT INTO %s (%s) SELECT %s FROM %s t ORDER BY t.id', target, columns, expressions, target);
END;
$$ LANGUAGE plpgsql;

-- The default growth step: the stock ledger once more, as a later stretch of the same
-- household's history. stock, stock_entry_origins and stock_log are copied with every
-- stock_id, correlation_id and transaction_id suffixed, so an edit pairs with its own
-- stock-edit-old and a split remainder with its own origin. The tables' triggers are off
-- while the rows go in, as in ledger-generator.php, and the ones that were on before are
-- on again before anything is measured, so a file that disabled the cache triggers for its
-- own fixture measures with them still off. The caller rolls the whole step back.
CREATE FUNCTION pg_temp.double_stock_ledger() RETURNS VOID AS $$
DECLARE
	suffix TEXT := '~' || (SELECT COUNT(*) FROM stock_log);
	last_stock_id INTEGER := (SELECT COALESCE(MAX(id), 0) FROM stock);
	enabled RECORD;
BEGIN
	CREATE TEMP TABLE scaling_enabled_triggers AS
	SELECT tgrelid::REGCLASS AS target, tgname
	FROM pg_trigger
	WHERE tgrelid IN ('stock_log'::REGCLASS, 'stock'::REGCLASS) AND NOT tgisinternal AND tgenabled <> 'D';

	ALTER TABLE stock_log DISABLE TRIGGER USER;
	ALTER TABLE stock DISABLE TRIGGER USER;

	PERFORM pg_temp.copy_rows_forward('stock', ARRAY['stock_id'], suffix);

	-- stock_log.stock_row_id names a stock row by id. The copies were inserted in id order,
	-- so the n-th original row and the n-th copy are a pair. A booking whose stock row is
	-- gone keeps the id it had, which names no row either way.
	CREATE TEMP TABLE scaling_stock_row_map AS
	SELECT o.id AS old_id, c.id AS new_id
	FROM (SELECT id, row_number() OVER (ORDER BY id) AS n FROM stock WHERE id <= last_stock_id) o
	JOIN (SELECT id, row_number() OVER (ORDER BY id) AS n FROM stock WHERE id > last_stock_id) c ON c.n = o.n;
	CREATE INDEX ON scaling_stock_row_map (old_id);

	PERFORM pg_temp.copy_rows_forward('stock_entry_origins', ARRAY['stock_id', 'origin_stock_id'], suffix);
	PERFORM pg_temp.copy_rows_forward('stock_log', ARRAY['stock_id', 'correlation_id', 'transaction_id'], suffix,
		jsonb_build_object('stock_row_id',
			'COALESCE((SELECT m.new_id FROM pg_temp.scaling_stock_row_map m WHERE m.old_id = t.stock_row_id), t.stock_row_id)'));

	FOR enabled IN SELECT target, tgname FROM scaling_enabled_triggers LOOP
		EXECUTE format('ALTER TABLE %s ENABLE TRIGGER %I', enabled.target, enabled.tgname);
	END LOOP;
END;
$$ LANGUAGE plpgsql;

-- A growth step for a history table with no text keys of its own: chores_log,
-- battery_charge_cycles, tasks.
CREATE FUNCTION pg_temp.double_rows(target REGCLASS) RETURNS VOID AS $$
BEGIN
	PERFORM pg_temp.copy_rows_forward(target, ARRAY[]::TEXT[], '');
END;
$$ LANGUAGE plpgsql;
