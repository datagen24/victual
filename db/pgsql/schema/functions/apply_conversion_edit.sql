-- A NULL patch supplies the typed factor directly. Otherwise keep every
-- omitted field, including the factor, from the row locked after any wait.
CREATE OR REPLACE FUNCTION apply_conversion_edit(p_id integer, p_fields jsonb, p_factor double precision)
RETURNS victual_auth.domain_result LANGUAGE plpgsql VOLATILE SECURITY INVOKER AS $$
DECLARE
	result victual_auth.domain_result := (true, NULL, '{}'::jsonb, 'true'::jsonb);
	target public.quantity_unit_conversions;
	candidate public.quantity_unit_conversions;
	inverse public.quantity_unit_conversions;
	units integer[];
	excluded integer[];
	inverse_factor double precision;
	wait_id integer := p_id;
	next_id integer;
	disjoint boolean;
	affected_products integer[];
BEGIN
	IF p_fields IS NOT NULL THEN
		IF jsonb_typeof(p_fields) <> 'object' OR EXISTS (SELECT FROM jsonb_each(p_fields) f
			WHERE f.key NOT IN ('factor', 'from_qu_id', 'to_qu_id', 'product_id')
				OR jsonb_typeof(f.value) IN ('array', 'object')) THEN
			RAISE EXCEPTION 'Unknown or nonscalar conversion field' USING ERRCODE = '22023';
		END IF;
		-- UPDATE casts supplied fields even if the row has been removed.
		PERFORM jsonb_populate_record(NULL::public.quantity_unit_conversions, p_fields);
	END IF;

	LOCK TABLE public.quantity_unit_conversions IN ROW EXCLUSIVE MODE;
	-- An editor can start on either direction. Never wait for another
	-- conversion row while holding provisional row and advisory locks.
	LOOP
		BEGIN
			next_id := NULL;
			excluded := NULL;
			PERFORM FROM public.quantity_unit_conversions WHERE id = wait_id FOR NO KEY UPDATE;
			next_id := p_id;
			SELECT * INTO target FROM public.quantity_unit_conversions WHERE id = p_id FOR NO KEY UPDATE NOWAIT;
			IF NOT FOUND THEN
				RETURN result;
			END IF;

			IF p_fields IS NULL THEN
				candidate := target;
				candidate.factor := p_factor;
			ELSE
				candidate := jsonb_populate_record(target, p_fields);
			END IF;
			PERFORM public.assert_conversion_update_unique(p_id, candidate.from_qu_id, candidate.to_qu_id, candidate.product_id);
			-- Preserve NOT NULL and the positive finite CHECK before the range refusal.
			IF candidate.from_qu_id IS NULL OR candidate.to_qu_id IS NULL OR candidate.factor IS NULL
				OR candidate.factor <= 0 OR candidate.factor >= 'Infinity'::double precision THEN
				EXIT;
			END IF;
			IF NOT public.quantity_unit_conversion_factor_in_range(candidate.factor) THEN
				RETURN (false, 'VQ954'::text, '{}'::jsonb, NULL::jsonb)::victual_auth.domain_result;
			END IF;

			next_id := NULL;
			units := public.lock_conversion_write_paths(candidate.from_qu_id, candidate.to_qu_id, target.from_qu_id, target.to_qu_id);
			FOR next_id IN
				SELECT id FROM public.quantity_unit_conversions
				WHERE id <> p_id AND (from_qu_id = ANY(units) OR to_qu_id = ANY(units))
				ORDER BY id
			LOOP
				PERFORM FROM public.quantity_unit_conversions WHERE id = next_id FOR SHARE NOWAIT;
			END LOOP;
			next_id := NULL;
			-- A concurrent insert or move can have taken the destination.
			PERFORM public.assert_conversion_update_unique(p_id, candidate.from_qu_id, candidate.to_qu_id, candidate.product_id);
			excluded := ARRAY[p_id];
			inverse_factor := NULL;
			FOR inverse IN
				SELECT * FROM public.quantity_unit_conversions WHERE id <> p_id
					AND from_qu_id = target.to_qu_id AND to_qu_id = target.from_qu_id
					AND product_id IS NOT DISTINCT FROM target.product_id
			LOOP
				-- Historical duplicates and self-edges reach the native inverse duplicate check.
				IF cardinality(excluded) > 1 OR candidate.from_qu_id = candidate.to_qu_id THEN
					excluded := NULL;
					EXIT;
				END IF;
				next_id := inverse.id;
				PERFORM FROM public.quantity_unit_conversions WHERE id = next_id FOR NO KEY UPDATE NOWAIT;
				next_id := NULL;
				PERFORM public.assert_conversion_update_unique(inverse.id, candidate.to_qu_id, candidate.from_qu_id, candidate.product_id);
				excluded := array_append(excluded, inverse.id);
				inverse_factor := CASE WHEN candidate.product_id IS DISTINCT FROM target.product_id AND candidate.factor = target.factor
					THEN inverse.factor ELSE 1 / candidate.factor END;
			END LOOP;
			EXIT;
		EXCEPTION WHEN lock_not_available THEN
			IF next_id IS NULL THEN
				RAISE;
			END IF;
			wait_id := next_id;
		END;
	END LOOP;

	IF excluded IS NOT NULL THEN
		disjoint := target.from_qu_id NOT IN (candidate.from_qu_id, candidate.to_qu_id)
			AND target.to_qu_id NOT IN (candidate.from_qu_id, candidate.to_qu_id);
		IF disjoint THEN
			LOCK TABLE public.cache__quantity_unit_conversions_resolved IN SHARE ROW EXCLUSIVE MODE;
		END IF;
		result := public.check_conversion_change(candidate.from_qu_id, candidate.to_qu_id, NULL, excluded,
			candidate.from_qu_id, candidate.to_qu_id, candidate.factor, candidate.product_id, inverse_factor);
		IF result.ok AND disjoint THEN
			-- A moved shortcut can expose an invalid route at the old endpoints.
			-- The first refresh replaces paths through the new pair. The
			-- second sees both retained rows and the newly reachable products.
			affected_products := ARRAY(
				SELECT product_id FROM public.cache__quantity_unit_conversions_resolved
				WHERE (from_qu_id IN (target.from_qu_id, target.to_qu_id) OR to_qu_id IN (target.from_qu_id, target.to_qu_id))
					AND path NOT LIKE '%/' || candidate.from_qu_id::text || '/%'
					AND path NOT LIKE '%/' || candidate.to_qu_id::text || '/%'
				UNION
				SELECT product_id FROM public.resolve_conversion_change(excluded, candidate.from_qu_id, candidate.to_qu_id,
					candidate.factor, candidate.product_id, inverse_factor)
				WHERE (path LIKE '%/' || candidate.from_qu_id::text || '/%' OR path LIKE '%/' || candidate.to_qu_id::text || '/%')
					AND (from_qu_id IN (target.from_qu_id, target.to_qu_id, candidate.from_qu_id, candidate.to_qu_id)
						OR to_qu_id IN (target.from_qu_id, target.to_qu_id, candidate.from_qu_id, candidate.to_qu_id))
			);
			result := public.check_conversion_change(target.from_qu_id, target.to_qu_id, affected_products, excluded,
				candidate.from_qu_id, candidate.to_qu_id, candidate.factor, candidate.product_id, inverse_factor);
		END IF;
	END IF;

	IF result.ok THEN
		UPDATE public.quantity_unit_conversions SET factor = candidate.factor,
			from_qu_id = candidate.from_qu_id, to_qu_id = candidate.to_qu_id, product_id = candidate.product_id
		WHERE id = p_id;
	END IF;
	RETURN result;
END;
$$;
