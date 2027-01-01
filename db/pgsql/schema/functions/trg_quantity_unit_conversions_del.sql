-- Before the cut-over at 0322: baseline, 0318.
--
-- Deletes the inverse conversion and rebuilds the affected cache rows, refusing a path that would now resolve out of range
CREATE OR REPLACE FUNCTION trg_quantity_unit_conversions_DEL() RETURNS TRIGGER AS $$
DECLARE
	affected_products integer[];
BEGIN
	IF victual_tracing() THEN
		PERFORM victual_trace(TG_NAME, 'enter', jsonb_build_object('op', TG_OP, 'table', TG_TABLE_NAME, 'id', OLD.id));
	END IF;

	IF current_setting('victual.in_quc_del', true) = '1' THEN
		RETURN NULL;
	END IF;
	PERFORM set_config('victual.in_quc_del', '1', true);

	-- Delete the inverse QU conversion
	DELETE FROM quantity_unit_conversions
	WHERE from_qu_id = OLD.to_qu_id
		AND to_qu_id = OLD.from_qu_id
		AND product_id IS NOT DISTINCT FROM OLD.product_id;

	-- A direct DELETE removes the inverse here. A merge or cascade has
	-- already removed both rows. Keep its existing refresh below: the
	-- intermediate graph can lack a shortcut the kept product still has.
	IF FOUND THEN
		affected_products := public.lock_conversion_delete_paths(OLD.from_qu_id, OLD.to_qu_id, OLD.product_id);
	END IF;

	-- Preserve the refusal for a path through the deleted units when both checks fail.
	PERFORM refresh_quantity_unit_conversion_cache(OLD.from_qu_id, OLD.to_qu_id);
	IF cardinality(affected_products) > 0 THEN
		PERFORM public.refresh_conversion_paths(OLD.from_qu_id, OLD.to_qu_id, affected_products);
	END IF;

	PERFORM set_config('victual.in_quc_del', '0', true);
	RETURN NULL;
END;
$$ LANGUAGE plpgsql;
