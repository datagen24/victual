"""The scripts behind /share/licenses and victual-sources, and the lists that name the images.

Nix runs the scripts on the real packages (nix/licences.nix). These cases are the refusals, which a
build that works never reaches.
"""

import json
import re
import subprocess
import sys
import tempfile
import unittest
import zipfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
SCRIPTS = ROOT / "nix/licences"
sys.path.insert(0, str(SCRIPTS))

from collect_crates import permissive  # noqa: E402


class ScriptTest(unittest.TestCase):
    def setUp(self):
        directory = tempfile.TemporaryDirectory()
        self.addCleanup(directory.cleanup)
        self.dir = Path(directory.name)

    def run_script(self, name, *args):
        return subprocess.run([sys.executable, "-I", SCRIPTS / name, *map(str, args)], capture_output=True, text=True)

    def write(self, path, text=""):
        file = self.dir / path
        file.parent.mkdir(parents=True, exist_ok=True)
        file.write_text(text)
        return file


class AssembleTest(ScriptTest):
    def assemble(self, *store_names, static=()):
        texts = self.write("texts/COPYING", "terms").parent
        table = self.write("table.json", json.dumps([
            {"name": "glibc-2", "match": "glibc-2(-.*)?", "licence": "LGPL", "texts": str(texts)},
            {"name": "musl", "match": None, "licence": "MIT", "texts": str(texts)},
        ]))
        paths = self.write("paths", "".join(f"/nix/store/{'a' * 32}-{n}\n" for n in store_names))
        return self.run_script("assemble.py", paths, table, "app", "registry/sources:1", self.dir / "out", *static)

    def test_an_image_gets_the_texts_of_what_it_contains(self):
        self.assertEqual(self.assemble("glibc-2-lib").returncode, 0)
        self.assertEqual({p.name for p in (self.dir / "out").iterdir()}, {"README.txt", "glibc-2"})
        self.assertIn("registry/sources:1", (self.dir / "out/README.txt").read_text())

    def test_what_is_linked_in_is_named_by_the_image(self):
        self.assertEqual(self.assemble("glibc-2", static=["musl"]).returncode, 0)
        self.assertTrue((self.dir / "out/musl/COPYING").exists())

    def test_a_package_without_an_entry_is_refused(self):
        for result in (self.assemble("glibc-2", "newlib-1"), self.assemble("glibc-2", static=["newlib-1"])):
            self.assertNotEqual(result.returncode, 0)
            self.assertIn("newlib-1", result.stderr)


class JarsTest(ScriptTest):
    def collect(self, licences, *published, reviewed="lib/a-api-1.jar"):
        (self.dir / "kc/lib").mkdir(parents=True)
        with zipfile.ZipFile(self.dir / "kc/lib/a-api-1.jar", "w") as jar:
            jar.writestr("META-INF/NOTICE", "Made by A")
        inventory = self.write("jars.tsv", f"path\tlicences\n{reviewed}\t{licences}\n")
        for name in ("MIT", "EPL-2.0"):
            self.write(f"spdx/{name}.txt", name)
        return self.run_script("collect_jars.py", self.dir / "kc", inventory, self.dir / "spdx", self.dir / "out", *published)

    def test_notices_are_collected(self):
        self.assertEqual(self.collect("MIT").returncode, 0)
        self.assertIn("Made by A", (self.dir / "out/NOTICE-from-jars.txt").read_text())
        self.assertTrue((self.dir / "out/texts/MIT.txt").exists())

    def test_a_jar_nobody_reviewed_is_refused(self):
        self.assertIn("lib/a-api-1.jar", self.collect("MIT", reviewed="lib/a-api-0.jar").stderr)

    def test_a_copyleft_jar_needs_its_source(self):
        self.assertIn("lib/a-api-1.jar", self.collect("EPL-2.0").stderr)

    def test_a_copyleft_jar_with_its_source(self):
        self.assertEqual(self.collect("EPL-2.0", "a-api").returncode, 0)


class CratesTest(unittest.TestCase):
    def test_which_licences_need_no_source(self):
        for expression in ("MIT", "MIT/Apache-2.0", "GPL-3.0 OR MIT", "(MIT OR Apache-2.0) AND Unicode-3.0",
                           "Apache-2.0 WITH LLVM-exception"):
            self.assertTrue(permissive(expression), expression)
        for expression in ("", "MPL-2.0", "MIT AND MPL-2.0", "(MIT OR ISC) AND GPL-3.0"):
            self.assertFalse(permissive(expression), expression)


class ImageListTest(unittest.TestCase):
    """The images are named in the flake, the build workflow and the release workflow."""

    def test_every_image_is_built_and_released(self):
        flake = set(re.findall(r"^\s+image-([a-z-]+)$", (ROOT / "flake.nix").read_text(), re.M))
        build = (ROOT / ".github/workflows/nix.yml").read_text()
        release = (ROOT / ".github/workflows/release.yml").read_text()
        streams = set(re.findall(r"image-([a-z-]+)", re.search(r"for img in (.*keycloak-setup);", build)[1]))
        self.assertEqual(flake, streams | {"keycloak", "sources"})
        joined = re.search(r'for image in \{([a-z,-]+)\}":\$VERSION" "keycloak:\$KEYCLOAK_TAG" "sources:\$VERSION"', release)
        self.assertEqual(set(joined[1].split(",")), streams)


if __name__ == "__main__":
    unittest.main()
