-- @depends: lock_conversion_write_paths
CREATE OR REPLACE FUNCTION lock_conversion_insert_paths(a integer, b integer)
RETURNS void LANGUAGE plpgsql VOLATILE SECURITY INVOKER AS $$
BEGIN
	PERFORM public.lock_conversion_write_paths(a, b, NULL, NULL);
END;
$$;
