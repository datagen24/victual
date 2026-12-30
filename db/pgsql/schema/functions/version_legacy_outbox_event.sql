-- The insert trigger calls this only for the two contracts an older host wrote without a version.
CREATE OR REPLACE FUNCTION version_legacy_outbox_event() RETURNS trigger
LANGUAGE plpgsql AS $fn$
BEGIN
    IF victual_tracing() THEN
        PERFORM victual_trace(TG_NAME, 'enter', jsonb_build_object('op', TG_OP, 'table', TG_TABLE_NAME, 'id', NEW.id));
    END IF;

    NEW.event_version := 1;
    RETURN NEW;
END
$fn$;
