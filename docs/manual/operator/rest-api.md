# The REST API

An interactive browser is served at **`/api`** (Swagger UI, driven by
`GET /api/openapi/specification` — the same specification `victual.openapi.json` describes,
enriched at runtime with the installed version, this instance's own server URL, and the
per-entity operations actually permitted). The frontend uses this API for every write; a
few pages still read the database directly, so not every report has an API response yet —
see [plan 14](https://github.com/datagen24/victual/blob/master/docs/plans/landed/14-contract-and-regression-scaffolding.md).
Response shapes are governed by
[ADR-0005](../../adr/0005-wire-contract-is-the-invariant.md): they do not change
casually, and existing contracts are stable across releases.

## API keys

Use `/manageapikeys` to issue and revoke your own keys. Viewing other users' key
metadata requires `API_KEYS_READ`. Revoking another user's key requires `API_KEYS_DELETE`
and the right to administer its owner. Only `ADMIN` can rotate or replace someone else's key.
Copy the key at creation. Victual shows the secret only once.

Send the key on every request as the `VICTUAL-API-KEY` header. A request authenticates
with a valid session cookie (the browser frontend) or a valid API key. An installation with
[an OAuth issuer configured](../configuration.md#oauth-access-tokens) also accepts access tokens,
described [below](#access-tokens).

Invalid API keys are rejected but are not throttled by `LoginThrottleService`.
[Login throttling](../configuration.md#authentication) applies to password login only.

### Key types and read-only keys

A key is either **regular** or **MCP**. An MCP key is for the MCP sidecar, which lets an AI
assistant query Victual (`mcp/`, [the interface
spec](https://github.com/datagen24/victual/blob/master/docs/mcp-interface-spec.md)).
Otherwise the two are the same: both act as you, expire, rotate, and work in the
`VICTUAL-API-KEY` header. The separate type means you can revoke the assistant's access,
by deleting your MCP keys, without touching the keys your other clients use.

- **MCP-only requests.** A request can send `VICTUAL-API-KEY-TYPE: mcp` to insist on an MCP
  key; any other key is then rejected. The sidecar does this on every call, so a regular
  key given to an assistant does not work through it.
- **Read-only keys.** Both types support read-only access. MCP keys default to it. A read-only key may make GET, HEAD and OPTIONS requests; everything else is answered
  `403`. So are the three GET routes that change something: the calendar sharing link, the
  external barcode lookup, and the thermal shopping-list print. Victual enforces this
  itself, whatever client holds the key.
- **Check access.** `GET /api/user/capabilities` reports `key_type`, `read_only`,
  `scoped`, `permissions` and `user_permissions`. Only keys with a fixed selection
  have `scoped: true`. Both lists show the key's effective permissions. For OAuth,
  `user_permissions` also includes user grants outside the token's scopes.

### Access tokens

An access token is sent as `Authorization: Bearer`. The token alone decides the request: a bad
one is answered `401` even if the request also has a valid session, and a token together with an
API key is answered `400`. A token acts as the user [its account is linked
to](roles-permissions.md#keycloak-accounts), narrowed by its scopes:

| Scope | Allows |
|---|---|
| `victual:read.base` | Reading authorized household data such as stock, lists and recipes. Excludes medication records and server environment details. |
| `victual:read.medications` | Reading the medication records the user can see: the `GET` routes under `/api/consumption` and `/api/refills` |
| `victual:read.all` | Both of these |
| `victual:shopping` | Adding, changing and removing shopping lists and their items |
| `victual:stock` | Purchase, consume, transfer, inventory and open bookings, undoing them, and changing due dates. A stock entry edit must send only `best_before_date` and the unchanged `amount`. |
| `victual:catalog` | Creating and editing master data, and the external barcode lookup |

These operations also require `victual:read.base` or `victual:read.all`.

- Stock bookings and entry corrections require read access for the receipt.
  Undo needs `victual:stock` alone.
- The external barcode lookup requires both catalog and read access.
- Adding missing products or missing recipe ingredients to a shopping list requires
  both shopping and read access.

A medication that is kept as a product is ordinary stock. `victual:read.base` shows its name, amount,
due date and bookings, and who booked it.

Anything else that changes data is closed to a token, whatever the user may do. That includes
users, roles, API keys, user settings, medication presets and deleting master data. If a token
lacks a scope that would help, the `403` has a `WWW-Authenticate` header that names the scopes to
ask for.

Disabling the user or revoking the client's access takes effect on the next request.

## Medication presets

The routes under `/api/consumption/recipes` serve private medication presets
([Medication presets](../using-victual/consumption-recipes.md)). They are not exposed
entities: `/api/objects/consumption_recipes` and its sibling tables answer `400`. A recipe the
key's user holds no share on is absent from lists and answers `404` on a direct request,
the same as a recipe that does not exist; a user who can see a recipe but lacks the right
for a write gets `403`. Errors carry `error_message` and a stable `error` token, for example
`not_found`, `right_missing`, `permission_missing`, `stock_refused` and `no_conversion`.

A consume request with a `request_id` is idempotent: a repeat answers `200` with `replayed`
true and books nothing. Send `occurred_at` with the client's own offset; the booked date is the
date written in that offset, and a time sent as `Z` books the UTC date. A repeat with a different
recipe, source location or time answers `409 request_id_conflict` and books nothing. A request id
recorded before release 0.4.0 has no stored fingerprint, and a repeat of it answers
`409 request_id_unverifiable`: read the recorded event instead of creating a new id.

## External consumption events

The routes under `/api/consumption/events`, `/api/consumption/mappings` and
`/api/consumption/capabilities` take dose events from a client such as `victual-kit`. Identity
is the key's user plus a `source_system` and a `source_event_id`. A key rotation reaches the
same events, and another user's event answers `404`. A body is strict JSON: a `quantity` is a
number and a `location_id` an integer, and a numeric string is refused with `400`. See
[External consumption events](external-consumption.md) for the states, the error tokens and
what the server fixtures do and do not show.

## Refills

The routes under `/api/consumption/recipes/{recipeId}/refill`, `/api/refills`,
`/api/refills/notices` and `/api/refills/notices/ack` hold fills, orders, reorder rules and
notices for a medication preset. Reads require `CONSUMPTION_PRESETS_READ`,
`CONSUMPTION_REFILLS_READ` and ownership or a read share. A preset that the user
cannot access returns `404`. Every read takes an optional
`as_of` calendar date. See [Refills](prescription-refills.md) for the routes, the
estimate and the notices. Victual sends nothing; a client polls the notices route.

## What a key can do

Regular and MCP keys use the owner's current permissions within the
[selection made at creation](roles-permissions.md#api-key-rights). A scoped
key can use `DELETE /api/objects/api_keys/{id}` only for itself. A read-only key
also blocks writes. Disabling the owner blocks use of their keys until you enable
the account again. See [Roles and permissions](roles-permissions.md).

Check for a field's presence before using it. Victual omits [prices](roles-permissions.md#prices)
and [server details](roles-permissions.md#server-details) the caller cannot see. A visible
`stock_log.price` can still be `null` for a consumption. Filtering or sorting on a hidden
price field with `query[]` or `order` returns `400`.

## Undo responses

`POST /api/stock/bookings/{bookingId}/undo`, `POST /api/stock/transactions/{transactionId}/undo`
and `POST /api/chores/executions/{executionId}/undo` answer 204 as before. When the undo
restored or left retired a stock entry label that a whole-row consumption had retired, the
response also carries `Victual-Label-Revival: restored=<n>, retired=<n>`. `restored` counts
labels that work again; `retired` counts labels that need a new print. The header is absent
when no label was affected, and a refused undo never carries it
([ADR-0037](../../adr/0037-an-undo-of-a-whole-row-consumption-revives-the-stock-entry-label-it-retired.md)
section 12a). A browser client on another origin can read it when its origin is in
`CORS_ALLOWED_ORIGINS`.

## Request identifiers

Every response, including an error, a page and a CORS preflight, carries `X-Request-Id`: 32
hexadecimal characters that Victual generates for that request. Quote it when you report a
problem. The error line Victual writes to its own log has it as `request_id`.

Victual reads an `X-Request-Id` that you or a reverse proxy sends and never adopts it. If it is 1
to 64 letters, digits, dots, underscores, colons or hyphens, the error line repeats it as
`upstream_request_id`.

In PostgreSQL, a transaction that Victual opens for the request has `application_name` set to
`victual/` and the identifier. Add `%a` to `log_line_prefix` to see it in the server log. A
statement outside a transaction does not carry it. [Request tracing](request-tracing.md) shows what
the database did for one request.

## Comparing against upstream grocy

The [parity suite](../../../.devtools/parity/README.md) exercises Victual against grocy
4.6.0 over HTTP; its accepted-difference records name every intentional contract change and
the decision behind it. It is a manual comparison tool, not a CI gate.
