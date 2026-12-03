<?php
/**
 * Admission invoice — A5 print view.
 *
 * The SEPARATE admission bill, in the same visual format as the consultation
 * slip (views/invoice_print_partial.php) — same bordered header box, Lora
 * serif, A5 — but ITEMISED (stay + services + totals) rather than a single
 * consultation-fee line. Browser print -> Save as PDF, like the consultation slip.
 */
require_once __DIR__ . '/config/auth.php';
require_login();
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/permissions.php';
require_once __DIR__ . '/config/billing.php';
refresh_session_permissions($pdo);

$admissionId = (int) ($_GET['id'] ?? 0);
$voidMsg = ''; $voidErr = '';

// ---------------- Void this admission bill (admin-assignable permission) ----------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'void_admission_bill') {
    if (!has_permission('FINANCIAL_VOID_BILL')) {
        http_response_code(403);
        exit('You do not have permission to void an admission bill.');
    }
    [$ok, $msg] = void_admission_bill($pdo, (int) ($_POST['adm_bill_id'] ?? 0), (int) $_SESSION['user_id'], $_POST['void_reason'] ?? '');
    if ($ok) { $voidMsg = $msg; } else { $voidErr = $msg; }
}

$stmt = $pdo->prepare("
    SELECT ab.*, a.admission_type, a.admitted_at, a.discharged_at,
           v.token_no, p.mrn, p.name AS patient_name, p.father_name, p.dob, p.phone,
           COALESCE(du.name, a.admitting_doctor_manual) AS doctor_name,
           du.specialty AS doctor_specialty, du.token_prefix
    FROM admission_bills ab
    JOIN admissions a ON a.id = ab.admission_id
    JOIN visits v ON v.id = a.visit_id
    JOIN patients p ON p.id = v.patient_id
    LEFT JOIN users du ON du.id = a.admitting_doctor_id
    WHERE ab.admission_id = ?
");
$stmt->execute([$admissionId]);
$bill = $stmt->fetch();
if (!$bill) { http_response_code(404); exit('Admission invoice not found.'); }
// A draft header raised at admit has no lines or totals yet - don't print a blank invoice.
if ($bill['status'] === 'draft') {
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>Not billed yet</title></head>'
       . '<body style="font-family:system-ui,sans-serif;text-align:center;padding:60px 20px;color:#253745;"><h2>Not billed yet</h2>'
       . '<p>This admission has not been billed. The invoice appears here once the bill is finalised at discharge.</p>'
       . '<p><a href="admission_discharge.php?id=' . (int) $admissionId . '">Go to the discharge &amp; billing page</a></p></body></html>';
    exit;
}

$items = $pdo->prepare('SELECT * FROM admission_bill_items WHERE admission_bill_id = ? ORDER BY item_kind DESC, id');
$items->execute([(int) $bill['id']]);
$items = $items->fetchAll();

// Mark printed (locks further edits) the first time it's opened after finalize.
if (!$bill['printed_at'] && $bill['status'] !== 'draft') {
    $pdo->prepare('UPDATE admission_bills SET printed_at = NOW(), printed_by_id = ? WHERE id = ?')
        ->execute([(int) $_SESSION['user_id'], (int) $bill['id']]);
}

require_once __DIR__ . '/config/brand.php';
$b = brand($bill['doctor_specialty'] ?? null);
$clinicName = $b['name'];
$clinicTagline = $b['tagline'];
$clinicEmail = $b['email'];
$clinicPhone = $b['phone'];
$clinicWebsite = $b['website'];
$logoFile = brand_logo($bill['doctor_specialty'] ?? null);

$patientNameUpper = mb_strtoupper($bill['patient_name'], 'UTF-8');
$fatherNameUpper = $bill['father_name'] ? mb_strtoupper($bill['father_name'], 'UTF-8') : '';
$dobDisplay = $bill['dob'] ? date('d/m/Y', strtotime($bill['dob'])) : '';

$total = (float) $bill['grand_total'];
$paid = (float) ($bill['paid_amount'] ?? 0);
$writeoff = (float) $bill['write_off_amount'];
require_once __DIR__ . '/config/payment_methods.php';
// Payment mode prints as a footnote beside the patient name (matching the consultation
// slip). Draft bills aren't settled yet, so no mode is shown for them.
$paymentModeNote = $bill['status'] !== 'draft'
    ? pay_method_label($bill['payment_method'])
    : '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admission Invoice - <?= htmlspecialchars($bill['invoice_number']) ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Lora:ital,wght@0,400;0,600;0,700;1,400&display=swap" rel="stylesheet">
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        html, body { width: 148mm; margin: 0; padding: 0; }
        body { font-family: 'Lora', Georgia, 'Times New Roman', serif; font-size: 9.5px; line-height: 1.3; color: #06141B; background: #fff; }
        .sheet { width: 100%; padding: 6mm 6mm 4mm; display: flex; flex-direction: column; min-height: 210mm; }

        .head-box { border: 1px solid #9BA8AB; padding: 3mm 3.5mm 1mm; display: flex; gap: 5mm; align-items: stretch; }
        .head-left, .head-right { width: 50%; display: flex; flex-direction: column; }
        .head-left > .ids, .head-right > .meta { margin-top: auto; }
        .brandline { display: flex; align-items: center; gap: 3px; }
        .clinic-logo { height: 30px; display: block; background: transparent; }
        .brandtext { display: flex; flex-direction: column; justify-content: center; height: 30px; }
        .clinic-name { font-family: Arial, Helvetica, sans-serif; font-size: 18px; font-weight: bold; letter-spacing: .2px; color: #4A5C6A; white-space: nowrap; line-height: 1; }
        .website { font-family: Arial, Helvetica, sans-serif; font-size: 8px; font-weight: bold; letter-spacing: 1.7px; color: #4A5C6A; line-height: 1; margin-top: 2px; }
        .addr { font-size: 9px; line-height: 1.35; margin-top: 5px; margin-bottom: 4px; }
        .tagline { font-family: Arial, Helvetica, sans-serif; font-size: 14px; font-weight: bold; line-height: 1.15; margin-bottom: 9px; white-space: nowrap; }
        .meta { width: 100%; border-collapse: collapse; font-size: 9px; }
        /* Fixed row height + nowrap so a long value can never grow a row taller than
           its opposite number in the ID table — keeping the two halves symmetric.
           Overlong values are shrunk (see .fit) rather than wrapped or clipped. */
        .meta td { border: 1px solid #C8C8C8; padding: 0 5px; height: 18px; vertical-align: middle; white-space: nowrap; overflow: hidden; }
        .meta td.k { background: #F4F4F4; font-weight: bold; color: #06141B; width: 40%; }
        .meta td.v { font-weight: bold; }
        /* Payment mode as a light note centred in the footnote row (matches the
           consultation slip's foot). */
        .pay-note { font-weight: normal; color: #4A5C6A; white-space: nowrap; text-align: center; }
        .clinic-contact { margin-top: 0; margin-bottom: 4px; }
        .ids { width: 100%; border-collapse: collapse; font-size: 9px; }
        .ids td { border: 1px solid #C8C8C8; padding: 0 5px; height: 18px; vertical-align: middle; white-space: nowrap; overflow: hidden; }
        .ids td.k { background: #F4F4F4; font-weight: bold; width: 42%; }
        .ids td.v { font-weight: bold; }
        /* A value too long for its cell is scaled down in place: the cell keeps its
           width and height, only the text shrinks so the whole sheet stays symmetric.
           The wrapper shrink-wraps its text; JS drops its font-size until it fits. */
        .fit { display: inline-block; max-width: 100%; }

        .doc-title { text-align: center; font-weight: bold; font-size: 11px; letter-spacing: 1px; margin: 3mm 0 1mm; }
        .items { width: 100%; border-collapse: collapse; font-size: 9.5px; margin-top: 0; }
        .items th, .items td { border: 1px solid #C8C8C8; padding: 4px 6px; }
        .items th { background: #F4F4F4; font-weight: bold; text-align: center; }
        .items .desc { text-align: left; }
        .items .num { text-align: right; white-space: nowrap; }
        .items .kind { color: #06141B; font-size: 8px; }
        .totals { width: 55%; margin-left: auto; border-collapse: collapse; font-size: 10px; margin-top: -1px; }
        .totals td { border: 1px solid #C8C8C8; padding: 4px 6px; }
        .totals td.k { background: #F4F4F4; font-weight: bold; }
        .totals td.v { text-align: right; font-weight: bold; white-space: nowrap; }
        .totals tr.grand td { font-size: 11px; }
        .paystat { margin-top: 3mm; font-size: 9.5px; }
        .paystat b { font-weight: bold; }
        .quote { text-align: center; font-size: 9.5px; font-style: italic; margin-top: auto; padding-top: 5mm; }
        .foot { display: flex; justify-content: space-between; gap: 10px; border-top: 1px solid #9BA8AB; margin-top: 1.5mm; padding-top: 2px; font-size: 7.5px; }

        @media print {
            html, body { width: 148mm; height: 210mm; }
            .sheet { min-height: 210mm; padding: 6mm 6mm 4mm; }
            * { -webkit-print-color-adjust: exact !important; print-color-adjust: exact !important; }
            @page { size: A5; margin: 0; }
            .no-print { display: none !important; }
        }
        .admin-bar { max-width: 148mm; margin: 10px auto 0; padding: 10px 14px; border-radius: 8px; font-size: 13px; }
        .admin-bar.ok { background: #D2F0D9; color: #17602A; }
        .admin-bar.err { background: #F9D9D6; color: #A9111B; }
        .admin-bar.tools { background: #F1F5F9; color: #0A47C2; display: flex; align-items: center; justify-content: space-between; gap: 12px; }
        .void-badge { display: inline-block; font-size: 11px; font-weight: 700; color: #A9111B; background: #F9D9D6; padding: 2px 8px; border-radius: 6px; }
        .btn-void { background: #A9111B; color: #fff; border: 0; border-radius: 6px; padding: 6px 12px; font-size: 12px; font-weight: 600; cursor: pointer; }
    </style>
</head>
<body>
    <?php if ($voidMsg): ?><div class="admin-bar ok no-print"><?= htmlspecialchars($voidMsg) ?></div><?php endif; ?>
    <?php if ($voidErr): ?><div class="admin-bar err no-print"><?= htmlspecialchars($voidErr) ?></div><?php endif; ?>
    <?php if (has_permission('FINANCIAL_VOID_BILL')): ?>
        <div class="admin-bar tools no-print">
            <?php if (!empty($bill['voided_at'])): ?>
                <span><span class="void-badge">VOID</span> This admission bill was voided and is excluded from all totals.</span>
            <?php else: ?>
                <span>Admin: void this admission bill (e.g. a duplicate). It stays on record but drops out of every calculation.</span>
                <form method="POST" action="admission_invoice.php?id=<?= (int) $admissionId ?>" onsubmit="var r=prompt('Void admission bill <?= htmlspecialchars($bill['invoice_number'], ENT_QUOTES) ?>? It will be removed from all totals (a write-off, if any, is reversed too).\n\nReason for voiding:'); if(!r){return false;} this.void_reason.value=r; return true;">
                    <input type="hidden" name="action" value="void_admission_bill">
                    <input type="hidden" name="adm_bill_id" value="<?= (int) $bill['id'] ?>">
                    <input type="hidden" name="void_reason" value="">
                    <button type="submit" class="btn-void">Void this admission bill</button>
                </form>
            <?php endif; ?>
        </div>
    <?php endif; ?>
    <div class="sheet">
        <div class="head-box">
            <div class="head-left">
                <div class="brandline">
                    <img class="clinic-logo" src="assets/images/<?= htmlspecialchars($logoFile) ?>" alt="">
                    <span class="brandtext">
                        <span class="clinic-name"><?= $clinicName ?></span>
                        <span class="website"><?= $clinicWebsite ?></span>
                    </span>
                </div>
                <div class="addr"><b><?= htmlspecialchars($b['address_lead']) ?></b> <?= htmlspecialchars($b['address_line1']) ?><br><?= htmlspecialchars($b['address_line2']) ?></div>
                <table class="ids">
                    <tr><td class="k">MR #</td><td class="v"><?= htmlspecialchars($bill['mrn']) ?></td></tr>
                    <tr><td class="k">Invoice #</td><td class="v"><?= htmlspecialchars($bill['invoice_number']) ?></td></tr>
                    <tr><td class="k">Admitted</td><td class="v"><?= date('d/m/Y H:i', strtotime($bill['admitted_at'])) ?></td></tr>
                    <tr><td class="k">Discharged</td><td class="v"><?= $bill['discharged_at'] ? date('d/m/Y H:i', strtotime($bill['discharged_at'])) : '—' ?></td></tr>
                    <tr><td class="k">Doctor</td><td class="v"><span class="fit"><?= htmlspecialchars($bill['doctor_name'] ? mb_strtoupper($bill['doctor_name'], 'UTF-8') : '—') ?></span></td></tr>
                </table>
            </div>
            <div class="head-right">
                <div class="tagline"><?= $clinicTagline ?></div>
                <div class="addr clinic-contact"><b>Email:</b> <?= $clinicEmail ?><br><b>Phone:</b> <?= $clinicPhone ?></div>
                <table class="meta">
                    <tr><td class="k">Name:</td><td class="v"><span class="fit"><?= htmlspecialchars($patientNameUpper) ?></span></td></tr>
                    <tr><td class="k">S/D/W Of:</td><td class="v"><span class="fit"><?= htmlspecialchars($fatherNameUpper) ?></span></td></tr>
                    <tr><td class="k">DOB:</td><td><?= $dobDisplay ?></td></tr>
                    <tr><td class="k">Phone:</td><td><?= htmlspecialchars($bill['phone']) ?></td></tr>
                    <tr><td class="k">Type</td><td class="v"><?= htmlspecialchars($bill['admission_type']) ?></td></tr>
                </table>
            </div>
        </div>

        <div class="doc-title">ADMISSION INVOICE</div>

        <table class="items">
            <thead>
                <tr><th class="desc">Description</th><th>Qty</th><th>Rate</th><th>Amount</th></tr>
            </thead>
            <tbody>
                <?php foreach ($items as $it): ?>
                <tr>
                    <td class="desc"><?= htmlspecialchars($it['description']) ?> <span class="kind"><?= $it['item_kind'] === 'STAY' ? '' : '' ?></span></td>
                    <td class="num"><?= htmlspecialchars((string) (float) $it['quantity']) ?></td>
                    <td class="num"><?= number_format((float) $it['unit_rate'], 0) ?></td>
                    <td class="num"><?= number_format((float) $it['amount'], 0) ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>

        <table class="totals">
            <?php
            $catDiscount = (float) ($bill['discount_amount'] ?? 0);
            $manualDiscount = (float) ($bill['manual_discount_amount'] ?? 0);
            // Gross = grand total undoing whichever discount is in force.
            /* Generic "Courtesy Discount" only — the category name never prints (confirmed). */
            if ($manualDiscount > 0): // manual REPLACES category
                $gross = round($total + $manualDiscount, 0);
            ?>
            <tr><td class="k">Subtotal</td><td class="v">Rs <?= number_format($gross, 0) ?></td></tr>
            <tr><td class="k">Courtesy Discount</td><td class="v">&minus; Rs <?= number_format($manualDiscount, 0) ?></td></tr>
            <?php elseif ($catDiscount > 0): ?>
            <tr><td class="k">Before discount</td><td class="v">Rs <?= number_format($total + $catDiscount, 0) ?></td></tr>
            <tr><td class="k">Courtesy Discount</td><td class="v">&minus; Rs <?= number_format($catDiscount, 0) ?></td></tr>
            <?php endif; ?>
            <tr class="grand"><td class="k">Total</td><td class="v">Rs <?= number_format($total, 0) ?></td></tr>
            <?php if ($bill['status'] !== 'draft'): ?>
            <tr><td class="k">Paid</td><td class="v">Rs <?= number_format($paid, 0) ?></td></tr>
            <?php if ($writeoff > 0): ?><tr><td class="k">Written off</td><td class="v">Rs <?= number_format($writeoff, 0) ?></td></tr><?php endif; ?>
            <?php endif; ?>
        </table>

        <div class="paystat">
            <?php if ($bill['status'] === 'paid'): ?>
                <b>Status:</b> PAID<?= $writeoff > 0 ? ' (balance written off)' : '' ?> &middot; <?= $bill['paid_at'] ? date('d/m/Y H:i', strtotime($bill['paid_at'])) : '' ?>
            <?php elseif ($bill['status'] === 'finalized'): ?>
                <b>Status:</b> PARTIAL — balance pending approval
            <?php else: ?>
                <b>Status:</b> DRAFT
            <?php endif; ?>
        </div>

        <div class="quote">Get well soon.</div>
        <div class="foot">
            <span>Printed <?= date('Y-m-d H:i') ?></span>
            <?php if ($paymentModeNote !== ''): ?><span class="pay-note">Paid: <?= htmlspecialchars($paymentModeNote) ?></span><?php endif; ?>
            <span><?= htmlspecialchars($clinicName) ?></span>
        </div>
    </div>
    <script>
        // Long values (name, father's name, doctor) keep their cell's fixed width and
        // height — only their font shrinks until the text fits on one line, so the two
        // header halves stay symmetric. Runs before printing so the PDF captures it.
        function fitCells() {
            document.querySelectorAll('.fit').forEach(function (el) {
                var size = 9; // matches .meta/.ids base font-size (px)
                el.style.fontSize = size + 'px';
                // Shrink while the text is wider than its cell; floor at 6px so it
                // never becomes illegible.
                while (el.scrollWidth > el.parentElement.clientWidth && size > 6) {
                    size -= 0.5;
                    el.style.fontSize = size + 'px';
                }
            });
        }
        window.onload = function () { fitCells(); window.print(); };
    </script>
</body>
</html>
