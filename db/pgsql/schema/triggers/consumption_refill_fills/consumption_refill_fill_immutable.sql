-- Before the cut-over at 0322: 0307.
CREATE OR REPLACE TRIGGER consumption_refill_fill_immutable BEFORE UPDATE ON consumption_refill_fills
FOR EACH ROW EXECUTE FUNCTION trg_consumption_refill_fill_immutable();
