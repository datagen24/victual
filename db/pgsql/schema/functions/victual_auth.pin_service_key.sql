-- @owner: {{role:auth_owner}}
-- Backfill covers existing keys. A key issued later gets a pin in the same
-- transaction, including keys minted outside the HTTP application.
CREATE OR REPLACE FUNCTION victual_auth.pin_service_key() RETURNS TRIGGER
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $fn$
DECLARE
	v_package TEXT;
	v_version INTEGER := 1;
	v_account INTEGER;
BEGIN
	IF TG_OP = 'UPDATE' THEN
		IF NEW.key_type IS DISTINCT FROM OLD.key_type OR NEW.user_id IS DISTINCT FROM OLD.user_id THEN
			RAISE EXCEPTION 'An API key cannot change type or owner' USING ERRCODE = '23514';
		END IF;
		RETURN NEW;
	END IF;

	SELECT package INTO v_package FROM victual_auth.api_key_types WHERE key_type = NEW.key_type AND class = 'special';
	IF NOT FOUND THEN
		RETURN NEW;
	END IF;

	-- This is also the lock taken by the management service. A bulk reduction
	-- cannot miss a simultaneous rotation that inherited its previous version.
	PERFORM pg_advisory_xact_lock(334, 42);
	IF NEW.key_type = 'special-purpose-calendar-ical' AND NOT EXISTS (SELECT FROM public.users WHERE id = NEW.user_id) THEN
		RAISE EXCEPTION 'Missing calendar subject' USING ERRCODE = 'VC004';
	END IF;
	IF NEW.rotated_from_id IS NOT NULL THEN
		SELECT c.service_account_id, c.version INTO v_account, v_version
		FROM victual_auth.service_credentials c JOIN victual_auth.service_accounts a ON a.id = c.service_account_id
		JOIN public.api_keys k ON k.id = c.api_key_id
		WHERE c.api_key_id = NEW.rotated_from_id AND c.package = v_package AND k.key_type = NEW.key_type
			AND k.user_id = NEW.user_id
			AND NOT EXISTS (SELECT FROM victual_auth.retired_package_versions r WHERE r.package = c.package AND r.version = c.version)
			AND c.revoked_at IS NULL AND a.revoked_at IS NULL
		FOR SHARE OF c;
	ELSE
		SELECT id INTO v_account FROM victual_auth.service_accounts
		WHERE builtin_package = v_package AND revoked_at IS NULL;
	END IF;
	IF NOT FOUND THEN
		RAISE EXCEPTION 'No active service binding for %', NEW.key_type USING ERRCODE = 'VC004';
	END IF;

	INSERT INTO victual_auth.service_credentials (service_account_id, api_key_id, package, version, maximum_package)
	VALUES (v_account, NEW.id, v_package, v_version, v_package);
	RETURN NEW;
END
$fn$;
GRANT EXECUTE ON FUNCTION victual_auth.pin_service_key() TO {{role:migrate}};
