-- @alters oauth_grants
--
-- Plan 47 piece 5: the scopes a client has used so far with a user's grant, which the "Connected
-- apps" page shows.
--
-- scope_ceiling cannot answer that. It is what the client may ask for at most, and every
-- registered client may ask for all bundles, because a client registers before its user has
-- decided anything. The scopes of the tokens Victual accepted are what the user did allow.

ALTER TABLE oauth_grants
	ADD COLUMN used_scopes TEXT[] NOT NULL DEFAULT '{}' CHECK (array_position(used_scopes, NULL) IS NULL);
