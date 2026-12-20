<?php
/**
 * Hourly: payment screenshots + expense bills (docs/ONLINE_PAYMENT_PROOF_SPEC.md 5–6).
 *
 *   1. Deletes the bytes of every picture 7 days after upload, approved or not
 *      (owner D3). The row, its sha256 and any approval stay. One audit line.
 *   2. Once a day, on the first run at or after 10:00 PKT, emails admins and
 *      managers what is waiting for approval and what is deleted within 2 days.
 *      No email when nothing is waiting. proof_reminder_runs makes it once a day.
 *
 * Register on Hostinger (hPanel → Advanced → Cron Jobs), HOURLY:
 *   /usr/bin/php /home/u402528120/domains/babymedics.com/public_html/hims/cron/proof_sweep.php
 * In hPanel's PHP-mode form the /usr/bin/php and /home/u402528120/ parts are
 * pre-filled, so the box only takes:
 *   domains/babymedics.com/public_html/hims/cron/proof_sweep.php
 * (hPanel's File Manager shows "public_html" relative to the babymedics.com
 * site, which hides the domains/babymedics.com/ part. The cron server runs on
 * UTC, so schedule PKT minus 5 hours. Checked in hPanel 2026-12-20.)
 * Manual run from a browser (same key as the other crons):
 *   https://hims.babymedics.com/cron/proof_sweep.php?key=…
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/mailer.php';
require_once __DIR__ . '/../config/notifications.php';   // notif_users_with_permission()
require_once __DIR__ . '/../config/online_proofs.php';

$cronKey = (mail_config() ?? [])['cron_key'] ?? 'hims-daily-2026';
if (php_sapi_name() !== 'cli' && ($_GET['key'] ?? '') !== $cronKey) {
    http_response_code(403);
    exit('Forbidden.');
}
if (php_sapi_name() !== 'cli') { header('Content-Type: text/plain; charset=utf-8'); }

if (!proofs_ready($pdo)) {
    exit("proof tables missing (sql/add_proof_images.sql not run) — nothing to do.\n");
}

// 1. Delete pictures past their 7 days.
try {
    $n = proof_sweep($pdo);
    echo "Deleted $n picture(s).\n";
} catch (Throwable $e) {
    error_log('[proof_sweep] sweep: ' . $e->getMessage());
    echo "Sweep failed: " . $e->getMessage() . "\n";
}

// 2. Daily reminder, first run at/after 10:00.
$todayDate = date('Y-m-d');
if ((int) date('G') < 10 && !isset($_GET['force'])) {
    exit("Reminder: before 10:00, not yet.\n");
}
$done = $pdo->prepare('SELECT 1 FROM proof_reminder_runs WHERE run_date = ?');
$done->execute([$todayDate]);
if ($done->fetchColumn()) {
    exit("Reminder: already handled today.\n");
}

$sum = proof_waiting_summary($pdo);
$total = $sum['payments']['n'] + $sum['expenses']['n'];
$recipients = 0;

if ($total > 0) {
    $ids = array_values(array_unique(array_merge(
        notif_users_with_permission($pdo, 'ONLINE_PAYMENT_APPROVE'),
        notif_users_with_permission($pdo, 'FINANCIAL_APPROVE_EXPENSES')
    )));
    $emails = [];
    if ($ids) {
        $in = implode(',', array_map('intval', $ids));
        foreach ($pdo->query("SELECT email FROM users WHERE id IN ($in) AND is_active = 1 AND email IS NOT NULL AND email <> ''") as $u) {
            $emails[] = $u['email'];
        }
    }
    $emails = array_values(array_unique($emails));

    $e = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES);
    $td = 'style="padding:6px 8px;border-bottom:1px solid #9BA8AB;"';
    $body = '';
    if ($sum['soon_rows']) {
        $body .= '<p style="margin:0 0 6px;"><b>Deleted within 2 days</b></p><table width="100%" cellpadding="0" cellspacing="0" style="font-size:13px;margin-bottom:14px;">';
        foreach ($sum['soon_rows'] as $s) {
            $body .= '<tr><td ' . $td . '>' . $e($s['number']) . ' · ' . $e($s['type']) . ' · ' . $e(date('d M', strtotime($s['added_at']))) . '</td>'
                   . '<td ' . $td . ' align="right">Rs ' . number_format($s['amount']) . '</td></tr>';
        }
        $body .= '</table>';
    }
    $body .= '<p style="margin:0 0 6px;"><b>Waiting</b></p><table width="100%" cellpadding="0" cellspacing="0" style="font-size:13px;margin-bottom:14px;">';
    foreach ($sum['by_type'] as $label => $t) {
        $body .= '<tr><td ' . $td . '>' . $e($label === 'Expense' ? 'Expense bills' : $label) . '</td>'
               . '<td ' . $td . ' align="right">' . (int) $t['n'] . ' · Rs ' . number_format($t['sum']) . '</td></tr>';
    }
    $body .= '</table>';
    if ($sum['oldest']) {
        $body .= '<p style="margin:0 0 14px;">Oldest waiting: ' . $e(date('d M', strtotime($sum['oldest']))) . '.</p>';
    }
    $base = (mail_config() ?? [])['base_url'] ?? 'https://hims.babymedics.com';
    $body .= '<p style="margin:0;"><a href="' . $e(rtrim($base, '/') . '/online_approvals.php') . '" style="background:#253745;color:#CCD0CF;padding:9px 14px;border-radius:10px;text-decoration:none;font-weight:bold;display:inline-block;">Open approvals</a></p>';

    $subject = $total . ' waiting for approval' . ($sum['soon'] > 0 ? ' · ' . $sum['soon'] . ' picture(s) deleted in 2 days' : '');
    if ($emails && send_mail($pdo, $emails, $subject, mail_template($subject, $body), 'proof_reminder')) {
        $recipients = count($emails);
    }
    echo "Reminder: $total waiting, emailed $recipients.\n";
} else {
    echo "Reminder: nothing waiting, no email.\n";
}

$pdo->prepare('INSERT IGNORE INTO proof_reminder_runs (run_date, sent_at, recipients) VALUES (?, NOW(), ?)')
    ->execute([$todayDate, $recipients]);
