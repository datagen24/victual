-- Before the cut-over at 0322: 0307.
CREATE OR REPLACE TRIGGER consumption_refill_date_not_before_fill BEFORE INSERT ON consumption_refill_dates
FOR EACH ROW EXECUTE FUNCTION trg_consumption_refill_date_not_before_fill();
