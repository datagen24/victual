-- The host checks children first and sets check_only when it must report a fixed mapping.
CREATE OR REPLACE FUNCTION delete_location(p_location_id INTEGER, p_check_only BOOLEAN)
RETURNS victual_auth.domain_result
LANGUAGE plpgsql VOLATILE STRICT SECURITY INVOKER AS $$
DECLARE
	result victual_auth.domain_result;
	has_stock BOOLEAN;
BEGIN
	IF victual_tracing() THEN
		PERFORM victual_trace('delete_location', 'enter', jsonb_build_object('id', p_location_id));
	END IF;

	-- Stock inserts take KEY SHARE through the foreign key. After a wait this VOLATILE
	-- function's next statement sees the winning insert under READ COMMITTED.
	result := (true, NULL, '{}'::jsonb, to_jsonb(NOT p_check_only));
	PERFORM 1 FROM public.locations WHERE id = p_location_id FOR UPDATE;
	-- If the row disappeared while waiting, the original DELETE affected zero rows.
	-- A later statement could see a replacement that reused its id.
	IF FOUND THEN
		-- Plan for this location each time. A generic plan can scan stock even for a rare location.
		EXECUTE $sql$SELECT EXISTS (SELECT 1 FROM public.stock WHERE location_id = $1)$sql$
			INTO has_stock USING p_location_id;
		IF has_stock THEN
			result := (false, 'VQ002', '{}'::jsonb, NULL);
		ELSIF NOT p_check_only THEN
			DELETE FROM public.locations WHERE id = p_location_id;
		END IF;
	END IF;

	IF victual_tracing() THEN
		PERFORM victual_trace('delete_location', 'exit', jsonb_build_object('id', p_location_id, 'ok', result.ok));
	END IF;
	RETURN result;
END;
$$;
