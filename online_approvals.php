<?php
/**
 * Approvals — online payment screenshots and expense bills, side by side.
 * Spec docs/ONLINE_PAYMENT_PROOF_SPEC.md 4.2, mock_online_approvals.html screens 1–2.
 *
 * Online payments tab (ONLINE_PAYMENT_APPROVE): open the bank / wallet app beside
 * this page; "I saw this money" records what arrived. Approving moves no money.
 * Expense bills tab (FINANCIAL_APPROVE_EXPENSES): the existing expense
 * Approve / Reject (decide_expense()), with the bill picture beside it.
 * Nobody approves or rejects a picture of their own payment / expense.
 */
require_once __DIR__ . '/config/auth.php';
require_login();
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/permissions.php';
require_once __DIR__ . '/config/impersonation.php';
require_once __DIR__ . '/config/online_proofs.php';
require_once __DIR__ . '/config/expense_approval.php';
require_once __DIR__ . '/config/notify.php';
require_once __DIR__ . '/partials/proof_box.php';
refresh_session_permissions($pdo);

$canPay = has_permission('ONLINE_PAYMENT_APPROVE');
$canExp = has_permission('FINANCIAL_APPROVE_EXPENSES');
if (!$canPay && !$canExp) { require_permission('ONLINE_PAYMENT_APPROVE'); }

$uid   = (int) $_SESSION['user_id'];
$ready = proofs_ready($pdo);
$tab   = ($_GET['tab'] ?? '') === 'expenses' || !$canPay ? 'expenses' : 'payments';
if ($tab === 'expenses' && !$canExp) { $tab = 'payments'; }
$today = business_day($pdo);
$date  = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['date'] ?? '') ? $_GET['date'] : $today;
if ($date > $today) { $date = $today; }
$fType = in_array($_GET['stream'] ?? '', PROOF_PAYMENT_TYPES, true) ? $_GET['stream'] : '';
$fUser = (int) ($_GET['staff'] ?? 0);

$selfUrl = function (array $over = []) use ($tab, $date, $fType, $fUser): string {
    $q = array_merge(['tab' => $tab, 'date' => $date, 'stream' => $fType, 'staff' => $fUser ?: ''], $over);
    return 'online_approvals.php?' . http_build_query(array_filter($q, fn($v) => $v !== '' && $v !== null));
};

// ---------------- Actions (POST → redirect) ----------------
if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $flash = ['type' => 'error', 'message' => ''];
    $action = (string) ($_POST['action'] ?? '');
    if (!imp_csrf_valid($_POST['imp_csrf'] ?? null)) {
        $flash['message'] = 'Your page expired. Reload and try again.';
    } elseif (is_impersonating()) {
        $flash['message'] = 'Stop "view as" first; approvals are made as yourself.';
    } elseif ($action === 'approve' && $canPay) {
        $amount = (float) str_replace(',', '', (string) ($_POST['amount'] ?? '0'));
        $r = proof_approve($pdo, (string) ($_POST['type'] ?? ''), (int) ($_POST['id'] ?? 0), $amount, $uid);
        $flash = ['type' => $r['ok'] ? 'success' : 'error', 'message' => $r['message']];
    } elseif ($action === 'undo' && $canPay) {
        $r = proof_undo($pdo, (int) ($_POST['approval_id'] ?? 0), $uid);
        $flash = ['type' => $r['ok'] ? 'success' : 'error', 'message' => $r['message']];
    } elseif ($action === 'reject_pic') {
        $pid = (int) ($_POST['pic_id'] ?? 0);
        $t = $pdo->prepare('SELECT source_type FROM proof_images WHERE id = ?');
        $t->execute([$pid]);
        $srcType = (string) $t->fetchColumn();
        if (($srcType === 'expense' && $canExp) || ($srcType !== '' && $srcType !== 'expense' && $canPay)) {
            $r = proof_reject($pdo, $pid, $uid, (string) ($_POST['note'] ?? ''));
            $flash = ['type' => $r['ok'] ? 'success' : 'error', 'message' => $r['message']];
        } else {
            $flash['message'] = 'Not allowed.';
        }
    } elseif (in_array($action, ['approve_expense', 'reject_expense'], true) && $canExp) {
        $eid = (int) ($_POST['expense_id'] ?? 0);
        $r = decide_expense($pdo, $eid, $action === 'approve_expense', $uid, trim((string) ($_POST['reject_reason'] ?? '')));
        if ($r['ok']) { notify_expense_decided($pdo, $eid); }
        $flash = ['type' => $r['ok'] ? 'success' : 'error', 'message' => $r['message']];
    } else {
        $flash['message'] = 'Not allowed.';
    }
    $_SESSION['proof_flash'] = $flash;
    header('Location: ' . $selfUrl());
    exit;
}

$notice = $error = '';
if (!empty($_SESSION['proof_flash'])) {
    $f = $_SESSION['proof_flash'];
    unset($_SESSION['proof_flash']);
    if ($f['type'] === 'success') { $notice = $f['message']; } else { $error = $f['message']; }
}

// ---------------- Data ----------------
$rows = $earlier = [];
$staffList = [];
$kpi = ['n' => 0, 'approved' => 0, 'sum' => 0.0, 'approved_sum' => 0.0, 'missing' => 0, 'soon' => 0];
$waiting = ['payments' => 0, 'expenses' => 0];
if ($ready) {
    [$from, $to] = business_day_window($pdo, $date);
    $since = proof_since($pdo);
    $sum = proof_waiting_summary($pdo);
    $waiting = ['payments' => $sum['payments']['n'], 'expenses' => $sum['expenses']['n']];

    if ($tab === 'payments') {
        $rows = proof_attach($pdo, proof_payments_between($pdo, $from, $to));
        $earlier = $from > $since
            ? array_values(array_filter(proof_attach($pdo, proof_payments_between($pdo, $since, $from)), fn($r) => !$r['approval']))
            : [];
    } else {
        $rows = proof_attach($pdo, proof_expenses_where($pdo, 'x.expense_date = ?', [$date]));
        $earlier = proof_attach($pdo, proof_expenses_where($pdo, "x.status = 'PENDING' AND x.expense_date < ? AND x.taken_at >= ?", [$date, $since]));
    }
    foreach (array_merge($rows, $earlier) as $r) { $staffList[(int) $r['taken_by']] = $r['taker_name']; }
    asort($staffList);
    $keep = function (array $r) use ($fType, $fUser): bool {
        return ($fType === '' || $r['type'] === $fType) && ($fUser === 0 || (int) $r['taken_by'] === $fUser);
    };
    $rows = array_values(array_filter($rows, $keep));
    $earlier = array_values(array_filter($earlier, $keep));

    // Missing pictures first, then waiting, then approved (owner's mock order).
    $rank = function (array $r): int {
        $done = $r['type'] === 'expense' ? ($r['status'] !== 'PENDING') : (bool) $r['approval'];
        if ($done) { return 2; }
        return proof_row_missing($r) ? 0 : 1;
    };
    usort($rows, fn($a, $b) => [$rank($a), $a['taken_at']] <=> [$rank($b), $b['taken_at']]);

    foreach ($rows as $r) {
        $kpi['n']++;
        $kpi['sum'] += (float) $r['amount'];
        $done = $r['type'] === 'expense' ? $r['status'] === 'APPROVED' : (bool) $r['approval'];
        if ($done) {
            $kpi['approved']++;
            $kpi['approved_sum'] += $r['type'] === 'expense' ? (float) $r['amount'] : (float) $r['approval']['amount'];
        }
        if (proof_row_missing($r)) { $kpi['missing']++; }
    }
    $kpi['soon'] = $sum['soon'];
}

$h = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES);
$money = fn($v) => number_format((float) $v, 0);
$csrf = imp_csrf_token();

/** One side-by-side row. */
$renderRow = function (array $r, bool $older) use ($h, $money, $csrf, $uid, $canPay, $canExp): string {
    $isExp = $r['type'] === 'expense';
    $pic = $r['pic'];
    $url = $pic ? proof_image_url($pic) : null;
    $mine = (int) $r['taken_by'] === $uid;
    $done = $isExp ? $r['status'] !== 'PENDING' : (bool) $r['approval'];
    $missing = proof_row_missing($r);
    $soon = $pic && !$pic['deleted_at'] && !$done && $r['age_days'] >= PROOF_WARN_DAYS;

    $o = '<div class="ap-row' . ($missing && !$done ? ' miss' : '') . ($done ? ' done' : '') . '">';
    // Left: the picture
    if ($url) {
        $o .= '<a class="ap-shot" href="' . $h($url) . '" target="_blank" rel="noopener" data-zoom><img src="' . $h($url) . '" alt="' . $h(($isExp ? 'Bill' : 'Screenshot') . ' of ' . $r['number']) . '" loading="lazy"></a>';
    } elseif ($pic) {
        $o .= '<div class="ap-shot none">Picture deleted<br>(' . PROOF_KEEP_DAYS . ' days)</div>';
    } elseif ($isExp && !empty($r['no_bill'])) {
        $o .= '<div class="ap-shot none">No bill<br><small>staff marked it</small></div>';
    } elseif ($r['rejected']) {
        $ru = proof_image_url($r['rejected']);
        $o .= '<div class="ap-shot none">Rejected,<br>waiting for<br>a new one' . ($ru ? '<br><a href="' . $h($ru) . '" target="_blank" rel="noopener">View rejected</a>' : '') . '</div>';
    } else {
        $o .= '<div class="ap-shot none">' . ($isExp ? 'Bill not<br>uploaded yet' : 'No screenshot<br>yet') . '</div>';
    }

    // Right: details
    $o .= '<div class="ap-body">';
    $o .= '<h3>' . $h($r['number']) . ' · ' . $h($isExp ? $r['category'] : PROOF_TYPE_LABEL[$r['type']]) . ' · Rs ' . $money($r['amount'])
        . ($older ? ' <span class="proof-chip-n">' . $h(date('d M', strtotime($r['taken_at']))) . '</span>' : '') . '</h3>';
    $meta = [date('h:i A', strtotime($r['taken_at'])), ($isExp ? 'posted by ' : 'taken by ') . $r['taker_name']];
    if ($isExp) {
        if (!empty($r['paid_to'])) { $meta[] = 'Paid to: ' . $r['paid_to']; }
        $meta[] = '“' . $r['description'] . '”';
    } else {
        $meta[] = 'Patient: ' . $r['patient_name'] . ' (MRN ' . $r['mrn'] . ')';
        if (!empty($r['detail'])) { $meta[] = $r['detail']; }
    }
    $o .= '<div class="ap-meta">' . $h(implode(' · ', $meta)) . '</div>';

    // Tags
    $tags = [];
    if ($isExp) {
        $tags[] = $r['status'] === 'APPROVED' ? '<span class="proof-chip-ok">Approved</span>'
                : ($r['status'] === 'REJECTED' ? '<span class="proof-chip-bad">Rejected' . ($r['rejection_reason'] ? ': ' . $h($r['rejection_reason']) : '') . '</span>'
                : '<span class="proof-chip-warn">Pending</span>');
        if (!$pic && !empty($r['no_bill'])) { $tags[] = '<span class="proof-chip-n">No bill</span>'; }
        elseif ($missing && !$r['rejected']) { $tags[] = '<span class="proof-chip-bad">Bill missing</span>'; }
    } else {
        if ($r['approval']) {
            $tags[] = '<span class="proof-chip-ok">Approved by ' . $h($r['approval']['approver_name']) . ' ' . $h(date('d/m h:i A', strtotime($r['approval']['approved_at']))) . '</span>';
        } elseif (!$pic && !$r['rejected']) {
            $tags[] = '<span class="proof-chip-bad">No screenshot</span>';
        }
    }
    if ($r['rejected'] && !$pic) { $tags[] = '<span class="proof-chip-bad">Rejected, waiting for a new one</span>'; }
    if ($pic && $r['rejected_count'] > 0) { $tags[] = '<span class="proof-chip-warn">New, ' . (int) $r['rejected_count'] . ' rejected before</span>'; }
    if ($pic && !$pic['deleted_at'] && !$soon) { $tags[] = '<span class="proof-chip-n">Picture deleted ' . $h(date('d M', strtotime($pic['delete_after']))) . '</span>'; }
    if ($soon) { $tags[] = '<span class="proof-chip-warn">Picture deleted in ' . max(0, PROOF_KEEP_DAYS - (int) $r['age_days']) . ' day(s)</span>'; }
    if ($r['same']) {
        $tags[] = '<span class="proof-chip-bad">Same picture as ' . $h($r['same']['number']) . ' (' . $h(date('d M', strtotime($r['same']['date']))) . ')</span>';
    }
    $o .= '<div class="ap-tags">' . implode('', $tags) . '</div>';

    // Difference line
    if (!$isExp && $r['approval']) {
        $diff = round((float) $r['approval']['amount'] - (float) $r['amount'], 2);
        if ($diff != 0.0) {
            $o .= '<div class="ap-red">Received Rs ' . $money($r['approval']['amount']) . ': Rs ' . $money(abs($diff)) . ' ' . ($diff > 0 ? 'more' : 'less') . ' than the bill</div>';
        }
    }

    // Actions
    $hid = '<input type="hidden" name="imp_csrf" value="' . $h($csrf) . '">';
    $acts = '';
    if (!$isExp && $canPay) {
        if (!$r['approval'] && !$mine) {
            $acts .= '<form method="POST" class="ap-act">' . $hid
                . '<input type="hidden" name="action" value="approve"><input type="hidden" name="type" value="' . $h($r['type']) . '">'
                . '<input type="hidden" name="id" value="' . (int) $r['src_id'] . '">'
                . '<label class="ap-f">Amount received in the bank app<input name="amount" inputmode="decimal" autocomplete="off" required value="' . $h((float) $r['amount']) . '"></label>'
                . '<button type="submit" class="btn ap-ok">I saw this money</button></form>';
            if (!$pic) { $acts .= '<div class="ap-meta">You can approve without a screenshot if you found the money in the bank app.</div>'; }
        } elseif ($r['approval']) {
            $acts .= '<form method="POST" class="ap-inline">' . $hid
                . '<input type="hidden" name="action" value="undo"><input type="hidden" name="approval_id" value="' . (int) $r['approval']['id'] . '">'
                . '<button type="submit" class="ap-link">Undo approval</button></form>';
        } elseif ($mine) {
            $acts .= '<div class="ap-meta">You took this payment — someone else approves it.</div>';
        }
    }
    if ($isExp && $canExp && $r['status'] === 'PENDING') {
        if ($mine) {
            $acts .= '<div class="ap-meta">You posted this — another approver must sign it off.</div>';
        } else {
            $acts .= '<div class="ap-act">'
                . '<form method="POST" class="ap-inline">' . $hid . '<input type="hidden" name="action" value="approve_expense"><input type="hidden" name="expense_id" value="' . (int) $r['src_id'] . '"><button type="submit" class="btn ap-ok">Approve expense</button></form>'
                . '<form method="POST" class="ap-inline" onsubmit="var x=prompt(\'Reason for rejecting ' . $h($r['number']) . ' (the cash should be returned):\');if(!x){return false;}this.reject_reason.value=x;return true;">'
                . $hid . '<input type="hidden" name="action" value="reject_expense"><input type="hidden" name="expense_id" value="' . (int) $r['src_id'] . '"><input type="hidden" name="reject_reason" value="">'
                . '<button type="submit" class="btn secondary">Reject expense…</button></form></div>';
        }
    }
    $canRejectPic = $pic && !$pic['deleted_at'] && (int) $pic['added_by'] !== $uid
        && ($isExp ? ($canExp && $r['status'] === 'PENDING') : $canPay);
    if ($canRejectPic) {
        $acts .= '<details class="ap-rej"><summary class="ap-link red">Reject ' . ($isExp ? 'bill picture' : 'screenshot') . '…</summary>'
            . '<form method="POST">' . $hid . '<input type="hidden" name="action" value="reject_pic"><input type="hidden" name="pic_id" value="' . (int) $pic['id'] . '">'
            . '<b>Reject the ' . ($isExp ? 'bill' : 'screenshot') . ' of ' . $h($r['number']) . ' · Rs ' . $money($r['amount']) . '</b>'
            . '<input name="note" maxlength="255" autocomplete="off" placeholder="Note for ' . $h($r['taker_name']) . ' (optional) — e.g. amount not visible">'
            . '<div class="ap-act"><button type="submit" class="btn">Reject ' . ($isExp ? 'picture' : 'screenshot') . '</button>'
            . '<button type="button" class="btn secondary" onclick="this.closest(\'details\').open=false">Cancel</button></div>'
            . '<div class="ap-meta">' . ($isExp ? 'The expense stays pending.' : 'The payment and the bill do not change.') . ' ' . $h($r['taker_name']) . ' sees a red notice and uploads another.</div>'
            . '</form></details>';
    }
    $o .= $acts . '</div></div>';
    return $o;
};

$pageTitle = 'Approvals';
$headExtra = <<<CSS
<style>
.ap-tabs { display:flex; gap:8px; flex-wrap:wrap; align-items:center; margin-bottom:14px; }
.ap-seg { display:inline-flex; border:1px solid var(--border-strong); border-radius:10px; overflow:hidden; }
.ap-seg a { padding:7px 14px; font-weight:600; font-size:13px; color:var(--text); text-decoration:none; }
.ap-seg a.on { background:var(--primary); color:var(--on-primary); }
.ap-seg small { opacity:.8; margin-left:4px; }
.ap-tabs select, .ap-tabs input[type=date] { width:auto; }
.ap-kpis { display:flex; gap:10px; flex-wrap:wrap; margin-bottom:14px; }
.ap-kpi { flex:1; min-width:150px; background:var(--card); border:1px solid var(--border); border-radius:12px; padding:10px 12px; }
.ap-kpi b { display:block; font-size:20px; } .ap-kpi span { font-size:11.5px; color:var(--text-muted); }
.ap-row { display:grid; grid-template-columns:150px 1fr; gap:16px; padding:14px; border:1px solid var(--border); border-radius:12px; background:var(--card); margin-bottom:10px; }
.ap-row.miss { border-color:var(--danger); border-style:dashed; }
.ap-row.done { opacity:.75; }
.ap-shot { width:150px; height:220px; border-radius:12px; border:1px solid var(--border-strong); overflow:hidden; background:#fff; display:block; cursor:zoom-in; }
.ap-shot img { width:100%; height:100%; object-fit:cover; display:block; }
.ap-shot.none { display:flex; align-items:center; justify-content:center; text-align:center; border-style:dashed; background:var(--card-alt); color:var(--text-secondary); font-size:12px; font-weight:600; cursor:default; padding:8px; }
.ap-body h3 { margin:0; font-size:14.5px; }
.ap-meta { font-size:12.5px; color:var(--text-muted); margin:3px 0 8px; }
.ap-tags { display:flex; gap:6px; flex-wrap:wrap; margin-bottom:10px; }
.ap-act { display:flex; gap:10px; align-items:flex-end; flex-wrap:wrap; }
.ap-inline { display:inline; margin:0; }
.ap-f { display:flex; flex-direction:column; gap:4px; font-size:12px; font-weight:600; color:var(--text-secondary); }
.ap-f input { width:130px; }
.ap-ok { background:var(--ok); border-color:var(--ok); }
.ap-red { color:var(--danger); font-weight:700; font-size:12.5px; margin:-4px 0 8px; }
.ap-link { background:none; border:0; padding:0; color:var(--info); font-weight:600; font-size:12.5px; cursor:pointer; }
.ap-link.red { color:var(--danger); }
.ap-rej { margin-top:10px; }
.ap-rej form { margin-top:8px; padding:10px; border-radius:10px; border:1px solid var(--border); background:var(--bg); }
.ap-rej input[name=note] { width:100%; margin:6px 0 8px; }
.ap-group { font-size:12px; font-weight:700; letter-spacing:.06em; text-transform:uppercase; color:var(--text-muted); margin:18px 0 8px; }
.ap-lb { position:fixed; inset:0; background:rgba(6,20,27,.85); display:none; align-items:center; justify-content:center; z-index:999; padding:20px; cursor:zoom-out; }
.ap-lb.on { display:flex; } .ap-lb img { max-width:96vw; max-height:94vh; border-radius:10px; background:#fff; }
@media (max-width: 700px) { .ap-row { grid-template-columns:1fr; } .ap-shot { width:100%; height:auto; max-height:420px; } .ap-shot img { height:auto; } }
</style>
CSS;
require __DIR__ . '/partials/head.php';
$navActive = 'online_approvals';
require __DIR__ . '/partials/sidebar.php';
?>
        <div class="content">
            <div class="page-head">
                <div>
                    <h1>Approvals</h1>
                    <p><?= $tab === 'payments'
                        ? 'Open the bank / wallet app beside this page and approve what you see there. Approving moves no money.'
                        : 'Expense bills use the existing Approve / Reject. Nobody approves their own expense.' ?></p>
                </div>
            </div>
            <?php if ($error): ?><div class="alert error"><?= $h($error) ?></div><?php endif; ?>
            <?php if ($notice): ?><div class="alert success"><?= $h($notice) ?></div><?php endif; ?>

            <?php if (!$ready): ?>
                <div class="alert error">Not set up yet: run <code>sql/add_proof_images.sql</code> on the database first.</div>
            <?php else: ?>

            <form method="GET" class="ap-tabs">
                <input type="hidden" name="tab" value="<?= $h($tab) ?>">
                <span class="ap-seg">
                    <?php if ($canPay): ?><a href="<?= $h($selfUrl(['tab' => 'payments', 'stream' => '', 'staff' => ''])) ?>" class="<?= $tab === 'payments' ? 'on' : '' ?>">Online payments <small><?= (int) $waiting['payments'] ?> waiting</small></a><?php endif; ?>
                    <?php if ($canExp): ?><a href="<?= $h($selfUrl(['tab' => 'expenses', 'stream' => '', 'staff' => ''])) ?>" class="<?= $tab === 'expenses' ? 'on' : '' ?>">Expense bills <small><?= (int) $waiting['expenses'] ?> waiting</small></a><?php endif; ?>
                </span>
                <input type="date" name="date" value="<?= $h($date) ?>" max="<?= $h($today) ?>" onchange="this.form.submit()">
                <?php if ($tab === 'payments'): ?>
                <select name="stream" onchange="this.form.submit()">
                    <option value="">All desks</option>
                    <?php foreach (PROOF_PAYMENT_TYPES as $t): ?>
                    <option value="<?= $h($t) ?>"<?= $fType === $t ? ' selected' : '' ?>><?= $h(PROOF_TYPE_LABEL[$t]) ?></option>
                    <?php endforeach; ?>
                </select>
                <?php endif; ?>
                <select name="staff" onchange="this.form.submit()">
                    <option value="">All staff</option>
                    <?php foreach ($staffList as $sid => $sname): ?>
                    <option value="<?= (int) $sid ?>"<?= $fUser === (int) $sid ? ' selected' : '' ?>><?= $h($sname) ?></option>
                    <?php endforeach; ?>
                </select>
                <noscript><button type="submit" class="btn secondary">Show</button></noscript>
            </form>

            <div class="ap-kpis">
                <div class="ap-kpi"><b><?= $kpi['approved'] ?> of <?= $kpi['n'] ?></b><span><?= $tab === 'payments' ? 'online payments' : 'expenses' ?> approved · <?= $h(date('d M', strtotime($date))) ?></span></div>
                <div class="ap-kpi"><b>Rs <?= $money($kpi['approved_sum']) ?> / Rs <?= $money($kpi['sum']) ?></b><span><?= $tab === 'payments' ? 'received / online in the system' : 'approved / posted' ?></span></div>
                <div class="ap-kpi"><b style="color:var(--danger)"><?= $kpi['missing'] ?></b><span><?= $tab === 'payments' ? 'with no screenshot' : 'pending with no bill' ?></span></div>
                <div class="ap-kpi"><b style="color:var(--warn)"><?= $kpi['soon'] ?></b><span>pictures deleted within 2 days, not approved (all days)</span></div>
            </div>

            <?php if ($earlier): ?>
                <div class="ap-group">Waiting from earlier days (<?= count($earlier) ?>)</div>
                <?php foreach ($earlier as $r) { echo $renderRow($r, true); } ?>
                <div class="ap-group"><?= $h(date('l d M', strtotime($date))) ?></div>
            <?php endif; ?>

            <?php if (!$rows): ?>
                <div class="card" style="padding:18px;color:var(--text-muted);">No <?= $tab === 'payments' ? 'online payments' : 'expenses' ?> on <?= $h(date('d/m/Y', strtotime($date))) ?>.</div>
            <?php else: ?>
                <?php foreach ($rows as $r) { echo $renderRow($r, false); } ?>
            <?php endif; ?>

            <p style="font-size:12.5px;color:var(--text-muted);">Every picture is deleted <?= PROOF_KEEP_DAYS ?> days after upload, approved or not. A payment can still be approved from the bank app after that.</p>
            <?php endif; ?>
        </div>
    </div>
</div>
<div class="ap-lb" id="apLb"><img alt=""></div>
<script>
document.addEventListener('click', function (e) {
    var z = e.target.closest('[data-zoom]');
    var lb = document.getElementById('apLb');
    if (z) { e.preventDefault(); lb.querySelector('img').src = z.getAttribute('href'); lb.classList.add('on'); return; }
    if (e.target.closest('#apLb')) { lb.classList.remove('on'); }
});
</script>
</body>
</html>
