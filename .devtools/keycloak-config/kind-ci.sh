#!/usr/bin/env bash
# Gate E runs destructive failover and restore cases. Use a fresh GitHub-hosted Linux
# runner, with the six Nix images already loaded from the build for this commit.
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/../.."
if [[ ${GITHUB_ACTIONS:-} != true || ${RUNNER_OS:-} != Linux || ${RUNNER_ARCH:-} != X64 ||
      -e deploy/kind/.secrets || -L deploy/kind/.secrets ]]; then
  echo "Gate E requires a fresh Linux amd64 Actions checkout." >&2
  exit 2
fi

umask 077
work=$(mktemp -d "${RUNNER_TEMP:?}/gate-e.XXXXXXXX")
export PATH="$work/linux-amd64:$work:$PATH"
export KIND_EXPERIMENTAL_PROVIDER=docker
export KIND_CLUSTER="gate-e-${GITHUB_RUN_ID:?}-${GITHUB_RUN_ATTEMPT:?}"
export KUBECONFIG="$work/kubeconfig" KUBE_CONTEXT="kind-$KIND_CLUSTER" VICTUAL_NAMESPACE=victual
unset VICTUAL_IMAGE_TAG

# Use the same Helm release as the chart checks. Helm 4 is required by up.sh.
curl -fsSL --retry 3 https://get.helm.sh/helm-v4.3.0-linux-amd64.tar.gz -o "$work/helm.tar.gz"
echo "86584a54def73570558f66f5111cc53dfed56689637ae32c1201205d494f54fb  $work/helm.tar.gz" | sha256sum --check --strict
tar -xzf "$work/helm.tar.gz" -C "$work" linux-amd64/helm
curl -fsSL --retry 3 https://github.com/kubernetes-sigs/kind/releases/download/v0.31.0/kind-linux-amd64 -o "$work/kind"
echo "eb244cbafcc157dff60cf68693c14c9a75c4e6e6fedaf9cd71c58117cb93e3fa  $work/kind" | sha256sum --check --strict
chmod 700 "$work/kind"
kind version
helm version --short
kubectl version --client

version=$(jq -er .Version version.json)
for component in app web migrate mcp keycloak-setup keycloak; do
  tag=$version
  if [[ $component == keycloak ]]; then
    tag=$(sed -n 's/^version: *//p' deploy/helm/keycloak/Chart.yaml)
  fi
  image="victual-$component:$tag"
  docker image inspect --format "$image {{.Id}}" "$image"
  docker tag "$image" "localhost/$image"
done
docker pull docker.io/library/postgres:16

# The kubeconfig belongs solely to this test. Never reuse or delete another cluster.
if kind get clusters | grep -Fxq "$KIND_CLUSTER"; then
  echo "Refusing to use an existing cluster." >&2
  exit 1
fi
kind create cluster --name "$KIND_CLUSTER" --kubeconfig "$KUBECONFIG" --wait 120s
cleanup() {
  if [[ $? != 0 ]]; then
    kubectl --context "$KUBE_CONTEXT" -n "$VICTUAL_NAMESPACE" get pods,deployments,jobs || true
  fi
  kind delete cluster --name "$KIND_CLUSTER"
}
trap cleanup EXIT
deploy/kind/up.sh all-in-one

# Exercise both MCP replicas with the SDK pinned by the sidecar tests.
npm ci --ignore-scripts --prefix mcp
npm run build --prefix mcp
timeout 4m node .devtools/keycloak-config/mcp-soak.mjs

# A failed request can include the login page or response body. Keep the case names
# and verdicts in Actions, with the raw diagnostics confined to this runner.
result=0
timeout 15m node .devtools/keycloak-config/cluster.mjs > "$work/cluster.log" 2>&1 || result=$?
sed -n -E 's/^((pass|FAIL)  [^:]+):.*/\1/p' "$work/cluster.log"
if [[ $result != 0 ]]; then
  echo "The cluster harness failed with exit status $result." >&2
  grep -E 'did not become ready$| at .*cluster\.mjs:[0-9]+:[0-9]+' "$work/cluster.log" | head -12 >&2 || true
  exit "$result"
fi

# This permanently revokes one disposable client. Run it after the restore.
timeout 6m node .devtools/keycloak-config/workload.mjs
