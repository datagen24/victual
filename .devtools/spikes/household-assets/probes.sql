-- Probes for the household asset spike. Each probe prints PASS or raises.
\set ON_ERROR_STOP on
SET client_min_messages = warning;

CREATE FUNCTION expect_sqlstate(p_sql text, p_state text) RETURNS void LANGUAGE plpgsql AS $$
BEGIN
	EXECUTE p_sql;
	RAISE EXCEPTION 'expected SQLSTATE % from: %', p_state, p_sql;
EXCEPTION WHEN OTHERS THEN
	IF SQLSTATE <> p_state THEN
		RAISE EXCEPTION 'expected SQLSTATE %, got % (%) from: %', p_state, SQLSTATE, SQLERRM, p_sql;
	END IF;
END $$;

CREATE FUNCTION pass(p text) RETURNS void LANGUAGE plpgsql AS $$
BEGIN RAISE WARNING 'PASS %', p; END $$;

-- ADR-0064 ------------------------------------------------------------------------------

INSERT INTO properties (id, name, type) VALUES
	(1, 'Main house', 'house'), (2, 'Second house', 'house'), (3, 'Storage unit 42', 'storage_unit');

INSERT INTO locations (id, name, parent_location_id, property_id) VALUES
	(1, 'Garage', NULL, 1), (2, 'Garage', NULL, 2), (3, 'Basement', NULL, NULL),
	(4, 'Shelf A', 1, NULL), (5, 'Bin 1', 4, NULL), (6, 'Rack B', NULL, 3);
SELECT setval('locations_id_seq', 100);
SELECT pass('P1 a root named Garage exists in two properties');

SELECT expect_sqlstate($$INSERT INTO locations (name, property_id) VALUES ('Garage', 1)$$, '23505');
SELECT pass('P2 a second Garage root in the same property is refused');

SELECT expect_sqlstate($$INSERT INTO locations (name) VALUES ('Basement')$$, '23505');
SELECT pass('P3 unassigned roots stay unique among themselves');

SELECT expect_sqlstate($$INSERT INTO locations (name, parent_location_id, property_id) VALUES ('X', 1, 1)$$, 'VQS01');
SELECT pass('P4 property_id on a non-root location is refused');

DO $$ BEGIN
	ASSERT (SELECT property_id FROM locations_resolved WHERE location_id = 5) = 1, 'Bin 1 should be in property 1';
	ASSERT (SELECT path FROM locations_resolved WHERE location_id = 5) = 'Garage / Shelf A / Bin 1', 'path unchanged';
	ASSERT (SELECT property_id FROM locations_resolved WHERE location_id = 3) IS NULL, 'Basement unassigned';
END $$;
SELECT pass('P5 descendants take the root''s property; paths carry no property prefix');

UPDATE locations SET property_id = 1 WHERE id = 3;
SELECT pass('P6 assigning an unassigned root uses the generic path');

INSERT INTO stock (location_id, amount) VALUES (5, 3);
SELECT expect_sqlstate($$UPDATE locations SET parent_location_id = 6 WHERE id = 4$$, 'VQS02');
SELECT expect_sqlstate($$UPDATE locations SET property_id = 2 WHERE id = 1$$, 'VQS02');
SELECT pass('P7 changing an assigned location''s property through the generic path is refused');

UPDATE locations SET parent_location_id = 3 WHERE id = 4;
SELECT pass('P8 reparenting within the same property uses the generic path');

DO $$
DECLARE r jsonb;
BEGIN
	r := location_move(4, 6, NULL);
	ASSERT (r->>'ok')::boolean, r::text;
	ASSERT (SELECT property_id FROM locations_resolved WHERE location_id = 5) = 3, 'Bin 1 now in storage unit';
	ASSERT (SELECT count(*) FROM location_property_changes WHERE location_id = 4 AND from_property_id = 1 AND to_property_id = 3) = 1, 'change recorded';
	ASSERT (SELECT location_id FROM stock) = 5 AND (SELECT amount FROM stock) = 3, 'stock untouched';
	ASSERT current_setting('spike.location_move', true) = 'off', 'flag cleared';
END $$;
SELECT pass('P9 the move function changes the property, records it and leaves stock alone');

-- ADR-0061 ------------------------------------------------------------------------------

INSERT INTO asset_purchases (id, purchased_on, currency) VALUES (1, '2026-12-01', 'USD');

DO $$
DECLARE r jsonb;
BEGIN
	r := asset_purchase_add_line(1, '27 gal storage tub', 'SKU-XXXX', 12, 100.00);
	ASSERT (r->>'ok')::boolean, r::text;
	ASSERT (SELECT count(*) FROM assets WHERE purchase_line_id = (r->>'line')::int) = 12, 'twelve assets';
	ASSERT (SELECT sum(purchase_cost) FROM assets WHERE purchase_line_id = (r->>'line')::int) = 100.00, 'costs sum to total';
	ASSERT (SELECT count(*) FROM assets WHERE purchase_line_id = (r->>'line')::int AND purchase_cost = 8.34) = 4, 'remainder on first four';
END $$;
SELECT pass('P10 a line of 12 at 100.00 creates 12 assets whose costs sum to 100.00');

DO $$
DECLARE r jsonb; n bigint := (SELECT count(*) FROM assets);
BEGIN
	r := asset_purchase_add_line(1, 'too many', NULL, 501, 10);
	ASSERT NOT (r->>'ok')::boolean AND r->>'code' = 'purchase_quantity_out_of_range', r::text;
	ASSERT (SELECT count(*) FROM assets) = n, 'nothing written';
	ASSERT (SELECT count(*) FROM asset_purchase_lines WHERE description = 'too many') = 0, 'no line';
END $$;
SELECT pass('P11 a quantity above the limit is refused and writes nothing');

UPDATE assets SET disposed_at = now() WHERE id = (SELECT min(id) FROM assets);
DO $$ BEGIN
	ASSERT (SELECT quantity FROM asset_purchase_lines WHERE id = 1) = 12, 'quantity unchanged';
	ASSERT (SELECT line_total FROM asset_purchase_lines WHERE id = 1) = 100.00, 'total unchanged';
END $$;
SELECT pass('P12 disposing of one asset leaves the purchase line unchanged');

-- ADR-0065 ------------------------------------------------------------------------------

INSERT INTO assets (id, name) VALUES (1001, 'Drill'), (1002, 'Circular saw'), (1003, 'Charger'), (1004, 'Smoke detector');
INSERT INTO battery_compartments (id, asset_id, form_factor, cell_count, chemistry, charging) VALUES
	(1, 1001, '18V pack', 1, NULL, false),
	(2, 1002, '18V pack', 1, NULL, false),
	(3, 1003, '18V pack', 2, NULL, true),
	(4, 1004, 'AA', 2, 'alkaline', false);
INSERT INTO batteries (id, name, form_factor, chemistry, cell_count, rated_cycles) VALUES
	(1, 'Pack 1', '18V pack', 'li-ion', 1, 500),
	(2, 'Pack 2', '18V pack', 'li-ion', 1, 500),
	(3, 'AA set', 'AA', 'nimh', 2, NULL),
	(4, 'AA spare', 'AA', 'nimh', 1, NULL);

DO $$
DECLARE r jsonb;
BEGIN
	r := battery_install(1, 1001, 1, false);
	ASSERT (r->>'ok')::boolean, r::text;
	r := battery_install(1, 1002, 2, false);
	ASSERT NOT (r->>'ok')::boolean AND r->>'code' = 'battery_installed_elsewhere'
		AND (r->'context'->>'asset_id')::int = 1001, r::text;
	r := battery_install(1, 1002, 2, true);
	ASSERT (r->>'ok')::boolean, r::text;
	ASSERT (SELECT count(*) FROM battery_installations WHERE battery_id = 1 AND removed_at IS NULL) = 1, 'one active';
	ASSERT (SELECT asset_id FROM battery_installations WHERE battery_id = 1 AND removed_at IS NULL) = 1002, 'on the saw';
END $$;
SELECT pass('P13 a move between tools is refused without the transfer flag and succeeds with it');

DO $$
DECLARE r jsonb; cycles bigint;
BEGIN
	cycles := (SELECT count(*) FROM battery_charge_cycles WHERE battery_id = 1);
	r := battery_install(1, 1003, 3, false);
	ASSERT (r->>'ok')::boolean, 'into the charger without the flag: ' || r::text;
	ASSERT (SELECT count(*) FROM battery_charge_cycles WHERE battery_id = 1) = cycles + 1, 'one cycle recorded';
	r := battery_install(1, 1001, 1, false);
	ASSERT (r->>'ok')::boolean, 'out of the charger without the flag: ' || r::text;
	UPDATE battery_charge_cycles SET undone = true WHERE battery_id = 1;
	ASSERT (SELECT asset_id FROM battery_installations WHERE battery_id = 1 AND removed_at IS NULL) = 1001, 'undo leaves the installation';
END $$;
SELECT pass('P14 into and out of a charger need no flag; seating records one cycle; undo leaves the installation');

DO $$
DECLARE r jsonb;
BEGIN
	r := battery_install(2, 1001, 1, false);
	ASSERT NOT (r->>'ok')::boolean AND r->>'code' = 'compartment_full', r::text;
	r := battery_install(3, 1001, 1, false);
	ASSERT NOT (r->>'ok')::boolean AND r->>'code' = 'form_factor_mismatch', r::text;
	r := battery_install(3, 1004, 4, false);
	ASSERT (r->>'ok')::boolean AND r->'warnings' ? 'chemistry_mismatch', r::text;
	r := battery_install(4, 1004, 4, false);
	ASSERT NOT (r->>'ok')::boolean AND r->>'code' = 'compartment_full', 'a set of two fills an AA x2 compartment: ' || r::text;
END $$;
SELECT pass('P15 count and form factor are enforced; chemistry only warns; a set counts its cells');

SELECT expect_sqlstate($$INSERT INTO battery_installations (battery_id, asset_id) VALUES (1, 1002)$$, '23505');
SELECT pass('P16 the partial unique index refuses a second active installation on a direct write');
