<?php
/**
 * Verify a deployment before announcing its URL.
 *
 * Checks that the public dataset matches the database, that the account tables
 * are actually populated (the failure mode that makes a fresh deploy look fine
 * while nobody can sign in), that no localhost references leak into served HTML,
 * and that the auth endpoint is reachable and answering properly.
 *
 * Usage:
 *   php scripts/verify_deploy.php [baseUrl]
 *
 * baseUrl defaults to the local origin. Pass the public HTTPS origin to check
 * a real deployment. Exits non-zero if any hard requirement fails.
 */
declare(strict_types=1);

require __DIR__ . '/../admin/inc/bootstrap.php';

$base = rtrim($argv[1] ?? 'http://localhost', '/');
$isPublic = !preg_match('#^https?://(localhost|127\.0\.0\.1)(:\d+)?$#', $base);

$pass = 0;
$fail = 0;
$warn = 0;

function check(string $label, bool $ok, string $detail = '', bool $warning = false): void
{
    global $pass, $fail, $warn;
    if ($ok) {
        $pass++;
        echo "  PASS  {$label}" . ($detail !== '' ? "\n        {$detail}" : '') . "\n";
        return;
    }
    if ($warning) {
        $warn++;
        echo "  WARN  {$label}" . ($detail !== '' ? "\n        {$detail}" : '') . "\n";
        return;
    }
    $fail++;
    echo "  FAIL  {$label}" . ($detail !== '' ? "\n        {$detail}" : '') . "\n";
}

function http_get(string $url, bool $withBody = true): array
{
    $ctx = stream_context_create(['http' => [
        'timeout' => 20,
        'ignore_errors' => true,
        'follow_location' => 0,
    ]]);
    $body = @file_get_contents($url, false, $ctx);
    $status = 0;
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
            $status = (int) $m[1];
        }
    }
    return [$status, $withBody ? (string) $body : ''];
}

echo "\nTruckPaper deployment check — {$base}\n" . str_repeat('=', 72) . "\n\n";

/* ---------------------------------------------------------------- database */
echo "Database\n";

$pdo = db();
$tables = [];
foreach ($pdo->query('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()') as $r) {
    $tables[] = $r['table_name'];
}
check('connected to the database', true, TP_DB_NAME);

$required = ['listings', 'site_meta', 'users', 'admin_users', 'password_resets'];
$missing = array_values(array_diff($required, $tables));
check('all required tables exist', $missing === [], $missing ? 'missing: ' . implode(', ', $missing) : implode(', ', $required));

/* -------------------------------------------------------------- listings */
echo "\nListings\n";

/* The public dataset intentionally excludes generated demo rows, expired
 * inventory, and withdrawn listings. Compare against that same scope so a
 * healthy deployment is not reported as a mismatch merely because the admin
 * database still holds quarantined rows. */
$publicWhere = "status = 'published'
                  AND data_origin <> 'synthetic'
                  AND availability NOT IN ('expired','withdrawn')";
$dbCount = (int) $pdo->query("SELECT COUNT(*) FROM listings WHERE $publicWhere")->fetchColumn();
$dbTotal = (int) $pdo->query('SELECT COUNT(*) FROM listings')->fetchColumn();
$mirrorPath = TP_DATA_MIRROR;
$mirror = is_file($mirrorPath) ? json_decode((string) file_get_contents($mirrorPath), true) : null;
$mirrorCount = is_array($mirror) ? (int) ($mirror['totalCount'] ?? 0) : 0;
check('database has listings', $dbTotal > 0, "{$dbTotal} total, {$dbCount} public");
check('data/tp_data.json matches the public row count', $mirrorCount === $dbCount, "mirror={$mirrorCount} public={$dbCount}");

$public = TP_PUBLIC_DATA;
$advertised = 0;
if (is_file($public)) {
    $raw = (string) file_get_contents($public);
    if (preg_match('/window\.TP_DATA\s*=\s*(\{.*\})\s*;/s', $raw, $m)) {
        $decoded = json_decode($m[1], true);
        $advertised = (int) ($decoded['totalCount'] ?? 0);
    }
}
check('js/data.js is present and parseable', $advertised > 0, "advertises {$advertised}");
check('js/data.js agrees with the public database count', $advertised === $dbCount, "data.js={$advertised} public={$dbCount}");

/* Demo inventory must never leak into the served bundle even if the database
 * still holds those rows for admin review. */
$syntheticInPublic = 0;
if (isset($decoded) && is_array($decoded['listings'] ?? null)) {
    foreach ($decoded['listings'] as $l) {
        if (($l['dataOrigin'] ?? $l['data_origin'] ?? '') === 'synthetic') {
            $syntheticInPublic++;
        }
    }
}
check('no generated demo listings in js/data.js', $syntheticInPublic === 0, "{$syntheticInPublic} found");

/* RFC 2606 reserves .example/.test/.invalid/.localhost, so a seller link built
 * on one can never resolve. Shipping one hands the user a dead link for the
 * single thing they clicked. Checked in the database and in the generated
 * public file, because either one alone can go stale. */
$reservedTld = '/(?:^|\.)(?:example|test|invalid|localhost)$/i';
$dead = [];
foreach ($pdo->query('SELECT data FROM listings') as $r) {
    $d = json_decode((string) $r['data'], true);
    $host = strtolower((string) ($d['website'] ?? ''));
    $host = preg_replace('#^[a-z]+://(?:www\.)?#', '', $host);
    $host = rtrim(explode('/', $host)[0]);
    if ($host !== '' && preg_match($reservedTld, $host)) {
        $dead[] = (int) ($d['id'] ?? 0) . ' ' . $host;
    }
}
check('no reserved-TLD seller link in the database', $dead === [], count($dead) . ' found' . ($dead ? ' (' . $dead[0] . ')' : ''));

/* Same scan on the file the browser actually fetches: the database can be
 * clean while a stale js/data.js still serves the dead link. */
$deadPublic = [];
if (isset($decoded) && is_array($decoded['listings'] ?? null)) {
    foreach ($decoded['listings'] as $l) {
        $host = strtolower((string) ($l['website'] ?? ''));
        $host = preg_replace('#^[a-z]+://(?:www\.)?#', '', $host);
        $host = rtrim(explode('/', $host)[0]);
        if ($host !== '' && preg_match($reservedTld, $host)) {
            $deadPublic[] = (int) ($l['id'] ?? 0) . ' ' . $host;
        }
    }
}
check(
    'no reserved-TLD seller link in js/data.js',
    $deadPublic === [],
    count($deadPublic) . ' found' . ($deadPublic ? ' (' . $deadPublic[0] . ')' : '')
);

/* A truncated mirror is the failure that silently blanks the public site, so
 * check the two really line up rather than just comparing counts. */
if ($mirrorCount > 0) {
    $rows = $pdo->query("SELECT data FROM listings WHERE $publicWhere ORDER BY ord, id")->fetchAll(PDO::FETCH_COLUMN);
    $diffs = 0;
    foreach ($rows as $i => $blob) {
        $expected = json_decode((string) $blob, true);
        if (!is_array($expected)) {
            $diffs++;
            continue;
        }
        foreach ($expected as $k => $v) {
            if (($mirror['listings'][$i][$k] ?? null) !== $v) {
                $diffs++;
            }
        }
    }
    check('mirror matches stored rows field-for-field', $diffs === 0, "{$diffs} differing values");
}

/* --------------------------------------------------------------- accounts */
echo "\nAccounts\n";

$counts = [];
foreach (['users', 'admin_users'] as $t) {
    $counts[$t] = in_array($t, $tables, true) ? (int) $pdo->query("SELECT COUNT(*) FROM `{$t}`")->fetchColumn() : 0;
    check(
        "{$t} is populated",
        $counts[$t] > 0,
        "{$counts[$t]} row(s)" . ($counts[$t] === 0 ? '  <- nobody can sign in; run admin/inc/import_accounts.php' : '')
    );
}

$admins = $counts['admin_users'];
$resets = in_array('password_resets', $tables, true)
    ? (int) $pdo->query('SELECT COUNT(*) FROM password_resets WHERE used = 0 AND expires_at > NOW()')->fetchColumn()
    : 0;
echo "  INFO  outstanding password resets: {$resets}\n";

/* ------------------------------------------------------------------ serve */
echo "\nServed site\n";

[$status, $html] = http_get($base . '/');
check('home page responds 200', $status === 200, "HTTP {$status}");
check('home page is the real app', str_contains($html, 'window.TP_DATA') || str_contains($html, 'app.js'));

$leaks = [];
if (preg_match_all('#https?://(?:localhost|127\.0\.0\.1)(?::\d+)?[^"\'\s)]*#', $html, $mm)) {
    $leaks = array_values(array_unique($mm[0]));
}
check('no localhost references in served HTML', $leaks === [], $leaks ? implode(', ', array_slice($leaks, 0, 5)) : 'clean');

$sampleId = $pdo->query("SELECT id FROM listings WHERE $publicWhere ORDER BY id LIMIT 1")->fetchColumn();
$sampleRoute = $sampleId !== false ? '/listing/' . (int) $sampleId : '/search';
foreach (['/trucks/day-cab-trucks', $sampleRoute, '/dealers', '/login', '/contact', '/search?q=freightliner'] as $route) {
    [$s] = http_get($base . $route, false);
    check("route {$route}", $s === 200, "HTTP {$s}");
}

[$s] = http_get($base . '/manifest.webmanifest', false);
check('PWA manifest served', $s === 200, "HTTP {$s}");

[$s] = http_get($base . '/sw.js', false);
check('service worker served', $s === 200, "HTTP {$s}");

/* ------------------------------------------------------------------- auth */
echo "\nAuth\n";

/* The API is reached as /api/auth/<action> and rewritten to api/auth.php by
 * .htaccess. A healthy endpoint answers a POST with 400 for a body it cannot
 * accept — that proves the route resolves, PHP runs, and the database is
 * reachable. A 404 means the rewrite or the file is missing; a 500 means the
 * database connection is broken.
 *
 * Deliberately uses an address that does not exist, so probing a deployment
 * cannot trip the failed-attempt lockout on a real account. */
function http_post(string $url, string $json): array
{
    $ctx = stream_context_create(['http' => [
        'method'        => 'POST',
        'header'        => "Content-Type: application/json\r\n",
        'content'       => $json,
        'timeout'       => 20,
        'ignore_errors' => true,
    ]]);
    $body = @file_get_contents($url, false, $ctx);
    $status = 0;
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
            $status = (int) $m[1];
        }
    }
    return [$status, (string) $body];
}

foreach (['/api/auth/login', '/api/auth/register'] as $endpoint) {
    [$status, $body] = http_post(
        $base . $endpoint,
        json_encode(['email' => 'deploy-probe-no-such-account@example.invalid', 'password' => 'not-a-real-password'])
    );
    /* 400 = body rejected before lookup, 401 = credentials rejected. Either
     * proves the route resolved, PHP ran and the database answered. */
    $healthy = in_array($status, [400, 401], true) && str_contains($body, '"error"');
    check(
        "{$endpoint} is live and talking to the database",
        $healthy,
        "HTTP {$status} " . ($healthy ? $body : substr($body, 0, 120))
    );
}

if ($isPublic) {
    check('origin is HTTPS', str_starts_with($base, 'https://'), $base);
} else {
    check('origin is HTTPS', false, 'local origin — run this against the real URL', true);
}

/* Admin must not be reachable over HTTP. */
[$status] = http_get($base . '/admin/inc/config.php', false);
check('admin internals blocked over HTTP', $status === 404 || $status === 403, "HTTP {$status}");

[$status] = http_get($base . '/admin/inc/.env', false);
check('no dotfiles exposed', $status === 404 || $status === 403, "HTTP {$status}");

/* The account export is written into the project root, which is also the
 * document root, so without an .htaccess rule every bcrypt hash is
 * downloadable at /deploy/accounts.sql. That leak happened once; keep it
 * permanently guarded. */
foreach ([
    '/deploy/accounts.sql',
    '/admin/inc/schema.sql',
    '/.gitignore',
    '/.env',
    '/xampp-start.sh',
    '/server.py',
    '/docker/entrypoint.sh',
    '/docker/render-config.sh',
    '/scripts/upload_images_r2.py',
] as $probe) {
    [$status, $body] = http_get($base . $probe);
    $leaked = $status === 200 && (
        str_contains($body, '$2y$')
        || str_contains($body, 'password_hash')
        || str_contains($body, 'TP_DB_PASS')
    );
    check(
        "{$probe} is not served",
        !$leaked,
        $leaked ? 'LEAKS CONTENT — password hashes or credentials' : "HTTP {$status}"
    );
}

echo "\n" . str_repeat('=', 72) . "\n";
echo "{$pass} passed, {$warn} warning(s), {$fail} failed\n";
if ($fail > 0) {
    echo "\nNot ready to announce. Fix the failures above.\n";
}
echo "\n";
exit($fail > 0 ? 1 : 0);