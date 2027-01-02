-- @depends: stock_current
CREATE OR REPLACE VIEW mqtt_state_products AS
WITH visible_stock AS (
	-- The overview includes a stock row only when it has a date and all its product
	-- metadata joins resolve. A parent's date covers its children, but its amount is its own.
	SELECT p.id, sc.amount, sc.best_before_date
	FROM public.stock_current sc
	JOIN public.products p ON p.id = sc.product_id
	JOIN public.locations location ON location.id = p.location_id
	JOIN public.quantity_units stock_unit ON stock_unit.id = p.qu_id_stock
	JOIN public.quantity_units purchase_unit ON purchase_unit.id = p.qu_id_purchase
	JOIN public.quantity_units consume_unit ON consume_unit.id = p.qu_id_consume
	JOIN public.quantity_units price_unit ON price_unit.id = p.qu_id_price
	WHERE p.hide_on_stock_overview = 0 AND sc.best_before_date IS NOT NULL
)
SELECT p.id AS product_id, p.name AS product_name, coalesce(s.amount, 0) AS amount,
	u.name AS qu_stock_name, s.best_before_date, flag.product_id IS NOT NULL AS opted_in
FROM public.products p
LEFT JOIN public.mqtt_product_entities flag ON flag.product_id = p.id
LEFT JOIN visible_stock s ON s.id = p.id
LEFT JOIN public.quantity_units u ON u.id = p.qu_id_stock
WHERE p.active = 1 AND (s.amount > 0 OR flag.product_id IS NOT NULL);

GRANT SELECT ON mqtt_state_products TO {{role:mqtt_publisher}};
