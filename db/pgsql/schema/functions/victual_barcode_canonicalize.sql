-- Before the cut-over at 0322: 0319.
CREATE OR REPLACE FUNCTION victual_barcode_canonicalize(code TEXT, carrier TEXT, patterns JSONB)
RETURNS TABLE (identifier_type TEXT, canonical TEXT, pattern_id INTEGER, decoded_value NUMERIC, value_kind TEXT, status TEXT)
LANGUAGE plpgsql IMMUTABLE PARALLEL SAFE AS $$
DECLARE
	gs CONSTANT TEXT := chr(29);
	upc_e_hint CONSTANT BOOLEAN := coalesce(carrier = 'upc_e', false);
	payload TEXT;
	element_string BOOLEAN := false;
	body TEXT;
	ai01 TEXT[];
	digits TEXT;
	padded TEXT;
	upc_e_data TEXT;
	upc_e_ns TEXT;
	upc_a_body TEXT;
	pattern JSONB;
	layout TEXT;
	verifier TEXT;
	value_count INTEGER;
	matches BOOLEAN;
	value_digits TEXT;
	masked TEXT;
	ch TEXT;
BEGIN
	-- Patterns are checked first, whatever the payload, so a caller error is never hidden by an
	-- input that happens not to reach the pattern step.
	IF patterns IS NOT NULL AND jsonb_typeof(patterns) <> 'array' THEN
		RAISE EXCEPTION 'victual_barcode_canonicalize: patterns must be a JSON array, not %', jsonb_typeof(patterns)
			USING ERRCODE = '22023';
	END IF;

	FOR pattern IN SELECT p FROM jsonb_array_elements(coalesce(patterns, '[]'::JSONB)) AS e(p) LOOP
		IF jsonb_typeof(pattern) <> 'object' THEN
			RAISE EXCEPTION 'victual_barcode_canonicalize: a pattern must be a JSON object: %', pattern USING ERRCODE = '22023';
		END IF;

		IF jsonb_typeof(pattern->'id') IS DISTINCT FROM 'number' OR (pattern->>'id') !~ '^-?[0-9]+$' THEN
			RAISE EXCEPTION 'victual_barcode_canonicalize: a pattern needs an integer id: %', pattern USING ERRCODE = '22023';
		END IF;

		layout := pattern->>'layout';
		IF jsonb_typeof(pattern->'layout') IS DISTINCT FROM 'string' OR layout !~ '^[0-9IPWVC]{11}C$|^[0-9IPWVC]{12}C$' THEN
			RAISE EXCEPTION 'victual_barcode_canonicalize: layout must be 12 or 13 of 0-9 I P W V C, ending in its one C: %', pattern
				USING ERRCODE = '22023';
		END IF;
		IF strpos(left(layout, -1), 'C') > 0 OR layout !~ '[0-9]' THEN
			RAISE EXCEPTION 'victual_barcode_canonicalize: layout needs one C, last, and at least one literal digit: %', pattern
				USING ERRCODE = '22023';
		END IF;

		IF pattern->>'value_kind' = 'price' THEN
			IF strpos(layout, 'P') = 0 OR strpos(layout, 'W') > 0 THEN
				RAISE EXCEPTION 'victual_barcode_canonicalize: a price layout has P positions and no W: %', pattern USING ERRCODE = '22023';
			END IF;
			IF jsonb_typeof(pattern->'currency') IS DISTINCT FROM 'string' OR (pattern->>'currency') !~ '^[A-Z]{3}$' THEN
				RAISE EXCEPTION 'victual_barcode_canonicalize: a price pattern needs an ISO 4217 currency: %', pattern USING ERRCODE = '22023';
			END IF;
			IF coalesce(jsonb_typeof(pattern->'weight_unit'), 'null') <> 'null' THEN
				RAISE EXCEPTION 'victual_barcode_canonicalize: a price pattern has no weight_unit: %', pattern USING ERRCODE = '22023';
			END IF;
		ELSIF pattern->>'value_kind' = 'weight' THEN
			IF strpos(layout, 'W') = 0 OR strpos(layout, 'P') > 0 THEN
				RAISE EXCEPTION 'victual_barcode_canonicalize: a weight layout has W positions and no P: %', pattern USING ERRCODE = '22023';
			END IF;
			IF (pattern->>'weight_unit') IS NULL OR (pattern->>'weight_unit') NOT IN ('g', 'kg', 'lb', 'oz') THEN
				RAISE EXCEPTION 'victual_barcode_canonicalize: a weight pattern needs weight_unit g, kg, lb or oz: %', pattern USING ERRCODE = '22023';
			END IF;
			IF coalesce(jsonb_typeof(pattern->'currency'), 'null') <> 'null' THEN
				RAISE EXCEPTION 'victual_barcode_canonicalize: a weight pattern has no currency: %', pattern USING ERRCODE = '22023';
			END IF;
		ELSE
			RAISE EXCEPTION 'victual_barcode_canonicalize: value_kind must be price or weight: %', pattern USING ERRCODE = '22023';
		END IF;

		IF jsonb_typeof(pattern->'decimals') IS DISTINCT FROM 'number' OR (pattern->>'decimals') !~ '^[0-9]+$' THEN
			RAISE EXCEPTION 'victual_barcode_canonicalize: decimals must be a non-negative integer: %', pattern USING ERRCODE = '22023';
		END IF;

		verifier := pattern->>'verifier';
		value_count := length(layout) - length(translate(layout, 'PW', ''));
		IF verifier = 'none' THEN
			IF strpos(layout, 'V') > 0 THEN
				RAISE EXCEPTION 'victual_barcode_canonicalize: verifier none has no V position: %', pattern USING ERRCODE = '22023';
			END IF;
		ELSIF verifier IN ('four_digit', 'five_digit') THEN
			IF length(layout) - length(replace(layout, 'V', '')) <> 1
				OR value_count <> (CASE verifier WHEN 'four_digit' THEN 4 ELSE 5 END) THEN
				RAISE EXCEPTION 'victual_barcode_canonicalize: verifier % needs one V and % value positions: %',
					verifier, (CASE verifier WHEN 'four_digit' THEN 4 ELSE 5 END), pattern USING ERRCODE = '22023';
			END IF;
		ELSE
			RAISE EXCEPTION 'victual_barcode_canonicalize: verifier must be none, four_digit or five_digit: %', pattern
				USING ERRCODE = '22023';
		END IF;
	END LOOP;

	-- Step 1: malformed input. Every output column but status stays NULL.
	payload := btrim(code, ' ');
	IF payload IS NULL OR payload = '' OR octet_length(code) > 256 OR replace(code, gs, '') ~ '[[:cntrl:]]' THEN
		status := 'malformed';
		RETURN NEXT;
		RETURN;
	END IF;

	-- Step 2: an AIM symbology identifier, `]` plus two characters. Four of them mark GS1 content.
	IF payload ~ '^\][A-Za-z][0-9A-Za-z]' THEN
		element_string := substr(payload, 1, 3) IN (']C1', ']e0', ']d2', ']Q3');
		payload := btrim(substr(payload, 4), ' ');
		IF payload = '' THEN
			status := 'malformed';
			RETURN NEXT;
			RETURN;
		END IF;
	END IF;

	-- Step 3: the GTIN of a GS1 element string, the fourteen digits after AI (01). A leading GS is
	-- FNC1. In the bracketed human-readable form AI (01) may come anywhere; in the raw form its
	-- length is not delimited, so it is read only where element strings put it, first.
	element_string := element_string OR payload LIKE '(01)%' OR left(payload, 1) = gs;
	IF element_string THEN
		body := ltrim(payload, gs);
		IF left(body, 1) = '(' THEN
			ai01 := regexp_match(body, '\(01\)([^(]*)');
		ELSIF left(body, 2) = '01' THEN
			ai01 := ARRAY[substr(body, 3, 14)];
		END IF;

		IF ai01 IS NOT NULL THEN
			IF ai01[1] !~ '^[0-9]{14}$' THEN
				status := 'malformed';
				RETURN NEXT;
				RETURN;
			END IF;
			digits := ai01[1];
		END IF;
	END IF;

	-- Step 4: UPC-E, only with the hint (ADR-0031 decision 4). The expansion is plan 34's table.
	IF upc_e_hint AND digits IS NULL THEN
		IF payload !~ '^[0-9]+$' OR length(payload) NOT IN (6, 8, 12, 13, 14) THEN
			status := 'malformed';
			RETURN NEXT;
			RETURN;
		END IF;

		IF length(payload) IN (6, 8) THEN
			IF length(payload) = 6 THEN
				upc_e_ns := '0';
				upc_e_data := payload;
			ELSE
				upc_e_ns := left(payload, 1);
				upc_e_data := substr(payload, 2, 6);
				IF upc_e_ns NOT IN ('0', '1') THEN
					status := 'malformed';
					RETURN NEXT;
					RETURN;
				END IF;
			END IF;

			upc_a_body := upc_e_ns || CASE
				WHEN substr(upc_e_data, 6, 1) IN ('0', '1', '2') THEN
					substr(upc_e_data, 1, 2) || substr(upc_e_data, 6, 1) || '0000' || substr(upc_e_data, 3, 3)
				WHEN substr(upc_e_data, 6, 1) = '3' THEN
					substr(upc_e_data, 1, 3) || '00000' || substr(upc_e_data, 4, 2)
				WHEN substr(upc_e_data, 6, 1) = '4' THEN
					substr(upc_e_data, 1, 4) || '00000' || substr(upc_e_data, 5, 1)
				ELSE
					substr(upc_e_data, 1, 5) || '0000' || substr(upc_e_data, 6, 1)
			END;

			-- Six digits carry no check digit, so it is computed; eight carry one, which step 5
			-- validates against the expanded UPC-A.
			digits := upc_a_body || CASE WHEN length(payload) = 6
				THEN victual_gs1_check_digit(upc_a_body)::TEXT
				ELSE right(payload, 1) END;
		END IF;
	END IF;

	-- Step 5: GTIN-shaped input and its check digit. A failure is never reclassified as opaque.
	-- GS1 content is an element string, never a bare GTIN, so only AI (01) makes it GTIN-shaped.
	IF digits IS NULL AND NOT element_string AND payload ~ '^[0-9]+$' AND length(payload) IN (8, 12, 13, 14) THEN
		digits := payload;
	END IF;

	IF digits IS NULL THEN
		-- Step 7, the other half: anything that is not GTIN-shaped. Case is kept.
		identifier_type := 'opaque';
		canonical := payload;
		status := 'ok';
		RETURN NEXT;
		RETURN;
	END IF;

	padded := lpad(digits, 14, '0');
	IF right(padded, 1)::INTEGER <> victual_gs1_check_digit(left(padded, 13)) THEN
		identifier_type := 'gtin';
		canonical := padded;
		status := 'invalid_check_digit';
		RETURN NEXT;
		RETURN;
	END IF;

	-- Step 6: restricted-circulation patterns, matched on the 14-digit form. The layout is padded
	-- with literal zeros the way the code is, so a 12-digit sticker and its 13-digit leading-zero
	-- reading match at the same positions.
	FOR pattern IN SELECT p FROM jsonb_array_elements(coalesce(patterns, '[]'::JSONB)) AS e(p) LOOP
		layout := lpad(pattern->>'layout', 14, '0');
		matches := true;
		value_digits := '';
		masked := '';

		FOR i IN 1..14 LOOP
			ch := substr(layout, i, 1);
			IF ch ~ '[0-9]' THEN
				IF ch <> substr(padded, i, 1) THEN
					matches := false;
					EXIT;
				END IF;
				masked := masked || ch;
			ELSIF ch = 'I' THEN
				masked := masked || substr(padded, i, 1);
			ELSE
				IF ch IN ('P', 'W') THEN
					value_digits := value_digits || substr(padded, i, 1);
				END IF;
				masked := masked || '0';
			END IF;
		END LOOP;

		CONTINUE WHEN NOT matches;

		IF pattern->>'verifier' <> 'none' THEN
			RAISE EXCEPTION 'victual_barcode_canonicalize: the % price/weight verifier of pattern % is not implemented (ADR-0031 acceptance prerequisite 2)',
				pattern->>'verifier', pattern->>'id' USING ERRCODE = '0A000';
		END IF;

		identifier_type := 'restricted';
		canonical := masked;
		pattern_id := (pattern->>'id')::INTEGER;
		decoded_value := round(value_digits::NUMERIC / (10::NUMERIC ^ (pattern->>'decimals')::INTEGER), (pattern->>'decimals')::INTEGER);
		value_kind := pattern->>'value_kind';
		status := 'ok';
		RETURN NEXT;
	END LOOP;

	-- Step 7: the non-pattern reading, always last.
	identifier_type := 'gtin';
	canonical := padded;
	pattern_id := NULL;
	decoded_value := NULL;
	value_kind := NULL;
	status := 'ok';
	RETURN NEXT;
END;
$$;
