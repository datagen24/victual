-- Before the cut-over at 0322: 0278.
CREATE OR REPLACE TRIGGER guard_product_group_children BEFORE DELETE ON product_groups
FOR EACH ROW EXECUTE FUNCTION trg_product_groups_guard_children();
