-- Stand-in schema for the household asset spike. Not Victual's schema and not a migration.
-- It exercises the rules ADR-0064 (properties), ADR-0061 (assets and purchases) and
-- ADR-0065 (battery installation) depend on. Table and function names are illustrative.

CREATE FUNCTION hierarchy_depth_limit() RETURNS integer LANGUAGE sql IMMUTABLE AS $$ SELECT 6 $$;

-- ADR-0064 ------------------------------------------------------------------------------

CREATE TABLE properties (
	id serial PRIMARY KEY,
	name text NOT NULL UNIQUE,
	type text NOT NULL CHECK (type IN ('house', 'storage_unit'))
);

CREATE TABLE locations (
	id serial PRIMARY KEY,
	name text NOT NULL,
	parent_location_id integer,
	property_id integer REFERENCES properties (id),
	CONSTRAINT locations_property_parent_name_key
		UNIQUE NULLS NOT DISTINCT (property_id, parent_location_id, name)
);

CREATE TABLE location_property_changes (
	id serial PRIMARY KEY,
	location_id integer NOT NULL,
	from_property_id integer,
	to_property_id integer NOT NULL,
	changed_at timestamp NOT NULL DEFAULT now()
);

CREATE TABLE stock (
	id serial PRIMARY KEY,
	location_id integer NOT NULL,
	amount numeric NOT NULL
);

-- Effective property: the property of the location's root.
CREATE FUNCTION location_effective_property(p_id integer) RETURNS integer
LANGUAGE sql STABLE AS $$
	WITH RECURSIVE up(id, parent, prop, depth) AS (
		SELECT id, parent_location_id, property_id, 0 FROM locations WHERE id = p_id
		UNION ALL
		SELECT l.id, l.parent_location_id, l.property_id, up.depth + 1
		FROM up JOIN locations l ON l.id = up.parent
		WHERE up.depth + 1 < hierarchy_depth_limit()
	)
	SELECT prop FROM up WHERE parent IS NULL
$$;

CREATE VIEW locations_resolved AS
WITH RECURSIVE tree(id, root_property_id, level, path) AS (
	SELECT id, property_id, 0, name FROM locations WHERE parent_location_id IS NULL
	UNION ALL
	SELECT c.id, t.root_property_id, t.level + 1, t.path || ' / ' || c.name
	FROM tree t JOIN locations c ON c.parent_location_id = t.id
	WHERE t.level + 1 < hierarchy_depth_limit()
)
SELECT id AS location_id, root_property_id AS property_id, level, path FROM tree;

-- Backstop: only roots carry a property; the generic path may not change an assigned
-- location's effective property. The move function sets a transaction-local flag.
CREATE FUNCTION locations_property_guard() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
	v_old integer;
	v_new integer;
BEGIN
	IF NEW.parent_location_id IS NOT NULL AND NEW.property_id IS NOT NULL THEN
		RAISE EXCEPTION 'property_id is only set on a root location' USING ERRCODE = 'VQS01';
	END IF;
	IF TG_OP = 'UPDATE' AND current_setting('spike.location_move', true) IS DISTINCT FROM 'on' THEN
		v_old := location_effective_property(OLD.id);
		IF NEW.parent_location_id IS NULL THEN
			v_new := NEW.property_id;
		ELSE
			v_new := location_effective_property(NEW.parent_location_id);
		END IF;
		IF v_old IS NOT NULL AND v_new IS DISTINCT FROM v_old THEN
			RAISE EXCEPTION 'changing a location''s property is a move' USING ERRCODE = 'VQS02';
		END IF;
	END IF;
	RETURN NEW;
END $$;

CREATE TRIGGER locations_property_guard
	BEFORE INSERT OR UPDATE OF parent_location_id, property_id ON locations
	FOR EACH ROW EXECUTE FUNCTION locations_property_guard();

-- The named move operation. Returns a structured result per ADR-0059 decision 2.
-- Rights on both properties are out of scope for the spike (ADR-0063, plan 38 question 2).
CREATE FUNCTION location_move(p_location integer, p_new_parent integer, p_new_property integer)
RETURNS jsonb LANGUAGE plpgsql AS $$
DECLARE
	v_from integer := location_effective_property(p_location);
	v_to integer;
BEGIN
	IF (p_new_parent IS NULL) = (p_new_property IS NULL) THEN
		RETURN jsonb_build_object('ok', false, 'code', 'move_target_ambiguous');
	END IF;
	v_to := coalesce(p_new_property, location_effective_property(p_new_parent));
	IF v_to IS NULL THEN
		RETURN jsonb_build_object('ok', false, 'code', 'move_target_unassigned');
	END IF;
	PERFORM set_config('spike.location_move', 'on', true);
	UPDATE locations
	SET parent_location_id = p_new_parent,
		property_id = CASE WHEN p_new_parent IS NULL THEN p_new_property END
	WHERE id = p_location;
	PERFORM set_config('spike.location_move', 'off', true);
	INSERT INTO location_property_changes (location_id, from_property_id, to_property_id)
	VALUES (p_location, v_from, v_to);
	RETURN jsonb_build_object('ok', true, 'from', v_from, 'to', v_to);
END $$;

-- ADR-0061 ------------------------------------------------------------------------------

CREATE TABLE asset_purchases (
	id serial PRIMARY KEY,
	purchased_on date NOT NULL,
	currency char(3) NOT NULL
);

CREATE TABLE asset_purchase_lines (
	id serial PRIMARY KEY,
	purchase_id integer NOT NULL REFERENCES asset_purchases (id),
	description text NOT NULL,
	sku text,
	quantity integer NOT NULL CHECK (quantity > 0),
	line_total numeric(12, 2) NOT NULL CHECK (line_total >= 0)
);

CREATE TABLE assets (
	id serial PRIMARY KEY,
	name text NOT NULL,
	purchase_line_id integer REFERENCES asset_purchase_lines (id),
	purchase_cost numeric(12, 2),
	disposed_at timestamp
);

CREATE FUNCTION asset_purchase_line_limit() RETURNS integer LANGUAGE sql IMMUTABLE AS $$ SELECT 500 $$;

-- Records a line and creates one asset per item. Costs sum exactly to the line total; the
-- remainder in cents goes to the first assets created.
CREATE FUNCTION asset_purchase_add_line(p_purchase integer, p_description text, p_sku text,
	p_quantity integer, p_total numeric) RETURNS jsonb LANGUAGE plpgsql AS $$
DECLARE
	v_line integer;
	v_cents bigint := round(p_total * 100);
	v_base bigint;
	v_rem bigint;
	i integer;
BEGIN
	IF p_quantity < 1 OR p_quantity > asset_purchase_line_limit() THEN
		RETURN jsonb_build_object('ok', false, 'code', 'purchase_quantity_out_of_range',
			'context', jsonb_build_object('quantity', p_quantity, 'limit', asset_purchase_line_limit()));
	END IF;
	v_base := v_cents / p_quantity;
	v_rem := v_cents % p_quantity;
	INSERT INTO asset_purchase_lines (purchase_id, description, sku, quantity, line_total)
	VALUES (p_purchase, p_description, p_sku, p_quantity, p_total) RETURNING id INTO v_line;
	FOR i IN 1 .. p_quantity LOOP
		INSERT INTO assets (name, purchase_line_id, purchase_cost)
		VALUES (p_description || ' ' || i, v_line,
			(v_base + CASE WHEN i <= v_rem THEN 1 ELSE 0 END)::numeric / 100);
	END LOOP;
	RETURN jsonb_build_object('ok', true, 'line', v_line, 'assets', p_quantity);
END $$;

-- ADR-0065 ------------------------------------------------------------------------------

CREATE TABLE batteries (
	id serial PRIMARY KEY,
	name text NOT NULL,
	form_factor text NOT NULL,
	chemistry text NOT NULL,
	cell_count integer NOT NULL DEFAULT 1 CHECK (cell_count > 0),
	rated_cycles integer
);

CREATE TABLE battery_charge_cycles (
	id serial PRIMARY KEY,
	battery_id integer NOT NULL,
	tracked_time timestamp NOT NULL DEFAULT now(),
	undone boolean NOT NULL DEFAULT false
);

CREATE TABLE battery_compartments (
	id serial PRIMARY KEY,
	asset_id integer NOT NULL REFERENCES assets (id),
	form_factor text NOT NULL,
	cell_count integer NOT NULL CHECK (cell_count > 0),
	chemistry text,
	charging boolean NOT NULL DEFAULT false
);

CREATE TABLE battery_installations (
	id serial PRIMARY KEY,
	battery_id integer NOT NULL REFERENCES batteries (id),
	asset_id integer NOT NULL REFERENCES assets (id),
	compartment_id integer REFERENCES battery_compartments (id),
	installed_at timestamp NOT NULL DEFAULT clock_timestamp(),
	removed_at timestamp
);

CREATE UNIQUE INDEX battery_installations_one_active
	ON battery_installations (battery_id) WHERE removed_at IS NULL;

CREATE FUNCTION battery_install(p_battery integer, p_asset integer, p_compartment integer,
	p_transfer boolean) RETURNS jsonb LANGUAGE plpgsql AS $$
DECLARE
	b batteries%ROWTYPE;
	c battery_compartments%ROWTYPE;
	cur battery_installations%ROWTYPE;
	cur_charging boolean := false;
	used integer;
	warnings jsonb := '[]';
BEGIN
	SELECT * INTO b FROM batteries WHERE id = p_battery FOR UPDATE;
	IF p_compartment IS NOT NULL THEN
		SELECT * INTO c FROM battery_compartments WHERE id = p_compartment AND asset_id = p_asset;
		IF NOT FOUND THEN
			RETURN jsonb_build_object('ok', false, 'code', 'compartment_not_on_asset');
		END IF;
		IF c.form_factor <> b.form_factor THEN
			RETURN jsonb_build_object('ok', false, 'code', 'form_factor_mismatch',
				'context', jsonb_build_object('compartment', c.form_factor, 'battery', b.form_factor));
		END IF;
		SELECT coalesce(sum(bt.cell_count), 0) INTO used
		FROM battery_installations i JOIN batteries bt ON bt.id = i.battery_id
		WHERE i.compartment_id = c.id AND i.removed_at IS NULL AND i.battery_id <> p_battery;
		IF used + b.cell_count > c.cell_count THEN
			RETURN jsonb_build_object('ok', false, 'code', 'compartment_full',
				'context', jsonb_build_object('capacity', c.cell_count, 'used', used));
		END IF;
		IF c.chemistry IS NOT NULL AND c.chemistry <> b.chemistry THEN
			warnings := warnings || jsonb_build_array('chemistry_mismatch');
		END IF;
	END IF;
	SELECT * INTO cur FROM battery_installations WHERE battery_id = p_battery AND removed_at IS NULL;
	IF FOUND THEN
		SELECT coalesce(charging, false) INTO cur_charging
		FROM battery_compartments WHERE id = cur.compartment_id;
		cur_charging := coalesce(cur_charging, false);
		IF NOT p_transfer AND NOT cur_charging AND NOT coalesce(c.charging, false) THEN
			RETURN jsonb_build_object('ok', false, 'code', 'battery_installed_elsewhere',
				'context', jsonb_build_object('asset_id', cur.asset_id));
		END IF;
		UPDATE battery_installations SET removed_at = clock_timestamp() WHERE id = cur.id;
	END IF;
	INSERT INTO battery_installations (battery_id, asset_id, compartment_id)
	VALUES (p_battery, p_asset, p_compartment);
	IF coalesce(c.charging, false) THEN
		INSERT INTO battery_charge_cycles (battery_id) VALUES (p_battery);
	END IF;
	RETURN jsonb_build_object('ok', true, 'warnings', warnings);
END $$;
