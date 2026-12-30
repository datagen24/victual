-- Issue #1160: legacy point callers distinguish an absent row from a stored NULL.
BEGIN;

SELECT plan(8);

INSERT INTO cache__quantity_unit_conversions_resolved (product_id, from_qu_id, to_qu_id, factor)
VALUES
	(98801, 1, 2, E' \t+2.5e-3\n'),
	(98801, 2, 1, '400'),
	(98802, 1, 2, NULL),
	(98803, 1, 2, 'unknown'),
	(98804, 1, 2, '0'),
	(98805, 1, 2, '4'),
	(98805, 1, 2, '5');

SELECT is_empty('SELECT factor FROM product_qu_factor_raw(98801, 3, 2)', 'a missing conversion returns no row');
SELECT results_eq('SELECT factor FROM product_qu_factor_raw(98802, 1, 2)', 'VALUES (NULL::TEXT)', 'a present NULL returns one row');
SELECT is((SELECT factor FROM product_qu_factor_raw(98801, 1, 2)), E' \t+2.5e-3\n', 'exponent notation and whitespace survive');
SELECT is((SELECT factor FROM product_qu_factor_raw(98801, 2, 1)), '400', 'the unit pair is directional');
SELECT is((SELECT factor FROM product_qu_factor_raw(98803, 1, 2)), 'unknown', 'the lookup preserves malformed text');
SELECT is((SELECT factor FROM product_qu_factor_raw(98804, 1, 2)), '0', 'the lookup preserves zero as text');
SELECT is((SELECT COUNT(*) FROM product_qu_factor_raw(98805, 1, 2)), 1::BIGINT, 'duplicate keys still return one point result');
SELECT ok((SELECT factor FROM product_qu_factor_raw(98805, 1, 2)) IN ('4', '5'), 'the unordered choice is one of the stored factors');

SELECT * FROM finish();
ROLLBACK;
