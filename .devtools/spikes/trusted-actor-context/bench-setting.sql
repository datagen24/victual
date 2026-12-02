BEGIN;
SELECT set_config('victual.user_id', '1', true);
SELECT 1;
COMMIT;
