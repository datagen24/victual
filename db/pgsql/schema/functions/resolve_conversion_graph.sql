-- @depends: resolve_conversion_change
CREATE OR REPLACE FUNCTION resolve_conversion_graph(p_excluded_ids integer[], p_from_qu_id integer,
	p_to_qu_id integer, p_factor double precision, p_product_id integer)
RETURNS TABLE (id integer, product_id integer, from_qu_id integer, from_qu_name text, from_qu_name_plural text,
	to_qu_id integer, to_qu_name text, to_qu_name_plural text, factor double precision, path text)
LANGUAGE sql STABLE SECURITY INVOKER AS $$
	SELECT * FROM public.resolve_conversion_change(p_excluded_ids, p_from_qu_id, p_to_qu_id, p_factor,
		p_product_id, CASE WHEN p_from_qu_id IS NOT NULL THEN 1 / p_factor END);
$$;
