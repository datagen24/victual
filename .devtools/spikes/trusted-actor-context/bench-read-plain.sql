\set nid random(1, 1000)
BEGIN;
SELECT id, body FROM public.notes WHERE id = :nid;
COMMIT;
