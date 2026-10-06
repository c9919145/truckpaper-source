<?php
/**
 * Export customer/admin accounts to portable SQL.
 *
 * admin/inc/seed.php only migrates `listings` and `site_meta`. Applying
 * schema.sql to a fresh host therefore creates *empty* users, admin_users and
 * password_resets tables, which silently breaks sign-in and admin access.
 * This script exports those account tables so a real host can be given the
 * same accounts the local site has.
 *
 * Output uses REPLACE INTO so re-running is safe on a host that was already
 * seeded.
 *
 * The dump contains password hashes, so it is treated as a secret: it is
 * written outside the web root by default and is git/docker-ignored.
 *
 * Usage:
 *   php scripts/export_accounts.php [outputFile]
 *
 * Env (read by admin/inc/config.php):
 *   TP_DB_HOST / TP_DB_PORT / TP_DB_SOCKET / TP_DB_NAME / TP_DB_USER / TP_DB_PASS
 *
 * Example — export the local database:
 *   php scripts/export_accounts.php
 *
 * Example — export production into a local file:
 *   TP_DB_HOST=db.example.com TP_DB_NAME=truckpaper TP_DB_USER=tp TP_DB_PASS=secret \
 *     php scripts/export_accounts.php ./accounts.sql
 */
declare(strict_types=1);

require __DIR__ . '/../admin/inc/bootstrap.php';

const TABLES = ['users', 'admin_users', 'password_resets'];

$out = $argv[1] ?? __DIR__ . '/../deploy/accounts.sql';

$pdo = db();

$existing = $pdo
    ->query('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()')
    ->fetchAll(PDO::FETCH_COLUMN);

$dir = dirname($out);
if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) {
    fwrite(STDERR, "Could not create output directory {$dir}\n");
    exit(1);
}

/* Only dump tables that actually exist, so the importer can also run against a
 * host that predates one of them. */
$tables = array_values(array_intersect(TABLES, $existing));
if (!$tables) {
    fwrite(STDERR, "None of " . implode(', ', TABLES) . " exist in " . TP_DB_NAME . " — nothing to export.\n");
    exit(1);
}

$sql  = "-- TruckPaper account export\n";
$sql .= "-- Database: " . TP_DB_NAME . "\n";
$sql .= "-- Generated: " . date('c') . "\n";
$sql .= "--\n";
$sql .= "-- CONTAINS PASSWORD HASHES. Treat as a secret: do not commit, do not\n";
$sql .= "-- place inside the web root, and delete once the host is verified.\n\n";

$sql .= "SET NAMES utf8mb4;\n\n";

$counts = [];
foreach ($tables as $table) {
    $rows = $pdo->query("SELECT * FROM `{$table}`")->fetchAll(PDO::FETCH_ASSOC);
    $counts[$table] = count($rows);

    if (!$rows) {
        $sql .= "-- `{$table}` is empty; nothing exported.\n\n";
        continue;
    }

    $cols = array_keys($rows[0]);
    $colList = '`' . implode('`, `', $cols) . '`';

    $sql .= "-- {$table}: " . count($rows) . " row(s)\n";
    $sql .= "DELETE FROM `{$table}`;\n";
    foreach ($rows as $row) {
        $vals = [];
        foreach ($cols as $c) {
            $v = $row[$c];
            $vals[] = $v === null ? 'NULL' : $pdo->quote((string) $v);
        }
        $sql .= "REPLACE INTO `{$table}` ({$colList}) VALUES (" . implode(', ', $vals) . ");\n";
    }
    $sql .= "\n";
}

if (file_put_contents($out, $sql) === false) {
    fwrite(STDERR, "Failed to write {$out}\n");
    exit(1);
}
@chmod($out, 0600); /* password hashes */

$total = array_sum($counts);
foreach ($counts as $t => $n) {
    echo "  {$t}: {$n} row(s)\n";
}
echo "\nExported {$total} account row(s) to {$out}\n";
echo "Next: copy that file to the host and run:\n";
echo "  env TP_DB_TRANSPORT=tcp TP_DB_SOCKET= \\\n";
echo "    php admin/inc/import_accounts.php <file>\n";
echo "Or just run scripts/deploy.sh, which does the whole sequence.\n";