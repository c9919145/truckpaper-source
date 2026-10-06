<?php
/**
 * Import an account export produced by scripts/export_accounts.php.
 *
 * This lives in admin/inc rather than scripts/ so it is present in the runtime
 * image (scripts/ is docker-ignored as dev-only tooling) while still being
 * unreachable over HTTP, because .htaccess denies the admin/ directory.
 *
 * Run this on the production host *after* admin/inc/schema.sql has created the
 * tables and *after* admin/inc/seed.php has loaded the listings, so that
 * customer sign-in, admin access and outstanding password-reset links all
 * survive the move.
 *
 * The import runs in a single transaction. If any statement fails nothing is
 * applied, so a partial import cannot leave the host with half its accounts.
 *
 * Usage:
 *   php admin/inc/import_accounts.php [file]   # default ../../deploy/accounts.sql
 *
 * Env (read by admin/inc/config.php):
 *   TP_DB_HOST / TP_DB_PORT / TP_DB_SOCKET / TP_DB_NAME / TP_DB_USER / TP_DB_PASS
 */
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

$file = $argv[1] ?? __DIR__ . '/../../deploy/accounts.sql';

if (!is_file($file)) {
    fwrite(STDERR, "No such file: {$file}\n"
        . "Generate it on the source host with:  php scripts/export_accounts.php\n");
    exit(1);
}

$sql = (string) file_get_contents($file);
if (trim($sql) === '') {
    fwrite(STDERR, "{$file} is empty.\n");
    exit(1);
}

/* Strip comments, then split into individual statements. The export only ever
 * emits simple single-line statements, so splitting on ";\n" is sufficient. */
$sql = preg_replace('/^\s*--.*$/m', '', $sql);
$statements = array_values(array_filter(
    array_map('trim', explode(";\n", $sql)),
    static fn($s) => $s !== ''
));

if (!$statements) {
    fwrite(STDERR, "No statements found in {$file}.\n");
    exit(1);
}

$pdo = db();

echo "Target database: " . TP_DB_NAME . "\n";
echo "Statements: " . count($statements) . "\n\n";

$pdo->beginTransaction();
try {
    foreach ($statements as $stmt) {
        $pdo->exec($stmt);
    }
    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, "Import failed and was rolled back: " . $e->getMessage() . "\n");
    exit(1);
}

/* Report what actually landed, so the operator can verify rather than assume. */
echo "Applied. Verifying:\n";
foreach (['users', 'admin_users', 'password_resets'] as $table) {
    try {
        $n = $pdo->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn();
        echo "  {$table}: {$n} row(s)\n";
    } catch (Throwable $e) {
        echo "  {$table}: absent — run admin/inc/schema.sql first\n";
    }
}