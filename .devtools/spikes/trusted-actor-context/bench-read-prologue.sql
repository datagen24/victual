\set nid random(1, 1000)
BEGIN;
SELECT set_config('victual.request_id', :rid, true), set_config('application_name', :app, true);
SELECT id, body FROM public.notes WHERE id = :nid;
COMMIT;
