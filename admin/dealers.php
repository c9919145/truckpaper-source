<?php
declare(strict_types=1);

require_once __DIR__ . '/inc/bootstrap.php';
require_login();

$db   = db();
$view = (string) ($_GET['status'] ?? 'pending');
$validViews = ['pending', 'approved', 'all'];
if (!in_array($view, $validViews, true)) {
    $view = 'pending';
}

if (is_post()) {
    csrf_check();
    $id     = (int) ($_POST['id'] ?? 0);
    $action = (string) ($_POST['action'] ?? '');
    if ($id > 0) {
        $cur = $db->prepare('SELECT id, name, approved, featured FROM dealers WHERE id = ?');
        $cur->execute([$id]);
        $d = $cur->fetch();
    } else {
        $d = null;
    }
    if (!$d) {
        flash_set('Unknown dealer.', 'err');
    } elseif ($action === 'approve' || $action === 'reject' || $action === 'feature' || $action === 'unfeature') {
        if ($action === 'approve' || $action === 'reject') {
            $db->prepare('UPDATE dealers SET approved = ? WHERE id = ?')->execute([$action === 'approve' ? 1 : 0, $id]);
        } else {
            $db->prepare('UPDATE dealers SET featured = ? WHERE id = ?')->execute([$action === 'feature' ? 1 : 0, $id]);
        }
        admin_audit($db, 'dealer.' . $action, 'dealer', (string) $id, ['name' => $d['name']]);
        flash_set('Dealer "' . $d['name'] . '" ' . $action . 'd.');
    } else {
        flash_set('Unknown dealer action.', 'err');
    }
    header('Location: dealers.php?status=' . rawurlencode($view));
    exit;
}

$counts = ['all' => (int) $db->query('SELECT COUNT(*) FROM dealers')->fetchColumn()];
foreach (['pending', 'approved'] as $s) {
    $c = $db->prepare('SELECT COUNT(*) FROM dealers WHERE approved = ?');
    $c->execute([$s === 'approved' ? 1 : 0]);
    $counts[$s] = (int) $c->fetchColumn();
}

$base = 'SELECT d.*, (SELECT COUNT(*) FROM listings l WHERE l.seller_id = d.id) AS listing_count
           FROM dealers d';
if ($view === 'all') {
    $rows = $db->query($base . ' ORDER BY d.approved ASC, d.created_at DESC LIMIT 300')->fetchAll();
} else {
    $st = $db->prepare($base . ' WHERE d.approved = ? ORDER BY d.created_at DESC LIMIT 300');
    $st->execute([$view === 'approved' ? 1 : 0]);
    $rows = $st->fetchAll();
}

admin_header('Dealers', 'dealers');
?>
<h1>Dealers</h1>
<p class="sub">Seller accounts. Applications from the public site start as <strong>pending</strong>; approve one to let the seller publish inventory.</p>

<div class="tabs">
    <?php foreach (['pending' => 'Pending', 'approved' => 'Approved', 'all' => 'All'] as $key => $label): ?>
    <a class="tab<?= $view === $key ? ' on' : '' ?>" href="dealers.php?status=<?= e($key) ?>">
        <?= e($label) ?> <span class="pill"><?= number_format($counts[$key] ?? 0) ?></span>
    </a>
    <?php endforeach; ?>
</div>

<?php if (!$rows): ?>
<div class="flash info">No <?= e($view === 'all' ? '' : $view . ' ') ?>dealers.</div>
<?php else: ?>
<table class="list">
    <tr><th>#</th><th>Dealer</th><th>Contact</th><th>Location</th><th>Listings</th><th>Applied</th><th>Status</th><th></th></tr>
    <?php foreach ($rows as $r):
        $mk = static function (string $action, string $text, string $cls = '') use ($r): string {
            return '<form method="post" action="dealers.php?status=' . e(rawurlencode((string) ($_GET['status'] ?? 'pending'))) . '" style="display:inline">'
                . csrf_field()
                . '<input type="hidden" name="id" value="' . (int) $r['id'] . '">'
                . '<input type="hidden" name="action" value="' . e($action) . '">'
                . '<button class="btn small ' . e($cls) . '" type="submit">' . e($text) . '</button></form>';
        };
    ?>
    <tr>
        <td><?= (int) $r['id'] ?></td>
        <td>
            <strong><?= e((string) $r['name']) ?></strong>
            <?php if ((int) $r['featured'] === 1): ?> <span class="tag sale">Featured</span><?php endif; ?>
            <div style="font-size:11px;color:#9ca3af"><?= e((string) $r['slug']) ?><?= $r['user_id'] ? ' · user ' . (int) $r['user_id'] : '' ?></div>
        </td>
        <td>
            <?php if (($r['email_contact'] ?? '') !== ''): ?><div><?= e((string) $r['email_contact']) ?></div><?php endif; ?>
            <?php if (($r['phone'] ?? '') !== ''): ?><div style="font-size:12px;color:#6b7280"><?= e((string) $r['phone']) ?></div><?php endif; ?>
            <?php if (($r['website'] ?? '') !== ''): ?><div style="font-size:12px"><a href="<?= e((string) $r['website']) ?>" target="_blank" rel="noopener">website ↗</a></div><?php endif; ?>
        </td>
        <td><?= e(trim(($r['city'] ?? '') . (($r['city'] ?? '') !== '' && ($r['state'] ?? '') !== '' ? ', ' : '') . ($r['state'] ?? ''))) ?: '<span style="color:#9ca3af">—</span>' ?></td>
        <td><?= (int) $r['listing_count'] ?></td>
        <td><?= e((string) $r['created_at']) ?></td>
        <td><span class="status status-<?= (int) $r['approved'] === 1 ? 'published' : 'pending' ?>"><?= (int) $r['approved'] === 1 ? 'Approved' : 'Pending' ?></span></td>
        <td style="white-space:nowrap">
            <?php if ((int) $r['approved'] !== 1) echo $mk('approve', 'Approve', 'primary'); ?>
            <?php if ((int) $r['approved'] === 1) echo $mk('reject', 'Revoke'); ?>
            <?php if ((int) $r['featured'] === 1) echo $mk('unfeature', 'Unfeature'); else echo $mk('feature', 'Feature'); ?>
        </td>
    </tr>
    <?php endforeach; ?>
</table>
<?php endif; ?>

<?php admin_footer();
