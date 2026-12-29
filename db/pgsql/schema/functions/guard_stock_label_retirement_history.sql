-- Before the cut-over at 0322: 0303.
--
-- R4: an event changes once, from pending to closed, and only in its outcome columns. Nothing
-- deletes it. TRUNCATE is not guarded: the importer never names this table
-- (DatabaseImporter::NOT_COPIED_TABLES) and `labels`, the one table it references, is never
-- truncated either.
CREATE OR REPLACE FUNCTION guard_stock_label_retirement_history() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
	IF victual_tracing() THEN
		PERFORM victual_trace(TG_NAME, 'enter', jsonb_build_object('op', TG_OP, 'table', TG_TABLE_NAME, 'id', OLD.id));
	END IF;

	IF TG_OP = 'DELETE' THEN
		RAISE EXCEPTION 'stock_label_retirements is history; event % cannot be deleted', OLD.id;
	END IF;
	IF OLD.outcome IS NOT NULL THEN
		RAISE EXCEPTION 'stock_label_retirements event % is already closed', OLD.id;
	END IF;
	IF NEW.outcome IS NULL
		OR (NEW.id, NEW.label_uid, NEW.retired_at, NEW.snapshot, NEW.cause, NEW.import_epoch, NEW.booking_id,
			NEW.product_id, NEW.amount, NEW.jobs_through_id, NEW.revivable_until)
		IS DISTINCT FROM (OLD.id, OLD.label_uid, OLD.retired_at, OLD.snapshot, OLD.cause, OLD.import_epoch, OLD.booking_id,
			OLD.product_id, OLD.amount, OLD.jobs_through_id, OLD.revivable_until) THEN
		RAISE EXCEPTION 'stock_label_retirements event % may only be closed, not otherwise changed', OLD.id;
	END IF;
	RETURN NEW;
END
$$;
