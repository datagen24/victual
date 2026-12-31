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
	IF FOUND AND EXISTS (
		SELECT 1 FROM quantity_unit_conversions
		WHERE (OLD.product_id IS NULL OR product_id IS NULL OR product_id = OLD.product_id)
			AND (from_qu_id IN (OLD.from_qu_id, OLD.to_qu_id)) <> (to_qu_id IN (OLD.from_qu_id, OLD.to_qu_id))
	) THEN
		-- A replacement path may avoid both old units, and a cached global path
		-- omits intermediate units. Exclude cache writers from both refreshes.
		LOCK TABLE cache__quantity_unit_conversions_resolved IN SHARE ROW EXCLUSIVE MODE;
		IF OLD.product_id IS NULL THEN
			-- A missing unit can connect two named units without ever appearing
			-- as a cache endpoint. Find the global units on both sides of the cut.
			affected_products := ARRAY(
				WITH RECURSIVE units(id) AS (
					SELECT unnest(ARRAY[OLD.from_qu_id, OLD.to_qu_id])
					UNION
					SELECT CASE WHEN c.from_qu_id = u.id THEN c.to_qu_id ELSE c.from_qu_id END
					FROM units u JOIN quantity_unit_conversions c
						ON c.product_id IS NULL AND u.id IN (c.from_qu_id, c.to_qu_id)
				)
				SELECT id FROM products WHERE qu_id_stock IN (SELECT id FROM units)
				UNION
				SELECT product_id FROM quantity_unit_conversions
				WHERE product_id IS NOT NULL AND (from_qu_id IN (SELECT id FROM units) OR to_qu_id IN (SELECT id FROM units))
			);
		ELSE
			affected_products := ARRAY[OLD.product_id];
		END IF;
	ELSIF FOUND THEN
		-- An adjacent insert may still be replacing cached paths. Lock the
		-- refresh's full selection in ID order before it takes its DELETE
		-- snapshot. Different products can have paths through the same unit.
		LOCK TABLE cache__quantity_unit_conversions_resolved IN ROW EXCLUSIVE MODE;
		PERFORM 1 FROM cache__quantity_unit_conversions_resolved
		WHERE path LIKE '%/' || OLD.from_qu_id::text || '/%'
			OR path LIKE '%/' || OLD.to_qu_id::text || '/%'
		ORDER BY id FOR UPDATE;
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
