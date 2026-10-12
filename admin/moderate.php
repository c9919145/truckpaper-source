<?php
declare(strict_types=1);

require_once __DIR__ . '/inc/bootstrap.php';
require_login();

if (!is_post()) {
    header('Location: listings.php');
    exit;
}

csrf_check();

$db     = db();
$id     = (int) ($_POST['id'] ?? 0);
$action = (string) ($_POST['action'] ?? '');

/* Only ever redirect to a known page, so the POST cannot be turned into an
 * open redirect. */
$back = (string) ($_POST['return'] ?? '');
if ($back === '' || str_contains($back, '://') || str_starts_with($back, '//') || str_contains($back, "\n")) {
    $back = 'listings.php';
}

$transitions = [
    'approve' => ['status' => 'published', 'label' => 'approved'],
    'publish' => ['status' => 'published', 'label' => 'published'],
    'reject'  => ['status' => 'rejected',  'label' => 'rejected'],
    'pending' => ['status' => 'pending',   'label' => 'returned to review'],
    'hide'    => ['status' => 'draft',     'label' => 'hidden'],
];

if ($id <= 0 || !isset($transitions[$action])) {
    flash_set('Unknown moderation action.', 'err');
    header('Location: ' . $back);
    exit;
}

$st = $db->prepare('SELECT id, status FROM listings WHERE id = ?');
$st->execute([$id]);
$current = $st->fetch();
if (!$current) {
    flash_set('Listing #' . $id . ' not found.', 'err');
    header('Location: ' . $back);
    exit;
}

$to    = $transitions[$action]['status'];
$label = $transitions[$action]['label'];
$admin = current_admin();

$sets   = ['status = :status'];
$params = [':status' => $to, ':id' => $id];
if ($to === 'published') {
    $sets[]               = 'approved_at = NOW()';
    $sets[]               = 'reviewed_by = :by';
    $params[':by']        = (int) ($admin['id'] ?? 0);
} elseif ($to === 'rejected') {
    $sets[]        = 'approved_at = NULL';
    $sets[]        = 'reviewed_by = :by';
    $params[':by'] = (int) ($admin['id'] ?? 0);
}

$db->prepare('UPDATE listings SET ' . implode(', ', $sets) . ' WHERE id = :id')->execute($params);

admin_audit($db, 'listing.' . $action, 'listing', (string) $id, [
    'from' => (string) $current['status'],
    'to'   => $to,
]);

regen_public_data($db);

flash_set('Listing #' . $id . ' ' . $label . '.');
header('Location: ' . $back);
exit;
