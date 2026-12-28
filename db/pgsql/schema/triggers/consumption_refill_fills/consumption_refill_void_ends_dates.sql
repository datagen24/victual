-- Before the cut-over at 0322: 0307.
CREATE OR REPLACE TRIGGER consumption_refill_void_ends_dates AFTER UPDATE OF voided_at ON consumption_refill_fills
FOR EACH ROW WHEN (OLD.voided_at IS NULL AND NEW.voided_at IS NOT NULL)
EXECUTE FUNCTION trg_consumption_refill_void_ends_dates();
