CREATE OR REPLACE FUNCTION assert_product_nesting_level(p_id integer, p_parent_id integer) RETURNS void
LANGUAGE plpgsql VOLATILE SECURITY INVOKER AS $$
BEGIN
	-- A child cannot have children or name another child as its parent.
	IF p_parent_id IS NOT NULL AND (
		EXISTS (SELECT FROM public.products WHERE id = p_parent_id AND parent_product_id IS NOT NULL)
		OR EXISTS (SELECT FROM public.products WHERE parent_product_id = p_id)
	) THEN
		RAISE EXCEPTION 'Unsupported product nesting level detected (currently only 1 level is supported)';
	END IF;
END;
$$;
