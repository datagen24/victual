-- Before the cut-over at 0322: 0269.
CREATE OR REPLACE FUNCTION label_current_import_epoch() RETURNS BIGINT
LANGUAGE sql STABLE AS $$ SELECT epoch FROM label_import_state WHERE id = 1 $$;
