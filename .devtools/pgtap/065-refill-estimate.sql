-- Port the typed calendar and rule cases from RefillEstimatorTest (ADR-0042).
BEGIN;
SELECT plan(89);

SET LOCAL TIME ZONE 'America/New_York';

SELECT results_eq(
	format('SELECT * FROM refill_estimate(%L::date, %L::integer, %L, %L::integer, %L::date)',
		filled_on, supplied_days, rule_kind, rule_parameter, explicit_date),
	format('VALUES (%L::date, %L::text, %L::text)', reorder_date, source, reason),
	description
)
FROM (VALUES
	('2026-01-01', 30, NULL, NULL, NULL, '2026-01-17', 'fallback', NULL, '30-day fallback'),
	('2026-01-01', 90, NULL, NULL, NULL, '2026-03-18', 'fallback', NULL, '90-day fallback'),
	('2027-12-20', 90, NULL, NULL, NULL, '2028-03-05', 'fallback', NULL, 'Fallback crosses year end and leap day'),
	('2028-02-20', 30, NULL, NULL, NULL, '2028-03-07', 'fallback', NULL, 'Fallback crosses leap day'),
	('2026-05-01', 45, NULL, NULL, NULL, '2026-06-01', 'fallback', NULL, 'Fallback lands on the first day of the next month'),
	('2026-01-31', 30, NULL, NULL, NULL, '2026-02-16', 'fallback', NULL, 'Fall back from the last day of a month'),
	('2028-02-29', 90, NULL, NULL, NULL, '2028-05-15', 'fallback', NULL, 'Fall back from leap day'),
	('2026-06-10', 15, NULL, NULL, NULL, '2026-06-11', 'fallback', NULL, '15 days is the shortest fallback supply'),
	('2026-01-01', 730, NULL, NULL, NULL, '2027-12-18', 'fallback', NULL, '730 days is the longest supply'),
	('2026-01-01', 90, 'fixed_interval', 60, '2026-02-10', '2026-02-10', 'explicit', NULL, 'An explicit date wins over a valid rule'),
	('2026-01-01', NULL, 'fraction_elapsed', 100, '2026-01-20', '2026-01-20', 'explicit', NULL, 'An explicit date bypasses an invalid rule and missing supply'),
	('2026-01-01', 30, NULL, NULL, '2026-01-01', '2026-01-01', 'explicit', NULL, 'An explicit date can equal the fill date'),
	('2026-01-01', 90, 'fixed_interval', 60, NULL, '2026-03-02', 'rule:fixed_interval', NULL, 'A valid rule wins over the fallback'),
	('2026-01-01', 90, 'days_before_end', 21, NULL, '2026-03-11', 'rule:days_before_end', NULL, 'Days before end subtracts from the end of supply'),
	('2026-01-01', 90, 'days_before_end', 0, NULL, '2026-04-01', 'rule:days_before_end', NULL, 'Zero days before end uses the end of supply'),
	('2026-01-01', 30, 'fixed_interval', 28, NULL, '2026-01-29', 'rule:fixed_interval', NULL, 'Fixed interval ignores a 30-day supply'),
	('2026-01-01', 90, 'fixed_interval', 28, NULL, '2026-01-29', 'rule:fixed_interval', NULL, 'Fixed interval ignores a 90-day supply'),
	('2026-01-01', NULL, 'fixed_interval', 28, NULL, '2026-01-29', 'rule:fixed_interval', NULL, 'Fixed interval ignores a missing supply'),
	('2026-01-01', 2147483647, 'fixed_interval', 1, NULL, '2026-01-02', 'rule:fixed_interval', NULL, 'The smallest fixed interval ignores an out-of-range supply'),
	('2200-12-31', NULL, 'fixed_interval', 730, NULL, '2202-12-31', 'rule:fixed_interval', NULL, 'The largest fixed interval can produce a date after 2200'),
	('2026-01-01', 90, 'fraction_elapsed', 75, NULL, '2026-03-09', 'rule:fraction_elapsed', NULL, '75 percent of 90 days is 67 days'),
	('2028-01-02', 100, 'fraction_elapsed', 58, NULL, '2028-02-29', 'rule:fraction_elapsed', NULL, '58 percent of 100 days lands on leap day'),
	('2026-01-01', 30, 'fraction_elapsed', 50, NULL, '2026-01-16', 'rule:fraction_elapsed', NULL, 'A whole-day fraction'),
	('2026-01-01', 31, 'fraction_elapsed', 50, NULL, '2026-01-16', 'rule:fraction_elapsed', NULL, 'A fractional day rounds down'),
	('2026-01-01', 100, 'fraction_elapsed', 99, NULL, '2026-04-10', 'rule:fraction_elapsed', NULL, 'The maximum percent is 99'),
	('2026-01-01', 100, 'fraction_elapsed', 1, NULL, '2026-01-02', 'rule:fraction_elapsed', NULL, 'The minimum percent is 1'),
	('2026-01-01', 730, 'fraction_elapsed', 99, NULL, '2027-12-24', 'rule:fraction_elapsed', NULL, 'The largest valid product truncates to 722 days'),
	('2026-03-07', NULL, 'fixed_interval', 2, NULL, '2026-03-09', 'rule:fixed_interval', NULL, 'Fixed interval crosses a daylight-saving change'),
	(NULL, NULL, 'fixed_interval', 30, '2026-03-01', NULL, NULL, 'no_fill', 'No fill takes precedence over an explicit date and rule'),
	('infinity', 30, 'fixed_interval', 0, NULL, NULL, NULL, 'no_fill', 'An unrepresentable fill takes precedence over an invalid rule'),
	('infinity', 30, 'fixed_interval', 0, '2026-03-01', '2026-03-01', 'explicit', NULL, 'An explicit date still wins when a stored fill date is unrepresentable'),
	('2026-01-01', 30, NULL, NULL, 'infinity', '2026-01-17', 'fallback', NULL, 'An unrepresentable explicit date falls through to the estimate'),
	('10000-01-01', 30, NULL, NULL, NULL, NULL, NULL, 'no_fill', 'A five-digit year is outside the PHP date format'),
	('2026-01-01', 0, 'days_before_end', 731, NULL, NULL, NULL, 'invalid_rule', 'An invalid rule takes precedence over an invalid supply'),
	('2026-01-01', 90, 'percent', 50, NULL, NULL, NULL, 'invalid_rule', 'Unknown rule kind'),
	('2026-01-01', 90, 'fixed_interval', NULL, NULL, NULL, NULL, 'invalid_rule', 'Missing rule parameter'),
	('2026-01-01', 90, NULL, 5, NULL, NULL, NULL, 'invalid_rule', 'Missing rule kind'),
	('2026-01-01', 90, 'days_before_end', -1, NULL, NULL, NULL, 'invalid_rule', 'Negative days before end'),
	('2026-01-01', 90, 'fixed_interval', 0, NULL, NULL, NULL, 'invalid_rule', 'Zero fixed interval'),
	('2026-01-01', 90, 'fixed_interval', 731, NULL, NULL, NULL, 'invalid_rule', 'Fixed interval over 730'),
	('2026-01-01', 90, 'fraction_elapsed', 0, NULL, NULL, NULL, 'invalid_rule', 'Zero percent elapsed'),
	('2026-01-01', 90, 'fraction_elapsed', 100, NULL, NULL, NULL, 'invalid_rule', '100 percent elapsed'),
	('2026-01-01', 0, NULL, NULL, NULL, NULL, NULL, 'invalid_supply', 'Zero supply'),
	('2026-01-01', 731, NULL, NULL, NULL, NULL, NULL, 'invalid_supply', 'Supply over 730'),
	('2026-01-01', NULL, NULL, NULL, NULL, NULL, NULL, 'invalid_supply', 'Missing supply'),
	('2026-01-01', -30, NULL, NULL, NULL, NULL, NULL, 'invalid_supply', 'Negative supply'),
	('2026-01-01', NULL, 'days_before_end', 7, NULL, NULL, NULL, 'invalid_supply', 'Days before end requires a supply'),
	('2026-01-01', 0, 'days_before_end', 7, NULL, NULL, NULL, 'invalid_supply', 'Days before end rejects zero supply'),
	('2026-01-01', 731, 'days_before_end', 7, NULL, NULL, NULL, 'invalid_supply', 'Days before end rejects a supply over 730'),
	('2026-01-01', -30, 'days_before_end', 7, NULL, NULL, NULL, 'invalid_supply', 'Days before end rejects negative supply'),
	('2026-01-01', NULL, 'fraction_elapsed', 80, NULL, NULL, NULL, 'invalid_supply', 'Fraction elapsed requires a supply'),
	('2026-01-01', 0, 'fraction_elapsed', 80, NULL, NULL, NULL, 'invalid_supply', 'Fraction elapsed rejects zero supply'),
	('2026-01-01', 731, 'fraction_elapsed', 80, NULL, NULL, NULL, 'invalid_supply', 'Fraction elapsed rejects a supply over 730'),
	('2026-01-01', -30, 'fraction_elapsed', 80, NULL, NULL, NULL, 'invalid_supply', 'Fraction elapsed rejects negative supply'),
	('2026-01-01', 2147483647, 'fraction_elapsed', 99, NULL, NULL, NULL, 'invalid_supply', 'Reject an out-of-range supply before multiplication'),
	('2026-01-01', 730, 'fraction_elapsed', 2147483647, NULL, NULL, NULL, 'invalid_rule', 'Reject an out-of-range percent before multiplication'),
	('2026-01-01', 14, NULL, NULL, NULL, NULL, NULL, 'result_not_after_fill', 'Fallback reaches the fill date with 14 supplied days'),
	('2026-01-01', 7, NULL, NULL, NULL, NULL, NULL, 'result_not_after_fill', 'Fallback precedes the fill date with seven supplied days'),
	('2026-01-01', 1, 'fraction_elapsed', 50, NULL, NULL, NULL, 'result_not_after_fill', 'A fraction floors to zero days'),
	('2026-01-01', 730, 'days_before_end', 730, NULL, NULL, NULL, 'result_not_after_fill', 'A maximum days-before-end rule can reach the fill date'),
	('2026-01-01', 30, 'days_before_end', 31, NULL, NULL, NULL, 'result_not_after_fill', 'Days before end can precede the fill date')
) cases(filled_on, supplied_days, rule_kind, rule_parameter, explicit_date, reorder_date, source, reason, description);

SELECT results_eq(
	format('SELECT * FROM refill_status(%L::date, %L::integer, %L::date, %L::boolean)',
		reorder_date, lead_days, as_of, has_open_order),
	format('VALUES (%L::text, %L::integer, %L::date)', status, days_overdue, warning_date),
	description
)
FROM (VALUES
	('2026-03-18', 7, '2026-03-10', false, 'ok', NULL, '2026-03-11', 'The day before the warning is ok'),
	('2026-03-18', 7, '2026-03-11', false, 'approaching', NULL, '2026-03-11', 'The warning day is approaching'),
	('2026-03-18', 7, '2026-03-17', false, 'approaching', NULL, '2026-03-11', 'The day before reorder is approaching'),
	('2026-03-18', 7, '2026-03-18', false, 'due', 0, '2026-03-11', 'The reorder day is due with zero days overdue'),
	('2026-03-18', 7, '2026-03-21', false, 'due', 3, '2026-03-11', 'Overdue is a whole number of days'),
	('2026-03-18', 0, '2026-03-17', false, 'ok', NULL, '2026-03-18', 'With zero lead, the day before reorder is ok'),
	('2026-03-18', 0, '2026-03-18', false, 'due', 0, '2026-03-18', 'With zero lead, the reorder day is immediately due'),
	('2026-03-18', 60, '2026-01-16', false, 'ok', NULL, '2026-01-17', 'The day before 60 days of warning is ok'),
	('2026-03-18', 60, '2026-01-17', false, 'approaching', NULL, '2026-01-17', 'A 60-day lead starts on the date 60 days before reorder'),
	('1900-01-02', 60, '1900-01-01', false, 'approaching', NULL, '1899-11-03', 'The calculated warning can precede 1900'),
	('2028-01-03', 7, '2027-12-27', false, 'approaching', NULL, '2027-12-27', 'The warning date can cross a year end'),
	('2028-03-07', 7, '2028-02-29', false, 'approaching', NULL, '2028-02-29', 'The warning date can land on leap day'),
	('2028-02-29', 7, '2028-03-01', false, 'due', 1, '2028-02-22', 'The date after a leap-day reorder is one day overdue'),
	('2027-03-04', 7, '2027-01-01', false, 'ok', NULL, '2027-02-25', 'A seven-day warning for March 4 starts on February 25 in a common year'),
	('2028-03-04', 7, '2028-01-01', false, 'ok', NULL, '2028-02-26', 'A seven-day warning for March 4 starts on February 26 in a leap year'),
	('2026-01-01', 0, '2027-01-01', false, 'due', 365, '2026-01-01', 'A common year adds 365 days overdue'),
	('2028-01-01', 0, '2029-01-01', false, 'due', 366, '2028-01-01', 'A leap year adds 366 days overdue'),
	('2026-03-07', 0, '2026-03-09', false, 'due', 2, '2026-03-07', 'Spring daylight saving leaves two calendar days overdue'),
	('2026-10-31', 0, '2026-11-02', false, 'due', 2, '2026-10-31', 'Autumn daylight saving leaves two calendar days overdue'),
	('2026-03-18', 7, '2026-03-10', true, 'ordered', NULL, '2026-03-11', 'An open order wins over ok and retains the warning date'),
	('2026-03-18', 7, '2026-03-11', true, 'ordered', NULL, '2026-03-11', 'An open order wins over approaching'),
	('2026-03-18', 7, '2026-03-18', true, 'ordered', NULL, '2026-03-11', 'An open order wins on the reorder day'),
	('2026-03-18', 7, '2027-01-01', true, 'ordered', NULL, '2026-03-11', 'An open order suppresses days overdue'),
	(NULL, 7, '2026-03-18', true, 'ordered', NULL, NULL, 'An open order wins even without a date'),
	(NULL, 7, '2026-03-18', false, 'unknown', NULL, NULL, 'A missing estimate has no warning or overdue days')
) cases(reorder_date, lead_days, as_of, has_open_order, status, days_overdue, warning_date, description);

SET LOCAL TIME ZONE 'Europe/Berlin';
SELECT results_eq(
	$$SELECT * FROM refill_estimate(DATE '2026-03-29', NULL, 'fixed_interval', 1, NULL)$$,
	$$VALUES (DATE '2026-03-30', 'rule:fixed_interval'::text, NULL::text)$$,
	'One calendar day from the European spring clock change is March 30');

SELECT ok((SELECT provolatile = 'i' AND NOT prosecdef FROM pg_proc
	WHERE oid = 'refill_estimate(date,integer,text,integer,date)'::regprocedure),
	'The estimate is immutable and runs as its caller');
SELECT ok((SELECT provolatile = 'i' AND NOT prosecdef FROM pg_proc
	WHERE oid = 'refill_status(date,integer,date,boolean)'::regprocedure),
	'The status is immutable and runs as its caller');

SELECT * FROM finish();
ROLLBACK;
