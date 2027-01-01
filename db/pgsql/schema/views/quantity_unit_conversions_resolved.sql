-- @depends: resolve_quantity_unit_conversions
CREATE OR REPLACE VIEW quantity_unit_conversions_resolved AS
SELECT * FROM public.resolve_quantity_unit_conversions(NULL::integer[]);
