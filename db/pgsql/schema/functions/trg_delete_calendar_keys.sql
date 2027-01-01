-- A feed serves a particular subject. Reusing the subject's user id must
-- never revive a subscription. Label credentials outlive their provisioner.
CREATE OR REPLACE FUNCTION trg_delete_calendar_keys() RETURNS TRIGGER
LANGUAGE plpgsql AS $fn$
BEGIN
	PERFORM pg_advisory_xact_lock(334, 42);
	DELETE FROM public.api_keys WHERE user_id = OLD.id AND key_type = 'special-purpose-calendar-ical';
	RETURN OLD;
END
$fn$;
