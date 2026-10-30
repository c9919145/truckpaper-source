# Deploying TruckPaper

The site is a PHP + Apache application with a MariaDB database. Static hosting
will not work — the server side owns customer accounts, admin access and
password resets, and `/api/auth/*` is a real PHP endpoint.

## What the database actually contains

Four tables carry state, and they migrate by different routes:

| Table             | Contents                    | How it gets to production                              |
| ----------------- | --------------------------- | ------------------------------------------------------ |
| `listings`        | 3,029 listings              | `admin/inc/schema.sql`, then `admin/inc/seed.php`     |
| `site_meta`      | Site-wide settings          | `admin/inc/seed.php`                                   |
| `users`          | 31 customer accounts        | `scripts/export_accounts.php` → `admin/inc/import_accounts.php` |
| `admin_users`    | 1 admin account             | same as above                                           |
| `password_resets`| 6 outstanding reset tokens  | same as above                                           |

**The account tables are the easy thing to forget.** `schema.sql` creates them
and `seed.php` leaves them empty, so a naive fresh deploy comes up with a
perfect catalogue and **nobody able to sign in**. Step 3 below is not optional.

## 1. Provision

Any of these run PHP 8.1+ with MariaDB 10.4+ and let you run CLI PHP and a
background process:

- A VPS you already have (Hetzner, DigitalOcean, Vultr, Linode, OVH…) with
  Docker available — `docker compose up -d --build` works as-is.
- Render / Railway / Fly.io — attach a MariaDB add-on, set the `TP_DB_*`
  variables, and use the Dockerfile as the build context.
- A traditional LAMP host — point the document root at the project root and
  create a database, then follow steps 2–3.

Listing photography is roughly 3.5 GB (17,780 WebP files). On a small VPS put
`assets/` on object storage or a volume rather than in the image, or the build
will be slow and the image very large.

## 2. Copy the code and set the environment

On Render, set these as **dashboard environment variables** — that is the real
mechanism. `.env` is for local development only.

```bash
cp .env.example .env      # then edit it
```

`admin/inc/config.php` reads configuration in this order, first match winning:

1. real environment variables (Render, Docker, your shell)
2. `.env` at the project root
3. built-in defaults

Step 1 beating step 2 is deliberate — dashboard variables must win over anything
that happens to be baked into the image. `.env` is git-ignored and `.htaccess`
returns 404 for dotfiles, so it is never committed or served.

Required:

- `TP_DB_NAME` — defaults to `truckpaper`. **If you change this, change the
  `CREATE DATABASE`/`USE` pair in `admin/inc/schema.sql` too.** That pair is
  load-bearing: `docker-compose.yml` mounts the schema into
  `/docker-entrypoint-initdb.d`, and the MariaDB entrypoint pipes it to the
  client without selecting a database, so those lines are what pick one. It is
  also stripped at deploy time in step 3a, because managed providers reject it.
- `TP_DB_USER` / `TP_DB_PASS`
- `TP_DB_HOST` / `TP_DB_PORT` — leave unset only for a local socket.
- `TP_SITE_URL` — public origin, no trailing slash.
- `TP_SECURE_COOKIES=1` — production only. Forces the `Secure` cookie flag on
  the session and the customer auth cookie.
- `TP_IMAGE_BASE` — origin that serves listing photos. See step 4. Leave empty
  to serve them from the web service itself.
- `TP_API_BASE` — Base URL of the JSON API. Leave empty in the normal
  single-origin deploy: `js/api.js` derives `<TP_BASE>/api` on its own. Set it
  only when the front end and the API live on different hosts.

The front end talks to the API through `js/api.js`: it probes `/api/health`,
and when the backend answers it swaps in `/api/catalog` (the full published
dataset in the same shape as the bundled `js/data.js`). If the API is absent —
the static GitHub Pages build, or an outage — it falls back to the committed
`js/data.js` snapshot, so the site keeps working either way.

Nothing is hardcoded in the image; `admin/inc/config.php` reads all of it.

## 3. Create the schema, then load data and accounts

Order matters: schema → listings → accounts. The manual steps below are exactly
what `scripts/deploy.sh` runs, so use whichever you prefer.

```bash
# 3a. Schema. A plain SQL script — pipe it to the mysql client, do not run it
#     with php. Managed providers provision the database themselves and the app
#     user has no CREATE privilege, so the CREATE DATABASE / USE pair at the top
#     of schema.sql has to go. (docker-compose still needs it, which is why it
#     lives in the file rather than being removed.)
grep -vE '^[[:space:]]*(CREATE[[:space:]]+DATABASE|USE[[:space:]]+)' admin/inc/schema.sql \
  | mysql -h "$TP_DB_HOST" -P "${TP_DB_PORT:-3306}" \
      -u "$TP_DB_USER" -p --database="$TP_DB_NAME" --default-character-set=utf8mb4

# 3b. Listings + site settings. Regenerates js/data.js from what it just loaded.
#     TP_DB_TRANSPORT=tcp is not optional if this machine has a .env pointing at
#     a local socket — without it a "production" seed quietly writes to the local
#     database and reports success.
env TP_DB_TRANSPORT=tcp TP_DB_SOCKET= php admin/inc/seed.php

# 3c. Accounts. Build the dump on the machine that already has the data:
#       php scripts/export_accounts.php
#     copy deploy/accounts.sql to the host, then:
env TP_DB_TRANSPORT=tcp TP_DB_SOCKET= \
  php admin/inc/import_accounts.php deploy/accounts.sql
```

`export_accounts.php` emits `REPLACE INTO` statements, so step 3c is safe to
re-run. It writes to `deploy/`, which is git- and Docker-ignored because the
file contains bcrypt password hashes, and `.htaccess` returns 404 for it so it
cannot be downloaded from the site. **Delete it once the host is verified.**

Two guards protect `seed.php`, and both are worth knowing about:

- If `js/data.js` advertises far more listings than the source holds, it
  refuses to regenerate — that combination means a truncated or stale
  `data/tp_data.json`, and proceeding would blank the public site. Override
  deliberately with `--allow-shrink`, or skip the regenerate with `--no-regen`.
- If it cannot read a listing count out of `js/data.js` at all, it refuses
  rather than proceeding blind.

## 4. Serve the listing photos from object storage

The photographs are 3.5 GB across 17,780 files — far too much to bake into a web
image or push through a git deploy. They are served from Cloudflare R2 instead.

This needs no data migration. The database stores site-relative paths such as
`assets/img/220135651/1.webp`, and `js/app.js` resolves them against
`window.TP_IMAGE_BASE`. So R2 object keys are byte-for-byte the stored paths,
and switching between "same origin" and "R2" is one environment variable.
Paths that are already absolute (168 references to upstream originals on
`media.sandhills.com`) are left untouched.

The pool is WebP (converted from the source JPEGs, which are kept outside the
repository). `scripts/convert_images_webp.py` documents the migration, including
the 17 SVG placeholders that now live under a `.svg` name.

```bash
# One-time: pip3 install --user boto3

# Create a bucket in Cloudflare → R2, then create an API token
# (R2 → Manage R2 API Tokens → "Object Read & Write" scoped to that bucket).

export R2_ACCOUNT_ID=...      # Cloudflare account ID
export R2_ACCESS_KEY=...      # from the token
export R2_SECRET_KEY=...      # from the token
export R2_BUCKET=truckpaper-assets

python3 scripts/upload_images_r2.py --dry-run   # reports the plan, no credentials needed
python3 scripts/upload_images_r2.py             # uploads, then verifies every key
```

Enable **Public access** on the bucket (Settings → Public access) and set:

```bash
export R2_PUBLIC_BASE=https://pub-<account-id>.r2.dev
```

Then set `TP_IMAGE_BASE` on the web service to that value. The Dockerfile runs
`docker/render-config.sh` at build time, which writes `js/config.js` from it, so
changing the bucket means rebuilding the service.

The uploader is idempotent and resumable — keys already in the bucket are
skipped, so re-running after an interruption is cheap. It finishes by checking
every local path against the bucket listing and fails if anything is missing,
so a partial upload cannot pass silently.

To serve photos from the web service instead, leave `TP_IMAGE_BASE` empty and
bind-mount `assets/` — fine for local work, not for 2 GB in production.

## 5. Terminate TLS

`.htaccess` redirects HTTP to HTTPS automatically, except on `localhost`, and
`TP_SECURE_COOKIES=1` is what actually makes cookies secure. Terminate TLS at
your host or reverse proxy, and confirm the proxy passes through `X-Forwarded-Proto`
so PHP sees the request as HTTPS.

## 6. Verify before announcing the URL

```bash
php scripts/verify_deploy.php https://your-host.example
```

It checks the public dataset against the database, confirms the account tables
are populated, looks for `localhost` references leaking into served HTML, probes
the auth endpoint, and confirms the account dump and other SQL are not
downloadable. A clean run is the thing to report.

Run the interaction suite as well:

```bash
node scripts/interaction-tests.js http://your-host
```

It clicks gallery thumbnails and asserts the main image actually swaps, then
checks the served dataset for seller links that cannot resolve. That covers
behaviour a screenshot cannot see — a gallery that renders correctly but does
nothing looks identical either way. Both scripts expect to be run against a
served origin, not the filesystem.

Seller links are guarded twice: the data is cleaned at the source by
`scripts/backfill_contacts.php`, and `js/app.js` refuses to render an anchor for
a reserved TLD even if stale data reaches the browser. The seven house names
without a public site (Big Iron, KSC Leasing Co, Copart-style lot, IAA Auctions,
Elite Equipment LLC, Mount Truck Sales, Truck and Van Outlet) print as plain
text on their 343 listings; phone and email are correct on all 3,029.

## Doing it all in one command

```bash
export RENDER_API_KEY=...  RENDER_SERVICE_ID=...
export TP_DB_HOST=...  TP_DB_PORT=3306  TP_DB_NAME=...  TP_DB_USER=...  TP_DB_PASS=...
export R2_PUBLIC_BASE=https://pub-xxxx.r2.dev      # optional

scripts/deploy.sh --check     # preflight, changes nothing
scripts/deploy.sh             # sync env -> deploy -> schema -> seed -> accounts -> verify
```

It refuses to run if any required variable is missing, polls the Render build and
prints the failure log if it breaks, and shreds `deploy/accounts.sql` once the
accounts are verified. `scripts/deploy.sh --list` prints your services and IDs.

## Checking the build without Docker

The image is only ever built on the host, so a broken build is discovered at the
worst moment. Docker is not needed to catch the realistic failures:

```bash
php scripts/audit_dockerfile.php
```

It verifies every `COPY` source exists and is not excluded by `.dockerignore`
(an excluded `data/tp_data.json` means `seed.php` cannot run in the container),
that any script a `RUN` step executes is executable *and* present in the build
context, that `ENTRYPOINT`/`CMD`/`ENV PORT` are coherent, and that the 21 files
the site needs at runtime are actually in the image.

## A static build on GitHub Pages

A second deployment path that needs no credentials at all: the front end on
its own, published to a GitHub Pages project site. It has no PHP, so it is a
browsing-only build — see below for exactly what it can and cannot do.

```bash
scripts/build_pages.py --base /truckpaper --out ../truckpaper-pages
```

The base path is the sub-path Pages serves from (`/<repo>/`). The build:

- rewrites the root-absolute `href="/..."` links in `index.html` and
  `js/app.js` and moves `<base>` to the project path. Dynamic links built by
  `urlFor()` are left alone — they are prefixed at runtime instead.
- writes `window.TP_BASE` into `js/config.js`. `js/router.js` uses it to prefix
  generated URLs and to strip the path when parsing the current location, so
  `/truckpaper/trucks/kenworth` and `/trucks/kenworth` parse identically.
- emits `404.html` identical to `index.html`. Pages has no rewrite rules, so
  this is what gives `/listing/<id>` deep links the app shell. Those requests
  answer **404** while rendering correctly — expected, not a fault.
- resizes listing photography to 800px / WebP q58 (JPEG q70 for any `.jpg` left
  in the tree). The 3.5 GB of originals is above the 1 GB Pages limit; the result
  is about 790 MB.
- skips `admin/`, `api/`, `scripts/`, `deploy/` and `reference/` entirely, so
  no PHP source and no working documents are published.

Working: browse, search, filters, sort, detail pages, gallery, deep links,
back/forward, PWA manifest and service worker.
Not working: login, register, watch list, the Dealer Portal (apply, listings,
inquiries), admin and the contact forms, which post to `/api/*` and have no
server behind it. The portal detects the missing backend and shows a short
"service isn't connected" note; the other flows surface the generic error
messages.

Check it before publishing. A plain static server is not enough: it answers
unknown paths with its own error page, so the deep-link fallback never runs and
every route under `/listing/` looks broken when it is not.

```bash
scripts/pages_preview.py ../truckpaper-pages /truckpaper 8044 &

node scripts/smoke.js http://localhost:8044/truckpaper
node scripts/interaction-tests.js http://localhost:8044/truckpaper
```

Both take a base URL, so the same suites cover the root deployment and this one.

### Custom domain (truckpaper.global)

The production Pages site is published from the root of `main` in
`c9919145/truckpaper` and served at `https://truckpaper.global/`. A custom
domain is a **root** deployment, so build with an empty base:

```bash
scripts/build_pages.py --base "" --out ../truckpaper-pages
```

The empty base leaves `<base href="/">` alone, keeps every root-absolute `href`
as-is, and writes empty `TP_BASE` / `TP_IMAGE_BASE` into `js/config.js`. Do not
publish a `/truckpaper` build to the custom domain: every link would resolve
under `https://truckpaper.global/truckpaper/` and 404.

`CNAME` at the repository root contains `truckpaper.global` and the build copies
it to the output root; that is what binds the custom domain to the published
site. GitHub Pages must also be set to the domain in Settings → Pages, and the
DNS zone must exist before GitHub can verify it.

DNS for the apex (IONOS; MX/TXT/email records untouched):

| Type | Host | Value           |
| ---- | ---- | --------------- |
| A    | @    | 185.199.108.153 |
| A    | @    | 185.199.109.153 |
| A    | @    | 185.199.110.153 |
| A    | @    | 185.199.111.153 |
| CNAME| www  | c9919145.github.io. |

The site cannot be served from both addresses with one bundle. Pages serves a
project site from `/<repo>/`, so it needs `--base /truckpaper` and no `CNAME`;
a custom domain serves the same repository from `/`, so it needs `--base ""` and
a `CNAME`. Mixing them up gives 404s for every stylesheet, script and photo.

Until the DNS zone exists, publish the project-site build (the `CNAME` file
absent) so `https://c9919145.github.io/truckpaper/` keeps working. When the A
records below resolve, switch in a single commit — root build plus `CNAME` —
then set the custom domain in Settings → Pages. Doing it in that order keeps the
custom domain from being served the sub-path bundle while DNS is still missing.

Enable Enforce HTTPS only after GitHub has verified the domain and issued the
certificate. This is a static build: the API is absent and the bundled
`js/data.js` is used, so auth, admin and the seller portal still need the PHP
deployment described above, with CORS allowing `https://truckpaper.global`.

### Putting the API behind the Pages front end

GitHub Pages cannot run PHP, so the API is a second deployment of this same
repository (steps 1–3 above), not a rewrite. Keep it on a hostname you control:

- **`api.truckpaper.global`** — same registrable domain as the front end. This
  is the simplest option: browsers treat it as same-site, so the default
  `SameSite=Lax` session cookie keeps working. Add a DNS `CNAME` for `api`
  pointing at the backend's hostname and configure that hostname as a custom
  domain on the backend.
- **A provider hostname** (e.g. `your-service.onrender.com`) — cross-site, so
  set `TP_COOKIE_SAMESITE=None` (Secure is forced automatically).

On the backend:

```bash
TP_SITE_URL=https://truckpaper.global
TP_SECURE_COOKIES=1
TP_CORS_ORIGINS=https://truckpaper.global,https://www.truckpaper.global
# TP_COOKIE_SAMESITE=None   # only for a different registrable domain
```

`TP_CORS_ORIGINS` is an exact allowlist: preflight requests are answered for
those origins, responses carry `Access-Control-Allow-Origin` plus
`Access-Control-Allow-Credentials`, and the CSRF guard in `api/lib.php` accepts
them. An empty value preserves the previous same-origin-only behaviour, and
arbitrary origins are still rejected.

Then rebuild the static bundle against the deployed API:

```bash
scripts/build_pages.py --base "" --api-base https://api.truckpaper.global/api \
  --out ../truckpaper-pages
```

Do not set `--api-base` until `/api/health` answers on the public API origin.
Until then the empty default makes `js/api.js` probe the same origin, fail
gracefully, and serve the committed `js/data.js`; it never points at localhost.

## Operational notes

- **Do not** delete the local database to "clean up" — it is the only place the
  account data lives unless an export has been taken.
- **Take a fresh `php scripts/export_accounts.php` before any bulk database
  operation.** The account export is not in git.
- `scripts/` is dev-only tooling and is excluded from the runtime image.
  `admin/inc/import_accounts.php` deliberately lives under `admin/inc/` so it
  ships with the image while remaining unreachable over HTTP, since `.htaccess`
  denies the `admin/` directory.
- In `docker-compose.yml`, `./deploy` is bind-mounted at `/deploy`, deliberately
  **outside** the document root. Mounted inside `/var/www/html` the account dump
  would be fetchable by anyone who guessed the filename.
- Render sets `PORT` (10000 by default) but `php:apache` listens on 80, which is
  why `docker/entrypoint.sh` exists. Without it the service deploys and then 502s
  every request with nothing useful in the logs.
- A quick Cloudflare tunnel (`.xampp-data/tunnel.sh`) is available for local
  testing but is random and dies when the machine sleeps. It is not a permanent
  deployment.