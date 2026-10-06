<?php
declare(strict_types=1);

require_once __DIR__ . '/inc/bootstrap.php';
require_login();

$db       = db();
$q        = trim((string) ($_GET['q'] ?? ''));
$category = (string) ($_GET['category'] ?? '');
$page     = max(1, (int) ($_GET['page'] ?? 1));
$perPage  = 25;

$where  = ['1=1'];
$params = [];
if ($q !== '') {
    $where[] = '(CONCAT_WS(\' \', title, manufacturer, model, vin, category) LIKE :q)';
    $params[':q'] = '%' . $q . '%';
}
if ($category !== '' && $category !== 'all') {
    $where[] = 'category = :cat';
    $params[':cat'] = $category;
}
$whereSql = implode(' AND ', $where);

$st = $db->prepare('SELECT COUNT(*) FROM listings WHERE ' . $whereSql);
$st->execute($params);
$total = (int) $st->fetchColumn();

$pages = max(1, (int) ceil($total / $perPage));
$page  = min($page, $pages);
$off   = ($page - 1) * $perPage;

$st = $db->prepare(
    'SELECT id, data FROM listings WHERE ' . $whereSql .
    ' ORDER BY ord ASC, id ASC LIMIT ' . $perPage . ' OFFSET ' . $off
);
$st->execute($params);
$rows = $st->fetchAll();

$catOpts = db_query_categories($db);

admin_header('Listings', 'listings');
?>
<h1>Listings</h1>
<p class="sub"><?= number_format($total) ?> result<?= $total === 1 ? '' : 's' ?></p>

<form class="card frow" method="get" action="listings.php">
    <input style="flex:1;min-width:220px" class="field" type="search" name="q" value="<?= e($q) ?>" placeholder="Search title, make, model, VIN, category…">
    <select style="max-width:260px" class="field" name="category">
        <option value="all">All categories</option>
        <?php foreach ($catOpts as $c): ?>
        <option value="<?= e($c) ?>" <?= $category === $c ? 'selected' : '' ?>><?= e($c) ?></option>
        <?php endforeach; ?>
    </select>
    <button class="btn" type="submit">Search</button>
    <?php if ($q !== '' || ($category !== '' && $category !== 'all')): ?>
    <a class="btn ghost" href="listings.php">Clear</a>
    <?php endif; ?>
</form>

<?php if (!$rows): ?>
<div class="flash info">No listings matched your filters.</div>
<?php else: ?>
<table class="list">
    <tr>
        <th></th><th>Listing</th><th>Category</th><th>Year</th><th>Make / Model</th><th>Price</th><th>State</th><th>Updated</th><th></th>
    </tr>
    <?php foreach ($rows as $r):
        $l = json_decode($r['data'], true) ?: [];
        $img = $l['images'][0] ?? '';
        $cat = $l['category'] ?? '';
        $isAT = !empty($l['isAT']);
        $isEF = !empty($l['isEF']);
        $price = $l['priceLabel'] ?? $l['retailPriceLabel'] ?? '';
        $price = $price === '' && isset($l['price']) && is_numeric($l['price']) ? '$' . number_format((float) $l['price']) : $price;
    ?>
    <tr>
        <td><?= $img ? '<img class="thumb" loading="lazy" src="' . e($img) . '" alt="">' : '' ?></td>
        <td><a href="edit.php?id=<?= (int) $r['id'] ?>"><?= e($l['title'] ?? '(untitled)') ?></a>
            <div style="font-size:11px;color:#9ca3af">id <?= (int) $r['id'] ?></div></td>
        <td><?= e($cat) ?></td>
        <td><?= e($l['year'] ?? '') ?></td>
        <td><?= e($l['manufacturer'] ?? '') ?> <?= e($l['model'] ?? '') ?></td>
        <td class="price"><?= e($price) ?></td>
        <td><?= e($l['state'] ?? '') ?></td>
        <td><?= e($l['updated'] ?? '') ?></td>
        <td style="white-space:nowrap">
            <a class="btn small ghost" href="<?= e('/listing/' . (int) $r['id']) ?>" target="_blank">View</a>
            <a class="btn small" href="edit.php?id=<?= (int) $r['id'] ?>">Edit</a>
            <form method="post" action="delete.php" style="display:inline" onsubmit="return confirm('Delete listing <?= (int) $r['id'] ?> — <?= e(addslashes($l['title'] ?? '')) ?>? This cannot be undone.')">
                <?= csrf_field() ?>
                <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                <button class="btn small danger" type="submit">Delete</button>
            </form>
        </td>
    </tr>
    <?php endforeach; ?>
</table>

<div class="pager">
    <?php if ($total > $perPage):
        $mk = static fn(int $p) => 'listings.php?page=' . $p . '&q=' . rawurlencode($q) . '&category=' . rawurlencode($category);
        if ($page > 1) echo '<a href="' . e($mk($page - 1)) . '">‹ Prev</a>';
        for ($p = 1; $p <= $pages; $p++) {
            if ($p === $page) { echo '<span class="cur">' . $p . '</span>'; }
            elseif ($p === 1 || $p === $pages || abs($p - $page) <= 2) { echo '<a href="' . e($mk($p)) . '">' . $p . '</a>'; }
            elseif (abs($p - $page) === 3) { echo '<span>…</span>'; }
        }
        if ($page < $pages) echo '<a href="' . e($mk($page + 1)) . '">Next ›</a>';
    endif; ?>
</div>
<?php endif; ?>

<?php admin_footer();

function db_query_categories(PDO $db): array
{
    $meta = site_meta($db, 'categories') ?: [];
    $out  = [];
    foreach ($meta as $c) {
        if (is_array($c) && !empty($c['name'])) {
            $out[] = $c['name'];
        }
    }
    return $out ?: array_map(fn(mixed $x) => (string) $x, $db->query('SELECT DISTINCT category FROM listings ORDER BY category')->fetchAll(PDO::FETCH_COLUMN));
}