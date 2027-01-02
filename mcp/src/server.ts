/**
 * SDK wiring: Streamable HTTP at POST /mcp, GET /healthz (§3, §5).
 *
 * `createMcpHandler` serves the stateless 2026-07-28 revision from a per-request server
 * factory and falls back to stateless serving for 2025-11-25 clients (§1) — so each
 * request gets a fresh McpServer and nothing survives between requests (§2). That is
 * also what makes the §5 capability filter natural: the factory registers only the tools
 * this request's key may see.
 *
 * The factory is handed, through `authInfo` (which the SDK forwards verbatim and never
 * derives itself), the credential and the tools to register. Only a request carrying
 * tools/list pays for the capability probe; tools/call never probes and registers every
 * enabled tool — Victual enforces on the forwarded call, and a race between list and
 * call surfaces as an honest `forbidden` (§7).
 *
 * An access token differs in two ways (§4.3). Its list also shows the tools its user could
 * reach with more scope, and a call that needs such a scope is answered 403 with the scopes to
 * ask for, before the SDK sees it. A tool error would not make a client ask.
 */
import { createServer, type IncomingMessage, type Server as HttpServer } from "node:http";
import { createMcpHandler, McpServer, type AuthInfo } from "@modelcontextprotocol/server";
import type { Config } from "./config.js";
import { ALL_TOOLS } from "./tools/index.js";
import type { ToolContext } from "./tools/types.js";
import { VictualApiError, VictualClient } from "./victual/client.js";
import { probeCapabilities, type Capabilities } from "./victual/capabilities.js";
import { AuthRefusal, invalidToken } from "./auth/errors.js";
import { isMetadataPath, refusalResponse, resourceMetadata } from "./auth/metadata.js";
import { createResolver, UnauthenticatedError, type Caller, type ResolvedCredential } from "./auth/resolver.js";
import { heldFor, permissionsOf, READ_SCOPE, SCOPES, scopesOf, SCOPE_OF_PERMISSION } from "./auth/scopes.js";
import { createLogger, type Logger } from "./log.js";

export const SERVER_NAME = "victual-mcp";
export const SERVER_VERSION = process.env.VICTUAL_MCP_VERSION ?? "0.1.0";

/** §5: the list varies per key, so it is private; five minutes bounds staleness. */
const TOOLS_LIST_CACHE = { ttlMs: 300_000, cacheScope: "private" as const };

/** Bodies above this are not a request this server has any tool for. */
const MAX_BODY_BYTES = 1 << 20;

interface RequestExtra {
  context: ToolContext;
  /** The tools this request's server registers: all enabled ones, or the §5-filtered list. */
  visible: readonly AnyTool[];
  [key: string]: unknown;
}

type AnyTool = (typeof ALL_TOOLS)[number];

function toolErrorResult(error: unknown) {
  const apiError =
    error instanceof VictualApiError
      ? error
      : new VictualApiError("victual_error", error instanceof Error ? error.message : String(error));
  const retryable = apiError.category === "victual_unavailable";
  const keyed = apiError.requestId;
  // ADR-0046 obligations 3, 7 and 8: a keyed booking's retry is safe only with the same
  // request_id and the same values, and a conflict is a client defect, never a retry.
  const advice =
    apiError.code === "idempotency_conflict"
      ? "that request_id was already used for a different booking; do not resend it, and use a new request_id only for a genuinely new booking"
      : apiError.code === "idempotency_in_progress"
        ? `the first attempt with request_id ${keyed ?? "(unknown)"} is still being processed; retry later with the same request_id and exactly the same values`
        : apiError.category === "outcome_unknown" && keyed
          ? `the booking may already have been applied; retrying with request_id ${keyed} and exactly the same values cannot book it twice, because Victual replays the first attempt; with different values, check the current state (the stock journal or stock overview) first`
          : apiError.category === "outcome_unknown"
            ? "the write may already have been applied; check the current state (the stock journal, stock overview or shopping list) before any retry; retrying will not help, and may book it twice, until you have checked"
            : retryable
              ? "retrying may help"
              : "retrying will not help";
  const payload = {
    error: apiError.category,
    message: apiError.message,
    ...(apiError.victualStatus !== undefined ? { victual_status: apiError.victualStatus } : {}),
    ...(apiError.code !== undefined ? { code: apiError.code } : {}),
    ...(keyed !== undefined ? { request_id: keyed } : {}),
  };
  return {
    isError: true,
    content: [
      {
        type: "text" as const,
        text: `${apiError.category}: ${apiError.message} — ${advice}.`,
      },
      { type: "text" as const, text: JSON.stringify(payload) },
    ],
  };
}

function registerTool(server: McpServer, tool: AnyTool, context: ToolContext, log: Logger) {
  // One registration shape for every tool; the cast is the price of a heterogeneous array
  // of tools whose input types differ.
  const definition = tool as unknown as {
    name: string;
    title: string;
    description: string;
    write?: boolean;
    destructive?: boolean;
    inputSchema: AnyTool["inputSchema"];
    outputSchema: AnyTool["outputSchema"];
    handler: (input: unknown, ctx: ToolContext) => Promise<{ data: Record<string, unknown>; text: string }>;
  };

  server.registerTool(
    definition.name,
    {
      title: definition.title,
      description: definition.description,
      inputSchema: definition.inputSchema,
      outputSchema: definition.outputSchema,
      annotations: {
        readOnlyHint: !definition.write,
        ...(definition.write ? { destructiveHint: definition.destructive === true } : {}),
        openWorldHint: false,
      },
    },
    async (input: unknown) => {
      try {
        const result = await definition.handler(input, context);
        return {
          content: [{ type: "text" as const, text: result.text }],
          structuredContent: result.data,
        };
      } catch (error) {
        log.warn(`tool ${definition.name} failed: ${error instanceof Error ? error.message : String(error)}`);
        return toolErrorResult(error);
      }
    },
  );
}

export function buildServer(config: Config) {
  const log = createLogger(config.LOG_LEVEL);
  const client = new VictualClient(config);
  const oauth = config.oauth ?? null;
  const resolve = createResolver(oauth, log);
  const enabled = new Set<string>(config.MCP_ENABLED_TOOLS);
  const enabledTools = ALL_TOOLS.filter((tool) => enabled.has(tool.name));

  const handler = createMcpHandler(
    ({ authInfo }) => {
      const extra = authInfo?.extra as RequestExtra | undefined;
      if (!extra) throw new Error("request reached the MCP handler without a resolved credential");

      const server = new McpServer(
        { name: SERVER_NAME, title: "Victual", version: SERVER_VERSION },
        { capabilities: { tools: {} }, cacheHints: { "tools/list": TOOLS_LIST_CACHE } },
      );
      for (const tool of extra.visible) registerTool(server, tool, extra.context, log);
      return server;
    },
    { onerror: (error) => log.warn(`mcp: ${error.message}`) },
  );

  const httpServer = createServer((req, res) => {
    const fail = (error: unknown) => {
      log.error(`unhandled: ${error instanceof Error ? (error.stack ?? error.message) : String(error)}`);
      if (!res.headersSent) {
        res.writeHead(500);
        res.end();
      } else {
        // Mid-stream: the status line is already out, so the only honest signal left is
        // cutting the connection rather than ending a response that looks complete.
        res.destroy();
      }
    };

    // One chain, so a failure while streaming the SDK's response body (a rejected
    // async iterator) is caught too - not only a failure producing the Response. Left
    // unhandled, that rejection terminates Node.
    handle(req)
      .then(async (response) => {
        res.writeHead(response.status, Object.fromEntries(response.headers));
        if (response.body) {
          for await (const chunk of response.body) {
            if (res.destroyed) break;
            res.write(chunk);
          }
        }
        res.end();
      })
      .catch(fail);
  });

  async function handle(req: IncomingMessage): Promise<Response> {
    const url = new URL(req.url ?? "/", "http://localhost");

    // §3: unauthenticated liveness, empty body, reveals nothing about the deployment.
    if (url.pathname === "/healthz") {
      return new Response(null, { status: req.method === "GET" || req.method === "HEAD" ? 200 : 405 });
    }
    if (oauth && isMetadataPath(url.pathname, oauth)) {
      if (req.method !== "GET" && req.method !== "HEAD") return new Response(null, { status: 405 });
      return new Response(req.method === "HEAD" ? null : JSON.stringify(resourceMetadata(oauth)), {
        headers: { "content-type": "application/json" },
      });
    }
    if (url.pathname !== "/mcp") return new Response(null, { status: 404 });

    try {
      return await serve(req, url);
    } catch (error) {
      if (error instanceof AuthRefusal) return refusalResponse(error, oauth);
      // The capability probe is the only Victual call outside a tool, so its failure has no
      // tool result to become — it becomes the HTTP status it is.
      if (error instanceof VictualApiError) {
        const status = error.category === "unauthorized" ? 401 : error.category === "forbidden" ? 403 : 502;
        return new Response(JSON.stringify({ error: error.category, message: error.message }), {
          status,
          headers: { "content-type": "application/json" },
        });
      }
      throw error;
    }
  }

  async function serve(req: IncomingMessage, url: URL): Promise<Response> {
    const caller = await callerOf(req);

    const body = req.method === "POST" ? await readBody(req) : undefined;
    if (body === null) return new Response(null, { status: 413 });

    const messages = body === undefined ? [] : jsonRpcMessages(body);
    const request = new Request(new URL(url.pathname + url.search, `http://${req.headers.host ?? "localhost"}`), {
      method: req.method,
      headers: Object.entries(req.headers).flatMap(([name, value]) =>
        value === undefined ? [] : (Array.isArray(value) ? value : [value]).map((v) => [name, v] as [string, string]),
      ),
      body,
    });

    // All of this runs here rather than in the factory: the SDK answers a factory exception
    // with its own 500, and a credential Victual rejects is a 401, not a server fault.
    const called = calledTools(messages);
    if (caller.scopes) await requireScopes(caller, called);

    let visible: readonly AnyTool[] = enabledTools;
    if (messages.some(({ method }) => method === "tools/list")) visible = await visibleTools(caller);

    const context: ToolContext = { client, credential: await credentialOf(caller, called) };
    if (caller.scopes) context.credentialFor = (needed) => credentialWith(caller, needed);
    const extra: RequestExtra = { context, visible };
    const authInfo: AuthInfo = {
      token: context.credential.headers["VICTUAL-API-KEY"] ?? "",
      clientId: SERVER_NAME,
      scopes: [...(caller.scopes ?? [])],
      extra,
    };
    return handler.fetch(request, { authInfo });
  }

  async function callerOf(req: IncomingMessage): Promise<Caller> {
    try {
      return await resolve(req.headers);
    } catch (error) {
      // §4.1: no credential is a 401 before any JSON-RPC processing.
      if (error instanceof UnauthenticatedError) throw new AuthRefusal(401, error.message);
      throw error;
    }
  }

  function calledTools(messages: readonly JsonRpcMessage[]): AnyTool[] {
    const names = messages.filter(({ method }) => method === "tools/call").map(({ params }) => params?.name);
    return enabledTools.filter((tool) => names.includes(tool.name));
  }

  /** The token's credential carries only the scopes the called tools need (ADR-0055 decision 7). */
  async function credentialOf(caller: Caller, called: readonly AnyTool[]): Promise<ResolvedCredential> {
    // Nothing but a tool calls Victual from here on, so a handshake pays for no exchange.
    if (caller.scopes && called.length === 0) return { headers: {} };
    // Include an optional name lookup only when already granted. credentialWith filters
    // by the held scopes and uses the read scope name the issuer recognizes.
    const needed = called.flatMap((tool) =>
      tool.optionalRead ? [...scopesOf(tool), SCOPE_OF_PERMISSION[tool.optionalRead]] : scopesOf(tool),
    );
    return credentialWith(caller, needed);
  }

  function credentialWith(caller: Caller, needed: readonly string[]): Promise<ResolvedCredential> {
    const held = caller.scopes ?? [];
    const asked = needed.map((scope) => heldFor(held, scope));
    return caller.credentialFor(held.filter((scope) => asked.includes(scope)));
  }

  /**
   * Refuses a call whose tool needs a scope the token does not have, naming the scopes to ask
   * for. A tool the user may not use anyway is let through to Victual's own refusal, because
   * asking the user again would change nothing.
   */
  async function requireScopes(caller: Caller, called: readonly AnyTool[]): Promise<void> {
    const held = caller.scopes ?? [];
    const short = called.filter((tool) => scopesOf(tool).some((scope) => !heldFor(held, scope)));
    if (short.length === 0) return;

    const permitted = await visibleTools(caller);
    const wanted = short.filter((tool) => permitted.includes(tool)).flatMap(scopesOf).filter((scope) => !heldFor(held, scope));
    if (wanted.length === 0) return;

    // A client asks for exactly the scopes it is told, so the ones it has are named again.
    throw new AuthRefusal(
      403,
      "the access token does not have the scope this tool needs",
      "insufficient_scope",
      SCOPES.filter((scope) => held.includes(scope) || wanted.includes(scope)),
    );
  }

  async function visibleTools(caller: Caller): Promise<readonly AnyTool[]> {
    const capabilities = await capabilitiesOf(caller);
    if (capabilities === null) {
      log.debug("GET /api/user/capabilities answered 404; serving tools/list unfiltered");
      return enabledTools;
    }
    // A token's scopes make it narrower and often read-only, and more scope would undo that, so
    // its list goes by what the user holds. §6: a read-only key never sees a write tool. The
    // rest need every permission the tool's REST calls check. Hiding is UX - Victual enforces
    // on the forwarded call.
    const held = new Set(caller.scopes ? (capabilities.user_permissions ?? capabilities.permissions) : capabilities.permissions);
    const readOnly = caller.scopes === null && capabilities.read_only;
    return enabledTools.filter(
      (tool) => !((tool as { write?: boolean }).write && readOnly) && permissionsOf(tool).every((name) => held.has(name)),
    );
  }

  async function capabilitiesOf(caller: Caller): Promise<Capabilities | null> {
    // The endpoint needs no scope. The read scope is asked for so that the reads that usually
    // follow use the same exchanged token.
    const credential = await credentialWith(caller, [READ_SCOPE]);
    try {
      return await probeCapabilities(client, credential);
    } catch (error) {
      if (caller.scopes && error instanceof VictualApiError && error.category === "unauthorized") {
        log.warn(`Victual refused an exchanged token: ${error.message}`);
        throw invalidToken("Victual does not accept this account or client; an administrator can check its link");
      }
      throw error;
    }
  }

  return {
    enabledTools,
    httpServer,
    listen(host?: string): Promise<HttpServer> {
      return new Promise((resolve) => httpServer.listen({ port: config.MCP_PORT, host }, () => resolve(httpServer)));
    },
    async close(): Promise<void> {
      await handler.close();
      await new Promise<void>((resolve) => httpServer.close(() => resolve()));
    },
  };
}

async function readBody(req: IncomingMessage): Promise<Uint8Array | null> {
  const chunks: Buffer[] = [];
  let size = 0;
  for await (const chunk of req) {
    size += (chunk as Buffer).length;
    if (size > MAX_BODY_BYTES) return null;
    chunks.push(chunk as Buffer);
  }
  return new Uint8Array(Buffer.concat(chunks));
}

interface JsonRpcMessage {
  method: string;
  params?: { name?: unknown };
}

function jsonRpcMessages(body: Uint8Array): JsonRpcMessage[] {
  try {
    const parsed: unknown = JSON.parse(Buffer.from(body).toString("utf8"));
    return (Array.isArray(parsed) ? parsed : [parsed]).filter(
      (message): message is JsonRpcMessage =>
        typeof message === "object" && message !== null && typeof (message as { method?: unknown }).method === "string",
    );
  } catch {
    return []; // Not JSON: the SDK answers it with the protocol's parse error.
  }
}
