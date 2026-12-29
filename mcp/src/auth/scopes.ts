import { ALL_TOOLS } from "../tools/index.js";

/**
 * The four bundle scopes (ADR-0055 decision 5). services/OAuth/OAuthScopes.php says what each
 * one allows on the REST API, and Victual enforces it on the exchanged token. This file only
 * says which of them a tool needs, so that a missing one is answered before the call starts.
 */
export const READ_SCOPE = "victual:read";
export const SHOPPING_SCOPE = "victual:shopping";
export const STOCK_SCOPE = "victual:stock";
export const CATALOG_SCOPE = "victual:catalog";
export const SCOPES = [READ_SCOPE, SHOPPING_SCOPE, STOCK_SCOPE, CATALOG_SCOPE] as const;

/** The scope that confers a tool's permission, for every permission a tool here names. */
export const SCOPE_OF_PERMISSION: Readonly<Record<string, string>> = {
  STOCK_VIEW: READ_SCOPE,
  SHOPPINGLIST_VIEW: READ_SCOPE,
  RECIPES_VIEW: READ_SCOPE,
  SHOPPINGLIST_ITEMS_ADD: SHOPPING_SCOPE,
  STOCK_PURCHASE: STOCK_SCOPE,
  STOCK_CONSUME: STOCK_SCOPE,
  STOCK_INVENTORY: STOCK_SCOPE,
  STOCK_OPEN: STOCK_SCOPE,
  STOCK_TRANSFER: STOCK_SCOPE,
  STOCK_EDIT: STOCK_SCOPE,
  MASTER_DATA_ADD: CATALOG_SCOPE,
  MASTER_DATA_EDIT: CATALOG_SCOPE,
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
