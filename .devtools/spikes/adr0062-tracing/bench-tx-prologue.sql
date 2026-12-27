BEGIN;
SELECT set_config('victual.request_id', :rid, true), set_config('application_name', :app, true);
INSERT INTO bench_plain (v) VALUES (1);
COMMIT;
