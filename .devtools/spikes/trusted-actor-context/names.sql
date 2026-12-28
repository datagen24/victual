-- Resolves the nine role names of ADR-0063 decision 7, included by provision.sql and bind.sql.
--
-- Each name is DB_ROLE_PREFIX (psql variable pfx, default victual_) followed by a fixed suffix,
-- unless a per-role variable names that one role: DB_ROLE_MIGRATE, DB_ROLE_APP,
-- DB_ROLE_AUTH_OWNER, DB_ROLE_ACCESS_OWNER, DB_ROLE_STOCK_OWNER, DB_ROLE_HOUSEHOLD_OWNER,
-- DB_ROLE_CATALOG_OWNER, DB_ROLE_LABELS_OWNER and DB_ROLE_EVENTS_OWNER. run.sh passes each one
-- that is set in its environment as a psql variable of the same name. This file only resolves;
-- bind.sql validates.
\if :{?pfx}
\else
  \set pfx victual_
\endif
\if :{?DB_ROLE_MIGRATE}
  \set r_migrate :DB_ROLE_MIGRATE
\else
  SELECT :'pfx' || 'migrate' AS r_migrate \gset
\endif
\if :{?DB_ROLE_APP}
  \set r_app :DB_ROLE_APP
\else
  SELECT :'pfx' || 'app' AS r_app \gset
\endif
\if :{?DB_ROLE_AUTH_OWNER}
  \set r_auth :DB_ROLE_AUTH_OWNER
\else
  SELECT :'pfx' || 'auth_owner' AS r_auth \gset
\endif
\if :{?DB_ROLE_ACCESS_OWNER}
  \set r_access :DB_ROLE_ACCESS_OWNER
\else
  SELECT :'pfx' || 'access_owner' AS r_access \gset
\endif
\if :{?DB_ROLE_STOCK_OWNER}
  \set r_stock :DB_ROLE_STOCK_OWNER
\else
  SELECT :'pfx' || 'stock_owner' AS r_stock \gset
\endif
\if :{?DB_ROLE_HOUSEHOLD_OWNER}
  \set r_household :DB_ROLE_HOUSEHOLD_OWNER
\else
  SELECT :'pfx' || 'household_owner' AS r_household \gset
\endif
\if :{?DB_ROLE_CATALOG_OWNER}
  \set r_catalog :DB_ROLE_CATALOG_OWNER
\else
  SELECT :'pfx' || 'catalog_owner' AS r_catalog \gset
\endif
\if :{?DB_ROLE_LABELS_OWNER}
  \set r_labels :DB_ROLE_LABELS_OWNER
\else
  SELECT :'pfx' || 'labels_owner' AS r_labels \gset
\endif
\if :{?DB_ROLE_EVENTS_OWNER}
  \set r_events :DB_ROLE_EVENTS_OWNER
\else
  SELECT :'pfx' || 'events_owner' AS r_events \gset
\endif
