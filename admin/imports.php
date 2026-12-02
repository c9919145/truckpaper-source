<?php
declare(strict_types=1);

/**
 * Admin → Imports.
 *
 * The single place to see how much inventory is real, what is still demo or
 * unverified, and to run an authorized CSV/JSON/XML feed. It never scrapes and
 * never accepts a real import without an authorized source + license reference.
 */

require_once __DIR__ . '/inc/bootstrap.php';
require_once __DIR__ . '/inc/importer.php';
require_login();

$db = db();
$admin = current_admin();

/* Template download must happen before any HTML is emitted. */
if (isset($_GET['template'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="inventory-template.csv"');
    header('Cache-Control: no-store');
    echo tp_import_template_csv();
    exit;
}

if (is_post()) {
    csrf_check();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'source') {
        $name = trim((string) ($_POST['name'] ?? ''));
        $slug = tp_slugify((string) ($_POST['slug'] ?? $name));
        $url = trim((string) ($_POST['url'] ?? ''));
        $status = (string) ($_POST['authorization_status'] ?? 'pending');
        if (!in_array($status, ['authorized', 'pending', 'unavailable'], true)) {
            $status = 'pending';
        }
        $license = trim((string) ($_POST['license_reference'] ?? ''));
        $notes = trim((string) ($_POST['notes'] ?? ''));
        $active = isset($_POST['active']) ? 1 : 0;
        if ($name === '') {
            flash_set('Source name is required.', 'err');
        } elseif ($status === 'authorized' && $license === '') {
            flash_set('An authorized source needs a license / feed-agreement reference.', 'err');
        } else {
            $db->prepare(
                'INSERT INTO import_sources (name, slug, url, authorization_status, license_reference, notes, active)
                 VALUES (?, ?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE name = VALUES(name), url = VALUES(url),
                    authorization_status = VALUES(authorization_status),
                    license_reference = VALUES(license_reference), notes = VALUES(notes), active = VALUES(active)'
            )->execute([$name, $slug, $url, $status, $license, mb_substr($notes, 0, 2000), $active]);
            admin_audit($db, 'source.saved', 'import_source', $slug, ['status' => $status, 'license' => $license]);
            flash_set('Source saved.');
        }
        header('Location: imports.php');
        exit;
    }

    if ($action === 'import') {
        $sourceSlug = (string) ($_POST['source'] ?? '');
        $st = $db->prepare('SELECT * FROM import_sources WHERE slug = ? LIMIT 1');
        $st->execute([$sourceSlug]);
        $source = $st->fetch() ?: null;
        if (!$source) {
            flash_set('Choose a known source first.', 'err');
            header('Location: imports.php');
            exit;
        }

        $license = trim((string) ($_POST['license_reference'] ?? ''));
        if ($license === '') {
            $license = trim((string) ($source['license_reference'] ?? ''));
        }
        $authorized = isset($_POST['authorized']) || $source['authorization_status'] === 'authorized';
        $dry = isset($_POST['dry_run']);
        $update = isset($_POST['update_existing']);

        if (!isset($_FILES['file']) || !is_array($_FILES['file']) || ($_FILES['file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            flash_set('Choose a CSV, JSON, or XML file to upload.', 'err');
            header('Location: imports.php');
            exit;
        }
        $file = $_FILES['file'];
        if ((int) $file['size'] > 25 * 1024 * 1024) {
            flash_set('That file is larger than the 25 MB upload limit. Split it into batches.', 'err');
            header('Location: imports.php');
            exit;
        }
        $ext = strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, ['csv', 'tsv', 'json', 'xml'], true)) {
            flash_set('Only CSV, TSV, JSON, or XML feeds are supported.', 'err');
            header('Location: imports.php');
            exit;
        }

        set_time_limit(180);
        try {
            $parsed = tp_import_parse_file((string) $file['tmp_name'], $ext);
        } catch (Throwable $e) {
            flash_set('Could not parse the file: ' . $e->getMessage(), 'err');
            header('Location: imports.php');
            exit;
        }

        $summary = tp_import_run($db, [
            'rows' => $parsed['rows'],
            'source_name' => (string) $source['name'],
            'source_id' => (int) $source['id'],
            'source_authorized' => $authorized,
            'license_reference' => $license,
            'data_origin' => 'authorized_feed',
            'file_name' => (string) $file['name'],
            'file_hash' => hash_file('sha256', (string) $file['tmp_name']),
            'file_format' => $parsed['format'],
            'dry_run' => $dry,
            'update_existing' => $update,
            'created_by' => is_array($admin) ? (int) ($admin['id'] ?? 0) : null,
        ]);

        admin_audit($db, 'import.run', 'import_run', (string) ($summary['runId'] ?? ''), [
            'source' => $source['slug'],
            'dryRun' => $dry,
            'authorized' => $authorized,
            'summary' => $summary,
        ]);
        flash_set($summary['message'], $summary['ok'] ? 'ok' : 'err');
        header('Location: imports.php');
        exit;
    }

    if ($action === 'expire') {
        $n = $db->exec("UPDATE listings SET availability = 'expired'
                         WHERE expires_at IS NOT NULL AND expires_at < NOW() AND availability <> 'expired'");
        flash_set(number_format((int) $n) . ' expired listing(s) marked unavailable.');
        header('Location: imports.php');
        exit;
    }
}

$health = tp_import_health($db);
$sources = $health['sources'];
$runs = $db->query('SELECT * FROM import_runs ORDER BY id DESC LIMIT 15')->fetchAll();
$errors = $db->query(
    'SELECT e.*, r.source_name FROM import_errors e
       JOIN import_runs r ON r.id = e.run_id
      ORDER BY e.id DESC LIMIT 25'
)->fetchAll();

$missingRows = $db->query(
    "SELECT id, title, category, manufacturer, year, data_origin
       FROM listings
      WHERE title = '' OR category = '' OR manufacturer = '' OR year = ''
      ORDER BY id DESC LIMIT 10"
)->fetchAll();

$dupeRows = $db->query(
    "SELECT dedupe_hash, COUNT(*) c, GROUP_CONCAT(id ORDER BY id LIMIT 5) ids
       FROM listings WHERE dedupe_hash <> '' GROUP BY dedupe_hash HAVING COUNT(*) > 1
      ORDER BY c DESC LIMIT 10"
)->fetchAll();

$migrationCurrent = tp_migrations()->applied($db);
$migrationPending = array_diff(tp_migrations()->ids(), $migrationCurrent);

admin_header('Imports', 'imports');
?>
<h1>Import management</h1>
<p class="sub">Authorized inventory only. Demo and unverified captures are counted separately and never toward the 5,000 goal.</p>

<?php if ($migrationPending): ?>
<div class="flash err">
    Pending migration(s): <?= e(implode(', ', $migrationPending)) ?>.
    Run <code>php admin/inc/migrate.php</code> from the host terminal before importing.
</div>
<?php endif; ?>

<div class="grid">
    <div class="stat"><div class="n"><?= number_format($health['authorized']) ?></div><div class="l">Authorized listings</div></div>
    <div class="stat"><div class="n"><?= number_format($health['synthetic']) ?></div><div class="l">Demo / synthetic</div></div>
    <div class="stat"><div class="n"><?= number_format($health['legacy']) ?></div><div class="l">Legacy unverified</div></div>
    <div class="stat"><div class="n"><?= number_format($health['published']) ?></div><div class="l">Published</div></div>
    <div class="stat"><div class="n"><?= number_format($health['missing']) ?></div><div class="l">Missing core fields</div></div>
    <div class="stat"><div class="n"><?= number_format($health['duplicateGroups']) ?></div><div class="l">Shared-description groups</div></div>
    <div class="stat"><div class="n" style="<?= $health['vinCollisions'] ? 'color:#b91c1c' : '' ?>"><?= number_format($health['vinCollisions']) ?></div><div class="l">Published VIN collisions</div></div>
</div>

<div class="card">
    <h2>Progress toward <?= number_format($health['target']) ?></h2>
    <div style="background:#e5e7eb;border-radius:999px;height:16px;overflow:hidden;margin:10px 0">
        <div style="width:<?= e((string) $health['progressPct']) ?>%;height:100%;background:<?= $health['authorized'] >= $health['target'] ? '#16a34a' : '#1d4ed8' ?>"></div>
    </div>
    <p class="sub" style="margin:0">
        <strong><?= number_format($health['authorized']) ?></strong> of <strong><?= number_format($health['target']) ?></strong>
        authorized records (<?= e((string) $health['progressPct']) ?>%). <?= number_format($health['remaining']) ?> remaining.
        A record counts only when <code>source_authorized = 1</code> and it is not synthetic.
    </p>
    <p class="sub" style="margin-top:10px">
        Database: <strong><?= number_format($health['total']) ?></strong> rows,
        <strong><?= number_format($health['images']) ?></strong> image rows,
        <strong><?= e((string) $health['tableSizeMb']) ?> MB</strong> listings table,
        <strong><?= number_format($health['runCount']) ?></strong> import run(s).
        <?php if ($health['expired']): ?>
        <strong><?= number_format($health['expired']) ?></strong> expired —
        <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="action" value="expire"><button class="btn small" type="submit">Mark expired unavailable</button></form>
        <?php endif; ?>
    </p>
</div>

<?php if ($health['synthetic'] > 0): ?>
<div class="flash info">
    <strong><?= number_format($health['synthetic']) ?></strong> records are generated demo inventory. They are clearly tagged
    <code>data_origin = synthetic</code> and must not be presented as a dealer's real stock or counted toward the target.
    Import an authorized feed to replace them.
</div>
<?php endif; ?>

<?php if ($health['legacy'] > 0): ?>
<div class="flash info">
    <strong><?= number_format($health['legacy']) ?></strong> legacy capture(s) have unverified provenance
    (<?= number_format($health['legacyPublic']) ?> currently public, the rest archived or unavailable). They are
    published only with an “Unverified source” label, do not count toward the target, and should be replaced by an
    authorized feed before launch.
</div>
<?php endif; ?>

<div class="card">
    <h2>Provenance and licensing risk</h2>
    <p class="sub">Nothing below is counted as authorized inventory. It is published only with an
    “Unverified source” label while a licensed feed is arranged.</p>
    <table class="list">
        <tr><th>Public legacy rows</th><td><?= number_format($health['legacyPublic']) ?></td></tr>
        <tr><th>Rows carrying third-party descriptions</th><td><?= number_format($health['unverifiedDescriptions']) ?></td></tr>
        <tr><th>Rows carrying third-party photos</th><td><?= number_format($health['unverifiedPhotos']) ?></td></tr>
        <tr><th>Rows without a verifiable source host</th><td><?= number_format($health['unverifiableSources']) ?></td></tr>
    </table>
    <p class="sub" style="margin-top:12px">
        To replace this content legitimately, obtain written reuse permission or a dealer/cloud
        inventory feed from Sandhills (TruckPaper), then import it here with the agreement
        reference. Until then, do not present these rows as the site’s own inventory or remove the
        provenance label. Rights-holder questions:
        <a href="mailto:c9919145@gmail.com">c9919145@gmail.com</a> ·
        <a href="tel:+19134897118">+1 913-489-7118</a>.
    </p>
</div>

<?php if ($health['duplicateGroups'] > 0): ?>
<div class="flash info">
    <strong><?= number_format($health['duplicateGroups']) ?></strong> published group(s) share a dedupe hash.
    Rows with the same real VIN are true duplicates; rows that only share description fields may be distinct fleet
    units, so they are kept and reviewed rather than auto-deleted. Published VIN collisions:
    <strong><?= number_format($health['vinCollisions']) ?></strong>.
</div>
<?php endif; ?>

<div class="card">
    <h2>Run an authorized import</h2>
    <p class="sub">CSV, TSV, JSON, or XML. A real import is refused unless the source is marked authorized and a license/feed reference is present. Use a dry run to validate first. <a href="imports.php?template=csv">Download the CSV template</a>.</p>
    <form method="post" enctype="multipart/form-data" class="frow" style="flex-wrap:wrap;align-items:flex-end">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="import">
        <label style="display:flex;flex-direction:column;gap:4px">Feed file
            <input class="field" type="file" name="file" accept=".csv,.tsv,.json,.xml" required>
        </label>
        <label style="display:flex;flex-direction:column;gap:4px">Source
            <select class="field" name="source" required>
                <?php foreach ($sources as $s): ?>
                <option value="<?= e($s['slug']) ?>"><?= e($s['name']) ?> (<?= e($s['authorization_status']) ?>)</option>
                <?php endforeach; ?>
            </select>
        </label>
        <label style="display:flex;flex-direction:column;gap:4px">License / agreement reference
            <input class="field" type="text" name="license_reference" placeholder="e.g. Dealer feed agreement 2026-01" style="min-width:260px">
        </label>
        <label class="auth-check" style="display:flex;gap:6px;align-items:center"><input type="checkbox" name="authorized" value="1"> I confirm reuse is authorized</label>
        <label class="auth-check" style="display:flex;gap:6px;align-items:center"><input type="checkbox" name="dry_run" value="1" checked> Dry run</label>
        <label class="auth-check" style="display:flex;gap:6px;align-items:center"><input type="checkbox" name="update_existing" value="1"> Update existing</label>
        <button class="btn primary" type="submit">Run import</button>
    </form>
</div>

<div class="card">
    <h2>Data sources &amp; authorization</h2>
    <table class="list">
        <tr><th>Source</th><th>Status</th><th>License reference</th><th>Notes</th><th>Active</th></tr>
        <?php foreach ($sources as $s): ?>
        <tr>
            <td><strong><?= e($s['name']) ?></strong><div style="font-size:11px;color:#9ca3af"><?= e($s['slug']) ?><?= $s['url'] ? ' · ' . e($s['url']) : '' ?></div></td>
            <td><span class="tag <?= $s['authorization_status'] === 'authorized' ? 'ef' : ($s['authorization_status'] === 'unavailable' ? 'auction' : 'sale') ?>"><?= e($s['authorization_status']) ?></span></td>
            <td><?= e($s['license_reference']) ?: '<span style="color:#9ca3af">—</span>' ?></td>
            <td style="max-width:420px"><?= e($s['notes'] ?? '') ?></td>
            <td><?= $s['active'] ? 'Yes' : 'No' ?></td>
        </tr>
        <?php endforeach; ?>
    </table>
    <h3 style="margin-top:18px">Add / update a source</h3>
    <form method="post" class="frow" style="flex-wrap:wrap;align-items:flex-end">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="source">
        <label style="display:flex;flex-direction:column;gap:4px">Name<input class="field" name="name" required style="min-width:200px"></label>
        <label style="display:flex;flex-direction:column;gap:4px">Slug<input class="field" name="slug" placeholder="auto from name"></label>
        <label style="display:flex;flex-direction:column;gap:4px">URL<input class="field" name="url" style="min-width:220px"></label>
        <label style="display:flex;flex-direction:column;gap:4px">Status
            <select class="field" name="authorization_status">
                <option value="pending">Pending</option>
                <option value="authorized">Authorized</option>
                <option value="unavailable">Unavailable</option>
            </select>
        </label>
        <label style="display:flex;flex-direction:column;gap:4px">License reference<input class="field" name="license_reference" style="min-width:220px"></label>
        <label style="display:flex;flex-direction:column;gap:4px">Notes<input class="field" name="notes" style="min-width:260px"></label>
        <label class="auth-check" style="display:flex;gap:6px;align-items:center"><input type="checkbox" name="active" value="1" checked> Active</label>
        <button class="btn" type="submit">Save source</button>
    </form>
</div>

<div class="card">
    <h2>Import history</h2>
    <?php if (!$runs): ?>
    <p class="sub">No imports yet. The first authorized feed run will appear here.</p>
    <?php else: ?>
    <table class="list">
        <tr><th>#</th><th>When</th><th>Source</th><th>Status</th><th>Rows</th><th>New</th><th>Updated</th><th>Dupes</th><th>Failed</th><th>Missing</th><th>File</th></tr>
        <?php foreach ($runs as $r): ?>
        <tr>
            <td><?= (int) $r['id'] ?></td>
            <td><?= e($r['started_at']) ?><?= $r['dry_run'] ? ' <span class="tag sale">dry</span>' : '' ?></td>
            <td><?= e($r['source_name']) ?><div style="font-size:11px;color:<?= $r['source_authorized'] ? '#166534' : '#991b1b' ?>"><?= $r['source_authorized'] ? 'authorized' : 'not authorized' ?></div></td>
            <td><?= e($r['status']) ?></td>
            <td><?= number_format((int) $r['total_rows']) ?></td>
            <td><?= number_format((int) $r['imported']) ?></td>
            <td><?= number_format((int) $r['updated']) ?></td>
            <td><?= number_format((int) $r['skipped_duplicate']) ?></td>
            <td><?= number_format((int) $r['failed']) ?></td>
            <td><?= number_format((int) $r['missing_fields']) ?></td>
            <td style="max-width:220px;overflow:hidden;text-overflow:ellipsis"><?= e($r['file_name']) ?></td>
        </tr>
        <?php endforeach; ?>
    </table>
    <?php endif; ?>
</div>

<div class="grid">
    <div class="card">
        <h2>Recent import errors</h2>
        <?php if (!$errors): ?>
        <p class="sub">None recorded.</p>
        <?php else: ?>
        <table class="list">
            <tr><th>Run</th><th>Row</th><th>Field</th><th>Message</th></tr>
            <?php foreach ($errors as $e): ?>
            <tr><td><?= (int) $e['run_id'] ?></td><td><?= (int) $e['row_number'] ?></td><td><?= e($e['field_name']) ?></td><td><?= e($e['message']) ?></td></tr>
            <?php endforeach; ?>
        </table>
        <?php endif; ?>
    </div>
    <div class="card">
        <h2>Missing core fields</h2>
        <?php if (!$missingRows): ?>
        <p class="sub">Every listing has a title, category, manufacturer, and year.</p>
        <?php else: ?>
        <table class="list">
            <tr><th>ID</th><th>Title</th><th>Category</th><th>Make</th><th>Year</th></tr>
            <?php foreach ($missingRows as $m): ?>
            <tr><td><a href="edit.php?id=<?= (int) $m['id'] ?>"><?= (int) $m['id'] ?></a></td><td><?= e($m['title']) ?></td><td><?= e($m['category']) ?></td><td><?= e($m['manufacturer']) ?></td><td><?= e($m['year']) ?></td></tr>
            <?php endforeach; ?>
        </table>
        <?php endif; ?>
    </div>
</div>

<div class="card">
    <h2>Duplicate candidates</h2>
    <?php if (!$dupeRows): ?>
    <p class="sub">No duplicate dedupe hashes.</p>
    <?php else: ?>
    <table class="list">
        <tr><th>Hash</th><th>Count</th><th>Listing IDs</th></tr>
        <?php foreach ($dupeRows as $d): ?>
        <tr><td style="font-family:monospace;font-size:11px"><?= e($d['dedupe_hash']) ?></td><td><?= (int) $d['c'] ?></td><td><?= e($d['ids']) ?></td></tr>
        <?php endforeach; ?>
    </table>
    <?php endif; ?>
</div>
<?php admin_footer();
