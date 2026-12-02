<?php
declare(strict_types=1);

/**
 * TruckPaper backend test harness.
 *
 *   php tests/run.php            run every suite
 *   php tests/run.php listings   run suites whose name matches a substring
 *
 * It is self-contained and non-destructive: a fresh throwaway database is
 * created (needs a DB user allowed to CREATE DATABASE — the local root socket
 * user qualifies), migrations are applied to it, fixtures are inserted, and a
 * PHP built-in server is launched against it. Your real database is never
 * touched. The throwaway database is dropped on exit.
 *
 * Suites:
 *   schema   migrations apply cleanly + idempotent
 *   public   health/meta/listings/search/detail/related/sellers/sitemap
 *   guard    validation, auth gates, cross-origin, JSON error shape
 *   customer register/login, profile, favorites
 *   seller   create listing, upload image, inquiries visibility
 *   admin    login, stats, moderation (approve → public), reports, audit, logs
 *   generator generate_listings.php --dry-run: deterministic, catalog-bound,
 *             and mints the slug/status columns the schema requires
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

error_reporting(E_ALL & ~E_DEPRECATED);

$filter = $argv[1] ?? '';

require __DIR__ . '/../admin/inc/config.php';
require __DIR__ . '/../admin/inc/migrations.php';
require __DIR__ . '/../admin/inc/importer.php';

/* ---------------------------------------------------------------- */
/* Harness plumbing                                                  */
/* ---------------------------------------------------------------- */

$PASS = 0;
$FAIL = 0;
$FAILURES = [];
$SKIPPED = [];

function section(string $name): void
{
    echo "\n\033[1m== $name ==\033[0m\n";
}

function check(string $name, bool $ok, string $detail = ''): void
{
    global $PASS, $FAIL, $FAILURES;
    if ($ok) {
        $PASS++;
        echo "  \033[32mPASS\033[0m $name\n";
    } else {
        $FAIL++;
        $FAILURES[] = $name . ($detail !== '' ? " — $detail" : '');
        echo "  \033[31mFAIL\033[0m $name" . ($detail !== '' ? " — $detail" : '') . "\n";
    }
}

function skip(string $name): void
{
    global $SKIPPED;
    $SKIPPED[] = $name;
    echo "  \033[33mSKIP\033[0m $name\n";
}

/** curl-backed HTTP client with an isolated cookie jar. */
final class Client
{
    private string $jar;

    public function __construct(public string $base, string $tag)
    {
        $this->jar = sys_get_temp_dir() . '/tp_test_' . $tag . '_' . getmypid() . '.jar';
        @unlink($this->jar);
    }

    /** @return array{status:int,body:mixed,raw:string,headers:array} */
    public function req(string $method, string $path, mixed $json = null, array $headers = []): array
    {
        $ch = curl_init($this->base . $path);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER         => true,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_COOKIEJAR      => $this->jar,
            CURLOPT_COOKIEFILE     => $this->jar,
            CURLOPT_TIMEOUT        => 20,
        ]);
        $hs = $headers;
        if ($json !== null) {
            $hs[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json));
        }
        if ($hs) {
            curl_setopt($ch, CURLOPT_HTTPHEADER, $hs);
        }
        $resp = curl_exec($ch);
        if ($resp === false) {
            $err = curl_error($ch);
            $ch = null; /* release handle so the cookie jar is flushed */
            return ['status' => 0, 'body' => null, 'raw' => $err, 'headers' => []];
        }
        $hlen = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $rawHeaders = substr((string) $resp, 0, $hlen);
        $rawBody = substr((string) $resp, $hlen);
        $dec = json_decode($rawBody, true);
        $ch = null; /* release handle so the cookie jar is flushed */
        return ['status' => $status, 'body' => $dec, 'raw' => $rawBody, 'headers' => explode("\r\n", $rawHeaders)];
    }

    public function get(string $p, array $h = []): array
    {
        return $this->req('GET', $p, null, $h);
    }
    public function post(string $p, mixed $j = null, array $h = []): array
    {
        return $this->req('POST', $p, $j, $h);
    }
    public function put(string $p, mixed $j = null, array $h = []): array
    {
        return $this->req('PUT', $p, $j, $h);
    }
    public function del(string $p, array $h = []): array
    {
        return $this->req('DELETE', $p, null, $h);
    }

    public function close(): void
    {
        @unlink($this->jar);
    }

    /** Path to the session cookie jar (for the admin CSRF round-trip). */
    public function jarPath(): string
    {
        return $this->jar;
    }
}

/* ---------------------------------------------------------------- */
/* Throwaway database                                                */
/* ---------------------------------------------------------------- */

$socket = TP_DB_SOCKET !== '' ? TP_DB_SOCKET : null;
$rootUser = getenv('TP_TEST_ROOT_USER') ?: 'root';
$rootPass = getenv('TP_TEST_ROOT_PASS') ?: '';
$testDb = 'truckpaper_test_' . bin2hex(random_bytes(4));

try {
    $root = $socket !== null
        ? new PDO("mysql:unix_socket=$socket;charset=utf8mb4", $rootUser, $rootPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION])
        : new PDO('mysql:host=' . TP_DB_HOST . ';port=' . TP_DB_PORT . ';charset=utf8mb4', $rootUser, $rootPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $root->exec("CREATE DATABASE `$testDb` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
} catch (Throwable $e) {
    fwrite(STDERR, "Testing needs a DB account allowed to CREATE DATABASE.\n"
        . "  socket: " . ($socket ?? '(tcp)') . "  user: $rootUser\n"
        . "  " . $e->getMessage() . "\n"
        . "  Override with TP_TEST_ROOT_USER / TP_TEST_ROOT_PASS.\n");
    exit(2);
}

$cleanup = function () use ($root, $testDb): void {
    if (getenv('TP_TEST_KEEP')) {
        fwrite(STDERR, "kept test db $testDb\n");
        return;
    }
    try {
        $root->exec("DROP DATABASE IF EXISTS `$testDb`");
    } catch (Throwable $e) {
    }
};
register_shutdown_function($cleanup);

$dsn = $socket !== null
    ? "mysql:unix_socket=$socket;dbname=$testDb;charset=utf8mb4"
    : 'mysql:host=' . TP_DB_HOST . ';port=' . TP_DB_PORT . ";dbname=$testDb;charset=utf8mb4";
$tdb = new PDO($dsn, $rootUser, $rootPass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);

/* ---------------------------------------------------------------- */
/* Migrations (schema suite)                                         */
/* ---------------------------------------------------------------- */

if ($filter === '' || str_contains('schema', $filter)) {
    section('schema');
    $first = tp_migrations()->apply($tdb);
    check('all migrations apply on a fresh DB', count($first['applied']) === count(tp_migrations()->ids()), implode(',', $first['applied']));
    $second = tp_migrations()->apply($tdb);
    check('migrations are idempotent (second run is a no-op)', $second['applied'] === []);
    $tables = $tdb->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    foreach (['listings', 'dealers', 'listing_images', 'inquiries', 'categories', 'makes', 'models', 'favorites', 'reports', 'audit_log', 'rate_limits', 'app_logs', 'users', 'admin_users'] as $t) {
        check("table exists: $t", in_array($t, $tables, true));
    }
}

/* ---------------------------------------------------------------- */
/* Fixtures                                                          */
/* ---------------------------------------------------------------- */

$now = gmdate('Ymd\THis\Z');
$listingRow = static function (int $id, array $over) use ($tdb, $now): void {
    $base = [
        'id' => $id, 'title' => "Test Truck $id", 'category' => 'Sleeper Trucks',
        'manufacturer' => 'Freightliner', 'model' => 'Cascadia', 'year' => '2021',
        'condition' => 'Used', 'price' => 75000, 'state' => 'Ohio', 'city' => 'Columbus',
        'location' => 'Columbus, Ohio', 'dealer' => 'Test Dealer', 'vin' => '1ABC' . $id,
        'updated' => $now, 'description' => 'A test listing.',
        'specs' => ['Mileage' => '120,000 mi', 'Horsepower' => '450 HP', 'Transmission' => 'Automatic', 'Engine' => 'Detroit DD15'],
        'images' => ['https://example.com/a.jpg', 'https://example.com/b.jpg'],
        'isFeatured' => 1, 'isPremium' => 0,
    ];
    $blob = array_merge($base, $over);
    $specs = $blob['specs'];
    $num = static fn ($v) => preg_replace('/[^0-9]/', '', (string) $v);
    $cols = [
        'id' => $id, 'ord' => $id % 1000, 'data' => json_encode($blob, JSON_UNESCAPED_SLASHES),
        'title' => $blob['title'], 'category' => $blob['category'], 'manufacturer' => $blob['manufacturer'],
        'model' => $blob['model'], 'year' => $blob['year'], 'price' => $blob['price'],
        'condition_name' => $blob['condition'], 'state_name' => $blob['state'], 'location' => $blob['location'],
        'dealer' => $blob['dealer'], 'vin' => $blob['vin'], 'updated' => $blob['updated'],
        'isAT' => null, 'isEF' => null, 'isFeatured' => $blob['isFeatured'], 'isPremium' => $blob['isPremium'],
        'slug' => tp_slugify($blob['title']) . '-' . $id, 'status' => $blob['status'] ?? 'published',
        'seller_id' => $blob['seller_id'] ?? null, 'mileage' => (int) $num($specs['Mileage'] ?? ''),
        'horsepower' => (int) $num($specs['Horsepower'] ?? ''), 'hours' => null,
        'engine' => $specs['Engine'] ?? '', 'transmission' => $specs['Transmission'] ?? '',
        'fuel_type' => '', 'drive' => '', 'axle' => '', 'weight_rating' => '', 'is_sold' => 0,
    ];
    $ph = [];
    $vals = [];
    foreach ($cols as $c => $v) {
        $ph[] = ':' . $c;
        $vals[':' . $c] = $v;
    }
    $st = $tdb->prepare(
        'INSERT INTO listings (' . implode(',', array_keys($cols)) . ', approved_at) VALUES (' . implode(',', $ph) . ', NOW())'
    );
    $st->execute($vals);
    if (!empty($blob['images'])) {
        $im = $tdb->prepare('INSERT INTO listing_images (listing_id, url, source, position, is_main) VALUES (?,?,?,?,?)');
        foreach ($blob['images'] as $i => $u) {
            $im->execute([$id, $u, 'remote', $i, $i === 0 ? 1 : 0]);
        }
    }
};

$adminPass = 'test-password-123';
$tdb->prepare('INSERT INTO admin_users (id, username, name, email, password_hash) VALUES (1,?,?,?,?)')
    ->execute(['testadmin', 'Test Admin', 'admin@example.com', password_hash($adminPass, PASSWORD_DEFAULT)]);

$custPass = 'buyer-password-123';
$tdb->prepare('INSERT INTO users (id, first_name, last_name, email, password_hash, role) VALUES (802,?,?,?,?,?)')
    ->execute(['Casey', 'Buyer', 'casey@example.com', password_hash($custPass, PASSWORD_DEFAULT), 'customer']);

$sellPass = 'seller-password-123';
$tdb->prepare('INSERT INTO users (id, first_name, last_name, email, password_hash, role) VALUES (801,?,?,?,?,?)')
    ->execute(['Sam', 'Seller', 'sam@example.com', password_hash($sellPass, PASSWORD_DEFAULT), 'seller']);
$tdb->prepare('INSERT INTO dealers (id, user_id, name, slug, phone, website, email_contact, city, state, approved, featured) VALUES (701, 801,?,?,?,?,?,?,?,1,1)')
    ->execute(['Test Dealer', 'test-dealer', '555-0100', 'https://dealer.example.com', 'sales@dealer.example.com', 'Columbus', 'Ohio']);

$applicantPass = 'applicant-password-123';
$tdb->prepare('INSERT INTO users (id, first_name, last_name, email, password_hash, role) VALUES (803,?,?,?,?,?)')
    ->execute(['Avery', 'Applicant', 'applicant@example.com', password_hash($applicantPass, PASSWORD_DEFAULT), 'customer']);

$listingRow(900001, ['seller_id' => 701, 'dealer' => 'Test Dealer']);
$listingRow(900002, ['title' => 'Test Peterbilt 579', 'manufacturer' => 'Peterbilt', 'model' => '579', 'price' => 50000, 'description' => 'Unique phrase: platinum service history.', 'specs' => ['Mileage' => '300,000 mi', 'Horsepower' => '500 HP']]);
$listingRow(900003, ['title' => 'Pending Kenworth T680', 'manufacturer' => 'Kenworth', 'model' => 'T680', 'status' => 'pending', 'seller_id' => 701]);

/* ---------------------------------------------------------------- */
/* Launch the API server                                             */
/* ---------------------------------------------------------------- */

$port = 8100 + random_int(1, 400);
$base = "http://127.0.0.1:$port";
$env = getenv();
$env['TP_DB_NAME'] = $testDb;
$env['TP_DB_USER'] = $rootUser;
if ($socket !== null) {
    $env['TP_DB_SOCKET'] = $socket;
}
$env['TP_SECURE_COOKIES'] = '0';
unset($env['TP_SITE_URL']);
/* tp_env() treats '' as unset, so an empty password must be delivered through
 * the password-file indirection rather than TP_DB_PASS. */
$passFile = tempnam(sys_get_temp_dir(), 'tppass');
file_put_contents($passFile, $rootPass);
$env['TP_DB_PASSWORD_FILE'] = $passFile;
unset($env['TP_DB_PASS']);
register_shutdown_function(static function () use ($passFile): void {
    @unlink($passFile);
});

/* Admin moderation regenerates the static bundle; keep it off the committed
 * js/data.js by pointing the output at a scratch file. */
$publicDataFile = tempnam(sys_get_temp_dir(), 'tpdata');
$env['TP_PUBLIC_DATA'] = $publicDataFile;
/* Same protection for the seed mirror: regen writes both files, and the test
 * database must never replace the committed data/tp_data.json. */
$mirrorDataFile = tempnam(sys_get_temp_dir(), 'tpmirror');
$env['TP_DATA_MIRROR'] = $mirrorDataFile;
register_shutdown_function(static function () use ($publicDataFile, $mirrorDataFile): void {
    @unlink($publicDataFile);
    @unlink($mirrorDataFile);
});

$descriptors = [0 => ['pipe', 'r'], 1 => ['file', sys_get_temp_dir() . '/tp_test_server.log', 'a'], 2 => ['file', sys_get_temp_dir() . '/tp_test_server.log', 'a']];
$proc = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", __DIR__ . '/../scripts/dev_router.php'], $descriptors, $pipes, dirname(__DIR__), $env);
if (!is_resource($proc)) {
    fwrite(STDERR, "Could not start the test server.\n");
    exit(2);
}
register_shutdown_function(function () use ($proc): void {
    proc_terminate($proc, 9);
    proc_close($proc);
});

/* Wait for readiness. */
$ready = false;
$anon = new Client($base, 'anon');
for ($i = 0; $i < 50; $i++) {
    $r = $anon->get('/api/health');
    if ($r['status'] === 200) {
        $ready = true;
        break;
    }
    usleep(200000);
}
if (!$ready) {
    fwrite(STDERR, "API did not become ready; see " . sys_get_temp_dir() . "/tp_test_server.log\n");
    exit(2);
}

/* ---------------------------------------------------------------- */
/* public                                                            */
/* ---------------------------------------------------------------- */

if ($filter === '' || str_contains('public', $filter)) {
    section('public');
    $r = $anon->get('/api/health');
    check('GET /health → 200 ok', $r['status'] === 200 && ($r['body']['status'] ?? '') === 'ok');
    check('health reports the fixture listing count (2 published)', ($r['body']['listings'] ?? 0) === 2, 'got ' . ($r['body']['listings'] ?? '?'));

    $r = $anon->get('/api/meta');
    check('GET /meta → 200', $r['status'] === 200);
    check('meta totalCount = 2 (pending excluded)', ($r['body']['totalCount'] ?? 0) === 2);
    $cats = array_column($r['body']['categories'] ?? [], 'name');
    check('meta categories include Sleeper Trucks', in_array('Sleeper Trucks', $cats, true));

    $r = $anon->get('/api/listings');
    check('GET /listings → totalCount = 2 (pending excluded)', ($r['body']['totalCount'] ?? -1) === 2, 'got ' . ($r['body']['totalCount'] ?? '?'));
    $ids = array_column($r['body']['listings'] ?? [], 'id');
    check('pending listing 900003 is not public', !in_array(900003, $ids, true));

    $r = $anon->get('/api/listings?make=Peterbilt');
    check('filter make=Peterbilt → 1 result', ($r['body']['totalCount'] ?? -1) === 1);
    $r = $anon->get('/api/listings/900001');
    check('detail carries its seller block', ($r['body']['listing']['seller']['name'] ?? '') === 'Test Dealer');

    $r = $anon->get('/api/listings?price_min=60000&sort=price_asc');
    check('price_min=60000 keeps only the $75k listing → 1', ($r['body']['totalCount'] ?? -1) === 1);

    $r = $anon->get('/api/listings?q=kenworth');
    check('full-text q=kenworth finds nothing public (pending hidden)', ($r['body']['totalCount'] ?? -1) === 0);

    $r = $anon->get('/api/listings?q=1ABC900002');
    check('keyword search reaches the VIN', ($r['body']['totalCount'] ?? -1) === 1, 'got ' . ($r['body']['totalCount'] ?? '?'));
    $r = $anon->get('/api/listings?q=' . rawurlencode('platinum service history'));
    check('keyword search reaches the description', ($r['body']['totalCount'] ?? -1) === 1, 'got ' . ($r['body']['totalCount'] ?? '?'));

    /* "sale" must include old rows that never had a saleType value; only an
     * explicit rental is excluded. */
    $r = $anon->get('/api/listings?sale_type=sale');
    check('sale scope includes rows without saleType', ($r['body']['totalCount'] ?? -1) === 2, 'got ' . ($r['body']['totalCount'] ?? '?'));
    $r = $anon->get('/api/listings?sale_type=rent');
    check('rental scope excludes ordinary sale rows', ($r['body']['totalCount'] ?? -1) === 0);

    $r = $anon->get('/api/listings?mileage_max=200000');
    check('mileage_max=200000 filters to 1 row', ($r['body']['totalCount'] ?? -1) === 1);

    $r = $anon->get('/api/listings/900001');
    check('GET /listings/{id} → 200', $r['status'] === 200);
    check('detail returns 2 images', count($r['body']['listing']['images'] ?? []) === 2);

    $slug = $r['body']['listing']['slug'] ?? '';
    $r2 = $anon->get('/api/listings/' . $slug);
    check('GET /listings/{slug} resolves the same listing', ($r2['body']['listing']['id'] ?? 0) === 900001);

    $r = $anon->get('/api/listings/999999');
    check('unknown listing → 404 JSON', $r['status'] === 404 && isset($r['body']['error']));

    $r = $anon->get('/api/listings/900001/related');
    check('related returns other listings', count($r['body']['listings'] ?? []) >= 1);

    $r = $anon->get('/api/sellers');
    check('GET /sellers → Test Dealer present', ($r['body']['sellers'][0]['name'] ?? '') === 'Test Dealer');

    $r = $anon->get('/api/sellers/test-dealer');
    check('GET /sellers/{slug} → 200 with its listings', $r['status'] === 200 && ($r['body']['totalCount'] ?? -1) === 1);

    $r = $anon->post('/api/reports', ['listingId' => 900001, 'reason' => 'spam', 'detail' => 'Looks like a duplicate advert']);
    check('report accepted from the public site', $r['status'] === 200, (string) $r['raw']);

    $r = $anon->get('/api/sitemap.xml');
    check('sitemap is XML with at least 2 listing urls', str_contains($r['raw'], '<urlset') && substr_count($r['raw'], '/listing/') >= 2);
}

/* ---------------------------------------------------------------- */
/* guard                                                             */
/* ---------------------------------------------------------------- */

if ($filter === '' || str_contains('guard', $filter)) {
    section('guard');
    $r = $anon->post('/api/inquiries', ['listingId' => 900001, 'name' => 'Dupe', 'email' => 'not-an-email', 'message' => 'hi']);
    check('invalid inquiry email → 422', $r['status'] === 422);

    $r = $anon->post('/api/inquiries', ['name' => 'x', 'email' => 'a@b.com', 'message' => 'hi']);
    check('missing listingId → 422', $r['status'] === 422);

    $r = $anon->post('/api/inquiries', ['listingId' => 999999, 'name' => 'x', 'email' => 'a@b.com', 'message' => 'hi']);
    check('inquiry for unknown listing → 404', $r['status'] === 404);

    $r = $anon->post('/api/reports', ['listingId' => 900001, 'reason' => 'spam'], ['Origin: https://evil.example']);
    check('cross-origin mutation → 403', $r['status'] === 403);

    $r = $anon->get('/api/me');
    check('GET /me without session → 401', $r['status'] === 401);
    $r = $anon->get('/api/seller/listings');
    check('GET /seller/listings without seller role → 403', $r['status'] === 403);
    $r = $anon->get('/api/admin/stats');
    check('GET /admin/stats without admin → 401', $r['status'] === 401);

    $r = $anon->get('/api/definitely-not-a-route');
    check('unknown route → 404 JSON (not HTML)', $r['status'] === 404 && isset($r['body']['error']));
}

/* ---------------------------------------------------------------- */
/* customer                                                          */
/* ---------------------------------------------------------------- */

if ($filter === '' || str_contains('customer', $filter)) {
    section('customer');
    $c = new Client($base, 'customer');
    $r = $c->post('/api/auth/login', ['email' => 'casey@example.com', 'password' => $custPass]);
    check('customer login → ok', $r['status'] === 200 && ($r['body']['ok'] ?? false) === true, json_encode($r['body']));

    $r = $c->get('/api/me');
    check('GET /me after login → role customer', ($r['body']['user']['role'] ?? '') === 'customer', json_encode($r['body']));

    $r = $c->put('/api/me/favorites/900001');
    check('add favorite → favorite=true', ($r['body']['favorite'] ?? null) === true);

    $r = $c->get('/api/me/favorites');
    check('favorites list contains the listing', in_array(900001, array_column($r['body']['listings'] ?? [], 'id'), true));

    $r = $c->del('/api/me/favorites/900001');
    check('delete favorite → favorite=false', ($r['body']['favorite'] ?? null) === false);
    $r = $c->get('/api/me/favorites');
    check('favorites list is empty again', count($r['body']['listings'] ?? []) === 0);

    $r = $c->put('/api/me/favorites/900003');
    check('cannot favorite a non-published listing → 404', $r['status'] === 404);
    $c->close();
}

/* ---------------------------------------------------------------- */
/* seller                                                            */
/* ---------------------------------------------------------------- */

$createdListingId = null;
$applicantDealerId = null;
if ($filter === '' || str_contains('seller', $filter)) {
    section('seller');
    $s = new Client($base, 'seller');
    $r = $s->post('/api/auth/login', ['email' => 'sam@example.com', 'password' => $sellPass]);
    check('seller login → ok', $r['status'] === 200);

    $r = $s->get('/api/seller/me');
    check('GET /seller/me → Test Dealer', ($r['body']['seller']['name'] ?? '') === 'Test Dealer');

    $r = $s->post('/api/seller/listings', [
        'title' => 'New Volvo VNL 860', 'category' => 'Sleeper Trucks', 'manufacturer' => 'Volvo',
        'model' => 'VNL 860', 'year' => '2023', 'price' => 92000, 'mileage' => 88000, 'horsepower' => 500,
        'transmission' => 'Automated', 'state' => 'Texas', 'description' => 'Fresh trade.',
        'images' => ['https://example.com/volvo.jpg'],
    ]);
    check('seller create listing → 200 with id', $r['status'] === 200 && ($r['body']['id'] ?? 0) > 0, json_encode($r['body']));
    $createdListingId = $r['body']['id'] ?? null;

    if ($createdListingId) {
        $r = $s->get('/api/seller/listings');
        $mine = array_column($r['body']['listings'] ?? [], 'id');
        check('seller sees their own new listing', in_array($createdListingId, $mine, true));

        $r = $anon->get('/api/listings/' . $createdListingId);
        check('seller-created listing is not public while pending', $r['status'] === 404);

        $r = $s->put('/api/seller/listings/' . $createdListingId, ['title' => 'New Volvo VNL 860', 'price' => 91000, 'images' => ['https://example.com/volvo2.jpg']]);
        check('seller edits their listing → ok', $r['status'] === 200);
    }

    /* image upload */
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
    $tmp = tempnam(sys_get_temp_dir(), 'tpimg');
    file_put_contents($tmp, $png);
    $ch = curl_init($base . '/api/seller/upload');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_COOKIEFILE => $s->jarPath(),
        CURLOPT_POSTFIELDS => ['file' => new CURLFile($tmp, 'image/png', 'one.png')],
    ]);
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $ch = null;
    $up = json_decode((string) $body, true);
    check('seller image upload → 200 + url', $status === 200 && str_starts_with((string) ($up['url'] ?? ''), '/assets/img/uploads/'), (string) $body);
    if (!empty($up['url'])) {
        $abs = dirname(__DIR__) . $up['url'];
        check('uploaded file exists on disk', is_file($abs));
        @unlink($abs);
    }
    @unlink($tmp);

    /* inquiries visibility: submit one publicly, seller should see it */
    $anon->post('/api/inquiries', ['listingId' => 900001, 'name' => 'Lead', 'email' => 'lead@example.com', 'message' => 'Interested']);
    $r = $s->get('/api/seller/inquiries');
    check('seller sees an inquiry for their listing', count($r['body']['inquiries'] ?? []) >= 1);
    $s->close();
}

/* ---------------------------------------------------------------- */
/* seller onboarding (apply → admin approval)                        */
/* ---------------------------------------------------------------- */

if ($filter === '' || str_contains('onboarding', $filter)) {
    section('seller onboarding');
    $o = new Client($base, 'onboarding');
    $r = $o->post('/api/auth/login', ['email' => 'applicant@example.com', 'password' => $applicantPass]);
    check('applicant login → ok', $r['status'] === 200);

    $r = $o->get('/api/seller/status');
    check('status before applying → customer, not a seller',
        ($r['body']['role'] ?? '') === 'customer' && ($r['body']['isSeller'] ?? null) === false);

    $r = $o->post('/api/seller/apply', ['phone' => '555-0199']);
    check('apply without a company name → 422', $r['status'] === 422);

    $r = $o->post('/api/seller/apply', ['name' => 'Applicant Truck Co', 'phone' => '555-0199', 'city' => 'Tulsa', 'state' => 'OK']);
    check('apply with a company name → 200, approved=false',
        $r['status'] === 200 && ($r['body']['seller']['approved'] ?? null) === false, json_encode($r['body']));
    $applicantDealerId = $r['body']['seller']['id'] ?? null;

    $r = $o->get('/api/seller/status');
    check('status after applying → seller, still pending',
        ($r['body']['isSeller'] ?? null) === true && ($r['body']['approved'] ?? null) === false);

    $r = $o->get('/api/seller/me');
    check('unapproved seller is blocked from /seller/me → 403', $r['status'] === 403);

    $r = $o->post('/api/seller/apply', ['name' => 'Applicant Truck Co Two']);
    check('re-applying as a seller → 409', $r['status'] === 409);
    $o->close();
}

/* ---------------------------------------------------------------- */
/* admin                                                             */
/* ---------------------------------------------------------------- */

if ($filter === '' || str_contains('admin', $filter)) {
    section('admin');
    $a = new Client($base, 'admin');
    $page = $a->get('/admin/index.php');
    preg_match('/name="csrf" value="([^"]+)"/', $page['raw'], $m);
    check('admin login page exposes a CSRF token', !empty($m[1]));
    $csrf = $m[1] ?? '';
    /* the admin form is urlencoded, so post it with curl's form encoding */
    $ch = curl_init($base . '/admin/index.php');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_COOKIEJAR => $a->jarPath(),
        CURLOPT_COOKIEFILE => $a->jarPath(),
        CURLOPT_POSTFIELDS => http_build_query(['username' => 'testadmin', 'password' => $adminPass, 'csrf' => $csrf]),
        CURLOPT_FOLLOWLOCATION => true,
    ]);
    curl_exec($ch);
    $loginStatus = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $ch = null; /* flush the admin session cookie to the jar */
    check('admin login accepted', $loginStatus === 200);

    $r = $a->get('/api/admin/stats');
    check('GET /admin/stats after login → 200', $r['status'] === 200, json_encode($r['body']));
    check('stats: total listings ≥ 3 (fixtures + seller submission)', ($r['body']['listings']['total'] ?? -1) >= 3);
    check('stats: pending ≥ 1', ($r['body']['listings']['pending'] ?? -1) >= 1);

    $r = $a->get('/api/admin/listings?status=pending');
    check('admin can list pending items', ($r['body']['totalCount'] ?? -1) >= 1);
    $pendingIds = array_map('intval', array_column($r['body']['listings'] ?? [], 'id'));
    check('pending items include the fixture (900003)', in_array(900003, $pendingIds, true));

    $r = $a->put('/api/admin/listings/900003', ['status' => 'published']);
    check('admin approves pending listing', $r['status'] === 200);
    $r = $anon->get('/api/listings/900003');
    check('approved listing is now public', $r['status'] === 200);

    /* approve the seller-created listing too, to exercise that path */
    if ($createdListingId) {
        $a->put('/api/admin/listings/' . $createdListingId, ['status' => 'published', 'isFeatured' => true]);
        $r = $anon->get('/api/listings/' . $createdListingId);
        check('admin-approved seller listing is public', $r['status'] === 200);
    }

    $r = $a->get('/api/admin/reports');
    check('admin sees the report filed earlier', count($r['body']['reports'] ?? []) >= 1);
    $rid = (int) ($r['body']['reports'][0]['id'] ?? 0);
    if ($rid) {
        $r = $a->put('/api/admin/reports/' . $rid, ['status' => 'reviewed']);
        check('admin resolves a report', $r['status'] === 200);
    }

    $r = $a->get('/api/admin/audit');
    check('audit log recorded moderation events', count($r['body']['events'] ?? []) >= 1);

    $r = $a->get('/api/admin/logs');
    check('GET /admin/logs → 200 array', $r['status'] === 200 && is_array($r['body']['logs'] ?? null));

    $r = $a->get('/api/admin/dealers');
    check('GET /admin/dealers includes Test Dealer', in_array('Test Dealer', array_column($r['body']['dealers'] ?? [], 'name'), true));

    /* dealer moderation UI: the applicant from the onboarding section */
    if ($applicantDealerId) {
        $r = $a->get('/admin/dealers.php?status=pending');
        check('admin dealers page lists the pending applicant', $r['status'] === 200 && str_contains($r['raw'], 'Applicant Truck Co'));
        preg_match('/name="csrf" value="([^"]+)"/', $r['raw'], $md);
        $dCsrf = $md[1] ?? '';
        check('admin dealers page exposes a CSRF token', $dCsrf !== '');

        $ch = curl_init($base . '/admin/dealers.php?status=pending');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_COOKIEFILE => $a->jarPath(),
            CURLOPT_POSTFIELDS => http_build_query(['id' => $applicantDealerId, 'action' => 'approve', 'csrf' => $dCsrf]),
        ]);
        curl_exec($ch);
        $uiApprovedCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $ch = null;
        check('admin UI approves the dealer → redirect', in_array($uiApprovedCode, [200, 302], true), 'code=' . $uiApprovedCode);

        $r = $a->get('/api/admin/dealers');
        $applicantApproved = false;
        foreach ($r['body']['dealers'] ?? [] as $dl) {
            if ((int) $dl['id'] === (int) $applicantDealerId) {
                $applicantApproved = (bool) $dl['approved'];
            }
        }
        check('applicant dealer is now approved', $applicantApproved);

        $o2 = new Client($base, 'onboarding2');
        $o2->post('/api/auth/login', ['email' => 'applicant@example.com', 'password' => $applicantPass]);
        $r = $o2->get('/api/seller/status');
        check('approved applicant sees approved status', ($r['body']['approved'] ?? null) === true, json_encode($r['body']));
        $r = $o2->get('/api/seller/me');
        check('approved applicant can load /seller/me → 200', $r['status'] === 200);
        $o2->close();
    }

    /* taxonomy CRUD */
    $r = $a->post('/api/admin/makes', ['name' => 'Western Star']);
    check('admin creates a make', $r['status'] === 200 && ($r['body']['id'] ?? 0) > 0);
    $makeId = $r['body']['id'] ?? 0;
    if ($makeId) {
        $r = $a->post('/api/admin/models', ['makeId' => $makeId, 'name' => '49X']);
        check('admin creates a model under the make', $r['status'] === 200);
        $r = $a->post('/api/admin/models', ['makeId' => $makeId, 'name' => '49X']);
        check('duplicate model rejected → 422', $r['status'] === 422);
    }

    /* —— admin server-rendered UI (moderation, reports, audit) —— */
    $r = $a->get('/admin/dashboard.php');
    check('admin dashboard renders with moderation stats', $r['status'] === 200 && str_contains($r['raw'], 'Pending review'));

    /* put a known listing back into review, then find it through the UI filter */
    $a->put('/api/admin/listings/900003', ['status' => 'pending']);
    $r = $a->get('/admin/listings.php?status=pending');
    check('admin listings page filters to the pending listing', $r['status'] === 200 && str_contains($r['raw'], 'id 900003'));
    preg_match('/name="csrf" value="([^"]+)"/', $r['raw'], $m2);
    $uiCsrf = $m2[1] ?? '';
    check('admin listings page exposes a CSRF token', $uiCsrf !== '');

    $r = $a->get('/admin/reports.php?status=all');
    check('admin reports page renders the filed report', $r['status'] === 200 && str_contains($r['raw'], 'Looks like a duplicate advert'), 'status=' . $r['status']);

    $r = $a->get('/admin/audit.php');
    check('admin audit page renders logged actions', $r['status'] === 200 && str_contains($r['raw'], 'listing.'));

    /* approve the pending listing through the HTML form (form-encoded POST) */
    if ($uiCsrf !== '') {
        $ch = curl_init($base . '/admin/moderate.php');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_COOKIEFILE      => $a->jarPath(),
            CURLOPT_POSTFIELDS      => http_build_query([
                'id' => 900003, 'action' => 'approve', 'csrf' => $uiCsrf,
                'return' => 'listings.php?status=pending',
            ]),
        ]);
        curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $ch = null;
        check('admin UI approve action → redirect', in_array($code, [200, 302], true), 'code=' . $code);
        $r = $anon->get('/api/listings/900003');
        check('UI-approved listing is now public', $r['status'] === 200);

        $r = $a->get('/api/admin/audit');
        $events = array_column($r['body']['events'] ?? [], 'action');
        check('UI moderation wrote an audit event', in_array('listing.approve', $events, true), implode(',', $events));

        /* Import dashboard is the operational surface for replacing demo rows
         * with an authorized feed. It must render for an admin, explain the
         * authorization gate, and serve the CSV template. */
        $r = $a->get('/admin/imports.php');
        check('admin imports page renders', $r['status'] === 200 && str_contains($r['raw'], 'Import management'));
        check('imports page shows the 5,000 target', str_contains($r['raw'], '5,000'));
        check('imports page explains the authorization gate', str_contains($r['raw'], 'authorized'));

        $r = $a->get('/admin/imports.php?template=csv');
        check('CSV import template downloads', $r['status'] === 200 && str_contains($r['raw'], 'title'));

        $r = $a->get('/admin/dashboard.php');
        check('dashboard shows authorized inventory progress', $r['status'] === 200 && str_contains($r['raw'], 'Authorized inventory progress'));
    }
    $a->close();
}

/* ---------------------------------------------------------------- */
/* imports + provenance                                              */
/* ---------------------------------------------------------------- */

if ($filter === '' || str_contains('imports', $filter)) {
    section('imports');

    $row = [
        'title'         => '2021 Kenworth T680 Import Test',
        'category'      => 'Sleeper Trucks',
        'manufacturer'  => 'Kenworth',
        'model'         => 'T680',
        'year'          => '2021',
        'price'         => '89500',
        'mileage'       => '412000',
        'engine'        => 'PACCAR MX-13',
        'horsepower'    => '455',
        'transmission'  => 'Automated',
        'fuel'          => 'Diesel',
        'drive'         => '6x4',
        'condition'     => 'Used',
        'location'      => 'Wichita, Kansas',
        'dealer'        => 'Import Test Dealer',
        'vin'           => '1XKYDP9X9MJ123456',
        'photos'        => 'https://cdn.example.com/import-test/1.jpg',
        'source_url'    => 'https://feed.example.com/listings/1',
    ];
    $vin = $row['vin'];
    $rowCount = static fn (): int => (int) $tdb
        ->query('SELECT COUNT(*) FROM listings WHERE vin = ' . $tdb->quote($vin))
        ->fetchColumn();
    $runCount = static fn (): int => (int) $tdb->query('SELECT COUNT(*) FROM import_runs')->fetchColumn();

    /* A real import without an authorized source and license reference must
     * be refused before any row is written. */
    $before = (int) $tdb->query('SELECT COUNT(*) FROM listings')->fetchColumn();
    $res = tp_import_run($tdb, [
        'rows'                => [$row],
        'source_name'         => 'Unlicensed feed',
        'source_authorized'   => false,
        'license_reference'   => '',
        'dry_run'             => false,
    ]);
    check('unauthorized real import is refused', $res['ok'] === false && str_contains($res['message'], 'refused'));
    check('refused import writes no listing', (int) $tdb->query('SELECT COUNT(*) FROM listings')->fetchColumn() === $before);
    check('refused import records no run', $runCount() === 0);

    /* A dry run is allowed without authorization and must not persist. */
    $res = tp_import_run($tdb, [
        'rows'                => [$row],
        'source_name'         => 'Unlicensed feed',
        'source_authorized'   => false,
        'license_reference'   => '',
        'dry_run'             => true,
    ]);
    check('dry run validates without authorization', $res['ok'] === true && $res['imported'] === 1 && $res['total'] === 1);
    check('dry run writes no listing', $rowCount() === 0);
    check('dry run records no run', $runCount() === 0);

    /* Authorized import persists provenance, normalized fields, images, and
     * taxonomy, and closes the run record. */
    $res = tp_import_run($tdb, [
        'rows'                => [$row],
        'source_name'         => 'Authorized test feed',
        'source_authorized'   => true,
        'license_reference'   => 'TEST-AGREEMENT-2026',
        'data_origin'         => 'authorized_feed',
        'file_name'           => 'test.csv',
        'file_format'         => 'csv',
        'dry_run'             => false,
    ]);
    check('authorized import writes the row', $res['ok'] === true && $res['imported'] === 1, (string) $res['message']);
    check('authorized import returns a run id', ($res['runId'] ?? 0) > 0);

    $got = $tdb->query('SELECT * FROM listings WHERE vin = ' . $tdb->quote($vin))->fetch();
    check('import stores authorization provenance', $got && (int) $got['source_authorized'] === 1 && $got['data_origin'] === 'authorized_feed');
    check('import stores normalized price/mileage/transmission',
        $got && (float) $got['price'] === 89500.0 && (int) $got['mileage'] === 412000 && $got['transmission'] === 'Automated');
    check('import stores the source url', $got && $got['source_url'] === $row['source_url']);

    /* /catalog is what the SPA loads, and it bypasses tp_listing_out(). It must
     * still carry provenance so the front end can label (or hide) a row. */
    $r = $anon->get('/api/catalog');
    $catalogRow = null;
    foreach (($r['body']['listings'] ?? []) as $candidate) {
        if ((string) ($candidate['vin'] ?? '') === $vin) {
            $catalogRow = $candidate;
            break;
        }
    }
    check('catalog carries provenance fields',
        $catalogRow !== null
        && ($catalogRow['dataOrigin'] ?? '') === 'authorized_feed'
        && ($catalogRow['sourceAuthorized'] ?? false) === true);

    $imgCount = $got
        ? (int) $tdb->query('SELECT COUNT(*) FROM listing_images WHERE listing_id = ' . (int) $got['id'])->fetchColumn()
        : 0;
    check('import stores photo rows', $imgCount >= 1);

    $taxCount = (int) $tdb->query("SELECT COUNT(*) FROM makes WHERE name = 'Kenworth'")->fetchColumn();
    check('import creates taxonomy rows', $taxCount >= 1);

    $run = $tdb->query('SELECT * FROM import_runs ORDER BY id DESC LIMIT 1')->fetch();
    check('import run is marked completed', $run && $run['status'] === 'completed' && (int) $run['imported'] === 1);

    /* Re-importing the same record without --update is a duplicate, not a
     * second listing. */
    $res = tp_import_run($tdb, [
        'rows'              => [$row],
        'source_name'       => 'Authorized test feed',
        'source_authorized' => true,
        'license_reference' => 'TEST-AGREEMENT-2026',
        'dry_run'           => false,
    ]);
    check('duplicate without update is skipped', $res['ok'] === true && $res['imported'] === 0 && $res['skipped'] === 1);
    check('duplicate does not create a second row', $rowCount() === 1);

    /* The update path refreshes the existing row instead of inserting. */
    $changed = $row;
    $changed['price'] = '79500';
    $res = tp_import_run($tdb, [
        'rows'              => [$changed],
        'source_name'       => 'Authorized test feed',
        'source_authorized' => true,
        'license_reference' => 'TEST-AGREEMENT-2026',
        'dry_run'           => false,
        'update_existing'   => true,
    ]);
    check('update existing refreshes the same row', $res['updated'] === 1 && $rowCount() === 1);
    $price = $tdb->query('SELECT price FROM listings WHERE vin = ' . $tdb->quote($vin))->fetchColumn();
    check('update applies the changed price', (float) $price === 79500.0);

    /* Placeholder VINs (UNKNOWN, N/A, ...) used to hash as if they were real
     * identifiers, collapsing unrelated trucks into one dedupe group. */
    check('placeholder VIN helper recognises UNKNOWN/N/A/zeroes',
        tp_vin_is_placeholder('UNKNOWN')
        && tp_vin_is_placeholder('N/A')
        && tp_vin_is_placeholder('0000000')
        && !tp_vin_is_placeholder('1XKYDP9X9MJ123456'));
    $phA = [
        'title'        => '1972 Ford 900 Placeholder A',
        'category'     => 'Day Cab Trucks',
        'manufacturer' => 'Ford',
        'model'        => '900',
        'year'         => '1972',
        'dealer'       => 'Placeholder Dealer',
        'location'     => 'Omaha, Nebraska',
        'vin'          => 'UNKNOWN',
        'source_url'   => 'https://feed.example.com/ph-a',
    ];
    $phB = [
        'title'        => '1985 AM General Placeholder B',
        'category'     => 'Day Cab Trucks',
        'manufacturer' => 'AM General',
        'model'        => 'M923A2',
        'year'         => '1985',
        'dealer'       => 'Placeholder Dealer',
        'location'     => 'Topeka, Kansas',
        'vin'          => 'UNKNOWN',
        'source_url'   => 'https://feed.example.com/ph-b',
    ];
    $res = tp_import_run($tdb, [
        'rows'              => [$phA, $phB],
        'source_name'       => 'Authorized test feed',
        'source_authorized' => true,
        'license_reference' => 'TEST-AGREEMENT-2026',
        'dry_run'           => false,
    ]);
    check('placeholder VINs import as two distinct trucks', $res['imported'] === 2, (string) $res['message']);
    $phHashes = $tdb->query("SELECT COUNT(DISTINCT dedupe_hash) FROM listings WHERE dealer = 'Placeholder Dealer'")->fetchColumn();
    check('placeholder rows get distinct dedupe hashes', (int) $phHashes === 2, 'hashes=' . $phHashes);

    /* A dealer stock number is a per-unit key when no VIN is supplied. */
    $stk1 = [
        'title' => '2020 Test Stock Unit One', 'category' => 'Day Cab Trucks',
        'manufacturer' => 'Kenworth', 'model' => 'T680', 'year' => '2020',
        'dealer' => 'Stock Number Dealer', 'location' => 'Dallas, Texas',
        'vin' => '', 'external_id' => 'STK-1001',
        'source_url' => 'https://feed.example.com/stock-1',
    ];
    $stk2 = $stk1;
    $stk2['title'] = '2020 Test Stock Unit Two';
    $stk2['source_url'] = 'https://feed.example.com/stock-2';
    $res = tp_import_run($tdb, [
        'rows'              => [$stk1, $stk2],
        'source_name'       => 'Authorized test feed',
        'source_authorized' => true,
        'license_reference' => 'TEST-AGREEMENT-2026',
        'dry_run'           => false,
    ]);
    check('same stock number without a VIN is deduped', $res['imported'] === 1 && $res['skipped'] === 1);
    $stkCount = (int) $tdb->query("SELECT COUNT(*) FROM listings WHERE dealer = 'Stock Number Dealer'")->fetchColumn();
    check('stock-number dedupe leaves one row', $stkCount === 1);

    $h = tp_import_health($tdb);
    check('health reports no published VIN collisions', ($h['vinCollisions'] ?? -1) === 0, 'collisions=' . ($h['vinCollisions'] ?? '?'));

    /* Missing required information is a failure with per-field detail, never
     * an invented value. */
    $res = tp_import_run($tdb, [
        'rows'              => [['title' => 'Broken row']],
        'source_name'       => 'Authorized test feed',
        'source_authorized' => true,
        'license_reference' => 'TEST-AGREEMENT-2026',
        'dry_run'           => true,
    ]);
    check('row missing category/make fails validation', $res['failed'] === 1 && $res['missing'] >= 2);

    $h = tp_import_health($tdb);
    check('health counts the authorized import', $h['authorized'] >= 1 && $h['runCount'] >= 3);

    /* A synthetic row is never public, even though it sits in the same table
     * with status='published'. */
    $tdb->prepare(
        "INSERT INTO listings (id, slug, status, ord, data, title, category, manufacturer, model, year,
                               data_origin, source_authorized, availability)
         VALUES (270099999, 'synthetic-probe', 'published', 999, ?, '2022 Synthetic Probe',
                 'Sleeper Trucks', 'Kenworth', 'T680', '2022', 'synthetic', 1, 'available')"
    )->execute([json_encode([
        'id' => 270099999, 'title' => '2022 Synthetic Probe', 'category' => 'Sleeper Trucks',
        'manufacturer' => 'Kenworth', 'model' => 'T680', 'year' => '2022',
    ])]);

    $r = $anon->get('/api/listings?q=synthetic+probe');
    check('synthetic rows are excluded from public search', ($r['body']['totalCount'] ?? -1) === 0);
    $r = $anon->get('/api/listings/270099999');
    check('synthetic detail returns 404', $r['status'] === 404);
    $r = $anon->get('/api/catalog');
    check('synthetic rows are excluded from /catalog', !in_array(270099999, array_column($r['body']['listings'] ?? [], 'id'), true));

    $tdb->exec('DELETE FROM listings WHERE id = 270099999');
    $tdb->exec("DELETE FROM listings WHERE dealer IN ('Placeholder Dealer', 'Stock Number Dealer')");
    $tdb->exec('DELETE FROM listings WHERE vin = ' . $tdb->quote($vin));
}

/* ---------------------------------------------------------------- */
/* generator                                                         */
/* ---------------------------------------------------------------- */

if ($filter === '' || str_contains('generator', $filter)) {
    section('generator');

    /* The generator reads its image pool from assets/img/ and, in --dry-run,
     * writes nothing at all (no DB rows, no files): it is safe to run against
     * this throwaway database. There is no pool on a machine that has not
     * scraped the listing photos, so skip rather than fail there. */
    $hasPool = false;
    foreach ((array) glob(TP_PROJECT_DIR . '/assets/img/*') as $p) {
        if (is_dir($p) && (int) basename($p) < 270000001 && count((array) glob($p . '/*.{jpg,webp}', GLOB_BRACE)) >= 4) {
            $hasPool = true;
            break;
        }
    }

    if (!$hasPool) {
        skip('listing generator (no assets/img pool on this machine)');
    } else {
        /* The generator intersects site_meta 'categories' with its own catalog,
         * so seed a few it knows. */
        $seeded = ['Sleeper Trucks', 'Vans', 'Dump Semi-Trailers'];
        $meta = array_map(static fn (string $n): array => ['name' => $n, 'slug' => tp_slugify($n)], $seeded);
        $tdb->prepare('INSERT INTO site_meta (meta_key, meta_value) VALUES (?,?)')
            ->execute(['categories', json_encode($meta)]);

        $run = static function (array $args) use ($env): array {
            $desc = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
            $proc = proc_open(
                array_merge([PHP_BINARY, TP_PROJECT_DIR . '/scripts/generate_listings.php'], $args),
                $desc, $pipes, TP_PROJECT_DIR, $env
            );
            if (!is_resource($proc)) {
                return [99, ''];
            }
            fclose($pipes[0]);
            $out = (string) stream_get_contents($pipes[1]);
            $err = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            return [proc_close($proc), $out . $err];
        };

        /* --dry-run output pads the id (%9d) then the category (%-46s), so the
         * fields sit at fixed columns and parse without splitting on titles. */
        $rowsOf = static function (string $out): array {
            $rows = [];
            foreach (explode("\n", $out) as $line) {
                if (preg_match('/^  \d{9} /', $line)) {
                    $rows[] = ['id' => (int) substr($line, 2, 9), 'category' => trim(substr($line, 12, 46))];
                }
            }
            return $rows;
        };

        [$code1, $out1] = $run(['6', '--dry-run', '--seed=424242']);
        check('generator dry-run exits 0', $code1 === 0, 'exit=' . $code1);
        check('generator reports the requested count + categories',
            (bool) preg_match('/Generated 6 listings across 3 categories \(seed 424242\)/', $out1));

        $rows = $rowsOf($out1);
        check('dry-run lists exactly 6 rows', count($rows) === 6, 'parsed ' . count($rows));
        check('ids are allocated from the reserved GEN_ID_BASE range',
            array_column($rows, 'id') === [270000001, 270000002, 270000003, 270000004, 270000005, 270000006],
            implode(',', array_column($rows, 'id')));
        check('every row lands in a site_meta category',
            array_diff(array_column($rows, 'category'), $seeded) === [],
            implode('|', array_column($rows, 'category')));

        [$code2, $out2] = $run(['6', '--dry-run', '--seed=424242']);
        check('generation is deterministic for a fixed seed', $code1 === $code2 && $out1 === $out2);

        [, $out3] = $run(['6', '--dry-run', '--seed=999']);
        check('a different seed produces different inventory', $out1 !== $out3);

        /* Regression guard for the schema-drift bug: the listings table gained
         * a NOT NULL UNIQUE slug (migration 002), and the INSERT must mint it —
         * and require the migration helpers that provide tp_slugify(). */
        $src = (string) file_get_contents(TP_PROJECT_DIR . '/scripts/generate_listings.php');
        check('generator INSERT mints slug + status columns',
            (bool) preg_match('/INSERT INTO listings\s*\(\s*id,\s*slug,\s*status,/s', $src));
        check('generator loads the migration helpers',
            str_contains($src, 'inc/migrations.php'));
    }
}

/* ---------------------------------------------------------------- */
/* Summary                                                           */
/* ---------------------------------------------------------------- */

echo "\n";
$total = $PASS + $FAIL;
if ($FAIL === 0) {
    echo "\033[32mAll $total checks passed.\033[0m" . ($SKIPPED ? ' (' . count($SKIPPED) . ' skipped)' : '') . "\n";
} else {
    echo "\033[31m$FAIL of $total checks failed:\033[0m\n";
    foreach ($FAILURES as $f) {
        echo "  - $f\n";
    }
}
exit($FAIL === 0 ? 0 : 1);