-- ADR-0072. Count calls to both product INSERT functions, including calls
-- that find every conversion in place and would leave no extra rows.
BEGIN;
SET LOCAL track_functions = 'pl';
-- Install the fixture before changing roles. Both inserts run as the application.
CREATE FUNCTION pg_temp.insert_nested_product() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
	INSERT INTO products (name, location_id, qu_id_purchase, qu_id_stock)
	VALUES ('Nested product', NEW.location_id, NEW.qu_id_consume, NEW.qu_id_stock);
	RETURN NULL;
END
$$;
CREATE TRIGGER insert_nested_product AFTER INSERT ON products
FOR EACH ROW WHEN (NEW.name = 'Outer product') EXECUTE FUNCTION pg_temp.insert_nested_product();

CREATE FUNCTION pg_temp.add_product(product_name text, purchase integer DEFAULT 99851) RETURNS integer LANGUAGE sql AS $$
	INSERT INTO products (name, location_id, qu_id_purchase, qu_id_stock, qu_id_consume, qu_id_price)
	VALUES (product_name, 99850, purchase, 99850, 99852, 99853) RETURNING id
$$;
CREATE FUNCTION pg_temp.product_insert_calls() RETURNS TABLE(defaults bigint, caches bigint) LANGUAGE sql AS $$
SELECT
	COALESCE(pg_stat_get_xact_function_calls('trg_products_default_qu_conversions_ins()'::regprocedure), 0) AS defaults,
	COALESCE(pg_stat_get_xact_function_calls('trg_products_ins()'::regprocedure), 0) AS caches
$$;
SELECT plan(20);
SET LOCAL ROLE :"app_login";

INSERT INTO locations (id, name) VALUES (99850, 'Barcode timing shelf');
INSERT INTO quantity_units (id, name) VALUES
	(99850, 'Timing stock'), (99851, 'Timing purchase'), (99852, 'Timing consume'), (99853, 'Timing price');
INSERT INTO quantity_unit_conversions (from_qu_id, to_qu_id, factor) VALUES (99851, 99850, 4);

SELECT pg_get_serial_sequence('cache__quantity_unit_conversions_resolved', 'id') AS cache_seq \gset

-- Run the same insert twice on the same graph. Rebuilding before defaults
-- copies fewer rows and advances the cache identity by a different amount.
SET CONSTRAINTS ALL DEFERRED;
SAVEPOINT ordinary;
SELECT nextval(:'cache_seq') AS cache_start \gset
SELECT pg_temp.add_product('Barcode timing comparison') AS product_id \gset
SELECT ok(defaults = 1 AND caches = 1, 'a missing marker runs both triggers once during the insert')
FROM pg_temp.product_insert_calls();
SELECT currval(:'cache_seq') - :cache_start AS ordinary_cache_writes \gset
ROLLBACK TO ordinary;

SELECT * FROM pg_temp.product_insert_calls() \gset before_
SET LOCAL victual.barcode_product_name = 'Barcode timing comparison';
SELECT nextval(:'cache_seq') AS cache_start \gset
SELECT pg_temp.add_product('Barcode timing comparison') AS product_id \gset
SELECT ok(defaults = :before_defaults AND caches = :before_caches, 'a matching insert defers both trigger calls')
FROM pg_temp.product_insert_calls();
SELECT ok(NOT EXISTS (SELECT FROM quantity_unit_conversions WHERE product_id = :product_id)
	AND NOT EXISTS (SELECT FROM cache__quantity_unit_conversions_resolved WHERE product_id = :product_id),
	'the matching insert reserves the product before any default or cache row');

SET LOCAL victual.barcode_product_name = '';
SET CONSTRAINTS products_default_qu_conversions_deferred, products_ins_deferred IMMEDIATE;
SELECT ok(defaults = :before_defaults + 1 AND caches = :before_caches + 1,
	'clearing the marker leaves both queued triggers to run once') FROM pg_temp.product_insert_calls();
SELECT is(currval(:'cache_seq') - :cache_start, :ordinary_cache_writes::bigint,
	'the deferred cache rebuild follows the defaults and uses the same identities as the ordinary insert');
SELECT results_eq(format('SELECT from_qu_id, to_qu_id, factor FROM quantity_unit_conversions
	WHERE product_id = %s ORDER BY id', :product_id), $$VALUES (99852,99850,1::float8),(99850,99852,1::float8),
	(99853,99850,1::float8),(99850,99853,1::float8)$$,
	'the existing purchase conversion survives and the missing consumption and price pairs are created in order');
SELECT results_eq(format('SELECT from_qu_id, factor::float8 FROM cache__quantity_unit_conversions_resolved
	WHERE product_id = %s AND to_qu_id = 99850 ORDER BY from_qu_id', :product_id),
	$$VALUES (99850,1::float8),(99851,4::float8),(99852,1::float8),(99853,1::float8)$$,
	'the cache contains the stock unit, existing purchase factor, consumption and separate price unit');

-- The previous host sets these two hints without selecting deferred timing.
SET LOCAL victual.barcode_conversion = 'on';
SET LOCAL victual.barcode_offer = '{"name":"Old barcode writer","purchase":99851,"stock":99850,"factor":2}';
SET CONSTRAINTS ALL DEFERRED;
SELECT * FROM pg_temp.product_insert_calls() \gset before_
SELECT pg_temp.add_product('Old barcode writer') AS old_id \gset
SELECT ok(defaults = :before_defaults + 1 AND caches = :before_caches + 1,
	'an empty marker keeps both previous-host trigger calls immediate') FROM pg_temp.product_insert_calls();
SET LOCAL victual.barcode_product_name = 'Queued barcode product';
SELECT pg_temp.add_product('Another barcode product', 99850) AS other_id \gset
SELECT ok(defaults = :before_defaults + 2 AND caches = :before_caches + 2,
	'a marker for another product leaves both triggers immediate') FROM pg_temp.product_insert_calls();
SELECT is((SELECT factor::float8 FROM cache__quantity_unit_conversions_resolved
	WHERE product_id = :other_id AND from_qu_id = 99853 AND to_qu_id = 99850), 1::float8,
	'a product with equal purchase and stock units still caches a separate price unit');

SELECT pg_temp.add_product('Queued barcode product') AS queued_id \gset
SET LOCAL victual.barcode_product_name = 'Another barcode product';
UPDATE products SET name = 'Renamed barcode product', qu_id_price = 99850 WHERE id = :queued_id;
-- The UPDATE installs the new defaults immediately. Remove them to require
-- the queued INSERT itself to recover the current consumption pair.
DELETE FROM quantity_unit_conversions WHERE product_id = :queued_id AND from_qu_id = 99852;
SELECT is_empty(format('SELECT id FROM quantity_unit_conversions WHERE product_id = %s', :queued_id),
	'the updated product has no product-specific conversions before the queued check');
SET CONSTRAINTS ALL IMMEDIATE;
SELECT ok(defaults = :before_defaults + 3 AND caches = :before_caches + 3,
	'only the queued insert adds calls when the product and marker change') FROM pg_temp.product_insert_calls();
SELECT results_eq(format('SELECT from_qu_id, to_qu_id FROM quantity_unit_conversions WHERE product_id = %s ORDER BY id', :queued_id),
	'VALUES (99852,99850),(99850,99852)', 'the queued insert checks the updated units without recreating the original price pair');

-- A lookup can cause another product insert before it clears the setting.
SET LOCAL victual.barcode_conversion = 'off';
SET LOCAL victual.barcode_offer = '';
SET LOCAL victual.barcode_product_name = 'Outer product';
SET CONSTRAINTS ALL DEFERRED;
SELECT * FROM pg_temp.product_insert_calls() \gset before_
SELECT pg_temp.add_product('Outer product') AS outer_id \gset
SELECT id AS nested_id FROM products WHERE name = 'Nested product' \gset
SELECT ok(defaults = :before_defaults + 1 AND caches = :before_caches + 1,
	'only the nested insert fires during the marked statement') FROM pg_temp.product_insert_calls();
SELECT ok(EXISTS (SELECT FROM quantity_unit_conversions WHERE product_id = :nested_id AND from_qu_id = 99852 AND to_qu_id = 99850)
	AND EXISTS (SELECT FROM cache__quantity_unit_conversions_resolved WHERE product_id = :nested_id AND from_qu_id = 99852 AND to_qu_id = 99850)
	AND NOT EXISTS (SELECT FROM quantity_unit_conversions WHERE product_id = :outer_id)
	-- The nested insert can already refresh routes shared through the stock unit.
	AND NOT EXISTS (SELECT FROM cache__quantity_unit_conversions_resolved
		WHERE product_id = :outer_id AND from_qu_id = 99853 AND to_qu_id = 99850),
	'the nested product already has its conversion and cache while the outer product waits');
SET LOCAL victual.barcode_product_name = '';
SET CONSTRAINTS ALL IMMEDIATE;
SELECT ok(defaults = :before_defaults + 2 AND caches = :before_caches + 2,
	'flushing adds only the outer calls') FROM pg_temp.product_insert_calls();
SELECT is((SELECT factor::float8 FROM cache__quantity_unit_conversions_resolved
	WHERE product_id = :outer_id AND from_qu_id = 99853 AND to_qu_id = 99850), 1::float8,
	'the outer product now has its price conversion in the cache');

-- A direct writer can leave a matched insert unchecked until transaction end.
-- The named check exposes the same range backstop inside this test transaction.
SAVEPOINT refused;
INSERT INTO quantity_units (id, name) VALUES
	(99854, 'Timing far left'), (99855, 'Timing left'), (99856, 'Timing right'), (99857, 'Timing far right');
INSERT INTO quantity_unit_conversions (from_qu_id, to_qu_id, factor)
VALUES (99854,99855,power(2::float8,511)), (99856,99857,power(2::float8,512));
SET CONSTRAINTS products_default_qu_conversions_deferred, products_ins_deferred DEFERRED;
-- This offer would rescue the original chain. It must never set the
-- factor for a different purchase unit after a direct writer edits the row.
SET LOCAL victual.barcode_product_name = 'Changed product';
INSERT INTO products (name, location_id, qu_id_purchase, qu_id_stock, qu_id_consume, qu_id_price)
VALUES ('Changed product', 99850, 99855, 99856, 99856, 99856) RETURNING id AS changed_id \gset
UPDATE products SET qu_id_purchase = 99853 WHERE id = :changed_id;
DELETE FROM quantity_unit_conversions WHERE product_id = :changed_id AND from_qu_id = 99853;
SET LOCAL victual.barcode_conversion = 'on';
SET LOCAL victual.barcode_offer = '{"name":"Changed product","purchase":99855,"stock":99856,"factor":0.5}';
SET CONSTRAINTS products_default_qu_conversions_deferred, products_ins_deferred IMMEDIATE;
SELECT is((SELECT factor FROM quantity_unit_conversions
	WHERE product_id = :changed_id AND from_qu_id = 99853 AND to_qu_id = 99856), 1::float8,
	'the original offer cannot leak to a different purchase pair');

SET LOCAL victual.barcode_conversion = 'off';
SET LOCAL victual.barcode_offer = '';
SET CONSTRAINTS products_default_qu_conversions_deferred, products_ins_deferred DEFERRED;
SET LOCAL victual.barcode_product_name = 'Refused barcode product';
INSERT INTO products (name, location_id, qu_id_purchase, qu_id_stock)
VALUES ('Refused barcode product', 99850, 99855, 99856);
SET LOCAL victual.barcode_product_name = '';
SELECT throws_ok('SET CONSTRAINTS products_default_qu_conversions_deferred, products_ins_deferred IMMEDIATE',
	'VQ952', NULL, 'clearing the marker cannot suppress the range backstop');
ROLLBACK TO refused;
SELECT is_empty($$SELECT id FROM products WHERE name = 'Refused barcode product'$$,
	'rolling back the refused insert releases its product name');

SELECT * FROM finish();
ROLLBACK;
