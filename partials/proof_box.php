<?php
/**
 * The payment screenshot / expense bill box (docs/ONLINE_PAYMENT_PROOF_SPEC.md,
 * mock_online_approvals.html screens 3 and 4).
 *
 *   echo proof_box($pdo, 'bill', $billId);           // after a payment is saved
 *   echo proof_form_box();                            // inside the Post expense form
 *   echo proof_thumb_link($pdo, $pic);                // small "View bill" link for lists
 *
 * Renders nothing when the migration has not run, the payment is cash, or the
 * viewer is not the person who took it (they see nothing to do).
 */
require_once __DIR__ . '/../config/online_proofs.php';
require_once __DIR__ . '/../config/impersonation.php';   // imp_csrf_token()

/** The script tag, once per page. */
function proof_assets(): string
{
    static $done = false;
    if ($done) { return ''; }
    $done = true;
    $v = @filemtime(__DIR__ . '/../assets/js/proof-upload.js') ?: time();
    return '<script src="assets/js/proof-upload.js?v=' . $v . '" defer></script>';
}

/** URL of a picture for <img>, or null once its 7 days are up. */
function proof_image_url(array $pic, string $token = ''): ?string
{
    if (!empty($pic['deleted_at'])) { return null; }
    return 'proof_image.php?id=' . (int) $pic['id'] . ($token !== '' ? '&token=' . urlencode($token) : '');
}

function proof_box(PDO $pdo, string $type, int $id, bool $reloadAfter = false): string
{
    if (!proofs_ready($pdo) || !proof_is_type($type) || $id <= 0) { return ''; }
    $src = proof_source_row($pdo, $type, $id);
    if (!$src) { return ''; }
    if ($type !== 'expense' && !proof_is_online_payment($src)) { return ''; }
    $src = proof_attach($pdo, [$src])[0];
    $uid = (int) ($_SESSION['user_id'] ?? 0);
    $h = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES);
    $word = $type === 'expense' ? 'bill' : 'screenshot';

    // Already has a picture: show it (to whoever may view it).
    if ($src['pic']) {
        if (!proof_can_view($src['pic'])) { return ''; }
        $url = proof_image_url($src['pic']);
        $out = '<div class="proof-box is-done"><div class="proof-done">'
             . ($url ? '<a href="' . $h($url) . '" target="_blank" rel="noopener"><img src="' . $h($url) . '" alt="' . $h(ucfirst($word)) . ' of ' . $h($src['number']) . '"></a>'
                     : '<div class="proof-gone">Picture deleted<br>(7 days)</div>')
             . '<div><b class="proof-ok">' . ucfirst($word) . ' saved · ' . $h(date('d/m h:i A', strtotime($src['pic']['added_at']))) . '</b>'
             . '<div class="proof-sub">' . ($src['approval'] ? 'Approved by ' . $h($src['approval']['approver_name']) : 'Waiting for admin approval.') . '</div>'
             . ($src['same'] ? '<div class="proof-msg warn">This picture was already used on ' . $h($src['same']['number']) . '.</div>' : '')
             . '</div></div></div>';
        return $out;
    }

    if (proof_upload_block($pdo, $src, $uid) !== null) { return ''; }

    $rej = $src['rejected'];
    $out  = proof_assets();
    $out .= '<div class="proof-box" data-type="' . $h($type) . '" data-id="' . (int) $id . '" data-csrf="' . $h(imp_csrf_token()) . '"'
          . ($reloadAfter ? ' data-reload="1"' : '') . '>';
    $out .= '<input type="file" accept="image/*" capture="environment" data-proof-file="camera" hidden>'
          . '<input type="file" accept="image/*" data-proof-file="gallery" hidden>';
    $out .= '<div class="proof-ask" data-proof-ask><div class="proof-icon">' . ($type === 'expense' ? '🧾' : '📷') . '</div><div class="proof-body">';
    if ($rej) {
        $out .= '<b class="proof-bad">The ' . $word . ' of ' . $h($src['number']) . ' was rejected</b>'
              . '<div class="proof-sub">' . ($rej['reject_note'] ? '“' . $h($rej['reject_note']) . '” — ' : '') . 'Upload a new one.</div>';
    } else {
        $out .= '<b>Add the ' . ($type === 'expense' ? 'bill' : 'payment screenshot') . '</b>'
              . '<div class="proof-sub">' . ($type === 'expense'
                    ? 'The approver sees it beside the expense. Deleted after 7 days.'
                    : 'Ask the patient to show the payment on their phone, or take it from WhatsApp. It cannot be changed once saved.') . '</div>';
    }
    $out .= '<div class="proof-btns"><button type="button" class="btn" data-proof-pick="camera">Camera</button>'
          . '<button type="button" class="btn secondary" data-proof-pick="gallery">Gallery</button>'
          . '<a class="proof-later" href="my_uploads.php">Later (My uploads)</a></div>'
          . '</div></div>';
    $out .= '<div class="proof-done" data-proof-done hidden><img alt=""><div><b class="proof-ok">' . ucfirst($word) . ' saved</b>'
          . '<div class="proof-sub">Waiting for admin approval.</div></div></div>';
    $out .= '<div class="proof-msg" data-proof-msg></div></div>';
    return $out;
}

/** The bill box inside the Post expense form: posts with the form, nothing uploads on its own. */
function proof_form_box(PDO $pdo): string
{
    if (!proofs_ready($pdo)) { return ''; }
    return proof_assets()
        . '<div class="proof-box" data-mode="form">'
        . '<input type="file" accept="image/*" capture="environment" data-proof-file="camera" hidden>'
        . '<input type="file" accept="image/*" data-proof-file="gallery" hidden>'
        . '<input type="hidden" name="proof_data" value="">'
        . '<div class="proof-ask"><div class="proof-icon">🧾</div><div class="proof-body">'
        . '<b>Photo of the bill</b>'
        . '<div class="proof-sub">The approver sees it beside the expense. Deleted after 7 days.</div>'
        . '<div class="proof-btns"><button type="button" class="btn" data-proof-pick="camera">Camera</button>'
        . '<button type="button" class="btn secondary" data-proof-pick="gallery">Gallery</button>'
        . '<label class="proof-nobill"><input type="checkbox" name="no_bill" value="1"> No bill (rickshaw, tip…)</label></div>'
        . '<img data-proof-preview class="proof-preview" alt="Bill preview" hidden>'
        . '</div></div><div class="proof-msg" data-proof-msg></div></div>';
}

/**
 * Small status chip + link for lists (expense rows, approvals).
 * $row is a proof_attach()ed row.
 */
function proof_chip(array $row): string
{
    $h = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES);
    if ($row['pic']) {
        $url = proof_image_url($row['pic']);
        return $url && proof_can_view($row['pic'])
            ? '<a class="st-chip proof-chip-ok" href="' . $h($url) . '" target="_blank" rel="noopener">🧾 View ' . ($row['type'] === 'expense' ? 'bill' : 'screenshot') . '</a>'
            : '<span class="st-chip proof-chip-n">Picture deleted</span>';
    }
    if ($row['type'] === 'expense' && !empty($row['no_bill'])) { return '<span class="st-chip proof-chip-n">No bill</span>'; }
    if ($row['rejected']) { return '<span class="st-chip proof-chip-bad">Rejected, waiting</span>'; }
    return '<span class="st-chip proof-chip-bad">' . ($row['type'] === 'expense' ? 'Bill missing' : 'No screenshot') . '</span>';
}
