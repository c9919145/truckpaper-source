<?php
declare(strict_types=1);

/**
 * CLI runner for schema migrations.
 *
 *   php admin/inc/migrate.php          apply pending migrations
 *   php admin/inc/migrate.php --list   show step registry + applied state
 *   php admin/inc/migrate.php --fresh  drop all app tables, then re-apply
 *
 * Connects through the normal admin/inc/config.php bootstrap, so TP_DB_* env
 * vars (or .env) select the target database.
 */

require __DIR__ . '/config.php';
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/migrations.php';

$args = array_slice($_SERVER['argv'], 1);
$list = in_array('--list', $args, true);
$fresh = in_array('--fresh', $args, true);

try {
    $db = db();
} catch (PDOException $e) {
    fwrite(STDERR, "\nMigrate: cannot connect: " . $e->getMessage() . "\n");
    fwrite(STDERR, "  Host: " . TP_DB_HOST . ':' . TP_DB_PORT . '  DB: ' . TP_DB_NAME . "\n");
    exit(1);
}

$m = tp_migrations();
if ($list) {
    echo "Registry:\n  " . implode("\n  ", $m->ids()) . "\n";
    $applied = $m->applied($db);
    echo "Applied:  " . ($applied ? implode(", ", $applied) : '(none yet)') . "\n";
    echo "Pending:  " . (implode(", ", array_diff($m->ids(), $applied)) ?: '(none)') . "\n";
    exit(0);
}

if ($fresh) {
    echo "Fresh run: dropping app tables…\n";
    $m->dropAll($db);
}

$res = $m->apply($db);
if ($res['applied']) {
    echo "Applied:  " . implode(", ", $res['applied']) . "\n";
} elseif (!$fresh) {
    echo "No migrations pending — schema is current.\n";
}
if ($res['already_applied']) {
    echo "Skipped:  " . implode(", ", $res['already_applied']) . " (already applied)\n";
}
echo "OK\n";