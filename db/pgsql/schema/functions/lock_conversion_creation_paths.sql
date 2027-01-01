-- A product's defaults can connect up to four components. Acquire their
-- locks together before any default INSERT retains transaction locks.
CREATE OR REPLACE FUNCTION lock_conversion_creation_paths(p_from_qu_id integer, p_to_qu_id integer,
	p_consume integer, p_price integer)
RETURNS void LANGUAGE plpgsql VOLATILE SECURITY INVOKER AS $$
DECLARE
	busy_unit integer;
	unit_id integer;
	retry boolean;
	wait_id integer;
	next_id integer;
	units integer[];
BEGIN
	LOCK TABLE public.quantity_unit_conversions IN ROW EXCLUSIVE MODE;
	-- An edit can lock either direction first. Release the provisional
	-- row and advisory locks before waiting so a move can finish locking
	-- its new endpoints. Recheck the component after the wait.
	LOOP
		BEGIN
			next_id := NULL;
			retry := false;
			IF busy_unit IS NOT NULL THEN
				-- Wait alone, then release this lock too before restarting.
				PERFORM pg_advisory_xact_lock(1181, busy_unit);
				busy_unit := NULL;
				retry := true;
				RAISE lock_not_available;
			END IF;
			IF wait_id IS NOT NULL THEN
				PERFORM FROM public.quantity_unit_conversions WHERE id = wait_id FOR SHARE;
			END IF;
			IF p_consume IS NULL THEN
				units := public.lock_conversion_write_paths(p_from_qu_id, p_to_qu_id, NULL, NULL);
			ELSE
				-- Ordinary products add one pair at a time. They can own a
				-- higher unit already and still need a lower one for consume.
				units := ARRAY(
					SELECT unnest(public.conversion_insert_units(p_from_qu_id, p_to_qu_id))
					UNION SELECT unnest(public.conversion_insert_units(p_consume, p_price))
					ORDER BY 1
				);
				FOREACH unit_id IN ARRAY units LOOP
					IF NOT pg_try_advisory_xact_lock(1181, unit_id) THEN
						busy_unit := unit_id;
						retry := true;
						RAISE lock_not_available;
					END IF;
				END LOOP;
				-- A writer could have joined another unit before we locked.
				IF EXISTS (SELECT FROM public.quantity_unit_conversions c
					WHERE (c.from_qu_id = ANY(units)) <> (c.to_qu_id = ANY(units))) THEN
					retry := true;
					RAISE lock_not_available;
				END IF;
			END IF;
			FOR next_id IN
				SELECT id FROM public.quantity_unit_conversions
				WHERE from_qu_id = ANY(units) OR to_qu_id = ANY(units)
				ORDER BY id
			LOOP
				PERFORM FROM public.quantity_unit_conversions WHERE id = next_id FOR SHARE NOWAIT;
			END LOOP;
			EXIT;
		EXCEPTION WHEN lock_not_available THEN
			IF NOT retry AND next_id IS NULL THEN
				RAISE;
			END IF;
			wait_id := next_id;
		END;
	END LOOP;
END;
$$;
