CREATE OR REPLACE FUNCTION conversion_create_refusal(p_from_qu_id integer, p_to_qu_id integer,
	p_factor double precision, p_product_id integer)
RETURNS victual_auth.domain_result
LANGUAGE plpgsql VOLATILE SECURITY INVOKER AS $$
DECLARE
	wait_id integer;
	next_id integer;
	units integer[];
BEGIN
	-- An edit can lock either direction first. Release the provisional
	-- row and advisory locks before waiting so a move can finish locking
	-- its new endpoints. Recheck the component after the wait.
	LOOP
		BEGIN
			next_id := NULL;
			IF wait_id IS NOT NULL THEN
				PERFORM FROM public.quantity_unit_conversions WHERE id = wait_id FOR SHARE;
			END IF;
			PERFORM public.lock_conversion_insert_paths(p_from_qu_id, p_to_qu_id);
			units := public.conversion_insert_units(p_from_qu_id, p_to_qu_id);
			FOR next_id IN
				SELECT id FROM public.quantity_unit_conversions
				WHERE from_qu_id = ANY(units) OR to_qu_id = ANY(units)
				ORDER BY id
			LOOP
				PERFORM FROM public.quantity_unit_conversions WHERE id = next_id FOR SHARE NOWAIT;
			END LOOP;
			EXIT;
		EXCEPTION WHEN lock_not_available THEN
			IF next_id IS NULL THEN
				RAISE;
			END IF;
			wait_id := next_id;
		END;
	END LOOP;

	-- A duplicate in either direction must reach the native insert. Its
	-- trigger decides which check fails and how many ids are consumed.
	IF EXISTS (
		SELECT FROM public.quantity_unit_conversions
		WHERE (from_qu_id, to_qu_id) IN ((p_from_qu_id, p_to_qu_id), (p_to_qu_id, p_from_qu_id))
			AND COALESCE(product_id, 0) = COALESCE(p_product_id, 0)
	) THEN
		RETURN (true, NULL::text, '{}'::jsonb, 'true'::jsonb)::victual_auth.domain_result;
	END IF;

	RETURN public.check_conversion_ranges(p_from_qu_id, p_to_qu_id, NULL, ARRAY[]::integer[], p_factor, p_product_id);
END;
$$;
