<?php
declare(strict_types=1);

/**
 * Central configuration.
 *
 * Production is configured entirely through environment variables so no
 * credential is ever committed or served to the browser. Local development
 * (the bundled XAMPP stack) falls back to the socket + password file.
 *
 * Required in production:
 *   TP_DB_HOST  MySQL host (e.g. 127.0.0.1 or a managed host)
 *   TP_DB_NAME  database name
 *   TP_DB_USER  database user
 *   TP_DB_PASS  database password
 *
 * Optional:
 *   TP_DB_PORT       default 3306
 *   TP_DB_SOCKET     use a unix socket instead of TCP (local dev)
 *   TP_DB_PASSWORD_FILE  read the password from a file instead of the env
 *   TP_SECURE_COOKIES "1" to force the Secure cookie flag; otherwise it is
 *                      derived from whether the request arrived over HTTPS
 */

/** Read an environment value across the various ways PHP exposes them. */
function tp_env(string $key, ?string $default = null): ?string
{
    $v = $_SERVER[$key] ?? $_ENV[$key] ?? getenv($key);
    if ($v === false || $v === null || $v === '') {
        return $default;
    }
    return (string) $v;
}

/** True when the current request arrived over HTTPS. */
function tp_is_https(): bool
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
        return true;
    }
    // Behind a TLS-terminating proxy.
    $proto = tp_env('HTTP_X_FORWARDED_PROTO', '') ?? '';
    if (strtolower($proto) === 'https') {
        return true;
    }
    return (strtolower((string) tp_env('HTTP_X_FORWARDED_SSL', '')) === 'on');
}

/* ——— Database ——— */

// Prefer the unix socket when it actually exists; otherwise use TCP.
$socket = tp_env('TP_DB_SOCKET', '/Users/macbook/.trucking-db/mysql.sock');
$useSocket = ($socket !== '' && $socket !== null && file_exists($socket))
    ? $socket
    : (tp_env('TP_DB_SOCKET_EXPLICIT') ? $socket : null);

define('TP_DB_SOCKET', $useSocket ?? '');
define('TP_DB_HOST',   tp_env('TP_DB_HOST', '127.0.0.1'));
define('TP_DB_PORT',   (int) tp_env('TP_DB_PORT', '3306'));
define('TP_DB_NAME',   tp_env('TP_DB_NAME', 'truckpaper'));
define('TP_DB_USER',   tp_env('TP_DB_USER', 'tp_admin'));

$pass = tp_env('TP_DB_PASS');
if ($pass === null) {
    // Local dev fallback: the XAMPP stack writes the password to a file
    // outside the web root. Never required when TP_DB_PASS is set.
    $passFile = tp_env(
        'TP_DB_PASSWORD_FILE',
        dirname(__DIR__, 2) . '/.xampp-data/dbpass.txt'
    );
    $pass = ($passFile && is_readable($passFile))
        ? trim((string) file_get_contents($passFile))
        : '';
}
define('TP_DB_PASS', $pass);

define('TP_PROJECT_DIR', dirname(__DIR__, 2));
define('TP_PUBLIC_DATA', TP_PROJECT_DIR . '/js/data.js');
define('TP_ADMIN_DIR',   __DIR__);

/**
 * Cookies must carry the Secure flag in production so the session and the
 * customer auth cookie are never sent over plain HTTP. Deriving it from the
 * request keeps local http://localhost development working.
 */
define('TP_SECURE_COOKIES', tp_env('TP_SECURE_COOKIES') === '1' || tp_is_https());

/** Canonical site origin, used for absolute URLs and cookie scoping. */
define('TP_SITE_URL', rtrim((string) tp_env('TP_SITE_URL', ''), '/'));