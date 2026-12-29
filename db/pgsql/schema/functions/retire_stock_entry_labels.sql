-- Before the cut-over at 0322: 0283, 0296.
--
-- Unchanged from migration 0283 otherwise: this is still the trigger a direct
-- `DELETE FROM stock` fires (StockService.php:903's full-consumption path, and any other
-- direct deletion of a stock row). A stock entry retired instead by a *product* delete's
-- cascade is covered by trg_cascade_product_removal below, per #624 - this trigger's own
-- `retired_at IS NULL` guard makes it a no-op for that path, so it never double-cancels.
CREATE OR REPLACE FUNCTION retire_stock_entry_labels() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
	v_uid TEXT;
BEGIN
	IF victual_tracing() THEN
		PERFORM victual_trace(TG_NAME, 'enter', jsonb_build_object('op', TG_OP, 'table', TG_TABLE_NAME, 'id', OLD.id));
	END IF;

	UPDATE labels SET retired_at = CURRENT_TIMESTAMP, target_id = NULL,
		retirement_snapshot = jsonb_build_object(
			'id', OLD.id,
			'product_name', (SELECT p.name FROM products p WHERE p.id = OLD.product_id),
			'best_before_date', OLD.best_before_date,
			'amount', OLD.amount)
	WHERE kind = 'stock_entry' AND target_id = OLD.id AND retired_at IS NULL
	RETURNING uid INTO v_uid;
	IF v_uid IS NOT NULL THEN
		PERFORM cancel_queued_label_jobs(v_uid);
	END IF;
	RETURN OLD;
END
$$;
