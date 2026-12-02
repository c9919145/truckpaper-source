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
require_once __DIR__ . '/migrations.php';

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

$db = db();

$db->exec('SET FOREIGN_KEY_CHECKS = 0');
$db->exec('TRUNCATE TABLE listings');
$db->exec('TRUNCATE TABLE site_meta');
$db->exec('TRUNCATE TABLE categories');
$db->exec('TRUNCATE TABLE makes');
$db->exec('TRUNCATE TABLE models');
$db->exec('TRUNCATE TABLE dealers');
$db->exec('TRUNCATE TABLE listing_images');
$db->exec('DELETE FROM favorites'); /* FK on listings; repopulate below */
$db->exec('SET FOREIGN_KEY_CHECKS = 1');

$db->beginTransaction();
try {
    /* ———— dealers (one row per distinct name, bound to nothing yet) ———— */
    $dealerIds = [];
    $dealerSt = $db->prepare('INSERT INTO dealers (name, slug, phone, website, email_contact, city, state, bio, featured, approved)
                              VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1)');
    foreach ($tp['listings'] as $l) {
        $name = trim((string) ($l['dealer'] ?? ''));
        if ($name === '') {
            continue;
        }
        if (isset($dealerIds[$name])) {
            continue;
        }
        $slug = tp_slugify($name);
        if (tp_slug_taken($db, $slug, null, 'dealers')) {
            $slug .= '-' . substr(hash('sha1', $name), 0, 6);
        }
        $dealerSt->execute([
            $name,
            $slug,
            (string) ($l['phone'] ?? ''),
            (string) ($l['website'] ?? ''),
            (string) ($l['email'] ?? ''),
            (string) ($l['city'] ?? ''),
            (string) ($l['state'] ?? ''),
            null,
            (int) ($l['isFeatured'] ?? 0),
        ]);
        $dealerIds[$name] = (int) $db->lastInsertId();
    }

    /* ———— taxonomy tables (names normalized; SQL collation is
     *    case-insensitive and ignores trailing spaces, so dedupe in PHP) ———— */
    $categoryCounts = [];
    $makeCounts = [];
    $modelCounts = []; /* "make|model" → count */
    foreach ($tp['listings'] as $l) {
        $cat = trim((string) ($l['category'] ?? 'Sleeper Trucks'));
        $mk  = trim((string) ($l['manufacturer'] ?? ''));
        $md  = trim((string) ($l['model'] ?? ''));
        $categoryCounts[$cat] = ($categoryCounts[$cat] ?? 0) + 1;
        if ($mk !== '') {
            $makeCounts[$mk] = ($makeCounts[$mk] ?? 0) + 1;
            if ($md !== '') {
                $modelCounts[$mk . '|' . $md] = ($modelCounts[$mk . '|' . $md] ?? 0) + 1;
            }
        }
    }
    arsort($categoryCounts);
    arsort($makeCounts);
    arsort($modelCounts);

    $makeSlugToId = [];
    $ord = 0;
    $catSt = $db->prepare('INSERT IGNORE INTO categories (slug, name, ord) VALUES (?, ?, ?)');
    foreach ($categoryCounts as $name => $c) {
        $catSt->execute([tp_slugify($name), $name, $ord++]);
    }
    $ord = 0;
    $makeSt = $db->prepare('INSERT IGNORE INTO makes (slug, name, ord) VALUES (?, ?, ?)');
    foreach ($makeCounts as $name => $c) {
        $makeSt->execute([tp_slugify($name), $name, $ord++]);
    }
    foreach ($db->query('SELECT id, name FROM makes') as $r) {
        $makeSlugToId[$r['name']] = (int) $r['id'];
    }
    $ord = 0;
    $seenModels = [];
    $modelSt = $db->prepare('INSERT INTO models (make_id, name, ord) VALUES (?, ?, ?)');
    foreach ($modelCounts as $key => $c) {
        [$mk, $md] = explode('|', $key, 2);
        $makeId = $makeSlugToId[$mk] ?? null;
        if ($makeId === null) {
            continue;
        }
        $dedupeKey = $makeId . '|' . mb_strtolower($md);
        if (isset($seenModels[$dedupeKey])) {
            continue;
        }
        $seenModels[$dedupeKey] = true;
        $modelSt->execute([$makeId, $md, $ord++]);
    }

    /* ———— listings ———— */
    $ins = $db->prepare(
        'INSERT INTO listings
            (id, ord, data, title, category, manufacturer, model, year, price,
             condition_name, state_name, location, dealer, vin, updated,
             isAT, isEF, isFeatured, isPremium,
             slug, status, seller_id, mileage, horsepower, hours, engine,
             transmission, fuel_type, drive, axle, weight_rating, approved_at,
             data_origin, source_name, source_url, source_authorized, availability)
         VALUES
            (:id, :ord, :data, :title, :category, :manufacturer, :model, :year, :price,
             :cond, :state, :location, :dealer, :vin, :updated,
             :isAT, :isEF, :isFeatured, :isPremium,
             :slug, :status, :seller_id, :mileage, :horsepower, :hours, :engine,
             :transmission, :fuel_type, :drive, :axle, :weight_rating, NOW(),
             :origin, :source_name, :source_url, :authorized, :availability)'
    );

    $slugs = [];
    foreach ($tp['listings'] as $i => $l) {
        $id = $l['id'] ?? (260000000 + $i);
        $m  = listing_mirrors($l);
        $s  = $l['specs'] ?? [];
        $specNum = static function (mixed $v): ?int {
            if ($v === null || (is_string($v) && trim($v) === '')) {
                return null;
            }
            $n = (int) preg_replace('/[^0-9]/', '', (string) $v);
            return $n >= 0 ? $n : null;
        };
        $base = tp_slugify($m['title']);
        if ($base === 'listing') {
            $base = tp_slugify($m['manufacturer'] . '-' . $m['model'] . '-' . $m['year']);
        }
        $slug = $base;
        $n = 2;
        while (isset($slugs[$slug])) {
            $slug = $base . '-' . ($n++);
        }
        $slugs[$slug] = true;

        $dealerName = trim((string) $m['dealer']);
        $sellerId = $dealerName !== '' && isset($dealerIds[$dealerName]) ? $dealerIds[$dealerName] : null;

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
            ':slug'       => $slug,
            ':status'     => 'published',
            ':seller_id'  => $sellerId,
            ':mileage'    => $specNum($s['Mileage'] ?? null),
            ':horsepower' => $specNum($s['Horsepower'] ?? null),
            ':hours'      => $specNum($s['Hours'] ?? null),
            ':engine'     => (string) ($s['Engine'] ?? ''),
            ':transmission' => (string) ($s['Transmission'] ?? ''),
            ':fuel_type'  => (string) ($s['Fuel Type'] ?? ''),
            ':drive'      => (string) ($s['Drive'] ?? ''),
            ':axle'       => (string) ($s['Axle'] ?? ''),
            ':weight_rating' => (string) ($s['Weight Rating'] ?? ''),
            /* A seed file predates the provenance columns, so anything loaded
             * from it is an unverified capture until an authorized feed or an
             * admin review says otherwise. Never default to authorized. */
            ':origin'     => (string) ($l['dataOrigin'] ?? $l['data_origin'] ?? 'legacy_unverified'),
            ':source_name' => (string) ($l['sourceName'] ?? $l['source_name'] ?? ''),
            ':source_url' => (string) ($l['sourceUrl'] ?? $l['source_url'] ?? ''),
            ':authorized' => !empty($l['sourceAuthorized']) ? 1 : 0,
            ':availability' => (string) ($l['availability'] ?? 'available'),
        ]);

        $imgs = $l['images'] ?? [];
        if (is_array($imgs) && $imgs) {
            $iSt = $db->prepare('INSERT INTO listing_images (listing_id, url, source, position, is_main) VALUES (?, ?, ?, ?, ?)');
            foreach (array_values($imgs) as $n2 => $url) {
                if (!is_string($url) || $url === '') {
                    continue;
                }
                $iSt->execute([(int) $id, $url, 'remote', $n2, $n2 === 0 ? 1 : 0]);
            }
        }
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