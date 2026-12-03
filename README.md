# Truck Marketplace

A database-backed commercial truck marketplace in the style of TruckPaper. It
combines a fast client-rendered storefront with a PHP 8.1 / MariaDB backend for
inventory, customers, sellers, inquiries, watch lists, and administration.

## Live demo

- **Static marketplace:** https://c9919145.github.io/truckpaper-source/
- **Source repository:** https://github.com/c9919145/truckpaper-source

The GitHub Pages build is the storefront only: browse, search, database-snapshot
filters, sorting, pagination, listing details, photos, and the local watch list.
Accounts, inquiries, seller tools, and the admin import dashboard need the PHP
API, because GitHub Pages cannot run server-side code or query MariaDB.

### Screenshots

![Marketplace home](screenshots/home.png)

![Listing detail](screenshots/detail.png)

## Local full demo

### Option A — Docker (portable)

Requirements: Docker Desktop or Docker Engine with Compose.

```bash
cp .env.example .env       # set TP_DB_ROOT_PASS and TP_DB_PASS
docker compose up -d --build
docker compose exec web php admin/inc/seed.php
docker compose exec web php scripts/create_demo_accounts.php
open http://localhost:8080/
```

### Option B — prepared macOS/XAMPP machine

The included launcher uses the XAMPP binaries and a project-local MariaDB data
directory.

```bash
./xampp-start.sh
open http://localhost/
```

- Storefront: http://localhost/
- Admin: http://localhost/admin/
- API health: http://localhost/api/health

Create the local demo accounts once:

```bash
php scripts/create_demo_accounts.php
```

| Role | Login | Password |
| --- | --- | --- |
| Admin | `demo` | `DemoAdmin!2026` |
| Customer | `demo@example.com` | `DemoUser!2026` |

These are local demo accounts. Change or remove them before any real deployment.

To stop the local stack:

```bash
kill "$(cat .xampp-data/apache.pid)" 2>/dev/null
/Applications/XAMPP/xamppfiles/bin/mysqladmin \
  --no-defaults --socket="$HOME/.trucking-db/mysql.sock" -u root shutdown
```

## Features

### Storefront

- Home, category, manufacturer, model, location, and search routes.
- Database-backed filters: category, make, model, year range, price range,
  mileage range, condition, location, engine, horsepower, transmission, drive,
  fuel, axle, dealer, and sale/rental scope.
- Filters combine and survive pagination and sorting.
- Sorting by newest, last updated, lowest/highest price, year, and mileage.
- Pagination, result counts, and clear-all controls.
- Listing cards with photo, title, price, mileage, location, seller, and
  provenance label.
- Detail pages with gallery, specifications, seller card, contact links,
  inquiry form, watch-list action, and similar-truck recommendations.
- Phone `+1 913-489-7118` and email `c9919145@gmail.com` links throughout the
  header, footer, mobile navigation, contact pages, and inquiry flows.
- Responsive phone/tablet/desktop layouts and a PWA shell/service worker.

### Accounts and seller tools

- Customer registration, login, logout, profile, and password reset.
- Server-side sessions with secure cookie support in production.
- Watch lists persisted per account (and locally in static mode).
- Seller onboarding, listing drafts, and seller inventory management.
- Marketplace inquiries and listing reports stored in the database.

### Administration and imports

- Admin dashboard with inventory, customer, inquiry, and database health stats.
- Import dashboard showing total listings, published/legacy/synthetic counts,
  missing fields, duplicate groups, VIN collisions, expired listings, import
  runs, and progress toward the 5,000 target.
- CSV/JSON/XML import pipeline with field aliases, normalization, validation,
  deduplication, taxonomy/dealer resolution, image and spec handling, and
  per-row error reporting.
- Import authorization gate: a real import requires `source_authorized` plus a
  license/feed-agreement reference. Unauthorized imports are refused; dry runs
  are allowed and recorded as unauthorized.
- CLI importer, CSV template, and repeatable schema migrations.

## Architecture

```text
index.html, css/, js/          Client SPA (vanilla JS, hash/history routing)
api/index.php, api/lib.php     JSON API: listings, catalog, detail, auth, seller
admin/                         Server-rendered admin and import dashboard
admin/inc/                     Config, DB, schema, migrations, importer, seed
data/tp_data.json              Public listing snapshot used by seed + static build
js/data.js                     Browser copy of the same public snapshot
scripts/                       Build, import, test, deploy, and verification tools
tests/run.php                  Backend integration harness
```

The API is the source of truth for the list view whenever `/api/health`
answers. The bundled snapshot is the fallback for static hosting and API
outages, so the Pages demo remains usable without a server.

### Database

Core tables: `listings`, `listing_images`, `categories`, `makes`, `models`,
`dealers`, `users`, `admin_users`, `favorites`, `inquiries`, `reports`,
`import_sources`, `import_runs`, `import_errors`, `audit_log`, `app_logs`,
`rate_limits`, `password_resets`, `site_meta`, and `_migrations`.

Listings carry the requested structured fields: ID, title, manufacturer, model,
year, price, mileage, engine, horsepower, transmission, fuel, drive, axle,
condition, color, location, dealer, photos, specs, description, source, source
URL, import/update dates, availability, provenance, dedupe hash, and
authorization state.

## Data provenance and honest limitations

This is the most important section for review.

- **727 public listings** are currently visible.
- **0 listings are authorized** against the 5,000 target.
- **2,300 synthetic rows** exist in the local database but are excluded from
  every public query; they are not presented as real inventory.
- The 727 legacy rows come from an unverified source and are labelled
  **“Unverified source”** in the UI. They do **not** count toward 5,000.
- Only **2 of 17 categories** currently have public rows: Day Cab Trucks (699)
  and Sleeper Trucks (28). All 17 category routes render honestly, including
  empty states.
- No authorized TruckPaper/Sandhills API or licensed feed was available.
  TruckPaper's robots rules disallow the relevant automated paths, so scraping
  was rejected rather than bypassed.
- The separate `scrappedtruck` folder on the Desktop is an unlicensed offline
  replica. It is **not** imported into this project and must not be used as an
  inventory source without permission.
- Axle values are absent from the public dataset, so that filter is implemented
  but has no live values to match.

To legitimately reach 5,000 records, provide a licensed feed/API or written
permission. Then run:

```bash
php scripts/import_listings.php \
  --file=/path/to/feed.csv \
  --source="Licensed feed name" \
  --authorized \
  --license="Agreement/reference ID"
```

## Testing

```bash
php tests/run.php
php scripts/filter_matrix.php http://localhost
node scripts/smoke.js http://localhost
DESKTOP=1 node scripts/smoke.js http://localhost
node scripts/interaction-tests.js http://localhost
php scripts/verify_deploy.php http://localhost
```

Latest verified results:

| Suite | Result |
| --- | --- |
| Backend integration | 148 / 148 passed |
| Live filter/sort/pagination matrix | 44 passed, 0 failed, 1 skipped (axle empty) |
| Mobile smoke (390×844) | 25 / 25 passed |
| Desktop smoke | 25 / 25 passed |
| Static preview smoke | 25 / 25 passed |
| GitHub Pages preview smoke | 25 / 25 passed |
| Live GitHub Pages HTTP check | 200, correct title and 727 count |
| Interaction checks | all passed |
| Deploy verification | 36 passed, 0 failed, 1 expected local-origin warning |

## Building the static demo

```bash
python3 scripts/build_pages.py \
  --base /truckpaper-source \
  --out /tmp/tp-pages-live/truckpaper-source \
  --skip-images

python3 scripts/pages_preview.py \
  /tmp/tp-pages-live/truckpaper-source /truckpaper-source 8096
```

The `gh-pages` branch contains the deployed static build.

## Deployment

The full application is PHP + Apache + MariaDB. See `DEPLOY.md` for Docker,
Render, and LAMP instructions, including the required environment variables and
the account-table migration step. Do not put database passwords or admin
credentials in frontend code.

## License and content notice

The application code is a project implementation. Truck listings, descriptions,
and photography remain the property of their respective owners. Third-party
inventory should only be imported with permission or a license. The 727 legacy
rows are retained for demonstration with an explicit unverified-source label
and should be replaced or removed before commercial use.
