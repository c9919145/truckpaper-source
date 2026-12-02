<?php
/**
 * CLI: create the local demo admin and customer accounts.
 *
 * Usage:
 *   php scripts/create_demo_accounts.php
 *
 * These are demonstration credentials only. Change or delete them before a
 * real deployment.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once __DIR__ . '/../admin/inc/bootstrap.php';

$db = db();

$admin = [
    'username' => 'demo',
    'name' => 'Demo Admin',
    'email' => 'demo-admin@example.com',
    'password' => 'DemoAdmin!2026',
];
$customer = [
    'first_name' => 'Demo',
    'last_name' => 'Buyer',
    'email' => 'demo@example.com',
    'password' => 'DemoUser!2026',
];

$st = $db->prepare(
    'INSERT INTO admin_users (username, name, email, password_hash)
     VALUES (?, ?, ?, ?)
     ON DUPLICATE KEY UPDATE name = VALUES(name), email = VALUES(email),
       password_hash = VALUES(password_hash)'
);
$st->execute([$admin['username'], $admin['name'], $admin['email'], password_hash($admin['password'], PASSWORD_DEFAULT)]);

$st = $db->prepare(
    'INSERT INTO users (first_name, last_name, email, password_hash, role)
     VALUES (?, ?, ?, ?, ?)
     ON DUPLICATE KEY UPDATE first_name = VALUES(first_name),
       last_name = VALUES(last_name), password_hash = VALUES(password_hash),
       role = VALUES(role)'
);
$st->execute([$customer['first_name'], $customer['last_name'], $customer['email'], password_hash($customer['password'], PASSWORD_DEFAULT), 'customer']);

echo "Demo accounts ready:\n";
echo "  Admin:    {$admin['username']} / {$admin['password']}\n";
echo "  Customer: {$customer['email']} / {$customer['password']}\n";
