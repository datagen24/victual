#!/usr/bin/env python3
"""Measure how much of a revision is still original grocy code.

A line is upstream when `git blame -w` attributes it to a commit reachable from BASE, the
last upstream commit in this repository's history. See README.md for the method's limits.

Usage: python3 .devtools/upstream-share/measure.py [--jobs N] [--all] [revision ...]
"""
import argparse
import collections
import os
import re
import subprocess
import sys
from concurrent.futures import ThreadPoolExecutor

BASE = "acd061e2cde09fc5bc4e34673021039b25ab7067"
# The areas the combined share covers: the code the application runs, without CSS,
# migrations (history), or translations.
COMBINED = ("PHP backend", "Blade views", "Frontend JS", "PostgreSQL source")
COMMENT = re.compile(r"(//|/\*|\*|--|#(?!\[)|\{\{--)")
HEADER = re.compile(r"([0-9a-f]{40}) \d+ \d+")
BACKEND_DIRS = ("controllers/", "services/", "helpers/", "middleware/", "plugins/")
BACKEND_FILES = ("app.php", "routes.php", "config-dist.php", "public/index.php")
# Shorter lines, such as `ELSE NULL`, match by coincidence.
MINIMUM_MATCH_LENGTH = 12


def git(*arguments):
    """Return a git command's output, failing on a non-zero exit."""
    result = subprocess.run(["git", *arguments], capture_output=True, check=True)
    return result.stdout.decode("utf-8", "replace")


def area(path):
    """Return the area a path is reported under, or None when it is not measured."""
    if path.startswith(("public/viewjs/", "public/js/")) and path.endswith(".js"):
        return "Frontend JS"
    if path.startswith("public/css/") and path.endswith(".css"):
        return "CSS"
    if path.startswith("views/") and path.endswith(".php"):
        return "Blade views"
    if (path.startswith(BACKEND_DIRS) and path.endswith(".php")) or path in BACKEND_FILES or path.startswith("bin/"):
        return "PHP backend"
    if path.startswith("db/") and path.endswith(".sql"):
        return "PostgreSQL source"
    number = re.match(r"migrations/(\d{4})\..*(sql|php)$", path)
    if number:
        return "Migrations 0001-0255" if int(number[1]) <= 255 else "Migrations 0256+"
    if path.startswith("localization/") and path.endswith((".po", ".pot")):
        return "Localization"
    return None


def is_code(line):
    """Return whether a line is neither blank, punctuation only, nor a comment line."""
    return bool(re.search(r"\w", line)) and not COMMENT.match(line.strip())


def files(revision):
    """Return the measured files of a revision as (path, area) pairs."""
    paths = git("ls-tree", "-r", "-z", "--name-only", revision).split("\0")
    return [(path, area(path)) for path in paths if path and area(path)]


def blame(revision, path, upstream):
    """Return (code lines, upstream code lines) for one file."""
    total = original = 0
    commit = None
    for line in git("blame", "--line-porcelain", "-w", revision, "--", path).split("\n"):
        if line.startswith("\t"):
            if is_code(line[1:]):
                total += 1
                original += commit in upstream
        elif match := HEADER.match(line):
            commit = match[1]
    return total, original


def normalize(line):
    """Reduce an SQL line to what the SQLite and PostgreSQL dialects share."""
    return re.sub(r'[\s"`\[\]]+', "", re.sub(r"--.*", "", line)).lower().rstrip(",;")


def sql_lines(revision, prefix):
    """Return the normalized SQL lines under a prefix that are long enough to compare."""
    paths = git("ls-tree", "-r", "-z", "--name-only", revision, prefix).split("\0")
    lines = []
    for path in paths:
        if path.endswith((".sql", ".php")):
            lines += map(normalize, git("show", f"{revision}:{path}").split("\n"))
    return [line for line in lines if len(line) >= MINIMUM_MATCH_LENGTH]


def report(revision, upstream, jobs, everything):
    """Print the share per area, the combined share, and the SQL text overlap."""
    selected = [(p, a) for p, a in files(revision) if everything or a in COMBINED]
    totals = collections.defaultdict(lambda: [0, 0, 0])
    with ThreadPoolExecutor(jobs) as pool:
        counts = pool.map(lambda entry: blame(revision, entry[0], upstream), selected)
        for (_, name), (total, original) in zip(selected, counts):
            for index, value in enumerate((1, total, original)):
                totals[name][index] += value

    print(f"{revision} ({git('log', '-1', '--format=%h %cs', revision).strip()})")
    rows = sorted(totals.items())
    rows.append(("Combined", [sum(totals[n][i] for n in COMBINED if n in totals) for i in range(3)]))
    for name, (count, total, original) in rows:
        print(f"  {name:22}{count:5} files {total:7} lines {original:7} upstream {100 * original / max(total, 1):6.1f}%")

    known = set(sql_lines(BASE, "migrations"))
    current = sql_lines(revision, "db")
    if current:
        matched = sum(line in known for line in current)
        print(f"  SQL text also in upstream migrations: {matched} of {len(current)} ({100 * matched / len(current):.1f}%)")


def main():
    """Parse the arguments, refuse a shallow clone, and report each revision."""
    parser = argparse.ArgumentParser(description=__doc__.split("\n")[0])
    parser.add_argument("revisions", nargs="*", default=["HEAD"])
    parser.add_argument("--jobs", type=int, default=os.cpu_count())
    parser.add_argument("--all", action="store_true", help="also measure CSS, migrations and localization")
    options = parser.parse_args()
    os.chdir(git("rev-parse", "--show-toplevel").strip())
    if git("rev-parse", "--is-shallow-repository").strip() == "true":
        sys.exit("This clone is shallow, so blame would misattribute lines. Run: git fetch --unshallow")
    upstream = set(git("rev-list", BASE).split())
    for revision in options.revisions:
        report(revision, upstream, options.jobs, options.all)


if __name__ == "__main__":
    main()
