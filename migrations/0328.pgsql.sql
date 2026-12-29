-- @alters oauth_link_requests
--
-- Plan 47 piece 3 (ADR-0067 decision 2): the account link a browser session has started and not
-- finished. The row holds what the authorization code flow has to compare when the browser comes
-- back: the SHA-256 of state, the nonce, and the PKCE verifier.
--
-- One row per session, so starting again replaces the earlier attempt and the table cannot outgrow
-- sessions. Ending the session deletes the row, which covers logging out, changing the password and
-- disabling the user. The row is deleted when it is used, so an answer counts once.
--
-- The verifier is stored as it is. It is of use only with the authorization code and the client
-- secret, and only until expires_at.
--
-- An import replaces sessions, so DatabaseImporter clears this table with them. It is not an
-- exposed entity.

CREATE TABLE oauth_link_requests (
	session_id INTEGER PRIMARY KEY REFERENCES sessions(id) ON DELETE CASCADE,
	state_hash TEXT NOT NULL CHECK (state_hash ~ '^[0-9a-f]{64}$'),
	nonce TEXT NOT NULL CHECK (nonce <> ''),
	code_verifier TEXT NOT NULL CHECK (char_length(code_verifier) BETWEEN 43 AND 128),
	expires_at TIMESTAMPTZ NOT NULL
);
