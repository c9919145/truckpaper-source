<?php
declare(strict_types=1);

/**
 * Cross-origin support for split deployments.
 *
 * The normal deployment is single-origin: PHP serves the front end and the API
 * from the same host, so no CORS is involved. The static GitHub Pages build is
 * different — the front end runs at https://truckpaper.global and the PHP API
 * has to live on another host. Browsers then treat every API call as
 * cross-origin, so the API must:
 *
 *   - answer the preflight OPTIONS request,
 *   - return Access-Control-Allow-Origin for the configured front end,
 *   - allow credentials, because auth/seller routes use the TPCUST session.
 *
 * Off by default. Set TP_CORS_ORIGINS to a comma-separated allowlist to turn it
 * on, e.g. "https://truckpaper.global,https://www.truckpaper.global". An empty
 * value leaves the existing same-origin-only behaviour completely unchanged.
 *
 * Wildcards are deliberately unsupported: credentials and "*" cannot be
 * combined, and silently echoing arbitrary origins would let any site drive a
 * signed-in user's session.
 */

/** Configured front-end origins, normalised without a trailing slash. */
function tp_cors_origins(): array
{
    static $origins = null;
    if ($origins !== null) {
        return $origins;
    }
    $raw = (string) tp_env('TP_CORS_ORIGINS', '');
    $origins = [];
    foreach (explode(',', $raw) as $origin) {
        $origin = rtrim(trim($origin), '/');
        if ($origin === '') {
            continue;
        }
        $parts = parse_url($origin);
        if (!isset($parts['scheme'], $parts['host'])) {
            continue; /* ignore malformed entries rather than fail open */
        }
        $origins[] = $origin;
    }
    return $origins;
}

/** The request Origin when it is on the allowlist, otherwise null. */
function tp_cors_origin(): ?string
{
    $origin = rtrim((string) ($_SERVER['HTTP_ORIGIN'] ?? ''), '/');
    if ($origin === '') {
        return null;
    }
    foreach (tp_cors_origins() as $allowed) {
        if (strcasecmp($origin, $allowed) === 0) {
            return $allowed;
        }
    }
    return null;
}

/**
 * True when the request is same-origin or from an allowlisted front end.
 * Shared by the API's CSRF guard and the auth endpoint's equivalent.
 */
function tp_origin_allowed(): bool
{
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($origin === '') {
        return true; /* non-browser client; no Origin means no CORS context */
    }
    if (tp_cors_origin() !== null) {
        return true;
    }
    $parts = parse_url($origin);
    $host = $parts['host'] ?? null;
    if ($host === null) {
        return false;
    }
    $originHost = strtolower($host . (isset($parts['port']) ? ':' . $parts['port'] : ''));
    return $originHost === strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
}

/**
 * Emit CORS headers for an allowlisted origin and finish preflight requests.
 * Safe to call before routing; sends nothing when the origin is not allowed.
 */
function tp_cors(): void
{
    $allowed = tp_cors_origin();
    if ($allowed === null) {
        return;
    }
    header('Access-Control-Allow-Origin: ' . $allowed);
    header('Access-Control-Allow-Credentials: true');
    header('Vary: Origin');

    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'OPTIONS') {
        header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
        header('Access-Control-Allow-Headers: Content-Type, Accept, X-Requested-With');
        header('Access-Control-Max-Age: 86400');
        http_response_code(204);
        exit;
    }
}
