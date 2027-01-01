-- Missing unit rows can still bridge two parts of a path.
CREATE OR REPLACE FUNCTION conversion_insert_units(a integer, b integer)
RETURNS integer[] LANGUAGE sql STABLE SECURITY INVOKER AS $$
	SELECT ARRAY(
		WITH RECURSIVE reachable(id) AS (
			SELECT unnest(ARRAY[a, b])
			UNION
			SELECT CASE WHEN c.from_qu_id = r.id THEN c.to_qu_id ELSE c.from_qu_id END
			FROM reachable r JOIN public.quantity_unit_conversions c
				ON r.id IN (c.from_qu_id, c.to_qu_id)
		)
		SELECT id FROM reachable ORDER BY id
	);
$$;
