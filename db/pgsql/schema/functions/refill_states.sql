-- @depends: consumption_recipe_rights, refill_estimate, refill_status
-- The host supplies its locked candidate ids in presentation order and the user's resolved lead.
-- Recheck the user's rights without admitting a recipe that was absent from that candidate set.
CREATE OR REPLACE FUNCTION refill_states(
	p_user_id INTEGER, p_as_of DATE, p_locked_ids INTEGER[], p_user_lead INTEGER, p_notices_only BOOLEAN
)
RETURNS TABLE (
	candidate_position BIGINT, recipe_id INTEGER, recipe_name TEXT, fill_id INTEGER, filled_on DATE, supplied_days INTEGER,
	rule_kind TEXT, rule_parameter INTEGER, explicit_date DATE, order_id INTEGER, ordered_on DATE,
	lead_days INTEGER, reorder_date DATE, source TEXT, reason TEXT, status TEXT, warning_date DATE, days_overdue INTEGER,
	check_calendar BOOLEAN, include_row BOOLEAN
)
LANGUAGE sql STABLE SECURITY INVOKER AS $$
	WITH states AS (
		SELECT candidate.candidate_position, r.id AS recipe_id, r.name AS recipe_name,
			fill.id AS fill_id, fill.filled_on, fill.supplied_days, settings.rule_kind, settings.rule_parameter,
			live_date.reorder_on AS explicit_date, ord.id AS order_id, ord.ordered_on,
			COALESCE(settings.warning_lead_days, p_user_lead) AS lead_days,
			estimate.reorder_date, estimate.source, estimate.reason, state.status, state.warning_date, state.days_overdue,
			-- Stored DATE permits infinities and years beyond PHP's four digits. Near either end
			-- its arithmetic can also produce year zero or throw. Preserve those reads in PHP.
			COALESCE(fill.filled_on < DATE '0001-01-01' + 730, false)
				OR COALESCE(estimate.reorder_date > DATE '9999-12-31', false)
				OR COALESCE(state.warning_date < DATE '0001-01-01', false)
				OR COALESCE(ord.ordered_on NOT BETWEEN DATE '0001-01-01' AND DATE '9999-12-31', false) AS check_calendar
		FROM unnest(p_locked_ids) WITH ORDINALITY AS candidate(id, candidate_position)
		JOIN public.consumption_recipes r ON r.id = candidate.id
		LEFT JOIN public.consumption_refill_settings settings ON settings.recipe_id = r.id
		LEFT JOIN LATERAL (
			SELECT f.id, f.filled_on, f.supplied_days FROM public.consumption_refill_fills f
			WHERE f.recipe_id = r.id AND f.voided_at IS NULL ORDER BY f.filled_on DESC, f.id DESC LIMIT 1
		) fill ON true
		LEFT JOIN public.consumption_refill_dates live_date ON live_date.recipe_id = r.id
			AND live_date.fill_id = fill.id AND live_date.ended_at IS NULL
		LEFT JOIN public.consumption_refill_orders ord ON ord.recipe_id = r.id AND ord.state = 'open'
		CROSS JOIN LATERAL public.refill_estimate(fill.filled_on, fill.supplied_days, settings.rule_kind, settings.rule_parameter, live_date.reorder_on) estimate
		CROSS JOIN LATERAL public.refill_status(estimate.reorder_date, COALESCE(settings.warning_lead_days, p_user_lead), p_as_of, ord.id IS NOT NULL) state
		WHERE EXISTS (SELECT 1 FROM public.consumption_recipe_rights rights WHERE rights.user_id = p_user_id AND rights.recipe_id = r.id)
	), selected AS (
		SELECT states.*, NOT p_notices_only OR (states.status IN ('approaching', 'due') AND NOT EXISTS (
			SELECT 1 FROM public.consumption_refill_acks ack WHERE ack.user_id = p_user_id AND ack.recipe_id = states.recipe_id
				AND ack.kind = states.status AND ack.reorder_date = states.reorder_date
		)) AS include_row
		FROM states
	)
	SELECT * FROM selected WHERE include_row OR check_calendar;
$$;
