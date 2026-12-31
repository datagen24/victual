import type { ALL_TOOLS } from "../tools/index.js";

/**
 * The bundle scopes (ADR-0055 decision 5, ADR-0070). services/OAuth/OAuthScopes.php says what each
 * one allows on the REST API, and Victual enforces it on the exchanged token. This file only
 * says which of them a tool needs, so that a missing one is answered before the call starts.
 */
export const READ_SCOPE = "victual:read.base";
export const READ_MEDICATIONS_SCOPE = "victual:read.medications";
export const READ_ALL_SCOPE = "victual:read.all";
export const SHOPPING_SCOPE = "victual:shopping";
export const STOCK_SCOPE = "victual:stock";
export const CATALOG_SCOPE = "victual:catalog";
export const SCOPES = [
  READ_SCOPE,
  READ_MEDICATIONS_SCOPE,
  READ_ALL_SCOPE,
  SHOPPING_SCOPE,
  STOCK_SCOPE,
  CATALOG_SCOPE,
] as const;

// Only the fallback GET can contact a provider. OAuthScopes::OPERATIONS requires
// catalog consent there even without the optional add parameter.
export const EXTERNAL_LOOKUP_SCOPES = [READ_SCOPE, CATALOG_SCOPE] as const;

const INCLUDED_IN: Readonly<Record<string, string>> = {
  [READ_SCOPE]: READ_ALL_SCOPE,
  [READ_MEDICATIONS_SCOPE]: READ_ALL_SCOPE,
};

/**
 * The held scope that gives `needed`: that scope, or else the one that includes it. The issuer
 * compares names only, so an exchange has to ask for a scope by the name the token has.
 */
export function heldFor(held: readonly string[], needed: string): string | undefined {
  return [needed, INCLUDED_IN[needed]].find((scope) => scope !== undefined && held.includes(scope));
}

/** The scope that confers a tool's permission, for every permission a tool here names. */
export const SCOPE_OF_PERMISSION: Readonly<Record<string, string>> = {
  LOCATIONS_READ: READ_SCOPE,
  PRODUCTS_READ: READ_SCOPE,
  PRODUCT_BARCODES_READ: READ_SCOPE,
  PRODUCT_GROUPS_READ: READ_SCOPE,
  PRODUCT_SUBSTITUTIONS_READ: READ_SCOPE,
  QUANTITY_UNITS_READ: READ_SCOPE,
  SHOPPING_LIST_ITEMS_READ: READ_SCOPE,
  STOCK_ENTRIES_READ: READ_SCOPE,
  STOCK_JOURNAL_READ: READ_SCOPE,
  RECIPES_READ: READ_SCOPE,
  RECIPE_INGREDIENTS_READ: READ_SCOPE,
  RECIPE_NESTINGS_READ: READ_SCOPE,
  SHOPPING_LIST_ITEMS_CREATE: SHOPPING_SCOPE,
  SHOPPING_LIST_ITEMS_UPDATE: SHOPPING_SCOPE,
  STOCK_PURCHASE: STOCK_SCOPE,
  STOCK_CONSUME: STOCK_SCOPE,
  STOCK_INVENTORY: STOCK_SCOPE,
  STOCK_OPEN: STOCK_SCOPE,
  STOCK_TRANSFER: STOCK_SCOPE,
  STOCK_ENTRIES_UPDATE: STOCK_SCOPE,
  STOCK_BOOKINGS_UNDO: STOCK_SCOPE,
  PRODUCTS_CREATE: CATALOG_SCOPE,
  PRODUCTS_UPDATE: CATALOG_SCOPE,
  LOCATIONS_CREATE: CATALOG_SCOPE,
  QUANTITY_UNITS_CREATE: CATALOG_SCOPE,
  PRODUCT_GROUPS_CREATE: CATALOG_SCOPE,
  PRODUCT_BARCODES_CREATE: CATALOG_SCOPE,
};

type AnyTool = (typeof ALL_TOOLS)[number];

/** Every permission the tool's REST calls check. */
export function permissionsOf(tool: AnyTool): readonly string[] {
  return [tool.permission, ...((tool as { alsoRequires?: readonly string[] }).alsoRequires ?? [])];
}

/**
 * The scopes a call of the tool needs. The read scope is always one of them: the write tools
 * also read, to resolve units, look for a taken name or answer with the booked rows.
 */
export function scopesOf(tool: AnyTool): readonly string[] {
  const needed = new Set([READ_SCOPE, ...permissionsOf(tool).map((name) => SCOPE_OF_PERMISSION[name])]);
  return SCOPES.filter((scope) => needed.has(scope));
}
