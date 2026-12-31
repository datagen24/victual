CREATE OR REPLACE FUNCTION assert_conversion_update_unique(p_id integer, p_from_qu_id integer, p_to_qu_id integer, p_product_id integer)
RETURNS void LANGUAGE plpgsql VOLATILE SECURITY INVOKER AS $$
BEGIN
	IF EXISTS (
		SELECT 1 FROM public.quantity_unit_conversions
		WHERE from_qu_id = p_from_qu_id
			AND to_qu_id = p_to_qu_id
			AND COALESCE(product_id, 0) = COALESCE(p_product_id, 0)
			AND id != p_id
	) THEN
		RAISE EXCEPTION 'QU conversion already exists';
	END IF;
END;
$$;
