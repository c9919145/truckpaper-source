<?php
declare(strict_types=1);

/**
* Central configuration.
 *
 * Production is configured entirely through environment variables so no
 * credential is ever committed or served to the browser. Local development
 * falls back to a .env file at the project root (never committed).
 *
 * Configuration is read in this order, first match winning:
 *   1. real environment variables  (Render, Docker, your shell)
 *   2. .env at the project root    (local development only)
 *   3. the built-in defaults below
 *
 * Step 1 beating step 2 is deliberate: on Render the dashboard variables must
 * win over anything that happens to be in the image.
 *
 * Required in production:
 *   TP_DB_HOST  MySQL host (e.g. 127.0.0.1 or a managed host)
 *   TP_DB_NAME  database name
 *   TP_DB_USER  database user
 *   TP_DB_PASS  database password
 *
 * Optional:
 *   TP_DB_PORT       default 3306
 *   TP_DB_SOCKET     use a unix socket instead of TCP (local dev only)
 *   TP_DB_PASSWORD_FILE  read the password from a file instead of the env
 *   TP_SECURE_COOKIES "1" to force the Secure cookie flag; otherwise it is
 *                      derived from whether the request arrived over HTTPS
 */

/**
 * Load .env into the environment without clobbering variables that are already
 * set. Values may be quoted, and # starts a comment.
 *
 * Deliberately tiny rather than a dependency: this is the only place the app
 * parses configuration, and it has to behave identically on every host.
 */
function tp_load_dotenv(): void
{
    $file = dirname(__DIR__, 2) . '/.env';
    if (!is_file($file) || !is_readable($file)) {
        return;
    }
    foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
            continue;
        }
        [$key, $value] = explode('=', $line, 2);
        $key = trim($key);
        $value = trim($value);
        if ($key === '' || preg_match('/^[A-Za-z_][A-Za-z0-9_.]*$/', $key) !== 1) {
            continue;
        }
        /* Real environment variables win. */
        if (getenv($key) !== false || isset($_SERVER[$key]) || isset($_ENV[$key])) {
            continue;
        }
        if (strlen($value) >= 2
            && ($value[0] === '"' || $value[0] === "'")
            && $value[-1] === $value[0]
        ) {
            $value = substr($value, 1, -1);
        } else {
            /* Strip a trailing unquoted comment: PORT=8080 # local */
            $hash = strpos($value, ' #');
            if ($hash !== false) {
                $value = rtrim(substr($value, 0, $hash));
            }
        }
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
        putenv("{$key}={$value}");
    }
}

tp_load_dotenv();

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

// A unix socket is only ever appropriate for a database on this machine.
// The default is deliberately empty: this used to be a hardcoded absolute path
// (/Users/macbook/...), which meant a machine-specific value inside application
// config, and — worse — a silent redirect whenever TP_DB_HOST was local. Setting
// TP_DB_HOST=127.0.0.1 against a remote server would quietly write to the
// database next to this file instead. Local dev declares the socket in .env.
//
// TP_DB_TRANSPORT=tcp forces TCP even when a socket is configured, because
// .env keeps refilling TP_DB_SOCKET. Deploy tooling needs a way to say "this
// run targets the remote database" that the local .env cannot override.
$transport = strtolower((string) tp_env('TP_DB_TRANSPORT', ''));
$socket = $transport === 'tcp' ? '' : tp_env('TP_DB_SOCKET', '');
$useSocket = ($socket !== '' && $socket !== null && file_exists($socket)) ? $socket : null;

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
/* Where regen_public_data() writes the static bundle. Overridable so tests and
 * tooling can regenerate without touching the committed js/data.js. */
$tpPublicData = tp_env('TP_PUBLIC_DATA');
define('TP_PUBLIC_DATA', ($tpPublicData !== null && $tpPublicData !== '') ? $tpPublicData : TP_PROJECT_DIR . '/js/data.js');
/* The seed mirror written alongside the public bundle. Overridable for the same
 * reason: a test run must not overwrite the committed data/tp_data.json. */
$tpDataMirror = tp_env('TP_DATA_MIRROR');
define('TP_DATA_MIRROR', ($tpDataMirror !== null && $tpDataMirror !== '') ? $tpDataMirror : TP_PROJECT_DIR . '/data/tp_data.json');
define('TP_ADMIN_DIR',   __DIR__);

/**
 * Cookies must carry the Secure flag in production so the session and the
 * customer auth cookie are never sent over plain HTTP. Deriving it from the
 * request keeps local http://localhost development working.
 */
define('TP_SECURE_COOKIES', tp_env('TP_SECURE_COOKIES') === '1' || tp_is_https());

/** Canonical site origin, used for absolute URLs and cookie scoping. */
define('TP_SITE_URL', rtrim((string) tp_env('TP_SITE_URL', ''), '/'));

/**
 * SameSite policy for the customer session and marker cookie.
 *
 * Lax is correct whenever the front end and API share a registrable domain
 * (same origin, or an API subdomain such as api.truckpaper.global). A truly
 * cross-site API — for example an onrender.com hostname — must opt in to
 * "None", which browsers only accept together with the Secure flag.
 */
$tpSameSite = ucfirst(strtolower((string) tp_env('TP_COOKIE_SAMESITE', 'Lax')));
if (!in_array($tpSameSite, ['Lax', 'Strict', 'None'], true)) {
    $tpSameSite = 'Lax';
}
define('TP_COOKIE_SAMESITE', $tpSameSite);
define('TP_COOKIE_SECURE', TP_SECURE_COOKIES || TP_COOKIE_SAMESITE === 'None');