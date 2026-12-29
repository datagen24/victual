"""The licence texts of the crates a binary is built from.

Usage: collect_crates.py VENDOR_DIR SPDX_TEXTS OUT
Writes crates.tsv, each crate's own licence files, and the standard text where a crate has none.
Fails for a crate with no permissive licence: its source would have to be published.
"""
import re
import shutil
import sys
import tomllib
from pathlib import Path

PERMISSIVE = {"0BSD", "Apache-2.0", "BSD-2-Clause", "BSD-3-Clause", "CC0-1.0", "CDLA-Permissive-2.0", "ISC", "MIT",
              "MIT-0", "Unicode-3.0", "Unlicense", "Zlib", "BSL-1.0"}
NAMED = re.compile(r"(un)?licen[cs]e|copying|copyright|notice", re.I)


def permissive(expression: str) -> bool:
    """Whether a choice exists that is permissive throughout. Reads AND, OR, WITH and parentheses."""
    text = re.sub(r"\s+WITH\s+[\w.-]+", "", expression.replace("/", " OR "))
    tokens = [t if t in ("(", ")") else {"AND": "and", "OR": "or"}.get(t, str(t in PERMISSIVE))
              for t in re.findall(r"[()]|[\w.+-]+", text)]
    return bool(tokens) and eval(" ".join(tokens), {"__builtins__": {}})  # True, False, and, or, ( )


def main() -> None:
    vendor, spdx, out = (Path(a) for a in sys.argv[1:4])
    out.mkdir()
    rows = []
    for manifest in sorted(vendor.glob("*/Cargo.toml")):
        crate = tomllib.loads(manifest.read_text())["package"]
        name, licence = f"{crate['name']}-{crate['version']}", crate.get("license", "")
        if not permissive(licence):
            sys.exit(f"{name}: licence {licence!r} is not permissive; nix/licences.nix has to publish its source")
        texts = [f for f in sorted(manifest.parent.iterdir()) if f.is_file() and NAMED.match(f.name)]
        (out / name).mkdir()
        for file in texts:
            shutil.copyfile(file, out / name / file.name)
        if not texts:
            for identifier in sorted(set(re.findall(r"[\w.-]+", licence)) & PERMISSIVE):
                shutil.copyfile(spdx / f"{identifier}.txt", out / name / f"{identifier}.txt")
        rows.append(f"{name}\t{licence}\n")
    if not rows:
        sys.exit(f"no crates in {vendor}")
    (out / "crates.tsv").write_text("crate\tlicence\n" + "".join(rows))


if __name__ == "__main__":
    main()
