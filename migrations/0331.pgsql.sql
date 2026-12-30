-- @alters oauth_sessions, oauth_login_settings
--
-- Plan 47 piece 8 (ADR-0067 decisions 1 and 3): signing in to the browser through Keycloak.
--
-- oauth_sessions says which sessions a Keycloak sign-in opened, and with which account. Logging out
-- of one also ends the sign-in at Keycloak, and removing an account link ends the sessions opened
-- through it. The ID token is what Keycloak's end-session endpoint recognises the sign-in by. It is
-- no credential: Victual accepts one only from the token endpoint and with the nonce of the attempt.
-- A row ends with its session.
--
-- oauth_login_settings is one row, or none while nobody has changed the setting: whether everyone
-- but administrators has to sign in through Keycloak. It is stored and not configured, because
-- Victual shows who would lose access before it takes effect.
--
-- An import replaces sessions and users, so DatabaseImporter clears both tables. The setting goes
-- back to off with that, because no imported user has a link. Neither is an exposed entity.

CREATE TABLE oauth_sessions (
	session_id INTEGER PRIMARY KEY REFERENCES sessions(id) ON DELETE CASCADE,
	issuer TEXT NOT NULL CHECK (issuer <> ''),
	subject TEXT NOT NULL CHECK (subject <> ''),
	id_token TEXT NOT NULL CHECK (id_token <> '')
);

CREATE INDEX oauth_sessions_identity_idx ON oauth_sessions (issuer, subject);

CREATE TABLE oauth_login_settings (
	id BOOLEAN PRIMARY KEY DEFAULT true CHECK (id),
	required BOOLEAN NOT NULL,
	changed_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
	changed_by_user_id INTEGER REFERENCES users(id) ON DELETE SET NULL
);
