-- The host holds the recipe's edit lock and has validated the date against the current fill.
CREATE OR REPLACE FUNCTION replace_refill_date(p_recipe_id INTEGER, p_fill_id INTEGER, p_reorder_on DATE)
RETURNS victual_auth.domain_result
LANGUAGE plpgsql VOLATILE SECURITY INVOKER AS $$
DECLARE
	ok BOOLEAN := true;
BEGIN
	IF victual_tracing() THEN
		PERFORM victual_trace('replace_refill_date', 'enter', jsonb_build_object('id', p_recipe_id));
	END IF;

	UPDATE public.consumption_refill_dates
	SET ended_at = now(), ended_reason = CASE WHEN p_reorder_on IS NULL THEN 'cleared' ELSE 'replaced' END
	WHERE recipe_id = p_recipe_id AND ended_at IS NULL;

	IF p_reorder_on IS NOT NULL THEN
		-- A replacement may only be inserted once the previous live date has ended.
		IF EXISTS (SELECT 1 FROM public.consumption_refill_dates WHERE recipe_id = p_recipe_id AND ended_at IS NULL) THEN
			ok := false;
		ELSE
			INSERT INTO public.consumption_refill_dates (recipe_id, fill_id, reorder_on) VALUES (p_recipe_id, p_fill_id, p_reorder_on)
			ON CONFLICT (recipe_id) WHERE ended_at IS NULL DO NOTHING;
			ok := FOUND;
			IF NOT ok THEN
				RAISE LOG 'Database integrity backstop fired %', json_build_object(
					'operation', 'replace_refill_date', 'code', 'VQ005',
					'request_id', nullif(current_setting('victual.request_id', true), ''));
			END IF;
		END IF;
	END IF;

	IF victual_tracing() THEN
		PERFORM victual_trace('replace_refill_date', 'exit', jsonb_build_object('id', p_recipe_id, 'ok', ok));
	END IF;
	IF ok THEN
		RETURN (true, NULL, '{}'::jsonb, 'true'::jsonb)::victual_auth.domain_result;
	END IF;
	RETURN (false, 'VQ005', '{}'::jsonb, NULL)::victual_auth.domain_result;
END;
$$;
