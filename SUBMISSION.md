# Truck Marketplace — Project Submission

**Project:** Database-backed commercial truck marketplace  
**Live storefront:** https://c9919145.github.io/truckpaper-source/  
**Source repository:** https://github.com/c9919145/truckpaper-source  
**Local full application:** http://localhost/ (PHP + MariaDB)

![Marketplace home](screenshots/home.png)

![Listing detail](screenshots/detail.png)

---

## 1. Project overview

This project is a working commercial truck marketplace. It lets buyers browse
inventory by category, manufacturer, model, year, price, mileage, condition,
location, and specification; open a full listing; view photos and specs; contact
the marketplace; save trucks to a watch list; and send an inquiry. Sellers get
onboarding and inventory tools, and administrators get a dashboard for inventory,
customers, inquiries, and bulk imports.

The storefront is a fast client-rendered application. The backend is PHP 8.1
with MariaDB. On GitHub Pages the storefront runs from a public data snapshot,
because static hosting cannot execute PHP or query a database. On a PHP host the
same storefront queries the live database through `/api/listings`.

---

## 2. What was delivered

### Public marketplace

- Responsive home, category, manufacturer, model, location, and search pages.
- Listing cards with photo, title, year/make/model, price, mileage, location,
  seller, and provenance label.
- Detail pages with photo gallery, specifications, seller card, price, location,
  phone/email contact links, inquiry form, watch-list action, and similar-truck
  recommendations.
- 17 category routes, all rendering honestly with empty states where no public
  inventory exists.
- Mobile navigation, filter sheet, sort control, and touch-friendly controls.
- PWA manifest and service worker for installability and repeat-visit caching.

### Search, filters, sorting, and pagination

Filters are database-backed and combinable:

- category, manufacturer, model, year range, price range, mileage range,
  condition, location, engine, horsepower, transmission, drive, fuel, axle,
  dealer, and sale/rental scope.

Sorting:

- newest listed, last updated, lowest price, highest price, year, and mileage.

Pagination and counts:

- server-side `LIMIT`/`OFFSET`, result totals, page controls, and clear-all.

When the API is reachable the browser requests filtered pages from the database.
When it is not, the static snapshot provides the same browsing experience.

### Accounts, sellers, and inquiries

- Customer registration, login, logout, profile, and password reset.
- Database-backed sessions and secure-cookie support for production.
- Per-account watch lists, with a local fallback in static mode.
- Seller onboarding, listing drafts, and seller inventory management.
- Inquiry and listing-report storage in the database.
- Marketplace contact details used consistently:
  - Phone: `+1 913-489-7118` (`tel:+19134897118`)
  - Email: `c9919145@gmail.com` (`mailto:c9919145@gmail.com`)

### Administration and imports

- Inventory, customer, inquiry, and database-health statistics.
- Import dashboard with totals, published/legacy/synthetic counts, missing core
  fields, duplicate groups, VIN collisions, expired listings, import history,
  per-row errors, and progress toward the 5,000 target.
- CSV/JSON/XML importer with field aliases, normalization, validation,
  deduplication, taxonomy/dealer resolution, images, specs, and dry-run mode.
- Authorization gate: real imports require an authorized source flag and a
  license/feed-agreement reference. Unauthorized imports are refused; dry runs
  are recorded as unauthorized.
- Repeatable migrations mirrored in `admin/inc/schema.sql`.

---

## 3. Architecture

```text
Browser SPA (HTML/CSS/vanilla JS)
        │
        ├── static snapshot (js/data.js)  → GitHub Pages / API outage
        │
        └── /api/* (PHP 8.1)              → MariaDB
                ├── public listings, catalog, detail, related
                ├── auth, profile, favorites
                ├── seller onboarding and inventory
                └── inquiries and reports

Admin (PHP server-rendered) → importer, migrations, health dashboard
CLI (PHP)                   → seed, import, verify, generate
```

Key files:

| Path | Role |
| --- | --- |
| `index.html`, `css/styles.css` | Application shell and styling |
| `js/app.js` | Routing, rendering, filters, detail pages, interactions |
| `js/api.js` | API probe and static fallback |
| `api/index.php`, `api/lib.php` | JSON API and query builder |
| `admin/inc/importer.php` | Import pipeline, dedupe, health metrics |
| `admin/imports.php` | Admin import dashboard |
| `admin/inc/migrations.php` | Schema migrations 001–007 |
| `data/tp_data.json`, `js/data.js` | Public 727-row snapshot |
| `tests/run.php` | Backend integration harness |
| `scripts/filter_matrix.php` | Live filter/sort/pagination matrix |
| `scripts/smoke.js` | Browser smoke suite |
| `scripts/verify_deploy.php` | Deployment checks |

### Database tables

`listings`, `listing_images`, `categories`, `makes`, `models`, `dealers`,
`users`, `admin_users`, `favorites`, `inquiries`, `reports`, `import_sources`,
`import_runs`, `import_errors`, `audit_log`, `app_logs`, `rate_limits`,
`password_resets`, `site_meta`, and `_migrations`.

Listings store ID, title, manufacturer, model, year, price, mileage, engine,
horsepower, transmission, fuel, drive, axle, condition, color, location, dealer,
photos, specs, description, source, original URL, import/update dates,
availability, provenance, dedupe hash, and authorization state.

---

## 4. Data source and authorization disclosure

This section is intentionally explicit.

- **Public listings:** 727
- **Authorized listings:** 0 of the 5,000 target
- **Synthetic rows:** 2,300 in the local database, excluded from all public
  queries and never presented as real inventory
- **Archived duplicates:** 2
- **Populated public categories:** 2 of 17
  - Day Cab Trucks: 699
  - Sleeper Trucks: 28

The 727 legacy rows come from an unverified source and carry a visible
**“Unverified source”** label. They are retained for demonstration and do not
count toward 5,000.

No authorized TruckPaper/Sandhills API, data feed, or license was available.
TruckPaper's robots rules disallow the relevant automated paths, so scraping was
rejected rather than bypassed. A separate offline replica on the Desktop
(`scrappedtruck`) was reviewed and deliberately **not** imported because it
contains unlicensed third-party content.

The importer therefore refuses real imports unless they are marked authorized
and include a license/feed-agreement reference. Legitimate growth to 5,000
requires a licensed feed, API access, or written permission. The import command
is documented in `README.md`.

---

## 5. Testing and verification

All suites were run against the local Apache + MariaDB application and against
the static and GitHub Pages builds.

| Suite | Command | Result |
| --- | --- | --- |
| Backend integration | `php tests/run.php` | **148 / 148 passed** |
| Filter/sort/pagination matrix | `php scripts/filter_matrix.php http://localhost` | **44 passed, 0 failed, 1 skipped** |
| Mobile smoke (390×844) | `node scripts/smoke.js http://localhost` | **25 / 25 passed** |
| Desktop smoke | `DESKTOP=1 node scripts/smoke.js http://localhost` | **25 / 25 passed** |
| Static preview | `node scripts/smoke.js http://localhost:8099` | **25 / 25 passed** |
| GitHub Pages preview | `node scripts/smoke.js http://localhost:8097/truckpaper-source` | **25 / 25 passed** |
| Live GitHub Pages deployment | `curl https://c9919145.github.io/truckpaper-source/` | **HTTP 200, correct title and 727 count** |
| Interaction checks | `node scripts/interaction-tests.js <url>` | **all passed** |
| Deploy verification | `php scripts/verify_deploy.php http://localhost` | **36 passed, 0 failed, 1 warning** |

The one skipped live check is the axle filter: the 727 public rows contain no
axle values, so there is no real value to match. The single deploy warning is the
expected local-origin warning when testing on `localhost`.

Coverage includes:

- unique listing counts and public/private visibility
- every category route
- each populated exact filter, model prefix, location, numeric range, and
  combined filters
- all sort modes, pagination, and result counts
- detail payload, photos, seller block, price, location, provenance
- phone and email links
- mobile and desktop layouts
- duplicate detection and database record integrity
- static and database-backed list rendering

---

## 6. Security and data handling

- Database credentials live in environment variables, `.env`, or server config —
  never in frontend code.
- `.env` and dotfiles are not served by the web server.
- Sessions support secure cookies in production.
- Admin routes require an authenticated admin session.
- The importer validates and normalizes rows before writing; duplicate and
  placeholder-VIN handling is covered by tests.
- Public queries exclude synthetic, expired, and withdrawn rows.
- Third-party seller identities are preserved; inquiries are clearly marketplace
  inquiries, not claims of personal ownership.

---

## 7. How to run the demo

### Static demo

Open https://c9919145.github.io/truckpaper-source/

### Full local demo

Portable Docker path:

```bash
cp .env.example .env       # set TP_DB_ROOT_PASS and TP_DB_PASS
docker compose up -d --build
docker compose exec web php admin/inc/seed.php
docker compose exec web php scripts/create_demo_accounts.php
open http://localhost:8080/
```

Prepared macOS/XAMPP path:

```bash
./xampp-start.sh
open http://localhost/
```

- Storefront: http://localhost/
- Admin: http://localhost/admin/
- Health check: http://localhost/api/health

Create the local demo accounts once with
`php scripts/create_demo_accounts.php`, then sign in with:

| Role | Login | Password |
| --- | --- | --- |
| Admin | `demo` | `DemoAdmin!2026` |
| Customer | `demo@example.com` | `DemoUser!2026` |

Suggested walkthrough:

1. Open the home page and browse a category.
2. Apply a make filter and a price range; change the sort order; go to page 2.
3. Open a listing; view photos, specs, seller, and contact links.
4. Save it to the watch list and open the watch-list page.
5. Submit an inquiry from the detail page.
6. Log in as the demo customer and show the account area.
7. Open the admin dashboard and the import dashboard; show inventory totals,
   duplicates, missing fields, and the 5,000 progress card.

---

## 8. Limitations and next steps

1. **Authorized inventory:** 0 authorized listings. A licensed feed or written
   permission is required to reach 5,000.
2. **Category coverage:** only Day Cab Trucks and Sleeper Trucks have public
   rows. Additional categories require authorized inventory.
3. **Legacy provenance:** the 727 public rows are unverified third-party data.
   Replace or remove them before commercial use.
4. **Axle data:** the filter exists but has no live values.
5. **Static hosting:** GitHub Pages supports browsing, search, details, and the
   local watch list only. Accounts, inquiries, seller tools, and admin require
   the PHP/MariaDB deployment described in `DEPLOY.md`.

These are data-source and hosting constraints, not missing application code.

---

## 9. Conclusion

The marketplace application is complete and tested: database schema, public API,
storefront, filters, sorting, pagination, listing details, accounts, watch lists,
seller tools, inquiries, admin import pipeline, and deployment tooling. It is
ready to demonstrate tomorrow.

The remaining gap is legitimate inventory volume. Reaching 5,000 records requires
an authorized data source; inventing rows or importing the unlicensed replica
would misrepresent the marketplace and was deliberately not done.
