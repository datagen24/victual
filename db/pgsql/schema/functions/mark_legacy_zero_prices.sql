-- Before the cut-over at 0322: 0315.
--
-- One definition of the reading, for this upgrade and for every import after it
-- (DatabaseImporter::MarkLegacyZeroPrices()). Under 'unknown' it marks every row priced
-- exactly 0; under 'known' it marks nothing and counts the zeros left as known. Either way it
-- records the rule and the counts, and returns them. An upgrade with no zero writes no report.
-- It changes no price, and it leaves triggers to its caller: the importer runs it with them off.
CREATE OR REPLACE FUNCTION mark_legacy_zero_prices(p_source TEXT, p_policy TEXT, OUT stock_rows INTEGER, OUT stock_log_rows INTEGER) AS $$
BEGIN
	IF p_policy = 'unknown' THEN
		UPDATE stock_log SET legacy_zero_price = 1 WHERE price = 0 AND legacy_zero_price = 0;
		UPDATE stock SET legacy_zero_price = 1 WHERE price = 0 AND legacy_zero_price = 0;
		SELECT count(*) INTO stock_rows FROM stock WHERE legacy_zero_price = 1;
		SELECT count(*) INTO stock_log_rows FROM stock_log WHERE legacy_zero_price = 1;
	ELSIF p_policy = 'known' THEN
		SELECT count(*) INTO stock_rows FROM stock WHERE price = 0 AND legacy_zero_price = 0;
		SELECT count(*) INTO stock_log_rows FROM stock_log WHERE price = 0 AND legacy_zero_price = 0;
	ELSE
		RAISE EXCEPTION 'legacy zero price policy must be unknown or known, not %', p_policy;
	END IF;

	IF p_source = 'import' OR stock_rows > 0 OR stock_log_rows > 0 THEN
		INSERT INTO price_interpretation_reports (source, policy, rule, stock_rows, stock_log_rows)
		VALUES (p_source, p_policy,
			CASE p_policy
				WHEN 'unknown' THEN 'Every price of 0 stored by an earlier release or a source database is read as unknown (legacy_zero_price = 1), because a blank price was stored as 0. Stored prices are unchanged.'
				ELSE 'Every imported price of 0 is read as a known zero (--legacy-zero-prices=known), including any that were never entered. Stored prices are unchanged.'
			END,
			stock_rows, stock_log_rows);
	END IF;
END;
$$ LANGUAGE plpgsql;
