<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_NONE) {
    /* Secure is derived from the request scheme (see config.php) so cookies
     * are flagged Secure in production but still work on local http. */
    session_set_cookie_params([
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => TP_SECURE_COOKIES,
    ]);
    session_start();
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        /* Local development talks to MariaDB over a unix socket; production
         * uses TCP. Both are declared in admin/inc/config.php. */
        $dsn = TP_DB_SOCKET !== ''
            ? 'mysql:unix_socket=' . TP_DB_SOCKET . ';dbname=' . TP_DB_NAME . ';charset=utf8mb4'
            : 'mysql:host=' . TP_DB_HOST . ';port=' . TP_DB_PORT
                . ';dbname=' . TP_DB_NAME . ';charset=utf8mb4';

        $pdo = new PDO(
            $dsn,
            TP_DB_USER,
            TP_DB_PASS,
            [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]
        );
    }
    return $pdo;
}

function e(mixed $v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
}

function current_admin(): ?array
{
    return $_SESSION['admin'] ?? null;
}

function require_login(): void
{
    if (current_admin() === null) {
        header('Location: ' . TP_ADMIN_URL . 'index.php?login=1');
        exit;
    }
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(24));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">';
}

function csrf_check(): void
{
    $in = $_POST['csrf'] ?? '';
    if (!is_string($in) || !hash_equals(csrf_token(), $in)) {
        http_response_code(403);
        exit('Invalid CSRF token.');
    }
}

function is_post(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
}

function flash_set(string $msg, string $kind = 'ok'): void
{
    $_SESSION['flash'] = ['msg' => $msg, 'kind' => $kind];
}

function flash_take(): ?array
{
    $f = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $f;
}

/** Record an administrator action in audit_log (non-fatal on failure). */
function admin_audit(PDO $db, string $action, string $targetType = '', string $targetId = '', mixed $detail = null): void
{
    try {
        $admin = current_admin();
        $st = $db->prepare(
            'INSERT INTO audit_log (actor_type, actor_id, action, target_type, target_id, detail)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $st->execute([
            'admin',
            is_array($admin) ? (int) ($admin['id'] ?? 0) : null,
            $action,
            $targetType,
            $targetId,
            $detail === null ? null : mb_substr(json_encode($detail, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 0, 6000),
        ]);
    } catch (Throwable $e) {
        /* auditing must never block the action itself */
    }
}

function listing_mirrors(array $l): array
{
    $bool = static fn ($v) => $v === null ? null : (($v ? 1 : 0));
    return [
        'title'          => (string) ($l['title'] ?? ''),
        'category'       => (string) ($l['category'] ?? ''),
        'manufacturer'   => (string) ($l['manufacturer'] ?? ''),
        'model'          => (string) ($l['model'] ?? ''),
        'year'           => (string) ($l['year'] ?? ''),
        'price'          => isset($l['price']) && is_numeric($l['price']) ? (float) $l['price'] : null,
        'condition_name' => (string) ($l['condition'] ?? ''),
        'state_name'     => (string) ($l['state'] ?? ''),
        'location'       => (string) ($l['location'] ?? ''),
        'dealer'         => (string) ($l['dealer'] ?? ''),
        'vin'            => (string) ($l['vin'] ?? ''),
        'updated'        => (string) ($l['updated'] ?? ''),
        'isAT'           => $bool($l['isAT'] ?? null),
        'isEF'           => $bool($l['isEF'] ?? null),
        'isFeatured'     => $bool($l['isFeatured'] ?? null),
        'isPremium'      => $bool($l['isPremium'] ?? null),
    ];
}

/**
 * Rebuild the public dataset from MySQL.
 *
 * Only published rows that are not generated demo inventory and are still
 * available are exported. Synthetic rows stay in the database for admin
 * auditing, but they must never be served as a dealer's real stock. Both
 * js/data.js (what the browser loads) and data/tp_data.json (the seed source)
 * are written from the same query so the two can never drift apart.
 *
 * Returns null on success or an error string on failure.
 */
function regen_public_data(PDO $db): ?string
{
    $meta = ['pageSize' => 28, 'categories' => [], 'filters' => [], 'blogs' => []];
    foreach (array_keys($meta) as $k) {
        $st = $db->prepare('SELECT meta_value FROM site_meta WHERE meta_key = ?');
        $st->execute([$k]);
        $raw = $st->fetchColumn();
        if ($raw !== false) {
            $dec = json_decode((string) $raw, true);
            if ($dec !== null) {
                $meta[$k] = $dec;
            }
        }
    }

    $listings = [];
    /* The static/Pages bundle bypasses the API, so it needs the same
     * provenance fields the API adds in tp_listing_out(). Without them the
     * front end cannot tell a legacy/unverified capture from an authorized
     * feed listing. */
    $sql = "SELECT data, data_origin, source_name, source_url, source_authorized,
                   availability, imported_at, last_seen_at, expires_at
             FROM listings
             WHERE status = 'published'
               AND data_origin <> 'synthetic'
               AND availability NOT IN ('expired', 'withdrawn')
             ORDER BY ord ASC, id ASC";
    foreach ($db->query($sql) as $row) {
        $dec = json_decode($row['data'], true);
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

    $payload = [
        'totalCount' => count($listings),
        'pageSize'   => $meta['pageSize'],
        'listings'   => $listings,
        'categories' => $meta['categories'],
        'filters'    => $meta['filters'],
        'blogs'      => $meta['blogs'],
    ];

    $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $out  = "// Generated by admin/inc/bootstrap.php - regen_public_data(). Do not edit by hand.\nwindow.TP_DATA = " . $json . ";\n";

    if (file_put_contents(TP_PUBLIC_DATA, $out, LOCK_EX) === false) {
        return 'Could not write ' . TP_PUBLIC_DATA;
    }

    /* The seed mirror is what admin/inc/seed.php loads on a fresh install.
     * Write the same public-only payload so a reseed cannot reintroduce demo
     * inventory or expired rows. */
    $mirror = TP_DATA_MIRROR;
    if (is_dir(dirname($mirror))
        && file_put_contents(
            $mirror,
            json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n",
            LOCK_EX
        ) === false
    ) {
        return 'Could not write ' . $mirror;
    }

    return null;
}

function site_meta(PDO $db, string $k): mixed
{
    $st = $db->prepare('SELECT meta_value FROM site_meta WHERE meta_key = ?');
    $st->execute([$k]);
    $raw = $st->fetchColumn();
    return $raw === false ? null : json_decode((string) $raw, true);
}

define('TP_ADMIN_URL', '/admin/');

/* ------------------------------------------------------------------ */
/* Shared page chrome                                                   */
/* ------------------------------------------------------------------ */

function admin_header(string $title, string $active = ''): void
{
    $admin   = current_admin();
    $nav     = [
        'dashboard' => ['Dashboard', 'dashboard.php'],
        'listings'  => ['Listings', 'listings.php'],
        'imports'   => ['Imports', 'imports.php'],
        'dealers'   => ['Dealers', 'dealers.php'],
        'reports'   => ['Reports', 'reports.php'],
        'audit'     => ['Audit', 'audit.php'],
        'new'       => ['+ New Listing', 'edit.php'],
    ];
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">';
    echo '<title>' . e($title) . ' · TruckPaper Admin</title>';
    echo '<style>' . admin_css() . '</style></head><body>';
    echo '<header class="topbar"><div class="wrap frow"><a class="brand" href="dashboard.php">TruckPaper <span>Admin</span></a>'
        . '<nav>';
    foreach ($nav as $key => [$label, $href]) {
        $cls = $key === $active ? 'active' : '';
        echo '<a class="' . $cls . '" href="' . e($href) . '">' . e($label) . '</a>';
    }
    echo '</nav><div class="spacer"></div>';
    if ($admin) {
        echo '<span class="who">' . e($admin['name']) . '</span>'
            . '<a class="golink" href="/" target="_blank">View site ↗</a>'
            . '<a class="btn-out" href="logout.php">Log out</a>';
    }
    echo '</div></header><main class="wrap">';
    $msg = flash_take();
    if ($msg) {
        echo '<div class="flash ' . e($msg['kind']) . '">' . e($msg['msg']) . '</div>';
    }
}

function admin_footer(): void
{
    echo '</main></body></html>';
}

function admin_css(): string
{
    return <<<CSS
*{box-sizing:border-box}
body{margin:0;font:14px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;background:#f3f4f6;color:#1f2937}
.wrap{max-width:1180px;margin:0 auto;padding:18px 20px 60px}
.frow{display:flex;align-items:center;gap:16px}
.spacer{flex:1}
.topbar{background:#111827;color:#fff}
.topbar .brand{font-weight:800;font-size:18px;color:#fff;text-decoration:none;letter-spacing:.2px}
.topbar .brand span{color:#e11d48}
.topbar nav{display:flex;gap:4px}
.topbar nav a{color:#cbd5e1;text-decoration:none;padding:6px 12px;border-radius:6px}
.topbar nav a:hover,.topbar nav a.active{background:#1f2937;color:#fff}
.who{color:#9ca3af;font-size:13px}
.golink{color:#67e8f9;text-decoration:none;font-size:13px}
.btn-out{color:#fca5a5;text-decoration:none;font-size:13px;border:1px solid #7f1d1d;padding:5px 10px;border-radius:6px}
h1{font-size:22px;margin:22px 0 6px}
h2{font-size:17px;margin:20px 0 8px}
.sub{color:#6b7280;margin:0 0 18px}
.card{background:#fff;border:1px solid #e5e7eb;border-radius:10px;padding:16px 18px;margin-bottom:16px}
.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:14px}
.stat{background:#fff;border:1px solid #e5e7eb;border-radius:10px;padding:14px 16px}
.stat .n{font-size:26px;font-weight:800;color:#111827}
.stat .l{color:#6b7280;font-size:12px;text-transform:uppercase;letter-spacing:.5px}
table.list{width:100%;border-collapse:collapse;background:#fff;border:1px solid #e5e7eb;border-radius:10px;overflow:hidden}
table.list th{background:#f9fafb;text-align:left;padding:9px 10px;font-size:12px;text-transform:uppercase;letter-spacing:.4px;color:#6b7280;border-bottom:1px solid #e5e7eb}
table.list td{padding:9px 10px;border-bottom:1px solid #f1f3f5;vertical-align:top}
table.list tr:last-child td{border-bottom:none}
table.list a{color:#1d4ed8;text-decoration:none}
table.list a:hover{text-decoration:underline}
.thumb{width:70px;height:48px;object-fit:cover;border-radius:6px;background:#e5e7eb;display:block}
.tag{display:inline-block;padding:2px 8px;border-radius:999px;font-size:11px;font-weight:600}
.tag.sale{background:#dbeafe;color:#1e40af}
.tag.auction{background:#fee2e2;color:#991b1b}
.tag.ef{background:#dcfce7;color:#166534}
.price{font-weight:700;white-space:nowrap}
.pager{display:flex;gap:6px;align-items:center;margin:16px 0}
.pager a,.pager span{color:#1d4ed8;text-decoration:none;padding:5px 10px;border:1px solid #d1d5db;border-radius:6px;background:#fff;font-size:13px}
.pager .cur{background:#111827;color:#fff;border-color:#111827}
.form-grid{display:grid;grid-template-columns:1fr 1fr;gap:14px}
@media(max-width:720px){.form-grid{grid-template-columns:1fr}}
.field{display:flex;flex-direction:column;gap:4px}
.field label{font-size:12px;font-weight:600;color:#374151}
.field input,.field select,.field textarea{border:1px solid #d1d5db;border-radius:6px;padding:8px 10px;font:inherit;background:#fff}
.field input:focus,.field select:focus,.field textarea:focus{outline:2px solid #2563eb;border-color:#2563eb}
.field textarea{font-family:ui-monospace,Menlo,monospace;font-size:12px;line-height:1.4}
.field.full{grid-column:1/-1}
.field .hint{color:#6b7280;font-size:11px}
.rowbtns{display:flex;gap:10px;margin-top:20px}
.btn{display:inline-block;background:#111827;color:#fff;border:none;border-radius:7px;padding:10px 18px;font-weight:600;cursor:pointer;text-decoration:none;font-size:14px}
.btn.small{padding:5px 11px;font-size:12px}
.btn.red{background:#dc2626}
.btn.ghost{background:#fff;color:#111827;border:1px solid #d1d5db}
.btn.danger{background:#fff;color:#dc2626;border:1px solid #fca5a5}
.btn.primary{background:#1d4ed8}
.tabs{display:flex;gap:6px;flex-wrap:wrap;margin:10px 0 14px}
.tab{display:inline-flex;align-items:center;gap:7px;padding:6px 12px;border:1px solid #d1d5db;border-radius:999px;background:#fff;color:#374151;text-decoration:none;font-size:13px}
.tab.on{background:#111827;border-color:#111827;color:#fff}
.tab .pill{background:#e5e7eb;color:#374151;border-radius:999px;padding:0 7px;font-size:11px;font-weight:600}
.tab.on .pill{background:#374151;color:#fff}
.status{display:inline-block;padding:2px 9px;border-radius:999px;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.3px}
.status-published{background:#dcfce7;color:#14532d}
.status-pending{background:#fef3c7;color:#92400e}
.status-rejected{background:#fee2e2;color:#7f1d1d}
.status-draft{background:#e5e7eb;color:#374151}
.status-deleted{background:#f3f4f6;color:#9ca3af}
.flash{border-radius:8px;padding:11px 14px;margin:14px 0;font-weight:500}
.flash.ok{background:#dcfce7;color:#14532d;border:1px solid #86efac}
.flash.err{background:#fee2e2;color:#7f1d1d;border:1px solid #fca5a5}
.flash.info{background:#dbeafe;color:#1e3a8a;border:1px solid #93c5fd}
.authcard{max-width:420px;margin:60px auto;background:#fff;border:1px solid #e5e7eb;border-radius:12px;padding:26px 28px}
.authcard h1{font-size:20px;margin-top:0}
.authcard .field{margin-bottom:14px}
.authcard .btn{width:100%}
.authnote{font-size:12px;color:#6b7280;text-align:center;margin-top:16px}
.authnote a{color:#1d4ed8}
.errline{color:#b91c1c;font-weight:600;margin:0 0 12px}
.okline{color:#15803d;font-weight:600;margin:0 0 12px}
CSS;
}