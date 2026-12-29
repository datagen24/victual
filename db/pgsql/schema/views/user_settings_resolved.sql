-- Resolved settings for explicit users. A stored NULL takes precedence over a synced default.
-- The host reads overrides here so it can keep the live values and types from its configuration.
CREATE OR REPLACE VIEW user_settings_resolved WITH (security_invoker = true) AS
SELECT us.user_id, us.key, us.value, true AS is_override
FROM public.user_settings us
UNION ALL
SELECT u.id, usd.key, usd.value, false
FROM public.users u
CROSS JOIN public.user_settings_defaults usd
WHERE NOT EXISTS (
	SELECT 1
	FROM public.user_settings us
	WHERE us.user_id = u.id AND us.key = usd.key
);
