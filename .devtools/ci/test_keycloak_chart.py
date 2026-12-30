"""The Keycloak chart at deploy/helm/keycloak/ (ADR-0068, under ADR-0066's rules).

It renders for the example and for kind's all-in-one pair, passes check_deploy_manifest.py like the
Victual chart, and agrees with that chart and with the realm configuration on what they share.
.devtools/keycloak-config/cluster.mjs tests it in a cluster.
"""
import json
import re
import tempfile
import unittest
from pathlib import Path

import yaml

import test_helm_chart as victual
from check_deploy_manifest import validate
from test_helm_chart import ROOT, by_kind, needs_helm, pod_spec

CHART = ROOT / "deploy/helm/keycloak"
KIND = ROOT / "deploy/kind"
EXAMPLE = (CHART / "values.example.yaml").read_text()
KIND_VALUES = (KIND / "keycloak.yaml").read_text()
REALM = json.loads((ROOT / "deploy/keycloak/realm.json").read_text())


def template(values):
    """Helm's result for the chart with `values`, a YAML text."""
    with tempfile.TemporaryDirectory() as tmp:
        path = Path(tmp) / "values.yaml"
        path.write_text(values)
        return victual.helm("template", "keycloak", str(CHART), "-f", str(path))


def render(values):
    result = template(values)
    if result.returncode:
        raise AssertionError(result.stderr)
    return [d for d in yaml.safe_load_all(result.stdout) if d]


def container(docs):
    (one,) = pod_spec(by_kind(docs, "Deployment")["keycloak"])["containers"]
    return one


def environment(docs):
    return {e["name"]: e.get("value", e.get("valueFrom")) for e in container(docs)["env"]}


class KeycloakVersionTest(unittest.TestCase):
    def test_the_chart_runs_the_version_the_realm_is_pinned_to(self):
        """ADR-0068 decisions 1 and 4, and ADR-0066 decision 6 for the chart's own version."""
        chart = yaml.safe_load((CHART / "Chart.yaml").read_text())
        self.assertEqual(chart["appVersion"], REALM["keycloakVersion"])
        self.assertRegex(chart["version"], rf"^{re.escape(chart['appVersion'])}-r[1-9][0-9]*$")


@needs_helm
class KeycloakChartTest(unittest.TestCase):
    example = EXAMPLE.replace("CHANGE-ME", "my")

    def test_the_example_is_refused_until_it_is_filled_in(self):
        result = template(EXAMPLE)
        self.assertNotEqual(result.returncode, 0)
        for field in ("url", "victualUrl", "database/host"):
            self.assertIn(f"/{field}", result.stderr.replace(".", "/"))

    def test_the_manifests_pass_the_workload_standard(self):
        for values in (self.example, KIND_VALUES):
            docs = render(values)
            self.assertEqual([e for d in docs for e in validate(d)], [])
            # Its state is the database (ADR-0068 decision 5): nothing here outlives a pod
            spec = pod_spec(by_kind(docs, "Deployment")["keycloak"])
            self.assertEqual([v["name"] for v in spec["volumes"] if not {"emptyDir", "configMap"} & v.keys()], [])
            self.assertFalse(by_kind(docs, "PersistentVolumeClaim"))

    def test_the_image_is_the_published_one_of_this_chart_version(self):
        """nix/keycloak.nix reads the tag from the same line."""
        chart = yaml.safe_load((CHART / "Chart.yaml").read_text())
        (container,) = pod_spec(by_kind(render(self.example), "Deployment")["keycloak"])["containers"]
        self.assertEqual(container["image"], f"ghcr.io/datagen24/victual-keycloak:{chart['version']}")

    def test_two_replicas_that_never_mix_versions(self):
        """ADR-0055 decision 2."""
        docs = render(self.example)
        spec = by_kind(docs, "Deployment")["keycloak"]["spec"]
        self.assertEqual((spec["replicas"], spec["strategy"]), (2, {"type": "Recreate"}))
        self.assertEqual(by_kind(docs, "PodDisruptionBudget")["keycloak"]["spec"]["maxUnavailable"], 1)

    def test_the_ingress_publishes_the_realm_and_nothing_administrative(self):
        (rule,) = by_kind(render(self.example), "Ingress")["keycloak"]["spec"]["rules"]
        self.assertEqual(rule["host"], "my-auth.example.com")
        self.assertEqual([p["path"] for p in rule["http"]["paths"]],
                         ["/realms/victual", "/.well-known/oauth-authorization-server/realms/victual", "/resources"])
        self.assertFalse(by_kind(render(KIND_VALUES), "Ingress"))

    def test_forwarded_headers_are_trusted_only_behind_the_ingress(self):
        self.assertEqual(environment(render(self.example))["KC_PROXY_HEADERS"], "xforwarded")
        self.assertNotIn("KC_PROXY_HEADERS", environment(render(KIND_VALUES)))

    def test_no_password_is_in_the_manifests(self):
        env = environment(render(self.example))
        self.assertEqual({n for n, v in env.items() if isinstance(v, dict)},
                         {"KC_DB_USERNAME", "KC_DB_PASSWORD", "KC_BOOTSTRAP_ADMIN_USERNAME", "KC_BOOTSTRAP_ADMIN_PASSWORD"})
        self.assertFalse(by_kind(render(self.example), "Secret"))
        # The administrator's Secret is deleted after the setup, and the pods have to start without it
        self.assertTrue(env["KC_BOOTSTRAP_ADMIN_PASSWORD"]["secretKeyRef"]["optional"])

    def test_the_database_address(self):
        self.assertEqual(environment(render(self.example))["KC_DB_URL"], "jdbc:postgresql://my:5432/keycloak")
        values = yaml.safe_load(self.example)
        values["database"].update(port=6543, sslmode="verify-full")
        self.assertEqual(environment(render(yaml.safe_dump(values)))["KC_DB_URL"],
                         "jdbc:postgresql://my:6543/keycloak?sslmode=verify-full")

    def test_discovery_names_victuals_registration_endpoint(self):
        docs = render(self.example)
        document = json.loads(by_kind(docs, "ConfigMap")["keycloak-discovery"]["data"]["discovery.json"])
        shown = [s["name"] for s in REALM["clientScopes"] if s.get("displayOnConsentScreen")]
        self.assertEqual(document, {
            "registration_endpoint": "https://my-victual.example.com/oauth/register",
            "scopes_supported": ["openid", *shown],
        })
        self.assertEqual(len(container(docs)["args"]), 2)
        without = render(self.example.replace("victualUrl: https://my-victual.example.com", 'victualUrl: ""'))
        self.assertNotIn("args", container(without))
        self.assertFalse(by_kind(without, "ConfigMap"))


@needs_helm
class AllInOneTest(unittest.TestCase):
    """Kind's pair of values files (ADR-0068 decision 3): each half names what the other serves."""

    def test_install_guide_with_the_default_mcp_ingress_disabled(self):
        guide = (ROOT / "deploy/keycloak/README.md").read_text()
        section = guide.split("## Run Keycloak in the cluster", 1)[1]
        values = yaml.safe_load(section.split("```yaml", 1)[1].split("```", 1)[0])
        docs = victual.render(values)
        setup = by_kind(docs, "Job")["victual-keycloak-setup"]
        env = {e["name"]: e.get("value") for e in pod_spec(setup)["containers"][0]["env"]}
        sidecar = by_kind(docs, "ConfigMap")["victual-mcp-config"]["data"]
        self.assertEqual(env["VICTUAL_MCP_AUDIENCE"], "https://mcp.example.com/mcp")
        for audience in ("API_AUDIENCE", "MCP_AUDIENCE"):
            self.assertEqual(env[f"VICTUAL_{audience}"], sidecar[f"OAUTH_{audience}"])

    def test_the_two_halves_agree(self):
        result = victual.helm("template", "victual", str(victual.CHART), "-f", str(KIND / "values.yaml"), "-f", str(KIND / "oauth.yaml"))
        self.assertEqual(result.returncode, 0, result.stderr)
        docs = [d for d in yaml.safe_load_all(result.stdout) if d]
        self.assertEqual([e for d in docs for e in validate(d)], [])

        keycloak, oauth = yaml.safe_load(KIND_VALUES), yaml.safe_load((KIND / "oauth.yaml").read_text())
        settings, setup = oauth["settings"], oauth["keycloakSetup"]
        base = yaml.safe_load((KIND / "values.yaml").read_text())["baseUrl"]
        service = by_kind(render(KIND_VALUES), "Service")["keycloak"]
        inside = f"http://{service['metadata']['name']}:{service['spec']['ports'][0]['port']}"
        self.assertEqual(settings["OAUTH_ISSUER"], f"{keycloak['url']}/realms/{REALM['realm']['realm']}")
        self.assertEqual(settings["OAUTH_API_AUDIENCE"], f"{base}/api")
        self.assertEqual(settings["OAUTH_DISCOVERY_URL"], f"{inside}/realms/{REALM['realm']['realm']}/.well-known/openid-configuration")
        self.assertEqual((setup["url"], setup["adminUrl"]), (keycloak["url"], inside))
        self.assertEqual(setup["redirectUri"], f"{base}/oauth/callback")
        self.assertEqual(keycloak["victualUrl"], base)

    def test_the_victual_chart_runs_no_keycloak(self):
        """ADR-0068 decision 2: only the realm's setup Job, off by default."""
        for path in (victual.CHART / "templates").glob("*.yaml"):
            self.assertNotRegex(path.read_text(), r"name: keycloak\n")


if __name__ == "__main__":
    unittest.main()
