"""Build /share/licenses for one image.

Usage: assemble.py STORE_PATHS TABLE COMPONENT SOURCES_IMAGE OUT [STATIC...]
Fails for a store path that no entry of TABLE matches, and for a STATIC name that is not in it.
"""
import json
import re
import shutil
import sys
from pathlib import Path


def main() -> None:
    paths, table, component, sources, out = sys.argv[1:6]
    static = set(sys.argv[6:])
    names = [re.sub(r"^/nix/store/[a-z0-9]{32}-", "", p) for p in Path(paths).read_text().split()]
    entries = json.loads(Path(table).read_text())

    unknown = [n for n in names if not any(e["match"] and re.fullmatch(e["match"], n) for e in entries)]
    unknown += sorted(static - {e["name"] for e in entries})
    if unknown:
        sys.exit(f"victual-{component} contains what nix/licences.nix has no entry for: {', '.join(sorted(set(unknown)))}")

    used = sorted((e for e in entries if e["name"] in static
                   or e["match"] and any(re.fullmatch(e["match"], n) for n in names)), key=lambda e: e["name"])
    target = Path(out)
    target.mkdir(parents=True)
    for e in used:
        shutil.copytree(e["texts"], target / e["name"])
    width = max(len(e["name"]) for e in used)
    (target / "README.txt").write_text(
        f"What victual-{component} contains, and under which licence. The texts are in the directory of each name.\n"
        f"The matching source, with the patches and build instructions, is the image {sources},\n"
        "in the same registry. Packages from npm, Composer and crates.io are not in it: they are permissive,\n"
        "or, for PHP, present in this image as source.\n\n"
        + "".join(f"{e['name']:<{width}}  {e['licence']}\n" for e in used))


if __name__ == "__main__":
    main()
