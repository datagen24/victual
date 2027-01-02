"""Run with python3 -m unittest discover -s .devtools/ci."""
import json
from pathlib import Path
import re
import tempfile
import unittest

from select_checks import KNOWN, RUNNER, SOURCE_READERS, all_phases, build_map, changed_suites, phases_for, read_map, select, select_jobs, suites

ROOT = Path(__file__).resolve().parents[2]
PHASES = ["stock", "rbac", "helperunits", "labels", "mcpauth"]
MAP = {
    "phases": PHASES,
    "shared": {"services/DatabaseService.php"},
    "files": {"services/StockService.php": ["stock"], "services/LabelService.php": ["labels"],
              "tests/Pgsql/StockTest.php": ["stock"]},
}
SUITES = {"stock": {"tests/Pgsql/StockTest.php", "tests/Pgsql/NewTest.php"}, "labels": {"tests/Pgsql/LabelTest.php"}}
XML = """<phpunit colors="{colors}"><testsuites>
<testsuite name="stock"><file>a.php</file>{more}</testsuite><testsuite name="rbac"><file>b.php</file></testsuite>
</testsuites></phpunit>"""


def chosen(*paths, phases=PHASES, phase_map=MAP, suite_change=None):
    return list(select(list(paths), phases, phase_map, SUITES, suite_change))


class SelectPhasesTests(unittest.TestCase):
    def test_a_file_runs_the_phases_that_loaded_it_and_those_that_read_source(self):
        self.assertEqual(chosen("services/StockService.php"), ["stock", "rbac"])
        self.assertEqual(chosen("services/StockService.php", "services/LabelService.php"), ["stock", "rbac", "labels"])

    def test_whatever_cannot_be_placed_runs_everything(self):
        for path in ("migrations/0400.pgsql.sql", "services/NewService.php", "services/DatabaseService.php",
                     "victual.openapi.json", RUNNER, "deploy/postgres/roles.sql", ".github/workflows/phases.yml"):
            with self.subTest(path=path):
                self.assertEqual(chosen("README.md", path), PHASES)

    def test_no_map_and_no_pull_request_run_everything(self):
        self.assertEqual(chosen("services/StockService.php", phase_map=None), PHASES)
        self.assertEqual(list(select(None, PHASES, MAP, SUITES, None)), PHASES)

    def test_a_new_test_runs_its_own_suite(self):
        self.assertEqual(chosen("tests/Pgsql/NewTest.php", "phpunit.xml", suite_change={"stock"}), ["stock", "rbac", "helperunits"])
        self.assertEqual(chosen("tests/Pgsql/Unregistered.php"), PHASES)
        self.assertEqual(chosen("phpunit.xml", suite_change=None), PHASES)

    def test_a_phase_master_has_not_run_is_always_selected(self):
        self.assertEqual(chosen("services/LabelService.php", phases=[*PHASES, "fresh"]), ["rbac", "labels", "fresh"])

    def test_permission_diagram_and_source_select_the_catalog_test(self):
        for path in ("docs/diagrams/permission-tree.html", ".devtools/diagrams/permissions.tsv"):
            self.assertEqual(chosen(path), ["rbac"])

    def test_shared_role_tools_fixture_runs_both_consumers(self):
        path = "mcp/tests/fixtures/role-tools.json"
        self.assertEqual(chosen(path), ["mcpauth"])
        self.assertTrue(select_jobs([path], MAP)["mcp"])

    def test_changes_no_phase_depends_on(self):
        self.assertEqual(chosen("README.md", "docs/plans/1.md"), [])
        self.assertEqual(chosen("nix/checks.nix"), [])

    def test_the_suites_that_changed(self):
        before = XML.format(colors="true", more="")
        self.assertEqual(changed_suites(before, XML.format(colors="true", more="<file>c.php</file>")), {"stock"})
        self.assertIsNone(changed_suites(before, XML.format(colors="false", more="")))


class SelectJobsTests(unittest.TestCase):
    def test_jobs(self):
        for paths, expected in [
            (None, {"schema", "images", "mcp", "frontend"}),
            (["README.md"], set()),
            (["services/StockService.php"], {"frontend"}),
            (["services/DatabaseService.php"], {"schema", "frontend"}),
            (["tests/Pgsql/StockTest.php"], set()),
            (["mcp/src/index.ts"], {"mcp"}),
            (["tests/Pgsql/snapshots/contract-admin.json"], {"mcp"}),
            (["tests/Pgsql/snapshots/contract-restricted.json"], {"mcp"}),
            (["services/OAuth/OAuthScopes.php"], {"mcp", "frontend"}),
            (["deploy/keycloak/adapter-recipe.json"], {"mcp", "frontend"}),
            (["deploy/keycloak/realm.json"], {"mcp", "frontend"}),
            (["composer.lock"], {"schema", "images", "frontend"}),
        ]:
            with self.subTest(paths=paths):
                self.assertEqual({job for job, run in select_jobs(paths, MAP).items() if run}, expected)


class MapTests(unittest.TestCase):
    def test_a_map_survives_the_trip(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            for phase in ("stock", "labels"):
                (root / f"{phase}.loaded.json").write_text(json.dumps({"phase": ["a.php", f"{phase}.php"], "shared": ["s.php"]}))
            (root / "map.json").write_text(json.dumps(build_map(root)))
            phase_map = read_map(root / "map.json")
            self.assertEqual(phase_map["files"]["a.php"], ["labels", "stock"])
            self.assertEqual(phase_map["shared"], {"s.php"})
            (root / "map.json").write_text('{"files": {}}')
            self.assertIsNone(read_map(root / "map.json"))
            self.assertIsNone(read_map(root / "missing.json"))


class RepositoryTests(unittest.TestCase):
    """The rules hold for the tree they are written about."""

    def test_the_rules_name_phases_that_exist(self):
        phases = set(all_phases((ROOT / RUNNER).read_text()))
        self.assertIn("rbac", phases)
        self.assertLessEqual(set(suites((ROOT / "phpunit.xml").read_text())[0]), phases)
        for pattern, needed in KNOWN:
            self.assertLessEqual(needed or set(), phases, pattern)
        self.assertLessEqual(set(SOURCE_READERS), phases)

    def test_a_file_a_test_names_is_not_ruled_out_for_its_phase(self):
        """A test that reads a script or a manifest has to run when that file changes."""
        suite_files = suites((ROOT / "phpunit.xml").read_text())[0]
        empty = {"phases": [], "shared": set(), "files": {}}
        for phase, files in suite_files.items():
            for file in files:
                for path in re.findall(r"'/?((?:public|nix|deploy|mcp|docs|\.github|\.devtools)/[\w./-]+\.\w+)'", (ROOT / file).read_text()):
                    with self.subTest(test=file, reads=path):
                        needed = phases_for(path, empty, suite_files, None)
                        self.assertTrue(needed is None or phase in needed)

    def test_every_frontend_probe_is_in_a_group_that_runs(self):
        """A step whose group is misspelled is skipped in every job, and nothing fails."""
        workflow = (ROOT / ".github/workflows/tests.yml").read_text()
        job = re.search(r"^  frontend-security:\n(?:(?:    .*|  #.*|)\n)+", workflow, re.M).group(0)
        groups = set(re.search(r"^        group: \[(.*)\]$", job, re.M).group(1).split(", "))
        self.assertEqual(set(re.findall(r"matrix\.group == '([^']*)'", job)), groups)
        probes = [step for step in re.split(r"^      - ", job, flags=re.M) if re.search(r"^\s+(?:run: )?node \S+\.js", step, re.M)]
        self.assertGreater(len(probes), 20)
        for step in probes:
            with self.subTest(step=step.splitlines()[0]):
                self.assertRegex(step, r"\n        if: matrix\.group == '")


if __name__ == "__main__":
    unittest.main()
