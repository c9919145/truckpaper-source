<?php
/**
 * CLI: imports data/tp_data.json into MySQL and regenerates js/data.js.
 *
 * Usage:
 *   php admin/inc/seed.php [--no-regen] [--allow-shrink]
 *
 * Refuses to run over HTTP.
 *
 * --no-regen     seed the database but leave js/data.js alone. Use this when
 *                the running site should keep serving its current data.
 * --allow-shrink permit the listing count to drop by more than half. Without
 *                it the script aborts, because a sharp drop almost always
 *                means TP_DB_* points at the wrong database and regenerating
 *                js/data.js from it would blank the public site.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once __DIR__ . '/bootstrap.php';

$argvFlags = array_slice($argv, 1);
$regen = !in_array('--no-regen', $argvFlags, true);
$allowShrink = in_array('--allow-shrink', $argvFlags, true);

$src = TP_PROJECT_DIR . '/data/tp_data.json';
if (!is_file($src)) {
    fwrite(STDERR, "Missing $src - generate it from js/data.js first (node).\n");
    exit(1);
}

$tp   = json_decode((string) file_get_contents($src), true);
if (!is_array($tp) || !isset($tp['listings']) || !is_array($tp['listings'])) {
    fwrite(STDERR, "Invalid tp_data.json\n");
    exit(1);
}

$db   = db();

$db->exec('TRUNCATE TABLE listings');
$db->exec('TRUNCATE TABLE site_meta');

$db->beginTransaction();
try {
    $ins = $db->prepare(
        'INSERT INTO listings
            (id, ord, data, title, category, manufacturer, model, year, price,
             condition_name, state_name, location, dealer, vin, updated,
             isAT, isEF, isFeatured, isPremium)
         VALUES
            (:id, :ord, :data, :title, :category, :manufacturer, :model, :year, :price,
             :cond, :state, :location, :dealer, :vin, :updated,
             :isAT, :isEF, :isFeatured, :isPremium)'
    );

    $team_membership = 0;
    foreach ($tp['listings'] as $i => $l) {
        $id = $l['id'] ?? (260000000 + $i);
        $m  = listing_mirrors($l);
        $ins->execute([
            ':id'         => (int) $id,
            ':ord'        => $i,
            ':data'       => json_encode($l, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ':title'      => $m['title'],
            ':category'   => $m['category'],
            ':manufacturer' => $m['manufacturer'],
            ':model'      => $m['model'],
            ':year'       => $m['year'],
            ':price'      => $m['price'],
            ':cond'       => $m['condition_name'],
            ':state'      => $m['state_name'],
            ':location'   => $m['location'],
            ':dealer'     => $m['dealer'],
            ':vin'        => $m['vin'],
            ':updated'    => $m['updated'],
            ':isAT'       => $m['isAT'],
            ':isEF'       => $m['isEF'],
            ':isFeatured' => $m['isFeatured'],
            ':isPremium'  => $m['isPremium'],
        ]);
    }

    $metaIns = $db->prepare('INSERT INTO site_meta (meta_key, meta_value) VALUES (?, ?)');
    foreach (['pageSize' => 'pageSize', 'categories' => 'categories', 'filters' => 'filters', 'blogs' => 'blogs'] as $col => $key) {
        $val = json_encode($tp[$col] ?? null, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $metaIns->execute([$key, $val]);
    }

    $db->commit();
} catch (Throwable $err) {
    $db->rollBack();
    fwrite(STDERR, 'Seed failed: ' . $err->getMessage() . "\n");
    exit(1);
}

/* Guard against seeding from a stale or truncated source. js/data.js is not
 * raw JSON — it is `window.TP_DATA = {...};` — so it must be unwrapped before
 * decoding, and a parse failure has to be treated as "unknown" rather than
 * silently collapsing to zero, which would disable the guard entirely. */
$incoming = count($tp['listings']);
$current  = 0;
$readable = false;
if (is_file(TP_PUBLIC_DATA)) {
    $raw = (string) file_get_contents(TP_PUBLIC_DATA);
    if (preg_match('/window\.TP_DATA\s*=\s*(\{.*\})\s*;/s', $raw, $m)) {
        $existing = json_decode($m[1], true);
        if (is_array($existing) && isset($existing['totalCount'])) {
            $current  = (int) $existing['totalCount'];
            $readable = true;
        }
    }
}
if (!$readable) {
    fwrite(STDERR, "Could not read the listing count from " . TP_PUBLIC_DATA . "\n"
        . "Regenerating js/data.js would proceed blind. Re-run with --no-regen to be safe.\n");
    exit(1);
}
if ($regen && !$allowShrink && $current > 0 && $incoming * 2 < $current) {
    fwrite(STDERR, sprintf(
        "Refusing to regenerate: js/data.js advertises %d listings but %s only has %d.\n"
        . "That usually means data/tp_data.json is stale or truncated.\n"
        . "Re-run with --allow-shrink if this is intentional.\n",
        $current, TP_DB_NAME, $incoming
    ));
    exit(1);
}

if (!$regen) {
    echo 'Seeded ' . $incoming . " listings + meta. Left " . TP_PUBLIC_DATA . " untouched.\n";
    exit(0);
}

$err = regen_public_data($db);
echo 'Seeded ' . $incoming . " listings + meta.\n";
echo $err === null ? 'Regenerated ' . TP_PUBLIC_DATA . "\n" : "ERR: $err\n";
exit(0);