<?php
declare(strict_types=1);

/**
 * CLI: import an authorized dealer inventory feed (CSV, JSON, or XML).
 *
 * The importer never scrapes. It accepts a file the operator already has the
 * right to use, and refuses a real import unless the source is authorized and a
 * license/feed-agreement reference is supplied.
 *
 * Usage:
 *   php scripts/import_listings.php --file=feed.csv --source=dealer-feed \
 *       --authorized --license="Dealer agreement 2026-01" [--dry-run] [--update]
 *
 *   php scripts/import_listings.php --template > inventory-template.csv
 *   php scripts/import_listings.php --sources
 *
 * Options:
 *   --file=PATH          CSV, JSON, or XML file to import (required)
 *   --format=auto|csv|json|xml   default auto (by extension)
 *   --source=SLUG        row in import_sources (default dealer-feed)
 *   --source-name=NAME   override the display name recorded on the run
 *   --authorized         assert that this file is authorized for reuse
 *   --license=REF        license / feed-agreement reference (required for real import)
 *   --dry-run            validate and report; write nothing
 *   --update             update rows that already exist instead of skipping
 *   --limit=N            import at most N rows (useful for a first batch)
 *   --data-origin=NAME   provenance label (default authorized_feed)
 *   --sources            list known sources and exit
 *   --template           print a CSV template and exit
 *   --json               machine-readable summary output
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require_once __DIR__ . '/../admin/inc/bootstrap.php';
require_once __DIR__ . '/../admin/inc/importer.php';

function cli_fail(string $msg, int $code = 1): never
{
    fwrite(STDERR, $msg . "\n");
    exit($code);
}

$opts = [
    'file' => null,
    'format' => 'auto',
    'source' => 'dealer-feed',
    'source_name' => null,
    'authorized' => false,
    'license' => '',
    'dry_run' => false,
    'update' => false,
    'limit' => 0,
    'data_origin' => 'authorized_feed',
    'json' => false,
];

foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--sources') {
        $db = db();
        foreach ($db->query('SELECT name, slug, authorization_status, license_reference FROM import_sources ORDER BY name') as $r) {
            printf("%-42s %-16s %s\n", $r['name'], $r['authorization_status'], $r['slug']);
        }
        exit(0);
    }
    if ($arg === '--template') {
        echo tp_import_template_csv();
        exit(0);
    }
    if ($arg === '--dry-run') { $opts['dry_run'] = true; continue; }
    if ($arg === '--update') { $opts['update'] = true; continue; }
    if ($arg === '--authorized') { $opts['authorized'] = true; continue; }
    if ($arg === '--json') { $opts['json'] = true; continue; }
    if (preg_match('/^--([a-z_]+)=(.*)$/s', $arg, $m)) {
        $key = $m[1];
        $val = $m[2];
        if (!array_key_exists($key, $opts)) {
            cli_fail("Unknown option: --$key");
        }
        $opts[$key] = $key === 'limit' ? (int) $val : $val;
        continue;
    }
    cli_fail("Unknown argument: $arg");
}

if ($opts['file'] === null || $opts['file'] === '') {
    cli_fail("Missing --file=PATH (or use --template / --sources).");
}

$db = db();
$source = null;
$st = $db->prepare('SELECT * FROM import_sources WHERE slug = ? LIMIT 1');
$st->execute([$opts['source']]);
$source = $st->fetch() ?: null;

$authorized = $opts['authorized'];
$license = trim((string) $opts['license']);
$sourceName = $opts['source_name'] !== null && $opts['source_name'] !== ''
    ? (string) $opts['source_name']
    : ($source['name'] ?? (string) $opts['source']);

/* A registry source that is already marked authorized can supply the license
 * reference; otherwise the operator must pass both flags explicitly. */
if ($source && $source['authorization_status'] === 'authorized') {
    $authorized = true;
    if ($license === '') {
        $license = trim((string) ($source['license_reference'] ?? ''));
    }
}

if (!$opts['dry_run'] && (!$authorized || $license === '')) {
    cli_fail(
        "Refusing to import without authorization.\n"
        . "Supply --authorized --license=\"<agreement reference>\", or mark the source\n"
        . "authorized in the admin import dashboard. Use --dry-run to validate only."
    );
}

$path = (string) $opts['file'];
if (!is_file($path)) {
    cli_fail("No such file: $path");
}

try {
    $parsed = tp_import_parse_file($path, (string) $opts['format']);
} catch (Throwable $e) {
    cli_fail('Could not parse file: ' . $e->getMessage());
}

$summary = tp_import_run($db, [
    'rows' => $parsed['rows'],
    'source_name' => $sourceName,
    'source_id' => $source ? (int) $source['id'] : null,
    'source_authorized' => $authorized,
    'license_reference' => $license,
    'data_origin' => (string) $opts['data_origin'],
    'file_name' => basename($path),
    'file_hash' => hash_file('sha256', $path),
    'file_format' => $parsed['format'],
    'dry_run' => (bool) $opts['dry_run'],
    'update_existing' => (bool) $opts['update'],
    'limit' => (int) $opts['limit'],
]);

if ($opts['json']) {
    echo json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
} else {
    echo ($summary['ok'] ? '' : "ERROR: ") . $summary['message'] . "\n";
    echo 'Source: ' . $sourceName . ($authorized ? ' (authorized)' : ' (NOT authorized)') . "\n";
    if ($summary['errors']) {
        echo "First errors:\n";
        foreach (array_slice($summary['errors'], 0, 10) as $e) {
            echo '  row ' . $e['row'] . ': ' . $e['message'] . "\n";
        }
        if (count($summary['errors']) > 10) {
            echo '  … ' . (count($summary['errors']) - 10) . " more (stored in import_errors)\n";
        }
    }
    $health = tp_import_health($db);
    echo sprintf(
        "Authorized inventory: %s / %s (%.1f%% of goal)\n",
        number_format($health['authorized']), number_format($health['target']), $health['progressPct']
    );
}

exit($summary['ok'] ? 0 : 1);
