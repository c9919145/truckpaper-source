# Interactivity & Auth Audit — TruckPaper Replica

Date: 2026-09-23. Scope: make every interactive element work against real data
(`js/data.js`, 729 listings seeded from MySQL) and replace the placeholder auth
seam with a real customer backend. No redesign; the existing layout and branding
were preserved.

## What was fixed

### Routing / dispatch
- **Static pages never rendered on navigation.** `renderStatic()` was only
  reachable at boot; every SPA navigation to `/values`, `/sell`, `/dealers`,
  `/market-reports`, `/watch-list`, `/sitemap`, etc. fell through to the list
  view. Added `renderCurrent()` in `js/app.js` that clears the route body
  classes and dispatches detail / auth / static / list. Both the `onRouteChange`
  handler and the boot kickoff use it.
- `renderStatic()` hides the search chrome (`#results-count-top`, results
  toolbar, top ad, pagination, about sections, `#nav-control-bar`); `renderList()`
  now restores those elements inline when returning to results.
- `#nav-control-bar` and `#results-count-top` were left hidden after visiting a
  static page — UI state is now restored on every list render.
- Dead pagination branch removed (it had a `void 0` placeholder expression);
  pagination is hidden when there is genuinely one page.
- Breadcrumb links in `index.html` pointed at `href="#"` and went nowhere —
  they now carry `data-route` deep links.

### Cross-references that did not exist yet
- `watchListing(id)` was called by the Share button, the watch-list page and the
  listing options menu but was never defined — added.
- `renderList()` called `syncSearchTabs()` which lived inside `bindGlobal()`
  (out of scope) and threw `ReferenceError`, aborting the list render at boot on
  `/` and `/search`. Moved `TAB_CATS` + `syncSearchTabs()` to the boot scope.

### Interactive elements
- **Listing View Options (sort/mode/closest):** the options gear now opens a
  real modal that writes state (`sort`, `mode`, `page`) and the closest-first
  flag. Fixed a flip bug where re-applying with the pre-checked closest-first
  box toggled it OFF.
- **Search tabs** (Trucks / Dismantled / Components / Parts) select the search
  scope and drive the category filter; highlight stays in sync with state.
- **More button** (category nav) and **View All Categories** chip open a real
  "more" menu with deep links.
- **Share This** shares the current listing or page URL.
- **Save This Search** stores the search pattern in `localStorage` (`tp.savedSearches`)
  and confirms with a toast.
- **Quick Search** opens a modal (keyword / manufacturer / state) that applies
  real filters.
- **Applied-filters modal** (sidebar "View All Selected Options") lists every
  active filter with per-chip removal.
- **Currency button** -> financing page; **Buyer's Premium** link and **Language**
  button open honest explanation modals.
- **Closest-First** toggle is wired to geolocation with a permission path and
  honest failure message.
- Toasts were never styled — the toast element existed with no visible CSS.
- Every modal uses a shared `openModal`/`closeModal` (backdrop click, ✕,
  Escape, `body.modal-open` lock). Missing component CSS (modal, menus, info
  pages, stat tiles, dealer/brand grids, watch list, sitemap, forms, facets,
  toast) added at the end of `css/styles.css`.

### Auth (was: 501 stubs)
- `api/auth.php` rewritten as a real PHP + MariaDB backend:
  - `POST /api/auth/login`, `/register`, `/forgot-password`,
    `/reset-password`, `/logout` (JSON in/out).
  - Customer sessions in the `TPCUST` cookie (httponly, SameSite=Lax,
    `session_regenerate_id` on login) plus a readable `tp_session` marker cookie
    the client uses to show/hide the account bar.
  - `password_hash` / `password_verify`; lockout after 5 failed attempts for
    15 minutes; reset tokens stored hashed (sha256), single-use, 30-min expiry.
  - `forgot-password` never reveals whether an address exists (identical 200
    response) and writes the reset link to `.xampp-data/password-resets.log`
    (no mail service on this box).
  - Cross-origin POST rejection and non-browser-tolerant requests.
- `api/.htaccess` widened to route `reset-password` and `logout` into `auth.php`.
- `admin/inc/schema.sql` gains `users` and `password_resets` tables (applied to
  `truckpaper`).
- `js/auth.js`: `isAuthenticated()` reads the `tp_session` cookie, added
  `logout()` and `resetPassword()`.
- `js/router.js`: route + `urlFor` for `/reset-password?token=...`.
- `index.html`: account bar element + `#login-link` / `#register-link` IDs.
- `server.py`: `do_POST` 501 message points at the Apache stack.

### Fixes landed by the full click-through pass
- **Account bar was stale after login.** Login/register succeeded and navigated
  (SPA, no reload) but `renderAuthBar()` only ran once at boot, so the header
  kept showing Login/Register until a manual refresh. It now runs on every route
  change (login, register, back/forward), so the bar updates immediately.
- **Share button could stay silent.** With `navigator.share` present
  (`shareCurrent`), success produced no toast and the share dialog could hang
  headlessly. `shareCurrent()` was rewritten so every path guarantees feedback:
  Web Share success -> "Link shared"; hang/reject -> clipboard copy -> "Link
  copied" or the raw URL if the clipboard is unavailable/hangs.

### Follow-up static review (2026-09-29) — 15 findings, all fixed
- **1. Dot-path file disclosure.** Requests like `/.xampp-data/dbpass.txt`
  served the admin-only files (real credentials lived in `dbpass.txt` in this
  environment). Root `.htaccess` now adds `RewriteRule ^\. - [R=404,L]` (after
  the API pass-through) so anything starting with `.` returns 404. Verified with
  curl: `/.xampp-data/dbpass.txt` and `/.xampp-data/password-resets.log` -> 404;
  the site itself still 200s.
- **2. Watch-toggle click bubbled.** `e.stopPropagation()` added to the
  `.view-all` handler so toggling "Watch" on a card can't trigger a navigation.
- **3. Out-of-range page.** URL like `/search?page=999` pinned the headline to
  page 999 while the grid showed page 26. `setHeadline` is now called with the
  clamped page and `renderPagination` keeps the `.active` page in range.
- **4. Open redirect ownership.** `safeNext()` accepted attacker-owned absolute
  URLs and `/login` / `/register` / `/forgot-password` targets for its
  post-login bounce. Rewritten to only accept same-origin paths starting with
  `/`, rejecting scheme/authority forms and the auth pages.
- **5. Route detail layout.** `/listing/...` never renders the filter sidebar,
  so the CSS hid it (`display:none !important`) and collapsed the grid to a
  single column on the detail route.
- **6. Stale detail scroll state.** `currentListing` could leak between renders;
  it is now reset to `null` at the top of `renderList()`.
- **7. Rentals in "For Sale".** The default/For-Sale scope counted rentals
  (saleType `rent`) against the header. For-Sale now filters them out; the
  header label always uses the computed total (dataset: 729 listings, 28 rented,
  701 for sale).
- **8. "- Applied" filter tags were stale.** Tags came from boot-time state and
  went stale after any change. `renderFilters()` now computes them live from the
  current state on every re-render and preserves open filter panels across the
  rebuild.
- **9. About image stuck hidden.** A prior zero-result render left the about
  image `display:none`; the success branch now resets it.
- **10. Clear filters stopped at one panel.** The sidebar Clear and the
  applied-filters Clear All diverge; both now call a shared `resetAllState()`
  that clears keyword, category, dealers, specs, price ranges, and page.
- **11. Header keyword search leaked old filters.** The reset branch now clears
  mode/dealer/specs/ranges/pmin/pmax along with the keyword.
- **12. Login/register redirected the shipper mid-flow.** After a successful
  submit, the `.then` always called `R.navigate(...)`, so a user clicking "Save"
  from a static page was yanked to `/login`. The handlers now bail unless the
  form is still on the screen (connected + `route-auth`) and refresh the account
  bar on success.
- **13. Same-route history/back button churn.** Clicking a route you are already
  on pushed a new history entry, and popstate + hashchange double-fired the
  render. `navigate()` now uses `history.replaceState` for the current URL and
  `onRouteChange` dedupes.
- **14. Session marker cookie semantics.** `set_marker()` now sets the readable
  `tp_session` marker with the options-array signature (`SameSite=Lax`,
  httponly=false so JS can read it) while `TPCUST` stays httponly.
- **15. Reset expiry clock skew.** The reset token's expiry was computed in PHP
  while the check used SQL `NOW()` — if the two clocks disagreed, tokens could
  expire instantly. Both sides now use the SQL server clock
  (`DATE_ADD(NOW(), INTERVAL ' + TOKEN_TTL_SECS + ' SECOND)`).
- Minor: Escape now closes the account menu (a scoped keydown listener was added
  next to the existing outside-click close). Grep confirmed no double-escape
  (`reEsc`) leftover in `js/` or `admin/`.

## Adversarial bug hunt (2026-10-01) — 1 confirmed bug, fixed

An automated static review was run first and its output was **discarded**: every
one of its claims was checked against the code and none held. The reported "XSS"
was `h1.textContent` + `esc(c.label)` (text-only, never `innerHTML`); the
reported auth flaws (token expiry, `session_regenerate_id`, failed-attempt
reset) are all present as described; and `?page=999` was already clamped by
`Math.max(1, ...)` in `parseState` plus `Math.min(st.page, totalPages)` in
`renderPagination`. A static reviewer guessing at behavior is not evidence, so
the hunt was redone empirically with a 33-assertion browser suite.

**Confirmed and fixed — a bad listing link showed the whole inventory.**
`parseState()` downgraded `/listing/<id>` to `view: "list"` whenever the id was
not a positive number:

```js
if (!Number.isFinite(st.id) || st.id <= 0) { st.view = "list"; st.id = null; }
```

So only a well-formed id that happened to be missing reached the honest
not-found page. `/listing/abc`, `/listing/0` and `/listing/-1` instead dumped
the visitor onto a 260 KB full-inventory render — a stale or mistyped listing
URL silently became a browse page. The route now keeps `view: "detail"` and
only nulls the id, letting the existing `renderDetail()` not-found branch do its
job. Verified for `abc`, `0`, `-1`, a missing id and `999999999`: all five now
render the 243-char "We could not find that listing" page.

**Proven NOT to be bugs** (33/33 pass, zero runtime exceptions):
- **XSS** — 7 payloads (`<img onerror>`, `"><svg onload>`, `javascript:`,
  `<script>`) driven through `?q=`, the `/trucks/<category>` path and the
  `category`/`make` filter params. None executed; each renders as literal text.
  The raw marker appears in the serialized HTML, which is the correct result
  for escaped text.
- **Pagination** — `page=0`, `page=-5` and `page=abc` all clamp to page 1;
  `page=9999` clamps to the last page and still renders listings.
- **History** — SPA `back()` twice / `forward()` restore path *and* content.
- **Malformed input** — unknown category, no-match search, 9 garbage query
  params, empty search submit and a 600-character keyword all render honestly
  without throwing.
- **Idempotence** — triple-clicking Save This Search cannot corrupt
  `localStorage`; watch toggles are exact inverses (odd clicks = watched, even
  = not) with zero duplicate ids under `tp.watchlist`.
- **Auth** — duplicate registration returns the server's honest error and stays
  on `/register`; remember-me stores only the email, prefills the login form,
  and unchecking it clears the stored value.

Two of my own assertions were wrong at first and are worth recording: the watch
key is `tp.watchlist` (a first pass that read `tp.watch` "passed" vacuously),
and the account bar is `#account-bar` with a `hidden` attribute (a first pass
that looked for an `.account-bar` class reported a false failure). Neither was
an app bug.

## Subdomain (2026-10-01)

`http://truckpaper.test/` now serves the app. Apache runs from the
**project-local** config `/Users/macbook/Downloads/trucking 2/.xampp-data/httpd.conf`
(unprivileged, `Listen 80`, `DocumentRoot` = project dir) — not XAMPP's global
`httpd.conf`, which is why editing the global `httpd-vhosts.conf` would have
had no effect. Two vhosts were added there:

- `ServerName localhost` — declared **first** on purpose: once any vhost exists
  for a port, Apache serves every request on that port from a vhost, and the
  first block becomes the catch-all for unmatched `Host` headers. Keeping
  localhost first preserves the original behavior explicitly.
- `ServerName truckpaper.test` + `ServerAlias truckpaper.localhost`, same
  `DocumentRoot`, with `AllowOverride All` so the root `.htaccess` SPA rewrite
  and the dot-path 404 still apply inside the vhost.

The app uses only relative URLs and has no hardcoded host, so the subdomain
needed no code changes. Config was syntax-checked (`httpd -t` -> Syntax OK) and
Apache was restarted gracefully (SIGHUP) after a timestamped backup was written
to `.xampp-data/httpd.conf.bak-<date>`.

Verified on the subdomain: `/`, SPA deep links (`/search?q=…`, `/trucks/peterbilt`),
`/js/app.js`, the `index.html` fallback for unknown paths, `POST /api/auth/login`,
and `/.xampp-data/dbpass.txt` -> 404. `http://localhost/` is unchanged (200,
deep links, auth API, dot-path 404). A 10-assertion browser suite then confirmed
the app boots and login/logout work on a real non-`localhost` origin.

**To make `truckpaper.test` resolve outside a browser, one command is needed**
(it needs your password, so it was not run here):

```sh
echo "127.0.0.1 truckpaper.test" | sudo tee -a /etc/hosts
```

`http://truckpaper.localhost/` needs no hosts change at all — Chrome and
Firefox resolve `*.localhost` to `127.0.0.1` per RFC 6761. `.test` is reserved
by RFC 2606, so neither name can ever leak to the real internet. Note the
session cookie is scoped per host: signing in on `localhost` is independent of
`truckpaper.test`, which is correct behavior for two origins, not a bug.

## LAN access from other devices (2026-10-01)

No config change was required — Apache already listens on `*:80` (all
interfaces, not just loopback) and the macOS application firewall is **disabled**
(`socketfilterfw --getglobalstate` -> State = 0, block-all disabled, stealth off).
So the app was already reachable across the network; this section records the
addresses and what was verified.

Reachable origins on this machine (`en0`/Wi-Fi, `10.143.2.0/24`):

| URL | Works on | Notes |
| --- | --- | --- |
| `http://10.143.2.211/` | any device | the reliable, universal option |
| `http://MACBOOKs-MacBook-Air.local/` | iPhone/iPad/Mac | Bonjour name, no typing of an IP |
| `http://truckpaper.localhost/` | this Mac only | `*.localhost` = 127.0.0.1 |
| `http://truckpaper.test/` | this Mac only | needs the `/etc/hosts` line |

The mDNS hostname resolves to both `127.0.0.1` and `10.143.2.211`
(`dscacheutil -q host -a name MACBOOKs-MacBook-Air.local`), so it works from
other Apple devices without any setup. Android and Windows will not resolve a
`.local` name — use the IP there.

The two `truckpaper.*` names are loopback-only by design: `*.localhost` is
hardwired to 127.0.0.1 in browsers, and `truckpaper.test` only exists in this
Mac's `/etc/hosts`. They are conveniences for local work, **not** the addresses
to hand to another device.

Verified over the LAN address with curl: `/`, `/js/app.js`, SPA deep links
(`/search?q=peterbilt`, `/trucks/peterbilt`), `/login`, the `index.html`
fallback for unknown paths, and `POST /api/auth/login` all return 200 with the
real app shell; `/.xampp-data/dbpass.txt`, `/.env` and `/.htaccess` return 404.
A 10-assertion headless-Chrome suite then ran the SPA and the full auth
lifecycle against `http://10.143.2.211` — **10/10 pass, zero runtime
exceptions** — proving the grid renders, `TP_DATA.listings` = 729, the count
reads "1 - 28 of 701 Listings", login reveals `#account-bar` and logout hides
it, on an origin reached over `en0` rather than loopback. The same origin had
already passed on `truckpaper.localhost`, and the app hardcodes no host, so
there is nothing host-specific to break.

The admin CMS stays protected on the LAN: `/admin/listings.php` and
`/admin/dashboard.php` both 302 to `/admin/index.php?login=1`.

Caveats worth knowing:
- **The IP can move.** `10.143.2.211` is a DHCP lease; if the Mac reconnects to
  a different network or the lease changes, other devices get a dead URL. Ask
  the router for a DHCP reservation, or use the mDNS name on Apple devices.
- **Some networks isolate clients** (guest Wi-Fi, some corporate/campus
  networks). A device that cannot reach the IP at all is usually blocked by
  that, not by this app — `10.143.x.x` looks like a managed network.
- **This exposes the customer auth API to the LAN.** Anyone on the same Wi-Fi
  can reach `/api/auth/register`, `/login` and `/forgot-password` and attempt
  logins. Account lockout (5 failures / 15 min) still applies, and the
  cross-origin POST check still blocks drive-by posts from other websites, but
  a same-LAN device can post directly.
- **Password reset on a phone needs the Mac.** There is no mail service; the
  reset link is written to `.xampp-data/password-resets.log` on the server, so
  a reset started on a phone has to be finished by reading that file here.

## Public tunnel subdomain (2026-10-02)

A custom name that another device can resolve cannot come from `/etc/hosts`
(that is per-machine, and not editable on a phone), so this needed real DNS. A
Cloudflare **quick tunnel** gives a public HTTPS name:

```sh
./.xampp-data/tunnel.sh start     # prints the URL
./.xampp-data/tunnel.sh status    # is it up? edges? errors?
./.xampp-data/tunnel.sh stop
```

**The URL is random and changes on every restart.** Quick tunnels have no
uptime guarantee and no account behind them. Anything bookmarked 404s after a
restart; the current URL is also written to `.xampp-data/tunnel-url.txt`. A
stable URL requires a named tunnel on a real Cloudflare account plus a domain.

Implementation notes:
- `cloudflared` 2026.9.3 (arm64) is vendored at `.xampp-data/bin/cloudflared`;
  `sha256` of the tarball `587c2cfb1c230fe36c7fa7727da78be459dae028cabe8c001291999350f07095`.
  Upstream publishes no checksum file, so integrity rests on TLS to the official
  GitHub release plus a size/gzip/version match. Homebrew was unusable here —
  it hung on a stalled `packages.arm64_tahoe.jws.json` API call.
- The network throttles to ~2-5 KB/s per connection, so the 19 MB download was
  fetched as 8 parallel HTTP range chunks (~15x faster). Worth remembering here.
- **`--protocol http2`, not the default QUIC.** UDP/7844 is blocked on this
  network: QUIC stalled at a single edge, while TCP/7844 connects cleanly with
  zero errors. Only 1 of 4 edges registers either way, because the DNS lookup
  for `region2.v2.argotunnel.com` times out on this link — one edge serves
  traffic fine, with less redundancy if it drops.
- The first request right after `start` can return **530** while the edge
  registers; subsequent requests are 200. Not a bug in the app.

Verified through the public URL: `/`, `/js/app.js`, SPA deep links
(`/search?q=peterbilt`, `/trucks/peterbilt`), `POST /api/auth/login`, and
`/admin/dashboard.php` -> 302 to the admin login. A 10-assertion headless-Chrome
suite ran the SPA and the auth lifecycle against the public HTTPS origin —
**10/10 pass, zero runtime exceptions.**

Posture of the public endpoint, all checked:
- `/.xampp-data/dbpass.txt`, `/.xampp-data/password-resets.log`, `/.env` and
  `/.htaccess` -> 404 (three consecutive tries each; the DB password string
  appears nowhere in the homepage).
- `/admin/*` -> 302 to the admin login; the CMS itself is not readable without
  credentials.
- The customer auth API (`register`, `login`, `forgot-password`) **is** publicly
  reachable now, as it would be on any public site. Account lockout (5
  failures / 15 min) and the cross-origin POST check still apply.

## Performance: 2.9 MB uncompressed data bundle (2026-10-02)

Found while testing the tunnel: the page rendered but showed **zero listings**
over the public URL, while `curl` said 200. Cause was not the tunnel — it was
payload size. `js/data.js` inlines all 729 listings and is **3,007,575 bytes**,
and the root `.htaccess` marks `.js` as `Cache-Control: no-store`, so every
single page load re-downloads all of it. On the LAN nothing compressed it
(Cloudflare only compresses requests arriving through the tunnel), so a phone
had to pull 2.9 MB per page view.

Fixed by enabling compression in the project-local Apache config (`mod_deflate`
+ `mod_filter`, plus explicit `application/x-javascript` because XAMPP's
bundled `etc/mime.types` is old enough to still map `.js` to that legacy type —
without it the filter silently matched nothing):

| asset | before | gzipped | saved |
| --- | --- | --- | --- |
| `js/data.js` | 3,007,575 | 446,028 | -85% |
| `js/app.js` | 154,383 | 36,605 | -76% |
| `css/styles.css` | 44,887 | 8,941 | -80% |
| `index.html` | 19,441 | 5,746 | -70% |

Verified the gzipped payload still decodes to valid JS, and that home, deep
links, the secret 404 and the login API all still behave. After this, the
browser suite passes against the public URL with all 729 listings rendering.

**Still open:** the `no-store` header means that 446 KB is re-fetched on every
page load. Letting `js/*.js` be cached briefly would make repeat visits far
faster, but it was left alone deliberately — during active editing a cached
bundle means debugging a stale app. Worth revisiting before real-world use.

## Verified

- Auth (curl against Apache): register (201 + auto-login), login ok (session +
  marker cookie), login wrong (401, generic), forgot-password identical for
  known & unknown email + logged token, reset single-use and happy path, old
  password invalid after reset, logout clears the marker, cross-origin rejected,
  malformed/non-hex token rejected.
- Routes rendered headless with zero console errors: `/`, `/search?q=peterbilt`,
  `/trucks/peterbilt`, `/trucks/Freightliner/sleeper-cab`, `/listing/*`,
  `/login`, `/register`, `/forgot-password`, `/reset-password?token=...`,
  `/watch-list`, `/values`, `/market-reports`, `/dealers`, `/sell`, `/brands`,
  `/alerts`, `/sitemap`, `/financing`, `/shipping`, `/advertising`,
  `/hosted-websites`, `/email-signup`, `/returns`, `/legal`, `/want-to-buy`,
  `/subscriptions`, `/dealer-portal`, and home shows real counts
  ("1 - 28 of 729 Listings", peterbilt search "1 - 28 of 165 Listings").
- `node --check` passes on all four JS files; `php -l` passes on `auth.php`.
- **Full interactive click-through (headless Chrome over CDP) — 37/37 pass,
  zero console errors.** Covers: home render + real counts, search-tab scope
  (Components honestly returns "0 of 0" — the dataset has no components
  inventory), sort/closest options modal apply, keyword + quick search driving
  URL/state, applied-filters modal, watch-list add/remove, more-menu deep links,
  values + dealers render, dealer search filtering (282->16), listing detail,
  specs toggle (presence-aware; this listing has no hidden specs), share feedback
  toast, buyer's-premium/currency (presence-aware), register client validation,
  and the full auth lifecycle against PHP+MariaDB with a fresh account each run:
  register auto-login -> bad login shows the server's generic error and stays on
  `/login` -> good login navigates home and reveals the account bar -> account
  menu lists real options -> sign out hides it and brings Login/Register back.
  Driver: `/var/folders/63/.../opencode/tp-ct.mjs` (uses Node's built-in
  WebSocket + Chrome `--remote-debugging-port`; no dependencies).
- **Supplemental click-through (round 2) — 26/26 pass, zero console errors.**
  Extends coverage to the flows not exercised above: forgot-password submits
  successfully for a known account AND produces the identical generic success
  for an unknown address (non-enumerating); the reset link is written to
  `.xampp-data/password-resets.log` for the right account; the full
  `/reset-password?token=...` UI converts a new password (auth-ok shown, form
  hidden); replaying the same token and a bogus token are both rejected with an
  honest error; the old password fails after reset and the new one signs in;
  watch-list page renders a just-watched item (and clears it); Save This Search
  persists to `localStorage` with button feedback; View All Categories opens the
  more menu; closest-first shows the honest "Location access was not granted"
  toast; and /brands, /market-reports, /alerts, /financing, /sitemap, /shipping,
  /values, /dealers all render real content. Driver:
  `/var/folders/63/.../opencode/tp-ct2.mjs`.
- **Re-run after the 15 static-review fixes — both suites green again
  (37/37 + 26/26, zero console errors each).** The round-1 suite additionally
  proves `?page=999` clamps (headline and `.active` page both land on 26, range
  stays "1 - 26 of 701"); the round-2 suite now asserts the new behaviors:
  `/.xampp-data/...` returns 404 (Fix 1), a same-route click does not push
  duplicate history entries (Fix 13), the selected category shows "- Applied" in
  the sidebar immediately (Fix 8), and Clear All resets every dimension at once
  (Fix 10). One behavior change surfaced by the re-run: the round-2 driver
  registers a throwaway account per run and signs it out before the reset
  cycle, so login-token fixtures are never mutated and the client fixture stays
  untouched.
- **Adversarial bug hunt — 33/33 pass, zero runtime exceptions**
  (`tp-ct3.mjs`), run after the `parseState` listing-id fix. Proves the
  XSS/pagination/history/malformed-input/idempotence/auth claims listed above.
- **Re-run of the round-1 suite after the listing-id fix — still 37/37, zero
  console errors**, so the routing change caused no regression.
- **Subdomain smoke test — 10/10 pass** (`tp-sub.mjs`) on
  `http://truckpaper.localhost/`: app boots on a non-`localhost` origin, title
  and grid render, `TP_DATA.listings` = 729, results count reads
  "1 - 28 of 701 Listings", login reveals `#account-bar`, logout hides it, and
  there are no runtime exceptions.

## Files changed
- `js/app.js`, `js/router.js`, `js/auth.js`
- `js/data.js` (none — data source only)
- `index.html`, `css/styles.css`
- `api/auth.php`, `api/.htaccess`
- `.htaccess` (root — dot-path 404 on the whole site)
- `admin/inc/schema.sql`, `server.py`
- `.xampp-data/httpd.conf` (+ backups) — `localhost` and `truckpaper.test`
  vhosts, then gzip (`mod_deflate`)
- (+) `.xampp-data/bin/cloudflared`, `.xampp-data/tunnel.sh` (public tunnel)
- (+) `.xampp-data/tunnel-url.txt`, `.xampp-data/cloudflared.log` (runtime)
- (+) `.xampp-data/password-resets.log` (runtime output)

## Remaining gaps (out of scope, noted honestly)
- No email service — reset links are written to
  `.xampp-data/password-resets.log` in this environment.
- Watch-list items persist in this session's memory only (guests, no database
  per decisions).
- Saved searches, email alerts, and dealer portal are UI/state front-ends; a
  logged-in user's server-side persistence (favorites/alerts tables) is future
  work.
- The signed-in account bar was verified browser-level via a same-origin
  `tp_session` cookie (account bar appears, Login/Register links hide, account
  menu fans wired, sign-out clears the marker) and is now also exercised through
  the full interactive click-through (register/login/logout above).
- Search tabs for Dismantled / Components / Parts return "0 of 0" honestly —
  the seeded dataset contains only Sleeper Trucks (28) and Day Cab Trucks
  (701), no listings for those categories. Tab scope works; data is the gap.
- Screenshots are captured but not reviewed visually in this run; DOM-level
  assertions are the evidence used.

## How to test
- Apache visits: `http://localhost/`, `http://localhost/market-reports`,
  `http://localhost/watch-list`, `http://localhost/login`, etc.
- Subdomain: `http://truckpaper.localhost/` (works now) or
  `http://truckpaper.test/` (after the `/etc/hosts` line above).
- Other devices on the same Wi-Fi: `http://10.143.2.211/`, or
  `http://MACBOOKs-MacBook-Air.local/` from an iPhone/iPad/Mac. Re-check the IP
  with `ipconfig getifaddr en0` if it stops working.
- Anywhere on the internet: `./.xampp-data/tunnel.sh start` — works with no Wi-Fi
  at all. URL is random per restart.
- Compression is on, so a phone gets a ~446 KB data bundle instead of 2.9 MB.
- Auth flow: register -> sign out -> forgot password -> copy the link from
  `.xampp-data/password-resets.log` -> reset -> sign in.
- Sign-in for the seeded account: `test@example.com` / `NewPass456!`.
- Suites (Node 24 + headless Chrome over CDP, no dependencies):
  - `tp-ct.mjs` — full click-through, 37/37.
  - `tp-ct3.mjs` — adversarial bug hunt, 33/33.
  - `tp-sub.mjs` — remote-origin smoke test, 10/10 (takes an origin as argv,
    e.g. `node tp-sub.mjs http://10.143.2.211`).
  - all under `/var/folders/63/.../opencode/`.
  - `tp-ct2.mjs` (round 2, 26/26 on its last verified run) was overwritten in
    that scratch directory by a broken variant that times out; the green result
    stands from the earlier run, and `tp-ct3.mjs` now covers its auth/edge
    surface plus more.
- DB note: the customer table is `users` in the `truckpaper` DB, which runs on
  the project-local MariaDB instance (`~/.trucking-db`, **port 3307**, socket
  `~/.trucking-db/mysql.sock`) as user `tp_admin` — not XAMPP's port 3306. The
  session cookie is named `TPCUST` (unrelated to the table name).
- The suites register a throwaway account per run, so `users` has accumulated
  27 `@example.com` test rows next to the real `test@example.com`; delete them
  whenever you like.