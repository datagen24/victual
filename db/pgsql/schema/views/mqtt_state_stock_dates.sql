-- @depends: stock_current
-- A reader granted SELECT here can read the three stock facts used by the count sensors.
CREATE OR REPLACE VIEW mqtt_state_stock_dates AS
SELECT product_id, best_before_date, due_type
FROM public.stock_current;

GRANT SELECT ON mqtt_state_stock_dates TO {{role:mqtt_publisher}};
