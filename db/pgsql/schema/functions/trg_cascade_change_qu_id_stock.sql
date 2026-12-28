-- Before the cut-over at 0322: baseline, 0294, 0304, 0309.
--
-- trg_cascade_change_qu_id_stock, as 0304 left it, plus the factor guard and the rescale of
-- consumption_mappings and consumption_event_lines. The trigger declaration
-- (db/pgsql/baseline/06_triggers_a.sql) is unchanged.
CREATE OR REPLACE FUNCTION trg_cascade_change_qu_id_stock() RETURNS TRIGGER AS $$
DECLARE
	v_factor DOUBLE PRECISION;
BEGIN
	-- All amounts anywhere are related to the products stock QU,
	-- so apply the appropriate unit conversion to all amounts everywhere on change
	-- (and enforce that such a conversion need to exist when the product was once added to stock)

	-- (the "AND NEW.qu_id_stock != OLD.qu_id_stock" from the original stock_log subquery is
	-- dropped here - it is guaranteed true already by this trigger's WHEN clause)
	IF NOT EXISTS(
			SELECT 1
			FROM quantity_unit_conversions_resolved
			WHERE product_id = NEW.id
				AND from_qu_id = OLD.qu_id_stock
				AND to_qu_id = NEW.qu_id_stock
		)
		AND EXISTS(
			SELECT 1
			FROM stock_log
			WHERE product_id = NEW.id
		)
	THEN
		RAISE EXCEPTION 'qu_id_stock can only be changed when a corresponding QU conversion (old QU => new QU) exists when the product was once added to stock';
	END IF;

	v_factor := COALESCE((SELECT factor FROM quantity_unit_conversions_resolved WHERE product_id = NEW.id AND from_qu_id = OLD.qu_id_stock AND to_qu_id = NEW.qu_id_stock LIMIT 1), 1.0);

	-- Issue #868: quantity_unit_conversions_factor_positive refuses such a row, but the resolved
	-- view can also derive a factor, and a non-positive one would flip the sign of every ledger
	-- amount and price below. NaN fails the second comparison.
	IF NOT (v_factor > 0 AND v_factor < 'Infinity'::DOUBLE PRECISION) THEN
		RAISE EXCEPTION 'qu_id_stock cannot be changed: the resolved conversion factor is not a positive, finite number';
	END IF;

	-- Issue #546: refuse before touching anything, mirroring MergeProducts()'s own guard
	-- (services/StockService.php) against the same stock_measurement_coherence_check. A
	-- factor of 1 leaves every amount unchanged and can never violate it, so only a genuine
	-- rescale is refused. `stock` only, not `stock_log` - see this file's header comment
	-- for why checking the ledger here would lock the product's unit permanently.
	IF v_factor != 1.0
		AND EXISTS(SELECT 1 FROM stock WHERE product_id = NEW.id AND opened_amount IS NOT NULL)
	THEN
		RAISE EXCEPTION 'qu_id_stock cannot be changed by a non-1 conversion factor while this product has a measured open container';
	END IF;

	UPDATE chores
	SET product_amount = product_amount * v_factor
	WHERE product_id = NEW.id;

	UPDATE meal_plan
	SET product_amount = product_amount * v_factor
	WHERE type = 'product'
		AND product_id = NEW.id;

	UPDATE recipes_pos
	SET amount = amount * v_factor
	WHERE product_id = NEW.id;

	UPDATE shopping_list
	SET amount = amount * v_factor
	WHERE product_id = NEW.id
		AND product_id IS NOT NULL;

	UPDATE stock
	SET amount = amount * v_factor,
		price = price / v_factor
	WHERE product_id = NEW.id;

	UPDATE stock_log
	SET amount = amount * v_factor,
		price = price / v_factor
	WHERE product_id = NEW.id;

	-- ADR-0036 section 3: contributions and allocations are amounts in the stock unit too, and
	-- I1 to I3 compare them with stock.amount and stock_log.amount, so they rescale by the same
	-- factor in the same transaction.
	UPDATE stock_row_lots rl
	SET amount = rl.amount * v_factor
	FROM stock s
	WHERE s.id = rl.stock_row_id
		AND s.product_id = NEW.id;

	UPDATE stock_booking_lots bl
	SET amount = bl.amount * v_factor
	FROM stock_log l
	WHERE l.id = bl.booking_id
		AND l.product_id = NEW.id;

	-- Issue #849: a consumption mapping with qu_id NULL is expressed in the product's stock
	-- unit, so its quantity_factor rescales like any other stock-unit amount. A mapping with its
	-- own qu_id is converted to the stock unit when an event books, and stays as it is.
	UPDATE consumption_mappings
	SET quantity_factor = quantity_factor * v_factor
	WHERE product_id = NEW.id
		AND qu_id IS NULL;

	-- An event line records abs(stock_log.amount) at booking, in the stock unit of that time.
	UPDATE consumption_event_lines
	SET amount = amount * v_factor
	WHERE product_id = NEW.id;

	-- Issue #543: product_location_min_stock.min_stock_amount (migrations/0276.pgsql.sql)
	-- is stored in the product's stock unit exactly like the amounts above, and belongs in
	-- the same transaction as the rest of this rescale. A different table than the row
	-- this trigger is mid-UPDATE on, so it needs its own UPDATE (unlike products.min_stock_amount
	-- just below).
	UPDATE product_location_min_stock
	SET min_stock_amount = min_stock_amount * v_factor
	WHERE product_id = NEW.id;

	-- Issue #543: products.min_stock_amount is the same class of miss - stored in the
	-- product's own stock unit, never rescaled. This is the row already being updated, so
	-- it is set directly on NEW rather than through a second UPDATE, exactly the way
	-- trg_cascade_change_qu_id_stock2 (migrations/0275.pgsql.sql) already rescales
	-- quick_consume_amount and quick_open_amount on this same row.
	NEW.min_stock_amount := NEW.min_stock_amount * v_factor;

	RETURN NEW;
END;
$$ LANGUAGE plpgsql;
