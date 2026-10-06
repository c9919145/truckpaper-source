<?php
declare(strict_types=1);

require_once __DIR__ . '/inc/bootstrap.php';
require_login();

if (!is_post()) {
    header('Location: listings.php');
    exit;
}

csrf_check();

$db = db();
$id = (int) ($_POST['id'] ?? 0);
if ($id > 0) {
    $st = $db->prepare('SELECT 1 FROM listings WHERE id = ?');
    $st->execute([$id]);
    if ($st->fetchColumn() !== false) {
        $db->prepare('DELETE FROM listings WHERE id = ?')->execute([$id]);
        regen_public_data($db);
        flash_set('Listing #' . $id . ' deleted.');
    } else {
        flash_set('Listing #' . $id . ' not found.', 'err');
    }
}

header('Location: listings.php');
exit;