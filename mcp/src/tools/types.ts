import type { z } from "zod";
import type { ResolvedCredential } from "../auth/resolver.js";
import type { VictualClient } from "../victual/client.js";

export interface ToolContext {
  client: VictualClient;
  credential: ResolvedCredential;
  /** Resolve a conditional REST call using only scopes the caller already holds. */
  credentialFor?: (needed: readonly string[]) => Promise<ResolvedCredential>;
}

/**
 * What a handler returns: the `structuredContent` (validated against `outputSchema` by
 * the SDK) and the one-sentence `text` block summarizing it — counts, not rows (§5).
 */
export interface ToolResult<Output> {
  data: Output;
  text: string;
}

export interface ToolDefinition<Input extends z.ZodTypeAny, Output extends z.ZodTypeAny> {
  name: string;
  title: string;
  description: string;
  /** The primary REST permission used by the tools/list capability filter. */
  permission: string;
  /** Additional grants for embedded records, lookups and booking responses. */
  alsoRequires?: readonly string[];
  /** A lookup the tool can skip when the caller lacks the read grant. */
  optionalRead?: string;
  /** Write tools are listed only to a key that is not `read_only` (§6) and carry no readOnlyHint. */
  write?: boolean;
  /** Hint to clients that the call changes or removes existing data (consumption does). */
  destructive?: boolean;
  inputSchema: Input;
  outputSchema: Output;
  handler: (input: z.infer<Input>, ctx: ToolContext) => Promise<ToolResult<z.infer<Output>>>;
}
