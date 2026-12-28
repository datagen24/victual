-- Before the cut-over at 0322: baseline, 0301.
CREATE OR REPLACE VIEW tasks_current AS
SELECT *
FROM tasks
WHERE done = 0;
