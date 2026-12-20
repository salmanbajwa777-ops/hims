<?php
/**
 * POST a payment screenshot / expense bill (assets/js/proof-upload.js).
 * Fields: type, id, csrf, picture (file). Answers JSON:
 *   { ok, message, same?, image?, time? }
 * Every rule is checked again in proof_add() (config/online_proofs.php).
 */
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/permissions.php';
require_once __DIR__ . '/config/impersonation.php';
require_once __DIR__ . '/config/online_proofs.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function proof_json(array $a, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($a);
    exit;
}

if (!is_logged_in()) {
    proof_json(['ok' => false, 'message' => 'You are signed out. Sign in again and retry.'], 401);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    proof_json(['ok' => false, 'message' => 'POST only.'], 405);
}
if (!imp_csrf_valid($_POST['csrf'] ?? null)) {
    proof_json(['ok' => false, 'message' => 'Your page expired. Reload it and try again.'], 400);
}
// An admin viewing as someone else must not put pictures on that person's payments.
if (is_impersonating()) {
    proof_json(['ok' => false, 'message' => 'Stop "view as" first; pictures are added by the person who took the payment.'], 403);
}

$type = (string) ($_POST['type'] ?? '');
$id   = (int) ($_POST['id'] ?? 0);
$file = $_FILES['picture'] ?? null;
if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
    proof_json(['ok' => false, 'message' => 'No picture arrived. Try again.'], 400);
}
if ((int) $file['size'] > PROOF_MAX_BYTES) {
    proof_json(['ok' => false, 'message' => 'The picture is too large (over 300 KB).'], 400);
}
$bytes = (string) file_get_contents($file['tmp_name']);

$res = proof_add($pdo, $type, $id, $bytes, (int) $_SESSION['user_id']);
if (!$res['ok']) {
    proof_json(['ok' => false, 'message' => $res['message']], 422);
}

$st = $pdo->prepare('SELECT id, added_at FROM proof_images WHERE source_type = ? AND source_id = ? AND rejected_at IS NULL ORDER BY id DESC LIMIT 1');
$st->execute([$type, $id]);
$pic = $st->fetch();
proof_json([
    'ok'      => true,
    'message' => $res['message'],
    'same'    => $res['same'],
    'image'   => $pic ? 'proof_image.php?id=' . (int) $pic['id'] : null,
    'time'    => $pic ? date('d/m h:i A', strtotime($pic['added_at'])) : null,
]);
