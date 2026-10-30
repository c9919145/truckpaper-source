#!/usr/bin/env python3
"""Upload listing photos to a Cloudflare R2 bucket.

Production serves listing photos from object storage so the web service never
carries 1.9 GB of images. The database stores site-relative paths such as
"assets/img/220135651/1.webp", and js/app.js resolves them against
TP_IMAGE_BASE. That means the object key must be exactly the stored path --
nothing is renamed, so the same rows keep working either way.

Requirements:
    pip3 install --user boto3

Credentials come from the environment (never from the command line, so they do
not land in shell history or a process listing):
    R2_ACCOUNT_ID   Cloudflare account ID
    R2_ACCESS_KEY   R2 API token access key id
    R2_SECRET_KEY   R2 API token secret access key
    R2_BUCKET       target bucket name
    R2_PUBLIC_BASE  optional, e.g. https://pub-xxxx.r2.dev (printed on success)

Usage:
    python3 scripts/upload_images_r2.py --dry-run
    python3 scripts/upload_images_r2.py
    python3 scripts/upload_images_r2.py --verify-only

The upload is idempotent and resumable: keys already present in the bucket are
skipped unless --force is given, so re-running after an interruption is cheap.
"""

from __future__ import annotations

import argparse
import os
import sys
import time
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path

try:
    import boto3
    from botocore.config import Config
    from botocore.exceptions import ClientError
except ImportError:
    sys.exit("boto3 is required:  pip3 install --user boto3")

PROJECT = Path(__file__).resolve().parent.parent
IMAGE_ROOT = PROJECT / "assets" / "img"

# Uploading is network-bound, so a modest pool with many connections is what
# actually moves 5,800 files.
MAX_WORKERS = 24
READ_CHUNK = 1024 * 256


def build_client():
    missing = [k for k in ("R2_ACCOUNT_ID", "R2_ACCESS_KEY", "R2_SECRET_KEY", "R2_BUCKET") if not os.environ.get(k)]
    if missing:
        sys.exit(
            "Missing environment variables: "
            + ", ".join(missing)
            + "\n\nGet an R2 API token from Cloudflare → R2 → Manage R2 API Tokens,\n"
            'then: export R2_ACCOUNT_ID=... R2_ACCESS_KEY=... R2_SECRET_KEY=... R2_BUCKET=...'
        )
    return boto3.client(
        "s3",
        endpoint_url=f"https://{os.environ['R2_ACCOUNT_ID']}.r2.cloudflarestorage.com",
        aws_access_key_id=os.environ["R2_ACCESS_KEY"],
        aws_secret_access_key=os.environ["R2_SECRET_KEY"],
        region_name="auto",
        config=Config(retries={"max_attempts": 5, "mode": "standard"}, signature_version="s3v4"),
    )


def local_images() -> list[Path]:
    if not IMAGE_ROOT.is_dir():
        sys.exit(f"No image directory at {IMAGE_ROOT}")
    return sorted(p for p in IMAGE_ROOT.rglob("*") if p.is_file() and not p.name.startswith("."))


def object_key(path: Path) -> str:
    """Key must equal the stored path: assets/img/<id>/<n>.webp."""
    return path.relative_to(PROJECT).as_posix()


def existing_keys(client, bucket: str) -> set[str]:
    keys: set[str] = set()
    token = None
    while True:
        kwargs = {"Bucket": bucket, "MaxKeys": 1000}
        if token:
            kwargs["ContinuationToken"] = token
        resp = client.list_objects_v2(**kwargs)
        for obj in resp.get("Contents", []):
            keys.add(obj["Key"])
        if not resp.get("IsTruncated"):
            return keys
        token = resp.get("NextContinuationToken")


def upload_one(client, path: Path, bucket: str, content_type: str) -> tuple[bool, str, int]:
    size = path.stat().st_size
    try:
        client.upload_file(
            str(path),
            bucket,
            object_key(path),
            ExtraArgs={"ContentType": content_type, "CacheControl": "public, max-age=31536000, immutable"},
        )
        return True, "", size
    except ClientError as exc:
        return False, f"{object_key(path)}: {exc}", size


def content_type_for(path: Path) -> str:
    if path.suffix.lower() in {".jpg", ".jpeg"}:
        with open(path, "rb") as fh:
            if fh.read(3) != b"\xff\xd8\xff":
                # 17 SVG placeholders are stored under a .jpg name.
                return "image/svg+xml"
    return {
        ".jpg": "image/jpeg",
        ".jpeg": "image/jpeg",
        ".png": "image/png",
        ".gif": "image/gif",
        ".webp": "image/webp",
        ".avif": "image/avif",
        ".svg": "image/svg+xml",
    }.get(path.suffix.lower(), "application/octet-stream")


def main() -> int:
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--dry-run", action="store_true", help="report what would be uploaded, upload nothing")
    ap.add_argument("--verify-only", action="store_true", help="check the bucket, upload nothing")
    ap.add_argument("--force", action="store_true", help="re-upload even if the key already exists")
    ap.add_argument("--workers", type=int, default=MAX_WORKERS)
    args = ap.parse_args()

    files = local_images()
    total_bytes = sum(p.stat().st_size for p in files)
    print(f"Local images : {len(files):,} files, {total_bytes / 1e9:.2f} GB")
    print(f"Source       : {IMAGE_ROOT}")

    # A dry run is a local operation: report the plan without touching, or even
    # requiring, any credentials.
    if args.dry_run:
        print("\nObject keys would be created as (path preserved exactly):")
        for p in files[:3]:
            print(f"  {object_key(p)}")
        print(f"  ... {len(files):,} keys total")
        print("\nDry run — nothing uploaded and no credentials needed.")
        return 0

    if not args.verify_only:
        client = build_client()
        bucket = os.environ["R2_BUCKET"]

        try:
            have = existing_keys(client, bucket)
        except ClientError as exc:
            print(f"Could not list bucket: {exc}", file=sys.stderr)
            return 1
        print(f"Bucket       : {bucket} ({len(have):,} objects already present)")

        todo = [p for p in files if args.force or object_key(p) not in have]
        skipped = len(files) - len(todo)
        print(f"To upload    : {len(todo):,} (skipping {skipped:,} already present)\n")

        if not todo:
            print("Nothing to do.")
        else:
            started = time.time()
            done = failed = uploaded_bytes = 0
            errors: list[str] = []

            with ThreadPoolExecutor(max_workers=args.workers) as pool:
                futures = [
                    pool.submit(upload_one, client, p, bucket, content_type_for(p)) for p in todo
                ]
                for fut in futures:
                    ok, err, size = fut.result()
                    done += 1
                    if ok:
                        uploaded_bytes += size
                    else:
                        failed += 1
                        if len(errors) < 25:
                            errors.append(err)
                    if done % 250 == 0 or done == len(todo):
                        rate = done / max(time.time() - started, 0.001)
                        pct = 100 * done / len(todo)
                        print(
                            f"  {done:>6,}/{len(todo):,} ({pct:5.1f}%)  "
                            f"{uploaded_bytes / 1e9:.2f} GB  {rate:,.0f} files/s  failed={failed}",
                            flush=True,
                        )

            elapsed = time.time() - started
            print(f"\nUploaded {done - failed:,} files ({uploaded_bytes / 1e9:.2f} GB) in {elapsed:,.0f}s")
            if failed:
                print(f"\n{failed} upload(s) failed. First few:", file=sys.stderr)
                for e in errors:
                    print("  " + e, file=sys.stderr)
                return 1

    # Verify every key the site can ask for is actually reachable in the bucket.
    print("\nVerifying object keys against local files...")
    client = build_client()
    bucket = os.environ["R2_BUCKET"]
    have = existing_keys(client, bucket)
    missing = [p for p in files if object_key(p) not in have]
    print(f"  {len(files) - len(missing):,}/{len(files):,} keys present")
    if missing:
        print(f"  MISSING {len(missing):,}, e.g.:", file=sys.stderr)
        for p in missing[:10]:
            print(f"    {object_key(p)}", file=sys.stderr)
        return 1

    base = os.environ.get("R2_PUBLIC_BASE", "").rstrip("/")
    print("\nAll keys present.")
    if base:
        sample = object_key(files[0])
        print(f"\nSet on Render:\n  TP_IMAGE_BASE={base}")
        print(f"  spot check: {base}/{sample}")
    else:
        print(
            "\nR2_PUBLIC_BASE is not set. In Cloudflare, enable Public access on the\n"
            "bucket (Settings → Public access) and copy the r2.dev URL, then set\n"
            "TP_IMAGE_BASE to it on the Render service."
        )
    return 0


if __name__ == "__main__":
    sys.exit(main())