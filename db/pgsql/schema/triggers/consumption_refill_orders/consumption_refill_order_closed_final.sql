-- Before the cut-over at 0322: 0307.
CREATE OR REPLACE TRIGGER consumption_refill_order_closed_final BEFORE UPDATE ON consumption_refill_orders
FOR EACH ROW EXECUTE FUNCTION trg_consumption_refill_order_closed_final();
