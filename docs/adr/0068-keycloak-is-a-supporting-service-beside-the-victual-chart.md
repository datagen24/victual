# ADR-0068: Keycloak is a supporting service beside the Victual chart

- **Status:** **Accepted 2026-12-28.** Accepted as merged at `e6f49bdf`, with both acceptance
  prerequisites met; the accepting pull request states the evidence. Supersedes in part
  [ADR-0055](0055-api-and-mcp-callers-present-oauth-access-tokens-from-a-swappable-authorization-server.md):
  decision 2's "Chart" item, and answer 27's use of one chart for both setups.
- **Decider:** datagen24 (maintainer). Acceptance is its own pull request; see the
  lifecycle rule in [the index](README.md).
- **Recorded:** 2026-12-28, against `master` at `f0269b26`. Design only: it changes no chart or
  image.
- **Referenced by:** [plan 47](../plans/47-oauth-implementation.md) question 2.
- **Builds on:** [ADR-0066](0066-supporting-services-are-deployed-beside-the-victual-chart.md)
  (supporting services) and [ADR-0038](0038-kubernetes-deployments-ship-as-a-helm-chart.md) (the
  Victual chart).

## Context

Two accepted records disagree about where Keycloak is deployed.

- ADR-0055 decision 2 makes it "an optional component of the Helm chart", off by default. The
  maintainer's answer 27 (2026-11-27) recorded one chart with two values files, because two
  charts would increase the project's work.
- ADR-0066 decision 2 says third-party software the repository deploys goes "beside the Victual
  chart, never inside it".

ADR-0066 was written a month after answer 27, for Paperless-ngx, and names no exception. Keycloak is
third-party software. ADR-0055's acceptance did not address the conflict. The maintainer accepted
plan 47's recommendation on 2026-12-28: follow ADR-0066.

## Decision (proposed)

1. **Keycloak has its own package**, a chart at `deploy/helm/keycloak/`, under every rule of
   ADR-0066. Its `appVersion` is Keycloak's version.
2. **The Victual chart contains no Keycloak workload.** It keeps the `keycloakSetup` Job, which is
   built from this repository's source and applies the realm. It also keeps the settings that name an
   issuer.
3. **Both setups use the same two charts.**
   - *All-in-one:* a pair of values files, one per chart. A deployment's `up.sh` installs
     Keycloak first, waits until it is ready, then installs Victual.
   - *Distributed:* only the Victual chart, pointed at a Keycloak the operator runs.
4. **Upgrades are separate, with one check between them.** The realm configuration is pinned to an
   exact Keycloak version, and the reconciler already refuses any other. A Keycloak upgrade
   therefore goes together with a realm configuration that names its version.
5. **Keycloak's state is its PostgreSQL database.** Its pods have no volume, so ADR-0066 decision
   5 does not strictly apply. The same rule is kept: the package documents a backup of that
   database, and a restore is rehearsed before an all-in-one install relies on it.

In ADR-0055, "the chart's Service" in gate E means the Keycloak chart's Service, and "the all-in-one
values file" in decision 2 and gate E means the pair in decision 3. The rest of decision 2 is
unchanged: two replicas, its own database and role, no Preview features.

## Options considered

| Option | Why not chosen |
|---|---|
| Exempt Keycloak from ADR-0066 | A single command would install both. But Keycloak's version would be tied to Victual's, and an exception made for the second supporting service leaves little of the rule. |
| A Helm dependency of the Victual chart | Keycloak would still be inside the Victual release, so one failed upgrade affects both. |
| Only document an external Keycloak | A household without one would have no supported way to use OAuth. |

## Consequences

- A Victual upgrade cannot restart the login service, and a Keycloak security update does not
  wait for a Victual release.
- The project maintains a second chart, which is the cost answer 27 wanted to avoid. ADR-0066
  already accepted that cost for Paperless-ngx.
- An all-in-one install runs two `helm` commands. `up.sh` hides this for the deployments the
  repository ships.
- Uninstalling Victual leaves Keycloak running.

## Acceptance prerequisites

1. **The maintainer's answer is recorded.** Met 2026-12-28: plan 47 question 2's response.
2. **The superseded text is named.** Met: the Status line names it. The acceptance pull request
   adds the forward pointer to ADR-0055.
