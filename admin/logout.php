<?php
declare(strict_types=1);

require_once __DIR__ . '/inc/bootstrap.php';

if (!is_post()) {
    header('Location: /admin/');
    exit;
}

$_SESSION = [];
session_destroy();
header('Location: /admin/');
exit;