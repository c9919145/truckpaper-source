<?php
declare(strict_types=1);

/**
 * Shared helpers for the JSON API (api/index.php).
 *
 * Included by api/index.php. Session policy: customer-account sessions run
 * under the TPCUST cookie (same one js/auth.js uses); admin sessions run under
 * the plain admin session bootstrapped by admin/inc/bootstrap.php. A single
 * request uses exactly one of them depending on the route, so the two never
 * collide.
 */

require_once __DIR__ . '/../admin/inc/config.php';
require_once __DIR__ . '/../admin/inc/migrations.php'; /* tp_slugify, tp_slug_taken */

const CUST_SESSION = 'TPCUST';

/* ------------------------------------------------------------------ */
/* DB                                                                  */
/* ------------------------------------------------------------------ */

/** PDO handle that does not start the admin session (unlike bootstrap's db()). */
function tp_db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $dsn = TP_DB_SOCKET !== ''
            ? 'mysql:unix_socket=' . TP_DB_SOCKET . ';dbname=' . TP_DB_NAME . ';charset=utf8mb4'
            : 'mysql:host=' . TP_DB_HOST . ';port=' . TP_DB_PORT
                . ';dbname=' . TP_DB_NAME . ';charset=utf8mb4';
        $pdo = new PDO($dsn, TP_DB_USER, TP_DB_PASS, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
    }
    return $pdo;
}

/* ------------------------------------------------------------------ */
/* HTTP plumbing                                                       */
/* ------------------------------------------------------------------ */

function tp_ip(): string
{
    /* TP_TRUST_PROXY=1 is required before X-Forwarded-For is honored, so
     * guessing at proxies is never done by default. */
    if (tp_env('TP_TRUST_PROXY', '') === '1') {
        $xff = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '';
        if ($xff !== '') {
            $parts = explode(',', $xff);
            $ip = trim($parts[0]);
            if (filter_var($ip, FILTER_VALIDATE_IP)) {
                return $ip;
            }
        }
    }
    return (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
}

/** Deployment sub-path ("" for a root install; "/truckpaper" under Pages-style
 * hosting). Everything before "/api" in the request URI is the base. */
function tp_base_path(): string
{
    static $base = null;
    if ($base === null) {
        $b = '';
        if (TP_SITE_URL !== '') {
            $p = parse_url(TP_SITE_URL, PHP_URL_PATH);
            $b = (string) ($p ?? '');
        } elseif (isset($_SERVER['REQUEST_URI'])) {
            $pos = strpos((string) $_SERVER['REQUEST_URI'], '/api');
            $b = $pos !== false ? substr((string) $_SERVER['REQUEST_URI'], 0, $pos) : '';
        }
        $base = rtrim($b, '/');
    }
    return $base;
}

function tp_json(mixed $payload, int $status = 200, array $headers = []): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    foreach ($headers as $k => $v) {
        header($k . ': ' . $v);
    }
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function tp_error(int $status, string $message, array $extra = []): never
{
    $body = ['error' => array_merge(['status' => $status, 'message' => $message], $extra)];
    tp_json($body, $status);
}

/** Reject cross-origin requests (other than harmless GET/HEAD reads). */
function tp_assert_same_origin(): void
{
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($origin === '') {
        return; /* same-origin fetch() sends no Origin for GET; mutation via form POST sends Referer */
    }
    $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
    $parts = parse_url($origin);
    $originHost = $parts['host'] ?? '';
    if ($parts['scheme'] !== 'https' && TP_SECURE_COOKIES) {
        /* In production (secure cookies) a plain-http Origin never matches. */
    }
    $originPort = isset($parts['port']) ? ':' . $parts['port'] : '';
    if ($originHost === '' || ltrim($originHost . $originPort, '.') !== ltrim($host ?? '', '.')) {
        tp_error(403, 'Cross-origin request rejected');
    }
}

/** Parse the request body as JSON, form-encoded, or multipart => assoc array. */
function tp_read_body(): array
{
    $ct = (string) ($_SERVER['CONTENT_TYPE'] ?? '');
    if (stripos($ct, 'application/json') !== false) {
        $raw = file_get_contents('php://input');
        $dec = json_decode((string) $raw, true);
        return is_array($dec) ? $dec : [];
    }
    if (stripos($ct, 'multipart/form-data') !== false) {
        return $_POST; /* files arrive via $_FILES */
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST' || $_SERVER['REQUEST_METHOD'] === 'PUT' || $_SERVER['REQUEST_METHOD'] === 'PATCH') {
        parse_str((string) file_get_contents('php://input'), $data);
        return is_array($data) ? $data : [];
    }
    return $_GET;
}

/* ------------------------------------------------------------------ */
/* Validation helpers                                                  */
/* ------------------------------------------------------------------ */

function tp_str(array $in, string $k, int $max, string $default = ''): string
{
    if (!is_array($in) || !array_key_exists($k, $in)) {
        return $default;
    }
    $v = (string) $in[$k];
    if ($v === '' && $default !== '') {
        return $default;
    }
    return mb_substr(trim($v), 0, $max);
}

function tp_text(array $in, string $k, int $max, string $default = ''): string
{
    $v = tp_str($in, $k, $max, $default);
    return preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $v) ?? $v;
}

function tp_int(array $in, string $k, int $min, int $max, int $default): int
{
    if (!is_array($in) || !array_key_exists($k, $in) || !is_numeric($in[$k])) {
        return $default;
    }
    $n = (int) $in[$k];
    return min($max, max($min, $n));
}

function tp_bool(array $in, string $k, bool $default = false): bool
{
    if (!is_array($in) || !array_key_exists($k, $in)) {
        return $default;
    }
    return in_array($in[$k], [1, '1', true, 'true', 'yes', 'on'], true);
}

function tp_valid_email(string $email): bool
{
    return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
}

function tp_require_fields(array $in, array $fields, string $label = 'Missing required field(s)'): void
{
    $missing = [];
    foreach ($fields as $f) {
        if (!isset($in[$f]) || (is_string($in[$f]) && trim($in[$f]) === '')) {
            $missing[] = $f;
        }
    }
    if ($missing) {
        tp_error(422, $label . ': ' . implode(', ', $missing), ['fields' => $missing]);
    }
}

/* ------------------------------------------------------------------ */
/* Rate limiting                                                       */
/* ------------------------------------------------------------------ */

/**
 * Enforce a fixed-window rate limit keyed by bucket + client IP. Throws 429
 * with a Retry-After header when the limit is hit.
 */
function tp_rate_limit(string $name, int $limit, int $seconds = 3600): void
{
    $db   = tp_db();
    $ip   = tp_ip();
    $now  = time();
    $win  = intdiv($now, $seconds) * $seconds;
    $bucket = substr(sha1($name . ':' . $ip), 0, 40);

    $db->beginTransaction();
    try {
        $st = $db->prepare('SELECT count_, window_start FROM rate_limits WHERE bucket = ?');
        $st->execute([$bucket]);
        $row = $st->fetch();
        if ($row && (int) $row['window_start'] === $win) {
            $count = (int) $row['count_'];
            if ($count >= $limit) {
                $retry = $win + $seconds - $now;
                $db->rollBack();
                tp_error(429, 'Too many requests; slow down and try again.', ['retryAfter' => $retry]);
            }
            $up = $db->prepare('UPDATE rate_limits SET count_ = count_ + 1 WHERE bucket = ?');
            $up->execute([$bucket]);
        } else {
            $up = $db->prepare('INSERT INTO rate_limits (bucket, window_start, count_) VALUES (?, ?, 1)
                                ON DUPLICATE KEY UPDATE window_start = VALUES(window_start), count_ = 1');
            $up->execute([$bucket, $win]);
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

/** Purge limit rows older than a day (call opportunistically). */
function tp_rate_limit_gc(): void
{
    try {
        tp_db()->exec('DELETE FROM rate_limits WHERE window_start < ' . (time() - 86400));
    } catch (Throwable $e) {
        /* non-fatal */
    }
}

/* ------------------------------------------------------------------ */
/* Logging + audit                                                     */
/* ------------------------------------------------------------------ */

function tp_log_error(string $route, string $message): void
{
    try {
        $st = tp_db()->prepare('INSERT INTO app_logs (level, route, message) VALUES (?, ?, ?)');
        $st->execute(['error', $route, mb_substr($message, 0, 2000)]);
    } catch (Throwable $e) {
        /* logging must never crash the request */
    }
}

function tp_audit(PDO $db, string $actorType, ?int $actorId, string $action, string $targetType = '', string $targetId = '', mixed $detail = null): void
{
    try {
        $st = $db->prepare('INSERT INTO audit_log (actor_type, actor_id, action, target_type, target_id, detail) VALUES (?, ?, ?, ?, ?, ?)');
        $st->execute([
            $actorType,
            $actorId,
            $action,
            $targetType,
            $targetId,
            $detail === null ? null : mb_substr(json_encode($detail, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 0, 6000),
        ]);
    } catch (Throwable $e) {
        /* non-fatal */
    }
}

/* ------------------------------------------------------------------ */
/* Sessions — customer (TPCUST) and seller                             */
/* ------------------------------------------------------------------ */

function tp_sess_start_cust(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        if (session_name() === CUST_SESSION) {
            return;
        }
        session_write_close();
    }
    session_name(CUST_SESSION);
    session_set_cookie_params([
        'httponly' => true,
        'samesite' => 'Lax',
        'path'     => '/',
        'secure'   => TP_SECURE_COOKIES,
    ]);
    session_start();
}

/** users.id of the TPCUST session, or null. js/auth.php stores $_SESSION['customer']. */
function tp_cust_user_id(): ?int
{
    tp_sess_start_cust();
    $id = $_SESSION['customer']['id'] ?? $_SESSION['user_id'] ?? null;
    return is_numeric($id) ? (int) $id : null;
}

/** Full users row for the current customer session. */
function tp_cust_user(): ?array
{
    $id = tp_cust_user_id();
    if ($id === null) {
        return null;
    }
    $st = tp_db()->prepare('SELECT * FROM users WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

/** The dealer row bound to the current seller account, if it exists and is approved. */
function tp_seller(): ?array
{
    $u = tp_cust_user();
    if ($u === null || ($u['role'] ?? '') !== 'seller') {
        return null;
    }
    $st = tp_db()->prepare('SELECT d.* FROM dealers d WHERE d.user_id = ? LIMIT 1');
    $st->execute([$u['id']]);
    return $st->fetch() ?: null;
}

function tp_require_customer(): array
{
    $u = tp_cust_user();
    if ($u === null) {
        tp_error(401, 'Sign in to continue', ['reason' => 'auth']);
    }
    return $u;
}

function tp_require_seller(): array
{
    $d = tp_seller();
    if ($d === null) {
        tp_error(403, 'Seller account required');
    }
    if (!$d['approved']) {
        tp_error(403, 'Seller account is pending approval');
    }
    return $d;
}

/* ------------------------------------------------------------------ */
/* Admin (bootstrap admin session; built after bootstrap is required)  */
/* ------------------------------------------------------------------ */

function tp_admin(): ?array
{
    return $_SESSION['admin'] ?? null;
}

function tp_require_admin(): array
{
    $a = tp_admin();
    if ($a === null) {
        tp_error(401, 'Administrator sign-in required', ['reason' => 'admin']);
    }
    return $a;
}

/* ------------------------------------------------------------------ */
/* Listing serialization                                               */
/* ------------------------------------------------------------------ */

/**
 * Public listing object: the canonical `listings.data` blob plus the server
 * authority fields (slug, status, seller, indexes). Admin detail calls get a
 * richer variant with the moderation + mirror columns via $admin.
 */
function tp_listing_out(array $row, bool $admin = false, ?PDO $db = null): ?array
{
    $dec = json_decode((string) ($row['data'] ?? 'null'), true);
    if (!is_array($dec)) {
        return null;
    }
    $db ??= tp_db();
    $out = $dec;
    $out['id']     = (int) $row['id'];
    $out['slug']   = (string) $row['slug'];
    $out['status'] = (string) $row['status'];
    $out['sellerId'] = $row['seller_id'] !== null ? (int) $row['seller_id'] : null;

    $sellerRow = null;
    if ($out['sellerId'] !== null) {
        $st = $db->prepare('SELECT id, name, slug, phone, website, email_contact, city, state, approved FROM dealers WHERE id = ?');
        $st->execute([$out['sellerId']]);
        $sellerRow = $st->fetch() ?: null;
    }
    $out['seller'] = $sellerRow ? [
        'id'        => (int) $sellerRow['id'],
        'name'      => $sellerRow['name'],
        'slug'      => $sellerRow['slug'],
        'phone'     => $sellerRow['phone'],
        'website'   => $sellerRow['website'],
        'email'     => $sellerRow['email_contact'],
        'city'      => $sellerRow['city'],
        'state'     => $sellerRow['state'],
        'approved'  => (bool) $sellerRow['approved'],
    ] : null;

    if ($admin) {
        $out['_admin'] = [
            'category'     => $row['category'],
            'manufacturer' => $row['manufacturer'],
            'model'        => $row['model'],
            'year'         => $row['year'],
            'price'        => $row['price'] !== null ? (float) $row['price'] : null,
            'condition'    => $row['condition_name'],
            'state'        => $row['state_name'],
            'location'     => $row['location'],
            'dealer'       => $row['dealer'],
            'vin'          => $row['vin'],
            'mileage'      => $row['mileage'] !== null ? (int) $row['mileage'] : null,
            'horsepower'   => $row['horsepower'] !== null ? (int) $row['horsepower'] : null,
            'hours'        => $row['hours'] !== null ? (int) $row['hours'] : null,
            'isAT'         => $row['isAT'] !== null ? (bool) $row['isAT'] : null,
            'isEF'         => $row['isEF'] !== null ? (bool) $row['isEF'] : null,
            'isFeatured'   => $row['isFeatured'] !== null ? (bool) $row['isFeatured'] : null,
            'isPremium'    => $row['isPremium'] !== null ? (bool) $row['isPremium'] : null,
            'is_sold'      => (bool) $row['is_sold'],
            'approved_at'  => $row['approved_at'],
            'reviewed_by'  => $row['reviewed_by'] !== null ? (int) $row['reviewed_by'] : null,
            'created_at'   => $row['created_at'],
            'updated_at'   => $row['updated_at'],
        ];
    }
    return $out;
}

/** Params accepted by the public listing search. */
function tp_listing_filters(array $q, ?array $sellerFilter = null): array
{
    $f = [];
    if (isset($q['q']) && trim((string) $q['q']) !== '') {
        $f['q'] = mb_substr(trim((string) $q['q']), 0, 120);
    }
    foreach (['category', 'year', 'condition', 'state', 'transmission', 'fuel_type', 'drive'] as $k) {
        if (isset($q[$k]) && trim((string) $q[$k]) !== '') {
            $f[$k] = mb_substr(trim((string) $q[$k]), 0, 120);
        }
    }
    if (isset($q['make']) && trim((string) $q['make']) !== '') {
        $f['make'] = mb_substr(trim((string) $q['make']), 0, 120);
    }
    if (isset($q['model']) && trim((string) $q['model']) !== '') {
        $f['model'] = mb_substr(trim((string) $q['model']), 0, 120);
    }
    foreach (['price_min', 'price_max'] as $k) {
        $v = (int) (isset($q[$k]) ? $q[$k] : 0);
        if ($v > 0) {
            $f[$k] = $v;
        }
    }
    foreach (['mileage_min', 'mileage_max', 'hp_min', 'hp_max', 'hours_min', 'hours_max'] as $k) {
        if (isset($q[$k]) && $q[$k] !== '' && is_numeric($q[$k])) {
            $f[$k] = (int) $q[$k];
        }
    }
    foreach (['featured', 'premium', 'at', 'ef', 'sold'] as $k) {
        if (isset($q[$k])) {
            $f[$k] = in_array((string) $q[$k], ['1', 'true', 'yes', 'on'], true) ? 1 : 0;
        }
    }
    if ($sellerFilter !== null) {
        $f['seller_id'] = $sellerFilter;
    }
    return $f;
}

/**
 * Run the listing query. Returns rows selected + total count + applied page
 * state. Filters/flags are bound as params (never interpolated).
 *
 * @return array{rows:array<int,array>,total:int,page:int,pageSize:int,filters:array,order:string}
 */
function tp_listings_query(array $f, int $page, int $pageSize, string $order = 'default'): array
{
    $db = tp_db();
    $where = ["l.status = 'published'"];
    $params = [];

    if (isset($f['q'])) {
        $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $f['q']) . '%';
        $where[] = "(l.title LIKE ? ESCAPE '\\\\'
                     OR l.manufacturer LIKE ? ESCAPE '\\\\'
                     OR l.model LIKE ? ESCAPE '\\\\'
                     OR l.dealer LIKE ? ESCAPE '\\\\'
                     OR l.location LIKE ? ESCAPE '\\\\')";
        $params[] = $like;
        $params[] = $like;
        $params[] = $like;
        $params[] = $like;
        $params[] = $like;
    }
    foreach (['category' => 'l.category', 'year' => 'l.year', 'condition' => 'l.condition_name',
              'state' => 'l.state_name', 'transmission' => 'l.transmission',
              'fuel_type' => 'l.fuel_type', 'drive' => 'l.drive'] as $k => $col) {
        if (isset($f[$k])) {
            $where[] = "$col = ?";
            $params[] = $f[$k];
        }
    }
    if (isset($f['make'])) {
        $where[] = 'l.manufacturer = ?';
        $params[] = $f['make'];
    }
    if (isset($f['model'])) {
        $where[] = 'l.model = ?';
        $params[] = $f['model'];
    }
    $numeric = [
        'price_min'   => ['l.price >= ?', 'price'],
        'price_max'   => ['l.price <= ?', 'price'],
        'mileage_min' => ['l.mileage >= ?', 'mileage'],
        'mileage_max' => ['l.mileage <= ?', 'mileage'],
        'hp_min'      => ['l.horsepower >= ?', 'horsepower'],
        'hp_max'      => ['l.horsepower <= ?', 'horsepower'],
        'hours_min'   => ['l.hours >= ?', 'hours'],
        'hours_max'   => ['l.hours <= ?', 'hours'],
    ];
    foreach ($numeric as $k => [$sql]) {
        if (isset($f[$k])) {
            $where[] = $sql;
            $params[] = $f[$k];
        }
    }
    foreach (['featured' => 'l.isFeatured', 'premium' => 'l.isPremium', 'at' => 'l.isAT', 'ef' => 'l.isEF'] as $k => $col) {
        if (isset($f[$k]) && $f[$k] === 1) {
            $where[] = "$col = 1";
        }
    }
    if (isset($f['sold']) && $f['sold'] === 1) {
        $where[] = 'l.is_sold = 1';
    }
    if (isset($f['seller_id'])) {
        $where[] = 'l.seller_id = ?';
        $params[] = $f['seller_id'];
    }

    $whereSql = implode(' AND ', $where);
    switch ($order) {
        case 'price_asc':
            $orderSql = 'l.price ASC, l.id ASC';
            break;
        case 'price_desc':
            $orderSql = 'l.price DESC, l.id ASC';
            break;
        case 'year_desc':
            $orderSql = 'l.year DESC, l.id ASC';
            break;
        case 'recent':
            $orderSql = 'l.created_at DESC, l.id DESC';
            break;
        case 'mileage_asc':
            $orderSql = 'l.mileage ASC, l.id ASC';
            break;
        case 'featured':
            $orderSql = 'l.isFeatured DESC, l.ord ASC, l.id ASC';
            break;
        default:
            $orderSql = 'l.ord ASC, l.id ASC';
    }

    $cnt  = $db->prepare("SELECT COUNT(*) FROM listings l WHERE $whereSql");
    $cnt->execute($params);
    $total = (int) $cnt->fetchColumn();

    $offset = max(0, ($page - 1) * $pageSize);
    $sel = $db->prepare("SELECT l.* FROM listings l WHERE $whereSql ORDER BY $orderSql LIMIT $pageSize OFFSET $offset");
    $sel->execute($params);
    return [
        'rows'     => $sel->fetchAll(),
        'total'    => $total,
        'page'     => $page,
        'pageSize' => $pageSize,
        'filters'  => $f,
        'order'    => $order,
    ];
}

/** Public catalog meta (categories/makes/models with counts + site_meta). */
function tp_meta(): array
{
    $db = tp_db();
    $cats = [];
    foreach ($db->query("SELECT category, COUNT(*) c FROM listings WHERE status='published' GROUP BY category ORDER BY c DESC") as $r) {
        $cats[] = ['name' => $r['category'], 'count' => (int) $r['c']];
    }
    $makes = [];
    foreach ($db->query("SELECT manufacturer name, COUNT(*) c FROM listings WHERE status='published' GROUP BY manufacturer ORDER BY c DESC") as $r) {
        $makes[] = ['name' => $r['name'], 'count' => (int) $r['c']];
    }
    $models = [];
    foreach ($db->query("SELECT manufacturer, model, COUNT(*) c FROM listings WHERE status='published' GROUP BY manufacturer, model ORDER BY c DESC") as $r) {
        $models[] = ['make' => $r['manufacturer'], 'model' => $r['model'], 'count' => (int) $r['c']];
    }
    $states = [];
    foreach ($db->query("SELECT state_name, COUNT(*) c FROM listings WHERE status='published' AND state_name<>'' GROUP BY state_name ORDER BY c DESC") as $r) {
        $states[] = ['name' => $r['state_name'], 'count' => (int) $r['c']];
    }
    return [
        'totalCount' => (int) $db->query("SELECT COUNT(*) FROM listings WHERE status='published'")->fetchColumn(),
        'categories' => $cats,
        'makes'      => $makes,
        'models'     => $models,
        'states'     => $states,
        'siteMeta'   => [
            'pageSize' => site_meta_value($db, 'pageSize', 28),
            'filters'  => site_meta_value($db, 'filters', []),
            'categoriesChips' => site_meta_value($db, 'categories', []),
        ],
    ];
}

function site_meta_value(PDO $db, string $k, mixed $default = null): mixed
{
    $st = $db->prepare('SELECT meta_value FROM site_meta WHERE meta_key = ?');
    $st->execute([$k]);
    $raw = $st->fetchColumn();
    if ($raw === false || $raw === null) {
        return $default;
    }
    $dec = json_decode((string) $raw, true);
    return $dec ?? $raw;
}