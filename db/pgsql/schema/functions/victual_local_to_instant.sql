-- Before the cut-over at 0322: 0301.
CREATE OR REPLACE FUNCTION victual_local_to_instant(wall timestamp without time zone, zone text, strict boolean)
RETURNS timestamptz
LANGUAGE plpgsql STABLE PARALLEL SAFE
AS $fn$
DECLARE
	naive timestamptz := wall AT TIME ZONE 'UTC';
	off_before interval;
	off interval;
	candidate timestamptz;
	best timestamptz := NULL;
BEGIN
	IF wall IS NULL THEN
		RETURN NULL;
	END IF;
	IF NOT isfinite(wall) THEN
		RAISE EXCEPTION 'victual_local_to_instant: % is not a finite wall clock', wall;
	END IF;

	off_before := ((naive - interval '26 hours') AT TIME ZONE zone) - ((naive - interval '26 hours') AT TIME ZONE 'UTC');

	FOREACH off IN ARRAY ARRAY[
		off_before,
		(naive AT TIME ZONE zone) - (naive AT TIME ZONE 'UTC'),
		((naive + interval '26 hours') AT TIME ZONE zone) - ((naive + interval '26 hours') AT TIME ZONE 'UTC')
	]
	LOOP
		candidate := naive - off;
		IF (candidate AT TIME ZONE zone) = wall AND (best IS NULL OR candidate < best) THEN
			best := candidate;
		END IF;
	END LOOP;

	IF best IS NOT NULL OR strict THEN
		RETURN best;
	END IF;

	RETURN naive - off_before;
END
$fn$;

GRANT EXECUTE ON FUNCTION victual_local_to_instant(TIMESTAMP, TEXT, BOOLEAN) TO {{role:mqtt_publisher}};
