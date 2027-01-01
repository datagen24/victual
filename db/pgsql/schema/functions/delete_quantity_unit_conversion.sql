CREATE OR REPLACE FUNCTION delete_quantity_unit_conversion(p_id integer)
RETURNS victual_auth.domain_result
LANGUAGE plpgsql VOLATILE SECURITY INVOKER AS $$
DECLARE
	result victual_auth.domain_result := (true, NULL, '{}'::jsonb, 'true'::jsonb);
	target public.quantity_unit_conversions;
	wait_id integer := p_id;
	next_id integer;
	excluded_ids integer[];
	affected_products integer[];
BEGIN
	IF victual_tracing() THEN
		PERFORM victual_trace('delete_quantity_unit_conversion', 'enter', jsonb_build_object('id', p_id));
	END IF;

	-- A product merge takes SHARE before it chooses the conversions to move.
	LOCK TABLE public.quantity_unit_conversions IN ROW EXCLUSIVE MODE;
	-- An edit can start at either direction, then update the other in its
	-- trigger. Never wait for a second row while holding the first. A failed
	-- NOWAIT releases the provisional locks before we wait on the busy row.
	LOOP
		BEGIN
			next_id := NULL;
			PERFORM FROM public.quantity_unit_conversions WHERE id = wait_id FOR UPDATE;
			next_id := p_id;
			SELECT * INTO target FROM public.quantity_unit_conversions WHERE id = p_id FOR UPDATE NOWAIT;
			EXIT WHEN NOT FOUND;

			excluded_ids := ARRAY[p_id];
			FOR next_id IN
				SELECT id FROM public.quantity_unit_conversions
				WHERE id <> p_id AND from_qu_id = target.to_qu_id AND to_qu_id = target.from_qu_id
					AND product_id IS NOT DISTINCT FROM target.product_id
				ORDER BY id
			LOOP
				PERFORM FROM public.quantity_unit_conversions WHERE id = next_id FOR UPDATE NOWAIT;
				IF FOUND THEN
					excluded_ids := array_append(excluded_ids, next_id);
				END IF;
			END LOOP;
			EXIT;
		EXCEPTION WHEN lock_not_available THEN
			IF next_id IS NULL THEN
				RAISE;
			END IF;
			wait_id := next_id;
		END;
	END LOOP;

	IF target.id IS NOT NULL THEN
		affected_products := public.lock_conversion_delete_paths(target.from_qu_id, target.to_qu_id, target.product_id);
		IF cardinality(excluded_ids) = 1 THEN
			-- The trigger only refreshes paths through the endpoints for an unpaired row.
			affected_products := NULL;
		END IF;

		result := public.conversion_range_refusal(target.from_qu_id, target.to_qu_id, NULL, excluded_ids);
		IF result.ok AND cardinality(affected_products) > 0 THEN
			result := public.conversion_range_refusal(target.from_qu_id, target.to_qu_id, affected_products, excluded_ids);
		END IF;
		IF result.ok THEN
			DELETE FROM public.quantity_unit_conversions WHERE id = p_id;
		END IF;
	END IF;

	IF victual_tracing() THEN
		PERFORM victual_trace('delete_quantity_unit_conversion', 'exit', jsonb_build_object('id', p_id, 'ok', result.ok));
	END IF;
	RETURN result;
END;
$$;
