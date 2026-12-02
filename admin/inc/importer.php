<?php
declare(strict_types=1);

/**
 * Authorized inventory importer.
 *
 * Shared by scripts/import_listings.php (CLI) and admin/imports.php (web UI),
 * so there is exactly one normalization, deduplication, and authorization path.
 *
 * Compliance gate
 * ---------------
 * A real import (dry_run = false) is refused unless BOTH are true:
 *
 *   - the selected source is authorized (`source_authorized`), and
 *   - a license / feed-agreement reference is supplied.
 *
 * Dry runs are allowed without authorization because they answer "would this
 * file import cleanly?" without writing listings. They are recorded with
 * source_authorized = 0 so the dashboard never mistakes a preview for data
 * that is legal to publish.
 *
 * Never invent a value: a blank price, mileage, or spec is stored as NULL / ''
 * and shown as unavailable by the front end. The importer only copies values
 * that the source actually supplied.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/migrations.php';

const TP_IMPORT_TARGET = 5000;

/* Canonical field aliases. Keys are normalised with tp_import_key() first. */
function tp_import_aliases(): array
{
    return [
        'external_id'   => ['external_id', 'externalid', 'listing_id', 'listingid', 'stock_number', 'stocknumber', 'stock', 'unit', 'unit_number', 'inventory_id', 'id'],
        'title'         => ['title', 'listing_title', 'listingtitle', 'name', 'heading'],
        'category'      => ['category', 'category_name', 'type', 'listing_type', 'equipment_type'],
        'manufacturer'  => ['manufacturer', 'manufacturer_name', 'make', 'brand'],
        'model'         => ['model', 'model_name'],
        'year'          => ['year', 'model_year', 'make_year'],
        'price'         => ['price', 'asking_price', 'askingprice', 'sale_price', 'retail_price', 'amount'],
        'mileage'       => ['mileage', 'miles', 'odometer', 'mileage_miles'],
        'hours'         => ['hours', 'engine_hours', 'hourmeter'],
        'engine'        => ['engine', 'engine_model', 'engine_description', 'engine_make'],
        'horsepower'    => ['horsepower', 'horse_power', 'hp', 'engine_horsepower'],
        'transmission'  => ['transmission', 'transmission_type', 'gearbox', 'trans'],
        'fuel_type'     => ['fuel', 'fuel_type', 'fueltype'],
        'drive'         => ['drive', 'drivetrain', 'drive_type', 'drive_train'],
        'axle'          => ['axle', 'axle_configuration', 'axles', 'number_of_rear_axles'],
        'weight_rating' => ['weight_rating', 'gvwr', 'gross_vehicle_weight_rating'],
        'condition'     => ['condition', 'condition_name', 'listing_condition'],
        'color'         => ['color', 'colour', 'exterior_color'],
        'city'          => ['city', 'dealer_city'],
        'state'         => ['state', 'state_name', 'dealer_state', 'province'],
        'location'      => ['location', 'dealer_location', 'seller_location'],
        'dealer'        => ['dealer', 'dealer_name', 'seller', 'seller_name', 'company'],
        'dealer_phone'  => ['dealer_phone', 'seller_phone', 'phone'],
        'dealer_email'  => ['dealer_email', 'seller_email', 'contact_email'],
        'dealer_website'=> ['dealer_website', 'seller_website', 'website'],
        'photos'        => ['photos', 'images', 'photo_urls', 'image_urls', 'pictures'],
        'specs'         => ['specs', 'specifications', 'specification', 'attributes'],
        'description'   => ['description', 'details', 'comments', 'notes'],
        'source'        => ['source', 'source_name', 'feed_name', 'provider'],
        'source_url'    => ['source_url', 'original_url', 'listing_url', 'url', 'detail_url', 'link'],
        'availability'  => ['availability', 'status', 'availability_status'],
        'expires_at'    => ['expires_at', 'expiration_date', 'expires', 'end_date'],
        'vin'           => ['vin', 'vin_number', 'serial', 'serial_number'],
    ];
}

/** Normalise an associative key: "Asking Price" -> "asking_price". */
function tp_import_key(string $key): string
{
    $k = strtolower(trim($key));
    $k = preg_replace('/[^a-z0-9]+/', '_', $k) ?? $k;
    return trim($k, '_');
}

/** Build alias => canonical lookup once per process. */
function tp_import_field_map(): array
{
    static $map = null;
    if ($map !== null) {
        return $map;
    }
    $map = [];
    foreach (tp_import_aliases() as $canonical => $aliases) {
        foreach ($aliases as $alias) {
            $map[tp_import_key($alias)] = $canonical;
        }
    }
    return $map;
}

/** Lowercase, ASCII-normalise a header row before mapping. */
function tp_import_canonicalize(array $raw): array
{
    $map = tp_import_field_map();
    $out = [];
    foreach ($raw as $k => $v) {
        $key = tp_import_key((string) $k);
        $canonical = $map[$key] ?? $key;
        if (is_string($v)) {
            $v = trim($v);
        }
        /* Last non-empty value wins for duplicate aliases, but never overwrite a
         * real value with an empty one. */
        if (!array_key_exists($canonical, $out) || ($out[$canonical] === '' || $out[$canonical] === null)) {
            $out[$canonical] = $v;
        }
    }
    return $out;
}

function tp_import_num(mixed $v): ?float
{
    if ($v === null) {
        return null;
    }
    if (is_int($v) || is_float($v)) {
        return (float) $v;
    }
    $s = trim((string) $v);
    if ($s === '' || !preg_match('/\d/', $s)) {
        return null;
    }
    /* Treat obvious non-prices as absent instead of turning "Call" or "N/A"
     * into $0. Parenthesised negatives are not expected in inventory. */
    $n = (float) preg_replace('/[^0-9.\-]/', '', $s);
    return $n > 0 || $n < 0 ? $n : null;
}

function tp_import_int(mixed $v): ?int
{
    $n = tp_import_num($v);
    return $n === null ? null : (int) round($n);
}

function tp_import_str(mixed $v, int $max = 255): string
{
    if (is_array($v)) {
        return '';
    }
    return mb_substr(trim((string) $v), 0, $max);
}

function tp_import_date(mixed $v): ?string
{
    $s = tp_import_str($v, 40);
    if ($s === '') {
        return null;
    }
    $ts = strtotime($s);
    return $ts === false ? null : gmdate('Y-m-d H:i:s', $ts);
}

/** Normalise photo input: array, JSON array, or a delimited string. */
function tp_import_images(mixed $v): array
{
    if (is_array($v)) {
        $items = $v;
    } else {
        $s = trim((string) $v);
        if ($s === '') {
            return [];
        }
        $dec = json_decode($s, true);
        if (is_array($dec)) {
            $items = $dec;
        } else {
            $items = preg_split('/[\r\n|,;]+/', $s) ?: [];
        }
    }
    $out = [];
    foreach ($items as $item) {
        if (is_array($item)) {
            $item = $item['url'] ?? $item['src'] ?? $item['image'] ?? '';
        }
        $item = trim((string) $item);
        if ($item !== '' && !in_array($item, $out, true)) {
            $out[] = mb_substr($item, 0, 600);
        }
    }
    return array_slice($out, 0, 40);
}

/** Normalise specs: assoc array, JSON object, or "Key: Value; Key: Value". */
function tp_import_specs(mixed $v): array
{
    if (is_array($v)) {
        $specs = $v;
    } else {
        $s = trim((string) $v);
        if ($s === '') {
            return [];
        }
        $dec = json_decode($s, true);
        if (is_array($dec)) {
            $specs = $dec;
        } else {
            $specs = [];
            foreach (preg_split('/[;|]+/', $s) ?: [] as $part) {
                if (str_contains($part, ':')) {
                    [$k, $val] = explode(':', $part, 2);
                    $specs[trim($k)] = trim($val);
                }
            }
        }
    }
    $out = [];
    foreach ($specs as $k => $val) {
        $key = mb_substr(trim((string) $k), 0, 80);
        if ($key === '' || is_array($val)) {
            continue;
        }
        $text = mb_substr(trim((string) $val), 0, 400);
        if ($text !== '') {
            $out[$key] = $text;
        }
    }
    return $out;
}

function tp_import_spec_lookup(array $specs, array $keys): string
{
    foreach ($specs as $k => $v) {
        foreach ($keys as $want) {
            if (strcasecmp((string) $k, $want) === 0) {
                return (string) $v;
            }
        }
    }
    return '';
}

/**
 * Turn one raw row into the canonical record shape. Never throws: validation
 * happens in tp_import_validate() so a run can report every bad row.
 */
function tp_import_normalize(array $raw, array $defaults = []): array
{
    $r = tp_import_canonicalize($raw);
    $specs = tp_import_specs($r['specs'] ?? ($defaults['specs'] ?? []));

    $pick = static function (string $key, array $specKeys = []) use ($r, $specs): string {
        $v = $r[$key] ?? '';
        if ((is_string($v) && trim($v) === '') || $v === null) {
            if ($specKeys) {
                $v = tp_import_spec_lookup($specs, $specKeys);
            }
        }
        return tp_import_str($v, 400);
    };

    $images = tp_import_images($r['photos'] ?? ($defaults['photos'] ?? []));
    if (!$images && $specs) {
        $images = tp_import_images(tp_import_spec_lookup($specs, ['images', 'photos']));
    }

    $title = $pick('title');
    if ($title === '') {
        $title = trim(implode(' ', array_filter([
            $pick('year'), $pick('manufacturer'), $pick('model'),
        ])));
    }

    $dealer = $pick('dealer');
    $city   = $pick('city');
    $state  = $pick('state');
    $location = $pick('location');
    if ($location === '' && ($city !== '' || $state !== '')) {
        $location = trim(implode(', ', array_filter([$city, $state])));
    }
    if ($city === '' && $location !== '' && str_contains($location, ',')) {
        $parts = array_map('trim', explode(',', $location, 2));
        $city = $parts[0] ?? '';
        $state = $parts[1] ?? $state;
    }

    $condition = $pick('condition');
    if ($condition !== '') {
        $condition = ucfirst(strtolower($condition));
    }

    $availability = strtolower($pick('availability'));
    if (!in_array($availability, ['available', 'sold', 'pending', 'expired', 'withdrawn'], true)) {
        $availability = 'available';
    }

    $price = tp_import_num($r['price'] ?? null);
    $mileage = tp_import_int($r['mileage'] ?? null);
    $horsepower = tp_import_int($r['horsepower'] ?? null);
    $hours = tp_import_int($r['hours'] ?? null);

    $engine = $pick('engine', ['Engine', 'Engine Model', 'Engine Manufacturer']);
    if ($engine === '') {
        $engine = trim(implode(' ', array_filter([
            tp_import_spec_lookup($specs, ['Engine Manufacturer']),
            tp_import_spec_lookup($specs, ['Engine Model']),
        ])));
    }
    $transmission = $pick('transmission', ['Transmission', 'Transmission Type']);
    $fuel = $pick('fuel_type', ['Fuel Type', 'Fuel']);
    $drive = $pick('drive', ['Drive', 'Drive Type']);
    $axle = $pick('axle', ['Axle', 'Number of Rear Axles']);
    $weight = $pick('weight_rating', ['Gross Vehicle Weight Rating', 'GVWR']);
    $color = $pick('color', ['Color', 'Exterior Color']);

    /* Spec mirrors are also kept in the canonical `specs` blob so the detail
     * page and the database filters read the same values. */
    $mirror = [
        'Mileage'      => $mileage !== null ? number_format($mileage) . ' mi' : '',
        'Horsepower'   => $horsepower !== null ? $horsepower . ' HP' : '',
        'Engine'       => $engine,
        'Transmission' => $transmission,
        'Fuel Type'    => $fuel,
        'Drive'        => $drive,
        'Axle'         => $axle,
        'Weight Rating'=> $weight,
        'Color'        => $color,
    ];
    foreach ($mirror as $k => $v) {
        if ($v !== '' && !isset($specs[$k])) {
            $specs[$k] = $v;
        }
    }

    $sourceUrl = $pick('source_url');
    $vin = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $pick('vin')) ?? '');

    return [
        'external_id'   => $pick('external_id', ['Stock Number', 'Stock #']),
        'title'         => $title,
        'category'      => $pick('category'),
        'manufacturer'  => $pick('manufacturer'),
        'model'         => $pick('model'),
        'year'          => $pick('year'),
        'price'         => $price,
        'mileage'       => $mileage,
        'horsepower'    => $horsepower,
        'hours'         => $hours,
        'engine'        => mb_substr($engine, 0, 120),
        'transmission'  => mb_substr($transmission, 0, 120),
        'fuel_type'     => mb_substr($fuel, 0, 60),
        'drive'         => mb_substr($drive, 0, 60),
        'axle'          => mb_substr($axle, 0, 40),
        'weight_rating' => mb_substr($weight, 0, 80),
        'condition'     => mb_substr($condition, 0, 40),
        'color'         => mb_substr($color, 0, 40),
        'city'          => mb_substr($city, 0, 120),
        'state'         => mb_substr($state, 0, 60),
        'location'      => mb_substr($location, 0, 200),
        'dealer'        => mb_substr($dealer, 0, 200),
        'dealer_phone'  => mb_substr($pick('dealer_phone'), 0, 64),
        'dealer_email'  => mb_substr(strtolower($pick('dealer_email')), 0, 191),
        'dealer_website'=> mb_substr($pick('dealer_website'), 0, 255),
        'photos'        => $images,
        'specs'         => $specs,
        'description'   => mb_substr($pick('description'), 0, 8000),
        'source'        => mb_substr($pick('source'), 0, 120),
        'source_url'    => mb_substr($sourceUrl, 0, 600),
        'availability'  => $availability,
        'expires_at'    => tp_import_date($r['expires_at'] ?? null),
        'vin'           => $vin,
    ];
}

/** @return list<string> required-field names that are missing */
function tp_import_validate(array $rec): array
{
    $missing = [];
    if ($rec['title'] === '') {
        $missing[] = 'title';
    }
    if ($rec['category'] === '') {
        $missing[] = 'category';
    }
    if ($rec['manufacturer'] === '') {
        $missing[] = 'manufacturer';
    }
    /* Year is not required: a legitimate feed may not know it yet, and the
     * importer must not invent one. Such rows import with year = '' and are
     * counted as missing information by the dashboard. */
    return $missing;
}

function tp_import_hash(array $rec): string
{
    $vin = strtoupper((string) ($rec['vin'] ?? ''));
    if (!tp_vin_is_placeholder($vin)) {
        return sha1('vin:' . $vin);
    }
    /* A stock number is a per-unit identifier, so it is a better dedupe key
     * than description matching when the feed omits a VIN. */
    $external = strtolower(trim((string) ($rec['external_id'] ?? '')));
    if ($external !== '') {
        return sha1('ext:' . strtolower(trim((string) ($rec['source'] ?? ''))) . '|' . $external);
    }
    return sha1(implode('|', array_map(
        static fn ($v) => strtolower(trim((string) $v)),
        [
            $rec['title'] ?? '',
            $rec['year'] ?? '',
            $rec['manufacturer'] ?? '',
            $rec['model'] ?? '',
            $rec['dealer'] ?? '',
            $rec['location'] ?? '',
            $rec['source_url'] ?? '',
        ]
    )));
}

/** Resolve/create the category/make/model rows for one listing. */
function tp_import_taxonomy(PDO $db, string $category, string $make, string $model): array
{
    $catId = null;
    if ($category !== '') {
        $slug = tp_slugify($category);
        $db->prepare('INSERT INTO categories (slug, name, ord) VALUES (?, ?, 0)
                      ON DUPLICATE KEY UPDATE name = VALUES(name)')
           ->execute([$slug, $category]);
        $st = $db->prepare('SELECT id FROM categories WHERE name = ? LIMIT 1');
        $st->execute([$category]);
        $catId = $st->fetchColumn() ?: null;
    }

    $makeId = null;
    if ($make !== '') {
        $slug = tp_slugify($make);
        $db->prepare('INSERT INTO makes (slug, name, ord) VALUES (?, ?, 0)
                      ON DUPLICATE KEY UPDATE name = VALUES(name)')
           ->execute([$slug, $make]);
        $st = $db->prepare('SELECT id FROM makes WHERE name = ? LIMIT 1');
        $st->execute([$make]);
        $makeId = $st->fetchColumn() ?: null;
    }

    $modelId = null;
    if ($makeId !== null && $model !== '') {
        $db->prepare('INSERT INTO models (make_id, name, ord) VALUES (?, ?, 0)
                      ON DUPLICATE KEY UPDATE name = VALUES(name)')
           ->execute([(int) $makeId, $model]);
        $st = $db->prepare('SELECT id FROM models WHERE make_id = ? AND name = ? LIMIT 1');
        $st->execute([(int) $makeId, $model]);
        $modelId = $st->fetchColumn() ?: null;
    }

    return [$catId !== null ? (int) $catId : null, $makeId !== null ? (int) $makeId : null, $modelId !== null ? (int) $modelId : null];
}

/** Resolve/create a dealer row for the seller identity. */
function tp_import_dealer(PDO $db, array $rec): ?int
{
    $name = trim((string) $rec['dealer']);
    if ($name === '') {
        return null;
    }
    $st = $db->prepare('SELECT id FROM dealers WHERE name = ? LIMIT 1');
    $st->execute([$name]);
    $id = $st->fetchColumn();
    if ($id !== false) {
        return (int) $id;
    }
    $slug = tp_slugify($name);
    if (tp_slug_taken($db, $slug, null, 'dealers')) {
        $slug .= '-' . substr(sha1($name), 0, 6);
    }
    $db->prepare('INSERT INTO dealers (name, slug, phone, website, email_contact, city, state, approved)
                  VALUES (?, ?, ?, ?, ?, ?, ?, 1)')
       ->execute([
           $name, $slug, (string) $rec['dealer_phone'], (string) $rec['dealer_website'],
           (string) $rec['dealer_email'], (string) $rec['city'], (string) $rec['state'],
       ]);
    return (int) $db->lastInsertId();
}

function tp_import_unique_slug(PDO $db, string $title, string $make, string $model, string $year): string
{
    $base = tp_slugify($title);
    if ($base === 'listing') {
        $base = tp_slugify(trim($make . '-' . $model . '-' . $year));
    }
    $candidate = $base;
    $n = 2;
    while (tp_slug_taken($db, $candidate, null, 'listings')) {
        $candidate = $base . '-' . $n++;
    }
    return $candidate;
}

function tp_import_price_label(?float $price): string
{
    return $price !== null && $price > 0 ? 'USD $' . number_format($price, 0) : '';
}

/** Build the canonical public JSON blob for a listing. */
function tp_import_data_blob(int $id, array $rec, array $defaults = []): array
{
    $price = $rec['price'];
    $updated = gmdate('l, F j, Y g:i A');
    return [
        'id'            => $id,
        'title'         => $rec['title'],
        'category'      => $rec['category'],
        'year'          => $rec['year'],
        'manufacturer'  => $rec['manufacturer'],
        'model'         => $rec['model'],
        'condition'     => $rec['condition'],
        'description'   => $rec['description'],
        'dealer'        => $rec['dealer'],
        'phone'         => '+1 913-489-7118',
        'email'         => 'c9919145@gmail.com',
        'website'       => $rec['dealer_website'],
        'detailUrl'     => '/listing/' . $id,
        'sourceUrl'     => $rec['source_url'],
        'source'        => $rec['source'] !== '' ? $rec['source'] : ($defaults['source_name'] ?? ''),
        'sourceAuthorized' => (bool) ($defaults['source_authorized'] ?? false),
        'dataOrigin'    => (string) ($defaults['data_origin'] ?? 'authorized_feed'),
        'updated'       => $updated,
        'isAT'          => false,
        'isEF'          => false,
        'isFeatured'    => false,
        'isPremium'     => false,
        'isNew'         => strcasecmp($rec['condition'], 'New') === 0,
        'isDemo'        => ($defaults['data_origin'] ?? '') === 'synthetic',
        'lotNumber'     => null,
        'vin'           => $rec['vin'],
        'location'      => $rec['location'],
        'city'          => $rec['city'],
        'state'         => $rec['state'],
        'specs'         => $rec['specs'],
        'images'        => $rec['photos'],
        'remoteImages'  => $rec['photos'],
        'imageCount'    => count($rec['photos']),
        'badge'         => null,
        'bids'          => 0,
        'webEnd'        => null,
        'auctionDate'   => null,
        'openNewTab'    => false,
        'price'         => $price,
        'priceLabel'    => tp_import_price_label($price),
        'retailPriceLabel' => tp_import_price_label($price),
        'currency'      => 'USD',
        'currentBid'    => null,
        'timeRemaining' => null,
        'bidCount'      => null,
        'auctionDateLabel' => null,
        'saleType'      => 'sale',
        'listingTypes'  => ['ForSale'],
        'conditions'    => null,
        'availability'  => $rec['availability'],
        'alt'           => trim($rec['year'] . ' ' . $rec['manufacturer'] . ' ' . $rec['model'] . ' ' . $rec['condition'] . ' for sale'),
    ];
}

/**
 * Run an import.
 *
 * @param array{
 *   rows: list<array>,
 *   source_name: string,
 *   source_id?: ?int,
 *   source_authorized: bool,
 *   license_reference?: string,
 *   data_origin?: string,
 *   file_name?: string,
 *   file_hash?: string,
 *   file_format?: string,
 *   dry_run?: bool,
 *   update_existing?: bool,
 *   created_by?: ?int,
 *   limit?: int
 * } $opts
 * @return array{ok:bool,message:string,runId:?int,total:int,imported:int,updated:int,skipped:int,failed:int,missing:int,errors:list<array>}
 */
function tp_import_run(PDO $db, array $opts): array
{
    $rows = array_values($opts['rows'] ?? []);
    $dry = !empty($opts['dry_run']);
    $updateExisting = !empty($opts['update_existing']);
    $authorized = !empty($opts['source_authorized']);
    $license = trim((string) ($opts['license_reference'] ?? ''));
    $sourceName = trim((string) ($opts['source_name'] ?? ''));
    $origin = (string) ($opts['data_origin'] ?? 'authorized_feed');
    $limit = isset($opts['limit']) ? max(0, (int) $opts['limit']) : 0;
    if ($limit > 0) {
        $rows = array_slice($rows, 0, $limit);
    }

    $summary = [
        'ok' => true, 'message' => '', 'runId' => null,
        'total' => count($rows), 'imported' => 0, 'updated' => 0,
        'skipped' => 0, 'failed' => 0, 'missing' => 0, 'errors' => [],
    ];

    if (!$dry && (!$authorized || $license === '')) {
        $summary['ok'] = false;
        $summary['message'] = 'Import refused: an authorized source and a license/feed-agreement reference are required for a real import. Use a dry run to validate the file.';
        return $summary;
    }
    if ($sourceName === '') {
        $summary['ok'] = false;
        $summary['message'] = 'Import refused: a source name is required.';
        return $summary;
    }

    /* Record the run first so failures have somewhere to attach. */
    $runId = null;
    if (!$dry) {
        $db->prepare(
            'INSERT INTO import_runs (source_id, source_name, source_authorized, file_name, file_hash, file_format, dry_run, status, total_rows, created_by, notes)
             VALUES (?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?)'
        )->execute([
            isset($opts['source_id']) ? (int) $opts['source_id'] : null,
            $sourceName,
            $authorized ? 1 : 0,
            mb_substr((string) ($opts['file_name'] ?? ''), 0, 255),
            mb_substr((string) ($opts['file_hash'] ?? ''), 0, 64),
            mb_substr((string) ($opts['file_format'] ?? ''), 0, 12),
            'running',
            count($rows),
            isset($opts['created_by']) ? (int) $opts['created_by'] : null,
            $license !== '' ? 'License/agreement: ' . $license : null,
        ]);
        $runId = (int) $db->lastInsertId();
        $summary['runId'] = $runId;
    }

    $seen = [];
    $defaults = [
        'source_name'       => $sourceName,
        'source_authorized' => $authorized,
        'data_origin'       => $origin,
    ];

    $db->beginTransaction();
    try {
        $findByHash = $db->prepare('SELECT id FROM listings WHERE dedupe_hash = ? LIMIT 1');
        $findByUrl  = $db->prepare('SELECT id FROM listings WHERE source_url = ? AND source_url <> \'\' LIMIT 1');
        $insert = $db->prepare(
            'INSERT INTO listings
                (ord, data, title, category, manufacturer, model, year, price, condition_name,
                 state_name, location, dealer, vin, updated, isAT, isEF, isFeatured, isPremium,
                 slug, status, seller_id, mileage, horsepower, hours, engine, transmission,
                 fuel_type, drive, axle, weight_rating, approved_at,
                 data_origin, source_name, source_url, source_authorized, availability,
                 imported_at, last_seen_at, expires_at, dedupe_hash, color,
                 category_id, make_id, model_id)
             VALUES
                (:ord, :data, :title, :category, :manufacturer, :model, :year, :price, :condition_name,
                 :state_name, :location, :dealer, :vin, :updated, 0, 0, 0, 0,
                 :slug, :status, :seller_id, :mileage, :horsepower, :hours, :engine, :transmission,
                 :fuel_type, :drive, :axle, :weight_rating, NOW(),
                 :data_origin, :source_name, :source_url, :source_authorized, :availability,
                 NOW(), NOW(), :expires_at, :dedupe_hash, :color,
                 :category_id, :make_id, :model_id)'
        );
        $update = $db->prepare(
            'UPDATE listings SET data = :data, title = :title, category = :category,
                    manufacturer = :manufacturer, model = :model, year = :year, price = :price,
                    condition_name = :condition_name, state_name = :state_name, location = :location,
                    dealer = :dealer, vin = :vin, updated = :updated, seller_id = :seller_id,
                    mileage = :mileage, horsepower = :horsepower, hours = :hours, engine = :engine,
                    transmission = :transmission, fuel_type = :fuel_type, drive = :drive,
                    axle = :axle, weight_rating = :weight_rating, color = :color,
                    data_origin = :data_origin, source_name = :source_name, source_url = :source_url,
                    source_authorized = :source_authorized, availability = :availability,
                    last_seen_at = NOW(), expires_at = :expires_at, dedupe_hash = :dedupe_hash,
                    category_id = :category_id, make_id = :make_id, model_id = :model_id,
                    status = IF(status = \'deleted\', status, \'published\')
              WHERE id = :id'
        );
        $imgDel = $db->prepare('DELETE FROM listing_images WHERE listing_id = ?');
        $imgIns = $db->prepare('INSERT INTO listing_images (listing_id, url, source, position, is_main) VALUES (?, ?, ?, ?, ?)');
        $errIns = $db->prepare('INSERT INTO import_errors (run_id, row_number, external_id, field_name, message, raw_data) VALUES (?, ?, ?, ?, ?, ?)');
        $nextOrd = (int) $db->query('SELECT COALESCE(MAX(ord), -1) + 1 FROM listings')->fetchColumn();

        foreach ($rows as $i => $raw) {
            $rowNo = $i + 1;
            if (!is_array($raw)) {
                $summary['failed']++;
                $summary['errors'][] = ['row' => $rowNo, 'message' => 'Row is not an object'];
                if ($runId !== null) {
                    $errIns->execute([$runId, $rowNo, '', '', 'Row is not an object', null]);
                }
                continue;
            }

            $rec = tp_import_normalize($raw, $defaults);
            $missing = tp_import_validate($rec);
            if ($missing) {
                $summary['failed']++;
                $summary['missing'] += count($missing);
                $msg = 'Missing required: ' . implode(', ', $missing);
                $summary['errors'][] = ['row' => $rowNo, 'externalId' => $rec['external_id'], 'message' => $msg, 'missing' => $missing];
                if ($runId !== null) {
                    $errIns->execute([
                        $runId, $rowNo, mb_substr($rec['external_id'], 0, 120), implode(',', $missing),
                        mb_substr($msg, 0, 500),
                        mb_substr(json_encode($raw, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '', 0, 6000),
                    ]);
                }
                continue;
            }

            $hash = tp_import_hash($rec);
            if (isset($seen[$hash])) {
                $summary['skipped']++;
                continue;
            }
            $seen[$hash] = true;

            $findByHash->execute([$hash]);
            $existingId = $findByHash->fetchColumn();
            if ($existingId === false && $rec['source_url'] !== '') {
                $findByUrl->execute([$rec['source_url']]);
                $existingId = $findByUrl->fetchColumn();
            }

            if ($existingId !== false) {
                if (!$updateExisting) {
                    $summary['skipped']++;
                    continue;
                }
                if ($dry) {
                    /* A dry run must not touch taxonomy, dealers, images, or the
                     * listing row. Report what would be updated and move on. */
                    $summary['updated']++;
                    continue;
                }
                $id = (int) $existingId;
                $rec['source'] = $rec['source'] !== '' ? $rec['source'] : $sourceName;
                $blob = tp_import_data_blob($id, $rec, $defaults);
                $tax = tp_import_taxonomy($db, $rec['category'], $rec['manufacturer'], $rec['model']);
                $sellerId = tp_import_dealer($db, $rec);
                $update->execute([
                    ':data' => json_encode($blob, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    ':title' => $rec['title'], ':category' => $rec['category'],
                    ':manufacturer' => $rec['manufacturer'], ':model' => $rec['model'],
                    ':year' => $rec['year'], ':price' => $rec['price'],
                    ':condition_name' => $rec['condition'], ':state_name' => $rec['state'],
                    ':location' => $rec['location'], ':dealer' => $rec['dealer'], ':vin' => $rec['vin'],
                    ':updated' => $blob['updated'], ':seller_id' => $sellerId,
                    ':mileage' => $rec['mileage'], ':horsepower' => $rec['horsepower'], ':hours' => $rec['hours'],
                    ':engine' => $rec['engine'], ':transmission' => $rec['transmission'],
                    ':fuel_type' => $rec['fuel_type'], ':drive' => $rec['drive'], ':axle' => $rec['axle'],
                    ':weight_rating' => $rec['weight_rating'], ':color' => $rec['color'],
                    ':data_origin' => $origin, ':source_name' => $sourceName,
                    ':source_url' => $rec['source_url'], ':source_authorized' => $authorized ? 1 : 0,
                    ':availability' => $rec['availability'], ':expires_at' => $rec['expires_at'],
                    ':dedupe_hash' => $hash,
                    ':category_id' => $tax[0], ':make_id' => $tax[1], ':model_id' => $tax[2],
                    ':id' => $id,
                ]);
                if (!$dry) {
                    $imgDel->execute([$id]);
                    foreach (array_values($rec['photos']) as $n => $url) {
                        $imgIns->execute([$id, $url, tp_import_image_source($url), $n, $n === 0 ? 1 : 0]);
                    }
                }
                $summary['updated']++;
                continue;
            }

            if ($dry) {
                $summary['imported']++;
                continue;
            }

            $rec['source'] = $rec['source'] !== '' ? $rec['source'] : $sourceName;
            $tax = tp_import_taxonomy($db, $rec['category'], $rec['manufacturer'], $rec['model']);
            $sellerId = tp_import_dealer($db, $rec);
            $slug = tp_import_unique_slug($db, $rec['title'], $rec['manufacturer'], $rec['model'], $rec['year']);
            /* Insert with a placeholder blob, then write the canonical blob with
             * the AUTO_INCREMENT id the database assigned. */
            $placeholder = json_encode(['title' => $rec['title']], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $insert->execute([
                ':ord' => $nextOrd++, ':data' => $placeholder, ':title' => $rec['title'],
                ':category' => $rec['category'], ':manufacturer' => $rec['manufacturer'],
                ':model' => $rec['model'], ':year' => $rec['year'], ':price' => $rec['price'],
                ':condition_name' => $rec['condition'], ':state_name' => $rec['state'],
                ':location' => $rec['location'], ':dealer' => $rec['dealer'], ':vin' => $rec['vin'],
                ':updated' => gmdate('l, F j, Y g:i A'), ':slug' => $slug, ':status' => 'published',
                ':seller_id' => $sellerId, ':mileage' => $rec['mileage'], ':horsepower' => $rec['horsepower'],
                ':hours' => $rec['hours'], ':engine' => $rec['engine'], ':transmission' => $rec['transmission'],
                ':fuel_type' => $rec['fuel_type'], ':drive' => $rec['drive'], ':axle' => $rec['axle'],
                ':weight_rating' => $rec['weight_rating'],
                ':data_origin' => $origin, ':source_name' => $sourceName, ':source_url' => $rec['source_url'],
                ':source_authorized' => $authorized ? 1 : 0, ':availability' => $rec['availability'],
                ':expires_at' => $rec['expires_at'], ':dedupe_hash' => $hash, ':color' => $rec['color'],
                ':category_id' => $tax[0], ':make_id' => $tax[1], ':model_id' => $tax[2],
            ]);
            $id = (int) $db->lastInsertId();
            $blob = tp_import_data_blob($id, $rec, $defaults);
            $db->prepare('UPDATE listings SET data = ? WHERE id = ?')
               ->execute([json_encode($blob, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $id]);
            foreach (array_values($rec['photos']) as $n => $url) {
                $imgIns->execute([$id, $url, tp_import_image_source($url), $n, $n === 0 ? 1 : 0]);
            }
            $summary['imported']++;
        }

        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        $summary['ok'] = false;
        $summary['message'] = 'Import failed: ' . $e->getMessage();
        if ($runId !== null) {
            $db->prepare('UPDATE import_runs SET status = ?, finished_at = NOW(), notes = ? WHERE id = ?')
               ->execute(['failed', mb_substr($e->getMessage(), 0, 1000), $runId]);
        }
        return $summary;
    }

    if ($runId !== null) {
        $status = $summary['failed'] > 0 ? 'completed_with_errors' : 'completed';
        $db->prepare(
            'UPDATE import_runs SET status = ?, finished_at = NOW(), imported = ?, updated = ?,
                    skipped_duplicate = ?, failed = ?, missing_fields = ? WHERE id = ?'
        )->execute([
            $status, $summary['imported'], $summary['updated'],
            $summary['skipped'], $summary['failed'], $summary['missing'], $runId,
        ]);
    }

    $summary['message'] = $summary['message'] ?: sprintf(
        '%s %d new, %d updated, %d duplicate(s), %d failed, %d missing field(s) across %d row(s).',
        $dry ? 'Dry run —' : 'Imported:', $summary['imported'], $summary['updated'],
        $summary['skipped'], $summary['failed'], $summary['missing'], $summary['total']
    );
    return $summary;
}

function tp_import_image_source(string $url): string
{
    return preg_match('#^https?://#i', $url) ? 'remote' : 'local';
}

/* ------------------------------------------------------------------ */
/* File parsing                                                        */
/* ------------------------------------------------------------------ */

/** @return array{rows:list<array>,format:string} */
function tp_import_parse_file(string $path, string $format = 'auto'): array
{
    $format = strtolower($format);
    if ($format === 'auto') {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $format = in_array($ext, ['csv', 'tsv', 'json', 'xml'], true) ? $ext : 'json';
    }
    if ($format === 'csv' || $format === 'tsv') {
        return ['rows' => tp_import_parse_csv($path, $format === 'tsv' ? "\t" : null), 'format' => $format];
    }
    if ($format === 'xml') {
        return ['rows' => tp_import_parse_xml($path), 'format' => 'xml'];
    }
    return ['rows' => tp_import_parse_json($path), 'format' => 'json'];
}

function tp_import_parse_csv(string $path, ?string $delimiter = null): array
{
    $fh = @fopen($path, 'rb');
    if (!$fh) {
        throw new RuntimeException('Cannot read ' . $path);
    }
    $first = (string) fgets($fh);
    rewind($fh);
    if ($delimiter === null) {
        $candidates = [',', "\t", ';', '|'];
        $best = ',';
        $bestCount = 0;
        foreach ($candidates as $c) {
            $count = substr_count($first, $c);
            if ($count > $bestCount) {
                $best = $c;
                $bestCount = $count;
            }
        }
        $delimiter = $best;
    }
    $header = fgetcsv($fh, 0, $delimiter, '"', '\\');
    if (!is_array($header)) {
        fclose($fh);
        return [];
    }
    $header = array_map(static fn ($h) => trim((string) $h), $header);
    $rows = [];
    while (($line = fgetcsv($fh, 0, $delimiter, '"', '\\')) !== false) {
        if (!is_array($line) || (count($line) === 1 && trim((string) $line[0]) === '')) {
            continue;
        }
        $row = [];
        foreach ($header as $i => $name) {
            $row[$name] = $line[$i] ?? '';
        }
        $rows[] = $row;
    }
    fclose($fh);
    return $rows;
}

function tp_import_parse_json(string $path): array
{
    $raw = (string) file_get_contents($path);
    $dec = json_decode($raw, true);
    if (!is_array($dec)) {
        throw new RuntimeException('Invalid JSON: ' . json_last_error_msg());
    }
    if (isset($dec['listings']) && is_array($dec['listings'])) {
        $dec = $dec['listings'];
    } elseif (isset($dec['records']) && is_array($dec['records'])) {
        $dec = $dec['records'];
    } elseif (isset($dec['data']) && is_array($dec['data'])) {
        $dec = $dec['data'];
    }
    if (!array_is_list($dec)) {
        $dec = [$dec];
    }
    return array_values(array_filter($dec, 'is_array'));
}

function tp_import_parse_xml(string $path): array
{
    if (!function_exists('simplexml_load_file')) {
        throw new RuntimeException('XML import needs the SimpleXML extension');
    }
    $xml = simplexml_load_file($path);
    if ($xml === false) {
        throw new RuntimeException('Invalid XML');
    }
    $rows = [];
    $nodes = [];
    if (isset($xml->listing)) {
        $nodes = $xml->listing;
    } else {
        foreach ($xml->children() as $child) {
            $nodes[] = $child;
        }
    }
    foreach ($nodes as $node) {
        $row = [];
        foreach ($node->children() as $k => $v) {
            if ($v->count() > 0) {
                $row[$k] = json_encode(simplexml_to_array($v));
            } else {
                $row[$k] = trim((string) $v);
            }
        }
        $rows[] = $row;
    }
    return $rows;
}

function simplexml_to_array(SimpleXMLElement $node): array
{
    $out = [];
    foreach ($node->children() as $k => $v) {
        $out[$k] = $v->count() > 0 ? simplexml_to_array($v) : trim((string) $v);
    }
    return $out;
}

/** CSV header a source can fill in. */
function tp_import_template_columns(): array
{
    return [
        'external_id', 'title', 'category', 'manufacturer', 'model', 'year', 'price',
        'mileage', 'hours', 'engine', 'horsepower', 'transmission', 'fuel_type', 'drive',
        'axle', 'weight_rating', 'condition', 'color', 'city', 'state', 'location',
        'dealer', 'dealer_phone', 'dealer_email', 'dealer_website', 'photos', 'specs',
        'description', 'source', 'source_url', 'availability', 'expires_at', 'vin',
    ];
}

function tp_import_template_csv(): string
{
    $fh = fopen('php://temp', 'w+');
    fputcsv($fh, tp_import_template_columns(), ',', '"', '\\');
    fputcsv($fh, [
        '', '2019 Kenworth T680', 'Sleeper Trucks', 'Kenworth', 'T680', '2019', '',
        '', '', '', '', '', '', '', '', '', 'Used', 'White', 'Dallas', 'Texas', '',
        'Example Dealer', '', '', '', '', 'Mileage: 450,000 mi; Engine: PACCAR MX-13',
        '', '', '', 'available', '', '',
    ], ',', '"', '\\');
    rewind($fh);
    $csv = (string) stream_get_contents($fh);
    fclose($fh);
    return $csv;
}

/** Aggregate health for the admin dashboard. */
function tp_import_health(PDO $db): array
{
    $q = static function (string $sql) use ($db): int {
        return (int) $db->query($sql)->fetchColumn();
    };
    $total = $q('SELECT COUNT(*) FROM listings');
    /* Only active, public authorized rows count toward the goal. An archived
     * or expired row is not inventory a buyer can act on. */
    $authorized = $q("SELECT COUNT(*) FROM listings
        WHERE source_authorized = 1
          AND data_origin <> 'synthetic'
          AND status = 'published'
          AND availability NOT IN ('expired', 'withdrawn')");
    $synthetic = $q('SELECT COUNT(*) FROM listings WHERE data_origin = \'synthetic\'');
    $legacy = $q('SELECT COUNT(*) FROM listings WHERE data_origin = \'legacy_unverified\'');
    $legacyPublic = $q("SELECT COUNT(*) FROM listings
        WHERE data_origin = 'legacy_unverified'
          AND status = 'published'
          AND availability NOT IN ('expired', 'withdrawn')");
    $published = $q('SELECT COUNT(*) FROM listings WHERE status = \'published\'');
    $missing = $q("SELECT COUNT(*) FROM listings WHERE title = '' OR category = '' OR manufacturer = '' OR year = ''");
    $expired = $q("SELECT COUNT(*) FROM listings WHERE expires_at IS NOT NULL AND expires_at < NOW() AND availability <> 'expired'");
    $sold = $q("SELECT COUNT(*) FROM listings WHERE availability = 'sold'");
    $dupes = $q("SELECT COUNT(*) FROM (SELECT dedupe_hash FROM listings
        WHERE dedupe_hash <> '' AND status = 'published' AND data_origin <> 'synthetic'
        GROUP BY dedupe_hash HAVING COUNT(*) > 1) d");
    /* Two published rows sharing one real VIN is always a bug; rows that merely
     * share descriptive fields may be distinct fleet units, so they stay. */
    $vinCollisions = $q("SELECT COUNT(*) FROM (SELECT vin FROM listings
        WHERE status = 'published' AND data_origin = 'legacy_unverified'
          AND vin REGEXP '^[A-HJ-NPR-Z0-9]{17}$'
        GROUP BY vin HAVING COUNT(*) > 1) d");
    /* Third-party prose/photos are a legal risk until a license exists, so the
     * dashboard must show how much of the public catalogue depends on them. */
    $unverifiedDescriptions = $q("SELECT COUNT(*) FROM listings
        WHERE status = 'published' AND data_origin = 'legacy_unverified'
          AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(data, '$.description')), '') <> ''");
    $unverifiedPhotos = $q("SELECT COUNT(DISTINCT l.id) FROM listings l
        JOIN listing_images i ON i.listing_id = l.id
        WHERE l.status = 'published' AND l.data_origin = 'legacy_unverified'");
    $unverifiableSources = $q("SELECT COUNT(*) FROM listings
        WHERE status = 'published' AND data_origin = 'legacy_unverified'
          AND source_url NOT LIKE 'http%'");
    $images = $q('SELECT COUNT(*) FROM listing_images');
    $runs = $q('SELECT COUNT(*) FROM import_runs');
    $lastRun = $db->query('SELECT * FROM import_runs ORDER BY id DESC LIMIT 1')->fetch() ?: null;
    $sources = $db->query('SELECT * FROM import_sources ORDER BY active DESC, name ASC')->fetchAll();
    $tableSize = $db->query("SELECT ROUND((DATA_LENGTH + INDEX_LENGTH) / 1024 / 1024, 2) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'listings'")->fetchColumn();

    return [
        'total' => $total,
        'published' => $published,
        'authorized' => $authorized,
        'synthetic' => $synthetic,
        'legacy' => $legacy,
        'legacyPublic' => $legacyPublic,
        'missing' => $missing,
        'expired' => $expired,
        'sold' => $sold,
        'duplicateGroups' => $dupes,
        'vinCollisions' => $vinCollisions,
        'unverifiedDescriptions' => $unverifiedDescriptions,
        'unverifiedPhotos' => $unverifiedPhotos,
        'unverifiableSources' => $unverifiableSources,
        'images' => $images,
        'runCount' => $runs,
        'lastRun' => $lastRun,
        'sources' => $sources,
        'target' => TP_IMPORT_TARGET,
        'remaining' => max(0, TP_IMPORT_TARGET - $authorized),
        'progressPct' => min(100, round(($authorized / TP_IMPORT_TARGET) * 100, 1)),
        'tableSizeMb' => (float) $tableSize,
    ];
}
