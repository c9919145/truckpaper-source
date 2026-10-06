#!/usr/bin/env python3
"""(Re)download each image at w=1920&h=1080, replacing the 350px thumbnails."""
import concurrent.futures
import json
import os
import re
import time
import urllib.request

SRC = "/tmp/daycab_images.json"
ROOT = os.path.join(os.path.dirname(os.path.abspath(__file__)), "..", "assets", "img")
WORKERS = 12
FA = {"User-Agent": "Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 Chrome/125 Safari/537.36"}


def hi(url):
    return re.sub(r"w=\d+", "w=1920", re.sub(r"h=\d+", "h=1080", url))


def fetch(url, dest, tries=3, timeout=60):
    for a in range(tries):
        try:
            d = urllib.request.urlopen(urllib.request.Request(url, headers=FA), timeout=timeout).read()
            if len(d) < 500:
                raise ValueError("too small")
            tmp = dest + ".tmp"
            open(tmp, "wb").write(d)
            os.replace(tmp, dest)
            return len(d)
        except Exception:
            if a == tries - 1:
                return 0
            time.sleep(1.5 * (a + 1))
    return 0


def work(rec):
    pairs = []
    for i, url in enumerate((rec.get("remoteImages") or [])[:6], 1):
        dest = os.path.join(ROOT, str(rec["id"]), "%d.jpg" % i)
        if os.path.exists(dest) and os.path.getsize(dest) >= 30000:
            continue
        if os.path.exists(dest):
            pairs.append((url, dest))
    n = 0
    sz = 0
    for url, dest in pairs:
        s = fetch(hi(url), dest)
        if s:
            n += 1
            sz += s
    return n, len(pairs), sz


def main():
    recs = json.load(open(SRC))
    todo = [r for r in recs if r.get("remoteImages")]
    done = ok = poss = bytes_ = 0
    t0 = time.time()
    with concurrent.futures.ThreadPoolExecutor(max_workers=WORKERS) as ex:
        futs = {ex.submit(work, r): r for r in todo}
        for fut in concurrent.futures.as_completed(futs):
            n, p, s = fut.result()
            done += 1
            ok += n
            poss += p
            bytes_ += s
            if done % 100 == 0:
                print("progress %d/%d ok=%d/%d %.0fs" % (done, len(todo), ok, poss, time.time() - t0), flush=True)
    print("DONE ok=%d/%d total_bytes=%dMB" % (ok, poss, bytes_ // 1048576))


if __name__ == "__main__":
    main()