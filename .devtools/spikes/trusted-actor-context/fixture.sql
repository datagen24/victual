-- Spike fixture, loaded by the migrating role.
\set ON_ERROR_STOP on
INSERT INTO public.users VALUES (1, true), (2, true), (3, false);
INSERT INTO public.user_leaves VALUES
	(1, 'NOTES_CREATE'), (1, 'NOTES_READ'), (1, 'PRICES_VIEW'), (1, 'ADMIN'),
	(2, 'NOTES_READ');
INSERT INTO public.sessions VALUES
	(11, 1, now() + interval '1 day'), (12, 2, now() + interval '1 day'),
	(13, 3, now() + interval '1 day'), (14, 1, now() - interval '1 day');
INSERT INTO public.api_keys (id, user_id, expires, read_only, scoped) VALUES
	(21, 1, NULL, false, true),   -- user 1, scoped to NOTES_READ
	(22, 1, NULL, false, true),   -- user 1, scoped to NOTES_CREATE
	(23, 1, NULL, true,  false),  -- user 1, unscoped but read-only
	(24, 2, NULL, false, true),   -- user 2, scoped to a leaf user 2 does not hold
	(25, 1, now() - interval '1 day', false, false); -- expired
-- Special-purpose keys, all owned by user 1, who holds ADMIN.
INSERT INTO public.api_keys (id, user_id, expires, read_only, scoped, key_type) VALUES
	(26, 1, NULL, false, false, 'label-renderer'),
	(27, 1, now() - interval '1 day', false, false, 'label-renderer'), -- expired
	(28, 1, NULL, false, false, 'label-worker');                       -- no package version 0 in this fixture
INSERT INTO public.api_key_leaves VALUES (21, 'NOTES_READ'), (22, 'NOTES_CREATE'), (24, 'NOTES_CREATE');
INSERT INTO public.package_versions VALUES
	(31, 'notes-writer', 1, '{NOTES_CREATE}'),
	(32, 'special-key/label-renderer', 0, '{LABEL_ARTIFACTS_ATTACH,LABEL_RENDER_REQUESTS_READ}'),
	-- A later version with more leaves: establish_special_key must still pick version 0.
	(33, 'special-key/label-renderer', 1, '{ADMIN,LABEL_ARTIFACTS_ATTACH,LABEL_RENDER_REQUESTS_READ}');
INSERT INTO public.service_credentials VALUES (41, 7, 31, false), (42, 7, 31, true);
INSERT INTO victual_events.event_types VALUES ('stock.note_added', 1, 'stock'), ('labels.artifact_attached', 1, 'labels');
-- Rows for the read-path benchmark.
INSERT INTO public.notes (body, by_user) SELECT 'bench ' || g, 1 FROM generate_series(1, 1000) AS g;
ANALYZE public.notes;
