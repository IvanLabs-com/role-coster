#!/usr/bin/env python3
"""Build the release zip for WordPress.org.

Packs everything except the paths listed in .distignore into
dist/role-coster-<version>.zip, inside a top-level role-coster/ folder.

Usage: python3 bin/build-zip.py
"""
import fnmatch
import os
import pathlib
import re
import zipfile

root = pathlib.Path(__file__).resolve().parent.parent
ignore = [line.strip() for line in (root / ".distignore").read_text().splitlines() if line.strip()]
version = re.search(r"^\s*\*\s*Version:\s*(\S+)", (root / "role-coster.php").read_text(), re.M).group(1)


def skipped(rel):
    return any(fnmatch.fnmatch(part, pattern) for part in rel.split("/") for pattern in ignore)


files = sorted(
    os.path.relpath(os.path.join(folder, name), root).replace(os.sep, "/")
    for folder, _, names in os.walk(root)
    for name in names
)
files = [rel for rel in files if not skipped(rel)]

out = root / "dist"
out.mkdir(exist_ok=True)
target = out / f"role-coster-{version}.zip"

with zipfile.ZipFile(target, "w", zipfile.ZIP_DEFLATED) as archive:
    for rel in files:
        archive.write(root / rel, "role-coster/" + rel)

print(f"{target.relative_to(root)}: {len(files)} files, {target.stat().st_size / 1024:.0f} KB")
