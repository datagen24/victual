-- @runs-as: application
--
-- victual_tracing(), victual_trace() and the trace points in the triggers of a stock booking
-- (issue #1158, ADR-0062 decision 3): that they do nothing while tracing is off, and change nothing
-- while it is on. What a line holds and the order they come in are in tests/Pgsql/TracePointsTest.php,
-- because pgTAP cannot read what a session logs.

BEGIN;

SELECT plan(15);

-- The switch ----------------------------------------------------------------------------------------

SELECT is(victual_tracing(), false, 'switch: off when nobody set it');
SELECT is(victual_trace('probe', 'note', '{}'), false, 'helper: writes nothing then');

SELECT set_config('victual.trace', 'off', true) \g /dev/null
SELECT is(victual_tracing(), false, 'switch: off');
SELECT set_config('victual.trace', '', true) \g /dev/null
SELECT is(victual_tracing(), false, 'switch: empty, as a setting is after the transaction that set it');
SELECT set_config('victual.trace', 'true', true) \g /dev/null
SELECT is(victual_tracing(), false, 'switch: anything but on is off');

CREATE FUNCTION pg_temp.costly() RETURNS JSONB LANGUAGE plpgsql AS $$ BEGIN RAISE EXCEPTION 'evaluated'; END $$;
CREATE FUNCTION pg_temp.traced() RETURNS VOID LANGUAGE plpgsql AS $$
BEGIN
	IF victual_tracing() THEN
		PERFORM victual_trace('probe', 'enter', pg_temp.costly());
	END IF;
END
$$;
SELECT lives_ok('SELECT pg_temp.traced()', 'trace point: its detail is not evaluated while tracing is off');

SELECT set_config('victual.trace', 'on', true) \g /dev/null
SELECT is(victual_tracing(), true, 'switch: on');
SELECT is(victual_trace('probe', 'note', '{}'), true, 'helper: says it wrote a line');
SELECT throws_ok('SELECT pg_temp.traced()', 'P0001', 'evaluated', 'trace point: its detail is evaluated while tracing is on');

-- Which functions have one ----------------------------------------------------------------------------

CREATE TEMP VIEW traced AS
SELECT p.oid, p.prosecdef, p.prosrc FROM pg_proc p WHERE p.prosrc ~ 'victual_trace\(' AND p.pronamespace = 'public'::regnamespace;

SELECT is_empty($$
	SELECT DISTINCT p.proname FROM pg_trigger t JOIN pg_proc p ON p.oid = t.tgfoid
	WHERE NOT t.tgisinternal AND t.tgrelid IN ('stock'::regclass, 'stock_log'::regclass, 'stock_next_use'::regclass, 'stock_label_retirements'::regclass)
		AND p.oid NOT IN (SELECT oid FROM traced)
$$, 'trace points: every trigger a stock booking or its undo can fire has one');
SELECT is_empty($$
	SELECT oid::regproc FROM traced
	WHERE regexp_count(prosrc, 'victual_trace\(') <> regexp_count(prosrc, CASE WHEN prosecdef
		THEN 'IF public\.victual_tracing\(\) THEN\s+PERFORM public\.victual_trace\('
		ELSE 'IF victual_tracing\(\) THEN\s+PERFORM victual_trace\(' END)
$$, 'trace points: none is called without asking first');

-- A booking writes the same rows either way --------------------------------------------------------------

INSERT INTO locations (id, name) VALUES (9901, 'trace-shelf');
INSERT INTO quantity_units (id, name, name_plural) VALUES (9901, 'trace-unit', 'trace-units');
INSERT INTO products (id, name, location_id, qu_id_purchase, qu_id_stock) VALUES (9901, 'trace-off', 9901, 9901, 9901), (9902, 'trace-on', 9901, 9901, 9901);

CREATE FUNCTION pg_temp.book(p_product INTEGER) RETURNS VOID LANGUAGE plpgsql AS $$
DECLARE
	v_stock BIGINT;
BEGIN
	INSERT INTO stock_next_use (product_id, amount, stock_id, best_before_date, purchased_date, price, open)
	VALUES (p_product, 2, 'trace-' || p_product, DATE '2030-01-01', DATE '2026-01-01', 1.5, 0);
	SELECT id INTO v_stock FROM stock WHERE product_id = p_product;
	INSERT INTO labels (uid, kind, target_id) VALUES ('9TRACE000' || p_product, 'stock_entry', v_stock);
	INSERT INTO stock_log (product_id, amount, stock_id, transaction_type, price, purchased_date, best_before_date, user_id)
	VALUES (p_product, 2, 'trace-' || p_product, 'purchase', 1.5, DATE '2026-01-01', DATE '2030-01-01', 9001),
		(p_product, -2, 'trace-' || p_product, 'consume', 1.5, DATE '2026-01-01', DATE '2030-01-01', 9001);
	UPDATE stock_next_use SET amount = 1 WHERE id = v_stock;
	DELETE FROM stock_next_use WHERE id = v_stock;
	UPDATE stock_log SET undone = 1 WHERE product_id = p_product AND amount < 0;
	DELETE FROM stock_log WHERE product_id = p_product AND amount < 0;
END
$$;
CREATE FUNCTION pg_temp.outcome(p_product INTEGER) RETURNS TABLE (what TEXT, held TEXT) LANGUAGE sql AS $$
	SELECT 'log', concat_ws('|', amount, location_id, undone) FROM stock_log WHERE product_id = p_product
	UNION ALL SELECT 'stock', concat_ws('|', amount, location_id) FROM stock WHERE product_id = p_product
	UNION ALL SELECT 'price', price::TEXT FROM cache__products_average_price WHERE product_id = p_product
	UNION ALL SELECT 'last', concat_ws('|', amount, price, location_id) FROM cache__products_last_purchased WHERE product_id = p_product
	UNION ALL SELECT 'label', (retirement_snapshot ->> 'amount') || '|' || (retired_at IS NOT NULL) FROM labels WHERE uid = '9TRACE000' || p_product
	UNION ALL SELECT 'event', concat_ws('|', cause, outcome, reason) FROM stock_label_retirements WHERE label_uid = '9TRACE000' || p_product
$$;

SELECT set_config('victual.trace', 'off', true) \g /dev/null
SELECT lives_ok('SELECT pg_temp.book(9901)', 'booking: every kind of write, not traced');
SELECT set_config('victual.trace', 'on', true) \g /dev/null
SELECT lives_ok('SELECT pg_temp.book(9902)', 'booking: the same, traced');
SELECT set_eq('SELECT * FROM pg_temp.outcome(9901)', $$VALUES ('log', '2|9901|0'), ('price', '1.5'), ('last', '2|1.5|9901'), ('label', '1|true'), ('event', 'unproven|declined|unproven')$$, 'booking: what it leaves');
SELECT set_eq('SELECT * FROM pg_temp.outcome(9902)', 'SELECT * FROM pg_temp.outcome(9901)', 'booking: tracing changes none of it');

SELECT * FROM finish();

ROLLBACK;
