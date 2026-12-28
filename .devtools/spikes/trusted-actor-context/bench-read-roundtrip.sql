\set nid random(1, 1000)
BEGIN;
SELECT 1;
SELECT id, body FROM public.notes WHERE id = :nid;
COMMIT;
