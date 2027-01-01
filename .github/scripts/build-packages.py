#!/usr/bin/env python3
"""Build the installable module package from mobipaid/ into build/.

  mobipaid-prestashop-<version>.zip    GitHub release, for Modules > Module Manager > Upload a module.
  mobipaid.zip                         The same package, named as the PrestaShop Marketplace expects.

Usage: python .github/scripts/build-packages.py
"""

import re
import shutil
import zipfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
MODULE = ROOT / "mobipaid"
BUILD = ROOT / "build"

VERSIONS = {
    "mobipaid.php": r"this->version = '([^']+)'",
    "config.xml": r"<version><!\[CDATA\[([^\]]+)\]",
    "src/Api.php": r"VERSION = '([^']+)'",
}

found = {
    name: re.search(pattern, (MODULE / name).read_text(encoding="utf-8")).group(1)
    for name, pattern in VERSIONS.items()
}
if len(set(found.values())) != 1:
    raise SystemExit(f"Version mismatch: {found}")

BUILD.mkdir(exist_ok=True)
target = BUILD / f"mobipaid-prestashop-{found['mobipaid.php']}.zip"
entries = [("mobipaid/" + p.relative_to(MODULE).as_posix(), p) for p in sorted(MODULE.rglob("*")) if p.is_file()]
entries.append(("mobipaid/LICENSE", ROOT / "LICENSE"))
with zipfile.ZipFile(target, "w", zipfile.ZIP_DEFLATED) as archive:
    for name, path in entries:
        archive.write(path, name)
shutil.copyfile(target, BUILD / "mobipaid.zip")
print(f"{target.relative_to(ROOT).as_posix()} ({len(entries)} files)")
