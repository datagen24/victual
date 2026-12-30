-- The host authorizes the edit while holding the recipe's row lock.
CREATE OR REPLACE FUNCTION record_refill_order(p_recipe_id INTEGER, p_ordered_on DATE)
RETURNS victual_auth.domain_result
LANGUAGE plpgsql VOLATILE STRICT SECURITY INVOKER AS $$
DECLARE
	result victual_auth.domain_result;
BEGIN
	IF victual_tracing() THEN
		PERFORM victual_trace('record_refill_order', 'enter', jsonb_build_object('id', p_recipe_id));
	END IF;

	-- A visible open order skips the insert. The partial unique index arbitrates a
	-- competing insert after the check; all other constraint failures propagate.
	result := (false, 'VQ004', '{}'::jsonb, NULL);
	IF NOT EXISTS (
		SELECT 1 FROM public.consumption_refill_orders WHERE recipe_id = p_recipe_id AND state = 'open'
	) THEN
		INSERT INTO public.consumption_refill_orders (recipe_id, ordered_on) VALUES (p_recipe_id, p_ordered_on)
		ON CONFLICT (recipe_id) WHERE state = 'open' DO NOTHING;
		IF FOUND THEN
			result := (true, NULL, '{}'::jsonb, 'true'::jsonb);
		ELSE
			RAISE LOG 'Database integrity backstop fired %', json_build_object(
				'operation', 'record_refill_order', 'code', 'VQ004',
				'request_id', nullif(current_setting('victual.request_id', true), ''));
		END IF;
	END IF;

	IF victual_tracing() THEN
		PERFORM victual_trace('record_refill_order', 'exit', jsonb_build_object('id', p_recipe_id, 'ok', result.ok));
	END IF;
	RETURN result;
END;
$$;
