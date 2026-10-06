#!/usr/bin/env python3
"""Merge the 701 scraped day-cab listings into js/data.js after the existing listings."""
import json
import os
import re

HERE = os.path.dirname(os.path.abspath(__file__))
DATA = os.path.join(HERE, "..", "js", "data.js")
SRC = "/tmp/daycab_images.json"


def main():
    raw = open(DATA, encoding="utf-8").read()
    m = re.match(r"window\.TP_DATA\s*=\s*(\{.*\})\s*;\s*$", raw, re.S)
    if not m:
        raise SystemExit("cannot isolate JSON body of data.js")
    data = json.loads(m.group(1))
    existing_ids = {L["id"] for L in data["listings"]}
    print("existing listings:", len(data["listings"]), "totalCount:", data.get("totalCount"))

    recs = json.load(open(SRC))
    new = [r for r in recs if r["id"] not in existing_ids]
    with_img = [r for r in new if r.get("images")]
    print("scraped:", len(recs), "new (not existing):", len(new), "with images:", len(with_img))

    order = {r["id"]: r for r in recs}
    merged = list(data["listings"])
    for r in sorted(with_img, key=lambda r: r["id"]):
        merged.append(r)
    data["listings"] = merged
    data["totalCount"] = len(merged)
    data["pageSize"] = 28

    body = "window.TP_DATA = " + json.dumps(data, indent=2, ensure_ascii=False) + ";\n"
    open(DATA, "w", encoding="utf-8").write(body)
    print("wrote", DATA, "listings:", len(merged), "totalCount:", data["totalCount"])


if __name__ == "__main__":
    main()