<?php
declare(strict_types=1);

require_once __DIR__ . '/inc/bootstrap.php';
require_login();

$db      = db();
$actor   = (string) ($_GET['actor'] ?? '');
$action  = trim((string) ($_GET['action'] ?? ''));
$page    = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 50;

$where  = ['1=1'];
$params = [];
if ($actor !== '' && in_array($actor, ['admin', 'seller', 'customer', 'system'], true)) {
    $where[] = 'actor_type = :actor';
    $params[':actor'] = $actor;
}
if ($action !== '') {
    $where[] = 'action LIKE :action';
    $params[':action'] = $action . '%';
}
$whereSql = implode(' AND ', $where);

$st = $db->prepare('SELECT COUNT(*) FROM audit_log WHERE ' . $whereSql);
$st->execute($params);
$total = (int) $st->fetchColumn();

$pages = max(1, (int) ceil($total / $perPage));
$page  = min($page, $pages);
$off   = ($page - 1) * $perPage;

$st = $db->prepare(
    'SELECT * FROM audit_log WHERE ' . $whereSql .
    ' ORDER BY id DESC LIMIT ' . $perPage . ' OFFSET ' . $off
);
$st->execute($params);
$rows = $st->fetchAll();

$qs = static function (array $over = []) use ($actor, $action): string {
    $full = array_filter(array_merge(['actor' => $actor, 'action' => $action, 'page' => ''], $over),
        static fn ($v) => $v !== '' && $v !== null);
    return 'audit.php' . ($full ? '?' . http_build_query($full) : '');
};

admin_header('Audit log', 'audit');
?>
<h1>Audit log</h1>
<p class="sub"><?= number_format($total) ?> recorded action<?= $total === 1 ? '' : 's' ?> — moderation, account and seller events.</p>

<form class="card frow" method="get" action="audit.php">
    <select style="max-width:200px" class="field" name="actor">
        <option value="">Any actor</option>
        <?php foreach (['admin' => 'Admin', 'seller' => 'Seller', 'customer' => 'Customer', 'system' => 'System'] as $k => $v): ?>
        <option value="<?= e($k) ?>" <?= $actor === $k ? 'selected' : '' ?>><?= e($v) ?></option>
        <?php endforeach; ?>
    </select>
    <input style="flex:1;min-width:200px" class="field" type="search" name="action" value="<?= e($action) ?>" placeholder="Action prefix, e.g. listing.">
    <button class="btn" type="submit">Filter</button>
    <?php if ($actor !== '' || $action !== ''): ?>
    <a class="btn ghost" href="audit.php">Clear</a>
    <?php endif; ?>
</form>

<?php if (!$rows): ?>
<div class="flash info">No audit entries matched.</div>
<?php else: ?>
<table class="list">
    <tr><th>#</th><th>When</th><th>Actor</th><th>Action</th><th>Target</th><th>Detail</th></tr>
    <?php foreach ($rows as $r): ?>
    <tr>
        <td><?= (int) $r['id'] ?></td>
        <td style="white-space:nowrap"><?= e((string) $r['created_at']) ?></td>
        <td><?= e((string) $r['actor_type']) ?><?= $r['actor_id'] !== null ? ' #' . (int) $r['actor_id'] : '' ?></td>
        <td><code><?= e((string) $r['action']) ?></code></td>
        <td><?= e((string) $r['target_type']) ?><?= $r['target_id'] !== '' ? ' #' . e((string) $r['target_id']) : '' ?></td>
        <td style="max-width:420px;font-size:12px;color:#4b5563"><code style="white-space:pre-wrap;word-break:break-word"><?= e((string) ($r['detail'] ?? '')) ?></code></td>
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
