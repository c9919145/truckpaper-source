<?php
declare(strict_types=1);

require_once __DIR__ . '/inc/bootstrap.php';
require_login();

$db       = db();
$q        = trim((string) ($_GET['q'] ?? ''));
$category = (string) ($_GET['category'] ?? '');
$status   = (string) ($_GET['status'] ?? '');
$page     = max(1, (int) ($_GET['page'] ?? 1));
$perPage  = 25;

$statuses = ['published', 'pending', 'rejected', 'draft', 'deleted'];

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
if ($status !== '' && $status !== 'all') {
    if (!in_array($status, $statuses, true)) {
        $status = 'all';
    } else {
        $where[] = 'status = :status';
        $params[':status'] = $status;
    }
}
$whereSql = implode(' AND ', $where);

$st = $db->prepare('SELECT COUNT(*) FROM listings WHERE ' . $whereSql);
$st->execute($params);
$total = (int) $st->fetchColumn();

$pages = max(1, (int) ceil($total / $perPage));
$page  = min($page, $pages);
$off   = ($page - 1) * $perPage;

$st = $db->prepare(
    'SELECT id, data, status FROM listings WHERE ' . $whereSql .
    ' ORDER BY ord ASC, id ASC LIMIT ' . $perPage . ' OFFSET ' . $off
);
$st->execute($params);
$rows = $st->fetchAll();

/* Counts for the status tabs. */
$statusCounts = ['all' => (int) $db->query('SELECT COUNT(*) FROM listings')->fetchColumn()];
foreach ($statuses as $s) {
    $c = $db->prepare('SELECT COUNT(*) FROM listings WHERE status = ?');
    $c->execute([$s]);
    $statusCounts[$s] = (int) $c->fetchColumn();
}

$catOpts = db_query_categories($db);

$qs = static function (array $over = []) use ($q, $category, $status): string {
    $base = ['q' => $q, 'category' => $category, 'status' => $status, 'page' => ''];
    $full = array_merge($base, $over);
    $full = array_filter($full, static fn ($v) => $v !== '' && $v !== null);
    return 'listings.php' . ($full ? '?' . http_build_query($full) : '');
};

admin_header('Listings', 'listings');
?>
<h1>Listings</h1>
<p class="sub"><?= number_format($total) ?> result<?= $total === 1 ? '' : 's' ?></p>

<div class="tabs">
    <?php foreach (['all' => 'All'] + array_combine($statuses, array_map('ucfirst', $statuses)) as $key => $label):
        $isActive = ($status === '' ? 'all' : $status) === $key;
    ?>
    <a class="tab<?= $isActive ? ' on' : '' ?>" href="<?= e($qs(['status' => $key === 'all' ? '' : $key, 'page' => ''])) ?>">
        <?= e($label) ?> <span class="pill"><?= number_format($statusCounts[$key] ?? 0) ?></span>
    </a>
    <?php endforeach; ?>
</div>

<form class="card frow" method="get" action="listings.php">
    <input style="flex:1;min-width:220px" class="field" type="search" name="q" value="<?= e($q) ?>" placeholder="Search title, make, model, VIN, category…">
    <select style="max-width:260px" class="field" name="category">
        <option value="all">All categories</option>
        <?php foreach ($catOpts as $c): ?>
        <option value="<?= e($c) ?>" <?= $category === $c ? 'selected' : '' ?>><?= e($c) ?></option>
        <?php endforeach; ?>
    </select>
    <select style="max-width:180px" class="field" name="status">
        <option value="">Any status</option>
        <?php foreach ($statuses as $s): ?>
        <option value="<?= e($s) ?>" <?= $status === $s ? 'selected' : '' ?>><?= e(ucfirst($s)) ?></option>
        <?php endforeach; ?>
    </select>
    <button class="btn" type="submit">Search</button>
    <?php if ($q !== '' || ($category !== '' && $category !== 'all') || ($status !== '' && $status !== 'all')): ?>
    <a class="btn ghost" href="listings.php">Clear</a>
    <?php endif; ?>
</form>

<?php if (!$rows): ?>
<div class="flash info">No listings matched your filters.</div>
<?php else: ?>
<table class="list">
    <tr>
        <th></th><th>Listing</th><th>Status</th><th>Category</th><th>Year</th><th>Make / Model</th><th>Price</th><th>State</th><th></th>
    </tr>
    <?php foreach ($rows as $r):
        $l = json_decode($r['data'], true) ?: [];
        $img = $l['images'][0] ?? '';
        $cat = $l['category'] ?? '';
        $statusVal = (string) ($r['status'] ?? 'published');
        $price = $l['priceLabel'] ?? $l['retailPriceLabel'] ?? '';
        $price = $price === '' && isset($l['price']) && is_numeric($l['price']) ? '$' . number_format((float) $l['price']) : $price;
        $back = $qs(['page' => (string) $page]);
        $mkAction = static function (string $act, string $text, string $cls = '') use ($r, $back): string {
            return '<form method="post" action="moderate.php" style="display:inline">'
                . csrf_field()
                . '<input type="hidden" name="id" value="' . (int) $r['id'] . '">'
                . '<input type="hidden" name="action" value="' . e($act) . '">'
                . '<input type="hidden" name="return" value="' . e($back) . '">'
                . '<button class="btn small ' . e($cls) . '" type="submit">' . e($text) . '</button></form>';
        };
    ?>
    <tr>
        <td><?= $img ? '<img class="thumb" loading="lazy" src="' . e($img) . '" alt="">' : '' ?></td>
        <td><a href="edit.php?id=<?= (int) $r['id'] ?>"><?= e($l['title'] ?? '(untitled)') ?></a>
            <div style="font-size:11px;color:#9ca3af">id <?= (int) $r['id'] ?></div></td>
        <td><span class="status status-<?= e($statusVal) ?>"><?= e(ucfirst($statusVal)) ?></span></td>
        <td><?= e($cat) ?></td>
        <td><?= e($l['year'] ?? '') ?></td>
        <td><?= e($l['manufacturer'] ?? '') ?> <?= e($l['model'] ?? '') ?></td>
        <td class="price"><?= e($price) ?></td>
        <td><?= e($l['state'] ?? '') ?></td>
        <td style="white-space:nowrap">
            <?php if ($statusVal !== 'published') echo $mkAction('approve', 'Approve', 'primary'); ?>
            <?php if ($statusVal === 'pending') echo $mkAction('reject', 'Reject', 'danger'); ?>
            <?php if ($statusVal === 'published') echo $mkAction('hide', 'Hide'); ?>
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
        if ($page > 1) echo '<a href="' . e($qs(['page' => (string) ($page - 1)])) . '">‹ Prev</a>';
        for ($p = 1; $p <= $pages; $p++) {
            if ($p === $page) { echo '<span class="cur">' . $p . '</span>'; }
            elseif ($p === 1 || $p === $pages || abs($p - $page) <= 2) { echo '<a href="' . e($qs(['page' => (string) $p])) . '">' . $p . '</a>'; }
            elseif (abs($p - $page) === 3) { echo '<span>…</span>'; }
        }
        if ($page < $pages) echo '<a href="' . e($qs(['page' => (string) ($page + 1)])) . '">Next ›</a>';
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