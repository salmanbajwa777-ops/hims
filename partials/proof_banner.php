<?php
/**
 * Home-page banners for payment screenshots + expense bills
 * (docs/ONLINE_PAYMENT_PROOF_SPEC.md 4.1 + 6, mock screen 7):
 *   - approvers: "9 online payments and 3 expense bills waiting · 1 deleted within 2 days"
 *   - everyone: "Your screenshot of CON-2219 was rejected" (red), until replaced
 * Used on dashboard.php and receptionist.php. Renders nothing before the migration.
 */
require_once __DIR__ . '/../config/online_proofs.php';

function proof_home_banners(PDO $pdo): string
{
    if (!proofs_ready($pdo)) { return ''; }
    $out = '';
    $uid = (int) ($_SESSION['user_id'] ?? 0);

    $rej = proof_rejected_waiting_count($pdo, $uid);
    if ($rej > 0) {
        $out .= '<div class="proof-banner bad"><span style="font-size:20px">⚠</span><div class="grow"><b>'
              . ($rej === 1 ? 'Your picture was rejected.' : $rej . ' of your pictures were rejected.')
              . '</b> Upload a new one so admin can approve it.</div>'
              . '<a class="btn" href="my_uploads.php">My uploads</a></div>';
    }

    $canPay = has_permission('ONLINE_PAYMENT_APPROVE');
    $canExp = has_permission('FINANCIAL_APPROVE_EXPENSES');
    if ($canPay || $canExp) {
        $s = proof_waiting_summary($pdo);
        $parts = [];
        if ($canPay && $s['payments']['n'] > 0) { $parts[] = $s['payments']['n'] . ' online payment' . ($s['payments']['n'] === 1 ? '' : 's'); }
        if ($canExp && $s['expenses']['n'] > 0) { $parts[] = $s['expenses']['n'] . ' expense bill' . ($s['expenses']['n'] === 1 ? '' : 's'); }
        if ($parts) {
            $soon = '';
            if ($s['soon'] > 0) {
                $first = $s['soon_rows'][0];
                $soon = ' ' . $s['soon'] . ' picture' . ($s['soon'] === 1 ? ' is' : 's are') . ' deleted within 2 days ('
                      . htmlspecialchars($first['number']) . ', ' . htmlspecialchars(date('d M', strtotime($first['added_at']))) . ($s['soon'] > 1 ? ', …' : '') . ').';
            }
            $out .= '<div class="proof-banner warn"><span style="font-size:20px">⏳</span><div class="grow"><b>'
                  . htmlspecialchars(implode(' and ', $parts)) . ' waiting for approval.</b>' . $soon . '</div>'
                  . '<a class="btn" href="online_approvals.php' . (!$canPay || ($s['payments']['n'] === 0 && $canExp) ? '?tab=expenses' : '') . '">Open approvals</a></div>';
        }
    }
    return $out;
}
