import { z } from "zod";

// Environment schema, per docs/mcp-interface-spec.md §8. Startup validates the whole
// environment and exits non-zero with a message on any unknown MCP_ENABLED_TOOLS entry
// or missing required variable — this schema is what makes that possible in one place.
//
// Notably absent, on purpose (§8): VICTUAL_API_KEY (credentials pass through, never
// stored — see src/auth/resolver.ts) and any TLS setting (the ingress's job).
export const ALL_READ_TOOLS = [
  "stock_overview",
  "expiring_soon",
  "missing_products",
  "find_product",
  "shopping_list",
  "recipes_i_can_cook",
  "list_locations",
  "list_quantity_units",
  "list_product_groups",
  "lookup_barcode",
  "recent_transactions",
] as const;

// §6 write tools: never part of `all-read`, so enabling one is a deliberate act.
// §6's stock and list writes: the three of 0.5.3 and ADR-0052 decision 1's six (set_due_date
// by its 2026-10-23 amendment).
export const WRITE_TOOLS = [
  "add_to_shopping_list",
  "consume_product",
  "purchase_product",
  "inventory_product",
  "open_product",
  "transfer_product",
  "undo_transaction",
  "check_off_shopping_list_item",
  "set_due_date",
] as const;

// ADR-0052 decision 1's master-data writes; deletion stays in the UI (decision 2).
export const CATALOG_WRITE_TOOLS = [
  "create_product",
  "update_product",
  "create_location",
  "create_quantity_unit",
  "create_product_group",
  "add_barcode",
] as const;

export type ToolName =
  | (typeof ALL_READ_TOOLS)[number]
  | (typeof WRITE_TOOLS)[number]
  | (typeof CATALOG_WRITE_TOOLS)[number];

// Keywords that expand in place inside MCP_ENABLED_TOOLS (ADR-0052 decision 5). Write tools
// are still never part of `all-read`: `stock-write` names them as a group, deliberately.
export const TOOL_KEYWORDS: Readonly<Record<string, readonly ToolName[]>> = {
  "all-read": ALL_READ_TOOLS,
  "stock-write": WRITE_TOOLS,
  "catalog-write": CATALOG_WRITE_TOOLS,
};

/** An absolute http or https address without credentials, a query or a fragment, in characters a header can quote. */
const URL_PATTERN = /^(https?):\/\/(\[[0-9a-f:]+\]|[a-z0-9.-]+)(:[0-9]{1,5})?(\/[a-z0-9._~%/-]*)?$/i;

function isPublicUrl(value: string): boolean {
  const parts = URL_PATTERN.exec(value);
  return (
    parts !== null &&
    (parts[1].toLowerCase() === "https" || ["localhost", "127.0.0.1", "[::1]"].includes(parts[2].toLowerCase()))
  );
}

const publicUrl = z.string().refine(isPublicUrl, "has to be an https address without a query (http only for localhost)");

// §8's OAuth settings, checked together: a wrong one would show only as refused tokens. The
// rules are those of helpers/ConfigurationValidator.php.
const oauthSchema = z
  .object({
    OAUTH_ISSUER: publicUrl,
    OAUTH_MCP_AUDIENCE: publicUrl.refine((value) => value.endsWith("/mcp"), "has to end in /mcp"),
    OAUTH_API_AUDIENCE: publicUrl.refine((value) => value.endsWith("/api"), "has to end in /api"),
    OAUTH_DISCOVERY_URL: z.string().regex(URL_PATTERN, "has to be the http or https address of a discovery document").optional(),
    OAUTH_ASSERTION_FILE: z.string().startsWith("/", "has to be an absolute path"),
  })
  .transform((env) => ({
    issuer: env.OAUTH_ISSUER,
    /** This server's canonical address, which a user's token has to be issued for. */
    mcpAudience: env.OAUTH_MCP_AUDIENCE,
    /** Victual's API, which an exchanged token is issued for. */
    apiAudience: env.OAUTH_API_AUDIENCE,
    discoveryUrl: env.OAUTH_DISCOVERY_URL ?? `${env.OAUTH_ISSUER.replace(/\/$/, "")}/.well-known/openid-configuration`,
    /** The projected service-account token this server authenticates to the issuer with. */
    assertionFile: env.OAUTH_ASSERTION_FILE,
  }));

export type OAuthConfig = z.infer<typeof oauthSchema>;

const ISSUER_SETTINGS = Object.keys(oauthSchema.in.shape);

const envSchema = z.object({
  VICTUAL_BASE_URL: z.string().url(),
  MCP_PORT: z.coerce.number().int().positive().max(65535).default(3000),
  MCP_ENABLED_TOOLS: z
    .string()
    .default("all-read")
    // Keywords expand in place, so `all-read,consume_product` is the reads plus one write.
    .transform((value) => [
      ...new Set(
        value.split(",").flatMap((entry) => {
          const name = entry.trim();
          return Object.hasOwn(TOOL_KEYWORDS, name) ? [...TOOL_KEYWORDS[name]] : [name];
        }),
      ),
    ]),
  MCP_REQUEST_TIMEOUT_MS: z.coerce.number().int().positive().default(10000),
  LOG_LEVEL: z.enum(["error", "warn", "info", "debug"]).default("info"),
});

export type Config = Omit<z.infer<typeof envSchema>, "MCP_ENABLED_TOOLS"> & {
  MCP_ENABLED_TOOLS: ToolName[];
  /** Absent while OAUTH_ISSUER is empty: static keys only. */
  oauth?: OAuthConfig;
};

/**
 * Parse and validate the §8 environment, expanding tool keywords. Exits the process with a
 * message on anything invalid, so a bad deployment fails at startup, not on first use.
 */
export function loadConfig(env: NodeJS.ProcessEnv = process.env): Config {
  const parsed = envSchema.safeParse(env);
  if (!parsed.success) {
    // Report only schema names. Validation errors can include the supplied values.
    const invalid = Object.keys(envSchema.shape).filter((name) =>
      parsed.error.issues.some((issue) => issue.path[0] === name),
    );
    console.error(`victual-mcp: invalid configuration: ${invalid.join(", ")}`);
    process.exit(1);
  }

  const config = parsed.data;
  const unknown = config.MCP_ENABLED_TOOLS.some(
    (tool) => ![...ALL_READ_TOOLS, ...WRITE_TOOLS, ...CATALOG_WRITE_TOOLS].includes(tool as ToolName),
  );
  if (unknown) {
    console.error("victual-mcp: unknown MCP_ENABLED_TOOLS entry");
    process.exit(1);
  }

  return { ...(config as Config), oauth: loadOAuthConfig(env) };
}

function loadOAuthConfig(env: NodeJS.ProcessEnv): OAuthConfig | undefined {
  // An empty value is an unset one, as in Victual's own settings.
  const names = ISSUER_SETTINGS.filter((name) => env[name]);
  if (names.length === 0) return undefined;

  const parsed = oauthSchema.safeParse(Object.fromEntries(names.map((name) => [name, env[name]])));
  if (parsed.success) return parsed.data;

  // Names and rules only, never a value.
  console.error(
    names.includes("OAUTH_ISSUER")
      ? "victual-mcp: invalid OAuth configuration"
      : `victual-mcp: ${names.join(", ")} without OAUTH_ISSUER`,
  );
  for (const issue of parsed.error.issues) console.error(`  ${issue.path.join(".")}: ${issue.message}`);
  process.exit(1);
}
