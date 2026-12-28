-- Spike install: the trusted actor context, one demonstration domain function per area, the
-- interim special-key principal and the integration-event outbox, created by the migrating role
-- in one transaction, the way a migration would.
--
--   psql -v ON_ERROR_STOP=1 -f install.sql   (connected as the migrating role, after bind.sql)
--
-- Every role name comes from victual_auth.role_binding, which bind.sql wrote; nothing here
-- derives a name from a prefix. The tables standing in for users, keys, permissions and service
-- packages are reduced to the columns the mechanism reads. They are not Victual's schema.
\set ON_ERROR_STOP on
SELECT max(role_name) FILTER (WHERE purpose = 'app') AS r_app,
       max(role_name) FILTER (WHERE purpose = 'auth_owner') AS r_auth,
       max(role_name) FILTER (WHERE purpose = 'stock_owner') AS r_stock,
       max(role_name) FILTER (WHERE purpose = 'labels_owner') AS r_labels,
       max(role_name) FILTER (WHERE purpose = 'events_owner') AS r_events
FROM victual_auth.role_binding
\gset

BEGIN;

-- Stand-ins for Victual's identity and permission tables.
CREATE TABLE public.users (id INTEGER PRIMARY KEY, enabled BOOLEAN NOT NULL);
CREATE TABLE public.user_leaves (user_id INTEGER NOT NULL REFERENCES public.users, leaf TEXT NOT NULL, PRIMARY KEY (user_id, leaf));
CREATE TABLE public.sessions (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL REFERENCES public.users, expires TIMESTAMPTZ NOT NULL);
-- key_type as in ApiKeyService: 'default' and 'mcp' are user-issued, the others special-purpose.
CREATE TABLE public.api_keys (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL REFERENCES public.users, expires TIMESTAMPTZ,
	read_only BOOLEAN NOT NULL DEFAULT false, scoped BOOLEAN NOT NULL DEFAULT false, key_type TEXT NOT NULL DEFAULT 'default');
CREATE TABLE public.api_key_leaves (api_key_id INTEGER NOT NULL REFERENCES public.api_keys, leaf TEXT NOT NULL, PRIMARY KEY (api_key_id, leaf));
-- Versioned packages in ADR-0057's shape. A special-purpose key type's interim package is
-- package 'special-key/<key type>' at version 0 (ADR-0063 decision 2).
CREATE TABLE public.package_versions (id INTEGER PRIMARY KEY, package TEXT NOT NULL, version INTEGER NOT NULL,
	leaves TEXT[] NOT NULL, UNIQUE (package, version));
CREATE TABLE public.service_credentials (id INTEGER PRIMARY KEY, service_account_id INTEGER NOT NULL,
	package_version_id INTEGER NOT NULL REFERENCES public.package_versions, revoked BOOLEAN NOT NULL DEFAULT false);
-- A domain table the application role may read but not write (the stock area's stand-in).
CREATE TABLE public.notes (id INTEGER GENERATED ALWAYS AS IDENTITY PRIMARY KEY, body TEXT NOT NULL,
	by_user INTEGER, by_service_account INTEGER);
-- The labels area's stand-in: render artifacts the label renderer attaches.
CREATE TABLE public.label_artifacts (id INTEGER GENERATED ALWAYS AS IDENTITY PRIMARY KEY, render_request INTEGER NOT NULL,
	body TEXT NOT NULL, by_credential INTEGER NOT NULL);

-- The integration-event outbox (ADR-0063 decision 6) and its registry of event types, each
-- naming the area that owns it and the versions it has. Only the events owner writes the outbox.
CREATE SCHEMA victual_events;
CREATE TABLE victual_events.event_types (event_type TEXT NOT NULL, version INTEGER NOT NULL, area TEXT NOT NULL,
	PRIMARY KEY (event_type, version));
CREATE TABLE victual_events.outbox (id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY, event_type TEXT NOT NULL,
	version INTEGER NOT NULL, payload JSONB NOT NULL, recorded_for_area TEXT NOT NULL,
	seen_current_user NAME NOT NULL, seen_session_user NAME NOT NULL,
	FOREIGN KEY (event_type, version) REFERENCES victual_events.event_types);

-- The protected context. One row per top-level transaction, keyed by its 64-bit transaction id,
-- which is never reused. Unlogged: its rows mean nothing after the transaction ends, so a crash
-- that empties it loses nothing.
CREATE UNLOGGED TABLE victual_auth.principal_context (
	xact_id            XID8 PRIMARY KEY,
	backend_pid        INTEGER NOT NULL,
	principal_type     TEXT NOT NULL CHECK (principal_type IN ('user_session', 'user_api_key', 'user_token', 'service', 'special_key')),
	user_id            INTEGER,
	service_account_id INTEGER,
	credential_id      INTEGER NOT NULL,
	ceiling_kind       TEXT NOT NULL CHECK (ceiling_kind IN ('none', 'leaves')),
	ceiling            TEXT[],
	read_only          BOOLEAN NOT NULL,
	established_at     TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp(),
	CHECK ((ceiling_kind = 'leaves') = (ceiling IS NOT NULL)),
	CHECK (CASE principal_type
		WHEN 'service' THEN user_id IS NULL AND service_account_id IS NOT NULL AND ceiling_kind = 'leaves'
		WHEN 'special_key' THEN user_id IS NULL AND service_account_id IS NULL AND ceiling_kind = 'leaves'
		ELSE user_id IS NOT NULL AND service_account_id IS NULL END)
);
CREATE INDEX ON victual_auth.principal_context (backend_pid);

-- Records the context. Not executable by any login role: only the typed entry points below call it.
CREATE FUNCTION victual_auth.record(p_type TEXT, p_user INTEGER, p_service_account INTEGER, p_credential INTEGER,
	p_ceiling TEXT[], p_read_only BOOLEAN) RETURNS VOID
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
DECLARE
	v_xid  XID8;
	v_xmin TEXT;
	v_role RECORD;
BEGIN
	-- A superuser or a role that can write the context directly bypasses every check that
	-- reads it. Refuse to establish anything on such a session rather than pretend.
	SELECT rolsuper, rolbypassrls INTO v_role FROM pg_catalog.pg_roles WHERE rolname = session_user;
	IF v_role.rolsuper OR v_role.rolbypassrls
		OR pg_catalog.has_table_privilege(session_user, 'victual_auth.principal_context', 'INSERT, UPDATE, DELETE, TRUNCATE') THEN
		RAISE EXCEPTION 'victual: session role % may not establish a principal', session_user USING ERRCODE = 'VC005';
	END IF;

	v_xid := pg_catalog.pg_current_xact_id();
	IF EXISTS (SELECT 1 FROM victual_auth.principal_context WHERE xact_id = v_xid) THEN
		RAISE EXCEPTION 'victual: a principal is already established in this transaction' USING ERRCODE = 'VC002';
	END IF;

	-- This backend's rows from earlier transactions. Only its own, so concurrent requests never
	-- wait on each other's cleanup.
	DELETE FROM victual_auth.principal_context WHERE backend_pid = pg_catalog.pg_backend_pid() AND xact_id <> v_xid;

	INSERT INTO victual_auth.principal_context (xact_id, backend_pid, principal_type, user_id, service_account_id,
		credential_id, ceiling_kind, ceiling, read_only)
	VALUES (v_xid, pg_catalog.pg_backend_pid(), p_type, p_user, p_service_account, p_credential,
		CASE WHEN p_ceiling IS NULL THEN 'none' ELSE 'leaves' END, p_ceiling, p_read_only);

	-- Inside a savepoint the insert is stamped with the subtransaction's id, not the top-level
	-- one, and a rollback to that savepoint would remove it. Refuse: the context is established
	-- before any savepoint, so no rollback can take it away.
	SELECT xmin::TEXT INTO v_xmin FROM victual_auth.principal_context WHERE xact_id = v_xid;
	IF v_xmin <> (v_xid::TEXT::NUMERIC % 4294967296)::TEXT THEN
		RAISE EXCEPTION 'victual: a principal is established at the top level of a transaction, before any savepoint'
			USING ERRCODE = 'VC003';
	END IF;
END $$;

CREATE FUNCTION victual_auth.establish_session(p_session_id INTEGER) RETURNS VOID
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
DECLARE s RECORD;
BEGIN
	SELECT se.user_id INTO s FROM public.sessions se JOIN public.users u ON u.id = se.user_id
	WHERE se.id = p_session_id AND se.expires > pg_catalog.now() AND u.enabled;
	IF NOT FOUND THEN RAISE EXCEPTION 'victual: no valid session %', p_session_id USING ERRCODE = 'VC004'; END IF;
	PERFORM victual_auth.record('user_session', s.user_id, NULL, p_session_id, NULL, false);
END $$;

CREATE FUNCTION victual_auth.establish_api_key(p_api_key_id INTEGER) RETURNS VOID
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
DECLARE k RECORD; v_ceiling TEXT[];
BEGIN
	SELECT ak.user_id, ak.read_only, ak.scoped INTO k FROM public.api_keys ak JOIN public.users u ON u.id = ak.user_id
	WHERE ak.id = p_api_key_id AND (ak.expires IS NULL OR ak.expires > pg_catalog.now()) AND u.enabled
		-- Spike choice, not in ADR-0063's text: a special-purpose key is refused here, or it would
		-- establish as its owner with the owner's whole permission set.
		AND ak.key_type IN ('default', 'mcp');
	IF NOT FOUND THEN RAISE EXCEPTION 'victual: no valid API key %', p_api_key_id USING ERRCODE = 'VC004'; END IF;
	-- The ceiling comes from the stored key, never from the caller.
	IF k.scoped THEN
		SELECT COALESCE(pg_catalog.array_agg(leaf ORDER BY leaf), '{}') INTO v_ceiling FROM public.api_key_leaves WHERE api_key_id = p_api_key_id;
	END IF;
	PERFORM victual_auth.record('user_api_key', k.user_id, NULL, p_api_key_id, v_ceiling, k.read_only);
END $$;

CREATE FUNCTION victual_auth.establish_service(p_credential_id INTEGER) RETURNS VOID
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
DECLARE c RECORD;
BEGIN
	SELECT sc.service_account_id, pv.leaves INTO c FROM public.service_credentials sc
	JOIN public.package_versions pv ON pv.id = sc.package_version_id
	WHERE sc.id = p_credential_id AND NOT sc.revoked;
	IF NOT FOUND THEN RAISE EXCEPTION 'victual: no valid service credential %', p_credential_id USING ERRCODE = 'VC004'; END IF;
	PERFORM victual_auth.record('service', NULL, c.service_account_id, p_credential_id, c.leaves, false);
END $$;

-- The interim principal of a special-purpose key (ADR-0063 decision 2): no acting user, and the
-- stored package version 0 of the key's type as the ceiling. Everything comes from stored rows.
CREATE FUNCTION victual_auth.establish_special_key(p_api_key_id INTEGER) RETURNS VOID
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
DECLARE v_leaves TEXT[];
BEGIN
	SELECT pv.leaves INTO v_leaves FROM public.api_keys ak
	JOIN public.package_versions pv ON pv.package = 'special-key/' || ak.key_type AND pv.version = 0
	WHERE ak.id = p_api_key_id AND ak.key_type NOT IN ('default', 'mcp')
		AND (ak.expires IS NULL OR ak.expires > pg_catalog.now());
	IF NOT FOUND THEN RAISE EXCEPTION 'victual: no valid special-purpose key %', p_api_key_id USING ERRCODE = 'VC004'; END IF;
	PERFORM victual_auth.record('special_key', NULL, NULL, p_api_key_id, v_leaves, false);
END $$;

-- The one reader of the context. Fails closed: no transaction id, or no row for it, is an error.
CREATE FUNCTION victual_auth.current_principal() RETURNS victual_auth.principal_context
LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
DECLARE v_xid XID8 := pg_catalog.pg_current_xact_id_if_assigned(); r victual_auth.principal_context;
BEGIN
	IF v_xid IS NOT NULL THEN
		SELECT * INTO r FROM victual_auth.principal_context WHERE xact_id = v_xid AND backend_pid = pg_catalog.pg_backend_pid();
	END IF;
	IF r.xact_id IS NULL THEN
		RAISE EXCEPTION 'victual: no trusted principal in this transaction' USING ERRCODE = 'VC001';
	END IF;
	RETURN r;
END $$;

-- Effective leaves: a delegated principal holds the user's leaves within the ceiling; a service
-- principal holds its package version's leaves and nothing from any user.
CREATE FUNCTION victual_auth.effective_leaves() RETURNS SETOF TEXT
LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
DECLARE p victual_auth.principal_context := victual_auth.current_principal();
BEGIN
	IF p.principal_type IN ('service', 'special_key') THEN
		RETURN QUERY SELECT pg_catalog.unnest(p.ceiling);
	ELSE
		RETURN QUERY SELECT ul.leaf FROM public.user_leaves ul
			WHERE ul.user_id = p.user_id AND (p.ceiling_kind = 'none' OR ul.leaf = ANY (p.ceiling));
	END IF;
END $$;

CREATE FUNCTION victual_auth.holds(p_leaf TEXT) RETURNS BOOLEAN
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
	SELECT EXISTS (SELECT 1 FROM victual_auth.effective_leaves() l WHERE l = p_leaf)
$$;

-- Write gate: the leaf, and a credential that may write at all.
CREATE FUNCTION victual_auth.require_write(p_leaf TEXT) RETURNS victual_auth.principal_context
LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
DECLARE p victual_auth.principal_context := victual_auth.current_principal();
BEGIN
	IF p.read_only THEN RAISE EXCEPTION 'victual: read-only credential' USING ERRCODE = '42501'; END IF;
	IF NOT victual_auth.holds(p_leaf) THEN RAISE EXCEPTION 'victual: % not held', p_leaf USING ERRCODE = '42501'; END IF;
	RETURN p;
END $$;

-- A demonstration domain operation, owned by the stock owner role.
CREATE FUNCTION public.add_note(p_body TEXT) RETURNS INTEGER
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
DECLARE p victual_auth.principal_context := victual_auth.require_write('NOTES_CREATE'); v_id INTEGER;
BEGIN
	INSERT INTO public.notes (body, by_user, by_service_account) VALUES (p_body, p.user_id, p.service_account_id) RETURNING id INTO v_id;
	RETURN v_id;
END $$;

-- The labels area's operation: the renderer attaches an artifact, and the attachment records an
-- integration event through the labels area's own event entry point.
CREATE FUNCTION public.attach_render_artifact(p_request INTEGER, p_body TEXT) RETURNS INTEGER
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
DECLARE p victual_auth.principal_context := victual_auth.require_write('LABEL_ARTIFACTS_ATTACH'); v_id INTEGER;
BEGIN
	INSERT INTO public.label_artifacts (render_request, body, by_credential) VALUES (p_request, p_body, p.credential_id)
	RETURNING id INTO v_id;
	PERFORM victual_events.record_labels_event('labels.artifact_attached', 1, pg_catalog.jsonb_build_object('artifact', v_id));
	RETURN v_id;
END $$;

-- A deliberately flawed stock-area function: it runs any SQL it is given as the stock owner. It
-- stands for a bug in one area's code, which is the case decision 6's split bounds. Probes use it
-- to act as the stock owner; nothing else calls it.
CREATE FUNCTION public.stock_flawed(p_sql TEXT) RETURNS VOID
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
BEGIN
	EXECUTE p_sql;
END $$;

-- The outbox entry points. Internal: append() writes the row and is executable by its owner alone.
CREATE FUNCTION victual_events.append(p_area TEXT, p_type TEXT, p_version INTEGER, p_payload JSONB) RETURNS VOID
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
DECLARE v_area TEXT;
BEGIN
	IF p_version IS NULL THEN
		RAISE EXCEPTION 'victual: integration event % has no version', p_type USING ERRCODE = '22023';
	END IF;
	SELECT area INTO v_area FROM victual_events.event_types WHERE event_type = p_type AND version = p_version;
	IF NOT FOUND THEN
		RAISE EXCEPTION 'victual: integration event % version % is not registered', p_type, p_version USING ERRCODE = '22023';
	END IF;
	IF p_area IS NOT NULL AND v_area <> p_area THEN
		RAISE EXCEPTION 'victual: integration event % belongs to the % area, not %', p_type, v_area, p_area USING ERRCODE = '42501';
	END IF;
	INSERT INTO victual_events.outbox (event_type, version, payload, recorded_for_area, seen_current_user, seen_session_user)
	VALUES (p_type, p_version, p_payload, COALESCE(p_area, '(unknown)'), current_user, session_user);
END $$;
-- As ADR-0063 decision 6 writes it: one entry point for every area. Inside a SECURITY DEFINER
-- function current_user is the events owner and session_user the login role, so nothing tells
-- it which area called. It checks the registry and the version, and cannot check the area.
CREATE FUNCTION victual_events.record_integration_event(p_type TEXT, p_version INTEGER, p_payload JSONB) RETURNS VOID
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
BEGIN
	PERFORM victual_events.append(NULL, p_type, p_version, p_payload);
END $$;
-- The variant the spike tests for the area check: one entry point per area, the area fixed in
-- the function, EXECUTE granted to that area's owner alone. The grant identifies the caller.
CREATE FUNCTION victual_events.record_stock_event(p_type TEXT, p_version INTEGER, p_payload JSONB) RETURNS VOID
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
BEGIN
	PERFORM victual_events.append('stock', p_type, p_version, p_payload);
END $$;
CREATE FUNCTION victual_events.record_labels_event(p_type TEXT, p_version INTEGER, p_payload JSONB) RETURNS VOID
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
BEGIN
	PERFORM victual_events.append('labels', p_type, p_version, p_payload);
END $$;

-- A control: the same check with no search_path and unqualified names, which a temporary table
-- can shadow. The probes use it to show that the shadowing test can fail.
CREATE FUNCTION public.unsafe_holds(p_user INTEGER, p_leaf TEXT) RETURNS BOOLEAN
LANGUAGE sql STABLE SECURITY DEFINER AS $$
	SELECT EXISTS (SELECT 1 FROM user_leaves WHERE user_id = p_user AND leaf = p_leaf)
$$;

-- Belt and braces beside the default privileges: PUBLIC loses EXECUTE in the creating transaction.
REVOKE ALL ON ALL FUNCTIONS IN SCHEMA victual_auth, victual_events, public FROM PUBLIC;

-- The auth owner reads the identity tables and owns the only write path to the context.
GRANT USAGE ON SCHEMA victual_auth TO :"r_auth", :"r_stock", :"r_labels", :"r_app";
GRANT USAGE ON SCHEMA public TO :"r_auth", :"r_stock", :"r_labels", :"r_events";
GRANT USAGE ON SCHEMA victual_events TO :"r_stock", :"r_labels", :"r_events", :"r_app";
GRANT SELECT, INSERT, DELETE ON victual_auth.principal_context TO :"r_auth";
GRANT SELECT ON public.users, public.user_leaves, public.sessions, public.api_keys, public.api_key_leaves,
	public.package_versions, public.service_credentials TO :"r_auth";
-- The events owner reads the registry and appends to the outbox; no area owner writes either.
GRANT SELECT ON victual_events.event_types TO :"r_events";
GRANT INSERT ON victual_events.outbox TO :"r_events";
-- Every area owner may call the single entry point; each area owner its own per-area one.
GRANT EXECUTE ON FUNCTION victual_events.record_integration_event(TEXT, INTEGER, JSONB) TO :"r_stock", :"r_labels";
GRANT EXECUTE ON FUNCTION victual_events.record_stock_event(TEXT, INTEGER, JSONB) TO :"r_stock";
GRANT EXECUTE ON FUNCTION victual_events.record_labels_event(TEXT, INTEGER, JSONB) TO :"r_labels";
-- The labels owner writes its own table and asks the auth functions.
GRANT INSERT, SELECT ON public.label_artifacts TO :"r_labels";
GRANT EXECUTE ON FUNCTION victual_auth.require_write(TEXT), victual_auth.holds(TEXT), victual_auth.current_principal()
	TO :"r_labels";
-- The stock owner writes its own table and asks the auth functions; it reads no identity table.
GRANT INSERT, SELECT ON public.notes TO :"r_stock";
GRANT EXECUTE ON FUNCTION victual_auth.require_write(TEXT), victual_auth.holds(TEXT), victual_auth.current_principal()
	TO :"r_stock";
-- The auth owner calls its own functions as their owner; it needs no grant for that.
-- The application login: the entry points, the read-only accessors, and SELECT for its reads.
GRANT EXECUTE ON FUNCTION victual_auth.establish_session(INTEGER), victual_auth.establish_api_key(INTEGER),
	victual_auth.establish_service(INTEGER), victual_auth.establish_special_key(INTEGER),
	victual_auth.current_principal(), victual_auth.holds(TEXT),
	public.add_note(TEXT), public.attach_render_artifact(INTEGER, TEXT), public.stock_flawed(TEXT),
	public.unsafe_holds(INTEGER, TEXT) TO :"r_app";
GRANT SELECT ON public.notes, public.users, public.user_leaves, public.label_artifacts TO :"r_app";
-- So the probes can see what reached the outbox, and the start check can read the binding.
GRANT SELECT ON victual_events.outbox, victual_auth.role_binding TO :"r_app";

-- Ownership last: once a function belongs to an owner role the migrating role can no longer
-- change its privileges, and ALTER ... OWNER TO carries the ACL written above to the new owner.
-- ALTER ... OWNER TO needs the new owner to hold CREATE on the schema; it is granted
-- and revoked inside this transaction, so no owner role ends up able to create objects.
GRANT CREATE ON SCHEMA victual_auth, victual_events, public TO :"r_auth", :"r_stock", :"r_labels", :"r_events";
ALTER FUNCTION victual_auth.record(TEXT, INTEGER, INTEGER, INTEGER, TEXT[], BOOLEAN) OWNER TO :"r_auth";
ALTER FUNCTION victual_auth.establish_session(INTEGER) OWNER TO :"r_auth";
ALTER FUNCTION victual_auth.establish_api_key(INTEGER) OWNER TO :"r_auth";
ALTER FUNCTION victual_auth.establish_service(INTEGER) OWNER TO :"r_auth";
ALTER FUNCTION victual_auth.establish_special_key(INTEGER) OWNER TO :"r_auth";
ALTER FUNCTION victual_auth.current_principal() OWNER TO :"r_auth";
ALTER FUNCTION victual_auth.effective_leaves() OWNER TO :"r_auth";
ALTER FUNCTION victual_auth.holds(TEXT) OWNER TO :"r_auth";
ALTER FUNCTION victual_auth.require_write(TEXT) OWNER TO :"r_auth";
ALTER FUNCTION public.add_note(TEXT) OWNER TO :"r_stock";
ALTER FUNCTION public.stock_flawed(TEXT) OWNER TO :"r_stock";
ALTER FUNCTION public.attach_render_artifact(INTEGER, TEXT) OWNER TO :"r_labels";
ALTER FUNCTION victual_events.append(TEXT, TEXT, INTEGER, JSONB) OWNER TO :"r_events";
ALTER FUNCTION victual_events.record_integration_event(TEXT, INTEGER, JSONB) OWNER TO :"r_events";
ALTER FUNCTION victual_events.record_stock_event(TEXT, INTEGER, JSONB) OWNER TO :"r_events";
ALTER FUNCTION victual_events.record_labels_event(TEXT, INTEGER, JSONB) OWNER TO :"r_events";
ALTER FUNCTION public.unsafe_holds(INTEGER, TEXT) OWNER TO :"r_auth";
REVOKE CREATE ON SCHEMA victual_auth, victual_events, public FROM :"r_auth", :"r_stock", :"r_labels", :"r_events";

COMMIT;
