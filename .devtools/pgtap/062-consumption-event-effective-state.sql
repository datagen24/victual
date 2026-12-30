BEGIN;
SELECT plan(12);

INSERT INTO quantity_units (name) VALUES ('Effective state tablet');
INSERT INTO locations (name) VALUES ('Effective state location');
INSERT INTO products (name, location_id, qu_id_purchase, qu_id_stock, qu_id_consume, qu_id_price)
SELECT 'Effective state product', l.id, q.id, q.id, q.id, q.id
FROM locations l, quantity_units q WHERE l.name = 'Effective state location' AND q.name = 'Effective state tablet';

INSERT INTO stock_log (product_id, amount, stock_id, transaction_type, transaction_id, undone, user_id)
SELECT p.id, -1, 'effective-state-lot', 'consume', tx, undone, 1
FROM products p CROSS JOIN (VALUES ('ce-live', 0), ('ce-mixed', 0), ('ce-mixed', 1), ('ce-undone', 1)) ledger(tx, undone)
WHERE p.name = 'Effective state product';

SELECT results_eq(
	format('SELECT * FROM consumption_event_effective_state(%L, %L, %L)', stored_state, stored_reason, tx),
	format('VALUES (%L::TEXT, %L::TEXT)', expected_state, expected_reason),
	description
)
FROM (VALUES
	('booked', NULL, 'ce-live', 'booked', NULL, 'All bookings remain live'),
	('booked', NULL, 'ce-mixed', 'needs_review', 'partially_undone', 'Some bookings have been undone'),
	('booked', NULL, 'ce-undone', 'undone', NULL, 'All bookings have been undone'),
	('booked', NULL, 'ce-empty', 'booked', NULL, 'A booked event with no ledger rows stays booked'),
	('needs_review', 'partially_undone', 'ce-live', 'booked', NULL, 'Only live bookings remain after a product deletion'),
	('needs_review', 'partially_undone', 'ce-mixed', 'needs_review', 'partially_undone', 'The remaining booking is still live'),
	('needs_review', 'partially_undone', 'ce-undone', 'undone', NULL, 'The last remaining booking was undone'),
	('needs_review', 'partially_undone', 'ce-empty', 'booked', NULL, 'All products were deleted after a partial undo'),
	('needs_review', 'partially_undone', NULL, 'needs_review', 'partially_undone', 'A partial undo without a transaction retains its reason'),
	('needs_review', 'source_deleted', 'ce-undone', 'needs_review', 'source_deleted', 'Another review reason survives journal undo'),
	('linked', NULL, 'ce-undone', 'linked', NULL, 'A linked event retains its state'),
	('undone', NULL, 'ce-live', 'undone', NULL, 'A stored undo retains its state')
) cases(stored_state, stored_reason, tx, expected_state, expected_reason, description);

SELECT * FROM finish();
ROLLBACK;
