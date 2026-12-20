<?php
/**
 * Streams one payment screenshot / expense bill. Never a public file URL.
 *
 * Who may see it:
 *   - the person who uploaded it;
 *   - ONLINE_PAYMENT_APPROVE (payments) / FINANCIAL_APPROVE_EXPENSES (expenses);
 *   - an expense bill, to whoever holds that expense's live 60-minute approval
 *     link (?token=…, owner E2), without signing in.
 */
require_once __DIR__ . '/config/auth.php';   // session, no require_login (token path)
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/permissions.php';
require_once __DIR__ . '/config/online_proofs.php';

function proof_image_deny(int $code, string $msg): void
{
    http_response_code($code);
    header('Content-Type: text/plain; charset=utf-8');
    echo $msg;
    exit;
}

if (!proofs_ready($pdo)) { proof_image_deny(404, 'Not set up.'); }

$id = (int) ($_GET['id'] ?? 0);
$st = $pdo->prepare('SELECT id, source_type, source_id, mime, bytes, added_by, deleted_at FROM proof_images WHERE id = ?');
$st->execute([$id]);
$pic = $st->fetch();
if (!$pic) { proof_image_deny(404, 'No such picture.'); }

$allowed = false;
if (is_logged_in()) {
    refresh_session_permissions($pdo);
    $allowed = proof_can_view($pic);
}
$rawToken = (string) ($_GET['token'] ?? '');
if (!$allowed && $rawToken !== '' && $pic['source_type'] === 'expense') {
    require_once __DIR__ . '/config/expense_approval.php';
    $res = resolve_expense_token($pdo, $rawToken);
    $allowed = $res['ok'] && (int) $res['expense_id'] === (int) $pic['source_id'];
}
if (!$allowed) { proof_image_deny(403, 'Not allowed.'); }
if ($pic['deleted_at'] !== null || $pic['bytes'] === null) {
    proof_image_deny(410, 'This picture was deleted after ' . PROOF_KEEP_DAYS . ' days.');
}

header('Content-Type: ' . $pic['mime']);
header('Content-Length: ' . strlen($pic['bytes']));
header('Content-Disposition: inline; filename="proof-' . (int) $pic['id'] . '.' . ($pic['mime'] === 'image/png' ? 'png' : ($pic['mime'] === 'image/webp' ? 'webp' : 'jpg')) . '"');
header('Cache-Control: private, max-age=3600');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'");
echo $pic['bytes'];
