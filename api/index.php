<?php
declare(strict_types=1);

/**
 * JSON API front controller — /api/*
 *
 * Sits on Apache behind the api/.htaccess rewrite, and on the PHP built-in
 * server behind scripts/dev_router.php (same file, script gets every request).
 * Routes above /api/auth/* (js/auth.php) are untouched.
 *
 * Route groups:
 *   public   GET  /api/health /meta /listings /listings/{id|slug} /sellers
 *            POST /api/inquiries /reports
 *   customer GET/PUT /api/me, /api/me/favorites…        (TPCUST session)
 *   seller   GET/PUT /api/seller/…, /api/seller/listings (TPCUST, role=seller)
 *   admin    /api/admin/…                                 (admin session)
 *
 * Output is always JSON (except /api/sitemap.xml) with `{error:{...}}` shape
 * on failure. Errors are logged to app_logs for the admin "logs" screen.
 */

require_once __DIR__ . '/lib.php';

/* Split deployment (GitHub Pages front end + API on another host): headers and
 * preflight. No-op unless TP_CORS_ORIGINS lists the calling origin. */
tp_cors();

/* The API always answers with JSON — never a PHP HTML fatal. Uncaught
 * exceptions are logged to app_logs for the admin "logs" screen and reported
 * as an opaque 500 with a short reference, so no stack trace or path leaks. */
ini_set('display_errors', '0');
error_reporting(E_ALL);
set_exception_handler(static function (Throwable $e): void {
    $ref = substr(sha1(get_class($e) . $e->getMessage() . microtime(true)), 0, 8);
    tp_log_error('fatal', get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => ['status' => 500, 'message' => 'Internal server error', 'ref' => $ref]]);
    }
    exit;
});
set_error_handler(static function (int $no, string $str, string $file = '', int $line = 0): bool {
    if ($no & (E_WARNING | E_USER_WARNING | E_NOTICE | E_USER_NOTICE)) {
        tp_log_error('php', $str . ' @ ' . basename($file) . ':' . $line);
    }
    return false; /* fall through to PHP's normal handling (display is off) */
});

/* Reset an hour-old rate-limit table opportunistically (cheap, ~1 row/req
 * only on first hit per hour/IP/action). */
tp_rate_limit_gc();

/* ---------------------------------------------------------------- */
/* Path resolution                                                   */
/* ---------------------------------------------------------------- */

$uriPath = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?? '/';
$apiPos = strpos($uriPath, '/api');
$apiPath = $apiPos !== false ? substr($uriPath, $apiPos + 4) : $uriPath;
$apiPath = '/' . ltrim(trim((string) $apiPath, '/') ? strtok(trim((string) $apiPath), '?') : '', '/');
if ($apiPath === '/') {
    tp_json(['name' => 'TruckPaper API', 'version' => '1', 'endpoints' => [
        'GET /api/health', 'GET /api/meta', 'GET /api/catalog', 'GET /api/listings', 'GET /api/listings/{id|slug}',
        'GET /api/listings/{id}/related', 'GET /api/sellers', 'POST /api/inquiries',
        'POST /api/reports', 'GET /api/me', 'GET /api/me/favorites', 'PUT/DELETE /api/me/favorites/{id}',
        'GET|POST /api/seller/listings', 'PUT/DELETE /api/seller/listings/{id}',
        'GET /api/seller/inquiries', 'POST /api/seller/upload', 'GET /api/sitemap.xml',
        'GET /api/admin/{stats,listings,dealers,inquiries,reports,logs,categories,makes,models}',
    ]]);
}

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

/* Admin routes run on the admin session (bootstrap.php starts it). */
if (str_starts_with($apiPath, '/admin/') || $apiPath === '/admin') {
    require_once __DIR__ . '/../admin/inc/bootstrap.php';
}

/* ---------------------------------------------------------------- */
/* Router                                                             */
/* ---------------------------------------------------------------- */

try {
    $db = tp_db();
} catch (Throwable $e) {
    tp_log_error($apiPath, 'DB connect: ' . $e->getMessage());
    tp_error(503, 'Database unavailable');
}

/* Convenience: every handler is called with fn($db, $path, $m). Short names
 * below use $db directly since tp_db() is static anyway. We consistently
 * operate on $db so tests can swap in a throwaway handle via tp_use_db(). */

/* —— health —— */
if ($method === 'GET' && $apiPath === '/health') {
    $mem = function_exists('memory_get_usage') ? memory_get_usage(true) : 0;
    tp_json([
        'status'   => 'ok',
        'time'     => gmdate('c'),
        'db'       => tp_db()->query('SELECT 1')->fetchColumn(),
        'listings' => (int) tp_db()->query("SELECT COUNT(*) FROM listings
                                             WHERE status='published' AND data_origin <> 'synthetic'
                                               AND availability NOT IN ('expired','withdrawn')")->fetchColumn(),
        'version'  => '1',
    ]);
}

/* —— meta —— */
if ($method === 'GET' && $apiPath === '/meta') {
    tp_json(tp_meta());
}

/* —— catalog — the whole published dataset in exactly the shape the static
 * front-end bundle expects (window.TP_DATA). js/api.js swaps this in when the
 * API is reachable, so the SPA works against live data with no other change. */
if ($method === 'GET' && $apiPath === '/catalog') {
    $listings = [];
    /* Merge the provenance columns the same way regen_public_data() does. The
     * front end uses these to label legacy/unverified captures and to keep
     * demo rows out of the public marketplace. Selecting l.* here would be
     * fine for one row, but the catalog returns the whole dataset, so avoid a
     * per-listing seller lookup and keep this a single query. */
    foreach ($db->query("SELECT data, data_origin, source_name, source_url, source_authorized,
                                availability, imported_at, last_seen_at, expires_at
                          FROM listings
                          WHERE status = 'published'
                            AND data_origin <> 'synthetic'
                            AND availability NOT IN ('expired','withdrawn')
                          ORDER BY ord ASC, id ASC") as $row) {
        $dec = json_decode((string) $row['data'], true);
        if (!is_array($dec)) {
            continue;
        }
        $dec['dataOrigin']       = (string) $row['data_origin'];
        $dec['sourceName']       = (string) $row['source_name'];
        $dec['sourceUrl']        = (string) $row['source_url'];
        $dec['sourceAuthorized'] = (bool) $row['source_authorized'];
        $dec['availability']     = (string) $row['availability'];
        $dec['importedAt']       = $row['imported_at'];
        $dec['lastSeenAt']       = $row['last_seen_at'];
        $dec['expiresAt']        = $row['expires_at'];
        $dec['isDemo']           = ($dec['dataOrigin'] === 'synthetic');
        $listings[] = $dec;
    }
    $public = "status='published' AND data_origin <> 'synthetic' AND availability NOT IN ('expired','withdrawn')";
    tp_json([
        'totalCount'      => count($listings),
        'authorizedCount' => (int) $db->query("SELECT COUNT(*) FROM listings WHERE $public AND source_authorized = 1")->fetchColumn(),
        'targetCount'     => 5000,
        'pageSize'        => site_meta_value($db, 'pageSize', 28),
        'listings'        => $listings,
        'categories'      => site_meta_value($db, 'categories', []),
        'filters'         => site_meta_value($db, 'filters', []),
        'blogs'           => site_meta_value($db, 'blogs', []),
    ]);
}

/* —— listings search —— */
if ($method === 'GET' && $apiPath === '/listings') {
    $page = tp_int($_GET, 'page', 1, 100000, 1);
    $pageSize = tp_int($_GET, 'pageSize', 1, 100, 28);
    $order = (string) preg_replace('/[^a-z_]/', '', (string) ($_GET['sort'] ?? 'default'));
    if (!in_array($order, ['default', 'price_asc', 'price_desc', 'year_desc', 'year_asc', 'recent',
                           'updated', 'mileage_asc', 'mileage_desc', 'featured'], true)) {
        $order = 'default';
    }
    $f = tp_listing_filters($_GET);
    $res = tp_listings_query($f, $page, $pageSize, $order);
    tp_json([
        'totalCount'      => $res['total'],
        'page'            => $res['page'],
        'pageSize'        => $res['pageSize'],
        'order'           => $order,
        'filters'         => $f,
        'authorizedCount' => $res['authorizedCount'] ?? 0,
        'targetCount'     => $res['targetCount'] ?? 5000,
        'listings'        => array_values(array_filter(array_map(
            static fn ($r) => tp_listing_out($r, false, $db),
            $res['rows'],
        ))),
    ]);
}

/* —— featured / recent helper lists —— */
if ($method === 'GET' && $apiPath === '/listings/featured') {
    $res = tp_listings_query(tp_listing_filters(['featured' => 1]), 1, tp_int($_GET, 'pageSize', 1, 60, 14), 'featured');
    tp_json(['listings' => array_filter(array_map(static fn ($r) => tp_listing_out($r, false, $db), $res['rows']))]);
}
if ($method === 'GET' && $apiPath === '/listings/recent') {
    $res = tp_listings_query([], 1, tp_int($_GET, 'pageSize', 1, 60, 14), 'recent');
    tp_json(['listings' => array_filter(array_map(static fn ($r) => tp_listing_out($r, false, $db), $res['rows']))]);
}

/* —— listing detail (by id or slug) + related —— */
if ($method === 'GET' && preg_match('#^/listings/(\d+)/related$#', $apiPath, $mm)) {
    $st = $db->prepare("SELECT * FROM listings
                         WHERE id = ? AND status='published'
                           AND data_origin <> 'synthetic'
                           AND availability NOT IN ('expired','withdrawn')");
    $st->execute([(int) $mm[1]]);
    $cur = $st->fetch();
    if (!$cur) {
        tp_error(404, 'Listing not found');
    }
    $cat = $cur['category'];
    $mk  = $cur['manufacturer'];
    $md  = $cur['model'];
    $st = $db->prepare(
        "SELECT l.* FROM listings l
          WHERE l.status='published'
            AND l.data_origin <> 'synthetic'
            AND l.availability NOT IN ('expired','withdrawn')
            AND l.id <> ? AND (l.category = ? OR l.manufacturer = ? OR l.model = ?)
         ORDER BY (l.manufacturer = ?) + (l.model = ?) + (l.category = ?) DESC, l.ord ASC, l.id ASC LIMIT ?"
    );
    $st->execute([(int) $cur['id'], $cat, $mk, $md, $mk, $md, $cat, tp_int($_GET, 'pageSize', 1, 30, 8)]);
    tp_json(['listingId' => (int) $cur['id'], 'listings' => array_filter(array_map(static fn ($r) => tp_listing_out($r, false, $db), $st->fetchAll()))]);
}

if ($method === 'GET' && preg_match('#^/listings/([^/]+)$#', $apiPath, $mm)) {
    $key = $mm[1];
    $byId = preg_match('/^\d+$/', $key) === 1;
    $sql = $byId
        ? "SELECT * FROM listings WHERE id = ? AND status='published'
             AND data_origin <> 'synthetic' AND availability NOT IN ('expired','withdrawn')"
        : "SELECT * FROM listings WHERE slug = ? AND status='published'
             AND data_origin <> 'synthetic' AND availability NOT IN ('expired','withdrawn')";
    $st = $db->prepare($sql);
    $st->execute([$byId ? (int) $key : $key]);
    $row = $st->fetch();
    if (!$row) {
        tp_error(404, 'Listing not found');
    }
    tp_json(['listing' => tp_listing_out($row, false, $db)]);
}

/* —— sellers (dealers) —— */
if ($method === 'GET' && $apiPath === '/sellers') {
    $sql = 'SELECT d.id, d.name, d.slug, d.phone, d.website, d.email_contact email, d.logo,
                   d.city, d.state, d.featured,
                   (SELECT COUNT(*) FROM listings l
                     WHERE l.seller_id = d.id AND l.status = \'published\'
                       AND l.data_origin <> \'synthetic\'
                       AND l.availability NOT IN (\'expired\',\'withdrawn\')) listing_count
            FROM dealers d WHERE d.approved = 1
            ORDER BY d.featured DESC, d.name ASC';
    $st = $db->prepare($sql);
    $st->execute();
    $sellers = $st->fetchAll();
    tp_json(['sellers' => $sellers, 'totalCount' => count($sellers)]);
}

if ($method === 'GET' && preg_match('#^/sellers/([^/]+)$#', $apiPath, $mm)) {
    $key = $mm[1];
    $byId = preg_match('/^\d+$/', $key) === 1 && !str_starts_with($key, '0');
    $sql = $byId
        ? "SELECT d.id, d.name, d.slug, d.phone, d.website, d.email_contact email, d.logo, d.city, d.state, d.bio, d.featured
           FROM dealers d WHERE d.id = ? AND d.approved = 1"
        : "SELECT d.id, d.name, d.slug, d.phone, d.website, d.email_contact email, d.logo, d.city, d.state, d.bio, d.featured
           FROM dealers d WHERE d.slug = ? AND d.approved = 1";
    $st = $db->prepare($sql);
    $st->execute([$byId ? (int) $key : $key]);
    $seller = $st->fetch();
    if (!$seller) {
        tp_error(404, 'Seller not found');
    }
    $list = tp_listings_query(['seller_id' => (int) $seller['id']], tp_int($_GET, 'page', 1, 100000, 1), tp_int($_GET, 'pageSize', 1, 100, 28));
    tp_json(['seller' => $seller, 'listings' => array_filter(array_map(static fn ($r) => tp_listing_out($r, false, $db), $list['rows'])), 'totalCount' => $list['total']]);
}

/* —— sitemap.xml —— */
if ($method === 'GET' && $apiPath === '/sitemap.xml') {
    /* TP_SITE_URL wins; otherwise fall back to the request host + base path
     * (correct for dev and for any single-domain deployment). */
    $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
    $scheme = (TP_SECURE_COOKIES || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')) ? 'https' : 'http';
    if (TP_SITE_URL !== '') {
        $base = TP_SITE_URL;
    } elseif ($host !== '') {
        $base = $scheme . '://' . $host . tp_base_path();
    } else {
        tp_error(503, 'Cannot determine site URL for the sitemap');
    }
    $base = rtrim($base, '/');
    $urls = [$base . '/', $base . '/sellers', $base . '/login', $base . '/sell'];
    foreach (['', 'Semi-Trucks', 'Sleeper Trucks', 'Day Cabs', 'Class 8 Trucks', 'Commercial Trucks', 'Truck Tractors', 'Heavy Duty Trucks', 'Dump Trucks'] as $cat) {
        $urls[] = $base . '/trucks' . ($cat !== '' ? '/' . tp_slugify($cat) : '');
    }
    $rows = $db->query("SELECT id, updated FROM listings
                         WHERE status='published' AND data_origin <> 'synthetic'
                           AND availability NOT IN ('expired','withdrawn')");
    $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    $xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
    foreach ($urls as $u) {
        $xml .= "  <url><loc>" . htmlspecialchars($u, ENT_XML1) . "</loc><changefreq>weekly</changefreq></url>\n";
    }
    foreach ($rows as $r) {
        $iso = preg_replace('/^(\d{4})(\d{2})(\d{2}).*/', '$1-$2-$3', (string) $r['updated']);
        $xml .= '  <url><loc>' . $base . '/listing/' . (int) $r['id'] . '</loc>'
              . ($iso ? '<lastmod>' . $iso . '</lastmod>' : '')
              . "</url>\n";
    }
    $xml .= '</urlset>';
    header('Content-Type: application/xml; charset=utf-8');
    header('Cache-Control: max-age=3600');
    echo $xml;
    exit;
}

/* ================================================================ */
/* Public action endpoints                                           */
/* ================================================================ */

/* POST /inquiries — contact a dealer about a listing. Rate-limited. */
if ($method === 'POST' && $apiPath === '/inquiries') {
    tp_assert_same_origin();
    tp_rate_limit('inquiry', 10, 3600);
    $in = tp_read_body();
    tp_require_fields($in, ['listingId', 'name', 'email', 'message'], 'Please fill in every required field');
    $name    = tp_text($in, 'name', 120);
    $email   = mb_strtolower(tp_str($in, 'email', 191));
    $message = tp_text($in, 'message', 4000);
    if (!tp_valid_email($email)) {
        tp_error(422, 'Please enter a valid email address');
    }
    $listingId = (int) $in['listingId'];
    $st = $db->prepare("SELECT id, seller_id, dealer FROM listings WHERE id = ? AND status='published'");
    $st->execute([$listingId]);
    $listing = $st->fetch();
    if (!$listing) {
        tp_error(404, 'Listing not found');
    }
    $st = $db->prepare('INSERT INTO inquiries (listing_id, dealer_id, name, email, phone, message, ip_hash)
                        VALUES (?, ?, ?, ?, ?, ?, ?)');
    $st->execute([
        $listingId,
        $listing['seller_id'] !== null ? (int) $listing['seller_id'] : null,
        $name,
        $email,
        tp_text($in, 'phone', 64),
        $message,
        hash('sha256', tp_ip() . ':' . substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 64)),
    ]);
    /* Capture the row id before tp_audit() inserts its own row: lastInsertId()
     * always reflects the most recent INSERT, so calling it after the audit
     * returned the audit-log id instead of the new inquiry id. */
    $inquiryId = (int) $db->lastInsertId();
    tp_audit($db, 'system', null, 'inquiry.created', 'listing', (string) $listingId, ['listingId' => $listingId]);
    tp_json(['status' => 'ok', 'message' => 'Your request was sent to the seller.', 'id' => $inquiryId]);
}

/* POST /reports — flag a listing. Rate-limited. */
if ($method === 'POST' && $apiPath === '/reports') {
    tp_assert_same_origin();
    tp_rate_limit('report', 5, 3600);
    $in = tp_read_body();
    tp_require_fields($in, ['listingId', 'reason'], 'Report needs a listing and a reason');
    $listingId = (int) $in['listingId'];
    $st = $db->prepare('SELECT id FROM listings WHERE id = ? AND status = \'published\'');
    $st->execute([$listingId]);
    if (!$st->fetch()) {
        tp_error(404, 'Listing not found');
    }
    $reason = tp_str($in, 'reason', 120);
    if (!in_array($reason, ['inaccurate', 'photo', 'spam', 'price', 'sold', 'other'], true) && $reason !== '') {
        $reason = 'other';
    }
    $st = $db->prepare('INSERT INTO reports (listing_id, reporter_email, reason, detail, status) VALUES (?,?,?,?,?)');
    $st->execute([$listingId, mb_strtolower(tp_str($in, 'email', 191)), $reason, tp_text($in, 'detail', 2000), 'new']);
    $reportId = (int) $db->lastInsertId();
    tp_audit($db, 'system', null, 'report.created', 'listing', (string) $listingId, ['reason' => $reason]);
    tp_json(['status' => 'ok', 'message' => 'Thank you — our moderation team will review this listing.', 'id' => $reportId]);
}

/* ================================================================ */
/* Customer (TPCUST session) — profile + favorites                   */
/* ================================================================ */

if ($method === 'GET' && $apiPath === '/me') {
    $u = tp_require_customer();
    tp_json(['user' => ['id' => $u['id'], 'firstName' => $u['first_name'], 'lastName' => $u['last_name'], 'email' => $u['email'], 'role' => $u['role'], 'createdAt' => $u['created_at']]]);
}

if ($method === 'PUT' && $apiPath === '/me') {
    tp_assert_same_origin();
    $u = tp_require_customer();
    $in = tp_read_body();
    $first = tp_text($in, 'firstName', 64);
    $last  = tp_text($in, 'lastName', 64);
    if ($first !== '' || $last !== '') {
        $st = $db->prepare('UPDATE users SET first_name = ?, last_name = ? WHERE id = ?');
        $st->execute([$first !== '' ? $first : $u['first_name'], $last !== '' ? $last : $u['last_name'], $u['id']]);
    }
    if (isset($in['password']) && trim((string) $in['password']) !== '') {
        $pw = (string) $in['password'];
        if (mb_strlen($pw) < 8) {
            tp_error(422, 'New password must be at least 8 characters');
        }
        $st = $db->prepare('UPDATE users SET password_hash = ? WHERE id = ?');
        $st->execute([password_hash($pw, PASSWORD_DEFAULT), $u['id']]);
    }
    tp_json(['status' => 'ok', 'message' => 'Profile updated']);
}

if ($method === 'GET' && $apiPath === '/me/favorites') {
    $u = tp_require_customer();
    $st = $db->prepare(
        'SELECT l.* FROM favorites f JOIN listings l ON l.id = f.listing_id AND l.status = \'published\'
         WHERE f.user_id = ? ORDER BY f.created_at DESC'
    );
    $st->execute([$u['id']]);
    tp_json(['listings' => array_filter(array_map(static fn ($r) => tp_listing_out($r, false, $db), $st->fetchAll()))]);
}

if (($method === 'PUT' || $method === 'POST' || $method === 'DELETE') && preg_match('#^/me/favorites/(\d+)$#', $apiPath, $mm)) {
    tp_assert_same_origin();
    $u = tp_require_customer();
    $listingId = (int) $mm[1];
    $st = $db->prepare('SELECT id FROM listings WHERE id = ? AND status = \'published\'');
    $st->execute([$listingId]);
    if (!$st->fetch()) {
        tp_error(404, 'Listing not found');
    }
    if ($method === 'DELETE') {
        $st = $db->prepare('DELETE FROM favorites WHERE user_id = ? AND listing_id = ?');
        $st->execute([$u['id'], $listingId]);
        tp_json(['status' => 'ok', 'favorite' => false]);
    }
    $st = $db->prepare('INSERT IGNORE INTO favorites (user_id, listing_id) VALUES (?, ?)');
    $st->execute([$u['id'], $listingId]);
    tp_json(['status' => 'ok', 'favorite' => true, 'message' => 'Added to your watch list']);
}

/* ================================================================ */
/* Seller (TPCUST, role=seller) — profile, listings, inquiries, upload */
/* ================================================================ */

function tp_seller_from_request(PDO $db): array
{
    return tp_require_seller();
}

/* GET /seller/status — the signed-in account's seller state. Unlike /seller/me
 * this does NOT require an approved dealer, so the portal can tell an
 * applicant (and an unapproved seller) where they stand. */
if ($method === 'GET' && $apiPath === '/seller/status') {
    $u = tp_cust_user();
    if ($u === null) {
        tp_error(401, 'Sign in required');
    }
    $role = (string) ($u['role'] ?? 'customer');
    $seller = tp_seller();
    tp_json([
        'signedIn' => true,
        'role'     => $role,
        'isSeller' => $seller !== null,
        'approved' => $seller ? (bool) $seller['approved'] : false,
        'name'     => $seller['name'] ?? null,
        'seller'   => $seller ? [
            'id'       => (int) $seller['id'],
            'name'     => $seller['name'],
            'slug'     => $seller['slug'],
            'approved' => (bool) $seller['approved'],
        ] : null,
    ]);
}

/* POST /seller/apply — a signed-in customer applies to sell. Creates a dealer
 * in review (approved = 0) and grants the seller role; nothing is public until
 * an administrator approves. */
if ($method === 'POST' && $apiPath === '/seller/apply') {
    tp_assert_same_origin();
    $u = tp_require_customer();
    tp_rate_limit('seller_apply', 5, 3600);
    if (tp_seller() !== null) {
        tp_error(409, 'This account is already registered as a seller');
    }
    $in = tp_read_body();
    tp_require_fields($in, ['name'], 'Please provide your dealership or company name');
    $name = tp_text($in, 'name', 200);
    if ($name === '') {
        tp_error(422, 'Please provide your dealership or company name');
    }
    $slug = tp_slugify($name) ?: 'seller';
    $base = $slug;
    $n = 2;
    while (tp_slug_taken($db, $slug, 0, 'dealers')) {
        $slug = $base . '-' . $n;
        $n++;
    }
    $st = $db->prepare(
        'INSERT INTO dealers (user_id, name, slug, phone, website, email_contact, city, state, bio, approved)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0)'
    );
    $st->execute([
        (int) $u['id'], $name, $slug,
        tp_str($in, 'phone', 64),
        tp_str($in, 'website', 255),
        (string) $u['email'],
        tp_str($in, 'city', 120),
        tp_str($in, 'state', 60),
        tp_text($in, 'bio', 1000),
    ]);
    $dealerId = (int) $db->lastInsertId();
    $db->prepare("UPDATE users SET role = 'seller' WHERE id = ?")->execute([(int) $u['id']]);
    tp_audit($db, 'seller', (int) $u['id'], 'seller.applied', 'dealer', (string) $dealerId, ['name' => $name]);
    tp_json([
        'status'  => 'ok',
        'message' => 'Application received — an administrator will review it shortly.',
        'seller'  => ['id' => $dealerId, 'name' => $name, 'slug' => $slug, 'approved' => false],
    ]);
}

if ($method === 'GET' && $apiPath === '/seller/me') {
    $d = tp_seller_from_request($db);
    tp_json(['seller' => [
        'id'      => $d['id'],
        'name'    => $d['name'],
        'slug'    => $d['slug'],
        'phone'   => $d['phone'],
        'website' => $d['website'],
        'email'   => $d['email_contact'],
        'city'    => $d['city'],
        'state'   => $d['state'],
        'bio'     => $d['bio'],
        'featured' => (bool) $d['featured'],
        'approved' => (bool) $d['approved'],
    ]]);
}

if ($method === 'PUT' && $apiPath === '/seller/me') {
    tp_assert_same_origin();
    $d = tp_seller_from_request($db);
    $u = tp_cust_user();
    $in = tp_read_body();
    $phone = tp_str($in, 'phone', 64);
    $web   = tp_str($in, 'website', 255);
    $city  = tp_str($in, 'city', 120);
    $state = tp_str($in, 'state', 60);
    $bio   = tp_text($in, 'bio', 1000);
    $st = $db->prepare('UPDATE dealers SET phone = ?, website = ?, city = ?, state = ?, bio = ? WHERE id = ?');
    $st->execute([$phone, $web, $city, $state, $bio, $d['id']]);
    if ($u && isset($in['email']) && tp_valid_email((string) $in['email'])) {
        $st = $db->prepare('UPDATE dealers SET email_contact = ? WHERE id = ?');
        $st->execute([(string) $in['email'], $d['id']]);
    }
    tp_audit($db, 'seller', (int) $u['id'], 'seller.profile_updated', 'dealer', (string) $d['id']);
    tp_json(['status' => 'ok', 'message' => 'Profile updated']);
}

/* Build the listings.data blob for a seller listing from request fields. */
function tp_build_listing_blob(array $in, int $listingId, array $seller): array
{
    $year = tp_str($in, 'year', 10);
    $title = tp_text($in, 'title', 255);
    if ($title === '') {
        $title = trim(implode(' ', array_filter([$year, $in['manufacturer'] ?? '', $in['model'] ?? ''])));
        if ($title === '') {
            tp_error(422, 'A title is required');
        }
    }
    $specs = [];
    $map = [
        'Mileage' => 'mileage', 'Horsepower' => 'horsepower', 'Hours' => 'hours',
        'Engine' => 'engine', 'Transmission' => 'transmission', 'Fuel Type' => 'fuel_type',
        'Drive' => 'drive', 'Axle' => 'axle', 'Weight Rating' => 'weight_rating',
        'VIN' => 'vin',
    ];
    foreach ($map as $label => $key) {
        if (isset($in[$key]) && (string) $in[$key] !== '') {
            $val = (string) $in[$key];
            if ($key === 'mileage' && is_numeric($val)) {
                $val = number_format((float) $val) . ' mi';
            } elseif ($key === 'horsepower' && is_numeric($val)) {
                $val .= ' HP';
            }
            $specs[$label] = $val;
        }
    }
    $images = [];
    if (isset($in['images']) && is_array($in['images'])) {
        foreach ($in['images'] as $u) {
            $u = (string) $u;
            if (!tp_valid_image_url($u)) {
                continue;
            }
            $images[] = $u;
        }
    }
    $price = null;
    if (isset($in['price']) && $in['price'] !== '' && is_numeric($in['price'])) {
        $price = (float) $in['price'];
    }
    return [
        'id'          => $listingId,
        'title'       => $title,
        'category'    => tp_str($in, 'category', 120, 'Sleeper Trucks'),
        'manufacturer' => tp_str($in, 'manufacturer', 120),
        'model'       => tp_str($in, 'model', 120),
        'year'        => $year,
        'condition'   => tp_str($in, 'condition', 40, 'Used'),
        'price'       => $price,
        'currentBid'  => null,
        'currency'    => 'USD',
        'description' => tp_text($in, 'description', 4000),
        'dealer'      => $seller['name'],
        'phone'       => (string) ($in['phone'] ?? $seller['phone'] ?? ''),
        'website'     => (string) ($in['website'] ?? $seller['website'] ?? ''),
        'email'       => $seller['email_contact'] ?? '',
        'detailUrl'   => '/listing/' . $listingId,
        'updated'     => gmdate('Ymd\THis\Z'),
        'vin'         => tp_str($in, 'vin', 64),
        'location'    => tp_str($in, 'location', 200),
        'city'        => tp_str($in, 'city', 120),
        'state'       => tp_str($in, 'state', 60),
        'isAT'        => tp_bool($in, 'isAT') ? 1 : ($in['isAT'] ?? null),
        'isEF'        => tp_bool($in, 'isEF') ? 1 : ($in['isEF'] ?? null),
        'isFeatured'  => 0,
        'isPremium'   => 0,
        'isSold'      => tp_bool($in, 'isSold') ? 1 : 0,
        'specs'       => $specs,
        'images'      => $images,
        'imageCount'  => count($images),
        'lotNumber'   => null,
    ];
}

function tp_valid_image_url(string $url): bool
{
    if ($url === '') {
        return false;
    }
    if (str_starts_with($url, '/') || str_starts_with($url, './') || str_starts_with($url, 'assets/')) {
        return true;
    }
    $parts = parse_url($url);
    if (($parts['scheme'] ?? '') !== 'https' || !is_string($parts['host'] ?? null)) {
        return false;
    }
    $host = strtolower($parts['host']);
    if (in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
        return false; /* no SSRF: seller-supplied URLs may not target localhost */
    }
    return true;
}

/* Server-side mirror of the listed state from a seller blob (or admin edit). */
function tp_mirror_listing(PDO $db, int $listingId, array $blob): void
{
    $num = static function (mixed $v): ?int {
        if ($v === null || (is_string($v) && trim($v) === '')) {
            return null;
        }
        $n = (int) preg_replace('/[^0-9]/', '', (string) $v);
        return $n >= 0 ? $n : null;
    };
    $s = $blob['specs'] ?? [];
    $st = $db->prepare(
        'UPDATE listings SET title=?, category=?, manufacturer=?, model=?, year=?, price=?,
                condition_name=?, state_name=?, location=?, dealer=?, vin=?, isAT=?, isEF=?, isFeatured=?, isPremium=?, is_sold=?,
                mileage=?, horsepower=?, hours=?, engine=?, transmission=?, fuel_type=?, drive=?, axle=?, weight_rating=?, data=?
         WHERE id=?'
    );
    $price = isset($blob['price']) && $blob['price'] !== null ? (float) $blob['price'] : null;
    $st->execute([
        (string) ($blob['title'] ?? ''),
        (string) ($blob['category'] ?? 'Sleeper Trucks'),
        (string) ($blob['manufacturer'] ?? ''),
        (string) ($blob['model'] ?? ''),
        (string) ($blob['year'] ?? ''),
        $price,
        (string) ($blob['condition'] ?? 'Used'),
        (string) ($blob['state'] ?? ''),
        (string) ($blob['location'] ?? ''),
        (string) ($blob['dealer'] ?? ''),
        (string) ($blob['vin'] ?? ''),
        isset($blob['isAT']) && $blob['isAT'] !== null ? (int) $blob['isAT'] : null,
        isset($blob['isEF']) && $blob['isEF'] !== null ? (int) $blob['isEF'] : null,
        (int) ($blob['isFeatured'] ?? 0),
        (int) ($blob['isPremium'] ?? 0),
        (int) ($blob['isSold'] ?? 0),
        $num($s['Mileage'] ?? ($blob['mileage'] ?? null)),
        $num($s['Horsepower'] ?? ($blob['horsepower'] ?? null)),
        $num($s['Hours'] ?? ($blob['hours'] ?? null)),
        (string) ($s['Engine'] ?? $blob['engine'] ?? ''),
        (string) ($s['Transmission'] ?? $blob['transmission'] ?? ''),
        (string) ($s['Fuel Type'] ?? $blob['fuel_type'] ?? ''),
        (string) ($s['Drive'] ?? $blob['drive'] ?? ''),
        (string) ($s['Axle'] ?? $blob['axle'] ?? ''),
        (string) ($s['Weight Rating'] ?? $blob['weight_rating'] ?? ''),
        is_string($blob['data']) ? $blob['data'] : json_encode($blob, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        $listingId,
    ]);
    $st = $db->prepare('SELECT id FROM listing_images WHERE listing_id = ?');
    $st->execute([$listingId]);
    $existing = $st->fetchAll(PDO::FETCH_COLUMN);
    if ($existing) {
        $db->prepare('DELETE FROM listing_images WHERE listing_id = ?')->execute([$listingId]);
    }
    $images = $blob['images'] ?? [];
    if ($images) {
        $ins = $db->prepare('INSERT INTO listing_images (listing_id, url, source, position, is_main) VALUES (?, ?, ?, ?, ?)');
        foreach (array_values($images) as $i => $url) {
            if (!tp_valid_image_url((string) $url)) {
                continue;
            }
            $ins->execute([$listingId, (string) $url, 'remote', $i, $i === 0 ? 1 : 0]);
        }
    }
}

/* —— seller listings: list, create, update, delete —— */
if ($method === 'GET' && $apiPath === '/seller/listings') {
    $d = tp_seller_from_request($db);
    $st = $db->prepare('SELECT * FROM listings WHERE seller_id = ? ORDER BY ord ASC, id ASC');
    $st->execute([$d['id']]);
    tp_json(['listings' => array_map(static fn ($r) => tp_listing_out($r, true, $db), $st->fetchAll()), 'seller' => $d]);
}

if ($method === 'POST' && $apiPath === '/seller/listings') {
    tp_assert_same_origin();
    $d = tp_seller_from_request($db);
    $u = tp_cust_user();
    tp_rate_limit('seller_new_listing', 20, 3600);
    $in = tp_read_body();
    tp_require_fields($in, ['title'], 'A title is required');
    $genre = tp_str($in, 'category', 120, 'Sleeper Trucks');

    $st = $db->prepare('INSERT INTO listings (data, title, category, status, seller_id, ord, slug) VALUES (?, ?, ?, ?, ?, ?, ?)');
    $st->execute(['{}', '', $genre, 'pending', $d['id'], (int) $db->query('SELECT COALESCE(MAX(ord),0)+1 FROM listings')->fetchColumn(), 'placeholder-' . random_int(1000, 999999)]);
    $listingId = (int) $db->lastInsertId();
    $blob = tp_build_listing_blob($in, $listingId, $d);
    $slug = tp_slugify($blob['title']);
    if (tp_slug_taken($db, $slug, $listingId)) {
        $slug .= '-' . strtolower(substr(base_convert((string) $listingId, 10, 36), 0, 8));
    }
    $st = $db->prepare('UPDATE listings SET slug = ?, ord = ? WHERE id = ?');
    $st->execute([$slug, (int) $listingId, $listingId]);
    tp_mirror_listing($db, $listingId, $blob);
    tp_audit($db, 'seller', (int) $u['id'], 'listing.created', 'listing', (string) $listingId, ['status' => 'pending']);
    tp_json(['status' => 'ok', 'message' => 'Listing submitted — it will appear after moderation.', 'id' => $listingId, 'listing' => tp_listing_out(['id' => $listingId, 'data' => json_encode($blob, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'slug' => $slug, 'status' => 'pending', 'seller_id' => $d['id']], true, $db)]);
}

if (($method === 'PUT' || $method === 'DELETE') && preg_match('#^/seller/listings/(\d+)$#', $apiPath, $mm)) {
    tp_assert_same_origin();
    $d = tp_seller_from_request($db);
    $u = tp_cust_user();
    $listingId = (int) $mm[1];
    $st = $db->prepare('SELECT * FROM listings WHERE id = ? AND seller_id = ?');
    $st->execute([$listingId, $d['id']]);
    $cur = $st->fetch();
    if (!$cur) {
        tp_error(404, 'Listing not found');
    }
    if ($method === 'DELETE') {
        $st = $db->prepare("UPDATE listings SET status='deleted' WHERE id = ?");
        $st->execute([$listingId]);
        tp_audit($db, 'seller', (int) $u['id'], 'listing.deleted', 'listing', (string) $listingId);
        tp_json(['status' => 'ok', 'message' => 'Listing removed']);
    }
    $in = tp_read_body();
    $blob = tp_build_listing_blob($in, $listingId, $d);
    $blob['id'] = $listingId;
    $newSlug = tp_slugify($blob['title']);
    if (tp_slug_taken($db, $newSlug, $listingId)) {
        $newSlug .= '-' . strtolower(substr(base_convert((string) $listingId, 10, 36), 0, 8));
    }
    $st = $db->prepare("UPDATE listings SET slug = ?, status = 'pending' WHERE id = ?");
    $st->execute([$newSlug, $listingId]);
    tp_mirror_listing($db, $listingId, $blob);
    tp_audit($db, 'seller', (int) $u['id'], 'listing.updated', 'listing', (string) $listingId, ['status' => 'pending']);
    tp_json(['status' => 'ok', 'message' => 'Listing updated and resubmitted for review.', 'id' => $listingId]);
}

/* GET /seller/inquiries, PUT /seller/inquiries/{id} */
if ($method === 'GET' && $apiPath === '/seller/inquiries') {
    $d = tp_seller_from_request($db);
    $st = $db->prepare(
        'SELECT i.* FROM inquiries i WHERE i.dealer_id = ? ORDER BY i.created_at DESC, i.id DESC LIMIT 200'
    );
    $st->execute([$d['id']]);
    tp_json(['inquiries' => $st->fetchAll()]);
}

if ($method === 'PUT' && preg_match('#^/seller/inquiries/(\d+)$#', $apiPath, $mm)) {
    tp_assert_same_origin();
    $d = tp_seller_from_request($db);
    $u = tp_cust_user();
    $id = (int) $mm[1];
    $st = $db->prepare('SELECT id FROM inquiries WHERE id = ? AND dealer_id = ?');
    $st->execute([$id, $d['id']]);
    if (!$st->fetch()) {
        tp_error(404, 'Inquiry not found');
    }
    $status = tp_str(tp_read_body(), 'status', 20, 'read');
    if (!in_array($status, ['new', 'read', 'replied', 'archived'], true)) {
        tp_error(422, 'Invalid status');
    }
    $st = $db->prepare('UPDATE inquiries SET status = ? WHERE id = ?');
    $st->execute([$status, $id]);
    tp_audit($db, 'seller', (int) $u['id'], 'inquiry.updated', 'inquiry', (string) $id, ['status' => $status]);
    tp_json(['status' => 'ok', 'message' => 'Inquiry updated']);
}

/* POST /seller/upload — image file. Returns a site-relative URL. */
if ($method === 'POST' && $apiPath === '/seller/upload') {
    tp_assert_same_origin();
    tp_require_seller();
    tp_rate_limit('seller_upload', 40, 3600);
    if (empty($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
        tp_error(422, 'No file uploaded');
    }
    $f = $_FILES['file'];
    $maxBytes = 8 * 1024 * 1024;
    if ((int) $f['size'] > $maxBytes) {
        tp_error(422, 'Image must be 8 MB or smaller');
    }
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = (string) $finfo->file($f['tmp_name']);
    $allowed = [
        'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif',
    ];
    if (!isset($allowed[$mime])) {
        tp_error(422, 'Only JPG, PNG, WebP, and GIF images are allowed');
    }
    $dir = TP_PROJECT_DIR . '/assets/img/uploads/' . gmdate('Y/m');
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        tp_error(500, 'Upload storage unavailable');
    }
    $name = bin2hex(random_bytes(12)) . '.' . $allowed[$mime];
    if (!move_uploaded_file($f['tmp_name'], $dir . '/' . $name)) {
        tp_error(500, 'Could not store the image');
    }
    tp_json(['status' => 'ok', 'url' => '/assets/img/uploads/' . gmdate('Y/m') . '/' . $name]);
}

/* ================================================================ */
/* Admin — moderation, stats, catalog management                     */
/* ================================================================ */

function tp_admin_listing_row(PDO $db, int $id): ?array
{
    $st = $db->prepare('SELECT * FROM listings WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

/* GET /admin/stats */
if ($method === 'GET' && $apiPath === '/admin/stats') {
    tp_require_admin();
    $q = static function (string $sql) use ($db): int {
        return (int) $db->query($sql)->fetchColumn();
    };
    $recentNew = [];
    foreach ($db->query('SELECT DATE(created_at) d, COUNT(*) c FROM inquiries WHERE created_at >= DATE_SUB(NOW(), INTERVAL 14 DAY) GROUP BY d ORDER BY d ASC') as $r) {
        $recentNew[] = ['date' => $r['d'], 'count' => (int) $r['c']];
    }
    tp_json([
        'listings' => [
            'total'      => $q('SELECT COUNT(*) FROM listings'),
            'published'  => $q("SELECT COUNT(*) FROM listings WHERE status='published'"),
            'pending'    => $q("SELECT COUNT(*) FROM listings WHERE status='pending'"),
            'hidden'     => $q("SELECT COUNT(*) FROM listings WHERE status='hidden'"),
            'deleted'    => $q("SELECT COUNT(*) FROM listings WHERE status='deleted'"),
            'sold'       => $q('SELECT COUNT(*) FROM listings WHERE is_sold = 1'),
            'byCategory' => $db->query("SELECT category name, COUNT(*) count FROM listings GROUP BY category ORDER BY count DESC")->fetchAll(),
        ],
        'dealers'    => ['total' => $q('SELECT COUNT(*) FROM dealers'), 'approved' => $q('SELECT COUNT(*) FROM dealers WHERE approved = 1'), 'pending' => $q('SELECT COUNT(*) FROM dealers WHERE approved = 0')],
        'users'      => ['total' => $q('SELECT COUNT(*) FROM users'), 'sellers' => $q("SELECT COUNT(*) FROM users WHERE role='seller'")],
        'inquiries'  => ['total' => $q('SELECT COUNT(*) FROM inquiries'), 'new' => $q("SELECT COUNT(*) FROM inquiries WHERE status='new'")],
        'reports'    => ['total' => $q('SELECT COUNT(*) FROM reports'), 'new' => $q("SELECT COUNT(*) FROM reports WHERE status='new'")],
        'favorites'  => $q('SELECT COUNT(*) FROM favorites'),
        'recentInquiries' => $recentNew,
    ]);
}

/* GET /admin/listings */
if ($method === 'GET' && $apiPath === '/admin/listings') {
    tp_require_admin();
    $where = ['1=1'];
    $params = [];
    if (isset($_GET['status']) && in_array((string) $_GET['status'], ['published', 'pending', 'hidden', 'deleted'], true)) {
        $where[] = 'status = ?';
        $params[] = (string) $_GET['status'];
    }
    if (isset($_GET['q']) && trim((string) $_GET['q']) !== '') {
        $like = '%' . trim((string) $_GET['q']) . '%';
        $where[] = '(title LIKE ? OR manufacturer LIKE ? OR dealer LIKE ?)';
        $params[] = $like; $params[] = $like; $params[] = $like;
    }
    if (isset($_GET['sellerId']) && is_numeric($_GET['sellerId'])) {
        $where[] = 'seller_id = ?';
        $params[] = (int) $_GET['sellerId'];
    }
    $page = tp_int($_GET, 'page', 1, 100000, 1);
    $pageSize = tp_int($_GET, 'pageSize', 1, 200, 50);
    $sort = (string) ($_GET['sort'] ?? 'newest');
    $orderSql = $sort === 'oldest' ? 'id ASC' : ($sort === 'alpha' ? 'title ASC, id ASC' : 'id DESC');
    $cnt = $db->prepare('SELECT COUNT(*) FROM listings WHERE ' . implode(' AND ', $where));
    $cnt->execute($params);
    $total = (int) $cnt->fetchColumn();
    $st = $db->prepare('SELECT * FROM listings WHERE ' . implode(' AND ', $where) . ' ORDER BY ' . $orderSql . ' LIMIT ' . $pageSize . ' OFFSET ' . (($page - 1) * $pageSize));
    $st->execute($params);
    tp_json([
        'totalCount' => $total,
        'page'       => $page,
        'pageSize'   => $pageSize,
        'listings'   => array_map(static fn ($r) => tp_listing_out($r, true, $db), $st->fetchAll()),
    ]);
}

if ($method === 'GET' && preg_match('#^/admin/listings/(\d+)$#', $apiPath, $mm)) {
    tp_require_admin();
    $row = tp_admin_listing_row($db, (int) $mm[1]);
    if (!$row) {
        tp_error(404, 'Listing not found');
    }
    tp_json(['listing' => tp_listing_out($row, true, $db)]);
}

if ($method === 'PUT' && preg_match('#^/admin/listings/(\d+)$#', $apiPath, $mm)) {
    $admin = tp_require_admin();
    tp_assert_same_origin();
    $listingId = (int) $mm[1];
    $row = tp_admin_listing_row($db, $listingId);
    if (!$row) {
        tp_error(404, 'Listing not found');
    }
    $in = tp_read_body();
    $allowed = ['published', 'pending', 'hidden', 'deleted'];
    $flags = [];
    foreach (['isFeatured', 'isPremium', 'isAT', 'isEF', 'is_sold'] as $col) {
        if (array_key_exists($col, $in)) {
            $flags[$col] = tp_bool($in, $col) ? 1 : 0;
        }
    }
    $sets = [];
    $vals = [];
    if (isset($in['status']) && in_array((string) $in['status'], $allowed, true)) {
        $sets[] = 'status = ?';
        $vals[] = (string) $in['status'];
        if ((string) $in['status'] === 'published') {
            $sets[] = 'approved_at = NOW(), reviewed_by = ?';
            $vals[] = (int) $admin['id'];
        }
    }
    if (isset($in['title']) && trim((string) $in['title']) !== '') {
        $dec = json_decode((string) $row['data'], true) ?: [];
        $dec['title'] = tp_text($in, 'title', 255);
        $sets[] = 'title = ?, data = ?';
        $vals[] = $dec['title'];
        $vals[] = json_encode($dec, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
    foreach ($flags as $col => $v) {
        $sets[] = "`$col` = ?";
        $vals[] = $v;
    }
    if ($sets) {
        $vals[] = $listingId;
        $db->prepare('UPDATE listings SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($vals);
    }
    tp_audit($db, 'admin', (int) $admin['id'], 'listing.moderated', 'listing', (string) $listingId, ['input' => $in]);
    tp_json(['status' => 'ok', 'message' => 'Listing updated', 'listing' => tp_admin_listing_row($db, $listingId)]);
}

if ($method === 'DELETE' && preg_match('#^/admin/listings/(\d+)$#', $apiPath, $mm)) {
    $admin = tp_require_admin();
    tp_assert_same_origin();
    $listingId = (int) $mm[1];
    $db->prepare("UPDATE listings SET status='deleted' WHERE id = ?")->execute([$listingId]);
    tp_audit($db, 'admin', (int) $admin['id'], 'listing.deleted', 'listing', (string) $listingId);
    tp_json(['status' => 'ok', 'message' => 'Listing moved to deleted']);
}

/* Dealers management */
$dealers_cols = 'id, name, slug, phone, website, email_contact, logo, city, state, bio, featured, approved, created_at, user_id';
if ($method === 'GET' && $apiPath === '/admin/dealers') {
    tp_require_admin();
    $st = $db->query('SELECT ' . $dealers_cols . ', (SELECT COUNT(*) FROM listings l WHERE l.seller_id = d.id) listing_count FROM dealers d ORDER BY d.id DESC');
    tp_json(['dealers' => $st->fetchAll()]);
}
if ($method === 'PUT' && preg_match('#^/admin/dealers/(\d+)$#', $apiPath, $mm)) {
    $admin = tp_require_admin();
    tp_assert_same_origin();
    $id = (int) $mm[1];
    $in = tp_read_body();
    $cur = $db->prepare('SELECT * FROM dealers WHERE id = ?');
    $cur->execute([$id]);
    if (!$cur->fetch()) {
        tp_error(404, 'Dealer not found');
    }
    $sets = [];
    $vals = [];
    if (array_key_exists('approved', $in)) {
        $sets[] = 'approved = ?';
        $vals[] = tp_bool($in, 'approved') ? 1 : 0;
    }
    if (array_key_exists('featured', $in)) {
        $sets[] = 'featured = ?';
        $vals[] = tp_bool($in, 'featured') ? 1 : 0;
    }
    foreach (['name', 'phone', 'website', 'email_contact', 'city', 'state', 'bio', 'logo'] as $col) {
        if (array_key_exists($col, $in)) {
            $max = $col === 'bio' ? 1000 : 255;
            $sets[] = "`$col` = ?";
            $vals[] = mb_substr(trim((string) $in[$col]), 0, $max);
        }
    }
    if ($sets) {
        $vals[] = $id;
        $db->prepare('UPDATE dealers SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($vals);
    }
    tp_audit($db, 'admin', (int) $admin['id'], 'dealer.updated', 'dealer', (string) $id, ['input' => $in]);
    tp_json(['status' => 'ok', 'message' => 'Dealer updated']);
}

/* Inquiries admin view */
if ($method === 'GET' && $apiPath === '/admin/inquiries') {
    tp_require_admin();
    $status = isset($_GET['status']) && in_array((string) $_GET['status'], ['new', 'read', 'replied', 'archived'], true) ? (string) $_GET['status'] : '';
    $sql = 'SELECT i.*, l.title listing_title, l.dealer FROM inquiries i LEFT JOIN listings l ON l.id = i.listing_id';
    $params = [];
    if ($status !== '') {
        $sql .= ' WHERE i.status = ?';
        $params[] = $status;
    }
    $sql .= ' ORDER BY i.created_at DESC, i.id DESC LIMIT 500';
    $st = $db->prepare($sql);
    $st->execute($params);
    tp_json(['inquiries' => $st->fetchAll(), 'filter' => $status]);
}

/* Reports admin view + resolve */
if ($method === 'GET' && $apiPath === '/admin/reports') {
    tp_require_admin();
    $status = isset($_GET['status']) && in_array((string) $_GET['status'], ['new', 'reviewed', 'dismissed'], true) ? (string) $_GET['status'] : '';
    $sql = 'SELECT r.*, l.title listing_title, l.status listing_status FROM reports r LEFT JOIN listings l ON l.id = r.listing_id';
    $params = [];
    if ($status !== '') {
        $sql .= ' WHERE r.status = ?';
        $params[] = $status;
    }
    $sql .= ' ORDER BY r.created_at DESC, r.id DESC LIMIT 500';
    $st = $db->prepare($sql);
    $st->execute($params);
    tp_json(['reports' => $st->fetchAll(), 'filter' => $status]);
}
if ($method === 'PUT' && preg_match('#^/admin/reports/(\d+)$#', $apiPath, $mm)) {
    $admin = tp_require_admin();
    tp_assert_same_origin();
    $id = (int) $mm[1];
    $status = tp_str(tp_read_body(), 'status', 20, 'reviewed');
    if (!in_array($status, ['new', 'reviewed', 'dismissed'], true)) {
        tp_error(422, 'Invalid status');
    }
    $db->prepare('UPDATE reports SET status = ? WHERE id = ?')->execute([$status, $id]);
    tp_audit($db, 'admin', (int) $admin['id'], 'report.resolved', 'report', (string) $id, ['status' => $status]);
    tp_json(['status' => 'ok', 'message' => 'Report updated']);
}

/* Logs (application errors + integration status) */
if ($method === 'GET' && $apiPath === '/admin/logs') {
    tp_require_admin();
    $limit = tp_int($_GET, 'limit', 1, 500, 100);
    $st = $db->prepare('SELECT id, level, route, message, created_at FROM app_logs ORDER BY id DESC LIMIT ?');
    $st->execute([$limit]);
    tp_json(['logs' => $st->fetchAll()]);
}

/* Audit trail */
if ($method === 'GET' && $apiPath === '/admin/audit') {
    tp_require_admin();
    $limit = tp_int($_GET, 'limit', 1, 500, 100);
    $st = $db->prepare('SELECT id, actor_type, actor_id, action, target_type, target_id, detail, created_at FROM audit_log ORDER BY id DESC LIMIT ?');
    $st->execute([$limit]);
    tp_json(['events' => $st->fetchAll()]);
}

/* Taxonomy — categories / makes / models */
if ($method === 'GET' && $apiPath === '/admin/categories') {
    tp_require_admin();
    tp_json(['categories' => $db->query('SELECT * FROM categories ORDER BY ord ASC, name ASC')->fetchAll()]);
}
if (($method === 'POST' || $method === 'PUT') && preg_match('#^/admin/categories(?:/(\d+))?$#', $apiPath, $mm)) {
    $admin = tp_require_admin();
    tp_assert_same_origin();
    $id = isset($mm[1]) && $mm[1] !== '' ? (int) $mm[1] : null;
    $in = tp_read_body();
    tp_require_fields($in, ['name'], 'A name is required');
    $name = tp_text($in, 'name', 120);
    $slug = isset($in['slug']) && trim((string) $in['slug']) !== '' ? tp_slugify((string) $in['slug']) : tp_slugify($name);
    if (tp_slug_taken($db, $slug, $id, 'categories')) {
        tp_error(422, 'That slug is already in use');
    }
    if ($id === null) {
        $st = $db->prepare('INSERT INTO categories (slug, name, ord) VALUES (?, ?, ?)');
        $st->execute([$slug, $name, tp_int($in, 'ord', 0, 100000, 0)]);
        $id = (int) $db->lastInsertId();
        tp_audit($db, 'admin', (int) $admin['id'], 'category.created', 'category', (string) $id, ['name' => $name]);
    } else {
        $st = $db->prepare('UPDATE categories SET slug = ?, name = ?, ord = ? WHERE id = ?');
        $st->execute([$slug, $name, tp_int($in, 'ord', 0, 100000, 0), $id]);
        tp_audit($db, 'admin', (int) $admin['id'], 'category.updated', 'category', (string) $id, ['name' => $name]);
    }
    tp_json(['status' => 'ok', 'message' => 'Category saved', 'id' => $id]);
}
if ($method === 'DELETE' && preg_match('#^/admin/categories/(\d+)$#', $apiPath, $mm)) {
    $admin = tp_require_admin();
    tp_assert_same_origin();
    $db->prepare('DELETE FROM categories WHERE id = ?')->execute([(int) $mm[1]]);
    tp_audit($db, 'admin', (int) $admin['id'], 'category.deleted', 'category', $mm[1]);
    tp_json(['status' => 'ok', 'message' => 'Category deleted']);
}

if ($method === 'GET' && $apiPath === '/admin/makes') {
    tp_require_admin();
    tp_json(['makes' => $db->query('SELECT * FROM makes ORDER BY ord ASC, name ASC')->fetchAll()]);
}
if (($method === 'POST' || $method === 'PUT') && preg_match('#^/admin/makes(?:/(\d+))?$#', $apiPath, $mm)) {
    $admin = tp_require_admin();
    tp_assert_same_origin();
    $id = isset($mm[1]) && $mm[1] !== '' ? (int) $mm[1] : null;
    $in = tp_read_body();
    tp_require_fields($in, ['name'], 'A name is required');
    $name = tp_text($in, 'name', 120);
    $slug = isset($in['slug']) && trim((string) $in['slug']) !== '' ? tp_slugify((string) $in['slug']) : tp_slugify($name);
    if (tp_slug_taken($db, $slug, $id, 'makes')) {
        tp_error(422, 'That slug is already in use');
    }
    if ($id === null) {
        $st = $db->prepare('INSERT INTO makes (slug, name, ord) VALUES (?, ?, ?)');
        $st->execute([$slug, $name, tp_int($in, 'ord', 0, 100000, 0)]);
        $id = (int) $db->lastInsertId();
        tp_audit($db, 'admin', (int) $admin['id'], 'make.created', 'make', (string) $id, ['name' => $name]);
    } else {
        $st = $db->prepare('UPDATE makes SET slug = ?, name = ?, ord = ? WHERE id = ?');
        $st->execute([$slug, $name, tp_int($in, 'ord', 0, 100000, 0), $id]);
        tp_audit($db, 'admin', (int) $admin['id'], 'make.updated', 'make', (string) $id, ['name' => $name]);
    }
    tp_json(['status' => 'ok', 'message' => 'Make saved', 'id' => $id]);
}

if ($method === 'GET' && $apiPath === '/admin/models') {
    tp_require_admin();
    if (isset($_GET['makeId']) && is_numeric($_GET['makeId'])) {
        $st = $db->prepare('SELECT m.*, k.name make_name FROM models m JOIN makes k ON k.id = m.make_id WHERE m.make_id = ? ORDER BY m.ord ASC, m.name ASC');
        $st->execute([(int) $_GET['makeId']]);
    } else {
        $st = $db->query('SELECT m.*, k.name make_name FROM models m JOIN makes k ON k.id = m.make_id ORDER BY m.ord ASC, m.name ASC');
    }
    tp_json(['models' => $st->fetchAll()]);
}
if (($method === 'POST' || $method === 'PUT') && preg_match('#^/admin/models(?:/(\d+))?$#', $apiPath, $mm)) {
    $admin = tp_require_admin();
    tp_assert_same_origin();
    $id = isset($mm[1]) && $mm[1] !== '' ? (int) $mm[1] : null;
    $in = tp_read_body();
    tp_require_fields($in, ['name', 'makeId'], 'Model needs a name and a make');
    $check = $db->prepare('SELECT 1 FROM makes WHERE id = ?');
    $check->execute([(int) $in['makeId']]);
    if (!$check->fetch()) {
        tp_error(422, 'Unknown make');
    }
    $name = tp_text($in, 'name', 120);
    $st = $db->prepare('SELECT id FROM models WHERE make_id = ? AND name = ?' . ($id ? ' AND id <> ?' : ''));
    $args = [(int) $in['makeId'], $name];
    if ($id) {
        $args[] = $id;
    }
    $st->execute($args);
    if ($st->fetch()) {
        tp_error(422, 'That model already exists under this make');
    }
    if ($id === null) {
        $st = $db->prepare('INSERT INTO models (make_id, name, ord) VALUES (?, ?, ?)');
        $st->execute([(int) $in['makeId'], $name, tp_int($in, 'ord', 0, 100000, 0)]);
        $id = (int) $db->lastInsertId();
        tp_audit($db, 'admin', (int) $admin['id'], 'model.created', 'model', (string) $id, ['name' => $name]);
    } else {
        $st = $db->prepare('UPDATE models SET make_id = ?, name = ?, ord = ? WHERE id = ?');
        $st->execute([(int) $in['makeId'], $name, tp_int($in, 'ord', 0, 100000, 0), $id]);
        tp_audit($db, 'admin', (int) $admin['id'], 'model.updated', 'model', (string) $id, ['name' => $name]);
    }
    tp_json(['status' => 'ok', 'message' => 'Model saved', 'id' => $id]);
}

/* ---------------------------------------------------------------- */
/* No match                                                           */
/* ---------------------------------------------------------------- */

tp_log_error($apiPath, 'Route not found: ' . $method . ' ' . $apiPath);
tp_error(404, 'Not found', ['route' => $apiPath]);