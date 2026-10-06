#!/usr/bin/env python3
"""Parse the scraped TruckPaper ajaxsearch payloads into normalized listing records."""
import glob
import json
import os
import re
import sys

BASE = "/Users/macbook/Downloads/scrappedtruck/www.truckpaper.com/ajax/listings/"
OUT = "/tmp/daycab.json"

CATEGORY = "Day Cab Trucks"
PRICE_RE = re.compile(r"^\s*(?:USD)?\s*\$?([\d,]+(?:\.\d+)?)\s*$")


def clean_json_text(s):
    """The scraped payloads are JSON with raw newlines inside strings; scrub them."""
    out = []
    i = 0
    n = len(s)
    instr = False
    esc = False
    while i < n:
        c = s[i]
        if instr:
            if esc:
                out.append(c)
                esc = False
            elif c == "\\":
                out.append(c)
                esc = True
            elif c == '"':
                instr = False
                out.append(c)
            elif c in "\n\t\r":
                out.append(" ")
            elif ord(c) < 0x20:
                out.append("\\u%04x" % ord(c))
            else:
                out.append(c)
        else:
            if c == '"':
                instr = True
            out.append(c)
        i += 1
    return "".join(out)


def parse_location(loc):
    if not loc:
        return {"city": None, "state": None, "location": None}
    loc = String(loc)
    loc = re.sub(r"\s*\d{5}(-\d{4})?\s*$", "", loc).strip()
    parts = [p.strip() for p in loc.split(",")]
    if len(parts) >= 2:
        city = ", ".join(parts[:-1]).strip() or None
        state = parts[-1] or None
    else:
        city = None
        state = loc or None
    return {"city": city, "state": state, "location": loc}


def String(v):
    return str(v or "").strip()


def price_fields(a, is_at, is_ef):
    raw = String(a.get("RetailPrice"))
    price = a.get("Price")
    try:
        price = float(price) if price is not None else 0.0
    except (TypeError, ValueError):
        price = 0.0
    if is_at or is_ef:
        bid = a.get("AuctionBiddingData") or {}
        cb = bid.get("CurrentBidFormatted")
        m = re.search(r"([\d,]+(?:\.\d+)?)", String(cb))
        current_bid = m.group(1).replace(",", "") if m else "0.00"
        if not re.search(r"\.", current_bid):
            current_bid += ".00"
        bids = bid.get("NumberOfBids") or 0
        return {
            "price": 0.0,
            "priceLabel": None,
            "retailPriceLabel": "Auction",
            "currency": a.get("CurrencyCode") or "USD",
            "currentBid": current_bid,
            "bidCount": int(bids) if bids is not None else None,
            "bids": int(bids) if bids is not None else 0,
        }
    label = None
    if raw:
        m = PRICE_RE.match(raw)
        if m:
            if not price:
                try:
                    price = float(m.group(1).replace(",", ""))
                except ValueError:
                    price = 0.0
            label = raw
        elif raw.lower() == "auction":
            label = "Auction"
        elif "call" in raw.lower():
            price = 0.0
            label = "Call For Price"
        else:
            label = raw
    if not label:
        label = ("USD $" + "{:,.0f}".format(price)) if price > 0 else "Call For Price"
    return {
        "price": price,
        "priceLabel": label,
        "retailPriceLabel": label,
        "currency": a.get("CurrencyCode") or "USD",
        "currentBid": None,
        "bidCount": None,
        "bids": 0,
    }


def time_remaining(web_end):
    if not web_end:
        return None
    from datetime import datetime, timezone
    try:
        w = datetime.fromisoformat(web_end.replace("Z", "+00:00"))
        now = datetime.now(timezone.utc)
        diff = w - now
        if diff.total_seconds() <= 0:
            return None
        days = int(diff.total_seconds() // 86400)
        hours = int((diff.total_seconds() % 86400) // 3600)
        return "%d Days %d Hours " % (days, hours)
    except Exception:
        return None


def normalize(a):
    detail_url = String(a.get("DetailUrl"))
    low = detail_url.lower()
    is_at = "auctiontime" in low
    is_ef = "equipmentfacts" in low

    title = String(a.get("ListingTitle"))
    year = a.get("Year") or None
    if not year:
        m = re.match(r"^(\d{4})\b", title)
        if m:
            year = int(m.group(1))
    manu = String(a.get("ManufacturerName")) or None
    model = String(a.get("Model")) or None
    if not manu and title:
        m = re.match(r"^\d{4}\s+([A-Z0-9]+)", title)
        if m:
            manu = m.group(1)
    condition = String(a.get("Condition")) or "Used"

    loc_info = parse_location(a.get("DealerLocation"))
    img = a.get("ListingImageModel") or {}
    remote = [u for u in (img.get("ImageUrl") or []) if u]
    image_count = img.get("ImageCount") or (len(remote) or None)
    alt = String(img.get("AltText")) or f"{title} {CATEGORY} For Sale"

    specs = {}
    for s in a.get("Specs") or []:
        k = String(s.get("Key"))
        v = String(s.get("Value"))
        if k and v and k not in specs:
            specs[k] = v
    if "VIN" not in specs:
        vin = String(a.get("SerialNumber"))
        if vin:
            specs["VIN"] = vin
    updated = String(a.get("FormattedUpdatedOnTime"))
    if updated and "Updated" not in specs:
        specs["Updated"] = updated

    types = a.get("ListingTypes") or []
    rent = ("ForLease" in types or "ForRent" in types) and "ForSale" not in types
    sale_type = "rent" if rent else "sale"

    types_joined = String(a.get("Conditions")) or ""
    if len(types) == 1 and types[0] == "AuctionResult":
        sale_type = "sale"

    pf = price_fields(a, is_at, is_ef)
    web_end = a.get("WebEndDateTime")

    rec = {
        "id": int(a["Id"]),
        "title": title,
        "category": CATEGORY,
        "year": int(year) if year else None,
        "manufacturer": manu,
        "model": model,
        "condition": condition,
        "description": String(a.get("Description")),
        "dealer": String(a.get("Dealer")),
        "phone": String(a.get("RetailPhoneNumber")),
        "website": String(a.get("WebSite")) or String(a.get("PremiumHostedSite")) or None,
        "detailUrl": detail_url,
        "updated": updated,
        "vin": specs.get("VIN"),
        "badge": None,
        "isFeatured": False,
        "isAT": is_at or None,
        "isEF": is_ef or None,
        "isNew": False,
        "lotNumber": String(a.get("LotNumber")) or None,
        "auctionDate": None,
        "auctionDateLabel": a.get("AuctionDateLabel") or (String(a.get("AuctionDate")) or None),
        "openNewTab": False,
        "webEnd": web_end,
        "timeRemaining": time_remaining(web_end),
        "saleType": sale_type,
        "listingTypes": types,
        "conditions": types_joined or None,
        "city": loc_info["city"],
        "state": loc_info["state"],
        "location": loc_info["location"] or String(a.get("DealerLocation")) or None,
        "specs": specs,
        "images": [],
        "remoteImages": remote,
        "imageCount": int(image_count) if image_count else None,
        "alt": alt,
        "price": pf["price"],
        "priceLabel": pf["priceLabel"],
        "retailPriceLabel": pf["retailPriceLabel"],
        "currency": pf["currency"],
        "currentBid": pf["currentBid"],
        "bidCount": pf["bidCount"],
        "bids": pf["bids"],
    }
    return rec


def main():
    files = sorted(glob.glob(os.path.join(BASE, "ajaxsearch (*).html")))
    if not files:
        print("No ajaxsearch payload files found", file=sys.stderr)
        sys.exit(1)
    seen = {}
    for f in files:
        raw = open(f, encoding="utf-8", errors="replace").read()
        payload = json.loads(clean_json_text(raw))
        for a in payload.get("Listings") or []:
            r = normalize(a)
            seen[r["id"]] = r
    out = sorted(seen.values(), key=lambda r: r["id"])
    json.dump(out, open(OUT, "w"), indent=1)
    print("files=%d unique=%d -> %s" % (len(files), len(out), OUT))
    with_images = sum(1 for r in out if r["remoteImages"])
    with_auction = sum(1 for r in out if r["isAT"] or r["isEF"])
    rent = sum(1 for r in out if r["saleType"] == "rent")
    print("with images=%d auction=%d rent=%d" % (with_images, with_auction, rent))


if __name__ == "__main__":
    main()