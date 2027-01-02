-- @depends: uihelper_shopping_list
CREATE OR REPLACE VIEW mqtt_state_shopping_list AS
-- A product can appear on several lists. Preserve the original ordered query's
-- encounter order for equal names before projecting away the item's private fields.
WITH ordered AS MATERIALIZED (
	SELECT * FROM public.uihelper_shopping_list ORDER BY product_name
)
SELECT shopping_list_id, product_id, product_name, amount, qu_name,
	row_number() OVER () AS position
FROM ordered;

GRANT SELECT ON mqtt_state_shopping_list TO {{role:mqtt_publisher}};
