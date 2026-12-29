"""The notices and licence texts of Keycloak's jars.

Usage: collect_jars.py KEYCLOAK INVENTORY SPDX_TEXTS OUT COPYLEFT...
INVENTORY is the reviewed list, keycloak-<version>-jars.tsv (plan 44). COPYLEFT names the jars whose
source is published. Fails if a jar is not in the inventory, or a copyleft jar not in COPYLEFT.
"""
import csv
import re
import shutil
import sys
import zipfile
from collections import defaultdict
from pathlib import Path

PERMISSIVE = {"Apache-2.0", "BSD-3-Clause", "BSD-2-Clause", "MIT", "MIT-0", "CC0-1.0", "UPL-1.0"}
NAMED = re.compile(r"(META-INF/)?(licenses?/)?[^/]*(licen[cs]e|notice|copying|copyright)[^/]*", re.I)


def main() -> None:
    keycloak, inventory, spdx, out = (Path(a) for a in sys.argv[1:5])
    published = set(sys.argv[5:])
    reviewed = {row["path"]: row for row in csv.DictReader(inventory.open(), delimiter="\t")}
    jars = sorted(str(p.relative_to(keycloak)) for p in keycloak.rglob("*.jar"))

    unknown = [j for j in jars if j not in reviewed]
    if unknown or not jars:
        sys.exit("not in the reviewed inventory (nix/README.md, \"The Keycloak image\"): " + ", ".join(unknown or ["no jars"]))
    copyleft = {j for j in jars if reviewed[j]["licences"] != "(build output)"
                and not PERMISSIVE & set(reviewed[j]["licences"].split(" | "))}
    unpublished = [j for j in copyleft if not any(name.replace("-", ".") in j.replace("-", ".") for name in published)]
    if unpublished or len(copyleft) != len(published):
        sys.exit(f"{len(copyleft)} copyleft jars, {len(published)} published sources; without one: {unpublished}")

    out.mkdir()
    shutil.copyfile(inventory, out / "jars.tsv")
    texts = defaultdict(list)
    for jar in jars:
        with zipfile.ZipFile(keycloak / jar) as archive:
            for name in archive.namelist():
                if NAMED.fullmatch(name) and not name.endswith((".class", "/")):
                    kind = "NOTICE" if "notice" in name.lower() else "LICENSES"
                    text = archive.read(name).decode("utf-8", "replace").replace("\r\n", "\n").strip()
                    texts[kind, text].append(jar.rsplit("/", 1)[-1])
    for kind in ("NOTICE", "LICENSES"):
        with (out / f"{kind}-from-jars.txt").open("w") as file:
            for (this, text), names in texts.items():
                if this == kind and text:
                    file.write("=" * 78 + "\n" + "\n".join(sorted(set(names))) + "\n" + "-" * 78 + f"\n{text}\n\n")

    # Most jars name a licence without carrying its text.
    (out / "texts").mkdir()
    identifiers = {part for j in jars for part in re.split(r" \| | WITH ", reviewed[j]["licences"])}
    for identifier in sorted(identifiers - {"(build output)"}):
        shutil.copyfile(spdx / f"{identifier}.txt", out / "texts" / f"{identifier}.txt")


if __name__ == "__main__":
    main()
