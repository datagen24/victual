-- @owner: {{role:catalog_owner}}
-- @depends: victual_tracing, victual_trace
CREATE OR REPLACE FUNCTION mqtt_cleanup_orphaned_flag(p_product_id INTEGER) RETURNS VOID
LANGUAGE plpgsql VOLATILE SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $fn$
DECLARE
	product_locked BOOLEAN;
BEGIN
	IF public.victual_tracing() THEN
		PERFORM public.victual_trace('mqtt_cleanup_orphaned_flag', 'enter', jsonb_build_object('id', p_product_id));
	END IF;

	-- Hold an existing product against reactivation while locking its flag.
	PERFORM 1 FROM public.products WHERE id = p_product_id FOR SHARE;
	product_locked := FOUND;
	PERFORM 1 FROM public.mqtt_product_entities WHERE product_id = p_product_id FOR UPDATE;
	-- With a fixed snapshot, absence can be stale. Leave it for a later pass.
	IF FOUND AND (product_locked OR current_setting('transaction_isolation') IN ('read committed', 'read uncommitted')) THEN
		-- A product that appeared while waiting is not locked. Its reactivation
		-- may already be in flight, so keep its flag regardless of visible state.
		DELETE FROM public.mqtt_product_entities WHERE product_id = p_product_id
			AND NOT EXISTS (SELECT FROM public.products WHERE id = p_product_id AND (NOT product_locked OR active = 1));
	END IF;

	IF public.victual_tracing() THEN
		PERFORM public.victual_trace('mqtt_cleanup_orphaned_flag', 'exit', jsonb_build_object('id', p_product_id));
	END IF;
END;
$fn$;

GRANT EXECUTE ON FUNCTION mqtt_cleanup_orphaned_flag(INTEGER) TO {{role:mqtt_publisher}};
