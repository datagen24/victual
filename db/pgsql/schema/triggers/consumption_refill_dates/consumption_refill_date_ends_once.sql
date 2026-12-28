-- Before the cut-over at 0322: 0307.
CREATE OR REPLACE TRIGGER consumption_refill_date_ends_once BEFORE UPDATE ON consumption_refill_dates
FOR EACH ROW EXECUTE FUNCTION trg_consumption_refill_date_ends_once();
