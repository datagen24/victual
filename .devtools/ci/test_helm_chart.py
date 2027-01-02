"""The Helm chart at deploy/helm/victual/ meets ADR-0038's acceptance prerequisites 1 to 3.

1. Rendered with ci/k3s-values.yaml, it is the committed deploy/k3s/, which the parity tests
   and check_deploy_manifest.py read unchanged; a hand edit there fails this test.
2. Every values file in ci/ renders, hooks included, and passes check_deploy_manifest.py;
   each file in ci/negative/ fails it, which proves the check is looking.
3. values.example.yaml, unedited, is refused at install with the CHANGE-ME field's path.

Decision 8's two deployments, deploy/kind/values.yaml and deploy/talos/values.yaml, are
checked the same way as the matrix, and for what each is for.

The rest port deploy/production/render.py's tests (one Secret per credential, plan 36's item
layout) and its refusals, now values.schema.json's.

Helm is required. CI installs a pinned version (tests.yml, the lint job); without Helm this
file skips locally and fails under CI.
"""
import copy
import json
import re
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest

import yaml

import render_k3s
from check_deploy_manifest import validate

ROOT = Path(__file__).resolve().parents[2]
CHART = ROOT / "deploy/helm/victual"
MATRIX = sorted((CHART / "ci").glob("*.yaml"))
NEGATIVE = sorted((CHART / "ci/negative").glob("*.yaml"))
# What this repository deploys, as distinct from the matrix's what-can-ship (decision 8).
KIND_VALUES = ROOT / "deploy/kind/values.yaml"
TALOS_VALUES = ROOT / "deploy/talos/values.yaml"
DEPLOYMENTS = [KIND_VALUES, TALOS_VALUES]
DB_CREDENTIAL = {"VICTUAL_DB_USER", "VICTUAL_DB_PASSWORD"}

HELM = shutil.which("helm")
if not HELM and os.environ.get("CI"):
    raise RuntimeError("helm is not installed; the lint job installs it before the CI scripts' tests")
needs_helm = unittest.skipUnless(HELM, "helm is not installed")


def helm(*args):
    # No kubeconfig: nothing here may reach a cluster, and the CI runner has none to reach.
    env = dict(os.environ, KUBECONFIG=os.devnull)
    return subprocess.run(["helm", *args], capture_output=True, text=True, env=env)


def render(values, *, hooks=True):
    """The chart's documents for a values file or a dict of values."""
    with tempfile.TemporaryDirectory() as tmp:
        if isinstance(values, dict):
            path = Path(tmp) / "values.yaml"
            path.write_text(yaml.safe_dump(values))
        else:
            path = values
        stream = render_k3s.helm_template(path, hooks=hooks)
    return [d for d in yaml.safe_load_all(stream) if d]


def refusal(values):
    """Helm's error for values the schema refuses; fails the test if it renders."""
    with tempfile.TemporaryDirectory() as tmp:
        path = Path(tmp) / "values.yaml"
        path.write_text(yaml.safe_dump(values))
        result = helm("template", "victual", str(CHART), "-f", str(path))
    if result.returncode == 0:
        raise AssertionError(f"rendered, but should have been refused: {values}")
    return result.stderr


def by_kind(docs, kind):
    return {d["metadata"]["name"]: d for d in docs if d["kind"] == kind}


def app_container(docs):
    deployment = by_kind(docs, "Deployment")["victual"]
    (app,) = [c for c in deployment["spec"]["template"]["spec"]["containers"] if c["name"] == "app"]
    return app


class ChartVersionTest(unittest.TestCase):
    def test_the_chart_version_is_version_json(self):
        """ADR-0038 decision 4: one version for the chart, the application and the images."""
        version = json.loads((ROOT / "version.json").read_text())["Version"]
        chart = yaml.safe_load((CHART / "Chart.yaml").read_text())
        self.assertEqual(chart["version"], version)
        self.assertEqual(chart["appVersion"], version)


@needs_helm
class RenderedBaseTest(unittest.TestCase):
    """Prerequisite 1: deploy/k3s/ is the chart's rendering, and nothing else."""

    def test_deploy_k3s_is_the_chart_rendered(self):
        rendered = render_k3s.files(render_k3s.helm_template())
        diff = render_k3s.differences(rendered, render_k3s.committed())
        self.assertEqual(diff, "", "deploy/k3s/ differs from the chart; run python3 .devtools/ci/render_k3s.py")

    def test_a_hand_edit_is_reported(self):
        rendered = render_k3s.files(render_k3s.helm_template())
        edited = dict(render_k3s.committed())
        edited["victual.yaml"] = edited["victual.yaml"].replace("replicas: 1", "replicas: 2", 1)
        self.assertNotEqual(edited, render_k3s.committed(), "the edit did not apply")
        self.assertIn("+  replicas: 1", render_k3s.differences(rendered, edited))

    def test_a_stray_file_is_reported(self):
        rendered = render_k3s.files(render_k3s.helm_template())
        extra = dict(render_k3s.committed(), **{"stray.yaml": "kind: ConfigMap\n"})
        self.assertIn("deploy/k3s/stray.yaml", render_k3s.differences(rendered, extra))

    def test_the_base_renders_no_hook(self):
        """Decision 2 renders with --no-hooks; decision 9's hooks would show here."""
        hooked = [
            d for d in render(CHART / "ci/k3s-values.yaml", hooks=True)
            if "helm.sh/hook" in (d["metadata"].get("annotations") or {})
        ]
        self.assertEqual(hooked, [], "a hook is in the k3s values' rendering: is it --no-hooks?")


@needs_helm
class ValuesMatrixTest(unittest.TestCase):
    """Prerequisite 2: what can ship passes ADR-0010's manifest check, not only the base."""

    def test_every_matrix_entry_renders_and_passes(self):
        self.assertGreater(len(MATRIX), 1)
        for path in MATRIX:
            with self.subTest(path.name):
                errors = [e for d in render(path) for e in validate(d)]
                self.assertEqual(errors, [])

    def test_every_negative_control_fails(self):
        self.assertTrue(NEGATIVE, "ci/negative/ is empty: nothing shows the check can fail")
        for path in NEGATIVE:
            with self.subTest(path.name):
                errors = [e for d in render(path) for e in validate(d)]
                self.assertNotEqual(errors, [], f"{path.name} passed check_deploy_manifest.py")

    def test_the_matrix_enables_each_optional_part_and_each_secrets_mode(self):
        """Decision 3: every optional workload and every secrets mode renders at least once."""
        sources, seen = set(), set()
        for path in MATRIX:
            values = yaml.safe_load(path.read_text())
            sources.add(((values.get("secrets") or {}).get("source")) or "placeholder")
            for doc in render(path):
                seen.add((doc["kind"], doc["metadata"]["name"]))
        self.assertEqual(sources, {"placeholder", "inline", "onepassword", "existing"})
        for wanted in [
            ("Deployment", "victual-mcp"),
            ("CronJob", "victual-label-renderer"),
            ("CronJob", "victual-label-worker"),
            ("CronJob", "victual-maintenance"),
            ("CronJob", "victual-workload-disabler"),
            ("Ingress", "victual"),
            ("Ingress", "victual-mcp"),
            ("OnePasswordItem", "victual-db-migrate"),
            ("Secret", "victual-mqtt"),
            ("Secret", "victual-influxdb"),
            ("Job", "victual-upgrade-preflight"),
            ("Job", "victual-publish-state"),
            ("Job", "victual-keycloak-setup"),
        ]:
            self.assertIn(wanted, seen)


def hooks(docs):
    """{name: Job} for the documents Helm runs as hooks."""
    return {
        d["metadata"]["name"]: d for d in docs
        if "helm.sh/hook" in (d["metadata"].get("annotations") or {})
    }


def pod_spec(doc):
    spec = doc["spec"]
    if doc["kind"] == "CronJob":
        spec = spec["jobTemplate"]["spec"]
    return spec["template"]["spec"]


def secret_readers(docs, secret):
    """(kind, name, container) for every container that can read the Secret `secret`."""
    readers = set()
    for doc in docs:
        if doc["kind"] not in {"Deployment", "Job", "CronJob", "Pod", "StatefulSet", "DaemonSet"}:
            continue
        spec = pod_spec(doc)
        mounted = {v["name"] for v in spec.get("volumes") or []
                   if (v.get("secret") or {}).get("secretName") == secret
                   or any(source.get("secret", {}).get("name") == secret
                          for source in v.get("projected", {}).get("sources", []))}
        for container in (spec.get("initContainers") or []) + (spec.get("containers") or []):
            names = {r["secretRef"]["name"] for r in container.get("envFrom") or [] if "secretRef" in r}
            names |= {e["valueFrom"]["secretKeyRef"]["name"] for e in container.get("env") or []
                      if "secretKeyRef" in (e.get("valueFrom") or {})}
            if secret in names or mounted & {m["name"] for m in container.get("volumeMounts") or []}:
                readers.add((doc["kind"], doc["metadata"]["name"], container["name"]))
    return readers


@needs_helm
class HookJobTest(unittest.TestCase):
    """ADR-0038 decision 9: the preflight before an upgrade, MQTT publication after one."""

    PREFLIGHT = "victual-upgrade-preflight"
    PUBLISH = "victual-publish-state"

    def test_the_migrate_secret_has_two_readers(self):
        """Consequences: the preflight Job and the migrate initContainer, and nothing else.

        test_deploy_pod_parity.py checks the pod; this checks everything the chart renders,
        hooks included, for every values file in the matrix.
        """
        for path in MATRIX:
            with self.subTest(path.name):
                values = yaml.safe_load(path.read_text()) or {}
                name = ((values.get("secrets") or {}).get("names") or {}).get("migrate", "victual-db-migrate")
                expected = {("Deployment", "victual", "migrate")}
                if (values.get("upgradePreflight") or {}).get("enabled", True):
                    expected.add(("Job", self.PREFLIGHT, "preflight"))
                self.assertEqual(secret_readers(render(path), name), expected)

    def test_the_preflight_runs_before_an_upgrade_from_the_migrate_image(self):
        job = hooks(render(CHART / "ci/inline-no-features.yaml"))[self.PREFLIGHT]
        annotations = job["metadata"]["annotations"]
        self.assertEqual(annotations["helm.sh/hook"], "pre-upgrade")
        # The refusal's report is the Job's log: a failed hook must not be deleted.
        self.assertNotIn("hook-failed", annotations.get("helm.sh/hook-delete-policy", ""))
        # One run: a retry would repeat the refusal and hide the exit code behind a backoff.
        self.assertEqual(job["spec"]["backoffLimit"], 0)
        (container,) = pod_spec(job)["containers"]
        self.assertEqual(container["image"].rsplit(":", 1)[0], "ghcr.io/datagen24/victual-migrate")
        self.assertEqual(container["command"], ["/opt/victual/php", "bin/victual-timestamp-preflight"])

    def test_the_database_roles_follow_the_prefix_and_single_names(self):
        values = filled_inline(False)
        values["database"].update(rolePrefix="home_", roles={"app": "grocery_web", "mqtt_publisher": "grocery_state"})
        docs = render(values)
        users = {name: secret["stringData"]["VICTUAL_DB_USER"] for name, secret in by_kind(docs, "Secret").items() if "VICTUAL_DB_USER" in secret["stringData"]}
        self.assertEqual(users, {"victual-db-migrate": "home_migrate", "victual-db-app": "grocery_web"})
        config = by_kind(docs, "ConfigMap")["victual-config"]["data"]
        self.assertEqual(config["VICTUAL_DB_ROLE_PREFIX"], "home_")
        self.assertEqual(config["VICTUAL_DB_ROLE_APP"], "grocery_web")
        self.assertEqual(config["VICTUAL_DB_ROLE_MQTT_PUBLISHER"], "grocery_state")

    def test_a_default_install_names_no_database_role_setting(self):
        config = by_kind(render(filled_inline(False)), "ConfigMap")["victual-config"]["data"]
        self.assertEqual([key for key in config if key.startswith("VICTUAL_DB_ROLE")], [])

    def test_the_preflight_can_be_turned_off(self):
        values = filled_inline(False)
        values["upgradePreflight"] = {"enabled": False}
        self.assertNotIn(self.PREFLIGHT, hooks(render(values)))

    def test_publication_runs_after_install_and_upgrade_only_with_mqtt(self):
        self.assertNotIn(self.PUBLISH, hooks(render(filled_inline(False))))
        job = hooks(render(filled_inline(True)))[self.PUBLISH]
        self.assertEqual(job["metadata"]["annotations"]["helm.sh/hook"], "post-install,post-upgrade")
        (container,) = pod_spec(job)["containers"]
        self.assertEqual(container["image"].rsplit(":", 1)[0], "ghcr.io/datagen24/victual-app")
        self.assertEqual(container["command"], ["/opt/victual/php", "bin/victual-publish-state"])

    def test_publication_job_holds_only_the_passwords_it_uses(self):
        for path, broker in (("inline-all-features.yaml", True), ("hooks-inline-anonymous-mqtt.yaml", False)):
            with self.subTest(path=path):
                docs = render(CHART / "ci" / path)
                (job,) = pod_spec(hooks(docs)[self.PUBLISH])["containers"]
                self.assertEqual(job["envFrom"], [{"configMapRef": {"name": "victual-config"}}])
                job_reader = ("Job", self.PUBLISH, "publish-state")
                for name in ("victual-db-app", "victual-db-migrate", "victual-influxdb"):
                    self.assertNotIn(job_reader, secret_readers(docs, name))
                expected = [("victual-db-mqtt-publisher", "VICTUAL_MQTT_DB_PASSWORD")]
                if broker:
                    expected.append(("victual-mqtt", "VICTUAL_MQTT_PASSWORD"))
                references = []
                for entry in job["env"]:
                    ref = entry["valueFrom"]["secretKeyRef"]
                    self.assertEqual(ref["key"], entry["name"])
                    self.assertFalse(ref.get("optional", False))
                    references.append((ref["name"], ref["key"]))
                self.assertCountEqual(references, expected)

    def test_publisher_secret_readers_in_each_mode(self):
        for mode in ("placeholder", "inline", "existing", "onepassword"):
            for enabled in (False, True):
                with self.subTest(mode=mode, enabled=enabled):
                    values = filled_inline(enabled)
                    values["mqtt"]["username"] = ""
                    values["labelWorkers"]["enabled"] = True
                    values["secrets"]["inline"].update(labelRendererKey="renderer", labelWorkerKey="worker")
                    name = "kitchen-state-login"
                    values["secrets"].update(source=mode, names={"mqttPublisher": name},
                                             onepassword={"vault": "household", "items": {"mqttPublisher": "state-login"}})
                    docs = render(values)
                    readers = secret_readers(docs, name)
                    self.assertEqual(readers, {("Deployment", "victual", "app"),
                                               ("Job", self.PUBLISH, "publish-state")} if enabled else set())
                    secrets, items = by_kind(docs, "Secret"), by_kind(docs, "OnePasswordItem")
                    self.assertEqual(name in secrets, enabled and mode in ("placeholder", "inline"))
                    self.assertEqual(name in items, enabled and mode == "onepassword")
                    self.assertEqual(self.PUBLISH in hooks(docs), enabled)
                    if name in secrets:
                        data = secrets[name]["stringData"]
                        self.assertEqual(set(data), {"VICTUAL_MQTT_DB_PASSWORD"})
                        self.assertTrue(data["VICTUAL_MQTT_DB_PASSWORD"])
                        self.assertEqual(data["VICTUAL_MQTT_DB_PASSWORD"] == "publisher", mode == "inline")
                    if name in items:
                        self.assertEqual(items[name]["spec"]["itemPath"], "vaults/household/items/state-login")
                    if enabled:
                        # A missing external Secret stops publication but the web pod must still start.
                        app_env = {entry["name"]: entry for entry in app_container(docs)["env"]}
                        self.assertNotIn(name, [entry["secretRef"]["name"] for entry in app_container(docs)["envFrom"]
                                                if "secretRef" in entry])
                        self.assertEqual(app_env["VICTUAL_MQTT_DB_PASSWORD"]["valueFrom"]["secretKeyRef"],
                                         {"name": name, "key": "VICTUAL_MQTT_DB_PASSWORD", "optional": True})
                        (job,) = pod_spec(hooks(docs)[self.PUBLISH])["containers"]
                        self.assertEqual(job["env"], [{"name": "VICTUAL_MQTT_DB_PASSWORD", "valueFrom": {
                            "secretKeyRef": {"name": name, "key": "VICTUAL_MQTT_DB_PASSWORD"}}}])
                        self.assertEqual(job["envFrom"], [{"configMapRef": {"name": "victual-config"}}])

    def test_a_numeric_secret_name_remains_a_string(self):
        values = filled_inline(True)
        name = "12345"
        values["secrets"]["names"] = {"mqttPublisher": name}
        docs = render(values)
        self.assertIn(name, by_kind(docs, "Secret"))
        self.assertEqual(secret_readers(docs, name), {("Deployment", "victual", "app"),
                                                     ("Job", self.PUBLISH, "publish-state")})

    def test_publisher_endpoint_and_role_are_independent_of_the_request_and_broker(self):
        values = filled_inline(True)
        values["database"].update(host="transaction-pool", port=6432, name="pantry", sslmode="verify-full",
                                  rolePrefix="home_", roles={"mqtt_publisher": "grocery_state"})
        values["mqtt"].update(databaseHost="session-pool", databasePort=6433, port=8883)
        config = by_kind(render(values), "ConfigMap")["victual-config"]["data"]
        expected = {"VICTUAL_DB_HOST": "transaction-pool", "VICTUAL_DB_PORT": "6432", "VICTUAL_DB_NAME": "pantry",
                    "VICTUAL_DB_SSLMODE": "verify-full", "VICTUAL_DB_ROLE_PREFIX": "home_",
                    "VICTUAL_DB_ROLE_MQTT_PUBLISHER": "grocery_state", "VICTUAL_MQTT_DB_HOST": "session-pool",
                    "VICTUAL_MQTT_DB_PORT": "6433", "VICTUAL_MQTT_HOST": "mqtt.example.internal",
                    "VICTUAL_MQTT_PORT": "8883"}
        self.assertEqual({key: config[key] for key in expected}, expected)
        self.assertFalse({"VICTUAL_MQTT_DB_PASSWORD", "VICTUAL_DB_USER", "VICTUAL_DB_PASSWORD"} & set(config))
        values["mqtt"]["enabled"] = False
        config = by_kind(render(values), "ConfigMap")["victual-config"]["data"]
        self.assertFalse({"VICTUAL_MQTT_DB_HOST", "VICTUAL_MQTT_DB_PORT"} & set(config))

    def test_no_hook_pod_is_selected_by_the_service(self):
        """The Service selects app.kubernetes.io/name: victual; a hook pod answering it would be wrong."""
        docs = render(CHART / "ci/inline-all-features.yaml")
        selector = by_kind(docs, "Service")["victual"]["spec"]["selector"]
        for name, job in hooks(docs).items():
            with self.subTest(name):
                labels = job["spec"]["template"]["metadata"]["labels"]
                self.assertFalse(selector.items() <= labels.items())


@needs_helm
class ExampleValuesTest(unittest.TestCase):
    """Prerequisite 3: the example is refused at install until every CHANGE-ME is filled."""

    EXAMPLE = CHART / "values.example.yaml"

    @staticmethod
    def placeholders(node, path=""):
        if isinstance(node, dict):
            for key, value in node.items():
                yield from ExampleValuesTest.placeholders(value, f"{path}/{key}")
        elif isinstance(node, str) and "CHANGE-ME" in node:
            yield path

    def test_install_with_the_example_unedited_names_a_change_me_field(self):
        # --dry-run=client validates exactly as an install does, without a cluster.
        result = helm(
            "install", "victual", str(CHART), "-f", str(self.EXAMPLE), "--dry-run=client",
        )
        self.assertNotEqual(result.returncode, 0)
        fields = list(self.placeholders(yaml.safe_load(self.EXAMPLE.read_text())))
        self.assertTrue(fields)
        named = [f for f in fields if f"at '{f}'" in result.stderr]
        self.assertTrue(named, f"no CHANGE-ME field named in:\n{result.stderr}")

    def test_the_example_with_its_placeholders_filled_renders_and_passes(self):
        text = self.EXAMPLE.read_text().replace("CHANGE-ME", "filled")
        docs = render(yaml.safe_load(text))
        self.assertEqual([e for d in docs for e in validate(d)], [])
        self.assertIn("victual", by_kind(docs, "Ingress"))


@needs_helm
class DeploymentValuesTest(unittest.TestCase):
    """Decision 8: deploy/kind and deploy/talos are values files for the chart."""

    def test_each_renders_and_passes(self):
        for path in DEPLOYMENTS:
            with self.subTest(path.parent.name):
                errors = [e for d in render(path) for e in validate(d)]
                self.assertEqual(errors, [])

    def test_the_migrate_secret_has_two_readers(self):
        for path in DEPLOYMENTS:
            with self.subTest(path.parent.name):
                self.assertEqual(secret_readers(render(path), "victual-db-migrate"), {
                    ("Deployment", "victual", "migrate"),
                    ("Job", HookJobTest.PREFLIGHT, "preflight"),
                })

    def test_kind_runs_the_local_build_against_its_own_postgres(self):
        docs = render(KIND_VALUES)
        images = {c["image"] for d in docs if d["kind"] in {"Deployment", "Job"}
                  for c in pod_spec(d).get("initContainers", []) + pod_spec(d)["containers"]}
        self.assertTrue(images)
        self.assertTrue(all(i.startswith("localhost/victual-") for i in images), images)
        self.assertEqual(by_kind(docs, "ConfigMap")["victual-config"]["data"]["VICTUAL_DB_HOST"], "victual-postgres")
        # up.sh creates the Secrets from deploy/kind/.secrets/; the chart renders none.
        self.assertEqual(by_kind(docs, "Secret"), {})
        self.assertNotIn("victual-label-renderer", by_kind(docs, "CronJob"))

    def test_talos_serves_its_ingress_host_with_secrets_from_1password(self):
        docs = render(TALOS_VALUES)
        (rule,) = by_kind(docs, "Ingress")["victual"]["spec"]["rules"]
        url = by_kind(docs, "ConfigMap")["victual-config"]["data"]["VICTUAL_BASE_URL"]
        self.assertEqual(url, f"http://{rule['host']}")
        self.assertEqual(by_kind(docs, "Secret"), {})
        self.assertEqual(set(by_kind(docs, "OnePasswordItem")),
                         {"victual-db-migrate", "victual-db-app", "victual-bootstrap-admin"})
        self.assertEqual(set(by_kind(docs, "CronJob")), {"victual-maintenance"})


def filled_inline(features):
    """Inline secrets, with MQTT and InfluxDB on or off: render.py's test matrix."""
    values = {
        "baseUrl": "https://victual.example.com",
        "database": {"host": "postgres.example.internal"},
        "mqtt": {"enabled": features, "host": "mqtt.example.internal", "username": "victual" if features else ""},
        "influxdb": {"enabled": features, "url": "http://influxdb.example.internal:8086"},
        "labelWorkers": {"enabled": False},
        "secrets": {"source": "inline", "inline": {
            "migratePassword": "m", "appPassword": "a", "bootstrapAdminPassword": "b",
        }},
    }
    if features:
        values["mqtt"]["databaseHost"] = "postgres-direct.example.internal"
        values["secrets"]["inline"].update(mqttPublisherPassword="publisher", mqttPassword="mq", influxdbToken="it")
    return values


def onepassword(features):
    values = filled_inline(features)
    values["secrets"] = {"source": "onepassword", "onepassword": {"vault": "household"}}
    return values


@needs_helm
class SecretPerCredentialTest(unittest.TestCase):
    """deploy/production/render.py's tests, against the chart (plan 36, "Item layout")."""

    def test_inline_secrets_hold_one_credential_each(self):
        for features in (False, True):
            secrets = {n: set(d["stringData"]) for n, d in by_kind(render(filled_inline(features)), "Secret").items()}
            expected = {
                "victual-db-migrate": DB_CREDENTIAL,
                "victual-db-app": DB_CREDENTIAL,
                "victual-bootstrap-admin": {"VICTUAL_BOOTSTRAP_ADMIN_PASSWORD"},
            }
            if features:
                expected["victual-mqtt"] = {"VICTUAL_MQTT_PASSWORD"}
                expected["victual-db-mqtt-publisher"] = {"VICTUAL_MQTT_DB_PASSWORD"}
                expected["victual-influxdb"] = {"VICTUAL_INFLUXDB_TOKEN"}
            self.assertEqual(secrets, expected, f"features={features}")

    def test_onepassword_has_one_item_per_credential_and_no_secret(self):
        for features in (False, True):
            docs = render(onepassword(features))
            items = by_kind(docs, "OnePasswordItem")
            expected = {"victual-db-migrate", "victual-db-app", "victual-bootstrap-admin"}
            if features:
                expected |= {"victual-mqtt", "victual-influxdb", "victual-db-mqtt-publisher"}
            self.assertEqual(set(items), expected, f"features={features}")
            self.assertEqual(
                items["victual-db-app"]["spec"]["itemPath"], "vaults/household/items/victual-db-app",
            )
            # Nothing for an apply to overwrite what the Connect operator writes.
            self.assertEqual(by_kind(docs, "Secret"), {}, f"features={features}")

    def test_existing_secrets_are_named_and_not_rendered(self):
        docs = render(CHART / "ci/existing-secrets.yaml")
        self.assertEqual(by_kind(docs, "Secret"), {})
        self.assertEqual(by_kind(docs, "OnePasswordItem"), {})
        refs = {r["secretRef"]["name"] for r in app_container(docs)["envFrom"] if "secretRef" in r}
        self.assertEqual(refs, {"vault-victual-app", "vault-victual-mqtt", "vault-victual-influxdb"})
        self.assertEqual(secret_readers(docs, "vault-victual-publisher"),
                         {("Deployment", "victual", "app"), ("Job", "victual-publish-state", "publish-state")})

    def test_enabled_features_make_their_secret_required(self):
        for values in (filled_inline(True), onepassword(True)):
            refs = {r["secretRef"]["name"]: r["secretRef"].get("optional")
                    for r in app_container(render(values))["envFrom"] if "secretRef" in r}
            self.assertIs(refs["victual-mqtt"], False)
            self.assertIs(refs["victual-influxdb"], False)
        refs = {r["secretRef"]["name"]: r["secretRef"].get("optional")
                for r in app_container(render(filled_inline(False)))["envFrom"] if "secretRef" in r}
        self.assertIs(refs["victual-mqtt"], True)
        self.assertIs(refs["victual-influxdb"], True)

    def test_anonymous_mqtt_needs_no_secret(self):
        values = filled_inline(True)
        values["mqtt"]["username"] = ""
        docs = render(values)
        self.assertNotIn("victual-mqtt", by_kind(docs, "Secret"))
        refs = {r["secretRef"]["name"]: r["secretRef"].get("optional")
                for r in app_container(docs)["envFrom"] if "secretRef" in r}
        self.assertIs(refs["victual-mqtt"], True)

    def test_an_oauth_issuer_gives_the_application_its_keycloak_credentials(self):
        values = filled_inline(False)
        docs = render(values)
        self.assertNotIn("env", app_container(docs))
        self.assertNotIn("serviceAccountName", pod_spec(by_kind(docs, "Deployment")["victual"]))
        self.assertFalse([d for d in docs if d["kind"] == "ServiceAccount" and d["metadata"]["name"] == "victual"])
        values["settings"] = {"OAUTH_ISSUER": "https://id.example.com/realms/victual"}
        values["keycloakSetup"] = {"realmSecret": "my-realm"}
        docs = render(values)
        self.assertEqual(app_container(docs)["env"], [
            {"name": f"VICTUAL_OAUTH_{setting}",
             "valueFrom": {"secretKeyRef": {"name": "my-realm", "key": f"VICTUAL_{setting}", "optional": True}}}
            for setting in ("CLIENT_SECRET", "REGISTRATION_KEY")
        ] + [{"name": "VICTUAL_OAUTH_ASSERTION_FILE", "value": "/var/run/secrets/victual-oauth/token"}])

        # The token is for Keycloak alone, and only the application's container can read it
        account = [d for d in docs if d["kind"] == "ServiceAccount" and d["metadata"]["name"] == "victual"]
        self.assertEqual([a["automountServiceAccountToken"] for a in account], [False])
        pod = pod_spec(by_kind(docs, "Deployment")["victual"])
        self.assertEqual((pod["serviceAccountName"], pod["automountServiceAccountToken"]), ("victual", False))
        volume = next(v for v in pod["volumes"] if v["name"] == "oauth-token")
        self.assertEqual(volume["projected"]["sources"], [{"serviceAccountToken": {
            "path": "token", "audience": "https://id.example.com/realms/victual", "expirationSeconds": 600}}])
        mounts = {c["name"]: [m for m in c.get("volumeMounts", []) if m["name"] == "oauth-token"]
                  for c in pod["containers"] + pod.get("initContainers", [])}
        self.assertEqual([name for name, found in mounts.items() if found], ["app"])
        self.assertTrue(mounts["app"][0]["readOnly"])


@needs_helm
class SchemaRefusalTest(unittest.TestCase):
    """render.py's refusals, now values.schema.json's: each names the field."""

    def refused(self, values, field):
        self.assertIn(f"at '{field}'", refusal(values))

    def test_a_placeholder_is_refused_wherever_it_is(self):
        values = filled_inline(False)
        values["database"]["host"] = "CHANGE-ME-postgres"
        self.refused(values, "/database/host")

    def test_inline_without_a_database_password_is_refused(self):
        values = filled_inline(False)
        values["secrets"]["inline"]["appPassword"] = ""
        self.refused(values, "/secrets/inline/appPassword")

    def test_publisher_requires_an_explicit_database_host_and_a_valid_port(self):
        for field, bad in (("databaseHost", ""), ("databasePort", 0), ("databasePort", 65536)):
            with self.subTest(field=field, value=bad):
                values = filled_inline(True)
                values["mqtt"][field] = bad
                self.refused(values, f"/mqtt/{field}")

    def test_publisher_requires_its_password_even_with_an_anonymous_broker(self):
        values = filled_inline(True)
        values["mqtt"]["username"] = ""
        del values["secrets"]["inline"]["mqttPublisherPassword"]
        self.refused(values, "/secrets/inline/mqttPublisherPassword")

    def test_publisher_name_must_be_distinct_from_other_credential_secrets(self):
        for mode, alias in (("inline", "victual-db-app"), ("existing", "victual-mqtt"),
                            ("placeholder", "victual-db-migrate"), ("onepassword", "victual-label-credentials")):
            with self.subTest(mode=mode, alias=alias):
                values = filled_inline(True)
                values["secrets"].update(source=mode, names={"mqttPublisher": alias},
                                         onepassword={"vault": "household"})
                self.assertIn("secrets.names.mqttPublisher must name a separate Secret", refusal(values))

    def test_publisher_cannot_use_an_ingress_tls_secret(self):
        for service in ("victual", "mcp"):
            with self.subTest(service=service):
                values = filled_inline(True)
                ingress = {"enabled": True, "host": "kitchen.example.test", "tls": {"enabled": True}}
                if service == "mcp":
                    values["mcp"] = {"enabled": True, "ingress": ingress}
                    name = "victual-mcp-tls"
                else:
                    name = "kitchen-cert"
                    ingress["tls"]["secretName"] = name
                    values["ingress"] = ingress
                values["secrets"]["names"] = {"mqttPublisher": name}
                self.assertIn("secrets.names.mqttPublisher must name a separate Secret", refusal(values))

    def test_publisher_needs_a_onepassword_item_when_enabled(self):
        values = onepassword(True)
        values["secrets"]["onepassword"]["items"] = {"mqttPublisher": ""}
        self.refused(values, "/secrets/onepassword/items/mqttPublisher")

    def test_publisher_uses_its_own_onepassword_item(self):
        values = onepassword(True)
        values["secrets"]["onepassword"]["items"] = {"mqttPublisher": "victual-db-app"}
        self.assertIn("secrets.onepassword.items.mqttPublisher must name a separate item", refusal(values))

    def test_an_enabled_feature_without_its_password_is_refused(self):
        values = filled_inline(True)
        del values["secrets"]["inline"]["influxdbToken"]
        self.refused(values, "/secrets/inline/influxdbToken")

    def test_onepassword_without_the_bootstrap_item_is_refused(self):
        values = onepassword(False)
        values["secrets"]["onepassword"]["items"] = {"bootstrapAdmin": None}
        self.refused(values, "/secrets/onepassword/items")

    def test_mqtt_enabled_without_a_host_is_refused(self):
        values = filled_inline(False)
        values["mqtt"] = {"enabled": True, "host": ""}
        self.refused(values, "/mqtt/host")

    def test_no_base_url_without_an_ingress_is_refused(self):
        values = filled_inline(False)
        values["baseUrl"] = ""
        self.refused(values, "/baseUrl")

    def test_reserved_and_malformed_settings_are_refused(self):
        for name, field in (("DB_HOST", "/settings/DB_HOST"), ("VICTUAL_CURRENCY", "/settings/VICTUAL_CURRENCY"),
                            ("BASE_PATH", "/settings/BASE_PATH"), ("currency", "/settings"),
                            ("MQTT_DB_PASSWORD", "/settings/MQTT_DB_PASSWORD"),
                            ("OAUTH_CLIENT_SECRET", "/settings/OAUTH_CLIENT_SECRET"),
                            ("OAUTH_REGISTRATION_KEY", "/settings/OAUTH_REGISTRATION_KEY"),
                            ("OAUTH_ASSERTION_FILE", "/settings/OAUTH_ASSERTION_FILE")):
            with self.subTest(name):
                values = filled_inline(False)
                values["settings"] = {name: "x"}
                self.refused(values, field)

    def test_a_list_setting_is_refused(self):
        values = filled_inline(False)
        values["settings"] = {"CURRENCY": ["USD", "EUR"]}
        self.refused(values, "/settings/CURRENCY")

    def test_an_unknown_section_is_refused(self):
        """deploy/production's `cluster:` section has no meaning to a chart: Helm's flags own it."""
        values = filled_inline(False)
        values["cluster"] = {"namespace": "victual"}
        self.refused(values, "")

    def test_an_unknown_secrets_source_is_refused(self):
        values = copy.deepcopy(filled_inline(False))
        values["secrets"]["source"] = "vault"
        self.refused(values, "/secrets/source")


@needs_helm
class PodHardeningTest(unittest.TestCase):
    """Issues #851, #852, #861 and #862: what each pod can read, when it rolls, what it can reach."""

    INLINE_ALL = CHART / "ci/inline-all-features.yaml"

    def test_each_label_worker_mounts_only_its_own_key(self):
        """#851: the renderer must not hold worker-key, nor the worker renderer-key."""
        docs = render(self.INLINE_ALL)
        cronjobs = by_kind(docs, "CronJob")
        cronjobs = {name: doc for name, doc in cronjobs.items() if name.startswith("victual-label-")}
        self.assertTrue(cronjobs, "no label-worker CronJob rendered")
        seen = {}
        for name, doc in cronjobs.items():
            spec = pod_spec(doc)
            (volume,) = [v for v in spec["volumes"] if v["name"] == "credentials"]
            items = volume["secret"].get("items")
            self.assertIsNotNone(items, f"{name}: the whole Secret is projected")
            seen[name] = items
        projected = sorted(i["key"] for items in seen.values() for i in items)
        self.assertEqual(projected, ["renderer-key", "worker-key"])
        for name, items in seen.items():
            self.assertEqual(len(items), 1, name)
            self.assertEqual(items[0]["key"], items[0]["path"], name)

    def annotations(self, values, name="victual"):
        docs = render(values)
        return by_kind(docs, "Deployment")[name]["spec"]["template"]["metadata"].get("annotations") or {}

    def test_a_setting_change_rolls_the_pods(self):
        """#852: a ConfigMap change must change the pod template, so the Deployment rolls."""
        base = yaml.safe_load(self.INLINE_ALL.read_text())
        changed = copy.deepcopy(base)
        changed["settings"] = {"CURRENCY": "EUR"}
        for name in ("victual", "victual-mcp"):
            a = self.annotations(base, name)
            self.assertIn("checksum/config", a, name)
            self.assertEqual(a, self.annotations(copy.deepcopy(base), name), f"{name}: not deterministic")
        self.assertNotEqual(self.annotations(base)["checksum/config"], self.annotations(changed)["checksum/config"])
        # The MCP sidecar's ConfigMap does not read settings:.
        self.assertEqual(self.annotations(base, "victual-mcp"), self.annotations(changed, "victual-mcp"))

    def test_an_inline_secret_change_rolls_the_pods(self):
        base = filled_inline(True)
        changed = copy.deepcopy(base)
        changed["secrets"]["inline"]["appPassword"] = "rotated"
        a = self.annotations(base)
        self.assertIn("checksum/secrets", a)
        self.assertEqual(a, self.annotations(copy.deepcopy(base)))
        self.assertNotEqual(a["checksum/secrets"], self.annotations(changed)["checksum/secrets"])

    def test_rotating_the_inline_publisher_password_rolls_the_web_consumers(self):
        for enabled in (True, False):
            with self.subTest(enabled=enabled):
                values = filled_inline(enabled)
                old = self.annotations(values)
                values["secrets"]["inline"]["mqttPublisherPassword"] = "rotated"
                new = self.annotations(values)
                self.assertEqual(old["checksum/config"], new["checksum/config"])
                self.assertEqual(old["checksum/secrets"] != new["checksum/secrets"], enabled)

    def test_secrets_not_rendered_by_the_chart_have_no_checksum(self):
        for values in (onepassword(True), CHART / "ci/existing-secrets.yaml"):
            self.assertNotIn("checksum/secrets", self.annotations(values))

    def test_no_pod_mounts_a_service_account_token(self):
        """#861: nothing here calls the Kubernetes API."""
        for path in MATRIX + DEPLOYMENTS:
            for doc in render(path):
                if doc["kind"] not in {"Deployment", "Job", "CronJob"}:
                    continue
                with self.subTest(file=path.name, kind=doc["kind"], name=doc["metadata"]["name"]):
                    self.assertIs(pod_spec(doc).get("automountServiceAccountToken"), False)

    def test_a_bootstrap_setting_is_refused(self):
        """#862: the bootstrap password belongs in its Secret, not the ConfigMap."""
        values = filled_inline(False)
        values["settings"] = {"BOOTSTRAP_ADMIN_PASSWORD": "x"}
        self.assertIn("/settings/BOOTSTRAP_ADMIN_PASSWORD", refusal(values))


@needs_helm
class McpExposureTest(unittest.TestCase):
    """ADR-0052 decisions 5 and 6: the enabled tools and the opt-in private Ingress."""

    INLINE_ALL = CHART / "ci/inline-all-features.yaml"

    def mcp_config(self, values):
        """The rendered victual-mcp-config ConfigMap data for `values`."""
        return by_kind(render(values), "ConfigMap")["victual-mcp-config"]["data"]

    def test_enabled_tools_default_to_all_read(self):
        """Leaving mcp.enabledTools out keeps the sidecar on its read tools."""
        base = yaml.safe_load(self.INLINE_ALL.read_text())
        del base["mcp"]["enabledTools"]
        self.assertEqual(self.mcp_config(base)["MCP_ENABLED_TOOLS"], "all-read")

    def test_enabled_tools_reach_the_sidecar_and_roll_it(self):
        """The value becomes MCP_ENABLED_TOOLS, and changing it rolls the pods (#852)."""
        base = yaml.safe_load(self.INLINE_ALL.read_text())
        changed = copy.deepcopy(base)
        changed["mcp"]["enabledTools"] = "all-read,consume_product"
        self.assertEqual(self.mcp_config(changed)["MCP_ENABLED_TOOLS"], "all-read,consume_product")
        annotations = lambda v: by_kind(render(v), "Deployment")["victual-mcp"]["spec"]["template"]["metadata"]["annotations"]
        self.assertNotEqual(annotations(base)["checksum/config"], annotations(changed)["checksum/config"])

    def test_a_malformed_tool_list_is_refused(self):
        """The schema refuses a list that is not comma-separated tool names."""
        values = filled_inline(False)
        values["mcp"] = {"enabled": True, "enabledTools": "all-read;rm"}
        self.assertIn("/mcp/enabledTools", refusal(values))

    def test_the_ingress_is_off_by_default(self):
        """The base and kind publish no MCP Ingress."""
        for path in [CHART / "ci/k3s-values.yaml", KIND_VALUES]:
            with self.subTest(file=path.name):
                self.assertNotIn("victual-mcp", by_kind(render(path), "Ingress"))

    def test_talos_dev_serves_every_tool_on_its_lan_host(self):
        """The Talos test environment runs every MCP tool, published on a nip.io LAN name."""
        docs = render(TALOS_VALUES)
        self.assertEqual(by_kind(docs, "ConfigMap")["victual-mcp-config"]["data"]["MCP_ENABLED_TOOLS"],
                         "all-read,stock-write,catalog-write")
        (rule,) = by_kind(docs, "Ingress")["victual-mcp"]["spec"]["rules"]
        self.assertEqual(rule["host"], "mcp.victual.10.130.34.240.nip.io")

    def test_the_ingress_serves_only_mcp_on_its_own_host(self):
        """Decision 6: its own host and certificate, and only the exact /mcp path."""
        ingress = by_kind(render(self.INLINE_ALL), "Ingress")
        mcp, app = ingress["victual-mcp"], ingress["victual"]
        (rule,) = mcp["spec"]["rules"]
        self.assertEqual(rule["host"], "mcp.victual.example.com")
        self.assertNotEqual(rule["host"], app["spec"]["rules"][0]["host"])
        (path,) = rule["http"]["paths"]
        self.assertEqual((path["path"], path["pathType"]), ("/mcp", "Exact"))
        self.assertEqual(path["backend"]["service"], {"name": "victual-mcp", "port": {"name": "http"}})
        self.assertEqual(mcp["spec"]["tls"], [{"hosts": ["mcp.victual.example.com"], "secretName": "victual-mcp-tls"}])
        self.assertEqual(mcp["metadata"]["annotations"], {"cert-manager.io/cluster-issuer": "letsencrypt"})

    def oauth_values(self):
        """Values with an issuer, and the sidecar published on a host of its own."""
        values = filled_inline(False)
        values["settings"] = {
            "OAUTH_ISSUER": "https://id.example.com/realms/victual",
            "OAUTH_API_AUDIENCE": "https://victual.example.com/api",
        }
        values["mcp"] = {"enabled": True, "ingress": {"enabled": True, "className": "traefik", "host": "mcp.victual.example.com"}}
        return values

    def test_an_oauth_issuer_gives_the_sidecar_its_settings_and_identity(self):
        """The realm knows the sidecar by its service account, whose token is for the issuer alone."""
        docs = render(self.oauth_values())
        config = by_kind(docs, "ConfigMap")["victual-mcp-config"]["data"]
        self.assertEqual({k: v for k, v in config.items() if k.startswith("OAUTH_")}, {
            "OAUTH_ISSUER": "https://id.example.com/realms/victual",
            "OAUTH_API_AUDIENCE": "https://victual.example.com/api",
            "OAUTH_DISCOVERY_URL": "",
            "OAUTH_MCP_AUDIENCE": "https://mcp.victual.example.com/mcp",
            "OAUTH_ASSERTION_FILE": "/var/run/secrets/victual-oauth/token",
        })

        pod = by_kind(docs, "Deployment")["victual-mcp"]["spec"]["template"]["spec"]
        realm = json.loads((KEYCLOAK / "realm.json").read_text())
        (client,) = [c for c in realm["clients"] if c["clientId"] == "victual-mcp"]
        self.assertTrue(client["attributes"]["jwt.credential.sub"].endswith(f":{pod['serviceAccountName']}"))
        self.assertIn(pod["serviceAccountName"], by_kind(docs, "ServiceAccount"))
        self.assertIs(pod["automountServiceAccountToken"], False)
        (volume,) = [v for v in pod["volumes"] if "projected" in v]
        self.assertEqual(volume["projected"]["sources"], [{"serviceAccountToken": {
            "path": "token", "audience": "https://id.example.com/realms/victual", "expirationSeconds": 600}}])
        self.assertIn({"name": volume["name"], "mountPath": "/var/run/secrets/victual-oauth", "readOnly": True},
                      pod["containers"][0]["volumeMounts"])
        self.assertEqual([e for d in docs for e in validate(d)], [])

    def test_an_oauth_issuer_publishes_the_sidecars_metadata(self):
        (rule,) = by_kind(render(self.oauth_values()), "Ingress")["victual-mcp"]["spec"]["rules"]
        self.assertEqual([(p["path"], p["pathType"]) for p in rule["http"]["paths"]],
                         [("/mcp", "Exact"), ("/.well-known/oauth-protected-resource", "Prefix")])

    def test_a_sidecar_without_an_issuer_or_an_address_takes_static_keys_only(self):
        """No issuer, or nothing a token could be issued for, leaves the sidecar as it was."""
        no_address = self.oauth_values()
        no_address["mcp"]["ingress"] = {"enabled": False}
        no_issuer = self.oauth_values()
        no_issuer["settings"] = {}
        for name, values in {"no address": no_address, "no issuer": no_issuer}.items():
            with self.subTest(name):
                docs = render(values)
                self.assertNotIn("victual-mcp", by_kind(docs, "ServiceAccount"))
                self.assertNotIn("OAUTH_ISSUER", by_kind(docs, "ConfigMap")["victual-mcp-config"]["data"])
                self.assertNotIn("serviceAccountName", by_kind(docs, "Deployment")["victual-mcp"]["spec"]["template"]["spec"])

        no_address["keycloakSetup"] = {"mcpAudience": "https://assistant.example.com/mcp"}
        self.assertEqual(by_kind(render(no_address), "ConfigMap")["victual-mcp-config"]["data"]["OAUTH_MCP_AUDIENCE"],
                         "https://assistant.example.com/mcp")

    def test_an_ingress_without_a_host_is_refused(self):
        """An enabled MCP Ingress needs a hostname, as Victual's does."""
        values = filled_inline(False)
        values["mcp"] = {"enabled": True, "ingress": {"enabled": True, "className": "traefik", "host": ""}}
        self.assertIn("/mcp/ingress/host", refusal(values))


@needs_helm
class WorkloadDisablerTest(unittest.TestCase):
    NAME = "victual-workload-disabler"

    def setUp(self):
        self.values = yaml.safe_load((CHART / "ci/workload-disabler.yaml").read_text())

    def test_oauth_alone_does_not_install_the_disabler(self):
        del self.values["workloadDisabler"]
        docs = render(self.values)
        for kind in ("ServiceAccount", "CronJob"):
            self.assertNotIn(self.NAME, by_kind(docs, kind))

    def test_only_the_disabler_gets_the_target_list_and_its_keycloak_identity(self):
        docs = render(self.values)
        self.assertFalse(by_kind(docs, "ServiceAccount")[self.NAME]["automountServiceAccountToken"])
        job = by_kind(docs, "CronJob")[self.NAME]
        self.assertEqual(job["spec"]["schedule"], "* * * * *")
        self.assertEqual(job["spec"]["concurrencyPolicy"], "Forbid")
        self.assertEqual(job["spec"]["jobTemplate"]["spec"]["backoffLimit"], 0)
        self.assertEqual(job["spec"]["jobTemplate"]["spec"]["activeDeadlineSeconds"], 70)
        pods = [pod_spec(doc) for doc in docs if doc["kind"] in {"Deployment", "Job", "CronJob"}]
        pod = pod_spec(job)
        self.assertEqual([spec for spec in pods if spec.get("serviceAccountName") == self.NAME], [pod])
        self.assertFalse(pod["automountServiceAccountToken"])
        (container,) = pod["containers"]
        self.assertEqual(container["image"], app_container(docs)["image"])
        self.assertEqual(container["command"], ["/opt/victual/php", "bin/victual-disable-workloads.php"])
        self.assertEqual(container["envFrom"], [{"configMapRef": {"name": "victual-config"}}])
        config = by_kind(docs, "ConfigMap")["victual-config"]["data"]
        for key in ("OAUTH_ISSUER", "OAUTH_DISCOVERY_URL"):
            self.assertEqual(config["VICTUAL_" + key], self.values["settings"][key])
        self.assertNotIn("VICTUAL_WORKLOAD_TARGETS", config)
        env = {entry["name"]: entry for entry in container["env"]}
        self.assertEqual(json.loads(env.pop("VICTUAL_WORKLOAD_TARGETS")["value"]), self.values["workloadDisabler"]["targets"])
        self.assertEqual(env.pop("VICTUAL_OAUTH_ASSERTION_FILE")["value"], "/var/run/secrets/victual-oauth/token")
        self.assertEqual(set(env), DB_CREDENTIAL)
        for key in DB_CREDENTIAL:
            self.assertEqual(env[key]["valueFrom"], {"secretKeyRef": {"name": "vault-victual-app", "key": key}})
        volumes = {v["name"]: v for v in pod["volumes"]}
        self.assertEqual(set(volumes), {"tmp", "oauth-token"})
        self.assertIn("emptyDir", volumes["tmp"])
        self.assertEqual(volumes["oauth-token"]["projected"]["sources"], [{"serviceAccountToken": {
            "audience": config["VICTUAL_OAUTH_ISSUER"], "path": "token", "expirationSeconds": 600}}])
        self.assertIn({"name": "oauth-token", "mountPath": "/var/run/secrets/victual-oauth", "readOnly": True},
                      container["volumeMounts"])

    def test_an_issuer_and_explicit_targets_are_required(self):
        for issuer in (None, "", False):
            values = copy.deepcopy(self.values)
            values["settings"]["OAUTH_ISSUER"] = issuer
            self.assertIn("OAUTH_ISSUER", refusal(values))
        self.values["workloadDisabler"]["targets"] = []
        self.assertIn("targets", refusal(self.values))

    def test_ambiguous_and_malformed_targets_are_refused(self):
        for key in ("client_id", "subject", "id"):
            values = copy.deepcopy(self.values)
            first, second = values["workloadDisabler"]["targets"]
            second[key] = first[key]
            self.assertIn("duplicate " + key, refusal(values))
            del second[key]
            self.assertIn(key, refusal(values))
        for key, value in [("id", "abc"), ("subject", "x/y"), ("client_id", "victual"),
                           ("client_id", self.NAME), ("url", "https://example.com")]:
            values = copy.deepcopy(self.values)
            values["workloadDisabler"]["targets"][0][key] = value
            self.assertIn(key, refusal(values))
        self.values["settings"]["WORKLOAD_TARGETS"] = "[]"
        self.assertIn("WORKLOAD_TARGETS", refusal(self.values))


KEYCLOAK = ROOT / "deploy/keycloak"
# The realm's secrets and the reconciler's admin credential: the variables the Job's two
# Secrets supply, so the chart never names their values (deploy/keycloak/example.env).
KEYCLOAK_SECRET_KEYS = {
    "VICTUAL_CLIENT_SECRET", "SCIM_CLIENT_SECRET", "ENTRA_CLIENT_SECRET",
    "KEYCLOAK_ADMIN_CLIENT_ID", "KEYCLOAK_ADMIN_CLIENT_SECRET",
    "KEYCLOAK_ADMIN_USERNAME", "KEYCLOAK_ADMIN_PASSWORD",
}


def keycloak_values(**extra):
    """filled_inline() with the realm setup on, and every value it requires."""
    values = filled_inline(False)
    values["keycloakSetup"] = {
        "enabled": True,
        "url": "https://auth.victual.example.com",
        "redirectUri": "https://victual.example.com/oauth/callback",
        "mcpAudience": "https://mcp.victual.example.com/mcp",
        "kubernetesIssuer": "https://kubernetes.default.svc.cluster.local",
        **extra,
    }
    return values


@needs_helm
class KeycloakSetupTest(unittest.TestCase):
    """Plan 43's chart integration: the realm reconciler as an opt-in hook Job."""

    JOB = "victual-keycloak-setup"

    def job(self, values):
        """The setup Job rendered from `values`."""
        return hooks(render(values))[self.JOB]

    def test_off_by_default_and_absent_from_every_rendering_without_it(self):
        """The base, the no-features matrix entry, kind and Talos render no setup Job."""
        for path in [CHART / "ci/k3s-values.yaml", CHART / "ci/inline-no-features.yaml", *DEPLOYMENTS]:
            with self.subTest(path.name):
                self.assertNotIn(self.JOB, by_kind(render(path), "Job"))

    def test_it_runs_after_install_and_upgrade_from_its_own_image(self):
        """A post-install and post-upgrade hook, one run, the image's own entrypoint."""
        job = self.job(keycloak_values())
        annotations = job["metadata"]["annotations"]
        self.assertEqual(annotations["helm.sh/hook"], "post-install,post-upgrade")
        # The report is the Job's log: a failed hook must not be deleted, and one run only.
        self.assertNotIn("hook-failed", annotations.get("helm.sh/hook-delete-policy", ""))
        self.assertEqual(job["spec"]["backoffLimit"], 0)
        (container,) = pod_spec(job)["containers"]
        self.assertEqual(container["image"].rsplit(":", 1)[0], "ghcr.io/datagen24/victual-keycloak-setup")
        self.assertNotIn("command", container)
        self.assertNotIn("args", container)

    def test_check_only_passes_check(self):
        """checkOnly runs the reconciler with --check."""
        (container,) = pod_spec(self.job(keycloak_values(checkOnly=True)))["containers"]
        self.assertEqual(container["args"], ["--check"])

    def test_it_reads_only_its_two_secrets_and_no_victual_secret(self):
        """ADR-0058 decision 8: the admin credential, and nothing of Victual's."""
        docs = render(keycloak_values())
        (container,) = pod_spec(hooks(docs)[self.JOB])["containers"]
        self.assertEqual([r["secretRef"]["name"] for r in container["envFrom"]],
                         ["victual-keycloak-admin", "victual-keycloak-realm"])
        self.assertFalse([e for e in container["env"] if "valueFrom" in e])
        self.assertEqual(secret_readers(docs, "victual-keycloak-admin"), {("Job", self.JOB, "keycloak-setup")})
        self.assertNotIn(self.JOB, {name for _, name, _ in secret_readers(docs, "victual-db-migrate")})
        # The chart never renders either Secret, whatever secrets.source is.
        self.assertFalse({"victual-keycloak-admin", "victual-keycloak-realm"} & set(by_kind(docs, "Secret")))

    def test_every_variable_the_realm_reads_is_supplied(self):
        """The Job's env and its two Secrets together cover every ${NAME} in the configuration."""
        wanted = set()
        for f in [KEYCLOAK / "realm.json", *sorted((KEYCLOAK / "identity-providers").glob("*.json"))]:
            text = json.dumps({k: v for k, v in json.loads(f.read_text()).items() if k != "$comment"})
            wanted |= set(re.findall(r"\$\{([A-Z][A-Z0-9_]*)\}", text))
        values = keycloak_values(entra={"tenantId": "00000000-0000-0000-0000-000000000000", "clientId": "entra-app"})
        (container,) = pod_spec(self.job(values))["containers"]
        env = {e["name"]: e["value"] for e in container["env"]}
        self.assertEqual(wanted - set(env) - KEYCLOAK_SECRET_KEYS, set())
        self.assertFalse(set(env) & KEYCLOAK_SECRET_KEYS, "a secret would be a plain value in the manifest")
        self.assertEqual(env["VICTUAL_NAMESPACE"], "default")
        self.assertEqual(env["VICTUAL_API_AUDIENCE"], "https://victual.example.com/api")
        self.assertEqual(env["VICTUAL_POST_LOGOUT_REDIRECT_URI"], "https://victual.example.com/")

    def test_the_mcp_audience_comes_from_the_sidecar_ingress_when_unset(self):
        """An empty mcpAudience is the sidecar Ingress's https://<host>/mcp."""
        values = keycloak_values(mcpAudience="")
        values["mcp"] = {"enabled": True, "ingress": {"enabled": True, "className": "traefik", "host": "mcp.victual.example.com"}}
        (container,) = pod_spec(self.job(values))["containers"]
        self.assertIn({"name": "VICTUAL_MCP_AUDIENCE", "value": "https://mcp.victual.example.com/mcp"}, container["env"])

    def test_no_mcp_audience_and_no_sidecar_ingress_is_refused(self):
        """With nothing to derive it from, the template refuses an empty mcpAudience."""
        self.assertIn("keycloakSetup.mcpAudience", refusal(keycloak_values(mcpAudience="")))

    def test_required_fields_are_refused_empty_when_enabled(self):
        """The schema names each required field that is empty."""
        for field in ("url", "redirectUri", "kubernetesIssuer"):
            with self.subTest(field):
                self.assertIn(f"/keycloakSetup/{field}", refusal(keycloak_values(**{field: ""})))

    def test_a_placeholder_and_an_entra_tenant_without_a_client_are_refused(self):
        """CHANGE-ME is refused here too, and an Entra ID tenant needs its client id."""
        self.assertIn("/keycloakSetup/url", refusal(keycloak_values(url="https://CHANGE-ME")))
        values = keycloak_values(entra={"tenantId": "00000000-0000-0000-0000-000000000000", "clientId": ""})
        self.assertIn("/keycloakSetup/entra/clientId", refusal(values))


if __name__ == "__main__":
    unittest.main()
