-- The unit conversion cache holds what the resolver view answers, with the factor stored as text
-- the way refresh_quantity_unit_conversion_cache() stores it.
-- @depends: quantity_unit_conversions_resolved
DELETE FROM cache__quantity_unit_conversions_resolved;

INSERT INTO cache__quantity_unit_conversions_resolved
	(product_id, from_qu_id, from_qu_name, from_qu_name_plural, to_qu_id, to_qu_name, to_qu_name_plural, factor, path)
SELECT product_id, from_qu_id, from_qu_name, from_qu_name_plural, to_qu_id, to_qu_name, to_qu_name_plural, factor::text, path
FROM quantity_unit_conversions_resolved;
