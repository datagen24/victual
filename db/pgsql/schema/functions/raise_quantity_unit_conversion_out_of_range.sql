-- Before the cut-over at 0322: 0318.
--
-- The refusal for a factor outside the rule. $1 names the conversion, from the caller's side.
CREATE OR REPLACE FUNCTION raise_quantity_unit_conversion_out_of_range(what TEXT) RETURNS VOID AS $$
BEGIN
	RAISE EXCEPTION USING
		ERRCODE = 'VQ952',
		MESSAGE = 'This quantity unit conversion would make ' || what
			|| ' too large or too small to use: every conversion factor, including one reached through other conversions, and its inverse must be between 2^-1022 and 2^1022';
END;
$$ LANGUAGE plpgsql;
