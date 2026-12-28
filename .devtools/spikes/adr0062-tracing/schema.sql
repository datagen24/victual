-- Throwaway objects for the ADR-0062 spike, created as victual_migrate in the spike's own
-- database. Not Victual's schema: issue 1158's implementation owns the real helpers.
\set ON_ERROR_STOP on

-- The spike's assertion: a notice on success, an exception (and psql exit 3) on failure.
CREATE FUNCTION spike_assert(ok boolean, claim text) RETURNS void
LANGUAGE plpgsql
AS $$
BEGIN
    IF ok IS NOT TRUE THEN
        RAISE EXCEPTION 'not ok - %', claim;
    END IF;
    RAISE NOTICE 'ok - %', claim;
END
$$;

-- Decision 3's two functions, as the ADR specifies them.
CREATE FUNCTION victual_tracing() RETURNS boolean
LANGUAGE sql STABLE
AS $$ SELECT coalesce(current_setting('victual.trace', true), '') = 'on' $$;

CREATE FUNCTION victual_trace(object text, event text, detail jsonb) RETURNS boolean
LANGUAGE plpgsql SECURITY INVOKER
AS $$
BEGIN
    IF NOT victual_tracing() THEN
        RETURN false;
    END IF;
    RAISE LOG 'victual_trace %', json_build_object(
        'request_id', nullif(current_setting('victual.request_id', true), ''),
        'object', object,
        'event', event,
        'depth', pg_trigger_depth(),
        'txid', pg_current_xact_id_if_assigned(),
        'clock', clock_timestamp(),
        'detail', detail);
    RETURN true;
END
$$;

-- A booking chain: a trigger that reads a view, then writes a table whose own trigger
-- fires one level deeper.
CREATE TABLE spike_stock (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    product_id integer NOT NULL,
    amount numeric NOT NULL
);
CREATE INDEX ON spike_stock (product_id);
CREATE VIEW spike_stock_totals AS
    SELECT product_id, sum(amount) AS amount FROM spike_stock GROUP BY product_id;

CREATE TABLE spike_bookings (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    product_id integer NOT NULL,
    amount numeric NOT NULL
);

CREATE FUNCTION spike_bookings_apply() RETURNS trigger
LANGUAGE plpgsql
AS $$
DECLARE
    on_hand numeric;
BEGIN
    IF victual_tracing() THEN
        PERFORM victual_trace(TG_NAME, 'enter',
            jsonb_build_object('op', TG_OP, 'table', TG_TABLE_NAME, 'id', NEW.id));
    END IF;
    SELECT t.amount INTO on_hand FROM spike_stock_totals t WHERE t.product_id = NEW.product_id;
    IF coalesce(on_hand, 0) + NEW.amount < 0 THEN
        RAISE EXCEPTION 'not enough stock for product %', NEW.product_id;
    END IF;
    INSERT INTO spike_stock (product_id, amount) VALUES (NEW.product_id, NEW.amount);
    RETURN NEW;
END
$$;
CREATE TRIGGER spike_bookings_apply BEFORE INSERT ON spike_bookings
    FOR EACH ROW EXECUTE FUNCTION spike_bookings_apply();

CREATE FUNCTION spike_stock_written() RETURNS trigger
LANGUAGE plpgsql
AS $$
BEGIN
    IF victual_tracing() THEN
        PERFORM victual_trace(TG_NAME, 'enter',
            jsonb_build_object('op', TG_OP, 'table', TG_TABLE_NAME, 'id', NEW.id));
    END IF;
    RETURN NEW;
END
$$;
CREATE TRIGGER spike_stock_written AFTER INSERT ON spike_stock
    FOR EACH ROW EXECUTE FUNCTION spike_stock_written();

-- A credential table shaped like sessions.session_key: plain-text keys, looked up by value.
CREATE TABLE spike_sessions (
    session_key text PRIMARY KEY,
    user_id integer NOT NULL
);

-- Prerequisite 3: two tables with the same row trigger, one with a guarded trace point.
CREATE FUNCTION bench_plain_row() RETURNS trigger
LANGUAGE plpgsql
AS $$
BEGIN
    NEW.v := NEW.v + 1;
    RETURN NEW;
END
$$;
CREATE FUNCTION bench_traced_row() RETURNS trigger
LANGUAGE plpgsql
AS $$
BEGIN
    IF victual_tracing() THEN
        PERFORM victual_trace(TG_NAME, 'enter',
            jsonb_build_object('op', TG_OP, 'table', TG_TABLE_NAME, 'v', NEW.v));
    END IF;
    NEW.v := NEW.v + 1;
    RETURN NEW;
END
$$;
CREATE TABLE bench_plain (v integer NOT NULL);
CREATE TABLE bench_traced (v integer NOT NULL);
CREATE TRIGGER bench_plain_row BEFORE INSERT ON bench_plain
    FOR EACH ROW EXECUTE FUNCTION bench_plain_row();
CREATE TRIGGER bench_traced_row BEFORE INSERT ON bench_traced
    FOR EACH ROW EXECUTE FUNCTION bench_traced_row();
