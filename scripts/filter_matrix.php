<?php
/**
 * Exercise the public listing API the way the marketplace UI does.
 *
 * Every filter dimension, both sort directions, pagination, detail payload, and
 * the global contact links are checked against the database, so a filter that
 * silently returns the wrong rows cannot pass. Dimensions that have no data in
 * the current (unverified/legacy) dataset are reported as SKIP rather than
 * pretending to be covered.
 *
 * Usage:
 *   php scripts/filter_matrix.php [baseUrl]
 *
 * baseUrl defaults to http://localhost. Exits non-zero on any failure.
 */
declare(strict_types=1);

require __DIR__ . '/../admin/inc/bootstrap.php';

$base = rtrim($argv[1] ?? 'http://localhost', '/');
$pass = 0;
$fail = 0;
$skip = 0;

function fm_check(string $label, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) {
        $pass++;
        echo "  PASS  {$label}" . ($detail !== '' ? "\n        {$detail}" : '') . "\n";
        return;
    }
    $fail++;
    echo "  FAIL  {$label}" . ($detail !== '' ? "\n        {$detail}" : '') . "\n";
}

function fm_skip(string $label, string $why): void
{
    global $skip;
    $skip++;
    echo "  SKIP  {$label}\n        {$why}\n";
}

/** @return array<string,mixed>|null */
function fm_api(string $base, string $path): ?array
{
    $url = $base . $path;
    $raw = @file_get_contents($url, false, stream_context_create([
        'http' => ['timeout' => 20, 'ignore_errors' => true, 'header' => "Accept: application/json\r\n"],
    ]));
    if ($raw === false) {
        return null;
    }
    $dec = json_decode($raw, true);
    return is_array($dec) ? $dec : null;
}

$db = db();
$publicWhere = "l.status = 'published' AND l.data_origin <> 'synthetic'
                AND l.availability NOT IN ('expired','withdrawn')";
$expected = (int) $db->query("SELECT COUNT(*) FROM listings l WHERE $publicWhere")->fetchColumn();

$cols = 'id, category, manufacturer, model, year, condition_name, state_name, location,
         engine, transmission, drive, fuel_type, color, axle, price, mileage, horsepower, vin';
$st = $db->query("SELECT $cols FROM listings l WHERE $publicWhere");
$byId = [];
foreach ($st->fetchAll() as $row) {
    $byId[(int) $row['id']] = $row;
}

echo "\nFilter / sort / pagination matrix — {$base}\n";
echo "Public rows in database: {$expected}\n";
echo str_repeat('=', 72) . "\n";

/* ---------------------------------------------------------------- *
 * Pagination
 * ---------------------------------------------------------------- */
echo "\nPagination\n";
$p1 = fm_api($base, '/api/listings?page=1&pageSize=12');
$p2 = fm_api($base, '/api/listings?page=2&pageSize=12');
fm_check('page 1 returns the public total', ($p1['totalCount'] ?? -1) === $expected, 'totalCount=' . ($p1['totalCount'] ?? '?'));
$ids1 = array_map(static fn ($r) => (int) $r['id'], $p1['listings'] ?? []);
$ids2 = array_map(static fn ($r) => (int) $r['id'], $p2['listings'] ?? []);
fm_check('page 1 respects pageSize', count($ids1) === min(12, $expected), 'rows=' . count($ids1));
fm_check('page 2 respects pageSize', count($ids2) === min(12, max(0, $expected - 12)), 'rows=' . count($ids2));
fm_check('pages do not overlap', !array_intersect($ids1, $ids2), 'overlap=' . count(array_intersect($ids1, $ids2)));
fm_check('every page row is a public database row', !array_diff($ids1, array_keys($byId)));
$pLastPage = (int) ceil($expected / 12);
$pLast = fm_api($base, '/api/listings?page=' . $pLastPage . '&pageSize=12');
$lastCount = count($pLast['listings'] ?? []);
$expectedLast = $expected - ($pLastPage - 1) * 12;
fm_check('last page has the remainder', $lastCount === $expectedLast, "got {$lastCount}, expected {$expectedLast}");

/* ---------------------------------------------------------------- *
 * Sorts
 * ---------------------------------------------------------------- */
echo "\nSorting\n";
$sortSpecs = [
    'price_asc'  => ['price', 1],
    'price_desc' => ['price', -1],
    'year_asc'   => ['year', 1],
    'year_desc'  => ['year', -1],
    'mileage_asc'=> ['mileage', 1],
    'mileage_desc'=>['mileage', -1],
];
foreach ($sortSpecs as $sort => [$field, $dir]) {
    $res = fm_api($base, '/api/listings?pageSize=200&sort=' . $sort);
    $rows = $res['listings'] ?? [];
    $vals = [];
    foreach ($rows as $r) {
        $v = $byId[(int) $r['id']][$field] ?? null;
        if ($v !== null && $v !== '') {
            $vals[] = (float) $v;
        }
    }
    $ok = count($vals) >= 2;
    for ($i = 1; $ok && $i < count($vals); $i++) {
        if ($dir === 1 ? $vals[$i] < $vals[$i - 1] : $vals[$i] > $vals[$i - 1]) {
            $ok = false;
        }
    }
    fm_check("sort={$sort} is monotonic", $ok, count($vals) . ' comparable rows');
}

/* Sale/rental scope is a filter too. "sale" means everything that is not
 * explicitly a rental, including older rows without a saleType value. */
echo "\nSale / rental scope\n";
$saleExpected = (int) $db->query("SELECT COUNT(*) FROM listings l WHERE $publicWhere
    AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(l.data, '$.saleType')), 'sale') <> 'rent'")->fetchColumn();
$rentExpected = (int) $db->query("SELECT COUNT(*) FROM listings l WHERE $publicWhere
    AND JSON_UNQUOTE(JSON_EXTRACT(l.data, '$.saleType')) = 'rent'")->fetchColumn();
$saleRes = fm_api($base, '/api/listings?pageSize=1&sale_type=sale');
$rentRes = fm_api($base, '/api/listings?pageSize=1&sale_type=rent');
fm_check('sale scope matches the database', ($saleRes['totalCount'] ?? -1) === $saleExpected, "got " . ($saleRes['totalCount'] ?? '?') . ", expected {$saleExpected}");
fm_check('rental scope matches the database', ($rentRes['totalCount'] ?? -1) === $rentExpected, "got " . ($rentRes['totalCount'] ?? '?') . ", expected {$rentExpected}");

/* ---------------------------------------------------------------- *
 * Filters
 * ---------------------------------------------------------------- */
echo "\nFilters\n";
$exact = [
    'category'     => 'category',
    'make'         => 'manufacturer',
    'year'         => 'year',
    'condition'    => 'condition_name',
    'state'        => 'state_name',
    'engine'       => 'engine',
    'transmission' => 'transmission',
    'drive'        => 'drive',
    'fuel_type'    => 'fuel_type',
    'color'        => 'color',
    'axle'         => 'axle',
];
foreach ($exact as $param => $col) {
    $candidates = [];
    foreach ($byId as $id => $row) {
        $v = trim((string) ($row[$col] ?? ''));
        if ($v !== '') {
            $candidates[$v] = ($candidates[$v] ?? 0) + 1;
        }
    }
    if (!$candidates) {
        fm_skip("filter {$param}", "no populated {$col} values in the public dataset");
        continue;
    }
    arsort($candidates);
    $value = (string) array_key_first($candidates);
    $res = fm_api($base, '/api/listings?' . http_build_query([$param => $value, 'pageSize' => 100]));
    $rows = $res['listings'] ?? [];
    $ok = ($res['totalCount'] ?? 0) > 0 && $rows;
    $bad = [];
    foreach ($rows as $r) {
        $dbRow = $byId[(int) $r['id']] ?? null;
        if ($dbRow === null || strcasecmp(trim((string) $dbRow[$col]), $value) !== 0) {
            $bad[] = $r['id'];
        }
    }
    fm_check("filter {$param}={$value}", $ok && !$bad, $ok ? ('total=' . $res['totalCount'] . ', mismatched=' . count($bad)) : 'zero results');
}

/* Model is a family prefix in the API. */
$models = [];
foreach ($byId as $row) {
    $m = trim((string) ($row['model'] ?? ''));
    if ($m !== '') {
        $models[$m] = ($models[$m] ?? 0) + 1;
    }
}
if ($models) {
    arsort($models);
    $value = (string) array_key_first($models);
    $res = fm_api($base, '/api/listings?model=' . urlencode($value) . '&pageSize=100');
    $rows = $res['listings'] ?? [];
    $bad = 0;
    foreach ($rows as $r) {
        $dbRow = $byId[(int) $r['id']] ?? null;
        if ($dbRow === null || !str_starts_with(strtolower((string) $dbRow['model']), strtolower($value))) {
            $bad++;
        }
    }
    fm_check("filter model={$value}", ($res['totalCount'] ?? 0) > 0 && $bad === 0, 'total=' . ($res['totalCount'] ?? '?') . ', mismatched=' . $bad);
} else {
    fm_skip('filter model', 'no populated model values');
}

/* Keyword search must reach VIN and description, which the UI treats as
 * searchable fields. */
$vinRow = null;
foreach ($byId as $row) {
    if (preg_match('/^[A-HJ-NPR-Z0-9]{17}$/', (string) $row['vin'])) {
        $vinRow = $row;
        break;
    }
}
if ($vinRow) {
    $res = fm_api($base, '/api/listings?' . http_build_query(['q' => $vinRow['vin'], 'pageSize' => 50]));
    $ids = array_map(static fn ($r) => (int) $r['id'], $res['listings'] ?? []);
    fm_check('keyword search finds a VIN', in_array((int) $vinRow['id'], $ids, true), 'total=' . ($res['totalCount'] ?? '?'));
} else {
    fm_skip('keyword VIN search', 'no real VIN in the public dataset');
}

/* Location is a substring match. */
$locations = [];
foreach ($byId as $row) {
    $v = trim((string) ($row['location'] ?? ''));
    if ($v !== '') {
        $locations[$v] = ($locations[$v] ?? 0) + 1;
    }
}
if ($locations) {
    arsort($locations);
    $value = (string) array_key_first($locations);
    $res = fm_api($base, '/api/listings?location=' . urlencode($value) . '&pageSize=100');
    $rows = $res['listings'] ?? [];
    $bad = 0;
    foreach ($rows as $r) {
        $dbRow = $byId[(int) $r['id']] ?? null;
        if ($dbRow === null || stripos((string) $dbRow['location'], $value) === false) {
            $bad++;
        }
    }
    fm_check("filter location={$value}", ($res['totalCount'] ?? 0) > 0 && $bad === 0, 'total=' . ($res['totalCount'] ?? '?') . ', mismatched=' . $bad);
} else {
    fm_skip('filter location', 'no populated locations');
}

/* Numeric ranges. */
$numeric = [
    'price'       => ['price_min', 'price_max', 'price'],
    'mileage'     => ['mileage_min', 'mileage_max', 'mileage'],
    'horsepower'  => ['hp_min', 'hp_max', 'horsepower'],
    'year'        => ['year_min', 'year_max', 'year'],
];
foreach ($numeric as $label => [$minKey, $maxKey, $col]) {
    $vals = [];
    foreach ($byId as $row) {
        $v = $row[$col] ?? null;
        if ($v !== null && $v !== '' && (float) $v > 0) {
            $vals[] = (float) $v;
        }
    }
    if (count($vals) < 4) {
        fm_skip("range {$label}", 'fewer than 4 populated values');
        continue;
    }
    sort($vals);
    $cut = $vals[(int) floor(count($vals) / 2)];
    foreach ([[$minKey, '>=', $cut], [$maxKey, '<=', $cut]] as [$key, $op, $bound]) {
        $res = fm_api($base, '/api/listings?' . $key . '=' . (int) $bound . '&pageSize=100');
        $rows = $res['listings'] ?? [];
        $bad = 0;
        foreach ($rows as $r) {
            $dbRow = $byId[(int) $r['id']] ?? null;
            $v = $dbRow[$col] ?? null;
            if (!$dbRow || $v === null || ($op === '>=' ? (float) $v < $bound : (float) $v > $bound)) {
                $bad++;
            }
        }
        fm_check("range {$key}=" . (int) $bound, ($res['totalCount'] ?? 0) > 0 && $bad === 0, 'total=' . ($res['totalCount'] ?? '?') . ', mismatched=' . $bad);
    }
}

/* Combined filters must intersect, not union. */
$cats = [];
$makes = [];
foreach ($byId as $row) {
    $cats[(string) $row['category']] = 1;
    $makes[(string) $row['manufacturer']] = 1;
}
$combined = null;
foreach ($cats as $cat => $_) {
    foreach ($makes as $make => $__) {
        $needle = '/api/listings?' . http_build_query(['category' => $cat, 'make' => $make, 'pageSize' => 100]);
        $res = fm_api($base, $needle);
        if (($res['totalCount'] ?? 0) > 0) {
            $bad = 0;
            foreach ($res['listings'] ?? [] as $r) {
                $dbRow = $byId[(int) $r['id']] ?? null;
                if (!$dbRow || $dbRow['category'] !== $cat || $dbRow['manufacturer'] !== $make) {
                    $bad++;
                }
            }
            $combined = "category={$cat}&make={$make}";
            fm_check("combined {$combined}", $bad === 0, 'total=' . $res['totalCount'] . ', mismatched=' . $bad);
            break 2;
        }
    }
}
if ($combined === null) {
    fm_skip('combined filters', 'no category/make pair has rows');
}

/* ---------------------------------------------------------------- *
 * Detail payload + global contact links
 * ---------------------------------------------------------------- */
echo "\nDetail and contact links\n";
$sampleId = (int) ($ids1[0] ?? 0);
$detail = fm_api($base, '/api/listings/' . $sampleId);
$L = $detail['listing'] ?? null;
fm_check('detail page returns the listing', $L !== null && (int) ($L['id'] ?? 0) === $sampleId);
fm_check('detail carries photos', !empty($L['images']) && is_array($L['images']), count($L['images'] ?? []) . ' photo(s)');
fm_check('detail carries a seller block', !empty($L['seller']['name']) || !empty($L['dealer']), (string) ($L['seller']['name'] ?? $L['dealer'] ?? ''));
fm_check('detail carries price or an explicit label', isset($L['price']) || !empty($L['priceLabel']));
fm_check('detail carries a location', !empty($L['location']), (string) ($L['location'] ?? ''));
fm_check('detail carries provenance', !empty($L['dataOrigin']) && isset($L['sourceAuthorized']), (string) ($L['dataOrigin'] ?? ''));

$home = @file_get_contents($base . '/');
fm_check('home page links the phone number', str_contains((string) $home, 'tel:+19134897118'));
fm_check('home page links the contact email', str_contains((string) $home, 'mailto:c9919145@gmail.com'));

echo "\n" . str_repeat('=', 72) . "\n";
echo "{$pass} passed, {$fail} failed, {$skip} skipped\n";
exit($fail === 0 ? 0 : 1);
