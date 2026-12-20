<?php
// ER Service walk-in bill — a lightweight PREPAID charge for an ultra-short ER
// touchpoint (injection / nebulization / dressing). NOT an admission: no stay
// clock, no room charge, nothing left open. Reception picks a registered patient
// and one or more services from er_services_master, then raises + settles the
// bill in ONE transaction (mirrors create_bill_for_visit). The "E" invoice series
// and er_bills/er_bill_items tables are its own (see sql/add_er_bills.sql).
//
// Requires sql/add_er_bills.sql to be applied.

require_once __DIR__ . '/config/auth.php';
require_login();
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/permissions.php';
require_once __DIR__ . '/config/billing.php';
require_once __DIR__ . '/config/notify.php';
require_once __DIR__ . '/config/sheets.php';
// Attending doctor is mandatory on an ER bill — shared resolver + last-seen default.
require_once __DIR__ . '/config/doctors.php';
// Nurse who gave the service + advice-session fields; adm_has() schema guards.
require_once __DIR__ . '/config/er_direct_exceptions.php';
refresh_session_permissions($pdo);
require_permission('RECEPTION_RAISE_ER_BILL');

$error = '';
$success = '';

// ---------------- Print view (A5/A4 ER slip) ----------------
if (isset($_GET['print']) && isset($_GET['er_bill_id'])) {
    $erBillId = (int) $_GET['er_bill_id'];

    $stmt = $pdo->prepare('
        SELECT e.*, p.mrn, p.name AS patient_name, p.father_name, p.dob, p.phone,
               gen.name AS generated_by_name,
               -- Attending doctor: a system user, else the typed name.
               COALESCE(du.name, e.doctor_manual) AS doctor_name
        FROM er_bills e
        JOIN patients p ON p.id = e.patient_id
        JOIN users gen ON gen.id = e.created_by_id
        LEFT JOIN users du ON du.id = e.doctor_id
        WHERE e.id = ?
    ');
    $stmt->execute([$erBillId]);
    $bill = $stmt->fetch();

    if (!$bill) {
        http_response_code(404);
        die('ER bill not found.');
    }

    $itemsStmt = $pdo->prepare('SELECT description, quantity, unit_rate, amount FROM er_bill_items WHERE er_bill_id = ? ORDER BY id');
    $itemsStmt->execute([$erBillId]);
    $items = $itemsStmt->fetchAll();

    // First print only — printed_at is COALESCE'd like printed_by_id beside it, so
    // a reprint keeps the original's timestamp instead of advancing it to today
    // (config/reprint.php). $bill is read above, so this first print still renders
    // without the DUPLICATE mark.
    $pdo->prepare('UPDATE er_bills
                      SET printed_at    = COALESCE(printed_at, NOW()),
                          printed_by_id = COALESCE(printed_by_id, ?)
                    WHERE id = ?')
        ->execute([(int) $_SESSION['user_id'], $erBillId]);

    include __DIR__ . '/views/er_invoice_print_partial.php';
    exit;
}

// ---------------- Void an ER bill (admin-assignable permission) ----------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'void_er_bill') {
    if (!has_permission('FINANCIAL_VOID_BILL')) {
        http_response_code(403);
        exit('You do not have permission to void an ER bill.');
    }
    $rid = (int) ($_POST['er_bill_id'] ?? 0);
    [$ok, $msg] = void_er_bill($pdo, $rid, (int) $_SESSION['user_id'], $_POST['void_reason'] ?? '');
    if ($ok) { $success = $msg; } else { $error = $msg; }
}

// ---------------- Raise + settle an ER bill (prepaid, one transaction) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'raise_er_bill') {
    $patientId = (int) ($_POST['patient_id'] ?? 0);
    $paymentMode = $_POST['payment_mode'] ?? '';       // CASH | DIGITAL
    $serviceIds = $_POST['service_id'] ?? [];          // parallel arrays
    $quantities = $_POST['quantity'] ?? [];
    // A system doctor, or a typed name when "Other" was picked. Mandatory: an ER
    // bill that can't say which doctor the service was given under is unauditable.
    [$erDocId, $erDocManual] = resolve_doctor_pick($pdo, $_POST['doctor_id'] ?? 0, $_POST['doctor_manual'] ?? '');

    // "Given by (nurse)": a system nurse/staff user, or a typed name for "Other".
    // Required once the er_direct_controls migration is in; before it the field is
    // not rendered and nothing here is enforced or stored.
    $erCtl = erx_bill_ready($pdo);
    $erNurseId = null; $erNurseManual = null; $erSessNo = null; $erSessTotal = null;
    if ($erCtl) {
        $nPost = (int) ($_POST['given_by_id'] ?? 0);
        if ($nPost > 0) {
            $nOk = $pdo->prepare("SELECT 1 FROM users WHERE id = ? AND is_active = 1 AND base_role = 'STAFF'");
            $nOk->execute([$nPost]);
            if ($nOk->fetchColumn()) { $erNurseId = $nPost; }
        } else {
            $m = mb_strtoupper(trim((string) ($_POST['given_by_manual'] ?? '')), 'UTF-8');
            $erNurseManual = $m === '' ? null : mb_substr($m, 0, 255);
        }
        // Small optional ints: "session N" of "M per day". 1..20, else ignored.
        $sn = trim((string) ($_POST['advice_session_no'] ?? ''));
        $st = trim((string) ($_POST['advice_sessions_total'] ?? ''));
        $erSessNo = (ctype_digit($sn) && (int) $sn >= 1 && (int) $sn <= 20) ? (int) $sn : null;
        $erSessTotal = (ctype_digit($st) && (int) $st >= 1 && (int) $st <= 20) ? (int) $st : null;
    }

    // Settling a bill moves money — refuse once the cashier's shift is closed.
    $dayLock = require_day_open($pdo);

    $paymentMethod = $paymentMode === 'CASH' ? 'cash' : ($paymentMode === 'DIGITAL' ? 'card' : null);

    // Build the priced line set from the posted services, snapshotting rate + name.
    $lines = [];
    if (is_array($serviceIds)) {
        foreach ($serviceIds as $i => $sid) {
            $sid = (int) $sid;
            if ($sid <= 0) {
                continue;
            }
            $qty = max(1, (int) ($quantities[$i] ?? 1));
            $svcStmt = $pdo->prepare("SELECT id, service_name, charge_type, base_charge FROM er_services_master WHERE id = ? AND status = 'ACTIVE'");
            $svcStmt->execute([$sid]);
            $svc = $svcStmt->fetch();
            if (!$svc) {
                continue;   // inactive/removed service — skip silently
            }
            // ER walk-ins are quantity-based (FLAT/PER_UNIT); HOURLY has no duration here.
            $amount = admission_service_charge($svc['charge_type'], (float) $svc['base_charge'], $qty, null);
            $lines[] = [
                'id'    => $sid,
                'name'  => $svc['service_name'],
                'qty'   => $qty,
                'rate'  => (float) $svc['base_charge'],
                'amount'=> $amount,
            ];
        }
    }

    $patStmt = $pdo->prepare('SELECT id, name FROM patients WHERE id = ?');
    $patStmt->execute([$patientId]);
    $patient = $patStmt->fetch();

    if ($dayLock) {
        $error = $dayLock;
    } elseif (!$patient) {
        $error = 'Select a registered patient first.';
    } elseif (!$erDocId && !$erDocManual) {
        $error = 'Select the doctor for this ER service — pick "Other" to type a name.';
    } elseif ($erCtl && !$erNurseId && !$erNurseManual) {
        $error = 'Select who gave this service (nurse) — pick "Other" to type a name.';
    } elseif ($erCtl && $erSessNo !== null && $erSessTotal !== null && $erSessNo > $erSessTotal) {
        $error = 'Session number cannot be more than the advised sessions per day.';
    } elseif (!$paymentMethod) {
        $error = 'Choose how the patient is paying (Cash or Online).';
    } elseif (!$lines) {
        $error = 'Add at least one ER service to the bill.';
    } else {
        try {
            $pdo->beginTransaction();

            $subtotal = round(array_sum(array_column($lines, 'amount')), 2);
            // Optional patient discount category (ER rate). Generic "Discount" on
            // the slip; category is internal-only (see discount categories).
            $cat = patient_discount_category($pdo, $patientId);
            $discountPct = $cat ? (float) $cat['er_services_pct'] : 0.0;
            $grandTotal = round($subtotal * (1 - $discountPct / 100), 2);
            $status = $grandTotal > 0 ? 'paid' : 'waived';

            $invoiceNumber = generate_er_invoice_number($pdo);

            // Column list is built from the schema guard so a pre-migration database
            // keeps the original INSERT. paid_at is the NOW() literal, not a bind.
            $insCols = ['invoice_number', 'patient_id', 'doctor_id', 'doctor_manual', 'subtotal', 'grand_total', 'status',
                        'payment_method', 'paid_amount', 'paid_at', 'paid_by_id', 'created_by_id'];
            $insHold = ['?', '?', '?', '?', '?', '?', '?', '?', '?', 'NOW()', '?', '?'];
            $insVals = [$invoiceNumber, $patientId, $erDocId, $erDocManual, $subtotal, $grandTotal, $status,
                        $paymentMethod, $grandTotal, (int) $_SESSION['user_id'], (int) $_SESSION['user_id']];
            if ($erCtl) {
                $insCols = array_merge($insCols, ['service_given_by_id', 'service_given_by_manual', 'advice_session_no', 'advice_sessions_total']);
                $insHold = array_merge($insHold, ['?', '?', '?', '?']);
                $insVals = array_merge($insVals, [$erNurseId, $erNurseManual, $erSessNo, $erSessTotal]);
            }
            $pdo->prepare('INSERT INTO er_bills (' . implode(', ', $insCols) . ') VALUES (' . implode(', ', $insHold) . ')')
                ->execute($insVals);
            $erBillId = (int) $pdo->lastInsertId();

            $itemIns = $pdo->prepare('
                INSERT INTO er_bill_items (er_bill_id, er_service_id, description, quantity, unit_rate, amount)
                VALUES (?, ?, ?, ?, ?, ?)
            ');
            foreach ($lines as $ln) {
                // If a category discount applies, spread it proportionally onto the
                // line amounts so the item sum matches grand_total (generic label).
                $lineAmount = $discountPct > 0 ? round($ln['amount'] * (1 - $discountPct / 100), 2) : $ln['amount'];
                $itemIns->execute([$erBillId, $ln['id'], $ln['name'], $ln['qty'], $ln['rate'], $lineAmount]);
            }

            audit_log($pdo, 'er_bill_raised', "ER bill $invoiceNumber for patient #$patientId: Rs " . number_format($grandTotal, 2) . ' (' . count($lines) . ' service' . (count($lines) > 1 ? 's' : '') . ", $paymentMethod)", (int) $_SESSION['user_id']);

            // 'waived' (zero net fee) still counts as settled, not pending — same
            // convention create_bill_for_visit() uses for a free OPD consult.
            log_shift_event($pdo, 'INVOICE', 'ER', $patientId, $erDocId ?: null, (float) $grandTotal,
                'er_bill', $erBillId, $invoiceNumber, 'paid');
            if ($discountPct > 0) {
                log_shift_event($pdo, 'DISCOUNT', 'ER', $patientId, $erDocId ?: null,
                    -round($subtotal * $discountPct / 100, 2), 'er_bill', $erBillId, $invoiceNumber, 'paid',
                    "{$discountPct}% category discount");
            }

            $pdo->commit();

            // Best-effort Google-Sheet log row, after commit — never block reception.
            if (function_exists('sheet_push')) {
                try { sheet_push($pdo, 'ER_SERVICE', $erBillId, (int) $_SESSION['user_id']); } catch (Throwable $e) { /* ignore */ }
            }

            // Online / Card: land on this page with the screenshot box and pop the
            // print in a new tab (docs/ONLINE_PAYMENT_PROOF_SPEC.md). Cash prints
            // straight away, exactly as before.
            if ($paymentMethod !== 'cash' && $status === 'paid' && is_file(__DIR__ . '/config/online_proofs.php')) {
                require_once __DIR__ . '/config/online_proofs.php';
                if (proofs_ready($pdo)) {
                    header('Location: er_bill.php?proof=' . $erBillId);
                    exit;
                }
            }
            header('Location: er_bill.php?print=1&er_bill_id=' . $erBillId);
            exit;
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[er_bill] ' . $e->getMessage());
            $error = 'Could not raise the ER bill. Please try again.';
        }
    }
}

// ---------------- Page data ----------------
// Patient search (reuse the reception name/phone/father/MRN LIKE pattern).
$q = trim($_GET['q'] ?? '');
$patientResults = [];
if ($q !== '') {
    $like = '%' . $q . '%';
    $searchStmt = $pdo->prepare('
        SELECT id, mrn, name, father_name, phone, dob
        FROM patients
        WHERE name LIKE ? OR phone LIKE ? OR father_name LIKE ? OR mrn LIKE ?
        ORDER BY name LIMIT 25
    ');
    $searchStmt->execute([$like, $like, $like, $like]);
    $patientResults = $searchStmt->fetchAll();
}

// A pre-selected patient (from the search list "Select" link, or kept across a
// failed POST so the cashier doesn't lose their place).
$selectedPatient = null;
$selectedId = (int) ($_GET['patient_id'] ?? $_POST['patient_id'] ?? 0);
if ($selectedId > 0) {
    $spStmt = $pdo->prepare('SELECT id, mrn, name, father_name, phone, dob, discount_category_id FROM patients WHERE id = ?');
    $spStmt->execute([$selectedId]);
    $selectedPatient = $spStmt->fetch() ?: null;
}
$selectedCat = ($selectedPatient) ? patient_discount_category($pdo, $selectedId) : null;

// Active ER services catalogue for the picker.
$services = $pdo->query("SELECT id, service_name, service_type, charge_type, base_charge
                         FROM er_services_master WHERE status = 'ACTIVE'
                         ORDER BY service_type, service_name")->fetchAll();

// Doctor picker: mandatory, defaulting to the doctor who last saw this patient.
// On a failed POST keep what the cashier had chosen rather than resetting to the
// default, so their correction isn't silently undone.
$erDoctors = $pdo->query("SELECT id, name FROM users WHERE base_role = 'DOCTOR' AND is_active = 1 ORDER BY name")->fetchAll();
$erSelDoctorId = (int) ($_POST['doctor_id'] ?? 0);
$erSelDoctorManual = trim((string) ($_POST['doctor_manual'] ?? ''));
if (!$erSelDoctorId && $erSelDoctorManual === '' && $selectedPatient) {
    $erSelDoctorId = (int) (last_seen_doctor_id($pdo, $selectedId) ?? 0);
}

// "Given by (nurse)" picker — only once the controls migration is in. Kept across
// a failed POST like the doctor picker.
$erCtlForm = erx_bill_ready($pdo);
$erNurses = [];
if ($erCtlForm) {
    // Receptionists are STAFF too and so appear in this list - accepted (no separate nurse role exists).
    $erNurses = $pdo->query("SELECT id, name FROM users WHERE base_role = 'STAFF' AND is_active = 1 ORDER BY name")->fetchAll();
}
$erSelNurseId = (int) ($_POST['given_by_id'] ?? 0);
$erSelNurseManual = trim((string) ($_POST['given_by_manual'] ?? ''));
$erSelSessNo = trim((string) ($_POST['advice_session_no'] ?? ''));
$erSelSessTotal = trim((string) ($_POST['advice_sessions_total'] ?? ''));

// Recent ER bills for context (voidable inline for admins).
$canVoid = has_permission('FINANCIAL_VOID_BILL');
$recent = $pdo->query("
    SELECT e.id, e.invoice_number, e.grand_total, e.payment_method, e.status,
           e.created_at, e.voided_at, p.name AS patient_name, p.mrn
    FROM er_bills e JOIN patients p ON p.id = e.patient_id
    ORDER BY e.id DESC LIMIT 12
")->fetchAll();

$pageTitle = 'ER Service';
$headExtra = <<<CSS
<style>
.er-shell { display: grid; grid-template-columns: 1.15fr .85fr; gap: 22px; align-items: start; }
@media (max-width: 980px) { .er-shell { grid-template-columns: 1fr; } }
.er-col { display: flex; flex-direction: column; gap: 20px; }
.card { background: var(--card); border: 1px solid var(--border); border-radius: var(--radius-card); padding: 20px 22px; box-shadow: var(--shadow-sm); }
.card h2 { font-size: 15px; font-weight: 700; margin: 0 0 4px; }
.card .sub { font-size: 12.5px; color: var(--text-muted); margin: 0 0 14px; }
.searchbar { display: flex; gap: 10px; }
.searchbar input { flex: 1; padding: 10px 12px; border: 1px solid var(--border); border-radius: var(--radius-input); font: inherit; font-size: 14px; background: var(--bg); color: var(--text); }
.searchbar button { padding: 10px 16px; border: none; border-radius: var(--radius-btn); background: var(--primary-dark); color: #CCD0CF; font: inherit; font-weight: 600; cursor: pointer; }
.plist { list-style: none; margin: 12px 0 0; padding: 0; display: flex; flex-direction: column; gap: 8px; }
.plist li { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 10px 12px; border: 1px solid var(--border); border-radius: var(--radius-input); }
.plist .who { font-size: 13.5px; font-weight: 600; }
.plist .meta { font-size: 12px; color: var(--text-muted); margin-top: 1px; }
.plist a.pick { font-size: 12.5px; font-weight: 600; color: var(--primary-dark); text-decoration: none; border: 1px solid var(--primary); padding: 6px 12px; border-radius: 999px; }
.selpat { display: flex; align-items: center; justify-content: space-between; gap: 12px; background: var(--primary-light); border: 1px solid transparent; border-radius: var(--radius-input); padding: 12px 14px; }
.selpat .who { font-weight: 700; font-size: 14.5px; color: var(--primary-dark); }
.selpat .meta { font-size: 12px; color: var(--primary-dark); opacity: .85; margin-top: 2px; }
.selpat a { font-size: 12px; color: var(--primary-dark); text-decoration: underline; }
.svc-add { display: flex; gap: 10px; align-items: flex-end; flex-wrap: wrap; }
.svc-add .fld { flex: 1; min-width: 160px; display: flex; flex-direction: column; gap: 5px; }
.svc-add label { font-size: 11.5px; font-weight: 700; letter-spacing: .04em; text-transform: uppercase; color: var(--text-muted); }
.svc-add select, .svc-add input { padding: 9px 11px; border: 1px solid var(--border); border-radius: var(--radius-input); font: inherit; font-size: 14px; background: var(--bg); color: var(--text); }
.svc-add .addbtn { padding: 9px 14px; border: 1px dashed var(--primary); background: var(--primary-light); color: var(--primary-dark); border-radius: var(--radius-input); font: inherit; font-weight: 600; cursor: pointer; white-space: nowrap; }
.ltable { width: 100%; border-collapse: collapse; margin-top: 14px; font-variant-numeric: tabular-nums; }
.ltable th { text-align: left; font-size: 11px; text-transform: uppercase; letter-spacing: .05em; color: var(--text-muted); padding: 6px 8px; border-bottom: 1px solid var(--border); }
.ltable td { padding: 8px; border-bottom: 1px solid var(--border); font-size: 13.5px; }
.ltable td.num, .ltable th.num { text-align: right; }
.ltable .rm { color: var(--red); cursor: pointer; font-weight: 700; border: none; background: none; font-size: 15px; }
.ltable .empty td { color: var(--text-muted); text-align: center; padding: 18px; font-size: 13px; }
.totbar { display: flex; align-items: baseline; justify-content: space-between; margin-top: 14px; padding-top: 12px; border-top: 2px solid var(--border-strong); }
.totbar .lbl { font-size: 13px; font-weight: 600; color: var(--text-secondary); }
.totbar .amt { font-size: 24px; font-weight: 700; font-variant-numeric: tabular-nums; }
/* Payment toggle: .paytoggle in assets/app.css. This page posts CASH/DIGITAL
   rather than cash/card, so the markup is written out instead of coming from
   pay_method_toggle() — the look is shared, the values are not. */
.raisebtn { margin-top: 18px; width: 100%; padding: 13px; border: none; border-radius: var(--radius-btn); background: linear-gradient(135deg, var(--primary-dark), var(--primary)); color: #CCD0CF; font: inherit; font-weight: 600; font-size: 15px; cursor: pointer; }
.raisebtn[disabled] { opacity: .5; cursor: not-allowed; }
.disc-note { font-size: 12px; color: var(--primary-dark); margin-top: 8px; }
.rtable { width: 100%; border-collapse: collapse; font-variant-numeric: tabular-nums; }
.rtable th { text-align: left; font-size: 11px; text-transform: uppercase; letter-spacing: .04em; color: var(--text-muted); padding: 6px 8px; border-bottom: 1px solid var(--border); }
.rtable td { padding: 8px; border-bottom: 1px solid var(--border); font-size: 13px; }
.rtable td.num { text-align: right; }
.rtable a { color: var(--primary-dark); text-decoration: underline; font-weight: 600; }
.rpill { font-size: 10.5px; font-weight: 700; text-transform: uppercase; padding: 2px 8px; border-radius: 999px; }
.rpill.cash { background: var(--green-bg); color: var(--green-text); }
.rpill.online { background: var(--primary-light); color: var(--primary-dark); }
.rpill.void { background: var(--red-bg); color: var(--red-text); }
.alert { padding: 12px 16px; border-radius: var(--radius-input); font-size: 13px; }
.alert.error { background: var(--red-bg); color: var(--red-text); }
.alert.success { background: var(--green-bg); color: var(--green-text); }
</style>
CSS;
require __DIR__ . '/partials/head.php';
$navActive = 'er_bill';
require __DIR__ . '/partials/sidebar.php';
?>
        <?php require __DIR__ . '/partials/quick_header.php'; ?>

        <div class="content">

            <div class="page-head">
                <h1>ER Service &mdash; walk-in bill</h1>
                <p>A quick injection, nebulization or dressing. Charge the service and collect payment — no admission, no room, no stay clock.</p>
            </div>

            <?php if ($error): ?><div class="alert error"><?= htmlspecialchars($error) ?></div><?php endif; ?>
            <?php if ($success): ?><div class="alert success"><?= htmlspecialchars($success) ?></div><?php endif; ?>

            <?php
            // Just saved as Online / Card: print in a new tab, ask for the screenshot here.
            $proofBillId = (int) ($_GET['proof'] ?? 0);
            if ($proofBillId > 0):
                require_once __DIR__ . '/partials/proof_box.php';
                $ebNo = $pdo->prepare('SELECT invoice_number, grand_total FROM er_bills WHERE id = ?');
                $ebNo->execute([$proofBillId]);
                $ebRow = $ebNo->fetch();
                if ($ebRow):
            ?>
            <div class="card" style="max-width:640px;margin-bottom:16px;">
                <div class="alert success" style="margin:0;">Paid · Rs <?= number_format((float) $ebRow['grand_total']) ?> · Online / Card · <?= htmlspecialchars($ebRow['invoice_number']) ?></div>
                <?= proof_box($pdo, 'er_bill', $proofBillId) ?>
                <div style="display:flex;gap:10px;">
                    <a class="btn secondary" id="erPrintLink" href="er_bill.php?print=1&er_bill_id=<?= $proofBillId ?>" target="_blank" rel="noopener">Print receipt</a>
                    <a class="btn secondary" href="er_bill.php">Next patient</a>
                </div>
            </div>
            <script>
            // Pop the receipt automatically. A blocked popup still leaves the button.
            window.addEventListener('load', function () { window.open(document.getElementById('erPrintLink').href, '_blank'); });
            </script>
            <?php endif; endif; ?>

            <div class="er-shell">

                <!-- ==== LEFT: patient + services + pay ==== -->
                <div class="er-col">

                    <?php if (!$selectedPatient): ?>
                    <div class="card">
                        <h2>1 &middot; Find the patient</h2>
                        <p class="sub">ER bills attach to a registered patient. Search by name, phone, father's name, or MRN.</p>
                        <form method="GET" action="er_bill.php" class="searchbar">
                            <input type="text" name="q" value="<?= htmlspecialchars($q) ?>" placeholder="Search patients…" autofocus>
                            <button type="submit">Search</button>
                        </form>
                        <?php if ($q !== '' && !$patientResults): ?>
                            <p class="sub" style="margin-top:12px;">No patient matches “<?= htmlspecialchars($q) ?>”. <a href="patients.php?register=1" style="color:var(--primary-dark);text-decoration:underline;">Register a new patient</a> first.</p>
                        <?php endif; ?>
                        <?php if ($patientResults): ?>
                        <ul class="plist">
                            <?php foreach ($patientResults as $p): ?>
                            <li>
                                <div>
                                    <div class="who"><?= htmlspecialchars($p['name']) ?></div>
                                    <div class="meta">MR <?= htmlspecialchars($p['mrn']) ?><?= $p['father_name'] ? ' · ' . htmlspecialchars($p['father_name']) : '' ?><?= $p['phone'] ? ' · ' . htmlspecialchars($p['phone']) : '' ?></div>
                                </div>
                                <a class="pick" href="er_bill.php?patient_id=<?= (int) $p['id'] ?>">Select</a>
                            </li>
                            <?php endforeach; ?>
                        </ul>
                        <?php endif; ?>
                    </div>
                    <?php else: ?>

                    <div class="card">
                        <h2>1 &middot; Patient</h2>
                        <div class="selpat">
                            <div>
                                <div class="who"><?= htmlspecialchars($selectedPatient['name']) ?></div>
                                <div class="meta">MR <?= htmlspecialchars($selectedPatient['mrn']) ?>
                                    <?= $selectedPatient['father_name'] ? ' · ' . htmlspecialchars($selectedPatient['father_name']) : '' ?>
                                    <?= $selectedPatient['dob'] ? ' · ' . date('d/m/Y', strtotime($selectedPatient['dob'])) : '' ?>
                                    <?= $selectedPatient['phone'] ? ' · ' . htmlspecialchars($selectedPatient['phone']) : '' ?>
                                </div>
                            </div>
                            <a href="er_bill.php">Change</a>
                        </div>
                        <?php if ($selectedCat): ?>
                        <p class="disc-note"><?= htmlspecialchars($selectedCat['name']) ?> discount (<?= rtrim(rtrim(number_format((float) $selectedCat['er_services_pct'], 2), '0'), '.') ?>%) will apply to ER services.</p>
                        <?php endif; ?>
                    </div>

                    <form method="POST" action="er_bill.php" id="erForm">
                    <input type="hidden" name="action" value="raise_er_bill">
                    <input type="hidden" name="patient_id" value="<?= (int) $selectedPatient['id'] ?>">

                    <!-- Attending doctor — mandatory, defaulted to the doctor who
                         last saw this patient. "Other" reveals the free-text box
                         for a visiting/locum doctor who isn't a system user. -->
                    <div class="card">
                        <h2>2 &middot; Doctor</h2>
                        <p class="sub">Who is this ER service being given under? Defaults to the patient's last-seen doctor.</p>
                        <div class="fld">
                            <label for="erDoctor">Doctor <span style="color:var(--red,#A9111B);">*</span></label>
                            <select id="erDoctor" name="doctor_id" required>
                                <option value="">Select doctor&hellip;</option>
                                <?php foreach ($erDoctors as $d): ?>
                                <option value="<?= (int) $d['id'] ?>" <?= $erSelDoctorId === (int) $d['id'] ? 'selected' : '' ?>><?= htmlspecialchars($d['name']) ?></option>
                                <?php endforeach; ?>
                                <option value="__OTHER__" <?= ($erSelDoctorManual !== '' && !$erSelDoctorId) ? 'selected' : '' ?>>Other (type a name)&hellip;</option>
                            </select>
                            <input type="text" id="erDoctorManual" name="doctor_manual" class="uc" placeholder="Doctor's name"
                                   value="<?= htmlspecialchars($erSelDoctorManual) ?>" style="margin-top:8px;"
                                   <?= ($erSelDoctorManual !== '' && !$erSelDoctorId) ? '' : 'hidden' ?>>
                        </div>
                    </div>

                    <?php if ($erCtlForm): ?>
                    <!-- Raise the bill BEFORE / at the service. The nurse's name and the
                         paper advice's session number make each bill checkable against
                         the nurse's register at shift close. -->
                    <div class="card">
                        <h2>Service given by</h2>
                        <p class="sub">Raise this bill before or as the service is given &mdash; one bill per session.</p>
                        <div class="fld">
                            <label for="erNurse">Given by (nurse) <span style="color:var(--red,#A9111B);">*</span></label>
                            <select id="erNurse" name="given_by_id" required>
                                <option value="">Select nurse / staff&hellip;</option>
                                <?php foreach ($erNurses as $n): ?>
                                <option value="<?= (int) $n['id'] ?>" <?= $erSelNurseId === (int) $n['id'] ? 'selected' : '' ?>><?= htmlspecialchars($n['name']) ?></option>
                                <?php endforeach; ?>
                                <option value="__OTHER__" <?= ($erSelNurseManual !== '' && !$erSelNurseId) ? 'selected' : '' ?>>Other (type a name)&hellip;</option>
                            </select>
                            <input type="text" id="erNurseManual" name="given_by_manual" class="uc" placeholder="Nurse's name"
                                   value="<?= htmlspecialchars($erSelNurseManual) ?>" style="margin-top:8px;"
                                   <?= ($erSelNurseManual !== '' && !$erSelNurseId) ? '' : 'hidden' ?>>
                        </div>
                        <div style="display:flex;gap:12px;margin-top:12px;flex-wrap:wrap;">
                            <div class="fld" style="max-width:150px;">
                                <label for="erSessNo">This is session no. <span style="font-weight:400;color:var(--text-muted)">(optional)</span></label>
                                <input id="erSessNo" name="advice_session_no" type="number" min="1" max="20" step="1" inputmode="numeric"
                                       value="<?= htmlspecialchars($erSelSessNo) ?>" style="padding:9px 11px;border:1px solid var(--border);border-radius:var(--radius-input);font:inherit;background:var(--bg);color:var(--text);">
                            </div>
                            <div class="fld" style="max-width:170px;">
                                <label for="erSessTotal">Advised sessions / day <span style="font-weight:400;color:var(--text-muted)">(optional)</span></label>
                                <input id="erSessTotal" name="advice_sessions_total" type="number" min="1" max="20" step="1" inputmode="numeric"
                                       value="<?= htmlspecialchars($erSelSessTotal) ?>" style="padding:9px 11px;border:1px solid var(--border);border-radius:var(--radius-input);font:inherit;background:var(--bg);color:var(--text);">
                            </div>
                        </div>
                    </div>
                    <?php endif; ?>

                    <div class="card">
                        <h2>3 &middot; Add services</h2>
                        <p class="sub">Pick a service and quantity, then Add. Repeat for more than one.</p>
                        <div class="svc-add">
                            <div class="fld">
                                <label for="svcPick">Service</label>
                                <select id="svcPick">
                                    <option value="">Select a service…</option>
                                    <?php foreach ($services as $s): ?>
                                        <option value="<?= (int) $s['id'] ?>" data-rate="<?= htmlspecialchars($s['base_charge']) ?>" data-name="<?= htmlspecialchars($s['service_name']) ?>">
                                            <?= htmlspecialchars($s['service_name']) ?> — Rs <?= number_format((float) $s['base_charge'], 0) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="fld" style="max-width:110px;">
                                <label for="svcQty">Qty</label>
                                <input id="svcQty" type="number" min="1" step="1" value="1">
                            </div>
                            <button type="button" class="addbtn" id="addSvc">+ Add</button>
                        </div>

                        <table class="ltable" id="lineTable">
                            <thead><tr><th>Service</th><th class="num">Qty</th><th class="num">Rate</th><th class="num">Amount</th><th></th></tr></thead>
                            <tbody id="lineBody">
                                <tr class="empty" id="emptyRow"><td colspan="5">No services added yet.</td></tr>
                            </tbody>
                        </table>

                        <div class="totbar">
                            <span class="lbl">Total to collect</span>
                            <span class="amt" id="totalAmt">Rs 0</span>
                        </div>
                        <?php if ($selectedCat): ?>
                        <p class="disc-note">Total shown is before the <?= htmlspecialchars($selectedCat['name']) ?> discount, which is applied when the bill is raised.</p>
                        <?php endif; ?>
                    </div>

                    <div class="card">
                        <h2>4 &middot; Payment</h2>
                        <p class="sub">Collected now, before treatment.</p>
                        <!-- Nothing pre-checked on purpose: the staffer must state how the
                             money arrived before the bill can be raised (server check at the
                             top of this file). -->
                        <div class="paytoggle" role="radiogroup" aria-label="Payment method" style="margin-top:16px;">
                            <input type="radio" class="paytoggle-i" name="payment_mode" id="payCash" value="CASH">
                            <label class="paytoggle-b" for="payCash">Cash</label>
                            <input type="radio" class="paytoggle-i" name="payment_mode" id="payDigital" value="DIGITAL">
                            <label class="paytoggle-b" for="payDigital">Online / Card</label>
                        </div>
                        <button type="submit" class="raisebtn" id="raiseBtn" data-busy="Raising…" disabled>Raise bill &amp; print slip</button>
                    </div>
                    </form>

                    <?php endif; ?>

                </div>

                <!-- ==== RIGHT: recent ER bills ==== -->
                <div class="er-col">
                    <div class="card">
                        <h2>Recent ER bills</h2>
                        <p class="sub">Newest first. Click an invoice to reprint.</p>
                        <?php if (!$recent): ?>
                            <p class="sub">No ER bills yet.</p>
                        <?php else: ?>
                        <table class="rtable">
                            <thead><tr><th>Invoice</th><th>Patient</th><th class="num">Amount</th><th></th></tr></thead>
                            <tbody>
                            <?php foreach ($recent as $r): $isVoid = !empty($r['voided_at']); ?>
                                <tr<?= $isVoid ? ' style="opacity:.55;"' : '' ?>>
                                    <td>
                                        <a href="er_bill.php?print=1&er_bill_id=<?= (int) $r['id'] ?>" target="_blank"><?= htmlspecialchars($r['invoice_number']) ?></a>
                                        <div style="font-size:11px;color:var(--text-muted);"><?= date('d/m H:i', strtotime($r['created_at'])) ?></div>
                                    </td>
                                    <td><?= htmlspecialchars($r['patient_name']) ?><div style="font-size:11px;color:var(--text-muted);">MR <?= htmlspecialchars($r['mrn']) ?></div></td>
                                    <td class="num">
                                        Rs <?= number_format((float) $r['grand_total'], 0) ?><br>
                                        <?php if ($isVoid): ?>
                                            <span class="rpill void">Void</span>
                                        <?php else: ?>
                                            <span class="rpill <?= $r['payment_method'] === 'cash' ? 'cash' : 'online' ?>"><?= $r['payment_method'] === 'cash' ? 'Cash' : 'Online' ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($canVoid && !$isVoid): ?>
                                        <form method="POST" action="er_bill.php" data-no-once
                                              onsubmit="var r=prompt('Void ER bill <?= htmlspecialchars($r['invoice_number'], ENT_QUOTES) ?>? This removes it from all totals.\n\nReason:'); if(!r){return false;} this.void_reason.value=r; return true;">
                                            <input type="hidden" name="action" value="void_er_bill">
                                            <input type="hidden" name="er_bill_id" value="<?= (int) $r['id'] ?>">
                                            <input type="hidden" name="void_reason" value="">
                                            <button type="submit" style="border:none;background:none;color:var(--red);font-size:12px;font-weight:600;cursor:pointer;">Void</button>
                                        </form>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                        <?php endif; ?>
                    </div>
                </div>

            </div>

        </div>
</div></div><!-- .main + .app -->

<script>
// Service line builder — client-side list, posted as parallel service_id[]/quantity[] arrays.
(function () {
    var pick = document.getElementById('svcPick');
    if (!pick) return;   // no patient selected yet
    var qtyIn = document.getElementById('svcQty');
    var addBtn = document.getElementById('addSvc');
    var body = document.getElementById('lineBody');
    var emptyRow = document.getElementById('emptyRow');
    var totalEl = document.getElementById('totalAmt');
    var raiseBtn = document.getElementById('raiseBtn');
    var lines = [];

    function fmt(n) { return 'Rs ' + n.toLocaleString('en-PK', {maximumFractionDigits: 0}); }

    function render() {
        // clear line rows (keep the empty placeholder element)
        body.querySelectorAll('tr.line').forEach(function (tr) { tr.remove(); });
        var total = 0;
        lines.forEach(function (ln, idx) {
            total += ln.amount;
            var tr = document.createElement('tr');
            tr.className = 'line';
            tr.innerHTML =
                '<td>' + ln.name +
                    '<input type="hidden" name="service_id[]" value="' + ln.id + '">' +
                    '<input type="hidden" name="quantity[]" value="' + ln.qty + '"></td>' +
                '<td class="num">' + ln.qty + '</td>' +
                '<td class="num">' + fmt(ln.rate) + '</td>' +
                '<td class="num">' + fmt(ln.amount) + '</td>' +
                '<td><button type="button" class="rm" data-i="' + idx + '" aria-label="Remove">&times;</button></td>';
            body.appendChild(tr);
        });
        emptyRow.style.display = lines.length ? 'none' : '';
        totalEl.textContent = fmt(total);
        raiseBtn.disabled = lines.length === 0;
    }

    addBtn.addEventListener('click', function () {
        var opt = pick.options[pick.selectedIndex];
        if (!opt || !opt.value) { pick.focus(); return; }
        var qty = Math.max(1, parseInt(qtyIn.value, 10) || 1);
        var rate = parseFloat(opt.dataset.rate) || 0;
        lines.push({ id: opt.value, name: opt.dataset.name, qty: qty, rate: rate, amount: rate * qty });
        pick.selectedIndex = 0; qtyIn.value = 1;
        render();
    });

    body.addEventListener('click', function (e) {
        var btn = e.target.closest('.rm');
        if (!btn) return;
        lines.splice(parseInt(btn.dataset.i, 10), 1);
        render();
    });

    render();
})();

/* ---------------------------------------------------------------------
   Attending doctor: "Other" reveals the free-text box. The sentinel value
   is stripped on submit so the handler sees an empty id and stores the
   typed name instead (mirrors the admit modal).
   ------------------------------------------------------------------- */
(function () {
    var sel = document.getElementById('erDoctor');
    var manual = document.getElementById('erDoctorManual');
    if (!sel || !manual) { return; }

    function sync() {
        var isOther = sel.value === '__OTHER__';
        manual.hidden = !isOther;
        manual.required = isOther;
        if (!isOther) { manual.value = ''; }
    }
    sel.addEventListener('change', sync);
    sync();

    if (sel.form) {
        sel.form.addEventListener('submit', function () {
            if (sel.value === '__OTHER__') { sel.disabled = true; }
        });
    }
})();

/* "Given by (nurse)": same Other-reveals-a-text-box pattern as the doctor. */
(function () {
    var sel = document.getElementById('erNurse');
    var manual = document.getElementById('erNurseManual');
    if (!sel || !manual) { return; }
    function sync() {
        var isOther = sel.value === '__OTHER__';
        manual.hidden = !isOther;
        manual.required = isOther;
        if (!isOther) { manual.value = ''; }
    }
    sel.addEventListener('change', sync);
    sync();
    if (sel.form) {
        sel.form.addEventListener('submit', function () {
            if (sel.value === '__OTHER__') { sel.disabled = true; }
        });
    }
})();
</script>
</body>
</html>
