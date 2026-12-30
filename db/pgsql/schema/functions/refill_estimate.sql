-- ADR-0042 sections 2 and 3. A missing fill has a NULL date. A rule is absent when both
-- rule arguments are NULL. The caller supplies the live explicit date for the current fill.
CREATE OR REPLACE FUNCTION refill_estimate(
	p_filled_on DATE, p_supplied_days INTEGER, p_rule_kind TEXT, p_rule_parameter INTEGER, p_explicit_date DATE
)
RETURNS TABLE (reorder_date DATE, source TEXT, reason TEXT)
LANGUAGE sql IMMUTABLE SECURITY INVOKER PARALLEL SAFE ROWS 1 AS $$
	WITH inputs AS (
		-- PHP accepts four-digit calendar dates. A PostgreSQL date outside that format
		-- in a stored row did not supply an explicit estimate.
		SELECT CASE WHEN p_explicit_date BETWEEN DATE '0001-01-01' AND DATE '9999-12-31'
			THEN p_explicit_date END AS explicit_date
	), validation AS (
		SELECT explicit_date, CASE
			WHEN p_filled_on IS NULL THEN 'no_fill'
			WHEN explicit_date IS NOT NULL THEN NULL
			WHEN p_filled_on NOT BETWEEN DATE '0001-01-01' AND DATE '9999-12-31' THEN 'no_fill'
			WHEN (p_rule_kind IS NOT NULL OR p_rule_parameter IS NOT NULL)
				AND NOT COALESCE(CASE p_rule_kind
					WHEN 'days_before_end' THEN p_rule_parameter BETWEEN 0 AND 730
					WHEN 'fixed_interval' THEN p_rule_parameter BETWEEN 1 AND 730
					WHEN 'fraction_elapsed' THEN p_rule_parameter BETWEEN 1 AND 99
				END, false) THEN 'invalid_rule'
			WHEN p_rule_kind IS DISTINCT FROM 'fixed_interval'
				AND (p_supplied_days IS NULL OR p_supplied_days NOT BETWEEN 1 AND 730) THEN 'invalid_supply'
		END AS invalid_reason
		FROM inputs
	), calculation AS (
		SELECT explicit_date, invalid_reason, CASE WHEN invalid_reason IS NULL AND explicit_date IS NULL
			THEN CASE p_rule_kind
				WHEN 'days_before_end' THEN p_supplied_days - p_rule_parameter
				WHEN 'fixed_interval' THEN p_rule_parameter
				WHEN 'fraction_elapsed' THEN p_supplied_days * p_rule_parameter / 100
				ELSE p_supplied_days - 14
			END
		END AS offset_days
		FROM validation
	)
	SELECT CASE WHEN invalid_reason IS NULL THEN COALESCE(explicit_date, CASE WHEN offset_days > 0 THEN p_filled_on + offset_days END) END,
		CASE
			WHEN invalid_reason IS NOT NULL THEN NULL
			WHEN explicit_date IS NOT NULL THEN 'explicit'
			WHEN offset_days > 0 THEN COALESCE('rule:' || p_rule_kind, 'fallback')
		END,
		COALESCE(invalid_reason, CASE WHEN offset_days <= 0 THEN 'result_not_after_fill' END)
	FROM calculation;
$$;
