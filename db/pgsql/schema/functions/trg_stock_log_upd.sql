-- Before the cut-over at 0322: baseline, 0292, 0309.
CREATE OR REPLACE FUNCTION trg_stock_log_UPD() RETURNS TRIGGER AS $$
DECLARE
	v_product_id INTEGER;
BEGIN
	IF victual_tracing() THEN
		PERFORM victual_trace(TG_NAME, 'enter', jsonb_build_object('op', TG_OP, 'table', TG_TABLE_NAME, 'rows', (SELECT count(*) FROM stock_log_new_rows)));
	END IF;

	FOR v_product_id IN
		SELECT n.product_id FROM stock_log_new_rows n
		UNION
		SELECT o.product_id FROM stock_log_old_rows o
		ORDER BY 1
	LOOP
		PERFORM rebuild_stock_log_cache_for_product(v_product_id);
	END LOOP;

	RETURN NULL;
END;
$$ LANGUAGE plpgsql;
