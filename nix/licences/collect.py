"""Copy the licence texts out of a package's source.

Usage: collect.py SOURCE OUT [FILE...]
SOURCE is a file, a directory or an archive. Takes every file that is named like a licence near the
top of the tree, everything in a directory called LICENSES or legal, and each FILE (a path below the
archive's top directory).
"""
import re
import subprocess
import sys
import tarfile
import tempfile
import zipfile
from pathlib import Path, PurePosixPath

NAMED = re.compile(r"(un)?licen[cs]e|copying|copyright|notice|patents|additional_license|assembly_exception", re.I)
CODE = re.compile(r"\.(c|cc|cpp|h|hpp|in|py|pl|sh|js|mjs|ts|java|go|rs|m4|html?|xml|json|ya?ml|cmake|png|svg|po)$", re.I)
DEPTH = 3  # directories below the top one


def wanted(path: PurePosixPath, extra: set) -> bool:
    if str(path) in extra:
        return True
    if CODE.search(path.name):
        return False
    if {"LICENSES", "legal"} & set(path.parts[:-1]):
        return True
    return len(path.parts) <= DEPTH and bool(NAMED.match(path.name))


def members(source: Path):
    """Yields (path, read function) for each regular file."""
    if source.is_dir():
        for file in sorted(source.rglob("*")):
            if file.is_file():
                yield PurePosixPath(file.relative_to(source)), file.read_bytes
    elif zipfile.is_zipfile(source):
        archive = zipfile.ZipFile(source)
        for name in archive.namelist():
            if not name.endswith("/"):
                yield PurePosixPath(name), lambda name=name: archive.read(name)
    elif source.name.endswith(".lz"):
        with tempfile.NamedTemporaryFile(suffix=".tar") as plain:
            subprocess.run(["lzip", "-dc", source], stdout=plain, check=True)
            yield from members(Path(plain.name))
    elif tarfile.is_tarfile(source):
        with tarfile.open(source) as archive:
            for member in archive:
                if member.isfile():
                    yield PurePosixPath(member.name), lambda member=member: archive.extractfile(member).read()
    else:
        yield PurePosixPath(re.sub(r"^[a-z0-9]{32}-", "", source.name)), source.read_bytes


def main() -> None:
    source, out, extra = Path(sys.argv[1]), Path(sys.argv[2]), set(sys.argv[3:])
    single = not source.is_dir() and not zipfile.is_zipfile(source) and not source.name.endswith(".lz") \
        and not tarfile.is_tarfile(source)
    found = set()
    for path, read in members(source):
        if not single and not source.is_dir():
            path = PurePosixPath(*[p for p in path.parts if p != "."][1:])  # the archive's top directory
        if not path.parts or not (single or wanted(path, extra)):
            continue
        found.add(str(path))
        target = out / path
        target.parent.mkdir(parents=True, exist_ok=True)
        target.write_bytes(read())
    if extra - found:
        sys.exit(f"{source}: no {', '.join(sorted(extra - found))}")


if __name__ == "__main__":
    main()
