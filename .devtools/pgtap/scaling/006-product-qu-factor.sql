-- Measure one hit and one miss together so a sequential scan cannot hide behind LIMIT 1.
BEGIN;

SELECT plan(4);

\ir ../lib/scaling.sql

INSERT INTO cache__quantity_unit_conversions_resolved (product_id, from_qu_id, to_qu_id, factor)
SELECT -n, 1000000, 1000001, '2.5'
FROM generate_series(1, 5000) AS n;
ANALYZE cache__quantity_unit_conversions_resolved;

SELECT is(product_qu_factor(-1, 1000000, 1000001), 2.5::DOUBLE PRECISION, 'the lookup finds the fixture factor');

CREATE FUNCTION pg_temp.grow_conversion_cache() RETURNS VOID LANGUAGE sql AS $$
	INSERT INTO cache__quantity_unit_conversions_resolved (product_id, from_qu_id, to_qu_id, factor)
	SELECT product_id - 5000, from_qu_id, to_qu_id, factor
	FROM cache__quantity_unit_conversions_resolved
	WHERE product_id BETWEEN -5000 AND -1;
	ANALYZE cache__quantity_unit_conversions_resolved;
$$;

SELECT pg_temp.scales_linearly('product_qu_factor',
	'SELECT product_qu_factor(-1, 1000000, 1000001) UNION ALL SELECT product_qu_factor(-10001, 1000000, 1000001)',
	grow => 'SELECT pg_temp.grow_conversion_cache()', measure => 'reads',
	size_query => 'SELECT COUNT(*) FROM cache__quantity_unit_conversions_resolved', max_exponent => 0.5);
SELECT pg_temp.scales_linearly('product_qu_factor_raw',
	'SELECT factor FROM product_qu_factor_raw(-1, 1000000, 1000001) UNION ALL SELECT factor FROM product_qu_factor_raw(-10001, 1000000, 1000001)',
	grow => 'SELECT pg_temp.grow_conversion_cache()', measure => 'reads',
	size_query => 'SELECT COUNT(*) FROM cache__quantity_unit_conversions_resolved', max_exponent => 0.5);
SELECT pg_temp.exceeds_bound('Negative control: scan every conversion', 'SELECT COUNT(factor) FROM cache__quantity_unit_conversions_resolved',
	grow => 'SELECT pg_temp.grow_conversion_cache()', measure => 'reads',
	size_query => 'SELECT COUNT(*) FROM cache__quantity_unit_conversions_resolved', min_exponent => 0.5);
SELECT * FROM pg_temp.scaling_results();

SELECT * FROM finish();
ROLLBACK;
