-- The target and any inverse have both endpoints in
-- (a, b), so neither can satisfy the adjacency test. The global search starts
-- at both endpoints. Its reachable units are the same before and after deletion.
CREATE OR REPLACE FUNCTION lock_conversion_delete_paths(a integer, b integer, p_product_id integer)
RETURNS integer[] LANGUAGE plpgsql VOLATILE SECURITY INVOKER AS $$
DECLARE
	narrow_locked boolean := false;
	pair_locked boolean;
	upgrading boolean := false;
BEGIN
	BEGIN
		LOOP
			IF EXISTS (
				SELECT FROM public.quantity_unit_conversions
				WHERE (p_product_id IS NULL OR product_id IS NULL OR product_id = p_product_id)
					AND (from_qu_id IN (a, b)) <> (to_qu_id IN (a, b))
			) THEN
				EXIT;
			END IF;
			IF narrow_locked THEN
				-- An adjacent conversion can create the first cached path for
				-- a global pair without touching an existing row for that pair.
				EXIT WHEN p_product_id IS NULL AND pair_locked IS NOT TRUE;
				RETURN NULL;
			END IF;

			-- An adjacent INSERT may be replacing these rows. Wait in ID order,
			-- then check again using a snapshot taken after the wait.
			LOCK TABLE public.cache__quantity_unit_conversions_resolved IN ROW EXCLUSIVE MODE;
			SELECT bool_or((from_qu_id, to_qu_id) IN ((a, b), (b, a))) INTO pair_locked
			FROM (
				SELECT from_qu_id, to_qu_id FROM public.cache__quantity_unit_conversions_resolved
				WHERE path LIKE '%/' || a::text || '/%' OR path LIKE '%/' || b::text || '/%'
				ORDER BY id FOR UPDATE
			) AS locked_paths;
			narrow_locked := true;
		END LOOP;
		IF narrow_locked THEN
			-- Another writer may need our row locks before it can commit.
			-- Release the narrow locks before waiting for the stronger mode.
			upgrading := true;
			LOCK TABLE public.cache__quantity_unit_conversions_resolved IN SHARE ROW EXCLUSIVE MODE NOWAIT;
		END IF;
	EXCEPTION WHEN lock_not_available THEN
		IF NOT upgrading THEN
			RAISE;
		END IF;
	END;

	LOCK TABLE public.cache__quantity_unit_conversions_resolved IN SHARE ROW EXCLUSIVE MODE;
	-- The first adjacent writer may have committed while we waited. An
	-- isolated pair still needs only the refresh through its endpoints.
	IF NOT EXISTS (
		SELECT FROM public.quantity_unit_conversions
		WHERE (p_product_id IS NULL OR product_id IS NULL OR product_id = p_product_id)
			AND (from_qu_id IN (a, b)) <> (to_qu_id IN (a, b))
	) THEN
		RETURN NULL;
	END IF;
	IF p_product_id IS NOT NULL THEN
		RETURN ARRAY[p_product_id];
	END IF;

	-- A missing unit can join two named ones without appearing as a cache
	-- endpoint. Search both components and include product-specific edges.
	RETURN ARRAY(
		WITH RECURSIVE units(id) AS (
			SELECT unnest(ARRAY[a, b])
			UNION
			SELECT CASE WHEN c.from_qu_id = u.id THEN c.to_qu_id ELSE c.from_qu_id END
			FROM units u JOIN public.quantity_unit_conversions c
				ON c.product_id IS NULL AND u.id IN (c.from_qu_id, c.to_qu_id)
		)
		SELECT id FROM public.products WHERE qu_id_stock IN (SELECT id FROM units)
		UNION
		SELECT product_id FROM public.quantity_unit_conversions
		WHERE product_id IS NOT NULL AND (from_qu_id IN (SELECT id FROM units) OR to_qu_id IN (SELECT id FROM units))
	);
END;
$$;
