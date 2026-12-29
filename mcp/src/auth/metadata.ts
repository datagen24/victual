import type { OAuthConfig } from "../config.js";
import type { AuthRefusal } from "./errors.js";
import { READ_SCOPE } from "./scopes.js";

const METADATA_PATH = "/.well-known/oauth-protected-resource";

/**
 * Whether the path serves the protected-resource metadata: the RFC 9728 path of this resource,
 * or the root path.
 */
export function isMetadataPath(path: string, config: OAuthConfig): boolean {
  return path === METADATA_PATH || path === METADATA_PATH + new URL(config.mcpAudience).pathname;
}

/** RFC 9728 section 2. Only the read scope is listed, so that a first connection is read-only. */
export function resourceMetadata(config: OAuthConfig): Record<string, unknown> {
  return {
    resource: config.mcpAudience,
    authorization_servers: [config.issuer],
    scopes_supported: [READ_SCOPE],
    bearer_methods_supported: ["header"],
    resource_name: "Victual MCP",
  };
}

/** The HTTP answer for a refused request, with a challenge when the client can do something about it. */
export function refusalResponse(refusal: AuthRefusal, config: OAuthConfig | null): Response {
  const headers: Record<string, string> = { "content-type": "application/json" };
  if (refusal.status === 503) headers["retry-after"] = "60";
  if (refusal.status === 401 || refusal.error) headers["www-authenticate"] = challenge(refusal, config);
  return new Response(JSON.stringify({ error: refusal.error ?? categoryOf(refusal), message: refusal.message }), {
    status: refusal.status,
    headers,
  });
}

function categoryOf(refusal: AuthRefusal): string {
  return refusal.status === 401 ? "unauthorized" : "authorization_server_error";
}

/** RFC 6750 section 3 and RFC 9728 section 5.1. The messages are this server's own plain text. */
function challenge(refusal: AuthRefusal, config: OAuthConfig | null): string {
  if (!config) return 'Bearer realm="victual-mcp"';
  const audience = new URL(config.mcpAudience);
  const parameters: Record<string, string> = {
    resource_metadata: `${audience.origin}${METADATA_PATH}${audience.pathname}`,
    ...(refusal.error ? { error: refusal.error, error_description: refusal.message } : {}),
    scope: (refusal.scopes ?? [READ_SCOPE]).join(" "),
  };
  return `Bearer ${Object.entries(parameters)
    .map(([name, value]) => `${name}="${value}"`)
    .join(", ")}`;
}
