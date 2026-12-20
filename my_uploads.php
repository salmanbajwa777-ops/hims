<?php
/**
 * My uploads — a staff member's own online payments and expenses, with their
 * screenshot / bill (docs/ONLINE_PAYMENT_PROOF_SPEC.md 4.1, mock screen 5).
 *
 * Shows the chosen business day (default today, up to 7 days back) plus every
 * picture of theirs that admin rejected and that still waits for a new one.
 */
require_once __DIR__ . '/config/auth.php';
require_login();
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/permissions.php';
require_once __DIR__ . '/config/online_proofs.php';
require_once __DIR__ . '/partials/proof_box.php';
refresh_session_permissions($pdo);

$uid   = (int) $_SESSION['user_id'];
$ready = proofs_ready($pdo);
$today = business_day($pdo);
$oldest = date('Y-m-d', strtotime($today . ' -' . PROOF_KEEP_DAYS . ' days'));
$date  = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['date'] ?? '') ? $_GET['date'] : $today;
if ($date > $today || $date < $oldest) { $date = $today; }

$rows = $ready ? proof_user_rows($pdo, $uid, $date) : [];
$rejected = array_values(array_filter($rows, fn($r) => !$r['pic'] && $r['rejected']));
$h = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES);

$pageTitle = 'My uploads';
$headExtra = <<<CSS
<style>
.mu-head { display:flex; gap:10px; align-items:center; flex-wrap:wrap; margin-bottom:14px; }
.mu-head input { width:auto; }
.mu-row { background:var(--card); border:1px solid var(--border); border-radius:12px; padding:12px 14px; margin-bottom:10px; }
.mu-row.miss { border-color:var(--danger); border-style:dashed; }
.mu-top { display:flex; gap:10px; align-items:center; flex-wrap:wrap; }
.mu-top b { font-size:14px; }
.mu-top .grow { flex:1; }
.mu-meta { font-size:12.5px; color:var(--text-muted); margin-top:2px; }
.mu-row .proof-box { margin:10px 0 0; }
</style>
CSS;
require __DIR__ . '/partials/head.php';
$navActive = 'my_uploads';
require __DIR__ . '/partials/sidebar.php';
?>
        <div class="content">
            <div class="page-head">
                <div>
                    <h1>My uploads</h1>
                    <p>Your online payments and expenses, with their screenshot or bill. Admin approves them on the Approvals page.</p>
                </div>
            </div>

            <?php if (!$ready): ?>
                <div class="alert error">Not set up yet: the database update for screenshots has not been run.</div>
            <?php else: ?>

            <?php foreach ($rejected as $r): ?>
            <div class="proof-banner bad">
                <span style="font-size:20px">⚠</span>
                <div class="grow"><b>The <?= $r['type'] === 'expense' ? 'bill' : 'screenshot' ?> of <?= $h($r['number']) ?> was rejected</b>
                    (<?= $h(date('d M', strtotime($r['taken_at']))) ?>, Rs <?= number_format((float) $r['amount']) ?>)<?= $r['rejected']['reject_note'] ? ': “' . $h($r['rejected']['reject_note']) . '”' : '' ?>. Upload a new one below.</div>
            </div>
            <?php endforeach; ?>

            <form method="GET" class="mu-head">
                <label for="muDate" style="font-weight:600;font-size:13px;">Day</label>
                <input type="date" id="muDate" name="date" value="<?= $h($date) ?>" min="<?= $h($oldest) ?>" max="<?= $h($today) ?>" onchange="this.form.submit()">
                <noscript><button class="btn secondary" type="submit">Show</button></noscript>
            </form>

            <?php if (!$rows): ?>
                <div class="card" style="padding:18px;color:var(--text-muted);">No online payments or expenses of yours on <?= $h(date('d/m/Y', strtotime($date))) ?>.</div>
            <?php endif; ?>

            <?php foreach ($rows as $r):
                $isExp = $r['type'] === 'expense';
                $missing = proof_row_missing($r);
                if ($isExp) {
                    $appr = $r['status'] === 'APPROVED' ? '<span class="proof-chip-ok">Approved</span>'
                          : ($r['status'] === 'REJECTED' ? '<span class="proof-chip-bad">Rejected</span>' : '<span class="proof-chip-warn">Pending</span>');
                } else {
                    $appr = $r['approval'] ? '<span class="proof-chip-ok">Approved</span>' : '<span class="proof-chip-warn">Waiting</span>';
                }
            ?>
            <div class="mu-row<?= $missing ? ' miss' : '' ?>">
                <div class="mu-top">
                    <b><?= $h($r['number']) ?></b>
                    <span><?= $h($isExp ? 'Expense · ' . $r['category'] : PROOF_TYPE_LABEL[$r['type']]) ?></span>
                    <span>Rs <?= number_format((float) $r['amount']) ?></span>
                    <span class="grow"></span>
                    <?= proof_chip($r) ?>
                    <?= $appr ?>
                </div>
                <div class="mu-meta"><?= $h(date('d/m h:i A', strtotime($r['taken_at']))) ?> · <?= $h($isExp ? $r['description'] : ($r['patient_name'] . ' (MRN ' . $r['mrn'] . ')')) ?></div>
                <?php if (!$r['pic']) { echo proof_box($pdo, $r['type'], (int) $r['src_id'], true); } ?>
            </div>
            <?php endforeach; ?>

            <?php endif; ?>
        </div>
    </div>
</div>
</body>
</html>
