-- Before the cut-over at 0322: 0310.
CREATE OR REPLACE FUNCTION trg_consumption_event_transaction_roles() RETURNS TRIGGER AS $$
BEGIN
	IF NEW.linked_transaction_id IS NOT NULL THEN
		PERFORM pg_advisory_xact_lock(hashtextextended('consumption_event_transaction:' || NEW.linked_transaction_id, 0));

		IF NEW.transaction_id = NEW.linked_transaction_id THEN
			RAISE EXCEPTION 'A consumption event cannot be linked to its own booking transaction'
				USING ERRCODE = '23505';
		END IF;

		IF EXISTS (SELECT 1 FROM consumption_events o
			WHERE o.transaction_id = NEW.linked_transaction_id AND o.id <> NEW.id
				AND NOT (o.source_system = 'manual' AND o.user_id = NEW.user_id AND o.linked_transaction_id IS NULL)) THEN
			RAISE EXCEPTION 'The transaction is already the booking of another consumption event'
				USING ERRCODE = '23505';
		END IF;
	END IF;

	IF NEW.transaction_id IS NOT NULL THEN
		PERFORM pg_advisory_xact_lock(hashtextextended('consumption_event_transaction:' || NEW.transaction_id, 0));

		IF EXISTS (SELECT 1 FROM consumption_events o
			WHERE o.linked_transaction_id = NEW.transaction_id AND o.id <> NEW.id
				AND NOT (NEW.source_system = 'manual' AND NEW.user_id = o.user_id AND NEW.linked_transaction_id IS NULL)) THEN
			RAISE EXCEPTION 'The transaction is already linked to another consumption event'
				USING ERRCODE = '23505';
		END IF;
	END IF;

	RETURN NEW;
END;
$$ LANGUAGE plpgsql;
