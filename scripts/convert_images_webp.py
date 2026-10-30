#!/usr/bin/env python3
"""Convert the listing photo pool from JPEG to WebP and repoint the dataset.

The catalogue stores site-relative paths such as
"assets/img/220135651/1.jpg" in three places:

  * `data/tp_data.json` (the seed source),
  * `js/data.js` (generated from the database),
  * `listings.data` / `listing_images.url` in MariaDB.

So changing the extension is only half the job: every stored path has to move
with it, or the site renders broken images. This script does the file half and
the `tp_data.json` half; the database half is the SQL in the header of
`--help` output because it must run against the live database:

    UPDATE listings
       SET data = REPLACE(data, '.jpg', '.webp')
     WHERE data LIKE '%.jpg%';
    UPDATE listing_images
       SET url = REPLACE(url, '.jpg', '.webp')
     WHERE url LIKE '%.jpg%';

Then regenerate the public dataset from the database:

    php -r 'require "admin/inc/bootstrap.php"; var_dump(regen_public_data(db()));'

The 17 SVG placeholders that were once stored under a .jpg name are now real
`.svg` files, so the rewrite above is a clean 1:1. On a dataset that still has
SVG content behind a .jpg name, this script detects it and leaves both the file
and the stored path alone (see `placeholders()`).

Originals are never touched: conversion writes `<name>.webp` next to
`<name>.jpg` and skipping already-converted files makes a re-run cheap. Delete
the JPEGs only after `--verify` reports a 1:1 match and the site has been
smoke-tested; keep a copy outside the repository first.

Usage:
    scripts/convert_images_webp.py --dry-run
    scripts/convert_images_webp.py
    scripts/convert_images_webp.py --rewrite-data
    scripts/convert_images_webp.py --verify
"""

from __future__ import annotations

import argparse
import concurrent.futures
import json
import re
import shutil
import subprocess
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
IMG_ROOT = ROOT / "assets" / "img"
DATA = ROOT / "data" / "tp_data.json"

# Only paths that actually live under assets/img are rewritten. A description
# that happens to contain ".jpg" must not be touched, and remote Sandhills URLs
# use .axd endpoints with no extension at all.
PATH_RE = re.compile(r"(assets/img/[A-Za-z0-9._/-]+?)\.jpg")
REF_RE = re.compile(r"assets/img/[A-Za-z0-9._/-]+?\.(?:webp|jpg|svg)")


def is_jpeg(path: Path) -> bool:
    with open(path, "rb") as fh:
        return fh.read(3) == b"\xff\xd8\xff"


def placeholders() -> set[Path]:
    """17 "photos" are SVG placeholders saved as .jpg. cwebp cannot read them,
    and they keep their .jpg name so their rows are not rewritten."""
    return {p for p in IMG_ROOT.rglob("*.jpg") if p.is_file() and not is_jpeg(p)}


def jpegs() -> list[Path]:
    keep = placeholders()
    return sorted(p for p in IMG_ROOT.rglob("*.jpg") if p.is_file() and p not in keep)


def convert_one(args: tuple[Path, int, int, bool]) -> tuple[str, int, int]:
    src, quality, method, force = args
    dest = src.with_suffix(".webp")
    before = src.stat().st_size
    if dest.exists() and dest.stat().st_size and not force:
        return "skip", before, dest.stat().st_size
    if shutil.which("cwebp") is None:
        raise SystemExit("cwebp not found: brew install webp")
    cmd = ["cwebp", "-quiet", "-q", str(quality), "-m", str(method), str(src), "-o", str(dest)]
    proc = subprocess.run(cmd, capture_output=True)
    if proc.returncode != 0:
        return "fail", before, 0
    return "ok", before, dest.stat().st_size


def rewrite_data(dry_run: bool) -> tuple[int, int]:
    raw = DATA.read_text(encoding="utf-8")
    keep = {p.relative_to(ROOT).as_posix() for p in placeholders()}
    seen: set[str] = set()

    def repl(m: re.Match[str]) -> str:
        stem = m.group(1)
        if stem + ".jpg" in keep:  # SVG placeholder: leave the row alone
            return m.group(0)
        seen.add(stem)
        return stem + ".webp"

    updated, hits = PATH_RE.subn(repl, raw)
    if not hits:
        return 0, 0
    json.loads(updated)  # fail loudly rather than write corrupt JSON
    if not dry_run:
        DATA.write_text(updated, encoding="utf-8")
    return hits, len(seen)


def verify() -> int:
    """Check the finished pool: every JPEG has a non-empty WebP twin, no WebP
    is empty, and every path stored in tp_data.json exists on disk."""
    files = jpegs()
    missing = [p for p in files
               if not p.with_suffix(".webp").exists()
               or p.with_suffix(".webp").stat().st_size == 0]
    webps = list(IMG_ROOT.rglob("*.webp"))
    empty = [p for p in webps if p.stat().st_size == 0]
    on_disk = {p.relative_to(ROOT).as_posix() for p in IMG_ROOT.rglob("*") if p.is_file()}
    refs = set(REF_RE.findall(DATA.read_text(encoding="utf-8")))
    absent = sorted(refs - on_disk)
    unused = sorted({p.relative_to(ROOT).as_posix() for p in webps} - refs)
    print(f"jpeg left: {len(files)}  webp: {len(webps)}  empty webp: {len(empty)}"
          f"  svg placeholders kept as .jpg: {len(placeholders())}")
    print(f"jpeg without webp: {len(missing)}  empty: {len(empty)}"
          f"  referenced but missing: {len(absent)}  webp not referenced: {len(unused)}")
    for p in (missing + empty + absent + unused)[:10]:
        print("  ", p if isinstance(p, str) else p.relative_to(ROOT))
    return 1 if missing or empty or absent or unused else 0


def main() -> int:
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--quality", type=int, default=80)
    ap.add_argument("--method", type=int, default=4, help="cwebp -m, 0-6; higher is slower and smaller")
    ap.add_argument("--workers", type=int, default=8)
    ap.add_argument("--force", action="store_true", help="re-encode files that already have .webp")
    ap.add_argument("--rewrite-data", action="store_true", help="rewrite .jpg paths in data/tp_data.json")
    ap.add_argument("--verify", action="store_true", help="only compare jpeg/webp counts")
    ap.add_argument("--dry-run", action="store_true")
    args = ap.parse_args()

    if args.verify:
        return verify()

    files = jpegs()
    if not files:
        print("no JPEG files under assets/img", file=sys.stderr)
        return 1

    if args.dry_run:
        todo = [p for p in files
            if args.force or not p.with_suffix(".webp").exists()
            or p.with_suffix(".webp").stat().st_size == 0]
        before = sum(p.stat().st_size for p in todo)
        print(f"would convert {len(todo)} of {len(files)} files ({before / 1e9:.2f} GB)")
        hits, uniq = rewrite_data(dry_run=True)
        print(f"would rewrite {hits} paths ({uniq} unique) in data/tp_data.json")
        return 0

    todo = [(p, args.quality, args.method, args.force) for p in files]
    stats = {"ok": 0, "skip": 0, "fail": 0}
    before = after = 0
    with concurrent.futures.ThreadPoolExecutor(max_workers=args.workers) as pool:
        for n, (state, b, a) in enumerate(pool.map(convert_one, todo), 1):
            stats[state] += 1
            before += b
            after += a
            if n % 1000 == 0 or n == len(todo):
                print(f"  {n}/{len(todo)}  ok={stats['ok']} skip={stats['skip']} fail={stats['fail']}", flush=True)

    print(f"converted {stats['ok']}, skipped {stats['skip']}, failed {stats['fail']}")
    if before and after:
        print(f"bytes: {before / 1e9:.2f} GB -> {after / 1e9:.2f} GB ({100 - after * 100 / before:.0f}% smaller)")

    if args.rewrite_data:
        hits, uniq = rewrite_data(dry_run=False)
        print(f"rewrote {hits} paths ({uniq} unique) in data/tp_data.json")

    return 0 if stats["fail"] == 0 else 1


if __name__ == "__main__":
    raise SystemExit(main())
