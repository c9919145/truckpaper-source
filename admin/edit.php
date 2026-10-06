<?php
declare(strict_types=1);

require_once __DIR__ . '/inc/bootstrap.php';
require_login();

$db = db();
$id = (int) ($_GET['id'] ?? 0);

$listing = null;
$isNew   = $id <= 0;
if (!$isNew) {
    $st  = $db->prepare('SELECT data FROM listings WHERE id = ?');
    $st->execute([$id]);
    $raw = $st->fetchColumn();
    if ($raw === false) {
        flash_set('Listing ' . $id . ' not found.', 'err');
        header('Location: listings.php');
        exit;
    }
    $listing = json_decode((string) $raw, true) ?: [];
    $isNew   = false;
}

$formErr = null;
if (is_post()) {
    csrf_check();
    $formErr = save_listing($db, $_POST, $listing, $id, $isNew);
    if ($formErr === null) {
        regen_public_data($db);
        header('Location: edit.php?id=' . $id . '&saved=1' . ($isNew ? '' : ''));
        exit;
    }
}

$saved  = isset($_GET['saved']);
$cats   = admin_categories($db);
$l      = $listing ?: default_listing($cats);
$errmsg = $formErr !== null ? $formErr : null;

admin_header($isNew ? 'New Listing' : ('Edit #' . $id), 'new');
?>
<h1><?= $isNew ? 'New listing' : 'Edit listing #' . $id ?></h1>
<p class="sub"><?= e($l['title'] ?? '') ?> · category: <?= e($l['category'] ?? '') ?></p>

<?php if ($saved): ?>
<div class="flash ok">Saved. The public site now reflects this change (js/data.js was regenerated).</div>
<?php endif; ?>
<?php if ($errmsg): ?>
<div class="flash err"><?= e($errmsg) ?></div>
<?php endif; ?>

<form method="post" action="edit.php?id=<?= (int) $id ?>">
    <?= csrf_field() ?>

    <div class="card">
        <h2>Core</h2>
        <div class="form-grid">
            <div class="field full"><label>Title *</label>
                <input type="text" name="title" value="<?= e($l['title'] ?? '') ?>" required></div>
            <div class="field"><label>Category</label>
                <select name="category">
                    <?php foreach ($cats as $c): ?>
                    <option value="<?= e($c) ?>" <?= ($l['category'] ?? '') === $c ? 'selected' : '' ?>><?= e($c) ?></option>
                    <?php endforeach; ?>
                </select></div>
            <div class="field"><label>Condition</label>
                <input type="text" name="condition" value="<?= e($l['condition'] ?? '') ?>"></div>
            <div class="field"><label>Year</label>
                <input type="text" name="year" value="<?= e($l['year'] ?? '') ?>"></div>
            <div class="field"><label>Manufacturer</label>
                <input type="text" name="manufacturer" value="<?= e($l['manufacturer'] ?? '') ?>"></div>
            <div class="field"><label>Model</label>
                <input type="text" name="model" value="<?= e($l['model'] ?? '') ?>"></div>
            <div class="field"><label>VIN</label>
                <input type="text" name="vin" value="<?= e($l['vin'] ?? '') ?>"></div>
            <div class="field"><label>Lot #</label>
                <input type="text" name="lotNumber" value="<?= e($l['lotNumber'] ?? '') ?>"></div>
            <div class="field full"><label>Description</label>
                <textarea name="description" rows="4"><?= e($l['description'] ?? '') ?></textarea></div>
        </div>
    </div>

    <div class="card">
        <h2>Pricing</h2>
        <div class="form-grid">
            <div class="field"><label>Price</label>
                <input type="number" step="any" name="price" value="<?= e($l['price'] ?? '') ?>"></div>
            <div class="field"><label>Payment (down)</label>
                <input type="number" step="any" name="payment" value="<?= e($l['payment'] ?? '') ?>"></div>
            <div class="field"><label>Price label (shown badge)</label>
                <input type="text" name="priceLabel" value="<?= e($l['priceLabel'] ?? '') ?>" placeholder="e.g. USD $49,995 or Auction"></div>
            <div class="field"><label>Retail price label</label>
                <input type="text" name="retailPriceLabel" value="<?= e($l['retailPriceLabel'] ?? '') ?>"></div>
            <div class="field"><label>Currency</label>
                <input type="text" name="currency" value="<?= e($l['currency'] ?? 'USD') ?>"></div>
            <div class="field"><label>Current bid</label>
                <input type="text" name="currentBid" value="<?= e($l['currentBid'] ?? '') ?>"></div>
            <div class="field"><label>Bid count</label>
                <input type="text" name="bidCount" value="<?= e($l['bidCount'] ?? '') ?>"></div>
            <div class="field"><label>Time remaining</label>
                <input type="text" name="timeRemaining" value="<?= e($l['timeRemaining'] ?? '') ?>"></div>
            <div class="field"><label>Auction date</label>
                <input type="text" name="auctionDate" value="<?= e($l['auctionDate'] ?? '') ?>"></div>
            <div class="field"><label>Web end</label>
                <input type="text" name="webEnd" value="<?= e($l['webEnd'] ?? '') ?>"></div>
        </div>
    </div>

    <div class="card">
        <h2>Seller &amp; location</h2>
        <div class="form-grid">
            <div class="field"><label>Dealer</label>
                <input type="text" name="dealer" value="<?= e($l['dealer'] ?? '') ?>"></div>
            <div class="field"><label>Phone</label>
                <input type="text" name="phone" value="<?= e($l['phone'] ?? '') ?>"></div>
            <div class="field full"><label>Website</label>
                <input type="url" name="website" value="<?= e($l['website'] ?? '') ?>"></div>
            <div class="field full"><label>Detail URL</label>
                <input type="url" name="detailUrl" value="<?= e($l['detailUrl'] ?? '') ?>"></div>
            <div class="field"><label>State</label>
                <input type="text" name="state" value="<?= e($l['state'] ?? '') ?>"></div>
            <div class="field"><label>City</label>
                <input type="text" name="city" value="<?= e($l['city'] ?? '') ?>"></div>
            <div class="field full"><label>Location (full)</label>
                <input type="text" name="location" value="<?= e($l['location'] ?? '') ?>"></div>
        </div>
    </div>

    <div class="card">
        <h2>Media</h2>
        <div class="form-grid">
            <div class="field full"><label>Image URLs (one per line)</label>
                <textarea name="images" rows="6"><?= e(implode("\n", is_array($l['images'] ?? null) ? $l['images'] : [])) ?></textarea></div>
            <div class="field"><label>Image count</label>
                <input type="number" name="imageCount" value="<?= e($l['imageCount'] ?? '') ?>"></div>
            <div class="field full"><label>Specs (JSON object)</label>
                <textarea name="specs" rows="6"><?= e(json_encode($l['specs'] ?? (object) [], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) ?></textarea>
                <span class="hint">Custom fields as JSON, keys shown on the detail page.</span></div>
        </div>
    </div>

    <div class="card">
        <h2>Flags &amp; extras</h2>
        <div class="form-grid">
            <?= bool_field('isAT', 'Auction (isAT)', $l) ?>
            <?= bool_field('isEF', 'Engine match (isEF)', $l) ?>
            <?= bool_field('isFeatured', 'Featured', $l) ?>
            <?= bool_field('isPremium', 'Premium', $l) ?>
            <?= bool_field('openNewTab', 'Open in new tab', $l, true) ?>
            <div class="field"><label>Alt text</label>
                <input type="text" name="alt" value="<?= e($l['alt'] ?? '') ?>"></div>
            <div class="field"><label>Badge</label>
                <input type="text" name="badge" value="<?= e($l['badge'] ?? '') ?>"></div>
            <div class="field"><label>Bids (raw)</label>
                <input type="text" name="bids" value="<?= e($l['bids'] ?? '') ?>"></div>
            <div class="field"><label>Updated (displayed)</label>
                <input type="text" name="updated" value="<?= e($l['updated'] ?? '') ?>"></div>
        </div>
    </div>

    <div class="rowbtns">
        <button class="btn" type="submit">Save listing</button>
        <a class="btn ghost" href="listings.php">Cancel</a>
        <?php if (!$isNew): ?><a class="btn ghost" href="<?= e('/listing/' . $id) ?>" target="_blank">View on site ↗</a><?php endif; ?>
    </div>
</form>
<?php admin_footer();

/* ------------------------------------------------------------------ */

function default_listing(array $cats): array
{
    return [
        'id'              => 0,
        'title'           => '',
        'category'        => $cats[0] ?? 'Sleeper Trucks',
        'year'            => '',
        'manufacturer'    => '',
        'model'           => '',
        'condition'       => 'Used',
        'price'           => 0,
        'retailPriceLabel' => '',
        'priceLabel'      => '',
        'currency'        => 'USD',
        'payment'         => null,
        'description'     => '',
        'dealer'          => '',
        'phone'           => '',
        'website'         => '',
        'detailUrl'       => '',
        'updated'         => date('l, F j, Y h:i A'),
        'isAT'            => false,
        'isEF'            => false,
        'isFeatured'      => null,
        'isPremium'       => null,
        'lotNumber'       => '',
        'vin'             => '',
        'location'        => '',
        'city'            => '',
        'state'           => '',
        'specs'           => (object) [],
        'images'          => [],
        'imageCount'      => 0,
        'alt'             => '',
        'badge'           => '',
        'bids'            => null,
        'webEnd'          => '',
        'auctionDate'     => '',
        'openNewTab'      => true,
        'currentBid'      => null,
        'timeRemaining'   => '',
        'bidCount'        => null,
    ];
}

function admin_categories(PDO $db): array
{
    $meta = site_meta($db, 'categories') ?: [];
    $out  = [];
    foreach ($meta as $c) {
        if (is_array($c) && !empty($c['name'])) {
            $out[] = $c['name'];
        }
    }
    return $out ?: ['Sleeper Trucks'];
}

function bool_field(string $key, string $label, array $l, bool $defaultTrue = false): string
{
    $v = $l[$key] ?? null;
    $sel = static fn(string $val) => $v === null ? ($val === '' ? 'selected' : '') : ($v === boolval($val === 'yes') && $val !== '' ? 'selected' : '');
    $h  = '<div class="field"><label>' . e($label) . '</label><select name="' . $key . '">';
    $h .= '<option value="yes" ' . $sel('yes') . '>Yes</option>';
    $h .= '<option value="" ' . $sel('') . '>Not set</option>';
    $h .= '<option value="no" ' . $sel('no') . '>No</option>';
    $h .= '</select></div>';
    return $h;
}

/**
 * Apply $_POST onto the (possibly existing) listing and persist. Returns an
 * error message on failure or null on success. Sets $id for new listings.
 */
function save_listing(PDO $db, array $post, ?array &$listing, int &$id, bool $isNew): ?string
{
    $l = $listing ?: default_listing(admin_categories($db));

    $text = ['title', 'category', 'year', 'manufacturer', 'model', 'condition',
             'retailPriceLabel', 'priceLabel', 'currency', 'state', 'city', 'location',
             'dealer', 'phone', 'website', 'detailUrl', 'updated', 'lotNumber', 'vin',
             'description', 'alt', 'badge', 'webEnd', 'auctionDate', 'timeRemaining'];
    foreach ($text as $k) {
        if (array_key_exists($k, $post)) {
            $l[$k] = trim((string) $post[$k]);
        }
    }

    $number = ['price', 'payment', 'imageCount', 'currentBid', 'bidCount', 'bids'];
    foreach ($number as $k) {
        if (!array_key_exists($k, $post)) continue;
        $v = trim((string) $post[$k]);
        $l[$k] = $v === '' ? null : ((is_numeric($v) ? (float) $v : null));
        if (is_string($l[$k])) {
            $l[$k] = null;
        }
    }

    foreach (['isAT', 'isEF', 'isFeatured', 'isPremium'] as $k) {
        if (array_key_exists($k, $post)) {
            $v = (string) $post[$k];
            $l[$k] = $v === 'yes' ? true : ($v === 'no' ? false : null);
        }
    }
    if (array_key_exists('openNewTab', $post)) {
        $l['openNewTab'] = (string) $post['openNewTab'] === 'yes';
    }

    if (isset($post['images'])) {
        $imgs = array_values(array_filter(array_map('trim', explode("\n", (string) $post['images']))));
        $l['images'] = $imgs;
    }
    if (isset($post['specs'])) {
        $specRaw = trim((string) $post['specs']);
        if ($specRaw !== '') {
            $dec = json_decode($specRaw, true);
            if (!is_array($dec)) {
                return 'Specs must be a valid JSON object (e.g. {"Mileage":"120,000 mi"}).';
            }
        } else {
            $dec = (object) [];
        }
        $l['specs'] = $dec;
    }
    if (isset($post['imageCount']) && !$post['imageCount']) {
        $l['imageCount'] = count($l['images'] ?? []);
    }

    if (trim((string) ($l['title'] ?? '')) === '') {
        return 'Title is required.';
    }

    if ($isNew || $l['id'] === 0) {
        $existing = true;
        $nextId   = mt_rand(260100000, 999999999);
        while ($existing) {
            $st = $db->prepare('SELECT COUNT(*) FROM listings WHERE id = ?');
            $st->execute([$nextId]);
            $existing = (int) $st->fetchColumn() > 0;
            if ($existing) $nextId = mt_rand(260100000, 999999999);
        }
        $l['id'] = $nextId;
        $id = $nextId;
        $ord = (int) $db->query('SELECT COALESCE(MAX(ord), -1) FROM listings')->fetchColumn() + 1;
    } else {
        $st  = $db->prepare('SELECT ord FROM listings WHERE id = ?');
        $st->execute([$id]);
        $ord = (int) $st->fetchColumn();
    }

    $m = listing_mirrors($l);
    $data = json_encode($l, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    $sql = 'INSERT INTO listings (id, ord, data, title, category, manufacturer, model, year, price,
                 condition_name, state_name, location, dealer, vin, updated, isAT, isEF, isFeatured, isPremium)
            VALUES (:id, :ord, :data, :title, :category, :manufacturer, :model, :year, :price,
                 :cond, :state, :location, :dealer, :vin, :updated, :isAT, :isEF, :isFeatured, :isPremium)
            ON DUPLICATE KEY UPDATE
                 ord = VALUES(ord), data = VALUES(data), title = VALUES(title), category = VALUES(category),
                 manufacturer = VALUES(manufacturer), model = VALUES(model), year = VALUES(year),
                 price = VALUES(price), condition_name = VALUES(condition_name), state_name = VALUES(state_name),
                 location = VALUES(location), dealer = VALUES(dealer), vin = VALUES(vin), updated = VALUES(updated),
                 isAT = VALUES(isAT), isEF = VALUES(isEF), isFeatured = VALUES(isFeatured), isPremium = VALUES(isPremium)';

    $st = $db->prepare($sql);
    $st->execute([
        ':id' => $l['id'], ':ord' => $ord, ':data' => $data,
        ':title' => $m['title'], ':category' => $m['category'], ':manufacturer' => $m['manufacturer'],
        ':model' => $m['model'], ':year' => $m['year'], ':price' => $m['price'],
        ':cond' => $m['condition_name'], ':state' => $m['state_name'], ':location' => $m['location'],
        ':dealer' => $m['dealer'], ':vin' => $m['vin'], ':updated' => $m['updated'],
        ':isAT' => $m['isAT'], ':isEF' => $m['isEF'], ':isFeatured' => $m['isFeatured'], ':isPremium' => $m['isPremium'],
    ]);

    return null;
}