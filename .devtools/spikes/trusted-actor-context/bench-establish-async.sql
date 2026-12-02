BEGIN;
SET LOCAL synchronous_commit = off;
SELECT victual_auth.establish_session(11);
SELECT victual_auth.holds('NOTES_READ');
COMMIT;
