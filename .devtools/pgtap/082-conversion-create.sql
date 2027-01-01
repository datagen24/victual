-- @runs-as: application
BEGIN;
SELECT plan(47);

SELECT ok(NOT prosecdef AND provolatile = 'v' AND NOT proisstrict AND NOT proretset
	AND prorettype = 'victual_auth.domain_result'::regtype, 'conversion creation returns one invoker result')
FROM pg_proc WHERE oid = 'public.create_quantity_unit_conversion(integer,integer,double precision,integer)'::regprocedure;
SELECT ok(NOT prosecdef AND provolatile = 'v'
	AND NOT has_function_privilege(:'second_login', oid, 'EXECUTE'),
	'only authorized callers can take conversion insert locks through the volatile invoker')
FROM pg_proc WHERE oid = 'public.lock_conversion_insert_paths(integer,integer)'::regprocedure;
SELECT ok(NOT has_function_privilege(:'second_login', 'public.create_quantity_unit_conversion'::regproc, 'EXECUTE')
	AND NOT has_function_privilege(:'second_login', 'public.assert_conversion_insert_unique'::regproc, 'EXECUTE'),
	'an unrelated login cannot execute the conversion operations');

SELECT is((SELECT count(*) FROM pg_proc
	WHERE oid IN ('public.conversion_insert_units'::regproc, 'public.check_conversion_ranges'::regproc, 'public.conversion_create_refusal'::regproc)
		AND NOT prosecdef AND NOT has_function_privilege(:'second_login', oid, 'EXECUTE')), 3::bigint,
	'all preflight helpers are invokers closed to an unrelated login');

INSERT INTO locations (name) VALUES ('conversion creation shelf') RETURNING id AS location_id \gset
INSERT INTO quantity_units (name) VALUES ('conversion creation source') RETURNING id AS source_id \gset
INSERT INTO quantity_units (name) VALUES ('conversion creation target') RETURNING id AS target_id \gset
INSERT INTO quantity_units (name) VALUES ('conversion creation third unit') RETURNING id AS third_id \gset
INSERT INTO quantity_units (name) VALUES ('conversion creation fourth unit') RETURNING id AS fourth_id \gset
INSERT INTO products (name, location_id, qu_id_purchase, qu_id_stock, qu_id_consume, qu_id_price)
VALUES ('conversion creation product', :location_id, :target_id, :target_id, :target_id, :target_id) RETURNING id AS product_id \gset

SAVEPOINT barcode_cases;
SELECT ok(NOT prosecdef AND provolatile = 'v'
	AND NOT has_function_privilege(:'second_login', oid, 'EXECUTE'),
	'only authorized callers can lock a pending conversion graph')
FROM pg_proc WHERE oid = 'public.lock_conversion_creation_paths'::regproc;

-- The default trigger can join two disconnected components before the
-- barcode factor is applied. Lock all four units, including the price.
SET LOCAL victual.barcode_conversion = 'on';
INSERT INTO products (name, location_id, qu_id_purchase, qu_id_stock, qu_id_consume, qu_id_price)
VALUES ('lookup product', :location_id, :source_id, :target_id, :third_id, :fourth_id) RETURNING id AS lookup_id \gset
SELECT is((SELECT count(*) FROM pg_locks WHERE pid = pg_backend_pid()
	AND locktype = 'advisory' AND classid = 1181 AND objsubid = 2 AND granted
	AND objid IN (:source_id, :target_id, :third_id, :fourth_id)), 4::bigint, 'all four unit locks survive the product insert');
SELECT is((SELECT count(*) FROM quantity_unit_conversions WHERE product_id = :lookup_id AND factor = 1),
	6::bigint, 'the three default pairs and their inverses are present');
SELECT is((SELECT ok FROM public.update_conversion_factor((SELECT id FROM quantity_unit_conversions
	WHERE product_id = :lookup_id AND from_qu_id = :source_id AND to_qu_id = :target_id), 3)),
	true, 'the barcode edit reuses the locks from product creation');
ROLLBACK TO barcode_cases;

SELECT is((SELECT count(*) FROM pg_proc
	WHERE oid IN ('public.barcode_defaults_fit'::regproc, 'public.resolve_conversion_with_defaults'::regproc)
		AND NOT prosecdef AND provolatile = 's' AND NOT has_function_privilege(:'second_login', oid, 'EXECUTE')),
	2::bigint, 'both barcode projections are stable invokers closed to an unrelated login');

SAVEPOINT later_default;
INSERT INTO quantity_units (name) VALUES ('outside A') RETURNING id AS outside_a \gset
INSERT INTO quantity_units (name) VALUES ('outside B') RETURNING id AS outside_b \gset
INSERT INTO quantity_unit_conversions (from_qu_id, to_qu_id, factor)
VALUES (:outside_a, :source_id, power(2::float8, 511)), (:third_id, :outside_b, power(2::float8, 512));
SELECT pg_get_serial_sequence('public.quantity_unit_conversions', 'id') AS lookup_seq \gset
-- The inverse consumes one ID. The occupied ID is then just beyond the
-- four IDs for the purchase and consume pairs.
INSERT INTO quantity_units (name) VALUES ('unrelated A') RETURNING id AS unrelated_a \gset
INSERT INTO quantity_units (name) VALUES ('unrelated B') RETURNING id AS unrelated_b \gset
INSERT INTO quantity_unit_conversions (id, from_qu_id, to_qu_id, factor)
VALUES (currval(:'lookup_seq') + 6, :unrelated_a, :unrelated_b, 2) RETURNING id AS occupied \gset
SET LOCAL victual.barcode_conversion = 'on';
SELECT set_config('victual.barcode_offer', json_build_object('name', 'lookup refused', 'purchase', :source_id,
	'stock', :target_id, 'factor', '0.75')::text, true) IS NOT NULL AS configured \gset
SELECT throws_ok(format('INSERT INTO products (name, location_id, qu_id_purchase, qu_id_stock, qu_id_consume)
	VALUES (%L,%s,%s,%s,%s)', 'lookup refused', :location_id, :source_id, :target_id, :third_id),
	'VQ952', NULL, 'a refused consume pair does not replay the purchase pair and collide with an unrelated ID');
SELECT is(currval(:'lookup_seq'), :occupied::bigint - 1, 'only the two original pairs took IDs');
ROLLBACK TO later_default;

SAVEPOINT temporary_pair;
INSERT INTO quantity_units (name) VALUES ('lookup source') RETURNING id AS x_id \gset
INSERT INTO quantity_units (name) VALUES ('lookup end') RETURNING id AS y_id \gset
INSERT INTO quantity_unit_conversions (from_qu_id, to_qu_id, factor)
VALUES (:x_id, :source_id, power(2::float8, 511)), (:target_id, :y_id, power(2::float8, 512));
SET LOCAL victual.barcode_conversion = 'on';
SELECT set_config('victual.barcode_offer', json_build_object('name', 'lookup accepted', 'purchase', :source_id,
	'stock', :target_id, 'factor', '0.5')::text, true) IS NOT NULL AS configured \gset
SELECT throws_ok(format('INSERT INTO products (name, location_id, qu_id_purchase, qu_id_stock) VALUES (%L,%s,%s,%s)',
	'another product', :location_id, :source_id, :target_id), 'VQ952', NULL, 'a different product cannot use the lookup factor');
SAVEPOINT late_price;
INSERT INTO quantity_units (name) VALUES ('price end') RETURNING id AS end_id \gset
INSERT INTO quantity_unit_conversions (from_qu_id, to_qu_id, factor)
VALUES (:fourth_id, :end_id, power(2::float8, -513));
INSERT INTO quantity_units (name) VALUES ('unrelated A') RETURNING id AS unrelated_a \gset
INSERT INTO quantity_units (name) VALUES ('unrelated B') RETURNING id AS unrelated_b \gset
INSERT INTO quantity_unit_conversions (id, from_qu_id, to_qu_id, factor)
VALUES (currval(:'lookup_seq') + 4, :unrelated_a, :unrelated_b, 2) RETURNING id AS occupied \gset
SELECT throws_ok(format('INSERT INTO products (name, location_id, qu_id_purchase, qu_id_stock, qu_id_consume, qu_id_price)
	VALUES (%L,%s,%s,%s,%s,%s)', 'lookup accepted', :location_id, :source_id, :target_id, :third_id, :fourth_id),
	'VQ952', NULL, 'an invalid price pair preserves the purchase refusal even with the next consume ID occupied');
SELECT is(currval(:'lookup_seq'), :occupied::bigint - 1, 'only the original purchase pair took IDs');
ROLLBACK TO late_price;

INSERT INTO products (name, location_id, qu_id_purchase, qu_id_stock)
VALUES ('lookup accepted', :location_id, :source_id, :target_id) RETURNING id AS accepted_id \gset
SELECT results_eq(format('SELECT from_qu_id, to_qu_id, factor FROM quantity_unit_conversions WHERE product_id = %s ORDER BY id', :accepted_id),
	format('VALUES (%s,%s,0.5::double precision),(%s,%s,2::double precision)', :source_id, :target_id, :target_id, :source_id),
	'the purchase pair uses the offered factor when the temporary factor is out of range');
SELECT is((SELECT factor::double precision FROM cache__quantity_unit_conversions_resolved
	WHERE product_id = :accepted_id AND from_qu_id = :x_id AND to_qu_id = :y_id),
	power(2::float8, 1022), 'the cached chain reaches the inclusive limit');
ROLLBACK TO temporary_pair;

SELECT to_jsonb(public.create_quantity_unit_conversion(:source_id, :target_id, 4, NULL)) AS created \gset
SELECT is(:'created'::jsonb, jsonb_build_object('ok', true, 'code', NULL, 'context', '{}'::jsonb, 'payload',
	(SELECT id FROM quantity_unit_conversions WHERE from_qu_id = :source_id AND to_qu_id = :target_id AND product_id IS NULL)),
	'creation returns the submitted row id');
SELECT results_eq(format('SELECT from_qu_id, to_qu_id, factor FROM quantity_unit_conversions
	WHERE from_qu_id IN (%s, %s) AND product_id IS NULL ORDER BY id', :source_id, :target_id),
	format('VALUES (%s, %s, 4::double precision), (%s, %s, 0.25::double precision)', :source_id, :target_id, :target_id, :source_id),
	'the trigger inserts the inverse after the submitted conversion');
SELECT results_eq(format('SELECT from_qu_id, to_qu_id, factor::double precision FROM cache__quantity_unit_conversions_resolved
	WHERE product_id = %s AND from_qu_id <> to_qu_id ORDER BY from_qu_id', :product_id),
	format('VALUES (%s, %s, 4::double precision), (%s, %s, 0.25::double precision)', :source_id, :target_id, :target_id, :source_id),
	'the product cache contains both directions');

-- A BY DEFAULT identity permits explicit ids. The inverse consumes the next
-- sequence value, so the following generated id collides with the explicit one.
SELECT pg_get_serial_sequence('public.quantity_unit_conversions', 'id') AS conversion_seq \gset
INSERT INTO quantity_unit_conversions (id, from_qu_id, to_qu_id, factor, product_id)
VALUES (currval(:'conversion_seq') + 2, :third_id, :fourth_id, 2, :product_id) RETURNING id AS collision_id \gset

CREATE TEMP VIEW conversion_create_state AS SELECT jsonb_build_object(
	'conversions', (SELECT jsonb_agg(to_jsonb(c) ORDER BY id) FROM quantity_unit_conversions c),
	'cache', (SELECT jsonb_agg(to_jsonb(c) ORDER BY id) FROM cache__quantity_unit_conversions_resolved c)
) AS state;
SELECT state AS before_refusals FROM conversion_create_state \gset
SELECT throws_ok(format('SELECT public.create_quantity_unit_conversion(%s, %s, %L, NULL)', :source_id, :third_id, '1e308'),
	'23505', NULL, 'a generated id collision precedes the own-factor refusal');
SELECT is(currval(:'conversion_seq'), :collision_id::bigint, 'the collision consumes only its candidate id');
SELECT results_eq(format('SELECT * FROM public.create_quantity_unit_conversion(%s, %s, %L, NULL)', :source_id, :third_id, '2.225073858507201e-308'),
	$$VALUES (false, 'VQ954'::text, '{}'::jsonb, NULL::jsonb)$$, 'a subnormal factor returns VQ954 with empty context and SQL NULL payload');
SELECT is(currval(:'conversion_seq'), :collision_id::bigint + 1, 'the own-factor refusal consumes one candidate id');
SELECT results_eq(format('SELECT * FROM public.create_quantity_unit_conversion(%s, %s, %L, %s)', :source_id, :third_id, '1e308', :product_id),
	$$VALUES (false, 'VQ954'::text, '{}'::jsonb, NULL::jsonb)$$, 'a product-specific factor with a subnormal inverse returns VQ954');

SELECT throws_ok(format('SELECT public.create_quantity_unit_conversion(%s, %s, %L, 0)', :source_id, :target_id, '1e308'),
	'P0001', 'QU conversion already exists', 'product zero duplicates a global conversion before the range check');
SELECT throws_ok(format('INSERT INTO quantity_unit_conversions (from_qu_id, to_qu_id, factor, product_id)
	VALUES (%s, %s, %L, %s)', :third_id, :fourth_id, '1e308', :product_id),
	'P0001', 'QU conversion already exists', 'a direct insert retains the duplicate trigger and its precedence');
SELECT throws_ok(format('SELECT public.create_quantity_unit_conversion(NULL, %s, %L, NULL)', :target_id, '1e308'),
	'23502', NULL, 'a null source fails before the range check');
SELECT throws_ok(format('SELECT public.create_quantity_unit_conversion(%s, NULL, %L, NULL)', :source_id, '1e308'),
	'23502', NULL, 'a null target fails before the range check');
SELECT throws_ok(format('SELECT public.create_quantity_unit_conversion(%s, %s, NULL, NULL)', :source_id, :third_id),
	'23502', NULL, 'a null factor reaches NOT NULL');
SELECT throws_ok(format('SELECT public.create_quantity_unit_conversion(%s, %s, 0, NULL)', :source_id, :third_id),
	'23514', NULL, 'zero reaches the positive factor check');
SELECT throws_ok(format('SELECT public.create_quantity_unit_conversion(%s, %s, -1, NULL)', :source_id, :third_id),
	'23514', NULL, 'a negative factor reaches the positive factor check');
SELECT throws_ok(format('SELECT public.create_quantity_unit_conversion(%s, %s, %L, NULL)', :source_id, :third_id, 'NaN'),
	'23514', NULL, 'NaN reaches the positive finite factor check');
SELECT throws_ok(format('SELECT public.create_quantity_unit_conversion(%s, %s, %L, NULL)', :source_id, :third_id, 'Infinity'),
	'23514', NULL, 'infinity reaches the positive finite factor check');
SELECT throws_ok(format('SELECT public.create_quantity_unit_conversion(%s, %s, %L, NULL)', :source_id, :third_id, 'heavy'),
	'22P02', NULL, 'malformed text fails the cast');
SELECT throws_ok(format('INSERT INTO quantity_unit_conversions (from_qu_id, to_qu_id, factor) VALUES (%s, %s, %L)',
	:source_id, :third_id, '1e308'), 'VQ952', NULL, 'a direct insert retains the native own-factor backstop');
SELECT throws_ok(format('INSERT INTO quantity_unit_conversions (from_qu_id, to_qu_id, factor) VALUES (%s, %s, %L)',
	:target_id, :third_id, '4e307'), 'VQ952', NULL, 'direct SQL retains the native chain backstop');
-- Four times 1.5e307 is outside the bound. Extending through the
-- fourth unit at factor two remains finite, so the named error wins.
SELECT results_eq(format('SELECT * FROM public.create_quantity_unit_conversion(%s, %s, %L, NULL)', :target_id, :third_id, '1.5e307'),
	$$VALUES (false, 'VQ952'::text, '{"from_unit":"conversion creation source","to_unit":"conversion creation third unit"}'::jsonb, NULL::jsonb)$$,
	'the named global refusal precedes the product refusal');
SELECT results_eq(format('SELECT * FROM public.create_quantity_unit_conversion(%s, %s, %L, %s)', :target_id, :third_id, '1.5e307', :product_id),
	format($$VALUES (false, 'VQ953'::text, jsonb_build_object('from_unit', 'conversion creation source',
		'to_unit', 'conversion creation third unit', 'product_id', %s), NULL::jsonb)$$, :product_id),
	'a proposed product edge identifies the affected product and both units');
SELECT results_eq(format('SELECT * FROM public.create_quantity_unit_conversion(%s, %s, power(2::float8, 1022), NULL)', :target_id, :third_id),
	$$VALUES (false, 'VQ955'::text, '{}'::jsonb, NULL::jsonb)$$, 'an arithmetic overflow precedes the named refusal');
SELECT throws_ok(format('SELECT public.create_quantity_unit_conversion(%s, %s, 1, NULL)', :source_id, :source_id),
	'P0001', 'QU conversion already exists', 'a self-edge still reaches the inverse duplicate check');
SELECT throws_ok(format('SELECT public.create_quantity_unit_conversion(%s, %s, 1, NULL)', :target_id, :source_id),
	'P0001', 'QU conversion already exists', 'the existing inverse wins before projection');

-- Force a collision first on the forward id and then on the generated inverse id.
SAVEPOINT stale_sequence;
SELECT currval(:'conversion_seq') AS last_used \gset
INSERT INTO quantity_unit_conversions (id, from_qu_id, to_qu_id, factor, product_id)
VALUES (:last_used + 2, :source_id, :fourth_id, 1, :product_id);
SELECT throws_ok(format('SELECT public.create_quantity_unit_conversion(%s, %s, %L, NULL)', :target_id, :third_id, '4e307'),
	'23505', NULL, 'a forward id collision precedes a named refusal');
ROLLBACK TO stale_sequence;
SELECT currval(:'conversion_seq') AS last_used \gset
INSERT INTO quantity_unit_conversions (id, from_qu_id, to_qu_id, factor, product_id)
VALUES (:last_used + 3, :source_id, :fourth_id, 1, :product_id);
SELECT throws_ok(format('SELECT public.create_quantity_unit_conversion(%s, %s, %L, NULL)', :target_id, :third_id, '4e307'),
	'23505', NULL, 'a generated inverse id collision precedes a named refusal');
SELECT is(currval(:'conversion_seq'), :last_used::bigint + 3, 'the collision consumed both ids in order');
ROLLBACK TO stale_sequence;
SELECT is(state, :'before_refusals'::jsonb, 'all conversion and cache rows survive the refusals unchanged') FROM conversion_create_state;

-- A pair moved into a proposed chain must serialize with its creator.
INSERT INTO quantity_units (name) VALUES ('conversion move source') RETURNING id AS new_source \gset
INSERT INTO quantity_units (name) VALUES ('conversion move target') RETURNING id AS new_target \gset
CREATE TEMP VIEW move_locks AS
SELECT objid::integer AS unit FROM pg_locks
WHERE pid = pg_backend_pid() AND granted AND locktype = 'advisory' AND mode = 'ExclusiveLock'
	AND classid = 1181 AND objsubid = 2 AND objid IN (:new_source, :new_target);
SELECT is_empty('SELECT unit FROM move_locks', 'the new endpoints have no insert locks');
UPDATE quantity_unit_conversions SET from_qu_id = :new_source, to_qu_id = :new_target
WHERE from_qu_id = :source_id AND to_qu_id = :target_id AND product_id IS NULL;
SELECT results_eq('SELECT unit FROM move_locks ORDER BY unit', format('VALUES (%s), (%s)', :new_source, :new_target),
	'the update holds both destination locks through commit');

SELECT * FROM finish();
ROLLBACK;
