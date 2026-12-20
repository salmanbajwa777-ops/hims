<?php
// Shift closing & cash handover — reception side (approved 2026-07-23;
// reworked to PER-RECEPTIONIST + post-close edits the same day).
//
// Each receptionist closes THEIR OWN shift: live tally of the payments they
// recorded, the refunds they generated, the expenses they posted. No float in
// personal tallies. Submit → their own money actions lock for the day, the
// A5 slip (?print=1) opens, and the handover queues in admin_handovers.php.
//
// EDITS: while status is PENDING_RECEIPT or EDITED, the same cashier may
// reopen the count/handover figures. Changes apply immediately, flip status
// to EDITED, log per-field in shift_closing_edits, and email admin — who
// approves them implicitly at mark-received time. Once RECEIVED: locked.
//
// Requires sql/add_shift_closings.sql + add_closing_expenses.sql +
// add_per_user_closings.sql to be applied.

require_once __DIR__ . '/config/auth.php';
require_login();
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/permissions.php';
require_once __DIR__ . '/config/billing.php';
require_once __DIR__ . '/config/notify.php';
require_once __DIR__ . '/config/handover_helpers.php';
require_once __DIR__ . '/config/er_direct_exceptions.php';   // ER-direct paper-register reconciliation
refresh_session_permissions($pdo);
// Printing a slip is a READ of a closing that has already happened, so it is
// gated more widely than closing one. A handover receiver (admin or manager) is
// shown slip links on admin_handovers.php — including for shifts they closed on
// someone's behalf — and must not hit a 403 on a link the app itself rendered.
// Everything past this block still requires RECEPTION_CLOSE_DAY.
$isSlipPrint = isset($_GET['print']) && isset($_GET['closing_id']);
if (!($isSlipPrint && has_permission('ADMIN_RECEIVE_HANDOVER'))) {
    require_permission('RECEPTION_CLOSE_DAY');
}

$error = '';
$uid = (int) $_SESSION['user_id'];
$cutoffHour = day_cutoff_hour($pdo);

// The live BUSINESS day (cutoff-hour aware): before the cutoff hour we are still
// closing the day that started yesterday, so an overnight shift stays one closing
// and its evening takings don't fall off the tally after midnight.
$liveBiz = business_day($pdo);

// LATE CLOSING: a receptionist may close any of their own unclosed business days
// within the last 5. ?date=YYYY-MM-DD targets a past day; default is the live day.
// Anything older than 5 days, or already closed, or in the future, is refused —
// an admin closes older stragglers on the reception's behalf (admin_handovers.php).
const LATE_CLOSE_WINDOW_DAYS = 5;
$today = $liveBiz;
$lateCloseError = '';
$requestedDate = $_GET['date'] ?? $_POST['closing_date'] ?? '';
if ($requestedDate !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $requestedDate)) {
    $reqTs = strtotime($requestedDate);
    $ageDays = $reqTs !== false ? (int) round((strtotime($liveBiz) - $reqTs) / 86400) : -1;
    if ($reqTs === false || $ageDays < 0) {
        $lateCloseError = 'That date is not valid for closing.';
    } elseif ($ageDays > LATE_CLOSE_WINDOW_DAYS) {
        $lateCloseError = 'Days older than ' . LATE_CLOSE_WINDOW_DAYS
            . ' are closed by an admin on your behalf — ask an admin to close ' . date('d/m/Y', $reqTs) . '.';
    } else {
        $today = $requestedDate;   // valid past day inside the window
    }
}
$isPastDay = $today !== $liveBiz;
$isOvernight = !$isPastDay && $today !== date('Y-m-d');   // now past midnight but before cutoff

// Counted cash is now entered as a single total (the note-by-note breakdown was
// removed as unnecessary friction). Read the one field, floor at zero.
function sc_counted_cash(): float {
    return round(max(0.0, (float) str_replace(',', '', $_POST['counted_cash'] ?? '0')), 2);
}

// ---------------- Print view (A5 closing slip) ----------------
if (isset($_GET['print']) && isset($_GET['closing_id'])) {
    $closingId = (int) $_GET['closing_id'];

    // closed_by_admin_id only exists after add_admin_late_close.sql; join for the
    // "on behalf of" line only when the column is present, so pre-migration prints work.
    $behalfJoin = column_exists($pdo, 'shift_closings', 'closed_by_admin_id')
        ? 'LEFT JOIN users cb ON cb.id = c.closed_by_admin_id'
        : '';
    $behalfSelect = $behalfJoin ? ', cb.name AS closed_by_admin_name' : '';
    $stmt = $pdo->prepare("
        SELECT c.*, cu.name AS cashier_name, au.name AS admin_name{$behalfSelect}
        FROM shift_closings c
        JOIN users cu ON cu.id = c.cashier_id
        JOIN users au ON au.id = c.handover_to_id
        {$behalfJoin}
        WHERE c.id = ?
    ");
    $stmt->execute([$closingId]);
    $closing = $stmt->fetch();

    if (!$closing) {
        http_response_code(404);
        die('Closing slip not found.');
    }

    // Denomination breakdown was removed from the closing flow; the print
    // partial still guards on this, so an empty list simply skips the section.
    $denominations = [];

    $pdo->prepare('UPDATE shift_closings SET printed_at = NOW() WHERE id = ?')->execute([$closingId]);

    include __DIR__ . '/views/closing_print_partial.php';
    exit;
}

// A close/edit POST carrying an out-of-window date would otherwise silently fall
// back to closing the live day. Refuse it outright so nothing lands on the wrong day.
if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && in_array($_POST['action'] ?? '', ['close_day', 'edit_closing'], true)
    && $lateCloseError !== '') {
    $error = $lateCloseError;
}

// ---------------- Submit closing ----------------
// Closing someone else's shift signs off THEIR cash count and locks THEIR day.
if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && in_array($_POST['action'] ?? '', ['close_day', 'edit_closing'], true)
    && $error === '') {
    $error = imp_block_money_action('Closing this shift');
}

// ---------------- Open-admission hand-off (pass on / accept) ----------------
// Phase 4: the receptionist resolves each open short-stay admission by billing it
// (admission_discharge.php) or passing it on with a note. Post-redirect-get, so a
// refresh cannot replay a pass.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $hoResult = ho_handle_post($pdo, $uid);
    if ($hoResult !== null) {
        $_SESSION['ho_flash'] = $hoResult;
        header('Location: shift_closing.php' . ($isPastDay ? '?date=' . urlencode($today) : ''));
        exit;
    }
}
$hoFlash = $_SESSION['ho_flash'] ?? null;
unset($_SESSION['ho_flash']);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'close_day' && $error === '') {
    $handoverToId = (int) ($_POST['handover_to_id'] ?? 0);
    $handoverDeclared = round((float) str_replace(',', '', $_POST['handover_declared'] ?? '0'), 2);
    $varianceNote = trim($_POST['variance_note'] ?? '');
    $overrideReason = trim($_POST['override_reason'] ?? '');
    $isAdminUser = ($_SESSION['base_role'] ?? '') === 'ADMIN';

    try {
        $pdo->beginTransaction();

        if (day_closing($pdo, $today, $uid)) {
            $error = 'You have already closed your shift today. Use "Edit my closing" below to correct it.';
        } elseif ($handoverToId <= 0) {
            $error = 'Pick the admin you are handing the cash to.';
        } elseif ($handoverDeclared < 0) {
            $error = 'The handover amount cannot be negative.';
        } else {
            $counted = sc_counted_cash();

            $tally = day_cash_tally($pdo, $today, $uid);
            $variance = round($counted - $tally['expected_cash'], 2);

            if (abs($variance) > 0.009 && $varianceNote === '') {
                $error = 'The count is ' . ($variance < 0 ? 'short' : 'over') . ' by Rs '
                       . number_format(abs($variance), 2) . ' — a variance note is required.';
            } elseif ($handoverDeclared > $counted) {
                $error = 'You cannot hand over more than the Rs ' . number_format($counted, 2) . ' counted.';
            } elseif (($hoGate = close_gate_decision($pdo, $uid, $isAdminUser, !empty($_POST['override_open']), $overrideReason))['error'] !== '') {
                // Unresolved admissions: bill them or pass them on first. Never
                // fires pre-migration (the gate sees no open items then).
                $error = $hoGate['error'];
            } elseif (($erReg = er_register_resolve($pdo, $today, $uid, $_POST))['error'] !== '') {
                // ER-direct register: a count or the "no register kept" tick is needed
                // when ER bills exist; a mismatch needs a note but never blocks beyond that.
                $error = $erReg['error'];
            } else {
                if ($hoGate['override']) {
                    // Admin override: logged inside the same transaction as the close.
                    $ids = implode(', #', array_map(fn($r) => (int) $r['admission_id'], $hoGate['open']));
                    audit_log($pdo, 'close_override_open_admissions',
                        "Shift close for $today (cashier #$uid) forced past " . count($hoGate['open'])
                        . " open admission(s) #$ids. Reason: $overrideReason", $uid);
                }
                $closingNumber = generate_closing_number($pdo);

                $pdo->prepare('
                    INSERT INTO shift_closings
                        (closing_number, closing_date, cashier_id, opening_float,
                         cash_consult_total, cash_consult_count,
                         cash_admission_total, cash_admission_count,
                         online_total, online_count,
                         cash_refund_total, cash_refund_count,
                         expense_total, expense_count,
                         expected_cash, counted_cash, variance, variance_note,
                         float_retained, handover_declared, handover_to_id)
                    VALUES (?, ?, ?, 0, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?)
                ')->execute([
                    $closingNumber, $today, $uid,
                    $tally['cash_consult_total'], $tally['cash_consult_count'],
                    $tally['cash_admission_total'], $tally['cash_admission_count'],
                    $tally['online_total'], $tally['online_count'],
                    $tally['cash_refund_total'], $tally['cash_refund_count'],
                    $tally['expense_total'], $tally['expense_count'],
                    $tally['expected_cash'], $counted, $variance, $varianceNote ?: null,
                    $handoverDeclared, $handoverToId,
                ]);
                $closingId = (int) $pdo->lastInsertId();

                // Same transaction as the closing row; no-op pre-migration.
                er_register_store($pdo, $closingId, $erReg);
                if ($erReg['mismatch']) {
                    audit_log($pdo, 'er_register_mismatch', "Closing $closingNumber: ER-direct register "
                        . (int) $erReg['count'] . ' vs ' . (int) $erReg['system'] . ' bills raised. Note: ' . $erReg['note'], $uid);
                } elseif ($erReg['none'] && $erReg['system'] > 0) {
                    audit_log($pdo, 'er_no_register', "Closing $closingNumber: no ER-direct register kept; "
                        . (int) $erReg['system'] . ' ER bill(s) raised', $uid);
                }

                audit_log($pdo, 'shift_closed', "Closing $closingNumber for $today: counted Rs " . number_format($counted, 2) . ' vs expected Rs ' . number_format($tally['expected_cash'], 2) . ' (variance ' . number_format($variance, 2) . '), handover declared Rs ' . number_format($handoverDeclared, 2), $uid);

                $pdo->commit();

                // Summary to admin (best-effort, after commit).
                notify_day_closed($pdo, $closingId);

                header('Location: shift_closing.php?print=1&closing_id=' . $closingId);
                exit;
            }
        }

        $pdo->rollBack();
    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $error = 'Could not close the shift. Please try again.';
    }
}

// ---------------- Edit a closed shift (same cashier, before admin receives) --
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'edit_closing' && $error === '') {
    $handoverDeclared = round((float) str_replace(',', '', $_POST['handover_declared'] ?? '0'), 2);
    $varianceNote = trim($_POST['variance_note'] ?? '');

    try {
        $pdo->beginTransaction();

        // Lock the row: only the cashier themself, only while not yet received.
        $stmt = $pdo->prepare("
            SELECT * FROM shift_closings
            WHERE closing_date = ? AND cashier_id = ? AND status IN ('PENDING_RECEIPT','EDITED')
            FOR UPDATE
        ");
        $stmt->execute([$today, $uid]);
        $closing = $stmt->fetch();

        if (!$closing) {
            $error = 'Nothing editable — either your shift is not closed yet, or admin has already received the handover (locked).';
        } elseif ($handoverDeclared < 0) {
            $error = 'The handover amount cannot be negative.';
        } else {
            $counted = sc_counted_cash();
            $expected = (float) $closing['expected_cash'];   // system side is not re-tallied — the shift's money is locked
            $variance = round($counted - $expected, 2);

            if (abs($variance) > 0.009 && $varianceNote === '') {
                $error = 'The count is ' . ($variance < 0 ? 'short' : 'over') . ' by Rs '
                       . number_format(abs($variance), 2) . ' — a variance note is required.';
            } elseif ($handoverDeclared > $counted) {
                $error = 'You cannot hand over more than the Rs ' . number_format($counted, 2) . ' counted.';
            } else {
                $round = (int) $closing['edit_count'] + 1;

                // Per-field change log — only what actually moved.
                $changes = [];
                if (abs((float) $closing['counted_cash'] - $counted) > 0.009) {
                    $changes['counted_cash'] = [number_format((float) $closing['counted_cash'], 2, '.', ''), number_format($counted, 2, '.', '')];
                }
                if (abs((float) $closing['handover_declared'] - $handoverDeclared) > 0.009) {
                    $changes['handover_declared'] = [number_format((float) $closing['handover_declared'], 2, '.', ''), number_format($handoverDeclared, 2, '.', '')];
                }
                if (($closing['variance_note'] ?? '') !== $varianceNote) {
                    $changes['variance_note'] = [$closing['variance_note'] ?? '', $varianceNote];
                }

                if (!$changes) {
                    $error = 'Nothing changed — the figures are the same as before.';
                } else {
                    $editIns = $pdo->prepare('
                        INSERT INTO shift_closing_edits (closing_id, edit_round, field_name, old_value, new_value, edited_by_id)
                        VALUES (?, ?, ?, ?, ?, ?)
                    ');
                    foreach ($changes as $field => [$old, $new]) {
                        $editIns->execute([(int) $closing['id'], $round, $field, $old !== '' ? $old : null, $new !== '' ? $new : null, $uid]);
                    }

                    $pdo->prepare("
                        UPDATE shift_closings
                        SET counted_cash = ?, variance = ?, variance_note = ?,
                            handover_declared = ?, status = 'EDITED',
                            edited_at = NOW(), edit_count = ?
                        WHERE id = ?
                    ")->execute([$counted, $variance, $varianceNote ?: null, $handoverDeclared, $round, (int) $closing['id']]);

                    $changedList = implode(', ', array_keys($changes));
                    audit_log($pdo, 'shift_closing_edited', "Closing {$closing['closing_number']} edited (round $round): $changedList", $uid);

                    $pdo->commit();

                    // Alert admin: the signed figures changed (best-effort).
                    notify_closing_edited($pdo, (int) $closing['id'], $round);

                    header('Location: shift_closing.php?print=1&closing_id=' . (int) $closing['id']);
                    exit;
                }
            }
        }

        $pdo->rollBack();
    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $error = 'Could not save the edit. Please try again.';
    }
}

// ---------------- Page data ----------------
$closing = null;
$tally = null;
try {
    $closing = day_closing($pdo, $today, $uid);
    $tally = day_cash_tally($pdo, $today, $uid);
} catch (PDOException $e) {
    http_response_code(500);
    die('Shift-closing tables missing or outdated — run sql/add_per_user_closings.sql.');
}

// Individual vouchers behind the expense total, for the expandable detail row.
$expenseRows = day_expense_rows($pdo, $today, $uid);

$adminsStmt = $pdo->query("SELECT id, name FROM users WHERE base_role = 'ADMIN' ORDER BY name");
$admins = $adminsStmt->fetchAll();

// Edit mode: the closed shift reopened for correction (?edit=1, editable states only).
$editMode = $closing && isset($_GET['edit'])
    && in_array($closing['status'], ['PENDING_RECEIPT', 'EDITED'], true);

// The form serves both modes; in edit mode expected cash comes from the
// snapshot (the shift's money is locked, so the system side cannot change).
$formExpected = $editMode ? (float) $closing['expected_cash'] : $tally['expected_cash'];

// SUGGESTED HANDOVER — must never exceed the count, because the server refuses
// exactly that ("You cannot hand over more than the Rs N counted").
//
// This was max(0, expected_cash), which contradicts that rule on every SHORT
// day: counted < expected, so the prefilled figure is larger than the count and
// the form is rejected server-side. Because mutations end in POST-redirect-GET
// the page state is then gone, and the cashier re-enters the count, the
// variance note and the handover — on the day the drawer is already short and
// they are already under pressure.
//
// It is also the second instance of one class of bug: prefilling −2,000 into a
// min="0" input once made a shift impossible to close. A prefill that its own
// validator rejects is not a convenience.
//
// On the first render there is no count yet, so fall back to expected; the JS
// below re-derives this against the count as soon as one is typed, and the
// server clamps again on submit.
$countedSoFar = isset($_POST['counted_cash'])
    ? round(max(0.0, (float) str_replace(',', '', (string) $_POST['counted_cash'])), 2)
    : null;

$suggestedHandover = $editMode
    ? (float) $closing['handover_declared']
    : ($countedSoFar !== null
        ? min($countedSoFar, max(0, $tally['expected_cash']))
        : max(0, $tally['expected_cash']));
$showForm = !$closing || $editMode;

$meStmt = $pdo->prepare('SELECT name FROM users WHERE id = ?');
$meStmt->execute([$uid]);
$myName = $meStmt->fetchColumn() ?: 'Me';

// Straggler list: my unclosed business days in the window, EXCLUDING the live day
// (that one is the normal close below). Only shown to drawer holders.
$myUnclosed = [];
if (user_holds_drawer($pdo, $uid)) {
    $myUnclosed = unclosed_business_days($pdo, $uid, LATE_CLOSE_WINDOW_DAYS, false);
}

// Open short-stay admissions I own (must be billed or passed before I can close),
// and passes addressed to me awaiting Accept. Both empty pre-migration => no block.
$hoGate = close_block_state($pdo, $uid);
$hoBlocked = $hoGate['blocked'] && !$closing;      // only matters while the shift is still open
$hoIsAdmin = ($_SESSION['base_role'] ?? '') === 'ADMIN';
$hoReceivers = ($hoGate['open'] || $hoGate['passed_to_me']) ? receptionists_with_drawer($pdo) : [];

$pageTitle = 'Day Closing';
require __DIR__ . '/partials/head.php';
$navActive = 'shift_closing';
require __DIR__ . '/partials/sidebar.php';
?>
<style>
/* One A5-proportioned sheet: the whole closing fits on a single screen, no scrolling.
   Ledger on the left half, count + handover on the right, one rule down the middle. */
.sheet { max-width: 900px; margin: 0 auto; background: var(--card); border: 1px solid var(--border); border-radius: var(--radius-card); box-shadow: var(--shadow-sm); overflow: hidden; }
.sheet-head { display: flex; justify-content: space-between; align-items: baseline; gap: 12px; padding: 14px 20px; border-bottom: 1px solid var(--border); }
.sheet-head h1 { font-size: 17px; font-weight: 700; letter-spacing: -.01em; margin: 0; }
.sheet-head .who { font-size: 12px; color: var(--text-muted); }
.sheet-body { display: grid; grid-template-columns: 1fr 1fr; }
.sheet-body > div { padding: 16px 20px; }
.sheet-body > div + div { border-left: 1px solid var(--border); }
@media (max-width: 820px) {
    .sheet-body { grid-template-columns: 1fr; }
    .sheet-body > div + div { border-left: none; border-top: 1px solid var(--border); }
}

.blk { font-size: 10.5px; font-weight: 700; letter-spacing: .07em; text-transform: uppercase; color: var(--text-muted); margin: 0 0 6px; }
.blk + .blk, .ltab + .blk { margin-top: 16px; }

.ltab { width: 100%; border-collapse: collapse; font-variant-numeric: tabular-nums; font-size: 13px; }
.ltab td { padding: 5px 0; border-bottom: 1px dotted var(--border); }
.ltab td.num { text-align: right; white-space: nowrap; }
.ltab td.neg { color: var(--red-text); }
.ltab td.sub { color: var(--text-muted); font-size: 11.5px; }
.ltab tr.total td { font-weight: 700; font-size: 14px; border-top: 1.5px solid var(--border-strong); border-bottom: none; padding-top: 7px; }
.ltab tr:last-child td { border-bottom: none; }

/* Cash / Online group headers with their four indented stream rows. */
.ltab tr.grp td { font-weight: 700; background: var(--bg); border-bottom: 1px solid var(--border); }
.ltab tr.kid td:first-child { padding-left: 16px; color: var(--text-secondary); }
.ltab tr.kid.zero td { color: var(--text-muted); }
.cpill { display: inline-block; min-width: 16px; padding: 0 5px; border-radius: 9px; background: var(--primary-light); color: var(--primary-dark); font-size: 10.5px; font-weight: 700; text-align: center; }
.cpill.z { background: #CCD0CF; color: var(--text-muted); }

/* Expandable per-voucher expense detail. */
.exp-toggle { background: none; border: none; padding: 0; font: inherit; font-size: 13px; color: var(--primary-dark); cursor: pointer; text-decoration: underline; text-underline-offset: 2px; }
.caret { display: inline-block; transition: transform .15s; font-size: 9px; }
.caret.open { transform: rotate(90deg); }
.exp-detail td { background: var(--bg); font-size: 11.5px; padding: 0 !important; }
.exp-inner { padding: 8px 10px; }
.exp-row { display: flex; justify-content: space-between; gap: 10px; padding: 4px 0; border-bottom: 1px dotted var(--border); }
.exp-row:last-child { border-bottom: none; }
.exp-l { min-width: 0; }
.exp-vno { font-weight: 600; color: var(--text); }
.exp-desc { color: var(--text-secondary); }
.exp-to { color: var(--text-muted); }
.exp-amt { white-space: nowrap; font-variant-numeric: tabular-nums; font-weight: 600; }

.expect { display: flex; justify-content: space-between; align-items: baseline; background: var(--primary-dark); color: #CCD0CF; border-radius: var(--radius-input); padding: 12px 15px; margin-bottom: 14px; }
.expect .k { font-size: 11px; font-weight: 600; letter-spacing: .06em; text-transform: uppercase; color: #CCD0CF; }
.expect .v { font-size: 24px; font-weight: 700; letter-spacing: -.02em; font-variant-numeric: tabular-nums; }

.variance-strip { display: flex; justify-content: space-between; align-items: center; border-radius: var(--radius-input); padding: 9px 13px; margin: -4px 0 14px; font-weight: 600; font-size: 12.5px; }
.variance-strip.ok { background: var(--green-bg); color: var(--green-text); }
.variance-strip.short { background: var(--red-bg); color: var(--red-text); }
.variance-strip.over { background: var(--amber-bg); color: var(--amber-text); }
.variance-strip .amt { font-size: 14px; font-weight: 700; font-variant-numeric: tabular-nums; }

.cfield { display: flex; flex-direction: column; gap: 5px; margin-bottom: 12px; }
.cfield label { font-size: 11.5px; font-weight: 600; color: var(--text-secondary); }
.cfield input, .cfield select, .cfield textarea { padding: 9px 12px; border: 1px solid var(--border); border-radius: var(--radius-input); font: inherit; font-size: 13.5px; background: var(--bg); color: var(--text); }
.cfield textarea { resize: vertical; min-height: 46px; }
.cfield input:focus, .cfield select:focus, .cfield textarea:focus { outline: 2px solid var(--primary); outline-offset: 1px; border-color: var(--primary); }
.two-up { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
.two-up .cfield { margin-bottom: 12px; }

.close-btn { display: inline-flex; align-items: center; justify-content: center; gap: 8px; border: none; border-radius: var(--radius-btn); font: inherit; font-weight: 600; font-size: 14px; padding: 12px 22px; cursor: pointer; background: var(--primary-dark); color: #CCD0CF; width: 100%; }
.close-btn:hover { background: var(--primary); }
.close-btn.amber { background: var(--amber); color: #933B00; }
.lock-note { font-size: 11px; color: var(--text-muted); text-align: center; margin-top: 8px; }
.alert-error { background: var(--red-bg); color: var(--red-text); border-radius: var(--radius-input); padding: 12px 16px; font-size: 13px; font-weight: 500; }
.closed-box { background: var(--green-bg); color: var(--green-text); border-radius: var(--radius-card); padding: 20px 22px; }
.closed-box.amberish { background: var(--amber-bg); color: var(--amber-text); }
.closed-box b { font-size: 15px; }
.closed-box .row { margin-top: 6px; font-size: 13.5px; }
.closed-actions { margin-top: 14px; display: flex; gap: 10px; flex-wrap: wrap; }
.closed-actions a { display: inline-flex; align-items: center; padding: 9px 16px; border-radius: var(--radius-btn); font-weight: 600; font-size: 13px; background: var(--card); color: var(--text); border: 1px solid var(--border); }
.edit-banner { background: var(--amber-bg); color: var(--amber-text); border-radius: var(--radius-input); padding: 10px 14px; font-size: 12.5px; font-weight: 600; }
.notice-stack { max-width: 900px; margin: 0 auto 14px; display: flex; flex-direction: column; gap: 10px; }
/* Open-admission hand-off panel */
.ho-card { max-width: 900px; margin: 0 auto 14px; background: var(--card); border: 1px solid var(--border); border-radius: var(--radius-card); box-shadow: var(--shadow-sm); padding: 14px 20px; }
.ho-card.blocked { border-color: var(--amber); }
.ho-card h2 { font-size: 14px; margin: 0 0 4px; }
.ho-card .sub { font-size: 12px; color: var(--text-muted); margin-bottom: 10px; }
.ho-row { display: flex; flex-wrap: wrap; gap: 8px 12px; align-items: center; padding: 9px 0; border-top: 1px dotted var(--border); }
.ho-row .pt { flex: 1 1 200px; min-width: 0; font-weight: 600; font-size: 13px; }
.ho-row .pt small { display: block; font-weight: 400; color: var(--text-muted); font-size: 11.5px; }
.ho-row form { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; margin: 0; }
.ho-row input[type=text], .ho-row select { padding: 7px 10px; border: 1px solid var(--border); border-radius: var(--radius-input); font: inherit; font-size: 12.5px; background: var(--bg); color: var(--text); }
.ho-btn { border: 1px solid var(--border); background: var(--card); color: var(--text); border-radius: var(--radius-btn); font: inherit; font-weight: 600; font-size: 12.5px; padding: 7px 12px; cursor: pointer; text-decoration: none; display: inline-block; }
.ho-btn.go { background: var(--primary-dark); color: #CCD0CF; border-color: var(--primary-dark); }
.ho-btn.amber { background: var(--amber-bg); color: var(--amber-text); border-color: var(--amber); }
.ho-ok { background: var(--green-bg); color: var(--green-text); border-radius: var(--radius-input); padding: 10px 14px; font-size: 13px; font-weight: 500; }
.close-btn[disabled] { opacity: .5; cursor: not-allowed; }
</style>

<div class="content">

    <?php $hasNotices = $lateCloseError || $error || $isPastDay || $isOvernight || $myUnclosed || $editMode; ?>
    <?php if ($hasNotices): ?>
    <div class="notice-stack">
        <?php if ($lateCloseError): ?>
            <div class="alert-error"><?= htmlspecialchars($lateCloseError) ?></div>
        <?php endif; ?>

        <?php if ($error): ?>
            <div class="alert-error"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>

        <?php if ($isPastDay): ?>
            <div class="edit-banner">
                Closing a <b>past</b> day left open. Older than <?= LATE_CLOSE_WINDOW_DAYS ?> days → admin only.
                <a href="shift_closing.php" style="color:var(--amber-text);text-decoration:underline;">Back to today</a>
            </div>
        <?php endif; ?>

        <?php if ($isOvernight): ?>
            <div class="edit-banner">
                Past midnight — still closing the <b><?= date('D d/m/Y', strtotime($today)) ?></b> business day.
                Everything up to <?= sprintf('%02d:00', $cutoffHour) ?> counts here.
            </div>
        <?php endif; ?>

        <?php if ($myUnclosed): ?>
            <div class="edit-banner">
                <?= count($myUnclosed) ?> unclosed day<?= count($myUnclosed) === 1 ? '' : 's' ?>:
                <?php foreach ($myUnclosed as $u): ?>
                    <a href="shift_closing.php?date=<?= htmlspecialchars($u['date']) ?>"
                       style="color:var(--amber-text);text-decoration:underline;margin-left:6px;">
                        <?= date('D d/m', strtotime($u['date'])) ?> (Rs <?= number_format($u['expected_cash'], 0) ?>)
                    </a>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <?php if ($editMode): ?>
            <div class="edit-banner">
                Editing <?= htmlspecialchars($closing['closing_number']) ?> — count and handover reopen below.
                Changes are logged old&rarr;new and admin is emailed. The shift's payments stay locked.
            </div>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <?php if ($hoFlash): ?>
    <div class="notice-stack"><div class="<?= !empty($hoFlash['ok']) ? 'ho-ok' : 'alert-error' ?>"><?= htmlspecialchars($hoFlash['msg']) ?></div></div>
    <?php endif; ?>

    <?php if (!$closing && $hoGate['passed_to_me']): ?>
    <div class="ho-card blocked">
        <h2>Passed to you</h2>
        <div class="sub">Accept each one to take it over. Accepted admissions then count at YOUR close.</div>
        <?php foreach ($hoGate['passed_to_me'] as $h): ?>
        <div class="ho-row">
            <div class="pt"><?= htmlspecialchars(strtoupper($h['patient_name'])) ?>
                <small>from <?= htmlspecialchars($h['from_name']) ?> &middot; <?= date('d/m/Y h:i A', strtotime($h['passed_at'])) ?> &middot; &ldquo;<?= htmlspecialchars($h['note']) ?>&rdquo;</small></div>
            <form method="POST" action="shift_closing.php<?= $isPastDay ? '?date=' . htmlspecialchars($today) : '' ?>" onsubmit="var b=this.querySelector('button');b.disabled=true;">
                <input type="hidden" name="action" value="accept_handover">
                <input type="hidden" name="handover_id" value="<?= (int) $h['id'] ?>">
                <input type="hidden" name="imp_csrf" value="<?= htmlspecialchars(imp_csrf_token()) ?>">
                <?= imp_confirm_field('Accept this admission') ?>
                <button class="ho-btn go" type="submit">Accept</button>
            </form>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <?php if (!$closing && $hoGate['open']): ?>
    <div class="ho-card blocked">
        <h2>Open admissions &mdash; bill or pass on before you close (<?= count($hoGate['open']) ?>)</h2>
        <div class="sub">Every short-stay admission you own with no finalised bill must be billed, or passed to the next receptionist with a note. Closing is blocked until then.</div>
        <?php foreach ($hoGate['open'] as $o): ?>
        <div class="ho-row">
            <div class="pt"><?= htmlspecialchars(strtoupper($o['patient_name'])) ?>
                <small><?= htmlspecialchars($o['mrn']) ?> &middot; <?= htmlspecialchars(str_replace('_', ' ', $o['status'])) ?> &middot; admitted <?= date('d/m/Y h:i A', strtotime($o['admitted_at'])) ?></small></div>
            <a class="ho-btn amber" href="admission_discharge.php?id=<?= (int) $o['admission_id'] ?>">Bill now &rarr;</a>
            <form method="POST" action="shift_closing.php<?= $isPastDay ? '?date=' . htmlspecialchars($today) : '' ?>" onsubmit="var b=this.querySelector('button');b.disabled=true;">
                <input type="hidden" name="action" value="pass_admission">
                <input type="hidden" name="admission_id" value="<?= (int) $o['admission_id'] ?>">
                <input type="hidden" name="imp_csrf" value="<?= htmlspecialchars(imp_csrf_token()) ?>">
                <input type="text" name="note" maxlength="500" required placeholder="Note for next receptionist" size="26">
                <select name="to_user_id" title="Pass to">
                    <option value="0">Next receptionist (anyone)</option>
                    <?php foreach ($hoReceivers as $rc): if ((int) $rc['id'] === $uid) { continue; } ?>
                        <option value="<?= (int) $rc['id'] ?>"><?= htmlspecialchars(strtoupper($rc['name'])) ?></option>
                    <?php endforeach; ?>
                </select>
                <?= imp_confirm_field('Pass this admission on') ?>
                <button class="ho-btn" type="submit">Pass on</button>
            </form>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <?php if ($closing && !$editMode): ?>

        <div class="closed-box<?= $closing['status'] === 'EDITED' ? ' amberish' : '' ?>" style="max-width:900px;margin:0 auto;">
            <b>Your shift is closed — slip <?= htmlspecialchars($closing['closing_number']) ?><?= $closing['status'] === 'EDITED' ? ' (edited ×' . (int) $closing['edit_count'] . ', awaiting admin review)' : '' ?></b>
            <div class="row">
                Counted Rs <?= number_format((float) $closing['counted_cash'], 2) ?>
                vs expected Rs <?= number_format((float) $closing['expected_cash'], 2) ?>
                (variance <?= number_format((float) $closing['variance'], 2) ?>)
                &middot; handover declared Rs <?= number_format((float) $closing['handover_declared'], 2) ?>
                &middot; status: <?= $closing['status'] === 'RECEIVED' ? 'received by admin (locked)' : 'awaiting admin receipt' ?>
            </div>
            <div class="closed-actions">
                <a href="shift_closing.php?print=1&closing_id=<?= (int) $closing['id'] ?>" target="_blank">Reprint A5 closing slip</a>
                <?php if (in_array($closing['status'], ['PENDING_RECEIPT', 'EDITED'], true)): ?>
                    <a href="shift_closing.php?edit=1<?= $isPastDay ? '&date=' . htmlspecialchars($today) : '' ?>" style="border-color:var(--amber);color:var(--amber-text);background:var(--amber-bg);">Edit my closing</a>
                <?php endif; ?>
            </div>
        </div>

    <?php endif; ?>

    <?php if ($showForm && !$editMode && is_file(__DIR__ . '/config/online_proofs.php')):
        // Missing screenshots / bills for this day (owner D2: warn, never block).
        require_once __DIR__ . '/config/online_proofs.php';
        $proofMissing = proofs_ready($pdo)
            ? array_values(array_filter(proof_user_rows($pdo, $uid, $today), 'proof_row_missing'))
            : [];
        if ($proofMissing):
    ?>
    <div class="proof-banner warn" style="max-width:900px;margin:0 auto 14px;">
        <span style="font-size:20px">⚠</span>
        <div class="grow"><b><?= count($proofMissing) ?> picture<?= count($proofMissing) === 1 ? '' : 's' ?> missing</b>
            <?php foreach ($proofMissing as $pm): ?>
                <br><?= htmlspecialchars($pm['number']) ?> · <?= htmlspecialchars($pm['type'] === 'expense' ? 'Expense · ' . $pm['category'] : PROOF_TYPE_LABEL[$pm['type']]) ?> · Rs <?= number_format((float) $pm['amount']) ?>
                (<?= $pm['rejected'] ? 'picture rejected' : ($pm['type'] === 'expense' ? 'no bill' : 'online, no screenshot') ?>)
            <?php endforeach; ?>
            <br><span style="font-size:12.5px;">You can still close. Add them now, or admin approves from the bank app. After closing you can only upload a picture that admin rejected.</span>
        </div>
        <a class="btn secondary" href="my_uploads.php?date=<?= htmlspecialchars($today) ?>">Add now</a>
    </div>
    <?php endif; endif; ?>

    <?php if ($showForm): ?>
    <form method="POST" action="shift_closing.php" id="closeForm">
    <input type="hidden" name="action" value="<?= $editMode ? 'edit_closing' : 'close_day' ?>">
    <input type="hidden" name="closing_date" value="<?= htmlspecialchars($today) ?>">
    <?= imp_confirm_field($editMode ? 'Edit this closing' : 'Close this shift') ?>

    <div class="sheet">

        <div class="sheet-head">
            <h1><?= $editMode ? 'Edit Closing' : 'Shift Closing' ?> — <?= date('D d/m/Y', strtotime($today)) ?><?= $isPastDay ? ' (late)' : '' ?></h1>
            <span class="who"><?= htmlspecialchars($myName) ?> · my takings only</span>
        </div>

        <div class="sheet-body">

            <!-- ==== LEFT: system-side ledger (this user only) ==== -->
            <div>
                <p class="blk">My collections — system figures</p>
                <table class="ltab">
                    <?php
                    // Cash and Online each break into the same four streams, always
                    // in the same order and always shown — a stream with no activity
                    // reads "0.00", which tells the cashier "nothing today" rather
                    // than leaving them to wonder whether it was counted at all.
                    // A fixed row order is what makes this scannable day to day.
                    //
                    // ER and Procedures share a row (both are walk-in, pay-then-treat).
                    // Admissions uses the *_admission_only_* figure — the raw
                    // admission bucket has ER/procedure/dental folded into it, so
                    // showing it here would present the same money twice.
                    // "Advance payment" is CONDITIONAL — it only appears when one
                    // was actually taken. The other four are fixed rows, because a
                    // 0.00 consultation line still tells the cashier something;
                    // an advance line on a day with no admitted patient does not.
                    $streamRows = [
                        ['Consultation',            'consult',        false],
                        ['ER Services &amp; Procedures', 'erproc',    false],
                        ['Admissions / Discharges',  'admission_only', false],
                        ['Dental',                   'dental',         false],
                        ['Advance payment',          'advance',        true],
                    ];
                    foreach ([['Cash', 'cash'], ['Online', 'online']] as [$modeLabel, $mode]):
                        // The group header must show what the rows below sum to:
                        // an advance RETURN is folded into the mode total but is
                        // listed as an outgoing further down, so add it back here.
                        $groupTotal = $tally[$mode . '_total'] + $tally[$mode . '_advance_return_total'];
                        $groupCount = $tally[$mode . '_count'] - $tally[$mode . '_advance_return_count'];
                    ?>
                    <tr class="grp">
                        <td><?= $modeLabel ?></td>
                        <td class="num"><span class="cpill<?= $groupCount ? '' : ' z' ?>"><?= $groupCount ?></span></td>
                        <td class="num"><?= number_format($groupTotal, 2) ?></td>
                    </tr>
                        <?php foreach ($streamRows as [$label, $key, $onlyIfAny]):
                            if ($key === 'erproc') {
                                $amt = $tally[$mode . '_er_total'] + $tally[$mode . '_procedure_total'];
                                $cnt = $tally[$mode . '_er_count'] + $tally[$mode . '_procedure_count'];
                            } else {
                                $amt = $tally[$mode . '_' . $key . '_total'] ?? 0;
                                $cnt = $tally[$mode . '_' . $key . '_count'] ?? 0;
                            }
                            if ($onlyIfAny && $cnt === 0) { continue; }
                        ?>
                        <tr class="kid<?= $cnt ? '' : ' zero' ?>">
                            <td><?= $label ?></td>
                            <td class="num"><span class="cpill<?= $cnt ? '' : ' z' ?>"><?= $cnt ?></span></td>
                            <td class="num"><?= number_format($amt, 2) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endforeach; ?>

                    <tr class="grp"><td colspan="3">Paid out</td></tr>

                    <tr class="kid<?= $tally['cash_refund_count'] ? '' : ' zero' ?>">
                        <td>Refunds — cash</td>
                        <td class="num"><span class="cpill<?= $tally['cash_refund_count'] ? '' : ' z' ?>"><?= $tally['cash_refund_count'] ?></span></td>
                        <td class="num neg"><?= $tally['cash_refund_total'] > 0 ? '− ' . number_format($tally['cash_refund_total'], 2) : '0.00' ?></td>
                    </tr>

                    <?php
                    // Advance returns are listed per payment mode, and ONLY when
                    // one was actually made — same rule as the advance row above.
                    foreach ([['Advance returned — cash', 'cash'], ['Advance returned — online', 'online']] as [$rLabel, $rMode]):
                        if ((int) $tally[$rMode . '_advance_return_count'] === 0) { continue; }
                    ?>
                    <tr class="kid">
                        <td><?= $rLabel ?></td>
                        <td class="num"><span class="cpill"><?= $tally[$rMode . '_advance_return_count'] ?></span></td>
                        <td class="num neg">− <?= number_format($tally[$rMode . '_advance_return_total'], 2) ?></td>
                    </tr>
                    <?php endforeach; ?>

                    <tr class="kid<?= $tally['expense_count'] ? '' : ' zero' ?>">
                        <td>
                            <?php if ($expenseRows): ?>
                                <button type="button" class="exp-toggle" onclick="toggleExpenses(this)" aria-expanded="false">
                                    <span class="caret" aria-hidden="true">&#9654;</span> Expenses
                                </button>
                            <?php else: ?>
                                Expenses
                            <?php endif; ?>
                        </td>
                        <td class="num"><span class="cpill<?= $tally['expense_count'] ? '' : ' z' ?>"><?= $tally['expense_count'] ?></span></td>
                        <td class="num neg"><?= $tally['expense_total'] > 0 ? '− ' . number_format($tally['expense_total'], 2) : '0.00' ?></td>
                    </tr>
                    <?php if ($expenseRows): ?>
                    <tr class="exp-detail" hidden>
                        <td colspan="3">
                            <div class="exp-inner">
                                <?php foreach ($expenseRows as $e): ?>
                                <div class="exp-row">
                                    <span class="exp-l">
                                        <span class="exp-vno"><?= htmlspecialchars($e['expense_number']) ?></span>
                                        · <span class="exp-desc"><?= htmlspecialchars($e['description']) ?></span>
                                        <br><span class="exp-to"><?= htmlspecialchars($e['category_name']) ?><?= $e['paid_to'] ? ' → ' . htmlspecialchars($e['paid_to']) : '' ?><?= $e['created_at'] ? ' · ' . date('h:i A', strtotime($e['created_at'])) : '' ?></span>
                                    </span>
                                    <span class="exp-amt">− <?= number_format((float) $e['amount'], 2) ?></span>
                                </div>
                                <?php endforeach; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endif; ?>

                    <tr class="total">
                        <td colspan="2">Net collected</td>
                        <td class="num">Rs <?= number_format($tally['net_collected'], 2) ?></td>
                    </tr>
                </table>

                <p class="blk">Cash-in-hand math</p>
                <table class="ltab">
                    <tr><td colspan="2">Cash received</td><td class="num"><?= number_format($tally['cash_total'], 2) ?></td></tr>
                    <tr><td colspan="2">− Refunds paid out</td><td class="num neg"><?= $tally['cash_refund_total'] > 0 ? '− ' . number_format($tally['cash_refund_total'], 2) : '0.00' ?></td></tr>
                    <tr><td colspan="2">− Counter expenses</td><td class="num neg"><?= $tally['expense_total'] > 0 ? '− ' . number_format($tally['expense_total'], 2) : '0.00' ?></td></tr>
                    <tr class="total"><td colspan="2">Expected in hand</td><td class="num">Rs <?= number_format($tally['expected_cash'], 2) ?></td></tr>
                </table>
                <?php if ($editMode && abs($tally['expected_cash'] - $formExpected) > 0.009): ?>
                <p style="font-size:11px;color:var(--amber-text);margin-top:8px;">Your count is checked against the frozen snapshot: Rs <?= number_format($formExpected, 2) ?>.</p>
                <?php else: ?>
                <p style="font-size:11px;color:var(--text-muted);margin-top:8px;">Drawer float is admin's — not part of your tally. Online (Rs <?= number_format($tally['online_total'], 2) ?>) is verified against the bank app, never counted.</p>
                <?php endif; ?>
            </div>

            <!-- ==== RIGHT: physical count + handover ==== -->
            <div>
                <div class="expect">
                    <span class="k">Expected cash in hand</span>
                    <span class="v">Rs <?= number_format($formExpected, 0) ?></span>
                </div>

                <div class="two-up">
                    <div class="cfield">
                        <label for="counted_cash">Counted cash (Rs)</label>
                        <input id="counted_cash" name="counted_cash" type="number" min="0" step="1"
                               inputmode="numeric" required
                               value="<?= $editMode ? number_format((float) $closing['counted_cash'], 0, '.', '') : '' ?>"
                               placeholder="0"
                               style="font-size:18px;font-weight:700;font-variant-numeric:tabular-nums;">
                    </div>
                    <div class="cfield">
                        <label for="handover_declared">Handed to admin (Rs)</label>
                        <input id="handover_declared" name="handover_declared" type="number" min="0" step="1"
                               value="<?= number_format($suggestedHandover, 0, '.', '') ?>"
                               <?= $editMode ? 'data-touched="1"' : '' ?>
                               style="font-size:18px;font-weight:700;font-variant-numeric:tabular-nums;">
                    </div>
                </div>

                <div class="variance-strip ok" id="varianceStrip">
                    <span id="varianceLabel">Variance vs expected</span>
                    <span class="amt" id="varianceAmt">&nbsp;</span>
                </div>

                <?php if (!$editMode): ?>
                <div class="cfield">
                    <label for="handover_to_id">Handing over to (admin)</label>
                    <select id="handover_to_id" name="handover_to_id" required>
                        <?php foreach ($admins as $a): ?>
                            <option value="<?= (int) $a['id'] ?>"><?= htmlspecialchars($a['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>
                <div class="cfield">
                    <label for="variance_note">Variance note <span style="font-weight:400;color:var(--text-muted)">(required when short/over)</span></label>
                    <textarea id="variance_note" name="variance_note" maxlength="255"
                              placeholder="Explain any difference"><?= $editMode ? htmlspecialchars($closing['variance_note'] ?? '') : '' ?></textarea>
                </div>

                <?php if (!$editMode && erx_closing_ready($pdo)): $erSys = er_register_system_count($pdo, $today, $uid); ?>
                <div class="cfield" id="erRegBox">
                    <label for="er_register_count">ER-direct paper register count
                        <span style="font-weight:400;color:var(--text-muted)">(nurse's tally for this shift; you raised <?= (int) $erSys ?> ER bill<?= $erSys === 1 ? '' : 's' ?>)</span></label>
                    <input id="er_register_count" name="er_register_count" type="number" min="0" max="9999" step="1" inputmode="numeric"
                           value="<?= htmlspecialchars((string) ($_POST['er_register_count'] ?? '')) ?>">
                    <label style="display:flex;gap:8px;align-items:center;margin-top:8px;font-weight:400;">
                        <input type="checkbox" name="er_register_none" value="1" id="erRegNone" <?= !empty($_POST['er_register_none']) ? 'checked' : '' ?>>
                        No register kept (this is recorded)</label>
                    <input type="text" name="er_register_note" id="er_register_note" maxlength="255" style="margin-top:8px;"
                           placeholder="Note (required if the register count differs from bills raised)"
                           value="<?= htmlspecialchars((string) ($_POST['er_register_note'] ?? '')) ?>">
                </div>
                <?php endif; ?>

                <?php if ($editMode): ?>
                <button class="close-btn amber" type="submit"
                        onclick="return confirm('Save the corrected figures? Admin will be notified immediately and the changes highlighted for approval.');">
                    Save changes &amp; notify admin
                </button>
                <p class="lock-note">Reprints the slip — sign the new copy and replace the filed one.</p>
                <?php else: ?>
                <?php if ($hoBlocked && $hoIsAdmin): ?>
                <div class="cfield" style="background:var(--amber-bg);border-radius:var(--radius-input);padding:10px 12px;">
                    <label style="display:flex;gap:8px;align-items:center;color:var(--amber-text);">
                        <input type="checkbox" name="override_open" value="1" id="overrideOpen">
                        Admin override: close with <?= count($hoGate['open']) ?> open admission(s) unresolved</label>
                    <input type="text" name="override_reason" id="overrideReason" maxlength="200" placeholder="Reason (required, logged to audit)">
                </div>
                <?php endif; ?>
                <button class="close-btn" type="submit" id="closeSubmit"
                        <?= ($hoBlocked && !$hoIsAdmin) ? 'disabled title="Bill or pass on every open admission first"' : '' ?>
                        onclick="return confirm('Close your shift? Your payments and refunds for today will be locked, and the A5 closing slip will open for printing.');">
                    Submit closing &amp; print A5 slip
                </button>
                <p class="lock-note">Locks today's payments, prints the slip (sign both lines, file it), queues the handover. Editable until admin marks it received.</p>
                <?php endif; ?>
            </div>

        </div>
    </div>
    </form>

    <?php endif; ?>

</div>
</div></div><!-- .main + .app -->

<script>
// Expand the per-voucher breakdown behind the expense total.
function toggleExpenses(btn) {
    var row = btn.closest('tr').nextElementSibling;
    if (!row || !row.classList.contains('exp-detail')) { return; }
    var caret = btn.querySelector('.caret');
    var open = !row.hasAttribute('hidden');
    if (open) { row.setAttribute('hidden', ''); caret.classList.remove('open'); }
    else { row.removeAttribute('hidden'); caret.classList.add('open'); }
    btn.setAttribute('aria-expanded', open ? 'false' : 'true');
}

// Admin override: the close button stays disabled until the box is ticked AND a reason typed.
(function () {
    var cb = document.getElementById('overrideOpen'), why = document.getElementById('overrideReason'),
        btn = document.getElementById('closeSubmit');
    if (!cb || !btn) return;
    function sync() { btn.disabled = !(cb.checked && why.value.trim().length >= 8); }
    cb.addEventListener('change', sync); why.addEventListener('input', sync); sync();
})();

// Live variance from the single counted-cash total. Server revalidates.
(function () {
    var expected = <?= json_encode(round($formExpected, 2)) ?>;
    var counted = document.getElementById('counted_cash');
    if (!counted) return;

    var fmt = function (n) { return n.toLocaleString('en-PK', {maximumFractionDigits: 0}); };

    function recalc() {
        var total = Math.max(0, parseFloat(counted.value) || 0);

        var variance = total - expected;
        var strip = document.getElementById('varianceStrip');
        var amtEl = document.getElementById('varianceAmt');
        strip.classList.remove('ok', 'short', 'over');
        if (Math.abs(variance) < 0.01) {
            strip.classList.add('ok');
            amtEl.textContent = 'Balanced';
        } else if (variance < 0) {
            strip.classList.add('short');
            amtEl.textContent = '− Rs ' + fmt(Math.abs(variance)) + ' short';
        } else {
            strip.classList.add('over');
            amtEl.textContent = '+ Rs ' + fmt(variance) + ' over';
        }

        // Suggested handover follows the count until the cashier edits it, and
        // never exceeds it — the server refuses a handover larger than the
        // count, so a suggestion above it is a guaranteed rejection.
        var ho = document.getElementById('handover_declared');
        if (ho && !ho.dataset.touched) {
            ho.value = Math.min(Math.max(0, total), Math.max(0, expected));
        }

        // Once the cashier HAS typed their own figure, don't silently rewrite
        // it — warn instead, so the rejection is visible here rather than after
        // a submit that discards the whole form.
        if (ho) {
            var over = (parseFloat(ho.value) || 0) - total > 0.009;
            ho.setCustomValidity(over
                ? 'You cannot hand over more than the ' + fmt(total) + ' counted.'
                : '');
        }
    }

    var ho = document.getElementById('handover_declared');
    // Re-run recalc on handover edits too, so the "more than counted" warning
    // appears as it is typed rather than only when the count changes.
    if (ho) ho.addEventListener('input', function () { ho.dataset.touched = '1'; recalc(); });

    counted.addEventListener('input', recalc);
    recalc();
})();
</script>
</body>
</html>
