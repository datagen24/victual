-- Before the cut-over at 0322: 0303.
CREATE OR REPLACE FUNCTION record_stock_label_retirement() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
	v_row BIGINT := (NEW.retirement_snapshot ->> 'id')::BIGINT;
	v_amount DOUBLE PRECISION := (NEW.retirement_snapshot ->> 'amount')::DOUBLE PRECISION;
	v_booking_text TEXT := current_setting('victual.retiring_booking_id', true);
	v_window_text TEXT := current_setting('victual.label_revival_window_seconds', true);
	v_booking BIGINT;
	v_window BIGINT;
	v_product BIGINT;
	v_booked DOUBLE PRECISION;
	v_through BIGINT;
BEGIN
	IF victual_tracing() THEN
		PERFORM victual_trace(TG_NAME, 'enter', jsonb_build_object('op', TG_OP, 'table', TG_TABLE_NAME, 'uid', NEW.uid));
	END IF;

	-- A malformed setting is treated exactly like a missing one: unproven, never an error that
	-- would abort the consumption it describes.
	IF v_booking_text ~ '^[0-9]{1,18}$' AND v_window_text ~ '^[0-9]{1,9}$' THEN
		v_booking := v_booking_text::BIGINT;
		v_window := v_window_text::BIGINT;
	END IF;

	IF v_booking IS NOT NULL AND v_window > 0 AND v_row IS NOT NULL AND v_amount IS NOT NULL THEN
		SELECT l.product_id, -l.amount INTO v_product, v_booked
		FROM stock_log l
		WHERE l.id = v_booking AND l.stock_row_id = v_row AND l.undone = 0 AND l.amount < 0
			AND l.transaction_type IN ('consume', 'inventory-correction');
		IF FOUND AND stock_amounts_equal(v_booked, v_amount) THEN
			SELECT COALESCE(MAX(j.id), 0) INTO v_through FROM print_jobs j WHERE j.label_uid = NEW.uid;
			INSERT INTO stock_label_retirements (label_uid, retired_at, snapshot, cause, import_epoch, booking_id,
				product_id, amount, jobs_through_id, revivable_until)
			VALUES (NEW.uid, NEW.retired_at, NEW.retirement_snapshot, 'consumption', label_current_import_epoch(), v_booking,
				v_product, v_booked, v_through, NEW.retired_at + make_interval(secs => v_window));
			RETURN NULL;
		END IF;
	END IF;

	INSERT INTO stock_label_retirements (label_uid, retired_at, snapshot, cause, import_epoch, outcome, reason, closed_at)
	VALUES (NEW.uid, NEW.retired_at, NEW.retirement_snapshot, 'unproven', label_current_import_epoch(), 'declined', 'unproven',
		NEW.retired_at);
	RETURN NULL;
END
$$;
