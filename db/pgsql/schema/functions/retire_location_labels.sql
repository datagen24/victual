-- Before the cut-over at 0322: 0269, 0296.
CREATE OR REPLACE FUNCTION retire_location_labels() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
	v_uid TEXT;
BEGIN
	UPDATE labels SET retired_at = CURRENT_TIMESTAMP, target_id = NULL,
		retirement_snapshot = jsonb_build_object('id', OLD.id, 'name', OLD.name)
	WHERE kind = 'location' AND target_id = OLD.id AND retired_at IS NULL
	RETURNING uid INTO v_uid;
	IF v_uid IS NOT NULL THEN
		PERFORM cancel_queued_label_jobs(v_uid);
	END IF;
	RETURN OLD;
END
$$;
