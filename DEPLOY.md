# Deploying TruckPaper

The site is a PHP + Apache application with a MariaDB database. Static hosting
will not work — the server side owns customer accounts, admin access and
password resets, and `/api/auth/*` is a real PHP endpoint.

## What the database actually contains

Four tables carry state, and they migrate by different routes:

| Table             | Contents                    | How it gets to production                              |
| ----------------- | --------------------------- | ------------------------------------------------------ |
| `listings`        | 1,029 listings              | `admin/inc/schema.sql`, then `admin/inc/seed.php`     |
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

Listing photography is roughly 1.9 GB. On a small VPS put `assets/` on object
storage or a volume rather than in the image, or the build will be slow and the
image very large.

## 2. Copy the code and set the environment

```bash
cp .env.example .env      # then edit it
```

Required:

- `TP_DB_NAME` — defaults to `truckpaper`. **If you change this, change the
  `CREATE DATABASE`/`USE` pair in `admin/inc/schema.sql` too.** That pair is
  load-bearing: `docker-compose.yml` mounts the schema into
  `/docker-entrypoint-initdb.d`, and the MariaDB entrypoint pipes it to the
  client without selecting a database, so those lines are what pick one.
- `TP_DB_USER` / `TP_DB_PASS`
- `TP_DB_HOST` / `TP_DB_PORT` — leave unset only for a local socket.
- `TP_SITE_URL` — public origin, no trailing slash.
- `TP_SECURE_COOKIES=1` — production only. Forces the `Secure` cookie flag on
  the session and the customer auth cookie.

Nothing is hardcoded in the image; `admin/inc/config.php` reads all of it.

## 3. Create the schema, then load data and accounts

Order matters: schema → listings → accounts.

```bash
# 3a. Schema. A plain SQL script — pipe it to the mysql client, do not run it
#     with php.
mysql -h "$TP_DB_HOST" -u "$TP_DB_USER" -p "$TP_DB_NAME" < admin/inc/schema.sql

# 3b. Listings + site settings. Regenerates js/data.js from what it just loaded.
php admin/inc/seed.php

# 3c. Accounts. Build the dump on the machine that already has the data:
#       php scripts/export_accounts.php
#     copy deploy/accounts.sql to the host, then:
php admin/inc/import_accounts.php deploy/accounts.sql
```

`export_accounts.php` emits `REPLACE INTO` statements, so step 3c is safe to
re-run. It writes to `deploy/`, which is git- and Docker-ignored because the
file contains bcrypt password hashes. **Delete it once the host is verified.**

Two guards protect `seed.php`, and both are worth knowing about:

- If `js/data.js` advertises far more listings than the source holds, it
  refuses to regenerate — that combination means a truncated or stale
  `data/tp_data.json`, and proceeding would blank the public site. Override
  deliberately with `--allow-shrink`, or skip the regenerate with `--no-regen`.
- If it cannot read a listing count out of `js/data.js` at all, it refuses
  rather than proceeding blind.

## 4. Terminate TLS

`.htaccess` redirects HTTP to HTTPS automatically, except on `localhost`, and
`TP_SECURE_COOKIES=1` is what actually makes cookies secure. Terminate TLS at
your host or reverse proxy, and confirm the proxy passes through `X-Forwarded-Proto`
so PHP sees the request as HTTPS.

## 5. Verify before announcing the URL

```bash
php scripts/verify_deploy.php https://your-host.example
```

It checks the public dataset against the database, confirms the account tables
are populated, looks for `localhost` references leaking into served HTML, and
probes the auth endpoint. A clean run is the thing to report.

Two caveats it cannot check for you:

- The detail-page gallery thumbnails are not interactive — they render but do
  not swap the main image. Pre-existing, unrelated to deployment.
- 46 listings across 7 dealers carry non-resolving `.example` website addresses.
  Phone and email are correct on all 1,029 listings.

## Operational notes

- **Do not** delete the local database to "clean up" — it is the only place the
  account data lives unless an export has been taken.
- `scripts/` is dev-only tooling and is excluded from the runtime image.
  `admin/inc/import_accounts.php` deliberately lives under `admin/inc/` so it
  ships with the image while remaining unreachable over HTTP, since `.htaccess`
  denies the `admin/` directory.
- A quick Cloudflare tunnel (`scripts/../.xampp-data/tunnel.sh`) is available
  for local testing but is random and dies when the machine sleeps. It is not a
  permanent deployment.