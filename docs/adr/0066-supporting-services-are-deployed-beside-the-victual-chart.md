# ADR-0066: Supporting services are deployed beside the Victual chart, each in its own package

- **Status:** **Proposed.** Nothing here constrains work until the maintainer accepts it in a
  separate pull request. When accepted, it supersedes in part
  [ADR-0010](0010-workload-standard.md): the sentence that applies the workload standard to
  "every workload this repository ships". The forward pointer on ADR-0010 is that acceptance
  pull request's bookkeeping.
- **Decider:** datagen24 (maintainer). Acceptance is its own pull request; see the
  lifecycle rule in [the index](README.md).
- **Recorded:** 2026-12-27, against `master` at `035616e0`. Design only: it changes no code,
  chart or image, and reserves no migration number.
- **Referenced by:** [plan 46](../plans/46-paperless-ngx-deployment.md) question 1,
  [plan 38](../plans/38-household-inventory.md) question 14.
- **Builds on:** [ADR-0010](0010-workload-standard.md) (the workload standard),
  [ADR-0013](0013-nix-built-container-images.md) (Nix-built images),
  [ADR-0030](0030-released-images-are-published-to-ghcr.md) (Proposed; publication) and
  [ADR-0038](0038-kubernetes-deployments-ship-as-a-helm-chart.md) (the Helm chart).

## Context

Plan 38 puts household documents in Paperless-ngx, and plan 46 deploys it from this
repository with an image the repository builds. Paperless-ngx is third-party software that
keeps documents on a filesystem, and it needs a task broker.

The accepted records do not settle where such a service belongs:

- ADR-0010's title is "fork-owned workloads", but its decision text applies to "every
  workload this repository ships". Its first property is statelessness: durable state lives in
  PostgreSQL, Redis or the broker. Paperless-ngx's media directory is durable state on a
  volume, so shipping it would break the standard if the standard applies.
- ADR-0038 decision 8 already keeps PostgreSQL out of the Victual chart. `deploy/kind/` and
  `deploy/talos/` apply it as plain manifests before `helm install`. That is a precedent for
  PostgreSQL alone; no record states the rule behind it.
- Production PostgreSQL is intended to run outside the cluster. The maintainer stated this on
  2026-12-27, and it matches ADR-0038's 2026-10-07 ruling that anything needing a superuser is
  a manual step on an external database. Running PostgreSQL in the cluster is allowed, as
  `deploy/kind/` and `deploy/talos/` do, but it is not the intended production setup.
- ADR-0038 decision 4 gives the Victual chart, the application and the images one version,
  `version.json`'s. A chart whose contents follow an upstream project's releases cannot share
  that version.

The maintainer answered plan 46 question 1 on 2026-12-27. Paperless-ngx gets its own chart in
this repository, under a general rule rather than an exception. Supporting services keep the
unprivileged and declared properties, and may hold state only with a backup and a rehearsed
restore. The chart's version follows upstream.

## Decision

1. **ADR-0010 governs the repository's own workloads.** These are the workloads built from
   this repository's source: the application, the migrator, the MCP sidecar, the label
   workers and the setup jobs. Third-party software the repository deploys is a *supporting
   service*, governed by this record.
2. **A supporting service is deployed beside the Victual chart, never inside it.** Each has its
   own package under `deploy/`: a chart at `deploy/helm/<service>/`, or plain manifests where
   the configuration is small, as the in-cluster PostgreSQL's are. A service may instead run
   outside the cluster, which is the intended production setup for PostgreSQL; this record
   then governs only what the repository ships for running it in the cluster. A deployment's `up.sh` installs supporting
   services before the Victual chart. A household that does not use a service installs
   nothing for it.
3. **A supporting service is unprivileged and declared.** ADR-0010 properties 3 and 4 apply
   unchanged: non-root, a read-only root filesystem, no capabilities it did not ask for, its
   own credential and, where it holds a database connection, its own database role; health
   probes and resource limits in the deploy tree.
4. **Its image is built by Nix where nixpkgs packages the software.** The build follows
   ADR-0013 and `nix/images/lib.nix`, including the no-shell check. Where nixpkgs does not
   package it, the record that adds the service states which image is used and why.
5. **A supporting service may hold durable state on volumes, on two conditions.** Its package
   documents a backup, and a restore from that backup has been rehearsed before the household
   relies on the service. The rehearsal is recorded, as the
   [0.5.0 restore drill](../releases/0.5.0-restore-drill.md) records PostgreSQL's.
6. **A supporting service's package versions with its upstream release.** The chart's
   `appVersion` is the upstream version, and its `version` is that version plus a chart
   revision. It is independent of `version.json`, and ADR-0038 decision 4 does not apply to it.
7. **A supporting service's image is licence-reviewed before it is published.** The review
   lists every component's licence, as [plan 44](../plans/44-keycloak-licence-and-image.md) did
   for Keycloak. An image built and run only within one household's cluster is not
   publication. Where it is published is decided under ADR-0030.

## Consequences

- The in-cluster PostgreSQL that `deploy/kind/` and `deploy/talos/` apply becomes the first
  supporting service, and Paperless-ngx, with Valkey as its broker, the second. Valkey ships in
  Paperless-ngx's chart because nothing else uses it. A production PostgreSQL outside the
  cluster is the operator's, and this record places no requirement on it.
- Victual's chart stays limited to workloads that meet ADR-0010 in full, so its values and
  templates do not grow with each service.
- The in-cluster PostgreSQL manifests meet decisions 3 and 5: they run non-root on a read-only
  root with probes and limits (`deploy/kind/postgres.yaml`), and PostgreSQL's restore was
  rehearsed for 0.5.0. They do not meet decision 4, because they run
  `docker.io/library/postgres:16`. Because in-cluster PostgreSQL is not the intended
  production setup, the gap is recorded here and left for its own change; this record does not
  require fixing it before Paperless-ngx is added.
- A supporting service's version can move without a Victual release, and a Victual release no
  longer implies one for every service the repository deploys.
- A supporting service that keeps state is the household's backup responsibility in a way
  Victual's own workloads are not. Decision 5 makes that explicit instead of leaving it to the
  first loss.

## Options considered

| Option | Why not chosen |
|---|---|
| An optional part of Victual's chart | The chart would ship a stateful workload, against ADR-0010, and Paperless-ngx's version would be forced into Victual's single version. |
| A separate repository per service, like the label workers | The deployment scripts, the 1Password secrets setup and the flake would be duplicated. The label workers are separate because they are their own source code; a supporting service has no source here. |
| Upstream images and community charts, with documentation only | The images run as root and are built outside the repository, against ADR-0013, and the deployment would not be declared in the deploy tree. |
| An exception for Paperless-ngx alone | The in-cluster PostgreSQL already follows the same rule without a record, and the next service would need another exception. |

## Acceptance prerequisites

1. **The maintainer's answers are recorded.** Met 2026-12-27: plan 46 question 1's response.
2. **The existing supporting service is assessed against the rules.** Met 2026-12-27: the
   Consequences section records the in-cluster PostgreSQL as meeting decisions 3 and 5 and not
   decision 4, and records that production PostgreSQL runs outside the cluster.
3. **The scope change to ADR-0010 is named.** Met: the Status line names the superseded
   sentence, and the acceptance pull request adds the forward pointer to ADR-0010.
