-- migrations/0318.pgsql.sql (issue #952, maintainer decision 2026-10-18 option A): a quantity unit
-- conversion write is refused, with SQLSTATE VQ952, when its own factor or a factor the resolver
-- evaluates through it falls outside 2^-1022..2^1022, so that the factor and its inverse are both
-- normal doubles. The API's message for the refusal is PHP, in tests/Pgsql/ConversionChainRangeTest.php.
--
-- The whole file runs in one transaction and rolls back. Each refusal runs in its own savepoint
-- (throws_ok does that), so the cases do not abort one another.

BEGIN;

SELECT plan(32);

INSERT INTO quantity_units (id, name) SELECT g, 'P40 unit ' || g FROM generate_series(94001, 94018) g;

-- Moving 13→15 exposes 13→14→15 at 2^1023. If the move also makes 16→17→18
-- out of range, the existing refusal for the new pair takes precedence.
INSERT INTO locations (id, name) VALUES (94017, 'P40 shelf');
INSERT INTO products (id, name, location_id, qu_id_purchase, qu_id_stock, qu_id_consume, qu_id_price)
VALUES (94017, 'P40 product', 94017, 94017, 94017, 94017, 94017);
INSERT INTO quantity_unit_conversions (from_qu_id, to_qu_id, factor) VALUES (94013, 94015, 1);
INSERT INTO quantity_unit_conversions (from_qu_id, to_qu_id, factor) VALUES (94014, 94015, power(2::double precision, 511));
INSERT INTO quantity_unit_conversions (from_qu_id, to_qu_id, factor) VALUES (94013, 94014, power(2::double precision, 512));
INSERT INTO quantity_unit_conversions (from_qu_id, to_qu_id, factor) VALUES (94017, 94018, power(2::double precision, 512));
CREATE TEMP TABLE conversions_before_move AS TABLE quantity_unit_conversions;
CREATE TEMP TABLE cache_before_move AS TABLE cache__quantity_unit_conversions_resolved;

SELECT throws_ok($$UPDATE quantity_unit_conversions SET from_qu_id = 94016, to_qu_id = 94017, factor = power(2::double precision, 511)
	WHERE from_qu_id = 94013 AND to_qu_id = 94015$$, 'VQ952',
	'This quantity unit conversion would make the conversion from P40 unit 94016 to P40 unit 94018 too large or too small to use: every conversion factor, including one reached through other conversions, and its inverse must be between 2^-1022 and 2^1022',
	'move: the invalid chain at the new pair is reported first');
SELECT throws_ok($$UPDATE quantity_unit_conversions SET from_qu_id = 94016, to_qu_id = 94017
	WHERE from_qu_id = 94013 AND to_qu_id = 94015$$, 'VQ952', NULL,
	'move: a valid new pair is refused when removing the old pair exposes an invalid chain');
SELECT bag_eq('SELECT * FROM quantity_unit_conversions', 'SELECT * FROM conversions_before_move',
	'move: the refused update preserves the conversions and their inverses');
SELECT bag_eq('SELECT * FROM cache__quantity_unit_conversions_resolved', 'SELECT * FROM cache_before_move',
	'move: the refused update rolls back cache changes at the new pair');

UPDATE quantity_units SET name = E'P40\\rack\r\n"small"' WHERE id = 94016;
SELECT throws_ok($$UPDATE quantity_unit_conversions SET from_qu_id = 94016, to_qu_id = 94017, factor = power(2::double precision, 511)
	WHERE from_qu_id = 94013 AND to_qu_id = 94015$$, 'VQ952',
	$$This quantity unit conversion would make the conversion from "P40\\rack\r\n\"small\"" to P40 unit 94018 too large or too small to use: every conversion factor, including one reached through other conversions, and its inverse must be between 2^-1022 and 2^1022$$,
	'move: a multiline name is quoted and escaped in the complete range refusal');

-- The product has two routes from 31 to 34. Moving 32→33 removes the shorter one.
INSERT INTO quantity_units (id, name) SELECT g, 'P40 route unit ' || g FROM generate_series(94031, 94046) g;
INSERT INTO products (id, name, location_id, qu_id_purchase, qu_id_stock, qu_id_consume, qu_id_price)
VALUES (94031, 'P40 alternate route', 94017, 94031, 94031, 94031, 94031);
INSERT INTO quantity_unit_conversions (product_id, from_qu_id, to_qu_id, factor)
SELECT 94031, a, b, 1 FROM (VALUES (94031, 94032), (94032, 94033), (94033, 94034),
	(94031, 94035), (94035, 94036), (94036, 94037), (94037, 94034)) AS edges(a, b);
CREATE TEMP VIEW alternate_route AS SELECT from_qu_id, to_qu_id, factor, path
FROM cache__quantity_unit_conversions_resolved WHERE product_id = 94031
	AND (from_qu_id, to_qu_id) IN ((94031, 94034), (94034, 94031));
SELECT bag_eq('SELECT path FROM alternate_route',
	$$VALUES ('/94031/94032/94033/94034/'::text), ('/94034/94033/94032/94031/')$$,
	'move: both product-specific directions initially use the shorter route');
UPDATE quantity_unit_conversions SET from_qu_id = 94038, to_qu_id = 94039
WHERE product_id = 94031 AND from_qu_id = 94032 AND to_qu_id = 94033;
SELECT bag_eq('SELECT from_qu_id, to_qu_id, factor, path FROM alternate_route',
	$$VALUES (94031, 94034, '1'::text, '/94031/94035/94036/94037/94034/'::text),
		(94034, 94031, '1', '/94034/94037/94036/94035/94031/')$$,
	'move: the remaining product-specific route supplies both cached factors');

-- A global chain is cached with only its endpoints. Moving the middle edge disconnects them.
INSERT INTO quantity_unit_conversions (from_qu_id, to_qu_id, factor)
VALUES (94041, 94042, 1), (94042, 94043, 1), (94043, 94044, 1);
INSERT INTO products (id, name, location_id, qu_id_purchase, qu_id_stock, qu_id_consume, qu_id_price)
VALUES (94041, 'P40 global route', 94017, 94041, 94041, 94041, 94041);
CREATE TEMP VIEW global_route AS SELECT path FROM cache__quantity_unit_conversions_resolved WHERE product_id = 94041
	AND (from_qu_id, to_qu_id) IN ((94041, 94044), (94044, 94041));
SELECT bag_eq('SELECT path FROM global_route', $$VALUES ('/94041/94044/'::text), ('/94044/94041/')$$,
	'move: both cached global directions contain only the endpoints');
UPDATE quantity_unit_conversions SET from_qu_id = 94045, to_qu_id = 94046
WHERE product_id IS NULL AND from_qu_id = 94042 AND to_qu_id = 94043;
SELECT is_empty('SELECT path FROM global_route', 'move: both global directions disappear when their middle edge moves');

UPDATE quantity_unit_conversions SET from_qu_id = 94042, to_qu_id = 94043
WHERE product_id IS NULL AND from_qu_id = 94045 AND to_qu_id = 94046;
SELECT bag_eq('SELECT path FROM global_route', $$VALUES ('/94041/94044/'::text), ('/94044/94041/')$$,
	'delete: both flattened global paths exist before the middle edge is removed');
DELETE FROM quantity_unit_conversions WHERE product_id IS NULL AND from_qu_id = 94042 AND to_qu_id = 94043;
SELECT is_empty('SELECT path FROM global_route', 'delete: disconnecting the global chain removes both cached directions');

-- Product 51 is stocked in 56. Its own edges make the global 51→55→54 route reachable.
INSERT INTO quantity_units (id, name) SELECT g, 'P40 fallback unit ' || g FROM generate_series(94051, 94056) g;
INSERT INTO quantity_unit_conversions (from_qu_id, to_qu_id, factor) VALUES (94051, 94055, 2), (94055, 94054, 2);
INSERT INTO products (id, name, location_id, qu_id_purchase, qu_id_stock, qu_id_consume, qu_id_price)
VALUES (94051, 'P40 fallback', 94017, 94056, 94056, 94056, 94056);
INSERT INTO quantity_unit_conversions (product_id, from_qu_id, to_qu_id, factor)
VALUES (94051, 94051, 94052, 1), (94051, 94052, 94053, 1), (94051, 94053, 94054, 1);
CREATE TEMP VIEW fallback_route AS SELECT path, factor FROM cache__quantity_unit_conversions_resolved
WHERE product_id = 94051 AND (from_qu_id, to_qu_id) IN ((94051, 94054), (94054, 94051));
SELECT bag_eq('SELECT * FROM fallback_route',
	$$VALUES ('/94051/94052/94053/94054/'::text, '1'::text), ('/94054/94053/94052/94051/', '1')$$,
	'delete: the product-specific chain takes precedence in both directions');
DELETE FROM quantity_unit_conversions WHERE product_id = 94051 AND from_qu_id = 94052 AND to_qu_id = 94053;
SELECT bag_eq('SELECT * FROM fallback_route',
	$$VALUES ('/94051/94054/'::text, '4'::text), ('/94054/94051/', '0.25')$$,
	'delete: removing the product-specific middle edge restores both flattened global factors');

-- The rule itself, at and just past both ends
SELECT ok(quantity_unit_conversion_factor_in_range(power(2::double precision, -1022)), '2^-1022 is in range');
SELECT ok(quantity_unit_conversion_factor_in_range(power(2::double precision, 1022)), '2^1022 is in range');
SELECT ok(NOT quantity_unit_conversion_factor_in_range(power(2::double precision, -1023)), '2^-1023 (subnormal) is not');
SELECT ok(NOT quantity_unit_conversion_factor_in_range(power(2::double precision, 1023)), '2^1023 (subnormal inverse) is not');

-- A written factor outside the range is refused before its inverse is computed
SELECT throws_ok($$INSERT INTO quantity_unit_conversions (from_qu_id, to_qu_id, factor) VALUES (94001, 94002, '5e-324')$$,
	'VQ952', NULL, 'insert: a subnormal factor, whose inverse overflows, is refused with VQ952 rather than a raw 22003');
SELECT throws_ok($$INSERT INTO quantity_unit_conversions (from_qu_id, to_qu_id, factor) VALUES (94001, 94002, power(2::double precision, 1023))$$,
	'VQ952', NULL, 'insert: a factor whose inverse is subnormal is refused');

-- Issue #952's example: B→C at 1e10, then A→B at 1e300 overflows the resolver
INSERT INTO quantity_unit_conversions (from_qu_id, to_qu_id, factor) VALUES (94004, 94005, 1e10);
SELECT throws_ok($$INSERT INTO quantity_unit_conversions (from_qu_id, to_qu_id, factor) VALUES (94003, 94004, 1e300)$$,
	'VQ952', NULL, 'insert: a chain that overflows is refused');
SELECT lives_ok($$INSERT INTO quantity_unit_conversions (from_qu_id, to_qu_id, factor) VALUES (94003, 94004, 1e290)$$,
	'insert: the same chain at 1e300 is accepted');

-- An edit is checked the same way
SELECT throws_ok($$UPDATE quantity_unit_conversions SET factor = 1e300 WHERE from_qu_id = 94003 AND to_qu_id = 94004$$,
	'VQ952', NULL, 'update: an edit that makes the chain overflow is refused');

-- The reciprocal: a chain that underflows to a subnormal, which PostgreSQL itself would store
INSERT INTO quantity_unit_conversions (from_qu_id, to_qu_id, factor) VALUES (94007, 94008, 1e-10);
SELECT throws_ok($$INSERT INTO quantity_unit_conversions (from_qu_id, to_qu_id, factor) VALUES (94006, 94007, 1e-300)$$,
	'VQ952', NULL, 'insert: a chain that underflows to a subnormal is refused');

-- A delete can let a longer path win: with A→C direct, the resolver prunes the A→B→C path, so a
-- subnormal A→B→C is never resolved; deleting A→C makes it the one resolved, which is refused
INSERT INTO quantity_unit_conversions (from_qu_id, to_qu_id, factor) VALUES (94009, 94011, 1);
INSERT INTO quantity_unit_conversions (from_qu_id, to_qu_id, factor) VALUES (94010, 94011, power(2::double precision, -600));
SELECT lives_ok($$INSERT INTO quantity_unit_conversions (from_qu_id, to_qu_id, factor) VALUES (94009, 94010, power(2::double precision, -500))$$,
	'insert: A→B is accepted while the direct A→C conversion prunes the A→B→C path');
SELECT throws_ok($$DELETE FROM quantity_unit_conversions WHERE from_qu_id = 94009 AND to_qu_id = 94011$$,
	'VQ952', NULL, 'delete: removing A→C, which would make the subnormal A→B→C path the resolved one, is refused');

-- A global pair and the same units on a product with id -1 are distinct.
INSERT INTO quantity_units (id, name) SELECT g, 'P40 move unit ' || g FROM generate_series(94021, 94024) g;
INSERT INTO locations (id, name) VALUES (94021, 'P40 move location');
INSERT INTO products (id, name, location_id, qu_id_purchase, qu_id_stock, qu_id_consume, qu_id_price)
SELECT id, 'P40 move product ' || id, 94021, 94021, 94021, 94021, 94021
FROM (VALUES (-1), (94025), (94026), (94027)) AS p(id);
INSERT INTO quantity_unit_conversions (from_qu_id, to_qu_id, factor, product_id)
VALUES (94021, 94022, 3, NULL), (94021, 94022, 2, -1), (94023, 94024, 49, 94025);

CREATE TEMP VIEW moving_pairs AS
SELECT id, product_id, from_qu_id, to_qu_id, factor FROM quantity_unit_conversions WHERE from_qu_id BETWEEN 94021 AND 94024;
CREATE TEMP TABLE expected_moves AS
SELECT id, CASE product_id WHEN -1 THEN 94026 WHEN 94025 THEN 94027 ELSE product_id END AS product_id,
	from_qu_id, to_qu_id, factor FROM moving_pairs;

SELECT lives_ok($$UPDATE quantity_unit_conversions SET product_id = 94026 WHERE product_id = -1 AND from_qu_id = 94021$$,
	'one direction can move from product -1 alongside a global conversion');
SELECT results_eq($$SELECT * FROM moving_pairs WHERE from_qu_id IN (94021, 94022) ORDER BY id$$,
	$$SELECT * FROM expected_moves WHERE from_qu_id IN (94021, 94022) ORDER BY id$$,
	'both original ids move from product -1 and the global pair keeps its ids and factors');

-- StockService moves both directions in one UPDATE. Inverting 1/49 again changes the forward double.
SELECT lives_ok($$UPDATE quantity_unit_conversions SET product_id = 94027 WHERE product_id = 94025$$,
	'the product merge moves both directions in one statement');
SELECT results_eq($$SELECT * FROM moving_pairs WHERE from_qu_id IN (94023, 94024) ORDER BY id$$,
	$$SELECT * FROM expected_moves WHERE from_qu_id IN (94023, 94024) ORDER BY id$$,
	'the bulk move preserves both ids and factors exactly');
SELECT results_eq($$SELECT product_id, from_qu_id, to_qu_id, factor::double precision FROM cache__quantity_unit_conversions_resolved
	WHERE from_qu_id IN (94023, 94024) ORDER BY from_qu_id$$,
	$$SELECT product_id, from_qu_id, to_qu_id, factor FROM expected_moves WHERE from_qu_id IN (94023, 94024) ORDER BY from_qu_id$$,
	'only the destination product caches the bulk-moved pair');

-- The first pair already has a global conversion. Give each pair a product -1
-- override, then delete one global direction and one override direction.
INSERT INTO quantity_unit_conversions (from_qu_id, to_qu_id, factor, product_id)
VALUES (94021, 94022, 2, -1), (94023, 94024, 3, NULL), (94023, 94024, 4, -1);
CREATE TEMP TABLE surviving_pairs AS SELECT * FROM moving_pairs
WHERE (from_qu_id IN (94021, 94022) AND product_id IS NOT NULL)
	OR (from_qu_id IN (94023, 94024) AND product_id IS DISTINCT FROM -1);
DELETE FROM quantity_unit_conversions
WHERE (from_qu_id = 94021 AND to_qu_id = 94022 AND product_id IS NULL)
	OR (from_qu_id = 94024 AND to_qu_id = 94023 AND product_id = -1);
SELECT results_eq('SELECT * FROM moving_pairs WHERE from_qu_id IN (94021, 94022) ORDER BY id',
	'SELECT * FROM surviving_pairs WHERE from_qu_id IN (94021, 94022) ORDER BY id',
	'deleting the global conversion removes its inverse and preserves both product directions');
SELECT results_eq('SELECT * FROM moving_pairs WHERE from_qu_id IN (94023, 94024) ORDER BY id',
	'SELECT * FROM surviving_pairs WHERE from_qu_id IN (94023, 94024) ORDER BY id',
	'deleting a product -1 inverse removes its forward row and preserves both global directions');

SELECT * FROM finish();
ROLLBACK;
