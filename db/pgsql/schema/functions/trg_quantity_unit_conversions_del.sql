-- Before the cut-over at 0322: baseline, 0318.
--
-- Deletes the inverse conversion and rebuilds the affected cache rows, refusing a path that would now resolve out of range
CREATE OR REPLACE FUNCTION trg_quantity_unit_conversions_DEL() RETURNS TRIGGER AS $$
BEGIN
	IF current_setting('victual.in_quc_del', true) = '1' THEN
		RETURN NULL;
	END IF;
	PERFORM set_config('victual.in_quc_del', '1', true);

	-- Delete the inverse QU conversion
	DELETE FROM quantity_unit_conversions
	WHERE from_qu_id = OLD.to_qu_id
		AND to_qu_id = OLD.from_qu_id
		AND COALESCE(product_id, -1) = COALESCE(OLD.product_id, -1);

	PERFORM refresh_quantity_unit_conversion_cache(OLD.from_qu_id, OLD.to_qu_id);

	PERFORM set_config('victual.in_quc_del', '0', true);
	RETURN NULL;
END;
$$ LANGUAGE plpgsql;
