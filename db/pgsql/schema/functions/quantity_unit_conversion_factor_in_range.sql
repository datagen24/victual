-- Before the cut-over at 0322: 0318.
--
-- Whether f is a factor the rule admits (see the header).
CREATE OR REPLACE FUNCTION quantity_unit_conversion_factor_in_range(f DOUBLE PRECISION) RETURNS BOOLEAN AS $$
	SELECT f >= power(2::double precision, -1022) AND f <= power(2::double precision, 1022);
$$ LANGUAGE sql IMMUTABLE;
