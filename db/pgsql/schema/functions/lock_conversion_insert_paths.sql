-- Two inserts can form a chain even before its first cache row exists.
-- Take transaction locks in unit order across both connected components.
-- Refresh replaces every product's paths through either endpoint. Include
-- other products even when the proposed conversion is product-specific.
-- READ COMMITTED gives the expansion check a fresh snapshot after a wait.
CREATE OR REPLACE FUNCTION lock_conversion_insert_paths(a integer, b integer)
RETURNS void LANGUAGE plpgsql VOLATILE SECURITY INVOKER AS $$
DECLARE
	units integer[];
	unit_id integer;
	expanded boolean;
BEGIN
	LOOP
		expanded := false;
		BEGIN
			units := ARRAY(
				WITH RECURSIVE reachable(id) AS (
					SELECT unnest(ARRAY[a, b])
					UNION
					SELECT CASE WHEN c.from_qu_id = r.id THEN c.to_qu_id ELSE c.from_qu_id END
					FROM reachable r JOIN public.quantity_unit_conversions c
						ON r.id IN (c.from_qu_id, c.to_qu_id)
				)
				SELECT id FROM reachable ORDER BY id
			);
			FOREACH unit_id IN ARRAY units LOOP
				PERFORM pg_advisory_xact_lock(1181, unit_id);
			END LOOP;

			-- A writer may have extended either component while we waited.
			-- Release this attempt's locks before adding a lower-numbered unit.
			IF EXISTS (
				SELECT FROM public.quantity_unit_conversions c
				WHERE (c.from_qu_id = ANY(units)) <> (c.to_qu_id = ANY(units))
			) THEN
				expanded := true;
				RAISE lock_not_available;
			END IF;
			RETURN;
		EXCEPTION WHEN lock_not_available THEN
			IF NOT expanded THEN
				RAISE;
			END IF;
		END;
	END LOOP;
END;
$$;
