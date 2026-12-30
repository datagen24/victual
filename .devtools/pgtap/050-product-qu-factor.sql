-- Issue #1160: the cache's TEXT factor is converted to the same double precision as in 0316.
BEGIN;

SELECT plan(11);

INSERT INTO cache__quantity_unit_conversions_resolved (product_id, from_qu_id, to_qu_id, factor)
VALUES
	(98001, 1, 2, '0.25'),
	(98001, 2, 1, '4'),
	(98001, 2, 2, '1'),
	(98002, 1, 2, '10'),
	(98003, 1, 2, E' \t+2.5e-3\n'),
	(98004, 1, 2, NULL),
	(98005, 1, 2, 'unknown'),
	(98006, 1, 2, '0x1p0'),
	(98007, 1, 2, '1e400'),
	(98008, 1, 2, '0');

SELECT is(product_qu_factor(98001, 1, 2), 0.25::DOUBLE PRECISION, 'fractional factor is a double');
SELECT is(product_qu_factor(98001, 2, 1), 4::DOUBLE PRECISION, 'direction selects the inverse row');
SELECT is(product_qu_factor(98001, 2, 2), 1::DOUBLE PRECISION, 'identity uses the resolved row');
SELECT is(product_qu_factor(98002, 1, 2), 10::DOUBLE PRECISION, 'product selects its own factor for the same pair');
SELECT is(product_qu_factor(98001, 3, 2), NULL::DOUBLE PRECISION, 'a missing factor is NULL');
SELECT is(product_qu_factor(98003, 1, 2), 0.0025::DOUBLE PRECISION, 'scientific notation with whitespace casts to a double');
SELECT is(product_qu_factor(98004, 1, 2), NULL::DOUBLE PRECISION, 'a stored NULL is NULL');
SELECT is(product_qu_factor(98005, 1, 2), NULL::DOUBLE PRECISION, 'malformed imported text has no usable factor');
SELECT is(product_qu_factor(98006, 1, 2), NULL::DOUBLE PRECISION, 'hexadecimal text is not a decimal factor');
SELECT is(product_qu_factor(98007, 1, 2), NULL::DOUBLE PRECISION, 'overflowing imported text has no usable factor');
SELECT is(product_qu_factor(98008, 1, 2), 0::DOUBLE PRECISION, 'a zero factor stays zero for the caller to handle');

SELECT * FROM finish();
ROLLBACK;
