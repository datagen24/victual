-- Before the cut-over at 0322: baseline.
CREATE OR REPLACE FUNCTION trg_products_default_qu_conversions_INS() RETURNS TRIGGER AS $$
DECLARE
	offer jsonb;
	offered_factor double precision;
	use_offer boolean := false;
BEGIN
	IF victual_tracing() THEN
		PERFORM victual_trace(TG_NAME, 'enter', jsonb_build_object('op', TG_OP, 'table', TG_TABLE_NAME, 'id', NEW.id));
	END IF;

	-- A lookup can edit a default or add an override after this trigger.
	-- The product owns its unique name now. Lock the graph before writing
	-- the first pair, while a row conflict can still release all unit locks.
	-- A deferred event retains the original NEW. Never use its offer or lock
	-- its old graph for a product that now has a different name or units.
	IF current_setting('victual.barcode_conversion', true) = 'on' AND NEW.qu_id_purchase <> NEW.qu_id_stock
		AND EXISTS (SELECT FROM products p WHERE p.id = NEW.id AND p.name = NEW.name
			AND p.qu_id_purchase = NEW.qu_id_purchase AND p.qu_id_stock = NEW.qu_id_stock
			AND p.qu_id_consume IS NOT DISTINCT FROM NEW.qu_id_consume
			AND p.qu_id_price IS NOT DISTINCT FROM NEW.qu_id_price) THEN
		PERFORM public.lock_conversion_creation_paths(NEW.qu_id_purchase, NEW.qu_id_stock,
			COALESCE(NEW.qu_id_consume, NEW.qu_id_stock), COALESCE(NEW.qu_id_price, NEW.qu_id_purchase));
		-- A nested product save cannot use another product's factor. The hint
		-- never suppresses a required pair or bypasses its normal constraints.
		offer := NULLIF(current_setting('victual.barcode_offer', true), '')::jsonb;
		IF offer->>'name' = NEW.name AND (offer->>'purchase')::integer = NEW.qu_id_purchase
			AND (offer->>'stock')::integer = NEW.qu_id_stock THEN
			offered_factor := (offer->>'factor')::double precision;
			-- Keep the usual writes whenever they work. If both projections
			-- fail, the original INSERT still raises the first refusal and
			-- reserves exactly the same IDs. Sequence advances cannot roll back.
			IF public.quantity_unit_conversion_factor_in_range(offered_factor)
				AND NOT public.barcode_defaults_fit(NEW.id, NEW.qu_id_purchase, NEW.qu_id_stock,
					NEW.qu_id_consume, NEW.qu_id_price, NULL) THEN
				use_offer := public.barcode_defaults_fit(NEW.id, NEW.qu_id_purchase, NEW.qu_id_stock,
					NEW.qu_id_consume, NEW.qu_id_price, offered_factor);
			END IF;
		END IF;
	END IF;

	-- Create product specific 1:1 conversions when QU stock != QU purchase/consume/price
	-- and when no default QU conversion apply

	-- with qu_id_stock != qu_id_purchase
	INSERT INTO quantity_unit_conversions
		(from_qu_id, to_qu_id, factor, product_id)
	SELECT p.qu_id_purchase, p.qu_id_stock, CASE WHEN use_offer THEN offered_factor ELSE 1 END, p.id
	FROM products p
	WHERE p.id = NEW.id
		AND p.qu_id_stock != p.qu_id_purchase
		AND (use_offer OR NOT EXISTS(SELECT 1 FROM quantity_unit_conversions_resolved WHERE product_id = p.id AND from_qu_id = p.qu_id_stock AND to_qu_id = p.qu_id_purchase));

	-- with qu_id_stock != qu_id_consume
	INSERT INTO quantity_unit_conversions
		(from_qu_id, to_qu_id, factor, product_id)
	SELECT p.qu_id_consume, p.qu_id_stock, 1, p.id
	FROM products p
	WHERE p.id = NEW.id
		AND p.qu_id_stock != p.qu_id_consume
		AND NOT EXISTS(SELECT 1 FROM quantity_unit_conversions_resolved WHERE product_id = p.id AND from_qu_id = p.qu_id_stock AND to_qu_id = p.qu_id_consume);

	-- with qu_id_stock != qu_id_price
	INSERT INTO quantity_unit_conversions
		(from_qu_id, to_qu_id, factor, product_id)
	SELECT p.qu_id_price, p.qu_id_stock, 1, p.id
	FROM products p
	WHERE p.id = NEW.id
		AND p.qu_id_stock != p.qu_id_price
		AND NOT EXISTS(SELECT 1 FROM quantity_unit_conversions_resolved WHERE product_id = p.id AND from_qu_id = p.qu_id_stock AND to_qu_id = p.qu_id_price);

	RETURN NULL;
END;
$$ LANGUAGE plpgsql;
