# ADR-0070: The read scope is split, and medication records have their own

- **Status:** **Accepted 2026-12-30.** Accepted as merged at `ea48d0e0`, with both acceptance
  prerequisites met; the accepting pull request states the evidence. Supersedes in part
  [ADR-0055](0055-api-and-mcp-callers-present-oauth-access-tokens-from-a-swappable-authorization-server.md)
  decision 5: the bundle `victual:read`, and the count of four bundles.
- **Decider:** datagen24 (maintainer). Acceptance is its own pull request; see the
  lifecycle rule in [the index](README.md).
- **Recorded:** 2026-12-30, against `master` at `1b5798cf`. Design only: it changes no code or realm
  configuration.
- **Referenced by:** none yet.
- **Builds on:** [ADR-0015](0015-medication-records-never-advises.md) (medication records),
  [ADR-0040](0040-consumption-recipes-are-private-rows-with-scoped-shares.md) (private presets and
  their shares) and
  [ADR-0057](0057-permissions-are-per-resource-leaves-assigned-through-roles-groups-and-service-packages.md)
  decision 9 (scopes come from the permission catalog).

## Context

ADR-0055 decision 5 has one bundle for reading, `victual:read`. A token that holds it can read the
medication records its user can see: presets, shares, events, mappings and refill dates. The
consent screen says "View the household data you can see in Victual, without changing it", which
does not mention them.

On 2026-12-30 the maintainer decided to give medications their own scope, with three names:
`victual:read.base`, `victual:read.medications` and `victual:read.all`.

These facts constrain the design:

- **Permissions cannot separate the two today.** The medication routes check `STOCK_VIEW`, as the
  stock routes do. The leaves `CONSUMPTION_*_READ` exist, but no route checks them yet.
- **All medication routes are under two paths**, `/api/consumption/` and `/api/refills`. The generic
  object routes answer `400` for their tables.
- **No assistant can read these records now.** `/api` accepts only tokens the MCP sidecar exchanged,
  and no tool of the sidecar calls these paths. ADR-0015 and the
  [MCP specification](../mcp-interface-spec.md#101-medication-and-private-consumption-data) require
  an amendment and a review before one does.
- **Keycloak compares scope names.** It does not know that one scope includes another, and it refuses
  an exchange for a scope the user's token does not name (ADR-0055 decision 7).
- **No release has offered OAuth.** No installation has a grant for `victual:read`.

## Decision (proposed)

1. **Three read scopes replace `victual:read`.** The old name is removed and has no alias.

   | Scope | Allows | Consent text |
   |---|---|---|
   | `victual:read.base` | Every read `victual:read` allowed, except the medication routes | View the household data you can see in Victual, such as stock, lists and recipes, but not your medication records |
   | `victual:read.medications` | `GET` on the medication routes, and no other data | View the medication records you can see in Victual, such as presets and refill dates |
   | `victual:read.all` | Both | View all the household data you can see in Victual, including your medication records |

2. **Victual enforces the split by route.** `OAuthScopes::Requirements()` asks for the medications
   scope for a read under the two paths, and for the base scope for any other. A new route under them
   is therefore closed to the base scope from the start. When the routes check the
   `CONSUMPTION_*_READ` leaves, the medications scope also gets those leaves as its ceiling.
3. **Victual and the sidecar expand `victual:read.all`.** It satisfies any check for one of the other
   two, in a token and in a grant's ceiling. With such a token the sidecar asks the exchange for
   `victual:read.all`, because Keycloak would refuse a name the token does not have. The exchanged
   token is then wider than the call needs, which ADR-0055 decision 7 already allows for bundles.
4. **A first connection asks for `victual:read.base`.** It is the only scope in `scopes_supported`
   and in the `401` challenge. The write bundles need the base scope where they needed
   `victual:read`.
5. **The other two are asked for only by name.** A refusal for a missing medications scope names
   `victual:read.medications`, never `victual:read.all`.
6. **The meaning of `victual:read.all` is fixed at approval.** If another category later gets a scope
   of its own, data that a grant could not read before is not added to `victual:read.all` for that
   grant without a new consent.
7. **This record adds no tool.** ADR-0015's review still comes before any tool that reads these
   records. Until then the medications scope gives an assistant nothing it can use.

## What the base scope still shows

A medication that is kept as a product is ordinary stock. Its name, amount, due date and bookings are
visible to every user with `STOCK_VIEW`, and so to a token with `victual:read.base`. The stock
journal also names the user who booked it. Victual has no mark on a product that says it is a
medication, so no scope can leave it out.

The consent text for the base scope therefore says "medication records", and the manual has to
explain the difference.

## Options considered

| Option | Why not chosen |
|---|---|
| Keep `victual:read` and add only `victual:read.medications` | Two names would be enough, because a client can request both. The maintainer chose three, so that a client can ask for everything with one entry on the consent screen. |
| Keep `victual:read` as an alias of the base scope | It protects no one, because no grant exists. Two names for one scope would remain in the realm. |
| Close the medication routes to tokens | It is the narrowest choice today. A later tool would need this split anyway. |
| Mark medication products and hide them from the base scope | It would need a new product attribute and a filter in every stock query, report and total. It can follow as its own decision. |

## Consequences

- An assistant connects without access to medication records, and the consent screen says so.
- A user who approves `victual:read.all` cannot later remove medications alone. They disconnect the
  app and connect it again with less.
- The realm configuration and the registration adapter's recipe each get a new version. The
  reconciler removes the old scope from existing test realms.
- Gate A's harness and gate D's consent cases have to run again with the new names, because their
  recorded evidence uses `victual:read`.
- The names contain a dot. Keycloak 26.8.1 creates and lists all three (checked 2026-12-30 through its
  admin API).

## Acceptance prerequisites

1. **The maintainer confirms decisions 5 to 7**, which go beyond the three names.
2. **The maintainer accepts that medication products stay visible as stock.** The reason is under
   [What the base scope still shows](#what-the-base-scope-still-shows).
