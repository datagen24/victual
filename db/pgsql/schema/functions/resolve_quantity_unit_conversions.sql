-- @depends: resolve_conversion_graph
CREATE OR REPLACE FUNCTION resolve_quantity_unit_conversions(p_excluded_ids integer[])
RETURNS TABLE (id integer, product_id integer, from_qu_id integer, from_qu_name text, from_qu_name_plural text,
	to_qu_id integer, to_qu_name text, to_qu_name_plural text, factor double precision, path text)
LANGUAGE sql STABLE SECURITY INVOKER AS $$
	SELECT * FROM public.resolve_conversion_graph(p_excluded_ids, NULL, NULL, NULL, NULL);
$$;
