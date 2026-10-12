<?php
declare(strict_types=1);

require_once __DIR__ . '/inc/bootstrap.php';
require_login();

$db   = db();
$view = (string) ($_GET['status'] ?? 'new');
$validViews = ['new', 'reviewed', 'dismissed', 'all'];
if (!in_array($view, $validViews, true)) {
    $view = 'new';
}

if (is_post()) {
    csrf_check();
    $id     = (int) ($_POST['id'] ?? 0);
    $status = (string) ($_POST['status'] ?? '');
    if ($id > 0 && in_array($status, ['new', 'reviewed', 'dismissed'], true)) {
        $db->prepare('UPDATE reports SET status = ? WHERE id = ?')->execute([$status, $id]);
        admin_audit($db, 'report.' . $status, 'report', (string) $id);
        flash_set('Report #' . $id . ' marked ' . $status . '.');
    } else {
        flash_set('Unknown report action.', 'err');
    }
    header('Location: reports.php?status=' . rawurlencode($view));
    exit;
}

$statusCounts = ['all' => (int) $db->query('SELECT COUNT(*) FROM reports')->fetchColumn()];
foreach (['new', 'reviewed', 'dismissed'] as $s) {
    $c = $db->prepare('SELECT COUNT(*) FROM reports WHERE status = ?');
    $c->execute([$s]);
    $statusCounts[$s] = (int) $c->fetchColumn();
}

if ($view === 'all') {
    $rows = $db->query(
        'SELECT r.*, l.title AS listing_title
           FROM reports r LEFT JOIN listings l ON l.id = r.listing_id
          ORDER BY r.created_at DESC LIMIT 200'
    )->fetchAll();
} else {
    $st = $db->prepare(
        'SELECT r.*, l.title AS listing_title
           FROM reports r LEFT JOIN listings l ON l.id = r.listing_id
          WHERE r.status = ? ORDER BY r.created_at DESC LIMIT 200'
    );
    $st->execute([$view]);
    $rows = $st->fetchAll();
}

$back = 'reports.php?status=' . rawurlencode($view);

admin_header('Reports', 'reports');
?>
<h1>Reports</h1>
<p class="sub">Listing reports filed by visitors through the public site.</p>

<div class="tabs">
    <?php foreach (['new' => 'New', 'reviewed' => 'Reviewed', 'dismissed' => 'Dismissed', 'all' => 'All'] as $key => $label): ?>
    <a class="tab<?= $view === $key ? ' on' : '' ?>" href="reports.php?status=<?= e($key) ?>">
        <?= e($label) ?> <span class="pill"><?= number_format($statusCounts[$key] ?? 0) ?></span>
    </a>
    <?php endforeach; ?>
</div>

<?php if (!$rows): ?>
<div class="flash info">No <?= e($view === 'all' ? '' : $view . ' ') ?>reports.</div>
<?php else: ?>
<table class="list">
    <tr><th>#</th><th>Listing</th><th>Reason</th><th>Detail</th><th>Reporter</th><th>Filed</th><th>Status</th><th></th></tr>
    <?php foreach ($rows as $r):
        $mk = static function (string $to, string $text, string $cls = '') use ($r, $back): string {
            return '<form method="post" action="reports.php?status=' . e(rawurlencode((string) ($_GET['status'] ?? 'new'))) . '" style="display:inline">'
                . csrf_field()
                . '<input type="hidden" name="id" value="' . (int) $r['id'] . '">'
                . '<input type="hidden" name="status" value="' . e($to) . '">'
                . '<button class="btn small ' . e($cls) . '" type="submit">' . e($text) . '</button></form>';
        };
    ?>
    <tr>
        <td><?= (int) $r['id'] ?></td>
        <td><?php if ($r['listing_title'] !== null): ?>
            <a href="edit.php?id=<?= (int) $r['listing_id'] ?>"><?= e((string) $r['listing_title']) ?></a>
            <div style="font-size:11px;color:#9ca3af">id <?= (int) $r['listing_id'] ?></div>
        <?php else: ?>
            <span style="color:#9ca3af">listing <?= (int) $r['listing_id'] ?> (removed)</span>
        <?php endif; ?></td>
        <td><?= e((string) $r['reason']) ?></td>
        <td style="max-width:320px"><?= e(mb_strimwidth((string) ($r['detail'] ?? ''), 0, 240, '…')) ?></td>
        <td><?= e((string) ($r['reporter_email'] ?? '')) ?></td>
        <td><?= e((string) $r['created_at']) ?></td>
        <td><span class="status status-<?= e($r['status'] === 'dismissed' ? 'draft' : ($r['status'] === 'new' ? 'pending' : 'published')) ?>"><?= e(ucfirst((string) $r['status'])) ?></span></td>
        <td style="white-space:nowrap">
            <?php if ($r['status'] !== 'reviewed') echo $mk('reviewed', 'Mark reviewed', 'primary'); ?>
            <?php if ($r['status'] !== 'dismissed') echo $mk('dismissed', 'Dismiss'); ?>
            <?php if ($r['status'] !== 'new') echo $mk('new', 'Reopen'); ?>
        </td>
    </tr>
    <?php endforeach; ?>
</table>
<?php endif; ?>

<?php admin_footer();
