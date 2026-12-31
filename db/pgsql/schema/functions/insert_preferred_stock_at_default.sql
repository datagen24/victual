CREATE OR REPLACE FUNCTION insert_preferred_stock_at_default(
	p_preferred_id integer, p_product_id integer, p_amount double precision, p_best_before_date date, p_purchased_date date,
	p_stock_id text, p_price double precision, p_legacy_zero_price integer, p_shopping_location_id integer,
	p_note text, p_open integer, p_opened_date date, p_opened_amount double precision,
	p_opened_qu_id integer, p_opened_tare double precision, p_opened_measured_at timestamptz
) RETURNS victual_auth.domain_result
LANGUAGE plpgsql VOLATILE SECURITY INVOKER AS $$
DECLARE
	failed_schema text;
	failed_table text;
	failed_constraint text;
	result victual_auth.domain_result;
BEGIN
	IF victual_tracing() THEN
		PERFORM victual_trace('insert_preferred_stock_at_default', 'enter', jsonb_build_object('stock_row_id', p_preferred_id));
	END IF;

	-- The insert trigger samples the default before ON CONFLICT arbitrates the id.
	-- Only the winner checks the location FK. A loser retries with a fresh id and default.
	BEGIN
		INSERT INTO public.stock (id, product_id, amount, best_before_date, purchased_date, stock_id, price,
			legacy_zero_price, location_id, shopping_location_id, note, open, opened_date,
			opened_amount, opened_qu_id, opened_tare, opened_measured_at)
		VALUES (p_preferred_id, p_product_id, p_amount, p_best_before_date, p_purchased_date, p_stock_id, p_price,
			p_legacy_zero_price, NULL, p_shopping_location_id, p_note, p_open, p_opened_date,
			p_opened_amount, p_opened_qu_id, p_opened_tare, p_opened_measured_at)
		ON CONFLICT (id) DO NOTHING;
		result := (true, NULL, '{}'::jsonb, to_jsonb(FOUND));
	EXCEPTION WHEN foreign_key_violation THEN
		GET STACKED DIAGNOSTICS failed_schema = SCHEMA_NAME, failed_table = TABLE_NAME, failed_constraint = CONSTRAINT_NAME;
		IF failed_schema IS DISTINCT FROM 'public' OR failed_table IS DISTINCT FROM 'stock'
			OR failed_constraint IS DISTINCT FROM 'stock_location_id_fkey' THEN
			RAISE;
		END IF;
		result := (false, 'VQ001', '{}'::jsonb, NULL);
	END;

	IF victual_tracing() THEN
		PERFORM victual_trace('insert_preferred_stock_at_default', 'exit', jsonb_build_object('stock_row_id', p_preferred_id, 'ok', result.ok));
	END IF;
	RETURN result;
END;
$$;
