-- Before the cut-over at 0322: baseline, 0301.
-- @depends: chores_execution_timeline
--
-- NOTE for reviewers: AVG() over an INTEGER column returns NUMERIC in PostgreSQL (unlike
-- SQLite, where AVG always returns REAL). NUMERIC serialises as a JSON string, which would
-- change the API response type for average_frequency_hours from number to string, so the
-- result is cast back to DOUBLE PRECISION.
CREATE OR REPLACE VIEW chores_execution_average_frequency AS

SELECT
	cet.chore_id,
	CAST(AVG(cet.frequency_hours) AS DOUBLE PRECISION) AS average_frequency_hours
FROM chores_execution_timeline cet
GROUP BY cet.chore_id;
