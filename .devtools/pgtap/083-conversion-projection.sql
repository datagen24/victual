-- @runs-as: application
BEGIN;
SELECT plan(26);

SELECT results_eq($$SELECT attname::text COLLATE "default", format_type(atttypid, atttypmod)
	FROM pg_attribute WHERE attrelid = 'public.quantity_unit_conversions_resolved'::regclass
	AND attnum > 0 AND NOT attisdropped ORDER BY attnum$$,
	$$VALUES ('id', 'integer'), ('product_id', 'integer'), ('from_qu_id', 'integer'),
	('from_qu_name', 'text'), ('from_qu_name_plural', 'text'), ('to_qu_id', 'integer'),
	('to_qu_name', 'text'), ('to_qu_name_plural', 'text'), ('factor', 'double precision'), ('path', 'text')$$,
	'the resolved view keeps its ordered column names and types');
SELECT ok(NOT has_table_privilege(:'second_login', 'public.quantity_unit_conversions_resolved', 'SELECT'),
	'an unrelated login cannot read the resolver view');
SELECT ok(NOT prosecdef AND provolatile = 's' AND NOT proisstrict AND proretset,
	'the resolver is a stable invoker function that accepts a null exclusion array')
FROM pg_proc WHERE oid = 'public.resolve_quantity_unit_conversions(integer[])'::regprocedure;
SELECT ok(NOT has_function_privilege(:'second_login', 'public.resolve_quantity_unit_conversions(integer[])', 'EXECUTE'),
	'an unrelated login cannot execute the resolver');
SELECT ok(NOT prosecdef AND provolatile = 's' AND NOT proisstrict AND proretset,
	'the graph projection is a stable invoker function with optional exclusions and an optional pair')
FROM pg_proc WHERE oid = 'public.resolve_conversion_graph(integer[],integer,integer,double precision,integer)'::regprocedure;
SELECT ok(NOT has_function_privilege(:'second_login', 'public.resolve_conversion_graph'::regproc, 'EXECUTE'),
	'an unrelated login cannot execute the graph projection');

INSERT INTO locations (name) VALUES ('projection shelf') RETURNING id AS shelf \gset
INSERT INTO quantity_units (id, name, name_plural) VALUES
	(98301, 'projection A', NULL), (98302, 'projection B', NULL),
	(98303, 'projection C', NULL), (98304, 'projection D', 'projection Ds'),
	(98305, 'projection E', NULL);
INSERT INTO products (id, name, location_id, qu_id_stock, qu_id_purchase, qu_id_consume, qu_id_price) VALUES
	(98301, 'projection override', :shelf, 98301, 98301, 98301, 98301),
	(98302, 'projection global', :shelf, 98301, 98301, 98301, 98301);

-- The same three edges exist globally and on product 98301. Product paths
-- retain the middle units. The global closure exposes only its endpoints.
INSERT INTO quantity_unit_conversions (from_qu_id, to_qu_id, factor, product_id) VALUES
	(98301, 98302, 2, NULL), (98302, 98303, 2, NULL), (98303, 98304, 2, NULL),
	(98301, 98302, 4, 98301), (98302, 98303, 2, 98301), (98303, 98304, 4, 98301);

CREATE TEMP VIEW endpoint_routes AS SELECT * FROM public.quantity_unit_conversions_resolved
WHERE product_id IN (98301, 98302) AND (from_qu_id, to_qu_id) IN ((98301, 98304), (98304, 98301));
SELECT bag_eq('SELECT product_id, factor, path FROM endpoint_routes',
	$$VALUES (98301, 32::float8, '/98301/98302/98303/98304/'), (98301, 0.03125, '/98304/98303/98302/98301/'),
	(98302, 8, '/98301/98304/'), (98302, 0.125, '/98304/98301/')$$,
	'both directions use the product chain when present and the flattened global chain otherwise');
SELECT results_eq('SELECT id, from_qu_name, from_qu_name_plural, to_qu_name, to_qu_name_plural
	FROM endpoint_routes WHERE product_id = 98301 AND from_qu_id = 98301',
	$$VALUES (-1, 'projection A'::text, NULL::text, 'projection D'::text, 'projection Ds'::text)$$,
	'the view returns the dummy id and both unit names, including a missing plural');
SELECT bag_eq('SELECT product_id, from_qu_id, to_qu_id, factor, path FROM endpoint_routes',
	$$SELECT product_id, from_qu_id, to_qu_id, factor::float8, path FROM cache__quantity_unit_conversions_resolved
	WHERE product_id IN (98301, 98302) AND (from_qu_id, to_qu_id) IN ((98301, 98304), (98304, 98301))$$,
	'the cache contains the same factors and paths at both ends of each chain');

-- Save every column and row of the actual view before rolling each DELETE back.
CREATE TEMP VIEW resolver_snapshot AS SELECT jsonb_agg(to_jsonb(r) ORDER BY product_id, from_qu_id, to_qu_id) AS rows
FROM public.quantity_unit_conversions_resolved r;
SELECT rows AS original FROM resolver_snapshot \gset

CREATE FUNCTION pg_temp.projected_rows(excluded integer[]) RETURNS jsonb LANGUAGE sql STABLE AS $$
	SELECT jsonb_agg(to_jsonb(r) ORDER BY product_id, from_qu_id, to_qu_id)
	FROM public.resolve_quantity_unit_conversions(excluded) r;
$$;
SELECT is(pg_temp.projected_rows(NULL), :'original'::jsonb, 'a null exclusion array resolves the complete graph');
SELECT is(pg_temp.projected_rows('{}'), :'original'::jsonb, 'an empty exclusion array resolves the complete graph');

SELECT array_agg(id) FILTER (WHERE product_id IS NULL) AS global_ids,
	array_agg(id) FILTER (WHERE product_id = 98301) AS product_ids
FROM quantity_unit_conversions WHERE (from_qu_id, to_qu_id) IN ((98302, 98303), (98303, 98302)) \gset
SELECT pg_temp.projected_rows(:'global_ids') AS projected_global_cut,
	pg_temp.projected_rows(:'product_ids') AS projected_product_cut \gset

SAVEPOINT global_cut;
DELETE FROM quantity_unit_conversions WHERE product_id IS NULL AND from_qu_id = 98302 AND to_qu_id = 98303;
SELECT rows AS after_global_cut FROM resolver_snapshot \gset
ROLLBACK TO global_cut;

SAVEPOINT product_cut;
DELETE FROM quantity_unit_conversions WHERE product_id = 98301 AND from_qu_id = 98303 AND to_qu_id = 98302;
SELECT rows AS after_product_cut FROM resolver_snapshot \gset
ROLLBACK TO product_cut;

SELECT is(:'projected_global_cut'::jsonb, :'after_global_cut'::jsonb,
	'excluding the global pair predicts every resolved row after deleting the forward conversion');
SELECT is(:'projected_product_cut'::jsonb, :'after_product_cut'::jsonb,
	'excluding the product pair predicts every resolved row after deleting the inverse conversion');
SELECT is(rows, :'original'::jsonb, 'rolling back each deletion restores the complete view') FROM resolver_snapshot;
SELECT bag_eq(format($$SELECT product_id, factor, path FROM jsonb_populate_recordset(NULL::public.quantity_unit_conversions_resolved, %L) r
	WHERE product_id IN (98301, 98302) AND (from_qu_id, to_qu_id) IN ((98301, 98304), (98304, 98301))$$, :'after_global_cut'),
	$$VALUES (98301, 32::float8, '/98301/98302/98303/98304/'), (98301, 0.03125, '/98304/98303/98302/98301/')$$,
	'deleting the global middle edge disconnects both global routes and keeps the product routes');
SELECT bag_eq(format($$SELECT product_id, factor, path FROM jsonb_populate_recordset(NULL::public.quantity_unit_conversions_resolved, %L) r
	WHERE product_id IN (98301, 98302) AND (from_qu_id, to_qu_id) IN ((98301, 98304), (98304, 98301))$$, :'after_product_cut'),
	$$VALUES (98301, 8::float8, '/98301/98304/'), (98301, 0.125, '/98304/98301/'),
	(98302, 8, '/98301/98304/'), (98302, 0.125, '/98304/98301/')$$,
	'deleting the inverse product edge selects the global alternative in both directions');

CREATE TEMP VIEW added_routes AS
SELECT product_id, from_qu_id, to_qu_id, factor, path FROM public.quantity_unit_conversions_resolved
WHERE product_id IN (98301, 98302) AND (from_qu_id, to_qu_id) IN ((98301, 98305), (98305, 98301));
SELECT is_empty('SELECT * FROM added_routes', 'neither product can reach the new unit before insertion');

CREATE FUNCTION pg_temp.projected_insert(excluded integer[], added_product integer) RETURNS jsonb LANGUAGE sql STABLE AS $$
	SELECT jsonb_agg(to_jsonb(r) ORDER BY product_id, from_qu_id, to_qu_id)
	FROM public.resolve_conversion_graph(excluded, 98304, 98305, 1.5, added_product) r;
$$;

SAVEPOINT global_insert;
INSERT INTO quantity_unit_conversions (from_qu_id, to_qu_id, factor, product_id) VALUES (98304, 98305, 1.5, NULL);
SELECT rows AS after_global_insert FROM resolver_snapshot \gset
SELECT bag_eq('SELECT * FROM added_routes WHERE product_id = 98302',
	$$VALUES (98302, 98301, 98305, 12::float8, '/98301/98305/'), (98302, 98305, 98301, 1 / 12::float8, '/98305/98301/')$$,
	'a global insertion extends the global chain in both directions');
ROLLBACK TO global_insert;
SELECT is(pg_temp.projected_insert(NULL, NULL), :'after_global_insert'::jsonb,
	'adding the global pair predicts every resolved row after a global insertion');

SAVEPOINT product_insert;
INSERT INTO quantity_unit_conversions (from_qu_id, to_qu_id, factor, product_id) VALUES (98304, 98305, 1.5, 98301);
SELECT rows AS after_product_insert FROM resolver_snapshot \gset
SELECT bag_eq('SELECT * FROM added_routes',
	$$VALUES (98301, 98301, 98305, 48::float8, '/98301/98302/98303/98304/98305/'),
	(98301, 98305, 98301, 1 / 48::float8, '/98305/98304/98303/98302/98301/')$$,
	'a product insertion extends only its own chain and includes the reciprocal factor');
SELECT array_agg(id) AS added_ids FROM quantity_unit_conversions WHERE product_id = 98301
	AND (from_qu_id, to_qu_id) IN ((98304, 98305), (98305, 98304)) \gset
SELECT is(pg_temp.projected_insert(:'added_ids', NULL), :'after_global_insert'::jsonb,
	'excluding the stored product pair and adding a global pair resolves the global insertion');
ROLLBACK TO product_insert;
SELECT is(pg_temp.projected_insert('{}', 98301), :'after_product_insert'::jsonb,
	'adding the product pair predicts every resolved row after a product insertion');
SELECT is(rows, :'original'::jsonb, 'rolling back the insertions restores the complete view') FROM resolver_snapshot;

-- An opaque set-returning function would materialize every row before applying
-- the caller's product filter. Check that each plan exposes the recursion.
CREATE FUNCTION pg_temp.plan_shows_recursion(statement text) RETURNS boolean LANGUAGE plpgsql AS $$
DECLARE
	query_plan jsonb;
BEGIN
	EXECUTE 'EXPLAIN (FORMAT JSON) ' || statement INTO query_plan;
	RETURN query_plan @? '$.** ? (@."Node Type" == "Recursive Union")';
END;
$$;
SELECT ok(pg_temp.plan_shows_recursion('SELECT factor FROM public.quantity_unit_conversions_resolved WHERE product_id = 98301'),
	'the live view exposes the resolver plan to a filtered read');
SELECT ok(pg_temp.plan_shows_recursion(format(
	'SELECT factor FROM public.resolve_quantity_unit_conversions(%L) WHERE product_id = 98301', :'product_ids')),
	'the resolver also inlines when conversion ids are excluded');
SELECT ok(pg_temp.plan_shows_recursion(
	'SELECT factor FROM public.resolve_conversion_graph(NULL, 98304, 98305, 1.5, 98301) WHERE product_id = 98301'),
	'the graph projection also inlines when adding a proposed pair');

SELECT * FROM finish();
ROLLBACK;
