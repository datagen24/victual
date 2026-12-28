-- Before the cut-over at 0322: 0310.
CREATE OR REPLACE TRIGGER consumption_event_transaction_roles BEFORE INSERT OR UPDATE OF transaction_id, linked_transaction_id, user_id, source_system ON consumption_events
FOR EACH ROW EXECUTE FUNCTION trg_consumption_event_transaction_roles();
