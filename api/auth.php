<?php
declare(strict_types=1);

/* Public customer-account backend consumed by js/auth.js under /api/auth/*.
 *
 * Endpoints (all POST, JSON in / JSON out):
 *   /api/auth/login           {email, password, remember}
 *   /api/auth/register        {firstName, lastName, email, password}
 *   /api/auth/forgot-password {email}
 *   /api/auth/reset-password  {token, password}
 *   /api/auth/logout          {}
 *
 * Security posture:
 *   - customer sessions live in the TPCUST cookie (httponly, SameSite=Lax);
 *     the browser syncs presence through the readable tp_session marker cookie;
 *   - passwords are stored with password_hash()/verified with password_verify();
 *   - login enforces a 15-minute lockout after 5 failed attempts;
 *   - forgot-password never reveals whether an address exists and writes the
 *     reset link to .xampp-data/password-resets.log (no mail service here);
 *   - reset tokens are stored hashed (sha256), single-use, 30-minute expiry;
 *   - cross-origin POSTs are rejected unless they originate from this host.
 */

require_once dirname(__DIR__) . '/admin/inc/config.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

const CUST_SESSION   = 'TPCUST';
const MARKER_COOKIE  = 'tp_session';
const MAX_ATTEMPTS   = 5;
const LOCK_SECONDS   = 900;      /* 15 minutes */
const TOKEN_TTL_SECS = 1800;     /* 30 minutes */

session_name(CUST_SESSION);
session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
    'path'     => '/',
]);
session_start();

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $pdo = new PDO(
            'mysql:unix_socket=' . TP_DB_SOCKET . ';dbname=' . TP_DB_NAME . ';charset=utf8mb4',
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

function json_out(array $payload, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function fail_with(string $message, int $status = 400): never
{
    json_out(['error' => $message], $status);
}

function read_body(): array
{
    $raw = file_get_contents('php://input');
    if (is_string($raw) && $raw !== '') {
        $dec = json_decode($raw, true);
        if (is_array($dec)) {
            return $dec;
        }
    }
    return $_POST ?? [];
}

function origin_matches_host(): bool
{
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($origin === '') {
        return true; /* non-browser client; no Origin means no cross-origin browser context */
    }
    $parts = parse_url($origin);
    $host  = $parts['host'] ?? null;
    $port  = $parts['port'] ?? null;
    if ($host === null) {
        return false;
    }
    $originHost = strtolower($host . ($port ? ':' . $port : ''));
    return $originHost === strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
}

function set_marker(bool $on): void
{
    /* PHP 8 options-array form: the sameSite flag was being computed then
     * dropped by the legacy positional signature. Must stay readable by JS
     * (not httponly) so auth.js can reflect sign-in state.
     *
     * The Secure flag follows the request scheme, so the marker is not sent
     * over plain HTTP once the site is served over HTTPS. */
    $opts = [
        'path'     => '/',
        'samesite' => 'Lax',
        'secure'   => TP_SECURE_COOKIES,
        'httponly' => false,
    ];
    if ($on) {
        setcookie(MARKER_COOKIE, '1', array_merge($opts, ['expires' => 0]));
    } else {
        setcookie(MARKER_COOKIE, '', array_merge($opts, ['expires' => time() - 3600]));
    }
}

function start_customer_session(array $user): void
{
    session_regenerate_id(true);
    $_SESSION['customer'] = [
        'id'    => (int) $user['id'],
        'name'  => trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? '')),
        'email' => strtolower($user['email']),
    ];
    set_marker(true);
}

/* ------------------------------------------------------------------ */

$uriPath  = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$segments = array_values(array_filter(explode('/', $uriPath), 'strlen'));
$path     = strtolower((string) end($segments));

$valid = ['login', 'register', 'forgot-password', 'reset-password', 'logout'];
if (!in_array($path, $valid, true)) {
    json_out(['error' => 'Not found.'], 404);
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    json_out(['error' => 'This endpoint requires POST.', 'path' => $path], 405);
}
if (!origin_matches_host()) {
    json_out(['error' => 'Request rejected.'], 403);
}

$pdo  = db();
$body = read_body();

switch ($path) {
    /* ------------------------------ login ------------------------------ */
    case 'login':
        $email    = strtolower(trim((string) ($body['email'] ?? '')));
        $password = (string) ($body['password'] ?? '');
        $remember = !empty($body['remember']);

        if ($email === '' || $password === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            fail_with('Please enter your email and password.', 400);
        }

        $st = $pdo->prepare('SELECT * FROM users WHERE email = ? LIMIT 1');
        $st->execute([$email]);
        $user = $st->fetch();

        /* Generic failure: never say whether the address exists. */
        $badCreds = fn (): never => fail_with('Incorrect email or password.', 401);

        if (!$user) {
            $badCreds();
        }

        $now = new DateTimeImmutable('now');
        if ($user['locked_until'] !== null && strtotime((string) $user['locked_until']) > $now->getTimestamp()) {
            json_out(['error' => 'Too many failed attempts. Try again in about 15 minutes.'], 429);
        }

        if (!password_verify($password, (string) $user['password_hash'])) {
            $attempts = (int) $user['failed_attempts'] + 1;
            if ($attempts >= MAX_ATTEMPTS) {
                $pdo->prepare('UPDATE users SET failed_attempts = 0, locked_until = ? WHERE id = ?')
                    ->execute([$now->modify('+' . LOCK_SECONDS . ' seconds')->format('Y-m-d H:i:s'), (int) $user['id']]);
            } else {
                $pdo->prepare('UPDATE users SET failed_attempts = ? WHERE id = ?')
                    ->execute([$attempts, (int) $user['id']]);
            }
            $badCreds();
        }

        $pdo->prepare('UPDATE users SET failed_attempts = 0, locked_until = NULL, last_login = ? WHERE id = ?')
            ->execute([$now->format('Y-m-d H:i:s'), (int) $user['id']]);

        start_customer_session($user);
        json_out(['ok' => true, 'name' => $_SESSION['customer']['name']], 200);

    /* ----------------------------- register ---------------------------- */
    case 'register':
        $firstName = trim((string) ($body['firstName'] ?? ''));
        $lastName  = trim((string) ($body['lastName'] ?? ''));
        $email     = strtolower(trim((string) ($body['email'] ?? '')));
        $password  = (string) ($body['password'] ?? '');

        if ($firstName === '' || $lastName === '') {
            fail_with('Please enter your first and last name.', 400);
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            fail_with('Please enter a valid email address.', 400);
        }
        if (strlen($password) < 8) {
            fail_with('Password must be at least 8 characters.', 400);
        }

        $st = $pdo->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
        $st->execute([$email]);
        if ($st->fetch()) {
            fail_with('An account with that email address already exists. Try signing in instead.', 409);
        }

        $pdo->prepare('INSERT INTO users (first_name, last_name, email, password_hash) VALUES (?, ?, ?, ?)')
            ->execute([$firstName, $lastName, $email, password_hash($password, PASSWORD_DEFAULT)]);

        $st = $pdo->prepare('SELECT * FROM users WHERE email = ? LIMIT 1');
        $st->execute([$email]);
        $user = $st->fetch();

        start_customer_session($user);
        json_out(['ok' => true, 'name' => $_SESSION['customer']['name'], 'registered' => true], 201);

    /* --------------------------- forgot-password ------------------------ */
    case 'forgot-password':
        $email = strtolower(trim((string) ($body['email'] ?? '')));

        /* Always answer the same way so the endpoint cannot be used to probe
         * which addresses have accounts. */
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            json_out(['ok' => true], 200);
        }

        $st = $pdo->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
        $st->execute([$email]);
        $user = $st->fetch();

        if ($user) {
            $token = bin2hex(random_bytes(32));

            $pdo->prepare('UPDATE password_resets SET used = 1 WHERE user_id = ?')->execute([(int) $user['id']]);
            /* Expiry written with the DATABASE clock (NOW()) — the validation
             * query compares against NOW() too, so a PHP/MariaDB clock skew can
             * no longer make tokens valid at write time but expired at read. */
            $pdo->prepare('INSERT INTO password_resets (user_id, token_hash, expires_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL ' . (int) TOKEN_TTL_SECS . ' SECOND))')
                ->execute([(int) $user['id'], hash('sha256', $token)]);

            $line = sprintf(
                "[%s] user=%d email=%s\n    reset link: http://%s/reset-password?token=%s\n",
                date('Y-m-d H:i:s'),
                (int) $user['id'],
                $email,
                $_SERVER['HTTP_HOST'] ?? 'localhost',
                $token
            );
            @file_put_contents(dirname(__DIR__) . '/.xampp-data/password-resets.log', $line, FILE_APPEND | LOCK_EX);
        }

        json_out(['ok' => true], 200);

    /* ---------------------------- reset-password ------------------------ */
    case 'reset-password':
        $token    = (string) ($body['token'] ?? '');
        $password = (string) ($body['password'] ?? '');

        if ($token === '' || strlen($password) < 8 || !preg_match('/^[a-f0-9]{64}$/i', $token)) {
            fail_with('That reset link is invalid or expired. Request a new one.', 400);
        }

        $st = $pdo->prepare(
            'SELECT r.id AS rid, r.user_id, u.id AS uid
             FROM password_resets r
             JOIN users u ON u.id = r.user_id
             WHERE r.token_hash = ? AND r.used = 0 AND r.expires_at > NOW()
             LIMIT 1'
        );
        $st->execute([hash('sha256', $token)]);
        $row = $st->fetch();

        if (!$row) {
            fail_with('That reset link is invalid or expired. Request a new one.', 400);
        }

        $pdo->prepare('UPDATE users SET password_hash = ?, failed_attempts = 0, locked_until = NULL WHERE id = ?')
            ->execute([password_hash($password, PASSWORD_DEFAULT), (int) $row['uid']]);
        $pdo->prepare('UPDATE password_resets SET used = 1 WHERE id = ?')->execute([(int) $row['rid']]);

        json_out(['ok' => true, 'updated' => true], 200);

    /* ------------------------------- logout ----------------------------- */
    case 'logout':
        unset($_SESSION['customer']);
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        set_marker(false);
        json_out(['ok' => true], 200);

    default:
        json_out(['error' => 'Not found.'], 404);
}