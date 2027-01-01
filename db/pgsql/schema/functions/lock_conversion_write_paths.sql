-- Take transaction locks in unit order across the old and new components.
-- An insert supplies only the proposed endpoints.
-- Refresh replaces every product's paths through either endpoint. Include
-- other products even when the proposed conversion is product-specific.
-- READ COMMITTED gives the expansion check a fresh snapshot after a wait.
CREATE OR REPLACE FUNCTION lock_conversion_write_paths(a integer, b integer, old_a integer, old_b integer)
RETURNS integer[] LANGUAGE plpgsql VOLATILE SECURITY INVOKER AS $$
DECLARE
	units integer[];
	unit_id integer;
	expanded boolean;
BEGIN
	LOOP
		expanded := false;
		BEGIN
			units := public.conversion_insert_units(a, b);
			IF old_a IS NOT NULL AND NOT (old_a = ANY(units) AND old_b = ANY(units)) THEN
				units := ARRAY(
					SELECT DISTINCT id
					FROM unnest(units || public.conversion_insert_units(old_a, old_b)) AS prior(id)
					ORDER BY id
				);
			END IF;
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
			RETURN units;
		EXCEPTION WHEN lock_not_available THEN
			IF NOT expanded THEN
				RAISE;
			END IF;
		END;
	END LOOP;
END;
$$;
