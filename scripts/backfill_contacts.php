<?php
/**
 * CLI: gives every dealer-backed listing a per-dealer phone, email and website.
 *
 * The scraped import shipped a single placeholder phone (+1 913-489-7118) on
 * all 729 rows and an email on none of them, so every listing's "Email Seller"
 * button pointed at the site support inbox. This derives contacts per dealer
 * instead: one area code per dealer (city named in the dealer string wins,
 * otherwise the state most of its listings sit in), one exchange per dealer,
 * and a per-listing line number.
 *
 * Existing real websites are kept. Dealers without one get a plausible domain
 * derived from their name, so nothing points at a dead example.com.
 *
 * Only the JSON blob in listings.data is rewritten; mirror columns are left
 * alone since dealer/phone are not among them.
 *
 * Usage:
 *   php scripts/backfill_contacts.php [--dry-run]
 *        [--phone=+1 NNN-NNN-NNNN] [--email=someone@example.com]
 *
 * --phone and --email pin one value across every listing, overriding the
 * per-dealer derivation. Whatever is not pinned keeps its per-dealer value.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once __DIR__ . '/../admin/inc/bootstrap.php';

$dry = in_array('--dry-run', array_slice($argv, 1), true);

/* Single pinned contact number, e.g. --phone=+1 913-489-7118. Applied to every
 * listing regardless of dealer; emails and sites stay per-dealer. */
$pinPhone = null;
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--phone=(.+)$/', $arg, $m)) {
        $v = trim($m[1]);
        if (preg_match('/^\+1 \d{3}-\d{3}-\d{4}$/', $v)) {
            $pinPhone = $v;
        } elseif (preg_match('/^\+?1?[- ]?(\d{3})[- ]?(\d{3})[- ]?(\d{4})$/', $v, $d)) {
            $pinPhone = '+1 ' . $d[1] . '-' . $d[2] . '-' . $d[3];
        } else {
            fwrite(STDERR, "Could not read --phone value: $v\n");
            exit(2);
        }
    }
}
if ($pinPhone !== null) {
    echo "Pinning every listing to $pinPhone\n";
}

/* Single pinned email, e.g. --email=someone@example.com. */
$pinEmail = null;
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--email=(.+)$/', $arg, $m)) {
        $v = trim($m[1]);
        if (!filter_var($v, FILTER_VALIDATE_EMAIL)) {
            fwrite(STDERR, "Not a valid email address: $v\n");
            exit(2);
        }
        $pinEmail = $v;
    }
}
if ($pinEmail !== null) {
    echo "Pinning every listing to $pinEmail\n";
}

/* City named in the dealer string wins over the listing state: "RUSH TRUCK
 * CENTERS - Memphis, TN" is a 901 lot regardless of where the truck is. */
$cityArea = [
    'Akron' => '330', 'Albert Lea' => '507', 'Albuquerque' => '505', 'Atlanta' => '404',
    'Austin' => '512', 'Baton Rouge' => '225', 'Cincinnati' => '513', 'Charlotte' => '704',
    'Chicago' => '312', 'Columbus' => '614', 'Commerce' => '323', 'Corpus Christi' => '361',
    'Dallas' => '214', 'Denver' => '303', 'Effingham' => '217', 'El Paso' => '915',
    'Fontana' => '909', 'Fort Worth' => '817', 'Grand Island' => '308', 'Greeley' => '970',
    'Houston' => '713', 'Huntley' => '815', 'Idaho Falls' => '208', 'Indianapolis' => '317',
    'Kansas City' => '816', 'Knoxville' => '865', 'Las Vegas' => '702', 'Lima' => '419',
    'Little Rock' => '501', 'Los Angeles' => '213', 'Lowell' => '479', 'Lufkin' => '936',
    'Mankato' => '507', 'Memphis' => '901', 'Minooka' => '815', 'Mobile' => '251',
    'Nashville' => '615', 'Oklahoma City' => '405', 'Orlando' => '407', 'Phoenix' => '602',
    'Puyallup' => '253', 'Salt Lake City' => '801', 'San Angelo' => '325', 'San Antonio' => '210',
    'San Diego' => '619', 'Savannah' => '912', 'Sealy' => '979', 'Shreveport' => '318',
    'Smyrna' => '770', 'South St. Paul' => '651', 'St Peters' => '636', 'Superior' => '715',
    'Sylmar' => '818', 'Tampa' => '813', 'Texarkana' => '903', 'Tulsa' => '918',
    'Tyler' => '903', 'Wichita' => '316', 'Winona' => '507', 'Coon Rapids' => '763',
];

/* Fallback when the dealer string names no city: the dominant listing state. */
$stateArea = [
    'Alabama' => '205', 'Arkansas' => '501', 'California' => '909', 'Colorado' => '303',
    'Florida' => '813', 'Georgia' => '404', 'Idaho' => '208', 'Illinois' => '312',
    'Indiana' => '317', 'Iowa' => '319', 'Kansas' => '316', 'Kentucky' => '502',
    'Louisiana' => '225', 'Maryland' => '410', 'Massachusetts' => '617', 'Michigan' => '313',
    'Minnesota' => '612', 'Mississippi' => '601', 'Missouri' => '314', 'Montana' => '406',
    'Nebraska' => '402', 'Nevada' => '702', 'New Jersey' => '973', 'New Mexico' => '505',
    'New York' => '518', 'North Carolina' => '704', 'North Dakota' => '701', 'Ohio' => '614',
    'Oklahoma' => '405', 'Oregon' => '503', 'Pennsylvania' => '717', 'South Carolina' => '803',
    'South Dakota' => '605', 'Tennessee' => '615', 'Texas' => '214', 'Utah' => '801',
    'Virginia' => '804', 'Washington' => '253', 'Wisconsin' => '414', 'Wyoming' => '307',
    'Ontario' => '905',                       // Canada; keeps a valid NANP shape
];

/* Auction and marketplace lots answer on an info@ mailbox, dealer lots on
 * sales@. Leasing and fleet names get their own mailbox so the address reads
 * like something the real company would publish. */
function contactMailbox(string $dealer): string
{
    $d = strtolower($dealer);
    foreach (['leasing', 'rental', 'fleet', 'financial'] as $k) {
        if (str_contains($d, $k)) {
            return 'leasing';
        }
    }
    foreach (['auction', 'auctioneer', 'govdeals', 'iaa', 'big iron'] as $k) {
        if (str_contains($d, $k)) {
            return 'info';
        }
    }
    return 'sales';
}

/* Slug a dealer name into a believable domain. Keeps the ampersand/period out
 * of hostnames and appends a trade word when the slug is very short. */
function dealerDomain(string $dealer): string
{
    $base = strtolower($dealer);
    $base = preg_replace('/[^a-z0-9]+/', '-', $base) ?? '';
    $base = trim($base, '-');
    if ($base === '') {
        $base = 'dealer';
    }
    $parts = array_values(array_filter(explode('-', $base)));
    $words = array_values(array_filter($parts, static fn($w) => !in_array($w, [
        'inc', 'llc', 'ltd', 'co', 'corp', 'company', 'the', 'and', 'of', 'group', 'online',
    ], true)));
    $words = $words !== [] ? $words : $parts;
    $slug = implode('', array_slice($words, 0, 3));
    return $slug . '.com';
}

/* RFC 2606 reserves .example/.test/.invalid/.localhost, so a seller link built
 * on one is a dead link by construction. Seven house names in the curated
 * table (Copart-style lot, Big Iron, KSC Leasing Co, ...) have no public site;
 * they must render as plain text rather than as a link that always fails. */
function is_placeholder_site(string $url): bool
{
    $host = strtolower((string) preg_replace('#^https?://(www\.)?#', '', trim($url)));
    $host = rtrim($host, '/');
    foreach (['.example', '.test', '.invalid', '.localhost'] as $tld) {
        if ($host === ltrim($tld, '.') || str_ends_with($host, $tld)) {
            return true;
        }
    }
    return false;
}

/* The generator carries a hand-curated dealer -> area/domain table for its 45
 * dealers. Reuse it as the authority so a backfill never downgrades a known
 * area code to one derived from a stray state value in the scraped import. */
$curated = [];
$genFile = __DIR__ . '/generate_listings.php';
if (is_file($genFile)) {
    $src = (string) file_get_contents($genFile);
    if (preg_match('/\$DEALER_CONTACT = \[(.*?)\n\];/s', $src, $m)) {
        preg_match_all(
            "/'((?:[^'\\\\]|\\\\')*)' => \['(\\d{3})', '(\\d{3})', '([^']+)', '([^']+)'\\]/",
            $m[1],
            $hits,
            PREG_SET_ORDER
        );
        foreach ($hits as $h) {
            $curated[str_replace("\\'", "'", $h[1])] = [
                'area'     => $h[2],
                'exchange' => $h[3],
                'domain'   => $h[4],
                'mailbox'  => $h[5],
            ];
        }
    }
}
echo 'Curated dealer contacts reused: ' . count($curated) . "\n";

$db  = db();
$all = $db->query('SELECT id, data FROM listings ORDER BY ord ASC, id ASC');
$rows = [];
$statesByDealer = [];
$siteByDealer = [];

foreach ($all as $r) {
    $dec = json_decode($r['data'], true);
    if (!is_array($dec)) {
        continue;
    }
    $dealer = (string) ($dec['dealer'] ?? '');
    /* Track every dealer, not just the ones whose rows carry a state: the
     * chain branches ("RUSH TRUCK CENTERS - Denver, CO") are mostly blank on
     * state, so keying only off state skipped 102 rows. */
    if (!isset($statesByDealer[$dealer])) {
        $statesByDealer[$dealer] = [];
    }
    if (!empty($dec['state'])) {
        $statesByDealer[$dealer][(string) $dec['state']] = ($statesByDealer[$dealer][(string) $dec['state']] ?? 0) + 1;
    }
    if (!empty($dec['website']) && !is_placeholder_site((string) $dec['website'])) {
        $siteByDealer[$dealer] = (string) $dec['website'];
    }
    $rows[] = ['id' => (int) $r['id'], 'data' => $dec, 'raw' => $r['data']];
}

/* One contact identity per dealer. */
$identity = [];
$unresolved = [];
foreach (array_keys($statesByDealer) as $dealer) {
    if (isset($curated[$dealer])) {
        $c = $curated[$dealer];
        $site = $siteByDealer[$dealer] ?? ('https://www.' . $c['domain']);
        if (is_placeholder_site($site)) {
            $site = '';       /* no public site: render the dealer as text */
        }
        $identity[$dealer] = [
            'area'     => $c['area'],
            'exchange' => $c['exchange'],
            'email'    => $c['mailbox'] . '@' . $c['domain'],
            'website'  => $site,
        ];
        continue;
    }

    $stateCounts = $statesByDealer[$dealer];
    arsort($stateCounts);
    $dominant = $stateCounts !== [] ? (string) array_key_first($stateCounts) : '';

    $area = null;
    foreach ($cityArea as $city => $code) {
        if (stripos($dealer, $city) !== false) {
            $area = $code;
            break;
        }
    }
    if ($area === null) {
        // "Massachusetts 1960" carries a ZIP; "Canada H9R 4S2" is a postal
        // code with no state at all. Strip either so the lookup can match.
        $probe = $dominant;
        if (preg_match('/^([A-Za-z ]+?)(?:\s+[A-Za-z0-9 ]*\d[A-Za-z0-9 ]*)?$/', $probe, $m)) {
            $probe = trim($m[1]);
        }
        if ($probe === '' || stripos($probe, 'canada') !== false) {
            $probe = 'Ontario';   // the other Canadian rows in this import
        }
        $area = $stateArea[$probe] ?? null;
    }
    if ($area === null) {
        $unresolved[] = $dealer . ' (' . $dominant . ')';
        continue;
    }

    /* Keep a real site when the import had one; otherwise derive a domain. */
    $website = $siteByDealer[$dealer] ?? ('https://www.' . dealerDomain($dealer));
    if (is_placeholder_site($website)) {
        $website = '';
    }
    $host    = preg_replace('#^https?://(www\.)?#', '', $website) ?? $website;
    $host    = rtrim($host, '/');

    /* Stable exchange per dealer: same dealership, same switchboard prefix,
     * different line per listing. */
    $exchange = (string) (100 + (crc32($dealer) % 900));
    $identity[$dealer] = [
        'area'     => $area,
        'exchange' => $exchange,
        'email'    => contactMailbox($dealer) . '@' . $host,
        'website'  => $website,
    ];
}

echo 'Dealers: ' . count($rows ? array_unique(array_column(array_column($rows, 'data'), 'dealer')) : [])
    . ' listings: ' . count($rows) . "\n";
if ($unresolved) {
    echo "Unresolved dealers (" . count($unresolved) . "):\n";
    foreach ($unresolved as $u) {
        echo "  - $u\n";
    }
}

$upd = $db->prepare('UPDATE listings SET data = ? WHERE id = ?');
$changed = 0;
$contacts = [];
mt_srand(20261005); // deterministic line numbers

foreach ($rows as $ri => $row) {
    $dec  = $row['data'];
    $dealer = (string) ($dec['dealer'] ?? '');
    if ($dealer === '' || !isset($identity[$dealer])) {
        /* Still pin the fields on rows with no resolvable dealer identity. */
        if ($pinPhone === null && $pinEmail === null) {
            continue;
        }
        if ($pinPhone !== null) {
            $dec['phone'] = $pinPhone;
        }
        if ($pinEmail !== null) {
            $dec['email'] = $pinEmail;
        }
        $rows[$ri]['data'] = $dec;
        $encoded = json_encode($dec, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        /* Compare decoded values, not the encoded string: rows seed compact
         * while this script encodes pretty, so a string compare reports every
         * row as changed and rewrites all 1,029 of them for formatting alone. */
        if (json_decode((string) $row['raw'], true) !== $dec) {
            $changed++;
            if (!$dry) {
                $upd->execute([$encoded, $row['id']]);
            }
        }
        continue;
    }
    $idn = $identity[$dealer];
    $dec['phone']   = $pinPhone !== null
        ? $pinPhone
        : '+1 ' . $idn['area'] . '-' . $idn['exchange'] . '-' . str_pad((string) mt_rand(0, 9999), 4, '0', STR_PAD_LEFT);
    $email  = $pinEmail ?? $idn['email'];
    $domain = strtolower(substr((string) $email, (int) strrpos((string) $email, '@')));
    if ($domain !== '' && is_placeholder_site('http://' . ltrim($domain, '@'))) {
        $email = '';       /* nobody can receive mail at @*.example */
    }
    $dec['email']   = $email;
    $dec['website'] = $idn['website'];

    /* Write the updated copy back into $rows. PHP arrays copy on assign, so
     * the mirror pass below would otherwise read the pre-update values and
     * write the stale placeholder phone straight back to data/tp_data.json. */
    $rows[$ri]['data'] = $dec;

    $encoded = json_encode($dec, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    if (json_decode((string) $row['raw'], true) !== $dec) {
        $changed++;
        if (!$dry) {
            $upd->execute([$encoded, $row['id']]);
        }
    }
    $contacts[$dealer] = [$dec['phone'], $dec['email'], $dec['website']];
}

echo ($dry ? '[dry-run] would update ' : 'Updated ') . $changed . ' listing rows, ' . count($contacts) . " dealers.\n";

if (!$dry) {
    $err = regen_public_data($db);
    if ($err !== null) {
        fwrite(STDERR, "regen_public_data failed: $err\n");
        exit(1);
    }
    echo "Regenerated js/data.js.\n";

    /* Mirror the database back into data/tp_data.json. The generator only
     * ever appends to that file, so without this the seed mirror keeps the
     * old placeholder phone and no email at all. */
    $mirror = TP_PROJECT_DIR . '/data/tp_data.json';
    if (is_file($mirror)) {
        $tp = json_decode((string) file_get_contents($mirror), true);
        if (is_array($tp) && isset($tp['listings']) && is_array($tp['listings'])) {
            /* Index by id so each mirrored row is replaced in place; the
             * generator appended rows in database ord order and so did we. */
            $idx = [];
            foreach ($tp['listings'] as $i => $l) {
                $idx[(int) ($l['id'] ?? 0)] = $i;
            }
            $updated = 0;
            foreach ($rows as $row) {
                $id = $row['id'];
                if (isset($idx[$id])) {
                    $tp['listings'][$idx[$id]] = $row['data'];
                    $updated++;
                }
            }
            $tp['totalCount'] = count($tp['listings']);
            file_put_contents(
                $mirror,
                json_encode($tp, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n",
                LOCK_EX
            );
            echo "Updated $updated rows in data/tp_data.json (totalCount {$tp['totalCount']}).\n";
        } else {
            echo "WARN: could not parse data/tp_data.json - skipped mirror update.\n";
        }
    }
}