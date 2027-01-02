"""Decide which checks a change needs. Whatever this cannot place runs everything.

The phases of the test suite are chosen from what each one loaded the last time master ran them all:
the `suite` job publishes that as the phase-map artifact, from .devtools/coverage/collect.php. A file
with no entry in the map, such as a migration, runs every phase, and so does a missing map. Every
push to master runs every phase, so a phase wrongly left out of a pull request fails there.
"""
from fnmatch import fnmatchcase
import json
import os
from pathlib import Path
import re
import subprocess
import sys
import xml.etree.ElementTree as ElementTree

from changes import changed_paths, requires_tests

RUNNER = ".devtools/pgsql/run-tests.sh"
SUITES = "phpunit.xml"

# Tests that read source files as text, so they depend on files they never load.
SOURCE_READERS = {
    # BundleCheckTest, CredentialCeilingTest, SelfServicePermissionsTest
    "rbac": ("*.php", "*.js", "mcp/src/*", "bin/*"),
    # SubprocessReadGuardTest
    "helperunits": ("tests/*.php",),
}

# Files no phase loads as PHP. The first pattern that matches decides; an empty set is no phase.
# "*" matches "/" as well.
KNOWN = [
    ("changelog/*.md", {"helperunits", "householdpages"}),
    ("migrations/RESERVATIONS.md", {"managedschema"}),
    ("tests/*.md", {"consumption"}),
    ("*.md", set()),
    ("tests/Pgsql/fixtures/bundle-checks.tsv", {"rbac"}),
    (".devtools/diagrams/permissions.tsv", {"rbac"}),
    ("docs/diagrams/permission-tree.html", {"rbac"}),
    ("tests/Pgsql/snapshots/*", {"contract"}),
    (".devtools/pgtap/*", {"pgtap", "usercontext"}),
    ("public/viewjs/labelprintjobs.js", {"labelservices"}),
    ("public/viewjs/labeltemplateeditor.js", {"labelservices"}),
    ("public/*.js", set()),
    ("public/*.css", set()),
    ("mcp/tests/fixtures/role-tools.json", {"mcpauth"}),
    ("mcp/*", set()),
    ("nix/*", set()),
    ("flake.*", set()),
    ("docs/*", set()),
    ("mkdocs.yml", set()),
    ("deploy/postgres/*", None),
    ("deploy/keycloak/adapter-recipe.json", {"oauth"}),
    ("deploy/*", set()),
    ("Dockerfile", set()),
    (".devtools/frontend/*", set()),
    (".devtools/keycloak-config/*", set()),
    (".devtools/ci/select_checks.py", None),
    (".devtools/ci/changes.py", None),
    (".devtools/ci/check_openapi_document.py", {"openapidocument"}),
    (".devtools/ci/oas/*", {"openapidocument"}),
    (".devtools/ci/*", set()),
    (".devtools/spikes/*", set()),
    (".devtools/adr0*", set()),
    (".devtools/pgsql/restore-drill/*", set()),
    (".devtools/pgsql/schema-rehearsal/*", set()),
    (".devtools/pgsql/upgrade-rehearsal/*", set()),
    (".devtools/vale/*", set()),
    (".devtools/docs/*", set()),
    (".devtools/diagrams/*", set()),
    (".github/workflows/tests.yml", None),
    (".github/workflows/phases.yml", None),
    (".github/*", set()),
]

# When the other jobs run. The schema rehearsals also run for any file the migrator loads.
JOBS = {
    "schema": ("migrations/*", "db/*", "deploy/postgres/*", "services/Database*", "bin/*", "composer.*",
               ".devtools/pgsql/*", ".github/workflows/tests.yml"),
    "images": ("Dockerfile", ".dockerignore", "composer.*", ".github/workflows/tests.yml"),
    # The sidecar tests replay the REST snapshots and check the OAuth and Keycloak tables.
    "mcp": ("mcp/*", "tests/Pgsql/snapshots/contract-*.json", "services/OAuth/OAuthScopes.php",
            "deploy/keycloak/adapter-recipe.json", "deploy/keycloak/realm.json", ".github/workflows/tests.yml"),
}

# The browser probes run against the whole application, so they are left out only for these.
NOT_FRONTEND = ("*.md", "tests/*", "phpunit.xml", "mcp/*", "nix/*", "flake.*", "docs/*", "mkdocs.yml", "Dockerfile",
                ".devtools/ci/*", ".devtools/coverage/*", ".devtools/keycloak-config/*", ".devtools/labels/*",
                ".devtools/pgtap/*", ".devtools/spikes/*", ".devtools/adr0*", ".devtools/pgsql/*-rehearsal/*", ".devtools/vale/*", ".devtools/docs/*",
                ".devtools/diagrams/*", ".github/workflows/phases.yml", ".github/workflows/nightly.yml")


def matches(path, patterns):
    return any(fnmatchcase(path, pattern) for pattern in patterns)


def all_phases(runner):
    """The names in run-tests.sh's PHASES, which lists the slowest first."""
    return re.search(r"^PHASES=\((.*?)^\)", runner, re.S | re.M).group(1).split()


def suites(xml):
    """The files of each PHPUnit suite, and the rest of the document."""
    root = ElementTree.fromstring(xml)
    files = {}
    for suite in root.iter("testsuite"):
        files[suite.get("name")] = {entry.text.strip() for entry in suite}
    parent = root.find("testsuites")
    if parent is not None:
        parent.clear()
    return files, ElementTree.tostring(root)


def changed_suites(before, after):
    """The suites whose list of files changed; None if anything else in the file did."""
    old, old_rest = suites(before)
    new, new_rest = suites(after)
    if old_rest != new_rest:
        return None
    return {name for name in old.keys() | new.keys() if old.get(name) != new.get(name)}


def phases_for(path, phase_map, suite_files, suite_change):
    """The phases one changed file needs, or None for all of them."""
    if path == SUITES:
        return suite_change
    for pattern, phases in KNOWN:
        if fnmatchcase(path, pattern):
            return phases
    if path in phase_map["shared"]:
        return None
    found = set(phase_map["files"].get(path, ()))
    found |= {name for name, files in suite_files.items() if path in files}
    return found or None


def select(paths, phases, phase_map, suite_files, suite_change):
    """The phases to run, each with the first changed file that asks for it."""
    if paths is None:
        return {phase: "not a pull request" for phase in phases}
    if not requires_tests(paths):
        return {}
    if phase_map is None:
        return {phase: "no phase map from master" for phase in phases}

    reasons = {}
    for path in paths:
        needed = phases_for(path, phase_map, suite_files, suite_change)
        if needed is None or not needed <= set(phases):
            return {phase: path for phase in phases}
        needed = needed | {phase for phase, patterns in SOURCE_READERS.items() if matches(path, patterns)}
        for phase in needed:
            reasons.setdefault(phase, path)
    for phase in set(phases) - set(phase_map["phases"]):
        reasons.setdefault(phase, "master has not run it yet")
    return {phase: reasons[phase] for phase in phases if phase in reasons}


def select_jobs(paths, phase_map):
    if paths is None:
        return {**dict.fromkeys(JOBS, True), "frontend": True}
    if not requires_tests(paths):
        return {**dict.fromkeys(JOBS, False), "frontend": False}
    jobs = {job: any(matches(path, patterns) for path in paths) for job, patterns in JOBS.items()}
    jobs["schema"] |= phase_map is None or any(path in phase_map["shared"] for path in paths)
    jobs["frontend"] = not all(matches(path, NOT_FRONTEND) for path in paths)
    return jobs


def read_map(path):
    try:
        phase_map = json.loads(Path(path).read_text())
        return {"phases": list(phase_map["phases"]), "files": dict(phase_map["files"]), "shared": set(phase_map["shared"])}
    except (OSError, ValueError, KeyError, TypeError):
        return None


def build_map(directory):
    """One map from the <phase>.loaded.json that each phase left."""
    phase_map = {"phases": [], "shared": set(), "files": {}}
    for listing in sorted(Path(directory).rglob("*.loaded.json")):
        phase = listing.name.split(".")[0]
        loaded = json.loads(listing.read_text())
        phase_map["phases"].append(phase)
        phase_map["shared"].update(loaded["shared"])
        for path in loaded["phase"]:
            phase_map["files"].setdefault(path, []).append(phase)
    phase_map["shared"] = sorted(phase_map["shared"])
    return phase_map


def main(map_path):
    event = json.loads(Path(os.environ["GITHUB_EVENT_PATH"]).read_text())
    name = os.environ["GITHUB_EVENT_NAME"]
    paths = changed_paths(name, event) if name == "pull_request" else None
    phases = all_phases(Path(RUNNER).read_text())
    phase_map = read_map(map_path)
    after = Path(SUITES).read_text()
    suite_change = None
    if paths is not None and SUITES in paths:
        base = subprocess.run(["git", "merge-base", event["pull_request"]["base"]["sha"], event["pull_request"]["head"]["sha"]],
                              capture_output=True, text=True).stdout.strip()
        before = subprocess.run(["git", "show", f"{base}:{SUITES}"], capture_output=True, text=True)
        suite_change = changed_suites(before.stdout, after) if before.returncode == 0 else None

    selected = select(paths, phases, phase_map, suites(after)[0], suite_change)
    outputs = {"phases": json.dumps(list(selected)), "every-phase": str(len(selected) == len(phases)).lower()}
    outputs |= {job: str(run).lower() for job, run in select_jobs(paths, phase_map).items()}
    with open(os.environ["GITHUB_OUTPUT"], "a") as output:
        output.writelines(f"{key}={value}\n" for key, value in outputs.items())

    lines = [f"### {len(selected)} of {len(phases)} test phases", ""]
    lines += ["| Other job | Runs |", "|---|---|"] + [f"| {key} | {outputs[key]} |" for key in (*JOBS, "frontend")]
    if selected:
        lines += ["", "| Phase | Because of |", "|---|---|"] + [f"| {phase} | `{why}` |" for phase, why in selected.items()]
    print("\n".join(lines))
    if "GITHUB_STEP_SUMMARY" in os.environ:
        Path(os.environ["GITHUB_STEP_SUMMARY"]).write_text("\n".join(lines) + "\n")


if __name__ == "__main__":
    if sys.argv[1:2] == ["--build-map"] and len(sys.argv) == 4:
        Path(sys.argv[3]).write_text(json.dumps(build_map(sys.argv[2]), indent=1) + "\n")
    elif len(sys.argv) == 2:
        main(sys.argv[1])
    else:
        sys.exit("usage: select_checks.py <phase-map.json> | --build-map <directory> <phase-map.json>")
