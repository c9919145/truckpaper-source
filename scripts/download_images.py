#!/usr/bin/env python3
"""Download each listing's CDN images into assets/img/{id}/ and rewrite images as local paths."""
import concurrent.futures
import json
import os
import sys
import time
import urllib.request

SRC = "/tmp/daycab.json"
OUT = "/tmp/daycab_images.json"
ROOT = os.path.join(os.path.dirname(os.path.abspath(__file__)), "..", "assets", "img")
MAX_PER = 6
WORKERS = 12
FA = {"User-Agent": "Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 Chrome/125 Safari/537.36"}


def fetch(url, dest, tries=3, timeout=40):
    for attempt in range(tries):
        try:
            req = urllib.request.Request(url, headers=FA)
            data = urllib.request.urlopen(req, timeout=timeout).read()
            if len(data) < 500:
                raise ValueError("too small (%d bytes)" % len(data))
            tmp = dest + ".tmp"
            with open(tmp, "wb") as f:
                f.write(data)
            os.replace(tmp, dest)
            return True
        except Exception as e:
            if attempt == tries - 1:
                return False
            time.sleep(1.5 * (attempt + 1))
    return False


def work(rec):
    urls = (rec.get("remoteImages") or [])[:MAX_PER]
    if not urls:
        return rec, 0, 0
    did = os.path.join(ROOT, str(rec["id"]))
    os.makedirs(did, exist_ok=True)
    local = []
    ok = 0
    for i, url in enumerate(urls, 1):
        dest = os.path.join(did, "%d.jpg" % i)
        if os.path.exists(dest) and os.path.getsize(dest) > 500:
            local.append("assets/img/%s/%d.jpg" % (rec["id"], i))
            ok += 1
            continue
        if fetch(url, dest):
            local.append("assets/img/%s/%d.jpg" % (rec["id"], i))
            ok += 1
    rec["images"] = local
    return rec, ok, len(urls)


def main():
    recs = json.load(open(SRC))
    os.makedirs(ROOT, exist_ok=True)
    todo = [i for i, r in enumerate(recs) if r.get("remoteImages")]
    done = 0
    total_ok = 0
    total_possible = 0
    t0 = time.time()
    with concurrent.futures.ThreadPoolExecutor(max_workers=WORKERS) as ex:
        futs = {ex.submit(work, recs[i]): i for i in todo}
        for fut in concurrent.futures.as_completed(futs):
            rec, ok, poss = fut.result()
            done += 1
            total_ok += ok
            total_possible += poss
            if done % 50 == 0 or done == len(todo):
                print("progress %d/%d ok=%d/%d %.0fs" % (
                    done, len(todo), total_ok, total_possible, time.time() - t0), flush=True)
    json.dump(recs, open(OUT, "w"), indent=1)
    print("TOTAL ok=%d/%d -> %s" % (total_ok, total_possible, OUT))


if __name__ == "__main__":
    main()