-- Before the cut-over at 0322: baseline.
--
-- Resolves a setting for the user the current connection is acting for.
--
-- The acting user comes from the `victual.user_id` setting, which
-- Victual\Services\DatabaseService establishes transaction-locally, before the first
-- statement in a transaction that reads this function (issue #1183; ADR-0059 decision 8).
-- It is display-settings context, not a trusted actor identity. It falls back to user 1
-- so that the function still behaves sensibly in a transaction which has not been told
-- (during schema migration, for instance).
--
-- Resolution order matches UsersService::GetUserSetting(): the user's own value first,
-- then the configured default, then NULL.
CREATE OR REPLACE FUNCTION victual_user_setting(setting_key TEXT) RETURNS TEXT AS $$
	SELECT COALESCE(
		(
			SELECT us.value
			FROM user_settings us
			WHERE us.user_id = COALESCE(NULLIF(current_setting('victual.user_id', true), '')::INTEGER, 1)
				AND us.key = setting_key
		),
		(
			SELECT usd.value
			FROM user_settings_defaults usd
			WHERE usd.key = setting_key
		)
	);
$$ LANGUAGE sql STABLE;
