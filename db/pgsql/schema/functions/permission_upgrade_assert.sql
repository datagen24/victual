-- Before the cut-over at 0322: 0320.
--
-- Raises SQLSTATE VP057 when a difference from snapshot is not on the intentional list, naming
-- every principal and leaf (the first 200 lines, then a count). Returns the number of
-- intentional differences, so a caller can report them.
CREATE OR REPLACE FUNCTION permission_upgrade_assert(snapshot JSONB, gates JSONB, intentional JSONB, context TEXT)
RETURNS INTEGER
LANGUAGE plpgsql STABLE AS $fn$
DECLARE
	unexpected_count INTEGER;
	intended_count INTEGER;
	lines TEXT[];
BEGIN
	SELECT COUNT(*) FILTER (WHERE NOT r.intended), COUNT(*) FILTER (WHERE r.intended),
		array_agg(format('%s %s (%s) %s %s', r.principal_kind, r.principal_id, r.principal_label, r.change, r.permission_name)
			ORDER BY r.principal_kind, r.principal_id, r.permission_name, r.change) FILTER (WHERE NOT r.intended)
	INTO unexpected_count, intended_count, lines
	FROM (
		SELECT d.*, EXISTS (
			SELECT 1 FROM jsonb_array_elements(COALESCE(intentional, '[]'::JSONB)) e
			WHERE e->>'permission' = d.permission_name AND e->>'change' = d.change
		) AS intended
		FROM permission_upgrade_differences(snapshot, gates) d
	) r;

	IF unexpected_count > 0 THEN
		-- The report is in the message, not only in DETAIL, because PDO's exception message
		-- carries the primary message alone and bin/victual-migrate prints that.
		RAISE EXCEPTION E'%: % resolved permission change(s) are not on the intentional-change list, so nothing was changed:\n%', context, unexpected_count,
			array_to_string(lines[1:200], E'\n') || CASE WHEN unexpected_count > 200 THEN format(E'\n... and %s more', unexpected_count - 200) ELSE '' END
			USING ERRCODE = 'VP057';
	END IF;

	RETURN intended_count;
END
$fn$;
