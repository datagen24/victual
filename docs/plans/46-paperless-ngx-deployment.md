# 46. Paperless-ngx deployment: a Helm chart and a Nix-built image

Deploy [Paperless-ngx](https://docs.paperless-ngx.com/) beside Victual on Kubernetes, from an
image this repository builds, so that household documents can live in it as
[plan 38](38-household-inventory.md#documents-and-paperless-ngx) decided. The first
deployment is the maintainer's household cluster.

Status: draft research, 2026-12-27. No chart, image, workflow or flake output is changed, and
no architectural decision is accepted. The [plan index](README.md) owns delivery status.

**Depends on:** plan 38 question 14's answer (documents in Paperless-ngx, by reference);
[ADR-0010](../adr/0010-workload-standard.md) (the workload standard);
[ADR-0013](../adr/0013-nix-built-container-images.md) (Nix-built images);
[ADR-0038](../adr/0038-kubernetes-deployments-ship-as-a-helm-chart.md) (the Helm chart);
[plan 43](43-keycloak-realm-configuration.md) (Keycloak realm configuration) for sign-in.

## Problem and outcome

Plan 38 moves receipts, manuals, warranties, titles and service invoices into Paperless-ngx,
and Victual holds references to them. The household needs a Paperless-ngx to point at, run
the way the rest of this repository's deployment runs: a Nix-built image, declared in the
deploy tree, installed by Helm, with its secrets from the existing secrets operator.

Success means the maintainer's Talos cluster runs Paperless-ngx from this repository's
image and chart. A scanned receipt dropped into its consume folder is stored and recognized,
the household signs in with Keycloak, and a document tagged with an asset's `vctl` identifier
appears on that asset in Victual.

## Current state

Read from `master` at `035616e0` on 2026-12-27.

| Fact | Evidence | Consequence |
|---|---|---|
| The Victual chart ships no stateful service | ADR-0038 decision 8; `deploy/talos/postgres/kustomization.yaml` | Production PostgreSQL is intended to run outside the cluster. An in-cluster PostgreSQL is allowed and runs beside the chart, applied by `up.sh` before `helm upgrade --install`. Paperless-ngx keeps files on disk, so it falls on the same side of that line. |
| Every workload the repository ships is stateless, idempotent, unprivileged and declared | ADR-0010 | Paperless-ngx's media directory is durable state on a filesystem, which property 1 excludes. Shipping it needs a recorded exception or a separate home. |
| Images are built by Nix, non-root, on a read-only root with no shell | ADR-0013; `nix/images/lib.nix`; plan 44's Keycloak image | The Paperless-ngx image follows the same build. nixpkgs packages Paperless-ngx as `paperless-ngx`. |
| The flake builds for `x86_64-linux` and `aarch64-linux` | `flake.nix` | The maintainer's cluster is arm64 Raspberry Pi nodes, so the image must build and run on aarch64. |
| The cluster has an NFS storage class | `deploy/talos/postgres/pvc.yaml` (`nfs-csi`, mapall uid 3000) | Paperless-ngx's volumes can use it. File-change notification does not work over NFS, so the consumer must poll. |
| Keycloak realm configuration is code | Plan 43, `deploy/keycloak/` | A Paperless-ngx OpenID Connect client can be added to the realm there. Paperless-ngx documents a Keycloak setup ([authentication](https://docs.paperless-ngx.com/authentication/)). |
| Victual runs no Redis | No Redis in `deploy/` | Paperless-ngx's task queue needs a broker, which is new to the deployment. |

## Scope

Included:

- A Nix-built Paperless-ngx image for amd64 and arm64.
- A Helm chart for Paperless-ngx and its broker, separate from Victual's chart.
- Its own database and role on the household's PostgreSQL server, which in production runs
  outside the cluster.
- Volumes on the cluster's storage class for data, media and the consume folder.
- Sign-in through the household's Keycloak realm.
- The workflow and custom field that link a document to a Victual asset.
- A backup procedure.
- A licence review of the image, as plan 44 did for Keycloak.

Excluded until an open question adds them:

- Office-document conversion through Tika and Gotenberg, which the chart carries disabled
  (question 4).
- Mail intake over IMAP (question 5). The household's mail is Microsoft 365, which would need
  a purpose-built connector; documents from email arrive as PDFs uploaded by hand.
- Making the image public on GHCR (question 2); it is published as a private package.
- Victual's document-reference endpoint, which plan 38 owns.

## Proposed design

### A chart of its own

Paperless-ngx is installed from `deploy/helm/paperless-ngx/`, a second chart, not from
Victual's. It is stateful, and the Victual chart is kept for workloads that meet ADR-0010.
This mirrors the in-cluster PostgreSQL, which runs beside the chart when a deployment uses
it. Paperless-ngx itself is intended to run in the cluster. A household that does not want
Paperless-ngx installs nothing extra. `deploy/talos/up.sh` can install it before Victual,
with its own values file.

Deploying a stateful third-party service from this repository is recorded in the accepted
[ADR-0066](../adr/0066-supporting-services-are-deployed-beside-the-victual-chart.md), following
question 1's answer. Paperless-ngx is a *supporting service*: it keeps ADR-0010's unprivileged
and declared properties, may hold state on volumes because its package documents a backup and
a rehearsed restore, and its chart versions with upstream Paperless-ngx, not with
`version.json`.

### Components

Paperless-ngx runs a web server, a task worker, a scheduler and a document consumer. The
official image supervises all four in one container. Here they run as four containers in one
pod (question 7), each running one command from the same image, so each has its own probe and
resource limits, and no supervisor or shell is needed:

| Container | Runs | Probe |
|---|---|---|
| web | the web application and API | HTTP |
| worker | the Celery worker, which does OCR and indexing | Celery ping |
| scheduler | Celery beat, the periodic tasks | process liveness |
| consumer | watches the consume folder, by polling | process liveness |

- **One pod, one replica.** The pod belongs to a single-replica Deployment with the `Recreate`
  strategy, so a rollout never runs a second scheduler and scheduled tasks never run twice.
- **Shared volumes.** The four containers share the pod's data and media volumes, so
  ReadWriteOnce claims suffice: the worker writes the search index and the web server reads it
  on the same node. Only the consume volume is ReadWriteMany, for the NAS share.
- **Migrations first.** An init container runs `manage.py migrate` before the four start.
- **Fallback.** If the spike finds a process that misbehaves outside upstream's supervision, the
  fallback is one container with a supervisor, as upstream ships. Separate Deployments per
  process are not used: they would need data and media shared across pods and nodes, and a
  search index written over NFS by several pods.

Office documents are out of the first deployment (question 4). Without Apache Tika and
Gotenberg, Paperless-ngx consumes PDFs, images and plain text, and refuses Word, spreadsheet
and email files instead of storing them half-processed. The chart carries Tika and Gotenberg
as optional components, disabled by default, so enabling them later is a values change. When
enabled, Paperless-ngx's `PAPERLESS_TIKA_ENABLED` and endpoint settings point at them, and the
NetworkPolicy admits the traffic. The spike checks how each would be packaged under ADR-0066
decision 4 without enabling them. Until then, the household saves a rare office document as
PDF before filing it.

### Image

The image is built from nixpkgs' `paperless-ngx` derivation, pinned with the rest of the
flake, through `nix/images/lib.nix`. It runs as a non-root user on a read-only root, with
writable mounts only for the data, media, consume and temporary directories. It carries the
OCR tools Paperless-ngx calls: Tesseract with the household's languages, OCRmyPDF, Ghostscript,
unpaper, qpdf, pngquant and jbig2enc. A Nix check asserts the image has no shell, as the
existing images' checks do.

The OCR languages are fixed when the image is built, because its root is read-only and
Paperless-ngx cannot install languages at start-up as upstream's image does (question 3). The
image derivation takes a list of Tesseract languages, defaulting to English (`eng`) and
orientation and script detection (`osd`), which OCRmyPDF's automatic page rotation needs. A
household builds a variant by passing another list. The image records its languages in an
OCI label, so the chart's `PAPERLESS_OCR_LANGUAGE` value can be checked against what the image
carries. Adding a language is a rebuild and a new chart revision.

### Build and publication

The image is built in CI and pushed to GHCR as a **private** package (question 2). Only the
repository owner can pull it, so it is not conveyed to anyone and the GPL and AGPL source
obligations of a public image do not arise yet. Making it public is a later, separate change,
after the licence review and once plan 44's recommendation 4 on publishing source with every
image is decided.

- **Its own workflow.** A workflow for supporting-service images builds it, separate from
  `release.yml`, because ADR-0066 decision 6 versions it with upstream, not with Victual's `v*`
  tag. It runs on a tag of the form `paperless-ngx/v<upstream version>-r<chart revision>`, such
  as `paperless-ngx/v2.20.1-r1`.
- **Two architectures.** It builds `linux/amd64` on `ubuntu-latest` and `linux/arm64` on
  `ubuntu-24.04-arm`, as [ADR-0030](../adr/0030-released-images-are-published-to-ghcr.md)
  (Proposed) does for Victual's images, and publishes one multi-architecture tag. There is no
  `latest` tag.
- **Narrow permission.** Only the publish job holds `packages: write`. A pull request that
  changes the image builds both architectures without publishing.
- **Pulling.** The cluster pulls with an image pull secret supplied from 1Password through the
  existing secrets operator, as the deployment's other Secrets are.

### Storage

| Directory | Holds | Claim |
|---|---|---|
| media | originals and archived PDF/A copies | NFS, ReadWriteOnce, the largest |
| data | the search index, the classifier model, logs | NFS, ReadWriteOnce |
| consume | files waiting to be imported | NFS, ReadWriteMany, on a NAS directory that is also shared over SMB |

`PAPERLESS_CONSUMER_POLLING` is set, because NFS delivers no file-change events. The uid
follows the share's mapall user, as the PostgreSQL patch does.

A network scanner or a desktop hot folder writes into the consume directory over SMB, served by
the NAS itself, not by anything in the cluster (question 6). The NAS shares that one directory
over SMB and exports it over NFS; Paperless-ngx mounts the NFS export and reads what the scanner
wrote. Uploads through the web interface and the REST API do not use the folder.

Polling must not consume a file the scanner is still writing, so the consumer's polling delay
and retry settings are tuned against a real scan in the spike. The NAS share is a deployment prerequisite documented
with the chart, because the chart cannot create it.

### Database and broker

Paperless-ngx gets its own database and role on the household's PostgreSQL server, wherever
that runs. In production it is outside the cluster, so the chart takes a host, port and
database name, and the role is created there as a manual step. The role's
password comes from a Secret, so `roles.sql`'s manual-step model (ADR-0038 decision 10)
extends to it.

The broker is Valkey, not Redis. Valkey is BSD-3-Clause. Redis since 7.4 is under RSALv2
and SSPLv1, with AGPLv3 as a further option from Redis 8. The broker holds only queued tasks
and runs without persistence. A lost task means a document in the consume folder is picked
up again on the next poll, because the consumer removes a file only after it is stored.

### Sign-in

A Paperless-ngx client is added to the realm configuration under `deploy/keycloak/`, and
Paperless-ngx's `PAPERLESS_SOCIALACCOUNT_PROVIDERS` points at the realm, as its documentation's
Keycloak example shows. The household signs in to Victual and Paperless-ngx with the same
account. A local Paperless-ngx administrator account remains for recovery, as Victual keeps
a break-glass path.

### Linking to Victual

The chart creates nothing in Victual. A short setup step, documented with the chart,
creates:

- the custom field "Victual asset", which holds an asset's `vctl` identifier;
- a workflow on document added and updated, whose webhook action calls Victual's
  document-reference endpoint at its in-cluster address with a credential limited to that
  endpoint.

Plan 38 left open whether the webhook can carry the credential in a header. The spike
answers it against the running Paperless-ngx.

### Network

A NetworkPolicy limits Paperless-ngx's egress to PostgreSQL (an external address in
production), Valkey, Keycloak and Victual's
webhook endpoint, and DNS. Its own outbound features stay unreachable unless the household
enables them, because Paperless-ngx is a separate application whose configured addresses are
its own. Victual's no-outbound-URL rule is unaffected: Victual still makes no request to
Paperless-ngx.

### Backups

Documents must survive the loss of the cluster. Recommended: a CronJob runs Paperless-ngx's
document exporter to a separate claim on a schedule, alongside the existing PostgreSQL dumps.
The exporter's output can be re-imported into a fresh Paperless-ngx. A restore is rehearsed
before the deployment is relied on.

### Licence review

Paperless-ngx is GPL-3.0. Ghostscript, which OCRmyPDF needs, is AGPL-3.0. unpaper is GPL-2.0
and pngquant GPL-3.0. Running the image in the household is not redistribution. Publishing it
to GHCR is, and it carries the source-availability duties plan 44 recorded for Keycloak's
copyleft parts. The review lists every store path's licence with the same scripts plan 44
used, before any publication.

## Alternatives

| Option | Assessment |
|---|---|
| Paperless-ngx inside Victual's chart, off by default | Recommended against. The chart would ship a stateful workload against ADR-0010, and its values and templates would grow by a second application. |
| The upstream image (`ghcr.io/paperless-ngx/paperless-ngx`) | Recommended against for this repository's deployment. It runs as root under a supervisor and is built outside this repository, against ADR-0013. It remains what a household not using this chart would run. |
| A community Helm chart | Recommended against as the source of truth for the same reasons, and it would pin another chart's release cadence. It is useful as a reference for values and probes. |
| Plain kustomize manifests, like the in-cluster PostgreSQL | Possible. The maintainer asked for Helm, and Paperless-ngx has enough configuration that values files are worth having. |
| Redis as the broker | Recommended against on licence. Valkey is a compatible replacement under BSD-3-Clause. |

## Verification

1. The image builds for amd64 and arm64 from the flake, runs as non-root on a read-only root,
   and its Nix check finds no shell.
2. On the maintainer's arm64 cluster, a PDF placed in the consume folder over NFS is consumed
   within two polling intervals, its text is searchable, and the original and archive copies
   are on the media claim.
3. Deleting every Paperless-ngx pod loses no document, tag or custom field. Deleting the
   Valkey pod while a document waits in the consume folder leaves that document consumed once
   after both return.
4. A household member signs in through Keycloak. The local administrator account still works
   when Keycloak is down.
5. A document whose "Victual asset" field holds an asset's `vctl` identifier triggers one
   webhook call to Victual, which records one reference. A call with a credential lacking the
   document-reference right is refused.
6. With the NetworkPolicy applied, a request from the web container to an address outside the
   allowed list fails.
7. An export taken by the CronJob is imported into an empty Paperless-ngx in another namespace,
   and its document count, tags and custom field values match the source.
8. The licence review lists every store path in the image with its licence, and no
   copyleft-only component is unexplained.
9. A `paperless-ngx/v<version>-r<revision>` tag publishes one private GHCR tag listing
    `linux/amd64` and `linux/arm64`. A pull request changing the image builds both without
    publishing. The cluster pulls the image with the 1Password-supplied pull secret and fails to
    pull it without one.
10. The default image carries exactly `eng` and `osd`, and its OCI label lists them. A sideways
    scan is rotated upright on consumption. A build passing `[ "eng" "deu" "osd" ]` carries
    those three and labels them, and the default build is unchanged.
11. A multi-page scan sent to the NAS's SMB share is consumed once, complete, after the scanner
    finishes writing; a file copied in slowly is not consumed while still growing. A document
    uploaded through the web interface is stored without passing through the consume folder.
12. Killing the worker container restarts only it, and a document queued meanwhile is still
    processed once. A rollout of a new chart revision never shows two scheduler containers
    running at once. The init container's migration runs before the web container starts.

## Open questions

1. Should Paperless-ngx have its own chart, with a Proposed ADR recording that the repository
   may deploy a stateful third-party service beside its own workloads? Recommendation: yes.
   Maintainer decision; blocks the chart.

   > **Response:** The maintainer answered on 2026-12-27. Paperless-ngx gets its own chart in
   > this repository, under a general rule for supporting services rather than an exception.
   > Supporting services keep ADR-0010's unprivileged and declared properties and may hold
   > state only with a backup and a rehearsed restore. The chart's version follows upstream
   > Paperless-ngx. Recorded in the then-Proposed
   > [ADR-0066](../adr/0066-supporting-services-are-deployed-beside-the-victual-chart.md).
2. Is the image built only for the maintainer's cluster, or also published to GHCR?
   Recommendation: build it in CI and push it to a private location first; publish to GHCR only
   after the licence review and a decision on source distribution, which plan 44 recommendation
   4 left open for all images. Maintainer decision.

   > **Response:** The maintainer answered on 2026-12-27. The image is built in CI and pushed
   > to GHCR as a private package now, and made public later after the licence review. It has
   > its own workflow and tag scheme for supporting-service images. The cluster's image pull
   > secret comes from 1Password, like the existing Secrets.
3. Which OCR languages does the image carry? Each Tesseract language adds to the image. English
   alone is the smallest. Maintainer input.

   > **Response:** The maintainer answered on 2026-12-27: English only, plus `osd`, for their
   > household, and the languages may need to be configurable at build time. The derivation
   > takes a language list with `eng` and `osd` as the default.
4. Are office documents (Word, spreadsheets, email files) in scope? They need Tika and
   Gotenberg, two more services with Java and Chromium runtimes, which cost memory on Raspberry
   Pi nodes. Recommendation: out for the first deployment. Maintainer decision.

   > **Response:** The maintainer answered on 2026-12-28. Office documents are rare in the
   > household; Tika and Gotenberg stay out of the first deployment and are optional components
   > of the chart, disabled by default.
5. Should Paperless-ngx fetch mail over IMAP? It needs egress to the mail server and stored mail
   credentials. Recommendation: out for the first deployment; the consume folder covers scans
   and saved files. Maintainer decision.

   > **Response:** The maintainer answered on 2026-12-28: no mail intake for now. The
   > household uses Microsoft 365, so fetching its mail would need a special-purpose tool to be
   > packaged. An email can be saved as a PDF and uploaded. An `.eml` file uploaded directly
   > needs Tika and Gotenberg, which question 4 left disabled, so the PDF route is the one that
   > works with the first deployment. No mail egress is allowed.
6. Is the consume folder written by anything outside the pod, such as a network scanner or a
   desktop share? That decides between ReadWriteOnce and ReadWriteMany and how the share is
   exposed. Maintainer input.

   > **Response:** The maintainer answered on 2026-12-28: option B. A scanner or desktop writes
   > to a NAS directory shared over SMB, and Paperless-ngx reads the same directory over NFS
   > through a ReadWriteMany claim. No file-sharing service runs in the cluster. The scanner's
   > SMB support and the NAS's ability to share one directory over both protocols are checked
   > when the share is set up.
7. Is the web, worker, scheduler and consumer split right, or should the first deployment run
   upstream's single supervised container shape? Recommendation: try the split in the spike and
   fall back if a component misbehaves. Engineering decision.

   > **Response:** The maintainer answered on 2026-12-28: four containers in one pod, with one
   > supervised container as the fallback.
