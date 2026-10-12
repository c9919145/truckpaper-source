<?php
declare(strict_types=1);

/**
 * PHP built-in server router for local development.
 *
 *   php -S 127.0.0.1:8050 scripts/dev_router.php
 *
 * Serves existing files untouched and maps every otherwise-unmatched request to
 * index.html (SPA fallback), matching the Apache .htaccess behaviour. /api/*
 * requests go to the JSON front controller with PATH_INFO intact.
 */

$uri  = urldecode((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
$file = __DIR__ . '/../' . ltrim($uri, '/');

if ($uri !== '/' && is_file($file)) {
    return false; /* built-in server serves it directly */
}

/* Mirror api/.htaccess: customer auth endpoints are handled by auth.php. */
if (preg_match('#^/api/auth/(login|register|forgot-password|reset-password|logout)$#', $uri)) {
    require __DIR__ . '/../api/auth.php';
    return true;
}

if (str_starts_with($uri, '/api/')) {
    $_SERVER['PATH_INFO'] = substr($uri, 3); /* "/listings/..." without "/api" */
    require __DIR__ . '/../api/index.php';
    return true;
}

require __DIR__ . '/../index.html';
return true;