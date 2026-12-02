BEGIN;
SELECT pg_current_xact_id();
SELECT 1;
COMMIT;
