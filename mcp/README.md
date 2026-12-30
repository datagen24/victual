# victual-mcp

MCP sidecar for Victual (eleven read tools, fifteen opt-in write tools), built from
[docs/mcp-interface-spec.md](../docs/mcp-interface-spec.md). It lives in this repository
rather than a separate one — see the spec's Open Question 1 amendment (2026-09-19) and
[ADR-0013](../docs/adr/0013-nix-built-container-images.md).

## Status (2026-09-19, auth update 2026-09-29)

Built, tested and running on a Kubernetes cluster (kind, v1.37) beside Victual. The six
§5 tools answer against a production-mode Victual over both protocol revisions §1 names:
`2026-07-28` (stateless, `server/discover`) and `2025-11-25` (the stateless legacy
fallback). Checked with the official SDK v2 client, not hand-built envelopes.

**Victual's side of the auth seam — issue #208 — has since shipped** (`4b9c0d1e`,
2026-09-19): `API_KEY_TYPE_MCP`, the per-key `read_only` flag (migration 0287), and
`GET /api/user/capabilities` all exist. This section is not re-verified against a
redeployed sidecar; it records what Victual now offers.

**Not done, and what it gates:**

- **Contract replay against plan 14's fixtures (§11.1).** The handler tests use the
  recorded *shapes*, but not the frozen fixtures themselves.
- **Household use of the read tools.** Issue #86 is still open.

The actual client (§11.4) has been used for real: see
[Real-client runs](#real-client-runs-adr-0052-prerequisite-3) below.

## Write tools (issue #209, 2026-10-08)

`add_to_shopping_list`, `consume_product` and `purchase_product` are built per spec §6.
The earlier condition that they wait for #86 to be in household use was added by an
agent, not decided by the maintainer, and is withdrawn (plan 02 Q2). They are **off by default**: `all-read` does
not include them, so an operator enables each by name, for example
`MCP_ENABLED_TOOLS=all-read,add_to_shopping_list,consume_product,purchase_product`, or
`all-read,stock-write` for the same set. Keywords expand inside a comma list. With the Helm
chart, set `mcp.enabledTools` in the values file rather than editing the ConfigMap, which
the next upgrade would revert.

- Listed only to a key that is not `read_only` and whose user holds the tool's permission
  (`SHOPPING_LIST_ITEMS_CREATE`, `STOCK_CONSUME`, `STOCK_PURCHASE`). `consume_product` and
  `purchase_product` also need `STOCK_ENTRIES_READ`, because Victual answers their POST with the
  booked `stock_log` rows. Increasing an existing list item also requires
  `SHOPPING_LIST_ITEMS_UPDATE`. Victual checks each forwarded call.
- The tool fields differ from the REST fields: `amount` -> `product_amount` and
  `shopping_list_id` -> `list_id` on the shopping-list route, `due_date` ->
  `best_before_date` on purchase. `shopping_location_id` keeps its name.
- `consume_product` and `purchase_product` return `transaction_id` in `structuredContent`.
  A booking answered without a transaction row is reported as `outcome_unknown`.
- Bookings carry an `Idempotency-Key` (ADR-0046) when Victual publishes support for it,
  returned as `request_id`. A retry of an `outcome_unknown` booking with the same
  `request_id` and values cannot book twice.
- Only `create_product` creates a product (ADR-0052, spec §6.1); a booking on an unknown
  `product_id` is refused by Victual. No tool deletes anything.

## Stock-count tools (ADR-0052)

`inventory_product` (set an absolute amount; an unchanged amount books nothing),
`open_product`, `transfer_product`, `undo_transaction` and `check_off_shopping_list_item`
join the three above in `stock-write`. Undo needs `STOCK_BOOKINGS_UNDO`.
Checking off an item needs `SHOPPING_LIST_ITEMS_UPDATE`. See the
[permission map](../docs/mcp-interface-spec.md#57-master-data-and-barcode-reads-adr-0052)
for the reads that inventory needs.

A pantry walk is `find_product` or
`create_product`, then `inventory_product`, and `undo_transaction` takes back a wrong
count by the `transaction_id` it returned. In a later conversation, `recent_transactions`
(a read in `all-read`) lists a product's newest stock journal rows with their
`transaction_id`, so an undo does not depend on the conversation that booked. It returns
no price. `set_due_date`, also in `stock-write`, sets the due date of stock already on
hand, for a product counted before it had a shelf life. It needs `STOCK_ENTRIES_UPDATE` and
`STOCK_ENTRIES_READ`, changes nothing else on the entry, and makes one undoable transaction per
entry.

## Catalog tools (ADR-0052)

Catalog writes are off by default. Enable tools by name or use `catalog-write` for all six.
Grant the permissions needed for the tools you enable.

| Tool | Write permission |
|---|---|
| `create_product` | `PRODUCTS_CREATE` and, to attach a barcode, `PRODUCT_BARCODES_CREATE` |
| `update_product` | `PRODUCTS_UPDATE` |
| `create_location` | `LOCATIONS_CREATE` |
| `create_quantity_unit` | `QUANTITY_UNITS_CREATE` |
| `create_product_group` | `PRODUCT_GROUPS_CREATE` |
| `add_barcode` | `PRODUCT_BARCODES_CREATE` |

With `PRODUCTS_READ`, `create_product` checks for a duplicate name and returns the existing
product ID if it finds one. Without that permission, Victual checks uniqueness on creation.
If the barcode step fails, the product still exists. Retry only `add_barcode`.
Set `default_best_before_days` to specify the shelf life. The default of 0 makes each
count due on the day you record it.

The `all-read` group includes `list_locations`, `list_quantity_units`, `list_product_groups`
and `lookup_barcode`. Like `find_product`, `list_locations` takes `query` and `limit` (default 50).

- Not done: contract tests against plan 14's fixtures for the POST routes.

## Real-client runs (ADR-0052 prerequisite 3)

**Production, 2026-10-23.** Victual 0.5.4, Helm revision 12 in `victual-prod`, with
`mcp.enabledTools: all-read,stock-write,catalog-write`. The client was one headless Claude
Code session (`claude -p`), connected only to the sidecar through
`kubectl port-forward svc/victual-mcp` with an MCP key (`--strict-mcp-config`, tools
limited to `mcp__victual-prod`). The prompt was the household's own catalogue of the
pantry door rack, read from 65 photos, with three instructions: units Jar, Bottle and Pack;
product groups Spices & Seasonings and Sauces; best-before never expires.

- **What the conversation did.** 101 tool calls in 102 turns ($1.13). It read the locations,
  units and groups. It created the two groups. It ran `lookup_barcode` on 27 codes and
  `find_product` before creating anything. Then it made 29 `create_product` calls with barcodes
  and `default_best_before_days: -1`, and 29 `inventory_product` calls. It found two existing
  products (Zepbound) and left them alone. Where two items shared a name it made the names
  unique ("Packet", "8 oz Jar"), and it said so in its answer.
- **Checked against the REST API** afterwards, product by product
  (`/api/objects/products`, `/product_barcodes`, `/locations`, `/product_groups`,
  `/api/stock`). All 29 match the catalogue on count, shelf (`Door Rack / Shelf 1`–`5`),
  never-expires, group and barcode, and the two pairs are counted as 2. Prod holds 31
  products: these 29 and the two that were there before.
- **One call failed.** A `lookup_barcode` read failed with `ECONNRESET`, because the
  port-forward dropped one of several parallel connections. It was a read, and the product was
  still searched by name before it was created, so nothing was duplicated.
- **A defect it found.** Ten of the 27 lookups answered `found: none` for products that Open
  Food Facts has. Replayed one at a time afterwards, the same codes return the product. The
  plugin (`plugins/OpenFoodFactsBarcodeLookupPlugin.php`) turns every non-2xx answer into
  `null`, so a throttled burst of parallel lookups looks like an unknown barcode, and the
  assistant creates the product without the external suggestion. Plan 09 records the hit
  rates.

**Development, 2026-10-23.** Before the release, four conversations ran on the Talos dev app
(`master` at `e8be564e`):
- building a nested shelf and products from one sentence;
- a correction with a consumption and an opened can;
- a list round trip and a refused delete;
- an undo from an earlier conversation, which led to `recent_transactions`.

[`docs/releases/0.5.4.md`](../docs/releases/0.5.4.md) records them.

## Layout

| Path | What |
|---|---|
| `src/main.ts` | Boot: parse the environment (§8), listen, stop on SIGTERM |
| `src/config.ts` | The §8 environment schema; exits non-zero on anything invalid |
| `src/server.ts` | `/healthz`, the metadata route, the pre-JSON-RPC refusals, the §5 capability probe, and `createMcpHandler` with a per-request server factory |
| `src/auth/resolver.ts` | Credential → outbound headers (§2, §4): a static key, or an access token |
| `src/auth/issuer.ts`, `token.ts`, `exchange.ts` | The issuer's keys, the checks of a token, and its exchange for one Victual accepts (§4.3) |
| `src/auth/metadata.ts`, `scopes.ts` | The protected-resource metadata and challenges, and the scopes each tool needs |
| `src/victual/client.ts` | The REST client and the §7 status → category mapping |
| `src/victual/capabilities.ts` | `GET /api/user/capabilities`; a 404 means "serve unfiltered" |
| `src/victual/shape.ts`, `types.ts` | Row shaping (units, the `2999-12-31` sentinel, numeric coercion) and the REST slices read |
| `src/tools/*.ts` | One file per §5 tool: Zod input/output schemas and the handler |
| `tests/tools/` | Handler tests (mocked client) and HTTP tests (a fake Victual and a stand-in issuer over real sockets) |
| `scripts/probe.mjs` | Drives a running sidecar with the official SDK v2 client |

## Working on it

```sh
npm ci
npm test                  # tsc, then node:test
npm run typecheck
```

Run it against a Victual:

```sh
npm run build
VICTUAL_BASE_URL=http://localhost:8080 MCP_PORT=3000 node dist/main.js
```

`.devtools/keycloak-config/sidecar.mjs` runs it with access tokens against a real Keycloak and a
real Victual; [that directory's README](../.devtools/keycloak-config/README.md) says how.

Probe it as a client would:

```sh
PROBE_NEGOTIATION=2026-07-28 npm run probe -- http://localhost:3000/mcp "$KEY" expiring_soon '{"days":7}'
```

`PROBE_NEGOTIATION` takes `auto` (the default: `server/discover` first, then fall back),
`legacy`, or a revision to pin. **The SDK client's own default is `legacy`.** A client
that doesn't opt in speaks `2025-11-25` without saying so. That is how the first probe of
this server reported `2025-11-25` against a server that serves both.

## Build and deploy

- **Image:** `nix build .#image-mcp`, or `nix/build-in-podman.sh images` from a Mac, which
  builds and loads all four images.
- **Changing `package-lock.json` changes `nix/hashes.nix`'s `mcpNpmDeps`.** Re-run
  `nix build .#mcp` and take the `got:` value.
- **Manifest:** [`deploy/k3s/victual-mcp.yaml`](../deploy/k3s/victual-mcp.yaml), rendered
  from the chart. `mcp.ingress` (off by default) publishes `/mcp` on its own hostname for
  clients on the household network (ADR-0052 decision 6).
- **Local cluster:** [`deploy/kind/up.sh`](../deploy/kind/up.sh) brings up Victual, the
  sidecar and a throwaway PostgreSQL on kind.

**The image runs `node` directly and carries no shell.** `nix/checks.nix`'s
`mcp-image-has-no-shell` holds that. The first build had bash in the closure three ways:
buildNpmPackage's bin wrapper, npm through the full `nodejs`, and nodejs-slim's embedded
`process.config` naming its `-dev` outputs. [`nix/mcp.nix`](../nix/mcp.nix)'s header
explains each fix.

## Connecting a client

The client needs:

- the sidecar's URL;
- a static header, `Authorization: Bearer <Victual API key>`.

**The key travels in that header, so only send it over plain HTTP where nobody else can
read the traffic.** The sidecar speaks plain HTTP by design, and TLS is the ingress's job
(spec §8, §9).
- Over `http://`, use `kubectl port-forward` to `localhost:3000/mcp`, or a tunnel that
  encrypts, such as a tailnet.
- Anything else reaches it through the operator's ingress with TLS, as `https://…/mcp`.
- The manifest publishes no ingress, and the spec keeps the sidecar on the cluster or
  tailnet (§9, plan 02 Q4).

With OAuth on (spec §4.3), a client that supports MCP authorization needs only the URL. It
registers itself with Victual, if [registration is set
up](../docs/manual/configuration.md#oauth-registration).

Inside the cluster, the sidecar forwards the key to Victual over the cluster network. If
you don't trust pod-to-pod traffic there, encrypting it is a mesh or CNI concern (mTLS);
the manifests don't provide it.

The key's user is who the assistant acts as, so its permissions are what the assistant
can see. **No v1 tool returns a price field**: every row is shaped from named fields
(§5), and none of them is a price. Issue #86's price-visibility residual applies once a
tool does. Then either each person gets their own key, or the shared key's user holds no
`STOCK_PRICES_VIEW`.
