-- Before the cut-over at 0322: 0278.
CREATE OR REPLACE TRIGGER check_product_group_parent BEFORE INSERT OR UPDATE OF parent_product_group_id ON product_groups
FOR EACH ROW EXECUTE FUNCTION trg_product_groups_check_parent();
