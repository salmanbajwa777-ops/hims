<?php
// Shared billing helpers, used by checkout.php (manual checkout) and patients.php
// (auto-create a bill the moment a visit is registered).

// Invoice number: sequence + YY + MM as one continuous run of digits, e.g. 1202607
// is the 12th invoice of July 2026. Same encoding as the MRN (see patients.php).
// The sequence restarts at 1 each month; year and month are carried in the number
// itself, so the pair (yr, mo) is what makes it unique, not the sequence alone.
//
// Race-safe under concurrent registrations via the atomic-upsert + LAST_INSERT_ID()
// pattern used for MRNs and queue tokens. rowCount() distinguishes the two branches:
// MySQL reports 1 affected row for a fresh INSERT and 2 for the ON DUPLICATE KEY
// update path, so the first invoice of a month correctly gets sequence 1.

require_once __DIR__ . '/permissions.php';   // audit_log(), has_permission()
function generate_invoice_number(PDO $pdo): string {
    $year = (int) date('Y');
    $month = (int) date('n');

    $stmt = $pdo->prepare('
        INSERT INTO invoice_counters (yr, mo, next_seq)
        VALUES (?, ?, 2)
        ON DUPLICATE KEY UPDATE next_seq = LAST_INSERT_ID(next_seq) + 1
    ');
    $stmt->execute([$year, $month]);
    $seq = $stmt->rowCount() === 1 ? 1 : (int) $pdo->lastInsertId();

    return $seq
        . substr((string) $year, 2, 2)
        . str_pad((string) $month, 2, '0', STR_PAD_LEFT);
}

// Invoices carry no tax: the net total is simply the sum of the line items. The
// sales_tax_* / consolidation_* columns are retained (written as zero) so historical
// bills keep their shape and the schema needn't change.
function recalc_bill_totals(PDO $pdo, int $billId): void {
    $stmt = $pdo->prepare('SELECT COALESCE(SUM(amount), 0) AS subtotal FROM bill_items WHERE bill_id = ?');
    $stmt->execute([$billId]);
    $subtotal = (float) $stmt->fetch()['subtotal'];

    $pdo->prepare('
        UPDATE bills
        SET subtotal = ?, sales_tax_percent = 0, sales_tax_amount = 0,
            consolidation_rate_percent = 0, consolidation_amount = 0, grand_total = ?
        WHERE id = ?
    ')->execute([$subtotal, $subtotal, $billId]);
}

// Yearly refund voucher number, e.g. "RF-2026-0021". Separate series from invoice
// numbers (confirmed), race-safe via the same atomic-upsert + LAST_INSERT_ID()
// pattern used for invoice numbers and queue tokens.
function generate_refund_number(PDO $pdo): string {
    $year = (int) date('Y');

    // Deterministic next number: take the greater of (a) the stored counter and
    // (b) the highest RF-YYYY-#### actually in `refunds`, then +1. Deriving from
    // the real max makes this immune to sequence drift — a re-import/reset that
    // leaves refund_sequences behind the rows on record can no longer cause a
    // duplicate refund_number (the failure seen live 2026-07-24). We do NOT rely
    // on LAST_INSERT_ID() here: on an ON DUPLICATE KEY *update* its return value
    // is unreliable across setups, which was re-issuing RF-2026-0001. Callers run
    // this inside the refund transaction under the bill-row FOR UPDATE lock, so
    // two concurrent refunds are already serialized on that lock.
    $stmt = $pdo->prepare("
        SELECT GREATEST(
            COALESCE((SELECT last_sequence FROM refund_sequences WHERE sequence_year = :y), 0),
            COALESCE((SELECT MAX(CAST(SUBSTRING_INDEX(refund_number, '-', -1) AS UNSIGNED))
                      FROM refunds WHERE refund_number LIKE :pfx), 0)
        ) + 1
    ");
    $stmt->execute([':y' => $year, ':pfx' => 'RF-' . $year . '-%']);
    $seq = (int) $stmt->fetchColumn();
    if ($seq < 1) {
        $seq = 1;
    }

    // Persist the new high-water mark so the counter tracks reality.
    $pdo->prepare('
        INSERT INTO refund_sequences (sequence_year, last_sequence)
        VALUES (?, ?)
        ON DUPLICATE KEY UPDATE last_sequence = GREATEST(last_sequence, VALUES(last_sequence))
    ')->execute([$year, $seq]);

    return 'RF-' . $year . '-' . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
}

// How much of a bill has already been refunded (voided refunds don't count).
function refunded_total(PDO $pdo, int $billId): float {
    $stmt = $pdo->prepare('SELECT COALESCE(SUM(amount), 0) AS t FROM refunds WHERE bill_id = ? AND voided_at IS NULL');
    $stmt->execute([$billId]);
    return (float) $stmt->fetch()['t'];
}

// Creates the bill for a freshly registered visit, seeded with the consultation
// fee line, and SETTLES it in the same transaction. Must be called inside an open
// transaction; returns the new bill id.
//
// Registration IS the point of sale: reception collects the fee (or the visit is a
// free follow-up) before the slip prints, so the bill is born settled rather than
// left 'draft' for a separate checkout step. Two settled outcomes:
//   - non-zero net fee  -> status 'paid',   paid_amount = net fee, cash tally counts it.
//   - zero net fee      -> status 'waived',  paid_amount = 0, EXCLUDED from cash counts
//                          (free follow-up / 100% discount — still tokened & queued).
// The caller must already have run require_day_open(): once a shift is closed no new
// paid bill may land on the signed tally.
function create_bill_for_visit(
    PDO $pdo,
    int $visitId,
    string $consultLabel,
    float $fee,
    float $discountPct,
    int $userId,
    ?string $visitPaymentMode = null,
    ?float $netFee = null   // exact price when the caller already has it (typed category prices)
): int {
    $invoiceNumber = generate_invoice_number($pdo);

    // Reception picks CASH/DIGITAL at registration; this IS the confirmed method — the
    // bill is settled here, not later. A free visit keeps a mode for the record even
    // though no money moved.
    $paymentMethod = $visitPaymentMode === 'CASH' ? 'cash' : ($visitPaymentMode === 'DIGITAL' ? 'card' : null);

    // A 2-decimal percentage can't carry every rupee price on every fee, so a
    // caller-supplied price wins over re-deriving it from the percentage.
    $consultFee = $netFee !== null ? round($netFee, 2) : round($fee * (1 - ($discountPct / 100)), 2);
    // A zero net fee is a waived (free) visit — settled but off the cash tally.
    $status = $consultFee > 0 ? 'paid' : 'waived';

    // paid_by_id owns the money on the collector's shift tally. Fall back to the
    // pre-per-user-closings insert if that column isn't present yet, so registration
    // never breaks mid-deploy (same pattern as checkout.php record_payment).
    try {
        $pdo->prepare('
            INSERT INTO bills (invoice_number, visit_id, sales_tax_percent, consolidation_rate_percent, payment_method, status, paid_amount, paid_at, paid_by_id, created_by_id)
            VALUES (?, ?, 0, 0, ?, ?, ?, NOW(), ?, ?)
        ')->execute([$invoiceNumber, $visitId, $paymentMethod, $status, $consultFee, $userId, $userId]);
    } catch (PDOException $e) {
        $pdo->prepare('
            INSERT INTO bills (invoice_number, visit_id, sales_tax_percent, consolidation_rate_percent, payment_method, status, paid_amount, paid_at, created_by_id)
            VALUES (?, ?, 0, 0, ?, ?, ?, NOW(), ?)
        ')->execute([$invoiceNumber, $visitId, $paymentMethod, $status, $consultFee, $userId]);
    }
    $billId = (int) $pdo->lastInsertId();

    $pdo->prepare('
        INSERT INTO bill_items (bill_id, description, quantity, unit_rate, amount)
        VALUES (?, ?, 1, ?, ?)
    ')->execute([$billId, $consultLabel, $consultFee, $consultFee]);

    recalc_bill_totals($pdo, $billId);

    return $billId;
}

// ============================================================================
// Admission billing (Phase 1). The admission invoice is a SEPARATE document
// from the consultation bill — its own tables (admission_bills /
// admission_bill_items) and its own number series ("A" prefix). A doctor
// advising admission after the paid OPD consultation raises a new, distinct
// bill; the consultation `bills` table is never touched here.
// ============================================================================

// Admission invoice number: "A" + sequence + YY + MM, e.g. A1202607 is the 12th
// admission invoice of July 2026. Same monthly-reset + atomic-upsert pattern as
// generate_invoice_number(), but a separate counter table so the two series
// never collide.
function generate_admission_invoice_number(PDO $pdo): string {
    $year = (int) date('Y');
    $month = (int) date('n');
    $yymm = substr((string) $year, 2, 2) . str_pad((string) $month, 2, '0', STR_PAD_LEFT);

    // Don't trust the counter alone: LAST_INSERT_ID() on an ON DUPLICATE KEY
    // *update* is unreliable across setups (this re-issued duplicate numbers for
    // EXP-/RF- series after a restore or re-run migration). Take GREATEST of the
    // stored counter and the real max already in admission_bills for this month,
    // then persist. The stored number is "A{seq}{YY}{MM}" so the sequence is the
    // middle: strip the leading "A" and the trailing 4 chars (YYMM).
    $stmt = $pdo->prepare("
        SELECT GREATEST(
            COALESCE((SELECT next_seq - 1 FROM admission_invoice_counters WHERE yr = :y AND mo = :m), 0),
            COALESCE((SELECT MAX(CAST(SUBSTRING(invoice_number, 2, CHAR_LENGTH(invoice_number) - 5) AS UNSIGNED))
                      FROM admission_bills WHERE invoice_number LIKE :pfx), 0)
        ) + 1
    ");
    $stmt->execute([':y' => $year, ':m' => $month, ':pfx' => 'A%' . $yymm]);
    $seq = (int) $stmt->fetchColumn();
    if ($seq < 1) {
        $seq = 1;
    }

    // Persist the high-water mark. next_seq is "the next number to hand out", so
    // store seq + 1.
    $pdo->prepare('
        INSERT INTO admission_invoice_counters (yr, mo, next_seq)
        VALUES (?, ?, ?)
        ON DUPLICATE KEY UPDATE next_seq = GREATEST(next_seq, VALUES(next_seq))
    ')->execute([$year, $month, $seq + 1]);

    return 'A' . $seq . $yymm;
}

// ER walk-in service invoice number: "E" + sequence + YY + MM (e.g. E1202607 is
// the 12th ER bill of July 2026). Same GREATEST-of-(counter, real max) pattern as
// the admission series so it survives DB re-imports, with its own counter table so
// the "E" series never collides with the consult / "A" / IPD numbers.
function generate_er_invoice_number(PDO $pdo): string {
    $year = (int) date('Y');
    $month = (int) date('n');
    $yymm = substr((string) $year, 2, 2) . str_pad((string) $month, 2, '0', STR_PAD_LEFT);

    $stmt = $pdo->prepare("
        SELECT GREATEST(
            COALESCE((SELECT next_seq - 1 FROM er_invoice_counters WHERE yr = :y AND mo = :m), 0),
            COALESCE((SELECT MAX(CAST(SUBSTRING(invoice_number, 2, CHAR_LENGTH(invoice_number) - 5) AS UNSIGNED))
                      FROM er_bills WHERE invoice_number LIKE :pfx), 0)
        ) + 1
    ");
    $stmt->execute([':y' => $year, ':m' => $month, ':pfx' => 'E%' . $yymm]);
    $seq = (int) $stmt->fetchColumn();
    if ($seq < 1) {
        $seq = 1;
    }

    $pdo->prepare('
        INSERT INTO er_invoice_counters (yr, mo, next_seq)
        VALUES (?, ?, ?)
        ON DUPLICATE KEY UPDATE next_seq = GREATEST(next_seq, VALUES(next_seq))
    ')->execute([$year, $month, $seq + 1]);

    return 'E' . $seq . $yymm;
}

// "P" series for procedure bills (sql/add_procedure_bills.sql). Same
// GREATEST(stored counter, real max) guard as the A/E series — see the comment
// on generate_admission_invoice_number() for why the counter alone isn't
// trusted. Stored as "P{seq}{YY}{MM}", so the sequence is the middle: strip the
// leading "P" and the trailing 4 chars.
function generate_procedure_invoice_number(PDO $pdo): string {
    $year = (int) date('Y');
    $month = (int) date('n');
    $yymm = substr((string) $year, 2, 2) . str_pad((string) $month, 2, '0', STR_PAD_LEFT);

    $stmt = $pdo->prepare("
        SELECT GREATEST(
            COALESCE((SELECT next_seq - 1 FROM procedure_invoice_counters WHERE yr = :y AND mo = :m), 0),
            COALESCE((SELECT MAX(CAST(SUBSTRING(invoice_number, 2, CHAR_LENGTH(invoice_number) - 5) AS UNSIGNED))
                      FROM procedure_bills WHERE invoice_number LIKE :pfx), 0)
        ) + 1
    ");
    $stmt->execute([':y' => $year, ':m' => $month, ':pfx' => 'P%' . $yymm]);
    $seq = (int) $stmt->fetchColumn();
    if ($seq < 1) {
        $seq = 1;
    }

    $pdo->prepare('
        INSERT INTO procedure_invoice_counters (yr, mo, next_seq)
        VALUES (?, ?, ?)
        ON DUPLICATE KEY UPDATE next_seq = GREATEST(next_seq, VALUES(next_seq))
    ')->execute([$year, $month, $seq + 1]);

    return 'P' . $seq . $yymm;
}

// What a doctor earned from PROCEDURES in a date range, split tax-first.
//
// Procedures differ from consultations: the share is per-PROCEDURE, not one
// rate per doctor, so this cannot go through doctor_split() on an aggregate.
// Each line carries its own snapshot (doctor_share_pct / has_tax /
// tax_percent), so the split is summed line-by-line in SQL via
// doctor_split_sql() over the ITEM columns.
//
// Cash basis keyed off pb.paid_at, matching every other money figure. Voided
// bills are excluded. $from / $toExcl are 'Y-m-d' bounds, upper exclusive.
//
// Returns ['gross','tax','doctor','clinic','bills','live'] — 'live' is false
// when the tables don't exist yet (migration not run), which lets callers show
// "not billed yet" instead of a misleading zero.
function doctor_procedure_earnings(PDO $pdo, int $doctorId, string $from, string $toExcl): array {
    $zero = ['gross' => 0.0, 'disposables' => 0.0, 'tax' => 0.0, 'doctor' => 0.0,
             'clinic' => 0.0, 'clinic_net' => 0.0, 'bills' => 0, 'live' => false];
    if ($doctorId <= 0) {
        return $zero;
    }

    // Disposables are a clinic cost taken off the top (see doctor_split()). The
    // column arrived after the tables did, so fall back to the literal '0' when
    // add_procedure_disposables.sql hasn't been run — with 0 the arithmetic is
    // identical to the pre-disposables rule and nothing fatals.
    $dispCol = procedure_disposables_column($pdo) ? 'i.disposables_cost' : '0';

    $args   = ['i.amount', 'i.doctor_share_pct', 'i.has_tax', 'i.tax_percent'];
    $doc    = doctor_split_sql(...[...$args, 'doctor',      $dispCol]);
    $tax    = doctor_split_sql(...[...$args, 'tax',         $dispCol]);
    $clinic = doctor_split_sql(...[...$args, 'clinic',      $dispCol]);
    $cnet   = doctor_split_sql(...[...$args, 'clinic_net',  $dispCol]);
    $disp   = doctor_split_sql(...[...$args, 'disposables', $dispCol]);

    try {
        $q = $pdo->prepare("
            SELECT COUNT(DISTINCT pb.id)         AS bills,
                   COALESCE(SUM(i.amount), 0)    AS gross,
                   COALESCE(SUM($disp), 0)       AS disposables,
                   COALESCE(SUM($tax), 0)        AS tax,
                   COALESCE(SUM($doc), 0)        AS doctor,
                   COALESCE(SUM($clinic), 0)     AS clinic,
                   COALESCE(SUM($cnet), 0)       AS clinic_net
            FROM procedure_bill_items i
            JOIN procedure_bills pb ON pb.id = i.procedure_bill_id
            WHERE pb.doctor_id = ?
              AND pb.status = 'paid'
              AND pb.voided_at IS NULL
              AND pb.paid_at >= ? AND pb.paid_at < ?
        ");
        $q->execute([$doctorId, $from, $toExcl]);
        $r = $q->fetch();
    } catch (PDOException $e) {
        // Tables absent = migration not run. Not an error worth failing a whole
        // statement page over.
        return $zero;
    }

    return [
        'gross'       => (float) ($r['gross'] ?? 0),
        'disposables' => (float) ($r['disposables'] ?? 0),
        'tax'         => (float) ($r['tax'] ?? 0),
        'doctor'      => (float) ($r['doctor'] ?? 0),
        'clinic'      => (float) ($r['clinic'] ?? 0),
        'clinic_net'  => (float) ($r['clinic_net'] ?? 0),
        'bills'       => (int) ($r['bills'] ?? 0),
        'live'        => true,
    ];
}

// Is procedure_bill_items.disposables_cost present (add_procedure_disposables.sql)?
// Money code asks this; it must NOT be conflated with the procedure_master flag,
// because a half-applied migration would then make the split silently fall back
// to 0 on a database that does have the cost column. Each column is checked on
// its own table.
//
// Cached per request: asked once per split expression, and the answer cannot
// change mid-request. Lets the earnings/report SQL degrade to a literal 0
// instead of erroring on an un-migrated database.
function procedure_disposables_column(PDO $pdo): bool {
    static $has = null;
    if ($has !== null) {
        return $has;
    }
    try {
        $pdo->query('SELECT disposables_cost FROM procedure_bill_items LIMIT 1')->fetchAll();
        $has = true;
    } catch (PDOException $e) {
        $has = false;
    }
    return $has;
}

// Is procedure_master.has_disposables present? The admin's per-procedure flag,
// checked separately from the cost column above — UI code asks this one.
function procedure_disposables_flag(PDO $pdo): bool {
    static $has = null;
    if ($has !== null) {
        return $has;
    }
    try {
        $pdo->query('SELECT has_disposables FROM procedure_master LIMIT 1')->fetchAll();
        $has = true;
    } catch (PDOException $e) {
        $has = false;
    }
    return $has;
}

// Billed stay-hours from a raw minute count.
//   0–44 completed minutes  -> 0.5 hour (flat half hour)
//   45 minutes and above    -> round DOWN to the previous quarter-hour
// e.g. 44->0.5, 45->0.75, 60->1.0, 100->1.5, 106->1.75.
function admission_billed_hours(int $minutes): float {
    if ($minutes < 45) {
        return 0.5;
    }
    return floor($minutes / 15) / 4;
}

// Recompute an admission bill's subtotal/grand_total from its line items.
// No tax (same policy as consultation invoices).
function recalc_admission_bill_totals(PDO $pdo, int $admissionBillId): void {
    // subtotal = sum of line amounts. Lines are stored NET of the automatic
    // category discount, so subtotal is already the category-discounted total.
    $stmt = $pdo->prepare('SELECT COALESCE(SUM(amount), 0) AS subtotal FROM admission_bill_items WHERE admission_bill_id = ?');
    $stmt->execute([$admissionBillId]);
    $subtotal = (float) $stmt->fetch()['subtotal'];

    // A manual discharge discount REPLACES the category discount for the grand
    // total: restore the gross (subtotal + the category discount already baked
    // into the lines) and subtract the manual amount instead. With no manual
    // discount, grand_total = subtotal (category discount stays applied) — the
    // original behaviour, untouched.
    $b = $pdo->prepare('SELECT discount_amount, manual_discount_amount FROM admission_bills WHERE id = ?');
    $b->execute([$admissionBillId]);
    $row = $b->fetch() ?: ['discount_amount' => 0, 'manual_discount_amount' => 0];
    $categoryDiscount = (float) ($row['discount_amount'] ?? 0);
    $manual = (float) ($row['manual_discount_amount'] ?? 0);

    if ($manual > 0) {
        $gross = round($subtotal + $categoryDiscount, 2);      // undo the category discount
        $grand = max(0, round($gross - $manual, 2));
    } else {
        $grand = $subtotal;
    }

    $pdo->prepare('
        UPDATE admission_bills SET subtotal = ?, grand_total = ? WHERE id = ?
    ')->execute([$subtotal, $grand, $admissionBillId]);
}

// The billed charge for one logged service, from its charge type.
//   FLAT / PER_UNIT -> unit_charge * quantity
//   HOURLY          -> unit_charge * (duration_minutes / 60)   [bed rounding is
//                      NOT applied to services — only to stay-hours]
function admission_service_charge(string $chargeType, float $unitCharge, int $quantity, ?int $durationMinutes): float {
    if ($chargeType === 'HOURLY') {
        $hours = ($durationMinutes ?? 0) / 60;
        return round($unitCharge * $hours, 2);
    }
    return round($unitCharge * max(1, $quantity), 2);
}

// ============================================================================
// Patient discount categories (Family & Friends / Charity / Loyalty).
// Admin assigns a category to a patient; every future invoice auto-discounts
// at the category's rates — separate percentages for consultation, ER services
// and procedures. Rates are snapshotted at billing time; the printed slip stays
// generic ("Discount"), the category is internal-only for month-end reporting.
// ============================================================================

// The patient's active discount category, or null. Inactive categories are
// treated as unassigned (admin can pause a category without touching patients).
function patient_discount_category(PDO $pdo, int $patientId): ?array {
    $stmt = $pdo->prepare('
        SELECT dc.id, dc.name, dc.consultation_pct, dc.er_services_pct, dc.room_stay_pct, dc.procedures_pct
        FROM patients p
        JOIN discount_categories dc ON dc.id = p.discount_category_id AND dc.is_active = 1
        WHERE p.id = ?
    ');
    $stmt->execute([$patientId]);
    $cat = $stmt->fetch();
    return $cat ?: null;
}

// Stack the category percentage ON TOP of an already-discounted price
// (confirmed rule: revisit engine first, category second — they compound).
// e.g. 50% revisit + 20% category → 100 − 50×0.80 paid = 60% total discount.
// Capped at 100 so a free follow-up stays exactly free.
function stack_discount_pct(float $basePct, float $categoryPct): float {
    $paid = (100 - $basePct) * (100 - $categoryPct) / 100;
    return round(min(100, max(0, 100 - $paid)), 2);
}

// ============================================================================
// Revisit billing (Phase 2). OPD consultation follow-ups only. Window is per
// patient + doctor + consultation type, measured from the last FULL-paid
// consultation. Only FULL payments move the window; free/50%/75% visits don't.
// Applies only to consult-types the admin flagged is_revisit_eligible.
// ============================================================================

// Follow-up pricing policy — admin-editable (Follow-up Pricing page). Falls back to
// the original hard-coded values when the revisit_policy table hasn't been created
// yet, so code can ship before the migration without changing any price.
function revisit_policy(PDO $pdo): array {
    static $cache = null;
    if ($cache !== null) { return $cache; }
    $cache = ['free_days' => 5, 'max_days' => 15, 'first_discount_pct' => 100.0,
              'repeat_discount_pct' => 50.0, 'late_discount_pct' => 25.0, 'cross_discount_pct' => 50.0];
    try {
        $row = $pdo->query('SELECT free_days, max_days, first_discount_pct, repeat_discount_pct, late_discount_pct, cross_discount_pct FROM revisit_policy WHERE id = 1')->fetch();
        if ($row) {
            foreach ($cache as $k => $_) { $cache[$k] = is_float($cache[$k]) ? (float) $row[$k] : (int) $row[$k]; }
        }
    } catch (Throwable $e) { /* table not migrated yet — defaults stand */ }
    return $cache;
}

// "Pay X%" wording used on quotes/slips: a 25% discount reads "75% follow-up".
function revisit_pay_label(float $discountPct): string {
    if ($discountPct >= 100) { return 'Free follow-up'; }
    return rtrim(rtrim(number_format(100 - $discountPct, 2, '.', ''), '0'), '.') . '% follow-up';
}

// The CROSS_DOCTOR_HALF fee type exists only after sql/add_revisit_policy.sql ran.
// Widening an ENUM needs a guard: a value the column lacks stores '' silently, so
// until the column lists it we fall back to HALF_FOLLOWUP (same money, no split).
function revisit_has_cross_type(PDO $pdo): bool {
    static $has = null;
    if ($has !== null) { return $has; }
    $has = false;
    try {
        // SHOW COLUMNS needs no grant on information_schema (some host users are denied it).
        $row = $pdo->query("SHOW COLUMNS FROM visits LIKE 'consultation_fee_type'")->fetch();
        $has = $row && stripos((string) ($row['Type'] ?? ''), 'CROSS_DOCTOR_HALF') !== false;
    } catch (Throwable $e) {
        try {
            $st = $pdo->prepare("SELECT column_type FROM information_schema.columns
                                 WHERE table_schema = DATABASE() AND table_name = 'visits' AND column_name = 'consultation_fee_type'");
            $st->execute();
            $has = stripos((string) $st->fetchColumn(), 'CROSS_DOCTOR_HALF') !== false;
        } catch (Throwable $e2) { $has = false; }
    }
    return $has;
}

// Cross-doctor rule: a patient who paid FULL to doctor A and, while A's free
// follow-up window (<= 5 days) is still open, consults a DIFFERENT doctor B pays
// 50% of B's list fee. NO other discount stacks on it (callers skip the patient
// category discount — see the 'cross_doctor' flag). Only an eligible consult type
// on A's side opens the window, and a voided bill never does. Returns null when
// the rule doesn't apply, so the caller falls back to the FULL quote.
function cross_doctor_half_fee(PDO $pdo, int $patientId, int $doctorId, float $fullFee): ?array {
    $pol = revisit_policy($pdo);
    $since = date('Y-m-d', strtotime('-' . $pol['free_days'] . ' days'));
    $st = $pdo->prepare("
        SELECT v.id, v.visit_date
        FROM visits v
        JOIN doctor_consult_types dct ON dct.id = v.doctor_consult_type_id AND dct.is_revisit_eligible = 1
        JOIN bills b ON b.visit_id = v.id
        WHERE v.patient_id = ? AND v.doctor_id <> ?
          AND v.consultation_fee_type = 'FULL'
          AND v.visit_date >= ? AND v.visit_date <= ?
          AND b.id IS NOT NULL AND b.voided_at IS NULL   -- IPD/short-stay shell visits carry no bill
        ORDER BY v.visit_date DESC, v.id DESC
        LIMIT 1
    ");
    $st->execute([$patientId, $doctorId, $since, date('Y-m-d')]);
    $other = $st->fetch();
    if (!$other) { return null; }
    $days = (int) (new DateTime($other['visit_date']))->diff(new DateTime(date('Y-m-d')))->days;
    $disc = $pol['cross_discount_pct'];
    return [
        'fee' => round($fullFee * (1 - $disc / 100), 2), 'discount_pct' => $disc,
        'fee_type' => revisit_has_cross_type($pdo) ? 'CROSS_DOCTOR_HALF' : 'HALF_FOLLOWUP',
        'reason' => 'Seen by another doctor ' . $days . ' day(s) ago — ' . revisit_pay_label($disc) . ' of this doctor\'s fee, no other discounts',
        'anchor_visit_id' => (int) $other['id'], 'days_since' => $days,
        'label' => 'Seen by another doctor — ' . revisit_pay_label($disc), 'cross_doctor' => true,
    ];
}

// Returns the proposed fee for a (possibly returning) consultation:
//   ['fee', 'discount_pct', 'fee_type', 'reason', 'anchor_visit_id', 'days_since', 'label']
// $fullFee is the consult-type's list fee (the current visit's own fee — the
// discount base). $consultTypeId identifies the type; ineligible types always
// bill FULL with no revisit fields.
function revisit_consultation_fee(PDO $pdo, int $patientId, int $doctorId, int $consultTypeId, float $fullFee): array {
    $full = [
        'fee' => round($fullFee, 2), 'discount_pct' => 0.0, 'fee_type' => 'FULL',
        'reason' => 'First/standard consultation', 'anchor_visit_id' => null,
        'days_since' => null, 'label' => 'Full consultation fee',
    ];

    // Only eligible consultation types take revisit pricing.
    $elig = $pdo->prepare('SELECT is_revisit_eligible FROM doctor_consult_types WHERE id = ? AND doctor_id = ?');
    $elig->execute([$consultTypeId, $doctorId]);
    if (!(int) ($elig->fetchColumn() ?: 0)) {
        return $full;
    }

    // Latest FULL-paid consultation of this exact trio = the window anchor.
    $anchorStmt = $pdo->prepare("
        SELECT v.id, v.visit_date
        FROM visits v
        LEFT JOIN bills b ON b.visit_id = v.id
        WHERE v.patient_id = ? AND v.doctor_id = ? AND v.doctor_consult_type_id = ?
          AND v.consultation_fee_type = 'FULL'
          AND (b.id IS NULL OR b.voided_at IS NULL)
          -- IPD shell visits carry no consultation bill; a real OPD visit that was later admitted
          -- (disposition flipped to IN_DOOR/SHORT_STAY) still has its paid bill and must anchor.
          AND (v.disposition IS NULL OR v.disposition NOT IN ('IN_DOOR','SHORT_STAY') OR b.id IS NOT NULL)
        ORDER BY v.visit_date DESC, v.id DESC
        LIMIT 1
    ");
    $anchorStmt->execute([$patientId, $doctorId, $consultTypeId]);
    $anchor = $anchorStmt->fetch();
    if (!$anchor) {
        // Never had a full consultation of this type with this doctor — but a visit to
        // a DIFFERENT doctor inside its free window still earns the cross-doctor rate.
        return cross_doctor_half_fee($pdo, $patientId, $doctorId, $fullFee) ?? $full;
    }

    $anchorDate = new DateTime($anchor['visit_date']);
    $today = new DateTime(date('Y-m-d'));
    $days = (int) $anchorDate->diff($today)->days;

    // $days === 0 (anchor is TODAY) falls through on purpose: a same-day return to the
    // same doctor + type is day 0 of the free window, so it prices as a follow-up
    // (1st free, repeats at the repeat rate). Reception can still tick the full-fee
    // override for a genuinely separate sitting.
    $pol = revisit_policy($pdo);
    if ($days > $pol['max_days']) {
        // Own window expired — this visit would be a fresh full anchor, unless the
        // patient was seen by another doctor within the free window.
        return cross_doctor_half_fee($pdo, $patientId, $doctorId, $fullFee) ?? $full;
    }

    if ($days <= $pol['free_days']) {
        // Count paid follow-ups already taken in this window (after the anchor).
        $cnt = $pdo->prepare("
            SELECT COUNT(*) FROM visits v
            LEFT JOIN bills b ON b.visit_id = v.id
            WHERE v.patient_id = ? AND v.doctor_id = ? AND v.doctor_consult_type_id = ?
              AND v.id <> ? AND v.visit_date >= ? AND v.visit_date <= CURDATE()
              AND (b.id IS NULL OR b.voided_at IS NULL)
              AND v.consultation_fee_type IN ('FREE_FOLLOWUP','HALF_FOLLOWUP','THREE_QUARTER_FOLLOWUP')
        ");
        $cnt->execute([$patientId, $doctorId, $consultTypeId, (int) $anchor['id'], $anchor['visit_date']]);
        $priorRevisits = (int) $cnt->fetchColumn();

        // Tier = position, not percentage: the fee-type names are fixed in the ENUM,
        // the discount behind each one is the admin's setting.
        if ($priorRevisits === 0) {
            $d = $pol['first_discount_pct'];
            return [
                'fee' => round($fullFee * (1 - $d / 100), 2), 'discount_pct' => $d, 'fee_type' => 'FREE_FOLLOWUP',
                'reason' => '1st follow-up within ' . $pol['free_days'] . ' days (' . revisit_pay_label($d) . ')',
                'anchor_visit_id' => (int) $anchor['id'], 'days_since' => $days, 'label' => revisit_pay_label($d),
            ];
        }
        $d = $pol['repeat_discount_pct'];
        return [
            'fee' => round($fullFee * (1 - $d / 100), 2), 'discount_pct' => $d, 'fee_type' => 'HALF_FOLLOWUP',
            'reason' => 'Follow-up (2nd+ within ' . $pol['free_days'] . ' days, ' . revisit_pay_label($d) . ')',
            'anchor_visit_id' => (int) $anchor['id'], 'days_since' => $days, 'label' => revisit_pay_label($d),
        ];
    }

    // After the free window, up to max_days.
    $d = $pol['late_discount_pct'];
    return [
        'fee' => round($fullFee * (1 - $d / 100), 2), 'discount_pct' => $d, 'fee_type' => 'THREE_QUARTER_FOLLOWUP',
        'reason' => 'Follow-up (day ' . ($pol['free_days'] + 1) . '–' . $pol['max_days'] . ', ' . revisit_pay_label($d) . ')',
        'anchor_visit_id' => (int) $anchor['id'], 'days_since' => $days, 'label' => revisit_pay_label($d),
    ];
}

// Typed rupee prices for a category (sql/add_category_consult_prices.sql), or null
// when none are set — including before the migration has run.
function category_consult_prices(PDO $pdo, int $categoryId): ?array {
    try {
        $st = $pdo->prepare('SELECT base_fee, full_price, first_price, repeat_price, late_price, other_price
                             FROM category_consult_prices WHERE category_id = ?');
        $st->execute([$categoryId]);
        return $st->fetch() ?: null;
    } catch (Throwable $e) { return null; }
}

// The final price of a returning patient's consultation: follow-up engine first,
// then the patient's discount category. The live quote and the save both call this,
// so the screen and the invoice cannot disagree.
//   - Typed category prices apply when $fullFee equals the row's base_fee;
//     otherwise the category percentage stacks on the follow-up price.
//   - Other-doctor visit: the LOWER of the other-doctor rate and the category's
//     price. The two never stack.
//   - $override ("charge full fee"): the category's full price.
// Returns revisit_consultation_fee()'s keys plus category_id, category_name,
// category_pct, category_amount (rupees the category saved) and category_note.
function consultation_quote(PDO $pdo, int $patientId, int $doctorId, int $consultTypeId, float $fullFee, bool $override = false): array {
    $quote = revisit_consultation_fee($pdo, $patientId, $doctorId, $consultTypeId, $fullFee);
    $cross = !$override && !empty($quote['cross_doctor']);
    if ($override) {
        $quote = ['fee' => round($fullFee, 2), 'discount_pct' => 0.0, 'fee_type' => 'FULL',
                  'reason' => 'Reception override to full fee', 'anchor_visit_id' => null,
                  'days_since' => null, 'label' => 'Full fee (override)'];
    }
    $quote += ['category_id' => null, 'category_name' => '', 'category_pct' => 0.0,
               'category_amount' => 0.0, 'category_note' => ''];

    $cat = patient_discount_category($pdo, $patientId);
    if (!$cat) { return $quote; }

    $pct = (float) $cat['consultation_pct'];
    $row = category_consult_prices($pdo, (int) $cat['id']);
    if ($row && abs((float) $row['base_fee'] - $fullFee) >= 0.005) { $row = null; }

    $before = (float) $quote['fee'];   // price without the category
    if ($cross) {
        $price = min($before, $row ? (float) $row['other_price'] : round($fullFee * (1 - $pct / 100), 2));
        if ($price >= $before) { return $quote; }   // other-doctor rate is already cheaper
        $quote['discount_pct'] = round((1 - $price / $fullFee) * 100, 2);
        $quote['label'] = 'Category price (lower than other-doctor rate)';
        $quote['reason'] .= '; category price is lower and applies instead';
    } elseif ($row) {
        $column = ['FREE_FOLLOWUP' => 'first_price', 'HALF_FOLLOWUP' => 'repeat_price',
                   'THREE_QUARTER_FOLLOWUP' => 'late_price'][$quote['fee_type']] ?? 'full_price';
        $price = (float) $row[$column];
        $quote['discount_pct'] = $fullFee > 0 ? round((1 - $price / $fullFee) * 100, 2) : 0.0;
    } elseif ($pct > 0) {
        $quote['discount_pct'] = stack_discount_pct((float) $quote['discount_pct'], $pct);
        $price = round($fullFee * (1 - $quote['discount_pct'] / 100), 2);
    } else {
        return $quote;   // category gives nothing on consultations
    }

    $quote['fee'] = $price;
    $quote['category_id'] = (int) $cat['id'];
    $quote['category_name'] = $cat['name'];
    $quote['category_pct'] = $pct;
    $quote['category_amount'] = round(max(0, $before - $price), 2);
    $quote['category_note'] = $row ? $cat['name'] . ' price'
        : $cat['name'] . ' −' . rtrim(rtrim(number_format($pct, 2, '.', ''), '0'), '.') . '%';
    return $quote;
}

// ============================================================================
// Shift closing / cash tally / handover (approved 2026-07-23; reworked to
// PER-RECEPTIONIST the same day — see sql/add_per_user_closings.sql).
//
// Each receptionist closes THEIR OWN shift: expected cash = the cash payments
// THEY recorded (bills/admission_bills.paid_by_id) − the cash refunds THEY
// generated − the expenses THEY posted. No float in personal tallies (the
// physical drawer float is admin's concern). Closing locks only that user's
// money actions; colleagues keep working. The cashier may edit their closing
// while PENDING_RECEIPT/EDITED — changes apply immediately, log per-field in
// shift_closing_edits, and email admin for approval at mark-received time.
//
// "Cash vs online": patients only ever pay Cash or Online. Historically the
// bills enum spelled online as card/bank_transfer/cheque (DIGITAL mapped to
// 'card' at registration), so the tally treats every non-cash method as
// online rather than migrating old rows.
// ============================================================================

// Yearly closing-slip number, e.g. "DC-2026-0187". Same GREATEST-of-counter-and-
// actual-max pattern as generate_refund_number(): don't trust LAST_INSERT_ID() on
// an ON DUPLICATE KEY update — it re-issues DC-2026-0001 when the counter falls
// behind the real max in shift_closings (restore / re-run migration).
function generate_closing_number(PDO $pdo): string {
    $year = (int) date('Y');

    $stmt = $pdo->prepare("
        SELECT GREATEST(
            COALESCE((SELECT last_sequence FROM closing_sequences WHERE sequence_year = :y), 0),
            COALESCE((SELECT MAX(CAST(SUBSTRING_INDEX(closing_number, '-', -1) AS UNSIGNED))
                      FROM shift_closings WHERE closing_number LIKE :pfx), 0)
        ) + 1
    ");
    $stmt->execute([':y' => $year, ':pfx' => 'DC-' . $year . '-%']);
    $seq = (int) $stmt->fetchColumn();
    if ($seq < 1) {
        $seq = 1;
    }

    $pdo->prepare('
        INSERT INTO closing_sequences (sequence_year, last_sequence)
        VALUES (?, ?)
        ON DUPLICATE KEY UPDATE last_sequence = GREATEST(last_sequence, VALUES(last_sequence))
    ')->execute([$year, $seq]);

    return 'DC-' . $year . '-' . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
}

// The drawer's opening float (admin-configurable via clinic_settings).
function opening_float(PDO $pdo): float {
    $stmt = $pdo->prepare("SELECT setting_value FROM clinic_settings WHERE setting_key = 'opening_float'");
    $stmt->execute();
    return (float) ($stmt->fetchColumn() ?: 0);
}

// The hour (0–23, PKT) at which one business day rolls into the next. A late
// shift that runs past midnight but before this hour still belongs to the day
// it started, so the receptionist closes ONE shift for the whole night and the
// evening's takings don't split across two calendar dates. Default 04:00.
// Admin-configurable via clinic_settings ('day_cutoff_hour'). Cached per request.
function day_cutoff_hour(PDO $pdo): int {
    static $hour = null;
    if ($hour !== null) {
        return $hour;
    }
    try {
        $stmt = $pdo->prepare("SELECT setting_value FROM clinic_settings WHERE setting_key = 'day_cutoff_hour'");
        $stmt->execute();
        $raw = $stmt->fetchColumn();
    } catch (PDOException $e) {
        $raw = false;   // clinic_settings missing — fall back to default
    }
    $h = ($raw === false || $raw === null || $raw === '') ? 4 : (int) $raw;
    return $hour = max(0, min(23, $h));
}

// The current business day (Y-m-d) given the cutoff hour: before the cutoff we
// are still on the previous calendar day. Pass a specific wall-clock time to
// resolve which business day a payment/refund belongs to.
function business_day(PDO $pdo, ?string $atDateTime = null): string {
    $cutoff = day_cutoff_hour($pdo);
    $ts = $atDateTime ? strtotime($atDateTime) : time();
    if ($ts === false) {
        $ts = time();
    }
    if ($cutoff > 0 && (int) date('G', $ts) < $cutoff) {
        $ts -= 86400;   // still yesterday's business day
    }
    return date('Y-m-d', $ts);
}

// The [start, end) wall-clock window that a business day covers, so tally
// queries can range over paid_at/created_at datetimes instead of DATE()=.
// A cutoff of 4 means business day D runs D 04:00:00 → (D+1) 04:00:00.
function business_day_window(PDO $pdo, string $businessDate): array {
    $cutoff = day_cutoff_hour($pdo);
    $start = sprintf('%s %02d:00:00', $businessDate, $cutoff);
    $end   = date('Y-m-d H:i:s', strtotime($start) + 86400);
    return [$start, $end];
}

// Structured sibling to audit_log() (config/permissions.php) — written
// alongside it at every invoice/discount/refund/discharge write site, inside
// whatever transaction is already open there. audit_log() is a free-text
// narration; this is the queryable row that backs My Patients (doctor),
// My Shift Log (staff) and Visit Log (admin). See sql/add_shift_events.sql.
//
// $amount is signed: positive for an INVOICE or DISCHARGE (money owed/
// collected), negative for a DISCOUNT or REFUND (a delta off what was
// already recorded). business_date is stamped via business_day($pdo), not
// CURDATE(), so an overnight shift logs against the correct business day —
// same reasoning as shift_closing.php's cutoff-aware tally.
//
// actor_id is always the CURRENT $_SESSION['user_id'], matching audit_log()'s
// own convention: during impersonation this is the impersonated staff member,
// not the admin, so a shift log reconciles against what that person sees on
// their own screen (day-cash tallies already rely on this same convention).
function log_shift_event(
    PDO $pdo,
    string $eventType,      // 'INVOICE' | 'DISCOUNT' | 'REFUND' | 'DISCHARGE' | 'WRITEOFF'
    string $stream,         // 'OPD' | 'ER' | 'IPD' | 'PROCEDURE' | 'DENTAL'
    int $patientId,
    ?int $doctorId,
    float $amount,
    string $referenceType,  // 'bill' | 'er_bill' | 'admission_bill' | 'procedure_bill' | 'dental_payment' | 'refund' | 'admission_writeoff'
    int $referenceId,
    ?string $invoiceNumber,
    string $status = 'paid', // 'paid' | 'pending' | 'voided' | 'partial'
    ?string $note = null
): void {
    $businessDate = business_day($pdo);
    $actorId = (int) ($_SESSION['user_id'] ?? 0);
    $pdo->prepare('
        INSERT INTO shift_events
            (event_type, stream, patient_id, doctor_id, actor_id, amount,
             reference_type, reference_id, invoice_number, status, business_date, note)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ')->execute([
        $eventType, $stream, $patientId, $doctorId, $actorId, $amount,
        $referenceType, $referenceId, $invoiceNumber, $status, $businessDate, $note,
    ]);
}

// Marks every shift_events row for a given reference as voided — called from
// the void_*() helpers below, alongside their existing SET voided_at = NOW().
// A bare UPDATE, not wrapped in its own transaction: callers already hold one
// open (or don't need one), matching how those functions write voided_at.
function void_shift_events(PDO $pdo, string $referenceType, int $referenceId): void {
    $pdo->prepare("UPDATE shift_events SET status = 'voided' WHERE reference_type = ? AND reference_id = ?")
        ->execute([$referenceType, $referenceId]);
}

// One receptionist's system-side tally for one date: the cash/online payments
// THEY recorded (paid_by_id), the cash refunds THEY generated, the expenses
// THEY posted, and the expected-cash figure their physical count is checked
// against. No float — expected = own cash − own cash refunds − own expenses.
// Keys off when money actually moved, over the BUSINESS-DAY window (cutoff-hour
// aware) rather than the calendar date, so a shift running past midnight tallies
// the whole night as one day. paid_at/created_at are ranged [start, end);
// expenses key off the expense_date DATE column (posted for a business day).
function day_cash_tally(PDO $pdo, string $date, int $userId): array {
    [$winStart, $winEnd] = business_day_window($pdo, $date);

    $t = [
        'cash_consult_total' => 0.0, 'cash_consult_count' => 0,
        'cash_admission_total' => 0.0, 'cash_admission_count' => 0,
        'online_consult_total' => 0.0, 'online_consult_count' => 0,
        'online_admission_total' => 0.0, 'online_admission_count' => 0,
        'cash_er_total' => 0.0, 'cash_er_count' => 0,
        'online_er_total' => 0.0, 'online_er_count' => 0,
        'cash_procedure_total' => 0.0, 'cash_procedure_count' => 0,
        'online_procedure_total' => 0.0, 'online_procedure_count' => 0,
        'cash_dental_total' => 0.0, 'cash_dental_count' => 0,
        'online_dental_total' => 0.0, 'online_dental_count' => 0,
        'cash_advance_total' => 0.0, 'cash_advance_count' => 0,
        'online_advance_total' => 0.0, 'online_advance_count' => 0,
        'cash_advance_return_total' => 0.0, 'cash_advance_return_count' => 0,
        'online_advance_return_total' => 0.0, 'online_advance_return_count' => 0,
        'cash_refund_total' => 0.0, 'cash_refund_count' => 0,
        'expense_total' => 0.0, 'expense_count' => 0,
    ];

    $stmt = $pdo->prepare("
        SELECT (payment_method = 'cash') AS is_cash,
               COUNT(*) AS n, COALESCE(SUM(paid_amount), 0) AS total
        FROM bills
        WHERE status = 'paid' AND voided_at IS NULL AND paid_at >= ? AND paid_at < ? AND paid_by_id = ?
        GROUP BY is_cash
    ");
    $stmt->execute([$winStart, $winEnd, $userId]);
    foreach ($stmt->fetchAll() as $r) {
        $k = ((int) $r['is_cash']) ? 'cash_consult' : 'online_consult';
        $t[$k . '_total'] = (float) $r['total'];
        $t[$k . '_count'] = (int) $r['n'];
    }

    // status IN ('paid','finalized'), not just 'paid'.
    //
    // A partial discharge payment sits at 'finalized' until an admin approves
    // the write-off, but the cash reached the drawer the moment it was taken —
    // so it belongs on the collector's shift NOW, not on whatever day approval
    // happens to land. SUM(paid_amount) is what makes this safe: a 'finalized'
    // row contributes only what was actually handed over, never grand_total.
    // Rows with paid_amount = 0 add nothing, so unpaid finalized bills are
    // naturally excluded.
    $stmt = $pdo->prepare("
        SELECT (payment_method = 'cash') AS is_cash,
               COUNT(*) AS n, COALESCE(SUM(paid_amount), 0) AS total
        FROM admission_bills
        WHERE status IN ('paid', 'finalized') AND voided_at IS NULL
          AND paid_amount > 0
          AND paid_at >= ? AND paid_at < ? AND paid_by_id = ?
        GROUP BY is_cash
    ");
    $stmt->execute([$winStart, $winEnd, $userId]);
    foreach ($stmt->fetchAll() as $r) {
        $k = ((int) $r['is_cash']) ? 'cash_admission' : 'online_admission';
        $t[$k . '_total'] = (float) $r['total'];
        $t[$k . '_count'] = (int) $r['n'];
    }

    // IPD (In-Door) bills fold into the SAME admission buckets so a receptionist's
    // signed shift close covers IPD cash without a new UI field. Additive and
    // guarded — an unmigrated ipd_bills table degrades to "no IPD cash", never a
    // fatal. (This is the one deliberate IPD touch of billing.php.)
    //
    // paid_amount MINUS advance_applied, and the difference is not cosmetic.
    // ipd_bills.paid_amount is the FULL settlement — cash collected at discharge
    // PLUS whatever the advance covered — because the invoice must show what the
    // patient paid in total. But the advance already entered the drawer on the
    // day it was taken and is counted from ipd_advances. Summing both would count
    // it twice: a 23,000 bill settled with a 15,000 advance and 8,000 cash would
    // read 38,000 against a drawer that only ever saw 23,000.
    //
    // COALESCE keeps this working before add_ipd_advances.sql adds the column;
    // the whole SELECT is retried without it if the column is absent.
    $ipdAdvCol = column_exists($pdo, 'ipd_bills', 'advance_applied')
        ? 'COALESCE(paid_amount, 0) - COALESCE(advance_applied, 0)'
        : 'COALESCE(paid_amount, 0)';
    try {
        $stmt = $pdo->prepare("
            SELECT (payment_method = 'cash') AS is_cash,
                   COUNT(*) AS n, COALESCE(SUM($ipdAdvCol), 0) AS total
            FROM ipd_bills
            WHERE status = 'paid' AND voided_at IS NULL AND paid_at >= ? AND paid_at < ? AND paid_by_id = ?
            GROUP BY is_cash
        ");
        $stmt->execute([$winStart, $winEnd, $userId]);
        foreach ($stmt->fetchAll() as $r) {
            $k = ((int) $r['is_cash']) ? 'cash_admission' : 'online_admission';
            $t[$k . '_total'] += (float) $r['total'];
            $t[$k . '_count'] += (int) $r['n'];
        }
    } catch (Throwable $e) {
        // ipd_bills not migrated yet — leave admission buckets as-is.
    }

    // ER walk-in service bills (their own "E" series, no admission). Kept in their
    // OWN cash_er_/online_er_ keys for the live Day Closing page to show ER on its
    // own line, AND folded into the admission buckets (like IPD) so the STORED
    // closing columns + the printed A5 slip capture ER cash without a schema change.
    // Guarded — an unmigrated er_bills table degrades to "no ER cash", never a fatal.
    try {
        $stmt = $pdo->prepare("
            SELECT (payment_method = 'cash') AS is_cash,
                   COUNT(*) AS n, COALESCE(SUM(paid_amount), 0) AS total
            FROM er_bills
            WHERE status = 'paid' AND voided_at IS NULL AND paid_at >= ? AND paid_at < ? AND paid_by_id = ?
            GROUP BY is_cash
        ");
        $stmt->execute([$winStart, $winEnd, $userId]);
        foreach ($stmt->fetchAll() as $r) {
            $isCash = (int) $r['is_cash'];
            $erKey = $isCash ? 'cash_er' : 'online_er';
            $t[$erKey . '_total'] = (float) $r['total'];
            $t[$erKey . '_count'] = (int) $r['n'];
            // Also fold into the admission buckets so stored totals + slip include it.
            $admKey = $isCash ? 'cash_admission' : 'online_admission';
            $t[$admKey . '_total'] += (float) $r['total'];
            $t[$admKey . '_count'] += (int) $r['n'];
        }
    } catch (Throwable $e) {
        // er_bills not migrated yet — leave ER buckets at zero.
    }

    // Procedure bills ("P" series).
    //
    // THIS WAS MISSING UNTIL 2026-07-28 and it was a real hole: procedure
    // billing went live 2026-07-27 and was wired into the P&L (clinic_revenue,
    // clinic_income_buckets) the same day, but NOT into this function. So a
    // receptionist who took procedure cash was short in "expected in hand" by
    // exactly that amount at close, with no line explaining the variance.
    //
    // NOTE for the first close after this deploys: expected_cash now includes
    // procedure cash for any day not yet closed. Days already signed off are
    // snapshotted in shift_closings and are unaffected.
    try {
        $stmt = $pdo->prepare("
            SELECT (payment_method = 'cash') AS is_cash,
                   COUNT(*) AS n, COALESCE(SUM(paid_amount), 0) AS total
            FROM procedure_bills
            WHERE status = 'paid' AND voided_at IS NULL AND paid_at >= ? AND paid_at < ? AND paid_by_id = ?
            GROUP BY is_cash
        ");
        $stmt->execute([$winStart, $winEnd, $userId]);
        foreach ($stmt->fetchAll() as $r) {
            $isCash = (int) $r['is_cash'];
            $k = $isCash ? 'cash_procedure' : 'online_procedure';
            $t[$k . '_total'] = (float) $r['total'];
            $t[$k . '_count'] = (int) $r['n'];
            // Folded into the admission buckets for the same reason ER is: the
            // stored closing columns and the printed A5 slip pick it up with no
            // schema change.
            $admKey = $isCash ? 'cash_admission' : 'online_admission';
            $t[$admKey . '_total'] += (float) $r['total'];
            $t[$admKey . '_count'] += (int) $r['n'];
        }
    } catch (Throwable $e) {
        // procedure_bills not migrated yet — leave procedure buckets at zero.
    }

    // IPD advance payments ("ADV" series, sql/ipd/add_ipd_advances.sql).
    //
    // Money taken BEFORE the stay is billed, and refunds of the excess handed
    // back at discharge. Both directions are stamped with paid_by_id/paid_at, so
    // an advance lands on the shift that took it and a refund reduces the shift
    // that returned it — the SUM below is signed by direction to do exactly that.
    //
    // Folded into the admission buckets like ER/procedures/dental so the stored
    // closing columns and the printed A5 slip pick it up with no schema change.
    // A patient may pay several advances across one stay; each is its own row.
    try {
        $stmt = $pdo->prepare("
            SELECT (payment_method = 'cash') AS is_cash, direction,
                   COUNT(*) AS n, COALESCE(SUM(amount), 0) AS total
            FROM ipd_advances
            WHERE voided_at IS NULL AND paid_at >= ? AND paid_at < ? AND paid_by_id = ?
            GROUP BY is_cash, direction
        ");
        $stmt->execute([$winStart, $winEnd, $userId]);
        foreach ($stmt->fetchAll() as $r) {
            $isCash = (int) $r['is_cash'];
            // Advances IN and returns OUT are kept apart, not netted: the closing
            // sheet shows an advance as income and a return as an outgoing, so a
            // day with both must show both rather than one small net figure.
            $dir = $r['direction'] === 'REFUND' ? 'advance_return' : 'advance';
            $k = ($isCash ? 'cash_' : 'online_') . $dir;
            $t[$k . '_total'] = (float) $r['total'];
            $t[$k . '_count'] = (int) $r['n'];

            // Fold into the admission buckets so the stored closing columns and
            // the A5 slip pick both up. A return is money leaving the drawer, so
            // it folds in NEGATIVE — expected_cash derives from these buckets.
            $admKey = $isCash ? 'cash_admission' : 'online_admission';
            $signed = $dir === 'advance_return' ? -(float) $r['total'] : (float) $r['total'];
            $t[$admKey . '_total'] += $signed;
            $t[$admKey . '_count'] += (int) $r['n'];
        }
    } catch (Throwable $e) {
        // ipd_advances not migrated yet — leave advance buckets at zero.
    }

    // Dental package payments ("DP" series, sql/add_dental_module.sql).
    //
    // The SHAPE DIFFERS from every *_bills table above and the difference
    // matters: there is no paid_amount column, because a payment row IS the
    // money (an account is paid down over many receipts, so there is no single
    // bill total to settle). Hence SUM(amount). status is 'paid'|'voided' only
    // — there is no 'waived' payment; waiving happens by voiding ITEMS, which
    // lowers what is owed rather than recording a zero payment.
    try {
        $stmt = $pdo->prepare("
            SELECT (payment_method = 'cash') AS is_cash,
                   COUNT(*) AS n, COALESCE(SUM(amount), 0) AS total
            FROM dental_procedure_payments
            WHERE status = 'paid' AND voided_at IS NULL AND paid_at >= ? AND paid_at < ? AND paid_by_id = ?
            GROUP BY is_cash
        ");
        $stmt->execute([$winStart, $winEnd, $userId]);
        foreach ($stmt->fetchAll() as $r) {
            $isCash = (int) $r['is_cash'];
            $k = $isCash ? 'cash_dental' : 'online_dental';
            $t[$k . '_total'] = (float) $r['total'];
            $t[$k . '_count'] = (int) $r['n'];
            $admKey = $isCash ? 'cash_admission' : 'online_admission';
            $t[$admKey . '_total'] += (float) $r['total'];
            $t[$admKey . '_count'] += (int) $r['n'];
        }
    } catch (Throwable $e) {
        // dental module not migrated yet — leave dental buckets at zero.
    }

    // Cash refunds are attributed to the DRAWER they came out of (paid_out_by_id)
    // — normally the receptionist who took the original payment — not whoever
    // clicked "Refund" (generated_by_id could be a doctor/admin with no drawer).
    // COALESCE keeps any legacy row with a NULL drawer behaving as it did before.
    // paid_out_by_id only exists after add_refund_paid_out_by.sql; fall back to
    // the pre-migration behaviour (attribute to the clicker) when it is absent.
    $drawerExpr = column_exists($pdo, 'refunds', 'paid_out_by_id')
        ? 'COALESCE(paid_out_by_id, generated_by_id)'
        : 'generated_by_id';
    $stmt = $pdo->prepare("
        SELECT COUNT(*) AS n, COALESCE(SUM(amount), 0) AS total
        FROM refunds
        WHERE refund_mode = 'cash' AND voided_at IS NULL AND created_at >= ? AND created_at < ?
          AND $drawerExpr = ?
    ");
    $stmt->execute([$winStart, $winEnd, $userId]);
    $r = $stmt->fetch();
    $t['cash_refund_total'] = (float) $r['total'];
    $t['cash_refund_count'] = (int) $r['n'];

    // Counter expenses (EXP- vouchers) this user paid out of their takings.
    // Voided rows are excluded; tolerate the expenses table missing.
    try {
        $stmt = $pdo->prepare("
            SELECT COUNT(*) AS n, COALESCE(SUM(amount), 0) AS total
            FROM expenses
            WHERE source = 'CASH_COUNTER' AND expense_date = ? AND posted_by_id = ?
              AND voided_at IS NULL
        ");
        $stmt->execute([$date, $userId]);
        $r = $stmt->fetch();
        $t['expense_total'] = (float) $r['total'];
        $t['expense_count'] = (int) $r['n'];
    } catch (PDOException $e) {
        // expenses module not migrated — treat as zero
    }

    // ER, procedures, dental packages and IPD advances are already folded into
    // the admission buckets above, so none is added again here (that would
    // double-count). Their own cash_*_/online_*_ keys remain available for the
    // live page to show each stream split out from admissions.
    //
    // An advance RETURN folded in negative, so it is already deducted from
    // cash_total — and therefore from expected_cash — without a separate
    // subtraction below. That is correct: returning an advance empties the
    // drawer exactly like a refund does.
    $t['cash_total']   = round($t['cash_consult_total'] + $t['cash_admission_total'], 2);
    $t['cash_count']   = $t['cash_consult_count'] + $t['cash_admission_count'];
    $t['online_total'] = round($t['online_consult_total'] + $t['online_admission_total'], 2);
    $t['online_count'] = $t['online_consult_count'] + $t['online_admission_count'];
    $t['net_collected'] = round($t['cash_total'] + $t['online_total'] - $t['cash_refund_total'], 2);

    // Personal accountability only — no drawer float here.
    $t['expected_cash'] = round(
        $t['cash_total'] - $t['cash_refund_total'] - $t['expense_total'], 2
    );

    // Admissions/discharges ALONE — the admission bucket with the streams that
    // get their OWN row on the closing sheet taken back out (ER, procedures,
    // dental). Showing the raw bucket beside those rows would present the same
    // money twice.
    //
    // Advances get their OWN row on the sheet, so they come out here too. The
    // return was folded in NEGATIVE, so removing it means adding it back —
    // leaving this line as discharge-bill money alone, which is what a cashier
    // reads "Admissions / Discharges" to mean.
    //
    // Clamped at 0: rounding across the folded streams can push it a hair
    // negative, and a negative admissions line reads as a bug to the cashier.
    foreach (['cash', 'online'] as $mode) {
        $t[$mode . '_admission_only_total'] = round(max(0, $t[$mode . '_admission_total']
            - $t[$mode . '_er_total'] - $t[$mode . '_procedure_total'] - $t[$mode . '_dental_total']
            - $t[$mode . '_advance_total'] + $t[$mode . '_advance_return_total']), 2);
        $t[$mode . '_admission_only_count'] = max(0, $t[$mode . '_admission_count']
            - $t[$mode . '_er_count'] - $t[$mode . '_procedure_count'] - $t[$mode . '_dental_count']
            - $t[$mode . '_advance_count'] - $t[$mode . '_advance_return_count']);
    }

    return $t;
}

/**
 * The individual counter-expense vouchers behind day_cash_tally()'s
 * expense_total, for the expandable detail on the closing sheet.
 *
 * Same WHERE clause as the tally's expense query — if these two ever diverge the
 * detail rows would not sum to the total they expand, which is worse than having
 * no detail at all.
 */
function day_expense_rows(PDO $pdo, string $date, int $userId): array {
    try {
        $stmt = $pdo->prepare("
            SELECT e.expense_number, e.amount, e.description, e.paid_to,
                   e.created_at, ec.name AS category_name
            FROM expenses e
            JOIN expense_categories ec ON ec.id = e.category_id
            WHERE e.source = 'CASH_COUNTER' AND e.expense_date = ? AND e.posted_by_id = ?
              AND e.voided_at IS NULL
            ORDER BY e.id
        ");
        $stmt->execute([$date, $userId]);
        return $stmt->fetchAll();
    } catch (Throwable $e) {
        return [];   // expenses module not migrated — the total will be 0 too
    }
}

/**
 * The individual money rows behind day_cash_tally()'s buckets, for the admin's
 * per-transaction cross-check on the handover page.
 *
 * THE RULE, and it is the whole reason this function is written the way it is:
 * every stream's WHERE clause below is copy-identical to the matching block in
 * day_cash_tally() — same business_day_window(), same status set, same
 * voided_at IS NULL, same paid_by_id. If the two ever diverge these rows stop
 * summing to the totals they explain, which is worse than showing no rows at
 * all. Same rule day_expense_rows() is written under, for the same reason.
 *
 * Per-stream queries rather than one UNION, deliberately. The tables have
 * genuinely different shapes (money in paid_amount vs amount, patient reached
 * through 0-3 joins, different status enums) and every stream after the first
 * two is migration-gated — a UNION would fatal the entire list when one table
 * is absent, where the loop below just leaves that stream out. This mirrors
 * clinic_revenue().
 *
 * 'amount' on every returned row is the CONTRIBUTION TO THIS DRAWER, not the
 * invoice face value: IPD nets off the advance already banked on an earlier
 * day, and an advance return is negative because the money left the till.
 * 'face' carries the invoice total only when it differs, so the UI can explain
 * the gap instead of looking like a discrepancy.
 *
 * Returns ['rows' => [...], 'cash' => float, 'online' => float, 'capped' => bool].
 */
function day_transaction_rows(PDO $pdo, string $date, int $userId, array $opts = []): array {
    [$winStart, $winEnd] = business_day_window($pdo, $date);

    $showVoided = !empty($opts['voided']);
    $perStreamCap = 300;          // house convention; no paginated list exists
    $rows = [];
    $capped = false;

    // Voided rows are fetched only when asked for, and never counted in the
    // totals below — they are shown so "where did that receipt go?" has an
    // answer, not so they can move the money.
    $voidSql = $showVoided ? '' : ' AND %s.voided_at IS NULL';

    // Each entry: the SELECT that normalises one stream onto the common shape.
    // %VOID% is replaced per-stream so the voided filter stays togglable.
    $run = function (string $sql, array $args) use ($pdo, &$rows, &$capped, $perStreamCap) {
        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($args);
            $got = $stmt->fetchAll();
            if (count($got) >= $perStreamCap) {
                $capped = true;
            }
            foreach ($got as $r) {
                $rows[] = $r;
            }
        } catch (Throwable $e) {
            // Stream's table absent on this database — contribute nothing, the
            // same silent degradation day_cash_tally() applies.
        }
    };

    // ---- Consultations (bills). Patient via visits. -------------------------
    $run("
        SELECT b.invoice_number AS doc_no, 'Consultation' AS type,
               p.name AS patient, b.payment_method, b.paid_at,
               b.paid_amount AS amount, b.grand_total AS face,
               b.voided_at, NULL AS note
        FROM bills b
        JOIN visits v ON v.id = b.visit_id
        JOIN patients p ON p.id = v.patient_id
        WHERE b.status = 'paid'" . sprintf($voidSql, 'b') . "
          AND b.paid_at >= ? AND b.paid_at < ? AND b.paid_by_id = ?
        ORDER BY b.paid_at LIMIT $perStreamCap
    ", [$winStart, $winEnd, $userId]);

    // ---- Admission / discharge bills. -------------------------------------
    // status IN ('paid','finalized') exactly as the tally: a partial discharge
    // payment sits at 'finalized' awaiting write-off approval, but the cash is
    // already in the drawer. paid_amount > 0 keeps unpaid finalized bills out.
    $run("
        SELECT ab.invoice_number AS doc_no, 'Admission' AS type,
               p.name AS patient, ab.payment_method, ab.paid_at,
               ab.paid_amount AS amount, ab.grand_total AS face,
               ab.voided_at,
               CASE WHEN ab.status = 'finalized'
                    THEN 'Partial — awaiting write-off approval' END AS note
        FROM admission_bills ab
        JOIN admissions a ON a.id = ab.admission_id
        JOIN visits v ON v.id = a.visit_id
        JOIN patients p ON p.id = v.patient_id
        WHERE ab.status IN ('paid', 'finalized')" . sprintf($voidSql, 'ab') . "
          AND ab.paid_amount > 0
          AND ab.paid_at >= ? AND ab.paid_at < ? AND ab.paid_by_id = ?
        ORDER BY ab.paid_at LIMIT $perStreamCap
    ", [$winStart, $winEnd, $userId]);

    // ---- IPD bills. Patient via ipd_admissions → visits. -------------------
    // The amount MUST net off advance_applied, matching the tally: paid_amount
    // is the full settlement including advance money banked on an earlier day.
    // Showing the raw figure here would read as a discrepancy that isn't one.
    $ipdAmt = column_exists($pdo, 'ipd_bills', 'advance_applied')
        ? 'COALESCE(ib.paid_amount, 0) - COALESCE(ib.advance_applied, 0)'
        : 'COALESCE(ib.paid_amount, 0)';
    $ipdNote = column_exists($pdo, 'ipd_bills', 'advance_applied')
        ? "CASE WHEN COALESCE(ib.advance_applied, 0) > 0
                THEN CONCAT('Advance Rs ', FORMAT(ib.advance_applied, 0), ' applied — banked earlier') END"
        : 'NULL';
    $run("
        SELECT ib.invoice_number AS doc_no, 'IPD' AS type,
               p.name AS patient, ib.payment_method, ib.paid_at,
               $ipdAmt AS amount, ib.paid_amount AS face,
               ib.voided_at, $ipdNote AS note
        FROM ipd_bills ib
        JOIN ipd_admissions ia ON ia.id = ib.admission_id
        JOIN visits v ON v.id = ia.visit_id
        JOIN patients p ON p.id = v.patient_id
        WHERE ib.status = 'paid'" . sprintf($voidSql, 'ib') . "
          AND ib.paid_at >= ? AND ib.paid_at < ? AND ib.paid_by_id = ?
        ORDER BY ib.paid_at LIMIT $perStreamCap
    ", [$winStart, $winEnd, $userId]);

    // ---- ER service bills. Patient joined DIRECTLY (patient_id on the row). --
    $run("
        SELECT e.invoice_number AS doc_no, 'ER Service' AS type,
               p.name AS patient, e.payment_method, e.paid_at,
               e.paid_amount AS amount, e.paid_amount AS face,
               e.voided_at, NULL AS note
        FROM er_bills e
        JOIN patients p ON p.id = e.patient_id
        WHERE e.status = 'paid'" . sprintf($voidSql, 'e') . "
          AND e.paid_at >= ? AND e.paid_at < ? AND e.paid_by_id = ?
        ORDER BY e.paid_at LIMIT $perStreamCap
    ", [$winStart, $winEnd, $userId]);

    // ---- Procedure bills. Patient joined directly. -------------------------
    $run("
        SELECT pb.invoice_number AS doc_no, 'Procedure' AS type,
               p.name AS patient, pb.payment_method, pb.paid_at,
               pb.paid_amount AS amount, pb.paid_amount AS face,
               pb.voided_at, NULL AS note
        FROM procedure_bills pb
        JOIN patients p ON p.id = pb.patient_id
        WHERE pb.status = 'paid'" . sprintf($voidSql, 'pb') . "
          AND pb.paid_at >= ? AND pb.paid_at < ? AND pb.paid_by_id = ?
        ORDER BY pb.paid_at LIMIT $perStreamCap
    ", [$winStart, $winEnd, $userId]);

    // ---- Dental package payments. Money is `amount`; no paid_amount exists. --
    // Patient via the account, which is where the case (and the dentist) live.
    $run("
        SELECT dp.receipt_number AS doc_no, 'Dental' AS type,
               p.name AS patient, dp.payment_method, dp.paid_at,
               dp.amount AS amount, dp.amount AS face,
               dp.voided_at, da.title AS note
        FROM dental_procedure_payments dp
        JOIN dental_procedure_accounts da ON da.id = dp.account_id
        JOIN patients p ON p.id = da.patient_id
        WHERE dp.status = 'paid'" . sprintf($voidSql, 'dp') . "
          AND dp.paid_at >= ? AND dp.paid_at < ? AND dp.paid_by_id = ?
        ORDER BY dp.paid_at LIMIT $perStreamCap
    ", [$winStart, $winEnd, $userId]);

    // ---- IPD advances. No status column — voiding is the only state. --------
    // A REFUND is money leaving the drawer, so it carries a NEGATIVE amount
    // here for the same reason the tally folds it in negative.
    $run("
        SELECT adv.receipt_number AS doc_no,
               CASE WHEN adv.direction = 'REFUND' THEN 'Advance return' ELSE 'Advance' END AS type,
               p.name AS patient, adv.payment_method, adv.paid_at,
               CASE WHEN adv.direction = 'REFUND' THEN -adv.amount ELSE adv.amount END AS amount,
               adv.amount AS face,
               adv.voided_at,
               CASE WHEN adv.direction = 'REFUND' THEN 'Excess returned at discharge' END AS note
        FROM ipd_advances adv
        JOIN ipd_admissions ia ON ia.id = adv.admission_id
        JOIN visits v ON v.id = ia.visit_id
        JOIN patients p ON p.id = v.patient_id
        WHERE 1 = 1" . sprintf($voidSql, 'adv') . "
          AND adv.paid_at >= ? AND adv.paid_at < ? AND adv.paid_by_id = ?
        ORDER BY adv.paid_at LIMIT $perStreamCap
    ", [$winStart, $winEnd, $userId]);

    // ---- Cash refunds. Dated on created_at, NOT paid_at, and attributed to
    // the drawer the cash came out of. Both quirks match the tally exactly.
    $drawerExpr = column_exists($pdo, 'refunds', 'paid_out_by_id')
        ? 'COALESCE(r.paid_out_by_id, r.generated_by_id)'
        : 'r.generated_by_id';
    $run("
        SELECT r.refund_number AS doc_no, 'Refund' AS type,
               p.name AS patient, 'cash' AS payment_method, r.created_at AS paid_at,
               -r.amount AS amount, r.amount AS face,
               r.voided_at, r.reason AS note
        FROM refunds r
        JOIN bills b ON b.id = r.bill_id
        JOIN visits v ON v.id = b.visit_id
        JOIN patients p ON p.id = v.patient_id
        WHERE r.refund_mode = 'cash'" . sprintf($voidSql, 'r') . "
          AND r.created_at >= ? AND r.created_at < ? AND $drawerExpr = ?
        ORDER BY r.created_at LIMIT $perStreamCap
    ", [$winStart, $winEnd, $userId]);

    // ---- Filters, applied in PHP so every stream is filtered identically ----
    $type = trim((string) ($opts['type'] ?? ''));
    if ($type !== '' && $type !== 'ALL') {
        $rows = array_values(array_filter($rows, fn($r) => $r['type'] === $type));
    }
    $mode = trim((string) ($opts['mode'] ?? ''));
    if ($mode === 'cash' || $mode === 'online') {
        $rows = array_values(array_filter($rows, fn($r) => $mode === 'cash'
            ? $r['payment_method'] === 'cash'
            : $r['payment_method'] !== 'cash'));
    }
    $q = trim((string) ($opts['q'] ?? ''));
    if ($q !== '') {
        $needle = mb_strtolower($q);
        $rows = array_values(array_filter($rows, fn($r) =>
            mb_strpos(mb_strtolower((string) $r['patient']), $needle) !== false
            || mb_strpos(mb_strtolower((string) $r['doc_no']), $needle) !== false));
    }

    // Chronological across every stream — the order a drawer actually filled.
    usort($rows, fn($a, $b) => strcmp((string) $a['paid_at'], (string) $b['paid_at']));

    // Totals over what is DISPLAYED, excluding voided rows: a voided document
    // may be visible for traceability but it never moved money.
    //
    // Refunds are kept OUT of cash/online and returned separately, because that
    // is exactly how the tally splits them: cash_total is money IN, and the
    // refund is subtracted afterwards into net_collected / expected_cash.
    // Folding it into 'cash' here would make these totals disagree with
    // cash_total by precisely the refund — the drift this function exists to
    // make impossible.
    $cash = $online = $refund = 0.0;
    foreach ($rows as $r) {
        if ($r['voided_at'] !== null) {
            continue;
        }
        if ($r['type'] === 'Refund') {
            $refund += abs((float) $r['amount']);
            continue;
        }
        if ($r['payment_method'] === 'cash') {
            $cash += (float) $r['amount'];
        } else {
            $online += (float) $r['amount'];
        }
    }

    return ['rows' => $rows, 'cash' => round($cash, 2), 'online' => round($online, 2),
            'refund' => round($refund, 2),
            'net' => round($cash + $online - $refund, 2), 'capped' => $capped];
}

/**
 * Money in this cashier's window that day_cash_tally() does NOT count, and why.
 *
 * The admin's real question when a closing looks wrong is "what is missing?",
 * not "what is here?" — so this answers it directly. The three checks are the
 * ones tools/diag_day_closing.php already hunts, lifted out of a plain-text
 * developer script and into the page the admin actually uses, and extended to
 * the streams that script never covered.
 *
 * Read-only and advisory: nothing here changes a tally or a closing. An empty
 * return means the day is clean, and the caller should render nothing at all.
 */
function day_uncounted_rows(PDO $pdo, string $date, int $userId): array {
    [$winStart, $winEnd] = business_day_window($pdo, $date);
    $out = [];

    $probe = function (string $sql, array $args) use ($pdo, &$out) {
        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($args);
            foreach ($stmt->fetchAll() as $r) {
                $out[] = $r;
            }
        } catch (Throwable $e) {
            // Table absent on this database — nothing to report for it.
        }
    };

    // [1] Partial discharge payments stranded at status='finalized' with the
    // admission never closed out. The tally DOES count these (cash reached the
    // drawer), but they are the rows most likely to look wrong on a slip, so
    // they are surfaced with their full total for context.
    $probe("
        SELECT ab.invoice_number AS doc_no, 'Admission' AS stream,
               p.name AS patient, ab.paid_amount AS amount, ab.grand_total AS face,
               'Partial payment — write-off not yet approved' AS why
        FROM admission_bills ab
        JOIN admissions a ON a.id = ab.admission_id
        JOIN visits v ON v.id = a.visit_id
        JOIN patients p ON p.id = v.patient_id
        WHERE ab.status = 'finalized' AND ab.paid_amount > 0 AND ab.voided_at IS NULL
          AND ab.paid_at >= ? AND ab.paid_at < ? AND ab.paid_by_id = ?
        ORDER BY ab.paid_at
    ", [$winStart, $winEnd, $userId]);

    // [2] Paid rows in this window with NO drawer attribution. These belong to
    // nobody's shift and are counted for nobody — real money that will never
    // appear on any closing until paid_by_id is set. Not user-scoped, because
    // an orphan by definition has no user to scope it to.
    foreach ([['bills', 'Consultation'], ['admission_bills', 'Admission'],
              ['er_bills', 'ER Service'], ['procedure_bills', 'Procedure'],
              ['ipd_bills', 'IPD']] as [$tbl, $label]) {
        $probe("
            SELECT invoice_number AS doc_no, ? AS stream, NULL AS patient,
                   paid_amount AS amount, paid_amount AS face,
                   'No drawer attribution — counted for nobody' AS why
            FROM `$tbl`
            WHERE status IN ('paid', 'finalized') AND voided_at IS NULL
              AND paid_amount > 0
              AND paid_at >= ? AND paid_at < ?
              AND (paid_by_id IS NULL OR paid_by_id = 0)
            ORDER BY paid_at
        ", [$label, $winStart, $winEnd]);
    }

    // [3] This cashier's money paid on the calendar date but OUTSIDE the
    // business-day window — it lands on the neighbouring closing instead, which
    // is the single most confusing way for a slip to look short.
    foreach ([['bills', 'Consultation'], ['admission_bills', 'Admission'],
              ['er_bills', 'ER Service'], ['procedure_bills', 'Procedure'],
              ['ipd_bills', 'IPD']] as [$tbl, $label]) {
        $probe("
            SELECT invoice_number AS doc_no, ? AS stream, NULL AS patient,
                   paid_amount AS amount, paid_amount AS face,
                   CONCAT('Paid ', DATE_FORMAT(paid_at, '%H:%i'),
                          ' — outside this business day, lands on another closing') AS why
            FROM `$tbl`
            WHERE status IN ('paid', 'finalized') AND voided_at IS NULL
              AND paid_amount > 0 AND paid_by_id = ?
              AND DATE(paid_at) = ?
              AND NOT (paid_at >= ? AND paid_at < ?)
            ORDER BY paid_at
        ", [$label, $userId, $date, $winStart, $winEnd]);
    }

    return $out;
}

// Cheap schema probe so code tolerates a migration not being run yet. Cached per
// (table, column) for the request. Returns false on any error (missing table etc).
function column_exists(PDO $pdo, string $table, string $column): bool {
    static $cache = [];
    $key = $table . '.' . $column;
    // array_key_exists, NOT isset: isset() is false for a cached `false`, so a
    // column that does NOT exist was re-probed on every call — and a missing
    // column is precisely the migration-pending case this function exists for,
    // i.e. the one that ran hottest. information_schema is materialised at
    // query time by opening table definitions, so on shared hosting each of
    // those probes is expensive and they land on the money pages.
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }
    try {
        $stmt = $pdo->prepare('SELECT 1 FROM information_schema.columns
                               WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ? LIMIT 1');
        $stmt->execute([$table, $column]);
        return $cache[$key] = (bool) $stmt->fetchColumn();
    } catch (Throwable $e) {
        return $cache[$key] = false;
    }
}

// Drawer-holding receptionists: every ACTIVE user whose EFFECTIVE permissions
// include RECEPTION_CLOSE_DAY (role default ∪ per-user grant, minus per-user
// revoke). This is the permission-driven "who runs a cash drawer" signal — the
// base_role enum was collapsed to ADMIN/DOCTOR/STAFF, so role name no longer
// identifies receptionists. Returns [['id'=>.., 'name'=>..], ...] ordered by name.
function receptionists_with_drawer(PDO $pdo): array {
    $sql = "
        SELECT u.id, u.name
        FROM users u
        WHERE u.is_active = 1
          AND (
            EXISTS (
                SELECT 1 FROM role_permissions rp
                JOIN permissions p ON p.id = rp.permission_id
                WHERE rp.base_role = u.base_role AND p.`key` = 'RECEPTION_CLOSE_DAY'
            )
            OR EXISTS (
                SELECT 1 FROM user_permission_overrides o
                JOIN permissions p ON p.id = o.permission_id
                WHERE o.user_id = u.id AND p.`key` = 'RECEPTION_CLOSE_DAY' AND o.granted = 1
            )
          )
          AND NOT EXISTS (
                SELECT 1 FROM user_permission_overrides o
                JOIN permissions p ON p.id = o.permission_id
                WHERE o.user_id = u.id AND p.`key` = 'RECEPTION_CLOSE_DAY' AND o.granted = 0
          )
        ORDER BY u.name
    ";
    try {
        return $pdo->query($sql)->fetchAll();
    } catch (Throwable $e) {
        return [];
    }
}

// True if this user currently holds a cash drawer (effective RECEPTION_CLOSE_DAY).
function user_holds_drawer(PDO $pdo, int $userId): bool {
    if ($userId <= 0) {
        return false;
    }
    foreach (receptionists_with_drawer($pdo) as $r) {
        if ((int) $r['id'] === $userId) {
            return true;
        }
    }
    return false;
}

// Which drawer a CASH refund should be charged to. Normally the receptionist who
// took the ORIGINAL payment (bills.paid_by_id), collected minutes earlier — even
// when a doctor/admin clicks Refund. Returns that user id when it is a valid
// drawer holder, else null to signal "the clicker must pick a receptionist".
function resolve_refund_drawer(PDO $pdo, array $bill, int $clickerId): ?int {
    $originalPayer = (int) ($bill['paid_by_id'] ?? 0);
    if ($originalPayer > 0 && user_holds_drawer($pdo, $originalPayer)) {
        return $originalPayer;
    }
    // Fall back to the clicker only when THEY hold a drawer (the receptionist is
    // refunding at their own counter). Otherwise null → the form prompts for a payer.
    if (user_holds_drawer($pdo, $clickerId)) {
        return $clickerId;
    }
    return null;
}

// A receptionist's unclosed BUSINESS days within the last $lookback days that had
// money movement (so we don't nag about days they weren't working). Newest first.
// Each entry: ['date'=>Y-m-d, 'expected_cash'=>float, 'age_days'=>int]. Excludes
// the live business day only when $includeToday is false.
function unclosed_business_days(PDO $pdo, int $userId, int $lookback = 5, bool $includeToday = true): array {
    $todayBiz = business_day($pdo);
    $out = [];
    for ($i = ($includeToday ? 0 : 1); $i <= $lookback; $i++) {
        $date = date('Y-m-d', strtotime($todayBiz . " -{$i} day"));
        if (day_closing($pdo, $date, $userId)) {
            continue;   // already closed
        }
        $tally = day_cash_tally($pdo, $date, $userId);
        $hadMoney = ($tally['cash_count'] + $tally['online_count'] + $tally['cash_refund_count'] + $tally['expense_count']) > 0;
        if (!$hadMoney) {
            continue;   // nothing to close on that day
        }
        $out[] = [
            'date'          => $date,
            'expected_cash' => (float) $tally['expected_cash'],
            'age_days'      => $i,
        ];
    }
    return $out;   // already newest-first (i grows into the past)
}

// One user's closing row for a date, or null while their shift is still open.
function day_closing(PDO $pdo, string $date, int $userId): ?array {
    $stmt = $pdo->prepare('SELECT * FROM shift_closings WHERE closing_date = ? AND cashier_id = ?');
    $stmt->execute([$date, $userId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

// Guard for money-moving actions: once THIS USER has closed their shift for a
// date, their own payments/refunds/expenses on that date are refused so the
// signed tally can never drift. Other receptionists are unaffected. Returns an
// error string to surface, or null when the user's shift is open. Tolerates
// the migration not being run yet (table missing → treat as open).
function require_day_open(PDO $pdo, ?string $date = null, ?int $userId = null): ?string {
    // Default to the BUSINESS day (cutoff-aware) so a payment taken at 00:30
    // maps to the shift that is still open, not a fresh calendar day.
    $date = $date ?: business_day($pdo);
    $userId = $userId ?: (int) ($_SESSION['user_id'] ?? 0);
    if ($userId <= 0) {
        return null;
    }
    try {
        $closing = day_closing($pdo, $date, $userId);
    } catch (PDOException $e) {
        return null;
    }
    if ($closing) {
        return 'Your shift for ' . date('d/m/Y', strtotime($date)) . ' is closed (slip '
             . $closing['closing_number'] . ') — your payments and refunds for that day are locked. '
             . 'To correct the count, edit the closing itself on the Day Closing page.';
    }
    return null;
}

// ============================================================================
// Admin VOID for billable actions (soft-void, mirrors the expenses void).
// A voided row keeps its number for audit but drops out of every money
// calculation. Each void:
//   * refuses if the payment's shift is already closed (signed tally) — the
//     void would change that day's counted cash;
//   * stamps voided_at / voided_by_id / void_reason;
//   * writes an audit_logs entry;
//   * reverses any side effects on other tables (write-off patient rollup).
//
// Returns [ok(bool), message(string)]. Callers gate on FINANCIAL_VOID_BILL.
// Requires the add_void_actions.sql migration; tolerates it being unrun by
// reporting a clean error rather than throwing.
// ============================================================================

// ---- Payout lock -----------------------------------------------------------
// A doctor payout freezes the money it paid out, and the owner's rule is that
// refunds and voids happen the same day or not at all. So once a bill is on a
// payout (draft or settled) it can no longer be voided, and nothing can be
// refunded or un-refunded against a period a payout already covers. Wrong
// payout? An admin deletes it (doctor_payouts.php "Delete and redo") and the
// bill is free again. Both helpers return null when the payout tables are
// absent, so an unmigrated database behaves exactly as before.

// Number of the payout this bill's earning line is on, or null.
// $kind: 'OPD' (bills.id) or 'PROCEDURE' (procedure_bills.id).
function bill_payout_number(PDO $pdo, string $kind, int $id): ?string {
    try {
        $match = $kind === 'PROCEDURE'
            ? "l.source_type = 'PROCEDURE' AND l.source_id IN (SELECT i.id FROM procedure_bill_items i WHERE i.procedure_bill_id = ?)"
            : "l.source_type = 'OPD' AND l.source_id = ?";
        $q = $pdo->prepare("
            SELECT p.payout_number
            FROM doctor_payout_lines l
            JOIN doctor_payouts p ON p.id = l.payout_id
            WHERE l.line_kind = 'EARNING' AND p.status <> 'voided' AND $match
            LIMIT 1
        ");
        $q->execute([$id]);
        $n = $q->fetchColumn();
        return $n ? (string) $n : null;
    } catch (PDOException $e) {
        return null;
    }
}

// Number of a payout whose period already covers this OPD bill's paid date for
// its doctor, or null. Catches the bill that has NO line (refunded in full), which
// bill_payout_number() cannot see, so its refund cannot be voided back to life.
function bill_period_payout(PDO $pdo, int $billId): ?string {
    try {
        $q = $pdo->prepare("
            SELECT p.payout_number
            FROM bills b
            JOIN visits v ON v.id = b.visit_id
            JOIN doctor_payouts p ON p.doctor_id = v.doctor_id AND p.status IN ('draft', 'paid')
                 AND DATE(b.paid_at) BETWEEN p.period_start AND p.period_end
                 AND p.created_at >= b.paid_at   -- a payout run BEFORE the bill was paid never saw it
            WHERE b.id = ?
            LIMIT 1
        ");
        $q->execute([$billId]);
        $n = $q->fetchColumn();
        return $n ? (string) $n : null;
    } catch (PDOException $e) {
        return null;
    }
}

// Void a consultation bill (`bills`). The whole visit's money reverses because
// every cash/revenue read filters status='paid' or the new voided_at IS NULL.
function void_bill(PDO $pdo, int $billId, int $userId, string $reason): array {
    $reason = trim($reason);
    if ($reason === '') {
        return [false, 'A void needs a reason.'];
    }
    $stmt = $pdo->prepare('SELECT b.id, b.invoice_number, b.status, b.paid_at, b.paid_by_id, b.created_by_id, b.voided_at
                           FROM bills b WHERE b.id = ?');
    $stmt->execute([$billId]);
    $bill = $stmt->fetch();
    if (!$bill) {
        return [false, 'Invoice not found.'];
    }
    if (!array_key_exists('voided_at', $bill)) {
        return [false, 'Void is not available yet — run the add_void_actions.sql migration first.'];
    }
    if ($bill['voided_at'] !== null) {
        return [false, 'This invoice is already voided.'];
    }
    if ($pn = bill_payout_number($pdo, 'OPD', $billId)) {
        return [false, "This invoice is already on doctor payout $pn and cannot be voided. An admin must delete that payout first."];
    }
    // Any refund already raised against this bill must be voided first, else the
    // net-collected math (paid − refunded) would go inconsistent.
    $rf = $pdo->prepare('SELECT COUNT(*) FROM refunds WHERE bill_id = ? AND voided_at IS NULL');
    $rf->execute([$billId]);
    if ((int) $rf->fetchColumn() > 0) {
        return [false, 'Void the refund(s) on this invoice first, then void the invoice.'];
    }
    // Shift lock: attribute to the collector's shift on the paid date.
    if ($bill['status'] === 'paid' && $bill['paid_at']) {
        $lockDate = date('Y-m-d', strtotime($bill['paid_at']));
        $lockUser = (int) ($bill['paid_by_id'] ?: $bill['created_by_id']);
        $dayLock = require_day_open($pdo, $lockDate, $lockUser);
        if ($dayLock) {
            return [false, $dayLock . ' Voiding this invoice would change that day\'s signed tally.'];
        }
    }
    $upd = $pdo->prepare('UPDATE bills SET voided_at = NOW(), voided_by_id = ?, void_reason = ? WHERE id = ? AND voided_at IS NULL');
    $upd->execute([$userId, $reason, $billId]);
    if ($upd->rowCount() !== 1) {
        return [false, 'Could not void the invoice (already voided?).'];
    }
    audit_log($pdo, 'bill_voided', "Voided invoice {$bill['invoice_number']} (bill #$billId) — $reason", $userId);
    void_shift_events($pdo, 'bill', $billId);
    return [true, "Invoice {$bill['invoice_number']} voided. The number is kept for the record."];
}

// Void a refund (`refunds`). Reverses the refund so the invoice's refundable
// balance is restored and cash-refund tallies exclude it.
function void_refund(PDO $pdo, int $refundId, int $userId, string $reason): array {
    $reason = trim($reason);
    if ($reason === '') {
        return [false, 'A void needs a reason.'];
    }
    // paid_out_by_id may be absent if the add_refund_paid_out_by.sql migration
    // hasn't run yet — select it defensively so an unmigrated DB still voids.
    $hasDrawerCol = column_exists($pdo, 'refunds', 'paid_out_by_id');
    $drawerSelect = $hasDrawerCol ? 'paid_out_by_id, ' : '';
    $stmt = $pdo->prepare("SELECT id, bill_id, refund_number, refund_mode, created_at, generated_by_id, {$drawerSelect}voided_at
                           FROM refunds WHERE id = ?");
    $stmt->execute([$refundId]);
    $r = $stmt->fetch();
    if (!$r) {
        return [false, 'Refund not found.'];
    }
    if (!array_key_exists('voided_at', $r)) {
        return [false, 'Void is not available yet — run the add_void_actions.sql migration first.'];
    }
    if ($r['voided_at'] !== null) {
        return [false, 'This refund is already voided.'];
    }
    if (!empty($r['bill_id']) && ($pn = bill_period_payout($pdo, (int) $r['bill_id']))) {
        return [false, "The doctor's payout $pn already covers this invoice's date, so the refund cannot be voided. An admin must delete that payout first."];
    }
    // A cash refund left a specific drawer — refuse if THAT receptionist's shift
    // is closed (their signed tally already accounts for the refund). The drawer
    // is paid_out_by_id, falling back to the generator for legacy/NULL rows.
    if ($r['refund_mode'] === 'cash' && $r['created_at']) {
        $lockDate = date('Y-m-d', strtotime($r['created_at']));
        $drawerId = (int) (($r['paid_out_by_id'] ?? null) ?: $r['generated_by_id']);
        $dayLock = require_day_open($pdo, $lockDate, $drawerId);
        if ($dayLock) {
            return [false, $dayLock . ' Voiding this refund would change that day\'s signed tally.'];
        }
    }
    $upd = $pdo->prepare('UPDATE refunds SET voided_at = NOW(), voided_by_id = ?, void_reason = ? WHERE id = ? AND voided_at IS NULL');
    $upd->execute([$userId, $reason, $refundId]);
    if ($upd->rowCount() !== 1) {
        return [false, 'Could not void the refund (already voided?).'];
    }
    audit_log($pdo, 'refund_voided', "Voided refund {$r['refund_number']} (#$refundId) — $reason", $userId);
    void_shift_events($pdo, 'refund', $refundId);
    return [true, "Refund {$r['refund_number']} voided. The number is kept for the record."];
}

// Void an admission bill (`admission_bills`). Reverses the admission invoice and,
// if it carried an approved write-off, backs the patient unpaid rollup out too.
function void_admission_bill(PDO $pdo, int $admBillId, int $userId, string $reason): array {
    $reason = trim($reason);
    if ($reason === '') {
        return [false, 'A void needs a reason.'];
    }
    $stmt = $pdo->prepare('SELECT ab.id, ab.invoice_number, ab.status, ab.paid_at, ab.paid_by_id,
                                  ab.finalized_by_id, ab.write_off_amount, ab.admission_id, ab.voided_at,
                                  a.patient_id
                           FROM admission_bills ab
                           JOIN admissions a ON a.id = ab.admission_id
                           WHERE ab.id = ?');
    $stmt->execute([$admBillId]);
    $ab = $stmt->fetch();
    if (!$ab) {
        return [false, 'Admission bill not found.'];
    }
    if (!array_key_exists('voided_at', $ab)) {
        return [false, 'Void is not available yet — run the add_void_actions.sql migration first.'];
    }
    if ($ab['voided_at'] !== null) {
        return [false, 'This admission bill is already voided.'];
    }
    if ($ab['status'] === 'paid' && $ab['paid_at']) {
        $lockDate = date('Y-m-d', strtotime($ab['paid_at']));
        $lockUser = (int) ($ab['paid_by_id'] ?: $ab['finalized_by_id']);
        $dayLock = require_day_open($pdo, $lockDate, $lockUser);
        if ($dayLock) {
            return [false, $dayLock . ' Voiding this admission bill would change that day\'s signed tally.'];
        }
    }
    $pdo->beginTransaction();
    try {
        $upd = $pdo->prepare('UPDATE admission_bills SET voided_at = NOW(), voided_by_id = ?, void_reason = ? WHERE id = ? AND voided_at IS NULL');
        $upd->execute([$userId, $reason, $admBillId]);
        if ($upd->rowCount() !== 1) {
            $pdo->rollBack();
            return [false, 'Could not void the admission bill (already voided?).'];
        }
        // Reverse the patient unpaid rollup for any write-off this bill drove.
        $woAmt = (float) ($ab['write_off_amount'] ?? 0);
        if ($woAmt > 0) {
            $pdo->prepare('UPDATE patients
                              SET unpaid_total = GREATEST(0, unpaid_total - ?),
                                  unpaid_count = GREATEST(0, unpaid_count - 1)
                              WHERE id = ?')
                ->execute([$woAmt, (int) $ab['patient_id']]);
            // Clear the flag if nothing unpaid remains.
            $pdo->prepare('UPDATE patients SET unpaid_flag = 0 WHERE id = ? AND unpaid_total <= 0')
                ->execute([(int) $ab['patient_id']]);
        }
        audit_log($pdo, 'admission_bill_voided', "Voided admission bill {$ab['invoice_number']} (#$admBillId) — $reason", $userId);
        void_shift_events($pdo, 'admission_bill', $admBillId);
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        error_log('[void_admission_bill] ' . $e->getMessage());
        return [false, 'Could not void the admission bill. Please try again.'];
    }
    return [true, "Admission bill {$ab['invoice_number']} voided. The number is kept for the record."];
}

// Void an ER walk-in bill (`er_bills`). Reverses the bill so its cash drops out
// of the tally. Refused if the payer's shift is already closed (their signed
// tally already counted it). Mirrors void_refund / void_admission_bill.
function void_er_bill(PDO $pdo, int $erBillId, int $userId, string $reason): array {
    $reason = trim($reason);
    if ($reason === '') {
        return [false, 'A void needs a reason.'];
    }
    $stmt = $pdo->prepare('SELECT id, invoice_number, status, paid_at, paid_by_id, created_by_id, voided_at
                           FROM er_bills WHERE id = ?');
    $stmt->execute([$erBillId]);
    $eb = $stmt->fetch();
    if (!$eb) {
        return [false, 'ER bill not found.'];
    }
    if ($eb['voided_at'] !== null) {
        return [false, 'This ER bill is already voided.'];
    }
    if ($eb['status'] === 'paid' && $eb['paid_at']) {
        $lockDate = date('Y-m-d', strtotime($eb['paid_at']));
        $lockUser = (int) ($eb['paid_by_id'] ?: $eb['created_by_id']);
        $dayLock = require_day_open($pdo, $lockDate, $lockUser);
        if ($dayLock) {
            return [false, $dayLock . ' Voiding this ER bill would change that day\'s signed tally.'];
        }
    }
    $pdo->beginTransaction();
    try {
        $upd = $pdo->prepare("UPDATE er_bills SET status = 'voided', voided_at = NOW(), voided_by_id = ?, void_reason = ? WHERE id = ? AND voided_at IS NULL");
        $upd->execute([$userId, $reason, $erBillId]);
        if ($upd->rowCount() !== 1) {
            $pdo->rollBack();
            return [false, 'Could not void the ER bill (already voided?).'];
        }
        audit_log($pdo, 'er_bill_voided', "Voided ER bill {$eb['invoice_number']} (#$erBillId) — $reason", $userId);
        void_shift_events($pdo, 'er_bill', $erBillId);
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        error_log('[void_er_bill] ' . $e->getMessage());
        return [false, 'Could not void the ER bill. Please try again.'];
    }
    return [true, "ER bill {$eb['invoice_number']} voided. The number is kept for the record."];
}

// Void a procedure bill — same contract and day-lock rule as void_er_bill().
// The invoice number is retained (never reissued) so the series stays auditable.
function void_procedure_bill(PDO $pdo, int $procBillId, int $userId, string $reason): array {
    $reason = trim($reason);
    if ($reason === '') {
        return [false, 'A void needs a reason.'];
    }
    $stmt = $pdo->prepare('SELECT id, invoice_number, status, paid_at, paid_by_id, created_by_id, voided_at
                           FROM procedure_bills WHERE id = ?');
    $stmt->execute([$procBillId]);
    $pb = $stmt->fetch();
    if (!$pb) {
        return [false, 'Procedure bill not found.'];
    }
    if ($pb['voided_at'] !== null) {
        return [false, 'This procedure bill is already voided.'];
    }
    if ($pn = bill_payout_number($pdo, 'PROCEDURE', $procBillId)) {
        return [false, "This procedure bill is already on doctor payout $pn and cannot be voided. An admin must delete that payout first."];
    }
    // Voiding a settled bill changes a day's cash position — blocked once that
    // cashier's day is closed and signed.
    if ($pb['status'] === 'paid' && $pb['paid_at']) {
        $lockDate = date('Y-m-d', strtotime($pb['paid_at']));
        $lockUser = (int) ($pb['paid_by_id'] ?: $pb['created_by_id']);
        $dayLock = require_day_open($pdo, $lockDate, $lockUser);
        if ($dayLock) {
            return [false, $dayLock . ' Voiding this procedure bill would change that day\'s signed tally.'];
        }
    }
    $pdo->beginTransaction();
    try {
        $upd = $pdo->prepare("UPDATE procedure_bills SET status = 'voided', voided_at = NOW(), voided_by_id = ?, void_reason = ? WHERE id = ? AND voided_at IS NULL");
        $upd->execute([$userId, $reason, $procBillId]);
        if ($upd->rowCount() !== 1) {
            $pdo->rollBack();
            return [false, 'Could not void the procedure bill (already voided?).'];
        }
        audit_log($pdo, 'procedure_bill_voided', "Voided procedure bill {$pb['invoice_number']} (#$procBillId) — $reason", $userId);
        void_shift_events($pdo, 'procedure_bill', $procBillId);
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        error_log('[void_procedure_bill] ' . $e->getMessage());
        return [false, 'Could not void the procedure bill. Please try again.'];
    }
    return [true, "Procedure bill {$pb['invoice_number']} voided. The number is kept for the record."];
}

// ============================================================================
// DOCTOR / CLINIC REVENUE SPLIT  (single source of truth — added 2026-07-26)
//
// THE RULE (confirmed 2026-07-26): tax comes off the FULL amount FIRST, and
// whatever remains is split by the doctor's share %.
//
//     Rs 100 fee, 10% tax, 70/30 split
//       -> tax     10   (deposited by the clinic)
//       -> remainder 90
//       -> doctor  63   (70% of 90)
//       -> clinic  27   (30% of 90)
//
// This UNIFIES two rules that used to disagree. Consultations always worked
// this way (add_consult_revenue_share.sql). doctor_procedures documented the
// OPPOSITE (split first, then withhold tax from the doctor's share only),
// which quietly left the clinic paying tax on the doctor's behalf out of its
// own share. Procedures have never been billed — zero transactions — so the
// rules were unified at the only moment it was free to do so.
//
// Use this function EVERYWHERE a share is computed. It replaces the SQL
// expression that was copy-pasted into dashboard.php (x2), doctor.php and
// doctor_analytics.php — four places that had to be edited in lockstep or a
// doctor's dashboard would disagree with their payout statement.
//
// Returns floats, unrounded. Round at the point of DISPLAY, not here, so a
// month's worth of lines does not accumulate rounding drift. The payout engine
// (Phase 6) snapshots these figures per line at disbursement time.
// ============================================================================
// $disposables (added 2026-07-27, procedures only) is a CLINIC COST recovered
// off the top BEFORE tax and before the split — the confirmed three-step rule:
//   1. deduct disposables   2. tax the remainder   3. split what's left
// The patient's total never changes; this only decides how the money already
// collected is carved up. Consultations and daily rounds pass 0 and behave
// exactly as before. The clinic keeps the disposables back, so it is added to
// the clinic's side and the four parts still re-sum to gross:
//   disposables + tax + doctor + clinic == gross
function doctor_split(float $amount, float $sharePct, bool $hasTax, float $taxPct, float $disposables = 0.0): array {
    // Guard rails: a negative amount, or percentages outside 0-100, are data
    // errors rather than arithmetic ones. Clamp instead of throwing so a single
    // bad row cannot take down a whole monthly report.
    $amount   = max(0.0, $amount);
    $sharePct = min(100.0, max(0.0, $sharePct));
    $taxPct   = $hasTax ? min(100.0, max(0.0, $taxPct)) : 0.0;
    // Never let supplies exceed what was collected: a mis-keyed cost must not
    // manufacture a negative tax or claw money out of the doctor's other lines.
    $disposables = min($amount, max(0.0, $disposables));

    $divisible = $amount - $disposables;          // step 1
    $tax       = $divisible * $taxPct / 100;      // step 2
    $remainder = $divisible - $tax;
    $doctor    = $remainder * $sharePct / 100;    // step 3
    $clinic    = $remainder - $doctor;   // subtraction, not a second %, so the
                                         // parts always re-sum to $amount

    return [
        'gross'       => $amount,
        'disposables' => $disposables,
        'tax'         => $tax,
        'doctor'      => $doctor,
        // The recovered cost belongs to the clinic, so callers that add up
        // clinic income don't have to know about disposables separately.
        'clinic'      => $clinic + $disposables,
        // The clinic's margin with the cost recovery stripped back out, for
        // reports that want to show cost and margin as separate lines.
        'clinic_net'  => $clinic,
    ];
}

// The same rule expressed as SQL, for set-based aggregation where looping in
// PHP would be wasteful (monthly reports over thousands of bills).
//
// $amt/$share/$hasTax/$tax are COLUMN EXPRESSIONS, not values — e.g.
//   doctor_split_sql('b.paid_amount', 'dr.consult_share_pct', 'dr.consult_has_tax', 'dr.consult_tax_pct')
// Never pass user input here; these are hardcoded column names at every call
// site and must stay that way.
//
// Keep this in lockstep with doctor_split() above. If the rule ever changes,
// both must change together — that is the price of having a SQL form at all.
// The two DID drift once (this form clamped only $disposables while the PHP
// form clamped all four inputs), which put the Doctor Share Statement and the
// P&L quietly at odds on identical rows. tools/diag_doctor_split_parity.php
// now asserts the two agree over live rows; run it after touching either.
// $disposables is an optional 5th COLUMN EXPRESSION (procedures only). It is
// LAST and defaulted to the literal '0' so all pre-existing 4-argument call
// sites keep their exact previous behaviour — with '0' the arithmetic below
// reduces to plain tax-first-then-split.
//
// Parts: 'tax' | 'doctor' | 'clinic' | 'clinic_net' | 'disposables'.
// 'clinic' INCLUDES the recovered cost (mirrors doctor_split()'s 'clinic');
// 'clinic_net' excludes it. disposables + tax + doctor + clinic_net == amt.
function doctor_split_sql(string $amt, string $share, string $hasTax, string $tax, string $part = 'doctor', string $disposables = '0'): string {
    // ------------------------------------------------------------------
    // The arguments are interpolated straight into SQL, so validate them.
    // ------------------------------------------------------------------
    // Every legitimate call site passes a hardcoded column expression, and the
    // comment above has said "never pass user input here" since this function
    // was written. A comment is not an enforcement mechanism: one refactor that
    // plumbs a report parameter (a $from/$to/$doctorId off the query string)
    // into any of these arguments is SQL injection against a database holding
    // every patient record and the whole money trail — and because the fragment
    // is built BEFORE the enclosing statement is prepared, the surrounding
    // prepared statement offers no protection at all.
    //
    // The allow-list is a character class plus a keyword check rather than a
    // list of known column names: the legitimate inputs include qualified
    // names, numeric literals, COALESCE(...) wrappers and arithmetic, and
    // enumerating those would break a valid call site the first time a report
    // grew a new column.
    //
    // A character class ALONE is not enough, and it is worth being explicit
    // about why. Column expressions legitimately need spaces and '-' (for
    // "COALESCE(a, 0) - b"), but allowing both is also all that
    // "1 UNION SELECT password FROM users" and the "--" comment marker need.
    // So the class excludes quotes, semicolons, backslashes and '#', and the
    // two checks after it reject SQL comment markers and statement keywords
    // that have no business in an arithmetic fragment.
    foreach (['amt' => $amt, 'share' => $share, 'hasTax' => $hasTax, 'tax' => $tax, 'disposables' => $disposables] as $name => $expr) {
        $bad = !preg_match('/^[A-Za-z0-9_.,()`* \/+-]+$/', $expr)
            // Comment markers: -- and /* */ both let the rest of the statement
            // be commented away. Note '-' and '/' stay legal on their own.
            || preg_match('/--|\/\*|\*\//', $expr)
            // Statement keywords. \b anchors so a column named "unionised_fee"
            // or "selected_rate" is still accepted.
            || preg_match('/\b(UNION|SELECT|INSERT|UPDATE|DELETE|DROP|ALTER|CREATE|TRUNCATE|GRANT|EXEC|INTO|FROM|WHERE|JOIN|SLEEP|BENCHMARK|LOAD_FILE|OUTFILE)\b/i', $expr);

        if ($bad) {
            throw new InvalidArgumentException(
                "doctor_split_sql(): \$$name is not a column expression. "
                . 'These arguments are interpolated directly into SQL and must be hardcoded column names, never user input.'
            );
        }
    }

    // ------------------------------------------------------------------
    // Clamps — these MUST mirror doctor_split() above, expression for expression.
    // ------------------------------------------------------------------
    // This function previously clamped only $disposables while the PHP form
    // clamped all four inputs, so the two returned different money for the same
    // rows: the Doctor Share Statement (which sums this SQL over the per-line
    // snapshot columns) and the P&L / doctor-facing exposure figure (which uses
    // the PHP form) disagreed, and the per-line exactness the share statement
    // depends on was quietly broken.
    //
    // COALESCE is as important as the range clamp here. These read per-line
    // snapshot columns, and a NULL tax_percent or a NULL disposables would make
    // the WHOLE arithmetic expression NULL in SQL — silently zeroing a doctor's
    // share for that line rather than erroring. PHP has no equivalent trap,
    // which is exactly why the two forms drifted without anyone noticing.
    $amtC   = "GREATEST(0, COALESCE($amt, 0))";
    $shareC = "LEAST(100, GREATEST(0, COALESCE($share, 0)))";
    $taxC   = "LEAST(100, GREATEST(0, COALESCE($tax, 0)))";
    // Clamp the cost to the collected amount, mirroring the PHP guard: a
    // mis-keyed supply cost must never produce a negative divisible base.
    $disp      = "LEAST($amtC, GREATEST(0, COALESCE($disposables, 0)))";
    $divisible = "($amtC - $disp)";                                                    // step 1
    $taxExpr   = "(CASE WHEN $hasTax = 1 THEN $divisible * $taxC / 100 ELSE 0 END)";   // step 2
    $remainder = "($divisible - $taxExpr)";
    // From here on $share is used only through $shareC.
    $share     = $shareC;
    switch ($part) {
        case 'tax':
            return $taxExpr;
        case 'disposables':
            return $disp;
        case 'clinic':
            return "($remainder - $remainder * $share / 100 + $disp)";
        case 'clinic_net':
            return "($remainder - $remainder * $share / 100)";
        case 'doctor':
        default:
            return "($remainder * $share / 100)";                                     // step 3
    }
}

// ============================================================================
// DOCTOR EARNED SHARE FOR A MONTH  (added 2026-07-26)
//
// What a doctor EARNED in a calendar month, so the Doctor Shares disbursement
// can be pre-filled instead of typed from a spreadsheet. Cash basis: keyed off
// when the bill was PAID (b.paid_at), matching how every other money figure in
// this app is recognised.
//
// TWO streams count today:
//   1. OPD consultations — bills joined to visits.doctor_id.
//   2. IPD daily rounds   — ipd_doctor_visits rows flagged is_paid = 1 (the
//      first note of each calendar day), whose visit_charge snapshot is billed
//      to the patient as the CONSULT_VISIT line on the admission's ipd_bill.
//      An in-door patient's consultations ARE the consultant's income and carry
//      the same tax-first split as an OPD consult.
//
// IPD money is recognised when the IPD BILL is paid, not when the round was
// written — a daily round on the 28th that settles on the 2nd belongs to the
// month the money arrived, matching the cash basis used everywhere else.
// Because one bill covers the whole stay, a doctor's rounds are attributed via
// their own visit_charge rows rather than by splitting the bill total.
//
// Still NOT payable: procedures are configured but have never been billed
// (doctor_procedures holds rates, no transaction table writes to them);
// admission_bills.admitting_doctor_id carries no share %; er_bills has no
// doctor at all. When any of those becomes payable, this function is the one
// place to extend.
//
// Returns gross / tax / doctor / clinic plus the bill count. The tax figure is
// what the clinic withholds and deposits — for a doctor who self-deposits
// (consult_has_tax = 0, e.g. DR SALMAN A BAJWA) it is correctly zero, which is
// NOT missing data.
//
// Amounts are unrounded; round at display. Returns zeros (never throws) if the
// consult_share_pct columns or the bills/visits tables are absent.
// ============================================================================
function doctor_earned_for_month(PDO $pdo, int $doctorId, string $month): array {
    $zero = ['gross' => 0.0, 'tax' => 0.0, 'doctor' => 0.0, 'clinic' => 0.0, 'bills' => 0];
    if ($doctorId <= 0 || !preg_match('/^\d{4}-\d{2}$/', $month)) {
        return $zero;
    }
    $start = $month . '-01';
    // Exclusive upper bound: [1st of month, 1st of next month). Avoids both the
    // 23:59:59 gap and any leap/short-month arithmetic.
    $end = date('Y-m-01', strtotime($start . ' +1 month'));

    $doc    = doctor_split_sql('b.paid_amount', 'dr.consult_share_pct', 'dr.consult_has_tax', 'dr.consult_tax_pct', 'doctor');
    $tax    = doctor_split_sql('b.paid_amount', 'dr.consult_share_pct', 'dr.consult_has_tax', 'dr.consult_tax_pct', 'tax');
    $clinic = doctor_split_sql('b.paid_amount', 'dr.consult_share_pct', 'dr.consult_has_tax', 'dr.consult_tax_pct', 'clinic');

    try {
        $q = $pdo->prepare("
            SELECT COUNT(*)                            AS bills,
                   COALESCE(SUM(b.paid_amount), 0)     AS gross,
                   COALESCE(SUM($tax), 0)              AS tax,
                   COALESCE(SUM($doc), 0)              AS doctor,
                   COALESCE(SUM($clinic), 0)           AS clinic
            FROM bills b
            JOIN visits v ON v.id = b.visit_id
            JOIN users dr ON dr.id = v.doctor_id
            WHERE dr.id = ?
              AND b.status = 'paid'
              AND b.voided_at IS NULL
              AND b.paid_at >= ? AND b.paid_at < ?
        ");
        $q->execute([$doctorId, $start, $end]);
        $r = $q->fetch();
    } catch (PDOException $e) {
        error_log('[doctor_earned_for_month] ' . $e->getMessage());
        return $zero;
    }
    if (!$r) {
        return $zero;
    }

    // Refunds issued against this doctor's bills claw back earned share. Keyed
    // off the refund's own date, so a refund in a later month reduces THAT
    // month — the same rule the dashboard uses, and it keeps a settled month
    // settled once Phase 5 freezes it.
    $refund = 0.0;
    try {
        $rq = $pdo->prepare("
            SELECT COALESCE(SUM(r.amount), 0)
            FROM refunds r
            JOIN bills b  ON b.id = r.bill_id
            JOIN visits v ON v.id = b.visit_id
            WHERE v.doctor_id = ? AND r.voided_at IS NULL
              AND r.created_at >= ? AND r.created_at < ?
        ");
        $rq->execute([$doctorId, $start, $end]);
        $refund = (float) $rq->fetchColumn();
    } catch (PDOException $e) { /* no refunds table, or no bill_id column */ }

    $gross = max(0.0, (float) $r['gross'] - $refund);
    // Re-split the refund-adjusted gross rather than subtracting the raw refund
    // from the doctor's cut, so tax/doctor/clinic still re-sum to gross.
    $ratio = ((float) $r['gross']) > 0 ? $gross / (float) $r['gross'] : 0.0;

    $out = [
        'gross'  => $gross,
        'tax'    => (float) $r['tax']    * $ratio,
        'doctor' => (float) $r['doctor'] * $ratio,
        'clinic' => (float) $r['clinic'] * $ratio,
        'bills'  => (int) $r['bills'],
        // Stream breakdown, so a statement can show WHERE the money came from.
        'opd_doctor' => (float) $r['doctor'] * $ratio,
        'opd_bills'  => (int) $r['bills'],
        'ipd_doctor' => 0.0,
        'ipd_visits' => 0,
    ];

    // ---- IPD daily rounds -------------------------------------------------
    // The consultant's chargeable notes (is_paid = 1) on admissions whose IPD
    // bill was PAID inside this month. Attribution is per-round via each row's
    // own visit_charge snapshot, so two consultants sharing a stay each earn
    // exactly their own rounds rather than a split of the bill total.
    //
    // Same tax-first rule and the same per-doctor percentages as a consultation
    // — an in-door consult is consultation income.
    //
    // The whole block is optional: on a database without the IPD module these
    // tables simply do not exist and the OPD figure stands alone.
    try {
        $ipdDoc    = doctor_split_sql('dv.visit_charge', 'dr.consult_share_pct', 'dr.consult_has_tax', 'dr.consult_tax_pct', 'doctor');
        $ipdTax    = doctor_split_sql('dv.visit_charge', 'dr.consult_share_pct', 'dr.consult_has_tax', 'dr.consult_tax_pct', 'tax');
        $ipdClinic = doctor_split_sql('dv.visit_charge', 'dr.consult_share_pct', 'dr.consult_has_tax', 'dr.consult_tax_pct', 'clinic');

        $iq = $pdo->prepare("
            SELECT COUNT(*)                            AS visits,
                   COALESCE(SUM(dv.visit_charge), 0)   AS gross,
                   COALESCE(SUM($ipdTax), 0)           AS tax,
                   COALESCE(SUM($ipdDoc), 0)           AS doctor,
                   COALESCE(SUM($ipdClinic), 0)        AS clinic
            FROM ipd_doctor_visits dv
            JOIN ipd_bills ib ON ib.admission_id = dv.admission_id
            JOIN users dr     ON dr.id = dv.doctor_id
            WHERE dv.doctor_id = ?
              AND dv.is_paid = 1
              AND dv.visit_charge > 0
              AND ib.status = 'paid'
              AND ib.voided_at IS NULL
              AND ib.paid_at >= ? AND ib.paid_at < ?
        ");
        $iq->execute([$doctorId, $start, $end]);
        $i = $iq->fetch();
        if ($i && (int) $i['visits'] > 0) {
            $out['gross']  += (float) $i['gross'];
            $out['tax']    += (float) $i['tax'];
            $out['doctor'] += (float) $i['doctor'];
            $out['clinic'] += (float) $i['clinic'];
            $out['bills']  += (int) $i['visits'];
            $out['ipd_doctor'] = (float) $i['doctor'];
            $out['ipd_visits'] = (int) $i['visits'];
        }
    } catch (PDOException $e) {
        // IPD module not installed on this database — OPD figure stands.
    }

    return $out;
}

// ============================================================================
// UNIFIED CLINIC REVENUE  (Accounts Phase 3, added 2026-07-26)
//
// Revenue lives in FIVE tables that nothing ever joined: bills (OPD),
// admission_bills (ER/short-stay admissions), er_bills (walk-in ER services),
// ipd_bills (in-door) and procedure_bills (procedures, wired in 2026-07-27 —
// billed for weeks but invisible to every report). Every report before this
// read `bills` alone, and
// cron/daily_summary.php summed only bills + admission_bills — so the daily
// income email has been UNDERSTATING revenue by the ER and IPD streams.
//
// Cash basis throughout: a stream counts when its bill was PAID (paid_at),
// never when it was raised. Voided bills are excluded everywhere.
//
// Refunds are returned SEPARATELY rather than pre-subtracted, because a caller
// showing "where the money came from" wants gross per stream, while a caller
// computing net profit wants the deduction. Netting here would have hidden
// that choice.
//
// Each stream is independently wrapped: a database missing the IPD or ER
// module returns zeros for it instead of failing the whole report.
// ============================================================================
function clinic_revenue(PDO $pdo, string $start, string $end): array {
    // Half-open window [start 00:00:00, end+1day 00:00:00) so a bill paid at
    // 23:30 on the last day is included without any 23:59:59 edge case.
    $from = $start . ' 00:00:00';
    $to   = date('Y-m-d', strtotime($end . ' +1 day')) . ' 00:00:00';

    $streams = [
        'opd'       => ['label' => 'OPD Consultations', 'table' => 'bills'],
        'admission' => ['label' => 'Admissions',        'table' => 'admission_bills'],
        'er'        => ['label' => 'ER Services',       'table' => 'er_bills'],
        'ipd'       => ['label' => 'In-Door (IPD)',     'table' => 'ipd_bills'],
        // Procedures share the same shape as every other stream (status/
        // voided_at/paid_at/paid_amount/payment_method), so it needs no special
        // case here — only the per-LINE doctor split below differs.
        'procedure' => ['label' => 'Procedures',        'table' => 'procedure_bills'],
    ];

    $out = ['streams' => [], 'gross' => 0.0, 'refunds' => 0.0, 'net' => 0.0,
            'cash' => 0.0, 'online' => 0.0, 'bills' => 0];

    foreach ($streams as $key => $s) {
        $row = ['label' => $s['label'], 'gross' => 0.0, 'bills' => 0, 'cash' => 0.0, 'online' => 0.0];
        try {
            // Table name comes from the hardcoded map above, never user input.
            $q = $pdo->prepare("
                SELECT COUNT(*)                        AS n,
                       COALESCE(SUM(paid_amount), 0)   AS gross,
                       COALESCE(SUM(CASE WHEN payment_method = 'cash' THEN paid_amount ELSE 0 END), 0) AS cash,
                       COALESCE(SUM(CASE WHEN payment_method <> 'cash' THEN paid_amount ELSE 0 END), 0) AS online
                FROM {$s['table']}
                WHERE status = 'paid' AND voided_at IS NULL
                  AND paid_at >= ? AND paid_at < ?
            ");
            $q->execute([$from, $to]);
            if ($r = $q->fetch()) {
                $row['gross']  = (float) $r['gross'];
                $row['bills']  = (int) $r['n'];
                $row['cash']   = (float) $r['cash'];
                $row['online'] = (float) $r['online'];
            }
        } catch (PDOException $e) {
            // Stream's table absent on this database — leave the row at zero.
        }
        $out['streams'][$key] = $row;
        $out['gross']  += $row['gross'];
        $out['cash']   += $row['cash'];
        $out['online'] += $row['online'];
        $out['bills']  += $row['bills'];
    }

    // Dental packages cannot join the loop above: that query assumes a *_bills
    // shape (paid_amount, status='paid'), and a package has neither — it is paid
    // down over N receipts, so the money lives on the PAYMENT rows and the
    // column is `amount`. Same window, same cash basis, its own query.
    // "bills" counts receipts, which is the comparable unit (one transaction).
    $row = ['label' => 'Dental Packages', 'gross' => 0.0, 'bills' => 0, 'cash' => 0.0, 'online' => 0.0];
    try {
        $q = $pdo->prepare("
            SELECT COUNT(*)                   AS n,
                   COALESCE(SUM(amount), 0)   AS gross,
                   COALESCE(SUM(CASE WHEN payment_method = 'cash' THEN amount ELSE 0 END), 0) AS cash,
                   COALESCE(SUM(CASE WHEN payment_method <> 'cash' THEN amount ELSE 0 END), 0) AS online
            FROM dental_procedure_payments
            WHERE status = 'paid' AND voided_at IS NULL
              AND paid_at >= ? AND paid_at < ?
        ");
        $q->execute([$from, $to]);
        if ($r = $q->fetch()) {
            $row['gross']  = (float) $r['gross'];
            $row['bills']  = (int) $r['n'];
            $row['cash']   = (float) $r['cash'];
            $row['online'] = (float) $r['online'];
        }
    } catch (PDOException $e) {
        // Dental module not migrated on this database — leave the row at zero.
    }
    $out['streams']['dental'] = $row;
    $out['gross']  += $row['gross'];
    $out['cash']   += $row['cash'];
    $out['online'] += $row['online'];
    $out['bills']  += $row['bills'];

    // Refunds are OPD-only today (refunds.bill_id -> bills). Keyed off the
    // refund's own date, so one issued in a later month reduces THAT month.
    try {
        $rq = $pdo->prepare("
            SELECT COALESCE(SUM(amount), 0) FROM refunds
            WHERE voided_at IS NULL AND created_at >= ? AND created_at < ?
        ");
        $rq->execute([$from, $to]);
        $out['refunds'] = (float) $rq->fetchColumn();
    } catch (PDOException $e) { /* no refunds table */ }

    $out['net'] = max(0.0, $out['gross'] - $out['refunds']);
    return $out;
}

// What the DOCTORS earned across the same window — the figure that must come
// off revenue before anything is called clinic income. Mirrors
// doctor_earned_for_month() but for every doctor at once and over an arbitrary
// range, so the P&L and a single doctor's statement can never disagree.
//
// Returns per-doctor rows plus totals. 'tax' is what the clinic withholds and
// deposits; a doctor who self-deposits (consult_has_tax = 0) contributes zero
// to it, which is correct and not missing data.
function clinic_doctor_shares(PDO $pdo, string $start, string $end): array {
    $from = $start . ' 00:00:00';
    $to   = date('Y-m-d', strtotime($end . ' +1 day')) . ' 00:00:00';
    $out  = ['rows' => [], 'doctor' => 0.0, 'tax' => 0.0];

    // ---- OPD consultations ----
    try {
        $d = doctor_split_sql('b.paid_amount', 'dr.consult_share_pct', 'dr.consult_has_tax', 'dr.consult_tax_pct', 'doctor');
        $t = doctor_split_sql('b.paid_amount', 'dr.consult_share_pct', 'dr.consult_has_tax', 'dr.consult_tax_pct', 'tax');
        $q = $pdo->prepare("
            SELECT dr.id, dr.name, COALESCE(SUM($d), 0) AS doc, COALESCE(SUM($t), 0) AS tax
            FROM bills b
            JOIN visits v ON v.id = b.visit_id
            JOIN users dr ON dr.id = v.doctor_id
            WHERE b.status = 'paid' AND b.voided_at IS NULL
              AND b.paid_at >= ? AND b.paid_at < ?
            GROUP BY dr.id, dr.name
        ");
        $q->execute([$from, $to]);
        foreach ($q->fetchAll() as $r) {
            $id = (int) $r['id'];
            if (!isset($out['rows'][$id])) {
                $out['rows'][$id] = ['name' => $r['name'], 'doctor' => 0.0, 'tax' => 0.0];
            }
            $out['rows'][$id]['doctor'] += (float) $r['doc'];
            $out['rows'][$id]['tax']    += (float) $r['tax'];
            $out['doctor'] += (float) $r['doc'];
            $out['tax']    += (float) $r['tax'];
        }
    } catch (PDOException $e) { /* consult share columns or tables absent */ }

    // ---- IPD daily rounds (an in-door consult is consultation income) ----
    try {
        $d = doctor_split_sql('dv.visit_charge', 'dr.consult_share_pct', 'dr.consult_has_tax', 'dr.consult_tax_pct', 'doctor');
        $t = doctor_split_sql('dv.visit_charge', 'dr.consult_share_pct', 'dr.consult_has_tax', 'dr.consult_tax_pct', 'tax');
        $q = $pdo->prepare("
            SELECT dr.id, dr.name, COALESCE(SUM($d), 0) AS doc, COALESCE(SUM($t), 0) AS tax
            FROM ipd_doctor_visits dv
            JOIN ipd_bills ib ON ib.admission_id = dv.admission_id
            JOIN users dr     ON dr.id = dv.doctor_id
            WHERE dv.is_paid = 1 AND dv.visit_charge > 0
              AND ib.status = 'paid' AND ib.voided_at IS NULL
              AND ib.paid_at >= ? AND ib.paid_at < ?
            GROUP BY dr.id, dr.name
        ");
        $q->execute([$from, $to]);
        foreach ($q->fetchAll() as $r) {
            $id = (int) $r['id'];
            if (!isset($out['rows'][$id])) {
                $out['rows'][$id] = ['name' => $r['name'], 'doctor' => 0.0, 'tax' => 0.0];
            }
            $out['rows'][$id]['doctor'] += (float) $r['doc'];
            $out['rows'][$id]['tax']    += (float) $r['tax'];
            $out['doctor'] += (float) $r['doc'];
            $out['tax']    += (float) $r['tax'];
        }
    } catch (PDOException $e) { /* IPD module not installed */ }

    // ---- Procedures (per-LINE share, not a per-doctor rate) ----
    // Unlike the two blocks above, there is no single rate to join from `users`:
    // every procedure_bill_items row carries its own snapshot of the share/tax
    // agreed for THAT procedure, so the split has to be summed line-by-line and
    // only then grouped up to the doctor. The bill still supplies the doctor,
    // the cash date and the void flag. See doctor_procedure_earnings(), which
    // must stay in agreement with this — a doctor's own statement and the P&L
    // reading different numbers is the exact failure this shares a helper to
    // avoid.
    try {
        // Disposables are a clinic cost taken off the top before tax. Degrade to
        // the literal '0' when add_procedure_disposables.sql hasn't been run: the
        // arithmetic then reduces to the pre-disposables rule instead of fataling.
        $dispCol = procedure_disposables_column($pdo) ? 'i.disposables_cost' : '0';
        $args = ['i.amount', 'i.doctor_share_pct', 'i.has_tax', 'i.tax_percent'];
        $d = doctor_split_sql(...[...$args, 'doctor', $dispCol]);
        $t = doctor_split_sql(...[...$args, 'tax',    $dispCol]);
        $q = $pdo->prepare("
            SELECT dr.id, dr.name, COALESCE(SUM($d), 0) AS doc, COALESCE(SUM($t), 0) AS tax
            FROM procedure_bill_items i
            JOIN procedure_bills pb ON pb.id = i.procedure_bill_id
            JOIN users dr           ON dr.id = pb.doctor_id
            WHERE pb.status = 'paid' AND pb.voided_at IS NULL
              AND pb.paid_at >= ? AND pb.paid_at < ?
            GROUP BY dr.id, dr.name
        ");
        $q->execute([$from, $to]);
        foreach ($q->fetchAll() as $r) {
            $id = (int) $r['id'];
            if (!isset($out['rows'][$id])) {
                $out['rows'][$id] = ['name' => $r['name'], 'doctor' => 0.0, 'tax' => 0.0];
            }
            $out['rows'][$id]['doctor'] += (float) $r['doc'];
            $out['rows'][$id]['tax']    += (float) $r['tax'];
            $out['doctor'] += (float) $r['doc'];
            $out['tax']    += (float) $r['tax'];
        }
    } catch (PDOException $e) { /* procedure billing tables not installed */ }

    uasort($out['rows'], function ($a, $b) { return $b['doctor'] <=> $a['doctor']; });
    return $out;
}

// ============================================================================
// CLINIC INCOME, BUCKETED  (period chart, added 2026-07-27)
//
// clinic_revenue()/clinic_doctor_shares() collapse a whole range into ONE
// total, which is all the Income Report needed until the Day/Month/Year/Total
// chart arrived. This returns the SAME figure sliced into time buckets so the
// chart's bars sum to the page's headline instead of being computed a second,
// subtly different way.
//
//   $bucket = 'hour' | 'day' | 'month' | 'year'
//
// Returns [bucketKey => clinicIncome], where clinic income is
// gross − refunds − tax withheld − doctor shares, floored at zero per bucket
// exactly as the page floors the period total. Buckets with no money are
// simply absent; the caller renders them as zero.
//
// Every stream is independently try-wrapped, so a database without the ER or
// IPD module returns a chart missing those streams rather than a 500.
// ============================================================================
function clinic_income_buckets(PDO $pdo, string $start, string $end, string $bucket = 'day'): array {
    $expr = [
        'hour'  => 'HOUR(%s)',
        'day'   => 'DAY(%s)',
        'month' => 'MONTH(%s)',
        'year'  => 'YEAR(%s)',
    ][$bucket] ?? 'DAY(%s)';

    $from = $start . ' 00:00:00';
    $to   = date('Y-m-d', strtotime($end . ' +1 day')) . ' 00:00:00';

    $gross = [];   // bucket => money in
    $minus = [];   // bucket => refunds + tax + doctor share

    $add = function (array &$acc, $k, $v) { $acc[(int) $k] = ($acc[(int) $k] ?? 0.0) + (float) $v; };

    // ---- Gross, per revenue stream (same five tables as clinic_revenue) ----
    foreach (['bills', 'admission_bills', 'er_bills', 'ipd_bills', 'procedure_bills'] as $tbl) {
        try {
            // Table name is from the hardcoded list above, never user input.
            $q = $pdo->prepare("
                SELECT " . sprintf($expr, 'paid_at') . " AS b, COALESCE(SUM(paid_amount), 0) AS amt
                FROM {$tbl}
                WHERE status = 'paid' AND voided_at IS NULL AND paid_at >= ? AND paid_at < ?
                GROUP BY b
            ");
            $q->execute([$from, $to]);
            foreach ($q->fetchAll() as $r) { $add($gross, $r['b'], $r['amt']); }
        } catch (PDOException $e) { /* stream not installed on this database */ }
    }

    // Dental packages are a sixth stream but cannot join the loop: the money is
    // on the PAYMENT rows (column `amount`, no paid_amount), because a package
    // is paid down over many receipts. See clinic_revenue() for the same split.
    try {
        $q = $pdo->prepare("
            SELECT " . sprintf($expr, 'paid_at') . " AS b, COALESCE(SUM(amount), 0) AS amt
            FROM dental_procedure_payments
            WHERE status = 'paid' AND voided_at IS NULL AND paid_at >= ? AND paid_at < ?
            GROUP BY b
        ");
        $q->execute([$from, $to]);
        foreach ($q->fetchAll() as $r) { $add($gross, $r['b'], $r['amt']); }
    } catch (PDOException $e) { /* dental module not installed on this database */ }

    // ---- Refunds (OPD-only today), keyed off the refund's own date ----
    try {
        $q = $pdo->prepare("
            SELECT " . sprintf($expr, 'created_at') . " AS b, COALESCE(SUM(amount), 0) AS amt
            FROM refunds WHERE voided_at IS NULL AND created_at >= ? AND created_at < ?
            GROUP BY b
        ");
        $q->execute([$from, $to]);
        foreach ($q->fetchAll() as $r) { $add($minus, $r['b'], $r['amt']); }
    } catch (PDOException $e) { /* no refunds table */ }

    // ---- Doctor share + withheld tax: OPD consultations ----
    try {
        $d = doctor_split_sql('b.paid_amount', 'dr.consult_share_pct', 'dr.consult_has_tax', 'dr.consult_tax_pct', 'doctor');
        $t = doctor_split_sql('b.paid_amount', 'dr.consult_share_pct', 'dr.consult_has_tax', 'dr.consult_tax_pct', 'tax');
        $q = $pdo->prepare("
            SELECT " . sprintf($expr, 'b.paid_at') . " AS b, COALESCE(SUM($d), 0) + COALESCE(SUM($t), 0) AS amt
            FROM bills b
            JOIN visits v ON v.id = b.visit_id
            JOIN users dr ON dr.id = v.doctor_id
            WHERE b.status = 'paid' AND b.voided_at IS NULL AND b.paid_at >= ? AND b.paid_at < ?
            GROUP BY b
        ");
        $q->execute([$from, $to]);
        foreach ($q->fetchAll() as $r) { $add($minus, $r['b'], $r['amt']); }
    } catch (PDOException $e) { /* consult share columns not migrated */ }

    // ---- Doctor share + withheld tax: IPD daily rounds ----
    try {
        $d = doctor_split_sql('dv.visit_charge', 'dr.consult_share_pct', 'dr.consult_has_tax', 'dr.consult_tax_pct', 'doctor');
        $t = doctor_split_sql('dv.visit_charge', 'dr.consult_share_pct', 'dr.consult_has_tax', 'dr.consult_tax_pct', 'tax');
        $q = $pdo->prepare("
            SELECT " . sprintf($expr, 'ib.paid_at') . " AS b, COALESCE(SUM($d), 0) + COALESCE(SUM($t), 0) AS amt
            FROM ipd_doctor_visits dv
            JOIN ipd_bills ib ON ib.admission_id = dv.admission_id
            JOIN users dr     ON dr.id = dv.doctor_id
            WHERE dv.is_paid = 1 AND dv.visit_charge > 0
              AND ib.status = 'paid' AND ib.voided_at IS NULL
              AND ib.paid_at >= ? AND ib.paid_at < ?
            GROUP BY b
        ");
        $q->execute([$from, $to]);
        foreach ($q->fetchAll() as $r) { $add($minus, $r['b'], $r['amt']); }
    } catch (PDOException $e) { /* IPD module not installed */ }

    // ---- Doctor share + withheld tax: procedures ----
    // Bucketed on pb.paid_at (the bill's cash date), not the item, so a line
    // lands in the same bucket as the gross it was carved out of — otherwise a
    // bar could show income the chart never credited. Per-LINE rates, so this
    // aggregates the items and lets the GROUP BY collapse them; see the matching
    // block in clinic_doctor_shares().
    try {
        $dispCol = procedure_disposables_column($pdo) ? 'i.disposables_cost' : '0';
        $args = ['i.amount', 'i.doctor_share_pct', 'i.has_tax', 'i.tax_percent'];
        $d = doctor_split_sql(...[...$args, 'doctor', $dispCol]);
        $t = doctor_split_sql(...[...$args, 'tax',    $dispCol]);
        $q = $pdo->prepare("
            SELECT " . sprintf($expr, 'pb.paid_at') . " AS b, COALESCE(SUM($d), 0) + COALESCE(SUM($t), 0) AS amt
            FROM procedure_bill_items i
            JOIN procedure_bills pb ON pb.id = i.procedure_bill_id
            WHERE pb.status = 'paid' AND pb.voided_at IS NULL
              AND pb.paid_at >= ? AND pb.paid_at < ?
            GROUP BY b
        ");
        $q->execute([$from, $to]);
        foreach ($q->fetchAll() as $r) { $add($minus, $r['b'], $r['amt']); }
    } catch (PDOException $e) { /* procedure billing tables not installed */ }

    // ---- Doctor share + withheld tax: dental packages ----
    // Bucketed on the PAYMENT's date, matching the gross block above, and
    // apportioned across live items so only the share on money ACTUALLY
    // COLLECTED is deducted — a package quoted in July but paid in September
    // must not deduct a September share from a July bucket.
    // lab_charge is NOT passed as disposables: the lab is billed to the patient
    // on top, so the fee is already whole and the dentist earns only on the fee.
    // See doctor_dental_earnings() in config/dental.php for the full reasoning.
    try {
        $ratio = 'p.amount / NULLIF(t.live_total, 0)';
        $amt   = "(i.amount * $ratio)";
        $d = doctor_split_sql($amt, 'i.doctor_share_pct', 'i.has_tax', 'i.tax_percent', 'doctor');
        $t = doctor_split_sql($amt, 'i.doctor_share_pct', 'i.has_tax', 'i.tax_percent', 'tax');
        $q = $pdo->prepare("
            SELECT " . sprintf($expr, 'p.paid_at') . " AS b, COALESCE(SUM($d), 0) + COALESCE(SUM($t), 0) AS amt
            FROM dental_procedure_payments p
            JOIN dental_procedure_account_items i
                  ON i.account_id = p.account_id AND i.voided_at IS NULL
            JOIN (
                  SELECT account_id, SUM(amount + lab_charge) AS live_total
                    FROM dental_procedure_account_items
                   WHERE voided_at IS NULL
                   GROUP BY account_id
                 ) t ON t.account_id = p.account_id
            WHERE p.status = 'paid' AND p.voided_at IS NULL
              AND p.paid_at >= ? AND p.paid_at < ?
            GROUP BY b
        ");
        $q->execute([$from, $to]);
        foreach ($q->fetchAll() as $r) { $add($minus, $r['b'], $r['amt']); }
    } catch (PDOException $e) { /* dental module not installed */ }

    $out = [];
    foreach ($gross as $k => $g) {
        $out[$k] = max(0.0, $g - ($minus[$k] ?? 0.0));
    }
    ksort($out);
    return $out;
}

// ============================================================================
// OPERATING EXPENSES FOR A PERIOD  (Accounts Phase 5, added 2026-07-26)
//
// The expense half of the P&L, using the SAME rules as expense_report.php so
// the two pages can never disagree:
//
//   * grouped on COALESCE(period_month, expense_date) — the month a cost
//     BELONGS to, so July's salary paid in August counts in July;
//   * voided and REJECTED postings excluded;
//   * DISBURSEMENTS EXCLUDED. Doctor Shares is money passing through the
//     clinic, and the P&L already deducts the EARNED share from revenue.
//     Counting the posted row as an operating cost as well would understate
//     profit by exactly the doctor share. This is the single most important
//     invariant on the P&L page.
//
// Returns per-category rows plus the operating total, and the disbursement
// total separately so a caller can reconcile earned-vs-paid without ever
// mixing it into costs.
// ============================================================================
function clinic_operating_expenses(PDO $pdo, string $start, string $end): array {
    $out = ['rows' => [], 'operating' => 0.0, 'disbursed' => 0.0, 'count' => 0];

    // period_month / is_disbursement arrive with add_accounts_phase1.sql. Fall
    // back to expense_date grouping with nothing flagged as a disbursement, so
    // a database mid-migration still renders a (less correct) figure instead of
    // failing the whole page.
    $hasPhase1 = false;
    try {
        $hasPhase1 = (int) $pdo->query("
            SELECT COUNT(*) FROM information_schema.columns
            WHERE table_schema = DATABASE()
              AND ((table_name = 'expenses'           AND column_name = 'period_month')
                OR (table_name = 'expense_categories' AND column_name = 'is_disbursement'))
        ")->fetchColumn() === 2;
    } catch (Throwable $e) { /* leave false */ }

    $periodExpr = $hasPhase1 ? 'COALESCE(e.period_month, e.expense_date)' : 'e.expense_date';
    $disbExpr   = $hasPhase1 ? 'ec.is_disbursement' : '0';

    try {
        $q = $pdo->prepare("
            SELECT ec.id, ec.name, $disbExpr AS is_disb,
                   COUNT(*) AS n, COALESCE(SUM(e.amount), 0) AS amt
            FROM expenses e
            JOIN expense_categories ec ON ec.id = e.category_id
            WHERE $periodExpr BETWEEN ? AND ?
              AND e.voided_at IS NULL AND e.approval_status <> 'REJECTED'
            GROUP BY ec.id, ec.name, is_disb
            ORDER BY amt DESC
        ");
        $q->execute([$start, $end]);
        foreach ($q->fetchAll() as $r) {
            if ((int) $r['is_disb'] === 1) {
                $out['disbursed'] += (float) $r['amt'];
                continue;                       // never an operating cost
            }
            $out['rows'][(int) $r['id']] = [
                'name' => $r['name'],
                'amt'  => (float) $r['amt'],
                'n'    => (int) $r['n'],
            ];
            $out['operating'] += (float) $r['amt'];
            $out['count']     += (int) $r['n'];
        }
    } catch (PDOException $e) {
        error_log('[clinic_operating_expenses] ' . $e->getMessage());
    }

    return $out;
}

// ---------------------------------------------------------------------------
// MONTH-END CLOSE
//
// A closed month renders from STORED NUMBERS, never by recomputing. Without
// that, a bill voided in August silently rewrites a July that has already been
// reported on and paid out against. Closing also blocks back-dated postings
// into the month, since expenses.expense_date is admin-editable and a closed
// month would otherwise be trivially rewritable.
// ---------------------------------------------------------------------------

/** The closing row for a month ('YYYY-MM'), or null if the month is open. */
function month_closing(PDO $pdo, string $month): ?array {
    if (!preg_match('/^\d{4}-\d{2}$/', $month)) {
        return null;
    }
    try {
        $q = $pdo->prepare('SELECT * FROM monthly_closings WHERE period_month = ? AND reopened_at IS NULL');
        $q->execute([$month . '-01']);
        return $q->fetch() ?: null;
    } catch (PDOException $e) {
        return null;   // table not created yet — every month is open
    }
}

/**
 * Guard for anything that would write into a closed month. Returns an error
 * message, or null when the write may proceed. Mirrors require_day_open()'s
 * shape so callers read the same way.
 */
function require_month_open(PDO $pdo, ?string $date = null): ?string {
    $date = $date ?: date('Y-m-d');
    $closing = month_closing($pdo, date('Y-m', strtotime($date)));
    if (!$closing) {
        return null;
    }
    return 'The books for ' . date('F Y', strtotime($date)) . ' are closed (closed on '
         . date('d/m/Y', strtotime($closing['closed_at'])) . '). Post this to the current month, '
         . 'or ask an admin to reopen that month first.';
}
