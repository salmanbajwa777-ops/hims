<?php
/**
 * Admin daily summary email — one email each evening to the admin alert address.
 *
 * Register on Hostinger (hPanel → Advanced → Cron Jobs), daily at 21:00 PKT = 0 16 * * * (the cron server runs on UTC):
 *   /usr/bin/php /home/u402528120/domains/babymedics.com/public_html/hims/cron/daily_summary.php
 * In hPanel's PHP-mode form the /usr/bin/php and /home/u402528120/ parts are
 * pre-filled, so the box only takes:
 *   domains/babymedics.com/public_html/hims/cron/daily_summary.php
 * (hPanel's File Manager shows "public_html" relative to the babymedics.com
 * site, which hides the domains/babymedics.com/ part. The cron server runs on
 * UTC, so schedule PKT minus 5 hours. Checked in hPanel 2026-12-20.)
 *
 * Also runnable from the browser as a one-off test:
 *   https://hims.babymedics.com/cron/daily_summary.php?key=hims-daily-2026
 *
 * Covers TODAY (PKT). Sends even on a quiet day so silence is distinguishable
 * from a broken cron.
 */

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/mailer.php';
// notif_email_enabled() — the global Settings → Notifications switch consulted
// before the send at the bottom of this file.
require_once __DIR__ . '/../config/notifications.php';

// CLI runs freely; browser runs need the key ('cron_key' in config/mail.php,
// falling back to the default below).
$cronKey = (mail_config() ?? [])['cron_key'] ?? 'hims-daily-2026';
if (php_sapi_name() !== 'cli' && ($_GET['key'] ?? '') !== $cronKey) {
    http_response_code(403);
    exit('Forbidden.');
}

$today = date('Y-m-d');
$niceDate = date('l, d/m/Y');

// ---- Close out procedure discounts nobody answered ----
//
// A receptionist's flat discount goes to the performing doctor with 24 hours to
// respond. Silence closes it: the money moved the moment the patient paid, and
// leaving rows PENDING forever would grow a queue nobody works.
//
// AUTO_APPROVED, never APPROVED — "the doctor agreed" and "the doctor never
// looked" are different facts, and the admin report exists to tell them apart.
// discount_decided_by_id stays NULL for the same reason: nobody decided.
//
// SELF-HEALING: this sweeps EVERYTHING past the window, not just the last day,
// so a cron that misses a run (or is registered late) catches up on the next
// one instead of stranding those rows permanently. Several HIMS crons have been
// written and never registered in hPanel; this one is at least safe when that
// happens.
//
// Bolted onto the daily summary rather than given its own file for exactly that
// reason — this cron is registered and verified running.
$autoClosed = 0;
try {
    $sweep = $pdo->prepare("
        UPDATE procedure_bills
           SET discount_approval = 'AUTO_APPROVED', discount_decided_at = NOW()
         WHERE discount_approval = 'PENDING'
           AND discount_notified_at IS NOT NULL
           AND discount_notified_at < (NOW() - INTERVAL 24 HOUR)
    ");
    $sweep->execute();
    $autoClosed = $sweep->rowCount();
} catch (Throwable $e) {
    // Columns not migrated yet — leave it at zero rather than kill the summary.
    $autoClosed = 0;
}

// ---- Registrations & revenue (consultation bills created today) ----
$reg = $pdo->query("
    SELECT COUNT(*) AS visits,
           COALESCE(SUM(b.grand_total), 0) AS billed,
           COALESCE(SUM(CASE WHEN b.status = 'paid' THEN b.paid_amount ELSE 0 END), 0) AS collected
    FROM bills b
    WHERE DATE(b.created_at) = CURDATE() AND b.voided_at IS NULL
")->fetch();

$newPatients = (int) $pdo->query("SELECT COUNT(*) FROM patients WHERE DATE(created_at) = CURDATE()")->fetchColumn();

// Per-doctor breakdown of today's consultation billing.
$byDoctor = $pdo->query("
    SELECT du.name AS doctor, COUNT(*) AS visits, COALESCE(SUM(b.grand_total), 0) AS billed
    FROM bills b
    JOIN visits v ON v.id = b.visit_id
    JOIN users du ON du.id = v.doctor_id
    WHERE DATE(b.created_at) = CURDATE() AND b.voided_at IS NULL
    GROUP BY du.id, du.name
    ORDER BY billed DESC
")->fetchAll();

// Per-cashier accountability: each user is responsible for the money THEY
// collected and the expenses THEY posted, not the day as a whole. Union the
// cash/online they took (consult + admission, keyed off paid_by_id — the
// collector) against the counter expenses they paid out, so the summary shows
// who owes what cash at closing. Tolerant of the per-user migration not being
// applied yet (paid_by_id / expenses missing → empty section).
$byCashier = [];
try {
    $byCashier = $pdo->query("
        SELECT u.name AS cashier,
               COALESCE(SUM(m.cash), 0)         AS cash_in,
               COALESCE(SUM(m.online), 0)       AS online_in,
               COALESCE(SUM(m.pay_cnt), 0)      AS pay_cnt,
               COALESCE(SUM(m.expense), 0)      AS expense_out,
               COALESCE(SUM(m.exp_cnt), 0)      AS exp_cnt
        FROM (
            SELECT paid_by_id AS uid,
                   SUM(CASE WHEN payment_method = 'cash' THEN paid_amount ELSE 0 END) AS cash,
                   SUM(CASE WHEN payment_method <> 'cash' THEN paid_amount ELSE 0 END) AS online,
                   COUNT(*) AS pay_cnt, 0 AS expense, 0 AS exp_cnt
            FROM bills
            WHERE status = 'paid' AND voided_at IS NULL
              AND DATE(paid_at) = CURDATE() AND paid_by_id IS NOT NULL
            GROUP BY paid_by_id
            UNION ALL
            SELECT paid_by_id AS uid,
                   SUM(CASE WHEN payment_method = 'cash' THEN paid_amount ELSE 0 END),
                   SUM(CASE WHEN payment_method <> 'cash' THEN paid_amount ELSE 0 END),
                   COUNT(*), 0, 0
            FROM admission_bills
            WHERE status IN ('paid', 'finalized') AND voided_at IS NULL
              AND paid_amount > 0
              AND DATE(paid_at) = CURDATE() AND paid_by_id IS NOT NULL
            GROUP BY paid_by_id
            UNION ALL
            SELECT posted_by_id AS uid, 0, 0, 0, SUM(amount), COUNT(*)
            FROM expenses
            WHERE expense_date = CURDATE() AND voided_at IS NULL
              AND approval_status <> 'REJECTED'
              -- Drawer reconciliation: counter cash only. Salary/rent postings
              -- are BANK/OWNER and would otherwise show as a huge phantom
              -- shortfall against the admin's own counter takings.
              AND source = 'CASH_COUNTER'
            GROUP BY posted_by_id
        ) m
        JOIN users u ON u.id = m.uid
        GROUP BY m.uid, u.name
        HAVING pay_cnt > 0 OR exp_cnt > 0
        ORDER BY cash_in DESC
    ")->fetchAll();
} catch (Throwable $e) { /* per-user columns not migrated yet — skip section */ }

// ---- Refunds today ----
$ref = $pdo->query("
    SELECT COUNT(*) AS cnt, COALESCE(SUM(amount), 0) AS total
    FROM refunds WHERE DATE(created_at) = CURDATE() AND voided_at IS NULL
")->fetch();

// ---- Admissions today ----
$admitted = (int) $pdo->query("SELECT COUNT(*) FROM admissions WHERE DATE(admitted_at) = CURDATE()")->fetchColumn();
$discharged = (int) $pdo->query("SELECT COUNT(*) FROM admissions WHERE DATE(discharge_finalized_at) = CURDATE()")->fetchColumn();
$stillIn = (int) $pdo->query("SELECT COUNT(*) FROM admissions WHERE status <> 'DISCHARGED'")->fetchColumn();
$admBilling = $pdo->query("
    SELECT COALESCE(SUM(paid_amount), 0) AS collected, COALESCE(SUM(write_off_amount), 0) AS written_off
    FROM admission_bills WHERE DATE(paid_at) = CURDATE() AND voided_at IS NULL
")->fetch();

// ---- Counter expenses today (voided excluded) ----
// COUNTER means counter: source = 'CASH_COUNTER' only. A monthly salary or rent
// posting is BANK/OWNER money that never touched the drawer, so including it
// here would report a Rs 400,000 "day" the moment payroll is posted. The
// source filter is applied via a guarded column check because the enum only
// grew BANK/OWNER in add_accounts_phase1.sql — on a database where that has
// not run yet, every row is CASH_COUNTER anyway and the unfiltered query is
// already correct.
$exp = ['cnt' => 0, 'total' => 0.0];
$expByCat = [];
try {
    $hasSource = (bool) $pdo->query("
        SELECT COUNT(*) FROM information_schema.columns
        WHERE table_schema = DATABASE() AND table_name = 'expenses'
          AND column_name = 'source' AND column_type LIKE '%BANK%'
    ")->fetchColumn();
    $counterOnly = $hasSource ? " AND %s.source = 'CASH_COUNTER'" : '';

    $exp = $pdo->query("
        SELECT COUNT(*) AS cnt, COALESCE(SUM(amount), 0) AS total
        FROM expenses WHERE expense_date = CURDATE() AND voided_at IS NULL"
        . sprintf($counterOnly, 'expenses')
    )->fetch();
    $expByCat = $pdo->query("
        SELECT ec.name, COALESCE(SUM(e.amount), 0) AS total
        FROM expenses e JOIN expense_categories ec ON ec.id = e.category_id
        WHERE e.expense_date = CURDATE() AND e.voided_at IS NULL"
        . sprintf($counterOnly, 'e') . "
        GROUP BY ec.id, ec.name ORDER BY total DESC"
    )->fetchAll();
} catch (Throwable $e) { /* expense tables may not exist yet */ }

// ---- Bookings today (this runs at 21:00, BEFORE the 22:00 no-show sweep, so
// unconsumed bookings are reported while they're still actionable) ----
$bkStats = null;
try {
    $bkStats = $pdo->query("
        SELECT COUNT(*) AS total,
               SUM(status = 'ARRIVED') AS arrived,
               SUM(status = 'BOOKED') AS still_open,
               SUM(status = 'CANCELLED') AS cancelled,
               SUM(status = 'NO_SHOW') AS no_show
        FROM bookings WHERE booking_date = CURDATE()
    ")->fetch();
    if ((int) $bkStats['total'] === 0) { $bkStats = null; }
} catch (Throwable $e) { /* bookings table may not exist yet */ }

// ---- Email failures today (so a broken SMTP surfaces in the summary itself) ----
$mailFails = 0;
try {
    $mailFails = (int) $pdo->query("SELECT COUNT(*) FROM email_log WHERE status = 'failed' AND DATE(created_at) = CURDATE()")->fetchColumn();
} catch (Throwable $e) { /* table may not exist yet */ }

// ---- Compose ----
$fmt = function ($n) { return 'Rs ' . number_format((float) $n, 0); };

$body = '<p style="font-size:14px;color:#4A5C6A;margin:0 0 14px;">Here is the day\'s summary for <strong>' . $niceDate . '</strong>.</p>'
    . mail_kv([
        'New patients registered' => $newPatients,
        'Consultations billed'    => $reg['visits'] . ' — ' . $fmt($reg['billed']),
        'Consultation collected'  => $fmt($reg['collected']),
        'Refunds issued'          => $ref['cnt'] . ' — ' . $fmt($ref['total']),
        'Admissions today'        => $admitted,
        'Discharges today'        => $discharged . ' (collected ' . $fmt($admBilling['collected'])
                                     . ((float) $admBilling['written_off'] > 0 ? ', WRITTEN OFF ' . $fmt($admBilling['written_off']) : '') . ')',
        'Patients still admitted' => $stillIn,
        'Counter expenses'        => $exp['cnt'] . ' — ' . $fmt($exp['total']),
    ]);

if ($expByCat) {
    $expLines = [];
    foreach ($expByCat as $c) {
        $expLines[] = htmlspecialchars($c['name']) . ' ' . $fmt($c['total']);
    }
    $body .= '<p style="margin:6px 0 0;font-size:12.5px;color:#4A5C6A;">Expenses by category: '
        . implode(' · ', $expLines) . '</p>';
}

if ($bkStats) {
    $bkLine = (int) $bkStats['total'] . ' booked — ' . (int) $bkStats['arrived'] . ' arrived';
    if ((int) $bkStats['cancelled'] > 0) { $bkLine .= ', ' . (int) $bkStats['cancelled'] . ' cancelled'; }
    if ((int) $bkStats['no_show'] > 0)   { $bkLine .= ', ' . (int) $bkStats['no_show'] . ' no-show'; }
    $body .= '<p style="margin:10px 0 0;font-size:12.5px;color:#4A5C6A;">Phone bookings today: ' . $bkLine . '.</p>';
    if ((int) $bkStats['still_open'] > 0) {
        $body .= '<p style="margin:4px 0 0;font-size:12.5px;color:#933B00;"><strong>'
            . (int) $bkStats['still_open'] . ' booking(s) still unconsumed</strong> — the 10 pm sweep will mark them no-show unless the patient arrives.</p>';
    }
}

if ($byDoctor) {
    $body .= '<h3 style="margin:18px 0 8px;font-size:14px;color:#4A5C6A;">By doctor</h3>'
        . '<table role="presentation" cellpadding="0" cellspacing="0" style="width:100%;border-collapse:collapse;">'
        . '<tr>'
        . '<td style="padding:7px 10px;border:1px solid #CCD0CF;background:#4A5C6A;color:#CCD0CF;font-size:12px;">Doctor</td>'
        . '<td style="padding:7px 10px;border:1px solid #CCD0CF;background:#4A5C6A;color:#CCD0CF;font-size:12px;">Visits</td>'
        . '<td style="padding:7px 10px;border:1px solid #CCD0CF;background:#4A5C6A;color:#CCD0CF;font-size:12px;">Billed</td>'
        . '</tr>';
    foreach ($byDoctor as $d) {
        $body .= '<tr>'
            . '<td style="padding:7px 10px;border:1px solid #CCD0CF;font-size:13px;">' . htmlspecialchars($d['doctor']) . '</td>'
            . '<td style="padding:7px 10px;border:1px solid #CCD0CF;font-size:13px;">' . (int) $d['visits'] . '</td>'
            . '<td style="padding:7px 10px;border:1px solid #CCD0CF;font-size:13px;font-weight:bold;">' . $fmt($d['billed']) . '</td>'
            . '</tr>';
    }
    $body .= '</table>';
}

// Per-cashier cash accountability — who is responsible for what at closing.
// Expected cash in hand = their cash collected − their counter expenses (their
// own cash refunds would net here too, but refunds aren't attributed per user
// in this rollup; the shift-closing page is the authoritative per-user tally).
if ($byCashier) {
    $body .= '<h3 style="margin:18px 0 8px;font-size:14px;color:#4A5C6A;">Cash accountability by cashier</h3>'
        . '<p style="margin:0 0 8px;font-size:12px;color:#4A5C6A;">Each user is responsible for the money they collected and the expenses they paid out — not the day as a whole.</p>'
        . '<table role="presentation" cellpadding="0" cellspacing="0" style="width:100%;border-collapse:collapse;">'
        . '<tr>'
        . '<td style="padding:7px 10px;border:1px solid #CCD0CF;background:#4A5C6A;color:#CCD0CF;font-size:12px;">Cashier</td>'
        . '<td style="padding:7px 10px;border:1px solid #CCD0CF;background:#4A5C6A;color:#CCD0CF;font-size:12px;">Cash in</td>'
        . '<td style="padding:7px 10px;border:1px solid #CCD0CF;background:#4A5C6A;color:#CCD0CF;font-size:12px;">Online in</td>'
        . '<td style="padding:7px 10px;border:1px solid #CCD0CF;background:#4A5C6A;color:#CCD0CF;font-size:12px;">Expenses</td>'
        . '<td style="padding:7px 10px;border:1px solid #CCD0CF;background:#4A5C6A;color:#CCD0CF;font-size:12px;">Expected cash</td>'
        . '</tr>';
    foreach ($byCashier as $c) {
        $expected = (float) $c['cash_in'] - (float) $c['expense_out'];
        $body .= '<tr>'
            . '<td style="padding:7px 10px;border:1px solid #CCD0CF;font-size:13px;">' . htmlspecialchars($c['cashier'])
            . ' <span style="color:#4A5C6A;font-size:11px;">(' . (int) $c['pay_cnt'] . ' pay'
            . ((int) $c['exp_cnt'] > 0 ? ', ' . (int) $c['exp_cnt'] . ' exp' : '') . ')</span></td>'
            . '<td style="padding:7px 10px;border:1px solid #CCD0CF;font-size:13px;">' . $fmt($c['cash_in']) . '</td>'
            . '<td style="padding:7px 10px;border:1px solid #CCD0CF;font-size:13px;">' . $fmt($c['online_in']) . '</td>'
            . '<td style="padding:7px 10px;border:1px solid #CCD0CF;font-size:13px;color:' . ((float) $c['expense_out'] > 0 ? '#A9111B' : '#4A5C6A') . ';">'
            . ((float) $c['expense_out'] > 0 ? '− ' . $fmt($c['expense_out']) : $fmt(0)) . '</td>'
            . '<td style="padding:7px 10px;border:1px solid #CCD0CF;font-size:13px;font-weight:bold;">' . $fmt($expected) . '</td>'
            . '</tr>';
    }
    $body .= '</table>';
}

// ---- Procedure discounts ----
//
// The admin's only real lever. A doctor's answer moves no money, so the point
// of this block is that discounts never happen quietly: who gave one, and
// whether the doctor objected or simply never looked.
try {
    $pd = $pdo->query("
        SELECT COUNT(*) AS n,
               COALESCE(SUM(manual_discount_amount), 0) AS total,
               SUM(discount_approval = 'REJECTED')      AS objected,
               SUM(discount_approval = 'AUTO_APPROVED') AS unanswered,
               SUM(discount_approval = 'PENDING')       AS pending
          FROM procedure_bills
         WHERE manual_discount_amount > 0 AND voided_at IS NULL
           AND DATE(paid_at) = CURDATE()
    ")->fetch();

    if ($pd && (int) $pd['n'] > 0) {
        $body .= '<h3 style="margin:18px 0 8px;font-size:14px;color:#4A5C6A;">Procedure discounts</h3>'
            . '<p style="margin:0;font-size:12.5px;color:#4A5C6A;">'
            . (int) $pd['n'] . ' discount(s) today totalling <strong>Rs '
            . number_format((float) $pd['total'], 0) . '</strong>'
            . ((int) $pd['pending'] > 0 ? ' · ' . (int) $pd['pending'] . ' still awaiting a doctor' : '')
            . '.</p>';

        // Objections are the signal worth acting on — listed individually.
        $obj = $pdo->query("
            SELECT pb.invoice_number, pb.manual_discount_amount, pb.discount_reject_reason,
                   p.name AS patient_name, d.name AS doctor_name, cu.name AS raised_by
              FROM procedure_bills pb
              JOIN patients p ON p.id = pb.patient_id
              LEFT JOIN users d  ON d.id  = pb.discount_doctor_id
              LEFT JOIN users cu ON cu.id = pb.created_by_id
             WHERE pb.discount_approval = 'REJECTED' AND pb.voided_at IS NULL
               AND DATE(pb.discount_decided_at) = CURDATE()
             ORDER BY pb.discount_decided_at DESC
        ")->fetchAll();
        foreach ($obj as $o) {
            $body .= '<p style="margin:8px 0 0;font-size:12.5px;color:#A9111B;"><strong>Objected:</strong> '
                . htmlspecialchars($o['invoice_number']) . ' · '
                . htmlspecialchars(mb_strtoupper((string) $o['patient_name'])) . ' · Rs '
                . number_format((float) $o['manual_discount_amount'], 0)
                . ' given by ' . htmlspecialchars((string) ($o['raised_by'] ?? 'reception'))
                . ' — ' . htmlspecialchars((string) ($o['doctor_name'] ?? 'the doctor'))
                . ' says: &ldquo;' . htmlspecialchars((string) $o['discount_reject_reason']) . '&rdquo;</p>';
        }

        if ((int) $pd['unanswered'] > 0 || $autoClosed > 0) {
            $body .= '<p style="margin:8px 0 0;font-size:12.5px;color:#933B00;">'
                . max((int) $pd['unanswered'], $autoClosed)
                . ' discount(s) closed with no answer from the doctor within 24 hours.</p>';
        }
    }
} catch (Throwable $e) {
    // Not migrated yet — skip the section rather than break the summary.
}

// ---- Revenue exceptions (short-stay ER admissions) ----
//
// Same detectors as exceptions_report.php (config/revenue_exceptions.php), run
// for TODAY. Records that need a look, not accusations: the section says so
// itself, and a record with no recorded person is "Unknown", never a name.
try {
    require_once __DIR__ . '/../config/revenue_exceptions.php';
    $rx = rx_collect($pdo, $today, $today);
    $rc = rx_counts($rx);
    $rxLines = [];
    if ($rc['short'] > 0)           { $rxLines[] = $rc['short'] . ' bill(s) paid short (' . $rc['short_unresolved'] . ' with no write-off)'; }
    if ($rc['zero'] > 0)            { $rxLines[] = $rc['zero'] . ' bill(s) at Rs 0 or discounted'; }
    if ($rc['unbilled_closed'] > 0) { $rxLines[] = $rc['unbilled_closed'] . ' discharged with no bill'; }
    if ($rc['voids'] > 0)           { $rxLines[] = $rc['voids'] . ' bill(s) voided'; }
    if ($rc['waived'] > 0)          { $rxLines[] = $rc['waived'] . ' ER bill(s) waived at Rs 0'; }
    if ($rc['removed'] > 0)         { $rxLines[] = $rc['removed'] . ' service(s) removed or voided from an admission'; }
    if ($rc['late'] > 0)            { $rxLines[] = $rc['late'] . ' late-admission candidate(s)'; }
    if ($rc['unbilled_active'] > 0) { $rxLines[] = $rc['unbilled_active'] . ' admitted patient(s) with no bill yet (live)'; }
    // Live counts (not limited to today); each is 0 until its migration has run.
    if ($rc['approvals_pending'] > 0) { $rxLines[] = $rc['approvals_pending'] . ' approval request(s) still awaiting a manager/admin'; }
    if ($rc['ho_unaccepted'] > 0)     { $rxLines[] = $rc['ho_unaccepted'] . ' hand-over(s) not accepted after 12+ hours'; }
    if ($rc['ho_orphans'] > 0)        { $rxLines[] = $rc['ho_orphans'] . ' open stay(s) owned by someone with no cash drawer'; }
    if ($rc['reception_admits'] > 0)  { $rxLines[] = $rc['reception_admits'] . ' admission(s) marked by reception today' . ($rc['reception_late'] > 0 ? ' (' . $rc['reception_late'] . ' with an earlier record over ' . RX_LATE_GAP_MIN . ' min before)' : ''); }
    // ER-direct counts (own guard: a failure here must not drop the lines above).
    try {
        require_once __DIR__ . '/../config/er_direct_exceptions.php';
        $erxT = erx_all($pdo, $today, $today);
        $erxLab = [
            'er_register_mismatch'    => '%d ER register count(s) not matching the bills raised',
            'er_no_register'          => '%d closing(s) with no ER register kept',
            'er_void_waive_rate'      => '%d person(s) with a high ER void/waive rate',
            'er_session_skipped'      => '%d ER bill(s) for a session with an earlier one missing',
            'er_repeat_beyond_advice' => '%d patient(s) with more ER bills than advised sessions',
        ];
        foreach ($erxLab as $k => $fmt) {
            $n = count($erxT[$k] ?? []);
            if ($n > 0) { $rxLines[] = sprintf($fmt, $n); }
        }
    } catch (Throwable $ex) {
        // ER-direct migration/detectors unavailable: skip these lines only.
    }
    if ($rxLines) {
        $body .= '<h3 style="margin:18px 0 8px;font-size:14px;color:#4A5C6A;">Revenue exceptions</h3>'
            . '<p style="margin:0 0 6px;font-size:12px;color:#4A5C6A;">Records that need a look, not proof of wrongdoing. Full detail and date range: Analytics &rarr; Revenue Exceptions.</p>'
            . '<ul style="margin:0;padding-left:18px;font-size:12.5px;color:#4A5C6A;">';
        foreach ($rxLines as $l) { $body .= '<li>' . htmlspecialchars($l) . '</li>'; }
        $body .= '</ul>';
        $rxm = rx_user_matrix($rx);
        $rxPer = [];
        foreach ($rxm['rows'] as $nm => $row) {
            $parts = [];
            foreach ($rxm['cols'] as $k => $lab) {
                if ($k !== 'admits' && $row[$k] > 0) { $parts[] = $row[$k] . ' ' . strtolower($lab); }
            }
            if ($parts) { $rxPer[] = htmlspecialchars($nm) . ': ' . implode(', ', $parts); }
        }
        if ($rxPer) {
            $body .= '<p style="margin:8px 0 0;font-size:12.5px;color:#4A5C6A;"><strong>By person:</strong> ' . implode(' &middot; ', $rxPer) . '</p>';
        }
        foreach ($rx['unbilled_active'] as $u) {
            if ($u['hours_open'] !== null && $u['hours_open'] >= 24) {
                $body .= '<p style="margin:6px 0 0;font-size:12.5px;color:#933B00;">Still admitted with no bill: '
                    . htmlspecialchars(rx_upper($u['patient_name'])) . ' &mdash; ' . htmlspecialchars((string) $u['hours_open']) . ' hours open.</p>';
            }
        }
    }
} catch (Throwable $e) {
    // Report library or tables unavailable — skip the section, never break the summary.
}

if ($mailFails > 0) {
    $body .= '<p style="margin:16px 0 0;font-size:13px;color:#A9111B;"><strong>' . $mailFails
        . ' notification email(s) failed to send today</strong> — check the email_log table.</p>';
}

// Global switch (Settings → Notifications). Checked HERE, at the send, not at
// the top of the file: the procedure-discount auto-close sweep above is real
// bookkeeping that must run every night whether or not anyone wants the email.
if (!notif_email_enabled($pdo, 'daily_summary')) {
    $msg = 'Daily summary email is switched off in Settings → Notifications. Sweep still ran.';
    echo (php_sapi_name() === 'cli' ? $msg . "\n" : $msg);
    return;
}

$ok = send_mail(
    $pdo,
    admin_alert_email(),
    'HMIS daily summary — ' . date('d/m') . ' · ' . $fmt($reg['collected'] + $admBilling['collected']) . ' collected',
    mail_template('Daily Summary — ' . $niceDate, $body),
    'daily-summary:' . $today
);

if (php_sapi_name() === 'cli') {
    echo ($ok ? 'sent' : 'FAILED (see email_log)') . "\n";
} else {
    echo $ok ? 'Daily summary sent.' : 'Send FAILED — check the email_log table and config/mail.php.';
    if (!$ok) {
        // Surface the recorded SMTP error right here so diagnosing doesn't
        // require a phpMyAdmin round-trip. Key-gated page, admin-only info.
        try {
            $last = $pdo->query("SELECT status, error, created_at FROM email_log ORDER BY id DESC LIMIT 1")->fetch();
            if ($last) {
                echo '<br><br>Last attempt (' . htmlspecialchars($last['created_at']) . '): <strong>'
                    . htmlspecialchars($last['status']) . '</strong> — '
                    . htmlspecialchars($last['error'] ?? '(no error recorded)');
            }
        } catch (Throwable $e) {
            echo '<br><br>email_log table does not exist yet — run sql/add_email_log.sql in phpMyAdmin.';
        }
        if (!mail_config()) {
            echo '<br>config/mail.php is missing, disabled, or its password is still CHANGE_ME.';
        }
    }
}
