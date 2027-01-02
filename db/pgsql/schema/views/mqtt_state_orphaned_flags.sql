CREATE OR REPLACE VIEW mqtt_state_orphaned_flags AS
-- The differential CLI emits the unmatched IDs in the order of the original full flag scan.
WITH flags AS MATERIALIZED (
	SELECT f.*, row_number() OVER () AS position
	FROM public.mqtt_product_entities f
)
SELECT f.product_id
FROM flags f
WHERE NOT EXISTS (
	SELECT FROM public.products p WHERE p.id = f.product_id AND p.active = 1
)
ORDER BY f.position;

GRANT SELECT ON mqtt_state_orphaned_flags TO {{role:mqtt_publisher}};
