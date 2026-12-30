CREATE OR REPLACE TRIGGER outbox_version_legacy_event BEFORE INSERT ON outbox
FOR EACH ROW WHEN (NEW.event_version IS NULL AND NEW.event_type IN ('stock.transaction_booked', 'label.print_requested'))
EXECUTE FUNCTION version_legacy_outbox_event();
