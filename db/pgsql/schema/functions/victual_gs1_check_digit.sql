-- Before the cut-over at 0322: 0319.
--
-- The GS1 mod-10 check digit of `body`, which is the code without its check digit. Weights run 3,
-- 1, 3, ... from the rightmost digit, so leading zeros do not change the result and one function
-- serves GTIN-8, -12, -13 and -14 and the 14-digit padded form of each.
CREATE OR REPLACE FUNCTION victual_gs1_check_digit(body TEXT) RETURNS INTEGER
LANGUAGE plpgsql IMMUTABLE STRICT PARALLEL SAFE AS $$
DECLARE
	n INTEGER := length(body);
	total INTEGER := 0;
BEGIN
	IF body !~ '^[0-9]+$' THEN
		RAISE EXCEPTION 'victual_gs1_check_digit: % is not a string of digits', quote_literal(body)
			USING ERRCODE = '22023';
	END IF;

	FOR i IN 1..n LOOP
		total := total + substr(body, n - i + 1, 1)::INTEGER * CASE WHEN i % 2 = 1 THEN 3 ELSE 1 END;
	END LOOP;

	RETURN (10 - total % 10) % 10;
END;
$$;
