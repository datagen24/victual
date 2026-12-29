-- @alters users
--
-- ADR-0067 decision 6, plan 47 piece 1: a user can be disabled.
--
-- disabled_at is when the user was disabled, or NULL for an enabled user. BaseAuthMiddleware
-- reads it on every request, whatever the credential, and PasswordLogin before it opens a
-- session. Nothing else about the user changes: their records, links and API keys stay.
--
-- password_unusable marks an account whose stored password is a hash of random bytes nobody has
-- seen, which is what an account gets when it is created with no password (by the reverse proxy
-- backend, or while authentication is managed elsewhere). The hash itself looks like any other,
-- so without the mark the rule "the last enabled administrator with a usable local password
-- cannot be disabled" would count an administrator who cannot log in. Accounts created before
-- this migration are not marked, because nothing recorded how their password was made. Setting
-- a password clears the mark.

ALTER TABLE users ADD COLUMN disabled_at TIMESTAMPTZ;
ALTER TABLE users ADD COLUMN password_unusable SMALLINT NOT NULL DEFAULT 0 CHECK(password_unusable IN (0, 1));
