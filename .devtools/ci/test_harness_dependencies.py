"""Check the probe launchers without installing packages or starting containers."""
import json
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest

import yaml

ROOT = Path(__file__).resolve().parents[2]
PARITY = ROOT / ".devtools/parity"


class HarnessDependencies(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.root = Path(temp.name)
        self.bin = self.root / "bin"
        self.bin.mkdir()
        shutil.copy(PARITY / "bin/parity", self.bin)
        (self.root / "stack").symlink_to(PARITY / "stack")
        self.harness = self.root / "harness"
        self.harness.mkdir()
        for manifest in ("package.json", "package-lock.json"):
            shutil.copy(PARITY / "harness" / manifest, self.harness)
        for package in ("playwright", "@modelcontextprotocol/client"):
            (self.harness / "node_modules" / package).mkdir(parents=True)
        self.stub("node", 'if [ "$1" = -p ]; then echo "$MAJOR"; else echo started; fi')
        self.stub("npm", 'echo "$@"; test -f package-lock.json && exit "$INSTALL_STATUS"')

    def stub(self, tool, script):
        path = self.bin / tool
        path.write_text("#!/bin/sh\n" + script + "\n")
        path.chmod(0o755)

    def launch(self, *args, major="20", install_status="0"):
        return subprocess.run(
            [self.bin / "parity", *args], capture_output=True, text=True,
            env={"PATH": f"{self.bin}:/usr/bin:/bin", "VICTUAL_VERSION": "test",
                 "FT_NIXPKGS_REV": "test", "MAJOR": major, "INSTALL_STATUS": install_status},
        )

    def test_existing_modules_do_not_bypass_the_lock(self):
        for args in (("api",), ("ui",), ("mcp",), ("side-effects",),
                     ("year", "--plan-only"), ("selftest",)):
            with self.subTest(args=args):
                run = self.launch(*args)
                self.assertEqual(run.returncode, 0, run.stderr)
                self.assertRegex(run.stdout, r"(?m)^ci .*--ignore-scripts\b")
                self.assertIn("started", run.stdout)

    def test_failed_install_stops_the_harness(self):
        run = self.launch("selftest", install_status="1")
        self.assertNotEqual(run.returncode, 0)
        self.assertNotIn("started", run.stdout)

    def test_rejects_unsupported_node_before_install(self):
        run = self.launch("selftest", major="19")
        self.assertNotEqual(run.returncode, 0)
        self.assertIn("Node 20", run.stderr)
        self.assertNotIn("ci ", run.stdout)
        self.assertNotIn("started", run.stdout)


class BrowserDependencies(unittest.TestCase):
    def test_manifest_versions_match_committed_locks(self):
        for directory in (PARITY / "harness", ROOT / ".devtools/frontend"):
            with self.subTest(directory=directory):
                manifest = json.loads((directory / "package.json").read_text())
                packages = json.loads((directory / "package-lock.json").read_text())["packages"]
                self.assertEqual(manifest["dependencies"], packages[""]["dependencies"])
                for name, version in manifest["dependencies"].items():
                    self.assertEqual(version, packages["node_modules/" + name]["version"])

    def test_ci_uses_locked_playwright_and_installs_chromium_explicitly(self):
        for workflow in ("tests.yml", "keycloak-live.yml"):
            with self.subTest(workflow=workflow):
                jobs = yaml.safe_load((ROOT / ".github/workflows" / workflow).read_text())["jobs"]
                steps = [step["run"] for job in jobs.values() for step in job.get("steps", [])
                         if step.get("working-directory") == ".devtools/frontend"
                         and "playwright install" in step.get("run", "")]
                self.assertEqual(len(steps), 1)
                self.assertIn("npm ci --ignore-scripts\n"
                              "./node_modules/.bin/playwright install --with-deps chromium", steps[0])
