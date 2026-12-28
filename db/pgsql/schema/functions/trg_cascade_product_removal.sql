-- Before the cut-over at 0322: baseline, 0279, 0295, 0296.
--
-- Redefines #624's own redefinition of trg_cascade_product_removal (migrations/0279.pgsql.sql,
-- 0295 per PR #624) a second time. Every line below the FOR loop's own body is #624's body
-- verbatim (issue #558's fix: retire a deleted product's stock-entry labels with OLD.name
-- before the cascade deletes the stock rows). Two additions: the PERFORM before the labels
-- UPDATE (see its own comment - PR #626 review, second delta round), and the FOR loop itself,
-- which walks every label that UPDATE actually retired - there can be more than one, one per
-- stock row the product held - and cancels that label's own queued jobs the same way the five
-- single-row triggers above do.
--
-- LOCK ORDER (PR #626 review, second delta round): every other retirement site locks its
-- entity row before it ever touches `labels` - a direct `DELETE FROM stock`, `DELETE FROM
-- locations`, etc. all lock that row as part of the DELETE itself, before their BEFORE DELETE
-- trigger runs. This site did not: `UPDATE labels ... FROM stock s ... WHERE s.product_id =
-- OLD.id` reads `stock` through a join, which takes no lock on the rows it reads, and the
-- `DELETE FROM stock` below - which would have locked them - ran *after* labels were already
-- retired and their jobs already cancelled. That let LabelOperationsService::RevisedPrint()
-- (kind='stock_entry') read a label as still live, queue a new job, and commit *after* this
-- trigger's cancellation had already run over "whatever was queued at that moment" - a job
-- that then sat queued forever, D2 violated, because RevisedPrint()'s own lock order
-- (Issue()'s entity FOR UPDATE, then AssertLabelLive()'s labels FOR SHARE - see
-- LabelOperationsService.php) had nothing on this side to serialise against. The PERFORM
-- below locks every affected stock row first, in a stable order, closing that gap: a
-- concurrent RevisedPrint('stock_entry', S) either gets there first (this PERFORM then waits
-- for it to finish, sees whatever job it created, and cancels it) or gets there second
-- (blocks on this PERFORM until the whole cascade, including cancellation, commits, then
-- finds the label already retired and refuses).
CREATE OR REPLACE FUNCTION trg_cascade_product_removal() RETURNS TRIGGER AS $$
DECLARE
	r RECORD;
BEGIN
	PERFORM 1 FROM stock WHERE product_id = OLD.id ORDER BY id FOR UPDATE;

	FOR r IN
		UPDATE labels
		SET retired_at = CURRENT_TIMESTAMP, target_id = NULL,
			retirement_snapshot = jsonb_build_object(
				'id', s.id,
				'product_name', OLD.name,
				'best_before_date', s.best_before_date,
				'amount', s.amount)
		FROM stock s
		WHERE labels.kind = 'stock_entry'
			AND labels.target_id = s.id
			AND labels.retired_at IS NULL
			AND s.product_id = OLD.id
		RETURNING labels.uid
	LOOP
		PERFORM cancel_queued_label_jobs(r.uid);
	END LOOP;

	DELETE FROM stock
	WHERE product_id = OLD.id;

	DELETE FROM stock_log
	WHERE product_id = OLD.id;

	DELETE FROM product_barcodes
	WHERE product_id = OLD.id;

	DELETE FROM quantity_unit_conversions
	WHERE product_id = OLD.id;

	DELETE FROM recipes_pos
	WHERE product_id = OLD.id;

	UPDATE recipes
	SET product_id = NULL
	WHERE product_id = OLD.id;

	DELETE FROM meal_plan
	WHERE product_id = OLD.id
		AND type = 'product';

	DELETE FROM shopping_list
	WHERE product_id = OLD.id;

	DELETE FROM userfield_values
	WHERE object_id = OLD.id::text
		AND field_id IN (SELECT id FROM userfields WHERE entity = 'products');

	DELETE FROM product_substitutions
	WHERE from_product_id = OLD.id
		OR to_product_id = OLD.id;

	RETURN NULL;
END;
$$ LANGUAGE plpgsql;
