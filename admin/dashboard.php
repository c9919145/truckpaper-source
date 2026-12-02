<?php
declare(strict_types=1);

require_once __DIR__ . '/inc/bootstrap.php';
require_once __DIR__ . '/inc/importer.php';
require_login();

$db = db();
$regenMsg = null;

if (is_post()) {
    csrf_check();
    if (isset($_POST['regen'])) {
        $err = regen_public_data($db);
        if ($err === null) {
            flash_set('Public data (js/data.js) regenerated from the database.');
        } else {
            flash_set($err, 'err');
        }
        header('Location: dashboard.php');
        exit;
    }
}

$total       = (int) $db->query('SELECT COUNT(*) FROM listings')->fetchColumn();
$qAT         = (int) $db->query('SELECT COUNT(*) FROM listings WHERE isAT = 1')->fetchColumn();
$qEF         = (int) $db->query('SELECT COUNT(*) FROM listings WHERE isEF = 1')->fetchColumn();
$qFeatured   = (int) $db->query('SELECT COUNT(*) FROM listings WHERE isFeatured = 1')->fetchColumn();
$qPremium    = (int) $db->query('SELECT COUNT(*) FROM listings WHERE isPremium = 1')->fetchColumn();
$qWithPrice  = (int) $db->query('SELECT COUNT(*) FROM listings WHERE price IS NOT NULL AND price > 0')->fetchColumn();
$qPending    = (int) $db->query("SELECT COUNT(*) FROM listings WHERE status = 'pending'")->fetchColumn();
$qPublished  = (int) $db->query("SELECT COUNT(*) FROM listings WHERE status = 'published'")->fetchColumn();
$qReports    = (int) $db->query("SELECT COUNT(*) FROM reports WHERE status = 'new'")->fetchColumn();
$qDealers    = (int) $db->query('SELECT COUNT(*) FROM dealers')->fetchColumn();
$import      = tp_import_health($db);

$cats = $db->query(
    'SELECT category, COUNT(*) c FROM listings GROUP BY category ORDER BY c DESC, category LIMIT 12'
)->fetchAll();

$makes = $db->query(
    'SELECT manufacturer, COUNT(*) c FROM listings WHERE manufacturer <> "" GROUP BY manufacturer ORDER BY c DESC LIMIT 10'
)->fetchAll();

$recent = $db->query(
    'SELECT id, title, category, updated FROM listings ORDER BY updated_at DESC LIMIT 8'
)->fetchAll();

admin_header('Dashboard', 'dashboard');
?>
<h1>Dashboard</h1>
<p class="sub">Overview of <?= e(TP_DB_NAME) ?> — the database behind the public site.</p>

<div class="grid">
    <div class="stat"><div class="n"><?= number_format($total) ?></div><div class="l">Total listings</div></div>
    <div class="stat"><div class="n"><?= number_format($qPublished) ?></div><div class="l">Published</div></div>
    <div class="stat"><div class="n"><?= number_format($qPending) ?></div><div class="l">Pending review</div></div>
    <div class="stat"><div class="n"><?= number_format($qWithPrice) ?></div><div class="l">With asking price</div></div>
    <div class="stat"><div class="n"><?= number_format($qDealers) ?></div><div class="l">Dealers</div></div>
    <div class="stat"><div class="n"><?= number_format($qReports) ?></div><div class="l">Open reports</div></div>
</div>

<div class="card">
    <h2>Authorized inventory progress</h2>
    <p class="sub" style="margin-top:0">
        Only active rows with <code>source_authorized = 1</code> that are not generated demo data count toward the
        <?= number_format($import['target']) ?>-listing goal. Generated demo rows are excluded from the public
        marketplace. Unverified legacy captures are public only with a visible “Unverified source” label and never
        count toward the goal.
    </p>
    <div style="background:#e5e7eb;border-radius:999px;height:16px;overflow:hidden;margin:10px 0">
        <div style="width:<?= e((string) $import['progressPct']) ?>%;height:100%;background:<?= $import['authorized'] >= $import['target'] ? '#16a34a' : '#1d4ed8' ?>"></div>
    </div>
    <p class="sub" style="margin:0 0 12px">
        <strong><?= number_format($import['authorized']) ?></strong> authorized of
        <strong><?= number_format($import['target']) ?></strong> (<?= e((string) $import['progressPct']) ?>%).
        <?= number_format($import['synthetic']) ?> demo row(s) are excluded from public search.
        <?= number_format($import['legacyPublic']) ?> unverified legacy row(s) are visible but clearly labelled;
        <?= number_format(max(0, $import['legacy'] - $import['legacyPublic'])) ?> archived duplicate(s) are hidden.
    </p>
    <a class="btn primary" href="imports.php">Manage imports</a>
    <a class="btn" href="imports.php?template=csv">Download CSV template</a>
</div>

<?php if ($qPending > 0 || $qReports > 0): ?>
<div class="card">
    <h2>Needs attention</h2>
    <p>
        <?php if ($qPending > 0): ?>
        <a class="btn small primary" href="listings.php?status=pending">Review <?= number_format($qPending) ?> pending listing<?= $qPending === 1 ? '' : 's' ?></a>
        <?php endif; ?>
        <?php if ($qReports > 0): ?>
        <a class="btn small danger" href="reports.php"><?= number_format($qReports) ?> open report<?= $qReports === 1 ? '' : 's' ?></a>
        <?php endif; ?>
    </p>
</div>
<?php endif; ?>

<div class="grid">
    <div class="stat"><div class="n"><?= number_format($qAT) ?></div><div class="l">Auction (isAT)</div></div>
    <div class="stat"><div class="n"><?= number_format($qEF) ?></div><div class="l">Matching engine (isEF)</div></div>
    <div class="stat"><div class="n"><?= number_format($qFeatured) ?></div><div class="l">Featured</div></div>
    <div class="stat"><div class="n"><?= number_format($qPremium) ?></div><div class="l">Premium</div></div>
</div>

<div class="grid">
    <div class="card">
        <h2>Top categories</h2>
        <table class="list">
            <tr><th>Category</th><th>Count</th></tr>
            <?php foreach ($cats as $c): ?>
            <tr><td><?= e($c['category']) ?></td><td><?= number_format((int) $c['c']) ?></td></tr>
            <?php endforeach; ?>
        </table>
    </div>
    <div class="card">
        <h2>Top manufacturers</h2>
        <table class="list">
            <tr><th>Make</th><th>Count</th></tr>
            <?php foreach ($makes as $m): ?>
            <tr><td><?= e($m['manufacturer']) ?></td><td><?= number_format((int) $m['c']) ?></td></tr>
            <?php endforeach; ?>
        </table>
    </div>
</div>

<div class="card">
    <h2>Public data sync</h2>
    <p class="sub">The public site reads <code>js/data.js</code>. It is regenerated automatically whenever a listing is added, edited, or deleted. Use the button below to run the same rebuild manually.</p>
    <form method="post" style="margin-bottom:8px">
        <?= csrf_field() ?>
        <button class="btn" type="submit" name="regen" value="1">Re-generate public data file</button>
    </form>
    <p class="sub"><b>Note:</b> to restore the original 729 listings, run <code>php admin/inc/seed.php</code> from the terminal (this replaces all current edits).</p>
</div>

<div class="card">
    <h2>Recently updated</h2>
    <table class="list">
        <tr><th>ID</th><th>Title</th><th>Category</th><th>Updated</th></tr>
        <?php foreach ($recent as $r): ?>
        <tr>
            <td><a href="edit.php?id=<?= (int) $r['id'] ?>"><?= (int) $r['id'] ?></a></td>
            <td><?= e($r['title']) ?></td>
            <td><?= e($r['category']) ?></td>
            <td><?= e($r['updated']) ?></td>
        </tr>
        <?php endforeach; ?>
    </table>
</div>
<?php admin_footer(); ?>